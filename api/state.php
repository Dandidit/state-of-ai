<?php
// Aggregates live AI signal from Hugging Face, GitHub, and Hacker News.
// PHP port of state.js for shared hosting. Requires PHP 7.4+ with the curl extension.

const CACHE_TTL = 900;          // Serve a fully successful result for 15 minutes.
const RETRY_TTL = 120;          // After a failed source, try again after 2 minutes.
const MAX_STALE = 86400;        // Reuse a failed source's last good data for up to 24 hours.
const CACHE_DIR = __DIR__ . '/cache';
const CACHE_FILE = CACHE_DIR . '/state.json';
const LOCK_FILE = CACHE_DIR . '/state.lock';

// PHP warnings must never leak into the JSON body; they still go to the error log.
ini_set('display_errors', '0');

$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
if ($method !== 'GET' && $method !== 'HEAD') {
    header('Allow: GET, HEAD');
    sendJson(405, ['error' => 'method_not_allowed', 'message' => 'Use GET.']);
    exit;
}

try {
    $state = getState();
    if ($state === null) {
        sendJson(502, ['error' => 'upstream_error', 'message' => 'All data sources are currently unavailable.']);
    } else {
        sendJson(200, $state);
    }
} catch (Throwable $err) {
    error_log('state.php: ' . $err);
    sendJson(500, ['error' => 'server_error', 'message' => 'Unexpected server error.']);
}

// Returns the response payload, or null if there is no data to show at all.
function getState(): ?array
{
    $cache = readCache();
    if (isFresh($cache)) {
        return $cache['payload'];
    }

    if (!is_dir(CACHE_DIR)) {
        @mkdir(CACHE_DIR, 0755, true);
    }
    // Recreate the access rule if the hidden file was missed during upload.
    if (is_dir(CACHE_DIR) && !is_file(CACHE_DIR . '/.htaccess')) {
        @file_put_contents(CACHE_DIR . '/.htaccess', "Require all denied\n");
    }
    $lock = @fopen(LOCK_FILE, 'c');
    if ($lock === false) {
        error_log('state.php: cache directory is not writable: ' . CACHE_DIR);
        return refresh($cache);
    }

    // Only one request refreshes at a time. Others get the old result, or wait if there is none.
    if (!flock($lock, LOCK_EX | LOCK_NB)) {
        if (isset($cache['payload'])) {
            return $cache['payload'];
        }
        flock($lock, LOCK_EX);
    }

    try {
        // Another request may have refreshed the cache before we got the lock.
        $cache = readCache();
        return isFresh($cache) ? $cache['payload'] : refresh($cache);
    } finally {
        flock($lock, LOCK_UN);
        fclose($lock);
    }
}

function refresh(array $cache): ?array
{
    $now = time();
    $responses = fetchAll([
        'models' => 'https://huggingface.co/api/models?sort=likes7d&direction=-1&limit=6',
        'repos' => 'https://api.github.com/search/repositories?q=topic:artificial-intelligence+pushed:%3E'
            . gmdate('Y-m-d', $now - 7 * 86400) . '&sort=stars&order=desc&per_page=6',
        'stories' => 'https://hn.algolia.com/api/v1/search_by_date?query=AI&tags=story&numericFilters=points%3E30&hitsPerPage=6',
    ]);

    $fresh = [
        'models' => parseModels($responses['models']),
        'repos' => parseRepos($responses['repos']['items'] ?? null),
        'stories' => parseStories($responses['stories']['hits'] ?? null),
    ];

    // A failed source falls back to its own last good data, then to an empty list.
    $sources = $cache['sources'] ?? [];
    $data = [];
    $failed = 0;
    foreach ($fresh as $name => $items) {
        if ($items !== null) {
            $sources[$name] = ['at' => $now, 'items' => $items];
        } else {
            $failed++;
            if (isset($sources[$name]) && $now - $sources[$name]['at'] > MAX_STALE) {
                unset($sources[$name]);
            }
        }
        $data[$name] = $sources[$name]['items'] ?? [];
    }

    if ($failed < count($fresh)) {
        $payload = buildPayload($data);
    } else {
        // Nothing new: keep the previous payload, including its original updatedAt.
        $payload = $sources ? ($cache['payload'] ?? null) : null;
    }

    writeCache([
        'expires' => $now + ($failed ? RETRY_TTL : CACHE_TTL),
        'payload' => $payload,
        'sources' => $sources,
    ]);
    return $payload;
}

function parseModels($items): ?array
{
    if (!is_array($items)) {
        return null;
    }
    return array_map(function ($m) {
        $name = text($m['modelId'] ?? '') ?: text($m['id'] ?? '');
        return [
            'name' => $name,
            'likes' => number($m['likes'] ?? 0),
            'downloads' => number($m['downloads'] ?? 0),
            'url' => 'https://huggingface.co/' . $name,
        ];
    }, array_values($items));
}

