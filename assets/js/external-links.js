import { api } from './api.js';

// Settings → Outbound links: check https links to other sites on demand and list the broken ones.

function $(id) {
  return document.getElementById(id);
}

function draw(data) {
  const list = $('external-links-list');
  list.innerHTML = '';
  data.broken.forEach((item) => {
    const li = document.createElement('li');
    const what = item.status > 0 ? `answers ${item.status}` : `does not answer (${item.error})`;
    li.textContent = `${item.url} ${what}. Used on: ${item.pages.map((p) => p.title).join(', ')}`;
    list.append(li);
  });
  const summary = $('external-links-summary');
  if (!data.checked) {
    summary.textContent = 'Not checked yet.';
    return;
  }
  const when = data.last_checked_at ? new Date(data.last_checked_at * 1000).toLocaleString() : '';
  summary.textContent = `${data.checked} link${data.checked === 1 ? '' : 's'} checked${when ? `, last at ${when}` : ''}. ${data.broken.length ? `${data.broken.length} broken.` : 'None are broken.'}`;
}

export async function loadExternalLinks() {
  if (!$('external-links')) return;
  draw(await api('api/external-links'));
}

export function bindExternalLinks() {
  const button = $('btn-external-links');
  if (!button) return;
  button.addEventListener('click', async () => {
    button.disabled = true;
    const summary = $('external-links-summary');
    try {
      for (let guard = 0; guard < 100; guard += 1) {
        const data = await api('api/external-links', { method: 'POST', body: '{}' });
        draw(data);
        const p = data.progress;
        if (!p || p.remaining === 0) break;
        summary.textContent = `Checked ${p.total - p.remaining} of ${p.total}…`;
      }
    } catch (err) {
      summary.textContent = err.message;
    } finally {
      button.disabled = false;
    }
  });
}
