import { api, apiUrl } from './api.js';

// Settings → Activity: the studio activity log, filterable, with CSV export.

const el = (id) => document.getElementById(id);
const PAGE = 50;
let offset = 0;
let loaded = false;

const VERBS = {
  create_page: 'Created page',
  save_page: 'Edited page',
  delete_page: 'Deleted page',
  archive_page: 'Archived page',
  restore_page: 'Restored page',
  restore_from_trash: 'Restored from trash',
  empty_trash: 'Emptied trash',
  purge_trash_item: 'Removed from trash',
  find_replace: 'Find and replace',
  duplicate_page: 'Duplicated page',
  translate_page: 'Translated page',
  import_html: 'Imported HTML',
  import_site: 'Imported a site',
  publish: 'Published',
  unpublish: 'Unpublished',
  rollback: 'Rolled back page',
  site_rollback: 'Rolled back site',
  deploy: 'Deployed',
  upload: 'Uploaded',
  replace_media: 'Replaced media',
  delete_media: 'Deleted media',
  update_media: 'Edited media',
  media_folder: 'Media folder',
  media_bulk: 'Bulk media change',
  save_template: 'Saved template',
  delete_template: 'Deleted template',
  save_block_type: 'Saved block type',
  delete_block_type: 'Deleted block type',
  save_navigation: 'Saved navigation',
  save_chrome: 'Saved header & footer',
  save_tokens: 'Saved design tokens',
  save_stylesheet: 'Saved stylesheet',
  delete_stylesheet: 'Deleted stylesheet',
  save_script: 'Saved script',
  delete_script: 'Deleted script',
  save_settings: 'Changed settings',
  languages: 'Changed languages',
  site_files: 'Changed site files',
  install_plugin: 'Installed plugin',
  enable_plugin: 'Enabled plugin',
  disable_plugin: 'Disabled plugin',
  plugin_settings: 'Changed plugin settings',
  uninstall_plugin: 'Uninstalled plugin',
  delete_plugin: 'Deleted plugin',
  create_user: 'Created user',
  delete_user: 'Deleted user',
  reset_password: 'Reset password',
  change_password: 'Changed password',
  login: 'Signed in',
  login_failed: 'Failed sign-in',
  logout: 'Signed out',
  restore_site_backup: 'Restored backup',
  download_site_backup: 'Downloaded backup',
  apply_starter_theme: 'Applied a starter theme',
  request_review: 'Requested review',
  approve_page: 'Approved page',
  request_page_changes: 'Sent page back',
  enable_2fa: 'Turned on two-factor',
  disable_2fa: 'Turned off two-factor',
  reset_2fa: 'Reset two-factor',
  regenerate_recovery_codes: 'New recovery codes',
  create_api_token: 'Created API token',
  revoke_api_token: 'Revoked API token',
  export_activity: 'Exported activity log',
};

function filters() {
  const params = new URLSearchParams();
  [['user_id', 'activity-user'], ['category', 'activity-category'], ['from', 'activity-from'], ['to', 'activity-to'], ['q', 'activity-q']]
    .forEach(([key, id]) => {
      const value = el(id)?.value.trim();
      if (value) params.set(key, value);
    });
  return params;
}

function label(entry) {
  if (entry.details && typeof entry.details.label === 'string') return entry.details.label;
  if (entry.source !== 'core') return `${entry.source}: ${entry.action.slice(entry.source.length + 1).replace(/_/g, ' ')}`;
  return VERBS[entry.action] || entry.action.replace(/_/g, ' ');
}

function changeText(entry) {
  const changes = entry.details?.changes;
  if (!changes) return '';
  return Object.entries(changes)
    .map(([field, [from, to]]) => `${field.replace(/_/g, ' ')}: ${from === null || from === '' ? '(empty)' : from} → ${to === null || to === '' ? '(empty)' : to}`)
    .join('; ');
}

function row(entry) {
  const li = document.createElement('li');
  const main = document.createElement('span');
  const strong = document.createElement('strong');
  strong.textContent = label(entry);
  main.append(strong);
  if (entry.target) main.append(` ${entry.target}`);
  const changes = changeText(entry);
  if (changes) {
    const small = document.createElement('small');
    small.className = 'muted';
    small.textContent = changes;
    main.append(document.createElement('br'), small);
  }
  const who = document.createElement('span');
  who.className = 'muted';
  const when = new Date(`${entry.created_at.replace(' ', 'T')}Z`);
  who.textContent = `${entry.username || 'System'} · ${Number.isNaN(when.getTime()) ? entry.created_at : when.toLocaleString()}`;
  li.append(main, who);
  return li;
}

function fillFacets(data) {
  const users = el('activity-user');
  const cats = el('activity-category');
  if (users.options.length <= 1) {
    data.users.forEach((u) => users.add(new Option(u.username, String(u.id))));
  }
  if (cats.options.length <= 1) {
    Object.entries(data.categories).forEach(([id, name]) => cats.add(new Option(name, id)));
  }
}

async function fetchPage(append) {
  const list = el('activity-list');
  const params = filters();
  params.set('limit', String(PAGE));
  params.set('offset', String(append ? offset : 0));
  const data = await api(`api/activity?${params}`);
  fillFacets(data);
  if (!append) {
    list.innerHTML = '';
    offset = 0;
  }
  data.entries.forEach((entry) => list.appendChild(row(entry)));
  offset += data.entries.length;
  el('activity-count').textContent = data.total === 0
    ? 'No activity matches.'
    : `Showing ${offset} of ${data.total}.`;
  el('activity-more').classList.toggle('hidden', offset >= data.total);
  const exportParams = filters();
  el('activity-export').href = apiUrl(`api/activity/export?${exportParams}`);
}

export async function loadActivity() {
  if (!el('activity-settings')) return;
  try {
    await fetchPage(false);
    loaded = true;
  } catch {
    el('activity-settings').classList.add('hidden');
  }
}

export function bindActivity() {
  if (!el('activity-settings')) return;
  let timer = 0;
  const refresh = () => loaded && fetchPage(false).catch(() => {});
  ['activity-user', 'activity-category', 'activity-from', 'activity-to'].forEach((id) => el(id).addEventListener('change', refresh));
  el('activity-q').addEventListener('input', () => {
    clearTimeout(timer);
    timer = setTimeout(refresh, 300);
  });
  el('activity-more').addEventListener('click', () => fetchPage(true).catch(() => {}));
}
