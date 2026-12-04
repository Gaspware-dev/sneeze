import { MODE_KEY, SAVE_STATES, SUB_GROUPS, UNDO_LIMIT, brand, collab, dashboard, designNav, loadSettings, media, openImportModal, pagesList, redo, route, saveInfo, settingsNav, state, toast, undo } from '../admin.js';
import { activeFieldSelection, replaceActiveSelection } from '../fields.js';
import { api, apiUrl, showStatus } from '../api.js';
import { applyPluginPage, cssAttr, loadPages, openCorePanel, openPage, openPageIn, openPluginSideTab, openPluginWorkspace, pluginInsertBlock, pluginPatchBlockData, pluginRemoveBlock, pluginUpdateBlockData, pushCheckpoint, setFocusMode, syncChromeModeUi, undoCheckpoint } from './studio.js';
import { archiveOrRestorePage, bindSharePreview, deleteCurrentPage, duplicateCurrentPage, openHistory, publishPage, rollBackToSelected, saveDraft, selectRevision } from './publishing.js';
import { bindHistoryExtras, loadDesign, pickMedia, renderLibrary } from './history-library.js';
import { duplicateBlock, moveBlock, refreshPreview, removeBlock, renderWrite, selectBlock } from './canvas.js';
import { emitStudio, getPageFields, runFieldAction } from '../plugins.js';
import { flushUndoables } from '../toasts.js';
import { loadForms, loadPlugins, loadUsers, openImportSiteModal, saveFormsSettings } from './settings.js';
import { pluginWorkspaceInfo, parseRoute, writeRoute } from '../routes.js';
import { renderOutline } from './blocks.js';
import { renderPageFields } from '../page-fields.js';
import { renderPageLanguage } from '../languages.js';
import { scheduleToInput } from '../schedule.js';
import { setCodeValue } from '../editors.js';
import { toggleFocus, togglePanel } from '../panels.js';

export function canPublish() {
  return state.user?.role === 'admin' || state.user?.permissions?.['core.publish'] !== false;
}

export function isAdmin() {
  return state.user?.role === 'admin';
}

export function locate(nodes, id, parent = null) {
  for (let i = 0; i < nodes.length; i += 1) {
    if (String(nodes[i].id) === String(id)) {
      return { list: nodes, index: i, node: nodes[i], parent };
    }
    const found = locate(nodes[i].children || [], id, nodes[i]);
    if (found) return found;
  }
  return null;
}

export function findBlock(id) {
  if (!state.page) return null;
  return locate(state.page.blocks || [], id)?.node || null;
}

export function savedLabel() {
  const s = Math.round((Date.now() - saveInfo.savedAt) / 1000);
  if (s < 45) return 'Saved just now';
  if (s < 3600) return `Saved ${Math.max(1, Math.round(s / 60))} min ago`;
  return `Saved ${Math.round(s / 3600)} h ago`;
}

/** The indicator in the header: Unsaved changes, Saving…, Saved <when>, or Save failed (click to retry). */
export function setSaveState(text) {
  const node = document.getElementById('save-state');
  clearInterval(saveInfo.ticker);
  const known = SAVE_STATES[text];
  if (known) {
    node.dataset.state = known[0];
    node.textContent = known[1];
  } else if (text === 'Saved') {
    saveInfo.savedAt = Date.now();
    node.dataset.state = 'saved';
    node.textContent = savedLabel();
    saveInfo.ticker = setInterval(() => {
      if (node.dataset.state === 'saved') node.textContent = savedLabel();
    }, 30000);
  } else {
    node.dataset.state = 'idle';
    node.textContent = text;
  }
  node.disabled = node.dataset.state !== 'error';
}

