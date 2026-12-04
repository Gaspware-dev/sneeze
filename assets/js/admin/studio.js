import { addBlockAt, applyInlineEdit, blockAction, createBlockNode, dropBlock, insertIntoSlot, openAddSection, renderOutline, renderPalette, setBlockPadding, setBlockVariant, siblingList } from './blocks.js';
import { api, appUrl, showStatus } from '../api.js';
import { bindBlockClipboard, bindDevicePreview, bindFileDrops, dropFilesOnBlock, pasteBlocks, refreshPreview, removeBlock, renderCode, renderGlobals, renderWrite, saveCodeTarget, selectBlock, syncGlobalBanner } from './canvas.js';
import { bindPanels, toggleFocus, togglePanel } from '../panels.js';
import { collab, pagesList, redo, route, state, toast, undo } from '../admin.js';
import { cycleChoice } from '../appearance.js';
import { emitStudio } from '../plugins.js';
import { findBlock, handleShortcut, isArchivedPage, markDirty, pageStatusLabel, renderPageFieldsUi, resetUndo, setMode, setSaveState, switchWorkspace, syncDraftForm, syncFrameFlags, syncPageActions, syncRoute, syncSocialForm } from './shell.js';
import { inputToSchedule } from '../schedule.js';
import { openHistory, saveDraft } from './publishing.js';
import { openShortcuts } from '../shortcuts.js';
import { pageLabel } from '../languages.js';
import { pickMedia } from './history-library.js';
import { refKey } from '../globals.js';
import { refreshCodeEditor, setCodeValue } from '../editors.js';
import { showDrawer } from '../drawer.js';

/** Everything the command palette (Ctrl/Cmd+K) lists besides plugin commands. */
export function paletteCommands() {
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

export function bindShortcuts() {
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

export function pushCheckpoint() {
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

export function undoCheckpoint() {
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

export function cssAttr(value) {
  const text = String(value);
  if (window.CSS?.escape) return window.CSS.escape(text);
  return text.replace(/["\\]/g, '\\$&');
}

export function openPluginSideTab(name) {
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
export function setFocusMode(on) {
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

export function bindFocusEscape() {
  document.addEventListener('keydown', (e) => {
    if (e.key !== 'Escape' || e.defaultPrevented || !document.body.classList.contains('studio-focus')) return;
    if (document.querySelector('dialog[open]')) return;
    setFocusMode(false);
  });
}

export function openPluginWorkspace(name, params) {
  const btn = document.querySelector(`#workspace-nav [data-workspace="${cssAttr(name)}"]`);
  if (!btn) return false;
  switchWorkspace(name, null, { params });
  return true;
}

export function applyPluginPage(partial, options = {}) {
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

export function pluginInsertBlock(spec, options = {}) {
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

export function pluginUpdateBlockData(id, data, options = {}) {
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

export function pluginPatchBlockData(id, partial, options = {}) {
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

export function pluginRemoveBlock(id, options = {}) {
  if (!findBlock(id)) return false;
  if (options?.checkpoint !== false) pushCheckpoint();
  removeBlock(id);
  refreshPreview();
  return true;
}

export function bindStudio() {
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

export function syncChromeModeUi() {
  const headerMode = document.getElementById('page-header-mode')?.value || 'inherit';
  const footerMode = document.getElementById('page-footer-mode')?.value || 'inherit';
  document.getElementById('page-header-wrap')?.classList.toggle('hidden', headerMode !== 'custom');
  document.getElementById('page-footer-wrap')?.classList.toggle('hidden', footerMode !== 'custom');
  refreshCodeEditor(document.getElementById('page-header-html'));
  refreshCodeEditor(document.getElementById('page-footer-html'));
}

export function renderPageAssetExcludes() {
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

export async function loadPages() {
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
export async function refreshAfterBulk(ids) {
  await loadPages();
  if (!state.page || !ids.includes(state.page.id)) return;
  const row = state.pages.find((p) => p.id === state.page.id);
  if (!row) return;
  Object.assign(state.page, {
    status: row.status, archived_at: row.archived_at, published_at: row.published_at, folder: row.folder,
  });
  syncPageActions();
}

export async function openNextActive(excludeId) {
  const next = state.pages.find((page) => !page.archived_at && page.id !== excludeId)
    || state.pages.find((page) => !page.archived_at);
  if (next) await openPage(next.id);
}

export async function loadTypes() {
  state.blockTypes = (await api('api/block-types')).block_types;
  renderPalette();
}

export async function loadTemplates() {
  state.templates = (await api('api/templates')).templates;
}

/**
 * Open a page where its kind says it is edited. Ordinary pages and kinds whose editor is "canvas" open in the
 * studio canvas (options.sideTab shows a plugin tab beside it). A kind with "workspace:<id>[#fragment]" for the
 * current Simple or Pro mode opens that plugin workspace and tells the plugin through sneeze.studio.on("route").
 */
export async function openPageIn(id, { pageKind = null, sideTab = null } = {}) {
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
export async function openCorePanel(id, drawer) {
  if (!state.page || state.page.id !== Number(id)) await openPage(id);
  switchWorkspace('studio');
  if (drawer === 'history') await openHistory();
  else showDrawer(drawer);
}

export async function openPage(id, { silent = false } = {}) {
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
