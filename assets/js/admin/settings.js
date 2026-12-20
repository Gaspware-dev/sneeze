import { api, apiUrl, showStatus } from '../api.js';
import { bindActivity } from '../activity.js';
import { bindBackups } from '../backup.js';
import { bindFindReplace, bindTrash } from '../trash.js';
import { bindGitHubUpdates } from '../updates.js';
import { bindPasswordForms } from './history-library.js';
import { bindProfile } from '../profile.js';
import { bindSchedule } from '../schedule.js';
import { bindSecurity } from '../security.js';
import { bindSiteRollback } from '../history.js';
import { bindTheme, loadStarters } from '../theme.js';
import { collab, media, openResetPassword, state, toast } from '../admin.js';
import { confirmPreflight, publishAllWithProgress } from './publishing.js';
import { escapeHtml, remountVisualEditors, richEditorChoiceVisible } from './helpers.js';
import { isAdmin, pluginHost } from './shell.js';
import { loadPages, loadTemplates, loadTypes } from './studio.js';
import { mountPlugins } from '../plugins.js';
import { setRichEditor, setVisualEditors } from '../editors.js';

export function bindUsers() {
  bindPasswordForms();
  bindSecurity(toast);
  bindProfile(toast, {
    pickImage: () => media.pick({ type: 'image' }),
    onSaved: (profile) => {
      if (state.user) {
        state.user.display_name = profile.display_name;
      }
      const label = document.getElementById('user-label');
      if (label) label.textContent = profile.display_name;
    },
  });
  document.getElementById('add-user-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      await api('api/users', {
        method: 'POST',
        body: JSON.stringify({
          username: document.getElementById('new-username').value,
          password: document.getElementById('new-password').value,
          role: document.getElementById('new-role').value,
          email: document.getElementById('new-email').value,
        }),
      });
      e.target.reset();
      await loadUsers();
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

export async function loadForms() {
  const filter = document.getElementById('forms-filter');
  const wanted = filter.value;
  const data = await api(`api/forms/submissions${wanted ? `?form=${encodeURIComponent(wanted)}` : ''}`);
  if (!wanted) {
    filter.innerHTML = '<option value="">All forms</option>';
    (data.forms || []).forEach((f) => {
      const opt = document.createElement('option');
      opt.value = f.form_id;
      opt.textContent = `${f.form_id} (${f.n})`;
      filter.appendChild(opt);
    });
  }
  document.getElementById('forms-export').href = apiUrl(`api/forms/export${wanted ? `?form=${encodeURIComponent(wanted)}` : ''}`);
  const list = document.getElementById('forms-list');
  list.innerHTML = '';
  document.getElementById('forms-empty').classList.toggle('hidden', data.submissions.length > 0);
  // With nothing to filter or export, show only the empty message.
  document.getElementById('forms-filter').closest('.contact-form__field').classList.toggle('hidden', data.submissions.length === 0 && !wanted);
  document.getElementById('forms-export').closest('.contact-form__actions').classList.toggle('hidden', data.submissions.length === 0);
  data.submissions.forEach((sub) => {
    const card = document.createElement('details');
    card.className = 'site-files__preview';
    const rows = Object.entries(sub.data).map(([k, v]) => `<tr><th>${escapeHtml(k)}</th><td>${escapeHtml(v).replace(/\n/g, '<br>')}</td></tr>`).join('');
    const first = Object.values(sub.data)[0] || '';
    const mail = { sent: ' · email sent', failed: ' · email failed' }[sub.email_status] || '';
    card.innerHTML = `<summary>${sub.read ? '' : '● '}${escapeHtml(sub.created_at)} · ${escapeHtml(sub.form_id)} · ${escapeHtml(String(first).slice(0, 60))}${mail}</summary><table class="users-table"><tbody>${rows}</tbody></table>${sub.page_url ? `<p class="muted">From ${escapeHtml(sub.page_url)}</p>` : ''}`;
    card.addEventListener('toggle', () => {
      if (card.open && !sub.read) {
        sub.read = true;
        api(`api/forms/submissions/${sub.id}`, { method: 'POST' }).catch(() => {});
      }
    });
    const del = document.createElement('button');
    del.type = 'button';
    del.className = 'btn btn--ghost btn--sm';
    del.textContent = 'Delete';
    del.addEventListener('click', async () => {
      await api(`api/forms/submissions/${sub.id}`, { method: 'DELETE' });
      await loadForms();
    });
    card.appendChild(del);
    list.appendChild(card);
  });
  if (isAdmin()) {
    const { settings } = await api('api/forms/settings');
    document.getElementById('forms-notify').value = settings.notify_email;
    document.getElementById('forms-min-seconds').value = settings.min_seconds;
    document.getElementById('forms-honeypot').checked = settings.honeypot;
    document.getElementById('forms-rate-limit').checked = settings.rate_limit;
    document.getElementById('forms-captcha').value = settings.captcha_provider;
    document.getElementById('forms-captcha-secret').placeholder = settings.captcha_configured ? 'Saved. Leave empty to keep it' : '';
  }
}

