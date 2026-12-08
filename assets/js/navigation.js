import { api, showStatus } from './api.js';

// Site navigation editor (Settings workspace).
// The menu is a tree of items with one level of subitems:
//   { type: 'page', page_id, label, children } or { type: 'link', url, label, children }

const nav = {
  mode: 'auto',
  items: [],
  customItems: [],
  sectionItems: [],
  destinations: [],
  pages: [],
  headerUsesNav: true,
  bound: false,
};

function root() {
  return document.getElementById('nav-settings');
}

function el(tag, attrs = {}, text = '') {
  const node = document.createElement(tag);
  Object.entries(attrs).forEach(([key, value]) => {
    if (key === 'class') node.className = value;
    else node.setAttribute(key, value);
  });
  if (text) node.textContent = text;
  return node;
}

function pageById(id) {
  return nav.pages.find((p) => Number(p.id) === Number(id)) || null;
}

function destById(id) {
  return (nav.destinations || []).find((d) => d.id === id) || null;
}

function activePages() {
  return nav.pages.filter((p) => !p.archived_at);
}

function usedIds(items = nav.items, out = new Set()) {
  items.forEach((item) => {
    if (item.type === 'page') out.add(Number(item.page_id));
    usedIds(item.children || [], out);
  });
  return out;
}

function clone(items) {
  return items.map((item) => {
    const children = clone(item.children || []);
    if (item.type === 'sections') return { type: 'sections', label: '', children: [] };
    if (item.type === 'group') return { type: 'group', label: item.label || '', children };
    if (item.type === 'destination') return { type: 'destination', dest: item.dest || '', label: item.label || '', children };
    if (item.type === 'link') return { type: 'link', url: item.url || '', label: item.label || '', children };
    return { type: 'page', page_id: Number(item.page_id), label: item.label || '', children };
  });
}

// Same rules as NavRepository::cleanUrl on the server.
function validUrl(url) {
  const value = url.trim();
  if (!value || /[\u0000-\u0020\u007f]/.test(value) || value.startsWith('//')) return false;
  const scheme = value.match(/^([a-z][a-z0-9+.-]*):/i);
  return !scheme || ['http', 'https', 'mailto', 'tel'].includes(scheme[1].toLowerCase());
}

function invalidLinks(items = nav.items, out = []) {
  items.forEach((item) => {
    if (item.type === 'link' && (!item.label.trim() || !validUrl(item.url))) out.push(item);
    if (item.type === 'group' && !item.label.trim()) out.push(item);
    invalidLinks(item.children || [], out);
  });
  return out;
}

function listAt(parentIndex) {
  return parentIndex === null ? nav.items : nav.items[parentIndex].children;
}

function move(parentIndex, index, delta) {
  const list = listAt(parentIndex);
  const target = index + delta;
  if (target < 0 || target >= list.length) return;
  [list[index], list[target]] = [list[target], list[index]];
  render();
}

function indent(index) {
  if (index === 0) return;
  const [item] = nav.items.splice(index, 1);
  const parent = nav.items[index - 1];
  const lifted = item.children || [];
  item.children = [];
  parent.children.push(item, ...lifted);
  render();
}

function outdent(parentIndex, index) {
  const parent = nav.items[parentIndex];
  const [item] = parent.children.splice(index, 1);
  item.children = [];
  nav.items.splice(parentIndex + 1, 0, item);
  render();
}

function remove(parentIndex, index) {
  const list = listAt(parentIndex);
  const [item] = list.splice(index, 1);
  // Subitems of a removed top-level item move up instead of disappearing.
  list.splice(index, 0, ...(item.children || []));
  render();
}

