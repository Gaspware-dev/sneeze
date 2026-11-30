import { api, showStatus } from './api.js';

// Version history helpers: diff rendering, and Settings → Site rollback.

const el = (id) => document.getElementById(id);

export function escapeText(value) {
  return String(value ?? '').replace(/[&<>"]/g, (c) => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;' }[c]));
}

// SQLite datetime('now') is UTC without a zone marker.
export function formatUtc(createdAt) {
  const date = new Date(`${String(createdAt).replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? String(createdAt) : date.toLocaleString();
}

function renderHunks(diff, emptyText) {
  if (!diff || !diff.hunks.length) return `<p class="muted">${escapeText(emptyText)}</p>`;
  const marks = { '+': '+', '-': '−', '=': ' ' };
  const classes = { '+': 'history-diff__line--add', '-': 'history-diff__line--del', '=': '' };
  const body = diff.hunks.map((hunk) => hunk
    .map((line) => `<div class="history-diff__line ${classes[line.t]}"><span aria-hidden="true">${marks[line.t]}</span><code>${escapeText(line.s)}</code></div>`)
    .join('')).join('<div class="history-diff__gap" aria-hidden="true">…</div>');
  return `<div class="history-diff__hunks">${body}</div>`;
}

function shortValue(value) {
  const text = typeof value === 'string' ? value : JSON.stringify(value);
  if (text === undefined || text === null || text === '') return '(empty)';
  return text.length > 80 ? `${text.slice(0, 80)}…` : text;
}

export function renderSettingChanges(settings) {
  if (!settings.length) return '<p class="muted">Page settings are the same.</p>';
  const rows = settings.map((s) => `<li><strong>${escapeText(s.field)}</strong>: ${escapeText(shortValue(s.from))} → ${escapeText(shortValue(s.to))}</li>`);
  return `<ul class="history-diff__settings">${rows.join('')}</ul>`;
}

/** Diff panel for two published versions (api/pages/:id/revisions/:a/compare/:b). */
export function renderCompare(compare) {
  if (compare.identical) return '<p class="muted">These two versions are identical.</p>';
  const parts = [];
  if (compare.draft) {
    parts.push('<h4>Page settings</h4>', renderSettingChanges(compare.draft.settings));
    parts.push('<h4>Blocks</h4>', renderHunks(compare.draft.blocks, 'Blocks are the same.'));
  }
  const html = compare.html;
  parts.push(`<h4>Published HTML <span class="muted">(+${html.added} −${html.removed})</span></h4>`, renderHunks(html, 'The HTML is the same.'));
  return parts.join('');
}

/** Diff panel for a draft checkpoint against the draft as it is now. */
export function renderCheckpointChanges(changes) {
  const same = !changes.settings.length && !changes.blocks.hunks.length;
  if (same) return '<p class="muted">This checkpoint is the same as the current draft.</p>';
  return `<h4>Changes since this checkpoint</h4>${renderSettingChanges(changes.settings)}<h4>Blocks</h4>${renderHunks(changes.blocks, 'Blocks are the same.')}`;
}

// ---- Settings → Site rollback ---------------------------------------------------------

function pad(n) {
  return String(n).padStart(2, '0');
}

function toUtcParam(localValue) {
  const date = new Date(localValue);
  if (Number.isNaN(date.getTime())) return null;
  return `${date.getUTCFullYear()}-${pad(date.getUTCMonth() + 1)}-${pad(date.getUTCDate())} ${pad(date.getUTCHours())}:${pad(date.getUTCMinutes())}:${pad(date.getUTCSeconds())}`;
}

function toLocalInput(utcText) {
  const date = new Date(`${String(utcText).replace(' ', 'T')}Z`);
  if (Number.isNaN(date.getTime())) return '';
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

function setStatus(text, isError = false) {
  const status = el('site-rollback-status');
  if (!status) return;
  status.textContent = text;
  status.classList.toggle('contact-form__status--error', isError);
  status.classList.toggle('hidden', text === '');
}

function renderPlan(plan) {
  const list = el('site-rollback-plan');
  const rows = plan.restore.map((p) => `<li>Roll back <strong>${escapeText(p.title)}</strong> (/${escapeText(p.slug)}) to the version from ${escapeText(formatUtc(p.version_time))}${p.label ? ` “${escapeText(p.label)}”` : ''}</li>`);
  plan.skipped.forEach((p) => rows.push(`<li class="muted">${escapeText(p.title)}: ${escapeText(p.reason)}, left as it is</li>`));
  list.innerHTML = rows.join('');
  const text = plan.restore.length
    ? `${plan.restore.length} page${plan.restore.length === 1 ? '' : 's'} would change, ${plan.unchanged} already match.`
    : `Nothing to roll back: ${plan.unchanged} page${plan.unchanged === 1 ? '' : 's'} already match.`;
  setStatus(text);
  el('btn-site-rollback-run').disabled = plan.restore.length === 0;
}

async function previewPlan() {
  const at = toUtcParam(el('site-rollback-at').value);
  if (!at) {
    setStatus('Choose a date and time first', true);
    return null;
  }
  try {
    const data = await api(`api/site/rollback?at=${encodeURIComponent(at)}`);
    renderPlan(data.plan);
    return at;
  } catch (err) {
    setStatus(err.message, true);
    return null;
  }
}

export async function loadSiteRollback() {
  const select = el('site-rollback-points');
  if (!select) return;
  try {
    const data = await api('api/site/restore-points');
    const points = data.restore_points || [];
    el('site-rollback-points-field').hidden = points.length === 0;
    select.innerHTML = '<option value="">Choose…</option>' + points.map((p) => (
      `<option value="${escapeText(p.created_at)}">${escapeText(p.label || 'Pinned version')} · ${escapeText(p.page_title)} · ${escapeText(formatUtc(p.created_at))}</option>`
    )).join('');
  } catch {
    el('site-rollback-points-field').hidden = true;
  }
}

export function bindSiteRollback(toast, onDone) {
  if (!el('btn-site-rollback-run')) return;
  const invalidate = () => {
    el('btn-site-rollback-run').disabled = true;
    el('site-rollback-plan').innerHTML = '';
  };
  el('site-rollback-at').addEventListener('input', invalidate);
  el('site-rollback-points').addEventListener('change', (e) => {
    if (e.target.value) {
      el('site-rollback-at').value = toLocalInput(e.target.value);
      invalidate();
    }
  });
  el('btn-site-rollback-preview').addEventListener('click', previewPlan);
  el('btn-site-rollback-run').addEventListener('click', async () => {
    const at = await previewPlan();
    if (!at || el('btn-site-rollback-run').disabled) return;
    const when = new Date(el('site-rollback-at').value).toLocaleString();
    if (!window.confirm(`Roll the whole site back to how it was on ${when}? Live pages and their drafts are replaced. You can undo each page from its History.`)) return;
    const button = el('btn-site-rollback-run');
    button.disabled = true;
    setStatus('Rolling back…');
    try {
      const data = await api('api/site/rollback', {
        method: 'POST',
        body: JSON.stringify({ at, confirm: 'rollback', old_slug_action: 'redirect' }),
      });
      el('site-rollback-plan').innerHTML = '';
      const failed = data.failed.length ? ` ${data.failed.length} failed: ${data.failed.map((f) => f.title).join(', ')}.` : '';
      setStatus(`Rolled back ${data.restored.length} page${data.restored.length === 1 ? '' : 's'}.${failed}`, data.failed.length > 0);
      showStatus(toast, `Site rolled back (${data.restored.length} pages)`);
      if (onDone) await onDone();
    } catch (err) {
      setStatus(err.message, true);
      button.disabled = false;
    }
  });
}
