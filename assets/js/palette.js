// Command palette (Ctrl/Cmd+K): jump to a page, a panel or a setting, or run an action.
// admin.js supplies the studio's own commands through bindPalette({ getCommands });
// plugins add theirs with studio.registerCommand() (see plugins.js).

const MAX_RESULTS = 40;

let provider = () => [];
const plugin = new Map(); // key -> command

/** Commands plugins registered, in registration order. */
export function pluginCommands() {
  return [...plugin.values()];
}

/** Remove every plugin command (the studio remounts plugins when they change). */
export function clearPluginCommands() {
  plugin.clear();
}

/** The parsed shortcut when the command asks to be bound and the chord is free, else null (with a notice). */
function bindable(cmd, pluginName, onError) {
  if (!cmd.bind || !cmd.shortcut) return null;
  const chord = parseShortcut(cmd.shortcut);
  if (!chord || shortcutReserved(cmd.shortcut)) {
    onError?.(new Error(`${pluginName || 'A plugin'}: the shortcut "${cmd.shortcut}" cannot be bound. Use a modifier and one key that the studio and browser do not use.`));
    return null;
  }
  return chord;
}

/**
 * Add a plugin command. `cmd` is { id, label, hint?, keywords?, shortcut?, run }.
 * Returns a function that removes it again.
 */
export function registerPluginCommand(pluginId, pluginName, cmd, onError) {
  if (!cmd || typeof cmd !== 'object' || typeof cmd.run !== 'function' || !cmd.label) return () => {};
  const key = `${pluginId}:${cmd.id || cmd.label}`;
  plugin.set(key, {
    id: key,
    group: pluginName || 'Plugins',
    label: String(cmd.label),
    hint: cmd.hint ? String(cmd.hint) : '',
    keywords: Array.isArray(cmd.keywords) ? cmd.keywords.map(String).join(' ') : String(cmd.keywords || ''),
    shortcut: cmd.shortcut ? String(cmd.shortcut) : '',
    chord: bindable(cmd, pluginName, onError),
    run: async () => {
      try {
        await cmd.run();
      } catch (error) {
        onError?.(error);
      }
    },
  });
  return () => plugin.delete(key);
}

// ---- Bound shortcuts ---------------------------------------------------------------------

/** Shortcuts the studio or the browser already use. A plugin command cannot bind these. */
const RESERVED = new Set([
  'mod+k', 'mod+s', 'mod+z', 'mod+shift+z', 'mod+y', 'mod+d', 'mod+c', 'mod+x', 'mod+v', 'mod+a',
  'mod+f', 'mod+p', 'mod+n', 'mod+t', 'mod+w', 'mod+r', 'mod+l', 'mod+q', 'mod+h', 'mod+m', 'alt+m', 'alt+up', 'alt+down',
]);

const KEY_ALIASES = { up: 'arrowup', down: 'arrowdown', left: 'arrowleft', right: 'arrowright', esc: 'escape', del: 'delete', space: ' ' };

/**
 * "mod+shift+e" as {mod, alt, shift, key}, or null when it is not a usable chord: it needs a modifier and one key.
 * "mod" is Ctrl on Windows and Linux and Command on a Mac; "ctrl" and "cmd" mean those keys exactly.
 */
export function parseShortcut(text) {
  const parts = String(text || '').toLowerCase().split('+').map((p) => p.trim()).filter(Boolean);
  if (parts.length < 2) return null;
  const chord = { mod: false, ctrl: false, meta: false, alt: false, shift: false, key: '' };
  const key = parts.pop();
  for (const part of parts) {
    if (part === 'mod') chord.mod = true;
    else if (part === 'ctrl') chord.ctrl = true;
    else if (part === 'cmd' || part === 'meta') chord.meta = true;
    else if (part === 'alt' || part === 'option') chord.alt = true;
    else if (part === 'shift') chord.shift = true;
    else return null;
  }
  if (!(chord.mod || chord.ctrl || chord.meta || chord.alt)) return null;
  chord.key = KEY_ALIASES[key] || key;
  return chord.key.length === 1 || /^(arrow(up|down|left|right)|escape|delete|enter|tab|f([1-9]|1[0-2]))$/.test(chord.key) ? chord : null;
}

