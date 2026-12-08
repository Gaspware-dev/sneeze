import { api } from './api.js';

// Before a page is archived: which pages link to it, and where visitors should go instead.

const el = (tag, cls = '', text = '') => {
  const n = document.createElement(tag);
  if (cls) n.className = cls;
  if (text) n.textContent = text;
  return n;
};

/**
 * Resolves to {proceed: boolean, redirectTo: string}. Pages nobody links to are archived without asking.
 * @param {{id: number, title: string}} page
 */
export async function askBeforeRemoving(page) {
  let info;
  try {
    info = await api(`api/pages/${page.id}/inbound-links`);
  } catch {
    return { proceed: true, redirectTo: '' };
  }
  if (!info.links.length) return { proceed: true, redirectTo: '' };

  return new Promise((resolve) => {
    const d = el('dialog', 'removal-dialog');
    d.setAttribute('aria-label', `Archive ${page.title}`);
    d.appendChild(el('h3', '', `${info.links.length} page${info.links.length === 1 ? ' links' : 's link'} to “${page.title}”`));
    d.appendChild(el('p', 'muted', 'After archiving, these links lead to a missing page until you change them. You can also send visitors who still use the old address somewhere else.'));
    const list = el('ul', 'removal-dialog__list');
    info.links.forEach((l) => list.appendChild(el('li', '', `${l.title} (${l.count} link${l.count === 1 ? '' : 's'})`)));
    d.appendChild(list);
    const label = el('label', '', 'Send visitors to');
    label.htmlFor = 'removal-target';
    const select = el('select');
    select.id = 'removal-target';
    select.appendChild(new Option('Nowhere (the old address stops working)', ''));
    info.targets.forEach((t) => select.appendChild(new Option(t.label, t.url)));
    select.value = info.targets[0]?.url || '';
    const row = el('div', 'removal-dialog__actions');
    const cancel = el('button', 'btn btn--ghost', 'Cancel');
    const go = el('button', 'btn btn--primary', 'Archive');
    [cancel, go].forEach((b) => { b.type = 'button'; });
    row.append(cancel, go);
    d.append(label, select, row);
    let result = { proceed: false, redirectTo: '' };
    cancel.addEventListener('click', () => d.close());
    go.addEventListener('click', () => { result = { proceed: true, redirectTo: select.value }; d.close(); });
    d.addEventListener('close', () => { d.remove(); resolve(result); });
    document.body.appendChild(d);
    d.showModal();
  });
}
