import { api, apiUrl, upload, showStatus } from './api.js';

/**
 * Media Manager for the studio: the Media workspace, the library picker, and the detail dialog.
 * One instance is created by admin.js. Plugins reach it through sneeze.studio.pickMedia and
 * sneeze.studio.uploadMedia.
 */

const PAGE_SIZE = 60;
const UPLOAD_CONCURRENCY = 3;
const TYPE_LABELS = { image: 'Image', video: 'Video', audio: 'Audio', document: 'PDF', font: 'Font', other: 'File' };

function esc(value) {
  return String(value ?? '')
    .replace(/&/g, '&amp;')
    .replace(/</g, '&lt;')
    .replace(/>/g, '&gt;')
    .replace(/"/g, '&quot;');
}

function formatBytes(bytes) {
  const n = Number(bytes) || 0;
  if (n < 1024) return `${n} B`;
  if (n < 1024 * 1024) return `${(n / 1024).toFixed(1)} KB`;
  return `${(n / 1024 / 1024).toFixed(1)} MB`;
}

function formatDate(value) {
  if (!value) return '';
  // SQLite datetime('now') is UTC without a zone marker.
  const date = new Date(/[zZ]|[+-]\d\d:?\d\d$/.test(String(value)) ? String(value) : `${String(value).replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? String(value) : date.toLocaleDateString();
}

function splitTags(text) {
  return String(text || '')
    .split(',')
    .map((tag) => tag.trim())
    .filter(Boolean);
}

function hasFiles(event) {
  return Array.from(event.dataTransfer?.types || []).includes('Files');
}

function thumbUrl(item) {
  if (item.thumb) return apiUrl(item.thumb);
  return item.type === 'image' ? item.url : '';
}

export function createMediaManager({ toast, pageFile = (slug) => slug }) {
  const $ = (id) => document.getElementById(id);

  const library = { folders: [], tags: [], limits: null, counts: { all: 0, unfiled: 0 } };
  const view = {
    folder: 'all', // 'all', 'none', or a folder id
    tag: '',
    q: '',
    type: '',
    sort: 'newest',
    mode: 'grid',
    items: [],
    total: 0,
    selected: new Set(),
    loadToken: 0,
  };
  const pickState = {
    resolve: null, items: [], total: 0, q: '', type: '', folder: 'all', token: 0,
    // Multi-select (options.multiple): chosen items in the order they were chosen, and the last one clicked for Shift ranges.
    multiple: false, max: 0, chosen: [], anchor: null,
  };
  const detail = { item: null, usedOn: null, token: 0, list: [], focal: null, crops: {} };
  const CROP_RATIOS = [['', 'Same as image'], ['1/1', 'Square 1:1'], ['4/5', 'Portrait 4:5'], ['3/4', 'Portrait 3:4'], ['16/9', 'Wide 16:9'], ['4/3', 'Landscape 4:3']];
  let bound = false;

  // ---- Library data ---------------------------------------------------------------------

  async function loadLibrary() {
    const data = await api('api/media/library');
    library.folders = data.folders || [];
    library.tags = data.tags || [];
    library.limits = data.limits || null;
    library.counts = data.counts || { all: 0, unfiled: 0 };
    renderFolders();
    renderTagCloud();
    fillFolderSelects();
    $('media-tag-options').innerHTML = library.tags.map((t) => `<option value="${esc(t.tag)}"></option>`).join('');
  }

  function folderOptions(selected, { all, none, noneLabel = 'No folder' } = {}) {
    const rows = [];
    if (all) rows.push(`<option value="all">All folders</option>`);
    if (none) rows.push(`<option value="none">${esc(noneLabel)}</option>`);
    for (const folder of library.folders) {
      const pad = ' '.repeat(folder.depth);
      rows.push(`<option value="${folder.id}">${pad}${esc(folder.name)}</option>`);
    }
    const html = rows.join('');
    return { html, selected: String(selected ?? '') };
  }

  function fillSelect(select, selected, options) {
    if (!select) return;
    const { html } = folderOptions(selected, options);
    select.innerHTML = html;
    select.value = String(selected ?? '');
    if (select.value !== String(selected ?? '')) select.selectedIndex = 0;
  }

  function fillFolderSelects() {
    fillSelect($('media-pick-folder'), pickState.folder, { all: true, none: true, noneLabel: 'Unfiled' });
    const bulk = $('media-bulk-folder');
    const bulkValue = bulk.value;
    bulk.innerHTML = `<option value="">Move to…</option>${folderOptions('', { none: true, noneLabel: 'No folder' }).html}`;
    bulk.value = bulkValue;
    if (bulk.value !== bulkValue) bulk.value = '';
    if (detail.item) fillSelect($('media-detail-folder'), detail.item.folder_id ?? 'none', { none: true });
  }

  function renderFolders() {
    const nav = $('media-folders');
    const link = (key, label, count, depth = 0, folder = null) => {
      const active = String(view.folder) === String(key);
      return `<div class="media-folder${active ? ' is-active' : ''}" style="--depth:${depth}" data-folder="${key}">`
        + `<button type="button" class="media-folder__name" data-folder-open="${key}">${esc(label)}</button>`
        + `<span class="media-folder__count">${count}</span>`
        + (folder && active
          ? `<button type="button" class="media-folder__tool" data-folder-rename="${folder.id}" title="Rename folder" aria-label="Rename folder">Rename</button>`
            + `<button type="button" class="media-folder__tool" data-folder-delete="${folder.id}" title="Delete folder (files move up)" aria-label="Delete folder">Delete</button>`
          : '')
        + '</div>';
    };
    nav.innerHTML = link('all', 'All files', library.counts.all)
      + link('none', 'Unfiled', library.counts.unfiled)
      + library.folders.map((f) => link(f.id, f.name, f.count, f.depth + 1, f)).join('');
  }

  function renderTagCloud() {
    const cloud = $('media-tagcloud');
    if (!library.tags.length) {
      cloud.innerHTML = '<span class="muted">No tags yet.</span>';
      return;
    }
    cloud.innerHTML = library.tags.map((t) => (
      `<button type="button" class="media-tag${view.tag === t.tag ? ' is-active' : ''}" data-tag="${esc(t.tag)}">${esc(t.tag)} <span>${t.count}</span></button>`
    )).join('');
  }

  // ---- Listing --------------------------------------------------------------------------

  function queryString(filter, offset) {
    const params = new URLSearchParams();
    if (filter.folder && filter.folder !== 'all') params.set('folder', String(filter.folder));
    if (filter.tag) params.set('tag', filter.tag);
    if (filter.q) params.set('q', filter.q);
    if (filter.type) params.set('type', filter.type);
    if (filter.sort) params.set('sort', filter.sort);
    params.set('limit', String(PAGE_SIZE));
    params.set('offset', String(offset));
    return params.toString();
  }

  async function loadItems(reset = true) {
    const token = ++view.loadToken;
    const offset = reset ? 0 : view.items.length;
    let data;
    try {
      data = await api(`api/media?${queryString(view, offset)}`);
    } catch (e) {
      showStatus(toast, e.message, true);
      return;
    }
    if (token !== view.loadToken) return;
    view.items = reset ? data.items : view.items.concat(data.items);
    view.total = data.total;
    const known = new Set(view.items.map((item) => item.id));
    view.selected.forEach((id) => { if (!known.has(id)) view.selected.delete(id); });
    renderItems();
  }

  function emptyMessage(filtered) {
    return filtered ? 'No files match. Clear the search or filters.' : 'Nothing here yet. Drop files on this page to upload them.';
  }

  function renderItems() {
    const grid = $('media-grid');
    grid.className = `media-grid${view.mode === 'list' ? ' media-grid--list' : ''}`;
    grid.innerHTML = '';
    view.items.forEach((item) => grid.appendChild(card(item, { select: true })));
    const empty = $('media-empty');
    const filtered = Boolean(view.q || view.tag || view.type || view.folder !== 'all');
    empty.textContent = emptyMessage(filtered);
    empty.classList.toggle('hidden', view.items.length > 0);
    $('media-more').classList.toggle('hidden', view.items.length >= view.total);
    renderBulk();
  }

  function card(item, { select = false, pick = false } = {}) {
    const wrap = document.createElement('div');
    wrap.className = 'media-item';
    wrap.dataset.id = String(item.id);
    if (select && view.selected.has(item.id)) wrap.classList.add('is-selected');

    const open = document.createElement('button');
    open.type = 'button';
    open.className = 'media-item__open';
    const thumb = thumbUrl(item);
    const preview = thumb
      ? `<img src="${esc(thumb)}" alt="${esc(item.alt)}" loading="lazy" decoding="async">`
      : `<div class="media-item__file">${esc(item.ext ? item.ext.toUpperCase() : TYPE_LABELS[item.type] || 'File')}</div>`;
    const dims = item.width && item.height ? ` · ${item.width}×${item.height}` : '';
    const meta = `${esc(TYPE_LABELS[item.type] || 'File')} · ${esc(formatBytes(item.size))}${dims}`;
    const tags = item.tags?.length ? `<span class="media-item__tags">${item.tags.map((t) => esc(t)).join(', ')}</span>` : '';
    const draft = item.published ? '' : ' <span class="media-item__draft">draft</span>';
    open.innerHTML = `${preview}<span class="media-item__name">${esc(item.title || item.filename)}${draft}</span>`
      + `<span class="media-item__meta">${meta}</span>${tags}`;
    open.addEventListener('click', (event) => {
      if (pick && pickState.multiple) {
        pickClick(item, event.shiftKey);
      } else if (pick) {
        finishPick(item);
      } else if (select && view.selected.size > 0) {
        toggleSelected(item.id, wrap);
      } else {
        openDetail(item, view.items);
      }
    });
    wrap.appendChild(open);
    if (pick && pickState.multiple) {
      open.setAttribute('aria-pressed', 'false');
      paintPicked(wrap, item.id);
    }

    if (select) {
      const check = document.createElement('input');
      check.type = 'checkbox';
      check.className = 'media-item__check';
      check.checked = view.selected.has(item.id);
      check.setAttribute('aria-label', `Select ${item.filename}`);
      check.addEventListener('click', (event) => event.stopPropagation());
      check.addEventListener('change', () => toggleSelected(item.id, wrap, check.checked));
      wrap.appendChild(check);

      wrap.draggable = true;
      wrap.addEventListener('dragstart', (event) => {
        if (!view.selected.has(item.id)) {
          view.selected = new Set([item.id]);
          renderItems();
        }
        event.dataTransfer.setData('application/x-sneeze-media', JSON.stringify([...view.selected]));
        event.dataTransfer.effectAllowed = 'move';
      });
    }
    return wrap;
  }

  function toggleSelected(id, wrap, force) {
    const on = force ?? !view.selected.has(id);
    if (on) view.selected.add(id);
    else view.selected.delete(id);
    wrap.classList.toggle('is-selected', on);
    const check = wrap.querySelector('.media-item__check');
    if (check) check.checked = on;
    renderBulk();
  }

  function renderBulk() {
    const bar = $('media-bulk');
    const count = view.selected.size;
    bar.classList.toggle('hidden', count === 0);
    $('media-bulk-count').textContent = `${count} selected`;
  }

  async function refresh({ keepSelection = true } = {}) {
    if (!keepSelection) view.selected.clear();
    await Promise.all([loadLibrary(), loadItems(true)]);
  }

  // ---- Uploads --------------------------------------------------------------------------

  function acceptable(file) {
    const limits = library.limits;
    if (!limits) return null;
    const ext = (file.name.split('.').pop() || '').toLowerCase();
    if (file.size === 0) return 'The file is empty';
    if (!limits.extensions.includes(ext)) return 'File type not allowed';
    const allowed = limits.type_max_bytes?.[limits.extension_types?.[ext]] ?? limits.max_bytes;
    if (file.size > Math.max(allowed, limits.max_bytes)) return `Too large (max ${formatBytes(Math.max(allowed, limits.max_bytes))})`;
    return null;
  }

  /**
   * Send a file the server cannot take in one request in pieces of limits.chunk_bytes. The pieces go one
   * after the other; the answer to the last one is the stored item. Progress counts bytes across all pieces.
   */
  async function uploadChunked(file, fields, { onProgress, signal } = {}) {
    const size = library.limits.chunk_bytes;
    const total = Math.ceil(file.size / size);
    const uploadId = Array.from(crypto.getRandomValues(new Uint8Array(16)), (b) => b.toString(16).padStart(2, '0')).join('');
    let data = null;
    for (let index = 0; index < total; index += 1) {
      const body = new FormData();
      body.append('upload_id', uploadId);
      body.append('index', String(index));
      body.append('total', String(total));
      body.append('size', String(file.size));
      body.append('name', file.name);
      for (const [key, value] of Object.entries(fields)) body.append(key, value);
      body.append('chunk', file.slice(index * size, (index + 1) * size), `${index}.part`);
      data = await upload('api/media/chunk', body, {
        signal,
        onProgress: (part) => onProgress?.(Math.min(0.99, (index + part) / total)),
      });
    }
    onProgress?.(1);
    return data;
  }

  /**
   * Upload files with progress. Returns the stored items (duplicates included, flagged).
   * options.folderId and options.tags apply to every file; options.list is the element that
   * shows the queue.
   */
  async function uploadFiles(fileList, options = {}) {
    const files = Array.from(fileList || []).filter((file) => file && file.size !== undefined);
    if (!files.length) return [];
    if (!library.limits) {
      try {
        await loadLibrary();
      } catch {
        /* the server answers for each file below */
      }
    }
    const list = options.list || $('media-uploads');
    list.classList.remove('hidden');
    const results = [];
    const queue = files.map((file) => makeUploadRow(list, file));
    let next = 0;

    const worker = async () => {
      while (next < queue.length) {
        const job = queue[next++];
        const problem = acceptable(job.file);
        if (problem) {
          job.fail(problem);
          continue;
        }
        const fields = {};
        if (options.folderId) fields.folder_id = String(options.folderId);
        if (options.tags?.length) fields.tags = options.tags.join(',');
        job.start();
        try {
          let data;
          if (library.limits && job.file.size > library.limits.max_bytes) {
            data = await uploadChunked(job.file, fields, { onProgress: job.progress, signal: job.controller.signal });
          } else {
            const body = new FormData();
            body.append('file', job.file);
            for (const [key, value] of Object.entries(fields)) body.append(key, value);
            data = await upload('api/media', body, { onProgress: job.progress, signal: job.controller.signal });
          }
          job.done(data.item, data.duplicate);
          results.push(data.item);
        } catch (e) {
          if (e.name === 'AbortError') job.cancelled();
          else job.fail(e.message);
        }
      }
    };
    await Promise.all(Array.from({ length: Math.min(UPLOAD_CONCURRENCY, queue.length) }, worker));

    const stored = results.filter((item) => !item.duplicate).length;
    const dupes = results.length - stored;
    if (results.length) {
      const parts = [];
      if (stored) parts.push(`Uploaded ${stored} ${stored === 1 ? 'file' : 'files'}`);
      if (dupes) parts.push(`${dupes} already in the library`);
      showStatus(toast, parts.join(', '));
      options.onDone?.(results);
    }
    return results;
  }

  function makeUploadRow(list, file) {
    const row = document.createElement('div');
    row.className = 'media-upload';
    row.innerHTML = '<span class="media-upload__name"></span><span class="media-upload__state muted">Waiting</span>'
      + '<span class="media-upload__bar"><span></span></span>'
      + '<button type="button" class="media-upload__x" aria-label="Dismiss">&times;</button>';
    row.querySelector('.media-upload__name').textContent = `${file.name} (${formatBytes(file.size)})`;
    const state = row.querySelector('.media-upload__state');
    const bar = row.querySelector('.media-upload__bar span');
    const controller = new AbortController();
    const dismiss = () => {
      controller.abort();
      row.remove();
      if (!list.children.length) list.classList.add('hidden');
    };
    row.querySelector('.media-upload__x').addEventListener('click', dismiss);
    list.appendChild(row);
    const finish = (className, text) => {
      row.classList.add(className);
      state.textContent = text;
      if (className === 'is-done') setTimeout(() => row.isConnected && dismiss(), 4000);
    };
    return {
      file,
      controller,
      start() {
        state.textContent = 'Uploading…';
      },
      progress(fraction) {
        bar.style.width = `${Math.round(fraction * 100)}%`;
        state.textContent = fraction >= 1 ? 'Processing…' : `${Math.round(fraction * 100)}%`;
      },
      done(item, duplicate) {
        bar.style.width = '100%';
        finish('is-done', duplicate ? 'Already in the library' : 'Done');
      },
      fail(message) {
        finish('is-failed', message);
      },
      cancelled() {
        row.remove();
        if (!list.children.length) list.classList.add('hidden');
      },
    };
  }

  function currentFolderId() {
    return typeof view.folder === 'number' || /^\d+$/.test(String(view.folder)) ? Number(view.folder) : 0;
  }

  async function uploadToCurrent(files) {
    await uploadFiles(files, {
      folderId: currentFolderId(),
      tags: view.tag ? [view.tag] : [],
      onDone: () => refresh(),
    });
  }

  // ---- Detail dialog --------------------------------------------------------------------

  async function openDetail(item, list = []) {
    const token = ++detail.token;
    detail.item = item;
    detail.usedOn = null;
    detail.list = list.length ? list : [item];
    const dialog = $('modal-media-detail');
    renderDetail(item);
    if (!dialog.open) dialog.showModal();
    try {
      const data = await api(`api/media/${item.id}/usage`);
      if (token !== detail.token) return;
      detail.usedOn = data.used_on || [];
      renderUsage(detail.usedOn);
    } catch (e) {
      if (token !== detail.token) return;
      $('media-detail-usage').innerHTML = `<li class="muted">${esc(e.message)}</li>`;
    }
    $('btn-media-delete').disabled = false;
  }

  function renderDetail(item) {
    $('media-detail-name').textContent = item.title || item.filename;
    $('media-detail-filename').value = item.filename;
    $('media-detail-title').value = item.title || '';
    $('media-detail-alt').value = item.alt || '';
    $('media-detail-alt-field').classList.toggle('hidden', item.type !== 'image');
    detail.focal = item.focal || null;
    detail.crops = JSON.parse(JSON.stringify(item.crops || {}));
    $('media-detail-focus-field').classList.toggle('hidden', item.type !== 'image');
    for (const select of document.querySelectorAll('#media-detail-focus-field select[data-crop]')) {
      select.innerHTML = CROP_RATIOS.map(([value, label]) => `<option value="${value}">${label}</option>`).join('');
      select.value = cropRatioOf(item, detail.crops[select.dataset.crop]);
    }
    $('media-detail-caption').value = item.caption || '';
    fillSelect($('media-detail-folder'), item.folder_id ?? 'none', { none: true });
    $('media-detail-tags').value = (item.tags || []).join(', ');
    const dims = item.width && item.height ? `${item.width} × ${item.height} px · ` : '';
    $('media-detail-meta').textContent = `${item.mime} · ${dims}${formatBytes(item.size)} · uploaded ${formatDate(item.created_at)} · ${item.published ? 'on the site' : 'not published yet'}`;
    $('media-detail-path').value = item.path;
    const download = $('btn-media-download');
    download.href = item.url;
    download.setAttribute('download', item.filename);
    $('media-detail-usage').innerHTML = '<li class="muted">Checking pages…</li>';
    $('btn-media-delete').disabled = true;
    renderPreview(item);
    const index = detail.list.findIndex((entry) => entry.id === item.id);
    $('media-detail-pos').textContent = detail.list.length > 1 && index >= 0 ? `${index + 1} of ${detail.list.length}` : '';
    $('media-detail-prev').disabled = index <= 0;
    $('media-detail-next').disabled = index < 0 || index >= detail.list.length - 1;
  }

  function renderPreview(item) {
    const box = $('media-detail-preview');
    const url = `${item.url}`;
    box.className = `media-detail__preview media-detail__preview--${item.type}`;
    if (item.type === 'image') {
      box.innerHTML = `<div class="media-focus__stage"><img src="${esc(url)}" alt="${esc(item.alt)}"><span class="media-focus__crop" data-crop-box="md" hidden></span><span class="media-focus__crop" data-crop-box="sm" hidden></span><span class="media-focus__dot" hidden></span></div>`;
      drawFocus();
    } else if (item.type === 'video') {
      box.innerHTML = `<video controls preload="metadata" src="${esc(url)}"></video>`;
    } else if (item.type === 'audio') {
      box.innerHTML = `<audio controls preload="metadata" src="${esc(url)}"></audio>`;
    } else if (item.type === 'document') {
      box.innerHTML = `<iframe src="${esc(url)}" title="${esc(item.filename)}"></iframe>`;
    } else if (item.type === 'font') {
      const family = `mm-font-${item.id}`;
      box.innerHTML = `<div class="media-detail__font" style="font-family:'${family}',serif">Aa Bb Cc 123<br>The quick brown fox jumps over the lazy dog.</div>`;
      try {
        new FontFace(family, `url(${url})`).load().then((face) => document.fonts.add(face)).catch(() => {});
      } catch {
        /* the sample falls back to a serif */
      }
    } else {
      box.innerHTML = `<div class="media-item__file">${esc(item.ext.toUpperCase())}</div>`;
    }
  }

  function renderUsage(usedOn) {
    const list = $('media-detail-usage');
    if (!usedOn.length) {
      list.innerHTML = '<li class="muted">No pages use this file.</li>';
      return;
    }
    list.innerHTML = usedOn.map((page) => {
      if (page.ref) return `<li>${esc(page.title)} <span class="muted">(${esc(page.plugin_id)})</span></li>`;
      const where = page.live && page.draft ? 'live and in the draft' : page.live ? 'live page only' : 'draft only';
      return `<li>${esc(page.title)} <span class="muted">(${esc(pageFile(page.slug))}, ${where})</span></li>`;
    }).join('');
  }

  function stepDetail(delta) {
    const index = detail.list.findIndex((entry) => entry.id === detail.item?.id);
    const next = detail.list[index + delta];
    if (next) openDetail(next, detail.list);
  }

  function cropRatioOf(item, box) {
    if (!box || !item.width || !item.height) return '';
    const ratio = (box.w * item.width) / (box.h * item.height);
    for (const [value] of CROP_RATIOS) {
      if (!value) continue;
      const [a, b] = value.split('/').map(Number);
      if (Math.abs(a / b - ratio) < 0.02) return value;
    }
    return '';
  }

  // Largest box of the ratio that fits the image, centred on the focal point (or the middle).
  function cropBox(item, ratio) {
    if (!ratio || !item.width || !item.height) return null;
    const [a, b] = ratio.split('/').map(Number);
    const target = a / b;
    const current = item.width / item.height;
    let w = 100;
    let h = 100;
    if (target > current) h = (100 * current) / target;
    else w = (100 * target) / current;
    const fx = detail.focal ? detail.focal.x : 50;
    const fy = detail.focal ? detail.focal.y : 50;
    const x = Math.max(0, Math.min(100 - w, fx - w / 2));
    const y = Math.max(0, Math.min(100 - h, fy - h / 2));
    return { x: +x.toFixed(2), y: +y.toFixed(2), w: +w.toFixed(2), h: +h.toFixed(2) };
  }

  function recomputeCrops() {
    const item = detail.item;
    if (!item) return;
    detail.crops = {};
    for (const select of document.querySelectorAll('#media-detail-focus-field select[data-crop]')) {
      const box = cropBox(item, select.value);
      if (box) detail.crops[select.dataset.crop] = box;
    }
  }

  function drawFocus() {
    const stage = $('media-detail-preview').querySelector('.media-focus__stage');
    if (!stage) return;
    const dot = stage.querySelector('.media-focus__dot');
    dot.hidden = !detail.focal;
    if (detail.focal) {
      dot.style.left = `${detail.focal.x}%`;
      dot.style.top = `${detail.focal.y}%`;
    }
    for (const el of stage.querySelectorAll('[data-crop-box]')) {
      const box = detail.crops[el.dataset.cropBox];
      el.hidden = !box;
      if (box) Object.assign(el.style, { left: `${box.x}%`, top: `${box.y}%`, width: `${box.w}%`, height: `${box.h}%` });
    }
    $('media-detail-focal-label').textContent = detail.focal
      ? `Focal point ${Math.round(detail.focal.x)}% across, ${Math.round(detail.focal.y)}% down`
      : 'No focal point';
  }

  function setFocal(event) {
    const img = event.target.closest('.media-focus__stage img');
    if (!img) return;
    const rect = img.getBoundingClientRect();
    const x = Math.max(0, Math.min(100, ((event.clientX - rect.left) / rect.width) * 100));
    const y = Math.max(0, Math.min(100, ((event.clientY - rect.top) / rect.height) * 100));
    detail.focal = { x: +x.toFixed(2), y: +y.toFixed(2) };
    recomputeCrops();
    drawFocus();
  }

  async function saveDetail(event) {
    event.preventDefault();
    const item = detail.item;
    if (!item) return;
    const folder = $('media-detail-folder').value;
    const button = $('btn-media-save');
    button.disabled = true;
    try {
      const data = await api(`api/media/${item.id}`, {
        method: 'PUT',
        body: JSON.stringify({
          filename: $('media-detail-filename').value,
          title: $('media-detail-title').value,
          alt: $('media-detail-alt').value,
          caption: $('media-detail-caption').value,
          folder_id: folder === 'none' ? null : Number(folder),
          tags: splitTags($('media-detail-tags').value),
          ...(item.type === 'image' ? { focal: detail.focal, crops: detail.crops } : {}),
        }),
      });
      replaceInLists(data.item);
      detail.item = data.item;
      $('media-detail-name').textContent = data.item.title || data.item.filename;
      $('media-detail-tags').value = data.item.tags.join(', ');
      showStatus(toast, 'Saved');
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    } finally {
      button.disabled = false;
    }
  }

  function replaceInLists(updated) {
    for (const list of [view.items, detail.list, pickState.items]) {
      const index = list.findIndex((entry) => entry.id === updated.id);
      if (index >= 0) list[index] = updated;
    }
  }

  async function replaceFile(event) {
    const file = event.target.files?.[0];
    event.target.value = '';
    const item = detail.item;
    if (!file || !item) return;
    const problem = acceptable(file);
    if (problem) {
      showStatus(toast, problem, true);
      return;
    }
    if (!window.confirm(`Replace ${item.filename} with ${file.name}? Every page that uses it shows the new file after the next publish.`)) return;
    const body = new FormData();
    body.append('file', file);
    try {
      showStatus(toast, 'Replacing…');
      const data = await upload(`api/media/${item.id}/replace`, body);
      replaceInLists(data.item);
      detail.item = data.item;
      renderDetail(data.item);
      renderUsage(detail.usedOn || []);
      $('btn-media-delete').disabled = false;
      showStatus(toast, 'File replaced. Publish to update the live site.');
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function copyPath() {
    const value = $('media-detail-path').value;
    try {
      await navigator.clipboard.writeText(value);
      showStatus(toast, 'Path copied');
    } catch {
      $('media-detail-path').select();
      showStatus(toast, 'Press Ctrl+C to copy the path');
    }
  }

  async function deleteDetail() {
    const item = detail.item;
    if (!item) return;
    const usedOn = detail.usedOn;
    let message = `Delete ${item.filename}? It stays in the trash for 30 days.`;
    if (usedOn === null) {
      message = `Delete ${item.filename}? Sneeze could not check which pages use it. It stays in the trash for 30 days.`;
    } else if (usedOn.length) {
      const titles = usedOn.map((page) => page.title).join(', ');
      message = `${item.filename} is used on: ${titles}. Deleting it breaks the image or link on those pages, including the live site. Delete it anyway?`;
    }
    if (!window.confirm(message)) return;
    try {
      await api(`api/media/${item.id}`, { method: 'DELETE', body: JSON.stringify({ force: usedOn === null || usedOn.length > 0 }) });
      $('modal-media-detail').close();
      showStatus(toast, `Deleted ${item.filename}`);
      view.selected.delete(item.id);
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  // ---- Folders and bulk actions ---------------------------------------------------------

  async function newFolder() {
    const name = window.prompt('Folder name');
    if (!name || !name.trim()) return;
    try {
      const parent = currentFolderId() || null;
      const data = await api('api/media/folders', { method: 'POST', body: JSON.stringify({ name, parent_id: parent }) });
      view.folder = data.folder.id;
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function renameFolder(id) {
    const folder = library.folders.find((f) => f.id === id);
    const name = window.prompt('Folder name', folder?.name || '');
    if (!name || !name.trim() || name === folder?.name) return;
    try {
      await api(`api/media/folders/${id}`, { method: 'PUT', body: JSON.stringify({ name }) });
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function removeFolder(id) {
    const folder = library.folders.find((f) => f.id === id);
    if (!window.confirm(`Delete the folder "${folder?.name}"? Its files and subfolders move up one level. No file is deleted.`)) return;
    try {
      await api(`api/media/folders/${id}`, { method: 'DELETE' });
      if (String(view.folder) === String(id)) view.folder = folder?.parent_id ?? 'all';
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function bulk(action, extra = {}) {
    const ids = [...view.selected];
    if (!ids.length) return null;
    return api('api/media/bulk', { method: 'POST', body: JSON.stringify({ action, ids, ...extra }) });
  }

  async function moveSelected(folderValue) {
    try {
      await bulk('move', { folder_id: folderValue === 'none' || folderValue === '' ? null : Number(folderValue) });
      showStatus(toast, 'Moved');
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function tagSelected() {
    const tags = splitTags($('media-bulk-tags').value);
    if (!tags.length) return;
    try {
      await bulk('tag', { tags });
      $('media-bulk-tags').value = '';
      showStatus(toast, 'Tags added');
      await refresh();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
  }

  async function deleteSelected() {
    const ids = [...view.selected];
    if (!ids.length) return;
    if (!window.confirm(`Delete ${ids.length} ${ids.length === 1 ? 'file' : 'files'}? They stay in the trash for 30 days.`)) return;
    try {
      await bulk('delete', { force: false });
    } catch (e) {
      if (e.status !== 409) {
        showStatus(toast, e.message, true);
        return;
      }
      const used = Object.keys(e.data?.used_on || {}).length;
      if (!window.confirm(`${used} of the selected ${used === 1 ? 'file is' : 'files are'} used on pages. Deleting breaks the images or links there, including the live site. Delete anyway?`)) return;
      try {
        await bulk('delete', { force: true });
      } catch (err) {
        showStatus(toast, err.message, true);
        return;
      }
    }
    showStatus(toast, `Deleted ${ids.length} ${ids.length === 1 ? 'file' : 'files'}`);
    view.selected.clear();
    await refresh();
  }

  // ---- Picker ---------------------------------------------------------------------------

  const pickedIndex = (id) => pickState.chosen.findIndex((entry) => entry.id === id);

  /** Show whether one card in the picker is chosen, and its place in the order. */
  function paintPicked(wrap, id) {
    const index = pickedIndex(id);
    wrap.classList.toggle('is-selected', index >= 0);
    wrap.querySelector('.media-item__open')?.setAttribute('aria-pressed', index >= 0 ? 'true' : 'false');
    wrap.querySelector('.media-item__order')?.remove();
    if (index >= 0) {
      const badge = document.createElement('span');
      badge.className = 'media-item__order';
      badge.textContent = String(index + 1);
      badge.setAttribute('aria-hidden', 'true');
      wrap.appendChild(badge);
    }
  }

  function renderPickSelection() {
    for (const wrap of $('media-pick-grid').querySelectorAll('.media-item')) paintPicked(wrap, Number(wrap.dataset.id));
    const confirm = $('media-pick-confirm');
    const count = pickState.chosen.length;
    confirm.classList.toggle('hidden', !pickState.multiple);
    confirm.disabled = count === 0;
    confirm.textContent = count === 0 ? 'Add selected' : `Add ${count} selected`;
    const note = $('media-pick-count');
    note.classList.toggle('hidden', !pickState.multiple);
    note.textContent = pickState.max > 0 ? `${count} of ${pickState.max} selected` : `${count} selected`;
  }

  function pickAdd(item) {
    if (pickedIndex(item.id) >= 0) return true;
    if (pickState.max > 0 && pickState.chosen.length >= pickState.max) {
      showStatus(toast, `You can choose up to ${pickState.max}.`, true);
      return false;
    }
    pickState.chosen.push(item);
    return true;
  }

  /** Click or Enter/Space on a card in multi mode: toggle it; with Shift add every card between it and the last one clicked. */
  function pickClick(item, range) {
    const from = pickState.items.findIndex((entry) => entry.id === pickState.anchor);
    const to = pickState.items.findIndex((entry) => entry.id === item.id);
    if (range && from >= 0 && to >= 0) {
      const [a, b] = from < to ? [from, to] : [to, from];
      for (const entry of pickState.items.slice(a, b + 1)) {
        if (!pickAdd(entry)) break;
      }
    } else if (pickedIndex(item.id) >= 0) {
      pickState.chosen.splice(pickedIndex(item.id), 1);
    } else {
      pickAdd(item);
    }
    pickState.anchor = item.id;
    renderPickSelection();
  }

  function finishPick(item) {
    const resolve = pickState.resolve;
    pickState.resolve = null;
    $('modal-media-pick').close();
    resolve?.(item);
  }

  /**
   * Open the library picker. Resolves with the chosen item, or null when the dialog is closed
   * without a choice. options.type limits the types shown (image, video, audio, document, font).
   * options.multiple lets the person choose several (click toggles, Shift-click picks a range) and
   * resolves an array in the order chosen; options.max caps how many.
   */
  async function pick(options = {}) {
    const dialog = $('modal-media-pick');
    pickState.resolve?.(null);
    pickState.q = '';
    pickState.type = options.type || '';
    pickState.folder = 'all';
    pickState.multiple = options.multiple === true;
    pickState.max = pickState.multiple && Number(options.max) > 0 ? Math.floor(Number(options.max)) : 0;
    pickState.chosen = [];
    pickState.anchor = null;
    renderPickSelection();
    $('media-pick-search').value = '';
    $('media-pick-type').value = pickState.type;
    $('media-pick-uploads').classList.add('hidden');
    $('media-pick-uploads').innerHTML = '';
    const result = new Promise((resolve) => { pickState.resolve = resolve; });
    dialog.showModal();
    try {
      await loadLibrary();
    } catch (e) {
      showStatus(toast, e.message, true);
    }
    fillSelect($('media-pick-folder'), 'all', { all: true, none: true, noneLabel: 'Unfiled' });
    await loadPickItems(true);
    return result;
  }

  async function loadPickItems(reset) {
    const token = ++pickState.token;
    const offset = reset ? 0 : pickState.items.length;
    let data;
    try {
      data = await api(`api/media?${queryString({ ...pickState, tag: '', sort: 'newest' }, offset)}`);
    } catch (e) {
      showStatus(toast, e.message, true);
      return;
    }
    if (token !== pickState.token) return;
    pickState.items = reset ? data.items : pickState.items.concat(data.items);
    pickState.total = data.total;
    const grid = $('media-pick-grid');
    grid.innerHTML = '';
    pickState.items.forEach((item) => grid.appendChild(card(item, { pick: true })));
    if (pickState.multiple) renderPickSelection();
    const empty = $('media-pick-empty');
    empty.textContent = emptyMessage(Boolean(pickState.q || pickState.type || pickState.folder !== 'all'));
    empty.classList.toggle('hidden', pickState.items.length > 0);
    $('media-pick-more').classList.toggle('hidden', pickState.items.length >= pickState.total);
  }

  async function uploadFromPicker(files) {
    const folder = /^\d+$/.test(String(pickState.folder)) ? Number(pickState.folder) : 0;
    const results = await uploadFiles(files, {
      folderId: folder,
      list: $('media-pick-uploads'),
      onDone: () => {
        loadLibrary().catch(() => {});
        if ($('workspace-media').classList.contains('is-active')) loadItems(true);
      },
    });
    await loadPickItems(true);
    // One new file and nothing else to look at: use it, the way a native file picker would.
    const fresh = results.filter((item) => !item.duplicate);
    if (pickState.multiple) {
      fresh.forEach(pickAdd);
      renderPickSelection();
      return;
    }
    if (fresh.length === 1 && files.length === 1 && pickState.resolve) finishPick(fresh[0]);
  }

  // ---- Wiring ---------------------------------------------------------------------------

  function debounce(fn, ms) {
    let timer = 0;
    return (...args) => {
      clearTimeout(timer);
      timer = setTimeout(() => fn(...args), ms);
    };
  }

  function bind() {
    if (bound) return;
    bound = true;

    $('media-upload').addEventListener('change', (event) => {
      const files = Array.from(event.target.files || []);
      event.target.value = '';
      uploadToCurrent(files);
    });
    $('media-pick-upload').addEventListener('change', (event) => {
      const files = Array.from(event.target.files || []);
      event.target.value = '';
      uploadFromPicker(files);
    });
    $('media-new-folder').addEventListener('click', newFolder);

    $('media-folders').addEventListener('click', (event) => {
      const open = event.target.closest('[data-folder-open]');
      const rename = event.target.closest('[data-folder-rename]');
      const remove = event.target.closest('[data-folder-delete]');
      if (rename) renameFolder(Number(rename.dataset.folderRename));
      else if (remove) removeFolder(Number(remove.dataset.folderDelete));
      else if (open) {
        const key = open.dataset.folderOpen;
        view.folder = /^\d+$/.test(key) ? Number(key) : key;
        renderFolders();
        loadItems(true);
      }
    });
    $('media-folders').addEventListener('dragover', (event) => {
      if (event.target.closest('.media-folder') && Array.from(event.dataTransfer.types).includes('application/x-sneeze-media')) {
        event.preventDefault();
        event.target.closest('.media-folder').classList.add('is-drop');
      }
    });
    $('media-folders').addEventListener('dragleave', (event) => {
      event.target.closest('.media-folder')?.classList.remove('is-drop');
    });
    $('media-folders').addEventListener('drop', (event) => {
      const target = event.target.closest('.media-folder');
      if (!target) return;
      target.classList.remove('is-drop');
      const raw = event.dataTransfer.getData('application/x-sneeze-media');
      if (!raw) return;
      event.preventDefault();
      event.stopPropagation();
      const key = target.dataset.folder;
      if (key === 'all') return;
      moveSelected(key);
    });

    $('media-tagcloud').addEventListener('click', (event) => {
      const button = event.target.closest('[data-tag]');
      if (!button) return;
      view.tag = view.tag === button.dataset.tag ? '' : button.dataset.tag;
      renderTagCloud();
      loadItems(true);
    });

    const search = debounce(() => {
      view.q = $('media-search').value.trim();
      loadItems(true);
    }, 250);
    $('media-search').addEventListener('input', search);
    $('media-type').addEventListener('change', () => {
      view.type = $('media-type').value;
      loadItems(true);
    });
    $('media-sort').addEventListener('change', () => {
      view.sort = $('media-sort').value;
      loadItems(true);
    });
    document.querySelectorAll('[data-media-view]').forEach((button) => {
      button.addEventListener('click', () => {
        view.mode = button.dataset.mediaView;
        document.querySelectorAll('[data-media-view]').forEach((b) => b.classList.toggle('is-active', b === button));
        renderItems();
      });
    });
    $('media-more-btn').addEventListener('click', () => loadItems(false));

    $('media-bulk-move').addEventListener('click', () => {
      const value = $('media-bulk-folder').value;
      if (value !== '') moveSelected(value);
    });
    $('media-bulk-tag').addEventListener('click', tagSelected);
    $('media-bulk-delete').addEventListener('click', deleteSelected);
    $('media-bulk-clear').addEventListener('click', () => {
      view.selected.clear();
      renderItems();
    });

    $('media-detail-form').addEventListener('submit', saveDetail);
    $('media-detail-preview').addEventListener('click', setFocal);
    $('media-detail-focal-clear').addEventListener('click', () => {
      detail.focal = null;
      recomputeCrops();
      drawFocus();
    });
    for (const select of document.querySelectorAll('#media-detail-focus-field select[data-crop]')) {
      select.addEventListener('change', () => {
        recomputeCrops();
        drawFocus();
      });
    }
    $('media-replace').addEventListener('change', replaceFile);
    $('btn-media-copy').addEventListener('click', copyPath);
    $('btn-media-delete').addEventListener('click', deleteDetail);
    $('media-detail-prev').addEventListener('click', () => stepDetail(-1));
    $('media-detail-next').addEventListener('click', () => stepDetail(1));
    $('modal-media-detail').addEventListener('close', () => {
      detail.token++;
      $('media-detail-preview').innerHTML = '';
    });

    const pickSearch = debounce(() => {
      pickState.q = $('media-pick-search').value.trim();
      loadPickItems(true);
    }, 250);
    $('media-pick-search').addEventListener('input', pickSearch);
    $('media-pick-type').addEventListener('change', () => {
      pickState.type = $('media-pick-type').value;
      loadPickItems(true);
    });
    $('media-pick-folder').addEventListener('change', () => {
      pickState.folder = $('media-pick-folder').value;
      loadPickItems(true);
    });
    $('media-pick-more-btn').addEventListener('click', () => loadPickItems(false));
    $('media-pick-confirm').addEventListener('click', () => {
      if (pickState.chosen.length > 0) finishPick(pickState.chosen.slice());
    });
    $('modal-media-pick').addEventListener('close', () => {
      pickState.resolve?.(null);
      pickState.resolve = null;
    });

    bindDropAndPaste();
  }

  function bindDropAndPaste() {
    const drop = $('media-drop');
    let depth = 0;
    const workspaceActive = () => $('workspace-media').classList.contains('is-active') && !document.querySelector('dialog[open]');
    const pickerOpen = () => $('modal-media-pick').open;
    const reset = () => {
      depth = 0;
      drop.classList.add('hidden');
      $('modal-media-pick').classList.remove('is-dropping');
    };

    document.addEventListener('dragenter', (event) => {
      if (!hasFiles(event)) return;
      if (workspaceActive()) {
        depth++;
        drop.classList.remove('hidden');
      } else if (pickerOpen()) {
        $('modal-media-pick').classList.add('is-dropping');
      }
    });
    document.addEventListener('dragover', (event) => {
      if (hasFiles(event) && (workspaceActive() || pickerOpen())) event.preventDefault();
    });
    document.addEventListener('dragleave', (event) => {
      if (!hasFiles(event)) return;
      if (workspaceActive()) {
        depth = Math.max(0, depth - 1);
        if (depth === 0) drop.classList.add('hidden');
      } else if (!event.relatedTarget) {
        $('modal-media-pick').classList.remove('is-dropping');
      }
    });
    document.addEventListener('drop', (event) => {
      if (!hasFiles(event)) return;
      const inWorkspace = workspaceActive();
      const inPicker = pickerOpen();
      if (!inWorkspace && !inPicker) return;
      event.preventDefault();
      reset();
      const files = Array.from(event.dataTransfer.files || []);
      if (!files.length) return;
      if (inPicker) uploadFromPicker(files);
      else uploadToCurrent(files);
    });

    document.addEventListener('paste', (event) => {
      const files = Array.from(event.clipboardData?.files || []);
      if (!files.length) return;
      const field = event.target;
      if (field instanceof HTMLElement && field.closest('input[type="text"], textarea, [contenteditable="true"], .CodeMirror')) return;
      const named = files.map((file) => (file.name && file.name !== 'image.png'
        ? file
        : new File([file], `pasted-${new Date().toISOString().replace(/[:.]/g, '-')}.${(file.type.split('/')[1] || 'png').replace('jpeg', 'jpg')}`, { type: file.type })));
      if (pickerOpen()) {
        event.preventDefault();
        uploadFromPicker(named);
      } else if (workspaceActive()) {
        event.preventDefault();
        uploadToCurrent(named);
      }
    });
  }

  // ---- Public ---------------------------------------------------------------------------

  return {
    bind,
    /** Called whenever the Media workspace is shown. */
    async load() {
      bind();
      try {
        await refresh();
      } catch (e) {
        showStatus(toast, e.message, true);
      }
    },
    pick,
    /**
     * Upload files into the library from a plugin or the studio. Options: folderId, tags.
     * Resolves with the stored items.
     */
    async upload(files, options = {}) {
      bind();
      const items = await uploadFiles(files, { folderId: options.folderId, tags: options.tags, onDone: () => refresh().catch(() => {}) });
      return items;
    },
  };
}
