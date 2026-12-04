import { CLIP_FALLBACK_KEY, DEVICES, DEVICE_KEY, brand, collab, media, state, toast } from '../admin.js';
import { GLOBAL_SLUG, bindGlobalBanner, isGlobalRef, renderGlobalList, renderGlobalPanel, renderMakeGlobal, showGlobalBanner } from '../globals.js';
import { api, showStatus } from '../api.js';
import { createBlockNode, dropBlock, ensureUnlocked, fitPreview, imageFieldOf, isDescendant, renderOutline, setBlockImage, setDevice, siblingList } from './blocks.js';
import { emitStudio, getFieldActions } from '../plugins.js';
import { findBlock, isAdmin, locate, markDirty, onFieldAction, setSaveState, syncFrameFlags } from './shell.js';
import { inflateBlocks, parseClip, serializeBlocks } from '../blockclip.js';
import { loadTemplates, loadTypes, openPage } from './studio.js';
import { pickMedia } from './history-library.js';
import { renderBlockSettings, renderDesign } from '../inspector.js';
import { renderFields } from '../fields.js';
import { saveDraft } from './publishing.js';
import { visualEditorsEnabled } from '../editors.js';

export function bindDevicePreview() {
  document.querySelectorAll('.preview-widths button').forEach((btn) => {
    btn.addEventListener('click', () => setDevice(btn.dataset.device));
  });
  if (typeof ResizeObserver === 'function') new ResizeObserver(fitPreview).observe(document.getElementById('preview-stage'));
  else window.addEventListener('resize', fitPreview);
  let saved = '';
  try {
    saved = localStorage.getItem(DEVICE_KEY) || '';
  } catch {
    /* storage can be unavailable */
  }
  setDevice(DEVICES[saved] ? saved : 'desktop', { remember: false });
}

export function inTextField(target) {
  return !!target?.closest?.('input, textarea, select, [contenteditable="true"], .CodeMirror, .ql-editor');
}

/** Block clip text for the selected block (or `id`), or null. Cut also removes it. */
export function copyBlock(id, cut, viaEvent = false) {
  const node = findBlock(id || state.selectedId);
  if (!node || !state.page) return null;
  const text = serializeBlocks(node);
  try {
    localStorage.setItem(CLIP_FALLBACK_KEY, text);
  } catch {
    /* storage can be unavailable */
  }
  // Best effort for the Copy button; real Ctrl+C writes through the copy event instead.
  if (!viaEvent && !cut && navigator.clipboard?.writeText && document.hasFocus()) navigator.clipboard.writeText(text).catch(() => {});
  if (cut) removeBlock(node.id);
  showStatus(toast, cut ? 'Block cut. Paste it on any page.' : 'Block copied. Paste it on any page.');
  return text;
}

/** Paste block clip text after the selected block, or at the end of the page. */
export async function pasteBlocks(text) {
  const entries = parseClip(text);
  if (!entries || !state.page) return false;
  const isGlobalPage = state.page.kind === 'global';
  const selected = findBlock(state.selectedId);
  const found = selected ? locate(state.page.blocks || [], selected.id) : null;
  const parentId = found?.node.parent_id ?? found?.parent?.id ?? null;
  if (parentId && !(await ensureUnlocked(parentId))) return false;
  const { nodes, skipped } = inflateBlocks(entries, {
    parentId,
    slot: found ? (found.node.slot || 'content') : 'content',
    nextId: () => state.tempId--,
    resolveType: (entry) => state.blockTypes.find((t) => t.slug === entry.type_slug)
      || state.blockTypes.find((t) => Number(t.id) === Number(entry.type_id) && !entry.type_slug) || null,
    accept: (type, entry) => type.slug !== GLOBAL_SLUG
      || (!isGlobalPage && state.globals.some((g) => g.id === Number(entry.data?.section_id))),
  });
  if (!nodes.length) {
    showStatus(toast, 'Nothing to paste: those blocks do not exist on this site.', true);
    return false;
  }
  const list = found ? found.list : (state.page.blocks = state.page.blocks || []);
  list.splice(found ? found.index + 1 : list.length, 0, ...nodes);
  state.selectedId = nodes[nodes.length - 1].id;
  markDirty();
  renderOutline();
  renderWrite();
  selectBlock(state.selectedId);
  showStatus(toast, skipped ? `Pasted. ${skipped} ${skipped === 1 ? 'block was' : 'blocks were'} skipped (not available here).` : 'Pasted.');
  return true;
}

