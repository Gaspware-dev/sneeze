import { api, appUrl, showStatus } from './api.js';

// Settings → Updates & system: checks of this host, the web server test, and the error log.
// The setup screen reuses renderChecks() and probeDataExposed().

const el = (id) => document.getElementById(id);
const ICON = { ok: '✓', warn: '!', fail: '✕' };

/**
 * True when the studio's database can be downloaded from the web, false when it cannot, null when unsure.
 * Reads at most the first bytes of the file.
 */
export async function probeDataExposed(url = appUrl('data/sneeze.db')) {
  try {
    const res = await fetch(url, { headers: { Range: 'bytes=0-15' }, cache: 'no-store', redirect: 'manual' });
    if (!res.ok || !res.body) return false;
    const reader = res.body.getReader();
    const { value } = await reader.read();
    reader.cancel().catch(() => {});
    return new TextDecoder().decode(value || new Uint8Array()).startsWith('SQLite format 3');
  } catch {
    return null;
  }
}

/** One row per check that needs attention (all of them when onlyProblems is false). */
export function renderChecks(host, checks, { onlyProblems = false } = {}) {
  host.innerHTML = '';
  let group = '';
  checks.filter((c) => !onlyProblems || c.status !== 'ok').forEach((c) => {
    if (c.group !== group && !onlyProblems) {
      group = c.group;
      const h = document.createElement('h4');
      h.textContent = group;
      host.appendChild(h);
    }
    const row = document.createElement('div');
    row.className = `health-row health-row--${c.status}`;
    const icon = document.createElement('span');
    icon.className = 'health-row__icon';
    icon.setAttribute('aria-label', c.status === 'ok' ? 'OK' : c.status === 'warn' ? 'Warning' : 'Problem');
    icon.textContent = ICON[c.status];
    const body = document.createElement('div');
    const title = document.createElement('strong');
    title.textContent = c.label;
    const detail = document.createElement('span');
    detail.className = 'muted';
    detail.textContent = ` ${c.detail}`;
    body.append(title, detail);
    if (c.status !== 'ok' && c.fix) {
      const fix = document.createElement('div');
      fix.className = 'muted';
      fix.textContent = c.fix;
      body.appendChild(fix);
    }
    row.append(icon, body);
    host.appendChild(row);
  });
}

let bound = false;

export async function loadSystem(toast) {
  const host = el('system-checks');
  if (!host) return;
  if (!bound) {
    bound = true;
    el('system-refresh').addEventListener('click', () => loadSystem(toast).catch((e) => showStatus(toast, e.message, true)));
    el('system-clear-log').addEventListener('click', async () => {
      if (!window.confirm('Clear the error log?')) return;
      try {
        await api('api/system/log', { method: 'DELETE' });
        await loadSystem(toast);
      } catch (e) {
        showStatus(toast, e.message, true);
      }
    });
    el('system-probe').addEventListener('click', async () => {
      const out = el('system-probe-result');
      out.textContent = 'Checking…';
      try {
        const data = (await api('api/server/check', { method: 'POST' })).detection;
        const exposed = (await probeDataExposed()) ?? data.data_exposed;
        const lines = [data.detail || '', exposed === true ? 'Warning: the studio database can be downloaded from the web. Block the data/ folder (see Settings → Publishing → Server rules).' : exposed === false ? 'The data folder is not downloadable.' : 'Could not tell whether the data folder is public.'];
        out.textContent = lines.filter(Boolean).join(' ');
        out.classList.toggle('contact-form__status--error', exposed === true);
      } catch (e) {
        out.textContent = e.message;
      }
    });
  }
  const data = await api('api/system');
  const summary = { ok: 'Everything looks fine.', warn: 'Some things need a look.', fail: 'Something needs fixing before Sneeze works properly.' };
  el('system-summary').textContent = summary[data.status];
  el('system-summary').className = `health-summary health-summary--${data.status}`;
  renderChecks(host, data.checks);
  el('system-info').textContent = Object.entries(data.info).map(([k, v]) => `${k}: ${v}`).join('\n');
  el('system-log').textContent = data.log.length ? data.log.join('\n') : 'No errors logged.';
  el('system-clear-log').classList.toggle('hidden', data.log.length === 0);
}
