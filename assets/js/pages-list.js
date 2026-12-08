import { api, showStatus } from './api.js';
import { emptyState, timeAgo } from './empty.js';

// Pages workspace: every page in one list with search, status filter, folders and bulk actions.
// Folders are a Studio-only label (pages.folder); they never change a page's URL.

const COLLAPSED_KEY = 'sneeze-pages-collapsed';

function readCollapsed() {
  try {
    return new Set(JSON.parse(localStorage.getItem(COLLAPSED_KEY) || '[]'));
  } catch {
    return new Set();
  }
}

function writeCollapsed(set) {
  try {
    localStorage.setItem(COLLAPSED_KEY, JSON.stringify([...set]));
  } catch {
    /* storage can be unavailable */
  }
}

function el(tag, className = '', text = '') {
  const node = document.createElement(tag);
  if (className) node.className = className;
  if (text) node.textContent = text;
  return node;
}

/**
 * @param {object} deps
 * @param {() => object[]} deps.getPages  current page rows (GET /api/pages)
 * @param {(ids: number[]) => Promise<void>} deps.onChanged  reload pages after a change
 * @param {(id: number) => void} deps.openPage  open a page in the Studio
 * @param {() => void} deps.newPage  open the new page dialog
 * @param {(page: object) => string} deps.label  display title
 * @param {() => object[]} [deps.getKinds]  page kinds plugins declared (they are not in the normal list)
 * @param {(kind: string) => Promise<object[]>} [deps.loadKind]  fetch the pages of one kind
 * @param {() => object[]} [deps.getColumns]  columns plugins added (API 7): {id, label, badges}
 * @param {() => object} [deps.getColumnValues]  {column id: {page id: value}}
 * @param {HTMLElement} deps.toast
 */
