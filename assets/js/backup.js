import { api, apiUrl, showStatus } from './api.js';
import { bindBackupSchedule, loadBackupSchedule } from './backup-schedule.js';

// Settings → Backup & restore.
// Download streams a zip of the database, studio uploads and thumbnails.
// Restore uploads such a zip; the server keeps a safety backup of the current site first.

const el = (id) => document.getElementById(id);

function formatSize(bytes) {
  if (!bytes) return '0 B';
  const units = ['B', 'KB', 'MB', 'GB'];
  let n = bytes;
  let i = 0;
  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i += 1;
  }
  return `${n.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

function setStatus(text, isError = false) {
  const status = el('backup-status');
  if (!status) return;
  status.textContent = text;
  status.classList.toggle('contact-form__status--error', isError);
  status.classList.toggle('hidden', text === '');
}

function renderSafety(items) {
  const list = el('backup-safety-list');
  if (!list) return;
  list.innerHTML = '';
  el('backup-safety')?.toggleAttribute('hidden', items.length === 0);
  items.forEach((item) => {
    const li = document.createElement('li');
    const link = document.createElement('a');
    link.href = apiUrl(`api/backup/safety/${encodeURIComponent(item.name)}`);
    link.textContent = new Date(item.created_at).toLocaleString();
    link.setAttribute('download', item.name);
    li.append(link, ` · ${formatSize(item.size)}`);
    list.appendChild(li);
  });
}

export async function loadBackups() {
  if (!el('backup-download')) return;
  try {
    const data = await api('api/backup');
    renderSafety(data.safety_backups || []);
    loadBackupSchedule();
    const limit = el('backup-upload-limit');
    if (limit) {
      limit.textContent = data.max_upload_bytes
        ? `This server accepts uploads up to ${formatSize(data.max_upload_bytes)}.`
        : '';
    }
    if (!data.zip_available) {
      setStatus('The PHP zip extension is missing, so backups are unavailable. Install php-zip.', true);
      el('backup-download').style.display = 'none';
      el('btn-backup-restore').disabled = true;
    }
  } catch (err) {
    setStatus(err.message, true);
  }
}

export function bindBackups(toast) {
  const download = el('backup-download');
  if (!download) return;
  download.href = apiUrl('api/backup/download');
  bindBackupSchedule(toast);

  el('btn-backup-restore')?.addEventListener('click', async () => {
    const file = el('backup-restore-zip')?.files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a backup zip first', true);
      return;
    }
    if (!window.confirm(
      'Replace all pages, templates, blocks, media and users with this backup?\n\n'
      + 'A safety backup of the current site is saved first. You will need to sign in again.'
    )) {
      return;
    }
    const form = new FormData();
    form.append('file', file);
    form.append('confirm', 'restore');
    const button = el('btn-backup-restore');
    button.disabled = true;
    setStatus('Restoring…');
    try {
      const data = await api('api/backup/restore', { method: 'POST', body: form });
      let text = `Restored ${data.pages} pages and ${data.media} media items. `
        + 'Publish all pages to update the live site. Signing you out…';
      if (data.missing_plugins?.length) {
        text += ` Missing plugins (install them again): ${data.missing_plugins.join(', ')}.`;
      }
      setStatus(text);
      setTimeout(() => window.location.reload(), 4000);
    } catch (err) {
      setStatus(err.message, true);
      button.disabled = false;
    }
  });
}
