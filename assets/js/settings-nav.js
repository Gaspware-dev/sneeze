// Settings navigation: an "On this page" list for the open settings section and a search box that
// finds a setting across every section.

const SEARCH_LIMIT = 8;

function text(el) {
  return (el.textContent || '').replace(/\s+/g, ' ').trim();
}

/** Every searchable block: top-level cards (one per section heading) and named parts inside them. */
function blocks(root) {
  const out = [];
  root.querySelectorAll('[data-settings-group]').forEach((card) => {
    const group = card.dataset.settingsGroup;
    const heading = card.querySelector('h3');
    out.push({ el: card, group, title: heading ? text(heading) : '', hay: text(card).toLowerCase() });
    card.querySelectorAll('.settings-section').forEach((sec) => {
      const t = sec.querySelector('.settings-section__title');
      out.push({ el: sec, group, title: t ? text(t) : '', hay: `${sec.dataset.search || ''} ${text(sec)}`.toLowerCase() });
    });
  });
  return out;
}

const SETTINGS_LABELS = {
  general: 'General', publishing: 'Publishing', backup: 'Maintenance',
  activity: 'Activity', updates: 'Updates & system',
};

/** prefix picks the toolbar ids ("settings" or "design"); labels names each group in search results. */
export function createSettingsNav({ root, openGroup, prefix = 'settings', labels = SETTINGS_LABELS }) {
  const toc = root.querySelector(`#${prefix}-toc`);
  const tools = root.querySelector(`#${prefix}-tools`);
  const input = root.querySelector(`#${prefix}-search`);
  const results = root.querySelector(`#${prefix}-search-results`);
  const GROUP_LABELS = labels;

  function jump(el) {
    const box = root.closest('.workspace--scroll') || root;
    const top = el.getBoundingClientRect().top - box.getBoundingClientRect().top + box.scrollTop - (tools?.offsetHeight || 0) - 8;
    box.scrollTo({ top: Math.max(0, top), behavior: 'smooth' });
    el.classList.add('is-found');
    el.classList.remove('is-collapsed');
    const details = el.closest('details') || el.querySelector('details');
    if (details) details.open = true;
    setTimeout(() => el.classList.remove('is-found'), 1600);
  }

  function refresh() {
    toc.replaceChildren();
    const targets = [];
    root.querySelectorAll('[data-settings-group]:not(.hidden)').forEach((card) => {
      const secs = card.querySelectorAll('.settings-section[data-toc]');
      if (secs.length) {
        secs.forEach((s) => targets.push({ el: s, label: s.dataset.toc }));
      } else {
        const h = card.querySelector('h3');
        if (h) targets.push({ el: card, label: text(h) });
      }
    });
    toc.hidden = targets.length < 2;
    targets.forEach(({ el, label }) => {
      const a = document.createElement('button');
      a.type = 'button';
      a.className = 'settings-toc__link';
      a.textContent = label;
      a.addEventListener('click', () => jump(el));
      toc.appendChild(a);
    });
  }

  function search() {
    const q = input.value.trim().toLowerCase();
    results.replaceChildren();
    if (!q) {
      results.classList.add('hidden');
      return;
    }
    const words = q.split(/\s+/);
    const hits = blocks(root)
      .filter((b) => b.title && words.every((w) => b.hay.includes(w)))
      // Prefer the most specific block: a named part over the card that contains it.
      .sort((a, b) => a.hay.length - b.hay.length)
      .slice(0, SEARCH_LIMIT);
    results.classList.remove('hidden');
    if (!hits.length) {
      const li = document.createElement('li');
      li.className = 'settings-search__empty';
      li.textContent = 'No matching setting';
      results.appendChild(li);
      return;
    }
    hits.forEach((h) => {
      const li = document.createElement('li');
      const b = document.createElement('button');
      b.type = 'button';
      b.innerHTML = '<span></span><small></small>';
      b.firstChild.textContent = h.title;
      b.lastChild.textContent = GROUP_LABELS[h.group] || h.group;
      b.addEventListener('click', () => {
        input.value = '';
        results.classList.add('hidden');
        openGroup(h.group);
        requestAnimationFrame(() => jump(h.el));
      });
      li.appendChild(b);
      results.appendChild(li);
    });
  }

  input.addEventListener('input', search);
  input.addEventListener('keydown', (e) => {
    if (e.key === 'Escape') {
      input.value = '';
      search();
    } else if (e.key === 'Enter') {
      e.preventDefault();
      results.querySelector('button')?.click();
    }
  });
  document.addEventListener('click', (e) => {
    if (!root.querySelector('.settings-search').contains(e.target)) results.classList.add('hidden');
  });

  return { refresh };
}

/** Settings cards fold under their heading; only the first section of each page starts open. */
export function collapseSettingsSections(root) {
  root.querySelectorAll('#settings-form > .settings-section').forEach((sec, i) => {
    const title = sec.querySelector('.settings-section__title');
    if (!title || title.dataset.collapsible) return;
    title.dataset.collapsible = '1';
    title.tabIndex = 0;
    title.setAttribute('role', 'button');
    const sync = () => title.setAttribute('aria-expanded', String(!sec.classList.contains('is-collapsed')));
    const toggle = () => { sec.classList.toggle('is-collapsed'); sync(); };
    title.addEventListener('click', toggle);
    title.addEventListener('keydown', (e) => { if (e.key === 'Enter' || e.key === ' ') { e.preventDefault(); toggle(); } });
    if (i > 0) sec.classList.add('is-collapsed');
    sync();
  });
}