function itemRow(item, parentIndex, index, siblings) {
  if (item.type === 'sections') {
    const row = el('li', { class: 'nav-editor__item' });
    const main = el('div', { class: 'nav-editor__row' });
    main.appendChild(el('span', { class: 'nav-editor__label' }, 'Home page sections (blocks set to “Show in menu”)'));
    const ops = el('span', { class: 'nav-editor__ops' });
    const mk = (text, title, fn, disabled) => {
      const b = el('button', { type: 'button', class: 'btn btn--ghost btn--sm', title, 'aria-label': title }, text);
      b.disabled = !!disabled;
      b.addEventListener('click', fn);
      ops.appendChild(b);
    };
    mk('↑', 'Move up', () => move(parentIndex, index, -1), index === 0);
    mk('↓', 'Move down', () => move(parentIndex, index, 1), index === siblings.length - 1);
    if (parentIndex !== null) mk('←', 'Make top-level item', () => outdent(parentIndex, index));
    else mk('→', 'Make subitem of the item above', () => indent(index), index === 0 || siblings[index - 1].type === 'sections');
    mk('✕', 'Remove', () => { siblings.splice(index, 1); render(); });
    main.appendChild(ops);
    row.appendChild(main);
    return row;
  }
  const isLink = item.type === 'link';
  const isGroup = item.type === 'group';
  const isDest = item.type === 'destination';
  const dest = isDest ? destById(item.dest) : null;
  const page = isLink || isGroup || isDest ? null : pageById(item.page_id);
  const isChild = parentIndex !== null;
  const row = el('li', { class: `nav-editor__item${isChild ? ' nav-editor__item--child' : ''}` });

  const main = el('div', { class: 'nav-editor__row' });
  const name = isGroup ? (item.label || 'group') : isLink ? (item.label || 'custom link') : isDest ? (item.label || (dest ? dest.label : item.dest)) : (page ? page.title : 'missing page');
  const label = el('input', {
    type: 'text',
    class: 'nav-editor__label',
    placeholder: isLink || isGroup ? 'Label (required)' : isDest ? (dest ? dest.label : item.dest) : (page ? page.title : 'Missing page'),
    'aria-label': `Menu label for ${name}`,
    maxlength: '200',
  });
  label.value = item.label || '';
  label.addEventListener('input', () => {
    item.label = label.value;
  });
  main.appendChild(label);

  if (isGroup) {
    main.appendChild(el('span', { class: 'nav-editor__meta muted' }, 'Group, opens a dropdown'));
  } else if (isDest) {
    main.appendChild(el('span', { class: 'nav-editor__meta muted' }, dest ? `Plugin link · ${dest.url}` : 'Plugin is off, hidden'));
  } else if (isLink) {
    const url = el('input', {
      type: 'text',
      class: 'nav-editor__url',
      placeholder: 'https://… or #section',
      'aria-label': `Link address for ${name}`,
      maxlength: '2000',
      spellcheck: 'false',
    });
    url.value = item.url || '';
    const mark = () => url.classList.toggle('is-invalid', !validUrl(url.value));
    url.addEventListener('input', () => {
      item.url = url.value;
      mark();
    });
    mark();
    main.appendChild(url);
  } else {
    const meta = el('span', { class: 'nav-editor__meta muted' });
    if (!page) meta.textContent = 'Page deleted, hidden';
    else if (page.archived_at) meta.textContent = `${page.slug}.html · archived, hidden`;
    else meta.textContent = page.slug === 'index' ? 'index.html' : `${page.slug}.html`;
    main.appendChild(meta);
  }

  const ops = el('span', { class: 'nav-editor__ops' });
  const button = (text, title, onClick, disabled = false) => {
    const b = el('button', { type: 'button', class: 'btn btn--ghost btn--sm', title, 'aria-label': title }, text);
    b.disabled = disabled;
    b.addEventListener('click', onClick);
    ops.appendChild(b);
  };
  button('↑', 'Move up', () => move(parentIndex, index, -1), index === 0);
  button('↓', 'Move down', () => move(parentIndex, index, 1), index === siblings.length - 1);
  if (isChild) {
    button('←', 'Make top-level item', () => outdent(parentIndex, index));
  } else {
    // A group cannot sit inside another item; any other item can move into the group above it.
    button('→', 'Make subitem of the item above', () => indent(index), index === 0 || isGroup || siblings[index - 1].type === 'sections');
  }
  button('✕', 'Remove from menu', () => remove(parentIndex, index));
  main.appendChild(ops);
  row.appendChild(main);

  if (!isChild && item.children.length) {
    const sub = el('ul', { class: 'nav-editor__list nav-editor__list--sub' });
    item.children.forEach((child, i) => sub.appendChild(itemRow(child, index, i, item.children)));
    row.appendChild(sub);
  }
  return row;
}

function render() {
  const box = root();
  if (!box) return;
  const custom = nav.mode === 'custom' || nav.mode === 'sections';
  box.querySelector('#nav-mode-auto').checked = nav.mode === 'auto';
  box.querySelector('#nav-mode-custom').checked = custom;
  box.querySelector('#nav-mode-sections').checked = nav.mode === 'sections';
  const addSections = box.querySelector('#nav-add-sections');
  addSections.disabled = nav.items.some((i) => i.type === 'sections');
  box.querySelector('#nav-editor').classList.toggle('hidden', !custom);
  box.querySelector('#nav-header-warning').classList.toggle('hidden', nav.headerUsesNav);

  const list = box.querySelector('#nav-items');
  list.replaceChildren();
  nav.items.forEach((item, i) => list.appendChild(itemRow(item, null, i, nav.items)));
  box.querySelector('#nav-empty').classList.toggle('hidden', nav.items.length > 0);
  const destSelect = box.querySelector('#nav-add-dest');
  const destRow = box.querySelector('#nav-add-dest-row');
  destSelect.replaceChildren();
  (nav.destinations || []).forEach((d) => destSelect.appendChild(el('option', { value: d.id }, `${d.label} (${d.url})`)));
  destRow.classList.toggle('hidden', !(nav.destinations || []).length);

  const select = box.querySelector('#nav-add-page');
  const used = usedIds();
  select.replaceChildren();
  const available = activePages().filter((p) => !used.has(Number(p.id)));
  available.forEach((p) => select.appendChild(el('option', { value: String(p.id) }, p.title)));
  if (!available.length) select.appendChild(el('option', { value: '' }, 'All pages are in the menu'));
  select.disabled = !available.length;
  box.querySelector('#nav-add-btn').disabled = !available.length;
}