/** Wait for a save in flight, then save what is left. Resolves true when nothing is unsaved. */
export async function flushSave() {
  clearTimeout(state.saveTimer);
  for (let i = 0; i < 100 && state.saving; i += 1) {
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  if (state.dirty) await saveDraft(true);
  return !state.dirty && !state.saving;
}

/** Ask the browser to confirm before the tab closes or navigates away with unsaved or in-flight edits. */
export function bindSaveGuard() {
  window.addEventListener('beforeunload', (event) => {
    if (!state.page || (!state.dirty && !state.saving)) return;
    event.preventDefault();
    event.returnValue = '';
  });
  // Saving is debounced; a hidden tab (switching away, closing on mobile) may never fire beforeunload.
  document.addEventListener('visibilitychange', () => {
    if (document.hidden && state.dirty && !state.saving) saveDraft(true);
  });
  window.addEventListener('online', () => {
    if (state.dirty && !state.saving) saveDraft(true);
  });
  document.getElementById('save-state').addEventListener('click', () => {
    if (state.dirty) saveDraft(false);
  });
}

export function isHomePage(page) {
  return page?.slug === 'index';
}

export function isArchivedPage(page) {
  return !!page?.archived_at;
}

export function pageStatusLabel(page) {
  if (isArchivedPage(page)) return 'Archived';
  return page?.status === 'published' ? 'Published' : 'Draft';
}

export function syncPageActions() {
  const page = state.page;
  const archiveBtn = document.getElementById('btn-archive-page');
  const deleteBtn = document.getElementById('btn-delete-page');
  const publishBtn = document.getElementById('btn-publish');
  const home = isHomePage(page);
  const archived = isArchivedPage(page);
  archiveBtn.textContent = archived ? 'Restore' : 'Archive';
  archiveBtn.disabled = !page || home;
  deleteBtn.disabled = !page || home;
  document.getElementById('btn-duplicate-page').disabled = !page;
  publishBtn.disabled = archived || collab.publishBlocked() || !canPublish();
  const isGlobal = page?.kind === 'global';
  publishBtn.textContent = isGlobal ? 'Update pages' : 'Publish';
  publishBtn.title = isGlobal ? 'Republish every published page that uses this section' : collab.publishHint();
  if (isGlobal) {
    archiveBtn.disabled = true;
    deleteBtn.disabled = true;
    document.getElementById('btn-duplicate-page').disabled = true;
  }
  const historyBtn = document.getElementById('btn-history');
  historyBtn.disabled = !page || archived || isGlobal;
  document.getElementById('btn-share-preview').disabled = !page || archived || isGlobal || !page.id;
  historyBtn.title = archived ? 'Restore this page to browse its publish history' : 'Browse published versions of this page and roll back';
  const homeTitle = 'The home page cannot be archived or deleted';
  archiveBtn.title = home ? homeTitle : (archived ? 'Restore this page as a draft' : 'Archive this page and remove its live HTML file');
  deleteBtn.title = home ? homeTitle : 'Move this page to the trash';
}

/**
 * `preview: false` is for edits made inside the canvas itself: the iframe already shows them,
 * and reloading it mid-typing would destroy the focused field and drop everything after the first pause.
 */
export function markDirty({ preview = true } = {}) {
  recordUndo();
  state.dirty = true;
  state.rev = (state.rev || 0) + 1;
  setSaveState('Unsaved');
  if (preview) schedulePreview();
  scheduleSave();
}

export function schedulePreview() {
  clearTimeout(state.previewTimer);
  state.previewTimer = setTimeout(refreshPreview, 280);
}

export function scheduleSave() {
  clearTimeout(state.saveTimer);
  state.saveTimer = setTimeout(() => saveDraft(true), 1200);
}

export function syncFrameFlags() {
  document.getElementById('preview-frame')?.contentWindow?.postMessage(
    { type: 'sneeze:flags', mode: state.mode, guides: !!state.guides },
    '*',
  );
}

/** Simple (guided) or Pro (raw values, code). Role sets the default; the user's last choice wins. */
export function initMode(proAllowedForEditors) {
  const canPro = isAdmin() || proAllowedForEditors;
  let mode = isAdmin() ? 'pro' : 'simple';
  try {
    const saved = localStorage.getItem(`${MODE_KEY}:${state.user?.id}`);
    if (saved === 'simple' || saved === 'pro') mode = saved;
  } catch {
    /* storage can be unavailable */
  }
  document.getElementById('mode-switch').classList.toggle('hidden', !canPro);
  setMode(canPro ? mode : 'simple', false);
  document.getElementById('mode-switch').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-mode]');
    if (btn) setMode(btn.dataset.mode, true);
  });
}

export function setMode(mode, persist) {
  state.mode = mode;
  document.body.dataset.mode = mode;
  document.querySelectorAll('#mode-switch [data-mode]').forEach((b) => {
    const on = b.dataset.mode === mode;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-pressed', on ? 'true' : 'false');
  });
  if (mode === 'simple') {
    const code = document.querySelector('#side-tabs [data-tab="code"]');
    if (code?.classList.contains('is-active')) document.querySelector('#side-tabs [data-tab="write"]')?.click();
  }
  syncFrameFlags();
  emitStudio('mode', mode);
  if (!persist) return;
  try {
    localStorage.setItem(`${MODE_KEY}:${state.user?.id}`, mode);
  } catch {
    /* storage can be unavailable */
  }
}