export function createPagesList({ getPages: getOrdinaryPages, onChanged, openPage, newPage, label, toast, getKinds = () => [], loadKind = async () => [], getColumns = () => [], getColumnValues = () => ({}) }) {
  const ui = { search: '', status: 'active', selected: new Set(), collapsed: readCollapsed(), bound: false, kind: '', kindPages: [] };
  // A page kind filter shows that kind's pages instead of the ordinary ones; they are read-only here (no bulk actions).
  const getPages = () => (ui.kind ? ui.kindPages : getOrdinaryPages());
  const $ = (id) => document.getElementById(id);

  function matches(page) {
    const archived = !!page.archived_at;
    if (ui.status === 'active' && archived) return false;
    if (ui.status === 'published' && (archived || page.status !== 'published')) return false;
    if (ui.status === 'draft' && (archived || page.status === 'published')) return false;
    if (ui.status === 'archived' && !archived) return false;
    const q = ui.search.trim().toLowerCase();
    if (!q) return true;
    return [page.title, page.slug, page.folder].some((v) => String(v || '').toLowerCase().includes(q));
  }

  function folderNames() {
    return [...new Set(getPages().map((p) => p.folder).filter(Boolean))].sort((a, b) => a.localeCompare(b));
  }

  function statusBadge(page) {
    if (page.archived_at) return ['Archived', 'badge--archived'];
    if (page.status === 'published') return ['Published', 'badge--published'];
    return ['Draft', 'badge--draft'];
  }

  function pageRow(page) {
    const row = el('div', 'pages-row' + (ui.selected.has(page.id) ? ' is-selected' : ''));
    row.dataset.pageId = String(page.id);
    const check = el('input');
    check.type = 'checkbox';
    check.disabled = !!ui.kind;
    if (ui.kind) check.classList.add('hidden');
    check.checked = ui.selected.has(page.id);
    check.setAttribute('aria-label', `Select ${page.title}`);
    check.addEventListener('change', () => {
      if (check.checked) ui.selected.add(page.id);
      else ui.selected.delete(page.id);
      render();
    });
    const open = el('button', 'pages-row__title', label(page));
    open.type = 'button';
    open.title = 'Open in the Studio';
    open.addEventListener('click', () => openPage(page.id, page.page_kind));
    const slug = el('span', 'pages-row__slug muted', `/${page.slug}`);
    const [text, cls] = statusBadge(page);
    const badge = el('span', `badge ${cls}`, text);
    const when = el('span', 'pages-row__when muted', timeAgo(page.updated_at));
    const tags = el('span', 'pages-row__tags');
    tags.appendChild(badge);
    row.append(check, open, slug, tags);
    // Columns from plugins: a badge when the column maps the value to one, plain text otherwise.
    const values = getColumnValues();
    getColumns().forEach((col) => {
      const value = values?.[col.id]?.[page.id];
      if (value === undefined || value === '') return;
      const mapped = col.badges?.[value];
      const cell = el('span', mapped ? `badge badge--${mapped.tone || 'neutral'}` : 'pages-row__col muted', mapped ? mapped.label : String(value));
      cell.title = col.label;
      cell.dataset.column = col.id;
      tags.appendChild(cell);
    });
    row.appendChild(when);
    return row;
  }

  function folderGroup(name, pages) {
    const key = name || '';
    const searching = ui.search.trim() !== '';
    const collapsed = !searching && ui.collapsed.has(key);
    const group = el('section', 'pages-folder' + (collapsed ? ' is-collapsed' : ''));
    const head = el('div', 'pages-folder__head');
    const toggle = el('button', 'pages-folder__toggle');
    toggle.type = 'button';
    toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
    toggle.append(el('span', 'pages-folder__caret', collapsed ? '▸' : '▾'), el('strong', '', name || 'No folder'), el('span', 'muted', ` ${pages.length}`));
    toggle.addEventListener('click', () => {
      if (ui.collapsed.has(key)) ui.collapsed.delete(key);
      else ui.collapsed.add(key);
      writeCollapsed(ui.collapsed);
      render();
    });
    head.appendChild(toggle);
    if (name) {
      const rename = el('button', 'btn btn--ghost btn--sm', 'Rename');
      rename.type = 'button';
      rename.addEventListener('click', () => renameFolder(name));
      head.appendChild(rename);
    }
    group.appendChild(head);
    if (!collapsed) {
      const body = el('div', 'pages-folder__body');
      pages.forEach((page) => body.appendChild(pageRow(page)));
      group.appendChild(body);
    }
    return group;
  }

  function render() {
    const list = $('pages-list');
    if (!list) return;
    const all = getPages();
    const visible = all.filter(matches);
    const visibleIds = new Set(visible.map((p) => p.id));
    ui.selected = new Set([...ui.selected].filter((id) => visibleIds.has(id)));
    list.innerHTML = '';
    if (!all.length) {
      list.appendChild(emptyState({
        title: 'No pages yet',
        text: 'Pages are what visitors see on your site. Create your first one, then add sections to it in the Studio.',
        actions: [{ label: 'New page', primary: true, onClick: newPage }],
      }));
    } else if (!visible.length) {
      const filtered = ui.search.trim() !== '' || ui.status !== 'active';
      list.appendChild(emptyState({
        title: filtered ? 'No pages match' : 'Nothing here',
        text: filtered ? 'Try a different search, or show all pages.' : 'Every page is archived. Restore one from the Archived filter.',
        actions: filtered ? [{
          label: 'Clear filters',
          onClick: () => {
            ui.search = '';
            ui.status = 'active';
            $('pages-search').value = '';
            $('pages-status').value = 'active';
            render();
          },
        }] : [],
      }));
    } else {
      const groups = new Map();
      visible.forEach((page) => {
        const key = page.folder || '';
        if (!groups.has(key)) groups.set(key, []);
        groups.get(key).push(page);
      });
      const names = [...groups.keys()].filter(Boolean).sort((a, b) => a.localeCompare(b));
      const useGroups = names.length > 0;
      if (useGroups) {
        names.forEach((name) => list.appendChild(folderGroup(name, groups.get(name))));
        if (groups.has('')) list.appendChild(folderGroup('', groups.get('')));
      } else {
        const body = el('div', 'pages-folder__body');
        visible.forEach((page) => body.appendChild(pageRow(page)));
        list.appendChild(body);
      }
    }
    renderKinds();
    renderBulk(visible);
  }

  function renderKinds() {
    const select = $('pages-kind');
    if (!select) return;
    const kinds = getKinds();
    select.classList.toggle('hidden', kinds.length === 0);
    if (select.dataset.kinds === kinds.map((k) => k.id).join(',')) return;
    select.dataset.kinds = kinds.map((k) => k.id).join(',');
    select.innerHTML = '';
    const all = el('option', '', 'Pages');
    all.value = '';
    select.appendChild(all);
    kinds.forEach((kind) => {
      const opt = el('option', '', kind.plural || kind.label);
      opt.value = kind.id;
      select.appendChild(opt);
    });
    select.value = ui.kind;
  }

  let templates = [];

  function renderBulk(visible) {
    const n = ui.selected.size;
    const selectedPages = getPages().filter((p) => ui.selected.has(p.id));
    $('pages-bulk').classList.toggle('hidden', n === 0);
    $('pages-bulk-count').textContent = `${n} selected`;
    const all = $('pages-select-all');
    all.checked = visible.length > 0 && n === visible.length;
    all.indeterminate = n > 0 && n < visible.length;
    all.disabled = visible.length === 0;
    $('pages-bulk-publish').disabled = !selectedPages.some((p) => !p.archived_at);
    $('pages-bulk-archive').disabled = !selectedPages.some((p) => !p.archived_at && p.slug !== 'index');
    $('pages-bulk-restore').classList.toggle('hidden', !selectedPages.some((p) => p.archived_at));
    const move = $('pages-bulk-move');
    move.innerHTML = '';
    const add = (value, text) => {
      const opt = el('option', '', text);
      opt.value = value;
      move.appendChild(opt);
    };
    add('', 'Move to folder…');
    add('__none__', 'No folder');
    folderNames().forEach((name) => add(`f:${name}`, name));
    add('__new__', 'New folder…');
    const more = $('pages-bulk-more');
    more.innerHTML = '';
    const addMore = (value, text) => {
      const opt = el('option', '', text);
      opt.value = value;
      more.appendChild(opt);
    };
    addMore('', 'More…');
    addMore('unpublish', 'Unpublish (back to draft)');
    addMore('duplicate', 'Duplicate');
    templates.forEach((t) => addMore(`t:${t.id}`, `Use template: ${t.name}`));
  }

  async function bulk(action, extra = {}) {
    const ids = [...ui.selected];
    if (!ids.length) return;
    try {
      const result = await api('api/pages/bulk', { method: 'POST', body: JSON.stringify({ action, ids, ...extra }) });
      const done = result.done?.length || 0;
      const skipped = result.skipped || [];
      const verbs = { publish: 'Published', archive: 'Archived', restore: 'Restored', move: 'Moved', unpublish: 'Unpublished', duplicate: 'Duplicated', template: 'Changed the template of' };
      let message = `${verbs[action]} ${done} page${done === 1 ? '' : 's'}`;
      if (skipped.length) message += `. Skipped ${skipped.length}: ${skipped.map((s) => `${s.title} (${s.reason})`).join('; ')}`;
      ui.selected.clear();
      await onChanged(ids);
      render();
      showStatus(toast, message, done === 0 && skipped.length > 0);
    } catch (error) {
      showStatus(toast, error.message, true);
    }
  }

  async function renameFolder(name) {
    const next = window.prompt(`Rename folder "${name}" to:`, name);
    if (next === null || next.trim() === name) return;
    const ids = getPages().filter((p) => p.folder === name).map((p) => p.id);
    ui.selected = new Set(ids);
    await bulk('move', { folder: next });
  }

  function bind() {
    if (ui.bound) return;
    ui.bound = true;
    $('pages-search').addEventListener('input', (e) => {
      ui.search = e.target.value;
      render();
    });
    $('pages-status').addEventListener('change', (e) => {
      ui.status = e.target.value;
      render();
    });
    $('pages-kind')?.addEventListener('change', async (e) => {
      ui.kind = e.target.value;
      ui.selected.clear();
      try {
        ui.kindPages = ui.kind ? await loadKind(ui.kind) : [];
      } catch (error) {
        ui.kind = '';
        e.target.value = '';
        showStatus(toast, error.message, true);
      }
      render();
    });
    $('pages-new').addEventListener('click', newPage);
    $('pages-select-all').addEventListener('change', (e) => {
      ui.selected = e.target.checked ? new Set(getPages().filter(matches).map((p) => p.id)) : new Set();
      render();
    });
    $('pages-bulk-clear').addEventListener('click', () => {
      ui.selected.clear();
      render();
    });
    $('pages-bulk-publish').addEventListener('click', () => {
      if (window.confirm(`Publish ${ui.selected.size} selected page${ui.selected.size === 1 ? '' : 's'}? Archived pages are skipped.`)) bulk('publish');
    });
    $('pages-bulk-archive').addEventListener('click', () => {
      if (window.confirm(`Archive ${ui.selected.size} selected page${ui.selected.size === 1 ? '' : 's'}? Their live files are removed. You can restore them later.`)) bulk('archive');
    });
    $('pages-bulk-restore').addEventListener('click', () => bulk('restore'));
    $('pages-bulk-more').addEventListener('change', async (e) => {
      const value = e.target.value;
      e.target.value = '';
      if (!value) return;
      if (value === 'unpublish') {
        if (window.confirm(`Unpublish ${ui.selected.size} selected page${ui.selected.size === 1 ? '' : 's'}? Their live files are removed and they go back to draft.`)) bulk('unpublish');
      } else if (value === 'duplicate') {
        bulk('duplicate');
      } else if (value.startsWith('t:')) {
        bulk('template', { template_id: Number(value.slice(2)) });
      }
    });
    api('api/templates').then((r) => {
      templates = r.templates || [];
      render();
    }).catch(() => {});
    $('pages-bulk-move').addEventListener('change', (e) => {
      const value = e.target.value;
      if (!value) return;
      if (value === '__new__') {
        const name = window.prompt('New folder name:');
        if (name && name.trim()) bulk('move', { folder: name });
      } else {
        bulk('move', { folder: value === '__none__' ? '' : value.slice(2) });
      }
      e.target.value = '';
    });
  }

  return { bind, render };
}
