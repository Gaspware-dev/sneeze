import { api, showStatus } from './api.js';

// Search engines & AI settings (Settings workspace): site address, 404 page, robots.txt,
// AI crawler choices and llms.txt.

const KIND_LABELS = {
  training: 'Training',
  search: 'AI search',
  user: 'Assistant agents',
};

const state = { bots: [], bound: false };

function $(id) {
  return document.getElementById(id);
}

function robotsMode() {
  return document.querySelector('input[name="robots-mode"]:checked')?.value || 'generated';
}

function syncMode() {
  const mode = robotsMode();
  $('robots-custom-field').classList.toggle('hidden', mode !== 'custom');
  $('ai-bots-field').classList.toggle('hidden', mode !== 'generated');
}

function renderBots(blocked) {
  const list = $('ai-bot-list');
  list.innerHTML = '';
  const set = new Set(blocked);
  Object.keys(KIND_LABELS).forEach((kind) => {
    const bots = state.bots.filter((b) => b.kind === kind);
    if (!bots.length) return;
    const heading = document.createElement('p');
    heading.className = 'site-files__bot-kind';
    heading.textContent = KIND_LABELS[kind];
    list.appendChild(heading);
    bots.forEach((bot) => {
      const id = `ai-bot-${bot.token.toLowerCase().replace(/[^a-z0-9]+/g, '-')}`;
      const label = document.createElement('label');
      label.className = 'toolchain-check';
      label.htmlFor = id;
      const input = document.createElement('input');
      input.type = 'checkbox';
      input.id = id;
      input.value = bot.token;
      input.dataset.kind = bot.kind;
      input.checked = set.has(bot.token);
      const name = document.createElement('code');
      name.textContent = bot.token;
      label.append(input, name, document.createTextNode(` ${bot.owner}`));
      list.appendChild(label);
    });
  });
}

function blockedBots() {
  return [...document.querySelectorAll('#ai-bot-list input:checked')].map((el) => el.value);
}

function renderPages(pages, selected) {
  const select = $('site-404');
  select.innerHTML = '';
  const none = document.createElement('option');
  none.value = '0';
  none.textContent = 'None (use the server default)';
  select.appendChild(none);
  pages.forEach((page) => {
    const opt = document.createElement('option');
    opt.value = String(page.id);
    opt.textContent = `${page.title} (${page.slug})`;
    select.appendChild(opt);
  });
  select.value = String(selected || 0);
}

function reportText(report) {
  const notes = Object.entries(report || {})
    .filter(([, what]) => !['unchanged', 'not managed', 'not set', 'off'].includes(what) && !/^\d+ unchanged$/.test(what))
    .map(([file, what]) => `${file}: ${what}`);
  return notes.length ? `Saved. ${notes.join('; ')}` : 'Saved';
}

// Plain on/off settings: key in the API => checkbox id.
const SWITCHES = {
  markdown_pages: 'markdown-pages',
  llms_full_enabled: 'llms-full-enabled',
  humans_enabled: 'humans-enabled',
  describedby_link: 'describedby-link',
  jsonld_website: 'jsonld-website',
  jsonld_organization: 'jsonld-organization',
  jsonld_faq: 'jsonld-faq',
  og_cards: 'og-cards',
  print_css: 'print-css',
};

function apply(data) {
  const s = data.settings || {};
  state.bots = data.ai_bots || [];
  $('site-url').value = s.site_url || '';
  $('site-url').placeholder = data.site_url_effective || 'https://example.com';
  renderPages(data.pages || [], s.not_found_page_id);
  const mode = document.querySelector(`input[name="robots-mode"][value="${s.robots_mode || 'generated'}"]`);
  if (mode) mode.checked = true;
  $('robots-custom').value = s.robots_custom || '';
  renderBots(s.ai_blocked_bots || []);
  $('llms-enabled').checked = !!s.llms_enabled;
  $('llms-summary').value = s.llms_summary || '';
  $('robots-preview').textContent = data.preview?.robots || '';
  $('llms-preview').textContent = data.preview?.llms || '';
  $('humans-preview').textContent = data.preview?.humans || '';
  Object.entries(SWITCHES).forEach(([key, id]) => {
    $(id).checked = !!s[key];
  });

  const warnings = [];
  if ((data.web_base || '/') !== '/') {
    warnings.push(`Search engines only read robots.txt at the top of the domain, but this site is published under ${data.web_base}.`);
  }
  if (s.robots_mode === 'generated' && data.files?.robots?.exists && !data.files.robots.generated) {
    warnings.push('The publish folder already has a robots.txt that Sneeze did not write, so it is left alone. Choose "Write my own" to replace it.');
  }
  const warning = $('robots-warning');
  warning.textContent = warnings.join(' ');
  warning.classList.toggle('hidden', warnings.length === 0);
  syncMode();
}

function bind() {
  if (state.bound) return;
  state.bound = true;
  document.querySelectorAll('input[name="robots-mode"]').forEach((el) => {
    el.addEventListener('change', () => {
      if (robotsMode() === 'custom' && !$('robots-custom').value.trim()) {
        $('robots-custom').value = $('robots-preview').textContent;
      }
      syncMode();
    });
  });
  document.querySelectorAll('[data-ai-preset]').forEach((btn) => {
    btn.addEventListener('click', () => {
      const preset = btn.dataset.aiPreset;
      document.querySelectorAll('#ai-bot-list input').forEach((input) => {
        input.checked = preset === 'all' || (preset === 'training' && input.dataset.kind === 'training');
      });
    });
  });
  $('site-files-form').addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = $('site-files-status');
    try {
      const data = await api('api/site-files', {
        method: 'PUT',
        body: JSON.stringify({
          site_url: $('site-url').value,
          not_found_page_id: Number($('site-404').value) || 0,
          robots_mode: robotsMode(),
          robots_custom: $('robots-custom').value,
          ai_blocked_bots: blockedBots(),
          llms_enabled: $('llms-enabled').checked,
          llms_summary: $('llms-summary').value,
          ...Object.fromEntries(Object.entries(SWITCHES).map(([key, id]) => [key, $(id).checked])),
        }),
      });
      apply(data);
      showStatus(status, reportText(data.report));
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}

export async function loadSiteFiles() {
  if (!$('site-files')) return;
  bind();
  apply(await api('api/site-files'));
}