export function bindShell() {
  const navKey = 'sneeze-nav-collapsed';
  const setNavCollapsed = (collapsed, persist) => {
    document.body.classList.toggle('nav-collapsed', collapsed);
    const toggle = document.getElementById('btn-nav-toggle');
    if (toggle) {
      toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      toggle.setAttribute('aria-label', collapsed ? 'Show navigation' : 'Hide navigation');
    }
    if (!persist) return;
    try {
      localStorage.setItem(navKey, collapsed ? '1' : '0');
    } catch {
      /* storage can be unavailable */
    }
  };
  let stored = null;
  try {
    stored = localStorage.getItem(navKey);
  } catch {
    stored = null;
  }
  const startCollapsed = stored === '1' || (stored !== '0' && window.matchMedia('(max-width: 1100px)').matches);
  setNavCollapsed(startCollapsed, false);
  document.getElementById('nav-scrim')?.addEventListener('click', () => setNavCollapsed(true, true));
  document.getElementById('btn-nav-toggle').addEventListener('click', () => {
    setNavCollapsed(!document.body.classList.contains('nav-collapsed'), true);
  });

  document.getElementById('btn-logout').addEventListener('click', async () => {
    if (!(await flushSave()) && !window.confirm('Your latest changes could not be saved. Sign out anyway?')) return;
    await api('api/auth/logout', { method: 'POST' });
    window.location.href = apiUrl('login');
  });

  document.getElementById('workspace-nav').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-workspace]');
    if (!btn) return;
    switchWorkspace(btn.dataset.workspace, btn.dataset.sub || null);
  });
  window.addEventListener('popstate', () => {
    applyRoute(parseRoute(window.location.pathname, window.location.search), false).catch((error) => showStatus(toast, error.message, true));
  });

  document.getElementById('page-select').addEventListener('change', (e) => {
    openPage(Number(e.target.value));
  });

  document.getElementById('btn-new-page').addEventListener('click', () => {
    document.getElementById('modal-new-page').showModal();
  });
  document.getElementById('btn-duplicate-page').addEventListener('click', () => duplicateCurrentPage());
  document.getElementById('btn-archive-page').addEventListener('click', () => archiveOrRestorePage());
  document.getElementById('btn-history').addEventListener('click', () => openHistory());
  bindSharePreview();
  document.getElementById('btn-history-restore').addEventListener('click', () => rollBackToSelected());
  bindHistoryExtras();
  document.getElementById('history-list').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-revision-id]');
    if (btn) selectRevision(Number(btn.dataset.revisionId));
  });
  document.getElementById('btn-delete-page').addEventListener('click', () => deleteCurrentPage());
  document.getElementById('btn-import-html')?.addEventListener('click', () => openImportModal());
  document.getElementById('btn-import-site')?.addEventListener('click', () => openImportSiteModal());

  document.getElementById('new-page-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    await flushUndoables(); // a page deleted a moment ago must be gone before its address is reused
    const page = (await api('api/pages', {
      method: 'POST',
      body: JSON.stringify({
        title: document.getElementById('new-page-title').value,
        slug: document.getElementById('new-page-slug').value,
        template_id: state.templates[0]?.id,
      }),
    })).page;
    document.getElementById('modal-new-page').close();
    await loadPages();
    await openPage(page.id);
  });

  document.getElementById('btn-save-draft').addEventListener('click', () => saveDraft(false));
  document.getElementById('btn-publish').addEventListener('click', publishPage);
  document.getElementById('forms-filter').addEventListener('change', loadForms);
  document.getElementById('forms-settings-form').addEventListener('submit', saveFormsSettings);

  document.querySelectorAll('[data-close-modal]').forEach((btn) => {
    btn.addEventListener('click', () => btn.closest('dialog')?.close());
  });
  // Name every dialog after its heading so screen readers announce it when it opens.
  document.querySelectorAll('dialog.contact-modal').forEach((dialog, i) => {
    const title = dialog.querySelector('.contact-modal__title');
    if (!title || dialog.hasAttribute('aria-labelledby') || dialog.hasAttribute('aria-label')) return;
    if (!title.id) title.id = `${dialog.id || `modal-${i}`}-title`;
    dialog.setAttribute('aria-labelledby', title.id);
  });
}