export function bindBlockClipboard() {
  // The canvas iframe is same-origin srcdoc, so it can ask for the clip text inside its own copy event.
  window.sneezeClipboard = {
    copy: (cut) => (studioActive() && state.selectedId ? copyBlock(state.selectedId, !!cut, true) : null),
  };
  const studioActive = () => document.getElementById('workspace-studio')?.classList.contains('is-active')
    && !document.querySelector('dialog[open]');
  const hasTextSelection = () => {
    const sel = window.getSelection?.();
    return !!sel && !sel.isCollapsed && String(sel).length > 0;
  };
  ['copy', 'cut'].forEach((name) => {
    document.addEventListener(name, (e) => {
      if (!studioActive() || inTextField(e.target) || hasTextSelection() || !state.selectedId) return;
      const text = copyBlock(state.selectedId, name === 'cut', true);
      if (!text) return;
      e.clipboardData?.setData('text/plain', text);
      e.preventDefault();
    });
  });
  document.addEventListener('paste', (e) => {
    if (!studioActive() || inTextField(e.target)) return;
    const text = e.clipboardData?.getData('text/plain') || '';
    if (!parseClip(text)) return;
    e.preventDefault();
    e.stopImmediatePropagation(); // media.js would otherwise look at the clipboard too
    pasteBlocks(text);
  }, true);
  document.getElementById('btn-paste-block')?.addEventListener('click', async () => {
    let text = '';
    try {
      text = await navigator.clipboard.readText();
    } catch {
      /* permission denied or unsupported: use the last copy from this browser */
    }
    if (!parseClip(text)) {
      try {
        text = localStorage.getItem(CLIP_FALLBACK_KEY) || '';
      } catch {
        text = '';
      }
    }
    if (!(await pasteBlocks(text))) showStatus(toast, 'No copied block to paste. Select a block and press Ctrl+C first.', true);
  });
}

// ---- Drop files to upload -----------------------------------------------------------------

export function hasFileDrag(e) {
  return Array.from(e.dataTransfer?.types || []).includes('Files');
}

/** Upload dropped files; resolves with the stored media items. Rows and totals show in the toast. */
export async function uploadDropped(files) {
  const list = Array.from(files || []);
  if (!list.length) return [];
  showStatus(toast, `Uploading ${list.length} ${list.length === 1 ? 'file' : 'files'}…`);
  const items = await media.upload(list, {});
  if (items.length < list.length) {
    showStatus(toast, `${list.length - items.length} of ${list.length} files were not uploaded. See Media for details.`, true);
  }
  return items;
}

/** A file dropped on the canvas: replace the image of the block under the cursor, or just upload. */
export async function dropFilesOnBlock({ id, src, files }) {
  const all = Array.from(files || []);
  const images = all.filter((f) => String(f.type).startsWith('image/'));
  const items = await uploadDropped(images.length ? images : all);
  const url = items[0]?.path || items[0]?.url;
  if (!url || !images.length || !id) return;
  // Walk up from the block under the cursor to the first block that has an image field.
  const path = blockPath(id).reverse();
  const node = path.find((n) => imageFieldOf(n, src));
  if (!node) {
    showStatus(toast, 'Uploaded to Media. That block has no image to replace.');
    return;
  }
  setBlockImage(node, imageFieldOf(node, String(node.id) === String(id) ? src : ''), url);
  selectBlock(node.id);
  showStatus(toast, items.length > 1 ? `Image replaced. ${items.length - 1} more added to Media.` : 'Image replaced.');
}

