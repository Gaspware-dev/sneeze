import { PUBLISH_BATCH_SIZE, collab, notifications, revisionHistory, state, toast } from '../admin.js';
import { api, appUrl, showStatus } from '../api.js';
import { applyLocalTypes, escapeHtml } from './helpers.js';
import { askBeforeRemoving } from '../removal.js';
import { closeCompare, showHistoryTab, syncHistoryActions } from './history-library.js';
import { emitStudio } from '../plugins.js';
import { findBlock, flushSave, isAdmin, isArchivedPage, isHomePage, scheduleSave, setSaveState, snapPage, syncPageActions, syncSocialForm } from './shell.js';
import { flushUndoables, toast as pushToast, undoable } from '../toasts.js';
import { loadGlobals, locateIssue, refreshPreview, renderWrite, updateGlobalPages } from './canvas.js';
import { loadPages, openNextActive, openPage } from './studio.js';
import { refKey } from '../globals.js';
import { renderOutline } from './blocks.js';

export async function saveDraft(silent) {
  if (!state.page || state.saving) return;
  state.saving = true;
  const revAtStart = state.rev || 0;
  setSaveState('Saving…');
  try {
    const data = await api(`api/pages/${state.page.id}`, {
      method: 'PUT',
      body: JSON.stringify({
        title: state.page.title,
        slug: state.page.slug,
        seo_title: state.page.seo_title || state.page.title,
        seo_description: state.page.seo_description,
        template_id: state.page.template_id,
        custom_css: state.page.custom_css,
        custom_js: state.page.custom_js,
        header_mode: state.page.header_mode,
        footer_mode: state.page.footer_mode,
        header_html: state.page.header_html,
        footer_html: state.page.footer_html,
        og_title: state.page.og_title || '',
        og_image: state.page.og_image || '',
        og_image_alt: state.page.og_image_alt || '',
        canonical_url: state.page.canonical_url || '',
        schema_json: state.page.schema_json || '',
        noindex: !!state.page.noindex,
        publish_at: state.page.publish_at || '',
        unpublish_at: state.page.unpublish_at || '',
        disabled_stylesheet_ids: state.page.disabled_stylesheet_ids || [],
        disabled_script_ids: state.page.disabled_script_ids || [],
        ...(state.page.lang !== undefined ? { lang: state.page.lang } : {}),
        ...(state.page.translation_of !== undefined ? { translation_of: state.page.translation_of } : {}),
        ...(state.page.meta ? { meta: state.page.meta } : {}),
        blocks: state.page.blocks,
      }),
    });
    let prevSelected = state.selectedId;
    const editedMeanwhile = (state.rev || 0) !== revAtStart;
    // Blocks added since the last save carry temporary ids; the server hands back real ones.
    let idsChanged = false;
    if (!editedMeanwhile) {
      const walk = (a, b) => (a || []).forEach((n, i) => {
        if (!b?.[i]) return;
        if (String(n.id) !== String(b[i].id)) {
          idsChanged = true;
          if (String(n.id) === String(prevSelected)) prevSelected = b[i].id;
        }
        walk(n.children, b[i].children);
      });
      walk(state.page.blocks, data.page.blocks);
    }
    // Edits typed while the request was in flight are newer than the response: keep them.
    state.page = editedMeanwhile ? { ...data.page, blocks: state.page.blocks } : data.page;
    applyLocalTypes(state.page.blocks || []);
    if (!state.undoOpen) state.baseline = snapPage();
    if (!findBlock(prevSelected)) {
      state.selectedId = state.page.blocks?.[0]?.id ?? null;
    } else {
      state.selectedId = prevSelected;
    }
    if (idsChanged) {
      // Inspector and preview still point at the old temporary ids.
      renderWrite();
      refreshPreview();
    }
    state.dirty = editedMeanwhile;
    if (editedMeanwhile) scheduleSave();
    setSaveState(editedMeanwhile ? 'Unsaved' : isArchivedPage(state.page) ? 'Archived' : 'Saved');
    syncPageActions();
    await loadPages();
    renderOutline();
    const key = refKey(state.page.blocks);
    if (state.page.kind === 'global' || key !== state.refKey) {
      state.refKey = key;
      await loadGlobals().catch(() => {});
    }
    collab.noteSaved(state.page);
    emitStudio('saved', state.page);
    if (!silent) showStatus(toast, 'Draft saved');
  } catch (e) {
    setSaveState('Save failed');
    showStatus(toast, e.message, true);
  } finally {
    state.saving = false;
  }
}

