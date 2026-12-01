/** Global sections: the drawer list, the inspector panel and the banner shown while editing one. */

function el(tag, attrs = {}, ...kids) {
  const node = document.createElement(tag);
  Object.entries(attrs).forEach(([k, v]) => {
    if (k === 'class') node.className = v;
    else if (k === 'text') node.textContent = v;
    else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
    else if (v !== false && v != null) node.setAttribute(k, v === true ? '' : v);
  });
  kids.forEach((kid) => kid && node.append(kid));
  return node;
}

export const GLOBAL_SLUG = 'global-section';

export function isGlobalRef(node) {
  return node?.block_type?.slug === GLOBAL_SLUG;
}

/** Section ids placed on a page, as a stable string. Used to know when usage counts changed. */
export function refKey(blocks) {
  const ids = [];
  const walk = (nodes) => (nodes || []).forEach((n) => {
    if (isGlobalRef(n)) ids.push(Number(n.data?.section_id) || 0);
    walk(n.children);
  });
  walk(blocks);
  return ids.join(',');
}

const pagesText = (n) => (n === 1 ? '1 page' : `${n} pages`);

/** Drawer list: click a row to add the section, "Edit" to open it. */
export function renderGlobalList(root, sections, { onInsert, onEdit, canInsert }) {
  root.innerHTML = '';
  if (!sections.length) {
    root.append(el('p', { class: 'muted', text: 'None yet. Select a section on the page, then choose Make global in Content.' }));
    return;
  }
  sections.forEach((section) => {
    root.append(el('div', { class: 'global-item' },
      el('button', {
        type: 'button',
        class: 'global-item__add',
        title: canInsert() ? `Add ${section.name} to the page` : 'Global sections cannot hold other global sections',
        disabled: !canInsert(),
        onclick: () => onInsert(section),
      },
      el('strong', { text: section.name }),
      el('span', { class: 'muted', text: `Used on ${pagesText(section.uses)}` })),
      el('button', {
        type: 'button', class: 'btn btn--ghost btn--sm', text: 'Edit',
        title: 'Edit this section for every page that uses it',
        onclick: () => onEdit(section.id),
      })));
  });
}

/** Content tab for a Global section block. */
export function renderGlobalPanel(root, node, section, { onEdit, onDetach }) {
  root.innerHTML = '';
  if (!section) {
    root.append(
      el('p', { class: 'global-panel__title', text: 'Global section missing' }),
      el('p', { class: 'muted', text: 'This section was deleted. It is left out of the published page. Remove the block.' }));
    return;
  }
  root.append(
    el('p', { class: 'global-panel__title', text: `Global section: ${section.name}` }),
    el('p', { class: 'muted', text: `Shared by ${pagesText(section.uses)}. Edit it once and every page that uses it changes. Pages go live the next time they are published, or press Update pages while editing the section.` }),
    el('div', { class: 'global-panel__actions' },
      el('button', { type: 'button', class: 'btn btn--primary btn--sm', text: 'Edit global section', onclick: () => onEdit(section.id) }),
      el('button', {
        type: 'button', class: 'btn btn--ghost btn--sm', text: 'Detach',
        title: 'Replace this block with its own editable copy',
        onclick: onDetach,
      })));
  if (section.pages?.length) {
    root.append(el('details', { class: 'acc' },
      el('summary', { text: 'Pages using it' }),
      el('ul', { class: 'global-panel__pages' }, ...section.pages.map((p) => el('li', { text: p.title })))));
  }
}

/** Content tab for an ordinary block: turn it into a global section. */
export function renderMakeGlobal(root, node, { onMake }) {
  const input = el('input', { type: 'text', value: node.block_type?.name || 'Section', 'aria-label': 'Global section name' });
  root.append(el('div', { class: 'global-make' },
    el('details', { class: 'acc' },
      el('summary', { text: 'Make global' }),
      el('p', { class: 'muted', text: 'Move this block into a shared section. It then appears here as a reference, and you can place it on other pages.' }),
      el('div', { class: 'contact-form__field' }, el('label', { text: 'Section name' }), input),
      el('button', {
        type: 'button', class: 'btn btn--ghost btn--sm', text: 'Make global',
        onclick: () => onMake(input.value.trim()),
      }))));
}

/** Banner above the canvas while a global section is open. */
export function bindGlobalBanner({ onName, onUpdate, onBack, onDelete }) {
  document.getElementById('global-name').addEventListener('input', (e) => onName(e.target.value));
  document.getElementById('global-update').addEventListener('click', onUpdate);
  document.getElementById('global-back').addEventListener('click', onBack);
  document.getElementById('global-delete').addEventListener('click', onDelete);
}

export function showGlobalBanner(section, page, backTitle) {
  const banner = document.getElementById('global-banner');
  banner.classList.toggle('hidden', !section);
  if (!section) return;
  const name = document.getElementById('global-name');
  if (document.activeElement !== name) name.value = page.title || section.name;
  const uses = section.uses;
  document.getElementById('global-uses').textContent = uses
    ? `Used on ${pagesText(uses)}. Changes show on the site after Update pages.`
    : 'Not used on any page yet.';
  document.getElementById('global-update').textContent = uses ? `Update ${pagesText(uses)}` : 'Save';
  const back = document.getElementById('global-back');
  back.textContent = backTitle ? `Back to ${backTitle}` : 'Done';
}
