import { flattenTokens, unflattenTokens } from './fields.js';

const FONT_PAIRS = [
  { name: 'Classic serif', display: 'Georgia, "Times New Roman", serif', body: 'system-ui, "Segoe UI", sans-serif' },
  { name: 'Modern sans', display: 'system-ui, "Segoe UI", sans-serif', body: 'system-ui, "Segoe UI", sans-serif' },
  { name: 'Editorial', display: '"Palatino Linotype", Palatino, serif', body: 'Georgia, "Times New Roman", serif' },
  { name: 'Mono accent', display: 'ui-monospace, "SF Mono", Menlo, monospace', body: 'system-ui, "Segoe UI", sans-serif' },
];

const HEX = /^#[0-9a-f]{6}$/i;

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
  const fontsEl = document.getElementById('brand-fonts');
  const tokensEl = document.getElementById('brand-tokens');
  const canEdit = () => isAdmin();

  function render() {
    colorsEl.innerHTML = '';
    Object.entries(flat).filter(([k, v]) => k.startsWith('color.') && HEX.test(String(v))).forEach(([path, value]) => {
      const wrap = document.createElement('label');
      wrap.className = 'brand-swatch';
      wrap.innerHTML = '<span></span><input type="color">';
      wrap.firstChild.textContent = path.slice(6);
      const input = wrap.querySelector('input');
      input.value = value;
      input.disabled = !canEdit();
      input.addEventListener('input', () => {
        flat[path] = input.value;
        syncTokenInput(path);
      });
      colorsEl.appendChild(wrap);
    });

    fontsEl.innerHTML = '';
    FONT_PAIRS.forEach((pair) => {
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'brand-font' + (flat['font.display'] === pair.display && flat['font.body'] === pair.body ? ' is-active' : '');
      btn.disabled = !canEdit();
      btn.innerHTML = '<strong></strong><span></span>';
      btn.firstChild.textContent = pair.name;
      btn.firstChild.style.fontFamily = pair.display;
      btn.lastChild.textContent = 'Headings and body';
      btn.addEventListener('click', () => {
        flat['font.display'] = pair.display;
        flat['font.body'] = pair.body;
        syncTokenInput('font.display');
        syncTokenInput('font.body');
        render();
      });
      fontsEl.appendChild(btn);
    });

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

  return { load, bind };
}
