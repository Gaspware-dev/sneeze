// Studio addresses: every panel has its own URL (/home, /pages/about, /media, /design/themes, ...),
// so reloads, bookmarks and the back button land on the same panel. Without mod_rewrite the same
// paths answer under index.php/ (apiUrl adds that prefix).
import { apiUrl } from './api.js';

const SETTINGS_SUBS = ['publishing', 'backup'];
const DESIGN_SUBS = ['brand', 'layout', 'code', 'themes'];
const HOME_SLUG = 'index';

/** Path (no prefix) for a panel: "home", "pages/about", "design/themes", ... */
export function routePath({ workspace, sub, slug }) {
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
export function parseRoute(pathname) {
  const root = apiUrl('').replace(/\/$/, '');
  let path = pathname.startsWith(root) ? pathname.slice(root.length) : pathname;
  path = path.replace(/^\/+/, '').replace(/^index\.php(\/|$)/, '').replace(/\/+$/, '');
  if (path === '') return null;
  const [first, second] = path.split('/').map((part) => decodeURIComponent(part));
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
  if (url === window.location.pathname) return;
  try {
    window.history[replace ? 'replaceState' : 'pushState']({ sneeze: true }, '', url + window.location.search);
  } catch {
    // Sandboxed or very old browsers: the studio still works, only the address stays put.
  }
}
