import { api, apiUrl, stream } from './api.js';
import { clearPluginWorkspaces, registerPluginWorkspace } from './routes.js';
import { clearPluginCommands, registerPluginCommand } from './palette.js';
import { codeEditor, editorsAvailable, registerEditorFormat, registerEditorProvider, resetEditorProviders, richEditorId, richEditorProviders, richTextEditor } from './editors.js';

const studioListeners = {
  page: new Set(),
  selection: new Set(),
  saved: new Set(),
  mode: new Set(),
  route: new Set(),
  focus: new Set(),
  publish: new Set(),
};

/** Field action handlers by "pluginId:actionId", and what the plugins declared. */
const fieldActionHandlers = new Map();
let pageFields = [];
let fieldActions = [];

export function getPageFields() {
  return pageFields;
}

export function getFieldActions() {
  return fieldActions;
}

export async function runFieldAction(action, context) {
  const handler = fieldActionHandlers.get(`${action.plugin_id}:${action.id}`);
  if (!handler) throw new Error(`${action.label} is not ready yet`);
  return handler(context);
}

function resetStudioEvents() {
  Object.values(studioListeners).forEach((set) => set.clear());
}

export function emitStudio(event, payload) {
  let copy = payload;
  try {
    copy = payload == null ? payload : JSON.parse(JSON.stringify(payload));
  } catch {
    copy = payload;
  }
  studioListeners[event]?.forEach((fn) => {
    try {
      fn(copy);
    } catch (error) {
      console.error(error);
    }
  });
}

/** sneeze.editors: the studio's own Quill and CodeMirror, so a plugin never reads window.Quill itself, and registerProvider() for another rich text editor. */
const pluginEditors = {
  richText: richTextEditor,
  registerFormat: registerEditorFormat,
  registerProvider: registerEditorProvider,
  providers: richEditorProviders,
  active: richEditorId,
  code: codeEditor,
  available: editorsAvailable,
};

/** A small modal built on the studio's own dialog styles. Resolves with what `done` is called with; Escape cancels. */
function bridgeDialog({ title, body, actions, cancelValue = null, wide = false }) {
  return new Promise((resolve) => {
    const dialog = document.createElement('dialog');
    dialog.className = 'contact-modal' + (wide ? ' contact-modal--wide' : '');
    dialog.dataset.pluginUi = '1';
    const inner = document.createElement('div');
    inner.className = 'contact-modal__inner';
    const heading = document.createElement('h2');
    heading.className = 'contact-modal__title';
    heading.textContent = title;
    inner.appendChild(heading);
    let result = cancelValue;
    const finish = (value) => {
      result = value;
      dialog.close();
    };
    const content = body(finish);
    if (content) inner.appendChild(content);
    const bar = document.createElement('div');
    bar.className = 'contact-form__actions';
    actions(finish).forEach((button) => bar.appendChild(button));
    inner.appendChild(bar);
    dialog.appendChild(inner);
    dialog.addEventListener('close', () => {
      dialog.remove();
      resolve(result);
    });
    document.body.appendChild(dialog);
    dialog.showModal();
    dialog.querySelector('input, textarea, button.btn--primary')?.focus();
  });
}

function dialogButton(label, className, onClick) {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = `btn ${className}`;
  button.textContent = label;
  button.addEventListener('click', onClick);
  return button;
}

/** sneeze.studio.confirm(message, {title, confirmLabel, cancelLabel, danger}) -> Promise<boolean> */
function bridgeConfirm(message, options = {}) {
  return bridgeDialog({
    title: String(options.title || 'Please confirm'),
    cancelValue: false,
    body: () => {
      const p = document.createElement('p');
      p.textContent = String(message ?? '');
      return p;
    },
    actions: (finish) => [
      dialogButton(String(options.cancelLabel || 'Cancel'), 'btn--ghost', () => finish(false)),
      dialogButton(String(options.confirmLabel || 'OK'), options.danger ? 'btn--primary btn--danger' : 'btn--primary', () => finish(true)),
    ],
  });
}

/** sneeze.studio.prompt(message, {title, value, placeholder, multiline, confirmLabel, cancelLabel}) -> Promise<string|null> */
function bridgePrompt(message, options = {}) {
  let field;
  return bridgeDialog({
    title: String(options.title || 'Enter a value'),
    cancelValue: null,
    body: (finish) => {
      const wrap = document.createElement('div');
      wrap.className = 'contact-form__field';
      const label = document.createElement('label');
      label.textContent = String(message ?? '');
      field = document.createElement(options.multiline ? 'textarea' : 'input');
      if (!options.multiline) field.type = 'text';
      field.value = String(options.value ?? '');
      field.placeholder = String(options.placeholder ?? '');
      if (!options.multiline) {
        field.addEventListener('keydown', (event) => {
          if (event.key === 'Enter') {
            event.preventDefault();
            finish(field.value);
          }
        });
      }
      label.appendChild(field);
      wrap.appendChild(label);
      return wrap;
    },
    actions: (finish) => [
      dialogButton(String(options.cancelLabel || 'Cancel'), 'btn--ghost', () => finish(null)),
      dialogButton(String(options.confirmLabel || 'OK'), 'btn--primary', () => finish(field.value)),
    ],
  });
}

