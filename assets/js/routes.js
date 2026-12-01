// Studio addresses: every panel has its own URL (/home, /pages/about, /media, /settings/themes, ...),
// so reloads, bookmarks and the back button land on the same panel. Without mod_rewrite the same
// paths answer under index.php/ (apiUrl adds that prefix).
import { apiUrl } from './api.js';

const SETTINGS_SUBS = ['publishing', 'backup', 'activity', 'themes', 'updates'];
const HOME_SLUG = 'index';

/** Path (no prefix) for a panel: "home", "pages/about", "settings/themes", ... */
export function routePath({ workspace, sub, slug }) {
  if (workspace === 'studio') {
    if (!slug || slug === HOME_SLUG) return 'home';
    return `pages/${encodeURIComponent(slug)}`;
  }
  if (workspace === 'plugins') return 'settings/plugins';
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
  if (first === 'settings') {
    if (second === 'plugins') return { workspace: 'plugins' };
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