export async function saveFormsSettings(e) {
  e.preventDefault();
  const status = document.getElementById('forms-settings-status');
  try {
    await api('api/forms/settings', {
      method: 'POST',
      body: JSON.stringify({
        notify_email: document.getElementById('forms-notify').value,
        min_seconds: Number(document.getElementById('forms-min-seconds').value || 0),
        honeypot: document.getElementById('forms-honeypot').checked,
        rate_limit: document.getElementById('forms-rate-limit').checked,
        captcha_provider: document.getElementById('forms-captcha').value,
        captcha_secret: document.getElementById('forms-captcha-secret').value,
      }),
    });
    document.getElementById('forms-captcha-secret').value = '';
    showStatus(status, 'Saved.');
  } catch (err) {
    showStatus(status, err.message, true);
  }
}

export async function loadUsers() {
  const data = await api('api/users');
  const tbody = document.getElementById('users-tbody');
  tbody.innerHTML = '';
  data.users.forEach((u) => {
    const tr = document.createElement('tr');
    tr.innerHTML = `<td>${escapeHtml(u.username)}</td><td>${escapeHtml(u.role)}${u.two_factor ? ' · 2FA' : ''}${u.role === 'editor' && !u.can_publish ? ' · cannot publish' : ''}</td><td>${escapeHtml(u.email || '')}</td><td>${escapeHtml(u.created_at)}</td><td></td>`;
    if (u.id !== state.user.id) {
      const reset = document.createElement('button');
      reset.type = 'button';
      reset.className = 'btn btn--ghost btn--sm';
      reset.textContent = 'Reset password';
      reset.addEventListener('click', () => openResetPassword(u));
      tr.lastChild.appendChild(reset);
      const link = document.createElement('button');
      link.type = 'button';
      link.className = 'btn btn--ghost btn--sm';
      link.textContent = 'Reset link';
      link.title = 'Make a one-hour link this person can use to choose a new password';
      link.addEventListener('click', async () => {
        try {
          const made = await api(`api/users/${u.id}/reset-link`, { method: 'POST' });
          window.prompt(`Give this link to ${u.username}. It works once, for one hour:`, made.url);
        } catch (err) {
          showStatus(toast, err.message, true);
        }
      });
      tr.lastChild.appendChild(link);
      if (u.role === 'editor') {
        const perm = document.createElement('button');
        perm.type = 'button';
        perm.className = 'btn btn--ghost btn--sm';
        perm.textContent = u.can_publish ? 'Remove publish' : 'Allow publish';
        perm.title = 'Editors without this can save drafts and request review, but an admin or publisher publishes';
        perm.addEventListener('click', async () => {
          try {
            await api(`api/users/${u.id}/permissions`, { method: 'PUT', body: JSON.stringify({ permission: 'core.publish', allowed: !u.can_publish }) });
            await loadUsers();
          } catch (err) {
            showStatus(toast, err.message, true);
          }
        });
        tr.lastChild.appendChild(perm);
      }
      if (u.two_factor) {
        const off = document.createElement('button');
        off.type = 'button';
        off.className = 'btn btn--ghost btn--sm';
        off.textContent = 'Reset 2FA';
        off.addEventListener('click', async () => {
          if (!window.confirm(`Turn off two-factor login for ${u.username}? They can sign in with a password alone until they set it up again.`)) return;
          try {
            await api(`api/users/${u.id}/2fa/reset`, { method: 'POST' });
            showStatus(toast, `Two-factor login reset for ${u.username}`);
            await loadUsers();
          } catch (err) {
            showStatus(toast, err.message, true);
          }
        });
        tr.lastChild.appendChild(off);
      }
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--ghost btn--sm';
      btn.textContent = 'Delete';
      btn.addEventListener('click', async () => {
        await api(`api/users/${u.id}`, { method: 'DELETE' });
        await loadUsers();
      });
      tr.lastChild.appendChild(btn);
      // Row actions fold into one menu so the table stays calm.
      const cell = tr.lastChild;
      const menu = document.createElement('details');
      menu.className = 'row-menu';
      const summary = document.createElement('summary');
      summary.textContent = 'Actions';
      const panel = document.createElement('div');
      panel.className = 'row-menu__panel';
      panel.append(...cell.children);
      menu.append(summary, panel);
      cell.appendChild(menu);
    }
    tbody.appendChild(tr);
  });
}