const MAX_PROPOSED_CHANGES = 50;

function describeChange(change) {
  if (change.label) return String(change.label);
  switch (change.type) {
    case 'page': return `Change page: ${Object.keys(change.partial || {}).join(', ')}`;
    case 'block.update': return `Update block ${change.id}: ${Object.keys(change.data || {}).join(', ')}`;
    case 'block.insert': return `Add a ${change.spec?.type || change.spec?.slug || 'block'}`;
    case 'block.remove': return `Remove block ${change.id}`;
    default: return 'Change';
  }
}

/**
 * sneeze.studio.proposeChange({summary, source, changes}) -> Promise<{accepted, undo?}>
 * Shows what a plugin (an AI assistant, an importer) wants to change, lets the person accept or reject it, applies it
 * as one step and offers Undo. changes: {type: 'page', partial} | {type: 'block.update', id, data} |
 * {type: 'block.insert', spec} | {type: 'block.remove', id}, each with an optional label, before and after (text shown
 * as the diff).
 */
async function bridgeProposeChange(host, proposal) {
  const changes = Array.isArray(proposal?.changes) ? proposal.changes.slice(0, MAX_PROPOSED_CHANGES) : [];
  if (!changes.length) return { accepted: false };
  const accepted = await bridgeDialog({
    title: String(proposal.title || 'Review proposed changes'),
    wide: true,
    cancelValue: false,
    body: () => {
      const wrap = document.createElement('div');
      if (proposal.summary) {
        const p = document.createElement('p');
        p.textContent = String(proposal.summary);
        wrap.appendChild(p);
      }
      if (proposal.source) {
        const s = document.createElement('p');
        s.className = 'muted';
        s.textContent = `Proposed by ${proposal.source}`;
        wrap.appendChild(s);
      }
      const list = document.createElement('ul');
      list.className = 'media-detail__usage';
      changes.forEach((change) => {
        const li = document.createElement('li');
        const strong = document.createElement('strong');
        strong.textContent = describeChange(change);
        li.appendChild(strong);
        ['before', 'after'].forEach((side) => {
          if (change[side] === undefined) return;
          const pre = document.createElement('pre');
          pre.className = 'system-pre';
          pre.textContent = `${side === 'before' ? '− ' : '+ '}${String(change[side]).slice(0, 2000)}`;
          li.appendChild(pre);
        });
        list.appendChild(li);
      });
      wrap.appendChild(list);
      return wrap;
    },
    actions: (finish) => [
      dialogButton('Reject', 'btn--ghost', () => finish(false)),
      dialogButton(`Accept ${changes.length === 1 ? 'change' : `${changes.length} changes`}`, 'btn--primary', () => finish(true)),
    ],
  });
  if (!accepted) return { accepted: false };
  await host.pushCheckpoint();
  try {
    for (const change of changes) {
      if (change.type === 'page') await host.applyPage(change.partial || {}, { checkpoint: false });
      else if (change.type === 'block.update') await host.patchBlockData(change.id, change.data || {}, { checkpoint: false });
      else if (change.type === 'block.insert') await host.insertBlock(change.spec || {}, { checkpoint: false });
      else if (change.type === 'block.remove') await host.removeBlock(change.id, { checkpoint: false });
    }
  } catch (error) {
    await host.undoCheckpoint();
    throw error;
  }
  let undone = false;
  const undo = async () => {
    if (undone) return false;
    undone = true;
    await host.undoCheckpoint();
    return true;
  };
  showUndoBar(proposal.summary ? `Applied: ${proposal.summary}` : 'Changes applied', undo);
  return { accepted: true, undo };
}

/** A short-lived bar with an Undo button after a proposal was applied. */
function showUndoBar(message, undo) {
  document.querySelectorAll('.sz-undo-bar').forEach((el) => el.remove());
  const bar = document.createElement('div');
  bar.className = 'sz-undo-bar';
  bar.dataset.pluginUi = '1';
  bar.setAttribute('role', 'status');
  const text = document.createElement('span');
  text.textContent = message;
  bar.appendChild(text);
  const button = dialogButton('Undo', 'btn--ghost btn--sm', async () => {
    bar.remove();
    try {
      await undo();
    } catch (error) {
      console.error(error);
    }
  });
  bar.appendChild(button);
  document.body.appendChild(bar);
  setTimeout(() => bar.remove(), 15000);
}

