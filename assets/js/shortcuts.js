// Keyboard shortcut list shown by "?" (and "Keyboard shortcuts" in the command palette).
// Studio shortcuts are handled in admin.js and palette.js; this file only describes them.
import { pluginCommands } from './palette.js';

const IS_MAC = /Mac|iPhone|iPad/.test(navigator.platform || navigator.userAgent || '');
export const MOD = IS_MAC ? '⌘' : 'Ctrl';

/** Show "mod+k" style shortcuts with the platform's modifier. */
export function formatShortcut(text) {
  return String(text)
    .split('+')
    .map((part) => {
      const p = part.trim();
      const low = p.toLowerCase();
      if (low === 'mod') return MOD;
      if (low === 'alt') return IS_MAC ? '⌥' : 'Alt';
      if (low === 'shift') return IS_MAC ? '⇧' : 'Shift';
      if (low === 'up') return '↑';
      if (low === 'down') return '↓';
      return p.length === 1 ? p.toUpperCase() : p;
    });
}

export const SHORTCUT_GROUPS = [
  {
    title: 'Everywhere',
    items: [
      ['mod+K', 'Open the command palette'],
      ['?', 'Show this list'],
      ['mod+S', 'Save draft'],
    ],
  },
  {
    title: 'Editing a page',
    items: [
      ['mod+Z', 'Undo'],
      ['mod+shift+Z', 'Redo'],
      ['mod+Y', 'Redo'],
      ['mod+D', 'Duplicate the selected section'],
      ['mod+C', 'Copy the selected block'],
      ['mod+X', 'Cut the selected block'],
      ['mod+V', 'Paste a copied block (also from another tab)'],
      ['alt+Up', 'Move the selected section up'],
      ['alt+Down', 'Move the selected section down'],
      ['Delete', 'Remove the selected section'],
      ['alt+M', 'Switch between Simple and Pro'],
      ['[', 'Show or hide the sections panel'],
      [']', 'Show or hide the inspector'],
      ['\\', 'Hide or show both panels (focus on the canvas)'],
    ],
  },
  {
    title: 'In the command palette',
    items: [
      ['Up', 'Previous result'],
      ['Down', 'Next result'],
      ['Enter', 'Run the highlighted result'],
      ['Esc', 'Close'],
    ],
  },
];

let dialog = null;

function build() {
  const d = document.createElement('dialog');
  d.className = 'kbd-dialog';
  d.setAttribute('aria-labelledby', 'kbd-title');
  d.innerHTML = '<div class="kbd-dialog__head"><h2 id="kbd-title">Keyboard shortcuts</h2>'
    + '<button type="button" class="btn btn--ghost btn--sm" data-close>Close</button></div>'
    + '<div class="kbd-dialog__body"></div>';
  d.addEventListener('click', (e) => {
    if (e.target === d || e.target.closest('[data-close]')) d.close();
  });
  document.body.appendChild(d);
  return d;
}

function row(keys, label) {
  const li = document.createElement('li');
  const text = document.createElement('span');
  text.textContent = label;
  const kbds = document.createElement('span');
  kbds.className = 'kbd-keys';
  keys.forEach((k) => {
    const kbd = document.createElement('kbd');
    kbd.textContent = k;
    kbds.appendChild(kbd);
  });
  li.append(text, kbds);
  return li;
}

export function openShortcuts() {
  if (!dialog) dialog = build();
  if (dialog.open) return;
  const body = dialog.querySelector('.kbd-dialog__body');
  body.replaceChildren();
  const groups = SHORTCUT_GROUPS.map((g) => ({ title: g.title, rows: g.items.map(([k, l]) => [formatShortcut(k), l]) }));
  const extra = pluginCommands().filter((c) => c.shortcut);
  if (extra.length) {
    groups.push({ title: 'Plugins', rows: extra.map((c) => [formatShortcut(c.shortcut), c.label]) });
  }
  groups.forEach((g) => {
    const section = document.createElement('section');
    const h = document.createElement('h3');
    h.textContent = g.title;
    const ul = document.createElement('ul');
    g.rows.forEach(([keys, label]) => ul.appendChild(row(keys, label)));
    section.append(h, ul);
    body.appendChild(section);
  });
  dialog.showModal();
}

function isTyping(target) {
  return !!target?.closest?.('input, textarea, select, [contenteditable="true"], .CodeMirror, .ql-editor');
}

export function bindShortcutSheet() {
  document.addEventListener('keydown', (e) => {
    if (e.key !== '?' || e.ctrlKey || e.metaKey || e.altKey) return;
    if (isTyping(e.target) || document.querySelector('dialog[open]')) return;
    e.preventDefault();
    openShortcuts();
  });
}
