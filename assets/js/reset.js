import { api, showStatus } from './api.js';

const statusEl = document.getElementById('reset-status');
const requestForm = document.getElementById('request-form');
const newForm = document.getElementById('new-form');
const token = new URLSearchParams(window.location.search).get('token') || '';

function show(message, isError = false) {
  statusEl.classList.remove('hidden');
  showStatus(statusEl, message, isError);
}

requestForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  try {
    await api('api/auth/reset/request', {
      method: 'POST',
      body: JSON.stringify({ identifier: document.getElementById('identifier').value }),
    });
    requestForm.classList.add('hidden');
    show('If that account has an email address, a reset link is on its way. It works once, for one hour. No email? Ask an admin for a link.');
  } catch (err) {
    show(err.message, true);
  }
});

newForm.addEventListener('submit', async (e) => {
  e.preventDefault();
  const next = document.getElementById('reset-new').value;
  if (next !== document.getElementById('reset-confirm').value) {
    show('The passwords do not match', true);
    return;
  }
  try {
    await api('api/auth/reset/confirm', { method: 'POST', body: JSON.stringify({ token, password: next }) });
    newForm.classList.add('hidden');
    show('Password changed. You can sign in now.');
    document.getElementById('back-to-login').textContent = 'Sign in';
  } catch (err) {
    show(err.message, true);
  }
});

if (token) {
  requestForm.classList.add('hidden');
  try {
    const check = await api('api/auth/reset/check', { method: 'POST', body: JSON.stringify({ token }) });
    if (check.valid) {
      document.getElementById('reset-username').textContent = check.username;
      newForm.classList.remove('hidden');
    } else {
      requestForm.classList.remove('hidden');
      show('This link has expired or was already used. Ask for a new one below.', true);
    }
  } catch (err) {
    requestForm.classList.remove('hidden');
    show(err.message, true);
  }
}