export function shortcutReserved(text) {
  const chord = parseShortcut(text);
  if (!chord) return false;
  const bare = [chord.mod || chord.ctrl || chord.meta ? 'mod' : '', chord.alt ? 'alt' : '', chord.shift ? 'shift' : '', chord.key.replace('arrow', '')]
    .filter(Boolean).join('+');
  return RESERVED.has(bare) || RESERVED.has(bare.replace('alt+shift', 'alt'));
}

export function shortcutMatches(chord, e) {
  if (!chord || e.key.toLowerCase() !== chord.key) return false;
  const primary = e.ctrlKey || e.metaKey;
  if (chord.mod && !primary) return false;
  if (chord.ctrl !== e.ctrlKey && !chord.mod) return false;
  if (chord.meta !== e.metaKey && !chord.mod) return false;
  return chord.alt === e.altKey && chord.shift === e.shiftKey;
}

let shortcutsBound = false;

/** One keydown listener that runs plugin commands registered with bind: true. */
export function bindPluginShortcuts() {
  if (shortcutsBound) return;
  shortcutsBound = true;
  document.addEventListener('keydown', (e) => {
    if (e.defaultPrevented || e.repeat || document.querySelector('dialog[open]')) return;
    for (const cmd of plugin.values()) {
      if (cmd.chord && shortcutMatches(cmd.chord, e)) {
        e.preventDefault();
        cmd.run();
        return;
      }
    }
  });
}

/** Score `query` against `text`: higher is better, 0 means no match. */
export function score(query, text) {
  const q = query.toLowerCase();
  const t = text.toLowerCase();
  if (!q) return 1;
  if (t === q) return 100;
  if (t.startsWith(q)) return 80;
  const word = t.indexOf(` ${q}`);
  if (word >= 0) return 70;
  if (t.includes(q)) return 50;
  // In-order letters ("npg" finds "New page").
  let i = 0;
  let gaps = 0;
  let last = -1;
  for (let c = 0; c < t.length && i < q.length; c += 1) {
    if (t[c] === q[i]) {
      if (last >= 0 && c - last > 1) gaps += 1;
      last = c;
      i += 1;
    }
  }
  return i === q.length ? Math.max(5, 30 - gaps * 4) : 0;
}

/** Filter and rank commands for a query. Exported for tests. */
export function search(commands, query) {
  const q = query.trim();
  if (!q) return commands.slice(0, MAX_RESULTS);
  return commands
    .map((cmd) => {
      const s = Math.max(
        score(q, cmd.label) * 2,
        score(q, `${cmd.group} ${cmd.label}`),
        cmd.keywords ? score(q, cmd.keywords) : 0,
        cmd.hint ? score(q, cmd.hint) / 2 : 0,
      );
      return { cmd, s };
    })
    .filter((r) => r.s > 0)
    .sort((a, b) => b.s - a.s)
    .slice(0, MAX_RESULTS)
    .map((r) => r.cmd);
}

let dialog = null;
let input = null;
let list = null;
let results = [];
let active = 0;

function allCommands() {
  let own = [];
  try {
    own = provider() || [];
  } catch (error) {
    console.error(error);
  }
  return own.concat(pluginCommands());
}

