import { api, apiUrl, setCsrf, showStatus } from './api.js';
import { applyRoute, bindSaveGuard, bindShell, findBlock, initMode, isAdmin, pluginHost, schedulePreview, stepHistory, switchWorkspace, syncLanguageForm, syncPageActions } from './admin/shell.js';
import { bindAppearance } from './appearance.js';
import { bindDesign, bindLibrary, loadDesign, renderLibrary } from './admin/history-library.js';
import { bindDrawerTabs, createBrand, showDrawer } from './drawer.js';
import { bindExternalLinks, loadExternalLinks } from './external-links.js';
import { bindFocusEscape, bindShortcuts, bindStudio, loadPages, loadTemplates, loadTypes, openPage, openPageIn, paletteCommands, refreshAfterBulk } from './admin/studio.js';
import { bindFonts, loadFonts } from './fonts.js';
import { bindGlobals, loadGlobals, renderWrite, selectBlock } from './admin/canvas.js';
import { bindImportSite, bindPlugins, bindSettings, bindUsers, renderImageSupport } from './admin/settings.js';
import { bindLanguagesSettings, loadLanguages, pageLabel } from './languages.js';
import { bindPageCodeEditors, drawRichEditorSetting } from './admin/helpers.js';
import { bindPalette, bindPluginShortcuts } from './palette.js';
import { bindShortcutSheet } from './shortcuts.js';
import { bindSiteDetails, loadSiteDetails } from './site-details.js';
import { bindSiteTexts, loadSiteTexts } from './site-texts.js';
import { bindSiteTools, loadSiteTools } from './site-tools.js';
import { collapseSettingsSections, createSettingsNav } from './settings-nav.js';
import { createCollab } from './collab.js';
import { createDashboard } from './dashboard.js';
import { createMediaManager } from './media.js';
import { createNotifications } from './notifications.js';
import { createPagesList } from './pages-list.js';
import { createTour } from './tour.js';
import { filterPalette } from './admin/blocks.js';
import { initMenus } from './menus.js';
import { loadActivity } from './activity.js';
import { loadBackups } from './backup.js';
import { loadDeploy } from './deploy.js';
import { loadGitHubUpdates } from './updates.js';
import { loadRedirects } from './redirects.js';
import { loadSchedule } from './schedule.js';
import { loadServerRules } from './server.js';
import { loadSiteFiles } from './site-files.js';
import { loadSiteRollback } from './history.js';
import { loadSystem } from './system.js';
import { loadWebhooks } from './webhooks.js';
import { mountPlugins } from './plugins.js';
import { onRichEditorsChange, setRichEditor, setVisualEditors } from './editors.js';
import { pageFile, saveDraft } from './admin/publishing.js';
import { parseRoute } from './routes.js';
import { toast as pushToast } from './toasts.js';

