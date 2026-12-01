/** Custom page fields a plugin declared with pageField(). Values live in page.meta[pluginId][key]. */
export function renderPageFields(container, fields, page, onChange, helpers = {}) {
  if (!container) return;
  container.innerHTML = '';
  const show = !!page && page.kind !== 'global' && fields.length > 0;
  container.classList.toggle('hidden', !show);
  if (!show) return;
  const byPlugin = new Map();
  for (const field of fields) {
    if (!byPlugin.has(field.plugin_id)) byPlugin.set(field.plugin_id, []);
    byPlugin.get(field.plugin_id).push(field);
  }
  for (const [pluginId, list] of byPlugin) {
    const details = document.createElement('details');
    details.className = 'acc';
    const summary = document.createElement('summary');
    summary.textContent = list[0].plugin_name || pluginId;
    details.appendChild(summary);
    for (const field of list) {
      details.appendChild(renderOne(field, page.meta?.[pluginId]?.[field.key], (value) => onChange(pluginId, field.key, value), helpers));
    }
    container.appendChild(details);
  }
}

function renderOne(field, value, set, helpers) {
  const wrap = document.createElement('div');
  wrap.className = 'contact-form__field';
  const label = document.createElement('label');
  label.textContent = field.label;
  const type = field.type || 'text';
  let el;
  if (type === 'checkbox') {
    wrap.className = 'toolchain-check';
    const box = document.createElement('input');
    box.type = 'checkbox';
    box.checked = !!value;
    box.addEventListener('change', () => set(box.checked));
    const l = document.createElement('label');
    l.className = 'toolchain-check';
    l.append(box, ` ${field.label}`);
    wrap.replaceChildren(l);
  } else {
    wrap.appendChild(label);
    if (type === 'textarea') {
      el = document.createElement('textarea');
      el.rows = 3;
    } else if (type === 'select') {
      el = document.createElement('select');
      const none = document.createElement('option');
      none.value = '';
      none.textContent = '';
      el.appendChild(none);
      for (const opt of field.options || []) {
        const o = document.createElement('option');
        o.value = opt.value;
        o.textContent = opt.label;
        el.appendChild(o);
      }
    } else {
      el = document.createElement('input');
      el.type = type === 'number' ? 'number' : type === 'date' ? 'date' : 'text';
    }
    el.value = value ?? '';
    const event = type === 'select' ? 'change' : 'input';
    el.addEventListener(event, () => set(type === 'number' && el.value !== '' ? Number(el.value) : el.value));
    if (type === 'image') {
      const row = document.createElement('div');
      row.className = 'image-field';
      const btn = document.createElement('button');
      btn.type = 'button';
      btn.className = 'btn btn--ghost btn--sm';
      btn.textContent = 'Library';
      btn.addEventListener('click', () => helpers.pickMedia?.((url) => {
        el.value = url;
        set(url);
      }));
      row.append(el, btn);
      wrap.appendChild(row);
    } else {
      wrap.appendChild(el);
    }
  }
  if (field.help) {
    const help = document.createElement('p');
    help.className = 'muted';
    help.style.margin = '0.25rem 0 0';
    help.textContent = field.help;
    wrap.appendChild(help);
  }
  return wrap;
}
