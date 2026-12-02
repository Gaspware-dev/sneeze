import { api, showStatus } from './api.js';

// Settings → Webhooks and Personal data (GDPR).

const el = (id) => document.getElementById(id);
const state = { bound: false };

function button(label, onClick) {
  const b = document.createElement('button');
  b.type = 'button';
  b.className = 'btn btn--ghost btn--sm';
  b.textContent = label;
  b.addEventListener('click', onClick);
  return b;
}

function render(data) {
  const box = el('webhooks-list');
  box.innerHTML = '';
  el('webhooks-empty').classList.toggle('hidden', data.webhooks.length > 0);
  const status = el('webhooks-status');
  const reload = async () => render(await api('api/webhooks'));
  data.webhooks.forEach((hook) => {
    const row = document.createElement('div');
    row.className = 'card card--flat';
    const title = document.createElement('p');
    const code = document.createElement('code');
    code.textContent = hook.url;
    title.append(code, ` · ${hook.events.join(', ')}${hook.active ? '' : ' · off'}`);
    row.appendChild(title);
    const last = hook.deliveries[0];
    const info = document.createElement('p');
    info.className = 'muted';
    info.textContent = last
      ? `Last delivery: ${last.event} ${last.ok ? 'ok' : `failed (${last.error})`} at ${last.created_at}`
      : 'Nothing sent yet.';
    row.appendChild(info);
    row.append(
      button('Send test', async () => {
        try {
          const r = await api(`api/webhooks/${hook.id}/test`, { method: 'POST' });
          showStatus(status, r.ok ? 'Test delivered.' : `Test failed: ${r.error}`, !r.ok);
          await reload();
        } catch (err) { showStatus(status, err.message, true); }
      }),
      button(hook.active ? 'Turn off' : 'Turn on', async () => {
        try {
          await api(`api/webhooks/${hook.id}`, { method: 'PUT', body: JSON.stringify({ url: hook.url, events: hook.events, active: !hook.active }) });
          await reload();
        } catch (err) { showStatus(status, err.message, true); }
      }),
      button('New secret', async () => {
        try {
          const r = await api(`api/webhooks/${hook.id}/secret`, { method: 'POST' });
          showStatus(status, `New secret (shown once): ${r.secret}`);
        } catch (err) { showStatus(status, err.message, true); }
      }),
      button('Delete', async () => {
        try {
          await api(`api/webhooks/${hook.id}`, { method: 'DELETE' });
          await reload();
        } catch (err) { showStatus(status, err.message, true); }
      }),
    );
    box.appendChild(row);
  });
}

function bind(events) {
  if (state.bound) return;
  state.bound = true;
  const fs = el('webhook-events');
  events.forEach((name) => {
    const label = document.createElement('label');
    const cb = document.createElement('input');
    cb.type = 'checkbox';
    cb.value = name;
    cb.checked = true;
    label.append(cb, ` ${name} `);
    fs.appendChild(label);
  });
  const status = el('webhooks-status');
  el('webhook-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const picked = [...fs.querySelectorAll('input:checked')].map((c) => c.value);
      const hook = await api('api/webhooks', { method: 'POST', body: JSON.stringify({ url: el('webhook-url').value, events: picked }) });
      el('webhook-url').value = '';
      render(await api('api/webhooks'));
      showStatus(status, `Webhook added. Signing secret (shown once): ${hook.secret}`);
    } catch (err) { showStatus(status, err.message, true); }
  });

  const pstatus = el('privacy-status');
  const subject = () => el('privacy-subject').value.trim();
  el('privacy-form').addEventListener('submit', async (event) => {
    event.preventDefault();
    try {
      const data = await api('api/privacy/export', { method: 'POST', body: JSON.stringify({ subject: subject() }) });
      const url = URL.createObjectURL(new Blob([JSON.stringify(data, null, 2)], { type: 'application/json' }));
      const a = document.createElement('a');
      a.href = url;
      a.download = 'personal-data.json';
      a.click();
      URL.revokeObjectURL(url);
      showStatus(pstatus, `Found ${data.form_submissions.length} form submission(s) and ${data.users.length} user account(s).`);
    } catch (err) { showStatus(pstatus, err.message, true); }
  });
  el('privacy-erase').addEventListener('click', async () => {
    if (!subject() || !window.confirm(`Permanently erase everything stored about ${subject()}?`)) return;
    try {
      const r = await api('api/privacy/erase', { method: 'POST', body: JSON.stringify({ subject: subject() }) });
      const kept = r.kept.length ? ` Kept: ${r.kept.join('; ')}.` : '';
      showStatus(pstatus, `Erased ${r.form_submissions} form submission(s) and ${r.users} user account(s).${kept}`);
    } catch (err) { showStatus(pstatus, err.message, true); }
  });
}

export async function loadWebhooks() {
  if (!el('webhooks-settings')) return;
  const data = await api('api/webhooks');
  bind(data.events);
  render(data);
}
