let enabled = true;

const CODE_MODES = {
  html: 'htmlmixed',
  css: 'css',
  js: { name: 'javascript', typescript: true },
};

export function setVisualEditors(on) {
  enabled = on !== false;
}

export function visualEditorsEnabled() {
  return enabled;
}

export function normalizeQuillHtml(html) {
  const trimmed = String(html || '').trim();
  const compact = trimmed.replace(/\s+/g, ' ');
  if (compact === '' || compact === '<p></p>' || compact === '<p><br></p>' || compact === '<p><br/></p>') {
    return '';
  }
  return trimmed;
}

function readQuillHtml(quill) {
  if (typeof quill.getSemanticHTML === 'function') {
    return quill.getSemanticHTML();
  }
  return quill.root?.innerHTML || '';
}

export function codeMode(mode) {
  const key = String(mode || 'html').toLowerCase();
  if (key === 'css') return 'css';
  if (key === 'js' || key === 'javascript' || key === 'ts' || key === 'typescript') return 'js';
  return 'html';
}

export function mountCodeEditor(textarea, mode) {
  if (!textarea) return null;
  if (!enabled || typeof window.CodeMirror !== 'function') {
    unmountCodeEditor(textarea);
    return null;
  }
  const resolved = codeMode(mode);
  if (textarea._sneezeCm && textarea.dataset.codeMode === resolved) {
    if (textarea._sneezeCm.getValue() !== textarea.value) {
      textarea._sneezeCm.setValue(textarea.value);
    }
    return textarea._sneezeCm;
  }
  unmountCodeEditor(textarea);
  textarea.dataset.codeMode = resolved;
  textarea.classList.add('is-editor-source');
  const host = document.createElement('div');
  host.className = 'codemirror-wrap codemirror-wrap--compact';
  textarea.insertAdjacentElement('afterend', host);
  const cm = window.CodeMirror(host, {
    value: textarea.value,
    mode: CODE_MODES[resolved],
    lineNumbers: true,
    lineWrapping: true,
  });
  cm.on('change', (instance, change) => {
    if (change.origin === 'setValue') return;
    textarea.value = instance.getValue();
    textarea.dispatchEvent(new Event('input', { bubbles: true }));
  });
  textarea._sneezeCm = cm;
  textarea._sneezeCmHost = host;
  return cm;
}

export function unmountCodeEditor(textarea) {
  if (!textarea) return;
  if (textarea._sneezeCm) {
    textarea.value = textarea._sneezeCm.getValue();
  }
  textarea._sneezeCmHost?.remove();
  textarea._sneezeCm = null;
  textarea._sneezeCmHost = null;
  delete textarea.dataset.codeMode;
  textarea.classList.remove('is-editor-source');
}

export function setCodeValue(textarea, value) {
  if (!textarea) return;
  const next = value == null ? '' : String(value);
  textarea.value = next;
  const cm = textarea._sneezeCm;
  if (cm && cm.getValue() !== next) {
    cm.setValue(next);
  }
}

export function refreshCodeEditor(textarea) {
  const cm = textarea?._sneezeCm;
  if (!cm) return;
  cm.refresh();
}

export function bindCodeTextarea(textarea, mode) {
  if (!textarea) return;
  if (enabled) mountCodeEditor(textarea, mode);
  else unmountCodeEditor(textarea);
}

// ---- Factories for plugins (sneeze.editors) -----------------------------------------------
// Plugins used to read window.Quill and window.CodeMirror themselves. These wrap the same libraries,
// honour the "Visual editors" setting, and fall back to a plain text box when the libraries are off or
// not loaded, so a plugin script works either way and never depends on the studio page's globals.

// ---- Rich text providers ------------------------------------------------------------------
// The studio mounts every rich text field (inspector fields, plugin editors) through richTextEditor().
// Quill is the built-in provider. A plugin can add another one (Tiptap, for example) with
// registerEditorProvider(); the "Rich text editor" setting (config.rich_editor) picks which one is used.
//
// A provider is {id, label, mount(el, ctx), registerFormat?(name, definition), available?()}.
// mount() returns an adapter, the one contract the studio relies on:
//   kind          string, the provider id (or "textarea")
//   getHtml()     the stored HTML ("" for an empty document)
//   setHtml(html) replace the content without firing onChange
//   getText()     the plain text, blocks separated by newlines, no trailing newline
//   getSelection()  {start, end} as offsets into getText(), or null when the editor has no selection
//   replaceText(start, end, text)  replace that range of getText() with plain text (start == end inserts)
//   onSelection(fn)  fn({start, end} | null) on every selection change; returns an unsubscribe function
//   focus(), destroy()
//   native        the provider's own object (a Quill, a Tiptap Editor); null for the textarea
// ctx is {html, placeholder, toolbar, formats, definitions, onChange(html), pickImage(callback), rows}.

