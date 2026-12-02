// Studio appearance: follow the system by default, or force light or dark.
// The early inline script in views/admin.php applies the saved choice before first paint;
// this module keeps it in sync and owns the toggle.

const KEY = 'sneeze.studio.appearance';
const CHOICES = ['system', 'light', 'dark'];
const LABELS = { system: 'Auto', light: 'Light', dark: 'Dark' };
const ICONS = { system: '\u{1F313}', light: '\u2600\uFE0F', dark: '\u{1F319}' };
const media = window.matchMedia ? window.matchMedia('(prefers-color-scheme: dark)') : null;

export function getChoice() {
  try {
    const v = localStorage.getItem(KEY);
    return CHOICES.includes(v) ? v : 'system';
  } catch {
    return 'system';
  }
}

export function effectiveTheme(choice = getChoice()) {
  if (choice === 'system') return media?.matches ? 'dark' : 'light';
  return choice;
}

function apply(choice) {
  const root = document.documentElement;
  root.dataset.theme = effectiveTheme(choice);
  root.dataset.themeChoice = choice;
  root.style.colorScheme = root.dataset.theme;
  const btn = document.getElementById('btn-appearance');
  if (btn) {
    btn.textContent = ICONS[choice];
    btn.setAttribute('aria-label', `Studio theme: ${LABELS[choice]}. Click to change.`);
    btn.title = `Studio theme: ${LABELS[choice]}. Click to change.`;
  }
  window.dispatchEvent(new CustomEvent('sneeze:theme', { detail: { choice, theme: root.dataset.theme } }));
}

export function setChoice(choice) {
  const next = CHOICES.includes(choice) ? choice : 'system';
  try {
    if (next === 'system') localStorage.removeItem(KEY);
    else localStorage.setItem(KEY, next);
  } catch {
    // Storage can be blocked; the choice then lasts until reload.
  }
  apply(next);
}

/** Cycle auto → light → dark. */
export function cycleChoice() {
  setChoice(CHOICES[(CHOICES.indexOf(getChoice()) + 1) % CHOICES.length]);
}

export function bindAppearance() {
  apply(getChoice());
  media?.addEventListener?.('change', () => {
    if (getChoice() === 'system') apply('system');
  });
  document.getElementById('btn-appearance')?.addEventListener('click', cycleChoice);
}
