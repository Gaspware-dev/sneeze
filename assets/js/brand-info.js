// Plain-language names, "used for" notes and a live preview for the brand design tokens.
// Shared by the Studio Brand drawer and Design → Colors & fonts.

export const HEX = /^#[0-9a-f]{6}$/i;

/** Known color tokens: label, where it shows up, and the preview parts it drives (data-uses). */
export const COLOR_INFO = {
  brand: { label: 'Brand color', group: 'accent', note: 'Buttons, links, check marks and the “Brand” section background.' },
  'brand-dark': { label: 'Brand color (hover)', group: 'accent', note: 'Links and buttons while the pointer is over them.' },
  gold: { label: 'Highlight', group: 'accent', note: 'Small accents such as badges and stars.' },
  text: { label: 'Body text', group: 'text', note: 'Paragraphs and headings across the site.' },
  muted: { label: 'Muted text', group: 'text', note: 'Captions, intro lines, footer text and table captions.' },
  cream: { label: 'Page background', group: 'bg', note: 'The page itself and “Surface” sections.' },
  white: { label: 'Cards & fields', group: 'bg', note: 'Cards, form fields, the light header, and text on dark or brand sections.' },
  navy: { label: 'Dark sections', group: 'bg', note: 'Dark header and footer, “Dark” sections and secondary buttons.' },
  border: { label: 'Borders & dividers', group: 'line', note: 'Lines around cards, tables, form fields and separators.' },
};

export const GROUPS = [
  ['text', 'Text', 'Colors for reading.'],
  ['bg', 'Backgrounds', 'Page, cards and dark areas.'],
  ['accent', 'Accents', 'Buttons, links and highlights.'],
  ['line', 'Lines', 'Borders and dividers.'],
  ['other', 'Other colors', 'Custom colors you added. Use them as bg-name or text-name.'],
];

export const SHAPE_INFO = {
  'radius.md': { label: 'Corner roundness', note: 'Cards, buttons and form fields (px).', min: 0, max: 32 },
  'width.wrap': { label: 'Content width', note: 'Widest the page content grows on large screens (px).', min: 640, max: 1600, step: 20 },
};

export function colorInfo(name) {
  return COLOR_INFO[name] || { label: name, group: 'other', note: `Custom color. CSS variable --color-${name}.` };
}

function tag(name, cls, text) {
  const n = document.createElement(name);
  if (cls) n.className = cls;
  if (text != null) n.textContent = text;
  return n;
}

const px = (flat, key, fallback) => {
  const n = parseInt(String(flat[key] ?? ''), 10);
  return Number.isFinite(n) ? n : fallback;
};

/**
 * Live mini-site. Every part is tagged data-uses with the token(s) that style it, so a color row
 * can highlight exactly where it appears.
 */
export function renderPreview(root, flat) {
  const c = (k, d) => (HEX.test(String(flat[`color.${k}`] || '')) ? flat[`color.${k}`] : d);
  const r = `${px(flat, 'radius.md', 12)}px`;
  root.innerHTML = `
    <div class="bp" style="background:${c('cream', '#faf7f5')};color:${c('text', '#2c2438')};font-family:${flat['font.body'] || 'system-ui'}">
      <div class="bp__hdr" data-uses="navy white" style="background:${c('navy', '#2a2438')};color:${c('white', '#fff')}">
        <strong style="font-family:${flat['font.display'] || 'Georgia'}">Your site</strong><span>Home · About</span>
      </div>
      <div class="bp__body" data-uses="cream">
        <h4 data-uses="text" style="font-family:${flat['font.display'] || 'Georgia'}">A heading</h4>
        <p data-uses="text">Body text with a <a data-uses="brand brand-dark" style="color:${c('brand', '#d04c4c')}">link</a>.</p>
        <p data-uses="muted" style="color:${c('muted', '#5c5468')}">Muted intro or caption text.</p>
        <div class="bp__row">
          <span class="bp__btn" data-uses="brand white" style="background:${c('brand', '#d04c4c')};color:${c('white', '#fff')};border-radius:${r}">Button</span>
          <span class="bp__btn" data-uses="navy white" style="background:${c('navy', '#2a2438')};color:${c('white', '#fff')};border-radius:${r}">Secondary</span>
          <span class="bp__badge" data-uses="gold" style="background:${c('gold', '#c9a227')}">New</span>
        </div>
        <div class="bp__card" data-uses="white border" style="background:${c('white', '#fff')};border:1px solid ${c('border', '#e8ddd9')};border-radius:${r}">
          <span data-uses="text">A card</span>
          <hr data-uses="border" style="border:0;border-top:1px solid ${c('border', '#e8ddd9')}">
          <small data-uses="muted" style="color:${c('muted', '#5c5468')}">Lines are “Borders”</small>
        </div>
        <div class="bp__band" data-uses="brand white" style="background:${c('brand', '#d04c4c')};color:${c('white', '#fff')}">Brand section</div>
        <div class="bp__band" data-uses="navy white" style="background:${c('navy', '#2a2438')};color:${c('white', '#fff')}">Dark section</div>
      </div>
    </div>`;
}