/** Dropping files anywhere in the Studio uploads them instead of letting the browser open them. */
export function bindFileDrops() {
  document.addEventListener('dragend', () => document.body.classList.remove('is-block-dragging'), true);
  document.addEventListener('drop', () => document.body.classList.remove('is-block-dragging'), true);
  const active = () => document.getElementById('workspace-studio')?.classList.contains('is-active');
  document.addEventListener('dragover', (e) => {
    if (active() && hasFileDrag(e) && !e.target.closest?.('dialog')) {
      e.preventDefault();
      e.dataTransfer.dropEffect = 'copy';
    }
  });
  document.addEventListener('drop', (e) => {
    if (!active() || !hasFileDrag(e) || e.target.closest?.('dialog')) return;
    e.preventDefault();
    uploadDropped(e.dataTransfer.files);
  });
}

export function blockPath(id) {
  const walk = (nodes, trail) => {
    for (const n of nodes) {
      const next = [...trail, n];
      if (String(n.id) === String(id)) return next;
      const hit = walk(n.children || [], next);
      if (hit) return hit;
    }
    return null;
  };
  return walk(state.page?.blocks || [], []) || [];
}

export function renderCrumbs() {
  const root = document.getElementById('canvas-crumbs');
  if (!root) return;
  root.innerHTML = '';
  blockPath(state.selectedId).forEach((node, i) => {
    if (i) root.append(' › ');
    const b = document.createElement('button');
    b.type = 'button';
    b.textContent = node.block_type?.name || 'Block';
    b.addEventListener('click', () => selectBlock(node.id));
    root.appendChild(b);
  });
}

export function clearOutlineDrop() {
  document.querySelectorAll('.outline-item.is-drop-before, .outline-item.is-drop-after').forEach((el) => {
    el.classList.remove('is-drop-before', 'is-drop-after');
  });
}

/** Move a block next to a sibling in the outline (before or after it). */
export function reorderInto(dragId, parentId, slot, targetId, after) {
  if (String(dragId) === String(targetId)) return;
  const dragged = findBlock(dragId);
  if (!dragged || (parentId && isDescendant(dragged, parentId))) return;
  const pid = !parentId || parentId === '0' ? null : parentId;
  const info = siblingList(pid, slot);
  if (!info) return;
  const siblings = info.list.filter(info.filter);
  const at = siblings.findIndex((n) => String(n.id) === String(targetId));
  dropBlock(dragId, pid, slot, at + (after ? 1 : 0));
}

export function selectBlock(id) {
  state.selectedId = id;
  renderOutline();
  renderWrite();
  const frame = document.getElementById('preview-frame');
  frame.contentWindow?.postMessage({ type: 'sneeze:highlight', id: String(id) }, '*');
  collab.selectionChanged();
  emitStudio('selection', { id, block: findBlock(id) });
}

const ISSUE_FIELD_HINTS = {
  missing_alt: /alt|image|photo|picture/i,
  empty_link: /link|url|text|label/i,
  vague_link: /link|text|label/i,
  empty_button: /text|label|button/i,
  skipped_heading: /heading|title/i,
  multiple_h1: /heading|title/i,
  low_contrast: /colou?r|text/i,
};

/**
 * Jump to the spot an accessibility finding points at: select its block, scroll the preview to the
 * element and flash it, and put focus in the sidebar field most likely to fix it. Resolves false
 * when the finding has no block (for example a missing page language).
 */
export function locateIssue(issue) {
  if (!issue?.block || !findBlock(issue.block)) return false;
  selectBlock(issue.block);
  document.querySelector('#side-tabs [data-tab="write"]')?.click();
  const frame = document.getElementById('preview-frame');
  const send = () => frame.contentWindow?.postMessage({ type: 'sneeze:locate', id: String(issue.block), locator: issue.locator || '' }, '*');
  send();
  setTimeout(send, 400); // the preview may be reloading after the selection
  const hint = ISSUE_FIELD_HINTS[issue.type];
  if (hint) {
    const wraps = [...document.querySelectorAll('#write-fields .field, #write-fields label')];
    const wrap = wraps.find((w) => hint.test(w.querySelector('label, .field__label, span')?.textContent || w.textContent.slice(0, 40)));
    const input = wrap?.querySelector('input, textarea, select');
    if (input) { input.focus(); input.scrollIntoView({ block: 'nearest' }); }
  }
  return true;
}

