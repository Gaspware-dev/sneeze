import { api, showStatus } from './api.js';

// Settings → Update Sneeze → From GitHub.
// Check shows what the chosen channel would install; Install applies it.

const el = (id) => document.getElementById(id);

function choice() {
  const channel = el('settings-update-channel')?.value || 'stable';
  const tag = channel === 'tag' ? (el('settings-update-tag')?.value || '').trim() : '';
  return { channel, tag };
}

function syncTagField() {
  const field = el('settings-update-tag-field');
  if (field) field.hidden = el('settings-update-channel')?.value !== 'tag';
}

function setStatus(text) {
  const status = el('settings-update-status');
  if (status) status.textContent = text;
}

function resetInstall() {
  const install = el('btn-update-github');
  if (install) {
    install.disabled = true;
    install.textContent = 'Install from GitHub';
  }
}

export async function loadGitHubUpdates() {
  if (!el('settings-update-channel')) return;
  try {
    const data = await api('api/settings/update/github');
    el('settings-update-channel').value = data.settings.channel;
    el('settings-update-tag').value = data.settings.tag || '';
    syncTagField();
    resetInstall();
    setStatus(`Installed: v${data.current}. Source: github.com/${data.settings.repo}`);
  } catch (err) {
    setStatus(err.message);
  }
}

export function bindGitHubUpdates(toast) {
  const channel = el('settings-update-channel');
  if (!channel) return;
  let checked = null;

  channel.addEventListener('change', () => {
    syncTagField();
    resetInstall();
    checked = null;
  });
  el('settings-update-tag').addEventListener('input', () => {
    resetInstall();
    checked = null;
  });

  el('btn-update-check').addEventListener('click', async () => {
    const pick = choice();
    if (pick.channel === 'tag' && !pick.tag) {
      showStatus(toast, 'Enter a tag first', true);
      return;
    }
    const button = el('btn-update-check');
    button.disabled = true;
    setStatus('Checking GitHub…');
    resetInstall();
    checked = null;
    try {
      const data = await api('api/settings/update/github/check', {
        method: 'POST',
        body: JSON.stringify(pick),
      });
      const list = el('settings-update-tags');
      if (list) {
        list.innerHTML = '';
        (data.tags || []).forEach((tag) => {
          const option = document.createElement('option');
          option.value = tag;
          list.appendChild(option);
        });
      }
      const target = data.target;
      let text = `Installed: v${data.current}. ${data.message}`;
      if (target?.published_at) {
        text += ` Published ${target.published_at.slice(0, 10)}.`;
      }
      setStatus(text);
      if (data.update_available && target) {
        checked = pick;
        const install = el('btn-update-github');
        install.disabled = false;
        install.textContent = `Install ${target.tag}`;
      }
    } catch (err) {
      setStatus(err.message);
    } finally {
      button.disabled = false;
    }
  });

  el('btn-update-github').addEventListener('click', async () => {
    if (!checked) return;
    const install = el('btn-update-github');
    if (!window.confirm(`${install.textContent} from GitHub? Your data folder will be preserved.`)) {
      return;
    }
    install.disabled = true;
    setStatus('Downloading and installing…');
    try {
      const data = await api('api/settings/update/github/install', {
        method: 'POST',
        body: JSON.stringify(checked),
      });
      showStatus(toast, `Updated to v${data.version} (${data.files_updated} files). Reloading…`);
      setTimeout(() => window.location.reload(), 900);
    } catch (err) {
      setStatus(err.message);
      showStatus(toast, err.message, true);
      install.disabled = false;
    }
  });
}