export function highlightUses(root, token) {
  root.querySelectorAll('[data-uses]').forEach((n) => {
    n.classList.toggle('is-hl', !!token && n.dataset.uses.split(' ').includes(token));
  });
}

/**
 * Grouped color rows (swatch + plain name + "used for" note), corner/width controls and font pairs.
 * `flat` is the flattened token map and is mutated in place; `onChange(path)` fires per edit.
 */
export function renderColorRows(root, flat, { canEdit, onChange, preview }) {
  root.innerHTML = '';
  const entries = Object.entries(flat).filter(([k, v]) => k.startsWith('color.') && HEX.test(String(v)));
  let more = null;
  GROUPS.forEach(([key, title, hint]) => {
    const rows = entries.filter(([k]) => colorInfo(k.slice(6)).group === key);
    if (!rows.length) return;
    const section = tag('section', 'brand-group');
    section.append(tag('h5', 'brand-group__title', title), tag('p', 'muted brand-group__hint', hint));
    rows.forEach(([path, value]) => {
      const name = path.slice(6);
      const info = colorInfo(name);
      const row = tag('label', 'brand-row');
      const input = document.createElement('input');
      input.type = 'color';
      input.value = value;
      input.disabled = !canEdit();
      input.setAttribute('aria-label', info.label);
      const text = tag('span', 'brand-row__text');
      text.append(tag('strong', '', info.label), tag('small', 'muted', info.note));
      const hex = tag('code', 'brand-row__hex', value);
      input.addEventListener('input', () => {
        flat[path] = input.value;
        hex.textContent = input.value;
        onChange(path);
        if (preview) {
          renderPreview(preview, flat);
          highlightUses(preview, name);
        }
      });
      const hl = (on) => preview && highlightUses(preview, on ? name : '');
      row.addEventListener('mouseenter', () => hl(true));
      row.addEventListener('mouseleave', () => hl(false));
      input.addEventListener('focus', () => hl(true));
      input.addEventListener('blur', () => hl(false));
      row.append(input, text, hex);
      section.append(row);
    });
    if (key === 'line' || key === 'other') {
      // Borders and custom colors are rarely touched: keep them one click away.
      if (!more) {
        more = document.createElement('details');
        more.className = 'acc';
        more.append(tag('summary', '', 'More colors'));
        root.append(more);
      }
      more.append(section);
    } else {
      root.append(section);
    }
  });
}

/** Number controls for radius.md and width.wrap, when those tokens exist. */
export function renderShape(root, flat, { canEdit, onChange, preview }) {
  root.innerHTML = '';
  Object.entries(SHAPE_INFO).forEach(([path, info]) => {
    if (!(path in flat)) return;
    const value = px(flat, path, info.min);
    const row = tag('label', 'brand-row brand-row--range');
    const text = tag('span', 'brand-row__text');
    text.append(tag('strong', '', info.label), tag('small', 'muted', info.note));
    const range = document.createElement('input');
    range.type = 'range';
    range.min = info.min;
    range.max = info.max;
    range.step = info.step || 1;
    range.value = value;
    range.disabled = !canEdit();
    const out = tag('code', 'brand-row__hex', `${value}px`);
    range.addEventListener('input', () => {
      flat[path] = `${range.value}px`;
      out.textContent = `${range.value}px`;
      onChange(path);
      if (preview) renderPreview(preview, flat);
    });
    row.append(text, range, out);
    root.append(row);
  });
}

export const FONT_PAIRS = [
  { name: 'Classic serif', display: 'Georgia, "Times New Roman", serif', body: 'system-ui, "Segoe UI", sans-serif' },
  { name: 'Modern sans', display: 'system-ui, "Segoe UI", sans-serif', body: 'system-ui, "Segoe UI", sans-serif' },
  { name: 'Editorial', display: '"Palatino Linotype", Palatino, serif', body: 'Georgia, "Times New Roman", serif' },
  { name: 'Mono accent', display: 'ui-monospace, "SF Mono", Menlo, monospace', body: 'system-ui, "Segoe UI", sans-serif' },
];


/** Font pair buttons; picking one sets font.display and font.body. */
export function renderFonts(root, flat, { canEdit, onChange, preview }) {
  root.innerHTML = '';
  FONT_PAIRS.forEach((pair) => {
    const btn = tag('button', 'brand-font' + (flat['font.display'] === pair.display && flat['font.body'] === pair.body ? ' is-active' : ''));
    btn.type = 'button';
    btn.disabled = !canEdit();
    const name = tag('strong', '', pair.name);
    name.style.fontFamily = pair.display;
    btn.append(name, tag('span', '', 'Headings and body'));
    btn.addEventListener('click', () => {
      flat['font.display'] = pair.display;
      flat['font.body'] = pair.body;
      onChange('font.display');
      onChange('font.body');
      if (preview) renderPreview(preview, flat);
    });
    root.append(btn);
  });
}
