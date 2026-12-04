import { CHECKPOINT_KINDS, checkpointHistory, media, openImportModal, resetPasswordUserId, revisionHistory, state, toast } from '../admin.js';
import { api, showStatus } from '../api.js';
import { bindCodeTextarea, refreshCodeEditor, setCodeValue } from '../editors.js';
import { escapeAttr, escapeHtml } from './helpers.js';
import { flattenTokens, unflattenTokens } from '../fields.js';
import { formatRevisionTime, renderHistoryList, saveDraft, withBaseHref } from './publishing.js';
import { formatUtc, renderCheckpointChanges, renderCompare } from '../history.js';
import { loadChromeEditor } from '../chrome.js';
import { loadNavigation } from '../navigation.js';
import { loadTemplates, loadTypes, openPage, renderPageAssetExcludes } from './studio.js';
import { renderColorRows, renderFonts, renderPreview, renderShape } from '../brand-info.js';
import { schedulePreview } from './shell.js';

export function revisionLabel(rev) {
  const name = rev.label ? `“${rev.label}” ` : '';
  return `${name}${formatRevisionTime(rev.created_at)}`;
}

export function syncHistoryActions(rev) {
  const actions = document.getElementById('history-actions');
  actions.hidden = false;
  const pin = document.getElementById('btn-history-pin');
  pin.textContent = rev.pinned ? 'Unpin' : 'Pin';
  pin.setAttribute('aria-pressed', rev.pinned ? 'true' : 'false');
  pin.title = rev.pinned ? 'Let the 30-version limit remove this version again' : 'Keep this version even after 30 newer ones';
  const others = revisionHistory.revisions.filter((r) => r.id !== rev.id);
  const select = document.getElementById('history-compare-with');
  select.innerHTML = others.map((r) => `<option value="${r.id}">${escapeHtml(revisionLabel(r))}</option>`).join('');
  document.getElementById('btn-history-compare').disabled = others.length === 0;
  select.disabled = others.length === 0;
}

export function patchRevision(updated) {
  const i = revisionHistory.revisions.findIndex((r) => r.id === updated.id);
  if (i >= 0) revisionHistory.revisions[i] = { ...revisionHistory.revisions[i], ...updated };
  renderHistoryList();
}

