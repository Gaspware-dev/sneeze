import { api } from './api.js';
import { bindCodeTextarea, codeMode, richTextEditor } from './editors.js';

export function defaultData(schema) {
  const data = {};
  for (const field of schema?.fields || []) {
    if (!field.name) continue;
    if (field.type === 'number') data[field.name] = field.name === 'height' ? 48 : 0;
    else data[field.name] = '';
  }
  return data;
}

/**
 * The field the person last edited in the Write tab and what is selected in it. Plugins read it through
 * sneeze.studio.getSelection() and change it with replaceSelection().
 */
let activeField = null;

function trackField(name, type, el, editor, host = null) {
  const state = { name, type, el, editor, host, start: 0, end: 0 };
  const remember = () => {
    activeField = state;
    if (el) {
      state.start = el.selectionStart ?? 0;
      state.end = el.selectionEnd ?? state.start;
    }
  };
  if (el) {
    ['focus', 'select', 'keyup', 'mouseup', 'input', 'blur'].forEach((evt) => el.addEventListener(evt, remember));
  }
  if (editor) {
    // Any rich text provider: offsets index editor.getText().
    editor.onSelection((range) => {
      if (!range) return;
      activeField = state;
      state.start = range.start;
      state.end = range.end;
    });
  }
  return state;
}

function fieldConnected(f) {
  return (f.el || f.host)?.isConnected === true;
}

export function activeFieldSelection() {
  const f = activeField;
  if (!f || !f.name) return null;
  if (!fieldConnected(f)) return null;
  const value = f.el ? f.el.value : f.editor.getText();
  return {
    field: f.name,
    type: f.type,
    start: f.start,
    end: f.end,
    text: value.slice(f.start, f.end),
    value: f.el ? value : f.editor.getHtml(),
  };
}

/** Replace the remembered selection, or the whole text when nothing is selected. Returns false when no field is active. */
export function replaceActiveSelection(text) {
  const f = activeField;
  if (!f || !fieldConnected(f)) return false;
  const insert = String(text ?? '');
  const whole = f.start === f.end;
  if (f.el) {
    f.el.focus();
    f.el.setSelectionRange(whole ? 0 : f.start, whole ? f.el.value.length : f.end);
    f.el.setRangeText(insert, whole ? 0 : f.start, whole ? f.el.value.length : f.end, 'end');
    f.el.dispatchEvent(new Event('input', { bubbles: true }));
    return true;
  }
  const length = f.editor.getText().length;
  f.editor.replaceText(whole ? 0 : f.start, whole ? length : f.end, insert);
  return true;
}

function actionButtons(wrap, label, field, data, helpers) {
  const actions = (helpers?.fieldActions || []).filter((a) => !a.types?.length || a.types.includes(field.type || 'text'));
  if (!actions.length) return;
  const bar = document.createElement('span');
  bar.className = 'field-actions';
  for (const action of actions) {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn--ghost btn--sm field-actions__btn';
    btn.dataset.fieldAction = `${action.plugin_id}:${action.id}`;
    btn.textContent = action.icon ? `${action.icon} ${action.label}` : action.label;
    btn.title = action.label;
    // Keep the text selection: a mousedown on a button would blur the field first.
    btn.addEventListener('mousedown', (e) => e.preventDefault());
    btn.addEventListener('click', () => helpers.runFieldAction?.(action, field, btn));
    bar.appendChild(btn);
  }
  label.appendChild(bar);
}

/** Select options as {value, label}: plain strings and {value, label} pairs both work. */
export function normalizeOptions(options) {
  return (Array.isArray(options) ? options : []).map((opt) => (
    opt && typeof opt === 'object'
      ? { value: String(opt.value ?? ''), label: String(opt.label ?? opt.value ?? '') }
      : { value: String(opt ?? ''), label: String(opt ?? '') }
  ));
}

function fillSelect(el, options, value) {
  el.innerHTML = '';
  let found = false;
  for (const opt of options) {
    const o = document.createElement('option');
    o.value = opt.value;
    o.textContent = opt.label;
    if (opt.value === String(value)) {
      o.selected = true;
      found = true;
    }
    el.appendChild(o);
  }
  if (value !== '' && value != null && !found) {
    // The stored value is not in the list any more (a deleted record): keep it visible instead of silently changing it.
    const o = document.createElement('option');
    o.value = String(value);
    o.textContent = `${value} (not found)`;
    o.selected = true;
    el.appendChild(o);
  }
}

/** Select whose options come from a plugin route (GET api/plugin/<id>/<path> returning [{value, label}]). */
function routeSelect(el, field, pluginId, value, wrap) {
  const note = document.createElement('p');
  note.className = 'muted field-note';
  note.setAttribute('role', 'status');
  wrap.appendChild(note);
  const load = async () => {
    el.disabled = true;
    note.textContent = 'Loading options…';
    fillSelect(el, [{ value: String(value ?? ''), label: value ? String(value) : 'Loading…' }], value);
    try {
      const list = await api(`api/plugin/${encodeURIComponent(pluginId)}/${String(field.options_route).replace(/^\/+/, '')}`);
      const rows = Array.isArray(list) ? list : list?.options;
      if (!Array.isArray(rows)) throw new Error('Unexpected answer');
      const options = normalizeOptions(rows);
      fillSelect(el, [{ value: '', label: '' }, ...options], value);
      note.textContent = options.length ? '' : 'Nothing to choose from yet.';
      el.disabled = false;
    } catch (error) {
      note.textContent = '';
      const message = document.createElement('span');
      message.textContent = `Could not load the options${error?.message ? ` (${error.message})` : ''}. `;
      const retry = document.createElement('button');
      retry.type = 'button';
      retry.className = 'btn btn--ghost btn--sm';
      retry.textContent = 'Try again';
      retry.addEventListener('click', load);
      note.append(message, retry);
      // The saved value stays selectable, so a failing route never clears the field.
      el.disabled = false;
    }
  };
  load();
}

