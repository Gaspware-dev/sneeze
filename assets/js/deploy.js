import { api, showStatus, hideStatus } from './api.js';

// Settings → Deploy: add, test, edit and run deploy targets, and read the deploy log.
// The form is drawn from the field list each target type describes, so plugin types work too.

const el = (id) => document.getElementById(id);

const state = { types: [], targets: [], editing: null, bound: false };

function typeOf(type) {
  return state.types.find((t) => t.type === type);
}

function node(tag, text, className) {
  const n = document.createElement(tag);
  if (text !== undefined) n.textContent = text;
  if (className) n.className = className;
  return n;
}

function when(value) {
  return value ? `${value.replace(' ', 'T')}Z` : '';
}

function ago(value) {
  const d = new Date(when(value));
  return Number.isNaN(d.getTime()) ? '' : d.toLocaleString();
}

function statusLabel(run) {
  if (!run) return 'Never deployed';
  const base = run.status === 'ok' ? 'OK' : run.status === 'partial' ? 'Partly done' : 'Failed';
  return `${base}: ${run.message} (${ago(run.finished_at)})`;
}

function renderTargets() {
  const list = el('deploy-targets');
  list.innerHTML = '';
  el('deploy-empty').classList.toggle('hidden', state.targets.length > 0);
  state.targets.forEach((target) => {
    const li = node('li');
    const info = node('span');
    const type = typeOf(target.type);
    const name = node('strong', target.name);
    info.append(name, node('span', ` ${type ? type.label : target.type}${target.enabled ? '' : ' · off'}${target.auto ? ' · automatic' : ''}`, 'muted'));
    info.appendChild(document.createElement('br'));
    const last = node('small', target.type_available ? statusLabel(target.last_run) : 'A plugin that provides this type is not enabled.');
    if (target.last_run && target.last_run.status !== 'ok') last.className = `deploy__status--${target.last_run.status}`;
    info.appendChild(last);
    li.appendChild(info);
    const run = node('button', 'Deploy', 'btn btn--ghost btn--sm');
    run.type = 'button';
    run.disabled = !target.enabled || !target.type_available;
    run.addEventListener('click', () => runDeploy(target.id, false));
    const full = node('button', 'Redeploy all', 'btn btn--ghost btn--sm');
    full.type = 'button';
    full.disabled = run.disabled;
    full.title = 'Send every file again, not only the changed ones';
    full.addEventListener('click', () => runDeploy(target.id, true));
    const edit = node('button', 'Edit', 'btn btn--ghost btn--sm');
    edit.type = 'button';
    edit.addEventListener('click', () => openForm(target.type, target));
    const del = node('button', 'Remove', 'btn btn--ghost btn--sm');
    del.type = 'button';
    del.addEventListener('click', () => removeTarget(target));
    li.append(run, full, edit, del);
    list.appendChild(li);
  });
}

function renderLog(log) {
  const list = el('deploy-log');
  list.innerHTML = '';
  el('deploy-log-detail').classList.add('hidden');
  if (!log.length) {
    list.appendChild(node('li', 'Nothing deployed yet.', 'muted'));
    return;
  }
  log.forEach((row) => {
    const li = node('li');
    const text = node('span', `${ago(row.finished_at)} · ${row.target_name} · ${row.trigger}`);
    text.appendChild(document.createElement('br'));
    const msg = node('small', `${row.status === 'ok' ? 'OK' : row.status === 'partial' ? 'Partly done' : 'Failed'}: ${row.message}`);
    if (row.status !== 'ok') msg.className = `deploy__status--${row.status}`;
    text.appendChild(msg);
    li.appendChild(text);
    const details = node('button', 'Details', 'btn btn--ghost btn--sm');
    details.type = 'button';
    details.addEventListener('click', () => showDetails(row.id));
    li.appendChild(details);
    list.appendChild(li);
  });
}

async function showDetails(id) {
  const data = await api(`api/deploy/log/${id}`);
  const entry = data.entry;
  const lines = [`${entry.target_name}: ${entry.message}`, `Started ${ago(entry.started_at)}, finished ${ago(entry.finished_at)}`, ''];
  (entry.details.notes || []).forEach((n) => lines.push(n));
  (entry.details.files || []).forEach((f) => {
    lines.push(`${f.action === 'failed' ? 'FAILED ' : f.action === 'delete' ? 'deleted ' : 'uploaded '}${f.path}${f.error ? ` — ${f.error}` : ''}`);
  });
  const box = el('deploy-log-detail');
  box.textContent = lines.join('\n');
  box.classList.remove('hidden');
}

function refresh(data) {
  if (data.types) state.types = data.types;
  if (data.targets) state.targets = data.targets;
  renderTargets();
  if (data.log) renderLog(data.log);
}