export function moveBlock(id, dir) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const next = found.index + dir;
  if (next < 0 || next >= found.list.length) return;
  const [item] = found.list.splice(found.index, 1);
  found.list.splice(next, 0, item);
  markDirty();
  renderOutline();
}

export function cloneBlockNode(node, parentId) {
  const copy = {
    ...node,
    id: state.tempId,
    parent_id: parentId ?? null,
    data: JSON.parse(JSON.stringify(node.data || {})),
  };
  state.tempId -= 1;
  copy.children = (node.children || []).map((child) => cloneBlockNode(child, copy.id));
  return copy;
}

export function duplicateBlock(id) {
  if (!state.page) return;
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const copy = cloneBlockNode(found.node, found.node.parent_id ?? found.parent?.id ?? null);
  found.list.splice(found.index + 1, 0, copy);
  state.selectedId = copy.id;
  markDirty();
  renderOutline();
  renderWrite();
}

export function removeBlock(id) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  found.list.splice(found.index, 1);
  if (String(state.selectedId) === String(id)) state.selectedId = null;
  markDirty();
  renderOutline();
  renderWrite();
}

export function renderInspector() {
  const node = findBlock(state.selectedId);
  renderDesign(document.getElementById('design-fields'), node, { changed: markDirty, rerender: renderInspector, colors: brand.colors(), pickMedia });
  renderBlockSettings(document.getElementById('block-settings'), node, { changed: markDirty });
}

export function renderWrite() {
  renderInspector();
  const box = document.getElementById('write-fields');
  const node = findBlock(state.selectedId);
  if (!node) {
    box.innerHTML = '<p class="muted">Select a block in the outline or preview.</p>';
    return;
  }
  box.innerHTML = '';
  if (isGlobalRef(node)) {
    const section = state.globals.find((g) => g.id === Number(node.data?.section_id)) || null;
    renderGlobalPanel(box, node, section, {
      onEdit: editGlobal,
      onDetach: () => detachGlobal(node.id),
    });
    return;
  }
  const nodeId = node.id;
  renderFields(box, node.block_type?.schema, node.data || {}, (name, value) => {
    // Look the block up live: a save replaces state.page, which would leave `node` detached.
    const live = findBlock(nodeId);
    if (!live) return;
    live.data = live.data || {};
    live.data[name] = value;
    markDirty();
  }, { pickMedia, uploadMedia: uploadDropped, fieldActions: getFieldActions(), runFieldAction: onFieldAction });
  if (state.page?.kind !== 'global') {
    renderMakeGlobal(box, node, { onMake: (name) => makeGlobal(node.id, name) });
  }
}

/* ---- Global sections ---- */

export async function loadGlobals() {
  state.globals = (await api('api/globals')).sections;
  renderGlobals();
  if (state.page) {
    syncGlobalBanner();
    // Re-render only when the panel shows section details; elsewhere it would steal focus mid-typing.
    if (isGlobalRef(findBlock(state.selectedId))) renderWrite();
  }
}

export function renderGlobals() {
  renderGlobalList(document.getElementById('global-list'), state.globals, {
    onInsert: insertGlobal,
    onEdit: editGlobal,
    canInsert: () => !!state.page && state.page.kind !== 'global',
  });
}

export function currentGlobal() {
  return state.page?.kind === 'global' ? state.globals.find((g) => g.id === state.page.id) || null : null;
}

export function syncGlobalBanner() {
  const back = state.returnPageId ? state.pages.find((p) => p.id === state.returnPageId) : null;
  showGlobalBanner(currentGlobal(), state.page || {}, back?.title || '');
}

export function bindGlobals() {
  bindGlobalBanner({
    onName: (value) => {
      const field = document.getElementById('page-title');
      field.value = value;
      field.dispatchEvent(new Event('input', { bubbles: true }));
    },
    onUpdate: () => updateGlobalPages(),
    onBack: () => leaveGlobal(),
    onDelete: () => deleteGlobal(),
  });
}