export async function setRevisionMeta(patch) {
  const id = revisionHistory.selectedId;
  if (!id) return;
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/revisions/${id}/meta`, {
      method: 'POST',
      body: JSON.stringify(patch),
    });
    patchRevision(data.revision);
    syncHistoryActions(data.revision);
    return data.revision;
  } catch (e) {
    showStatus(toast, e.message, true);
  }
  return null;
}

export async function nameSelectedRevision() {
  const rev = revisionHistory.revisions.find((r) => r.id === revisionHistory.selectedId);
  if (!rev) return;
  const label = window.prompt('Name this version (leave empty to clear)', rev.label || '');
  if (label === null) return;
  // Naming a version is how people mark one worth keeping, so pin it with its first name.
  const updated = await setRevisionMeta(label.trim() !== '' && !rev.pinned ? { label, pinned: true } : { label });
  if (updated) {
    const meta = document.getElementById('history-meta');
    meta.textContent = meta.textContent.replace(/^“[^”]*” · /, '');
    if (updated.label) meta.textContent = `“${updated.label}” · ${meta.textContent}`;
  }
}

export async function toggleSelectedPin() {
  const rev = revisionHistory.revisions.find((r) => r.id === revisionHistory.selectedId);
  if (rev) await setRevisionMeta({ pinned: !rev.pinned });
}

export function closeCompare() {
  document.getElementById('history-compare').hidden = true;
  document.getElementById('history-frame').hidden = false;
}

export async function runCompare() {
  const selected = revisionHistory.selectedId;
  const other = Number(document.getElementById('history-compare-with').value);
  if (!selected || !other) return;
  // Older on the left, newer on the right.
  const [fromId, toId] = selected < other ? [selected, other] : [other, selected];
  const diff = document.getElementById('history-compare-diff');
  document.getElementById('history-frame').hidden = true;
  document.getElementById('history-compare').hidden = false;
  diff.innerHTML = '<p class="muted">Comparing…</p>';
  const token = ++revisionHistory.loadToken;
  try {
    const [cmp, a, b] = await Promise.all([
      api(`api/pages/${revisionHistory.pageId}/revisions/${fromId}/compare/${toId}`),
      api(`api/pages/${revisionHistory.pageId}/revisions/${fromId}`),
      api(`api/pages/${revisionHistory.pageId}/revisions/${toId}`),
    ]);
    if (token !== revisionHistory.loadToken) return;
    document.getElementById('history-compare-from-label').textContent = `Older: ${revisionLabel(a.revision)}`;
    document.getElementById('history-compare-to-label').textContent = `Newer: ${revisionLabel(b.revision)}`;
    document.getElementById('history-compare-from').srcdoc = withBaseHref(a.revision.html);
    document.getElementById('history-compare-to').srcdoc = withBaseHref(b.revision.html);
    diff.innerHTML = renderCompare(cmp.compare);
  } catch (e) {
    diff.innerHTML = `<p class="contact-form__status contact-form__status--error">${escapeHtml(e.message)}</p>`;
  }
}

export function showHistoryTab(name) {
  const drafts = name === 'drafts';
  document.getElementById('history-published').hidden = drafts;
  document.getElementById('history-drafts').hidden = !drafts;
  document.getElementById('history-tab-published').setAttribute('aria-selected', drafts ? 'false' : 'true');
  document.getElementById('history-tab-drafts').setAttribute('aria-selected', drafts ? 'true' : 'false');
  if (drafts) loadCheckpoints();
}

export function renderCheckpointList() {
  const list = document.getElementById('checkpoint-list');
  if (!checkpointHistory.checkpoints.length) {
    list.innerHTML = '<li class="muted">No checkpoints yet. One is saved automatically when you edit a page that has unpublished changes.</li>';
    return;
  }
  list.innerHTML = checkpointHistory.checkpoints.map((cp) => {
    const current = cp.id === checkpointHistory.selectedId ? 'true' : 'false';
    const who = cp.created_by_name ? escapeHtml(cp.created_by_name) : 'system';
    const name = cp.label ? `<span class="history-list__name">${escapeHtml(cp.label)}</span>` : '';
    return `<li><button type="button" data-checkpoint-id="${cp.id}" aria-current="${current}">
      ${name}<span class="history-list__when">${escapeHtml(formatUtc(cp.created_at))}</span>
      <span class="history-list__meta">${who} · ${escapeHtml(CHECKPOINT_KINDS[cp.kind] || cp.kind)}</span>
    </button></li>`;
  }).join('');
}

export async function loadCheckpoints() {
  const pageId = revisionHistory.pageId;
  if (!pageId) return;
  document.getElementById('checkpoint-diff').innerHTML = '';
  document.getElementById('btn-checkpoint-restore').disabled = true;
  checkpointHistory.selectedId = null;
  try {
    const data = await api(`api/pages/${pageId}/checkpoints`);
    checkpointHistory.checkpoints = data.checkpoints || [];
    renderCheckpointList();
    document.getElementById('checkpoint-meta').textContent = checkpointHistory.checkpoints.length
      ? 'Select a checkpoint to see how it differs from the current draft.'
      : 'Nothing saved yet.';
  } catch (e) {
    document.getElementById('checkpoint-meta').textContent = e.message;
  }
}

export async function selectCheckpoint(id) {
  checkpointHistory.selectedId = id;
  renderCheckpointList();
  const meta = document.getElementById('checkpoint-meta');
  const diff = document.getElementById('checkpoint-diff');
  const restore = document.getElementById('btn-checkpoint-restore');
  restore.disabled = true;
  meta.textContent = 'Loading…';
  const token = ++checkpointHistory.loadToken;
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/checkpoints/${id}`);
    if (token !== checkpointHistory.loadToken) return;
    const cp = data.checkpoint;
    meta.textContent = `Draft as it was ${formatUtc(cp.created_at)}${cp.label ? ` (${cp.label})` : ''}. Restoring replaces the current draft; the live page is not changed.`;
    diff.innerHTML = renderCheckpointChanges(cp.changes);
    restore.disabled = false;
  } catch (e) {
    if (token !== checkpointHistory.loadToken) return;
    meta.textContent = e.message;
    diff.innerHTML = '';
  }
}