/** Reflect the open panel (and page) in the address bar. */
export function syncRoute() {
  writeRoute({ workspace: route.workspace, sub: route.sub, slug: state.page?.slug, params: route.params }, route.replace);
}

/** Open the panel an address names; unknown or not-allowed panels fall back to the studio. */
export async function applyRoute(target, push) {
  let workspace = target?.workspace || 'studio';
  const nav = document.querySelector(`#workspace-nav [data-workspace="${cssAttr(workspace)}"]`);
  if (!nav || nav.closest('.hidden')) workspace = 'studio';
  if (workspace === 'studio' || !state.page) {
    const page = state.pages.find((p) => p.slug === target?.slug)
      || state.pages.find((p) => !p.archived_at)
      || state.pages[0];
    if (page && page.id !== state.page?.id) await openPage(page.id, { silent: !push });
  }
  const isPlugin = !!pluginWorkspaceInfo(workspace);
  switchWorkspace(workspace, ['settings', 'design'].includes(workspace) ? (target?.sub || null) : null, { push, params: isPlugin ? (target?.params || {}) : undefined });
}

/**
 * params: the parameters a plugin workspace was opened with (sneeze.studio.openWorkspace(id, {params}) or the
 * query of a studio link). When given, the plugin hears it as sneeze.studio.on("route") with {name, params}.
 */
export function switchWorkspace(name, sub = null, { push = true, params } = {}) {
  const groups = SUB_GROUPS[name];
  if (name === 'settings' && (sub === 'activity' || sub === 'updates')) sub = 'backup';
  const group = groups ? (groups.includes(sub) ? sub : groups[0]) : null;
  route.workspace = name;
  route.sub = group;
  route.params = params;
  document.body.dataset.workspace = name;
  document.querySelectorAll('.studio-workspaces__btn').forEach((b) => {
    const subOk = !group || b.dataset.workspace !== name || !b.dataset.sub || b.dataset.sub === group || b.dataset.navParent === name;
    b.classList.toggle('is-active', b.dataset.workspace === name && subOk && !(b.dataset.navParent === name && group));
    if (b.dataset.navParent === name) b.classList.add('is-parent-active');
    else if (b.dataset.navParent) b.classList.remove('is-parent-active');
    if (b.classList.contains('is-active')) b.setAttribute('aria-current', 'page');
    else b.removeAttribute('aria-current');
  });
  document.querySelectorAll('.workspace').forEach((el) => {
    el.classList.toggle('is-active', el.id === `workspace-${name}`);
  });
  if (group) {
    document.querySelectorAll(`#workspace-${name} [data-settings-group]`).forEach((el) => {
      el.classList.toggle('hidden', el.dataset.settingsGroup !== group);
    });
  }
  if (name === 'settings') settingsNav.refresh();
  if (name === 'design') designNav.refresh();
  if (push || route.replace) syncRoute();
  route.replace = false;
  const plugin = params !== undefined ? pluginWorkspaceInfo(name) : null;
  if (plugin) emitStudio('route', { name: plugin.id, workspace: plugin.id, plugin_id: plugin.pluginId, params: { ...params } });
  if (name === 'library') renderLibrary();
  if (name === 'design') loadDesign();
  if (name === 'dashboard') dashboard.load();
  if (name === 'all-pages') pagesList.render();
  if (name === 'media') media.load();
  if (name === 'forms') loadForms();
  if (name === 'users') loadUsers();
  if (name === 'plugins') loadPlugins();
  if (name === 'settings') loadSettings();
  if (name === 'studio') brand.load().catch(() => {});
  if (name === 'studio') setTimeout(() => state.codeEditor?.refresh(), 50);
}