const providers = new Map();
let activeProviderId = 'quill';
const providerListeners = new Set();

/** Format definitions plugins registered, by provider id: Map<providerId, Map<name, definition>>. */
const formatDefs = new Map();

const BASE_FORMATS = ['header', 'bold', 'italic', 'underline', 'strike', 'link', 'blockquote', 'list', 'image', 'code', 'code-block', 'indent'];

const DEFAULT_TOOLBAR = [
  [{ header: [2, 3, false] }],
  ['bold', 'italic'],
  [{ list: 'ordered' }, { list: 'bullet' }],
  ['link', 'blockquote', 'image'],
];

const PROVIDER_ID = /^[a-z][a-z0-9-]{1,30}$/;

/** Which rich text provider the studio uses (config.rich_editor). Unknown ids fall back to Quill when mounting. */
export function setRichEditor(id) {
  const next = PROVIDER_ID.test(String(id || '')) ? String(id) : 'quill';
  if (next === activeProviderId) return;
  activeProviderId = next;
  providerListeners.forEach((fn) => fn());
}

export function richEditorId() {
  return activeProviderId;
}

/** Call fn when providers are added or the chosen one changes. Returns an unsubscribe function. */
export function onRichEditorsChange(fn) {
  providerListeners.add(fn);
  return () => providerListeners.delete(fn);
}

/** The providers that can mount now: [{id, label}], Quill first. */
export function richEditorProviders() {
  const list = [];
  for (const p of providers.values()) {
    let ok = true;
    try {
      ok = typeof p.available === 'function' ? p.available() !== false : true;
    } catch {
      ok = false;
    }
    if (ok) list.push({ id: p.id, label: p.label });
  }
  return list;
}

/**
 * Add a rich text editor. provider: {id, label, mount(el, ctx), registerFormat?(name, definition), available?()}.
 * id is lowercase letters, digits and dashes (2 to 31 characters); "quill" is taken. Formats registered earlier
 * for this id are handed to registerFormat() straight away. Returns false when the provider is refused.
 */
export function registerEditorProvider(provider) {
  if (!provider || typeof provider.mount !== 'function') return false;
  const id = String(provider.id || '');
  if (!PROVIDER_ID.test(id) || id === 'quill') return false;
  const entry = { id, label: String(provider.label || id), mount: provider.mount, registerFormat: provider.registerFormat, available: provider.available };
  providers.set(id, entry);
  if (typeof entry.registerFormat === 'function') {
    for (const [name, definition] of formatDefs.get(id) || []) {
      try {
        entry.registerFormat(name, definition);
      } catch (error) {
        console.error(error);
      }
    }
  }
  providerListeners.forEach((fn) => fn());
  return true;
}

/**
 * Register a custom format for rich text editors, for example a callout or a footnote.
 * `definition` is whatever the provider needs: for Quill (the default provider) a blot class, whose own blotName
 * is used when `name` is empty; for another provider whatever its registerFormat() takes (a Tiptap extension).
 * The name is lowercase letters, digits and dashes (2 to 31 characters). Returns false when it is refused or the
 * provider is not loaded (a Quill blot with no Quill loaded); a format for a provider that is not registered yet
 * is kept and handed over when the provider arrives.
 */
export function registerEditorFormat(name, definition, providerId = 'quill') {
  const target = String(providerId || 'quill');
  const key = String(name || definition?.blotName || '').trim();
  if (!/^[a-z][a-z0-9-]{1,30}$/.test(key) || !PROVIDER_ID.test(target)) return false;
  if (target === 'quill' && (typeof window.Quill !== 'function' || typeof definition !== 'function')) return false;
  if (definition == null) return false;
  const provider = providers.get(target);
  if (provider && typeof provider.registerFormat === 'function') {
    try {
      if (provider.registerFormat(key, definition) === false) return false;
    } catch (error) {
      console.error(error);
      return false;
    }
  }
  if (!formatDefs.has(target)) formatDefs.set(target, new Map());
  formatDefs.get(target).set(key, definition);
  return true;
}