function build() {
  const d = document.createElement('dialog');
  d.className = 'palette-dialog';
  d.setAttribute('aria-label', 'Command palette');
  d.innerHTML = '<input type="text" class="palette-dialog__input" role="combobox" aria-expanded="true"'
    + ' aria-controls="palette-list" aria-autocomplete="list" autocomplete="off" spellcheck="false"'
    + ' placeholder="Search pages, settings and actions…" aria-label="Search commands">'
    + '<ul class="palette-dialog__list" id="palette-list" role="listbox"></ul>'
    + '<p class="palette-dialog__foot muted"><span>↑↓ to move</span><span>Enter to run</span><span>Esc to close</span></p>';
  input = d.querySelector('input');
  list = d.querySelector('ul');
  input.addEventListener('input', () => render());
  input.addEventListener('keydown', (e) => {
    if (e.key === 'ArrowDown') move(1, e);
    else if (e.key === 'ArrowUp') move(-1, e);
    else if (e.key === 'Enter') {
      e.preventDefault();
      runActive();
    }
  });
  list.addEventListener('click', (e) => {
    const li = e.target.closest('li[data-index]');
    if (!li) return;
    active = Number(li.dataset.index);
    runActive();
  });
  list.addEventListener('mousemove', (e) => {
    const li = e.target.closest('li[data-index]');
    if (li && Number(li.dataset.index) !== active) setActive(Number(li.dataset.index), false);
  });
  d.addEventListener('click', (e) => {
    if (e.target === d) d.close();
  });
  document.body.appendChild(d);
  return d;
}

function move(delta, e) {
  e.preventDefault();
  if (!results.length) return;
  setActive((active + delta + results.length) % results.length, true);
}

function setActive(index, scroll) {
  active = index;
  list.querySelectorAll('li').forEach((li) => {
    const on = Number(li.dataset.index) === active;
    li.classList.toggle('is-active', on);
    li.setAttribute('aria-selected', on ? 'true' : 'false');
    if (on) {
      input.setAttribute('aria-activedescendant', li.id);
      if (scroll) li.scrollIntoView({ block: 'nearest' });
    }
  });
}

function render() {
  results = search(allCommands(), input.value);
  active = 0;
  list.replaceChildren();
  if (!results.length) {
    const empty = document.createElement('li');
    empty.className = 'palette-dialog__empty';
    empty.textContent = 'Nothing matches.';
    list.appendChild(empty);
    input.removeAttribute('aria-activedescendant');
    return;
  }
  let group = null;
  results.forEach((cmd, index) => {
    if (cmd.group !== group) {
      group = cmd.group;
      const head = document.createElement('li');
      head.className = 'palette-dialog__group';
      head.setAttribute('role', 'presentation');
      head.textContent = group;
      list.appendChild(head);
    }
    const li = document.createElement('li');
    li.id = `palette-opt-${index}`;
    li.dataset.index = String(index);
    li.setAttribute('role', 'option');
    const label = document.createElement('span');
    label.className = 'palette-dialog__label';
    label.textContent = cmd.label;
    li.appendChild(label);
    if (cmd.hint) {
      const hint = document.createElement('span');
      hint.className = 'palette-dialog__hint muted';
      hint.textContent = cmd.hint;
      li.appendChild(hint);
    }
    list.appendChild(li);
  });
  setActive(0, false);
}

function runActive() {
  const cmd = results[active];
  if (!cmd) return;
  dialog.close();
  // Let the dialog release focus first so the command can focus its own target.
  setTimeout(() => cmd.run(), 0);
}

export function openPalette() {
  if (!dialog) dialog = build();
  if (dialog.open) return;
  if (document.querySelector('dialog[open]')) return;
  input.value = '';
  render();
  dialog.showModal();
  input.focus();
}

export function bindPalette({ getCommands }) {
  provider = getCommands;
  document.addEventListener('keydown', (e) => {
    const mod = e.ctrlKey || e.metaKey;
    if (!mod || e.altKey || e.shiftKey || String(e.key).toLowerCase() !== 'k') return;
    e.preventDefault();
    if (dialog?.open) dialog.close();
    else openPalette();
  });
  document.getElementById('btn-palette')?.addEventListener('click', openPalette);
}
