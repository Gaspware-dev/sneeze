// Studio side panels: the left drawer (sections, outline, brand) and the right inspector can be
// closed so the canvas gets the width. Wide screens remember each choice; narrow screens
// (<= 1100px) start with both closed and open them over the canvas.

const KEY = 'sneeze.studio.panels';
const NARROW = '(max-width: 1100px)';
const SIDES = {
  left: { el: 'studio-drawer', btn: 'btn-panel-left', label: 'Sections panel' },
  right: { el: 'studio-inspector', btn: 'btn-panel-right', label: 'Inspector' },
};

let workspace = null;
let media = null;
const open = { left: true, right: true };
const overlay = { left: false, right: false };

function load() {
  try {
    const saved = JSON.parse(localStorage.getItem(KEY) || '{}');
    if (typeof saved.left === 'boolean') open.left = saved.left;
    if (typeof saved.right === 'boolean') open.right = saved.right;
  } catch {
    /* storage can be unavailable */
  }
}

function save() {
  try {
    localStorage.setItem(KEY, JSON.stringify(open));
  } catch {
    /* storage can be unavailable */
  }
}

function apply() {
  const narrow = media.matches;
  Object.entries(SIDES).forEach(([side, cfg]) => {
    const isOpen = narrow ? overlay[side] : open[side];
    workspace.classList.toggle(`is-${side}-closed`, !isOpen);
    const el = document.getElementById(cfg.el);
    if (el) {
      el.inert = !isOpen;
      el.setAttribute('aria-hidden', isOpen ? 'false' : 'true');
    }
    const btn = document.getElementById(cfg.btn);
    if (btn) {
      btn.setAttribute('aria-pressed', isOpen ? 'true' : 'false');
      btn.title = `${isOpen ? 'Hide' : 'Show'} ${cfg.label.toLowerCase()} (${side === 'left' ? '[' : ']'})`;
    }
  });
  workspace.classList.toggle('has-scrim', narrow && (overlay.left || overlay.right));
  // The canvas pane changed width: let the preview refit.
  window.dispatchEvent(new Event('resize'));
}

export function setPanel(side, value) {
  if (!SIDES[side] || !workspace) return;
  if (media.matches) {
    overlay[side] = value;
    if (value) overlay[side === 'left' ? 'right' : 'left'] = false;
  } else {
    open[side] = value;
    save();
  }
  apply();
}

export function togglePanel(side) {
  const isOpen = media.matches ? overlay[side] : open[side];
  setPanel(side, !isOpen);
}

/** Focus mode: hide both panels, or bring both back when both are already hidden. */
export function toggleFocus() {
  const any = media.matches ? overlay.left || overlay.right : open.left || open.right;
  setPanel('left', !any);
  setPanel('right', !any);
}

export function bindPanels() {
  workspace = document.getElementById('workspace-studio');
  if (!workspace) return;
  media = window.matchMedia(NARROW);
  load();
  Object.keys(SIDES).forEach((side) => {
    document.getElementById(SIDES[side].btn)?.addEventListener('click', () => togglePanel(side));
  });
  document.getElementById('studio-scrim')?.addEventListener('click', () => {
    overlay.left = false;
    overlay.right = false;
    apply();
  });
  workspace.addEventListener('keydown', (e) => {
    if (e.key === 'Escape' && media.matches && (overlay.left || overlay.right) && !e.defaultPrevented) {
      overlay.left = false;
      overlay.right = false;
      apply();
    }
  });
  media.addEventListener?.('change', apply);
  apply();
}