function bind() {
  const box = root();
  if (!box || nav.bound) return;
  nav.bound = true;
  const status = box.querySelector('#nav-status');

  box.querySelectorAll('input[name="nav-mode"]').forEach((radio) => {
    radio.addEventListener('change', () => {
      nav.mode = ['custom', 'sections'].includes(radio.value) ? radio.value : 'auto';
      pickList();
      if (nav.mode === 'custom' && !nav.items.length) {
        // Start from what the site shows today.
        nav.items.push(...activePages().map((p) => ({ type: 'page', page_id: Number(p.id), label: '', children: [] })));
      }
      render();
    });
  });

  box.querySelector('#nav-add-group-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const input = box.querySelector('#nav-group-label');
    if (!input.value.trim()) {
      showStatus(status, 'Give the group a label.', true);
      input.focus();
      return;
    }
    nav.items.push({ type: 'group', label: input.value.trim(), children: [] });
    input.value = '';
    status.classList.add('hidden');
    render();
  });

  box.querySelector('#nav-add-sections').addEventListener('click', () => {
    nav.items.push({ type: 'sections', label: '', children: [] });
    render();
  });

  box.querySelector('#nav-add-dest-btn').addEventListener('click', () => {
    const id = box.querySelector('#nav-add-dest').value;
    if (!id) return;
    nav.items.push({ type: 'destination', dest: id, label: '', children: [] });
    render();
  });

  box.querySelector('#nav-add-btn').addEventListener('click', () => {
    const id = Number(box.querySelector('#nav-add-page').value);
    if (!id) return;
    nav.items.push({ type: 'page', page_id: id, label: '', children: [] });
    render();
  });

  box.querySelector('#nav-add-link-form').addEventListener('submit', (e) => {
    e.preventDefault();
    const labelInput = box.querySelector('#nav-link-label');
    const urlInput = box.querySelector('#nav-link-url');
    if (!labelInput.value.trim()) {
      showStatus(status, 'Give the custom link a label.', true);
      labelInput.focus();
      return;
    }
    if (!validUrl(urlInput.value)) {
      showStatus(status, 'Use an http(s), mailto: or tel: address, a #anchor, or a site path.', true);
      urlInput.focus();
      return;
    }
    nav.items.push({ type: 'link', url: urlInput.value.trim(), label: labelInput.value.trim(), children: [] });
    labelInput.value = '';
    urlInput.value = '';
    status.classList.add('hidden');
    render();
  });

  box.querySelector('#nav-save').addEventListener('click', async () => {
    if (nav.mode !== 'auto' && invalidLinks().length) {
      showStatus(status, 'Every custom link needs a label and a valid address, and every group a label, before saving.', true);
      return;
    }
    try {
      const data = await api('api/navigation', {
        method: 'PUT',
        body: JSON.stringify({ mode: nav.mode, items: nav.customItems, sections_items: sectionsToSave() }),
      });
      apply(data);
      showStatus(status, 'Navigation saved. Publish all pages to update the live site.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}

// The custom menu and the one-page menu keep separate lists; nav.items is the one on screen.
function pickList() {
  if (nav.mode === 'sections') {
    if (!nav.sectionItems.length) nav.sectionItems.push({ type: 'sections', label: '', children: [] });
    nav.items = nav.sectionItems;
  } else {
    nav.items = nav.customItems;
  }
}

// Only the sections placeholder means "sections only", which the server stores as an empty list.
function sectionsToSave() {
  const only = nav.sectionItems.length === 1 && nav.sectionItems[0].type === 'sections';
  return only ? [] : nav.sectionItems;
}

function apply(data) {
  nav.mode = ['custom', 'sections'].includes(data.navigation?.mode) ? data.navigation.mode : 'auto';
  nav.customItems = clone(data.navigation?.items || []);
  nav.sectionItems = clone(data.navigation?.sections_items || []);
  nav.destinations = data.destinations || [];
  pickList();
  nav.headerUsesNav = data.header_uses_nav !== false;
  render();
}

export async function loadNavigation() {
  if (!root()) return;
  bind();
  const [navData, pageData] = await Promise.all([api('api/navigation'), api('api/pages')]);
  nav.pages = pageData.pages || [];
  apply(navData);
}