export function pluginHost() {
  return {
    isAdmin: isAdmin(),
    currentUser: () => (state.user
      ? { id: state.user.id, username: state.user.username, role: state.user.role, display_name: state.user.display_name || state.user.username }
      : null),
    can: (permission) => state.user?.role === 'admin' || state.user?.permissions?.[String(permission)] === true,
    getState: () => ({
      page: state.page,
      selectedId: state.selectedId,
      templates: state.templates,
      blockTypes: state.blockTypes,
    }),
    applyPage: (partial, options) => applyPluginPage(partial, options),
    insertBlock: (spec, options) => pluginInsertBlock(spec, options),
    updateBlockData: (id, data, options) => pluginUpdateBlockData(id, data, options),
    patchBlockData: (id, partial, options) => pluginPatchBlockData(id, partial, options),
    removeBlock: (id, options) => pluginRemoveBlock(id, options),
    selectBlock: (id) => selectBlock(id),
    openPage: (id, options) => openPageIn(id, options || {}),
    openComments: (id) => openCorePanel(id, 'comments'),
    openReview: (id) => openCorePanel(id, 'comments'),
    openHistory: (id) => openCorePanel(id, 'history'),
    setFocusMode: (on) => setFocusMode(on),
    isFocusMode: () => document.body.classList.contains('studio-focus'),
    openSideTab: (name) => openPluginSideTab(name),
    openWorkspace: (name, params) => openPluginWorkspace(name, params),
    workspaceParams: () => ({ ...(route.params || {}) }),
    pushCheckpoint: () => pushCheckpoint(),
    undoCheckpoint: () => undoCheckpoint(),
    notify: (message, isError) => showStatus(toast, message, !!isError),
    pickMedia: (options) => media.pick(options || {}),
    uploadMedia: (files, options) => media.upload(files, options || {}),
    getSelection: () => {
      const sel = activeFieldSelection();
      return sel ? { blockId: state.selectedId, ...sel } : null;
    },
    replaceSelection: (text, options) => {
      if (options?.checkpoint !== false) pushCheckpoint();
      return replaceActiveSelection(text);
    },
    setPageField: (pluginId, key, value) => setPageMetaValue(pluginId, key, value),
    pluginsMounted: () => renderPageFieldsUi(),
  };
}

export function setPageMetaValue(pluginId, key, value, rerender = true) {
  if (!state.page) return false;
  const meta = state.page.meta && typeof state.page.meta === 'object' ? state.page.meta : {};
  state.page.meta = { ...meta, [pluginId]: { ...(meta[pluginId] || {}), [key]: value } };
  markDirty();
  if (rerender) renderPageFieldsUi();
  return true;
}

export function renderPageFieldsUi() {
  renderPageFields(
    document.getElementById('page-plugin-fields'),
    getPageFields(),
    state.page,
    (pluginId, key, value) => setPageMetaValue(pluginId, key, value, false),
    { pickMedia: (cb) => pickMedia(cb) }
  );
}

export async function onFieldAction(action, field, button) {
  const node = findBlock(state.selectedId);
  if (!node) return;
  const selection = activeFieldSelection();
  const value = node.data?.[field.name] ?? '';
  const context = {
    blockId: node.id,
    blockType: node.block_type?.slug || '',
    field: { name: field.name, label: field.label || field.name, type: field.type || 'text' },
    value,
    selection: selection && selection.field === field.name ? selection : null,
    page: { id: state.page?.id, title: state.page?.title, slug: state.page?.slug },
  };
  button.disabled = true;
  try {
    const result = await runFieldAction(action, context);
    if (typeof result === 'string') {
      if (context.selection) replaceActiveSelection(result);
      else pluginPatchBlockData(node.id, { [field.name]: result });
    }
  } catch (error) {
    showStatus(toast, error.message || 'Action failed', true);
  } finally {
    button.disabled = false;
  }
}

export function syncDraftForm() {
  if (!state.page) return;
  document.getElementById('page-title').value = state.page.title || '';
  document.getElementById('page-slug').value = state.page.slug || '';
  document.getElementById('page-seo').value = state.page.seo_description || '';
  syncSocialForm();
  document.getElementById('page-header-mode').value = state.page.header_mode || 'inherit';
  document.getElementById('page-footer-mode').value = state.page.footer_mode || 'inherit';
  setCodeValue(document.getElementById('page-header-html'), state.page.header_html || '');
  setCodeValue(document.getElementById('page-footer-html'), state.page.footer_html || '');
  syncChromeModeUi();
  renderPageFieldsUi();
}

export function syncLanguageForm() {
  if (!state.page) return;
  renderPageLanguage(state.page, state.pages, {
    onChange: () => markDirty(),
    onTranslate: (lang) => translateCurrentPage(lang),
  });
}

