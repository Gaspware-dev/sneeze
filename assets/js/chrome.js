import { api, showStatus } from './api.js';
import { refreshCodeEditor, setCodeValue } from './editors.js';

// Header & footer editor (Design workspace).
// Each piece is either a layout preset with plain settings, or custom HTML.

const HEADER_LAYOUTS = [
  { id: 'classic', label: 'Classic', hint: 'Logo left, menu right' },
  { id: 'centered', label: 'Centered', hint: 'Logo centered, menu below' },
  { id: 'cta', label: 'With button', hint: 'Logo, menu and a button' },
  { id: 'minimal', label: 'Minimal', hint: 'Logo and a button, no menu' },
  { id: 'logotab', label: 'Logo tab', hint: 'Logo in a tab that overhangs the bar' },
];

const FOOTER_LAYOUTS = [
  { id: 'simple', label: 'Simple', hint: 'One line of text and links' },
  { id: 'columns', label: 'Columns', hint: 'About text and link columns' },
  { id: 'centered', label: 'Centered', hint: 'Site name, text and links centered' },
];

const HEADER_THEMES = [['dark', 'Dark'], ['light', 'Light'], ['brand', 'Brand color']];
const FOOTER_THEMES = [['light', 'Light'], ['dark', 'Dark']];
const MAX_COLUMNS = 4;
const MAX_SOCIAL = 8;
const SOCIAL_NETWORKS = [['facebook', 'Facebook'], ['instagram', 'Instagram'], ['youtube', 'YouTube'], ['linkedin', 'LinkedIn'], ['x', 'X'], ['tiktok', 'TikTok']];

const ed = {
  layout: null,
  pages: [],
  pickMedia: null,
  onSaved: null,
  bound: false,
};

function el(tag, attrs = {}, text = '') {
  const node = document.createElement(tag);
  Object.entries(attrs).forEach(([key, value]) => {
    if (value === false || value == null) return;
    if (key === 'class') node.className = value;
    else node.setAttribute(key, value === true ? '' : value);
  });
  if (text) node.textContent = text;
  return node;
}

let uid = 0;
function nextId(prefix) {
  uid += 1;
  return `${prefix}-${uid}`;
}

function field(labelText, control, hint = '') {
  const wrap = el('div', { class: 'contact-form__field' });
  if (!control.id) control.id = nextId('chrome-field');
  wrap.appendChild(el('label', { for: control.id }, labelText));
  wrap.appendChild(control);
  if (hint) wrap.appendChild(el('p', { class: 'muted chrome-editor__hint' }, hint));
  return wrap;
}

function textInput(value, onInput, attrs = {}) {
  const input = el('input', { type: 'text', ...attrs });
  input.value = value || '';
  input.addEventListener('input', () => onInput(input.value));
  return input;
}

function checkbox(labelText, checked, onChange) {
  const label = el('label', { class: 'toolchain-check' });
  const input = el('input', { type: 'checkbox' });
  input.checked = !!checked;
  input.addEventListener('change', () => onChange(input.checked));
  label.append(input, ` ${labelText}`);
  return label;
}

function selectInput(options, value, onChange) {
  const select = el('select');
  options.forEach(([v, label]) => {
    const opt = el('option', { value: v }, label);
    if (String(v) === String(value)) opt.selected = true;
    select.appendChild(opt);
  });
  select.addEventListener('change', () => onChange(select.value));
  return select;
}

function activePages() {
  return ed.pages.filter((p) => !p.archived_at);
}

/** Link target: a page (kept in sync with its slug) or a typed URL. */
function linkTarget(link, onChange) {
  const box = el('div', { class: 'chrome-link__target' });
  const options = [['', 'Custom URL…']].concat(activePages().map((p) => [String(p.id), `Page: ${p.title}`]));
  const url = el('input', { type: 'text', placeholder: 'https://… or contact.html', 'aria-label': 'Link URL' });
  url.value = link.url || '';
  const select = selectInput(options, link.page_id ? String(link.page_id) : '', (v) => {
    link.page_id = Number(v) || 0;
    url.classList.toggle('hidden', link.page_id > 0);
    onChange();
  });
  select.setAttribute('aria-label', 'Link target');
  url.classList.toggle('hidden', Number(link.page_id) > 0);
  url.addEventListener('input', () => {
    link.url = url.value;
    onChange();
  });
  box.append(select, url);
  return box;
}

