// Studio toasts: stacked, self-dismissing, with an optional Undo button.
//
//   toast('Page archived', { undo: () => restore(), timeout: 10000 });
//   toast('Could not save', { error: true });
//   undoable({ message: 'Page deleted', commit: () => api(...), onUndo: () => ... });
//
// The stack lives in #global-status, so older code that calls showStatus(el, ...) with that
// element ends up here too (see api.js).

const DEFAULT_MS = 5000;
const ERROR_MS = 9000;
const UNDO_MS = 10000;
const MAX_VISIBLE = 4;

function host() {
  let el = document.getElementById('global-status');
  if (!el) {
    el = document.createElement('div');
    el.id = 'global-status';
    document.body.appendChild(el);
  }
  if (!el.classList.contains('toast-stack')) {
    el.className = 'toast-stack';
    el.setAttribute('role', 'region');
    el.setAttribute('aria-label', 'Notifications');
    el.setAttribute('aria-live', 'polite');
  }
  return el;
}

/**
 * Show a toast. Returns {close()}. opts: error, timeout (ms, 0 keeps it until closed),
 * undo (function; adds an Undo button), actionLabel (default "Undo"), onClose(reason) where
 * reason is "timeout", "closed", "undo" or "replaced".
 */
export function toast(message, opts = {}) {
  const stack = host();
  const item = document.createElement('div');
  item.className = 'toast' + (opts.error ? ' toast--error' : '');
  item.setAttribute('role', opts.error ? 'alert' : 'status');
  const text = document.createElement('span');
  text.className = 'toast__text';
  text.textContent = String(message ?? '');
  item.appendChild(text);

  let timer = null;
  let done = false;
  let remaining = opts.timeout ?? (opts.undo ? UNDO_MS : opts.error ? ERROR_MS : DEFAULT_MS);

  const close = (reason = 'closed') => {
    if (done) return;
    done = true;
    clearTimeout(timer);
    item.remove();
    opts.onClose?.(reason);
  };
  let startedAt = 0;
  const start = () => {
    if (!remaining) return;
    startedAt = Date.now();
    timer = setTimeout(() => close('timeout'), remaining);
  };
  const pause = () => {
    if (!timer) return;
    clearTimeout(timer);
    timer = null;
    remaining = Math.max(1000, remaining - (Date.now() - startedAt));
  };
  item.addEventListener('mouseenter', pause);
  item.addEventListener('focusin', pause);
  item.addEventListener('mouseleave', start);
  item.addEventListener('focusout', start);

  if (typeof opts.undo === 'function') {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'toast__action';
    btn.textContent = opts.actionLabel || 'Undo';
    btn.addEventListener('click', () => {
      btn.disabled = true;
      close('undo');
      opts.undo();
    });
    item.appendChild(btn);
  }
  const x = document.createElement('button');
  x.type = 'button';
  x.className = 'toast__close';
  x.setAttribute('aria-label', 'Dismiss');
  x.textContent = '×';
  x.addEventListener('click', () => close('closed'));
  item.appendChild(x);

  stack.appendChild(item);
  while (stack.children.length > MAX_VISIBLE) {
    stack.firstElementChild.remove();
  }
  start();
  return { close };
}

const pending = new Set();

/**
 * An action that can be taken back before it happens. The caller hides the thing straight
 * away, this shows "message" with Undo, and commit() runs when the toast times out, is
 * dismissed, another undoable starts, or the tab is closed. Undo cancels commit and calls
 * onUndo(). Returns a promise for the outcome: "committed" or "undone".
 */
export function undoable({ message, commit, onUndo, onError, timeout = UNDO_MS }) {
  return new Promise((resolve) => {
    let settled = false;
    const run = {
      flush() {
        if (settled) return Promise.resolve();
        settled = true;
        pending.delete(run);
        handle.close('flush');
        return Promise.resolve(commit()).then(() => resolve('committed'), (error) => {
          onError?.(error);
          resolve('failed');
        });
      },
    };
    // One at a time: starting a new one makes the earlier one final.
    [...pending].forEach((other) => other.flush());
    pending.add(run);
    const handle = toast(message, {
      timeout,
      undo: () => {
        if (settled) return;
        settled = true;
        pending.delete(run);
        Promise.resolve(onUndo?.()).finally(() => resolve('undone'));
      },
      onClose: (reason) => {
        if (reason === 'timeout' || reason === 'closed') run.flush();
      },
    });
  });
}

/** Commit every pending undoable now, for example before the page unloads. */
export function flushUndoables() {
  return Promise.all([...pending].map((run) => run.flush()));
}

window.addEventListener('pagehide', () => { flushUndoables(); });
