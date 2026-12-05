// Studio addresses: every panel has its own URL (/home, /pages/about, /media, /design/themes, ...),
// so reloads, bookmarks and the back button land on the same panel. Without mod_rewrite the same
// paths answer under index.php/ (apiUrl adds that prefix).
import { apiUrl } from './api.js';

const SETTINGS_SUBS = ['publishing', 'backup'];
const DESIGN_SUBS = ['brand', 'layout', 'code', 'themes'];
const HOME_SLUG = 'index';

/** Plugin workspaces by panel name ("plugin-<plugin id>-<workspace id>"), filled in as the studio mounts them. */
const pluginWorkspaces = new Map();

export function registerPluginWorkspace(name, pluginId, id) {
  pluginWorkspaces.set(name, { pluginId, id });
}

export function pluginWorkspaceInfo(name) {
  return pluginWorkspaces.get(name) || null;
}

export function clearPluginWorkspaces() {
  pluginWorkspaces.clear();
}

/** "?a=1&b=2" for a params object (scalar values only), "" when empty. */
export function paramsQuery(params) {
  const query = new URLSearchParams();
  for (const [key, value] of Object.entries(params || {})) {
    if (value == null || typeof value === 'object') continue;
    query.set(key, String(value));
  }
  const text = query.toString();
  return text ? `?${text}` : '';
}

/** Path (no prefix) for a panel: "home", "pages/about", "design/themes", ... */
export function routePath({ workspace, sub, slug }) {
  const plugin = pluginWorkspaces.get(workspace);
  if (plugin) return `plugin/${encodeURIComponent(plugin.pluginId)}/${encodeURIComponent(plugin.id)}`;
  if (workspace === 'studio') {
    if (!slug || slug === HOME_SLUG) return 'home';
    return `pages/${encodeURIComponent(slug)}`;
  }
  if (workspace === 'plugins') return 'settings/plugins';
  if (workspace === 'design') return sub && sub !== 'brand' ? `design/${sub}` : 'design';
  if (workspace === 'settings') return sub && sub !== 'general' ? `settings/${sub}` : 'settings';
  return workspace;
}

/** Read the studio route from a location path. Returns null for "/" (no panel named). */
export function parseRoute(pathname, search = '') {
  const root = apiUrl('').replace(/\/$/, '');
  let path = pathname.startsWith(root) ? pathname.slice(root.length) : pathname;
  path = path.replace(/^\/+/, '').replace(/^index\.php(\/|$)/, '').replace(/\/+$/, '');
  if (path === '') return null;
  const [first, second, third] = path.split('/').map((part) => decodeURIComponent(part));
  if (first === 'plugin' && second) {
    // plugin/<workspace id>?k=v finds the first plugin workspace with that id; plugin/<plugin id>/<workspace id> is exact.
    let workspace = third ? `plugin-${second}-${third}` : '';
    if (!workspace) {
      for (const [name, info] of pluginWorkspaces) {
        if (info.id === second) {
          workspace = name;
          break;
        }
      }
    }
    return { workspace: workspace || `plugin-${second}`, params: Object.fromEntries(new URLSearchParams(search)) };
  }
  if (first === 'home') return { workspace: 'studio', slug: HOME_SLUG, home: true };
  if (first === 'pages') return second ? { workspace: 'studio', slug: second } : { workspace: 'studio' };
  if (first === 'design') return { workspace: 'design', sub: DESIGN_SUBS.includes(second) ? second : 'brand' };
  if (first === 'settings') {
    // Themes moved from Settings to Design; old links still land there.
    if (second === 'themes') return { workspace: 'design', sub: 'themes' };
    if (second === 'plugins') return { workspace: 'plugins' };
    if (second === 'activity' || second === 'updates') return { workspace: 'settings', sub: 'backup' };
    return { workspace: 'settings', sub: SETTINGS_SUBS.includes(second) ? second : 'general' };
  }
  return { workspace: first };
}

export function routeUrl(route) {
  return apiUrl(routePath(route));
}

/** Put the route in the address bar. Pushes a history entry only when the address changes. */
export function writeRoute(route, replace = false) {
  const url = routeUrl(route);
  // A plugin workspace carries its params in the address; other panels keep whatever query the address has.
  const search = pluginWorkspaces.has(route.workspace) ? paramsQuery(route.params) : window.location.search;
  if (url === window.location.pathname && search === window.location.search) return;
  try {
    window.history[replace ? 'replaceState' : 'pushState']({ sneeze: true }, '', url + search);
  } catch {
    // Sandboxed or very old browsers: the studio still works, only the address stays put.
  }
}