/** Drop the providers plugins added (a plugin was disabled or the studio re-reads its plugins). Quill stays. */
export function resetEditorProviders() {
  let changed = false;
  for (const id of [...providers.keys()]) {
    if (id !== 'quill') {
      providers.delete(id);
      formatDefs.delete(id);
      changed = true;
    }
  }
  if (changed) providerListeners.forEach((fn) => fn());
}

export function editorsAvailable() {
  return {
    visual: enabled,
    quill: typeof window.Quill === 'function',
    code: typeof window.CodeMirror === 'function',
    rich: activeProviderId,
    providers: richEditorProviders().map((p) => p.id),
  };
}

function quillAdapter(quill, extras = {}) {
  const text = () => quill.getText().replace(/\n$/, '');
  return {
    kind: 'quill',
    native: quill,
    quill,
    getHtml: () => normalizeQuillHtml(readQuillHtml(quill)),
    setHtml: extras.setHtml,
    getText: text,
    getSelection() {
      const range = quill.getSelection();
      return range ? { start: range.index, end: range.index + range.length } : null;
    },
    replaceText(start, end, value) {
      const span = Math.max(end - start, 0);
      if (span) quill.deleteText(start, span, 'user');
      if (value) quill.insertText(start, String(value), 'user');
    },
    onSelection(fn) {
      const handler = (range) => fn(range ? { start: range.index, end: range.index + range.length } : null);
      quill.on('selection-change', handler);
      return () => quill.off('selection-change', handler);
    },
    focus: () => quill.focus(),
    destroy: extras.destroy,
  };
}

function mountQuill(el, ctx) {
  const box = document.createElement('div');
  box.className = 'quill-field';
  const host = document.createElement('div');
  box.appendChild(host);
  el.appendChild(box);
  const quill = new window.Quill(host, {
    theme: 'snow',
    placeholder: ctx.placeholder,
    formats: ctx.formats,
    modules: {
      toolbar: {
        container: ctx.toolbar,
        handlers: {
          image() {
            if (typeof ctx.pickImage !== 'function') return;
            const range = quill.getSelection(true);
            ctx.pickImage((url) => {
              if (!url) return;
              quill.insertEmbed(range ? range.index : Math.max(quill.getLength() - 1, 0), 'image', url, 'user');
            });
          },
        },
      },
    },
  });
  let ready = false;
  quill.on('text-change', () => {
    if (ready) ctx.onChange(normalizeQuillHtml(readQuillHtml(quill)));
  });
  if (ctx.html) quill.clipboard.dangerouslyPasteHTML(String(ctx.html));
  ready = true;
  return quillAdapter(quill, {
    setHtml(html) {
      ready = false;
      quill.clipboard.dangerouslyPasteHTML(String(html || ''));
      ready = true;
    },
    destroy: () => el.replaceChildren(),
  });
}

providers.set('quill', {
  id: 'quill',
  label: 'Quill (built in)',
  mount: mountQuill,
  available: () => typeof window.Quill === 'function',
  registerFormat(name, blot) {
    if (typeof window.Quill !== 'function' || typeof blot !== 'function') return false;
    window.Quill.register(blot, true);
    return true;
  },
});

function mountTextarea(el, ctx) {
  const area = document.createElement('textarea');
  area.className = 'quill-fallback';
  area.rows = ctx.rows;
  area.spellcheck = true;
  area.value = String(ctx.html || '');
  area.addEventListener('input', () => ctx.onChange(area.value));
  el.appendChild(area);
  const listeners = new Set();
  const range = () => ({ start: area.selectionStart ?? 0, end: area.selectionEnd ?? area.selectionStart ?? 0 });
  const fire = () => listeners.forEach((fn) => fn(range()));
  ['focus', 'select', 'keyup', 'mouseup', 'input'].forEach((evt) => area.addEventListener(evt, fire));
  return {
    kind: 'textarea',
    native: area,
    quill: null,
    el: area,
    getHtml: () => area.value,
    setHtml(html) {
      area.value = String(html || '');
    },
    getText: () => area.value,
    getSelection: () => (document.activeElement === area || area.selectionStart !== area.selectionEnd ? range() : null),
    replaceText(start, end, value) {
      area.focus();
      area.setRangeText(String(value ?? ''), start, end, 'end');
      area.dispatchEvent(new Event('input', { bubbles: true }));
    },
    onSelection(fn) {
      listeners.add(fn);
      return () => listeners.delete(fn);
    },
    focus: () => area.focus(),
    destroy() {
      el.replaceChildren();
    },
  };
}

