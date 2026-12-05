import { CHILD_ONLY, CROP_BREAKPOINTS, DEVICES, DEVICE_KEY, SECTION_CATEGORIES, SIMPLE_PRIMITIVES, SLOT_TYPES, UNLOCK_KEY, state } from '../admin.js';
import { GLOBAL_SLUG } from '../globals.js';
import { clearOutlineDrop, copyBlock, duplicateBlock, editGlobal, moveBlock, removeBlock, renderCrumbs, renderInspector, renderWrite, reorderInto, selectBlock } from './canvas.js';
import { defaultData } from '../fields.js';
import { emitStudio } from '../plugins.js';
import { emptyState } from '../empty.js';
import { findBlock, locate, markDirty } from './shell.js';
import { pickMedia } from './history-library.js';
import { showDrawer } from '../drawer.js';

export function renderPalette() {
  const sections = document.getElementById('block-palette');
  const primitives = document.getElementById('primitive-palette');
  sections.innerHTML = '';
  primitives.innerHTML = '';
  const CATEGORY_LABELS = { sections: 'Sections', content: 'Content', media: 'Media' };
  const ordered = [...state.blockTypes].sort((a, b) => {
    const ia = SECTION_CATEGORIES.indexOf(a.category);
    const ib = SECTION_CATEGORIES.indexOf(b.category);
    return (ia < 0 ? 99 : ia) - (ib < 0 ? 99 : ib);
  });
  let lastCategory = null;
  ordered.forEach((type) => {
    if (type.slug === GLOBAL_SLUG) return;
    const isSection = SECTION_CATEGORIES.includes(type.category);
    if (isSection && type.category !== lastCategory) {
      lastCategory = type.category;
      const head = document.createElement('p');
      head.className = 'palette__group';
      head.textContent = CATEGORY_LABELS[type.category] || type.category;
      sections.appendChild(head);
    }
    const btn = document.createElement('button');
    btn.dataset.name = type.name.toLowerCase();
    btn.type = 'button';
    btn.draggable = true;
    if (isSection) {
      btn.innerHTML = '<span class="palette__icon"></span><span class="palette__name"></span>';
      btn.querySelector('.palette__icon').textContent = type.icon || '■';
      btn.querySelector('.palette__name').textContent = type.name;
    } else {
      btn.textContent = `${type.icon || ''} ${type.name}`.trim();
    }
    btn.title = `Add ${type.name} (or drag into preview)`;
    btn.addEventListener('click', () => addBlock(type.id));
    btn.addEventListener('dragstart', (e) => {
      document.body.classList.add('is-block-dragging');
      e.dataTransfer.effectAllowed = 'copy';
      e.dataTransfer.setData('application/x-sneeze-type', String(type.id));
      e.dataTransfer.setData('text/plain', String(type.id));
    });
    if (!isSection && !SIMPLE_PRIMITIVES.includes(type.slug)) btn.classList.add('pro-only');
    (isSection ? sections : primitives).appendChild(btn);
  });
  filterPalette();
}

export function filterPalette() {
  const q = (document.getElementById('palette-search')?.value || '').trim().toLowerCase();
  document.querySelectorAll('#block-palette button, #primitive-palette button').forEach((btn) => {
    btn.classList.toggle('hidden', q !== '' && !(btn.dataset.name || '').includes(q));
  });
  document.querySelectorAll('#block-palette .palette__group').forEach((head) => {
    let next = head.nextElementSibling;
    let any = false;
    while (next && !next.classList.contains('palette__group')) {
      if (!next.classList.contains('hidden')) any = true;
      next = next.nextElementSibling;
    }
    head.classList.toggle('hidden', !any);
  });
}

export function createBlockNode(type, parentId, slot) {
  const node = {
    id: state.tempId,
    block_type_id: type.id,
    block_type: type,
    parent_id: parentId ?? null,
    slot,
    data: defaultData(type.schema),
    children: [],
  };
  state.tempId -= 1;
  return node;
}