export const state = {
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

export let notifications = null;
export const toast = document.getElementById('global-status');
export const media = createMediaManager({ toast, pageFile: (slug) => pageFile(slug) });

export const pagesList = createPagesList({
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

export const dashboard = createDashboard({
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

export const tour = createTour({ getUserId: () => state.user?.id });

export const SAVE_STATES = {
  Unsaved: ['unsaved', 'Unsaved changes'],
  'Saving…': ['saving', 'Saving…'],
  'Save failed': ['error', 'Save failed. Click to retry'],
};
export const saveInfo = { savedAt: 0, ticker: null };

export async function init() {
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
      navigate: (path) => {
        const to = new URL(apiUrl(path), window.location.origin);
        return applyRoute(parseRoute(to.pathname, to.search), true).catch((error) => showStatus(toast, error.message, true));
      },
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
    const target = parseRoute(window.location.pathname, window.location.search);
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

export const collab = createCollab({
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

export const brand = createBrand({
  api,
  isAdmin: () => state.user?.role === 'admin',
  onSaved: () => schedulePreview(),
  status: (msg, isError) => showStatus(toast, msg, isError),
});

export const MODE_KEY = 'sneeze-studio-mode';

export const route = { workspace: 'studio', sub: null, replace: true };

initMenus();

collapseSettingsSections(document);
export const settingsNav = createSettingsNav({
  root: document.getElementById('workspace-settings'),
  openGroup: (g) => switchWorkspace('settings', g),
});

export const designNav = createSettingsNav({
  root: document.getElementById('workspace-design'),
  openGroup: (g) => switchWorkspace('design', g),
  prefix: 'design',
  labels: { brand: 'Colors & fonts', layout: 'Header, footer & menu', code: 'Styles & scripts', themes: 'Themes' },
});

export const SUB_GROUPS = {
  settings: ['general', 'publishing', 'backup', 'activity', 'updates'],
  design: ['brand', 'layout', 'code', 'themes'],
};

export const UNDO_LIMIT = 40;

export const undo = () => stepHistory(state.undoStack, state.redoStack);
export const redo = () => stepHistory(state.redoStack, state.undoStack);

export const SECTION_CATEGORIES = ['sections', 'content', 'media'];
document.getElementById('palette-search')?.addEventListener('input', filterPalette);

/** Primitives that Simple mode offers too; Pro gets every other layout/advanced block. */
export const SIMPLE_PRIMITIVES = ['columns', 'buttons', 'separator', 'spacer'];

/** Which block types a slot takes by default (a type's schema.slot_types[slot] wins). Empty means anything. */
export const SLOT_TYPES = {
  'buttons.buttons': ['button'],
  'gallery.images': ['image'],
  'accordion.items': ['accordion-item'],
  'tabs.tabs': ['tab'],
  'cards.cards': ['card'],
};

/** Types that only make sense inside their own parent (offered only where a slot names them). */
export const CHILD_ONLY = ['accordion-item', 'tab', 'card'];

export const UNLOCK_KEY = 'sneeze-unlock-prompt';

// ---- Device preview --------------------------------------------------------------------

/** Canvas widths. Phone and tablet sit inside the focal-crop breakpoints (ImageOptimizer::CROP_BREAKPOINTS). */
export const DEVICES = { desktop: '100%', tablet: '768px', phone: '390px' };
export const CROP_BREAKPOINTS = { sm: 640, md: 1024 };
export const DEVICE_KEY = 'sneeze.studio.device';

// ---- Copy and paste blocks ----------------------------------------------------------------

export const CLIP_FALLBACK_KEY = 'sneeze.studio.clip';

export const PUBLISH_BATCH_SIZE = 10;

export const revisionHistory = { pageId: null, revisions: [], selectedId: null, loadToken: 0 };

// ---- History: names, pins, compare and draft checkpoints ----

export const checkpointHistory = { checkpoints: [], selectedId: null, loadToken: 0 };

export const CHECKPOINT_KINDS = { auto: 'Automatic', manual: 'Saved by you', 'before-restore': 'Before a restore' };

export let resetPasswordUserId = null;

export function openResetPassword(user) {
  resetPasswordUserId = user.id;
  document.getElementById('reset-password-form').reset();
  document.getElementById('reset-password-username').textContent = user.username;
  document.getElementById('modal-reset-password').showModal();
}

export let importFilePath = null;

export function openImportModal() {
  importFilePath = null;
  const fileInput = document.getElementById('import-file');
  if (fileInput) fileInput.value = '';
  document.getElementById('import-name').value = '';
  document.getElementById('import-selected').textContent = 'No site file selected.';
  document.getElementById('modal-import').showModal();
  loadImportBrowse();
}

export async function loadImportBrowse(path) {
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

export function bindImport() {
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

export async function loadSettings() {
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

/** The "Rich text editor" setting only shows once a plugin has added a second editor. */
export let settingsRichEditor = 'quill';

onRichEditorsChange(() => {
  drawRichEditorSetting();
  if (state.user && document.getElementById('studio-main')) renderWrite();
});

init();