export function renderFields(container, schema, data, onChange, helpers) {
  activeField = null;
  container.innerHTML = '';
  const fields = schema?.fields || [];
  if (!fields.length) {
    container.innerHTML = '<p class="muted">This block has no fields. Use the Code tab or add child blocks.</p>';
    return;
  }

  let more = null;
  for (const field of fields) {
    // hidden: stored in the block data, set by a plugin panel with sneeze.studio.setField(); never drawn.
    if (field.hidden) continue;
    const wrap = document.createElement('div');
    wrap.className = 'contact-form__field';
    const label = document.createElement('label');
    label.textContent = field.label || field.name;
    wrap.appendChild(label);
    actionButtons(wrap, label, field, data, helpers);

    const value = data[field.name] ?? '';
    const type = field.type || 'text';

    if (type === 'textarea' || type === 'richtext') {
      const host = document.createElement('div');
      wrap.appendChild(host);
      const editor = richTextEditor(host, {
        html: value,
        rows: type === 'richtext' ? 8 : 4,
        onChange: (html) => onChange(field.name, html),
        pickImage: helpers?.pickMedia,
      });
      // The plain-text fallback is a textarea: track it like any other.
      trackField(field.name, type, editor.kind === 'textarea' ? editor.native : null, editor.kind === 'textarea' ? null : editor, host);
    } else if (type === 'select') {
      const el = document.createElement('select');
      el.addEventListener('change', () => onChange(field.name, el.value));
      wrap.appendChild(el);
      const pluginId = field.plugin || schema?.plugin || '';
      if (field.options_route && pluginId) {
        routeSelect(el, field, pluginId, value, wrap);
      } else {
        fillSelect(el, normalizeOptions(field.options), value);
      }
    } else if (type === 'image') {
      const row = document.createElement('div');
      row.className = 'image-field';
      const el = document.createElement('input');
      el.type = 'url';
      el.value = value;
      el.placeholder = 'uploads/…';
      el.addEventListener('input', () => onChange(field.name, el.value));
      trackField(field.name, type, el, null);
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--ghost btn--sm';
      btn.textContent = 'Library';
      btn.addEventListener('click', () => helpers.pickMedia((url) => {
        el.value = url;
        onChange(field.name, url);
      }));
      row.appendChild(el);
      row.appendChild(btn);
      if (helpers.uploadMedia) {
        // Drop a file on the field to upload it and use it.
        row.addEventListener('dragover', (e) => {
          if (!Array.from(e.dataTransfer?.types || []).includes('Files')) return;
          e.preventDefault();
          row.classList.add('is-dropping');
        });
        row.addEventListener('dragleave', () => row.classList.remove('is-dropping'));
        row.addEventListener('drop', async (e) => {
          if (!e.dataTransfer?.files?.length) return;
          e.preventDefault();
          e.stopPropagation();
          row.classList.remove('is-dropping');
          const [file] = Array.from(e.dataTransfer.files).filter((f) => String(f.type).startsWith('image/'));
          const item = file ? (await helpers.uploadMedia([file]))[0] : null;
          const url = item?.path || item?.url;
          if (!url) return;
          el.value = url;
          onChange(field.name, url);
        });
      }
      wrap.appendChild(row);
    } else if (type === 'number') {
      const el = document.createElement('input');
      el.type = 'number';
      el.value = value;
      el.addEventListener('input', () => onChange(field.name, el.value === '' ? 0 : Number(el.value)));
      wrap.appendChild(el);
    } else if (type === 'code') {
      const el = document.createElement('textarea');
      el.rows = 10;
      el.className = 'code-textarea';
      el.spellcheck = false;
      el.value = value;
      el.addEventListener('input', () => onChange(field.name, el.value));
      wrap.appendChild(el);
      bindCodeTextarea(el, codeMode(field.mode));
    } else {
      const el = document.createElement('input');
      el.type = type === 'url' ? 'url' : type === 'date' ? 'date' : 'text';
      el.value = value;
      el.addEventListener('input', () => onChange(field.name, el.value));
      wrap.appendChild(el);
      trackField(field.name, type, el, null);
    }

    // Long forms: unused fields past the sixth wait behind "More options" so the first ones stay in view.
    const index = fields.indexOf(field);
    if (index >= 6 && fields.length > 8 && (data[field.name] ?? '') === '') {
      if (!more) {
        more = document.createElement('details');
        more.className = 'acc fields-more';
        more.appendChild(Object.assign(document.createElement('summary'), { textContent: 'More options' }));
        container.appendChild(more);
      }
      more.appendChild(wrap);
    } else {
      container.appendChild(wrap);
    }
  }
}

export function unflattenTokens(flat) {
  const out = {};
  for (const [path, value] of Object.entries(flat)) {
    const parts = path.split('.');
    let cur = out;
    parts.forEach((part, i) => {
      if (i === parts.length - 1) {
        cur[part] = value;
      } else {
        cur[part] = cur[part] && typeof cur[part] === 'object' ? cur[part] : {};
        cur = cur[part];
      }
    });
  }
  return out;
}

export function flattenTokens(obj, prefix = '', acc = {}) {
  for (const [key, value] of Object.entries(obj || {})) {
    const path = prefix ? `${prefix}.${key}` : key;
    if (value && typeof value === 'object' && !Array.isArray(value)) {
      flattenTokens(value, path, acc);
    } else {
      acc[path] = value ?? '';
    }
  }
  return acc;
}
