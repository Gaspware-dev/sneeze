import { api, apiUrl, showStatus } from './api.js';

// Page schedule fields (datetime-local <-> UTC 'Y-m-d H:i:s') and Settings → Scheduled publishing.

const el = (id) => document.getElementById(id);

export function scheduleToInput(value) {
  if (!value) return '';
  const date = new Date(`${String(value).replace(' ', 'T')}Z`);
  if (Number.isNaN(date.getTime())) return '';
  const pad = (n) => String(n).padStart(2, '0');
  return `${date.getFullYear()}-${pad(date.getMonth() + 1)}-${pad(date.getDate())}T${pad(date.getHours())}:${pad(date.getMinutes())}`;
}

export function inputToSchedule(value) {
  if (!value) return null;
  const date = new Date(value);
  if (Number.isNaN(date.getTime())) return null;
  return date.toISOString().slice(0, 19).replace('T', ' ');
}

function render(schedule) {
  const dir = apiUrl('').replace(/\/+$/, '');
  const origin = window.location.origin;
  el('schedule-cli').value = `php ${schedule.cron_script}`;
  el('schedule-url').value = `${origin}${dir}/cron/run?token=${schedule.token}`;
  const last = schedule.last_cron_run
    ? `Cron last ran ${new Date(schedule.last_cron_run).toLocaleString()}.`
    : 'Cron has not run yet; scheduled pages only publish while the studio is in use.';
  el('schedule-status').textContent = `${schedule.pending} page(s) scheduled. ${last}`;
}

export async function loadSchedule() {
  if (!el('schedule-settings')) return;
  try {
    render((await api('api/schedule')).schedule);
  } catch {
    el('schedule-settings').classList.add('hidden');
  }
}

export function bindSchedule(toast) {
  el('schedule-regenerate')?.addEventListener('click', async () => {
    try {
      render((await api('api/schedule/token', { method: 'POST' })).schedule);
      showStatus(toast, 'Token regenerated; update your cron URL');
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  });
}
