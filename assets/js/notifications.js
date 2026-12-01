// Notification center: the bell in the studio header. Comments, review requests, failed
// publishes, failed background jobs and plugin notices (PluginApi::notify) land here.

const POLL_MS = 60000;
const PAGE = 30;

const el = (id) => document.getElementById(id);

/** "just now", "5 min ago", "3 h ago", "2 d ago", else the date. */
export function timeAgo(utc, now = Date.now()) {
  const t = Date.parse(String(utc).replace(' ', 'T') + 'Z');
  if (Number.isNaN(t)) return '';
  const s = Math.max(0, Math.round((now - t) / 1000));
  if (s < 45) return 'just now';
  if (s < 3600) return `${Math.max(1, Math.round(s / 60))} min ago`;
  if (s < 86400) return `${Math.round(s / 3600)} h ago`;
  if (s < 7 * 86400) return `${Math.round(s / 86400)} d ago`;
  return new Date(t).toLocaleDateString();
}

/**
 * api: the studio api() function. navigate(route): open a studio route such as "pages/about".
 * toast(message, opts): show a toast.
 */
export function createNotifications({ api, navigate, toast }) {
  const bell = el('notif-bell');
  const panel = el('notif-panel');
  if (!bell || !panel) return { refresh() {}, poll() {} };

  const state = { items: [], unread: 0, filter: 'all', open: false, hasMore: false, lastUnread: null, loading: false };
  let timer = null;

  function renderBadge() {
    const badge = el('notif-badge');
    badge.textContent = state.unread > 99 ? '99+' : String(state.unread);
    badge.classList.toggle('hidden', state.unread === 0);
    bell.title = state.unread ? `Notifications (${state.unread} unread)` : 'Notifications';
    bell.querySelector('.sr-only').textContent = state.unread ? `Notifications, ${state.unread} unread` : 'Notifications';
  }

  function renderList() {
    const list = el('notif-list');
    list.innerHTML = '';
    const items = state.filter === 'unread' ? state.items.filter((n) => !n.read) : state.items;
    el('notif-empty').classList.toggle('hidden', items.length > 0);
    el('notif-more').classList.toggle('hidden', !state.hasMore);
    for (const n of items) {
      const li = document.createElement('li');
      li.className = 'notif__item' + (n.read ? '' : ' is-unread') + (n.level === 'error' ? ' notif__item--error' : '');
      li.dataset.id = String(n.id);
      const dot = document.createElement('span');
      dot.className = 'notif__dot';
      dot.setAttribute('aria-hidden', 'true');
      const body = document.createElement('div');
      body.className = 'notif__body';
      const title = document.createElement(n.link ? 'a' : 'span');
      title.className = 'notif__title' + (n.link ? ' notif__link' : '');
      title.textContent = n.title;
      if (n.link) {
        title.href = /^https:/i.test(n.link) ? n.link : '#';
        if (/^https:/i.test(n.link)) {
          title.target = '_blank';
          title.rel = 'noopener noreferrer';
        }
        title.addEventListener('click', (event) => {
          markRead([n.id]);
          if (!/^https:/i.test(n.link)) {
            event.preventDefault();
            close();
            navigate(n.link);
          }
        });
      }
      body.appendChild(title);
      if (n.body) {
        const text = document.createElement('span');
        text.className = 'notif__text';
        text.textContent = n.body;
        body.appendChild(text);
      }
      const meta = document.createElement('span');
      meta.className = 'notif__meta';
      meta.textContent = [timeAgo(n.created_at), n.source && n.source !== 'core' ? n.source : ''].filter(Boolean).join(' · ');
      body.appendChild(meta);
      const x = document.createElement('button');
      x.type = 'button';
      x.className = 'notif__dismiss';
      x.setAttribute('aria-label', `Dismiss: ${n.title}`);
      x.textContent = '×';
      x.addEventListener('click', () => dismiss([n.id]));
      li.append(dot, body, x);
      list.appendChild(li);
    }
  }

  async function load({ append = false } = {}) {
    if (state.loading) return;
    state.loading = true;
    try {
      const before = append && state.items.length ? `&before=${state.items[state.items.length - 1].id}` : '';
      const data = await api(`api/notifications?limit=${PAGE}${before}`);
      state.items = append ? state.items.concat(data.notifications) : data.notifications;
      state.hasMore = data.has_more;
      state.unread = data.unread;
      renderBadge();
      renderList();
    } catch {
      // The bell is a convenience; a failed refresh must not interrupt editing.
    } finally {
      state.loading = false;
    }
  }

  async function poll() {
    if (document.hidden) return;
    try {
      const { unread } = await api('api/notifications/count');
      const grew = state.lastUnread !== null && unread > state.lastUnread;
      state.lastUnread = unread;
      state.unread = unread;
      renderBadge();
      if (grew || state.open) {
        const known = new Set(state.items.map((n) => n.id));
        await load();
        const fresh = state.items.find((n) => !n.read && !known.has(n.id));
        if (grew && fresh && !state.open) {
          toast(fresh.title, { error: fresh.level === 'error', timeout: 7000, undo: () => open(), actionLabel: 'View' });
        }
      }
    } catch {
      // Offline or signed out: try again next tick.
    }
  }

  async function markRead(ids) {
    state.items.forEach((n) => { if (!ids || ids.includes(n.id)) n.read = true; });
    state.unread = state.items.filter((n) => !n.read).length;
    renderBadge();
    renderList();
    try {
      const data = await api('api/notifications/read', { method: 'POST', body: JSON.stringify(ids ? { ids } : { all: true }) });
      state.unread = data.unread;
      state.lastUnread = data.unread;
      renderBadge();
    } catch {
      load();
    }
  }

  async function dismiss(ids) {
    state.items = ids ? state.items.filter((n) => !ids.includes(n.id)) : [];
    state.unread = state.items.filter((n) => !n.read).length;
    renderBadge();
    renderList();
    try {
      const data = await api('api/notifications/dismiss', { method: 'POST', body: JSON.stringify(ids ? { ids } : { all: true }) });
      state.unread = data.unread;
      state.lastUnread = data.unread;
      renderBadge();
      if (!ids || state.items.length < 5) load();
    } catch {
      load();
    }
  }

  function open() {
    state.open = true;
    panel.classList.remove('hidden');
    bell.setAttribute('aria-expanded', 'true');
    load();
  }

  function close() {
    if (!state.open) return;
    state.open = false;
    panel.classList.add('hidden');
    bell.setAttribute('aria-expanded', 'false');
  }

  bell.addEventListener('click', () => (state.open ? close() : open()));
  el('notif-read-all').addEventListener('click', () => markRead(null));
  el('notif-clear').addEventListener('click', () => dismiss(null));
  el('notif-more').addEventListener('click', () => load({ append: true }));
  panel.querySelectorAll('[data-notif-filter]').forEach((btn) => {
    btn.addEventListener('click', () => {
      state.filter = btn.dataset.notifFilter;
      panel.querySelectorAll('[data-notif-filter]').forEach((b) => {
        const on = b === btn;
        b.classList.toggle('is-active', on);
        b.setAttribute('aria-pressed', String(on));
      });
      renderList();
    });
  });
  document.addEventListener('click', (event) => {
    if (state.open && !el('notif').contains(event.target)) close();
  });
  document.addEventListener('keydown', (event) => {
    if (event.key === 'Escape' && state.open) {
      close();
      bell.focus();
    }
  });
  document.addEventListener('visibilitychange', () => {
    if (!document.hidden) poll();
  });

  poll();
  timer = setInterval(poll, POLL_MS);
  window.addEventListener('pagehide', () => clearInterval(timer));

  return { refresh: () => load(), poll };
}
