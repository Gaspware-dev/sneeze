import { api, showStatus } from './api.js';

// Settings → Site icon, security & maintenance: one form, one save. See lib/SiteTools.php.

function $(id) {
  return document.getElementById(id);
}

function draw(data) {
  const select = $('site-icon-media');
  select.innerHTML = '';
  select.append(new Option('No icon', '0'));
  data.icon.images.forEach((img) => select.append(new Option(img.name, String(img.id))));
  select.value = String(data.icon.media_id || 0);
  $('site-icon-color').value = data.icon.theme_color || '';
  $('site-icon-short').value = data.icon.short_name || '';
  $('sec-enabled').checked = !!data.security.enabled;
  $('sec-csp').value = data.security.csp;
  $('sec-hsts').checked = !!data.security.hsts;
  $('sec-txt').checked = !!data.security.security_txt;
  $('sec-txt').disabled = !data.security.has_email;
  $('sec-apache').textContent = data.security.snippets.apache;
  $('sec-nginx').textContent = data.security.snippets.nginx;
  $('sec-caddy').textContent = data.security.snippets.caddy;
  $('speed-speculation').checked = !!data.speed.speculation;
  $('speed-preconnect').checked = !!data.speed.preconnect;
  $('speed-server').checked = !!data.speed.server;
  $('speed-shared').checked = !!data.speed.shared;
  $('speed-minify').checked = !!data.speed.minify_html;
  $('maint-enabled').checked = !!data.maintenance.enabled;
  $('maint-title').value = data.maintenance.title === 'Back soon' ? '' : data.maintenance.title;
  $('maint-message').value = data.maintenance.message.startsWith('We are making some changes') ? '' : data.maintenance.message;
}

export async function loadSiteTools() {
  if (!$('site-tools-form')) return;
  draw(await api('api/site-tools'));
}

export function bindSiteTools() {
  const form = $('site-tools-form');
  if (!form) return;
  form.addEventListener('submit', async (e) => {
    e.preventDefault();
    const status = $('site-tools-status');
    const body = {
      icon: { media_id: Number($('site-icon-media').value), theme_color: $('site-icon-color').value, short_name: $('site-icon-short').value },
      security: { enabled: $('sec-enabled').checked, csp: $('sec-csp').value, hsts: $('sec-hsts').checked, security_txt: $('sec-txt').checked },
      speed: { speculation: $('speed-speculation').checked, preconnect: $('speed-preconnect').checked, server: $('speed-server').checked, shared: $('speed-shared').checked, minify_html: $('speed-minify').checked },
      maintenance: { enabled: $('maint-enabled').checked, title: $('maint-title').value, message: $('maint-message').value },
    };
    try {
      draw(await api('api/site-tools', { method: 'PUT', body: JSON.stringify(body) }));
      showStatus(status, 'Saved. Publish all pages to update the site.');
    } catch (err) {
      showStatus(status, err.message, true);
    }
  });
}