function linksEditor(links, addLabel) {
  const wrap = el('div', { class: 'chrome-links' });
  const list = el('ul', { class: 'nav-editor__list chrome-links__list' });
  const render = () => {
    list.replaceChildren();
    links.forEach((link, i) => {
      const row = el('li', { class: 'nav-editor__row chrome-link' });
      const label = textInput(link.label, (v) => { link.label = v; }, {
        class: 'nav-editor__label', placeholder: 'Label', 'aria-label': 'Link label',
      });
      const ops = el('span', { class: 'nav-editor__ops' });
      const up = el('button', { type: 'button', class: 'btn btn--ghost btn--sm', title: 'Move up', 'aria-label': 'Move up' }, '↑');
      up.disabled = i === 0;
      up.addEventListener('click', () => {
        [links[i - 1], links[i]] = [links[i], links[i - 1]];
        render();
      });
      const remove = el('button', { type: 'button', class: 'btn btn--ghost btn--sm', title: 'Remove', 'aria-label': 'Remove link' }, '✕');
      remove.addEventListener('click', () => {
        links.splice(i, 1);
        render();
      });
      ops.append(up, remove);
      row.append(label, linkTarget(link, () => {}), ops);
      list.appendChild(row);
    });
  };
  const add = el('button', { type: 'button', class: 'btn btn--ghost btn--sm' }, addLabel);
  add.addEventListener('click', () => {
    links.push({ label: '', page_id: 0, url: '' });
    render();
    list.querySelector('li:last-child input')?.focus();
  });
  render();
  wrap.append(list, add);
  return wrap;
}

function layoutPicker(name, layouts, current, onPick) {
  const group = el('div', { class: 'chrome-layouts', role: 'radiogroup', 'aria-label': 'Layout' });
  layouts.forEach((layout) => {
    const id = nextId(`${name}-layout`);
    const label = el('label', { class: 'chrome-layout', for: id });
    const input = el('input', { type: 'radio', name: `${name}-layout`, id, value: layout.id });
    input.checked = layout.id === current;
    input.addEventListener('change', () => onPick(layout.id));
    const thumb = el('span', { class: `chrome-layout__thumb chrome-layout__thumb--${name}-${layout.id}`, 'aria-hidden': 'true' });
    for (let i = 0; i < 4; i += 1) thumb.appendChild(el('i'));
    const text = el('span', { class: 'chrome-layout__text' });
    text.append(el('strong', {}, layout.label), el('span', { class: 'muted' }, layout.hint));
    label.append(input, thumb, text);
    group.appendChild(label);
  });
  return group;
}

/** Social profile icons: a network and an https address each. */
function socialEditor(list) {
  const wrap = el('div', { class: 'chrome-links' });
  const draw = () => {
    wrap.replaceChildren();
    list.forEach((item, i) => {
      const row = el('div', { class: 'chrome-links__row' });
      const net = selectInput(SOCIAL_NETWORKS, item.network, (v) => { item.network = v; });
      net.setAttribute('aria-label', `Network for profile ${i + 1}`);
      const url = textInput(item.url, (v) => { item.url = v; }, { placeholder: 'https://…', 'aria-label': `Address for profile ${i + 1}` });
      const del = el('button', { type: 'button', class: 'btn btn--ghost btn--sm', 'aria-label': 'Remove profile' }, '✕');
      del.addEventListener('click', () => { list.splice(i, 1); draw(); });
      row.append(net, url, del);
      wrap.appendChild(row);
    });
    if (list.length < MAX_SOCIAL) {
      const add = el('button', { type: 'button', class: 'btn btn--ghost btn--sm' }, 'Add social profile');
      add.addEventListener('click', () => { list.push({ network: 'facebook', url: '' }); draw(); });
      wrap.appendChild(add);
    }
  };
  draw();
  return wrap;
}

