import { api, apiUrl, showStatus } from './api.js';

// Design → Themes → Theme import & export.
// Export downloads one JSON file; import previews the plan before writing anything.

const el = (id) => document.getElementById(id);

const PART_LABELS = {
  tokens: 'Brand tokens',
  chrome: 'Header & footer',
  stylesheets: 'Stylesheets',
  scripts: 'Scripts',
  templates: 'Templates',
  block_types: 'Block types',
};

let pack = null;

function setStatus(text, isError = false) {
  const status = el('theme-status');
  if (!status) return;
  status.textContent = text;
  status.classList.toggle('contact-form__status--error', isError);
  status.classList.toggle('hidden', text === '');
}

function selectedParts() {
  return [...document.querySelectorAll('#theme-parts input:checked')].map((i) => i.value);
}

function renderParts(contents) {
  const box = el('theme-parts');
  box.innerHTML = '';
  const legend = document.createElement('legend');
  legend.textContent = 'Import these parts';
  box.appendChild(legend);
  Object.entries(contents).forEach(([part, count]) => {
    const label = document.createElement('label');
    label.style.display = 'block';
    const input = document.createElement('input');
    input.type = 'checkbox';
    input.value = part;
    input.checked = true;
    label.append(input, ` ${PART_LABELS[part] || part}${count > 1 ? ` (${count})` : ''}`);
    box.appendChild(label);
  });
  box.hidden = false;
}

function renderPlan(plan) {
  const list = el('theme-plan');
  list.innerHTML = '';
  plan.forEach((item) => {
    const li = document.createElement('li');
    li.textContent = `${PART_LABELS[item.part] || item.part}: ${item.name} — ${item.action}`;
    list.appendChild(li);
  });
}

async function send(apply) {
  return api('api/theme/import', {
    method: 'POST',
    body: JSON.stringify({ pack, parts: selectedParts(), mode: el('theme-mode').value, apply }),
  });
}

export function bindTheme(toast) {
  const exportLink = el('theme-export');
  if (!exportLink) return;
  const updateLink = () => {
    const name = el('theme-name').value.trim();
    exportLink.href = apiUrl(`api/theme/export${name ? `?name=${encodeURIComponent(name)}` : ''}`);
  };
  el('theme-name').addEventListener('input', updateLink);
  updateLink();

  el('theme-file').addEventListener('change', async () => {
    pack = null;
    el('btn-theme-import').disabled = true;
    el('theme-parts').hidden = true;
    renderPlan([]);
    const file = el('theme-file').files?.[0];
    if (!file) return;
    try {
      pack = JSON.parse(await file.text());
      const data = await api('api/theme/import', {
        method: 'POST',
        body: JSON.stringify({ pack, parts: [], apply: false }),
      });
      renderParts(data.contents || {});
      setStatus(`${pack.name || 'Theme'}: choose what to import, then preview.`);
    } catch (err) {
      pack = null;
      setStatus(err instanceof SyntaxError ? 'That file is not valid JSON' : err.message, true);
    }
  });

  el('btn-theme-preview').addEventListener('click', async () => {
    if (!pack) {
      showStatus(toast, 'Choose a theme file first', true);
      return;
    }
    try {
      const data = await send(false);
      renderPlan(data.plan);
      el('btn-theme-import').disabled = data.plan.length === 0;
      setStatus(data.plan.length ? 'Nothing is written until you import.' : 'Nothing to import.');
    } catch (err) {
      setStatus(err.message, true);
    }
  });

  el('btn-theme-import').addEventListener('click', async () => {
    if (!window.confirm('Import this theme? Brand tokens and header & footer are replaced. Publish all pages afterwards.')) {
      return;
    }
    try {
      const data = await send(true);
      renderPlan(data.plan);
      setStatus('Theme imported. Reloading…');
      setTimeout(() => window.location.reload(), 1500);
    } catch (err) {
      setStatus(err.message, true);
    }
  });
}
