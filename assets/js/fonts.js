import { api, showStatus, upload } from './api.js';

// Design → Your own fonts: .woff2 files from the media library with a family, weight and style, and the
// family used for headings and body text.

let files = [];

function $(id) {
  return document.getElementById(id);
}

function families() {
  return [...new Set(files.map((f) => f.family).filter(Boolean))];
}

function drawSelects(display, body) {
  [['fonts-display', display], ['fonts-body', body]].forEach(([id, value]) => {
    const select = $(id);
    select.innerHTML = '';
    const none = document.createElement('option');
    none.value = '';
    none.textContent = 'Keep the brand font';
    select.append(none);
    families().forEach((name) => {
      const opt = document.createElement('option');
      opt.value = name;
      opt.textContent = name;
      select.append(opt);
    });
    select.value = families().includes(value) ? value : '';
  });
}

function draw() {
  const box = $('fonts-files');
  box.innerHTML = '';
  files.forEach((file, index) => {
    const row = document.createElement('div');
    row.className = 'image-field';
    const name = document.createElement('code');
    name.textContent = file.missing ? `${file.name || 'file'} (missing)` : file.name;
    const family = document.createElement('input');
    family.type = 'text';
    family.value = file.family;
    family.maxLength = 60;
    family.setAttribute('aria-label', 'Family name');
    family.addEventListener('input', () => {
      file.family = family.value;
    });
    family.addEventListener('change', () => drawSelects($('fonts-display').value, $('fonts-body').value));
    const weight = document.createElement('select');
    weight.setAttribute('aria-label', 'Weight');
    for (let w = 100; w <= 900; w += 100) {
      const opt = document.createElement('option');
      opt.value = String(w);
      opt.textContent = String(w);
      weight.append(opt);
    }
    weight.value = String(file.weight);
    weight.addEventListener('change', () => {
      file.weight = Number(weight.value);
    });
    const style = document.createElement('select');
    style.setAttribute('aria-label', 'Style');
    ['normal', 'italic'].forEach((s) => {
      const opt = document.createElement('option');
      opt.value = s;
      opt.textContent = s;
      style.append(opt);
    });
    style.value = file.style;
    style.addEventListener('change', () => {
      file.style = style.value;
    });
    const remove = document.createElement('button');
    remove.type = 'button';
    remove.className = 'btn btn--ghost btn--sm';
    remove.textContent = 'Remove';
    remove.addEventListener('click', () => {
      files.splice(index, 1);
      draw();
      drawSelects($('fonts-display').value, $('fonts-body').value);
    });
    row.append(name, family, weight, style, remove);
    box.append(row);
  });
}

export async function loadFonts() {
  if (!$('fonts-files')) return;
  const { fonts } = await api('api/design/fonts');
  files = fonts.files;
  draw();
  drawSelects(fonts.display, fonts.body);
}

export function bindFonts(onSaved) {
  const input = $('fonts-upload');
  if (!input) return;
  const status = $('fonts-status');
  input.addEventListener('change', async () => {
    try {
      for (const file of input.files) {
        const body = new FormData();
        body.append('file', file);
        body.append('allow_duplicate', '1');
        const { item } = await upload('api/media', body);
        const stem = item.path.split('/').pop().replace(/\.woff2$/i, '');
        const guess = stem.replace(/[-_](regular|bold|italic|light|medium|semibold|black|\d{3}).*$/i, '').replace(/[-_]+/g, ' ');
        files.push({
          id: '',
          media_id: item.id,
          family: guess.trim().slice(0, 60) || 'Custom font',
          weight: /bold/i.test(stem) ? 700 : 400,
          style: /italic/i.test(stem) ? 'italic' : 'normal',
          name: item.path.split('/').pop(),
          missing: false,
        });
      }
      draw();
      drawSelects($('fonts-display').value, $('fonts-body').value);
      showStatus(status, 'Uploaded. Check the family names, then save.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
    input.value = '';
  });
  $('btn-save-fonts').addEventListener('click', async () => {
    try {
      const { fonts } = await api('api/design/fonts', {
        method: 'PUT',
        body: JSON.stringify({ files, display: $('fonts-display').value, body: $('fonts-body').value }),
      });
      files = fonts.files;
      draw();
      drawSelects(fonts.display, fonts.body);
      showStatus(status, 'Saved. Publish all pages to update the site.');
      if (onSaved) onSaved();
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}