export function openImportSiteModal() {
  const input = document.getElementById('import-site-file');
  if (input) input.value = '';
  const out = document.getElementById('import-site-result');
  if (out) out.hidden = true;
  document.getElementById('modal-import-site').showModal();
}

export function bindImportSite() {
  document.getElementById('btn-import-site-run')?.addEventListener('click', async () => {
    const file = document.getElementById('import-site-file').files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a file to import', true);
      return;
    }
    const body = new FormData();
    body.append('file', file);
    body.append('type', document.getElementById('import-site-type').value);
    body.append('copy_assets', document.getElementById('import-site-assets').checked ? '1' : '0');
    if (state.templates[0]?.id) body.append('template_id', String(state.templates[0].id));
    try {
      const data = await api('api/import/site', { method: 'POST', body });
      await Promise.all([loadTypes(), loadTemplates(), loadPages()]);
      const c = data.counts;
      const parts = [`${c.pages} pages`];
      if (c.posts_handed_off) parts.push(`${c.posts_handed_off} posts sent to your blog plugin`);
      if (c.posts_as_pages) parts.push(`${c.posts_as_pages} posts as pages`);
      if (c.media) parts.push(`${c.media} media files`);
      let text = `Imported ${parts.join(', ')}.`;
      if (c.skipped) text += ` Skipped ${c.skipped}.`;
      if (data.warnings?.length) text += ` ${data.warnings.join(' ')}`;
      const out = document.getElementById('import-site-result');
      out.textContent = text;
      out.hidden = false;
      showStatus(toast, 'Import finished');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

export function bindPlugins() {
  document.getElementById('btn-marketplace-browse')?.addEventListener('click', loadMarketplace);
  document.getElementById('btn-install-plugin')?.addEventListener('click', async () => {
    const input = document.getElementById('plugin-zip');
    const file = input?.files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a plugin zip first', true);
      return;
    }
    const form = new FormData();
    form.append('file', file);
    try {
      await api('api/plugins/upload', { method: 'POST', body: form });
      if (input) input.value = '';
      showStatus(toast, 'Plugin installed. Enable it to load it.');
      await loadPlugins();
    } catch (error) {
      showStatus(toast, error.message, true);
    }
  });
}

let marketplaceFilter = { q: '', tag: '' };

function pluginAction(plugin) {
  const button = document.createElement('button');
  button.type = 'button';
  button.className = 'btn btn--primary btn--sm';
  if (plugin.incompatible) {
    button.textContent = 'Incompatible';
    button.disabled = true;
    button.title = plugin.incompatible;
  } else if (plugin.bundled) {
    button.textContent = 'Bundled';
    button.disabled = true;
  } else if (plugin.update_available) {
    button.textContent = `Update to v${plugin.latest_version}`;
  } else if (plugin.installed) {
    button.textContent = 'Up to date';
    button.disabled = true;
  } else if (!plugin.latest_version) {
    button.textContent = 'No release';
    button.disabled = true;
  } else {
    button.textContent = 'Install';
  }
  button.addEventListener('click', async () => {
    button.disabled = true;
    try {
      await api('api/plugins/marketplace/install', { method: 'POST', body: JSON.stringify({ id: plugin.id }) });
      showStatus(toast, plugin.installed ? `${plugin.name} updated` : `${plugin.name} installed. Enable it to load it.`);
      await loadPlugins();
      await mountPlugins(pluginHost());
      await loadMarketplace();
    } catch (error) {
      button.disabled = false;
      showStatus(toast, error.message, true);
    }
  });
  return button;
}

function badge(text, cls = '') {
  const span = document.createElement('span');
  span.className = `badge ${cls}`.trim();
  span.textContent = text;
  return span;
}

function marketplaceCard(plugin) {
  const card = document.createElement('article');
  card.className = 'card card--flat';
  const head = document.createElement('div');
  head.className = 'plugin-card__head';
  if (plugin.logo_url) {
    const logo = document.createElement('img');
    logo.src = plugin.logo_url;
    logo.alt = '';
    logo.width = 40;
    logo.height = 40;
    logo.className = 'plugin-card__logo';
    head.appendChild(logo);
  }
  const title = document.createElement('div');
  const name = document.createElement('strong');
  name.textContent = plugin.name;
  title.appendChild(name);
  if (plugin.featured) title.append(' ', badge('Featured'));
  if (plugin.verified) title.append(' ', badge('Verified'));
  const meta = document.createElement('span');
  meta.className = 'muted';
  const bits = [];
  if (plugin.author) bits.push(`by ${plugin.author}`);
  if (plugin.license) bits.push(plugin.license);
  if (plugin.repo) bits.push(plugin.repo);
  if (plugin.installed) bits.push(`installed v${plugin.installed_version || '0'}`);
  if (plugin.latest_version) bits.push(`latest v${plugin.latest_version}`);
  meta.textContent = ` ${bits.join(' · ')}`;
  title.appendChild(meta);
  const desc = document.createElement('p');
  desc.className = 'muted';
  desc.textContent = plugin.error || plugin.description || '';
  title.appendChild(desc);
  if (plugin.incompatible) {
    const warn = document.createElement('p');
    warn.className = 'plugin-card__error';
    warn.textContent = plugin.incompatible;
    title.appendChild(warn);
  }
  if (plugin.installed_yanked) {
    const warn = document.createElement('p');
    warn.className = 'plugin-card__error';
    warn.textContent = `The installed version (v${plugin.installed_version}) was withdrawn by the marketplace as unsafe. ${plugin.update_available ? 'Update it now' : 'Remove it from Plugins'}.`;
    title.appendChild(warn);
  }
  if (plugin.tags?.length) {
    const tags = document.createElement('p');
    plugin.tags.forEach((tag) => tags.append(badge(tag), ' '));
    title.appendChild(tags);
  }
  if (plugin.homepage) {
    const link = document.createElement('a');
    link.href = plugin.homepage;
    link.textContent = 'Homepage';
    link.target = '_blank';
    link.rel = 'noopener noreferrer';
    title.appendChild(link);
  }
  if (plugin.screenshot_urls?.length || plugin.release_notes) {
    const more = document.createElement('details');
    const sum = document.createElement('summary');
    sum.textContent = 'Details';
    more.appendChild(sum);
    if (plugin.screenshot_urls?.length) {
      const row = document.createElement('div');
      row.className = 'plugin-card__shots';
      plugin.screenshot_urls.forEach((url) => {
        const img = document.createElement('img');
        img.src = url;
        img.alt = `${plugin.name} screenshot`;
        img.loading = 'lazy';
        row.appendChild(img);
      });
      more.appendChild(row);
    }
    if (plugin.release_notes) {
      const notes = document.createElement('pre');
      notes.className = 'muted plugin-card__notes';
      notes.textContent = plugin.release_notes;
      more.appendChild(notes);
    }
    title.appendChild(more);
  }
  head.appendChild(title);
  head.appendChild(pluginAction(plugin));
  card.appendChild(head);
  return card;
}

export async function loadMarketplace() {
  const list = document.getElementById('marketplace-list');
  if (!list) return;
  list.innerHTML = '<p class="muted">Loading…</p>';
  let data;
  try {
    data = await api('api/plugins/marketplace');
  } catch (error) {
    list.innerHTML = '';
    showStatus(toast, error.message, true);
    return;
  }
  const source = document.getElementById('marketplace-source');
  if (source) source.dataset.repo = data.repo;
  list.innerHTML = '';
  if (data.warning) {
    const note = document.createElement('p');
    note.className = 'plugin-card__error';
    note.textContent = data.warning;
    list.appendChild(note);
  }
  if (!data.plugins?.length) {
    list.insertAdjacentHTML('beforeend', '<p class="muted">The marketplace list is empty.</p>');
    return;
  }
  const bar = document.createElement('div');
  bar.className = 'contact-form__actions';
  const search = document.createElement('input');
  search.type = 'search';
  search.placeholder = 'Search plugins';
  search.value = marketplaceFilter.q;
  const tagSelect = document.createElement('select');
  const allTags = [...new Set(data.plugins.flatMap((p) => p.tags || []))].sort();
  tagSelect.innerHTML = '<option value="">All tags</option>';
  allTags.forEach((tag) => {
    const option = document.createElement('option');
    option.value = tag;
    option.textContent = tag;
    tagSelect.appendChild(option);
  });
  tagSelect.value = allTags.includes(marketplaceFilter.tag) ? marketplaceFilter.tag : '';
  bar.append(search, tagSelect);
  const updatable = data.plugins.filter((p) => p.update_available && !p.incompatible);
  if (updatable.length) {
    const all = document.createElement('button');
    all.type = 'button';
    all.className = 'btn btn--primary btn--sm';
    all.textContent = `Update all (${updatable.length})`;
    all.addEventListener('click', async () => {
      all.disabled = true;
      let done = 0;
      for (const plugin of updatable) {
        try {
          await api('api/plugins/marketplace/install', { method: 'POST', body: JSON.stringify({ id: plugin.id }) });
          done += 1;
        } catch (error) {
          showStatus(toast, `${plugin.name}: ${error.message}`, true);
        }
      }
      if (done) showStatus(toast, `${done} plugin${done === 1 ? '' : 's'} updated`);
      await loadPlugins();
      await mountPlugins(pluginHost());
      await loadMarketplace();
    });
    bar.appendChild(all);
  }
  list.appendChild(bar);
  const cards = document.createElement('div');
  cards.className = 'plugin-list';
  list.appendChild(cards);
  const render = () => {
    marketplaceFilter = { q: search.value.trim().toLowerCase(), tag: tagSelect.value };
    cards.innerHTML = '';
    const shown = data.plugins.filter((p) => {
      if (marketplaceFilter.tag && !(p.tags || []).includes(marketplaceFilter.tag)) return false;
      const hay = `${p.name} ${p.description} ${p.author} ${(p.tags || []).join(' ')}`.toLowerCase();
      return !marketplaceFilter.q || hay.includes(marketplaceFilter.q);
    });
    if (!shown.length) cards.innerHTML = '<p class="muted">No plugins match.</p>';
    shown.forEach((plugin) => cards.appendChild(marketplaceCard(plugin)));
  };
  search.addEventListener('input', render);
  tagSelect.addEventListener('change', render);
  render();
}

export async function loadPlugins() {
  const data = await api('api/plugins');
  const version = document.getElementById('plugins-api');
  if (version) version.textContent = `Plugin API ${data.api_version}`;
  const list = document.getElementById('plugin-list');
  if (!list) return;
  list.innerHTML = '';
  if (!data.plugins?.length) {
    list.innerHTML = '<p class="muted">No plugins found.</p>';
    return;
  }
  data.plugins.forEach((plugin) => {
    const card = document.createElement('article');
    card.className = 'card card--flat';
    const head = document.createElement('div');
    head.className = 'plugin-card__head';
    const title = document.createElement('div');
    title.innerHTML = `<strong></strong> <span class="muted"></span><p class="muted"></p>`;
    title.querySelector('strong').textContent = plugin.name || plugin.id;
    title.querySelector('span').textContent = `v${plugin.version || '0'} · API ${plugin.api ?? '—'} · ${plugin.origin}`;
    title.querySelector('p').textContent = plugin.description || '';
    if (plugin.premium) {
      const badge = document.createElement('span');
      badge.className = 'badge plugin-card__premium';
      const lic = plugin.license || {};
      badge.textContent = lic.valid ? `Premium · ${lic.plan || 'licensed'}` : 'Premium · no valid license';
      badge.title = lic.expires ? `License expires ${lic.expires}` : '';
      title.querySelector('strong').after(' ', badge);
    }
    head.appendChild(title);
    const actions = document.createElement('div');
    const toggle = document.createElement('button');
    toggle.type = 'button';
    toggle.className = 'btn btn--primary btn--sm';
    toggle.textContent = plugin.enabled ? 'Disable' : 'Enable';
    toggle.addEventListener('click', async () => {
      try {
        const result = await api(`api/plugins/${plugin.id}/${plugin.enabled ? 'disable' : 'enable'}`, { method: 'POST' });
        if (result?.plugin?.warning) showStatus(toast, result.plugin.warning, true);
        await loadPlugins();
        await mountPlugins(pluginHost());
      } catch (error) {
        showStatus(toast, error.message, true);
      }
    });
    actions.appendChild(toggle);
    const label = plugin.name || plugin.id;
    const isUser = plugin.origin === 'user';
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn--ghost btn--sm';
    remove.textContent = isUser ? 'Delete' : 'Remove data';
    remove.style.marginLeft = '0.4rem';
    remove.title = isUser
      ? 'Run the plugin cleanup, remove its settings, and delete its files'
      : 'Run the plugin cleanup and remove its settings. Bundled files stay.';
    remove.addEventListener('click', async () => {
      const question = isUser
        ? `Delete ${label}? Its cleanup runs first and removes the data and settings it owns. This cannot be undone.`
        : `Remove all data for ${label}? Its cleanup runs, its settings are cleared, and it is disabled. This cannot be undone.`;
      if (!window.confirm(question)) return;
      const run = (force) => (isUser
        ? api(`api/plugins/${plugin.id}${force ? '?force=1' : ''}`, { method: 'DELETE' })
        : api(`api/plugins/${plugin.id}/uninstall`, { method: 'POST', body: JSON.stringify({ force }) }));
      try {
        let result;
        try {
          result = await run(false);
        } catch (error) {
          if (!error.data?.cleanup_failed) throw error;
          const again = `${error.message}\n\n${isUser ? 'Delete' : 'Remove settings'} anyway? Data the plugin created outside its settings may be left behind.`;
          if (!window.confirm(again)) return;
          result = await run(true);
        }
        if (result?.warning) showStatus(toast, result.warning, true);
        else showStatus(toast, isUser ? `${label} deleted` : `${label} data removed`);
        await loadPlugins();
        await mountPlugins(pluginHost());
      } catch (error) {
        showStatus(toast, error.message, true);
      }
    });
    actions.appendChild(remove);
    head.appendChild(actions);
    card.appendChild(head);
    if (plugin.error) {
      const err = document.createElement('p');
      err.className = 'plugin-card__error';
      err.textContent = plugin.error;
      card.appendChild(err);
    }
    (plugin.warnings || []).forEach((warning) => {
      const note = document.createElement('p');
      note.className = 'muted';
      note.textContent = warning;
      card.appendChild(note);
    });
    const meta = [plugin.author, plugin.license_id].filter(Boolean).join(' · ');
    if (meta || plugin.homepage) {
      const info = document.createElement('p');
      info.className = 'muted';
      info.textContent = meta;
      if (/^https:\/\//.test(plugin.homepage || '')) {
        if (meta) info.appendChild(document.createTextNode(' · '));
        const link = document.createElement('a');
        link.href = plugin.homepage;
        link.target = '_blank';
        link.rel = 'noopener noreferrer';
        link.textContent = 'Website';
        info.appendChild(link);
      }
      card.appendChild(info);
    }
    if (plugin.health && plugin.health.status !== 'ok') {
      const health = document.createElement('p');
      health.className = plugin.health.status === 'error' ? 'plugin-card__error' : 'muted';
      health.textContent = `${plugin.health.status === 'error' ? 'Problem' : 'Note'}: ${plugin.health.message}`;
      card.appendChild(health);
    }
    (plugin.settings || []).forEach((setting) => {
      const field = document.createElement('div');
      field.className = 'contact-form__field';
      const label = document.createElement('label');
      label.textContent = setting.label;
      label.htmlFor = `plugin-setting-${plugin.id}-${setting.key}`;
      let control;
      if (setting.type === 'select') {
        control = document.createElement('select');
        (setting.options || []).forEach((option) => {
          const value = typeof option === 'string' ? option : option.value;
          const text = typeof option === 'string' ? option : option.label;
          const choice = document.createElement('option');
          choice.value = value ?? '';
          choice.textContent = text ?? value ?? '';
          if (String(setting.value ?? '') === String(value ?? '')) choice.selected = true;
          control.appendChild(choice);
        });
      } else {
        control = document.createElement('input');
        if (setting.type === 'checkbox') {
          control.type = 'checkbox';
          control.checked = !!setting.value;
        } else if (setting.type === 'number') {
          control.type = 'number';
          control.value = setting.value ?? '';
        } else if (setting.type === 'secret') {
          control.type = 'password';
          control.placeholder = setting.set ? 'Saved — leave blank to keep' : '';
          control.autocomplete = 'off';
        } else {
          control.type = 'text';
          control.value = setting.value ?? '';
        }
      }
      control.id = label.htmlFor;
      control.dataset.pluginSetting = setting.key;
      field.appendChild(label);
      field.appendChild(control);
      card.appendChild(field);
    });
    if ((plugin.settings || []).length) {
      const save = document.createElement('button');
      save.type = 'button';
      save.className = 'btn btn--ghost btn--sm';
      save.textContent = 'Save settings';
      save.addEventListener('click', async () => {
        const body = {};
        card.querySelectorAll('[data-plugin-setting]').forEach((input) => {
          body[input.dataset.pluginSetting] = input.type === 'checkbox' ? input.checked : input.value;
        });
        try {
          await api(`api/plugins/${plugin.id}/settings`, {
            method: 'POST',
            body: JSON.stringify(body),
          });
          showStatus(toast, 'Plugin settings saved');
          await loadPlugins();
        } catch (error) {
          showStatus(toast, error.message, true);
        }
      });
      card.appendChild(save);
    }
    list.appendChild(card);
  });
}

export function bindSettings() {
  const settingsForm = document.getElementById('settings-form');
  const setDirty = (on) => {
    document.getElementById('settings-dirty')?.classList.toggle('hidden', !on);
    settingsForm.classList.toggle('is-dirty', on);
  };
  settingsForm.addEventListener('input', () => setDirty(true));
  settingsForm.addEventListener('change', () => setDirty(true));
  window.addEventListener('beforeunload', (e) => {
    if (settingsForm.classList.contains('is-dirty')) e.preventDefault();
  });
  settingsForm.addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await api('api/settings', {
        method: 'POST',
        body: JSON.stringify({
          site_web_base: document.getElementById('settings-web-base').value,
          upload_dir: document.getElementById('settings-upload-dir').value,
          backup_retention: Number(document.getElementById('settings-retention').value),
          site_title: document.getElementById('settings-title').value,
          site_root: document.getElementById('settings-site-root').value,
          visual_editors: document.getElementById('settings-visual-editors').checked,
          ...(richEditorChoiceVisible() ? { rich_editor: document.getElementById('settings-rich-editor').value } : {}),
          studio_pro_for_editors: document.getElementById('settings-pro-editors').checked,
          review_mode: document.getElementById('settings-review-mode').value,
          inline_image_max_bytes: Math.round(Number(document.getElementById('settings-inline-kb').value) * 1024),
          image_optimize: document.getElementById('settings-image-optimize').checked,
          image_avif: document.getElementById('settings-image-avif').checked,
          image_lazy: document.getElementById('settings-image-lazy').checked,
          image_max_width: Number(document.getElementById('settings-image-max-width').value),
        }),
      });
      setVisualEditors(document.getElementById('settings-visual-editors').checked);
      if (richEditorChoiceVisible()) setRichEditor(document.getElementById('settings-rich-editor').value);
      remountVisualEditors();
      if (data.settings?.version) {
        document.getElementById('settings-version').textContent = `Sneeze v${data.settings.version}`;
      }
      if (state.page) collab.pageOpened(state.page);
      setDirty(false);
      showStatus(toast, 'Settings saved');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  document.getElementById('btn-publish-all').addEventListener('click', async () => {
    const button = document.getElementById('btn-publish-all');
    button.disabled = true;
    try {
      if (!(await confirmPreflight())) return;
      await publishAllWithProgress(document.getElementById('publish-all-full').checked);
    } catch (err) {
      showStatus(toast, err.message, true);
    } finally {
      button.disabled = false;
    }
  });
  bindGitHubUpdates(toast);
  bindBackups(toast);
  bindTrash(toast, { onRestored: () => { loadPages(); } });
  bindFindReplace(toast, { onReplaced: () => { loadPages(); } });
  bindActivity();
  bindTheme(toast);
  loadStarters();
  bindSchedule(toast);
  bindSiteRollback(toast, () => loadPages());
  document.getElementById('btn-update-sneeze')?.addEventListener('click', async () => {
    const input = document.getElementById('settings-update-zip');
    const file = input?.files?.[0];
    if (!file) {
      showStatus(toast, 'Choose a zip file first', true);
      return;
    }
    if (!window.confirm('Update Sneeze from this zip? Your data folder will be preserved.')) {
      return;
    }
    const form = new FormData();
    form.append('file', file);
    try {
      const data = await api('api/settings/update', { method: 'POST', body: form });
      showStatus(toast, `Updated to v${data.version} (${data.files_updated} files). Reloading…`);
      setTimeout(() => window.location.reload(), 900);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  let browsePath = null;
  document.getElementById('btn-browse-root').addEventListener('click', () => {
    document.getElementById('modal-browse').showModal();
    loadBrowse();
  });
  document.getElementById('modal-select-dir').addEventListener('click', () => {
    if (browsePath) document.getElementById('settings-site-root').value = browsePath;
    document.getElementById('modal-browse').close();
  });

  async function loadBrowse(path) {
    const q = path ? `?path=${encodeURIComponent(path)}` : '';
    const data = await api(`api/settings/browse${q}`);
    browsePath = data.valid ? data.path : null;
    document.getElementById('modal-select-dir').disabled = !data.valid;
    const crumb = document.getElementById('modal-breadcrumb');
    crumb.textContent = data.path;
    const list = document.getElementById('modal-dir-list');
    list.innerHTML = '';
    if (data.parent) {
      const li = document.createElement('li');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'dir-up';
      btn.textContent = '↑ Parent folder';
      btn.addEventListener('click', () => loadBrowse(data.parent));
      li.appendChild(btn);
      list.appendChild(li);
    }
    data.directories.forEach((dir) => {
      const li = document.createElement('li');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.textContent = dir.name;
      btn.addEventListener('click', () => loadBrowse(dir.path));
      li.appendChild(btn);
      list.appendChild(li);
    });
  }
}

export function renderImageSupport(support) {
  const el = document.getElementById('settings-image-support');
  if (!el || !support) return;
  if (!support.gd) {
    el.textContent = 'This server has no GD extension, so images are published unchanged.';
  } else if (!support.webp) {
    el.textContent = 'This server\'s GD has no WebP support, so only resizing and srcset are used.';
  } else if (!support.avif) {
    el.textContent = 'This server\'s GD cannot write AVIF, so WebP is used instead.';
  } else {
    el.textContent = '';
  }
}