function renderHeaderPreset() {
  const box = document.getElementById('chrome-header-preset');
  if (!box) return;
  const h = ed.layout.header;
  box.replaceChildren();
  box.appendChild(layoutPicker('header', HEADER_LAYOUTS, h.layout, (id) => {
    h.layout = id;
    renderHeaderPreset();
  }));

  const grid = el('div', { class: 'chrome-editor__grid' });
  grid.appendChild(field('Logo text', textInput(h.logo_text, (v) => { h.logo_text = v; }, { placeholder: 'Site title' }),
    'Leave empty to use the site title.'));
  grid.appendChild(field('Logo suffix', textInput(h.logo_suffix, (v) => { h.logo_suffix = v; }, { placeholder: '.dev' }),
    'Optional second part of a text logo, shown in a muted tone.'));

  const imgRow = el('div', { class: 'image-field' });
  const img = el('input', { type: 'text', placeholder: 'uploads/…', id: nextId('chrome-logo') });
  img.value = h.logo_image || '';
  img.addEventListener('input', () => { h.logo_image = img.value; });
  const pick = el('button', { type: 'button', class: 'btn btn--ghost btn--sm' }, 'Library');
  pick.addEventListener('click', () => ed.pickMedia?.((url) => {
    img.value = url;
    h.logo_image = url;
  }));
  imgRow.append(img, pick);
  const imgField = el('div', { class: 'contact-form__field' });
  imgField.append(el('label', { for: img.id }, 'Logo image'), imgRow,
    el('p', { class: 'muted chrome-editor__hint' }, 'Optional. Shown instead of the text, or next to it if both are set.'));
  grid.appendChild(imgField);

  if (h.logo_image) {
    const height = el('input', { type: 'number', min: '16', max: '160', step: '1' });
    height.value = h.logo_height || 40;
    height.addEventListener('input', () => { h.logo_height = Number(height.value) || 40; });
    grid.appendChild(field('Logo height (px)', height));
  }
  grid.appendChild(field('Colors', selectInput(HEADER_THEMES, h.theme, (v) => { h.theme = v; }),
    'Uses your design tokens.'));
  box.appendChild(grid);

  if (h.layout === 'cta' || h.layout === 'minimal') {
    const cta = h.cta || (h.cta = { label: '', page_id: 0, url: '' });
    const ctaRow = el('div', { class: 'chrome-editor__grid' });
    ctaRow.appendChild(field('Button label', textInput(cta.label, (v) => { cta.label = v; }, { placeholder: 'Get in touch' })));
    const target = el('div', { class: 'contact-form__field' });
    target.append(el('span', { class: 'field-label' }, 'Button links to'), linkTarget(cta, () => {}));
    ctaRow.appendChild(target);
    box.appendChild(ctaRow);
  }

  h.social = h.social || [];
  const social = el('div', { class: 'contact-form__field' });
  social.append(el('span', { class: 'field-label' }, 'Social icons'), socialEditor(h.social),
    el('p', { class: 'muted chrome-editor__hint' }, 'Shown to the right of the menu. Use the full https:// address of each profile.'));
  box.appendChild(social);

  const toggles = el('div', { class: 'chrome-editor__toggles' });
  if (h.layout !== 'minimal') {
    toggles.appendChild(checkbox('Show the site menu', h.show_menu, (v) => { h.show_menu = v; }));
  }
  toggles.appendChild(checkbox('Show a search box (searches published pages in the visitor\'s browser)', h.show_search, (v) => { h.show_search = v; }));
  toggles.appendChild(checkbox('Keep the header visible while scrolling', h.sticky, (v) => { h.sticky = v; }));
  toggles.appendChild(checkbox('Show a language switcher (only when Settings → Languages has two or more)', h.language_switcher !== false, (v) => { h.language_switcher = v; }));
  box.appendChild(toggles);
  if (h.layout !== 'minimal') {
    box.appendChild(el('p', { class: 'muted chrome-editor__hint' },
      'Menu items come from Design → Header, footer & menu → Navigation. On small screens the menu folds into a button.'));
  }
}

