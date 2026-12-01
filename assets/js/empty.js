// Shared empty state: a short title, one line of help and up to two actions.
// Built with DOM calls (no innerHTML) so titles and labels are always plain text.

/**
 * @param {{ title: string, text?: string, actions?: Array<{ label: string, onClick: () => void, primary?: boolean }> }} options
 */
export function emptyState({ title, text = '', actions = [] }) {
  const root = document.createElement('div');
  root.className = 'empty-state';
  const heading = document.createElement('strong');
  heading.className = 'empty-state__title';
  heading.textContent = title;
  root.appendChild(heading);
  if (text) {
    const p = document.createElement('p');
    p.className = 'muted empty-state__text';
    p.textContent = text;
    root.appendChild(p);
  }
  if (actions.length) {
    const row = document.createElement('div');
    row.className = 'empty-state__actions';
    actions.forEach((action) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = `btn btn--sm ${action.primary ? 'btn--primary' : 'btn--ghost'}`;
      btn.textContent = action.label;
      btn.addEventListener('click', action.onClick);
      row.appendChild(btn);
    });
    root.appendChild(row);
  }
  return root;
}

/** "5 minutes ago" for a SQLite UTC timestamp ("2026-12-01 11:24:04"). */
export function timeAgo(stamp) {
  if (!stamp) return '';
  const date = new Date(`${String(stamp).replace(' ', 'T')}Z`);
  if (Number.isNaN(date.getTime())) return String(stamp);
  const seconds = Math.max(0, Math.round((Date.now() - date.getTime()) / 1000));
  if (seconds < 60) return 'just now';
  const units = [['minute', 60], ['hour', 3600], ['day', 86400], ['week', 604800]];
  let label = '';
  for (const [name, size] of units) {
    if (seconds >= size) {
      const n = Math.floor(seconds / size);
      label = `${n} ${name}${n === 1 ? '' : 's'} ago`;
    }
  }
  return seconds >= 2592000 ? date.toLocaleDateString() : label;
}
