import { api } from './api.js';
import { emptyState, timeAgo } from './empty.js';

// Dashboard workspace: counts, recently edited pages and pages waiting for review.

function el(tag, className = '', text = '') {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  return node;
}

/**
 * @param {object} deps
 * @param {(id: number) => void} deps.openPage
 * @param {() => void} deps.newPage
 * @param {(name: string) => void} deps.goTo  switch workspace
 * @param {() => void} deps.startTour
 * @param {() => object|null} deps.getUser
 */
export function createDashboard({ openPage, newPage, goTo, startTour, getUser }) {
  let bound = false;

  function pageItem(page, extra = '') {
    const row = el('li', 'dash-item');
    const open = el('button', 'dash-item__title', page.title || page.page_title);
    open.type = 'button';
    open.addEventListener('click', () => openPage(page.id ?? page.page_id, page.page_kind));
    row.appendChild(open);
    if (extra) row.appendChild(el('span', 'badge badge--review', extra));
    if (page.status) {
      const published = page.status === 'published';
      row.appendChild(el('span', `badge ${published ? 'badge--published' : 'badge--draft'}`, published ? 'Published' : 'Draft'));
    }
    row.appendChild(el('span', 'muted dash-item__when', timeAgo(page.updated_at || page.created_at)));
    return row;
  }

  /** A short checklist for an admin's first days. Hides itself when done or dismissed. */
  function gettingStarted(root, data) {
    const user = getUser();
    let dismissed = false;
    try {
      dismissed = localStorage.getItem('sneeze-getting-started') === 'done';
    } catch {
      // Private mode: show it every time.
    }
    if (!user || user.role !== 'admin' || dismissed) return;
    const steps = [
      { done: data.counts.published > 0, label: 'Publish your first page', hint: 'Edit a page, then press Publish. It becomes a plain HTML file on your site.', action: ['Create a page', newPage] },
      { done: !!user.email, label: 'Add your email address', hint: 'It lets you ask for a password reset link if you are ever locked out.', action: ['Open profile', () => document.getElementById('btn-profile')?.click()] },
      { done: !!user.two_factor, label: 'Turn on two-factor sign-in', hint: 'An authenticator app code on top of your password.', action: ['Open security', () => document.getElementById('btn-security')?.click()] },
    ];
    if (steps.every((step) => step.done)) return;
    const card = el('section', 'card card--flat dash-card');
    card.appendChild(el('h3', '', 'Getting started'));
    const list = el('ul', 'dash-list');
    steps.forEach((step) => {
      const row = el('li', 'dash-item');
      row.appendChild(el('span', `badge ${step.done ? 'badge--published' : 'badge--draft'}`, step.done ? 'Done' : 'To do'));
      const text = el('span', '', step.label);
      text.title = step.hint;
      row.appendChild(text);
      if (!step.done) {
        const go = el('button', 'btn btn--ghost btn--sm', step.action[0]);
        go.type = 'button';
        go.addEventListener('click', step.action[1]);
        row.appendChild(go);
      }
      list.appendChild(row);
    });
    card.appendChild(list);
    const hide = el('button', 'btn btn--ghost btn--sm', 'Hide this');
    hide.type = 'button';
    hide.addEventListener('click', () => {
      try {
        localStorage.setItem('sneeze-getting-started', 'done');
      } catch {
        // ignore
      }
      card.remove();
    });
    card.appendChild(hide);
    root.appendChild(card);
  }

  /** Advisory privacy findings from the last publish of each page. Quiet when there is nothing to say. */
  function privacyWarning(root, privacy) {
    if (!privacy || (!privacy.count && !privacy.unchecked)) return;
    const card = el('section', 'card card--flat dash-card');
    card.setAttribute('role', 'region');
    card.setAttribute('aria-label', 'Privacy check');
    if (privacy.count) {
      card.appendChild(el('h3', '', `Privacy: ${privacy.count} thing${privacy.count === 1 ? '' : 's'} to look at`));
      const list = el('ul', 'dash-list');
      privacy.items.forEach((item) => {
        const row = el('li', 'dash-item');
        const open = el('button', 'dash-item__title', item.title);
        open.type = 'button';
        open.addEventListener('click', () => openPage(item.page_id));
        row.append(open, el('span', 'muted', item.detail));
        list.appendChild(row);
      });
      card.appendChild(list);
      if (privacy.more) card.appendChild(el('p', 'muted', `and ${privacy.more} more. Publish all lists everything.`));
    } else {
      card.appendChild(el('h3', '', 'Privacy check'));
    }
    if (privacy.unchecked) {
      card.appendChild(el('p', 'muted', `${privacy.unchecked} page${privacy.unchecked === 1 ? ' has' : 's have'} not been published since the check started, so ${privacy.unchecked === 1 ? 'it is' : 'they are'} not covered yet.`));
    }
    card.appendChild(el('p', 'muted', `Advisory, not legal advice. Based on: ${privacy.regimes.join('; ')}.`));
    root.appendChild(card);
  }

  function render(data) {
    const root = document.getElementById('dashboard-body');
    root.innerHTML = '';

    const stats = el('div', 'dash-stats');
    [['Pages', data.counts.pages], ['Published', data.counts.published], ['Drafts', data.counts.drafts], ['Archived', data.counts.archived]]
      .forEach(([name, n]) => {
        const tile = el('div', 'dash-stat');
        tile.append(el('strong', 'dash-stat__n', String(n)), el('span', 'muted', name));
        stats.appendChild(tile);
      });
    // Tiles plugins add through the dashboard.counts filter.
    (data.extra_counts || []).forEach((extra) => {
      const tile = el('div', 'dash-stat');
      tile.append(el('strong', 'dash-stat__n', String(extra.value)), el('span', 'muted', extra.hint ? `${extra.label} · ${extra.hint}` : extra.label));
      stats.appendChild(tile);
    });
    root.appendChild(stats);
    gettingStarted(root, data);
    privacyWarning(root, data.privacy);

    const recent = el('section', 'card card--flat dash-card');
    recent.appendChild(el('h3', '', 'Recently edited'));
    if (!data.recent.length) {
      recent.appendChild(emptyState({
        title: 'Nothing edited yet',
        text: 'Pages you edit show up here so you can pick up where you left off.',
        actions: [{ label: 'Create a page', primary: true, onClick: newPage }],
      }));
    } else {
      const list = el('ul', 'dash-list');
      const reviewing = new Set(data.reviews.map((r) => r.page_id));
      data.recent.forEach((page) => list.appendChild(pageItem(page, reviewing.has(page.id) ? 'In review' : '')));
      recent.appendChild(list);
    }
    root.appendChild(recent);

    const waiting = el('section', 'card card--flat dash-card');
    if (data.review_mode) {
      waiting.appendChild(el('h3', '', 'Waiting for review'));
      if (!data.reviews.length) {
        waiting.appendChild(emptyState({
          title: 'Nothing waiting',
          text: getUser()?.role === 'admin'
            ? 'When an editor asks for a review, the page appears here for you to approve.'
            : 'Pages you send for review appear here until an admin approves them.',
        }));
      } else {
        const list = el('ul', 'dash-list');
        data.reviews.forEach((review) => {
          const row = pageItem({ page_id: review.page_id, page_title: review.page_title, created_at: review.created_at }, review.current ? '' : 'Changed since');
          const by = review.requested_by_name ? `from ${review.requested_by_name}` : '';
          if (by) row.querySelector('.dash-item__when').textContent = `${by} · ${timeAgo(review.created_at)}`;
          list.appendChild(row);
        });
        waiting.appendChild(list);
      }
    } else {
      waiting.appendChild(el('h3', '', 'Drafts not yet published'));
      if (!data.drafts.length) {
        waiting.appendChild(emptyState({ title: 'All caught up', text: 'Every recently edited page is published.' }));
      } else {
        const list = el('ul', 'dash-list');
        data.drafts.forEach((page) => list.appendChild(pageItem(page)));
        waiting.appendChild(list);
      }
    }
    root.appendChild(waiting);
  }

  async function load() {
    const root = document.getElementById('dashboard-body');
    try {
      render(await api('api/dashboard'));
    } catch (error) {
      root.innerHTML = '';
      root.appendChild(emptyState({ title: 'Could not load the dashboard', text: error.message }));
    }
  }

  function bind() {
    if (bound) return;
    bound = true;
    document.getElementById('dashboard-new').addEventListener('click', newPage);
    document.getElementById('dashboard-all').addEventListener('click', () => goTo('all-pages'));
    document.getElementById('dashboard-tour').addEventListener('click', startTour);
  }

  return { bind, load };
}
