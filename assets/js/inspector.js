/** Inspector Design and Settings tabs for the selected block (data._design, data._settings). */

const BG = [['', 'Default'], ['surface', 'Surface'], ['brand', 'Brand'], ['dark', 'Dark']];
const SPACE = [['', 'Normal'], ['compact', 'Compact'], ['spacious', 'Spacious']];
const WIDTH = [['', 'Normal'], ['narrow', 'Narrow'], ['wide', 'Wide']];
const ALIGN = [['', 'Default'], ['left', 'Left'], ['center', 'Center']];
const BREAKPOINTS = [['desktop', 'Desktop'], ['tablet', 'Tablet'], ['mobile', 'Mobile']];
const ANIMS = [['', 'None'], ['fade', 'Fade in'], ['slide', 'Slide up'], ['zoom', 'Zoom in']];
const BG_TYPES = [['', 'None'], ['image', 'Image'], ['video', 'Video'], ['gradient', 'Gradient'], ['glow', 'Glow'], ['pattern', 'Pattern']];

let breakpoint = 'desktop';

function el(tag, attrs = {}, ...kids) {
  const node = document.createElement(tag);
  Object.entries(attrs).forEach(([k, v]) => {
    if (k === 'class') node.className = v;
    else if (k === 'text') node.textContent = v;
    else if (k.startsWith('on')) node.addEventListener(k.slice(2), v);
    else if (v !== false && v != null) node.setAttribute(k, v === true ? '' : v);
  });
  kids.forEach((kid) => kid && node.append(kid));
  return node;
}

function pills(label, options, value, onPick) {
  const row = el('div', { class: 'pills', role: 'group', 'aria-label': label });
  options.forEach(([val, text]) => {
    row.append(el('button', {
      type: 'button',
      class: 'pill' + (val === (value || '') ? ' is-active' : ''),
      'aria-pressed': val === (value || '') ? 'true' : 'false',
      text,
      onclick: () => onPick(val),
    }));
  });
  return el('div', { class: 'contact-form__field' }, el('label', { text: label }), row);
}

function field(label, input) {
  return el('div', { class: 'contact-form__field' }, el('label', { text: label }), input);
}

function empty(root, text) {
  root.innerHTML = '';
  root.append(el('p', { class: 'muted', text }));
}

const BORDER_W = [['', 'None'], ['1', 'Thin'], ['2', 'Medium'], ['4', 'Thick']];
const BORDER_STYLE = [['solid', 'Solid'], ['dashed', 'Dashed'], ['dotted', 'Dotted']];
const RADIUS = [['', 'Square'], ['6', 'Small'], ['12', 'Medium'], ['24', 'Large'], ['64', 'Pill']];
const SHADOW = [['', 'None'], ['soft', 'Soft'], ['strong', 'Strong']];
const TEXT_SIZE = [['', 'Normal'], ['small', 'Small'], ['large', 'Large'], ['xlarge', 'Extra large']];
const HEX6 = /^#[0-9a-f]{6}$/i;

/** Brand color chips (follow the site's colors) plus a custom picker and a reset. */
function colorField(label, value, colors, onPick) {
  const row = el('div', { class: 'color-chips', role: 'group', 'aria-label': label });
  Object.entries(colors).forEach(([name, hex]) => {
    const token = `token:${name}`;
    row.append(el('button', {
      type: 'button',
      class: 'color-chip' + (value === token ? ' is-active' : ''),
      style: `background:${hex}`,
      title: name,
      'aria-label': name,
      'aria-pressed': value === token ? 'true' : 'false',
      onclick: () => onPick(token),
    }));
  });
  const custom = HEX6.test(value || '') ? value : '#000000';
  row.append(el('input', {
    type: 'color', class: 'color-chip color-chip--custom', value: custom, title: 'Custom color', 'aria-label': 'Custom color',
    oninput: (e) => onPick(e.target.value),
  }));
  row.append(el('button', { type: 'button', class: 'pill', text: 'Reset', onclick: () => onPick('') }));
  return el('div', { class: 'contact-form__field' }, el('label', { text: label }), row);
}

