import { api, showStatus } from './api.js';

const $ = (id) => document.getElementById(id);

/**
 * Profile dialog: the public side of an account (display name, bio, avatar, links) and the extra fields plugins
 * add with userField(). Opened from the "Profile" button in the header.
 *
 * @param {HTMLElement} toast
 * @param {{ pickImage: () => Promise<object | null>, onSaved?: (profile: object) => void }} options
 */
export function bindProfile(toast, { pickImage, onSaved } = {}) {
  const modal = $('modal-profile');
  const form = $('profile-form');
  const button = $('btn-profile');
  if (!modal || !form || !button) return;

  let avatarId = null;
  let fields = [];

  button.addEventListener('click', async () => {
    try {
      const data = await api('api/auth/profile');
      fields = data.fields || [];
      fill(data.profile);
      modal.showModal();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  });

  $('profile-avatar-pick').addEventListener('click', async () => {
    const item = await pickImage?.();
    if (item) setAvatar(item.id, item.thumb ? item.thumb : item.url);
  });
  $('profile-avatar-clear').addEventListener('click', () => setAvatar(null, ''));

  function setAvatar(id, url) {
    avatarId = id;
    const img = $('profile-avatar-preview');
    img.src = url || '';
    img.classList.toggle('hidden', !url);
    $('profile-avatar-clear').classList.toggle('hidden', !id);
  }

  function fill(profile) {
    $('profile-username').textContent = profile.username;
    $('profile-display-name').value = profile.has_display_name ? profile.display_name : '';
    $('profile-display-name').placeholder = profile.username;
    $('profile-email').value = profile.email || '';
    $('profile-bio').value = profile.bio || '';
    $('profile-links').value = (profile.links || []).map((l) => `${l.label} | ${l.url}`).join('\n');
    setAvatar(profile.avatar_media_id || null, '');
    if (profile.avatar_media_id) {
      api(`api/media/${profile.avatar_media_id}`).then((r) => {
        if (avatarId === profile.avatar_media_id) setAvatar(profile.avatar_media_id, r.item.thumb || r.item.url);
      }).catch(() => {});
    }
    renderPluginFields(profile.meta || {});
  }

  function renderPluginFields(meta) {
    const host = $('profile-plugin-fields');
    host.innerHTML = '';
    host.classList.toggle('hidden', fields.length === 0);
    for (const field of fields) {
      const wrap = document.createElement('div');
      wrap.className = 'contact-form__field';
      const id = `profile-field-${field.plugin_id}-${field.key}`;
      const label = document.createElement('label');
      label.htmlFor = id;
      label.textContent = field.label;
      let input;
      if (field.type === 'textarea') {
        input = document.createElement('textarea');
        input.rows = 3;
      } else if (field.type === 'select') {
        input = document.createElement('select');
        input.append(new Option('', ''));
        for (const o of field.options || []) input.append(new Option(o.label, o.value));
      } else {
        input = document.createElement('input');
        input.type = field.type === 'checkbox' ? 'checkbox' : field.type === 'number' ? 'number' : field.type === 'url' ? 'url' : 'text';
      }
      input.id = id;
      input.dataset.plugin = field.plugin_id;
      input.dataset.key = field.key;
      input.dataset.type = field.type;
      const value = meta[field.plugin_id]?.[field.key];
      if (field.type === 'checkbox') input.checked = !!value;
      else if (value !== undefined && value !== null) input.value = String(value);
      wrap.append(label, input);
      if (field.help) {
        const help = document.createElement('p');
        help.className = 'muted';
        help.textContent = field.help;
        wrap.append(help);
      }
      host.append(wrap);
    }
  }

  function parseLinks(text) {
    return text.split('\n').map((line) => line.trim()).filter(Boolean).map((line) => {
      const bar = line.indexOf('|');
      return bar === -1 ? { label: '', url: line } : { label: line.slice(0, bar).trim(), url: line.slice(bar + 1).trim() };
    });
  }

  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const meta = {};
    form.querySelectorAll('#profile-plugin-fields [data-plugin]').forEach((input) => {
      meta[input.dataset.plugin] ??= {};
      meta[input.dataset.plugin][input.dataset.key] = input.dataset.type === 'checkbox' ? input.checked : input.value;
    });
    try {
      const data = await api('api/auth/profile', {
        method: 'PUT',
        body: JSON.stringify({
          display_name: $('profile-display-name').value,
          email: $('profile-email').value,
          bio: $('profile-bio').value,
          avatar_media_id: avatarId,
          links: parseLinks($('profile-links').value),
          meta,
        }),
      });
      modal.close();
      showStatus(toast, 'Profile saved');
      onSaved?.(data.profile);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}
