import { api, showStatus } from './api.js';

// Settings → Site details: contact details, organization number, address and social profiles, stored once.
// Templates, the footer, the Contact section and the Privacy notice read them as {{site.email}} and so on.

const inputs = {};

function $(id) {
  return document.getElementById(id);
}

function socialToText(list) {
  return (list || []).map((item) => `${item.label} | ${item.url}`).join('\n');
}

function draw(data) {
  const box = $('site-details-fields');
  box.innerHTML = '';
  data.fields.forEach((item) => {
    const field = document.createElement('div');
    field.className = 'contact-form__field';
    const label = document.createElement('label');
    label.htmlFor = `site-detail-${item.key}`;
    label.textContent = item.label;
    const input = document.createElement('input');
    input.type = item.key === 'email' ? 'email' : 'text';
    input.id = `site-detail-${item.key}`;
    input.maxLength = 200;
    input.value = item.value || '';
    if (item.key === 'legal_name') input.placeholder = data.title || '';
    inputs[item.key] = input;
    field.append(label, input);
    box.append(field);
  });
  $('site-details-social').value = socialToText(data.social);
}

export async function loadSiteDetails() {
  if (!$('site-details-form')) return;
  const { site_details: data } = await api('api/site-details');
  draw(data);
}

export function bindSiteDetails() {
  const form = $('site-details-form');
  if (!form) return;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = $('site-details-status');
    const body = { social: $('site-details-social').value };
    Object.entries(inputs).forEach(([key, input]) => {
      body[key] = input.value;
    });
    try {
      const { site_details: data } = await api('api/site-details', { method: 'PUT', body: JSON.stringify(body) });
      draw(data);
      showStatus(status, 'Saved. Publish all pages to update the site.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}