function studioBridge(host) {
  return {
    getState() {
      const raw = host.getState();
      try {
        return JSON.parse(JSON.stringify(raw));
      } catch {
        return raw;
      }
    },
    applyPage(partial, options) {
      return host.applyPage(partial, options);
    },
    insertBlock(spec, options) {
      return host.insertBlock(spec, options);
    },
    updateBlockData(id, data, options) {
      return host.updateBlockData(id, data, options);
    },
    patchBlockData(id, partial, options) {
      return host.patchBlockData(id, partial, options);
    },
    removeBlock(id, options) {
      return host.removeBlock(id, options);
    },
    selectBlock(id) {
      host.selectBlock(id);
    },
    openPage(id, options) {
      return host.openPage(id, options);
    },
    openComments(pageId) {
      return host.openComments(pageId);
    },
    openReview(pageId) {
      return host.openReview(pageId);
    },
    openHistory(pageId) {
      return host.openHistory(pageId);
    },
    setFocusMode(on) {
      return host.setFocusMode(!!on);
    },
    isFocusMode() {
      return host.isFocusMode();
    },
    openSideTab(name) {
      return host.openSideTab(name);
    },
    openWorkspace(name, options) {
      const params = options?.params && typeof options.params === 'object' ? { ...options.params } : {};
      return host.openWorkspace(name, params);
    },
    params() {
      return host.workspaceParams();
    },
    pushCheckpoint() {
      return host.pushCheckpoint();
    },
    undoCheckpoint() {
      return host.undoCheckpoint();
    },
    notify(message, isError = false) {
      host.notify(message, !!isError);
    },
    toast(message, options = {}) {
      host.notify(String(message ?? ''), !!options?.error);
    },
    confirm(message, options) {
      return bridgeConfirm(message, options);
    },
    prompt(message, options) {
      return bridgePrompt(message, options);
    },
    proposeChange(proposal) {
      return bridgeProposeChange(host, proposal);
    },
    pickMedia(options) {
      return host.pickMedia(options);
    },
    uploadMedia(files, options) {
      return host.uploadMedia(files, options);
    },
    getSelection() {
      return host.getSelection();
    },
    replaceSelection(text, options) {
      return host.replaceSelection(text, options);
    },
    setField(blockId, key, value, options) {
      return host.patchBlockData(blockId, { [String(key)]: value }, options);
    },
    user() {
      return host.currentUser();
    },
    can(permission) {
      return !!host.can(permission);
    },
    on(event, fn) {
      const set = studioListeners[event];
      if (!set || typeof fn !== 'function') return () => {};
      set.add(fn);
      return () => set.delete(fn);
    },
  };
}

function clearPluginUi() {
  document.querySelectorAll('[data-plugin-ui]').forEach((el) => el.remove());
  const plugins = document.querySelector('[data-nav-section="plugins"]');
  if (plugins && !plugins.querySelector('[data-workspace]')) {
    plugins.classList.add('hidden');
  }
}

async function bootScript(contribution, studio) {
  if (!contribution.script_url) return;
  try {
    const mod = await import(apiUrl(contribution.script_url));
    if (typeof mod.default === 'function') {
      const pluginId = contribution.plugin_id;
      await mod.default({
        api,
        stream,
        url: apiUrl,
        editors: pluginEditors,
        plugin: { id: pluginId, name: contribution.plugin_name },
        studio: {
          ...studio,
          // A plugin names its own workspaces by their id; a full "plugin-<plugin id>-<id>" name still works.
          openWorkspace(id, options) {
            const own = `plugin-${pluginId}-${id}`;
            return studio.openWorkspace(document.querySelector(`#workspace-nav [data-workspace="${CSS.escape(own)}"]`) ? own : id, options);
          },
          registerCommand(cmd) {
            return registerPluginCommand(pluginId, contribution.plugin_name, cmd, (error) => {
              console.error(error);
              studio.notify(error.message || 'Command failed', true);
            });
          },
          onFieldAction(id, fn) {
            if (typeof fn !== 'function') return () => {};
            fieldActionHandlers.set(`${pluginId}:${id}`, fn);
            return () => fieldActionHandlers.delete(`${pluginId}:${id}`);
          },
          getPageField(key) {
            return studio.getState().page?.meta?.[pluginId]?.[key];
          },
          setPageField(key, value) {
            return studio.setPageField(pluginId, key, value);
          },
        },
      });
    }
  } catch (error) {
    console.error(error);
    studio.notify(error.message || 'Plugin script failed', true);
  }
}