function renderFooterPreset() {
  const box = document.getElementById('chrome-footer-preset');
  if (!box) return;
  const f = ed.layout.footer;
  box.replaceChildren();
  box.appendChild(layoutPicker('footer', FOOTER_LAYOUTS, f.layout, (id) => {
    f.layout = id;
    renderFooterPreset();
  }));

  const grid = el('div', { class: 'chrome-editor__grid' });
  grid.appendChild(field('Bottom line', textInput(f.text, (v) => { f.text = v; }),
    'You can use {{site.title}} and {{site.year}}.'));
  grid.appendChild(field('Colors', selectInput(FOOTER_THEMES, f.theme, (v) => { f.theme = v; })));
  box.appendChild(grid);

  if (f.layout !== 'simple') {
    const about = el('textarea', { rows: '3' });
    about.value = f.about || '';
    about.addEventListener('input', () => { f.about = about.value; });
    box.appendChild(field('About text', about, 'Shown under the site name. Leave a blank line between paragraphs.'));
  }

  if (f.layout === 'columns') {
    f.columns = f.columns || [];
    const cols = el('div', { class: 'chrome-columns' });
    f.columns.forEach((col, i) => {
      const card = el('fieldset', { class: 'chrome-column' });
      card.appendChild(el('legend', {}, `Column ${i + 1}`));
      card.appendChild(field('Heading', textInput(col.title, (v) => { col.title = v; })));
      col.links = col.links || [];
      card.appendChild(linksEditor(col.links, 'Add link'));
      const remove = el('button', { type: 'button', class: 'btn btn--ghost btn--sm chrome-column__remove' }, 'Remove column');
      remove.addEventListener('click', () => {
        f.columns.splice(i, 1);
        renderFooterPreset();
      });
      card.appendChild(remove);
      cols.appendChild(card);
    });
    box.appendChild(cols);
    if (f.columns.length < MAX_COLUMNS) {
      const add = el('button', { type: 'button', class: 'btn btn--ghost btn--sm' }, 'Add link column');
      add.addEventListener('click', () => {
        f.columns.push({ title: '', links: [] });
        renderFooterPreset();
      });
      box.appendChild(add);
    }
  }

  f.links = f.links || [];
  const extra = el('div', { class: 'contact-form__field' });
  extra.append(el('span', { class: 'field-label' }, f.layout === 'columns' ? 'Links next to the bottom line' : 'Footer links'),
    linksEditor(f.links, 'Add link'),
    el('p', { class: 'muted chrome-editor__hint' }, 'For example Privacy, Contact, or your social profiles.'));
  box.appendChild(extra);
  f.social = f.social || [];
  const fsocial = el('div', { class: 'contact-form__field' });
  fsocial.append(el('span', { class: 'field-label' }, 'Social icons'), socialEditor(f.social));
  box.appendChild(fsocial);
  box.appendChild(checkbox('Repeat the site menu in the footer', f.show_menu, (v) => { f.show_menu = v; }));
}

function applySource(part) {
  const source = ed.layout[part].source;
  const root = document.getElementById('chrome-editor');
  root.querySelector(`input[name="chrome-${part}-source"][value="${source}"]`).checked = true;
  document.getElementById(`chrome-${part}-preset`).classList.toggle('hidden', source !== 'preset');
  const htmlWrap = document.getElementById(`chrome-${part}-html`);
  htmlWrap.classList.toggle('hidden', source !== 'html');
  if (source === 'html') refreshCodeEditor(document.getElementById(`chrome-${part}`));
}

function render() {
  renderHeaderPreset();
  renderFooterPreset();
  renderOnePage();
  applySource('header');
  applySource('footer');
}

const ONEPAGE_SWITCHES = [
  ['shrink_header', 'Sticky header that shrinks once you scroll past the first section'],
  ['back_to_top', 'Back-to-top button'],
  ['progress_bar', 'Scroll progress bar'],
  ['dot_nav', 'Dot navigation on the side (from the section menu; hidden on phones)'],
  ['alternate', 'Alternate section background colors'],
  ['share_links', 'Copy-link button on every menu section'],
  ['hash_title', 'Page title and sharing details follow the section in view'],
];