export function siblingList(parentId, slot) {
  if (!state.page) return null;
  if (!parentId || parentId === '0' || parentId === 0 || parentId === 'null') {
    if (!state.page.blocks) state.page.blocks = [];
    return {
      list: state.page.blocks,
      filter: (node) => (node.slot || 'content') === slot,
    };
  }
  const parent = findBlock(parentId);
  if (!parent) return null;
  parent.children = parent.children || [];
  return {
    list: parent.children,
    filter: (node) => (node.slot || 'content') === slot,
  };
}

export function insertIntoSlot(listInfo, node, index) {
  const slotNodes = listInfo.list.filter(listInfo.filter);
  const clamped = Math.max(0, Math.min(index, slotNodes.length));
  if (clamped >= slotNodes.length) {
    const last = slotNodes[slotNodes.length - 1];
    if (!last) {
      listInfo.list.push(node);
      return;
    }
    const lastPos = listInfo.list.indexOf(last);
    listInfo.list.splice(lastPos + 1, 0, node);
    return;
  }
  const target = slotNodes[clamped];
  const pos = listInfo.list.indexOf(target);
  listInfo.list.splice(pos, 0, node);
}

export async function addBlock(typeId, parent = null, slot = 'content') {
  const type = state.blockTypes.find((t) => t.id === typeId);
  if (!type || !state.page) return;

  if (!parent && state.selectedId) {
    const selected = findBlock(state.selectedId);
    const slots = selected?.block_type?.schema?.slots || [];
    const fit = slots.find((name) => typesForSlot(selected, name).some((t) => t.id === type.id));
    if (selected && fit) {
      parent = selected;
      slot = fit;
    }
  }

  if (parent && !(await ensureUnlocked(parent.id))) return;
  const node = createBlockNode(type, parent?.id ?? null, slot);
  if (parent) {
    parent.children = parent.children || [];
    parent.children.push(node);
  } else {
    state.page.blocks = state.page.blocks || [];
    state.page.blocks.push(node);
  }
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

export async function addBlockAt(typeId, parentId, slot = 'content', index = 0) {
  const type = state.blockTypes.find((t) => Number(t.id) === Number(typeId));
  if (!type || !state.page) return;
  const listInfo = siblingList(parentId, slot);
  if (!listInfo) return;
  const parent = (!parentId || parentId === '0' || parentId === 0) ? null : findBlock(parentId);
  if (parent && !(await ensureUnlocked(parent.id))) return;
  const node = createBlockNode(type, parent?.id ?? null, slot);
  insertIntoSlot(listInfo, node, Number(index) || 0);
  state.selectedId = node.id;
  markDirty();
  renderOutline();
  renderWrite();
}

export async function dropBlock(id, parentId, slot = 'content', index = 0) {
  if (!state.page) return;
  const dragged = findBlock(id);
  if (!dragged) return;
  const intoParent = (!parentId || parentId === '0' || parentId === 0) ? null : parentId;
  if (intoParent && String(dragged.parent_id ?? '') !== String(intoParent) && !(await ensureUnlocked(intoParent))) return;
  if (!state.page) return;
  const found = locate(state.page.blocks || [], id);
  if (!found) return;
  const [item] = found.list.splice(found.index, 1);
  const targetParentId = (!parentId || parentId === '0' || parentId === 0) ? null : parentId;
  if (targetParentId && String(targetParentId) === String(id)) {
    found.list.splice(found.index, 0, item);
    return;
  }
  if (targetParentId && isDescendant(item, targetParentId)) {
    found.list.splice(found.index, 0, item);
    return;
  }
  item.slot = slot || 'content';
  item.parent_id = targetParentId;
  const listInfo = siblingList(targetParentId, item.slot);
  if (!listInfo) {
    (state.page.blocks || []).push(item);
  } else {
    let insertAt = Number(index) || 0;
    if (found.list === listInfo.list && found.index < insertAt) {
      insertAt -= 1;
    }
    insertIntoSlot(listInfo, item, Math.max(0, insertAt));
  }
  state.selectedId = item.id;
  markDirty();
  renderOutline();
  renderWrite();
}

export function isDescendant(node, possibleChildId) {
  const walk = (n) => {
    for (const child of n.children || []) {
      if (String(child.id) === String(possibleChildId)) return true;
      if (walk(child)) return true;
    }
    return false;
  };
  return walk(node);
}

export function applyInlineEdit(id, field, value) {
  const node = findBlock(id);
  if (!node || !field) return;
  node.data = node.data || {};
  if (node.data[field] === value) return;
  node.data[field] = value;
  markDirty({ preview: false });
  if (String(state.selectedId) === String(id)) {
    const active = document.activeElement;
    if (!active || !active.closest?.('#write-fields')) {
      renderWrite();
    }
  }
}

export function renderOutline() {
  const root = document.getElementById('block-outline');
  root.innerHTML = '';
  renderCrumbs();
  const label = document.getElementById('selected-label');
  const selected = findBlock(state.selectedId);
  label.textContent = selected ? selected.block_type?.name || '' : '';
  (state.page?.blocks || []).forEach((node) => root.appendChild(outlineItem(node)));
  if (state.page && !(state.page.blocks || []).length) {
    root.appendChild(emptyState({
      title: 'This page is empty',
      text: 'Add a section to start building it.',
      actions: [{ label: 'Browse sections', primary: true, onClick: () => showDrawer('sections') }],
    }));
  }
}

export function outlineItem(node, parentId = null, slotName = 'content') {
  const wrap = document.createElement('div');
  wrap.className = 'outline-item' + (String(node.id) === String(state.selectedId) ? ' is-selected' : '');
  wrap.draggable = true;
  wrap.dataset.blockId = String(node.id);
  wrap.dataset.parentId = String(parentId ?? 0);
  wrap.dataset.slot = parentId ? slotName : 'content';
  wrap.addEventListener('dragstart', (e) => {
    e.stopPropagation();
    document.body.classList.add('is-block-dragging');
    e.dataTransfer.effectAllowed = 'move';
    e.dataTransfer.setData('application/x-sneeze-outline', String(node.id));
  });
  wrap.addEventListener('dragover', (e) => {
    if (!e.dataTransfer.types.includes('application/x-sneeze-outline')) return;
    e.preventDefault();
    e.stopPropagation();
    const rect = wrap.firstElementChild.getBoundingClientRect();
    const after = e.clientY > rect.top + rect.height / 2;
    clearOutlineDrop();
    wrap.classList.add(after ? 'is-drop-after' : 'is-drop-before');
  });
  wrap.addEventListener('dragleave', () => wrap.classList.remove('is-drop-before', 'is-drop-after'));
  wrap.addEventListener('drop', (e) => {
    const dragId = e.dataTransfer.getData('application/x-sneeze-outline');
    if (!dragId) return;
    e.preventDefault();
    e.stopPropagation();
    const after = wrap.classList.contains('is-drop-after');
    clearOutlineDrop();
    reorderInto(dragId, wrap.dataset.parentId, wrap.dataset.slot, node.id, after);
  });
  const row = document.createElement('div');
  row.className = 'outline-item__row';
  const pick = document.createElement('button');
  pick.type = 'button';
  pick.className = 'pick';
  pick.textContent = `${node.block_type?.icon || '■'} ${node.block_type?.name || 'Block'}`;
  pick.addEventListener('click', () => selectBlock(node.id));
  row.addEventListener('mouseenter', () => hoverCanvasBlock(node.id));
  row.addEventListener('mouseleave', () => hoverCanvasBlock(null));
  const ops = document.createElement('div');
  ops.className = 'outline-item__ops';
  [
    ['↑', () => moveBlock(node.id, -1), 'Move up'],
    ['↓', () => moveBlock(node.id, 1), 'Move down'],
    ['⧉', () => duplicateBlock(node.id), 'Duplicate block'],
    ['✕', () => removeBlock(node.id), 'Remove block'],
  ].forEach(([text, fn, label]) => {
    const b = document.createElement('button');
    b.type = 'button';
    b.textContent = text;
    if (label) {
      b.title = label;
      b.setAttribute('aria-label', label);
    }
    b.addEventListener('click', (e) => {
      e.stopPropagation();
      fn();
    });
    ops.appendChild(b);
  });
  row.appendChild(pick);
  row.appendChild(ops);
  wrap.appendChild(row);

  const slots = node.block_type?.schema?.slots || [];
  if (slots.length) {
    const kids = document.createElement('div');
    kids.className = 'outline-children';
    slots.forEach((slot) => {
      const lab = document.createElement('div');
      lab.className = 'slot-label';
      lab.textContent = slotLabel(slot);
      const add = document.createElement('button');
      add.type = 'button';
      add.className = 'btn btn--ghost btn--sm';
      add.textContent = '+ Add block';
      add.style.marginLeft = '0.35rem';
      add.addEventListener('click', () => {
        const siblings = (node.children || []).filter((c) => (c.slot || 'content') === slot).length;
        openBlockPicker({ parentId: node.id, slot, index: siblings });
      });
      lab.appendChild(add);
      kids.appendChild(lab);
      (node.children || []).filter((c) => c.slot === slot).forEach((child) => {
        kids.appendChild(outlineItem(child, node.id, slot));
      });
    });
    wrap.appendChild(kids);
  }
  return wrap;
}

export function slotLabel(slot) {
  const text = String(slot || 'content').replace(/[-_]+/g, ' ');
  return text.charAt(0).toUpperCase() + text.slice(1);
}

export function isSimpleMode() {
  return document.body.dataset.mode === 'simple';
}

export function isPrimitive(type) {
  return !SECTION_CATEGORIES.includes(type.category);
}

export function hoverCanvasBlock(id) {
  document.getElementById('preview-frame')?.contentWindow?.postMessage({ type: 'sneeze:hover', id: id == null ? '' : String(id) }, '*');
}

/** Types that may go into a slot of a block. */
export function typesForSlot(parentNode, slot) {
  const named = parentNode?.block_type?.schema?.slot_types?.[slot] || SLOT_TYPES[`${parentNode?.block_type?.slug}.${slot}`] || [];
  return state.blockTypes.filter((t) => {
    if (t.slug === GLOBAL_SLUG) return false;
    if (named.length) return named.includes(t.slug);
    if (CHILD_ONLY.includes(t.slug)) return false;
    if (!isSimpleMode()) return true;
    return t.category !== 'sections' && (!isPrimitive(t) ? true : SIMPLE_PRIMITIVES.includes(t.slug));
  });
}

/** Types offered at the top level of the page. */
export function typesForPage() {
  return state.blockTypes.filter((t) => t.slug !== GLOBAL_SLUG && !CHILD_ONLY.includes(t.slug)
    && (!isPrimitive(t) || !isSimpleMode() || SIMPLE_PRIMITIVES.includes(t.slug)));
}

/**
 * Block picker: "+ Add section" on the canvas and "+ Add block" in a slot (canvas or outline).
 * A slot that only takes one type adds it straight away.
 */
export function openBlockPicker({ parentId, slot = 'content', index = 0 }) {
  const top = !parentId || parentId === '0' || parentId === 0;
  const parentNode = top ? null : findBlock(parentId);
  const types = top ? typesForPage() : typesForSlot(parentNode, slot);
  if (!types.length) return;
  if (!top && types.length === 1) {
    addBlockAt(types[0].id, parentId, slot, index);
    return;
  }
  const dialog = document.getElementById('modal-add-section');
  const title = document.getElementById('add-section-title');
  const search = document.getElementById('add-section-search');
  const grid = document.getElementById('add-section-grid');
  title.textContent = top ? 'Add a section' : `Add a block to ${parentNode?.block_type?.name || 'this block'} (${slotLabel(slot)})`;
  search.value = '';
  const pick = (type) => {
    dialog.close();
    addBlockAt(type.id, parentId || '0', slot || 'content', index);
  };
  const render = () => {
    const q = search.value.trim().toLowerCase();
    grid.innerHTML = '';
    const groups = [
      ['Sections and content', types.filter((t) => !isPrimitive(t)), top],
      ['Layout and advanced', types.filter(isPrimitive), false],
    ];
    groups.forEach(([label, list, thumbs]) => {
      const shown = list.filter((t) => !q || t.name.toLowerCase().includes(q) || (t.slug || '').includes(q));
      if (!shown.length) return;
      if (groups[0][1].length && groups[1][1].length) {
        const h = document.createElement('h3');
        h.className = 'add-section__heading';
        h.textContent = label;
        grid.appendChild(h);
      }
      const row = document.createElement('div');
      row.className = 'add-section__grid';
      shown.forEach((type) => {
        const btn = document.createElement('button');
        btn.type = 'button';
        btn.className = 'add-section__card' + (thumbs ? '' : ' add-section__card--compact');
        btn.innerHTML = '<span class="palette__icon"></span><span></span>';
        btn.firstChild.textContent = type.icon || '■';
        btn.lastChild.textContent = type.name;
        btn.addEventListener('click', () => pick(type));
        row.appendChild(btn);
      });
      grid.appendChild(row);
    });
    if (!grid.children.length) {
      const p = document.createElement('p');
      p.className = 'muted';
      p.textContent = 'No blocks match.';
      grid.appendChild(p);
    }
  };
  search.oninput = render;
  render();
  dialog.showModal();
  search.focus();
}

export function openAddSection(spec) {
  openBlockPicker(spec);
}

/** Pro canvas handle: set top/bottom padding or margin for the breakpoint the preview is showing. */
export function setBlockPadding(id, side, px, prop = 'padding') {
  if (!['padding', 'margin'].includes(prop)) return;
  const node = findBlock(id);
  if (!node || !['top', 'bottom'].includes(side)) return;
  const bp = { phone: 'mobile', tablet: 'tablet' }[state.device] || 'desktop';
  node.data = node.data || {};
  const design = node.data._design || {};
  const custom = design.custom || {};
  const spacing = { ...(custom[prop] || {}) };
  spacing[bp] = { ...(spacing[bp] || {}), [side]: `${Math.max(0, Math.round(Number(px) || 0))}px` };
  node.data._design = { ...design, custom: { ...custom, on: true, [prop]: spacing } };
  markDirty();
  renderInspector();
}

/** A section is locked when its settings say so, or (unless overridden) when it is a stock section with slots. */
export function isLocked(node) {
  const flag = node?.data?._settings?.locked;
  if (typeof flag === 'boolean') return flag;
  return node?.block_type?.category === 'sections' && (node.block_type.schema?.slots || []).length > 0;
}

export function unlockPromptOff() {
  try {
    return localStorage.getItem(UNLOCK_KEY) === 'off';
  } catch {
    return false;
  }
}

/** Gentle prompt before changing the contents of a locked section. Resolves true to go ahead. */
export function ensureUnlocked(parentId) {
  const parent = findBlock(parentId);
  if (!parent || !isLocked(parent)) return Promise.resolve(true);
  if (state.mode === 'pro' && unlockPromptOff()) return Promise.resolve(true);
  const dialog = document.getElementById('modal-unlock');
  const never = document.getElementById('unlock-never');
  never.checked = false;
  document.getElementById('unlock-name').textContent = parent.block_type?.name || 'section';
  return new Promise((resolve) => {
    const finish = (ok) => {
      dialog.removeEventListener('close', onClose);
      if (ok) {
        parent.data = parent.data || {};
        parent.data._settings = { ...(parent.data._settings || {}), locked: false };
        if (state.mode === 'pro' && never.checked) {
          try {
            localStorage.setItem(UNLOCK_KEY, 'off');
          } catch {
            /* storage can be unavailable */
          }
        }
      }
      resolve(ok);
    };
    const onClose = () => finish(dialog.returnValue === 'unlock');
    dialog.returnValue = 'cancel';
    dialog.addEventListener('close', onClose);
    dialog.showModal();
  });
}

export function setBlockVariant(id, name, value) {
  const node = findBlock(id);
  if (!node) return;
  node.data = node.data || {};
  node.data._variants = { ...(node.data._variants || {}), [name]: value };
  markDirty();
}

export function blockAction({ id, action, src }) {
  if (action === 'up') moveBlock(id, -1);
  else if (action === 'down') moveBlock(id, 1);
  else if (action === 'duplicate') duplicateBlock(id);
  else if (action === 'copy') copyBlock(id, false);
  else if (action === 'remove') removeBlock(id);
  else if (action === 'image') changeBlockImage(id, src);
  else if (action === 'edit-global') {
    const node = findBlock(id);
    if (node) editGlobal(Number(node.data?.section_id));
  }
}

/** The image field a clicked or dropped image belongs to: the one whose value matches `src`, else the first. */
export function imageFieldOf(node, src) {
  const fields = (node?.block_type?.schema?.fields || []).filter((f) => f.type === 'image');
  if (!fields.length) return null;
  const base = (v) => String(v || '').split('?')[0].split('/').pop();
  return fields.find((f) => src && base(node.data?.[f.name]) === base(src)) || fields[0];
}

/** Set an image field and refresh the canvas (unlike typed text, an image change needs a re-render). */
export function setBlockImage(node, field, url) {
  node.data = node.data || {};
  if (node.data[field.name] === url) return;
  node.data[field.name] = url;
  markDirty();
  if (String(state.selectedId) === String(node.id)) renderWrite();
}

/** Swap an image: pick the field whose value matches the clicked src, else the first image field. */
export function changeBlockImage(id, src) {
  const node = findBlock(id);
  const field = imageFieldOf(node, src);
  if (!field) return;
  pickMedia((url) => setBlockImage(node, field, url));
}

export function cropLabel(width) {
  if (width <= CROP_BREAKPOINTS.sm) return 'small crop';
  if (width <= CROP_BREAKPOINTS.md) return 'medium crop';
  return 'full image';
}

export function setDevice(device, { remember = true } = {}) {
  if (!DEVICES[device]) return;
  state.device = device;
  document.body.dataset.device = device;
  document.querySelectorAll('.preview-widths button').forEach((b) => {
    const on = b.dataset.device === device;
    b.classList.toggle('is-active', on);
    b.setAttribute('aria-pressed', on ? 'true' : 'false');
  });
  document.getElementById('preview-frame').closest('.preview-stage')?.classList.toggle('is-device', device !== 'desktop');
  fitPreview();
  if (remember) {
    try {
      localStorage.setItem(DEVICE_KEY, device);
    } catch {
      /* storage can be unavailable */
    }
  }
  updatePreviewSize();
  emitStudio('device', device);
}

/**
 * Phone and tablet previews keep their real width, so the page's media queries (and the focal-crop
 * breakpoints) match a device even when the canvas pane is narrower; the frame is scaled down to fit.
 */
export function fitPreview() {
  const frame = document.getElementById('preview-frame');
  const stage = document.getElementById('preview-stage');
  if (!frame || !stage) return;
  const css = DEVICES[state.device];
  if (state.device === 'desktop') {
    Object.assign(frame.style, { width: css, height: '', transform: '', transformOrigin: '', flex: '' });
  } else {
    const room = stage.clientWidth - 24;
    const scale = Math.min(1, room > 0 ? room / parseInt(css, 10) : 1);
    Object.assign(frame.style, {
      width: css,
      flex: 'none',
      transformOrigin: 'top center',
      transform: scale < 1 ? `scale(${scale})` : '',
      height: scale < 1 ? `${Math.floor(stage.clientHeight / scale)}px` : '',
    });
  }
  updatePreviewSize();
}

export function updatePreviewSize() {
  const label = document.getElementById('preview-size');
  const stage = document.getElementById('preview-stage');
  if (!label || !stage) return;
  // Worked out from the target width: the frame itself animates between sizes.
  const room = Math.max(0, stage.clientWidth - 24);
  const width = state.device === 'desktop' ? room : parseInt(DEVICES[state.device], 10);
  const scale = state.device === 'desktop' || !room ? 1 : Math.min(1, room / width);
  const zoom = scale < 0.995 ? ` · shown at ${Math.round(scale * 100)}%` : '';
  label.textContent = width ? `${width}px${zoom} · ${cropLabel(width)}` : '';
}