export async function mountPlugins(host) {
  resetStudioEvents();
  clearPluginWorkspaces();
  clearPluginUi();
  fieldActionHandlers.clear();
  resetEditorProviders();
  clearPluginCommands();
  pageFields = [];
  fieldActions = [];
  const studio = studioBridge(host);
  studio.setPageField = (pluginId, key, value) => host.setPageField(pluginId, key, value);
  window.Sneeze = { api, stream, url: apiUrl, studio, editors: pluginEditors };

  let payload;
  try {
    payload = await api('api/plugins');
  } catch (error) {
    console.error(error);
    return;
  }

  const tabs = document.getElementById('side-tabs');
  const seenStyles = new Set();
  const scripts = [];
  const groups = [
    ['workspaces', mountWorkspace],
    ['side_tabs', (item) => mountSideTab(tabs, item)],
    ['write_panels', (item) => mountSlot('write-plugin-slots', item)],
    ['media_panels', (item) => mountSlot('media-plugin-slots', item)],
    ['settings_panels', (item) => mountSlot('settings-plugin-slots', item)],
    ['dashboard_panels', (item) => mountSlot('dashboard-plugin-slots', item)],
    ['toolbar_items', (item) => mountSlot('toolbar-plugin-slots', item)],
    ['field_actions', (item) => fieldActions.push(item)],
    ['page_settings_panels', (item) => mountSlot('page-plugin-slots', item)],
  ];

  for (const plugin of payload.plugins || []) {
    if (!plugin.enabled) continue;
    const contributions = plugin.contributions || {};
    pageFields.push(...(contributions.page_fields || []).map((f) => ({ ...f, plugin_name: plugin.name })));
    for (const [key, mount] of groups) {
      for (const item of contributions[key] || []) {
        if (item.admin && !host.isAdmin) continue;
        mount(item);
        if (item.style_url) seenStyles.add(item.style_url);
        if (item.script_url) scripts.push(item);
      }
    }
  }

  seenStyles.forEach((href) => {
    const link = document.createElement('link');
    link.rel = 'stylesheet';
    link.href = apiUrl(href);
    link.dataset.pluginUi = '1';
    document.head.appendChild(link);
  });

  host.pluginsMounted?.();
  for (const item of scripts) {
    await bootScript(item, studio);
  }
}

function mountWorkspace(workspace) {
  const name = `plugin-${workspace.plugin_id}-${workspace.id}`;
  registerPluginWorkspace(name, workspace.plugin_id, workspace.id);
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'studio-workspaces__btn';
  button.dataset.workspace = name;
  button.dataset.pluginUi = '1';
  button.dataset.order = String(Number.isFinite(Number(workspace.order)) ? Number(workspace.order) : 0);
  button.textContent = workspace.label;

  const allowed = ['content', 'site', 'system', 'plugins'];
  const sectionName = allowed.includes(workspace.section) ? workspace.section : 'plugins';
  const section = document.querySelector(`[data-nav-section="${sectionName}"]`);
  const list = section?.querySelector('.studio-nav-section__links');
  if (section) section.classList.remove('hidden');
  if (list) insertByOrder(list, button);

  const panel = document.createElement('div');
  panel.className = 'workspace workspace--scroll';
  panel.id = `workspace-${name}`;
  panel.dataset.pluginUi = '1';
  panel.innerHTML = workspace.html || '';
  (document.querySelector('.studio-main') || document.body).appendChild(panel);
}

function insertByOrder(list, button) {
  const order = Number(button.dataset.order) || 0;
  const next = [...list.querySelectorAll('[data-plugin-ui]')].find((el) => (Number(el.dataset.order) || 0) > order);
  if (next) list.insertBefore(button, next);
  else list.appendChild(button);
}

function mountSlot(id, item) {
  const host = document.getElementById(id);
  if (!host) return;
  const wrap = document.createElement('div');
  wrap.className = 'plugin-slot';
  wrap.dataset.pluginUi = '1';
  wrap.dataset.order = String(Number.isFinite(Number(item.order)) ? Number(item.order) : 0);
  wrap.innerHTML = item.html || '';
  // Panels with an order sit in that order, whichever plugin mounted them first.
  const next = [...host.children].find((child) => Number(child.dataset.order || 0) > Number(wrap.dataset.order));
  if (next) host.insertBefore(wrap, next);
  else host.appendChild(wrap);
}

function mountSideTab(tabs, tab) {
  if (!tabs) return;
  const name = `plugin-${tab.plugin_id}-${tab.id}`;
  const button = document.createElement('button');
  button.type = 'button';
  button.dataset.tab = name;
  button.dataset.pluginUi = '1';
  button.textContent = tab.label;
  tabs.appendChild(button);

  const panel = document.createElement('div');
  panel.className = 'side-tab';
  panel.id = `tab-${name}`;
  panel.dataset.pluginUi = '1';
  panel.innerHTML = tab.html || '';
  const side = tabs.parentElement;
  side?.appendChild(panel);
}
