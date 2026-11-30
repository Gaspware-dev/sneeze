import { api, showStatus } from './api.js';

// Site navigation editor (Settings workspace).
// The menu is a tree of { page_id, label, children } with one level of subitems.

const nav = {
  mode: 'auto',
  items: [],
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

function activePages() {
  return nav.pages.filter((p) => !p.archived_at);
}

function usedIds(items = nav.items, out = new Set()) {
  items.forEach((item) => {
    out.add(Number(item.page_id));
    usedIds(item.children || [], out);
  });
  return out;
}

function clone(items) {
  return items.map((item) => ({
    page_id: Number(item.page_id),
    label: item.label || '',
    children: clone(item.children || []),
  }));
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
  const page = pageById(item.page_id);
  const isChild = parentIndex !== null;
  const row = el('li', { class: `nav-editor__item${isChild ? ' nav-editor__item--child' : ''}` });

  const main = el('div', { class: 'nav-editor__row' });
  const label = el('input', {
    type: 'text',
    class: 'nav-editor__label',
    placeholder: page ? page.title : 'Missing page',
    'aria-label': `Menu label for ${page ? page.title : 'missing page'}`,
    maxlength: '200',
  });
  label.value = item.label || '';
  label.addEventListener('input', () => {
    item.label = label.value;
  });
  main.appendChild(label);

  const meta = el('span', { class: 'nav-editor__meta muted' });
  if (!page) meta.textContent = 'Page deleted, hidden';
  else if (page.archived_at) meta.textContent = `${page.slug}.html · archived, hidden`;
  else meta.textContent = page.slug === 'index' ? 'index.html' : `${page.slug}.html`;
  main.appendChild(meta);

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
    button('→', 'Make subitem of the item above', () => indent(index), index === 0);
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
  const custom = nav.mode === 'custom';
  box.querySelector('#nav-mode-auto').checked = !custom;
  box.querySelector('#nav-mode-custom').checked = custom;
  box.querySelector('#nav-editor').classList.toggle('hidden', !custom);
  box.querySelector('#nav-header-warning').classList.toggle('hidden', nav.headerUsesNav);

  const list = box.querySelector('#nav-items');
  list.replaceChildren();
  nav.items.forEach((item, i) => list.appendChild(itemRow(item, null, i, nav.items)));
  box.querySelector('#nav-empty').classList.toggle('hidden', nav.items.length > 0);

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
      nav.mode = radio.value === 'custom' ? 'custom' : 'auto';
      if (nav.mode === 'custom' && !nav.items.length) {
        // Start from what the site shows today.
        nav.items = activePages().map((p) => ({ page_id: Number(p.id), label: '', children: [] }));
      }
      render();
    });
  });

  box.querySelector('#nav-add-btn').addEventListener('click', () => {
    const id = Number(box.querySelector('#nav-add-page').value);
    if (!id) return;
    nav.items.push({ page_id: id, label: '', children: [] });
    render();
  });

  box.querySelector('#nav-save').addEventListener('click', async () => {
    try {
      const data = await api('api/navigation', {
        method: 'PUT',
        body: JSON.stringify({ mode: nav.mode, items: nav.items }),
      });
      apply(data);
      showStatus(status, 'Navigation saved. Publish all pages to update the live site.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}

function apply(data) {
  nav.mode = data.navigation?.mode === 'custom' ? 'custom' : 'auto';
  nav.items = clone(data.navigation?.items || []);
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
