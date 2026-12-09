import { api, showStatus } from './api.js';

const $ = (id) => document.getElementById(id);

/** Account security dialog: two-factor login and personal API tokens. */
export function bindSecurity(toast) {
  const modal = $('modal-security');
  if (!modal) return;

  $('twofa-manage-form').addEventListener('submit', (e) => e.preventDefault());
  $('btn-security').addEventListener('click', async () => {
    resetTwoFactorUi();
    $('token-secret-box').classList.add('hidden');
    modal.showModal();
    await Promise.all([loadTwoFactor(), loadTokens()]);
  });

  const fail = (err) => showStatus(toast, err.message, true);

  async function loadTwoFactor() {
    const s = await api('api/auth/2fa');
    $('twofa-state').textContent = s.enabled
      ? `On since ${s.enabled_at}. ${s.recovery_remaining} recovery codes left.`
      : 'Off. Sign-in needs only your password.';
    $('twofa-start').classList.toggle('hidden', s.enabled);
    $('twofa-manage').classList.toggle('hidden', !s.enabled);
  }

  function resetTwoFactorUi() {
    $('twofa-setup').classList.add('hidden');
    $('twofa-codes').classList.add('hidden');
    $('twofa-start-form').reset();
    $('twofa-enable-form').reset();
    $('twofa-manage-form').reset();
  }

  function showCodes(codes) {
    $('twofa-codes-list').textContent = codes.join('\n');
    $('twofa-codes').classList.remove('hidden');
  }

  $('twofa-start-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await api('api/auth/2fa/setup', {
        method: 'POST',
        body: JSON.stringify({ password: $('twofa-start-password').value }),
      });
      $('twofa-secret').textContent = data.secret.match(/.{1,4}/g).join(' ');
      $('twofa-uri').href = data.uri;
      $('twofa-setup').classList.remove('hidden');
      $('twofa-enable-code').focus();
    } catch (err) {
      fail(err);
    }
  });

  $('twofa-enable-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    try {
      const data = await api('api/auth/2fa/enable', {
        method: 'POST',
        body: JSON.stringify({ code: $('twofa-enable-code').value }),
      });
      resetTwoFactorUi();
      showCodes(data.recovery_codes);
      await loadTwoFactor();
      showStatus(toast, 'Two-factor login is on. Save your recovery codes.');
    } catch (err) {
      fail(err);
    }
  });

  async function manage(path, onDone) {
    try {
      const data = await api(path, {
        method: 'POST',
        body: JSON.stringify({ password: $('twofa-manage-password').value, code: $('twofa-manage-code').value }),
      });
      $('twofa-manage-form').reset();
      onDone(data);
      await loadTwoFactor();
    } catch (err) {
      fail(err);
    }
  }

  $('twofa-regenerate').addEventListener('click', () =>
    manage('api/auth/2fa/recovery', (d) => showCodes(d.recovery_codes)));
  $('twofa-disable').addEventListener('click', () =>
    manage('api/auth/2fa/disable', () => {
      $('twofa-codes').classList.add('hidden');
      showStatus(toast, 'Two-factor login is off');
    }));

  async function loadTokens() {
    const data = await api('api/tokens');
    const tbody = $('tokens-tbody');
    tbody.innerHTML = '';
    if (data.tokens.length === 0) {
      const tr = document.createElement('tr');
      const td = document.createElement('td');
      td.colSpan = 5;
      td.className = 'muted';
      td.textContent = 'No tokens yet.';
      tr.appendChild(td);
      tbody.appendChild(tr);
    }
    data.tokens.forEach((t) => {
      const tr = document.createElement('tr');
      const cells = [
        t.name,
        `${t.hint}…`,
        t.scopes.join(', '),
        t.expired ? 'Expired' : t.last_used_at ? `Used ${t.last_used_at}` : 'Never used',
      ];
      cells.forEach((text) => {
        const td = document.createElement('td');
        td.textContent = text;
        tr.appendChild(td);
      });
      const last = document.createElement('td');
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--ghost btn--sm';
      btn.textContent = 'Revoke';
      btn.addEventListener('click', async () => {
        try {
          await api(`api/tokens/${t.id}`, { method: 'DELETE' });
          await loadTokens();
        } catch (err) {
          fail(err);
        }
      });
      last.appendChild(btn);
      tr.appendChild(last);
      tbody.appendChild(tr);
    });
  }

  $('token-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const scopes = [...document.querySelectorAll('#token-form input[name="scope"]:checked')].map((i) => i.value);
    const days = $('token-days').value;
    try {
      const data = await api('api/tokens', {
        method: 'POST',
        body: JSON.stringify({ name: $('token-name').value, scopes, expires_in_days: days === '' ? null : Number(days) }),
      });
      $('token-secret').textContent = data.secret;
      $('token-secret-box').classList.remove('hidden');
      $('token-form').reset();
      await loadTokens();
    } catch (err) {
      fail(err);
    }
  });
}
