import { bindCodeTextarea, richEditorProviders } from '../editors.js';
import { mountLibraryCode } from './history-library.js';
import { renderCode, renderWrite } from './canvas.js';
import { settingsRichEditor, state } from '../admin.js';

export function bindPageCodeEditors() {
  bindCodeTextarea(document.getElementById('page-header-html'), 'html');
  bindCodeTextarea(document.getElementById('page-footer-html'), 'html');
}
export function drawRichEditorSetting() {
  const select = document.getElementById('settings-rich-editor');
  const row = document.getElementById('settings-rich-editor-row');
  if (!select || !row) return;
  const list = richEditorProviders();
  select.replaceChildren(
    ...list.map((p) => {
      const o = document.createElement('option');
      o.value = p.id;
      o.textContent = p.label;
      return o;
    }),
  );
  select.value = list.some((p) => p.id === settingsRichEditor) ? settingsRichEditor : 'quill';
  row.classList.toggle('hidden', list.length < 2);
}

export function richEditorChoiceVisible() {
  return !document.getElementById('settings-rich-editor-row')?.classList.contains('hidden');
}

export function remountVisualEditors() {
  bindPageCodeEditors();
  bindCodeTextarea(document.getElementById('chrome-header'), 'html');
  bindCodeTextarea(document.getElementById('chrome-footer'), 'html');
  const library = document.getElementById('library-form');
  if (library) mountLibraryCode(library);
  document.querySelectorAll('#stylesheet-list textarea, #script-list textarea').forEach((el) => {
    const mode = el.closest('#stylesheet-list') ? 'css' : 'js';
    bindCodeTextarea(el, mode);
  });
  renderWrite();
  renderCode();
}

export function applyLocalTypes(nodes) {
  nodes.forEach((node) => {
    const type = state.blockTypes.find((t) => t.id === node.block_type_id);
    if (type) node.block_type = type;
    applyLocalTypes(node.children || []);
  });
}

export function escapeHtml(str) {
  return String(str)
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;');
}

export function escapeAttr(str) {
  return escapeHtml(str).replace(/"/g, '&quot;');
}
