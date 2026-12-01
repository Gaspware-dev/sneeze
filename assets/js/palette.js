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