export async function translateCurrentPage(lang) {
  if (!state.page) return;
  try {
    if (state.dirty) await saveDraft(true);
    const copy = (await api(`api/pages/${state.page.id}/translate`, {
      method: 'POST',
      body: JSON.stringify({ lang }),
    })).page;
    await loadPages();
    await openPage(copy.id);
    showStatus(toast, 'Translation created as a draft copy. Translate its text, then publish.');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export function syncSocialForm() {
  syncLanguageForm();
  document.getElementById('page-og-title').value = state.page.og_title || '';
  document.getElementById('page-og-image').value = state.page.og_image || '';
  document.getElementById('page-og-image-alt').value = state.page.og_image_alt || '';
  document.getElementById('page-canonical').value = state.page.canonical_url || '';
  document.getElementById('page-schema').value = state.page.schema_json || '';
  document.getElementById('page-noindex').checked = !!state.page.noindex;
  document.getElementById('page-publish-at').value = scheduleToInput(state.page.publish_at);
  document.getElementById('page-unpublish-at').value = scheduleToInput(state.page.unpublish_at);
}

export function snapPage() {
  try {
    return JSON.stringify(state.page);
  } catch {
    return '';
  }
}

/** Fresh history for a newly opened page. */
export function resetUndo() {
  clearTimeout(state.undoTimer);
  state.undoStack = [];
  state.redoStack = [];
  state.undoOpen = false;
  state.baseline = snapPage();
  syncUndoButtons();
}

/** Called after every edit. Edits within 700 ms (typing) share one undo step. */
export function recordUndo() {
  if (state.undoApplying || !state.page) return;
  if (!state.undoOpen) {
    if (state.baseline) state.undoStack.push(state.baseline);
    if (state.undoStack.length > UNDO_LIMIT) state.undoStack.shift();
    state.redoStack = [];
    state.undoOpen = true;
  }
  clearTimeout(state.undoTimer);
  state.undoTimer = setTimeout(() => {
    state.baseline = snapPage();
    state.undoOpen = false;
    syncUndoButtons();
  }, 700);
  syncUndoButtons();
}

export function syncUndoButtons() {
  const undo = document.getElementById('btn-undo');
  const redo = document.getElementById('btn-redo');
  if (undo) undo.disabled = !state.undoStack.length;
  if (redo) redo.disabled = !state.redoStack.length;
}

export function stepHistory(from, to) {
  const target = from.pop();
  if (!target || !state.page) return;
  clearTimeout(state.undoTimer);
  to.push(snapPage());
  const page = JSON.parse(target);
  page.id = state.page.id;
  state.undoApplying = true;
  state.page = page;
  if (!findBlock(state.selectedId)) state.selectedId = state.page.blocks?.[0]?.id ?? null;
  syncDraftForm();
  renderOutline();
  renderWrite();
  markDirty();
  state.undoApplying = false;
  state.baseline = target;
  state.undoOpen = false;
  syncUndoButtons();
  refreshPreview();
}

/**
 * Keyboard shortcuts. `editing` is true when the key was typed in a text field, where
 * the browser's own undo and delete must win.
 */
export function handleShortcut(e, editing) {
  const mod = e.ctrlKey || e.metaKey;
  const key = String(e.key || '').toLowerCase();
  if (mod && key === 's') {
    saveDraft(false);
    return true;
  }
  if (editing) return false;
  if (mod && key === 'z') {
    (e.shiftKey ? redo : undo)();
    return true;
  }
  if (mod && key === 'y') {
    redo();
    return true;
  }
  if (mod && key === 'd' && state.selectedId) {
    duplicateBlock(state.selectedId);
    return true;
  }
  if (e.altKey && (key === 'arrowup' || key === 'arrowdown') && state.selectedId) {
    moveBlock(state.selectedId, key === 'arrowup' ? -1 : 1);
    return true;
  }
  if (key === 'delete' && state.selectedId && state.page) {
    removeBlock(state.selectedId);
    return true;
  }
  if (!mod && !e.altKey && key === '[') {
    togglePanel('left');
    return true;
  }
  if (!mod && !e.altKey && key === ']') {
    togglePanel('right');
    return true;
  }
  if (!mod && !e.altKey && key === '\\') {
    toggleFocus();
    return true;
  }
  if (e.altKey && key === 'm') {
    const next = state.mode === 'pro' ? 'simple' : 'pro';
    if (!document.getElementById('mode-switch').classList.contains('hidden')) setMode(next, true);
    return true;
  }
  return false;
}
