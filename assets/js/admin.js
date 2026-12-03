import { api, setCsrf, showStatus, hideStatus, apiUrl, appUrl } from './api.js';
import { toast as pushToast, undoable, flushUndoables } from './toasts.js';
import { createNotifications } from './notifications.js';
import { defaultData, renderFields, flattenTokens, unflattenTokens, activeFieldSelection, replaceActiveSelection } from './fields.js';
import { emitStudio, mountPlugins, getPageFields, getFieldActions, runFieldAction } from './plugins.js';
import { renderPageFields } from './page-fields.js';
import { bindGitHubUpdates, loadGitHubUpdates } from './updates.js';
import { renderDesign, renderBlockSettings } from './inspector.js';
import { renderColorRows, renderFonts, renderPreview, renderShape } from './brand-info.js';
import { bindPanels, togglePanel, toggleFocus } from './panels.js';
import { bindDrawerTabs, createBrand, showDrawer } from './drawer.js';
import {
  GLOBAL_SLUG, isGlobalRef, refKey, renderGlobalList, renderGlobalPanel, renderMakeGlobal,
  bindGlobalBanner, showGlobalBanner,
} from './globals.js';
import { createCollab } from './collab.js';
import { bindPalette, bindPluginShortcuts } from './palette.js';
import { bindShortcutSheet, openShortcuts } from './shortcuts.js';
import { bindAppearance, cycleChoice } from './appearance.js';
import { loadNavigation } from './navigation.js';
import { loadChromeEditor } from './chrome.js';
import { bindBackups, loadBackups } from './backup.js';
import { bindTrash, bindFindReplace } from './trash.js';
import { askBeforeRemoving } from './removal.js';
import { loadSystem } from './system.js';
import { bindActivity, loadActivity } from './activity.js';
import { bindSecurity } from './security.js';
import { bindProfile } from './profile.js';
import { bindTheme, loadStarters } from './theme.js';
import { bindSchedule, loadSchedule, scheduleToInput, inputToSchedule } from './schedule.js';
import { parseRoute, writeRoute } from './routes.js';
import { bindSiteRollback, loadSiteRollback, renderCheckpointChanges, renderCompare, formatUtc } from './history.js';
import { loadSiteFiles } from './site-files.js';
import { createMediaManager } from './media.js';
import { createPagesList } from './pages-list.js';
import { createDashboard } from './dashboard.js';
import { createTour } from './tour.js';
import { emptyState } from './empty.js';
import { serializeBlocks, parseClip, inflateBlocks } from './blockclip.js';
import { bindSiteTexts, loadSiteTexts } from './site-texts.js';
import { bindSiteDetails, loadSiteDetails } from './site-details.js';
import { bindSiteTools, loadSiteTools } from './site-tools.js';
import { bindExternalLinks, loadExternalLinks } from './external-links.js';
import { bindFonts, loadFonts } from './fonts.js';
import { bindLanguagesSettings, loadLanguages, pageLabel, renderPageLanguage } from './languages.js';
import { loadServerRules } from './server.js';
import { loadRedirects } from './redirects.js';
import { loadWebhooks } from './webhooks.js';
import { loadDeploy } from './deploy.js';
import { createSettingsNav, collapseSettingsSections } from './settings-nav.js';
import { initMenus } from './menus.js';
import {
  bindCodeTextarea,
  onRichEditorsChange,
  refreshCodeEditor,
  richEditorProviders,
  setCodeValue,
  setRichEditor,
  setVisualEditors,
  visualEditorsEnabled,
} from './editors.js';

const state = {
  user: null,
  pages: [],
  pageKinds: [],
  page: null,
  blockTypes: [],
  globals: [],
  returnPageId: null,
  refKey: '',
  templates: [],
  selectedId: null,
  dirty: false,
  saving: false,
  previewTimer: null,
  saveTimer: null,
  tempId: -1,
  device: 'desktop',
  checkpoints: [],
  pendingDeletes: new Set(),
  undoStack: [],
  redoStack: [],
  baseline: '',
  undoOpen: false,
  undoTimer: null,
  undoApplying: false,
  codeEditor: null,
  design: { tokens: {}, stylesheets: [], scripts: [], chrome: { header_html: '', footer_html: '' } },
};

let notifications = null;
const toast = document.getElementById('global-status');
const media = createMediaManager({ toast, pageFile: (slug) => pageFile(slug) });