/** Text color, border, corners, shadow and size: simple styling for everyone (data._design.style). */
function renderStyle(root, node, { changed, rerender, colors }) {
  const style = node.data._design?.style || {};
  const set = (patch) => {
    const next = { ...(node.data._design?.style || {}), ...patch };
    Object.keys(next).forEach((k) => { if (next[k] === '' || next[k] == null) delete next[k]; });
    node.data._design = { ...(node.data._design || {}), style: next };
    changed();
    rerender();
  };
  const border = style.border || {};
  const setBorder = (patch) => {
    const next = { ...border, ...patch };
    set({ border: Number(next.width) > 0 ? next : '' });
  };
  root.append(
    el('p', { class: 'block-settings__title', text: 'Text & border' }),
    colorField('Text color', style.text, colors, (v) => set({ text: v })),
    pills('Text size', TEXT_SIZE, style.size, (v) => set({ size: v })),
    pills('Border', BORDER_W, border.width ? String(border.width) : '', (v) => setBorder({ width: v ? Number(v) : 0 })),
  );
  if (border.width) {
    root.append(
      pills('Border style', BORDER_STYLE, border.style || 'solid', (v) => setBorder({ style: v })),
      colorField('Border color', border.color, colors, (v) => setBorder({ color: v })),
    );
  }
  const fields = (node.block_type?.schema?.fields || []).filter((f) => ['text', 'textarea', 'richtext'].includes(f.type || 'text') && f.name);
  if (fields.length) {
    const fc = node.data._design?.fields || {};
    const setField = (name, v) => {
      const next = { ...(node.data._design?.fields || {}) };
      if (v) next[name] = v; else delete next[name];
      const design = { ...(node.data._design || {}) };
      if (Object.keys(next).length) design.fields = next; else delete design.fields;
      node.data._design = design;
      changed();
      rerender();
    };
    root.append(el('p', { class: 'block-settings__title', text: 'Color by field' }));
    fields.forEach((f) => root.append(colorField(f.label || f.name, fc[f.name], colors, (v) => setField(f.name, v))));
  }
  root.append(
    pills('Corners', RADIUS, style.radius ? String(style.radius) : '', (v) => set({ radius: v ? Number(v) : '' })),
    pills('Shadow', SHADOW, style.shadow, (v) => set({ shadow: v })),
  );
}

/** Per-block style hooks (schema.hooks): CSS custom properties the block exposes, stored in data._design.vars. */
function renderHooks(root, node, { changed, rerender, colors }) {
  const hooks = node.block_type?.schema?.hooks || [];
  if (!hooks.length) return;
  const vars = node.data._design?.vars || {};
  const setVar = (name, v) => {
    const next = { ...(node.data._design?.vars || {}) };
    if (v) next[name] = v; else delete next[name];
    const design = { ...(node.data._design || {}) };
    if (Object.keys(next).length) design.vars = next; else delete design.vars;
    node.data._design = design;
    changed();
    rerender();
  };
  root.append(el('p', { class: 'block-settings__title', text: 'Block style' }));
  hooks.forEach((h) => {
    if (h.type === 'length') {
      const input = el('input', { type: 'text', value: vars[h.name] || '', placeholder: 'e.g. 12px or 1.5rem', 'aria-label': h.label, onchange: (e) => setVar(h.name, e.target.value.trim()) });
      root.append(el('div', { class: 'contact-form__field' }, el('label', { text: h.label }), input));
    } else {
      root.append(colorField(h.label, vars[h.name], colors, (v) => setVar(h.name, v)));
    }
  });
}

