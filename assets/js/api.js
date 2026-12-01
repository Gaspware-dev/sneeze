import { toast } from './toasts.js';

const moduleUrl = new URL(import.meta.url);
const assetBase = moduleUrl.pathname.replace(/\/js\/[^/]+$/, '');
const appRoot = assetBase.replace(/\/assets$/, '');

// "index.php/" when the server cannot rewrite URLs (no mod_rewrite), else "".
const routePrefix = document.querySelector('meta[name="sneeze-route"]')?.content || '';

/** URL of a route index.php answers: api/..., login, plugin-assets/... */
export function apiUrl(path) {
  const clean = path.replace(/^\//, '');
  return clean === '' ? `${appRoot}/` : `${appRoot}/${routePrefix}${clean}`;
}

/** URL of a plain file relative to the studio folder, e.g. "../index.html" for the live site. */
export function appUrl(path) {
  return `${appRoot}/${path.replace(/^\//, '')}`;
}

let csrf = '';

export function setCsrf(token) {
  csrf = token || '';
}

export async function api(path, options = {}) {
  const headers = { ...(options.headers || {}) };
  if (options.body && !(options.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  if (csrf && options.method && options.method !== 'GET') {
    headers['X-CSRF-Token'] = csrf;
  }

  const res = await fetch(apiUrl(path), { ...options, headers });
  const contentType = res.headers.get('Content-Type') || '';

  if (contentType.includes('application/json')) {
    const data = await res.json();
    if (!res.ok) {
      const error = new Error(data.error || `Request failed (${res.status})`);
      error.status = res.status;
      error.data = data;
      throw error;
    }
    return data;
  }

  if (!res.ok) {
    throw new Error(`Request failed (${res.status})`);
  }
  return res.text();
}

export async function stream(path, options = {}, onEvent) {
  const headers = { Accept: 'text/event-stream', ...(options.headers || {}) };
  if (options.body && !(options.body instanceof FormData)) {
    headers['Content-Type'] = 'application/json';
  }
  if (csrf && options.method && options.method !== 'GET') {
    headers['X-CSRF-Token'] = csrf;
  }

  const res = await fetch(apiUrl(path), { ...options, headers });
  if (!res.ok || !res.body) {
    const text = res.body ? await res.text() : '';
    let message = `Request failed (${res.status})`;
    try {
      const data = JSON.parse(text);
      if (data.error) message = data.error;
    } catch {
      if (text) message = text;
    }
    throw new Error(message);
  }

  const reader = res.body.getReader();
  const decoder = new TextDecoder();
  let buffer = '';
  const events = [];
  const take = (raw) => {
    const dataLines = raw.split('\n')
      .filter((line) => line.startsWith('data:'))
      .map((line) => line.slice(5).replace(/^ /, ''));
    if (!dataLines.length) return;
    const payload = dataLines.join('\n');
    let event = payload;
    try {
      event = JSON.parse(payload);
    } catch {
      event = payload;
    }
    events.push(event);
    if (typeof onEvent === 'function') onEvent(event);
  };

  while (true) {
    const { value, done } = await reader.read();
    if (done) break;
    buffer += decoder.decode(value, { stream: true });
    buffer = buffer.replace(/\r\n/g, '\n');
    let split = buffer.indexOf('\n\n');
    while (split !== -1) {
      take(buffer.slice(0, split));
      buffer = buffer.slice(split + 2);
      split = buffer.indexOf('\n\n');
    }
  }
  if (buffer.trim()) take(buffer);
  return events;
}

export function showStatus(el, message, isError = false) {
  if (!el) return;
  // The studio's global status element is the toast stack (toasts.js).
  if (el.id === 'global-status') {
    toast(message, { error: isError });
    return;
  }
  el.textContent = message;
  el.classList.remove('hidden', 'contact-form__status--error');
  if (isError) el.classList.add('contact-form__status--error');
}

export function hideStatus(el) {
  el?.classList.add('hidden');
}

/**
 * POST a FormData body and report upload progress. fetch cannot do the second part.
 * Resolves with the parsed JSON, rejects with an Error that carries status and data.
 * onProgress receives a fraction from 0 to 1. Abort with the signal.
 */
export function upload(path, body, { onProgress, signal } = {}) {
  return new Promise((resolve, reject) => {
    const xhr = new XMLHttpRequest();
    xhr.open('POST', apiUrl(path));
    if (csrf) xhr.setRequestHeader('X-CSRF-Token', csrf);
    xhr.setRequestHeader('Accept', 'application/json');
    xhr.upload.onprogress = (event) => {
      if (event.lengthComputable) onProgress?.(event.loaded / event.total);
    };
    xhr.onload = () => {
      let data = null;
      try {
        data = JSON.parse(xhr.responseText);
      } catch {
        data = null;
      }
      if (xhr.status >= 200 && xhr.status < 300 && data) {
        onProgress?.(1);
        resolve(data);
        return;
      }
      const error = new Error(data?.error || `Upload failed (${xhr.status})`);
      error.status = xhr.status;
      error.data = data;
      reject(error);
    };
    xhr.onerror = () => reject(new Error('Upload failed. Check the connection.'));
    xhr.onabort = () => reject(new DOMException('Upload cancelled', 'AbortError'));
    if (signal) {
      if (signal.aborted) {
        reject(new DOMException('Upload cancelled', 'AbortError'));
        return;
      }
      signal.addEventListener('abort', () => xhr.abort(), { once: true });
    }
    xhr.send(body);
  });
}
