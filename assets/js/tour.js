// First-run tour: a few short steps that point at the main places in the Studio.
// Dismissing (or finishing) is remembered per user in this browser; "Take the tour" on the
// dashboard starts it again.

const STEPS = [
  { title: 'Welcome to your Studio', text: 'A quick look at where things are. It takes under a minute and you can skip it any time.' },
  { target: '[data-workspace="dashboard"]', title: 'Dashboard', text: 'Your starting point: pages you edited lately and anything waiting for review.' },
  { target: '[data-workspace="all-pages"]', title: 'Pages', text: 'Every page in one list. Search, group pages into folders, and publish or archive several at once.' },
  { target: '[data-workspace="studio"]', title: 'Studio', text: 'Where you build a page: add sections from the left, edit them on the page, tweak details on the right.' },
  { target: '[data-workspace="media"]', title: 'Media', text: 'Upload and organise images and files, then pick them from any page.' },
  { target: '#btn-publish', title: 'Publish', text: 'Save draft keeps your work private. Publish puts the page on your live site.' },
];

const keyFor = (userId) => `sneeze-tour:${userId ?? 'anon'}`;

function seen(userId) {
  try {
    return localStorage.getItem(keyFor(userId)) === 'done';
  } catch {
    return true; // without storage we could not remember a dismissal, so never nag
  }
}

function remember(userId) {
  try {
    localStorage.setItem(keyFor(userId), 'done');
  } catch {
    /* storage can be unavailable */
  }
}

export function createTour({ getUserId }) {
  let panel = null;
  let lit = null;
  let index = 0;
  let steps = [];

  function visible(target) {
    const node = document.querySelector(target);
    if (!node || node.closest('.hidden')) return null;
    const box = node.getBoundingClientRect();
    return box.width > 0 && box.height > 0 ? node : null;
  }

  function clearLight() {
    lit?.classList.remove('tour-target');
    lit = null;
  }

  function close() {
    clearLight();
    panel?.remove();
    panel = null;
    document.removeEventListener('keydown', onKey);
    remember(getUserId());
  }

  function onKey(e) {
    if (e.key === 'Escape') close();
  }

  function show() {
    const step = steps[index];
    clearLight();
    panel.innerHTML = '';
    const h = document.createElement('strong');
    h.textContent = step.title;
    const p = document.createElement('p');
    p.textContent = step.text;
    const foot = document.createElement('div');
    foot.className = 'tour__foot';
    const count = document.createElement('span');
    count.className = 'muted';
    count.textContent = `${index + 1} / ${steps.length}`;
    const skip = document.createElement('button');
    skip.type = 'button';
    skip.className = 'btn btn--ghost btn--sm';
    skip.textContent = index === steps.length - 1 ? 'Close' : 'Skip tour';
    skip.addEventListener('click', close);
    foot.append(count, skip);
    if (index > 0) {
      const back = document.createElement('button');
      back.type = 'button';
      back.className = 'btn btn--ghost btn--sm';
      back.textContent = 'Back';
      back.addEventListener('click', () => go(-1));
      foot.appendChild(back);
    }
    if (index < steps.length - 1) {
      const next = document.createElement('button');
      next.type = 'button';
      next.className = 'btn btn--primary btn--sm';
      next.textContent = 'Next';
      next.addEventListener('click', () => go(1));
      foot.appendChild(next);
    }
    panel.append(h, p, foot);
    if (step.target) {
      lit = visible(step.target);
      lit?.classList.add('tour-target');
    }
    panel.querySelector('.btn--primary, .btn')?.focus();
  }

  function go(delta) {
    index = Math.min(steps.length - 1, Math.max(0, index + delta));
    show();
  }

  function start() {
    if (panel) return;
    // Steps that point at something this person cannot see (admin-only, collapsed menu) are dropped.
    steps = STEPS.filter((s) => !s.target || visible(s.target));
    index = 0;
    panel = document.createElement('div');
    panel.className = 'tour';
    panel.setAttribute('role', 'dialog');
    panel.setAttribute('aria-label', 'Studio tour');
    document.body.appendChild(panel);
    document.addEventListener('keydown', onKey);
    show();
  }

  function maybeStart() {
    if (!seen(getUserId())) start();
  }

  return { start, maybeStart };
}
