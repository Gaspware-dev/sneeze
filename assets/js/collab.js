import { escapeText, formatUtc } from './history.js';

// Teamwork in the studio: comments (page or block), the review step before publishing,
// and the "someone else is editing" warning. All state lives on the server; this module
// polls the presence endpoint and re-reads comments and review when the page changes.

const HEARTBEAT_MS = 15000;
const el = (id) => document.getElementById(id);

const REVIEW_LABELS = {
  idle: 'Request review',
  requested: 'In review',
  approved: 'Approved',
  changes_requested: 'Changes requested',
  stale: 'Approval out of date',
};

export function createCollab({
  api, toast, showStatus, getPage, getUser, hasBlock, selectBlock, getSelection, showDrawer, openPage, reloadPage, onReviewChange,
}) {
  let comments = [];
  let status = null;
  let pageId = null;
  let timer = null;
  let token = 0;
  let showResolved = false;
  let loadedUpdatedAt = null;

  const isAdmin = () => getUser()?.role === 'admin';
  const fail = (e) => showStatus(toast, e.message, true);

  // ---- review ----

  function reviewKey() {
    if (!status?.required) return null;
    const r = status.review;
    if (!r) return 'idle';
    if (r.state === 'approved') return r.current ? 'approved' : 'stale';
    if (r.state === 'requested') return 'requested';
    return 'changes_requested';
  }

  /** True when this user may not publish the open page yet. */
  function publishBlocked() {
    return Boolean(status?.required && !status.can_publish);
  }

  function publishHint() {
    if (!publishBlocked()) return '';
    return 'An admin has to approve this page before an editor can publish it. Open the Comments tab to request a review.';
  }

  function renderReview() {
    const box = el('collab-review');
    const btn = el('btn-review');
    const key = reviewKey();
    if (!key) {
      box.classList.add('hidden');
      btn.classList.add('hidden');
      return;
    }
    const r = status.review;
    const pending = key === 'requested';
    btn.classList.remove('hidden');
    btn.textContent = key === 'idle' && isAdmin() ? 'Review' : REVIEW_LABELS[key];
    btn.dataset.state = key;
    box.classList.remove('hidden');
    const who = (name) => escapeText(name || 'someone');
    let html = `<div class="collab-review__state" data-state="${key}"><strong>${REVIEW_LABELS[key]}</strong></div>`;
    if (r && r.state === 'requested') {
      html += `<p class="muted">${who(r.requested_by_name)} asked for a review ${escapeText(formatUtc(r.created_at))}.${r.request_note ? ` “${escapeText(r.request_note)}”` : ''}${r.current ? '' : ' The page changed since.'}</p>`;
    } else if (r && r.state === 'approved') {
      html += `<p class="muted">${who(r.reviewed_by_name)} approved this page ${escapeText(formatUtc(r.decided_at))}.${r.current ? ' You can publish it.' : ' It changed since, so it needs a new review.'}</p>`;
    } else if (r && r.state === 'changes_requested') {
      html += `<p class="muted">${who(r.reviewed_by_name)} sent it back: “${escapeText(r.review_note)}”</p>`;
    } else {
      html += '<p class="muted">Editors need an admin\'s approval before this page can be published.</p>';
    }
    if (status.can_request && !pending && key !== 'approved') {
      html += '<textarea id="collab-review-note" rows="2" maxlength="1000" placeholder="Note for the reviewer (optional)"></textarea>'
        + '<div class="collab-actions"><button type="button" class="btn btn--primary btn--sm" data-review="request">Request review</button></div>';
    } else if (status.can_request && pending) {
      html += '<div class="collab-actions"><button type="button" class="btn btn--ghost btn--sm" data-review="cancel">Withdraw request</button></div>';
    }
    if (status.can_decide && key !== 'approved') {
      html += '<textarea id="collab-review-note" rows="2" maxlength="1000" placeholder="Note (needed to send it back)"></textarea>'
        + '<div class="collab-actions"><button type="button" class="btn btn--primary btn--sm" data-review="approve">Approve this draft</button>'
        + '<button type="button" class="btn btn--ghost btn--sm" data-review="changes">Send back</button></div>';
    }
    box.innerHTML = html;
  }

  async function sendReview(action) {
    const note = el('collab-review-note')?.value || '';
    try {
      if (action === 'request') await flushSave();
      status = await api(`api/pages/${pageId}/review`, { method: 'POST', body: JSON.stringify({ action, note }) });
      renderReview();
      onReviewChange();
      loadQueue();
      const done = { request: 'Review requested', approve: 'Approved', changes: 'Sent back to the editor', cancel: 'Request withdrawn' };
      showStatus(toast, done[action] || 'Done');
    } catch (e) {
      fail(e);
    }
  }

  let flushSave = async () => {};

  async function loadReview() {
    const id = pageId;
    const mine = token;
    try {
      const data = await api(`api/pages/${id}/review`);
      if (mine !== token) return;
      status = data;
    } catch {
      status = null;
    }
    renderReview();
    onReviewChange();
  }

  async function loadQueue() {
    const wrap = el('collab-queue-wrap');
    if (!isAdmin() || !status?.required) {
      wrap.classList.add('hidden');
      return;
    }
    try {
      const { reviews } = await api('api/reviews');
      wrap.classList.remove('hidden');
      const list = el('collab-queue');
      list.innerHTML = reviews.length
        ? reviews.map((r) => `<li><button type="button" class="link-button" data-open-page="${r.page_id}">${escapeText(r.page_title)}</button> <span class="muted">${escapeText(r.requested_by_name)}</span></li>`).join('')
        : '<li class="muted">Nothing is waiting.</li>';
    } catch {
      wrap.classList.add('hidden');
    }
  }

  // ---- comments ----

  function fillScope() {
    const select = el('collab-scope');
    const sel = getSelection();
    const keep = select.value;
    select.innerHTML = '<option value="">Whole page</option>';
    if (sel && sel.id > 0) {
      const opt = document.createElement('option');
      opt.value = String(sel.id);
      opt.textContent = `Block: ${sel.label}`;
      select.appendChild(opt);
      select.value = keep === opt.value ? keep : '';
    } else if (sel) {
      const opt = document.createElement('option');
      opt.disabled = true;
      opt.textContent = 'Selected block (save the page first)';
      select.appendChild(opt);
    }
  }

  function commentHtml(c, isReply) {
    const user = getUser();
    const mine = c.user_id === user?.id;
    const canDelete = mine || isAdmin();
    const when = escapeText(formatUtc(c.created_at));
    const edited = c.updated_at !== c.created_at ? ' <span class="muted">(edited)</span>' : '';
    return `<div class="collab-comment${isReply ? ' collab-comment--reply' : ''}" data-comment="${c.id}">
      <div class="collab-comment__meta"><strong>${escapeText(c.username)}</strong> <span class="muted">${when}</span>${edited}</div>
      <p class="collab-comment__body">${escapeText(c.body)}</p>
      <div class="collab-comment__actions">
        ${isReply ? '' : `<button type="button" class="link-button" data-act="reply">Reply</button>
        <button type="button" class="link-button" data-act="resolve">${c.resolved_at ? 'Reopen' : 'Resolve'}</button>`}
        ${mine ? '<button type="button" class="link-button" data-act="edit">Edit</button>' : ''}
        ${canDelete ? '<button type="button" class="link-button" data-act="delete">Delete</button>' : ''}
      </div></div>`;
  }

  function renderComments() {
    const open = comments.filter((c) => !c.resolved_at).length;
    el('drawer-tab-comments').textContent = open ? `Comments (${open})` : 'Comments';
    const list = el('collab-threads');
    const shown = comments.filter((c) => showResolved || !c.resolved_at);
    if (!shown.length) {
      list.innerHTML = `<p class="muted">${comments.length ? 'No open comments.' : 'No comments yet.'}</p>`;
      return;
    }
    list.innerHTML = shown.map((c) => {
      const anchor = c.block_id !== null
        ? (c.block_exists && hasBlock(c.block_id)
          ? `<button type="button" class="collab-anchor" data-block="${c.block_id}">${escapeText(c.block_label || 'Block')}</button>`
          : `<span class="collab-anchor collab-anchor--gone" title="This block was removed or the page was restored">${escapeText(c.block_label || 'Block')} (removed)</span>`)
        : '<span class="collab-anchor collab-anchor--page">Whole page</span>';
      return `<article class="collab-thread${c.resolved_at ? ' is-resolved' : ''}" data-thread="${c.id}">
        ${anchor}${c.resolved_at ? ' <span class="muted">Resolved</span>' : ''}
        ${commentHtml(c, false)}${c.replies.map((r) => commentHtml(r, true)).join('')}</article>`;
    }).join('');
  }

  async function loadComments() {
    const id = pageId;
    const mine = token;
    try {
      const data = await api(`api/pages/${id}/comments`);
      if (mine !== token) return;
      comments = data.comments;
    } catch {
      comments = [];
    }
    renderComments();
  }

  async function postComment(body, blockId, parentId) {
    await api(`api/pages/${pageId}/comments`, {
      method: 'POST',
      body: JSON.stringify({ body, block_id: blockId, parent_id: parentId }),
    });
    await loadComments();
  }

  function replyForm(thread) {
    thread.querySelector('.collab-reply')?.remove();
    const form = document.createElement('form');
    form.className = 'collab-reply';
    form.innerHTML = '<label class="sr-only">Reply</label><textarea rows="2" maxlength="4000" placeholder="Write a reply"></textarea>'
      + '<div class="collab-actions"><button type="submit" class="btn btn--primary btn--sm">Reply</button>'
      + '<button type="button" class="btn btn--ghost btn--sm" data-cancel>Cancel</button></div>';
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      const body = form.querySelector('textarea').value.trim();
      if (!body) return;
      try {
        await postComment(body, null, Number(thread.dataset.thread));
      } catch (err) {
        fail(err);
      }
    });
    form.querySelector('[data-cancel]').addEventListener('click', () => form.remove());
    thread.appendChild(form);
    form.querySelector('textarea').focus();
  }

  function editForm(node, id) {
    const found = comments.flatMap((c) => [c, ...c.replies]).find((c) => c.id === id);
    const body = node.querySelector('.collab-comment__body');
    const form = document.createElement('form');
    form.className = 'collab-reply';
    form.innerHTML = '<textarea rows="3" maxlength="4000"></textarea><div class="collab-actions"><button type="submit" class="btn btn--primary btn--sm">Save</button><button type="button" class="btn btn--ghost btn--sm" data-cancel>Cancel</button></div>';
    form.querySelector('textarea').value = found?.body || '';
    form.addEventListener('submit', async (e) => {
      e.preventDefault();
      try {
        await api(`api/comments/${id}`, { method: 'PUT', body: JSON.stringify({ body: form.querySelector('textarea').value }) });
        await loadComments();
      } catch (err) {
        fail(err);
      }
    });
    form.querySelector('[data-cancel]').addEventListener('click', () => renderComments());
    body.replaceWith(form);
    form.querySelector('textarea').focus();
  }

  // ---- presence ----

  function banner(text, withReload) {
    el('collab-banner').classList.toggle('hidden', !text);
    el('collab-banner-text').textContent = text;
    el('collab-banner-reload').classList.toggle('hidden', !withReload);
  }

  async function beat() {
    const page = getPage();
    if (!page || page.id !== pageId || document.hidden) return;
    const mine = token;
    try {
      const data = await api(`api/pages/${pageId}/presence`, { method: 'POST', body: '{}' });
      if (mine !== token) return;
      const names = data.editors.map((e) => e.username);
      const savedElsewhere = loadedUpdatedAt && data.updated_at !== loadedUpdatedAt && data.saved_by && data.saved_by !== getUser()?.username;
      if (savedElsewhere) {
        banner(`${data.saved_by} saved this page after you opened it. Reload to see their changes before you save, or you may overwrite them.`, true);
      } else if (names.length) {
        const who = names.length === 1 ? names[0] : `${names.slice(0, -1).join(', ')} and ${names[names.length - 1]}`;
        banner(`${who} ${names.length === 1 ? 'has' : 'have'} this page open too. Saves from both of you can overwrite each other.`, false);
      } else {
        banner('', false);
      }
    } catch {
      // Presence is advisory; a failed beat just means no banner this round.
    }
  }

  /** The page was loaded or saved by this user: its updated_at is now the baseline. */
  function noteSaved(page) {
    if (page && page.id === pageId) loadedUpdatedAt = page.updated_at;
    if (page && page.id === pageId) {
      loadReview();
      banner('', false);
    }
  }

  function stop() {
    clearInterval(timer);
    timer = null;
    if (pageId) api(`api/pages/${pageId}/presence`, { method: 'DELETE' }).catch(() => {});
  }

  function pageOpened(page) {
    stop();
    token += 1;
    comments = [];
    status = null;
    banner('', false);
    pageId = page && page.kind !== 'global' ? page.id : null;
    loadedUpdatedAt = page?.updated_at ?? null;
    renderComments();
    renderReview();
    el('collab-composer').classList.toggle('hidden', !pageId);
    if (!pageId) return;
    fillScope();
    loadComments();
    loadReview().then(loadQueue);
    beat();
    timer = setInterval(beat, HEARTBEAT_MS);
  }

  function bind({ flush }) {
    flushSave = flush;
    el('btn-review').addEventListener('click', () => showDrawer('comments'));
    el('collab-banner-reload').addEventListener('click', () => reloadPage());
    el('collab-show-resolved').addEventListener('change', (e) => {
      showResolved = e.target.checked;
      renderComments();
    });
    el('collab-review').addEventListener('click', (e) => {
      const btn = e.target.closest('[data-review]');
      if (btn) sendReview(btn.dataset.review);
    });
    el('collab-queue').addEventListener('click', (e) => {
      const btn = e.target.closest('[data-open-page]');
      if (btn) openPage(Number(btn.dataset.openPage));
    });
    el('collab-composer').addEventListener('submit', async (e) => {
      e.preventDefault();
      const field = el('collab-body');
      const body = field.value.trim();
      if (!body || !pageId) return;
      const block = el('collab-scope').value;
      try {
        await postComment(body, block ? Number(block) : null, null);
        field.value = '';
      } catch (err) {
        fail(err);
      }
    });
    el('collab-threads').addEventListener('click', async (e) => {
      const anchor = e.target.closest('[data-block]');
      if (anchor) {
        selectBlock(Number(anchor.dataset.block));
        return;
      }
      const btn = e.target.closest('[data-act]');
      if (!btn) return;
      const node = btn.closest('[data-comment]');
      const id = Number(node.dataset.comment);
      try {
        if (btn.dataset.act === 'reply') replyForm(btn.closest('[data-thread]'));
        if (btn.dataset.act === 'edit') editForm(node, id);
        if (btn.dataset.act === 'resolve') {
          const resolved = !comments.find((c) => c.id === id)?.resolved_at;
          await api(`api/comments/${id}/resolve`, { method: 'POST', body: JSON.stringify({ resolved }) });
          await loadComments();
        }
        if (btn.dataset.act === 'delete' && window.confirm('Delete this comment?')) {
          await api(`api/comments/${id}`, { method: 'DELETE' });
          await loadComments();
        }
      } catch (err) {
        fail(err);
      }
    });
    document.addEventListener('visibilitychange', () => {
      if (!document.hidden) beat();
    });
  }

  return { bind, pageOpened, noteSaved, selectionChanged: fillScope, publishBlocked, publishHint };
}
