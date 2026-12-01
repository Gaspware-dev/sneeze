import { api, apiUrl, showStatus, hideStatus } from './api.js';

// Settings → Redirects: list, add, edit, delete, and CSV import/export.

const el = (id) => document.getElementById(id);
const state = { bound: false, rows: [] };

const SOURCES = { manual: 'You', rename: 'Page rename', import: 'CSV import' };

function describe(row) {
  return row.status === 410 ? 'Gone' : row.to_url;
}

function render(data, status) {
  state.rows = data.redirects || [];
  const body = el('redirects-body');
  body.innerHTML = '';
  state.rows.forEach((row) => {
    const tr = document.createElement('tr');
    [row.from_path, describe(row), String(row.status), SOURCES[row.source] || row.source].forEach((text) => {
      const td = document.createElement('td');
      td.textContent = text;
      tr.appendChild(td);
    });
    const actions = document.createElement('td');
    const edit = document.createElement('button');
    edit.type = 'button';
    edit.className = 'btn btn--ghost btn--sm';
    edit.textContent = 'Edit';
    edit.addEventListener('click', () => {
      el('redirect-from').value = row.from_path;
      el('redirect-to').value = row.to_url;
      el('redirect-status').value = String(row.status);
      el('redirect-form').dataset.editing = String(row.id);
      el('btn-redirect-add').textContent = 'Save';
      el('redirect-from').focus();
    });
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn--ghost btn--sm';
    del.textContent = 'Delete';
    del.addEventListener('click', () => remove(row));
    actions.append(edit, ' ', del);
    tr.appendChild(actions);
    body.appendChild(tr);
  });
  el('redirects-table').classList.toggle('hidden', state.rows.length === 0);
  el('redirects-empty').classList.toggle('hidden', state.rows.length > 0);

  const sync = data.sync || {};
  if (status) {
    showStatus(el('redirects-status'), status, false);
  } else if (sync.message) {
    showStatus(el('redirects-status'), sync.message, true);
  } else {
    hideStatus(el('redirects-status'));
  }
  if (status && sync.message) {
    showStatus(el('redirects-status'), `${status} ${sync.message}`, true);
  }
}

function renderReport(report) {
  const list = el('redirects-report');
  list.innerHTML = '';
  (report?.skipped || []).forEach((item) => {
    const li = document.createElement('li');
    li.textContent = `Line ${item.line} skipped: ${item.reason}`;
    list.appendChild(li);
  });
  list.classList.toggle('hidden', !list.children.length);
}

function resetForm() {
  el('redirect-form').reset();
  delete el('redirect-form').dataset.editing;
  el('btn-redirect-add').textContent = 'Add';
}

async function remove(row) {
  if (!window.confirm(`Delete the redirect from ${row.from_path}?`)) return;
  try {
    render(await api(`api/redirects/${row.id}`, { method: 'DELETE' }), 'Redirect deleted.');
    renderReport(null);
  } catch (err) {
    showStatus(el('redirects-status'), err.message, true);
  }
}

export async function loadRedirects() {
  if (!el('redirects')) return;
  bind();
  render(await api('api/redirects'));
}

function bind() {
  if (state.bound) return;
  state.bound = true;
  el('redirects-export').href = apiUrl('api/redirects/export');

  el('redirect-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const form = el('redirect-form');
    const editing = form.dataset.editing;
    const payload = JSON.stringify({
      from: el('redirect-from').value,
      to: el('redirect-to').value,
      status: Number(el('redirect-status').value),
    });
    try {
      const data = await api(editing ? `api/redirects/${editing}` : 'api/redirects', {
        method: editing ? 'PUT' : 'POST',
        body: payload,
      });
      resetForm();
      renderReport(null);
      render(data, editing ? 'Redirect saved.' : 'Redirect added.');
    } catch (err) {
      showStatus(el('redirects-status'), err.message, true);
    }
  });

  el('redirects-file').addEventListener('change', async (event) => {
    const file = event.target.files?.[0];
    event.target.value = '';
    if (!file) return;
    try {
      const data = await api('api/redirects/import', {
        method: 'POST',
        body: JSON.stringify({ csv: await file.text() }),
      });
      const r = data.import;
      render(data, `Imported: ${r.added} added, ${r.updated} replaced, ${r.skipped.length} skipped.`);
      renderReport(r);
    } catch (err) {
      showStatus(el('redirects-status'), err.message, true);
    }
  });
}
