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

export function createQuillEditor(html, onChange, pickImage) {
  if (!enabled || typeof window.Quill !== 'function') {
    return null;
  }
  const box = document.createElement('div');
  box.className = 'quill-field';
  const host = document.createElement('div');
  box.appendChild(host);
  const quill = new window.Quill(host, {
    theme: 'snow',
    modules: {
      toolbar: {
        container: [
          [{ header: [2, 3, false] }],
          ['bold', 'italic'],
          [{ list: 'ordered' }, { list: 'bullet' }],
          ['link', 'blockquote', 'image'],
        ],
        handlers: {
          image() {
            const editor = this.quill;
            if (typeof pickImage !== 'function' || !editor) return;
            const range = editor.getSelection(true);
            pickImage((url) => {
              if (!url) return;
              const index = range ? range.index : Math.max(editor.getLength() - 1, 0);
              editor.insertEmbed(index, 'image', url, 'user');
            });
          },
        },
      },
    },
  });
  let ready = false;
  quill.on('text-change', () => {
    if (!ready) return;
    onChange(normalizeQuillHtml(readQuillHtml(quill)));
  });
  const initial = String(html || '');
  if (initial !== '') {
    quill.clipboard.dangerouslyPasteHTML(initial);
  }
  ready = true;
  box._quill = quill;
  return box;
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

/** Quill formats a plugin registered with registerFormat(), appended to every editor made by richText(). */
const pluginFormats = [];

const BASE_FORMATS = ['header', 'bold', 'italic', 'underline', 'strike', 'link', 'blockquote', 'list', 'image', 'code', 'code-block', 'indent'];

const DEFAULT_TOOLBAR = [
  [{ header: [2, 3, false] }],
  ['bold', 'italic'],
  [{ list: 'ordered' }, { list: 'bullet' }],
  ['link', 'blockquote', 'image'],
];

export function editorsAvailable() {
  return { visual: enabled, quill: typeof window.Quill === 'function', code: typeof window.CodeMirror === 'function' };
}

/**
 * Register a Quill format (a blot class) for the plugin editors, for example a callout or a footnote.
 * The name is the blot's own blotName; it is allowed in every richText() editor created afterwards.
 */
export function registerEditorFormat(name, blot) {
  if (typeof window.Quill !== 'function' || typeof blot !== 'function') return false;
  const key = String(name || blot.blotName || '').trim();
  if (!/^[a-z][a-z0-9-]{1,30}$/.test(key)) return false;
  try {
    window.Quill.register(blot, true);
  } catch (error) {
    console.error(error);
    return false;
  }
  if (!pluginFormats.includes(key)) pluginFormats.push(key);
  return true;
}

/**
 * Mount a rich text editor in `el`. options: html (initial value), formats (extra allowed formats),
 * toolbar (a Quill toolbar array, default headings, bold, italic, lists, link, quote, image), placeholder,
 * onChange(html), pickImage(callback) for the image button. Returns {getHtml, setHtml, focus, destroy, quill, kind}
 * where kind is "quill" or "textarea" (HTML source in a plain box).
 */
export function richTextEditor(el, options = {}) {
  if (!el) throw new Error('richText needs an element');
  const onChange = typeof options.onChange === 'function' ? options.onChange : () => {};
  el.replaceChildren();
  if (enabled && typeof window.Quill === 'function') {
    const box = document.createElement('div');
    box.className = 'quill-field';
    const host = document.createElement('div');
    box.appendChild(host);
    el.appendChild(box);
    const extra = Array.isArray(options.formats) ? options.formats.map(String) : [];
    const quill = new window.Quill(host, {
      theme: 'snow',
      placeholder: options.placeholder ? String(options.placeholder) : '',
      formats: [...BASE_FORMATS, ...pluginFormats, ...extra],
      modules: {
        toolbar: {
          container: Array.isArray(options.toolbar) ? options.toolbar : DEFAULT_TOOLBAR,
          handlers: {
            image() {
              if (typeof options.pickImage !== 'function') return;
              const range = quill.getSelection(true);
              options.pickImage((url) => {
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
      if (ready) onChange(normalizeQuillHtml(readQuillHtml(quill)));
    });
    if (options.html) quill.clipboard.dangerouslyPasteHTML(String(options.html));
    ready = true;
    return {
      kind: 'quill',
      quill,
      getHtml: () => normalizeQuillHtml(readQuillHtml(quill)),
      setHtml(html) {
        ready = false;
        quill.clipboard.dangerouslyPasteHTML(String(html || ''));
        ready = true;
      },
      focus: () => quill.focus(),
      destroy() {
        el.replaceChildren();
      },
    };
  }
  const area = document.createElement('textarea');
  area.className = 'quill-fallback';
  area.rows = 12;
  area.spellcheck = true;
  area.value = String(options.html || '');
  area.addEventListener('input', () => onChange(area.value));
  el.appendChild(area);
  return {
    kind: 'textarea',
    quill: null,
    getHtml: () => area.value,
    setHtml(html) {
      area.value = String(html || '');
    },
    focus: () => area.focus(),
    destroy() {
      el.replaceChildren();
    },
  };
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