export async function archiveOrRestorePage() {
  const page = state.page;
  if (!page || isHomePage(page)) return;
  if (isArchivedPage(page)) {
    if (!window.confirm(`Restore ${page.title} as a draft? It stays off the site until you publish it.`)) return;
    try {
      const data = await api(`api/pages/${page.id}/restore`, { method: 'POST' });
      state.page = { ...state.page, ...data.page, blocks: state.page.blocks };
      await loadPages();
      document.getElementById('btn-live').classList.add('hidden');
      setSaveState('Draft');
      syncPageActions();
      await refreshPreview();
      showStatus(toast, 'Page restored as a draft');
    } catch (e) {
      showStatus(toast, e.message, true);
    }
    return;
  }
  try {
    if (state.dirty) {
      await saveDraft(true);
      if (state.dirty) return;
    }
    const choice = await askBeforeRemoving(page);
    if (!choice.proceed) return;
    await api(`api/pages/${page.id}/archive`, { method: 'POST', body: JSON.stringify({ redirect_to: choice.redirectTo }) });
    const leftId = page.id;
    state.dirty = false;
    await loadPages();
    await openNextActive(leftId);
    pushToast(`Archived ${page.title}. Its live page is removed.`, {
      undo: () => undoArchive(page),
    });
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

/** Put an archived page back as a draft and open it again. */
export async function undoArchive(page) {
  try {
    await api(`api/pages/${page.id}/restore`, { method: 'POST' });
    await loadPages();
    await openPage(page.id);
    showStatus(toast, `${page.title} is back as a draft`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function duplicateCurrentPage() {
  const page = state.page;
  if (!page) return;
  try {
    await flushUndoables();
    if (state.dirty) {
      await saveDraft(true);
      if (state.dirty) return;
    }
    const copy = (await api(`api/pages/${page.id}/duplicate`, { method: 'POST' })).page;
    await loadPages();
    await openPage(copy.id);
    showStatus(toast, `Duplicated as ${copy.title}`);
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export async function deleteCurrentPage() {
  const page = state.page;
  if (!page || isHomePage(page) || !isAdmin()) return;
  try {
    // Save first, so Undo brings back the page as it was a moment ago.
    if (state.dirty && !(await flushSave())) return;
    const leftId = page.id;
    state.dirty = false;
    state.page = null;
    // The page disappears now; the server delete runs when the Undo toast closes.
    state.pendingDeletes.add(leftId);
    await loadPages();
    await openNextActive(leftId);
    undoable({
      message: `Deleted ${page.title}`,
      commit: async () => {
        try {
          await api(`api/pages/${leftId}`, { method: 'DELETE', keepalive: true });
        } finally {
          state.pendingDeletes.delete(leftId);
        }
        notifications?.refresh();
      },
      onUndo: async () => {
        state.pendingDeletes.delete(leftId);
        await loadPages();
        await openPage(leftId);
        showStatus(toast, `${page.title} is back`);
      },
      onError: async (error) => {
        await loadPages();
        showStatus(toast, `${page.title} could not be deleted: ${error.message}`, true);
      },
    });
  } catch (e) {
    showStatus(toast, e.message, true);
  }
}

export function pageFile(slug) {
  return !slug || slug === 'index' ? 'index.html' : `${slug}.html`;
}

/**
 * When the slug changed since the page was last published, ask what to do with the old
 * address. Resolves to 'redirect', 'delete', or null when the person closes the dialog.
 */
export function askOldSlugAction(page) {
  const from = page?.published_slug;
  if (!from || from === page.slug) return Promise.resolve('redirect');
  const dialog = document.getElementById('modal-old-slug');
  document.getElementById('old-slug-from').textContent = pageFile(from);
  document.getElementById('old-slug-to').textContent = pageFile(page.slug);
  return new Promise((resolve) => {
    let choice = null;
    const pick = (value) => () => {
      choice = value;
      dialog.close();
    };
    const redirectBtn = document.getElementById('btn-old-slug-redirect');
    const deleteBtn = document.getElementById('btn-old-slug-delete');
    const onRedirect = pick('redirect');
    const onDelete = pick('delete');
    redirectBtn.addEventListener('click', onRedirect);
    deleteBtn.addEventListener('click', onDelete);
    dialog.addEventListener('close', () => {
      redirectBtn.removeEventListener('click', onRedirect);
      deleteBtn.removeEventListener('click', onDelete);
      resolve(choice);
    }, { once: true });
    dialog.showModal();
  });
}

/**
 * Warn about broken links before publishing. Resolves true to go ahead. A failed check never
 * blocks publishing.
 */
export async function confirmLinks(url, kind = 'links') {
  let pages;
  try {
    pages = (await api(url)).pages.filter((p) => p.issues.length);
  } catch {
    return true;
  }
  if (!pages.length) return true;
  const a11y = kind === 'a11y';
  const labels = a11y ? {
    missing_alt: 'Missing alt text',
    skipped_heading: 'Skipped heading level',
    multiple_h1: 'Several main headings',
    empty_link: 'Link without text',
    empty_button: 'Button without text',
    vague_link: 'Vague link text',
    unlabelled_field: 'Field without label',
    missing_lang: 'No page language',
    low_contrast: 'Low contrast',
  } : {
    missing_page: 'No such page',
    archived_page: 'Archived page',
    unpublished_page: 'Not published yet',
    missing_media: 'Missing media',
    missing_file: 'Missing file',
  };
  document.getElementById('link-check-title').textContent = a11y ? 'Some accessibility issues found' : 'Some links look broken';
  document.getElementById('link-check-lead').textContent = a11y
    ? 'These can make the page hard to use for some visitors. You can still publish and fix them later.'
    : 'Visitors would hit these after publishing. You can still publish and fix them later.';
  const list = document.getElementById('link-check-list');
  list.innerHTML = pages.map((p) => `
    <h3 class="media-detail__heading">${escapeHtml(p.title)}</h3>
    <ul class="media-detail__usage">${p.issues.map((i, n) =>
      `<li><strong>${labels[i.type] ?? 'Issue'}</strong> <code>${escapeHtml(i.url ?? i.target ?? '')}</code> <span class="muted">${escapeHtml(i.message)}</span>${a11y && i.block ? ` <button type="button" class="btn btn--ghost btn--sm" data-locate="${p.page_id}:${n}">Show me</button>` : ''}</li>`
    ).join('')}</ul>`).join('');
  const dialog = document.getElementById('modal-link-check');
  return new Promise((resolve) => {
    let go = false;
    const publish = document.getElementById('btn-link-check-publish');
    const cancel = document.getElementById('btn-link-check-cancel');
    const onPublish = () => { go = true; dialog.close(); };
    const onCancel = () => dialog.close();
    // "Show me" closes the dialog (publishing is cancelled) and jumps to the element so it can be fixed.
    const onLocate = (e) => {
      const btn = e.target.closest?.('[data-locate]');
      if (!btn) return;
      const [pageId, n] = btn.dataset.locate.split(':').map(Number);
      const issue = pages.find((p) => p.page_id === pageId)?.issues[n];
      if (pageId !== state.page?.id || !issue) return;
      dialog.close();
      locateIssue(issue);
    };
    list.addEventListener('click', onLocate);
    publish.addEventListener('click', onPublish);
    cancel.addEventListener('click', onCancel);
    dialog.addEventListener('close', () => {
      list.removeEventListener('click', onLocate);
      publish.removeEventListener('click', onPublish);
      cancel.removeEventListener('click', onCancel);
      resolve(go);
    }, { once: true });
    dialog.showModal();
  });
}

/** Publish all one batch at a time, so the settings page can show how far it is. */
export async function publishAllWithProgress(full) {
  const bar = document.getElementById('publish-all-progress');
  const label = document.getElementById('publish-all-status');
  const show = (text, value, max) => {
    bar.classList.remove('hidden');
    label.classList.remove('hidden');
    bar.max = max || 1;
    bar.value = value;
    label.textContent = text;
  };
  try {
    show('Starting…', 0, 1);
    const plan = await api('api/publish-all/start', { method: 'POST', body: JSON.stringify({ full }) });
    const ids = plan.pages.map((p) => p.id);
    let built = 0;
    let skipped = 0;
    for (let i = 0; i < ids.length; i += PUBLISH_BATCH_SIZE) {
      const slice = ids.slice(i, i + PUBLISH_BATCH_SIZE);
      show(`Publishing ${Math.min(i + 1, ids.length)}–${Math.min(i + slice.length, ids.length)} of ${ids.length}…`, i, ids.length);
      const data = await api('api/publish-all/batch', { method: 'POST', body: JSON.stringify({ ids: slice, full }) });
      data.results.forEach((r) => { if (r.skipped) skipped += 1; else built += 1; });
    }
    show('Writing sitemap and deploying…', ids.length, ids.length);
    await api('api/publish-all/finish', { method: 'POST', body: JSON.stringify({ ids }) });
    const note = skipped ? ` (${built} rebuilt, ${skipped} unchanged)` : '';
    showStatus(toast, `Published ${ids.length} pages${note}`);
  } finally {
    bar.classList.add('hidden');
    label.classList.add('hidden');
  }
}

/** The pre-publish screen for Publish all. Resolves true when there is nothing to show or the person goes ahead. */
export async function confirmPreflight() {
  const label = document.getElementById('publish-all-status');
  label.classList.remove('hidden');
  label.textContent = 'Checking the site…';
  let report;
  try {
    report = await api('api/publish-preflight');
  } catch {
    return true;
  } finally {
    label.classList.add('hidden');
  }
  if (report.clean) return true;
  const hints = {
    links: 'Visitors would hit these after publishing.',
    alt: 'Screen readers cannot describe these images.',
    a11y: 'These can make a page hard to use for some visitors.',
    seo: 'Search results and shared links will fall back to defaults.',
    privacy: `Based on: ${(report.regimes || []).join(', ')}. A prompt to look, not legal advice.`,
    new_pages: 'Publish all also publishes pages that are still drafts.',
  };
  document.getElementById('link-check-title').textContent = 'Before you publish';
  document.getElementById('link-check-lead').textContent = `Checked ${report.pages} pages. You can still publish and fix these later.`;
  document.getElementById('link-check-list').innerHTML = Object.entries(report.groups).map(([key, group]) => `
    <h3 class="media-detail__heading">${escapeHtml(group.label)} (${group.items.length})</h3>
    <p class="muted">${escapeHtml(hints[key] || '')}</p>
    <ul class="media-detail__usage">${group.items.map((i) =>
      `<li${i.severity ? ` data-severity="${escapeHtml(i.severity)}"` : ''}><strong>${escapeHtml(i.title)}</strong> ${i.severity && i.severity !== 'warning' ? `<span class="muted">[${escapeHtml(i.severity)}]</span> ` : ''}<span class="muted">${escapeHtml(i.detail)}</span>${i.fix_url ? ` <a href="${/^https:/.test(i.fix_url) ? escapeHtml(i.fix_url) : '#' + escapeHtml(i.fix_url)}"${/^https:/.test(i.fix_url) ? ' target="_blank" rel="noopener"' : ''}>Fix</a>` : ''}</li>`
    ).join('')}</ul>`).join('')
    + ((report.privacy_notes || []).length ? `<h3 class="media-detail__heading">Browser storage that needs no consent</h3><ul class="media-detail__usage">${report.privacy_notes.map((n) => `<li class="muted">${escapeHtml(n)}</li>`).join('')}</ul>` : '');
  const dialog = document.getElementById('modal-link-check');
  return new Promise((resolve) => {
    let go = false;
    const publish = document.getElementById('btn-link-check-publish');
    const cancel = document.getElementById('btn-link-check-cancel');
    const onPublish = () => { go = true; dialog.close(); };
    const onCancel = () => dialog.close();
    publish.addEventListener('click', onPublish);
    cancel.addEventListener('click', onCancel);
    dialog.addEventListener('close', () => {
      publish.removeEventListener('click', onPublish);
      cancel.removeEventListener('click', onCancel);
      resolve(go);
    }, { once: true });
    dialog.showModal();
  });
}

/** Expiring preview links for the open page. */
export async function openSharePreview() {
  const page = state.page;
  if (!page || isArchivedPage(page)) return;
  document.getElementById('share-preview-new').classList.add('hidden');
  document.getElementById('share-preview-label').value = '';
  document.getElementById('modal-share-preview').dataset.pageId = String(page.id);
  document.getElementById('modal-share-preview').showModal();
  await loadShareLinks(page.id);
}

export async function loadShareLinks(pageId) {
  const list = document.getElementById('share-preview-list');
  try {
    const data = await api(`api/pages/${pageId}/shares`);
    const live = data.links.filter((l) => !l.expired && !l.revoked);
    list.innerHTML = live.length ? live.map((l) => `
      <li>${escapeHtml(l.label || 'Preview link')} <span class="muted">expires ${escapeHtml(l.expires_at)} UTC</span>
        <button type="button" class="btn btn--ghost btn--sm" data-revoke-share="${l.id}">Revoke</button></li>`).join('')
      : '<li class="muted">No active links.</li>';
  } catch (err) {
    list.innerHTML = `<li class="muted">${escapeHtml(err.message)}</li>`;
  }
}

export function bindSharePreview() {
  document.getElementById('btn-share-preview').addEventListener('click', openSharePreview);
  const dialog = document.getElementById('modal-share-preview');
  document.getElementById('btn-share-preview-create').addEventListener('click', async () => {
    const pageId = Number(dialog.dataset.pageId);
    try {
      const link = await api(`api/pages/${pageId}/shares`, {
        method: 'POST',
        body: JSON.stringify({
          ttl: Number(document.getElementById('share-preview-ttl').value),
          label: document.getElementById('share-preview-label').value,
        }),
      });
      const input = document.getElementById('share-preview-url');
      input.value = link.url;
      document.getElementById('share-preview-new').classList.remove('hidden');
      input.select();
      await loadShareLinks(pageId);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
  document.getElementById('btn-share-preview-copy').addEventListener('click', async () => {
    const input = document.getElementById('share-preview-url');
    try {
      await navigator.clipboard.writeText(input.value);
      showStatus(toast, 'Link copied');
    } catch {
      input.select();
    }
  });
  document.getElementById('share-preview-list').addEventListener('click', async (e) => {
    const btn = e.target.closest('[data-revoke-share]');
    if (!btn) return;
    const pageId = Number(dialog.dataset.pageId);
    try {
      await api(`api/pages/${pageId}/shares/${btn.dataset.revokeShare}`, { method: 'DELETE' });
      await loadShareLinks(pageId);
    } catch (err) {
      showStatus(toast, err.message, true);
    }
  });
}

export function movedMessage(moved) {
  if (!moved) return '';
  if (moved.action === 'redirect') return ` ${moved.from} now redirects here.`;
  if (moved.action === 'delete') return ` ${moved.from} was removed.`;
  return ` ${moved.from} now belongs to another page and was left alone.`;
}

export async function publishPage() {
  if (state.page?.kind === 'global') return updateGlobalPages();
  if (!state.page || isArchivedPage(state.page)) return;
  await saveDraft(true);
  if (!(await confirmLinks(`api/pages/${state.page.id}/link-check`))) return;
  if (!(await confirmLinks(`api/pages/${state.page.id}/a11y-check`, 'a11y'))) return;
  const oldSlugAction = await askOldSlugAction(state.page);
  if (!oldSlugAction) return;
  try {
    const data = await api(`api/pages/${state.page.id}/publish`, {
      method: 'POST',
      body: JSON.stringify({ old_slug_action: oldSlugAction }),
    });
    state.page.status = 'published';
    state.page.archived_at = null;
    state.page.publish_at = null;
    syncSocialForm();
    state.page.published_slug = data.page?.published_slug ?? state.page.slug;
    setSaveState('Published');
    syncPageActions();
    const live = document.getElementById('btn-live');
    live.href = liveHref(data.url);
    live.classList.remove('hidden');
    showStatus(toast, `Published to ${data.path}.${movedMessage(data.moved)}`);
    emitStudio('publish', { page: state.page, path: data.path, url: data.url });
  } catch (e) {
    showStatus(toast, e.message, true);
    notifications?.refresh();
  }
}

export function formatBytes(bytes) {
  if (bytes < 1024) return `${bytes} B`;
  return `${(bytes / 1024).toFixed(1)} KB`;
}

export function formatRevisionTime(createdAt) {
  // SQLite datetime('now') is UTC without a zone marker.
  const date = new Date(`${String(createdAt).replace(' ', 'T')}Z`);
  return Number.isNaN(date.getTime()) ? String(createdAt) : date.toLocaleString();
}

export function renderHistoryList() {
  const list = document.getElementById('history-list');
  if (!revisionHistory.revisions.length) {
    list.innerHTML = '<li class="muted">This page has not been published yet.</li>';
    return;
  }
  list.innerHTML = revisionHistory.revisions.map((rev, index) => {
    const current = rev.id === revisionHistory.selectedId ? 'true' : 'false';
    const who = rev.created_by_name ? escapeHtml(rev.created_by_name) : 'system';
    const live = index === 0 ? ' · live' : '';
    const htmlOnly = rev.has_draft ? '' : ' · live page only';
    const pin = rev.pinned ? ' · pinned' : '';
    const name = rev.label ? `<span class="history-list__name">${escapeHtml(rev.label)}</span>` : '';
    return `<li><button type="button" data-revision-id="${rev.id}" aria-current="${current}">
      ${name}<span class="history-list__when">${escapeHtml(formatRevisionTime(rev.created_at))}</span>
      <span class="history-list__meta">${who} · ${formatBytes(rev.bytes)}${live}${pin}${htmlOnly}</span>
    </button></li>`;
  }).join('');
}

/** Published address as a full URL: relative ones (about.html) belong to the site, not to the studio panel URL. */
export function liveHref(url) {
  return new URL(url, siteBaseHref()).href;
}

export function siteBaseHref() {
  return new URL(appUrl('../'), window.location.href).href;
}

export function withBaseHref(html) {
  const base = `<base href="${escapeHtml(siteBaseHref()).replace(/"/g, '&quot;')}">`;
  if (/<head[^>]*>/i.test(html)) return html.replace(/<head[^>]*>/i, (m) => `${m}${base}`);
  return base + html;
}

export async function selectRevision(id) {
  revisionHistory.selectedId = id;
  renderHistoryList();
  const restoreBtn = document.getElementById('btn-history-restore');
  const meta = document.getElementById('history-meta');
  const frame = document.getElementById('history-frame');
  const latestId = revisionHistory.revisions[0]?.id ?? null;
  restoreBtn.disabled = true;
  meta.textContent = 'Loading…';
  const token = ++revisionHistory.loadToken;
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/revisions/${id}`);
    if (token !== revisionHistory.loadToken) return;
    const rev = data.revision;
    frame.srcdoc = withBaseHref(rev.html);
    const who = rev.created_by_name || 'system';
    const name = rev.label ? `“${rev.label}” · ` : '';
    meta.textContent = `${name}Published ${formatRevisionTime(rev.created_at)} by ${who}${rev.id === latestId ? ' (live now)' : ''}`;
    restoreBtn.disabled = rev.id === latestId;
    syncHistoryActions(rev);
  } catch (e) {
    if (token !== revisionHistory.loadToken) return;
    meta.textContent = e.message;
    frame.srcdoc = '';
  }
}

export async function openHistory() {
  const page = state.page;
  if (!page || isArchivedPage(page)) return;
  revisionHistory.pageId = page.id;
  revisionHistory.revisions = [];
  revisionHistory.selectedId = null;
  document.getElementById('history-frame').srcdoc = '';
  document.getElementById('history-meta').textContent = 'Loading…';
  document.getElementById('btn-history-restore').disabled = true;
  document.getElementById('history-list').innerHTML = '';
  document.getElementById('history-actions').hidden = true;
  closeCompare();
  showHistoryTab('published');
  document.getElementById('modal-history').showModal();
  try {
    const data = await api(`api/pages/${page.id}/revisions`);
    revisionHistory.revisions = data.revisions || [];
    renderHistoryList();
    if (revisionHistory.revisions.length) {
      await selectRevision(revisionHistory.revisions[0].id);
    } else {
      document.getElementById('history-meta').textContent = 'Publish this page to start its history.';
    }
  } catch (e) {
    document.getElementById('history-meta').textContent = e.message;
  }
}

export async function rollBackToSelected() {
  const id = revisionHistory.selectedId;
  const rev = revisionHistory.revisions.find((r) => r.id === id);
  if (!rev || !state.page || state.page.id !== revisionHistory.pageId) return;
  const when = formatRevisionTime(rev.created_at);
  const question = rev.has_draft
    ? `Put the version published ${when} back on the live site and in the editor? Unpublished changes to this page's draft will be replaced.`
    : `Put the version published ${when} back on the live site? This version was published before drafts were saved with each publish, so your draft stays as it is and publishing again replaces this rollback.`;
  if (!window.confirm(question)) return;
  const oldSlugAction = await askOldSlugAction(state.page);
  if (!oldSlugAction) return;
  const restoreBtn = document.getElementById('btn-history-restore');
  restoreBtn.disabled = true;
  // A pending autosave would write the old draft back over the restored one.
  if (rev.has_draft) clearTimeout(state.saveTimer);
  try {
    const data = await api(`api/pages/${revisionHistory.pageId}/revisions/${id}/restore`, {
      method: 'POST',
      body: JSON.stringify({ old_slug_action: oldSlugAction }),
    });
    revisionHistory.revisions = data.revisions || [];
    if (data.draft_restored) {
      // The server replaced the draft, so drop local edits and reload the editor from it.
      state.dirty = false;
      await openPage(revisionHistory.pageId);
    }
    state.page.status = 'published';
    state.page.published_slug = data.page?.published_slug ?? state.page.slug;
    setSaveState('Published');
    syncPageActions();
    const live = document.getElementById('btn-live');
    live.href = liveHref(data.url);
    live.classList.remove('hidden');
    await loadPages();
    await selectRevision(revisionHistory.revisions[0]?.id ?? id);
    let message = `Rolled back ${data.path} to the version from ${when}`;
    if (data.draft_restored) message += ', draft included';
    if (data.skipped_blocks) message += ` (${data.skipped_blocks} block${data.skipped_blocks === 1 ? '' : 's'} of a deleted type left out)`;
    showStatus(toast, `${message}.${movedMessage(data.moved)}`);
  } catch (e) {
    restoreBtn.disabled = false;
    showStatus(toast, e.message, true);
  }
}