function fieldInput(field, target) {
  const id = `deploy-f-${field.key}`;
  const wrap = node('div', undefined, 'contact-form__field');
  const label = node('label', field.label + (field.required ? ' *' : ''));
  label.htmlFor = id;
  let input;
  const stored = target?.config?.[field.key];
  const value = stored !== undefined ? stored : field.default;
  if (field.type === 'select') {
    input = document.createElement('select');
    (field.options || []).forEach((opt) => {
      const o = document.createElement('option');
      o.value = typeof opt === 'string' ? opt : opt.value;
      o.textContent = typeof opt === 'string' ? opt : opt.label;
      input.appendChild(o);
    });
    if (value !== undefined) input.value = String(value);
  } else if (field.type === 'checkbox') {
    input = document.createElement('input');
    input.type = 'checkbox';
    input.checked = Boolean(value);
    wrap.appendChild(input);
    label.prepend(' ');
    wrap.appendChild(label);
    if (field.help) wrap.appendChild(node('p', field.help, 'muted'));
    input.id = id;
    input.dataset.deployKey = field.key;
    return wrap;
  } else if (field.type === 'textarea') {
    input = document.createElement('textarea');
    input.rows = 6;
    input.className = 'code-textarea';
    input.spellcheck = false;
    if (!field.secret) input.value = value ?? '';
  } else {
    input = document.createElement('input');
    input.type = field.type === 'secret' ? 'password' : field.type === 'number' ? 'number' : 'text';
    input.autocomplete = 'off';
    if (field.type !== 'secret') input.value = value ?? '';
  }
  if (field.secret || field.type === 'secret') {
    const set = Boolean(target?.secrets_set?.[field.key]);
    input.placeholder = set ? 'Saved. Leave empty to keep it.' : '';
    input.dataset.deploySecret = '1';
  }
  input.id = id;
  input.dataset.deployKey = field.key;
  wrap.append(label, input);
  if (field.help) wrap.appendChild(node('p', field.help, 'muted'));
  return wrap;
}

function openForm(type, target) {
  const spec = typeOf(type);
  if (!spec) return;
  state.editing = { type, id: target ? target.id : null };
  el('deploy-form-title').textContent = `${target ? 'Edit' : 'Add'} ${spec.label}`;
  el('deploy-form-summary').textContent = spec.summary;
  el('deploy-name').value = target ? target.name : spec.label;
  el('deploy-auto').checked = target ? target.auto : true;
  el('deploy-enabled').checked = target ? target.enabled : true;
  const fields = el('deploy-fields');
  fields.innerHTML = '';
  spec.fields.forEach((field) => fields.appendChild(fieldInput(field, target)));
  hideStatus(el('deploy-form-status'));
  el('deploy-form').classList.remove('hidden');
  el('deploy-name').focus();
}

function readConfig() {
  const config = {};
  document.querySelectorAll('#deploy-fields [data-deploy-key]').forEach((input) => {
    config[input.dataset.deployKey] = input.type === 'checkbox' ? input.checked : input.value;
  });
  return config;
}

async function save(event) {
  event.preventDefault();
  const status = el('deploy-form-status');
  hideStatus(status);
  const body = {
    type: state.editing.type,
    name: el('deploy-name').value,
    auto: el('deploy-auto').checked,
    enabled: el('deploy-enabled').checked,
    config: readConfig(),
  };
  try {
    if (state.editing.id) {
      await api(`api/deploy/targets/${state.editing.id}`, { method: 'PUT', body: JSON.stringify(body) });
    } else {
      await api('api/deploy/targets', { method: 'POST', body: JSON.stringify(body) });
    }
    refresh(await api('api/deploy'));
    el('deploy-form').classList.add('hidden');
    showStatus(el('deploy-status'), 'Target saved.');
  } catch (err) {
    showStatus(status, err.message, true);
  }
}

async function testConnection() {
  const status = el('deploy-form-status');
  const button = el('btn-deploy-test');
  button.disabled = true;
  showStatus(status, 'Testing…');
  try {
    const data = await api('api/deploy/test', {
      method: 'POST',
      body: JSON.stringify({ id: state.editing.id, type: state.editing.type, config: readConfig() }),
    });
    showStatus(status, data.message, !data.ok);
  } catch (err) {
    showStatus(status, err.message, true);
  } finally {
    button.disabled = false;
  }
}

async function runDeploy(targetId, full) {
  const status = el('deploy-status');
  const buttons = document.querySelectorAll('#deploy button');
  buttons.forEach((b) => { b.disabled = true; });
  showStatus(status, 'Deploying…');
  try {
    const data = await api('api/deploy/run', {
      method: 'POST',
      body: JSON.stringify({ target_id: targetId ?? null, full }),
    });
    refresh(data);
    if (!data.results.length) {
      showStatus(status, 'No target is switched on.', true);
    } else {
      const bad = data.results.filter((r) => r.status !== 'ok');
      showStatus(status, data.results.map((r) => `${r.name}: ${r.message}`).join(' '), bad.length > 0);
    }
  } catch (err) {
    showStatus(status, err.message, true);
  } finally {
    buttons.forEach((b) => { b.disabled = false; });
    renderTargets();
  }
}

async function removeTarget(target) {
  if (!window.confirm(`Remove "${target.name}"? Files already on that server stay there.`)) return;
  try {
    await api(`api/deploy/targets/${target.id}`, { method: 'DELETE' });
    refresh(await api('api/deploy'));
    el('deploy-form').classList.add('hidden');
  } catch (err) {
    showStatus(el('deploy-status'), err.message, true);
  }
}

function bind() {
  if (state.bound) return;
  state.bound = true;
  el('btn-deploy-add').addEventListener('click', () => openForm(el('deploy-add-type').value, null));
  el('btn-deploy-run').addEventListener('click', () => runDeploy(null, false));
  el('btn-deploy-test').addEventListener('click', testConnection);
  el('btn-deploy-cancel').addEventListener('click', () => el('deploy-form').classList.add('hidden'));
  el('deploy-form').addEventListener('submit', save);
}

export async function loadDeploy() {
  if (!el('deploy')) return;
  bind();
  const data = await api('api/deploy');
  const select = el('deploy-add-type');
  select.innerHTML = '';
  data.types.forEach((t) => {
    const option = document.createElement('option');
    option.value = t.type;
    option.textContent = t.label;
    select.appendChild(option);
  });
  refresh(data);
}
