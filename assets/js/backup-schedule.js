import { api, apiUrl, showStatus, hideStatus } from './api.js';

// Settings → Backup & restore → Scheduled backups: schedule, retention and the off-site (S3 / SFTP) target.
// The target form is drawn from the field list each deploy target type describes.

const el = (id) => document.getElementById(id);
const state = { types: [], targets: [], editing: null };

function size(bytes) {
  const units = ['B', 'KB', 'MB', 'GB'];
  let n = bytes || 0;
  let i = 0;
  while (n >= 1024 && i < units.length - 1) {
    n /= 1024;
    i += 1;
  }
  return `${n.toFixed(i === 0 ? 0 : 1)} ${units[i]}`;
}

function info(text, isError = false) {
  const p = el('backup-schedule-info');
  p.textContent = text;
  p.classList.toggle('contact-form__status--error', isError);
}

function render(data) {
  if (data.types) state.types = data.types;
  if (data.targets) state.targets = data.targets;
  const s = data.schedule;
  if (s) {
    el('backup-frequency').value = s.frequency;
    el('backup-keep').value = s.keep;
    const sel = el('backup-target');
    sel.innerHTML = '';
    const none = document.createElement('option');
    none.value = '';
    none.textContent = 'None, keep copies on this server only';
    sel.appendChild(none);
    state.targets.forEach((t) => {
      const o = document.createElement('option');
      o.value = String(t.id);
      o.textContent = t.name;
      sel.appendChild(o);
    });
    sel.value = s.target_id ? String(s.target_id) : '';
    const bits = [];
    if (s.last_ok) bits.push(`Last backup ${new Date(s.last_ok).toLocaleString()}.`);
    if (s.last_message) bits.push(s.last_message);
    if (s.next_due) bits.push(`Next one ${new Date(s.next_due).toLocaleString()}.`);
    info(bits.join(' '), s.last_run && s.last_run !== s.last_ok);
  }
  const list = el('backup-scheduled-list');
  list.innerHTML = '';
  (data.scheduled || []).forEach((item) => {
    const li = document.createElement('li');
    const a = document.createElement('a');
    a.href = apiUrl(`api/backup/scheduled/${encodeURIComponent(item.name)}`);
    a.textContent = new Date(item.created_at).toLocaleString();
    a.setAttribute('download', item.name);
    li.append(a, ` · ${size(item.size)}`);
    list.appendChild(li);
  });
  const types = el('backup-add-type');
  if (!types.options.length) {
    state.types.forEach((t) => types.appendChild(new Option(t.label, t.type)));
  }
}

function field(f, target) {
  const wrap = document.createElement('div');
  wrap.className = 'contact-form__field';
  const label = document.createElement('label');
  label.textContent = f.label + (f.required ? ' *' : '');
  const secret = f.secret || f.type === 'secret';
  let input;
  if (f.type === 'select') {
    input = document.createElement('select');
    (f.options || []).forEach((o) => input.appendChild(new Option(typeof o === 'string' ? o : o.label, typeof o === 'string' ? o : o.value)));
  } else if (f.type === 'textarea') {
    input = document.createElement('textarea');
    input.rows = 5;
  } else {
    input = document.createElement('input');
    input.type = secret ? 'password' : f.type === 'number' ? 'number' : 'text';
    input.autocomplete = 'off';
  }
  const stored = target?.config?.[f.key];
  const value = stored !== undefined ? stored : f.default;
  if (!secret && value !== undefined) input.value = String(value);
  if (secret) input.placeholder = target?.secrets_set?.[f.key] ? 'Saved. Leave empty to keep it.' : '';
  input.id = `backup-f-${f.key}`;
  input.dataset.key = f.key;
  label.htmlFor = input.id;
  wrap.append(label, input);
  if (f.help) {
    const p = document.createElement('p');
    p.className = 'muted';
    p.textContent = f.help;
    wrap.appendChild(p);
  }
  return wrap;
}

