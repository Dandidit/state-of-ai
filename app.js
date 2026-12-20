let hasData = false;

async function load() {
  try {
    const res = await fetch('/api/state.php');
    if (!res.ok) throw new Error(`API returned HTTP ${res.status}`);
    const data = await res.json();
    renderHype(data.hypeIndex);
    renderUpdated(data.updatedAt);
    renderModels(data.models || []);
    renderRepos(data.repos || []);
    renderStories(data.stories || []);
    hasData = true;
  } catch (e) {
    console.error('Failed to load dashboard data:', e);
    renderError();
  }
}

function renderError() {
  const updated = document.getElementById('updatedAt');
  if (hasData) {
    // Keep the last good data on screen if only a refresh failed.
    updated.textContent = 'Could not refresh. Showing earlier data; retrying every 5 minutes.';
    return;
  }
  updated.textContent = 'Live data is temporarily unavailable. Retrying every 5 minutes.';
  ['models', 'repos', 'stories'].forEach(id => {
    document.getElementById(id).textContent = 'Failed to load data.';
  });
}

function renderHype(value) {
  document.getElementById('hypeValue').textContent = value;
  document.getElementById('hypeFill').style.width = `${value}%`;
}

function renderUpdated(iso) {
  const d = new Date(iso);
  document.getElementById('updatedAt').textContent = `Last updated ${d.toLocaleTimeString()} · ${d.toLocaleDateString()}`;
}

function renderModels(models) {
  const el = document.getElementById('models');
  if (!models.length) { el.textContent = 'No data right now.'; return; }
  el.innerHTML = models.map(m => `
    <a class="item"${linkAttrs(m.url)}>
      <div class="main">
        <div class="title">${escapeHtml(m.name)}</div>
        <div class="sub">${formatNumber(m.downloads)} downloads</div>
      </div>
      <div class="metric">❤ ${formatNumber(m.likes)}</div>
    </a>
  `).join('');
}

function renderRepos(repos) {
  const el = document.getElementById('repos');
  if (!repos.length) { el.textContent = 'No data right now.'; return; }
  el.innerHTML = repos.map(r => `
    <a class="item"${linkAttrs(r.url)}>
      <div class="main">
        <div class="title">${escapeHtml(r.name)}</div>
        <div class="sub">${escapeHtml(r.description || '')}</div>
      </div>
      <div class="metric">⭐ ${formatNumber(r.stars)}</div>
    </a>
  `).join('');
}

function renderStories(stories) {
  const el = document.getElementById('stories');
  if (!stories.length) { el.textContent = 'No data right now.'; return; }
  el.innerHTML = stories.map(s => `
    <a class="item"${linkAttrs(s.url)}>
      <div class="main">
        <div class="title">${escapeHtml(s.title)}</div>
        <div class="sub">${Number(s.comments)} comments</div>
      </div>
      <div class="metric">▲ ${Number(s.points)}</div>
    </a>
  `).join('');
}

// Safe for both element text and quoted attribute values.
function escapeHtml(str) {
  const div = document.createElement('div');
  div.textContent = str;
  return div.innerHTML.replace(/"/g, '&quot;').replace(/'/g, '&#39;');
}

// Returns link attributes for a valid absolute HTTPS URL. Anything else gets
// none, and an <a> without an href is not clickable.
function linkAttrs(value) {
  let url;
  try {
    url = new URL(value);
  } catch (e) {
    return '';
  }
  if (url.protocol !== 'https:') return '';
  return ` href="${escapeHtml(url.href)}" target="_blank" rel="noopener"`;
}

// Number() ensures an unexpected string can never reach the HTML as markup.
function formatNumber(value) {
  return Number(value).toLocaleString();
}

load();
setInterval(load, 5 * 60 * 1000);
