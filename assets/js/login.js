import { api, apiUrl, setCsrf, showStatus } from './api.js';

const form = document.getElementById('login-form');
const codeForm = document.getElementById('code-form');
const statusEl = document.getElementById('login-status');

function done(data) {
  setCsrf(data.csrf);
  window.location.href = apiUrl('');
}

form.addEventListener('submit', async (e) => {
  e.preventDefault();
  statusEl.classList.add('hidden');
  try {
    const data = await api('api/auth/login', {
      method: 'POST',
      body: JSON.stringify({
        username: document.getElementById('username').value,
        password: document.getElementById('password').value,
      }),
    });
    if (data.two_factor) {
      form.classList.add('hidden');
      codeForm.classList.remove('hidden');
      document.getElementById('code').focus();
      return;
    }
    done(data);
  } catch (err) {
    showStatus(statusEl, err.message, true);
  }
});

codeForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  statusEl.classList.add('hidden');
  try {
    done(await api('api/auth/login/2fa', {
      method: 'POST',
      body: JSON.stringify({ code: document.getElementById('code').value }),
    }));
  } catch (err) {
    showStatus(statusEl, err.message, true);
    if (/sign in again|password first/i.test(err.message)) {
      codeForm.classList.add('hidden');
      form.classList.remove('hidden');
    }
  }
});