function formatsFor(id, extra) {
  const defs = formatDefs.get(id);
  return { names: [...(defs ? defs.keys() : []), ...extra], definitions: defs ? Object.fromEntries(defs) : {} };
}

/**
 * Mount a rich text editor in `el` with the chosen provider (Quill by default, or one a plugin added).
 * options: html (initial value), formats (extra allowed formats), toolbar (a Quill toolbar array; other providers
 * may ignore it), placeholder, rows (textarea fallback), onChange(html), pickImage(callback) for the image button
 * (callback gets the chosen url), provider (an id; default is the "Rich text editor" setting).
 * Returns the adapter described above; `quill` is still there when the provider is Quill.
 * Falls back to Quill when the chosen provider is missing or throws, and to a plain HTML textarea when visual
 * editors are off or nothing can mount.
 */
export function richTextEditor(el, options = {}) {
  if (!el) throw new Error('richText needs an element');
  const onChange = typeof options.onChange === 'function' ? options.onChange : () => {};
  el.replaceChildren();
  const extra = Array.isArray(options.formats) ? options.formats.map(String) : [];
  const rows = Number(options.rows) > 0 ? Number(options.rows) : 12;
  const wanted = String(options.provider || activeProviderId);
  if (enabled) {
    const order = [...new Set([wanted, 'quill'])];
    for (const id of order) {
      const provider = providers.get(id);
      if (!provider) continue;
      try {
        if (typeof provider.available === 'function' && provider.available() === false) continue;
        const { names, definitions } = formatsFor(id, extra);
        const ctx = {
          html: options.html ? String(options.html) : '',
          placeholder: options.placeholder ? String(options.placeholder) : '',
          toolbar: Array.isArray(options.toolbar) ? options.toolbar : DEFAULT_TOOLBAR,
          formats: id === 'quill' ? [...BASE_FORMATS, ...names] : names,
          definitions,
          onChange,
          pickImage: typeof options.pickImage === 'function' ? options.pickImage : null,
          rows,
        };
        const adapter = provider.mount(el, ctx);
        if (adapter) return adapter;
      } catch (error) {
        console.error(error);
      }
      el.replaceChildren();
    }
  }
  return mountTextarea(el, { html: options.html, onChange, rows });
}

/**
 * Mount a code editor. `el` is a textarea (edited in place) or any other element (a textarea is made in it).
 * options: mode ("html", "css", "js"), value, onChange(value). Returns {getValue, setValue, focus, refresh, destroy, cm, kind}.
 */
export function codeEditor(el, options = {}) {
  if (!el) throw new Error('code needs an element');
  const onChange = typeof options.onChange === 'function' ? options.onChange : () => {};
  let area = el;
  let made = false;
  if (el.tagName !== 'TEXTAREA') {
    area = document.createElement('textarea');
    area.className = 'code-fallback';
    area.rows = 12;
    el.replaceChildren(area);
    made = true;
  }
  if (options.value != null) area.value = String(options.value);
  bindCodeTextarea(area, options.mode);
  area.addEventListener('input', () => onChange(area.value));
  return {
    kind: area._sneezeCm ? 'codemirror' : 'textarea',
    cm: area._sneezeCm || null,
    getValue: () => (area._sneezeCm ? area._sneezeCm.getValue() : area.value),
    setValue: (value) => setCodeValue(area, value),
    focus: () => (area._sneezeCm ? area._sneezeCm.focus() : area.focus()),
    refresh: () => refreshCodeEditor(area),
    destroy() {
      unmountCodeEditor(area);
      if (made) el.replaceChildren();
    },
  };
}
