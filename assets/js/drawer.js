import { flattenTokens, unflattenTokens } from './fields.js';
import { renderColorRows, renderFonts, renderPreview, renderShape } from './brand-info.js';

/** Left drawer tabs (Sections / Outline / Brand). */
export function bindDrawerTabs() {
  document.getElementById('drawer-tabs').addEventListener('click', (e) => {
    const btn = e.target.closest('[data-drawer]');
    if (btn) showDrawer(btn.dataset.drawer);
  });
}

export function showDrawer(name) {
  document.querySelectorAll('#drawer-tabs button').forEach((b) => {
    b.classList.toggle('is-active', b.dataset.drawer === name);
  });
  document.querySelectorAll('.drawer__body').forEach((el) => {
    el.classList.toggle('is-active', el.id === `drawer-${name}`);
  });
}

/**
 * Brand tab: swatches and font pairs in Simple mode; every token in Pro mode.
 * Saves through the same endpoint as Design → Tokens.
 */
export function createBrand({ api, isAdmin, onSaved, status }) {
  let tokens = {};
  let flat = {};

  const colorsEl = document.getElementById('brand-colors');
  const previewEl = document.getElementById('brand-preview');
  const shapeEl = document.getElementById('brand-shape');
  const fontsEl = document.getElementById('brand-fonts');
  const tokensEl = document.getElementById('brand-tokens');
  const canEdit = () => isAdmin();

  function render() {
    const changed = (path) => syncTokenInput(path);
    renderColorRows(colorsEl, flat, { canEdit, onChange: changed, preview: previewEl });
    renderShape(shapeEl, flat, { canEdit, onChange: changed, preview: previewEl });
    renderPreview(previewEl, flat);

    renderFonts(fontsEl, flat, { canEdit, onChange: (path) => { syncTokenInput(path); render(); }, preview: previewEl });

    tokensEl.innerHTML = '';
    Object.entries(flat).forEach(([path, value]) => {
      const field = document.createElement('div');
      field.className = 'contact-form__field';
      const label = document.createElement('label');
      label.textContent = path;
      const input = document.createElement('input');
      input.dataset.token = path;
      input.value = String(value);
      input.disabled = !canEdit();
      input.addEventListener('input', () => {
        flat[path] = input.value;
      });
      field.append(label, input);
      tokensEl.appendChild(field);
    });
    document.getElementById('brand-save-row').classList.toggle('hidden', !canEdit());
    document.getElementById('brand-readonly').classList.toggle('hidden', canEdit());
  }

  function syncTokenInput(path) {
    const input = tokensEl.querySelector(`[data-token="${CSS.escape(path)}"]`);
    if (input) input.value = String(flat[path]);
  }

  async function load() {
    const data = await api('api/design');
    tokens = data.tokens || {};
    flat = flattenTokens(tokens);
    render();
    return data;
  }

  async function save() {
    try {
      await api('api/design/tokens', { method: 'PUT', body: JSON.stringify({ tokens: unflattenTokens(flat) }) });
      status('Brand saved');
      onSaved?.();
    } catch (e) {
      status(e.message, true);
    }
  }

  function bind() {
    document.getElementById('brand-save').addEventListener('click', save);
    document.getElementById('brand-add-token').addEventListener('click', () => {
      const input = document.getElementById('brand-new-token');
      const name = input.value.trim();
      if (!/^[a-z0-9_-]+(\.[a-z0-9_-]+)+$/i.test(name)) {
        status('Use a group and a name, like space.lg', true);
        return;
      }
      if (!(name in flat)) flat[name] = '';
      input.value = '';
      render();
      tokensEl.querySelector(`[data-token="${CSS.escape(name)}"]`)?.focus();
    });
  }

  /** Hex color tokens by short name, e.g. { brand: '#d04c4c' }. */
  function colors() {
    return Object.fromEntries(Object.entries(flat).filter(([k, v]) => k.startsWith('color.') && /^#[0-9a-f]{6}$/i.test(String(v))).map(([k, v]) => [k.slice(6), v]));
  }

  return { load, bind, colors };
}