export async function saveCheckpointNow() {
  const label = window.prompt('Name this checkpoint (optional)', '');
  if (label === null) return;
  try {
    // Push any pending autosave first so the checkpoint holds what is on screen.
    if (state.dirty) await saveDraft(true);
    const data = await api(`api/pages/${revisionHistory.pageId}/checkpoints`, {
      method: 'POST',
      body: JSON.stringify({ label }),
    });
    checkpointHistory.checkpoints = data.checkpoints || [];
    renderCheckpointList();
    showStatus(toast, 'Checkpoint saved');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function restoreSelectedCheckpoint() {
  const id = checkpointHistory.selectedId;
  const cp = checkpointHistory.checkpoints.find((c) => c.id === id);
  if (!cp || !state.page || state.page.id !== revisionHistory.pageId) return;
  if (!window.confirm(`Replace the current draft with the checkpoint from ${formatUtc(cp.created_at)}? The current draft is saved as a checkpoint first.`)) return;
  clearTimeout(state.saveTimer);
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/checkpoints/${id}/restore`, { method: 'POST' });
    state.dirty = false;
    await openPage(revisionHistory.pageId);
    checkpointHistory.checkpoints = data.checkpoints || [];
    renderCheckpointList();
    document.getElementById('checkpoint-diff').innerHTML = '';
    document.getElementById('btn-checkpoint-restore').disabled = true;
    const skipped = data.skipped_blocks ? ` (${data.skipped_blocks} block${data.skipped_blocks === 1 ? '' : 's'} of a deleted type left out)` : '';
    showStatus(toast, `Draft restored${skipped}. Publish to make it live.`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export function bindHistoryExtras() {
  document.getElementById('btn-history-name').addEventListener('click', () => nameSelectedRevision());
  document.getElementById('btn-history-pin').addEventListener('click', () => toggleSelectedPin());
  document.getElementById('btn-history-compare').addEventListener('click', () => runCompare());
  document.getElementById('btn-history-compare-close').addEventListener('click', () => closeCompare());
  document.getElementById('history-tab-published').addEventListener('click', () => showHistoryTab('published'));
  document.getElementById('history-tab-drafts').addEventListener('click', () => showHistoryTab('drafts'));
  document.getElementById('checkpoint-list').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-checkpoint-id]');
    if (btn) selectCheckpoint(Number(btn.dataset.checkpointId));
  });
  document.getElementById('btn-checkpoint-save').addEventListener('click', () => saveCheckpointNow());
  document.getElementById('btn-checkpoint-restore').addEventListener('click', () => restoreSelectedCheckpoint());
}


export function pickMedia(cb, options = {}) {
  return media.pick(options).then((item) => {
    if (item && typeof cb === 'function') cb(item.path || item.url);
    return item;
  });
}

export function bindLibrary() {
  document.getElementById('btn-import-template')?.addEventListener('click', () => openImportModal());
  document.getElementById('btn-new-template')?.addEventListener('click', async () => {
    const tpl = (await api('api/templates', {
      method: 'POST',
      body: JSON.stringify({
        name: 'New template',
        slug: `template-${Date.now()}`,
        html: '<!DOCTYPE html><html><head><!-- sneeze:css --></head><body><!-- sneeze:header --><main>{{slot:content}}</main><!-- sneeze:footer --><!-- sneeze:js --></body></html>',
      }),
    })).template;
    await loadTemplates();
    renderLibrary(tpl, 'template');
  });
  document.getElementById('btn-new-block-type')?.addEventListener('click', async () => {
    const type = (await api('api/block-types', {
      method: 'POST',
      body: JSON.stringify({
        name: 'New block',
        slug: `block-${Date.now()}`,
        schema: { fields: [{ name: 'text', label: 'Text', type: 'text' }], slots: [] },
        html: '<div class="wrap">{{text}}</div>',
      }),
    })).block_type;
    await loadTypes();
    renderLibrary(type, 'block');
  });
}

export function renderLibrary(selected = null, kind = null) {
  const tList = document.getElementById('template-list');
  const bList = document.getElementById('block-type-list');
  tList.innerHTML = '';
  bList.innerHTML = '';
  state.templates.forEach((tpl) => {
    const li = document.createElement('li');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'event';
    if (kind === 'template' && selected?.id === tpl.id) {
      btn.classList.add('is-active');
      btn.setAttribute('aria-current', 'true');
    }
    btn.title = tpl.name;
    btn.innerHTML = `<div class="event__details"><h3>${escapeHtml(tpl.name)}</h3><p>${escapeHtml(tpl.slug)}</p></div>`;
    btn.addEventListener('click', () => renderLibrary(tpl, 'template'));
    li.appendChild(btn);
    tList.appendChild(li);
  });
  state.blockTypes.forEach((type) => {
    const li = document.createElement('li');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'event';
    if (kind === 'block' && selected?.id === type.id) {
      btn.classList.add('is-active');
      btn.setAttribute('aria-current', 'true');
    }
    btn.title = type.name;
    btn.innerHTML = `<div class="event__details"><h3>${escapeHtml(type.name)}</h3><p>${escapeHtml(type.category)} · ${escapeHtml(type.slug)}</p></div>`;
    btn.addEventListener('click', () => renderLibrary(type, 'block'));
    li.appendChild(btn);
    bList.appendChild(li);
  });
  const form = document.getElementById('library-form');
  const title = document.getElementById('library-title');
  if (!selected) {
    title.textContent = 'Select an item';
    form.innerHTML = '<p class="muted">Templates are page layouts. Block types are reusable pieces with a field schema, HTML, CSS and JS — all stored in the database.</p>';
    return;
  }
  title.textContent = selected.name;
  form.innerHTML = libraryForm(selected, kind);
  mountLibraryCode(form);
  form.querySelector('[data-library-duplicate]')?.addEventListener('click', async () => {
    try {
      let copy;
      if (kind === 'template') {
        copy = (await api(`api/templates/${selected.id}/duplicate`, { method: 'POST' })).template;
        await loadTemplates();
      } else {
        copy = (await api(`api/block-types/${selected.id}/duplicate`, { method: 'POST' })).block_type;
        await loadTypes();
      }
      showStatus(toast, `Duplicated as ${copy.name}`);
      const list = kind === 'template' ? state.templates : state.blockTypes;
      renderLibrary(list.find((x) => x.id === copy.id) || copy, kind);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  form.querySelector('form')?.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const payload = readLibraryForm(form, selected, kind);
      if (kind === 'template') {
        await api(`api/templates/${selected.id}`, { method: 'PUT', body: JSON.stringify(payload) });
        await loadTemplates();
      } else {
        await api(`api/block-types/${selected.id}`, { method: 'PUT', body: JSON.stringify(payload) });
        await loadTypes();
      }
      showStatus(toast, 'Library item saved');
      const list = kind === 'template' ? state.templates : state.blockTypes;
      const updated = list.find((x) => x.id === selected.id);
      renderLibrary(updated || null, updated ? kind : null);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

export function mountLibraryCode(form) {
  form.querySelectorAll('textarea[name="html"], textarea[name="css"], textarea[name="js"]').forEach((el) => {
    bindCodeTextarea(el, el.name);
  });
}

export function libraryForm(item, kind) {
  const schema = kind === 'block' ? JSON.stringify(item.schema || {}, null, 2) : '';
  return `
    <form>
      <div class="contact-form__field"><label>Name</label><input name="name" value="${escapeAttr(item.name)}"></div>
      <div class="contact-form__field"><label>Slug</label><input name="slug" value="${escapeAttr(item.slug)}"></div>
      ${kind === 'block' ? `
        <div class="contact-form__field"><label>Category</label><input name="category" value="${escapeAttr(item.category || 'content')}"></div>
        <div class="contact-form__field"><label>Icon</label><input name="icon" value="${escapeAttr(item.icon || '')}"></div>
        <div class="contact-form__field"><label>Schema JSON</label><textarea name="schema" rows="8">${escapeHtml(schema)}</textarea></div>
      ` : ''}
      <div class="contact-form__field"><label>HTML</label><textarea name="html" rows="10">${escapeHtml(item.html || '')}</textarea></div>
      <div class="contact-form__field"><label>CSS</label><textarea name="css" rows="8">${escapeHtml(item.css || '')}</textarea></div>
      <div class="contact-form__field"><label>JS</label><textarea name="js" rows="6">${escapeHtml(item.js || '')}</textarea></div>
      <div class="contact-form__actions">
        <button class="btn btn--primary" type="submit">Save</button>
        <button class="btn btn--ghost" type="button" data-library-duplicate>Duplicate</button>
      </div>
    </form>
  `;
}

export function readLibraryForm(root, item, kind) {
  const get = (name) => root.querySelector(`[name="${name}"]`)?.value ?? '';
  const payload = { ...item, name: get('name'), slug: get('slug'), html: get('html'), css: get('css'), js: get('js') };
  if (kind === 'block') {
    payload.category = get('category');
    payload.icon = get('icon');
    try {
      payload.schema = JSON.parse(get('schema') || '{}');
    } catch {
      throw new Error('Schema must be valid JSON');
    }
  }
  return payload;
}

export async function loadDesign() {
  state.design = await api('api/design');
  const box = document.getElementById('token-fields');
  if (box) {
    const flat = flattenTokens(state.design.tokens || {});
    const colorsEl = document.getElementById('design-colors');
    const shapeEl = document.getElementById('design-shape');
    const previewEl = document.getElementById('design-preview');
    const canEdit = () => state.user?.role === 'admin';
    const syncRaw = (path) => {
      const input = box.querySelector(`[data-token="${CSS.escape(path)}"]`);
      if (input) input.value = String(flat[path]);
    };
    const drawRich = () => {
      renderColorRows(colorsEl, flat, { canEdit, onChange: syncRaw, preview: previewEl });
      renderShape(shapeEl, flat, { canEdit, onChange: syncRaw, preview: previewEl });
      renderFonts(document.getElementById('design-fonts'), flat, { canEdit, onChange: (p) => { syncRaw(p); drawRich(); }, preview: previewEl });
      renderPreview(previewEl, flat);
    };
    box.innerHTML = '';
    Object.entries(flat).forEach(([path, value]) => {
      const field = document.createElement('div');
      field.className = 'contact-form__field';
      field.innerHTML = `<label>${escapeHtml(path)}</label><input data-token="${escapeAttr(path)}" value="${escapeAttr(String(value))}">`;
      field.querySelector('input').addEventListener('change', (e) => {
        flat[path] = e.target.value;
        drawRich();
      });
      box.appendChild(field);
    });
    drawRich();
    document.getElementById('btn-save-tokens').onclick = async () => {
      try {
        await api('api/design/tokens', { method: 'PUT', body: JSON.stringify({ tokens: unflattenTokens(flat) }) });
        showStatus(toast, 'Brand saved');
        schedulePreview();
      } catch (e) {
        showStatus(toast, e.message, true);
      }
    };
  }

  const chrome = state.design.chrome || { header_html: '', footer_html: '' };
  const headerEl = document.getElementById('chrome-header');
  const footerEl = document.getElementById('chrome-footer');
  setCodeValue(headerEl, chrome.header_html || '');
  setCodeValue(footerEl, chrome.footer_html || '');
  bindCodeTextarea(headerEl, 'html');
  bindCodeTextarea(footerEl, 'html');
  loadChromeEditor(chrome, {
    pickMedia,
    onSaved(saved) {
      state.design.chrome = saved;
      schedulePreview();
    },
  });

  renderAssetEditors('stylesheet-list', state.design.stylesheets, 'css', 'stylesheet');
  renderAssetEditors('script-list', state.design.scripts, 'js', 'script');
  renderPageAssetExcludes();
  const tool = state.design.toolchain || {};
  const tsEl = document.getElementById('ts-enabled');
  const twEl = document.getElementById('tw-enabled');
  const cfgEl = document.getElementById('tw-config');
  if (tsEl) tsEl.checked = tool.typescript !== false;
  if (twEl) twEl.checked = tool.tailwind !== false;
  if (cfgEl) cfgEl.value = tool.tailwind_config_ts || '';
  const engines = document.getElementById('toolchain-engines');
  if (engines) {
    const es = tool.engines?.esbuild ? 'esbuild' : 'built-in TypeScript';
    const tw = tool.engines?.tailwindcss ? 'Tailwind CLI' : 'built-in Tailwind';
    engines.textContent = `Compilers: ${es}, ${tw}.`;
  }
  loadNavigation().catch((err) => showStatus(toast, err.message, true));
}

export function renderAssetEditors(containerId, items, field, kind) {
  const el = document.getElementById(containerId);
  if (!el) return;
  el.innerHTML = '';
  if (!items || items.length === 0) {
    const empty = document.createElement('p');
    empty.className = 'muted';
    empty.textContent = kind === 'stylesheet'
      ? 'No stylesheets yet. Click Add stylesheet.'
      : 'No scripts yet. Click Add script.';
    el.appendChild(empty);
    return;
  }
  items.forEach((item) => {
    const wrap = document.createElement('div');
    wrap.className = 'contact-form__field';
    const placement = kind === 'script'
      ? `<div class="contact-form__field"><label>Placement</label>
          <select data-placement>
            <option value="footer"${(item.placement || 'footer') === 'footer' ? ' selected' : ''}>Footer</option>
            <option value="head"${item.placement === 'head' ? ' selected' : ''}>Head (runs first in footer bundle)</option>
          </select></div>`
      : '';
    wrap.innerHTML = `<label>${escapeHtml(item.name)}</label>
      <input type="text" data-name value="${escapeAttr(item.name || '')}" style="margin-bottom:0.5rem">
      <textarea class="code-textarea" rows="12" spellcheck="false">${escapeHtml(item[field] || '')}</textarea>
      ${placement}
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary btn--sm" data-save>Save</button>
        <button type="button" class="btn btn--ghost btn--sm" data-delete>Delete</button>
      </div>`;
    bindCodeTextarea(wrap.querySelector('textarea'), kind === 'stylesheet' ? 'css' : 'js');
    wrap.querySelector('[data-save]').addEventListener('click', async () => {
      const value = wrap.querySelector('textarea').value;
      const name = wrap.querySelector('[data-name]').value.trim() || item.name;
      const url = kind === 'stylesheet' ? `api/design/stylesheets/${item.id}` : `api/design/scripts/${item.id}`;
      const body = { ...item, name, [field]: value, enabled: true };
      if (kind === 'script') {
        body.placement = wrap.querySelector('[data-placement]')?.value || 'footer';
      }
      try {
        await api(url, { method: 'PUT', body: JSON.stringify(body) });
        showStatus(toast, 'Saved');
        await loadDesign();
        schedulePreview();
      } catch (e) {
        showStatus(toast, e.message, true);
      }
    });
    wrap.querySelector('[data-delete]').addEventListener('click', async () => {
      if (!window.confirm(`Delete ${item.name}?`)) return;
      const url = kind === 'stylesheet' ? `api/design/stylesheets/${item.id}` : `api/design/scripts/${item.id}`;
      try {
        await api(url, { method: 'DELETE' });
        showStatus(toast, 'Deleted');
        await loadDesign();
        schedulePreview();
      } catch (e) {
        showStatus(toast, e.message, true);
      }
    });
    el.appendChild(wrap);
    refreshCodeEditor(wrap.querySelector('textarea'));
  });
}

export function bindDesign() {
  document.getElementById('btn-save-toolchain')?.addEventListener('click', async () => {
    try {
      const data = await api('api/design/toolchain', {
        method: 'PUT',
        body: JSON.stringify({
          typescript: document.getElementById('ts-enabled').checked,
          tailwind: document.getElementById('tw-enabled').checked,
          tailwind_config_ts: document.getElementById('tw-config').value,
        }),
      });
      state.design.toolchain = data.toolchain;
      showStatus(toast, 'Toolchain saved');
      schedulePreview();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  });

  document.getElementById('btn-add-stylesheet')?.addEventListener('click', async () => {
    try {
      await api('api/design/stylesheets', {
        method: 'POST',
        body: JSON.stringify({ name: 'New stylesheet', css: '', enabled: true, sort_order: (state.design.stylesheets || []).length }),
      });
      await loadDesign();
      showStatus(toast, 'Stylesheet added');
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  });

  document.getElementById('btn-add-script')?.addEventListener('click', async () => {
    try {
      await api('api/design/scripts', {
        method: 'POST',
        body: JSON.stringify({
          name: 'New script',
          js: '',
          placement: 'footer',
          enabled: true,
          sort_order: (state.design.scripts || []).length,
        }),
      });
      await loadDesign();
      showStatus(toast, 'Script added');
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  });
}

export function bindPasswordForms() {
  const changeModal = document.getElementById('modal-change-password');
  const changeForm = document.getElementById('change-password-form');
  document.getElementById('btn-change-password').addEventListener('click', () => {
    changeForm.reset();
    changeModal.showModal();
  });
  changeForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const next = document.getElementById('changed-password').value;
    if (next !== document.getElementById('changed-password-confirm').value) {
      showStatus(toast, 'New passwords do not match', true);
      return;
    }
    try {
      await api('api/auth/password', {
        method: 'POST',
        body: JSON.stringify({
          current_password: document.getElementById('current-password').value,
          new_password: next,
        }),
      });
      changeForm.reset();
      changeModal.close();
      showStatus(toast, 'Password changed');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });

  const resetModal = document.getElementById('modal-reset-password');
  const resetForm = document.getElementById('reset-password-form');
  resetForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    const next = document.getElementById('reset-password').value;
    if (next !== document.getElementById('reset-password-confirm').value) {
      showStatus(toast, 'Passwords do not match', true);
      return;
    }
    try {
      await api(`api/users/${resetPasswordUserId}/password`, {
        method: 'POST',
        body: JSON.stringify({ password: next }),
      });
      resetForm.reset();
      resetModal.close();
      showStatus(toast, 'Password reset');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}