export async function leaveGlobal() {
  const target = state.pages.find((p) => p.id === state.returnPageId) || state.pages.find((p) => !p.archived_at);
  if (target) await openPage(target.id);
}

export async function editGlobal(id) {
  if (!id || !state.page) return;
  if (state.page.kind !== 'global') state.returnPageId = state.page.id;
  await openPage(id);
}

export async function insertGlobal(section) {
  const type = state.blockTypes.find((t) => t.slug === GLOBAL_SLUG);
  if (!type || !state.page || state.page.kind === 'global') return;
  const node = createBlockNode(type, null, 'content');
  node.data = { section_id: section.id };
  state.page.blocks = state.page.blocks || [];
  const selected = state.selectedId ? locate(state.page.blocks, state.selectedId) : null;
  if (selected && !selected.parent) selected.list.splice(selected.index + 1, 0, node);
  else state.page.blocks.push(node);
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

export async function makeGlobal(id, name) {
  const found = locate(state.page.blocks || [], id);
  const type = state.blockTypes.find((t) => t.slug === GLOBAL_SLUG);
  if (!found || !type) return;
  if (!name) {
    showStatus(toast, 'Name the section first', true);
    return;
  }
  try {
    const data = await api('api/globals', { method: 'POST', body: JSON.stringify({ name, blocks: [found.node] }) });
    Object.assign(found.node, {
      block_type_id: type.id,
      block_type: type,
      data: { section_id: data.section.id },
      children: [],
    });
    await loadGlobals();
    markDirty();
    renderOutline();
    renderWrite();
    showStatus(toast, `${name} is now a global section`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function detachGlobal(id) {
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  try {
    const data = await api(`api/pages/${Number(found.node.data?.section_id)}`);
    const copies = (data.page.blocks || []).map((block) => cloneBlockNode(block, found.node.parent_id ?? null));
    copies.forEach((copy) => { copy.slot = found.node.slot; });
    found.list.splice(found.index, 1, ...copies);
    state.selectedId = copies[0]?.id ?? null;
    markDirty();
    await loadGlobals();
    renderOutline();
    renderWrite();
    showStatus(toast, 'Detached. This page now has its own copy.');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function updateGlobalPages() {
  const section = currentGlobal();
  if (!section) return;
  await saveDraft(true);
  try {
    const data = await api(`api/globals/${section.id}/publish`, { method: 'POST', body: '{}' });
    await loadGlobals();
    const n = data.pages?.length || 0;
    showStatus(toast, n ? `Updated ${n} published page${n === 1 ? '' : 's'}` : 'Saved. No published page uses it yet.');
    setSaveState('Saved');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function deleteGlobal() {
  const section = currentGlobal();
  if (!section) return;
  if (!window.confirm(`Delete the global section ${section.name}? It stays in the trash for 30 days.`)) return;
  try {
    await api(`api/globals/${section.id}`, { method: 'DELETE' });
    state.dirty = false;
    await loadGlobals();
    await leaveGlobal();
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export function renderCode() {
  const wrap = document.getElementById('code-wrap');
  const target = document.getElementById('code-target').value;
  const mode = target.endsWith('css')
    ? 'css'
    : target.endsWith('js')
      ? { name: 'javascript', typescript: true }
      : 'htmlmixed';
  const value = codeValue(target);
  if (!visualEditorsEnabled() || typeof window.CodeMirror !== 'function') {
    state.codeEditor = null;
    wrap.innerHTML = '';
    const area = document.createElement('textarea');
    area.className = 'code-textarea code-fallback';
    area.rows = 24;
    area.spellcheck = false;
    area.value = value;
    area.addEventListener('input', () => {
      applyCodeValue(document.getElementById('code-target').value, area.value);
    });
    wrap.appendChild(area);
    return;
  }
  if (!state.codeEditor || !wrap.querySelector('.CodeMirror')) {
    wrap.innerHTML = '';
    state.codeEditor = window.CodeMirror(wrap, {
      value,
      mode,
      lineNumbers: true,
      lineWrapping: true,
    });
    state.codeEditor.on('change', (instance, change) => {
      if (change.origin === 'setValue') return;
      applyCodeValue(document.getElementById('code-target').value, instance.getValue());
    });
  } else {
    state.codeEditor.setOption('mode', mode);
    if (state.codeEditor.getValue() !== value) {
      state.codeEditor.setValue(value);
    }
  }
  setTimeout(() => state.codeEditor.refresh(), 30);
}

export function codeValue(target) {
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id) || state.templates[0];
  switch (target) {
    case 'block-html': return node?.block_type?.html || '';
    case 'block-css': return node?.block_type?.css || '';
    case 'block-js': return node?.block_type?.js || '';
    case 'template-html': return template?.html || '';
    case 'template-css': return template?.css || '';
    case 'template-js': return template?.js || '';
    case 'page-css': return state.page?.custom_css || '';
    case 'page-js': return state.page?.custom_js || '';
    default: return '';
  }
}

export function applyCodeValue(target, value) {
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id);
  if (target === 'page-css' && state.page) {
    state.page.custom_css = value;
    markDirty();
  } else if (target === 'page-js' && state.page) {
    state.page.custom_js = value;
    markDirty();
  } else if (target.startsWith('block-') && node?.block_type) {
    const key = target.replace('block-', '');
    node.block_type[key] = value;
    const t = state.blockTypes.find((x) => x.id === node.block_type.id);
    if (t) t[key] = value;
    markDirty();
  } else if (target.startsWith('template-') && template) {
    template[target.replace('template-', '')] = value;
    markDirty();
  }
}

export async function saveCodeTarget() {
  if (!isAdmin()) return;
  const target = document.getElementById('code-target').value;
  const node = findBlock(state.selectedId);
  const template = state.templates.find((t) => t.id === state.page?.template_id);
  try {
    if (target.startsWith('block-') && node) {
      await api(`api/block-types/${node.block_type.id}`, {
        method: 'PUT',
        body: JSON.stringify(node.block_type),
      });
      await loadTypes();
    } else if (target.startsWith('template-') && template) {
      await api(`api/templates/${template.id}`, {
        method: 'PUT',
        body: JSON.stringify(template),
      });
      await loadTemplates();
    }
    await saveDraft(false);
    showStatus(toast, 'Saved definition');
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function refreshPreview() {
  if (!state.page) return;
  const seq = (state.previewSeq = (state.previewSeq || 0) + 1);
  try {
    const data = await api(`api/pages/${state.page.id}/preview`, {
      method: 'POST',
      body: JSON.stringify({
        title: state.page.title,
        slug: state.page.slug,
        seo_description: state.page.seo_description,
        template_id: state.page.template_id,
        custom_css: state.page.custom_css,
        custom_js: state.page.custom_js,
        header_mode: state.page.header_mode,
        footer_mode: state.page.footer_mode,
        header_html: state.page.header_html,
        footer_html: state.page.footer_html,
        og_title: state.page.og_title || '',
        og_image: state.page.og_image || '',
        og_image_alt: state.page.og_image_alt || '',
        canonical_url: state.page.canonical_url || '',
        schema_json: state.page.schema_json || '',
        noindex: !!state.page.noindex,
        disabled_stylesheet_ids: state.page.disabled_stylesheet_ids || [],
        disabled_script_ids: state.page.disabled_script_ids || [],
        lang: state.page.lang || '',
        template: state.templates.find((t) => t.id === state.page.template_id) || null,
        blocks: state.page.blocks,
      }),
    });
    if (seq !== state.previewSeq) return; // a newer request superseded this one
    const frame = document.getElementById('preview-frame');
    const active = frame.contentDocument?.activeElement;
    if (active?.closest?.('[contenteditable="true"]')) return; // never replace a field being typed in
    frame.srcdoc = data.html;
    frame.onload = () => {
      syncFrameFlags();
      if (state.selectedId) {
        frame.contentWindow?.postMessage({ type: 'sneeze:highlight', id: String(state.selectedId) }, '*');
      }
    };
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}
