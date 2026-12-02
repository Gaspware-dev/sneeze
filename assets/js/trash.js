import { api, showStatus } from './api.js';

// Trash and Find & replace, two admin tools opened from the Pages and Media headers.

const el = (id) => document.getElementById(id);
const escapeHtml = (v) => String(v ?? '').replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;');

function ago(stamp) {
  const t = new Date(`${stamp.replace(' ', 'T')}Z`).getTime();
  const days = Math.floor((Date.now() - t) / 86400000);
  if (days <= 0) return 'today';
  return days === 1 ? 'yesterday' : `${days} days ago`;
}

export function bindTrash(toast, { onRestored } = {}) {
  const modal = el('modal-trash');
  const list = el('trash-list');
  if (!modal || !list) return;

  async function load() {
    const data = await api('api/trash');
    el('trash-days').textContent = String(data.days);
    list.innerHTML = '';
    el('trash-empty-note').classList.toggle('hidden', data.items.length > 0);
    el('trash-empty').classList.toggle('hidden', data.items.length === 0);
    data.items.forEach((item) => {
      const row = document.createElement('div');
      row.className = 'trash-row';
      row.innerHTML = `<div><strong>${escapeHtml(item.title)}</strong> <span class="muted">${item.type === 'page' ? 'Page' : 'Media'} ${escapeHtml(item.detail)} · deleted ${ago(item.deleted_at)} · ${item.days_left} day${item.days_left === 1 ? '' : 's'} left</span></div>`;
      const actions = document.createElement('div');
      const restore = document.createElement('button');
      restore.type = 'button';
      restore.className = 'btn btn--primary btn--sm';
      restore.textContent = 'Restore';
      restore.addEventListener('click', async () => {
        try {
          const res = await api(`api/trash/${item.id}/restore`, { method: 'POST' });
          showStatus(toast, item.type === 'page' ? `Restored as a draft: ${res.page.title}` : 'File restored');
          await load();
          onRestored?.(res);
        } catch (err) {
          showStatus(toast, err.message, true);
        }
      });
      const purge = document.createElement('button');
      purge.type = 'button';
      purge.className = 'btn btn--ghost btn--sm';
      purge.textContent = 'Delete forever';
      purge.addEventListener('click', async () => {
        if (!window.confirm(`Delete "${item.title}" for good? This cannot be undone.`)) return;
        try {
          await api(`api/trash/${item.id}`, { method: 'DELETE' });
          await load();
        } catch (err) {
          showStatus(toast, err.message, true);
        }
      });
      actions.append(restore, purge);
      row.appendChild(actions);
      list.appendChild(row);
    });
  }

  document.querySelectorAll('[data-open-trash]').forEach((btn) => {
    btn.addEventListener('click', async () => {
      try {
        await load();
        modal.showModal();
      } catch (err) {
        showStatus(toast, err.message, true);
      }
    });
  });
  el('trash-empty').addEventListener('click', async () => {
    if (!window.confirm('Empty the trash? Everything in it is deleted for good.')) return;
    try {
      await api('api/trash', { method: 'DELETE' });
      await load();
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

export function bindFindReplace(toast, { onReplaced } = {}) {
  const modal = el('modal-find');
  const form = el('find-form');
  if (!modal || !form) return;
  let hits = [];

  const options = () => ({
    needle: el('find-needle').value,
    case: el('find-case').checked,
    whole: el('find-whole').checked,
    scope: el('find-scope').value,
  });

  function selectedKeys() {
    return [...el('find-results').querySelectorAll('input[type="checkbox"]:checked')].map((c) => c.value);
  }

  function updateButton() {
    const n = selectedKeys().length;
    const button = el('find-replace-go');
    button.disabled = n === 0;
    button.textContent = n === 0 ? 'Replace' : `Replace in ${n} place${n === 1 ? '' : 's'}`;
  }

  document.querySelectorAll('[data-open-find]').forEach((btn) => {
    btn.addEventListener('click', () => modal.showModal());
  });

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = el('find-status');
    try {
      const res = await api('api/find', { method: 'POST', body: JSON.stringify(options()) });
      hits = res.hits;
      const box = el('find-results');
      box.innerHTML = '';
      hits.forEach((hit) => {
        const row = document.createElement('label');
        row.className = 'find-row';
        row.innerHTML = `<input type="checkbox" checked value="${escapeHtml(hit.key)}"> <span><strong>${escapeHtml(hit.page_title)}</strong>${hit.page_kind === 'global' ? ' (global section)' : ''} <span class="muted">${escapeHtml(hit.where)}${hit.count > 1 ? ` · ${hit.count} matches` : ''}</span><br><span class="find-snippet">${escapeHtml(hit.snippet)}</span></span>`;
        box.appendChild(row);
      });
      box.querySelectorAll('input').forEach((c) => c.addEventListener('change', updateButton));
      showStatus(status, res.total === 0 ? 'No matches.' : `${res.total} match${res.total === 1 ? '' : 'es'} on ${res.pages} page${res.pages === 1 ? '' : 's'}${res.truncated ? `. Showing the first ${hits.length}; replace works on all of them if none is unticked.` : '.'}`);
      el('find-replace-box').classList.toggle('hidden', res.total === 0);
      updateButton();
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });

  el('find-replace-go').addEventListener('click', async () => {
    const keys = selectedKeys();
    const all = keys.length === hits.length;
    if (!window.confirm(`Replace "${el('find-needle').value}" with "${el('find-with').value}" in ${keys.length} place${keys.length === 1 ? '' : 's'}? Drafts change now; the live site changes when you publish. Each page gets a checkpoint first.`)) return;
    try {
      const res = await api('api/replace', {
        method: 'POST',
        body: JSON.stringify({ ...options(), replacement: el('find-with').value, only: all ? [] : keys }),
      });
      showStatus(toast, `Replaced ${res.replaced} in ${res.pages} page${res.pages === 1 ? '' : 's'}. Publish to put it on the site.`);
      el('find-results').innerHTML = '';
      el('find-replace-box').classList.add('hidden');
      modal.close();
      onReplaced?.();
    } catch (err) {
      showStatus(el('find-status'), err.message, true);
    }
  });
}
