import { api, showStatus } from './api.js';

// Multilingual sites: the Languages settings card, and the language / translation controls in the
// page editor. A page's language lives in page.lang; page.translation_group ties its versions
// together.

export const languages = { default: '', items: [] };

function $(id) {
  return document.getElementById(id);
}

export function multilingual() {
  return languages.items.length >= 2;
}

export async function loadLanguages() {
  const data = await api('api/languages');
  languages.default = data.languages.default || '';
  languages.items = data.languages.items || [];
  const box = $('languages-list');
  if (box) {
    box.value = languages.items.map((l) => `${l.code} ${l.label}`).join('\n');
  }
  return languages;
}

/** "en English" lines, first line is the default language. */
function parseList(text) {
  const items = [];
  text.split('\n').forEach((line) => {
    const m = line.trim().match(/^([A-Za-z-]+)\s*(.*)$/);
    if (m) items.push({ code: m[1], label: m[2].trim() });
  });
  return { default: items[0]?.code || '', items };
}

export function bindLanguagesSettings(onSaved) {
  const form = $('languages-form');
  if (!form) return;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = $('languages-status');
    try {
      await api('api/languages', { method: 'PUT', body: JSON.stringify(parseList($('languages-list').value)) });
      await loadLanguages();
      showStatus(status, 'Saved. Publish all pages to update every language.');
      if (onSaved) await onSaved();
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}

function option(value, text) {
  const opt = document.createElement('option');
  opt.value = value;
  opt.textContent = text;
  return opt;
}

export function pageLabel(page) {
  if (!multilingual() || !page.lang || page.lang === languages.default) return page.title;
  return `${page.title} (${page.lang})`;
}

/**
 * Fill the language controls for the open page. `onChange` runs after the user edits either
 * select; `onTranslate(lang)` creates a translation of the page.
 */
export function renderPageLanguage(page, pages, { onChange, onTranslate }) {
  const field = $('page-language-field');
  if (!field) return;
  field.classList.toggle('hidden', !multilingual());
  if (!multilingual() || !page) return;

  const current = page.lang || languages.default;
  const lang = $('page-lang');
  lang.innerHTML = '';
  languages.items.forEach((l) => lang.appendChild(option(l.code, l.label)));
  lang.value = current;
  lang.onchange = () => {
    page.lang = lang.value;
    onChange();
  };

  const versions = pages.filter((p) => !p.archived_at
    && p.id !== page.id && page.translation_group && p.translation_group === page.translation_group);
  const of = $('page-translation-of');
  of.innerHTML = '';
  of.appendChild(option('0', 'Not a translation'));
  pages
    .filter((p) => !p.archived_at && p.id !== page.id && (p.lang || languages.default) !== current)
    .forEach((p) => of.appendChild(option(String(p.id), pageLabel(p))));
  of.value = String(versions[0]?.id || 0);
  of.onchange = () => {
    page.translation_of = Number(of.value) || 0;
    onChange();
  };

  const taken = new Set([current, ...versions.map((p) => p.lang || languages.default)]);
  const box = $('page-translate-buttons');
  box.innerHTML = '';
  languages.items.filter((l) => !taken.has(l.code)).forEach((l) => {
    const btn = document.createElement('button');
    btn.type = 'button';
    btn.className = 'btn btn--ghost btn--sm';
    btn.textContent = `Create ${l.label} version`;
    btn.addEventListener('click', () => onTranslate(l.code));
    box.appendChild(btn);
  });
}
