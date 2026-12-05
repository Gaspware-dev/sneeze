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

function kb(bytes) {
  return `${Math.max(1, Math.round(bytes / 1024))} KB`;
}

/** Which uploaded files the pages seem to use. Unused ones are a download for every visitor. */
async function checkUsage() {
  const box = $('fonts-usage');
  box.textContent = 'Reading your pages…';
  try {
    const { usage } = await api('api/design/fonts/usage');
    box.textContent = '';
    if (!usage.files.length) {
      box.textContent = 'No font files uploaded yet.';
      return;
    }
    const head = document.createElement('p');
    head.textContent = `Read ${usage.pages} page${usage.pages === 1 ? '' : 's'}. Weights in use: ${usage.weights.join(', ')}${usage.italic ? ', plus italics' : ''}.`
      + (usage.unused_bytes ? ` ${kb(usage.unused_bytes)} of font files look unused.` : ' Every file looks used.');
    const list = document.createElement('ul');
    usage.files.forEach((f) => {
      const li = document.createElement('li');
      const range = f.weight_to > f.weight ? `${f.weight}–${f.weight_to}` : String(f.weight);
      li.textContent = `${f.used ? 'Used' : 'Unused'}: ${f.family} ${range} ${f.style} (${kb(f.bytes)})${f.used ? '' : ` — ${f.why}`}`;
      list.appendChild(li);
    });
    const note = document.createElement('p');
    note.textContent = 'This is an estimate from the pages’ CSS and HTML. Remove a file, publish, and look at the site before deleting it from the library.';
    box.append(head, list, note);
  } catch (error) {
    box.textContent = error.message;
  }
}

export function bindFonts(onSaved) {
  $('btn-fonts-usage')?.addEventListener('click', checkUsage);
  $('btn-fonts-google')?.addEventListener('click', async () => {
    const status = $('fonts-status');
    const family = $('fonts-google').value.trim();
    if (!family) return showStatus(status, 'Enter a family name first', true);
    showStatus(status, 'Downloading…');
    try {
      const { fonts } = await api('api/design/fonts/google', {
        method: 'POST',
        body: JSON.stringify({ family, weights: [400, 700], italic: $('fonts-google-italic').checked, subsets: ['latin'] }),
      });
      files = fonts.files;
      draw();
      drawSelects($('fonts-display').value, $('fonts-body').value);
      showStatus(status, `${family} is in your library. Pick it for headings or body text and save.`);
    } catch (error) {
      showStatus(status, error.message, true);
    }
  }, { once: false });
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