/** One-page extras: all off by default, and no script loads for a switch that is off. */
function renderOnePage() {
  const box = document.getElementById('chrome-onepage');
  if (!box) return;
  const op = (ed.layout.onepage = ed.layout.onepage || {});
  box.replaceChildren(
    el('h4', {}, 'One-page extras'),
    el('p', { class: 'muted' }, 'For sites built from the home page’s “Show in menu” sections. Animations stay off for visitors who ask for reduced motion.'),
    ...ONEPAGE_SWITCHES.map(([key, label]) => checkbox(label, op[key], (v) => { op[key] = v; })),
    field('Floating contact button label', textInput(op.contact_button, (v) => { op.contact_button = v; }, { maxlength: 60, placeholder: 'Contact us' }), 'Leave empty for no button. It opens a form shown as a pop-up on the page, or scrolls to an inline one.'),
    field('Form the button opens', textInput(op.contact_form, (v) => { op.contact_form = v; }, { maxlength: 40, placeholder: 'Form name, empty for the first form' })),
    el('h4', {}, 'Consent and privacy'),
    checkbox('Show a consent banner on every page (off by default). Page ready tells you which pages need it.', op.privacy_site, (v) => { op.privacy_site = v; }),
    el('h4', {}, 'Announcement bar and light/dark'),
    field('Announcement bar text', textInput(op.announcement, (v) => { op.announcement = v; }, { maxlength: 200, placeholder: 'Registration for spring is open' }), 'One line above the header. Leave empty for no bar. Visitors can dismiss it.'),
    field('Announcement link', textInput(op.announcement_url, (v) => { op.announcement_url = v; }, { maxlength: 500, placeholder: '/signup.html or https://…' })),
    field('Show until (last day)', textInput(op.announcement_until, (v) => { op.announcement_until = v; }, { type: 'date' }), 'The bar disappears by itself after this day, even if the site is not republished.'),
    field('Light/dark switch', selectInput([['', 'Off'], ['auto', 'On, start with the visitor’s device setting'], ['light', 'On, start light'], ['dark', 'On, start dark']], op.theme_toggle || '', (v) => { op.theme_toggle = v; }), 'Adds a small button. Themes can set --sz-dark-bg, --sz-dark-surface, --sz-dark-text and more to pick the dark colours.'),
    field('Reveal sections as they scroll into view', selectInput([['', 'No animation'], ['fade', 'Fade in'], ['slide', 'Slide up'], ['zoom', 'Zoom in']], op.reveal || '', (v) => { op.reveal = v; })),
  );
}

function bind() {
  const root = document.getElementById('chrome-editor');
  if (!root || ed.bound) return;
  ed.bound = true;
  const status = document.getElementById('chrome-status');

  ['header', 'footer'].forEach((part) => {
    root.querySelectorAll(`input[name="chrome-${part}-source"]`).forEach((radio) => {
      radio.addEventListener('change', () => {
        ed.layout[part].source = radio.value === 'html' ? 'html' : 'preset';
        applySource(part);
      });
    });
    document.getElementById(`chrome-${part}-from-layout`)?.addEventListener('click', async () => {
      try {
        const data = await api('api/design/chrome/render', {
          method: 'POST',
          body: JSON.stringify({ layout: ed.layout }),
        });
        setCodeValue(document.getElementById(`chrome-${part}`), data[`${part}_html`] || '');
        showStatus(status, `Copied the ${part} layout into the HTML. Save to use it.`);
      } catch (err) {
        showStatus(status, err.message, true);
      }
    });
  });

  document.getElementById('btn-save-chrome')?.addEventListener('click', async () => {
    try {
      const data = await api('api/design/chrome', {
        method: 'PUT',
        body: JSON.stringify({
          header_html: document.getElementById('chrome-header').value,
          footer_html: document.getElementById('chrome-footer').value,
          layout: ed.layout,
        }),
      });
      ed.layout = structuredClone(data.chrome.layout);
      render();
      showStatus(status, 'Header and footer saved. Publish all pages to update the live site.');
      ed.onSaved?.(data.chrome);
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}

export async function loadChromeEditor(chrome, { pickMedia, onSaved } = {}) {
  if (!document.getElementById('chrome-editor')) return;
  ed.pickMedia = pickMedia;
  ed.onSaved = onSaved;
  ed.layout = structuredClone(chrome.layout || {
    header: { source: 'html' },
    footer: { source: 'html' },
  });
  bind();
  try {
    ed.pages = (await api('api/pages')).pages || [];
  } catch {
    ed.pages = [];
  }
  render();
}
