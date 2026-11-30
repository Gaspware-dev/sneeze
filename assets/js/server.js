import { api, showStatus, hideStatus } from './api.js';

// Settings → Server rules: edit the site's .htaccess, check whether the server reads it,
// and show the equivalent nginx / Caddy / Traefik config.

const el = (id) => document.getElementById(id);

const state = {
  rules: null,
  tab: 'nginx',
  starter: '',
  saved: '',
  bound: false,
};

const SERVER_NAMES = {
  apache: 'Apache',
  litespeed: 'LiteSpeed',
  nginx: 'nginx',
  caddy: 'Caddy',
  php: "PHP's built-in server",
  unknown: 'an unknown web server',
};

function renderList(list, items) {
  if (!list) return;
  list.innerHTML = '';
  items.forEach((text) => {
    const li = document.createElement('li');
    li.textContent = text;
    list.appendChild(li);
  });
  list.classList.toggle('hidden', items.length === 0);
}

function renderHtaccess(htaccess) {
  state.starter = htaccess.starter || '';
  state.saved = htaccess.content || '';
  el('htaccess-content').value = state.saved;
  let where = `File: ${htaccess.path}`;
  if (!htaccess.exists) where += ' (not created yet)';
  if (!htaccess.writable) where += '. Sneeze cannot write here.';
  el('htaccess-path').textContent = where;
  el('btn-htaccess-save').disabled = !htaccess.writable;
  renderList(el('htaccess-warnings'), htaccess.warnings || []);

  const select = el('htaccess-backups');
  select.innerHTML = '';
  const backups = htaccess.backups || [];
  if (!backups.length) {
    const option = document.createElement('option');
    option.value = '';
    option.textContent = 'No earlier versions';
    select.appendChild(option);
  }
  backups.forEach((backup) => {
    const option = document.createElement('option');
    option.value = backup.name;
    option.textContent = `${backup.created_at} (${backup.size} bytes)`;
    select.appendChild(option);
  });
  el('btn-htaccess-restore').disabled = backups.length === 0;
}

function renderRules(rules) {
  state.rules = rules;
  document.querySelectorAll('[data-server-tab]').forEach((tab) => {
    tab.setAttribute('aria-selected', tab.dataset.serverTab === state.tab ? 'true' : 'false');
    tab.classList.toggle('btn--primary', tab.dataset.serverTab === state.tab);
    tab.classList.toggle('btn--ghost', tab.dataset.serverTab !== state.tab);
  });
  el('server-rules-output').value = rules?.[state.tab] || '';
  const skipped = (rules?.skipped || []).map((line) => `Not translated (has conditions): ${line}`);
  renderList(el('server-skipped'), skipped);
}

function renderDetection(d) {
  const name = SERVER_NAMES[d.server] || SERVER_NAMES.unknown;
  let text;
  if (d.htaccess === 'works') {
    text = `This site runs on ${name}, and it reads .htaccess. ${d.detail}`;
  } else if (d.htaccess === 'ignored') {
    text = `This site runs on ${name}, and .htaccess has no effect here. ${d.detail}`;
  } else {
    text = `This site runs on ${name}. ${d.detail}`;
  }
  if (d.proxied) {
    text += ' Requests arrive through a proxy (for example Traefik).';
  }
  el('server-check-summary').textContent = text;
  el('server-data-warning').classList.toggle('hidden', d.data_exposed !== true);

  if (['nginx', 'caddy', 'traefik'].includes(d.recommended)) {
    state.tab = d.recommended;
    el('server-other').open = true;
    renderRules(state.rules);
  }
}

function setBusy(button, busy) {
  if (button) button.disabled = busy;
}

export async function loadServerRules() {
  if (!el('server-rules')) return;
  bindServerRules();
  const data = await api('api/server');
  renderHtaccess(data.htaccess);
  renderRules(data.rules);
  // Without a request, only say what PHP reports. "Check server" asks the server itself.
  if (!data.server.reads_htaccess) {
    renderDetection({ ...data.server, htaccess: 'unknown', detail: 'Press Check server to test whether .htaccess is read.' });
  }
}

function bindServerRules() {
  if (state.bound) return;
  state.bound = true;
  const status = el('htaccess-status');

  el('btn-server-check').addEventListener('click', async () => {
    const button = el('btn-server-check');
    setBusy(button, true);
    el('server-check-summary').textContent = 'Checking…';
    try {
      const data = await api('api/server/check', { method: 'POST', body: '{}' });
      renderDetection(data.detection);
    } catch (err) {
      el('server-check-summary').textContent = err.message;
    } finally {
      setBusy(button, false);
    }
  });

  el('btn-htaccess-save').addEventListener('click', async () => {
    const button = el('btn-htaccess-save');
    setBusy(button, true);
    hideStatus(status);
    try {
      const data = await api('api/server/htaccess', {
        method: 'PUT',
        body: JSON.stringify({ content: el('htaccess-content').value }),
      });
      renderHtaccess(data.htaccess);
      renderRules(data.rules);
      showStatus(status, 'Saved. The previous version is kept under Earlier versions. Press Check server to confirm the site still answers.');
    } catch (err) {
      showStatus(status, err.message, true);
    } finally {
      setBusy(button, false);
    }
  });

  el('btn-htaccess-starter').addEventListener('click', () => {
    const area = el('htaccess-content');
    const current = area.value.trim();
    area.value = current ? `${current}\n\n${state.starter}` : state.starter;
    area.focus();
  });

  el('btn-htaccess-restore').addEventListener('click', async () => {
    const backup = el('htaccess-backups').value;
    if (!backup) return;
    if (!window.confirm('Replace the current .htaccess with this earlier version? The current one is backed up first.')) {
      return;
    }
    hideStatus(status);
    try {
      const data = await api('api/server/htaccess/restore', {
        method: 'POST',
        body: JSON.stringify({ backup }),
      });
      renderHtaccess(data.htaccess);
      renderRules(data.rules);
      showStatus(status, 'Earlier version restored.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });

  document.querySelectorAll('[data-server-tab]').forEach((tab) => {
    tab.addEventListener('click', () => {
      state.tab = tab.dataset.serverTab;
      renderRules(state.rules);
    });
  });

  el('btn-server-copy').addEventListener('click', async () => {
    const output = el('server-rules-output');
    try {
      await navigator.clipboard.writeText(output.value);
      showStatus(status, 'Copied.');
    } catch {
      output.select();
      showStatus(status, 'Select the text and copy it with your keyboard.', true);
    }
  });
}
