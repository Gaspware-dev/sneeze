import { api, apiUrl, stream } from './api.js';

const studioListeners = {
  page: new Set(),
  selection: new Set(),
  saved: new Set(),
  mode: new Set(),
};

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
    openPage(id) {
      return host.openPage(id);
    },
    openSideTab(name) {
      return host.openSideTab(name);
    },
    openWorkspace(name) {
      return host.openWorkspace(name);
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
    pickMedia(options) {
      return host.pickMedia(options);
    },
    uploadMedia(files, options) {
      return host.uploadMedia(files, options);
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
      await mod.default({
        api,
        stream,
        url: apiUrl,
        plugin: { id: contribution.plugin_id, name: contribution.plugin_name },
        studio,
      });
    }
  } catch (error) {
    console.error(error);
    studio.notify(error.message || 'Plugin script failed', true);
  }
}

export async function mountPlugins(host) {
  resetStudioEvents();
  clearPluginUi();
  const studio = studioBridge(host);
  window.Sneeze = { api, stream, url: apiUrl, studio };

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
    ['toolbar_items', (item) => mountSlot('toolbar-plugin-slots', item)],
  ];

  for (const plugin of payload.plugins || []) {
    if (!plugin.enabled) continue;
    const contributions = plugin.contributions || {};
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

  for (const item of scripts) {
    await bootScript(item, studio);
  }
}

function mountWorkspace(workspace) {
  const name = `plugin-${workspace.plugin_id}-${workspace.id}`;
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
  wrap.innerHTML = item.html || '';
  host.appendChild(wrap);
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
