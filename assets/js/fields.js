import { bindCodeTextarea, codeMode, createQuillEditor } from './editors.js';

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

function trackField(name, type, el, quill) {
  const state = { name, type, el, quill, start: 0, end: 0 };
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
  if (quill) {
    quill.on('selection-change', (range) => {
      if (!range) return;
      activeField = state;
      state.start = range.index;
      state.end = range.index + range.length;
    });
  }
  return state;
}

export function activeFieldSelection() {
  const f = activeField;
  if (!f || !f.name) return null;
  const connected = f.el ? f.el.isConnected : f.quill?.root?.isConnected;
  if (!connected) return null;
  const value = f.el ? f.el.value : f.quill.getText().replace(/\n$/, '');
  return {
    field: f.name,
    type: f.type,
    start: f.start,
    end: f.end,
    text: value.slice(f.start, f.end),
    value: f.el ? value : (f.quill.root.innerHTML === '<p><br></p>' ? '' : f.quill.root.innerHTML),
  };
}

/** Replace the remembered selection, or the whole text when nothing is selected. Returns false when no field is active. */
export function replaceActiveSelection(text) {
  const f = activeField;
  if (!f || !(f.el?.isConnected || f.quill?.root?.isConnected)) return false;
  const insert = String(text ?? '');
  if (f.el) {
    const whole = f.start === f.end;
    f.el.focus();
    f.el.setSelectionRange(whole ? 0 : f.start, whole ? f.el.value.length : f.end);
    f.el.setRangeText(insert, whole ? 0 : f.start, whole ? f.el.value.length : f.end, 'end');
    f.el.dispatchEvent(new Event('input', { bubbles: true }));
    return true;
  }
  const q = f.quill;
  const length = q.getLength();
  const whole = f.start === f.end;
  const index = whole ? 0 : f.start;
  const span = whole ? Math.max(length - 1, 0) : f.end - f.start;
  q.deleteText(index, span, 'user');
  q.insertText(index, insert, 'user');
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
    const wrap = document.createElement('div');
    wrap.className = 'contact-form__field';
    const label = document.createElement('label');
    label.textContent = field.label || field.name;
    wrap.appendChild(label);
    actionButtons(wrap, label, field, data, helpers);

    const value = data[field.name] ?? '';
    const type = field.type || 'text';

    if (type === 'textarea' || type === 'richtext') {
      const quill = createQuillEditor(value, (html) => onChange(field.name, html), helpers?.pickMedia);
      if (quill) {
        wrap.appendChild(quill);
        trackField(field.name, type, null, quill._quill);
      } else {
        const el = document.createElement('textarea');
        el.rows = type === 'richtext' ? 8 : 4;
        el.value = value;
        el.addEventListener('input', () => onChange(field.name, el.value));
        wrap.appendChild(el);
        trackField(field.name, type, el, null);
      }
    } else if (type === 'select') {
      const el = document.createElement('select');
      for (const opt of field.options || []) {
        const o = document.createElement('option');
        o.value = opt;
        o.textContent = opt;
        if (String(opt) === String(value)) o.selected = true;
        el.appendChild(o);
      }
      el.addEventListener('change', () => onChange(field.name, el.value));
      wrap.appendChild(el);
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