const pagesList = createPagesList({
  getPages: () => state.pages,
  getKinds: () => state.pageKinds,
  getColumns: () => state.pageColumns || [],
  getColumnValues: () => state.pageColumnValues || {},
  loadKind: async (kind) => (await api(`api/pages?kind=${encodeURIComponent(kind)}`)).pages,
  label: (page) => pageLabel(page),
  toast,
  newPage: () => document.getElementById('modal-new-page').showModal(),
  openPage: async (id, pageKind) => {
    try {
      await openPageIn(id, { pageKind });
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  },
  onChanged: (ids) => refreshAfterBulk(ids),
});

const dashboard = createDashboard({
  getUser: () => state.user,
  newPage: () => document.getElementById('modal-new-page').showModal(),
  goTo: (name) => switchWorkspace(name),
  startTour: () => tour.start(),
  openPage: async (id, pageKind) => {
    try {
      await openPageIn(id, { pageKind });
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  },
});

const tour = createTour({ getUserId: () => state.user?.id });

function canPublish() {
  return state.user?.role === 'admin' || state.user?.permissions?.['core.publish'] !== false;
}

function isAdmin() {
  return state.user?.role === 'admin';
}

function locate(nodes, id, parent = null) {
  for (let i = 0; i < nodes.length; i += 1) {
    if (String(nodes[i].id) === String(id)) {
      return { list: nodes, index: i, node: nodes[i], parent };
    }
    const found = locate(nodes[i].children || [], id, nodes[i]);
    if (found) return found;
  }
  return null;
}

function findBlock(id) {
  if (!state.page) return null;
  return locate(state.page.blocks || [], id)?.node || null;
}

const SAVE_STATES = {
  Unsaved: ['unsaved', 'Unsaved changes'],
  'Saving…': ['saving', 'Saving…'],
  'Save failed': ['error', 'Save failed. Click to retry'],
};
const saveInfo = { savedAt: 0, ticker: null };

function savedLabel() {
  const s = Math.round((Date.now() - saveInfo.savedAt) / 1000);
  if (s < 45) return 'Saved just now';
  if (s < 3600) return `Saved ${Math.max(1, Math.round(s / 60))} min ago`;
  return `Saved ${Math.round(s / 3600)} h ago`;
}

/** The indicator in the header: Unsaved changes, Saving…, Saved <when>, or Save failed (click to retry). */
function setSaveState(text) {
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
async function flushSave() {
  clearTimeout(state.saveTimer);
  for (let i = 0; i < 100 && state.saving; i += 1) {
    await new Promise((resolve) => setTimeout(resolve, 100));
  }
  if (state.dirty) await saveDraft(true);
  return !state.dirty && !state.saving;
}

/** Ask the browser to confirm before the tab closes or navigates away with unsaved or in-flight edits. */
function bindSaveGuard() {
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

function isHomePage(page) {
  return page?.slug === 'index';
}

function isArchivedPage(page) {
  return !!page?.archived_at;
}

function pageStatusLabel(page) {
  if (isArchivedPage(page)) return 'Archived';
  return page?.status === 'published' ? 'Published' : 'Draft';
}

function syncPageActions() {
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
function markDirty({ preview = true } = {}) {
  recordUndo();
  state.dirty = true;
  state.rev = (state.rev || 0) + 1;
  setSaveState('Unsaved');
  if (preview) schedulePreview();
  scheduleSave();
}

function schedulePreview() {
  clearTimeout(state.previewTimer);
  state.previewTimer = setTimeout(refreshPreview, 280);
}

function scheduleSave() {
  clearTimeout(state.saveTimer);
  state.saveTimer = setTimeout(() => saveDraft(true), 1200);
}

async function init() {
  try {
    const data = await api('api/auth/me');
    state.user = data.user;
    setCsrf(data.csrf);
    if (data.config?.site_title) {
      document.getElementById('app-title').textContent = data.config.site_title;
      document.title = data.config.site_title;
    }
    if (data.config?.version) {
      const ver = document.getElementById('settings-version');
      if (ver) ver.textContent = `Sneeze v${data.config.version}`;
    }
    setVisualEditors(data.config?.visual_editors !== false);
    setRichEditor(data.config?.rich_editor);
    initMode(data.config?.studio_pro_for_editors !== false);
    bindPageCodeEditors();
    if (isAdmin()) {
      document.querySelectorAll('.admin-only').forEach((el) => el.classList.remove('hidden'));
    }
    bindShell();
    bindSaveGuard();
    notifications = createNotifications({
      api,
      toast: pushToast,
      navigate: (path) => applyRoute(parseRoute(apiUrl(path)), true).catch((error) => showStatus(toast, error.message, true)),
    });
    bindStudio();
    bindGlobals();
    bindDrawerTabs();
    collab.bind({ flush: () => saveDraft(true) });
    bindShortcuts();
    bindAppearance();
    bindShortcutSheet();
    bindPalette({ getCommands: paletteCommands });
    bindPluginShortcuts();
    bindFocusEscape();
    brand.bind();
    brand.load().catch((err) => showStatus(toast, err.message, true));
    bindLibrary();
    bindDesign();
    media.bind();
    pagesList.bind();
    dashboard.bind();
    bindUsers();
    bindSettings();
    bindPlugins();
    bindImport();
    bindSiteTexts();
    bindSiteDetails();
    bindSiteTools();
    bindExternalLinks();
    bindFonts(() => schedulePreview());
    bindLanguagesSettings(async () => {
      await loadPages();
      syncLanguageForm();
    });
    await Promise.all([
      loadTypes(),
      loadGlobals().catch(() => {}),
      loadTemplates(),
      loadLanguages().catch(() => {}),
      isAdmin() ? loadSiteTexts().catch(() => {}) : Promise.resolve(),
      isAdmin() ? loadSiteDetails().catch(() => {}) : Promise.resolve(),
      isAdmin() ? loadSiteTools().catch(() => {}) : Promise.resolve(),
      isAdmin() ? loadExternalLinks().catch(() => {}) : Promise.resolve(),
      isAdmin() ? loadFonts().catch(() => {}) : Promise.resolve(),
      loadPages(),
      isAdmin() ? loadDesign() : Promise.resolve(),
      mountPlugins(pluginHost()).catch((error) => showStatus(toast, error.message, true)),
    ]);
    route.replace = true;
    const target = parseRoute(window.location.pathname);
    if (target) {
      await applyRoute(target, true);
    } else if (state.pages[0]) {
      await openPage((state.pages.find((p) => !p.archived_at) || state.pages[0]).id);
    }
    if (route.workspace === 'dashboard') tour.maybeStart();
  } catch (e) {
    window.location.href = apiUrl('login');
  }
}

const collab = createCollab({
  api,
  toast,
  showStatus,
  getPage: () => state.page,
  getUser: () => state.user,
  hasBlock: (id) => Boolean(findBlock(id)),
  selectBlock: (id) => {
    showDrawer('outline');
    selectBlock(id);
  },
  getSelection: () => {
    const node = state.selectedId ? findBlock(state.selectedId) : null;
    if (!node) return null;
    const type = state.blockTypes.find((t) => Number(t.id) === Number(node.block_type_id));
    return { id: Number(node.id), label: type?.name || 'Block' };
  },
  showDrawer,
  openPage: (id) => openPage(id),
  reloadPage: () => openPage(state.page.id),
  onReviewChange: () => syncPageActions(),
});

const brand = createBrand({
  api,
  isAdmin: () => state.user?.role === 'admin',
  onSaved: () => schedulePreview(),
  status: (msg, isError) => showStatus(toast, msg, isError),
});

function syncFrameFlags() {
  document.getElementById('preview-frame')?.contentWindow?.postMessage(
    { type: 'sneeze:flags', mode: state.mode, guides: !!state.guides },
    '*',
  );
}

const MODE_KEY = 'sneeze-studio-mode';

/** Simple (guided) or Pro (raw values, code). Role sets the default; the user's last choice wins. */
function initMode(proAllowedForEditors) {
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

function setMode(mode, persist) {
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

function bindShell() {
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
    applyRoute(parseRoute(window.location.pathname), false).catch((error) => showStatus(toast, error.message, true));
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

const route = { workspace: 'studio', sub: null, replace: true };

/** Reflect the open panel (and page) in the address bar. */
function syncRoute() {
  writeRoute({ workspace: route.workspace, sub: route.sub, slug: state.page?.slug }, route.replace);
}

/** Open the panel an address names; unknown or not-allowed panels fall back to the studio. */
async function applyRoute(target, push) {
  let workspace = target?.workspace || 'studio';
  const nav = document.querySelector(`#workspace-nav [data-workspace="${cssAttr(workspace)}"]`);
  if (!nav || nav.closest('.hidden')) workspace = 'studio';
  if (workspace === 'studio' || !state.page) {
    const page = state.pages.find((p) => p.slug === target?.slug)
      || state.pages.find((p) => !p.archived_at)
      || state.pages[0];
    if (page && page.id !== state.page?.id) await openPage(page.id, { silent: !push });
  }
  switchWorkspace(workspace, ['settings', 'design'].includes(workspace) ? (target?.sub || null) : null, { push });
}

initMenus();

collapseSettingsSections(document);
const settingsNav = createSettingsNav({
  root: document.getElementById('workspace-settings'),
  openGroup: (g) => switchWorkspace('settings', g),
});

const designNav = createSettingsNav({
  root: document.getElementById('workspace-design'),
  openGroup: (g) => switchWorkspace('design', g),
  prefix: 'design',
  labels: { brand: 'Colors & fonts', layout: 'Header, footer & menu', code: 'Styles & scripts', themes: 'Themes' },
});

const SUB_GROUPS = {
  settings: ['general', 'publishing', 'backup', 'activity', 'updates'],
  design: ['brand', 'layout', 'code', 'themes'],
};

function switchWorkspace(name, sub = null, { push = true } = {}) {
  const groups = SUB_GROUPS[name];
  if (name === 'settings' && (sub === 'activity' || sub === 'updates')) sub = 'backup';
  const group = groups ? (groups.includes(sub) ? sub : groups[0]) : null;
  route.workspace = name;
  route.sub = group;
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

function pluginHost() {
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
    openWorkspace: (name) => openPluginWorkspace(name),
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

function setPageMetaValue(pluginId, key, value, rerender = true) {
  if (!state.page) return false;
  const meta = state.page.meta && typeof state.page.meta === 'object' ? state.page.meta : {};
  state.page.meta = { ...meta, [pluginId]: { ...(meta[pluginId] || {}), [key]: value } };
  markDirty();
  if (rerender) renderPageFieldsUi();
  return true;
}

function renderPageFieldsUi() {
  renderPageFields(
    document.getElementById('page-plugin-fields'),
    getPageFields(),
    state.page,
    (pluginId, key, value) => setPageMetaValue(pluginId, key, value, false),
    { pickMedia: (cb) => pickMedia(cb) }
  );
}

async function onFieldAction(action, field, button) {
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

function syncDraftForm() {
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

function syncLanguageForm() {
  if (!state.page) return;
  renderPageLanguage(state.page, state.pages, {
    onChange: () => markDirty(),
    onTranslate: (lang) => translateCurrentPage(lang),
  });
}

async function translateCurrentPage(lang) {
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

function syncSocialForm() {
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

const UNDO_LIMIT = 40;

function snapPage() {
  try {
    return JSON.stringify(state.page);
  } catch {
    return '';
  }
}

/** Fresh history for a newly opened page. */
function resetUndo() {
  clearTimeout(state.undoTimer);
  state.undoStack = [];
  state.redoStack = [];
  state.undoOpen = false;
  state.baseline = snapPage();
  syncUndoButtons();
}

/** Called after every edit. Edits within 700 ms (typing) share one undo step. */
function recordUndo() {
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

function syncUndoButtons() {
  const undo = document.getElementById('btn-undo');
  const redo = document.getElementById('btn-redo');
  if (undo) undo.disabled = !state.undoStack.length;
  if (redo) redo.disabled = !state.redoStack.length;
}

function stepHistory(from, to) {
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

const undo = () => stepHistory(state.undoStack, state.redoStack);
const redo = () => stepHistory(state.redoStack, state.undoStack);

/**
 * Keyboard shortcuts. `editing` is true when the key was typed in a text field, where
 * the browser's own undo and delete must win.
 */
function handleShortcut(e, editing) {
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

/** Everything the command palette (Ctrl/Cmd+K) lists besides plugin commands. */
function paletteCommands() {
  const cmds = [];
  const click = (id) => () => {
    const btn = document.getElementById(id);
    if (btn && !btn.disabled && !btn.closest('.hidden')) btn.click();
  };
  const inStudio = (fn) => () => {
    switchWorkspace('studio');
    fn();
  };
  state.pages.forEach((page) => {
    cmds.push({
      group: 'Pages',
      label: page.title || page.slug,
      hint: `/${page.slug}${page.archived_at ? ' · archived' : ''}`,
      keywords: page.slug,
      run: async () => {
        switchWorkspace('studio');
        try {
          await openPage(page.id);
        } catch (error) {
          showStatus(toast, error.message, true);
        }
      },
    });
  });
  document.querySelectorAll('#workspace-nav button[data-workspace]').forEach((btn) => {
    if (btn.closest('.hidden')) return;
    const label = btn.textContent.trim();
    const parent = btn.classList.contains('studio-workspaces__btn--sub')
      ? (btn.dataset.workspace === 'design' ? 'Design · ' : btn.dataset.workspace === 'settings' ? 'Settings · ' : '')
      : '';
    cmds.push({
      group: 'Go to',
      label: `${parent}${label}`,
      keywords: `open ${label} ${btn.dataset.workspace}`,
      run: () => switchWorkspace(btn.dataset.workspace, btn.dataset.sub || null),
    });
  });
  const actions = [
    ['New page', 'btn-new-page', 'create add'],
    ['Save draft', 'btn-save-draft', 'store'],
    ['Publish', 'btn-publish', 'live deploy'],
    ['Duplicate page', 'btn-duplicate-page', 'copy'],
    ['Page history', 'btn-history', 'versions rollback revisions'],
    ['Share preview link', 'btn-share-preview', 'draft review client expiring'],
    ['Archive page', 'btn-archive-page', ''],
    ['Import HTML', 'btn-import-html', ''],
    ['Import site', 'btn-import-site', 'wordpress markdown html folder zip'],
    ['Profile', 'btn-profile', 'display name bio avatar author links'],
    ['Security', 'btn-security', 'two-factor 2fa password tokens'],
    ['Change password', 'btn-change-password', ''],
  ];
  actions.forEach(([label, id, keywords]) => {
    const btn = document.getElementById(id);
    if (!btn || btn.disabled || btn.closest('.hidden')) return;
    cmds.push({ group: 'Actions', label, keywords, run: inStudio(click(id)) });
  });
  if (state.page) {
    cmds.push({ group: 'Actions', label: 'Undo', keywords: 'revert', run: inStudio(undo) });
    cmds.push({ group: 'Actions', label: 'Redo', run: inStudio(redo) });
  }
  if (!document.getElementById('mode-switch').classList.contains('hidden')) {
    cmds.push({
      group: 'Actions',
      label: state.mode === 'pro' ? 'Switch to Simple mode' : 'Switch to Pro mode',
      keywords: 'interface advanced',
      run: () => setMode(state.mode === 'pro' ? 'simple' : 'pro', true),
    });
  }
  cmds.push({ group: 'Actions', label: 'Toggle sections panel', hint: '[', keywords: 'drawer sidebar left', run: inStudio(() => togglePanel('left')) });
  cmds.push({ group: 'Actions', label: 'Toggle inspector', hint: ']', keywords: 'drawer sidebar right panel', run: inStudio(() => togglePanel('right')) });
  cmds.push({ group: 'Actions', label: 'Focus on the canvas (hide both panels)', hint: '\\', keywords: 'zen fullscreen preview bigger', run: inStudio(toggleFocus) });
  cmds.push({ group: 'Actions', label: 'Change studio theme (auto, light, dark)', keywords: 'dark mode light appearance', run: cycleChoice });
  cmds.push({ group: 'Actions', label: 'Keyboard shortcuts', hint: '?', keywords: 'help keys cheat sheet', run: openShortcuts });
  cmds.push({ group: 'Actions', label: 'Log out', keywords: 'sign out', run: click('btn-logout') });
  return cmds;
}

function bindShortcuts() {
  document.getElementById('btn-versions')?.addEventListener('click', () => openHistory());
  document.getElementById('btn-guides')?.addEventListener('click', (e) => {
    state.guides = !state.guides;
    e.currentTarget.setAttribute('aria-pressed', state.guides ? 'true' : 'false');
    e.currentTarget.classList.toggle('is-active', state.guides);
    syncFrameFlags();
  });
  document.getElementById('btn-undo')?.addEventListener('click', undo);
  document.getElementById('btn-redo')?.addEventListener('click', redo);
  document.addEventListener('keydown', (e) => {
    if (!document.getElementById('workspace-studio').classList.contains('is-active')) return;
    if (document.querySelector('dialog[open]')) return;
    const t = e.target;
    const editing = !!t?.closest?.('input, textarea, select, [contenteditable="true"], .CodeMirror, .ql-editor');
    if (handleShortcut(e, editing)) e.preventDefault();
  });
}

function pushCheckpoint() {
  if (!state.page) return false;
  try {
    state.checkpoints.push(JSON.parse(JSON.stringify(state.page)));
  } catch {
    return false;
  }
  if (state.checkpoints.length > 20) {
    state.checkpoints.splice(0, state.checkpoints.length - 20);
  }
  return true;
}

function undoCheckpoint() {
  const snapshot = state.checkpoints.pop();
  if (!snapshot || !state.page) return false;
  snapshot.id = state.page.id;
  state.page = snapshot;
  if (!findBlock(state.selectedId)) {
    state.selectedId = state.page.blocks?.[0]?.id ?? null;
  }
  syncDraftForm();
  renderOutline();
  renderWrite();
  markDirty();
  refreshPreview();
  return true;
}

function cssAttr(value) {
  const text = String(value);
  if (window.CSS?.escape) return window.CSS.escape(text);
  return text.replace(/["\\]/g, '\\$&');
}

function openPluginSideTab(name) {
  if (name === 'blocks') {
    showDrawer('sections');
    return true;
  }
  const btn = document.querySelector(`#side-tabs button[data-tab="${cssAttr(name)}"]`);
  if (!btn) return false;
  btn.click();
  return true;
}

/**
 * Focus mode hides the sidebar, the top bar and the plugin slots so a writing workspace fills the window.
 * A floating button and Esc bring everything back.
 */
function setFocusMode(on) {
  const next = !!on;
  const body = document.body;
  if (body.classList.contains('studio-focus') === next) return next;
  body.classList.toggle('studio-focus', next);
  let exit = document.getElementById('focus-exit');
  if (next && !exit) {
    exit = document.createElement('button');
    exit.type = 'button';
    exit.id = 'focus-exit';
    exit.className = 'btn btn--header btn--sm focus-exit';
    exit.textContent = 'Exit focus mode';
    exit.title = 'Esc';
    exit.addEventListener('click', () => setFocusMode(false));
    body.appendChild(exit);
  }
  exit?.classList.toggle('hidden', !next);
  emitStudio('focus', next);
  return next;
}

function bindFocusEscape() {
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || e.defaultPrevented || !document.body.classList.contains('studio-focus')) return;
    if (document.querySelector('dialog[open]')) return;
    setFocusMode(false);
  });
}

function openPluginWorkspace(name) {
  const btn = document.querySelector(`#workspace-nav [data-workspace="${cssAttr(name)}"]`);
  if (!btn) return false;
  switchWorkspace(name);
  return true;
}

function applyPluginPage(partial, options = {}) {
  if (!state.page || !partial || typeof partial !== 'object') return false;
  const keys = [
    'title', 'slug', 'seo_title', 'seo_description', 'template_id', 'custom_css', 'custom_js',
    'header_mode', 'footer_mode', 'header_html', 'footer_html',
    'og_title', 'og_image', 'og_image_alt', 'canonical_url', 'schema_json', 'noindex',
    'disabled_stylesheet_ids', 'disabled_script_ids', 'blocks',
  ];
  const present = keys.filter((key) => Object.prototype.hasOwnProperty.call(partial, key));
  if (!present.length) return false;
  if (options?.checkpoint !== false) pushCheckpoint();
  present.forEach((key) => {
    state.page[key] = partial[key];
  });
  syncDraftForm();
  if (!findBlock(state.selectedId)) {
    state.selectedId = state.page.blocks?.[0]?.id ?? null;
  }
  renderOutline();
  renderWrite();
  markDirty();
  refreshPreview();
  return true;
}

function pluginInsertBlock(spec, options = {}) {
  if (!state.page || !spec || typeof spec !== 'object') return null;
  const typeId = spec.typeId ?? spec.type_id;
  const type = typeId != null && typeId !== ''
    ? state.blockTypes.find((item) => String(item.id) === String(typeId))
    : state.blockTypes.find((item) => item.slug === spec.slug);
  if (!type) return null;
  const rawParent = spec.parentId ?? spec.parent_id ?? null;
  const parentId = rawParent == null || rawParent === '' || rawParent === 0 || rawParent === '0' || rawParent === 'null'
    ? null
    : rawParent;
  if (parentId && !findBlock(parentId)) return null;
  const slot = spec.slot || 'content';
  const listInfo = siblingList(parentId, slot);
  if (!listInfo) return null;
  if (options?.checkpoint !== false) pushCheckpoint();
  const node = createBlockNode(type, parentId, slot);
  if (spec.data && typeof spec.data === 'object') {
    node.data = { ...(node.data || {}), ...spec.data };
  }
  const slotCount = listInfo.list.filter(listInfo.filter).length;
  const index = spec.index == null || !Number.isFinite(Number(spec.index)) ? slotCount : Number(spec.index);
  insertIntoSlot(listInfo, node, index);
  selectBlock(node.id);
  markDirty();
  refreshPreview();
  return node.id;
}

function pluginUpdateBlockData(id, data, options = {}) {
  const node = findBlock(id);
  if (!node || !data || typeof data !== 'object') return false;
  if (options?.checkpoint !== false) pushCheckpoint();
  node.data = { ...data };
  markDirty();
  renderOutline();
  renderWrite();
  refreshPreview();
  return true;
}

function pluginPatchBlockData(id, partial, options = {}) {
  const node = findBlock(id);
  if (!node || !partial || typeof partial !== 'object') return false;
  if (options?.checkpoint !== false) pushCheckpoint();
  node.data = { ...(node.data || {}), ...partial };
  markDirty();
  renderOutline();
  renderWrite();
  refreshPreview();
  return true;
}

function pluginRemoveBlock(id, options = {}) {
  if (!findBlock(id)) return false;
  if (options?.checkpoint !== false) pushCheckpoint();
  removeBlock(id);
  refreshPreview();
  return true;
}

function bindStudio() {
  document.getElementById('side-tabs').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-tab]');
    if (!btn) return;
    document.querySelectorAll('#side-tabs button').forEach((b) => b.classList.toggle('is-active', b === btn));
    document.querySelectorAll('.side-tab').forEach((tab) => {
      tab.classList.toggle('is-active', tab.id === `tab-${btn.dataset.tab}`);
    });
    if (btn.dataset.tab === 'write' || btn.dataset.tab === 'settings') {
      if (btn.dataset.tab === 'write') renderWrite();
      refreshCodeEditor(document.getElementById('page-header-html'));
      refreshCodeEditor(document.getElementById('page-footer-html'));
    }
    if (btn.dataset.tab === 'code') {
      renderCode();
      setTimeout(() => state.codeEditor?.refresh(), 40);
    }
  });

  bindDevicePreview();
  bindPanels();
  bindBlockClipboard();
  bindFileDrops();

  window.addEventListener('message', (e) => {
    if (e.data?.type === 'sneeze:select') {
      selectBlock(e.data.id);
      const writeBtn = document.querySelector('[data-tab="write"]');
      writeBtn?.click();
      return;
    }
    if (e.data?.type === 'sneeze:edit') {
      applyInlineEdit(e.data.id, e.data.field, e.data.value);
      return;
    }
    if (e.data?.type === 'sneeze:drop') {
      dropBlock(e.data.id, e.data.parentId, e.data.slot, e.data.index);
      return;
    }
    if (e.data?.type === 'sneeze:add') {
      addBlockAt(Number(e.data.typeId), e.data.parentId, e.data.slot, e.data.index);
      return;
    }
    if (e.data?.type === 'sneeze:add-menu') {
      openAddSection(e.data);
      return;
    }
    if (e.data?.type === 'sneeze:variant') {
      setBlockVariant(e.data.id, e.data.name, e.data.value);
      return;
    }
    if (e.data?.type === 'sneeze:action') {
      blockAction(e.data);
      return;
    }
    if (e.data?.type === 'sneeze:key') {
      handleShortcut(e.data, !!e.data.editing);
      return;
    }
    if (e.data?.type === 'sneeze:paste') {
      pasteBlocks(e.data.text);
      return;
    }
    if (e.data?.type === 'sneeze:drop-files') {
      dropFilesOnBlock(e.data);
      return;
    }
    if (e.data?.type === 'sneeze:padding') {
      setBlockPadding(e.data.id, e.data.side, e.data.value, e.data.prop);
    }
  });

  ['page-title', 'page-slug', 'page-seo', 'page-header-html', 'page-footer-html'].forEach((id) => {
    document.getElementById(id)?.addEventListener('input', () => {
      if (!state.page) return;
      state.page.title = document.getElementById('page-title').value;
      state.page.slug = document.getElementById('page-slug').value;
      state.page.seo_description = document.getElementById('page-seo').value;
      state.page.header_html = document.getElementById('page-header-html')?.value || '';
      state.page.footer_html = document.getElementById('page-footer-html')?.value || '';
      markDirty();
    });
  });

  const readSocialForm = () => {
    if (!state.page) return;
    state.page.og_title = document.getElementById('page-og-title').value;
    state.page.og_image = document.getElementById('page-og-image').value;
    state.page.og_image_alt = document.getElementById('page-og-image-alt').value;
    state.page.canonical_url = document.getElementById('page-canonical').value;
    state.page.schema_json = document.getElementById('page-schema').value;
    state.page.noindex = document.getElementById('page-noindex').checked;
    state.page.publish_at = inputToSchedule(document.getElementById('page-publish-at').value);
    state.page.unpublish_at = inputToSchedule(document.getElementById('page-unpublish-at').value);
    markDirty();
  };
  ['page-og-title', 'page-og-image', 'page-og-image-alt', 'page-canonical', 'page-schema'].forEach((id) => {
    document.getElementById(id)?.addEventListener('input', readSocialForm);
  });
  // Structured data examples: the page's name, description, url and image are added when the object leaves them out.
  const schemaExamples = {
    Article: { '@type': 'Article', author: { '@type': 'Person', name: '' }, datePublished: '' },
    Product: { '@type': 'Product', brand: { '@type': 'Brand', name: '' }, offers: { '@type': 'Offer', price: '0', priceCurrency: 'USD', availability: 'https://schema.org/InStock' } },
    SoftwareApplication: { '@type': 'SoftwareApplication', applicationCategory: 'BusinessApplication', operatingSystem: 'Web', offers: { '@type': 'Offer', price: '0', priceCurrency: 'USD' } },
    Service: { '@type': 'Service', serviceType: '', areaServed: '' },
    Event: { '@type': 'Event', startDate: '', location: { '@type': 'Place', name: '' } },
    LocalBusiness: { '@type': 'LocalBusiness', openingHours: 'Mo-Fr 09:00-17:00' },
  };
  document.getElementById('page-schema-example')?.addEventListener('change', (e) => {
    const example = schemaExamples[e.target.value];
    e.target.value = '';
    if (!example) return;
    const box = document.getElementById('page-schema');
    box.value = JSON.stringify(example, null, 2);
    readSocialForm();
  });
  document.getElementById('page-noindex')?.addEventListener('change', readSocialForm);
  ['page-publish-at', 'page-unpublish-at'].forEach((id) => {
    document.getElementById(id)?.addEventListener('change', readSocialForm);
  });
  document.getElementById('page-og-image-pick')?.addEventListener('click', () => pickMedia((url) => {
    document.getElementById('page-og-image').value = url;
    readSocialForm();
  }));

  ['page-header-mode', 'page-footer-mode'].forEach((id) => {
    document.getElementById(id)?.addEventListener('change', () => {
      if (!state.page) return;
      state.page.header_mode = document.getElementById('page-header-mode').value;
      state.page.footer_mode = document.getElementById('page-footer-mode').value;
      syncChromeModeUi();
      markDirty();
    });
  });

  document.getElementById('code-target').addEventListener('change', renderCode);
  document.getElementById('btn-save-code').addEventListener('click', saveCodeTarget);
}

function syncChromeModeUi() {
  const headerMode = document.getElementById('page-header-mode')?.value || 'inherit';
  const footerMode = document.getElementById('page-footer-mode')?.value || 'inherit';
  document.getElementById('page-header-wrap')?.classList.toggle('hidden', headerMode !== 'custom');
  document.getElementById('page-footer-wrap')?.classList.toggle('hidden', footerMode !== 'custom');
  refreshCodeEditor(document.getElementById('page-header-html'));
  refreshCodeEditor(document.getElementById('page-footer-html'));
}

function renderPageAssetExcludes() {
  const box = document.getElementById('page-asset-excludes');
  if (!box || !state.page) return;
  const sheets = state.design.stylesheets || [];
  const scripts = state.design.scripts || [];
  const disabledSheets = new Set((state.page.disabled_stylesheet_ids || []).map(Number));
  const disabledScripts = new Set((state.page.disabled_script_ids || []).map(Number));
  box.innerHTML = '';
  if (sheets.length === 0 && scripts.length === 0) {
    box.className = 'page-asset-excludes muted';
    box.textContent = 'No global CSS/JS yet. Add some in Design.';
    return;
  }
  box.className = 'page-asset-excludes';
  const addToggle = (label, id, kind, disabledSet) => {
    const wrap = document.createElement('label');
    wrap.className = 'toolchain-check';
    const input = document.createElement('input');
    input.type = 'checkbox';
    input.checked = !disabledSet.has(id);
    input.addEventListener('change', () => {
      const key = kind === 'stylesheet' ? 'disabled_stylesheet_ids' : 'disabled_script_ids';
      const next = new Set((state.page[key] || []).map(Number));
      if (input.checked) next.delete(id);
      else next.add(id);
      state.page[key] = [...next];
      markDirty();
    });
    wrap.appendChild(input);
    wrap.appendChild(document.createTextNode(` ${label}`));
    box.appendChild(wrap);
  };
  sheets.forEach((sheet) => addToggle(`CSS: ${sheet.name}`, Number(sheet.id), 'stylesheet', disabledSheets));
  scripts.forEach((script) => addToggle(`JS: ${script.name}`, Number(script.id), 'script', disabledScripts));
}

async function loadPages() {
  const data = await api('api/pages');
  state.pages = data.pages.filter((page) => !state.pendingDeletes.has(page.id));
  state.pageKinds = data.kinds || [];
  state.pageColumns = data.columns || [];
  state.pageColumnValues = data.column_values || {};
  const select = document.getElementById('page-select');
  select.innerHTML = '';
  const addGroup = (label, pages) => {
    if (!pages.length) return;
    const group = document.createElement('optgroup');
    group.label = label;
    pages.forEach((page) => {
      const opt = document.createElement('option');
      opt.value = page.id;
      opt.textContent = pageLabel(page);
      if (state.page && page.id === state.page.id) opt.selected = true;
      group.appendChild(opt);
    });
    select.appendChild(group);
  };
  addGroup('Pages', state.pages.filter((page) => !page.archived_at));
  addGroup('Archived', state.pages.filter((page) => page.archived_at));
  if (state.page) {
    select.value = String(state.page.id);
  }
  pagesList.render();
}

/** After a bulk publish/archive/move: reload the list and sync the open page's status. */
async function refreshAfterBulk(ids) {
  await loadPages();
  if (!state.page || !ids.includes(state.page.id)) return;
  const row = state.pages.find((p) => p.id === state.page.id);
  if (!row) return;
  Object.assign(state.page, {
    status: row.status, archived_at: row.archived_at, published_at: row.published_at, folder: row.folder,
  });
  syncPageActions();
}

async function openNextActive(excludeId) {
  const next = state.pages.find((page) => !page.archived_at && page.id !== excludeId)
    || state.pages.find((page) => !page.archived_at);
  if (next) await openPage(next.id);
}

async function loadTypes() {
  state.blockTypes = (await api('api/block-types')).block_types;
  renderPalette();
}

async function loadTemplates() {
  state.templates = (await api('api/templates')).templates;
}

/**
 * Open a page where its kind says it is edited. Ordinary pages and kinds whose editor is "canvas" open in the
 * studio canvas (options.sideTab shows a plugin tab beside it). A kind with "workspace:<id>[#fragment]" for the
 * current Simple or Pro mode opens that plugin workspace and tells the plugin through sneeze.studio.on("route").
 */
async function openPageIn(id, { pageKind = null, sideTab = null } = {}) {
  let kindId = pageKind;
  if (kindId == null) kindId = state.pages.find((p) => p.id === Number(id))?.page_kind || '';
  const kind = state.pageKinds.find((k) => k.id === kindId);
  const target = kind?.editor?.[state.mode] || 'canvas';
  const match = /^workspace:([a-z0-9_-]+)(?:#(.*))?$/.exec(target);
  if (kind && match && openPluginWorkspace(`plugin-${kind.plugin_id}-${match[1]}`)) {
    emitStudio('route', { workspace: match[1], fragment: (match[2] || '').replaceAll('{id}', String(id)), page_id: Number(id), page_kind: kind.id });
    return;
  }
  await openPage(id);
  switchWorkspace('studio');
  if (sideTab) openPluginSideTab(sideTab);
}

/** Show the core comments or history panel for a page, opening the page in the studio first. */
async function openCorePanel(id, drawer) {
  if (!state.page || state.page.id !== Number(id)) await openPage(id);
  switchWorkspace('studio');
  if (drawer === 'history') await openHistory();
  else showDrawer(drawer);
}

async function openPage(id, { silent = false } = {}) {
  if (state.dirty && state.page) {
    await saveDraft(true);
  }
  const data = await api(`api/pages/${id}`);
  state.page = data.page;
  state.selectedId = state.page.blocks?.[0]?.id ?? null;
  state.dirty = false;
  state.checkpoints = [];
  resetUndo();
  const pageSelect = document.getElementById('page-select');
  if (![...pageSelect.options].some((o) => o.value === String(id))) {
    // A page a plugin kind keeps out of the list still needs to show in the picker while it is open.
    const opt = document.createElement('option');
    opt.value = String(id);
    opt.textContent = state.page.title || state.page.slug;
    opt.dataset.transient = '1';
    pageSelect.appendChild(opt);
  }
  pageSelect.value = String(id);
  document.getElementById('page-title').value = state.page.title || '';
  document.getElementById('page-slug').value = state.page.slug || '';
  document.getElementById('page-seo').value = state.page.seo_description || '';
  syncSocialForm();
  state.page.header_mode = state.page.header_mode || 'inherit';
  state.page.footer_mode = state.page.footer_mode || 'inherit';
  state.page.header_html = state.page.header_html || '';
  state.page.footer_html = state.page.footer_html || '';
  state.page.disabled_stylesheet_ids = state.page.disabled_stylesheet_ids || [];
  state.page.disabled_script_ids = state.page.disabled_script_ids || [];
  document.getElementById('page-header-mode').value = state.page.header_mode;
  document.getElementById('page-footer-mode').value = state.page.footer_mode;
  setCodeValue(document.getElementById('page-header-html'), state.page.header_html);
  setCodeValue(document.getElementById('page-footer-html'), state.page.footer_html);
  syncChromeModeUi();
  renderPageAssetExcludes();
  renderPageFieldsUi();
  const live = document.getElementById('btn-live');
  if (state.page.status === 'published' && !isArchivedPage(state.page)) {
    live.href = appUrl(state.page.slug === 'index' ? '../index.html' : `../${state.page.slug}.html`);
    live.classList.remove('hidden');
  } else {
    live.classList.add('hidden');
  }
  setSaveState(pageStatusLabel(state.page));
  if (state.page.kind !== 'global') state.returnPageId = null;
  state.refKey = refKey(state.page.blocks);
  syncPageActions();
  collab.pageOpened(state.page);
  syncGlobalBanner();
  renderGlobals();
  renderPalette();
  renderOutline();
  renderWrite();
  await refreshPreview();
  if (!silent && route.workspace === 'studio') syncRoute();
  emitStudio('page', state.page);
}

const SECTION_CATEGORIES = ['sections', 'content', 'media'];

function renderPalette() {
  const sections = document.getElementById('block-palette');
  const primitives = document.getElementById('primitive-palette');
  sections.innerHTML = '';
  primitives.innerHTML = '';
  const CATEGORY_LABELS = { sections: 'Sections', content: 'Content', media: 'Media' };
  const ordered = [...state.blockTypes].sort((a, b) => {
    const ia = SECTION_CATEGORIES.indexOf(a.category);
    const ib = SECTION_CATEGORIES.indexOf(b.category);
    return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
  });
  let lastCategory = null;
  ordered.forEach((type) => {
    if (type.slug === GLOBAL_SLUG) return;
    const isSection = SECTION_CATEGORIES.includes(type.category);
    if (isSection && type.category !== lastCategory) {
      lastCategory = type.category;
      const head = document.createElement('p');
      head.className = 'palette__group';
      head.textContent = CATEGORY_LABELS[type.category] || type.category;
      sections.appendChild(head);
    }
    const btn = document.createElement('button');
    btn.dataset.name = type.name.toLowerCase();
    btn.type = 'button';
    btn.draggable = true;
    if (isSection) {
      btn.innerHTML = '<span class="palette__icon"></span><span class="palette__name"></span>';
      btn.querySelector('.palette__icon').textContent = type.icon || '■';
      btn.querySelector('.palette__name').textContent = type.name;
    } else {
      btn.textContent = `${type.icon || ''} ${type.name}`.trim();
    }
    btn.title = `Add ${type.name} (or drag into preview)`;
    btn.addEventListener('click', () => addBlock(type.id));
    btn.addEventListener('dragstart', (e) => {
      document.body.classList.add('is-block-dragging');
      e.dataTransfer.effectAllowed = 'copy';
      e.dataTransfer.setData('application/x-sneeze-type', String(type.id));
      e.dataTransfer.setData('text/plain', String(type.id));
    });
    if (!isSection && !SIMPLE_PRIMITIVES.includes(type.slug)) btn.classList.add('pro-only');
    (isSection ? sections : primitives).appendChild(btn);
  });
  filterPalette();
}

function filterPalette() {
  const q = (document.getElementById('palette-search')?.value || '').trim().toLowerCase();
  document.querySelectorAll('#block-palette button, #primitive-palette button').forEach((btn) => {
    btn.classList.toggle('hidden', q !== '' && !(btn.dataset.name || '').includes(q));
  });
  document.querySelectorAll('#block-palette .palette__group').forEach((head) => {
    let next = head.nextElementSibling;
    let any = false;
    while (next && !next.classList.contains('palette__group')) {
      if (!next.classList.contains('hidden')) any = true;
      next = next.nextElementSibling;
    }
    head.classList.toggle('hidden', !any);
  });
}
document.getElementById('palette-search')?.addEventListener('input', filterPalette);

function createBlockNode(type, parentId, slot) {
  const node = {
    id: state.tempId,
    block_type_id: type.id,
    block_type: type,
    parent_id: parentId ?? null,
    slot,
    data: defaultData(type.schema),
    children: [],
  };
  state.tempId -= 1;
  return node;
}

function siblingList(parentId, slot) {
  if (!state.page) return null;
  if (!parentId || parentId === '0' || parentId === 0 || parentId === 'null') {
    if (!state.page.blocks) state.page.blocks = [];
    return {
      list: state.page.blocks,
      filter: (node) => (node.slot || 'content') === slot,
    };
  }
  const parent = findBlock(parentId);
  if (!parent) return null;
  parent.children = parent.children || [];
  return {
    list: parent.children,
    filter: (node) => (node.slot || 'content') === slot,
  };
}

function insertIntoSlot(listInfo, node, index) {
  const slotNodes = listInfo.list.filter(listInfo.filter);
  const clamped = Math.max(0, Math.min(index, slotNodes.length));
  if (clamped >= slotNodes.length) {
    const last = slotNodes[slotNodes.length - 1];
    if (!last) {
      listInfo.list.push(node);
      return;
    }
    const lastPos = listInfo.list.indexOf(last);
    listInfo.list.splice(lastPos + 1, 0, node);
    return;
  }
  const target = slotNodes[clamped];
  const pos = listInfo.list.indexOf(target);
  listInfo.list.splice(pos, 0, node);
}

async function addBlock(typeId, parent = null, slot = 'content') {
  const type = state.blockTypes.find((t) => t.id === typeId);
  if (!type || !state.page) return;

  if (!parent && state.selectedId) {
    const selected = findBlock(state.selectedId);
    const slots = selected?.block_type?.schema?.slots || [];
    const fit = slots.find((name) => typesForSlot(selected, name).some((t) => t.id === type.id));
    if (selected && fit) {
      parent = selected;
      slot = fit;
    }
  }

  if (parent && !(await ensureUnlocked(parent.id))) return;
  const node = createBlockNode(type, parent?.id ?? null, slot);
  if (parent) {
    parent.children = parent.children || [];
    parent.children.push(node);
  } else {
    state.page.blocks = state.page.blocks || [];
    state.page.blocks.push(node);
  }
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

async function addBlockAt(typeId, parentId, slot = 'content', index = 0) {
  const type = state.blockTypes.find((t) => Number(t.id) === Number(typeId));
  if (!type || !state.page) return;
  const listInfo = siblingList(parentId, slot);
  if (!listInfo) return;
  const parent = (!parentId || parentId === '0' || parentId === 0) ? null : findBlock(parentId);
  if (parent && !(await ensureUnlocked(parent.id))) return;
  const node = createBlockNode(type, parent?.id ?? null, slot);
  insertIntoSlot(listInfo, node, Number(index) || 0);
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

async function dropBlock(id, parentId, slot = 'content', index = 0) {
  if (!state.page) return;
  const dragged = findBlock(id);
  if (!dragged) return;
  const intoParent = (!parentId || parentId === '0' || parentId === 0) ? null : parentId;
  if (intoParent && String(dragged.parent_id ?? '') !== String(intoParent) && !(await ensureUnlocked(intoParent))) return;
  if (!state.page) return;
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const [item] = found.list.splice(found.index, 1);
  const targetParentId = (!parentId || parentId === '0' || parentId === 0) ? null : parentId;
  if (targetParentId && String(targetParentId) === String(id)) {
    found.list.splice(found.index, 0, item);
    return;
  }
  if (targetParentId && isDescendant(item, targetParentId)) {
    found.list.splice(found.index, 0, item);
    return;
  }
  item.slot = slot || 'content';
  item.parent_id = targetParentId;
  const listInfo = siblingList(targetParentId, item.slot);
  if (!listInfo) {
    (state.page.blocks || []).push(item);
  } else {
    let insertAt = Number(index) || 0;
    if (found.list === listInfo.list && found.index < insertAt) {
      insertAt -= 1;
    }
    insertIntoSlot(listInfo, item, Math.max(0, insertAt));
  }
  state.selectedId = item.id;
  markDirty();
  renderOutline();
  renderWrite();
}

function isDescendant(node, possibleChildId) {
  const walk = (n) => {
    for (const child of n.children || []) {
      if (String(child.id) === String(possibleChildId)) return true;
      if (walk(child)) return true;
    }
    return false;
  };
  return walk(node);
}

function applyInlineEdit(id, field, value) {
  const node = findBlock(id);
  if (!node || !field) return;
  node.data = node.data || {};
  if (node.data[field] === value) return;
  node.data[field] = value;
  markDirty({ preview: false });
  if (String(state.selectedId) === String(id)) {
    const active = document.activeElement;
    if (!active || !active.closest?.('#write-fields')) {
      renderWrite();
    }
  }
}

function renderOutline() {
  const root = document.getElementById('block-outline');
  root.innerHTML = '';
  renderCrumbs();
  const label = document.getElementById('selected-label');
  const selected = findBlock(state.selectedId);
  label.textContent = selected ? selected.block_type?.name || '' : '';
  (state.page?.blocks || []).forEach((node) => root.appendChild(outlineItem(node)));
  if (state.page && !(state.page.blocks || []).length) {
    root.appendChild(emptyState({
      title: 'This page is empty',
      text: 'Add a section to start building it.',
      actions: [{ label: 'Browse sections', primary: true, onClick: () => showDrawer('sections') }],
    }));
  }
}

function outlineItem(node, parentId = null, slotName = 'content') {
  const wrap = document.createElement('div');
  wrap.className = 'outline-item' + (String(node.id) === String(state.selectedId) ? ' is-selected' : '');
  wrap.draggable = true;
  wrap.dataset.blockId = String(node.id);
  wrap.dataset.parentId = String(parentId ?? 0);
  wrap.dataset.slot = parentId ? slotName : 'content';
  wrap.addEventListener('dragstart', (e) => {
    e.stopPropagation();
    document.body.classList.add('is-block-dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('application/x-sneeze-outline', String(node.id));
  });
  wrap.addEventListener('dragover', (e) => {
    if (!e.dataTransfer.types.includes('application/x-sneeze-outline')) return;
    e.preventDefault();
    e.stopPropagation();
    const rect = wrap.firstElementChild.getBoundingClientRect();
    const after = e.clientY > rect.top + rect.height / 2;
    clearOutlineDrop();
    wrap.classList.add(after ? 'is-drop-after' : 'is-drop-before');
  });
  wrap.addEventListener('dragleave', () => wrap.classList.remove('is-drop-before', 'is-drop-after'));
  wrap.addEventListener('drop', (e) => {
    const dragId = e.dataTransfer.getData('application/x-sneeze-outline');
    if (!dragId) return;
    e.preventDefault();
    e.stopPropagation();
    const after = wrap.classList.contains('is-drop-after');
    clearOutlineDrop();
    reorderInto(dragId, wrap.dataset.parentId, wrap.dataset.slot, node.id, after);
  });
  const row = document.createElement('div');
  row.className = 'outline-item__row';
  const pick = document.createElement('button');
  pick.type = 'button';
  pick.className = 'pick';
  pick.textContent = `${node.block_type?.icon || '■'} ${node.block_type?.name || 'Block'}`;
  pick.addEventListener('click', () => selectBlock(node.id));
  row.addEventListener('mouseenter', () => hoverCanvasBlock(node.id));
  row.addEventListener('mouseleave', () => hoverCanvasBlock(null));
  const ops = document.createElement('div');
  ops.className = 'outline-item__ops';
  [
    ['↑', () => moveBlock(node.id, -1), 'Move up'],
    ['↓', () => moveBlock(node.id, 1), 'Move down'],
    ['⧉', () => duplicateBlock(node.id), 'Duplicate block'],
    ['✕', () => removeBlock(node.id), 'Remove block'],
  ].forEach(([text, fn, label]) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.textContent = text;
    if (label) {
      b.title = label;
      b.setAttribute('aria-label', label);
    }
    b.addEventListener('click', (e) => {
      e.stopPropagation();
      fn();
    });
    ops.appendChild(b);
  });
  row.appendChild(pick);
  row.appendChild(ops);
  wrap.appendChild(row);

  const slots = node.block_type?.schema?.slots || [];
  if (slots.length) {
    const kids = document.createElement('div');
    kids.className = 'outline-children';
    slots.forEach((slot) => {
      const lab = document.createElement('div');
      lab.className = 'slot-label';
      lab.textContent = slotLabel(slot);
      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'btn btn--ghost btn--sm';
      add.textContent = '+ Add block';
      add.style.marginLeft = '0.35rem';
      add.addEventListener('click', () => {
        const siblings = (node.children || []).filter((c) => (c.slot || 'content') === slot).length;
        openBlockPicker({ parentId: node.id, slot, index: siblings });
      });
      lab.appendChild(add);
      kids.appendChild(lab);
      (node.children || []).filter((c) => c.slot === slot).forEach((child) => {
        kids.appendChild(outlineItem(child, node.id, slot));
      });
    });
    wrap.appendChild(kids);
  }
  return wrap;
}

/** Primitives that Simple mode offers too; Pro gets every other layout/advanced block. */
const SIMPLE_PRIMITIVES = ['columns', 'buttons', 'separator', 'spacer'];

/** Which block types a slot takes by default (a type's schema.slot_types[slot] wins). Empty means anything. */
const SLOT_TYPES = {
  'buttons.buttons': ['button'],
  'gallery.images': ['image'],
  'accordion.items': ['accordion-item'],
  'tabs.tabs': ['tab'],
  'cards.cards': ['card'],
};

function slotLabel(slot) {
  const text = String(slot || 'content').replace(/[-_]+/g, ' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}

function isSimpleMode() {
  return document.body.dataset.mode === 'simple';
}

function isPrimitive(type) {
  return !SECTION_CATEGORIES.includes(type.category);
}

function hoverCanvasBlock(id) {
  document.getElementById('preview-frame')?.contentWindow?.postMessage({ type: 'sneeze:hover', id: id == null ? '' : String(id) }, '*');
}

/** Types that only make sense inside their own parent (offered only where a slot names them). */
const CHILD_ONLY = ['accordion-item', 'tab', 'card'];

/** Types that may go into a slot of a block. */
function typesForSlot(parentNode, slot) {
  const named = parentNode?.block_type?.schema?.slot_types?.[slot] || SLOT_TYPES[`${parentNode?.block_type?.slug}.${slot}`] || [];
  return state.blockTypes.filter((t) => {
    if (t.slug === GLOBAL_SLUG) return false;
    if (named.length) return named.includes(t.slug);
    if (CHILD_ONLY.includes(t.slug)) return false;
    if (!isSimpleMode()) return true;
    return t.category !== 'sections' && (!isPrimitive(t) ? true : SIMPLE_PRIMITIVES.includes(t.slug));
  });
}

/** Types offered at the top level of the page. */
function typesForPage() {
  return state.blockTypes.filter((t) => t.slug !== GLOBAL_SLUG && !CHILD_ONLY.includes(t.slug)
    && (!isPrimitive(t) || !isSimpleMode() || SIMPLE_PRIMITIVES.includes(t.slug)));
}

/**
 * Block picker: "+ Add section" on the canvas and "+ Add block" in a slot (canvas or outline).
 * A slot that only takes one type adds it straight away.
 */
function openBlockPicker({ parentId, slot = 'content', index = 0 }) {
  const top = !parentId || parentId === '0' || parentId === 0;
  const parentNode = top ? null : findBlock(parentId);
  const types = top ? typesForPage() : typesForSlot(parentNode, slot);
  if (!types.length) return;
  if (!top && types.length === 1) {
    addBlockAt(types[0].id, parentId, slot, index);
    return;
  }
  const dialog = document.getElementById('modal-add-section');
  const title = document.getElementById('add-section-title');
  const search = document.getElementById('add-section-search');
  const grid = document.getElementById('add-section-grid');
  title.textContent = top ? 'Add a section' : `Add a block to ${parentNode?.block_type?.name || 'this block'} (${slotLabel(slot)})`;
  search.value = '';
  const pick = (type) => {
    dialog.close();
    addBlockAt(type.id, parentId || '0', slot || 'content', index);
  };
  const render = () => {
    const q = search.value.trim().toLowerCase();
    grid.innerHTML = '';
    const groups = [
      ['Sections and content', types.filter((t) => !isPrimitive(t)), top],
      ['Layout and advanced', types.filter(isPrimitive), false],
    ];
    groups.forEach(([label, list, thumbs]) => {
      const shown = list.filter((t) => !q || t.name.toLowerCase().includes(q) || (t.slug || '').includes(q));
      if (!shown.length) return;
      if (groups[0][1].length && groups[1][1].length) {
        const h = document.createElement('h3');
        h.className = 'add-section__heading';
        h.textContent = label;
        grid.appendChild(h);
      }
      const row = document.createElement('div');
      row.className = 'add-section__grid';
      shown.forEach((type) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'add-section__card' + (thumbs ? '' : ' add-section__card--compact');
        btn.innerHTML = '<span class="palette__icon"></span><span></span>';
        btn.firstChild.textContent = type.icon || '■';
        btn.lastChild.textContent = type.name;
        btn.addEventListener('click', () => pick(type));
        row.appendChild(btn);
      });
      grid.appendChild(row);
    });
    if (!grid.children.length) {
      const p = document.createElement('p');
      p.className = 'muted';
      p.textContent = 'No blocks match.';
      grid.appendChild(p);
    }
  };
  search.oninput = render;
  render();
  dialog.showModal();
  search.focus();
}

function openAddSection(spec) {
  openBlockPicker(spec);
}

/** Pro canvas handle: set top/bottom padding or margin for the breakpoint the preview is showing. */
function setBlockPadding(id, side, px, prop = 'padding') {
  if (!['padding', 'margin'].includes(prop)) return;
  const node = findBlock(id);
  if (!node || !['top', 'bottom'].includes(side)) return;
  const bp = { phone: 'mobile', tablet: 'tablet' }[state.device] || 'desktop';
  node.data = node.data || {};
  const design = node.data._design || {};
  const custom = design.custom || {};
  const spacing = { ...(custom[prop] || {}) };
  spacing[bp] = { ...(spacing[bp] || {}), [side]: `${Math.max(0, Math.round(Number(px) || 0))}px` };
  node.data._design = { ...design, custom: { ...custom, on: true, [prop]: spacing } };
  markDirty();
  renderInspector();
}

/** A section is locked when its settings say so, or (unless overridden) when it is a stock section with slots. */
function isLocked(node) {
  const flag = node?.data?._settings?.locked;
  if (typeof flag === 'boolean') return flag;
  return node?.block_type?.category === 'sections' && (node.block_type.schema?.slots || []).length > 0;
}

const UNLOCK_KEY = 'sneeze-unlock-prompt';

function unlockPromptOff() {
  try {
    return localStorage.getItem(UNLOCK_KEY) === 'off';
  } catch {
    return false;
  }
}

/** Gentle prompt before changing the contents of a locked section. Resolves true to go ahead. */
function ensureUnlocked(parentId) {
  const parent = findBlock(parentId);
  if (!parent || !isLocked(parent)) return Promise.resolve(true);
  if (state.mode === 'pro' && unlockPromptOff()) return Promise.resolve(true);
  const dialog = document.getElementById('modal-unlock');
  const never = document.getElementById('unlock-never');
  never.checked = false;
  document.getElementById('unlock-name').textContent = parent.block_type?.name || 'section';
  return new Promise((resolve) => {
    const finish = (ok) => {
      dialog.removeEventListener('close', onClose);
      if (ok) {
        parent.data = parent.data || {};
        parent.data._settings = { ...(parent.data._settings || {}), locked: false };
        if (state.mode === 'pro' && never.checked) {
          try {
            localStorage.setItem(UNLOCK_KEY, 'off');
          } catch {
            /* storage can be unavailable */
          }
        }
      }
      resolve(ok);
    };
    const onClose = () => finish(dialog.returnValue === 'unlock');
    dialog.returnValue = 'cancel';
    dialog.addEventListener('close', onClose);
    dialog.showModal();
  });
}

function setBlockVariant(id, name, value) {
  const node = findBlock(id);
  if (!node) return;
  node.data = node.data || {};
  node.data._variants = { ...(node.data._variants || {}), [name]: value };
  markDirty();
}

function blockAction({ id, action, src }) {
  if (action === 'up') moveBlock(id, -1);
  else if (action === 'down') moveBlock(id, 1);
  else if (action === 'duplicate') duplicateBlock(id);
  else if (action === 'copy') copyBlock(id, false);
  else if (action === 'remove') removeBlock(id);
  else if (action === 'image') changeBlockImage(id, src);
  else if (action === 'edit-global') {
    const node = findBlock(id);
    if (node) editGlobal(Number(node.data?.section_id));
  }
}

/** The image field a clicked or dropped image belongs to: the one whose value matches `src`, else the first. */
function imageFieldOf(node, src) {
  const fields = (node?.block_type?.schema?.fields || []).filter((f) => f.type === 'image');
  if (!fields.length) return null;
  const base = (v) => String(v || '').split('?')[0].split('/').pop();
  return fields.find((f) => src && base(node.data?.[f.name]) === base(src)) || fields[0];
}

/** Set an image field and refresh the canvas (unlike typed text, an image change needs a re-render). */
function setBlockImage(node, field, url) {
  node.data = node.data || {};
  if (node.data[field.name] === url) return;
  node.data[field.name] = url;
  markDirty();
  if (String(state.selectedId) === String(node.id)) renderWrite();
}

/** Swap an image: pick the field whose value matches the clicked src, else the first image field. */
function changeBlockImage(id, src) {
  const node = findBlock(id);
  const field = imageFieldOf(node, src);
  if (!field) return;
  pickMedia((url) => setBlockImage(node, field, url));
}

// ---- Device preview --------------------------------------------------------------------

/** Canvas widths. Phone and tablet sit inside the focal-crop breakpoints (ImageOptimizer::CROP_BREAKPOINTS). */
const DEVICES = { desktop: '100%', tablet: '768px', phone: '390px' };
const CROP_BREAKPOINTS = { sm: 640, md: 1024 };
const DEVICE_KEY = 'sneeze.studio.device';

function cropLabel(width) {
  if (width <= CROP_BREAKPOINTS.sm) return 'small crop';
  if (width <= CROP_BREAKPOINTS.md) return 'medium crop';
  return 'full image';
}

function setDevice(device, { remember = true } = {}) {
  if (!DEVICES[device]) return;
  state.device = device;
  document.body.dataset.device = device;
  document.querySelectorAll('.preview-widths button').forEach((b) => {
    const on = b.dataset.device === device;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-pressed', on ? 'true' : 'false');
  });
  document.getElementById('preview-frame').closest('.preview-stage')?.classList.toggle('is-device', device !== 'desktop');
  fitPreview();
  if (remember) {
    try {
      localStorage.setItem(DEVICE_KEY, device);
    } catch {
      /* storage can be unavailable */
    }
  }
  updatePreviewSize();
  emitStudio('device', device);
}

/**
 * Phone and tablet previews keep their real width, so the page's media queries (and the focal-crop
 * breakpoints) match a device even when the canvas pane is narrower; the frame is scaled down to fit.
 */
function fitPreview() {
  const frame = document.getElementById('preview-frame');
  const stage = document.getElementById('preview-stage');
  if (!frame || !stage) return;
  const css = DEVICES[state.device];
  if (state.device === 'desktop') {
    Object.assign(frame.style, { width: css, height: '', transform: '', transformOrigin: '', flex: '' });
  } else {
    const room = stage.clientWidth - 24;
    const scale = Math.min(1, room > 0 ? room / parseInt(css, 10) : 1);
    Object.assign(frame.style, {
      width: css,
      flex: 'none',
      transformOrigin: 'top center',
      transform: scale < 1 ? `scale(${scale})` : '',
      height: scale < 1 ? `${Math.floor(stage.clientHeight / scale)}px` : '',
    });
  }
  updatePreviewSize();
}

function updatePreviewSize() {
  const label = document.getElementById('preview-size');
  const stage = document.getElementById('preview-stage');
  if (!label || !stage) return;
  // Worked out from the target width: the frame itself animates between sizes.
  const room = Math.max(0, stage.clientWidth - 24);
  const width = state.device === 'desktop' ? room : parseInt(DEVICES[state.device], 10);
  const scale = state.device === 'desktop' || !room ? 1 : Math.min(1, room / width);
  const zoom = scale < 0.995 ? ` · shown at ${Math.round(scale * 100)}%` : '';
  label.textContent = width ? `${width}px${zoom} · ${cropLabel(width)}` : '';
}

function bindDevicePreview() {
  document.querySelectorAll('.preview-widths button').forEach((btn) => {
    btn.addEventListener('click', () => setDevice(btn.dataset.device));
  });
  if (typeof ResizeObserver === 'function') new ResizeObserver(fitPreview).observe(document.getElementById('preview-stage'));
  else window.addEventListener('resize', fitPreview);
  let saved = '';
  try {
    saved = localStorage.getItem(DEVICE_KEY) || '';
  } catch {
    /* storage can be unavailable */
  }
  setDevice(DEVICES[saved] ? saved : 'desktop', { remember: false });
}

// ---- Copy and paste blocks ----------------------------------------------------------------

const CLIP_FALLBACK_KEY = 'sneeze.studio.clip';

function inTextField(target) {
  return !!target?.closest?.('input, textarea, select, [contenteditable="true"], .CodeMirror, .ql-editor');
}

/** Block clip text for the selected block (or `id`), or null. Cut also removes it. */
function copyBlock(id, cut, viaEvent = false) {
  const node = findBlock(id || state.selectedId);
  if (!node || !state.page) return null;
  const text = serializeBlocks(node);
  try {
    localStorage.setItem(CLIP_FALLBACK_KEY, text);
  } catch {
    /* storage can be unavailable */
  }
  // Best effort for the Copy button; real Ctrl+C writes through the copy event instead.
  if (!viaEvent && !cut && navigator.clipboard?.writeText && document.hasFocus()) navigator.clipboard.writeText(text).catch(() => {});
  if (cut) removeBlock(node.id);
  showStatus(toast, cut ? 'Block cut. Paste it on any page.' : 'Block copied. Paste it on any page.');
  return text;
}

/** Paste block clip text after the selected block, or at the end of the page. */
async function pasteBlocks(text) {
  const entries = parseClip(text);
  if (!entries || !state.page) return false;
  const isGlobalPage = state.page.kind === 'global';
  const selected = findBlock(state.selectedId);
  const found = selected ? locate(state.page.blocks || [], selected.id) : null;
  const parentId = found?.node.parent_id ?? found?.parent?.id ?? null;
  if (parentId && !(await ensureUnlocked(parentId))) return false;
  const { nodes, skipped } = inflateBlocks(entries, {
    parentId,
    slot: found ? (found.node.slot || 'content') : 'content',
    nextId: () => state.tempId--,
    resolveType: (entry) => state.blockTypes.find((t) => t.slug === entry.type_slug)
      || state.blockTypes.find((t) => Number(t.id) === Number(entry.type_id) && !entry.type_slug) || null,
    accept: (type, entry) => type.slug !== GLOBAL_SLUG
      || (!isGlobalPage && state.globals.some((g) => g.id === Number(entry.data?.section_id))),
  });
  if (!nodes.length) {
    showStatus(toast, 'Nothing to paste: those blocks do not exist on this site.', true);
    return false;
  }
  const list = found ? found.list : (state.page.blocks = state.page.blocks || []);
  list.splice(found ? found.index + 1 : list.length, 0, ...nodes);
  state.selectedId = nodes[nodes.length - 1].id;
  markDirty();
  renderOutline();
  renderWrite();
  selectBlock(state.selectedId);
  showStatus(toast, skipped ? `Pasted. ${skipped} ${skipped === 1 ? 'block was' : 'blocks were'} skipped (not available here).` : 'Pasted.');
  return true;
}

function bindBlockClipboard() {
  // The canvas iframe is same-origin srcdoc, so it can ask for the clip text inside its own copy event.
  window.sneezeClipboard = {
    copy: (cut) => (studioActive() && state.selectedId ? copyBlock(state.selectedId, !!cut, true) : null),
  };
  const studioActive = () => document.getElementById('workspace-studio')?.classList.contains('is-active')
    && !document.querySelector('dialog[open]');
  const hasTextSelection = () => {
    const sel = window.getSelection?.();
    return !!sel && !sel.isCollapsed && String(sel).length > 0;
  };
  ['copy', 'cut'].forEach((name) => {
    document.addEventListener(name, (e) => {
      if (!studioActive() || inTextField(e.target) || hasTextSelection() || !state.selectedId) return;
      const text = copyBlock(state.selectedId, name === 'cut', true);
      if (!text) return;
      e.clipboardData?.setData('text/plain', text);
      e.preventDefault();
    });
  });
  document.addEventListener('paste', (e) => {
    if (!studioActive() || inTextField(e.target)) return;
    const text = e.clipboardData?.getData('text/plain') || '';
    if (!parseClip(text)) return;
    e.preventDefault();
    e.stopImmediatePropagation(); // media.js would otherwise look at the clipboard too
    pasteBlocks(text);
  }, true);
  document.getElementById('btn-paste-block')?.addEventListener('click', async () => {
    let text = '';
    try {
      text = await navigator.clipboard.readText();
    } catch {
      /* permission denied or unsupported: use the last copy from this browser */
    }
    if (!parseClip(text)) {
      try {
        text = localStorage.getItem(CLIP_FALLBACK_KEY) || '';
      } catch {
        text = '';
      }
    }
    if (!(await pasteBlocks(text))) showStatus(toast, 'No copied block to paste. Select a block and press Ctrl+C first.', true);
  });
}

// ---- Drop files to upload -----------------------------------------------------------------

function hasFileDrag(e) {
  return Array.from(e.dataTransfer?.types || []).includes('Files');
}

/** Upload dropped files; resolves with the stored media items. Rows and totals show in the toast. */
async function uploadDropped(files) {
  const list = Array.from(files || []);
  if (!list.length) return [];
  showStatus(toast, `Uploading ${list.length} ${list.length === 1 ? 'file' : 'files'}…`);
  const items = await media.upload(list, {});
  if (items.length < list.length) {
    showStatus(toast, `${list.length - items.length} of ${list.length} files were not uploaded. See Media for details.`, true);
  }
  return items;
}

/** A file dropped on the canvas: replace the image of the block under the cursor, or just upload. */
async function dropFilesOnBlock({ id, src, files }) {
  const all = Array.from(files || []);
  const images = all.filter((f) => String(f.type).startsWith('image/'));
  const items = await uploadDropped(images.length ? images : all);
  const url = items[0]?.path || items[0]?.url;
  if (!url || !images.length || !id) return;
  // Walk up from the block under the cursor to the first block that has an image field.
  const path = blockPath(id).reverse();
  const node = path.find((n) => imageFieldOf(n, src));
  if (!node) {
    showStatus(toast, 'Uploaded to Media. That block has no image to replace.');
    return;
  }
  setBlockImage(node, imageFieldOf(node, String(node.id) === String(id) ? src : ''), url);
  selectBlock(node.id);
  showStatus(toast, items.length > 1 ? `Image replaced. ${items.length - 1} more added to Media.` : 'Image replaced.');
}

/** Dropping files anywhere in the Studio uploads them instead of letting the browser open them. */
function bindFileDrops() {
  document.addEventListener('dragend', () => document.body.classList.remove('is-block-dragging'), true);
  document.addEventListener('drop', () => document.body.classList.remove('is-block-dragging'), true);
  const active = () => document.getElementById('workspace-studio')?.classList.contains('is-active');
  document.addEventListener('dragover', (e) => {
    if (active() && hasFileDrag(e) && !e.target.closest?.('dialog')) {
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
    }
  });
  document.addEventListener('drop', (e) => {
    if (!active() || !hasFileDrag(e) || e.target.closest?.('dialog')) return;
    e.preventDefault();
    uploadDropped(e.dataTransfer.files);
  });
}

function blockPath(id) {
  const walk = (nodes, trail) => {
    for (const n of nodes) {
      const next = [...trail, n];
      if (String(n.id) === String(id)) return next;
      const hit = walk(n.children || [], next);
      if (hit) return hit;
    }
    return null;
  };
  return walk(state.page?.blocks || [], []) || [];
}

function renderCrumbs() {
  const root = document.getElementById('canvas-crumbs');
  if (!root) return;
  root.innerHTML = '';
  blockPath(state.selectedId).forEach((node, i) => {
    if (i) root.append(' › ');
    const b = document.createElement('button');
    b.type = 'button';
    b.textContent = node.block_type?.name || 'Block';
    b.addEventListener('click', () => selectBlock(node.id));
    root.appendChild(b);
  });
}

function clearOutlineDrop() {
  document.querySelectorAll('.outline-item.is-drop-before, .outline-item.is-drop-after').forEach((el) => {
    el.classList.remove('is-drop-before', 'is-drop-after');
  });
}

/** Move a block next to a sibling in the outline (before or after it). */
function reorderInto(dragId, parentId, slot, targetId, after) {
  if (String(dragId) === String(targetId)) return;
  const dragged = findBlock(dragId);
  if (!dragged || (parentId && isDescendant(dragged, parentId))) return;
  const pid = !parentId || parentId === '0' ? null : parentId;
  const info = siblingList(pid, slot);
  if (!info) return;
  const siblings = info.list.filter(info.filter);
  const at = siblings.findIndex((n) => String(n.id) === String(targetId));
  dropBlock(dragId, pid, slot, at + (after ? 1 : 0));
}

function selectBlock(id) {
  state.selectedId = id;
  renderOutline();
  renderWrite();
  const frame = document.getElementById('preview-frame');
  frame.contentWindow?.postMessage({ type: 'sneeze:highlight', id: String(id) }, '*');
  collab.selectionChanged();
  emitStudio('selection', { id, block: findBlock(id) });
}

function moveBlock(id, dir) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const next = found.index + dir;
  if (next < 0 || next >= found.list.length) return;
  const [item] = found.list.splice(found.index, 1);
  found.list.splice(next, 0, item);
  markDirty();
  renderOutline();
}

function cloneBlockNode(node, parentId) {
  const copy = {
    ...node,
    id: state.tempId,
    parent_id: parentId ?? null,
    data: JSON.parse(JSON.stringify(node.data || {})),
  };
  state.tempId -= 1;
  copy.children = (node.children || []).map((child) => cloneBlockNode(child, copy.id));
  return copy;
}

function duplicateBlock(id) {
  if (!state.page) return;
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const copy = cloneBlockNode(found.node, found.node.parent_id ?? found.parent?.id ?? null);
  found.list.splice(found.index + 1, 0, copy);
  state.selectedId = copy.id;
  markDirty();
  renderOutline();
  renderWrite();
}

function removeBlock(id) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  found.list.splice(found.index, 1);
  if (String(state.selectedId) === String(id)) state.selectedId = null;
  markDirty();
  renderOutline();
  renderWrite();
}

function renderInspector() {
  const node = findBlock(state.selectedId);
  renderDesign(document.getElementById('design-fields'), node, { changed: markDirty, rerender: renderInspector, colors: brand.colors(), pickMedia });
  renderBlockSettings(document.getElementById('block-settings'), node, { changed: markDirty });
}

function renderWrite() {
  renderInspector();
  const box = document.getElementById('write-fields');
  const node = findBlock(state.selectedId);
  if (!node) {
    box.innerHTML = '<p class="muted">Select a block in the outline or preview.</p>';
    return;
  }
  box.innerHTML = '';
  if (isGlobalRef(node)) {
    const section = state.globals.find((g) => g.id === Number(node.data?.section_id)) || null;
    renderGlobalPanel(box, node, section, {
      onEdit: editGlobal,
      onDetach: () => detachGlobal(node.id),
    });
    return;
  }
  const nodeId = node.id;
  renderFields(box, node.block_type?.schema, node.data || {}, (name, value) => {
    // Look the block up live: a save replaces state.page, which would leave `node` detached.
    const live = findBlock(nodeId);
    if (!live) return;
    live.data = live.data || {};
    live.data[name] = value;
    markDirty();
  }, { pickMedia, uploadMedia: uploadDropped, fieldActions: getFieldActions(), runFieldAction: onFieldAction });
  if (state.page?.kind !== 'global') {
    renderMakeGlobal(box, node, { onMake: (name) => makeGlobal(node.id, name) });
  }
}

/* ---- Global sections ---- */

async function loadGlobals() {
  state.globals = (await api('api/globals')).sections;
  renderGlobals();
  if (state.page) {
    syncGlobalBanner();
    // Re-render only when the panel shows section details; elsewhere it would steal focus mid-typing.
    if (isGlobalRef(findBlock(state.selectedId))) renderWrite();
  }
}

function renderGlobals() {
  renderGlobalList(document.getElementById('global-list'), state.globals, {
    onInsert: insertGlobal,
    onEdit: editGlobal,
    canInsert: () => !!state.page && state.page.kind !== 'global',
  });
}

function currentGlobal() {
  return state.page?.kind === 'global' ? state.globals.find((g) => g.id === state.page.id) || null : null;
}

function syncGlobalBanner() {
  const back = state.returnPageId ? state.pages.find((p) => p.id === state.returnPageId) : null;
  showGlobalBanner(currentGlobal(), state.page || {}, back?.title || '');
}

function bindGlobals() {
  bindGlobalBanner({
    onName: (value) => {
      const field = document.getElementById('page-title');
      field.value = value;
      field.dispatchEvent(new Event('input', { bubbles: true }));
    },
    onUpdate: () => updateGlobalPages(),
    onBack: () => leaveGlobal(),
    onDelete: () => deleteGlobal(),
  });
}

async function leaveGlobal() {
  const target = state.pages.find((p) => p.id === state.returnPageId) || state.pages.find((p) => !p.archived_at);
  if (target) await openPage(target.id);
}

async function editGlobal(id) {
  if (!id || !state.page) return;
  if (state.page.kind !== 'global') state.returnPageId = state.page.id;
  await openPage(id);
}

async function insertGlobal(section) {
  const type = state.blockTypes.find((t) => t.slug === GLOBAL_SLUG);
  if (!type || !state.page || state.page.kind === 'global') return;
  const node = createBlockNode(type, null, 'content');
  node.data = { section_id: section.id };
  state.page.blocks = state.page.blocks || [];
  const selected = state.selectedId ? locate(state.page.blocks, state.selectedId) : null;
  if (selected && !selected.parent) selected.list.splice(selected.index + 1, 0, node);
  else state.page.blocks.push(node);
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

async function makeGlobal(id, name) {
  const found = locate(state.page.blocks || [], id);
  const type = state.blockTypes.find((t) => t.slug === GLOBAL_SLUG);
  if (!found || !type) return;
  if (!name) {
    showStatus(toast, 'Name the section first', true);
    return;
  }
  try {
    const data = await api('api/globals', { method: 'POST', body: JSON.stringify({ name, blocks: [found.node] }) });
    Object.assign(found.node, {
      block_type_id: type.id,
      block_type: type,
      data: { section_id: data.section.id },
      children: [],
    });
    await loadGlobals();
    markDirty();
    renderOutline();
    renderWrite();
    showStatus(toast, `${name} is now a global section`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function detachGlobal(id) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  try {
    const data = await api(`api/pages/${Number(found.node.data?.section_id)}`);
    const copies = (data.page.blocks || []).map((block) => cloneBlockNode(block, found.node.parent_id ?? null));
    copies.forEach((copy) => { copy.slot = found.node.slot; });
    found.list.splice(found.index, 1, ...copies);
    state.selectedId = copies[0]?.id ?? null;
    markDirty();
    await loadGlobals();
    renderOutline();
    renderWrite();
    showStatus(toast, 'Detached. This page now has its own copy.');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function updateGlobalPages() {
  const section = currentGlobal();
  if (!section) return;
  await saveDraft(true);
  try {
    const data = await api(`api/globals/${section.id}/publish`, { method: 'POST', body: '{}' });
    await loadGlobals();
    const n = data.pages?.length || 0;
    showStatus(toast, n ? `Updated ${n} published page${n === 1 ? '' : 's'}` : 'Saved. No published page uses it yet.');
    setSaveState('Saved');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function deleteGlobal() {
  const section = currentGlobal();
  if (!section) return;
  if (!window.confirm(`Delete the global section ${section.name}? It stays in the trash for 30 days.`)) return;
  try {
    await api(`api/globals/${section.id}`, { method: 'DELETE' });
    state.dirty = false;
    await loadGlobals();
    await leaveGlobal();
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

function renderCode() {
  const wrap = document.getElementById('code-wrap');
  const target = document.getElementById('code-target').value;
  const mode = target.endsWith('css')
    ? 'css'
    : target.endsWith('js')
      ? { name: 'javascript', typescript: true }
      : 'htmlmixed';
  const value = codeValue(target);
  if (!visualEditorsEnabled() || typeof window.CodeMirror !== 'function') {
    state.codeEditor = null;
    wrap.innerHTML = '';
    const area = document.createElement('textarea');
    area.className = 'code-textarea code-fallback';
    area.rows = 24;
    area.spellcheck = false;
    area.value = value;
    area.addEventListener('input', () => {
      applyCodeValue(document.getElementById('code-target').value, area.value);
    });
    wrap.appendChild(area);
    return;
  }
  if (!state.codeEditor || !wrap.querySelector('.CodeMirror')) {
    wrap.innerHTML = '';
    state.codeEditor = window.CodeMirror(wrap, {
      value,
      mode,
      lineNumbers: true,
      lineWrapping: true,
    });
    state.codeEditor.on('change', (instance, change) => {
      if (change.origin === 'setValue') return;
      applyCodeValue(document.getElementById('code-target').value, instance.getValue());
    });
  } else {
    state.codeEditor.setOption('mode', mode);
    if (state.codeEditor.getValue() !== value) {
      state.codeEditor.setValue(value);
    }
  }
  setTimeout(() => state.codeEditor.refresh(), 30);
}

function codeValue(target) {
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id) || state.templates[0];
  switch (target) {
    case 'block-html': return node?.block_type?.html || '';
    case 'block-css': return node?.block_type?.css || '';
    case 'block-js': return node?.block_type?.js || '';
    case 'template-html': return template?.html || '';
    case 'template-css': return template?.css || '';
    case 'template-js': return template?.js || '';
    case 'page-css': return state.page?.custom_css || '';
    case 'page-js': return state.page?.custom_js || '';
    default: return '';
  }
}

function applyCodeValue(target, value) {
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id);
  if (target === 'page-css' && state.page) {
    state.page.custom_css = value;
    markDirty();
  } else if (target === 'page-js' && state.page) {
    state.page.custom_js = value;
    markDirty();
  } else if (target.startsWith('block-') && node?.block_type) {
    const key = target.replace('block-', '');
    node.block_type[key] = value;
    const t = state.blockTypes.find((x) => x.id === node.block_type.id);
    if (t) t[key] = value;
    markDirty();
  } else if (target.startsWith('template-') && template) {
    template[target.replace('template-', '')] = value;
    markDirty();
  }
}

async function saveCodeTarget() {
  if (!isAdmin()) return;
  const target = document.getElementById('code-target').value;
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id);
  try {
    if (target.startsWith('block-') && node) {
      await api(`api/block-types/${node.block_type.id}`, {
        method: 'PUT',
        body: JSON.stringify(node.block_type),
      });
      await loadTypes();
    } else if (target.startsWith('template-') && template) {
      await api(`api/templates/${template.id}`, {
        method: 'PUT',
        body: JSON.stringify(template),
      });
      await loadTemplates();
    }
    await saveDraft(false);
    showStatus(toast, 'Saved definition');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function refreshPreview() {
  if (!state.page) return;
  const seq = (state.previewSeq = (state.previewSeq || 0) + 1);
  try {
    const data = await api(`api/pages/${state.page.id}/preview`, {
      method: 'POST',
      body: JSON.stringify({
        title: state.page.title,
        slug: state.page.slug,
        seo_description: state.page.seo_description,
        template_id: state.page.template_id,
        custom_css: state.page.custom_css,
        custom_js: state.page.custom_js,
        header_mode: state.page.header_mode,
        footer_mode: state.page.footer_mode,
        header_html: state.page.header_html,
        footer_html: state.page.footer_html,
        og_title: state.page.og_title || '',
        og_image: state.page.og_image || '',
        og_image_alt: state.page.og_image_alt || '',
        canonical_url: state.page.canonical_url || '',
        schema_json: state.page.schema_json || '',
        noindex: !!state.page.noindex,
        disabled_stylesheet_ids: state.page.disabled_stylesheet_ids || [],
        disabled_script_ids: state.page.disabled_script_ids || [],
        lang: state.page.lang || '',
        template: state.templates.find((t) => t.id === state.page.template_id) || null,
        blocks: state.page.blocks,
      }),
    });
    if (seq !== state.previewSeq) return; // a newer request superseded this one
    const frame = document.getElementById('preview-frame');
    const active = frame.contentDocument?.activeElement;
    if (active?.closest?.('[contenteditable="true"]')) return; // never replace a field being typed in
    frame.srcdoc = data.html;
    frame.onload = () => {
      syncFrameFlags();
      if (state.selectedId) {
        frame.contentWindow?.postMessage({ type: 'sneeze:highlight', id: String(state.selectedId) }, '*');
      }
    };
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function saveDraft(silent) {
  if (!state.page || state.saving) return;
  state.saving = true;
  const revAtStart = state.rev || 0;
  setSaveState('Saving…');
  try {
    const data = await api(`api/pages/${state.page.id}`, {
      method: 'PUT',
      body: JSON.stringify({
        title: state.page.title,
        slug: state.page.slug,
        seo_title: state.page.seo_title || state.page.title,
        seo_description: state.page.seo_description,
        template_id: state.page.template_id,
        custom_css: state.page.custom_css,
        custom_js: state.page.custom_js,
        header_mode: state.page.header_mode,
        footer_mode: state.page.footer_mode,
        header_html: state.page.header_html,
        footer_html: state.page.footer_html,
        og_title: state.page.og_title || '',
        og_image: state.page.og_image || '',
        og_image_alt: state.page.og_image_alt || '',
        canonical_url: state.page.canonical_url || '',
        schema_json: state.page.schema_json || '',
        noindex: !!state.page.noindex,
        publish_at: state.page.publish_at || '',
        unpublish_at: state.page.unpublish_at || '',
        disabled_stylesheet_ids: state.page.disabled_stylesheet_ids || [],
        disabled_script_ids: state.page.disabled_script_ids || [],
        ...(state.page.lang !== undefined ? { lang: state.page.lang } : {}),
        ...(state.page.translation_of !== undefined ? { translation_of: state.page.translation_of } : {}),
        ...(state.page.meta ? { meta: state.page.meta } : {}),
        blocks: state.page.blocks,
      }),
    });
    let prevSelected = state.selectedId;
    const editedMeanwhile = (state.rev || 0) !== revAtStart;
    // Blocks added since the last save carry temporary ids; the server hands back real ones.
    let idsChanged = false;
    if (!editedMeanwhile) {
      const walk = (a, b) => (a || []).forEach((n, i) => {
        if (!b?.[i]) return;
        if (String(n.id) !== String(b[i].id)) {
          idsChanged = true;
          if (String(n.id) === String(prevSelected)) prevSelected = b[i].id;
        }
        walk(n.children, b[i].children);
      });
      walk(state.page.blocks, data.page.blocks);
    }
    // Edits typed while the request was in flight are newer than the response: keep them.
    state.page = editedMeanwhile ? { ...data.page, blocks: state.page.blocks } : data.page;
    applyLocalTypes(state.page.blocks || []);
    if (!state.undoOpen) state.baseline = snapPage();
    if (!findBlock(prevSelected)) {
      state.selectedId = state.page.blocks?.[0]?.id ?? null;
    } else {
      state.selectedId = prevSelected;
    }
    if (idsChanged) {
      // Inspector and preview still point at the old temporary ids.
      renderWrite();
      refreshPreview();
    }
    state.dirty = editedMeanwhile;
    if (editedMeanwhile) scheduleSave();
    setSaveState(editedMeanwhile ? 'Unsaved' : isArchivedPage(state.page) ? 'Archived' : 'Saved');
    syncPageActions();
    await loadPages();
    renderOutline();
    const key = refKey(state.page.blocks);
    if (state.page.kind === 'global' || key !== state.refKey) {
      state.refKey = key;
      await loadGlobals().catch(() => {});
    }
    collab.noteSaved(state.page);
    emitStudio('saved', state.page);
    if (!silent) showStatus(toast, 'Draft saved');
  } catch (e) {
    setSaveState('Save failed');
    showStatus(toast, e.message, true);
  } finally {
    state.saving = false;
  }
}

async function archiveOrRestorePage() {
  const page = state.page;
  if (!page || isHomePage(page)) return;
  if (isArchivedPage(page)) {
    if (!window.confirm(`Restore ${page.title} as a draft? It stays off the site until you publish it.`)) return;
    try {
      const data = await api(`api/pages/${page.id}/restore`, { method: 'POST' });
      state.page = { ...state.page, ...data.page, blocks: state.page.blocks };
      await loadPages();
      document.getElementById('btn-live').classList.add('hidden');
      setSaveState('Draft');
      syncPageActions();
      await refreshPreview();
      showStatus(toast, 'Page restored as a draft');
    } catch (e) {
      showStatus(toast, e.message, true);
    }
    return;
  }
  try {
    if (state.dirty) {
      await saveDraft(true);
      if (state.dirty) return;
    }
    const choice = await askBeforeRemoving(page);
    if (!choice.proceed) return;
    await api(`api/pages/${page.id}/archive`, { method: 'POST', body: JSON.stringify({ redirect_to: choice.redirectTo }) });
    const leftId = page.id;
    state.dirty = false;
    await loadPages();
    await openNextActive(leftId);
    pushToast(`Archived ${page.title}. Its live page is removed.`, {
      undo: () => undoArchive(page),
    });
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

/** Put an archived page back as a draft and open it again. */
async function undoArchive(page) {
  try {
    await api(`api/pages/${page.id}/restore`, { method: 'POST' });
    await loadPages();
    await openPage(page.id);
    showStatus(toast, `${page.title} is back as a draft`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function duplicateCurrentPage() {
  const page = state.page;
  if (!page) return;
  try {
    await flushUndoables();
    if (state.dirty) {
      await saveDraft(true);
      if (state.dirty) return;
    }
    const copy = (await api(`api/pages/${page.id}/duplicate`, { method: 'POST' })).page;
    await loadPages();
    await openPage(copy.id);
    showStatus(toast, `Duplicated as ${copy.title}`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

async function deleteCurrentPage() {
  const page = state.page;
  if (!page || isHomePage(page) || !isAdmin()) return;
  try {
    // Save first, so Undo brings back the page as it was a moment ago.
    if (state.dirty && !(await flushSave())) return;
    const leftId = page.id;
    state.dirty = false;
    state.page = null;
    // The page disappears now; the server delete runs when the Undo toast closes.
    state.pendingDeletes.add(leftId);
    await loadPages();
    await openNextActive(leftId);
    undoable({
      message: `Deleted ${page.title}`,
      commit: async () => {
        try {
          await api(`api/pages/${leftId}`, { method: 'DELETE', keepalive: true });
        } finally {
          state.pendingDeletes.delete(leftId);
        }
        notifications?.refresh();
      },
      onUndo: async () => {
        state.pendingDeletes.delete(leftId);
        await loadPages();
        await openPage(leftId);
        showStatus(toast, `${page.title} is back`);
      },
      onError: async (error) => {
        await loadPages();
        showStatus(toast, `${page.title} could not be deleted: ${error.message}`, true);
      },
    });
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

function pageFile(slug) {
  return !slug || slug === 'index' ? 'index.html' : `${slug}.html`;
}

/**
 * When the slug changed since the page was last published, ask what to do with the old
 * address. Resolves to 'redirect', 'delete', or null when the person closes the dialog.
 */
function askOldSlugAction(page) {
  const from = page?.published_slug;
  if (!from || from === page.slug) return Promise.resolve('redirect');
  const dialog = document.getElementById('modal-old-slug');
  document.getElementById('old-slug-from').textContent = pageFile(from);
  document.getElementById('old-slug-to').textContent = pageFile(page.slug);
  return new Promise((resolve) => {
    let choice = null;
    const pick = (value) => () => {
      choice = value;
      dialog.close();
    };
    const redirectBtn = document.getElementById('btn-old-slug-redirect');
    const deleteBtn = document.getElementById('btn-old-slug-delete');
    const onRedirect = pick('redirect');
    const onDelete = pick('delete');
    redirectBtn.addEventListener('click', onRedirect);
    deleteBtn.addEventListener('click', onDelete);
    dialog.addEventListener('close', () => {
      redirectBtn.removeEventListener('click', onRedirect);
      deleteBtn.removeEventListener('click', onDelete);
      resolve(choice);
    }, { once: true });
    dialog.showModal();
  });
}

/**
 * Warn about broken links before publishing. Resolves true to go ahead. A failed check never
 * blocks publishing.
 */
async function confirmLinks(url, kind = 'links') {
  let pages;
  try {
    pages = (await api(url)).pages.filter((p) => p.issues.length);
  } catch {
    return true;
  }
  if (!pages.length) return true;
  const a11y = kind === 'a11y';
  const labels = a11y ? {
    missing_alt: 'Missing alt text',
    skipped_heading: 'Skipped heading level',
    multiple_h1: 'Several main headings',
    empty_link: 'Link without text',
    empty_button: 'Button without text',
    vague_link: 'Vague link text',
    unlabelled_field: 'Field without label',
    missing_lang: 'No page language',
    low_contrast: 'Low contrast',
  } : {
    missing_page: 'No such page',
    archived_page: 'Archived page',
    unpublished_page: 'Not published yet',
    missing_media: 'Missing media',
    missing_file: 'Missing file',
  };
  document.getElementById('link-check-title').textContent = a11y ? 'Some accessibility issues found' : 'Some links look broken';
  document.getElementById('link-check-lead').textContent = a11y
    ? 'These can make the page hard to use for some visitors. You can still publish and fix them later.'
    : 'Visitors would hit these after publishing. You can still publish and fix them later.';
  const list = document.getElementById('link-check-list');
  list.innerHTML = pages.map((p) => `
    <h3 class="media-detail__heading">${escapeHtml(p.title)}</h3>
    <ul class="media-detail__usage">${p.issues.map((i) =>
      `<li><strong>${labels[i.type] ?? 'Issue'}</strong> <code>${escapeHtml(i.url ?? i.target ?? '')}</code> <span class="muted">${escapeHtml(i.message)}</span></li>`
    ).join('')}</ul>`).join('');
  const dialog = document.getElementById('modal-link-check');
  return new Promise((resolve) => {
    let go = false;
    const publish = document.getElementById('btn-link-check-publish');
    const cancel = document.getElementById('btn-link-check-cancel');
    const onPublish = () => { go = true; dialog.close(); };
    const onCancel = () => dialog.close();
    publish.addEventListener('click', onPublish);
    cancel.addEventListener('click', onCancel);
    dialog.addEventListener('close', () => {
      publish.removeEventListener('click', onPublish);
      cancel.removeEventListener('click', onCancel);
      resolve(go);
    }, { once: true });
    dialog.showModal();
  });
}

const PUBLISH_BATCH_SIZE = 10;

/** Publish all one batch at a time, so the settings page can show how far it is. */
async function publishAllWithProgress(full) {
  const bar = document.getElementById('publish-all-progress');
  const label = document.getElementById('publish-all-status');
  const show = (text, value, max) => {
    bar.classList.remove('hidden');
    label.classList.remove('hidden');
    bar.max = max || 1;
    bar.value = value;
    label.textContent = text;
  };
  try {
    show('Starting…', 0, 1);
    const plan = await api('api/publish-all/start', { method: 'POST', body: JSON.stringify({ full }) });
    const ids = plan.pages.map((p) => p.id);
    let built = 0;
    let skipped = 0;
    for (let i = 0; i < ids.length; i += PUBLISH_BATCH_SIZE) {
      const slice = ids.slice(i, i + PUBLISH_BATCH_SIZE);
      show(`Publishing ${Math.min(i + 1, ids.length)}–${Math.min(i + slice.length, ids.length)} of ${ids.length}…`, i, ids.length);
      const data = await api('api/publish-all/batch', { method: 'POST', body: JSON.stringify({ ids: slice, full }) });
      data.results.forEach((r) => { if (r.skipped) skipped += 1; else built += 1; });
    }
    show('Writing sitemap and deploying…', ids.length, ids.length);
    await api('api/publish-all/finish', { method: 'POST', body: JSON.stringify({ ids }) });
    const note = skipped ? ` (${built} rebuilt, ${skipped} unchanged)` : '';
    showStatus(toast, `Published ${ids.length} pages${note}`);
  } finally {
    bar.classList.add('hidden');
    label.classList.add('hidden');
  }
}

/** The pre-publish screen for Publish all. Resolves true when there is nothing to show or the person goes ahead. */
async function confirmPreflight() {
  const label = document.getElementById('publish-all-status');
  label.classList.remove('hidden');
  label.textContent = 'Checking the site…';
  let report;
  try {
    report = await api('api/publish-preflight');
  } catch {
    return true;
  } finally {
    label.classList.add('hidden');
  }
  if (report.clean) return true;
  const hints = {
    links: 'Visitors would hit these after publishing.',
    alt: 'Screen readers cannot describe these images.',
    a11y: 'These can make a page hard to use for some visitors.',
    seo: 'Search results and shared links will fall back to defaults.',
    privacy: `Based on: ${(report.regimes || []).join(', ')}. A prompt to look, not legal advice.`,
    new_pages: 'Publish all also publishes pages that are still drafts.',
  };
  document.getElementById('link-check-title').textContent = 'Before you publish';
  document.getElementById('link-check-lead').textContent = `Checked ${report.pages} pages. You can still publish and fix these later.`;
  document.getElementById('link-check-list').innerHTML = Object.entries(report.groups).map(([key, group]) => `
    <h3 class="media-detail__heading">${escapeHtml(group.label)} (${group.items.length})</h3>
    <p class="muted">${escapeHtml(hints[key] || '')}</p>
    <ul class="media-detail__usage">${group.items.map((i) =>
      `<li${i.severity ? ` data-severity="${escapeHtml(i.severity)}"` : ''}><strong>${escapeHtml(i.title)}</strong> ${i.severity && i.severity !== 'warning' ? `<span class="muted">[${escapeHtml(i.severity)}]</span> ` : ''}<span class="muted">${escapeHtml(i.detail)}</span>${i.fix_url ? ` <a href="${/^https:/.test(i.fix_url) ? escapeHtml(i.fix_url) : '#' + escapeHtml(i.fix_url)}"${/^https:/.test(i.fix_url) ? ' target="_blank" rel="noopener"' : ''}>Fix</a>` : ''}</li>`
    ).join('')}</ul>`).join('')
    + ((report.privacy_notes || []).length ? `<h3 class="media-detail__heading">Browser storage that needs no consent</h3><ul class="media-detail__usage">${report.privacy_notes.map((n) => `<li class="muted">${escapeHtml(n)}</li>`).join('')}</ul>` : '');
  const dialog = document.getElementById('modal-link-check');
  return new Promise((resolve) => {
    let go = false;
    const publish = document.getElementById('btn-link-check-publish');
    const cancel = document.getElementById('btn-link-check-cancel');
    const onPublish = () => { go = true; dialog.close(); };
    const onCancel = () => dialog.close();
    publish.addEventListener('click', onPublish);
    cancel.addEventListener('click', onCancel);
    dialog.addEventListener('close', () => {
      publish.removeEventListener('click', onPublish);
      cancel.removeEventListener('click', onCancel);
      resolve(go);
    }, { once: true });
    dialog.showModal();
  });
}

/** Expiring preview links for the open page. */
async function openSharePreview() {
  const page = state.page;
  if (!page || isArchivedPage(page)) return;
  document.getElementById('share-preview-new').classList.add('hidden');
  document.getElementById('share-preview-label').value = '';
  document.getElementById('modal-share-preview').dataset.pageId = String(page.id);
  document.getElementById('modal-share-preview').showModal();
  await loadShareLinks(page.id);
}

async function loadShareLinks(pageId) {
  const list = document.getElementById('share-preview-list');
  try {
    const data = await api(`api/pages/${pageId}/shares`);
    const live = data.links.filter((l) => !l.expired && !l.revoked);
    list.innerHTML = live.length ? live.map((l) => `
      <li>${escapeHtml(l.label || 'Preview link')} <span class="muted">expires ${escapeHtml(l.expires_at)} UTC</span>
        <button type="button" class="btn btn--ghost btn--sm" data-revoke-share="${l.id}">Revoke</button></li>`).join('')
      : '<li class="muted">No active links.</li>';
  } catch (err) {
    list.innerHTML = `<li class="muted">${escapeHtml(err.message)}</li>`;
  }
}

function bindSharePreview() {
  document.getElementById('btn-share-preview').addEventListener('click', openSharePreview);
  const dialog = document.getElementById('modal-share-preview');
  document.getElementById('btn-share-preview-create').addEventListener('click', async () => {
    const pageId = Number(dialog.dataset.pageId);
    try {
      const link = await api(`api/pages/${pageId}/shares`, {
        method: 'POST',
        body: JSON.stringify({
          ttl: Number(document.getElementById('share-preview-ttl').value),
          label: document.getElementById('share-preview-label').value,
        }),
      });
      const input = document.getElementById('share-preview-url');
      input.value = link.url;
      document.getElementById('share-preview-new').classList.remove('hidden');
      input.select();
      await loadShareLinks(pageId);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  document.getElementById('btn-share-preview-copy').addEventListener('click', async () => {
    const input = document.getElementById('share-preview-url');
    try {
      await navigator.clipboard.writeText(input.value);
      showStatus(toast, 'Link copied');
    } catch {
      input.select();
    }
  });
  document.getElementById('share-preview-list').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-revoke-share]');
    if (!btn) return;
    const pageId = Number(dialog.dataset.pageId);
    try {
      await api(`api/pages/${pageId}/shares/${btn.dataset.revokeShare}`, { method: 'DELETE' });
      await loadShareLinks(pageId);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

function movedMessage(moved) {
  if (!moved) return '';
  if (moved.action === 'redirect') return ` ${moved.from} now redirects here.`;
  if (moved.action === 'delete') return ` ${moved.from} was removed.`;
  return ` ${moved.from} now belongs to another page and was left alone.`;
}

async function publishPage() {
  if (state.page?.kind === 'global') return updateGlobalPages();
  if (!state.page || isArchivedPage(state.page)) return;
  await saveDraft(true);
  if (!(await confirmLinks(`api/pages/${state.page.id}/link-check`))) return;
  if (!(await confirmLinks(`api/pages/${state.page.id}/a11y-check`, 'a11y'))) return;
  const oldSlugAction = await askOldSlugAction(state.page);
  if (!oldSlugAction) return;
  try {
    const data = await api(`api/pages/${state.page.id}/publish`, {
      method: 'POST',
      body: JSON.stringify({ old_slug_action: oldSlugAction }),
    });
    state.page.status = 'published';
    state.page.archived_at = null;
    state.page.publish_at = null;
    syncSocialForm();
    state.page.published_slug = data.page?.published_slug ?? state.page.slug;
    setSaveState('Published');
    syncPageActions();
    const live = document.getElementById('btn-live');
    live.href = liveHref(data.url);
    live.classList.remove('hidden');
    showStatus(toast, `Published to ${data.path}.${movedMessage(data.moved)}`);
    emitStudio('publish', { page: state.page, path: data.path, url: data.url });
  } catch (e) {
    showStatus(toast, e.message, true);
    notifications?.refresh();
  }
}

const revisionHistory = { pageId: null, revisions: [], selectedId: null, loadToken: 0 };

function formatBytes(bytes) {
  if (bytes < 1024) return `${bytes} B`;
  return `${(bytes / 1024).toFixed(1)} KB`;
}

function formatRevisionTime(createdAt) {
  // SQLite datetime('now') is UTC without a zone marker.
  const date = new Date(`${String(createdAt).replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? String(createdAt) : date.toLocaleString();
}

function renderHistoryList() {
  const list = document.getElementById('history-list');
  if (!revisionHistory.revisions.length) {
    list.innerHTML = '<li class="muted">This page has not been published yet.</li>';
    return;
  }
  list.innerHTML = revisionHistory.revisions.map((rev, index) => {
    const current = rev.id === revisionHistory.selectedId ? 'true' : 'false';
    const who = rev.created_by_name ? escapeHtml(rev.created_by_name) : 'system';
    const live = index === 0 ? ' · live' : '';
    const htmlOnly = rev.has_draft ? '' : ' · live page only';
    const pin = rev.pinned ? ' · pinned' : '';
    const name = rev.label ? `<span class="history-list__name">${escapeHtml(rev.label)}</span>` : '';
    return `<li><button type="button" data-revision-id="${rev.id}" aria-current="${current}">
      ${name}<span class="history-list__when">${escapeHtml(formatRevisionTime(rev.created_at))}</span>
      <span class="history-list__meta">${who} · ${formatBytes(rev.bytes)}${live}${pin}${htmlOnly}</span>
    </button></li>`;
  }).join('');
}

/** Published address as a full URL: relative ones (about.html) belong to the site, not to the studio panel URL. */
function liveHref(url) {
  return new URL(url, siteBaseHref()).href;
}

function siteBaseHref() {
  return new URL(appUrl('../'), window.location.href).href;
}

function withBaseHref(html) {
  const base = `<base href="${escapeHtml(siteBaseHref()).replace(/"/g, '&quot;')}">`;
  if (/<head[^>]*>/i.test(html)) return html.replace(/<head[^>]*>/i, (m) => `${m}${base}`);
  return base + html;
}

async function selectRevision(id) {
  revisionHistory.selectedId = id;
  renderHistoryList();
  const restoreBtn = document.getElementById('btn-history-restore');
  const meta = document.getElementById('history-meta');
  const frame = document.getElementById('history-frame');
  const latestId = revisionHistory.revisions[0]?.id ?? null;
  restoreBtn.disabled = true;
  meta.textContent = 'Loading…';
  const token = ++revisionHistory.loadToken;
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/revisions/${id}`);
    if (token !== revisionHistory.loadToken) return;
    const rev = data.revision;
    frame.srcdoc = withBaseHref(rev.html);
    const who = rev.created_by_name || 'system';
    const name = rev.label ? `“${rev.label}” · ` : '';
    meta.textContent = `${name}Published ${formatRevisionTime(rev.created_at)} by ${who}${rev.id === latestId ? ' (live now)' : ''}`;
    restoreBtn.disabled = rev.id === latestId;
    syncHistoryActions(rev);
  } catch (e) {
    if (token !== revisionHistory.loadToken) return;
    meta.textContent = e.message;
    frame.srcdoc = '';
  }
}

async function openHistory() {
  const page = state.page;
  if (!page || isArchivedPage(page)) return;
  revisionHistory.pageId = page.id;
  revisionHistory.revisions = [];
  revisionHistory.selectedId = null;
  document.getElementById('history-frame').srcdoc = '';
  document.getElementById('history-meta').textContent = 'Loading…';
  document.getElementById('btn-history-restore').disabled = true;
  document.getElementById('history-list').innerHTML = '';
  document.getElementById('history-actions').hidden = true;
  closeCompare();
  showHistoryTab('published');
  document.getElementById('modal-history').showModal();
  try {
    const data = await api(`api/pages/${page.id}/revisions`);
    revisionHistory.revisions = data.revisions || [];
    renderHistoryList();
    if (revisionHistory.revisions.length) {
      await selectRevision(revisionHistory.revisions[0].id);
    } else {
      document.getElementById('history-meta').textContent = 'Publish this page to start its history.';
    }
  } catch (e) {
    document.getElementById('history-meta').textContent = e.message;
  }
}

async function rollBackToSelected() {
  const id = revisionHistory.selectedId;
  const rev = revisionHistory.revisions.find((r) => r.id === id);
  if (!rev || !state.page || state.page.id !== revisionHistory.pageId) return;
  const when = formatRevisionTime(rev.created_at);
  const question = rev.has_draft
    ? `Put the version published ${when} back on the live site and in the editor? Unpublished changes to this page's draft will be replaced.`
    : `Put the version published ${when} back on the live site? This version was published before drafts were saved with each publish, so your draft stays as it is and publishing again replaces this rollback.`;
  if (!window.confirm(question)) return;
  const oldSlugAction = await askOldSlugAction(state.page);
  if (!oldSlugAction) return;
  const restoreBtn = document.getElementById('btn-history-restore');
  restoreBtn.disabled = true;
  // A pending autosave would write the old draft back over the restored one.
  if (rev.has_draft) clearTimeout(state.saveTimer);
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/revisions/${id}/restore`, {
      method: 'POST',
      body: JSON.stringify({ old_slug_action: oldSlugAction }),
    });
    revisionHistory.revisions = data.revisions || [];
    if (data.draft_restored) {
      // The server replaced the draft, so drop local edits and reload the editor from it.
      state.dirty = false;
      await openPage(revisionHistory.pageId);
    }
    state.page.status = 'published';
    state.page.published_slug = data.page?.published_slug ?? state.page.slug;
    setSaveState('Published');
    syncPageActions();
    const live = document.getElementById('btn-live');
    live.href = liveHref(data.url);
    live.classList.remove('hidden');
    await loadPages();
    await selectRevision(revisionHistory.revisions[0]?.id ?? id);
    let message = `Rolled back ${data.path} to the version from ${when}`;
    if (data.draft_restored) message += ', draft included';
    if (data.skipped_blocks) message += ` (${data.skipped_blocks} block${data.skipped_blocks === 1 ? '' : 's'} of a deleted type left out)`;
    showStatus(toast, `${message}.${movedMessage(data.moved)}`);
  } catch (e) {
    restoreBtn.disabled = false;
    showStatus(toast, e.message, true);
  }
}

// ---- History: names, pins, compare and draft checkpoints ----

const checkpointHistory = { checkpoints: [], selectedId: null, loadToken: 0 };

function revisionLabel(rev) {
  const name = rev.label ? `“${rev.label}” ` : '';
  return `${name}${formatRevisionTime(rev.created_at)}`;
}

function syncHistoryActions(rev) {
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

function patchRevision(updated) {
  const i = revisionHistory.revisions.findIndex((r) => r.id === updated.id);
  if (i >= 0) revisionHistory.revisions[i] = { ...revisionHistory.revisions[i], ...updated };
  renderHistoryList();
}

async function setRevisionMeta(patch) {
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

async function nameSelectedRevision() {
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

async function toggleSelectedPin() {
  const rev = revisionHistory.revisions.find((r) => r.id === revisionHistory.selectedId);
  if (rev) await setRevisionMeta({ pinned: !rev.pinned });
}

function closeCompare() {
  document.getElementById('history-compare').hidden = true;
  document.getElementById('history-frame').hidden = false;
}

async function runCompare() {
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

function showHistoryTab(name) {
  const drafts = name === 'drafts';
  document.getElementById('history-published').hidden = drafts;
  document.getElementById('history-drafts').hidden = !drafts;
  document.getElementById('history-tab-published').setAttribute('aria-selected', drafts ? 'false' : 'true');
  document.getElementById('history-tab-drafts').setAttribute('aria-selected', drafts ? 'true' : 'false');
  if (drafts) loadCheckpoints();
}

const CHECKPOINT_KINDS = { auto: 'Automatic', manual: 'Saved by you', 'before-restore': 'Before a restore' };

function renderCheckpointList() {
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

async function loadCheckpoints() {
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

async function selectCheckpoint(id) {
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

async function saveCheckpointNow() {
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

async function restoreSelectedCheckpoint() {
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

function bindHistoryExtras() {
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


function pickMedia(cb, options = {}) {
  return media.pick(options).then((item) => {
    if (item && typeof cb === 'function') cb(item.path || item.url);
    return item;
  });
}

function bindLibrary() {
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

function renderLibrary(selected = null, kind = null) {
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

function mountLibraryCode(form) {
  form.querySelectorAll('textarea[name="html"], textarea[name="css"], textarea[name="js"]').forEach((el) => {
    bindCodeTextarea(el, el.name);
  });
}

function libraryForm(item, kind) {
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

function readLibraryForm(root, item, kind) {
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

async function loadDesign() {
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

function renderAssetEditors(containerId, items, field, kind) {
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

function bindDesign() {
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

let resetPasswordUserId = null;

function bindPasswordForms() {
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

function openResetPassword(user) {
  resetPasswordUserId = user.id;
  document.getElementById('reset-password-form').reset();
  document.getElementById('reset-password-username').textContent = user.username;
  document.getElementById('modal-reset-password').showModal();
}

function bindUsers() {
  bindPasswordForms();
  bindSecurity(toast);
  bindProfile(toast, {
    pickImage: () => media.pick({ type: 'image' }),
    onSaved: (profile) => {
      if (state.user) {
        state.user.display_name = profile.display_name;
      }
      const label = document.getElementById('user-label');
      if (label) label.textContent = profile.display_name;
    },
  });
  document.getElementById('add-user-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      await api('api/users', {
        method: 'POST',
        body: JSON.stringify({
          username: document.getElementById('new-username').value,
          password: document.getElementById('new-password').value,
          role: document.getElementById('new-role').value,
          email: document.getElementById('new-email').value,
        }),
      });
      e.target.reset();
      await loadUsers();
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

async function loadForms() {
  const filter = document.getElementById('forms-filter');
  const wanted = filter.value;
  const data = await api(`api/forms/submissions${wanted ? `?form=${encodeURIComponent(wanted)}` : ''}`);
  if (!wanted) {
    filter.innerHTML = '<option value="">All forms</option>';
    (data.forms || []).forEach((f) => {
      const opt = document.createElement('option');
      opt.value = f.form_id;
      opt.textContent = `${f.form_id} (${f.n})`;
      filter.appendChild(opt);
    });
  }
  document.getElementById('forms-export').href = apiUrl(`api/forms/export${wanted ? `?form=${encodeURIComponent(wanted)}` : ''}`);
  const list = document.getElementById('forms-list');
  list.innerHTML = '';
  document.getElementById('forms-empty').classList.toggle('hidden', data.submissions.length > 0);
  // With nothing to filter or export, show only the empty message.
  document.getElementById('forms-filter').closest('.contact-form__field').classList.toggle('hidden', data.submissions.length === 0 && !wanted);
  document.getElementById('forms-export').closest('.contact-form__actions').classList.toggle('hidden', data.submissions.length === 0);
  data.submissions.forEach((sub) => {
    const card = document.createElement('details');
    card.className = 'site-files__preview';
    const rows = Object.entries(sub.data).map(([k, v]) => `<tr><th>${escapeHtml(k)}</th><td>${escapeHtml(v).replace(/\n/g, '<br>')}</td></tr>`).join('');
    const first = Object.values(sub.data)[0] || '';
    const mail = { sent: ' · email sent', failed: ' · email failed' }[sub.email_status] || '';
    card.innerHTML = `<summary>${sub.read ? '' : '● '}${escapeHtml(sub.created_at)} · ${escapeHtml(sub.form_id)} · ${escapeHtml(String(first).slice(0, 60))}${mail}</summary><table class="users-table"><tbody>${rows}</tbody></table>${sub.page_url ? `<p class="muted">From ${escapeHtml(sub.page_url)}</p>` : ''}`;
    card.addEventListener('toggle', () => {
      if (card.open && !sub.read) {
        sub.read = true;
        api(`api/forms/submissions/${sub.id}`, { method: 'POST' }).catch(() => {});
      }
    });
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn--ghost btn--sm';
    del.textContent = 'Delete';
    del.addEventListener('click', async () => {
      await api(`api/forms/submissions/${sub.id}`, { method: 'DELETE' });
      await loadForms();
    });
    card.appendChild(del);
    list.appendChild(card);
  });
  if (isAdmin()) {
    const { settings } = await api('api/forms/settings');
    document.getElementById('forms-notify').value = settings.notify_email;
    document.getElementById('forms-min-seconds').value = settings.min_seconds;
    document.getElementById('forms-honeypot').checked = settings.honeypot;
    document.getElementById('forms-rate-limit').checked = settings.rate_limit;
    document.getElementById('forms-captcha').value = settings.captcha_provider;
    document.getElementById('forms-captcha-secret').placeholder = settings.captcha_configured ? 'Saved. Leave empty to keep it' : '';
  }
}

async function saveFormsSettings(e) {
  e.preventDefault();
  const status = document.getElementById('forms-settings-status');
  try {
    await api('api/forms/settings', {
      method: 'POST',
      body: JSON.stringify({
        notify_email: document.getElementById('forms-notify').value,
        min_seconds: Number(document.getElementById('forms-min-seconds').value || 0),
        honeypot: document.getElementById('forms-honeypot').checked,
        rate_limit: document.getElementById('forms-rate-limit').checked,
        captcha_provider: document.getElementById('forms-captcha').value,
        captcha_secret: document.getElementById('forms-captcha-secret').value,
      }),
    });
    document.getElementById('forms-captcha-secret').value = '';
    showStatus(status, 'Saved.');
  } catch (err) {
    showStatus(status, err.message, true);
  }
}

async function loadUsers() {
  const data = await api('api/users');
  const tbody = document.getElementById('users-tbody');
  tbody.innerHTML = '';
  data.users.forEach((u) => {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td>${escapeHtml(u.username)}</td><td>${escapeHtml(u.role)}${u.two_factor ? ' · 2FA' : ''}${u.role === 'editor' && !u.can_publish ? ' · cannot publish' : ''}</td><td>${escapeHtml(u.email || '')}</td><td>${escapeHtml(u.created_at)}</td><td></td>`;
    if (u.id !== state.user.id) {
      const reset = document.createElement('button');
      reset.type = 'button';
      reset.className = 'btn btn--ghost btn--sm';
      reset.textContent = 'Reset password';
      reset.addEventListener('click', () => openResetPassword(u));
      tr.lastChild.appendChild(reset);
      const link = document.createElement('button');
      link.type = 'button';
      link.className = 'btn btn--ghost btn--sm';
      link.textContent = 'Reset link';
      link.title = 'Make a one-hour link this person can use to choose a new password';
      link.addEventListener('click', async () => {
        try {
          const made = await api(`api/users/${u.id}/reset-link`, { method: 'POST' });
          window.prompt(`Give this link to ${u.username}. It works once, for one hour:`, made.url);
        } catch (err) {
          showStatus(toast, err.message, true);
        }
      });
      tr.lastChild.appendChild(link);
      if (u.role === 'editor') {
        const perm = document.createElement('button');
        perm.type = 'button';
        perm.className = 'btn btn--ghost btn--sm';
        perm.textContent = u.can_publish ? 'Remove publish' : 'Allow publish';
        perm.title = 'Editors without this can save drafts and request review, but an admin or publisher publishes';
        perm.addEventListener('click', async () => {
          try {
            await api(`api/users/${u.id}/permissions`, { method: 'PUT', body: JSON.stringify({ permission: 'core.publish', allowed: !u.can_publish }) });
            await loadUsers();
          } catch (err) {
            showStatus(toast, err.message, true);
          }
        });
        tr.lastChild.appendChild(perm);
      }
      if (u.two_factor) {
        const off = document.createElement('button');
        off.type = 'button';
        off.className = 'btn btn--ghost btn--sm';
        off.textContent = 'Reset 2FA';
        off.addEventListener('click', async () => {
          if (!window.confirm(`Turn off two-factor login for ${u.username}? They can sign in with a password alone until they set it up again.`)) return;
          try {
            await api(`api/users/${u.id}/2fa/reset`, { method: 'POST' });
            showStatus(toast, `Two-factor login reset for ${u.username}`);
            await loadUsers();
          } catch (err) {
            showStatus(toast, err.message, true);
          }
        });
        tr.lastChild.appendChild(off);
      }
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--ghost btn--sm';
      btn.textContent = 'Delete';
      btn.addEventListener('click', async () => {
        await api(`api/users/${u.id}`, { method: 'DELETE' });
        await loadUsers();
      });
      tr.lastChild.appendChild(btn);
      // Row actions fold into one menu so the table stays calm.
      const cell = tr.lastChild;
      const menu = document.createElement('details');
      menu.className = 'row-menu';
      const summary = document.createElement('summary');
      summary.textContent = 'Actions';
      const panel = document.createElement('div');
      panel.className = 'row-menu__panel';
      panel.append(...cell.children);
      menu.append(summary, panel);
      cell.appendChild(menu);
    }
    tbody.appendChild(tr);
  });
}

let importFilePath = null;

function openImportModal() {
  importFilePath = null;
  const fileInput = document.getElementById('import-file');
  if (fileInput) fileInput.value = '';
  document.getElementById('import-name').value = '';
  document.getElementById('import-selected').textContent = 'No site file selected.';
  document.getElementById('modal-import').showModal();
  loadImportBrowse();
}

async function loadImportBrowse(path) {
  const q = path ? `?path=${encodeURIComponent(path)}` : '';
  const data = await api(`api/settings/browse${q}`);
  document.getElementById('import-breadcrumb').textContent = data.path;
  const list = document.getElementById('import-dir-list');
  list.innerHTML = '';
  if (data.parent) {
    const li = document.createElement('li');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'dir-up';
    btn.textContent = '↑ Parent folder';
    btn.addEventListener('click', () => loadImportBrowse(data.parent));
    li.appendChild(btn);
    list.appendChild(li);
  }
  data.directories.forEach((dir) => {
    const li = document.createElement('li');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.textContent = `📁 ${dir.name}`;
    btn.addEventListener('click', () => loadImportBrowse(dir.path));
    li.appendChild(btn);
    list.appendChild(li);
  });
  (data.html_files || []).forEach((file) => {
    const name = typeof file === 'string' ? file : file.name;
    const full = typeof file === 'string' ? `${data.path}/${file}` : file.path;
    const li = document.createElement('li');
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.textContent = name;
    btn.addEventListener('click', () => {
      importFilePath = full;
      document.getElementById('import-selected').textContent = `Selected: ${name}`;
      if (!document.getElementById('import-name').value) {
        document.getElementById('import-name').value = name.replace(/\.html?$/i, '');
      }
    });
    li.appendChild(btn);
    list.appendChild(li);
  });
}

function openImportSiteModal() {
  const input = document.getElementById('import-site-file');
  if (input) input.value = '';
  const out = document.getElementById('import-site-result');
  if (out) out.hidden = true;
  document.getElementById('modal-import-site').showModal();
}

function bindImportSite() {
  document.getElementById('btn-import-site-run')?.addEventListener('click', async () => {
    const file = document.getElementById('import-site-file').files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a file to import', true);
      return;
    }
    const body = new FormData();
    body.append('file', file);
    body.append('type', document.getElementById('import-site-type').value);
    body.append('copy_assets', document.getElementById('import-site-assets').checked ? '1' : '0');
    if (state.templates[0]?.id) body.append('template_id', String(state.templates[0].id));
    try {
      const data = await api('api/import/site', { method: 'POST', body });
      await Promise.all([loadTypes(), loadTemplates(), loadPages()]);
      const c = data.counts;
      const parts = [`${c.pages} pages`];
      if (c.posts_handed_off) parts.push(`${c.posts_handed_off} posts sent to your blog plugin`);
      if (c.posts_as_pages) parts.push(`${c.posts_as_pages} posts as pages`);
      if (c.media) parts.push(`${c.media} media files`);
      let text = `Imported ${parts.join(', ')}.`;
      if (c.skipped) text += ` Skipped ${c.skipped}.`;
      if (data.warnings?.length) text += ` ${data.warnings.join(' ')}`;
      const out = document.getElementById('import-site-result');
      out.textContent = text;
      out.hidden = false;
      showStatus(toast, 'Import finished');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

function bindImport() {
  bindImportSite();
  document.getElementById('import-file')?.addEventListener('change', (e) => {
    const file = e.target.files?.[0];
    if (!file) return;
    importFilePath = null;
    document.getElementById('import-selected').textContent = `Upload: ${file.name}`;
    if (!document.getElementById('import-name').value) {
      document.getElementById('import-name').value = file.name.replace(/\.html?$/i, '');
    }
  });
  document.getElementById('btn-import-run')?.addEventListener('click', async () => {
    const name = document.getElementById('import-name').value.trim();
    const payload = {
      name: name || undefined,
      create_template: document.getElementById('import-create-template').checked,
      create_page: document.getElementById('import-create-page').checked,
      copy_assets: document.getElementById('import-copy-assets').checked,
      template_id: state.templates[0]?.id,
    };
    try {
      let data;
      const file = document.getElementById('import-file').files?.[0];
      if (file) {
        const body = new FormData();
        body.append('file', file);
        if (payload.name) body.append('name', payload.name);
        body.append('create_template', payload.create_template ? '1' : '0');
        body.append('create_page', payload.create_page ? '1' : '0');
        body.append('copy_assets', payload.copy_assets ? '1' : '0');
        if (payload.template_id) body.append('template_id', String(payload.template_id));
        data = await api('api/import/html', { method: 'POST', body });
      } else if (importFilePath) {
        data = await api('api/import/html', {
          method: 'POST',
          body: JSON.stringify({ ...payload, path: importFilePath }),
        });
      } else {
        showStatus(toast, 'Choose an HTML file to import', true);
        return;
      }
      document.getElementById('modal-import').close();
      await Promise.all([loadTypes(), loadTemplates(), loadPages()]);
      if (data.page?.id) {
        switchWorkspace('studio');
        await openPage(data.page.id);
      } else {
        switchWorkspace('library');
        renderLibrary();
      }
      const copied = data.media?.length ? `, ${data.media.length} assets` : '';
      showStatus(toast, `Imported${copied}`);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

function bindPlugins() {
  document.getElementById('btn-marketplace-browse')?.addEventListener('click', loadMarketplace);
  document.getElementById('btn-install-plugin')?.addEventListener('click', async () => {
    const input = document.getElementById('plugin-zip');
    const file = input?.files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a plugin zip first', true);
      return;
    }
    const form = new FormData();
    form.append('file', file);
    try {
      await api('api/plugins/upload', { method: 'POST', body: form });
      if (input) input.value = '';
      showStatus(toast, 'Plugin installed. Enable it to load it.');
      await loadPlugins();
    } catch (error) {
      showStatus(toast, error.message, true);
    }
  });
}

async function loadMarketplace() {
  const list = document.getElementById('marketplace-list');
  if (!list) return;
  list.innerHTML = '<p class="muted">Loading…</p>';
  let data;
  try {
    data = await api('api/plugins/marketplace');
  } catch (error) {
    list.innerHTML = '';
    showStatus(toast, error.message, true);
    return;
  }
  const source = document.getElementById('marketplace-source');
  if (source) source.dataset.repo = data.repo;
  list.innerHTML = '';
  if (!data.plugins?.length) {
    list.innerHTML = '<p class="muted">The marketplace list is empty.</p>';
    return;
  }
  data.plugins.forEach((plugin) => {
    const card = document.createElement('article');
    card.className = 'card card--flat';
    const head = document.createElement('div');
    head.className = 'plugin-card__head';
    const title = document.createElement('div');
    title.innerHTML = '<strong></strong> <span class="muted"></span><p class="muted"></p>';
    title.querySelector('strong').textContent = plugin.name;
    const bits = [plugin.repo];
    if (plugin.installed) bits.push(`installed v${plugin.installed_version || '0'}`);
    if (plugin.latest_version) bits.push(`latest v${plugin.latest_version}`);
    title.querySelector('span').textContent = bits.join(' · ');
    title.querySelector('p').textContent = plugin.error || plugin.description || '';
    head.appendChild(title);
    const button = document.createElement('button');
    button.type = 'button';
    button.className = 'btn btn--primary btn--sm';
    if (plugin.bundled) {
      button.textContent = 'Bundled';
      button.disabled = true;
    } else if (plugin.update_available) {
      button.textContent = `Update to v${plugin.latest_version}`;
    } else if (plugin.installed) {
      button.textContent = 'Up to date';
      button.disabled = true;
    } else if (!plugin.latest_version) {
      button.textContent = 'No release';
      button.disabled = true;
    } else {
      button.textContent = 'Install';
    }
    button.addEventListener('click', async () => {
      button.disabled = true;
      try {
        await api('api/plugins/marketplace/install', { method: 'POST', body: JSON.stringify({ id: plugin.id }) });
        showStatus(toast, plugin.installed ? `${plugin.name} updated` : `${plugin.name} installed. Enable it to load it.`);
        await loadPlugins();
        await mountPlugins(pluginHost());
        await loadMarketplace();
      } catch (error) {
        button.disabled = false;
        showStatus(toast, error.message, true);
      }
    });
    head.appendChild(button);
    card.appendChild(head);
    list.appendChild(card);
  });
}

async function loadPlugins() {
  const data = await api('api/plugins');
  const version = document.getElementById('plugins-api');
  if (version) version.textContent = `Plugin API ${data.api_version}`;
  const list = document.getElementById('plugin-list');
  if (!list) return;
  list.innerHTML = '';
  if (!data.plugins?.length) {
    list.innerHTML = '<p class="muted">No plugins found.</p>';
    return;
  }
  data.plugins.forEach((plugin) => {
    const card = document.createElement('article');
    card.className = 'card card--flat';
    const head = document.createElement('div');
    head.className = 'plugin-card__head';
    const title = document.createElement('div');
    title.innerHTML = `<strong></strong> <span class="muted"></span><p class="muted"></p>`;
    title.querySelector('strong').textContent = plugin.name || plugin.id;
    title.querySelector('span').textContent = `v${plugin.version || '0'} · API ${plugin.api ?? '—'} · ${plugin.origin}`;
    title.querySelector('p').textContent = plugin.description || '';
    if (plugin.premium) {
      const badge = document.createElement('span');
      badge.className = 'badge plugin-card__premium';
      const lic = plugin.license || {};
      badge.textContent = lic.valid ? `Premium · ${lic.plan || 'licensed'}` : 'Premium · no valid license';
      badge.title = lic.expires ? `License expires ${lic.expires}` : '';
      title.querySelector('strong').after(' ', badge);
    }
    head.appendChild(title);
    const actions = document.createElement('div');
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn btn--primary btn--sm';
    toggle.textContent = plugin.enabled ? 'Disable' : 'Enable';
    toggle.addEventListener('click', async () => {
      try {
        const result = await api(`api/plugins/${plugin.id}/${plugin.enabled ? 'disable' : 'enable'}`, { method: 'POST' });
        if (result?.plugin?.warning) showStatus(toast, result.plugin.warning, true);
        await loadPlugins();
        await mountPlugins(pluginHost());
      } catch (error) {
        showStatus(toast, error.message, true);
      }
    });
    actions.appendChild(toggle);
    const label = plugin.name || plugin.id;
    const isUser = plugin.origin === 'user';
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn--ghost btn--sm';
    remove.textContent = isUser ? 'Delete' : 'Remove data';
    remove.style.marginLeft = '0.4rem';
    remove.title = isUser
      ? 'Run the plugin cleanup, remove its settings, and delete its files'
      : 'Run the plugin cleanup and remove its settings. Bundled files stay.';
    remove.addEventListener('click', async () => {
      const question = isUser
        ? `Delete ${label}? Its cleanup runs first and removes the data and settings it owns. This cannot be undone.`
        : `Remove all data for ${label}? Its cleanup runs, its settings are cleared, and it is disabled. This cannot be undone.`;
      if (!window.confirm(question)) return;
      const run = (force) => (isUser
        ? api(`api/plugins/${plugin.id}${force ? '?force=1' : ''}`, { method: 'DELETE' })
        : api(`api/plugins/${plugin.id}/uninstall`, { method: 'POST', body: JSON.stringify({ force }) }));
      try {
        let result;
        try {
          result = await run(false);
        } catch (error) {
          if (!error.data?.cleanup_failed) throw error;
          const again = `${error.message}\n\n${isUser ? 'Delete' : 'Remove settings'} anyway? Data the plugin created outside its settings may be left behind.`;
          if (!window.confirm(again)) return;
          result = await run(true);
        }
        if (result?.warning) showStatus(toast, result.warning, true);
        else showStatus(toast, isUser ? `${label} deleted` : `${label} data removed`);
        await loadPlugins();
        await mountPlugins(pluginHost());
      } catch (error) {
        showStatus(toast, error.message, true);
      }
    });
    actions.appendChild(remove);
    head.appendChild(actions);
    card.appendChild(head);
    if (plugin.error) {
      const err = document.createElement('p');
      err.className = 'plugin-card__error';
      err.textContent = plugin.error;
      card.appendChild(err);
    }
    if (plugin.health && plugin.health.status !== 'ok') {
      const health = document.createElement('p');
      health.className = plugin.health.status === 'error' ? 'plugin-card__error' : 'muted';
      health.textContent = `${plugin.health.status === 'error' ? 'Problem' : 'Note'}: ${plugin.health.message}`;
      card.appendChild(health);
    }
    (plugin.settings || []).forEach((setting) => {
      const field = document.createElement('div');
      field.className = 'contact-form__field';
      const label = document.createElement('label');
      label.textContent = setting.label;
      label.htmlFor = `plugin-setting-${plugin.id}-${setting.key}`;
      let control;
      if (setting.type === 'select') {
        control = document.createElement('select');
        (setting.options || []).forEach((option) => {
          const value = typeof option === 'string' ? option : option.value;
          const text = typeof option === 'string' ? option : option.label;
          const choice = document.createElement('option');
          choice.value = value ?? '';
          choice.textContent = text ?? value ?? '';
          if (String(setting.value ?? '') === String(value ?? '')) choice.selected = true;
          control.appendChild(choice);
        });
      } else {
        control = document.createElement('input');
        if (setting.type === 'checkbox') {
          control.type = 'checkbox';
          control.checked = !!setting.value;
        } else if (setting.type === 'number') {
          control.type = 'number';
          control.value = setting.value ?? '';
        } else if (setting.type === 'secret') {
          control.type = 'password';
          control.placeholder = setting.set ? 'Saved — leave blank to keep' : '';
          control.autocomplete = 'off';
        } else {
          control.type = 'text';
          control.value = setting.value ?? '';
        }
      }
      control.id = label.htmlFor;
      control.dataset.pluginSetting = setting.key;
      field.appendChild(label);
      field.appendChild(control);
      card.appendChild(field);
    });
    if ((plugin.settings || []).length) {
      const save = document.createElement('button');
      save.type = 'button';
      save.className = 'btn btn--ghost btn--sm';
      save.textContent = 'Save settings';
      save.addEventListener('click', async () => {
        const body = {};
        card.querySelectorAll('[data-plugin-setting]').forEach((input) => {
          body[input.dataset.pluginSetting] = input.type === 'checkbox' ? input.checked : input.value;
        });
        try {
          await api(`api/plugins/${plugin.id}/settings`, {
            method: 'POST',
            body: JSON.stringify(body),
          });
          showStatus(toast, 'Plugin settings saved');
          await loadPlugins();
        } catch (error) {
          showStatus(toast, error.message, true);
        }
      });
      card.appendChild(save);
    }
    list.appendChild(card);
  });
}

function bindSettings() {
  const settingsForm = document.getElementById('settings-form');
  const setDirty = (on) => {
    document.getElementById('settings-dirty')?.classList.toggle('hidden', !on);
    settingsForm.classList.toggle('is-dirty', on);
  };
  settingsForm.addEventListener('input', () => setDirty(true));
  settingsForm.addEventListener('change', () => setDirty(true));
  window.addEventListener('beforeunload', (e) => {
    if (settingsForm.classList.contains('is-dirty')) e.preventDefault();
  });
  settingsForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await api('api/settings', {
        method: 'POST',
        body: JSON.stringify({
          site_web_base: document.getElementById('settings-web-base').value,
          upload_dir: document.getElementById('settings-upload-dir').value,
          backup_retention: Number(document.getElementById('settings-retention').value),
          site_title: document.getElementById('settings-title').value,
          site_root: document.getElementById('settings-site-root').value,
          visual_editors: document.getElementById('settings-visual-editors').checked,
          ...(richEditorChoiceVisible() ? { rich_editor: document.getElementById('settings-rich-editor').value } : {}),
          studio_pro_for_editors: document.getElementById('settings-pro-editors').checked,
          review_mode: document.getElementById('settings-review-mode').value,
          inline_image_max_bytes: Math.round(Number(document.getElementById('settings-inline-kb').value) * 1024),
          image_optimize: document.getElementById('settings-image-optimize').checked,
          image_avif: document.getElementById('settings-image-avif').checked,
          image_lazy: document.getElementById('settings-image-lazy').checked,
          image_max_width: Number(document.getElementById('settings-image-max-width').value),
        }),
      });
      setVisualEditors(document.getElementById('settings-visual-editors').checked);
      if (richEditorChoiceVisible()) setRichEditor(document.getElementById('settings-rich-editor').value);
      remountVisualEditors();
      if (data.settings?.version) {
        document.getElementById('settings-version').textContent = `Sneeze v${data.settings.version}`;
      }
      if (state.page) collab.pageOpened(state.page);
      setDirty(false);
      showStatus(toast, 'Settings saved');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  document.getElementById('btn-publish-all').addEventListener('click', async () => {
    const button = document.getElementById('btn-publish-all');
    button.disabled = true;
    try {
      if (!(await confirmPreflight())) return;
      await publishAllWithProgress(document.getElementById('publish-all-full').checked);
    } catch (err) {
      showStatus(toast, err.message, true);
    } finally {
      button.disabled = false;
    }
  });
  bindGitHubUpdates(toast);
  bindBackups(toast);
  bindTrash(toast, { onRestored: () => { loadPages(); } });
  bindFindReplace(toast, { onReplaced: () => { loadPages(); } });
  bindActivity();
  bindTheme(toast);
  loadStarters();
  bindSchedule(toast);
  bindSiteRollback(toast, () => loadPages());
  document.getElementById('btn-update-sneeze')?.addEventListener('click', async () => {
    const input = document.getElementById('settings-update-zip');
    const file = input?.files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a zip file first', true);
      return;
    }
    if (!window.confirm('Update Sneeze from this zip? Your data folder will be preserved.')) {
      return;
    }
    const form = new FormData();
    form.append('file', file);
    try {
      const data = await api('api/settings/update', { method: 'POST', body: form });
      showStatus(toast, `Updated to v${data.version} (${data.files_updated} files). Reloading…`);
      setTimeout(() => window.location.reload(), 900);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  let browsePath = null;
  document.getElementById('btn-browse-root').addEventListener('click', () => {
    document.getElementById('modal-browse').showModal();
    loadBrowse();
  });
  document.getElementById('modal-select-dir').addEventListener('click', () => {
    if (browsePath) document.getElementById('settings-site-root').value = browsePath;
    document.getElementById('modal-browse').close();
  });

  async function loadBrowse(path) {
    const q = path ? `?path=${encodeURIComponent(path)}` : '';
    const data = await api(`api/settings/browse${q}`);
    browsePath = data.valid ? data.path : null;
    document.getElementById('modal-select-dir').disabled = !data.valid;
    const crumb = document.getElementById('modal-breadcrumb');
    crumb.textContent = data.path;
    const list = document.getElementById('modal-dir-list');
    list.innerHTML = '';
    if (data.parent) {
      const li = document.createElement('li');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'dir-up';
      btn.textContent = '↑ Parent folder';
      btn.addEventListener('click', () => loadBrowse(data.parent));
      li.appendChild(btn);
      list.appendChild(li);
    }
    data.directories.forEach((dir) => {
      const li = document.createElement('li');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = dir.name;
      btn.addEventListener('click', () => loadBrowse(dir.path));
      li.appendChild(btn);
      list.appendChild(li);
    });
  }
}

function renderImageSupport(support) {
  const el = document.getElementById('settings-image-support');
  if (!el || !support) return;
  if (!support.gd) {
    el.textContent = 'This server has no GD extension, so images are published unchanged.';
  } else if (!support.webp) {
    el.textContent = 'This server\'s GD has no WebP support, so only resizing and srcset are used.';
  } else if (!support.avif) {
    el.textContent = 'This server\'s GD cannot write AVIF, so WebP is used instead.';
  } else {
    el.textContent = '';
  }
}

async function loadSettings() {
  const data = await api('api/settings');
  const s = data.settings;
  document.getElementById('settings-site-root').value = s.site_root || '';
  document.getElementById('settings-web-base').value = s.site_web_base || '/';
  document.getElementById('settings-upload-dir').value = s.upload_dir || 'uploads';
  document.getElementById('settings-retention').value = s.backup_retention || 20;
  document.getElementById('settings-title').value = s.site_title || '';
  document.getElementById('settings-visual-editors').checked = s.visual_editors !== false;
  settingsRichEditor = s.rich_editor || 'quill';
  drawRichEditorSetting();
  document.getElementById('settings-pro-editors').checked = s.studio_pro_for_editors !== false;
  document.getElementById('settings-review-mode').value = s.review_mode === 'editors' ? 'editors' : 'off';
  document.getElementById('settings-inline-kb').value = Math.round((s.inline_image_max_bytes ?? 8192) / 1024);
  document.getElementById('settings-image-optimize').checked = s.image_optimize !== false;
  document.getElementById('settings-image-avif').checked = s.image_avif !== false;
  document.getElementById('settings-image-lazy').checked = s.image_lazy !== false;
  document.getElementById('settings-image-max-width').value = s.image_max_width || 2000;
  renderImageSupport(s.image_support);
  document.getElementById('settings-dirty')?.classList.add('hidden');
  document.getElementById('settings-form').classList.remove('is-dirty');
  document.getElementById('settings-version').textContent = `Sneeze v${s.version || '0.0.0'}`;
  loadGitHubUpdates();
  loadSystem(toast).catch((err) => showStatus(toast, err.message, true));
  loadBackups();
  loadActivity();
  loadSchedule();
  loadSiteRollback();
  loadSiteFiles().catch((err) => showStatus(toast, err.message, true));
  loadRedirects().catch((err) => showStatus(toast, err.message, true));
  loadWebhooks().catch((err) => showStatus(toast, err.message, true));
  loadServerRules().catch((err) => showStatus(toast, err.message, true));
  loadDeploy().catch((err) => showStatus(toast, err.message, true));
}

function bindPageCodeEditors() {
  bindCodeTextarea(document.getElementById('page-header-html'), 'html');
  bindCodeTextarea(document.getElementById('page-footer-html'), 'html');
}

/** The "Rich text editor" setting only shows once a plugin has added a second editor. */
let settingsRichEditor = 'quill';
function drawRichEditorSetting() {
  const select = document.getElementById('settings-rich-editor');
  const row = document.getElementById('settings-rich-editor-row');
  if (!select || !row) return;
  const list = richEditorProviders();
  select.replaceChildren(
    ...list.map((p) => {
      const o = document.createElement('option');
      o.value = p.id;
      o.textContent = p.label;
      return o;
    }),
  );
  select.value = list.some((p) => p.id === settingsRichEditor) ? settingsRichEditor : 'quill';
  row.classList.toggle('hidden', list.length < 2);
}

function richEditorChoiceVisible() {
  return !document.getElementById('settings-rich-editor-row')?.classList.contains('hidden');
}

onRichEditorsChange(() => {
  drawRichEditorSetting();
  if (state.user && document.getElementById('studio-main')) renderWrite();
});

function remountVisualEditors() {
  bindPageCodeEditors();
  bindCodeTextarea(document.getElementById('chrome-header'), 'html');
  bindCodeTextarea(document.getElementById('chrome-footer'), 'html');
  const library = document.getElementById('library-form');
  if (library) mountLibraryCode(library);
  document.querySelectorAll('#stylesheet-list textarea, #script-list textarea').forEach((el) => {
    const mode = el.closest('#stylesheet-list') ? 'css' : 'js';
    bindCodeTextarea(el, mode);
  });
  renderWrite();
  renderCode();
}

function applyLocalTypes(nodes) {
  nodes.forEach((node) => {
    const type = state.blockTypes.find((t) => t.id === node.block_type_id);
    if (type) node.block_type = type;
    applyLocalTypes(node.children || []);
  });
}

function escapeHtml(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

function escapeAttr(str) {
  return escapeHtml(str).replace(/"/g, '&quot;');
}

init();