/** Section background: image, looping video or gradient, with a dark overlay and light text. */
function renderBackground(root, node, { changed, rerender, pickMedia }) {
  const bgm = node.data._design?.bgm || {};
  const set = (patch, redraw = false) => {
    const next = { ...(node.data._design?.bgm || {}), ...patch };
    Object.keys(next).forEach((k) => { if (next[k] === '' || next[k] == null) delete next[k]; });
    const design = { ...(node.data._design || {}) };
    if (next.type) design.bgm = next; else delete design.bgm;
    node.data._design = design;
    changed();
    if (redraw) rerender();
  };
  root.append(el('p', { class: 'block-settings__title', text: 'Section background' }));
  root.append(pills('Background media', BG_TYPES, bgm.type, (v) => set({ type: v, ...(v === 'glow' && !bgm.glows ? { glows: [{ c: '#d04c4c', x: 50, y: 0, s: 60 }] } : {}), ...(v === 'gradient' && !bgm.stops && !bgm.from ? { from: '#2a2438', to: '#d04c4c' } : {}) }, true)));
  if (!bgm.type) return;
  const media = (key, label) => {
    const input = el('input', { type: 'text', value: bgm[key] || '', placeholder: 'uploads/photo.jpg or https://…', oninput: (e) => set({ [key]: e.target.value.trim() }) });
    const row = el('div', { class: 'image-field' }, input);
    if (pickMedia) {
      row.append(el('button', { type: 'button', class: 'btn btn--ghost btn--sm', text: 'Choose…', onclick: () => pickMedia((url) => { input.value = url; set({ [key]: url }); }) }));
    }
    return field(label, row);
  };
  const hex = (v, fallback) => (/^#[0-9a-f]{6}$/i.test(v || '') ? v : fallback);
  const colorIn = (value, fallback, onInput) => el('input', { type: 'color', value: hex(value, fallback), oninput: (e) => onInput(e.target.value) });
  const num = (value, min, max, onInput) => el('input', { type: 'number', min: String(min), max: String(max), value: String(value), oninput: (e) => onInput(Number(e.target.value) || 0) });
  // A list of rows (color stops or glows) with add and remove, kept in bgm[key].
  const rows = (key, label, max, blank, cells, shown) => {
    const list = shown || (Array.isArray(bgm[key]) ? bgm[key] : []);
    const box = el('div', { class: 'contact-form__field' }, el('label', { text: label }));
    list.forEach((item, i) => {
      const upd = (patch) => { const next = list.map((x, j) => (j === i ? { ...x, ...patch } : x)); set({ [key]: next, ...(key === 'stops' ? { from: '', to: '' } : {}) }); };
      const row = el('div', { class: 'image-field' }, ...cells(item, upd));
      row.append(el('button', { type: 'button', class: 'btn btn--ghost btn--sm', 'aria-label': 'Remove', text: '×', onclick: () => set({ [key]: list.filter((_, j) => j !== i) }, true) }));
      box.append(row);
    });
    if (list.length < max) box.append(el('button', { type: 'button', class: 'btn btn--ghost btn--sm', text: 'Add', onclick: () => set({ [key]: [...list, blank(list.length)] }, true) }));
    return box;
  };
  if (bgm.type === 'gradient') {
    const stops = bgm.stops || [{ c: hex(bgm.from, '#2a2438'), p: 0 }, { c: hex(bgm.to, '#d04c4c'), p: 100 }];
    const radial = bgm.shape === 'radial';
    root.append(
      pills('Shape', [['', 'Linear'], ['radial', 'Radial']], bgm.shape, (v) => set({ shape: v }, true)),
      rows('stops', 'Color stops (2–6)', 6, (n) => ({ c: '#ffffff', p: Math.min(100, n * 25) }), (item, upd) => [
        colorIn(item.c, '#ffffff', (c) => upd({ c })), num(item.p ?? 0, 0, 100, (p) => upd({ p })),
      ], stops),
    );
    if (radial) {
      root.append(field('Center across (%)', num(bgm.x ?? 50, 0, 100, (x) => set({ x }))), field('Center down (%)', num(bgm.y ?? 50, 0, 100, (y) => set({ y }))));
    } else {
      root.append(field('Angle (degrees)', num(bgm.angle ?? 135, 0, 360, (angle) => set({ angle }))));
    }
  } else if (bgm.type === 'glow') {
    root.append(
      field('Base color', colorIn(bgm.base, '#2a2438', (base) => set({ base }))),
      rows('glows', 'Glows (up to 4)', 4, (n) => ({ c: '#d04c4c', x: 20 + n * 30, y: 0, s: 60 }), (item, upd) => [
        colorIn(item.c, '#d04c4c', (c) => upd({ c })),
        el('span', { class: 'muted', text: 'x' }), num(item.x ?? 50, 0, 100, (x) => upd({ x })),
        el('span', { class: 'muted', text: 'y' }), num(item.y ?? 0, 0, 100, (y) => upd({ y })),
        el('span', { class: 'muted', text: 'size' }), num(item.s ?? 60, 10, 100, (s) => upd({ s })),
      ]),
    );
  } else if (bgm.type === 'pattern') {
    root.append(field('Base color', colorIn(bgm.base, '#2a2438', (base) => set({ base }))));
  } else {
    root.append(media('src', bgm.type === 'video' ? 'Video file (mp4 or webm)' : 'Image'));
    if (bgm.type === 'video') {
      root.append(media('poster', 'Poster image (shown while loading and with reduced motion)'),
        el('p', { class: 'muted', text: 'The video is muted and loops. It stays paused for visitors who ask for reduced motion.' }));
    }
  }
  // Grid or dot pattern over any background except video.
  if (bgm.type !== 'video') {
    const pat = bgm.pattern || {};
    const setPat = (patch, redraw = false) => {
      const next = { ...(bgm.pattern || {}), ...patch };
      Object.keys(next).forEach((k) => { if (next[k] === '' || next[k] == null) delete next[k]; });
      set({ pattern: next.kind ? next : '' }, redraw);
    };
    root.append(pills('Pattern', [['', 'None'], ['grid', 'Grid'], ['dots', 'Dots']], pat.kind || (bgm.type === 'pattern' ? 'grid' : ''), (v) => setPat({ kind: v }, true)));
    if (pat.kind || bgm.type === 'pattern') {
      root.append(
        field('Pattern color', colorIn(pat.color, '#808080', (color) => setPat({ color }))),
        field('Pattern size (px)', num(pat.size ?? 40, 8, 120, (size) => setPat({ size }))),
        el('label', { class: 'toolchain-check' }, el('input', { type: 'checkbox', checked: !!pat.fade, onchange: (e) => setPat({ fade: e.target.checked }) }), ' Fade out toward the edges'),
      );
    }
  }
  root.append(
    field('Dark overlay (0–80%)', el('input', { type: 'number', min: '0', max: '80', value: String(bgm.overlay ?? 0), oninput: (e) => set({ overlay: Number(e.target.value) || '' }) })),
    el('label', { class: 'toolchain-check' },
      el('input', { type: 'checkbox', checked: !!bgm.light, onchange: (e) => set({ light: e.target.checked }) }),
      ' Light text on this background'),
  );
}

/** Design tab: presets for everyone, a Custom toggle with raw values and breakpoints in Pro. */
export function renderDesign(root, node, { changed, rerender, colors = {}, pickMedia = null }) {
  if (!node) return empty(root, 'Select a block to style it.');
  root.innerHTML = '';
  node.data = node.data || {};
  const design = node.data._design || {};
  const set = (patch) => {
    node.data._design = { ...(node.data._design || {}), ...patch };
    changed();
    rerender();
  };
  root.append(
    pills('Background', BG, design.bg, (v) => set({ bg: v })),
    pills('Space around', SPACE, design.space, (v) => set({ space: v })),
    pills('Alignment', ALIGN, design.align, (v) => set({ align: v })),
    pills('Width', WIDTH, design.width, (v) => set({ width: v })),
  );
  renderStyle(root, node, { changed, rerender, colors });
  renderHooks(root, node, { changed, rerender, colors });
  renderBackground(root, node, { changed, rerender, pickMedia });

  const cur = () => node.data._design?.custom || {};
  const custom = cur();
  const setCustom = (patch) => {
    node.data._design = { ...(node.data._design || {}), custom: { ...cur(), ...patch } };
    changed();
  };
  const pro = el('div', { class: 'pro-only' });
  pro.append(el('label', { class: 'toolchain-check' },
    el('input', {
      type: 'checkbox',
      checked: !!custom.on,
      onchange: (e) => { setCustom({ on: e.target.checked }); rerender(); },
    }),
    ' Custom overrides'));
  if (custom.on) {
    const hex = custom.bg && /^#[0-9a-f]{6}$/i.test(custom.bg) ? custom.bg : '#ffffff';
    const textInput = el('input', { type: 'text', value: custom.bg || '', placeholder: '#hex or rgba()', oninput: (e) => setCustom({ bg: e.target.value }) });
    const colorInput = el('input', { type: 'color', value: hex, oninput: (e) => { textInput.value = e.target.value; setCustom({ bg: e.target.value }); } });
    pro.append(field('Background color', el('div', { class: 'image-field' }, colorInput, textInput)));

    const tabs = el('div', { class: 'pills', role: 'group', 'aria-label': 'Breakpoint' });
    BREAKPOINTS.forEach(([key, text]) => {
      tabs.append(el('button', {
        type: 'button',
        class: 'pill' + (key === breakpoint ? ' is-active' : ''),
        text,
        onclick: () => { breakpoint = key; rerender(); },
      }));
    });
    pro.append(el('div', { class: 'contact-form__field' }, el('label', { text: 'Spacing by breakpoint' }), tabs));
    ['padding', 'margin'].forEach((prop) => {
      ['top', 'bottom'].forEach((side) => {
        pro.append(field(`${prop === 'padding' ? 'Padding' : 'Margin'} ${side} (px, rem, em or %)`, el('input', {
          type: 'text',
          value: custom[prop]?.[breakpoint]?.[side] || '',
          placeholder: breakpoint === 'desktop' ? 'e.g. 64px' : 'inherits from desktop',
          oninput: (e) => {
            const spacing = { ...(cur()[prop] || {}) };
            spacing[breakpoint] = { ...(spacing[breakpoint] || {}), [side]: e.target.value.trim() };
            setCustom({ [prop]: spacing });
          },
        })));
      });
    });
  }
  root.append(pro);
}

function accordion(title, ...kids) {
  return el('details', { class: 'acc' }, el('summary', { text: title }), ...kids);
}

/** Settings tab (block part): closed accordions for anchor, visibility, animation, class and attributes. */
export function renderBlockSettings(root, node, { changed }) {
  root.innerHTML = '';
  if (!node) return;
  node.data = node.data || {};
  const settings = node.data._settings || {};
  const patch = (next) => {
    node.data._settings = { ...(node.data._settings || {}), ...next };
    changed();
  };
  const check = (label, key) => el('label', { class: 'toolchain-check' },
    el('input', { type: 'checkbox', checked: !!settings[key], onchange: (e) => patch({ [key]: e.target.checked }) }),
    ` ${label}`);

  root.append(
    el('p', { class: 'block-settings__title', text: `${node.block_type?.name || 'Block'} settings` }),
    accordion('Link anchor',
      field('Anchor ID', el('input', {
        type: 'text', value: settings.anchor || '', placeholder: 'pricing',
        oninput: (e) => patch({ anchor: e.target.value.trim() }),
      })),
      el('p', { class: 'muted', text: 'Link to this section with #anchor. Letters, digits, - and _.' })),
    accordion('Site menu',
      check('Show in menu', 'menu'),
      field('Menu label', el('input', {
        type: 'text', value: settings.menu_label || '', placeholder: node.block_type?.name || 'Section', maxlength: '100',
        oninput: (e) => patch({ menu_label: e.target.value }),
      })),
      el('p', { class: 'muted', text: 'Top-level blocks on the home page. Needs Settings → Navigation set to the one-page menu, or an “Add home page sections” item. Without an anchor ID, one is made from the label.' })),
    accordion('Share & search',
      check('Show a “copy link” button on this section', 'share'),
      field('Title for this section', el('input', {
        type: 'text', value: settings.seo_title || '', maxlength: '120', placeholder: settings.menu_label || 'Page title is used',
        oninput: (e) => patch({ seo_title: e.target.value }),
      })),
      field('Description for this section', el('textarea', {
        rows: 2, maxlength: '300', oninput: (e) => patch({ seo_desc: e.target.value }),
      }, document.createTextNode(settings.seo_desc || ''))),
      el('p', { class: 'muted', text: 'With “Page title follows the section” on in Design → Header & footer, the tab title and sharing details change as visitors scroll. Search engines that do not run scripts still see the page’s own title.' })),
    accordion('Schedule',
      field('Show from', el('input', { type: 'datetime-local', value: settings.show_from || '', onchange: (e) => patch({ show_from: e.target.value }) })),
      field('Show until', el('input', { type: 'datetime-local', value: settings.show_until || '', onchange: (e) => patch({ show_until: e.target.value }) })),
      el('p', { class: 'muted', text: 'Outside these times the section and its menu link are hidden. Times follow the server’s time zone. The hidden text is still in the page source.' })),
    accordion('Layout lock',
      el('label', { class: 'toolchain-check' },
        el('input', {
          type: 'checkbox',
          checked: typeof settings.locked === 'boolean'
            ? settings.locked
            : node.block_type?.category === 'sections' && (node.block_type.schema?.slots || []).length > 0,
          onchange: (e) => patch({ locked: e.target.checked }),
        }),
        ' Lock this section\'s layout'),
      el('p', { class: 'muted', text: 'Adding blocks into a locked section asks first. Stock sections with slots start locked.' })),
    accordion('Visibility', check('Hide on mobile', 'hide_mobile'), check('Hide on desktop', 'hide_desktop'),
      el('p', { class: 'muted', text: 'Hidden blocks are dimmed in the preview.' })),
    accordion('Scroll animation', (() => {
      const row = el('div', { class: 'pills' });
      ANIMS.forEach(([val, text]) => row.append(el('button', {
        type: 'button',
        class: 'pill' + (val === (settings.anim || '') ? ' is-active' : ''),
        text,
        onclick: (e) => {
          patch({ anim: val });
          row.querySelectorAll('.pill').forEach((b) => b.classList.toggle('is-active', b === e.currentTarget));
        },
      })));
      return row;
    })(), check('Reveal child items one after another (staggered)', 'stagger')),
  );
  const proBox = accordion('CSS class & attributes',
    field('Extra CSS classes', el('input', {
      type: 'text', value: settings.class || '', placeholder: 'my-class another',
      oninput: (e) => patch({ class: e.target.value }),
    })),
    field('Attributes (one per line, data-* or aria-*)', el('textarea', {
      rows: 3, class: 'code-textarea', spellcheck: 'false', placeholder: 'data-track=hero',
      oninput: (e) => patch({ attrs: e.target.value }),
    }, document.createTextNode(settings.attrs || ''))));
  proBox.classList.add('pro-only');
  root.append(proBox);
}
