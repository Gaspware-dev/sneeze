import { api, showStatus } from './api.js';

// Settings → Site texts: the words the published site says on its own (form messages, "Back to top", ...).
// The studio stays English. An empty box means "use the language preset's text".

let items = [];

function $(id) {
  return document.getElementById(id);
}

function draw(preset) {
  const box = $('site-texts-fields');
  box.innerHTML = '';
  items.forEach((item) => {
    const field = document.createElement('div');
    field.className = 'contact-form__field';
    const label = document.createElement('label');
    label.htmlFor = `site-text-${item.key}`;
    label.textContent = item.label;
    const input = document.createElement('input');
    input.type = 'text';
    input.id = `site-text-${item.key}`;
    input.maxLength = 200;
    input.dataset.key = item.key;
    input.value = item.value || '';
    input.placeholder = preset === 'nb' ? item.nb : item.en;
    field.append(label, input);
    box.append(field);
  });
}

export async function loadSiteTexts() {
  const form = $('site-texts-form');
  if (!form) return;
  const { site_texts: data } = await api('api/site-texts');
  items = data.items;
  const select = $('site-texts-preset');
  select.innerHTML = '';
  Object.entries(data.presets).forEach(([code, name]) => {
    const opt = document.createElement('option');
    opt.value = code;
    opt.textContent = name;
    select.append(opt);
  });
  select.value = data.preset;
  draw(data.preset);
}

export function bindSiteTexts() {
  const form = $('site-texts-form');
  if (!form) return;
  $('site-texts-preset').addEventListener('change', (e) => {
    // Keep what was typed while the placeholders switch language.
    items.forEach((item) => {
      item.value = $(`site-text-${item.key}`)?.value || '';
    });
    draw(e.target.value);
  });
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = $('site-texts-status');
    const texts = {};
    form.querySelectorAll('[data-key]').forEach((input) => {
      if (input.value.trim() !== '') texts[input.dataset.key] = input.value;
    });
    try {
      const { site_texts: data } = await api('api/site-texts', {
        method: 'PUT',
        body: JSON.stringify({ preset: $('site-texts-preset').value, texts }),
      });
      items = data.items;
      draw(data.preset);
      showStatus(status, 'Saved. Publish all pages to update the site.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}