function parseRepos($items): ?array
{
    if (!is_array($items)) {
        return null;
    }
    return array_map(function ($r) {
        return [
            'name' => text($r['full_name'] ?? ''),
            'stars' => number($r['stargazers_count'] ?? 0),
            'description' => isset($r['description']) ? text($r['description']) : null,
            'url' => httpsUrl($r['html_url'] ?? ''),
        ];
    }, array_values($items));
}

function parseStories($items): ?array
{
    if (!is_array($items)) {
        return null;
    }
    return array_map(function ($h) {
        return [
            'title' => text($h['title'] ?? ''),
            'points' => number($h['points'] ?? 0),
            'comments' => number($h['num_comments'] ?? 0),
            // Stories without a usable HTTPS link point to their Hacker News discussion.
            'url' => httpsUrl($h['url'] ?? '')
                ?: 'https://news.ycombinator.com/item?id=' . rawurlencode(text($h['objectID'] ?? '')),
        ];
    }, array_values($items));
}

// Upstream data is untrusted: force every field to the type the frontend expects.
function text($value): string
{
    return is_scalar($value) ? (string) $value : '';
}

function number($value): int
{
    return is_numeric($value) ? (int) $value : 0;
}

// Returns the URL if it is absolute HTTPS, otherwise an empty string.
function httpsUrl($value): string
{
    $url = text($value);
    return preg_match('#^https://[^/?\#\s]#i', $url) ? $url : '';
}

function buildPayload(array $data): array
{
    // Fun computed "AI Hype Index" (0-100) from combined live signal.
    $totalLikes = array_sum(array_column($data['models'], 'likes'));
    $totalStars = array_sum(array_column($data['repos'], 'stars'));
    $totalPoints = array_sum(array_column($data['stories'], 'points'));
    // Log-scale each signal so a few mega-star repos don't blow out the index.
    $signal = log10($totalLikes + 1) + log10($totalStars + 1) + log10($totalPoints + 1);
    $hypeIndex = max(1, min(100, (int) round(8 + $signal * 6)));

    return [
        'updatedAt' => (new DateTime('now', new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.v\Z'),
        'hypeIndex' => $hypeIndex,
        'models' => $data['models'],
        'repos' => $data['repos'],
        'stories' => $data['stories'],
    ];
}

// Fetches all URLs in parallel. Each result is the decoded JSON, or null on any failure.
function fetchAll(array $urls): array
{
    $multi = curl_multi_init();
    $handles = [];
    foreach ($urls as $name => $url) {
        $ch = curl_init($url);
        curl_setopt_array($ch, [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 3,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS, // Never follow a redirect to plain HTTP.
            CURLOPT_CONNECTTIMEOUT => 5,
            CURLOPT_TIMEOUT => 10,
            CURLOPT_USERAGENT => 'state-of-ai-app', // GitHub rejects requests without one.
        ]);
        curl_multi_add_handle($multi, $ch);
        $handles[$name] = $ch;
    }

    do {
        $status = curl_multi_exec($multi, $running);
        if ($running && curl_multi_select($multi, 1.0) === -1) {
            usleep(10000);
        }
    } while ($running && $status === CURLM_OK);

    // With curl_multi, reading the info queue is what makes curl_errno() work on each handle.
    while (curl_multi_info_read($multi) !== false);

    $results = [];
    foreach ($handles as $name => $ch) {
        $code = curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $errno = curl_errno($ch);
        $json = null;
        if ($errno === 0 && $code >= 200 && $code < 300) {
            $json = json_decode((string) curl_multi_getcontent($ch), true);
        }
        if (!is_array($json)) {
            error_log("state.php: $name fetch failed (HTTP $code): " . ($errno ? curl_strerror($errno) : 'bad status or invalid JSON'));
            $json = null;
        }
        $results[$name] = $json;
        curl_multi_remove_handle($multi, $ch);
    }
    curl_multi_close($multi);
    return $results;
}

function isFresh(array $cache): bool
{
    return isset($cache['expires']) && time() < $cache['expires'];
}

function readCache(): array
{
    $raw = @file_get_contents(CACHE_FILE);
    $cache = $raw === false ? null : json_decode($raw, true);
    return is_array($cache) ? $cache : [];
}

function writeCache(array $cache): void
{
    // Write then rename, so readers never see a half-written file.
    $tmp = CACHE_FILE . '.tmp';
    $json = encodeJson($cache);
    if (@file_put_contents($tmp, $json) !== strlen($json) || !@rename($tmp, CACHE_FILE)) {
        error_log('state.php: could not write cache file: ' . CACHE_FILE);
    }
}

function encodeJson(array $data): string
{
    return json_encode(
        $data,
        JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE | JSON_THROW_ON_ERROR
    );
}

function sendJson(int $status, array $body): void
{
    $json = encodeJson($body);
    http_response_code($status);
    header('Content-Type: application/json; charset=utf-8');
    header('X-Content-Type-Options: nosniff');
    // The file cache above is the 15-minute cache; don't let browsers or a CDN add to it.
    header('Cache-Control: ' . ($status === 200 ? 'no-cache' : 'no-store'));
    if (($_SERVER['REQUEST_METHOD'] ?? 'GET') !== 'HEAD') {
        echo $json;
    }
}