function openForm(type, target) {
  const spec = state.types.find((t) => t.type === type);
  if (!spec) return;
  state.editing = { type, id: target ? target.id : null };
  el('backup-target-title').textContent = `${target ? 'Edit' : 'Add'} ${spec.label}`;
  el('backup-target-name').value = target ? target.name : `${spec.label} backups`;
  const box = el('backup-target-fields');
  box.innerHTML = '';
  spec.fields.forEach((f) => box.appendChild(field(f, target)));
  el('btn-backup-target-delete').classList.toggle('hidden', !target);
  hideStatus(el('backup-target-status'));
  el('backup-target-form').classList.remove('hidden');
}

function readConfig() {
  const config = {};
  document.querySelectorAll('#backup-target-fields [data-key]').forEach((i) => {
    config[i.dataset.key] = i.value;
  });
  return config;
}

async function reload() {
  render(await api('api/backup'));
}

export async function loadBackupSchedule() {
  if (!el('backup-frequency')) return;
  try {
    render(await api('api/backup'));
  } catch (err) {
    info(err.message, true);
  }
}

export function bindBackupSchedule(toast) {
  if (!el('backup-frequency')) return;
  const status = el('backup-target-status');
  const json = (method, body) => ({ method, body: JSON.stringify(body) });

  el('btn-backup-schedule-save').addEventListener('click', async () => {
    try {
      const data = await api('api/backup/schedule', json('PUT', {
        frequency: el('backup-frequency').value,
        keep: Number(el('backup-keep').value),
        target_id: el('backup-target').value ? Number(el('backup-target').value) : 0,
      }));
      render({ schedule: data.schedule });
      await reload();
      showStatus(toast, 'Backup schedule saved');
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });

  el('btn-backup-run').addEventListener('click', async () => {
    const button = el('btn-backup-run');
    button.disabled = true;
    info('Backing up…');
    try {
      const data = await api('api/backup/run', { method: 'POST' });
      render(data);
      showStatus(toast, data.result.ok ? 'Backup done' : data.result.message, !data.result.ok);
    } catch (err) {
      info(err.message, true);
    } finally {
      button.disabled = false;
    }
  });

  el('btn-backup-target-add').addEventListener('click', () => openForm(el('backup-add-type').value, null));
  el('btn-backup-target-edit').addEventListener('click', () => {
    const target = state.targets.find((t) => String(t.id) === el('backup-target').value);
    if (target) openForm(target.type, target);
    else showStatus(toast, 'Choose an off-site target to edit', true);
  });
  el('btn-backup-target-close').addEventListener('click', () => el('backup-target-form').classList.add('hidden'));

  el('backup-target-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    const body = { type: state.editing.type, purpose: 'backup', name: el('backup-target-name').value, config: readConfig() };
    try {
      const path = state.editing.id ? `api/deploy/targets/${state.editing.id}` : 'api/deploy/targets';
      const data = await api(path, json(state.editing.id ? 'PUT' : 'POST', body));
      await reload();
      el('backup-target').value = String(data.target.id);
      el('backup-target-form').classList.add('hidden');
      showStatus(toast, 'Target saved. Choose Save schedule to use it.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });

  el('btn-backup-target-test').addEventListener('click', async () => {
    showStatus(status, 'Testing…');
    try {
      const data = await api('api/deploy/test', json('POST', { id: state.editing.id, type: state.editing.type, config: readConfig() }));
      showStatus(status, data.message, !data.ok);
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });

  el('btn-backup-target-delete').addEventListener('click', async () => {
    if (!state.editing?.id || !window.confirm('Delete this off-site target? Copies already stored there stay where they are.')) return;
    try {
      await api(`api/deploy/targets/${state.editing.id}`, { method: 'DELETE' });
      el('backup-target-form').classList.add('hidden');
      await reload();
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}
