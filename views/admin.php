<?php
/** @var string $assetBase */
/** @var string $title */
$user = Auth::user();
?>
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <meta name="color-scheme" content="light dark">
  <script>
    // Apply the saved studio theme before first paint (see assets/js/appearance.js).
    (function () {
      var c = null;
      try { c = localStorage.getItem('sneeze.studio.appearance'); } catch (e) {}
      var dark = c === 'dark' || (c !== 'light' && window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches);
      document.documentElement.dataset.theme = dark ? 'dark' : 'light';
    })();
  </script>
  <meta name="sneeze-route" content="<?= htmlspecialchars($routePrefix ?? '') ?>">
  <title><?= htmlspecialchars($title) ?></title>
  <?php require __DIR__ . '/partials/favicon.php'; ?>
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/tokens.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/base.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/components.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/admin.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/studio.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/palette.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/css/dark.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/codemirror.min.css">
  <link rel="stylesheet" href="<?= htmlspecialchars($assetBase) ?>/vendor/quill/quill.snow.css">
</head>
<body class="studio-app">
  <a class="skip-link" href="#studio-main">Skip to content</a>
  <div class="studio-shell">
    <aside class="studio-sidebar" id="studio-sidebar">
      <nav class="studio-nav" id="workspace-nav" aria-label="Workspaces">
        <div class="studio-nav-section" data-nav-section="content">
          <p class="studio-nav-section__label">Content</p>
          <div class="studio-nav-section__links">
            <button type="button" class="studio-workspaces__btn" data-workspace="dashboard">Dashboard</button>
            <button type="button" class="studio-workspaces__btn" data-workspace="all-pages">Pages</button>
            <button type="button" class="studio-workspaces__btn is-active" data-workspace="studio">Studio</button>
            <button type="button" class="studio-workspaces__btn pro-only admin-only hidden" data-workspace="library">Library</button>
            <button type="button" class="studio-workspaces__btn" data-workspace="media">Media</button>
            <button type="button" class="studio-workspaces__btn" data-workspace="forms">Forms</button>
          </div>
        </div>
        <div class="studio-nav-section" data-nav-section="site">
          <p class="studio-nav-section__label">Site</p>
          <div class="studio-nav-section__links">
            <button type="button" class="studio-workspaces__btn studio-nav-parent admin-only hidden" data-workspace="design" data-sub="brand" data-nav-parent="design">Design</button>
            <div class="studio-nav-sub admin-only hidden" id="design-subnav" aria-label="Design sections">
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="design" data-sub="brand">Colors &amp; fonts</button>
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="design" data-sub="layout">Header, footer &amp; menu</button>
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub pro-only" data-workspace="design" data-sub="code">Styles &amp; scripts</button>
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="design" data-sub="themes">Themes</button>
            </div>
            <button type="button" class="studio-workspaces__btn admin-only hidden" data-workspace="users">Users</button>
            <button type="button" class="studio-workspaces__btn studio-nav-parent admin-only hidden" data-workspace="settings" data-sub="general" data-nav-parent="settings">Settings</button>
            <div class="studio-nav-sub admin-only hidden" id="settings-subnav" aria-label="Settings sections">
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="settings" data-sub="general">General</button>
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="settings" data-sub="publishing">Publishing</button>
              <button type="button" class="studio-workspaces__btn studio-workspaces__btn--sub" data-workspace="settings" data-sub="backup">Maintenance</button>
            </div>
            <button type="button" class="studio-workspaces__btn admin-only hidden" data-workspace="plugins">Plugins</button>
          </div>
        </div>
        <div class="studio-nav-section hidden" data-nav-section="plugins">
          <p class="studio-nav-section__label">Plugins</p>
          <div class="studio-nav-section__links"></div>
        </div>
      </nav>
    </aside>

    <div class="studio-scrim" id="nav-scrim" aria-hidden="true"></div>
    <div class="studio-main" id="studio-main" role="main" tabindex="-1">
  <header class="studio-top">
    <button type="button" class="btn btn--header btn--sm" id="btn-nav-toggle" aria-controls="studio-sidebar" aria-expanded="true">Menu</button>
    <div class="studio-top__brand">
      <img src="<?= htmlspecialchars($assetBase) ?>/img/favicon.png" alt="" class="brand-logo brand-logo--icon" width="32" height="32">
      <span id="app-title" class="studio-top__title"><?= htmlspecialchars($title) ?></span>
    </div>

    <div class="studio-top__page" data-page-only>
      <label class="studio-page-picker">
        <span class="sr-only">Page</span>
        <select id="page-select"></select>
      </label>
      <button type="button" class="btn btn--header btn--sm" id="btn-new-page">New page</button>
      <div class="menu" data-menu>
        <button type="button" class="btn btn--header btn--sm" id="btn-page-menu" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="page-menu-panel"><span class="menu__label">Page </span>&#8943;</button>
        <div class="menu__panel" id="page-menu-panel" role="menu" hidden>
          <button type="button" class="menu__item menu__item--mobile" role="menuitem" data-click="#btn-new-page">New page</button>
          <button type="button" class="menu__item menu__item--mobile" data-studio-only role="menuitem" data-click="#btn-save-draft">Save draft</button>
          <button type="button" class="menu__item" role="menuitem" id="btn-duplicate-page" disabled title="Copy this page and its blocks as a new draft">Duplicate</button>
          <button type="button" class="menu__item" role="menuitem" id="btn-history" disabled title="Browse published versions of this page and roll back">History</button>
          <button type="button" class="menu__item" role="menuitem" id="btn-share-preview" disabled title="Make an expiring link that shows this draft to anyone, without signing in">Share preview</button>
          <button type="button" class="menu__item pro-only admin-only hidden" role="menuitem" id="btn-import-html">Import HTML</button>
          <button type="button" class="menu__item pro-only admin-only hidden" role="menuitem" id="btn-import-site" title="Import a Markdown folder, an HTML folder or a WordPress export">Import site</button>
          <button type="button" class="menu__item" role="menuitem" id="btn-archive-page" disabled>Archive</button>
          <button type="button" class="menu__item menu__item--danger admin-only hidden" role="menuitem" id="btn-delete-page" disabled>Delete</button>
        </div>
      </div>
    </div>

    <div class="studio-top__spacer"></div>

    <button type="button" class="btn btn--header btn--sm" id="btn-palette" title="Search pages, settings and actions (Ctrl+K)">Search</button>
    <button type="button" class="btn btn--header btn--sm" id="btn-appearance" title="Studio theme" aria-label="Studio theme">&#127763;</button>

    <div class="mode-switch" id="mode-switch" role="group" aria-label="Interface mode">
      <button type="button" data-mode="simple" aria-pressed="true" title="Guided editing with safe presets">Simple</button>
      <button type="button" data-mode="pro" aria-pressed="false" title="Raw values, code and layer tools">Pro</button>
    </div>

    <div class="studio-top__status">
      <button type="button" id="save-state" class="save-state" data-studio-only data-state="idle" disabled aria-live="polite">Ready</button>
      <button type="button" class="btn btn--header btn--sm hidden" data-studio-only id="btn-review" title="Open the review step for this page"></button>
      <button type="button" class="btn btn--header btn--sm" data-studio-only id="btn-save-draft">Save draft</button>
      <button type="button" class="btn btn--primary btn--sm" id="btn-publish">Publish</button>
    </div>

    <div id="toolbar-plugin-slots" class="studio-toolbar-slots"></div>

    <div class="notif" id="notif">
      <button type="button" class="btn btn--header btn--sm notif__bell" id="notif-bell" aria-haspopup="dialog" aria-expanded="false" aria-controls="notif-panel" title="Notifications">
        <span aria-hidden="true">&#128276;</span><span class="sr-only">Notifications</span>
        <span class="notif__badge hidden" id="notif-badge" aria-hidden="true">0</span>
      </button>
      <section class="notif__panel hidden" id="notif-panel" role="dialog" aria-label="Notifications">
        <header class="notif__head">
          <strong>Notifications</strong>
          <span class="notif__head-actions">
            <button type="button" class="btn btn--ghost btn--sm" id="notif-read-all">Mark all read</button>
            <button type="button" class="btn btn--ghost btn--sm" id="notif-clear">Clear all</button>
          </span>
        </header>
        <div class="notif__filters" role="group" aria-label="Filter notifications">
          <button type="button" class="notif__filter is-active" data-notif-filter="all" aria-pressed="true">All</button>
          <button type="button" class="notif__filter" data-notif-filter="unread" aria-pressed="false">Unread</button>
        </div>
        <ul class="notif__list" id="notif-list"></ul>
        <p class="muted notif__empty hidden" id="notif-empty">Nothing here. Comments, review requests, failed publishes and plugin notices show up in this list.</p>
        <button type="button" class="btn btn--ghost btn--sm hidden" id="notif-more">Show older</button>
      </section>
    </div>

    <div class="menu" data-menu>
      <button type="button" class="btn btn--header btn--sm" id="btn-account-menu" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="account-menu-panel" title="Account"><span id="user-label"><?= htmlspecialchars($user['username'] ?? '') ?></span> &#9662;</button>
      <div class="menu__panel" id="account-menu-panel" role="menu" hidden>
        <button type="button" class="menu__item" role="menuitem" data-click="#btn-palette">Search <kbd>Ctrl K</kbd></button>
        <button type="button" class="menu__item" role="menuitem" data-click="#btn-appearance">Switch theme</button>
        <button type="button" class="menu__item menu__item--mobile" role="menuitem" data-click="#mode-switch [data-mode=simple]">Simple mode</button>
        <button type="button" class="menu__item menu__item--mobile" role="menuitem" data-click="#mode-switch [data-mode=pro]">Pro mode</button>
        <button type="button" class="menu__item" role="menuitem" data-click="#dashboard-tour">Take the tour</button>
        <button type="button" class="menu__item" role="menuitem" id="btn-profile">Profile</button>
        <button type="button" class="menu__item" role="menuitem" id="btn-security">Security</button>
        <button type="button" class="menu__item" role="menuitem" id="btn-change-password">Change password</button>
        <button type="button" class="menu__item" role="menuitem" id="btn-logout">Log out</button>
      </div>
    </div>
  </header>

  <div id="global-status" class="toast-stack"></div>

  <!-- Studio -->
  <div class="workspace is-active" id="workspace-studio">
    <aside class="drawer" id="studio-drawer" aria-label="Page structure">
      <div class="side-tabs" id="drawer-tabs">
        <button type="button" class="is-active" data-drawer="sections">Sections</button>
        <button type="button" data-drawer="outline">Outline</button>
        <button type="button" data-drawer="brand">Brand</button>
        <button type="button" data-drawer="comments" id="drawer-tab-comments">Comments</button>
      </div>
      <div class="drawer__body is-active" id="drawer-sections">
        <input type="search" id="palette-search" class="palette-search" placeholder="Find a section…" aria-label="Find a section" autocomplete="off">
        <div class="palette palette--sections" id="block-palette"></div>
        <div class="outline-head"><strong>Global sections</strong></div>
        <div class="global-list" id="global-list"></div>
        <div class="outline-head"><strong>Layout &amp; primitives</strong></div>
        <div class="palette" id="primitive-palette"></div>
      </div>
      <div class="drawer__body" id="drawer-outline">
        <div class="outline-head">
          <strong>Page outline</strong>
          <span class="muted" id="selected-label"></span>
        </div>
        <p class="muted palette-hint">Drag rows to reorder.</p>
        <div class="outline" id="block-outline"></div>
      </div>
      <div class="drawer__body" id="drawer-brand">
        <div id="brand-simple">
          <p class="muted brand-intro">Hover a color to see where it is used. Changes preview live; Save brand applies them to every page.</p>
          <div class="brand-preview" id="brand-preview" aria-label="Preview of where each color is used"></div>
          <div class="outline-head"><strong>Colors</strong></div>
          <div id="brand-colors"></div>
          <div class="outline-head"><strong>Shape &amp; size</strong></div>
          <div id="brand-shape"></div>
          <div class="outline-head"><strong>Font pairing</strong></div>
          <div class="brand-fonts" id="brand-fonts"></div>
        </div>
        <div class="pro-only">
          <div class="outline-head"><strong>Design tokens</strong></div>
          <div id="brand-tokens"></div>
          <div class="brand-add">
            <input type="text" id="brand-new-token" placeholder="group.name (e.g. space.lg)" aria-label="New token name">
            <button type="button" class="btn btn--ghost btn--sm" id="brand-add-token">Add</button>
          </div>
        </div>
        <p class="contact-form__status hidden" id="brand-status" role="status"></p>
        <div class="admin-only hidden" id="brand-save-row"><button type="button" class="btn btn--primary btn--sm" id="brand-save">Save brand</button></div>
        <p class="muted admin-note hidden" id="brand-readonly">Only admins can change the brand.</p>
      </div>
      <div class="drawer__body" id="drawer-comments">
        <section class="collab-review hidden" id="collab-review" aria-label="Review before publishing"></section>
        <div class="outline-head"><strong>Comments</strong>
          <label class="muted collab-toggle"><input type="checkbox" id="collab-show-resolved"> Resolved</label>
        </div>
        <form class="collab-composer" id="collab-composer">
          <label class="sr-only" for="collab-body">New comment</label>
          <textarea id="collab-body" rows="3" maxlength="4000" placeholder="Leave a comment for your team"></textarea>
          <div class="collab-composer__row">
            <label class="sr-only" for="collab-scope">Comment on</label>
            <select id="collab-scope"></select>
            <button type="submit" class="btn btn--primary btn--sm">Comment</button>
          </div>
        </form>
        <div class="collab-threads" id="collab-threads"></div>
        <div class="admin-only hidden" id="collab-queue-wrap">
          <div class="outline-head"><strong>Waiting for review</strong></div>
          <ul class="collab-queue" id="collab-queue"></ul>
        </div>
      </div>
    </aside>

    <section class="preview-pane">
      <div class="collab-banner hidden" id="collab-banner" role="status" aria-live="polite">
        <span id="collab-banner-text"></span>
        <button type="button" class="btn btn--ghost btn--sm hidden" id="collab-banner-reload">Reload page</button>
      </div>
      <div class="global-banner hidden" id="global-banner" role="region" aria-label="Editing a global section">
        <span class="global-banner__label">Global section</span>
        <input type="text" id="global-name" aria-label="Global section name">
        <span class="muted" id="global-uses"></span>
        <span class="global-banner__spacer"></span>
        <button type="button" class="btn btn--primary btn--sm" id="global-update">Update pages</button>
        <button type="button" class="btn btn--ghost btn--sm" id="global-back">Done</button>
        <button type="button" class="btn btn--ghost btn--sm admin-only hidden" id="global-delete" title="Delete this section (only when no page uses it)">Delete</button>
      </div>
      <div class="preview-toolbar">
        <button type="button" class="preview-tool panel-toggle" id="btn-panel-left" aria-pressed="true" aria-controls="studio-drawer" title="Hide sections panel ([)"><span aria-hidden="true">&#9776;</span> Sections</button>
        <div class="history-controls">
          <button type="button" id="btn-undo" disabled title="Undo (Ctrl+Z)">Undo</button>
          <button type="button" id="btn-redo" disabled title="Redo (Ctrl+Shift+Z)">Redo</button>
        </div>
        <div class="preview-widths" role="group" aria-label="Preview width">
          <button type="button" class="is-active" data-device="desktop" aria-pressed="true" title="Desktop (full width)">Desktop</button>
          <button type="button" data-device="tablet" aria-pressed="false" title="Tablet, 768px (images use the medium crop up to 1024px)">Tablet</button>
          <button type="button" data-device="phone" aria-pressed="false" title="Phone, 390px (images use the small crop up to 640px)">Phone</button>
        </div>
        <span class="preview-size muted" id="preview-size" aria-live="polite"></span>
        <div class="menu menu--right" data-menu>
          <button type="button" class="preview-tool" data-menu-toggle aria-haspopup="menu" aria-expanded="false" aria-controls="canvas-menu-panel" title="More canvas actions">More &#8943;</button>
          <div class="menu__panel" id="canvas-menu-panel" role="menu" hidden>
            <button type="button" id="btn-paste-block" class="menu__item" role="menuitem" title="Paste a copied block after the selected one (Ctrl+V)">Paste block</button>
            <button type="button" id="btn-versions" class="menu__item" role="menuitem" title="Browse earlier versions and revert">Versions</button>
            <button type="button" id="btn-guides" class="menu__item pro-only" role="menuitem" aria-pressed="false" title="Show column guides">Column guides</button>
            <a href="#" class="menu__item preview-live hidden" id="btn-live" role="menuitem" target="_blank" rel="noopener">Open published</a>
          </div>
        </div>
        <button type="button" class="preview-tool panel-toggle" id="btn-panel-right" aria-pressed="true" aria-controls="studio-inspector" title="Hide inspector (])">Inspector <span aria-hidden="true">&#9703;</span></button>
      </div>
      <div class="preview-stage" id="preview-stage">
        <iframe id="preview-frame" title="Live preview" sandbox="allow-scripts allow-same-origin"></iframe>
      </div>
      <nav class="canvas-crumbs" id="canvas-crumbs" aria-label="Selected block path"></nav>
    </section>

    <div class="studio-scrim" id="studio-scrim"></div>

    <aside class="side-pane" id="studio-inspector" aria-label="Inspector">
      <div class="side-tabs" id="side-tabs">
        <button type="button" class="is-active" data-tab="write">Content</button>
        <button type="button" data-tab="design">Design</button>
        <button type="button" data-tab="settings">Settings</button>
        <button type="button" class="pro-only" data-tab="code">Code</button>
      </div>

      <div class="side-tab is-active" id="tab-write">
        <div id="write-fields" class="write-fields">
          <p class="muted">Select a block in the outline or preview.</p>
        </div>
        <div id="write-plugin-slots" class="plugin-slots"></div>
      </div>

      <div class="side-tab" id="tab-design">
        <div id="design-fields" class="design-fields"></div>
      </div>

      <div class="side-tab" id="tab-settings">
        <div id="block-settings" class="block-settings"></div>
        <form id="page-meta" class="meta-form">
          <details class="acc" open><summary>Page</summary>
          <div class="contact-form__field">
            <label for="page-title">Page title</label>
            <input type="text" id="page-title">
          </div>
          <div class="contact-form__field">
            <label for="page-slug">Slug</label>
            <input type="text" id="page-slug">
          </div>
          <div class="contact-form__field hidden" id="page-language-field">
            <label for="page-lang">Language</label>
            <select id="page-lang"></select>
            <label for="page-translation-of" style="margin-top:0.5rem">Translation of</label>
            <select id="page-translation-of"></select>
            <div id="page-translate-buttons" style="margin-top:0.5rem"></div>
          </div>
          </details>
          <details class="acc"><summary>SEO &amp; social</summary>
          <div class="contact-form__field">
            <label for="page-seo">SEO description</label>
            <textarea id="page-seo" rows="2"></textarea>
          </div>
          <div class="contact-form__field">
            <label for="page-og-title">Social title</label>
            <input type="text" id="page-og-title" placeholder="Uses the page title when empty">
          </div>
          <div class="contact-form__field">
            <label for="page-og-image">Social image</label>
            <div class="image-field">
              <input type="text" id="page-og-image" placeholder="uploads/… or https://…">
              <button type="button" class="btn btn--ghost btn--sm" id="page-og-image-pick">Library</button>
            </div>
          </div>
          <div class="contact-form__field">
            <label for="page-og-image-alt">Social image description</label>
            <input type="text" id="page-og-image-alt" maxlength="420" placeholder="What the image shows, for people who cannot see it">
          </div>
          <div class="contact-form__field">
            <label for="page-canonical">Canonical URL</label>
            <input type="url" id="page-canonical" placeholder="https://example.com/page.html">
          </div>
          <div class="contact-form__field">
            <label for="page-schema">Structured data (JSON-LD)</label>
            <select id="page-schema-example" aria-label="Insert a structured data example">
              <option value="">Insert an example…</option>
              <option>Article</option><option>Product</option><option>SoftwareApplication</option>
              <option>Service</option><option>Event</option><option>LocalBusiness</option>
            </select>
            <textarea id="page-schema" class="code-textarea" rows="6" spellcheck="false" placeholder='{"@type": "Product", "offers": {"@type": "Offer", "price": "0", "priceCurrency": "USD"}}'></textarea>
            <p class="muted" style="margin-top:0.5rem">Optional schema.org data for search engines, as a JSON object or a list of them. The page's name, description, address and image are added when you leave them out. Questions in Accordion blocks and the site's organization are added automatically (Settings → Search engines &amp; AI).</p>
          </div>
          <label class="toolchain-check" for="page-noindex">
            <input type="checkbox" id="page-noindex">
            Hide from search engines and site search
          </label>
          </details>
          <div id="page-plugin-fields" class="hidden"></div>
          <div id="page-plugin-slots" class="plugin-slots"></div>
          <details class="acc"><summary>Publishing</summary>
          <div class="contact-form__field">
            <label for="page-publish-at">Publish at</label>
            <input type="datetime-local" id="page-publish-at">
          </div>
          <div class="contact-form__field">
            <label for="page-unpublish-at">Unpublish at</label>
            <input type="datetime-local" id="page-unpublish-at">
            <p class="muted" style="margin:0.25rem 0 0">Your local time. The saved draft goes live at that time; a cron job (Settings → Scheduled publishing) or a studio visit triggers it.</p>
          </div>
          </details>
          <details class="acc pro-only"><summary>Header &amp; footer</summary>
          <div class="contact-form__field">
            <label for="page-header-mode">Header</label>
            <select id="page-header-mode">
              <option value="inherit">Sitewide</option>
              <option value="custom">Custom</option>
              <option value="none">None</option>
            </select>
          </div>
          <div class="contact-form__field hidden" id="page-header-wrap">
            <label for="page-header-html">Custom header HTML</label>
            <textarea id="page-header-html" rows="6" class="code-textarea" spellcheck="false"></textarea>
          </div>
          <div class="contact-form__field">
            <label for="page-footer-mode">Footer</label>
            <select id="page-footer-mode">
              <option value="inherit">Sitewide</option>
              <option value="custom">Custom</option>
              <option value="none">None</option>
            </select>
          </div>
          <div class="contact-form__field hidden" id="page-footer-wrap">
            <label for="page-footer-html">Custom footer HTML</label>
            <textarea id="page-footer-html" rows="5" class="code-textarea" spellcheck="false"></textarea>
          </div>
          </details>
          <details class="acc pro-only"><summary>Global assets</summary>
          <div class="contact-form__field">
            <span class="field-label">Global assets on this page</span>
            <div id="page-asset-excludes" class="page-asset-excludes muted">Load Design assets to choose exclusions.</div>
          </div>
          </details>
        </form>
      </div>

      <div class="side-tab" id="tab-code">
        <div class="code-toolbar">
          <select id="code-target">
            <option value="block-html">Block HTML</option>
            <option value="block-css">Block CSS</option>
            <option value="block-js">Block TypeScript</option>
            <option value="template-html">Template HTML</option>
            <option value="template-css">Template CSS</option>
            <option value="template-js">Template TypeScript</option>
            <option value="page-css">Page CSS</option>
            <option value="page-js">Page TypeScript</option>
          </select>
          <button type="button" class="btn btn--ghost btn--sm admin-only hidden" id="btn-save-code">Save definition</button>
        </div>
        <div class="codemirror-wrap" id="code-wrap"></div>
      </div>
    </aside>
  </div>

  <!-- Dashboard -->
  <div class="workspace workspace--scroll" id="workspace-dashboard">
    <div class="ws-head">
      <div>
        <h2>Dashboard</h2>
        <p class="muted">Pick up where you left off.</p>
      </div>
      <div class="ws-head__actions">
        <button type="button" class="hidden" id="dashboard-tour" tabindex="-1" aria-hidden="true">Take the tour</button>
        <button type="button" class="btn btn--primary btn--sm" id="dashboard-new">New page</button>
      </div>
    </div>
    <div id="dashboard-body" class="dash"></div>
    <div id="dashboard-plugin-slots" class="dash-plugin-slots"></div>
  </div>

  <!-- Pages -->
  <div class="workspace workspace--scroll" id="workspace-all-pages">
    <div class="ws-head">
      <div>
        <h2>Pages</h2>
        <p class="muted">Search, group into folders, and publish or archive several pages at once.</p>
      </div>
      <div class="ws-head__actions">
        <details class="row-menu admin-only hidden">
          <summary>More</summary>
          <div class="row-menu__panel">
            <button type="button" class="btn btn--ghost btn--sm" data-open-find>Find &amp; replace</button>
            <button type="button" class="btn btn--ghost btn--sm" data-open-trash>Trash</button>
          </div>
        </details>
        <button type="button" class="btn btn--primary btn--sm" id="pages-new">New page</button>
      </div>
    </div>
    <div class="pages-tools">
      <label class="sr-only" for="pages-search">Search pages</label>
      <input type="search" id="pages-search" placeholder="Search by title, address or folder" autocomplete="off">
      <label class="sr-only" for="pages-status">Show</label>
      <select id="pages-status">
        <option value="active">Active</option>
        <option value="published">Published</option>
        <option value="draft">Drafts</option>
        <option value="archived">Archived</option>
        <option value="all">All</option>
      </select>
      <label class="sr-only" for="pages-kind">Kind of page</label>
      <select id="pages-kind" class="hidden"></select>
    </div>
    <div class="pages-bar">
      <label class="pages-bar__all"><input type="checkbox" id="pages-select-all"> <span>Select all</span></label>
      <div class="pages-bulk hidden" id="pages-bulk">
        <span id="pages-bulk-count" class="muted"></span>
        <button type="button" class="btn btn--primary btn--sm" id="pages-bulk-publish">Publish</button>
        <button type="button" class="btn btn--ghost btn--sm" id="pages-bulk-archive">Archive</button>
        <button type="button" class="btn btn--ghost btn--sm hidden" id="pages-bulk-restore">Restore</button>
        <select id="pages-bulk-move" aria-label="Move selected pages to a folder"></select>
        <select id="pages-bulk-more" aria-label="More actions for the selected pages"></select>
        <button type="button" class="btn btn--ghost btn--sm" id="pages-bulk-clear">Clear</button>
      </div>
    </div>
    <div id="pages-list" class="pages-list"></div>
  </div>

  <!-- Library -->
  <div class="workspace workspace--scroll" id="workspace-library">
    <p class="muted library-intro">Templates set a page's layout; block types are the building blocks you add in Studio. Most sites never need to change these.</p>
    <div class="library-layout">
      <aside class="card card--flat library-sidebar" aria-label="Templates and block types">
        <div class="panel-head">
          <h3>Templates</h3>
          <div class="panel-head__actions">
            <button type="button" class="btn btn--ghost btn--sm admin-only hidden" id="btn-import-template">Import HTML</button>
            <button type="button" class="btn btn--primary btn--sm admin-only hidden" id="btn-new-template">New</button>
          </div>
        </div>
        <ul class="events-list library-list" id="template-list"></ul>
        <div class="panel-head library-sidebar__section">
          <h3>Block types</h3>
          <div class="panel-head__actions">
            <button type="button" class="btn btn--primary btn--sm admin-only hidden" id="btn-new-block-type">New</button>
          </div>
        </div>
        <ul class="events-list library-list" id="block-type-list"></ul>
      </aside>
      <section class="card card--flat library-editor">
        <h3 id="library-title">Select an item</h3>
        <div id="library-form"></div>
      </section>
    </div>
  </div>

  <!-- Design -->
  <div class="workspace workspace--scroll" id="workspace-design">
    <div class="settings-tools" id="design-tools">
      <div class="settings-search">
        <label class="sr-only" for="design-search">Find a design setting</label>
        <input type="search" id="design-search" placeholder="Find a design setting…" autocomplete="off" spellcheck="false">
        <ul class="settings-search__results hidden" id="design-search-results" aria-label="Matching design settings"></ul>
      </div>
      <nav class="settings-toc" id="design-toc" aria-label="On this page"></nav>
    </div>
    <div class="library-grid">
      <section class="card card--flat" data-settings-group="code">
        <h3>TypeScript &amp; Tailwind</h3>
        <p class="muted">Scripts are compiled as TypeScript. Tailwind scans published HTML and emits only used utilities. Prefer <code>esbuild</code> / <code>tailwindcss</code> on PATH; built-in compilers are used otherwise.</p>
        <label class="toolchain-check"><input type="checkbox" id="ts-enabled" checked> Compile TypeScript</label>
        <label class="toolchain-check"><input type="checkbox" id="tw-enabled" checked> Compile Tailwind CSS</label>
        <p class="muted" id="toolchain-engines"></p>
        <div class="contact-form__field">
          <label for="tw-config">tailwind.config.ts</label>
          <textarea id="tw-config" rows="16" class="code-textarea" spellcheck="false"></textarea>
        </div>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="btn-save-toolchain">Save toolchain</button>
        </div>
      </section>
      <section class="card card--flat" data-settings-group="brand">
        <h3>Brand colors</h3>
        <p class="muted">Pick what each color is for. Hover a row to see where it appears on the site; the preview updates as you edit.</p>
        <div class="brand-layout">
          <div>
            <div id="design-colors"></div>
            <h4>Shape &amp; size</h4>
            <div id="design-shape"></div>
            <h4>Fonts</h4>
            <div class="brand-fonts" id="design-fonts"></div>
            <details class="acc">
            <summary>Your own fonts</summary>
            <p class="muted">Upload <code>.woff2</code> files, give each a family name and weight, then pick the family for headings and body text. Sneeze writes the <code>@font-face</code> rules and preloads these fonts when you publish.</p>
            <div id="fonts-files"></div>
            <div class="contact-form__field">
              <label for="fonts-google">Download from Google Fonts (visitors then load it from your own site)</label>
              <input type="text" id="fonts-google" maxlength="60" placeholder="Inter, Playfair Display, …">
              <label class="check"><input type="checkbox" id="fonts-google-italic"> Include italics</label>
              <button type="button" class="btn btn--ghost" id="btn-fonts-google">Download weights 400 and 700</button>
            </div>
            <div class="contact-form__field">
              <label for="fonts-upload">Add a font file</label>
              <input type="file" id="fonts-upload" accept=".woff2,font/woff2" multiple>
            </div>
            <div class="contact-form__field">
              <label for="fonts-display">Headings font</label>
              <select id="fonts-display"></select>
            </div>
            <div class="contact-form__field">
              <label for="fonts-body">Body font</label>
              <select id="fonts-body"></select>
            </div>
            <div class="contact-form__actions">
              <button type="button" class="btn btn--primary" id="btn-save-fonts">Save fonts</button>
              <button type="button" class="btn btn--ghost" id="btn-fonts-usage">Check which files pages use</button>
            </div>
            <div id="fonts-usage" class="muted" aria-live="polite"></div>
            <p class="contact-form__status hidden" id="fonts-status" role="status"></p>
            </details>
          </div>
          <div class="brand-preview brand-preview--sticky" id="design-preview" aria-label="Preview of where each color is used"></div>
        </div>
        <details class="acc pro-only">
          <summary>All design tokens (advanced)</summary>
          <p class="muted">Flattened to CSS variables at publish time (<code>--color-brand</code>, <code>--font-body</code>, …). Tailwind color names match these tokens (<code>bg-brand</code>, <code>text-navy</code>).</p>
          <div id="token-fields"></div>
        </details>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="btn-save-tokens">Save brand</button>
        </div>
      </section>
      <section class="card card--flat chrome-editor" id="chrome-editor" data-settings-group="layout">
        <h3>Header &amp; footer</h3>
        <p class="muted">Placed where templates include <code>&lt;!-- sneeze:header --&gt;</code> / <code>&lt;!-- sneeze:footer --&gt;</code>. Pick a layout and fill in the fields, or write your own HTML. Pages can inherit, override, or hide them.</p>

        <div class="chrome-editor__part">
          <div class="chrome-editor__head">
            <h4>Header</h4>
            <fieldset class="chrome-editor__source">
              <legend class="sr-only">Header source</legend>
              <label class="toolchain-check"><input type="radio" name="chrome-header-source" value="preset" checked> Layout</label>
              <label class="toolchain-check"><input type="radio" name="chrome-header-source" value="html"> Custom HTML</label>
            </fieldset>
          </div>
          <div id="chrome-header-preset"></div>
          <div class="hidden" id="chrome-header-html">
            <div class="contact-form__field">
              <label for="chrome-header">Header HTML</label>
              <textarea id="chrome-header" rows="10" class="code-textarea" spellcheck="false"></textarea>
            </div>
            <button type="button" class="btn btn--ghost btn--sm" id="chrome-header-from-layout">Start from the selected layout</button>
          </div>
        </div>

        <div class="chrome-editor__part">
          <div class="chrome-editor__head">
            <h4>Footer</h4>
            <fieldset class="chrome-editor__source">
              <legend class="sr-only">Footer source</legend>
              <label class="toolchain-check"><input type="radio" name="chrome-footer-source" value="preset" checked> Layout</label>
              <label class="toolchain-check"><input type="radio" name="chrome-footer-source" value="html"> Custom HTML</label>
            </fieldset>
          </div>
          <div id="chrome-footer-preset"></div>
          <div class="hidden" id="chrome-footer-html">
            <div class="contact-form__field">
              <label for="chrome-footer">Footer HTML</label>
              <textarea id="chrome-footer" rows="8" class="code-textarea" spellcheck="false"></textarea>
            </div>
            <button type="button" class="btn btn--ghost btn--sm" id="chrome-footer-from-layout">Start from the selected layout</button>
          </div>
        </div>

        <div class="chrome-editor__part" id="chrome-onepage"></div>

        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="btn-save-chrome">Save header &amp; footer</button>
        </div>
        <p class="contact-form__status hidden" id="chrome-status" role="status"></p>
      </section>
      <section class="card card--flat nav-settings" id="nav-settings" data-settings-group="layout">
        <h3>Navigation</h3>
        <p class="muted">Choose which pages the site menu links to, add custom links, rename items, and nest items as subitems.</p>
        <fieldset class="nav-settings__mode">
          <legend class="sr-only">Menu contents</legend>
          <label class="toolchain-check" for="nav-mode-auto">
            <input type="radio" name="nav-mode" id="nav-mode-auto" value="auto" checked>
            Show all pages automatically
          </label>
          <label class="toolchain-check" for="nav-mode-custom">
            <input type="radio" name="nav-mode" id="nav-mode-custom" value="custom">
            Choose pages, custom links, labels and subitems
          </label>
          <label class="toolchain-check" for="nav-mode-sections">
            <input type="radio" name="nav-mode" id="nav-mode-sections" value="sections">
            One-page site: menu of the home page's sections (blocks set to “Show in menu”), plus any pages and links you add
          </label>
        </fieldset>
        <p class="contact-form__status contact-form__status--error hidden" id="nav-header-warning">The site header does not show the menu, so these settings will not appear on the site. In Design → Header &amp; footer, pick a header layout with the menu turned on, or loop over <code>{{#each nav}}</code> in custom HTML.</p>
        <div class="nav-editor hidden" id="nav-editor">
          <ul class="nav-editor__list" id="nav-items"></ul>
          <p class="muted hidden" id="nav-empty">The menu is empty. Add a page below.</p>
          <p class="muted">Leave a page label empty to use the page title. Custom links can point to another site, an email (mailto:), a phone number (tel:), a #section or a site path. A group is a heading with no link that opens a dropdown of its subitems. Use → to make an item a subitem of the one above it, including a group.</p>
          <div class="nav-editor__add">
            <button type="button" class="btn btn--ghost btn--sm" id="nav-add-sections">Add home page sections</button>
          </div>
          <div class="nav-editor__add hidden" id="nav-add-dest-row">
            <label class="sr-only" for="nav-add-dest">Plugin link to add</label>
            <select id="nav-add-dest"></select>
            <button type="button" class="btn btn--ghost btn--sm" id="nav-add-dest-btn">Add plugin link</button>
          </div>
          <div class="nav-editor__add">
            <label class="sr-only" for="nav-add-page">Page to add</label>
            <select id="nav-add-page"></select>
            <button type="button" class="btn btn--ghost btn--sm" id="nav-add-btn">Add to menu</button>
          </div>
          <form class="nav-editor__add" id="nav-add-group-form">
            <label class="sr-only" for="nav-group-label">Group label</label>
            <input type="text" id="nav-group-label" placeholder="Group label, e.g. About us" maxlength="200">
            <button type="submit" class="btn btn--ghost btn--sm">Add group</button>
          </form>
          <form class="nav-editor__add" id="nav-add-link-form">
            <label class="sr-only" for="nav-link-label">Custom link label</label>
            <input type="text" id="nav-link-label" placeholder="Custom link label" maxlength="200">
            <label class="sr-only" for="nav-link-url">Custom link address</label>
            <input type="text" id="nav-link-url" placeholder="https://… or #section" maxlength="2000" spellcheck="false">
            <button type="submit" class="btn btn--ghost btn--sm">Add custom link</button>
          </form>
        </div>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="nav-save">Save navigation</button>
        </div>
        <p class="contact-form__status hidden" id="nav-status" role="status"></p>
      </section>
      <section class="card card--flat" data-settings-group="code">
        <h3>Global CSS</h3>
        <p class="muted">Inlined as one minified <code>&lt;style&gt;</code> in <code>&lt;head&gt;</code> on publish. Unused block CSS is omitted. Pages can exclude individual sheets.</p>
        <div class="contact-form__actions" style="margin-bottom:0.75rem">
          <button type="button" class="btn btn--ghost btn--sm" id="btn-add-stylesheet">Add stylesheet</button>
        </div>
        <div id="stylesheet-list"></div>
      </section>
      <section class="card card--flat" data-settings-group="code">
        <h3>Global JS</h3>
        <p class="muted">Inlined as one minified <code>&lt;script&gt;</code> at the end of <code>&lt;body&gt;</code> so it does not block first paint. Empty scripts are not emitted. Pages can exclude individual scripts.</p>
        <div class="contact-form__actions" style="margin-bottom:0.75rem">
          <button type="button" class="btn btn--ghost btn--sm" id="btn-add-script">Add script</button>
        </div>
        <div id="script-list"></div>
      </section>
      <section class="card card--flat" id="starter-themes" data-settings-group="themes">
        <h3>Starter themes</h3>
        <p class="muted">Three ready-made looks to start from. Applying one replaces your brand colours and fonts and the "Starter theme" stylesheet. Your pages, templates and content stay as they are. Publish again to see it on the live site.</p>
        <div class="starter-grid" id="starter-list"></div>
        <div class="contact-form__field">
          <label><input type="checkbox" id="starter-sample"> Also add sample pages (Services, Contact, Journal) as drafts</label>
        </div>
        <p class="contact-form__status hidden" id="starter-status" role="status" aria-live="polite"></p>
      </section>
      <section class="card card--flat" id="theme-settings" data-settings-group="themes">
        <h3>Theme import &amp; export</h3>
        <p class="muted">A theme file carries brand tokens, header &amp; footer, shared CSS and JS, templates and custom block types, so another site can reuse them. Pages, media and users are not included.</p>
        <div class="contact-form__field">
          <label for="theme-name">Theme name</label>
          <input type="text" id="theme-name" placeholder="My theme">
        </div>
        <div class="contact-form__actions">
          <a class="btn btn--primary" id="theme-export" href="#" download>Export theme</a>
        </div>
        <h4 style="margin-top:1.5rem">Import a theme</h4>
        <div class="contact-form__field">
          <label for="theme-file">Theme file (.json)</label>
          <input type="file" id="theme-file" accept=".json,application/json">
        </div>
        <div class="contact-form__field">
          <label for="theme-mode">When a template, block type, stylesheet or script already exists</label>
          <select id="theme-mode">
            <option value="skip">Keep mine</option>
            <option value="overwrite">Replace mine</option>
            <option value="rename">Import as a copy</option>
          </select>
        </div>
        <fieldset class="contact-form__field" id="theme-parts" hidden></fieldset>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--ghost" id="btn-theme-preview">Preview</button>
          <button type="button" class="btn btn--primary" id="btn-theme-import" disabled>Import theme</button>
        </div>
        <p class="contact-form__status hidden" id="theme-status" role="status" aria-live="polite"></p>
        <ul id="theme-plan" style="padding-left:1.25rem"></ul>
      </section>
    </div>
  </div>

  <!-- Media -->
  <div class="workspace workspace--scroll" id="workspace-media">
    <section class="card card--flat media-manager" id="media-manager">
      <div class="panel-head">
        <h3>Media library</h3>
        <div class="media-manager__actions">
          <button type="button" class="btn btn--ghost btn--sm admin-only hidden" data-open-trash>Trash</button>
          <button type="button" class="btn btn--ghost btn--sm" id="media-new-folder">New folder</button>
          <label class="btn btn--primary btn--sm">
            Upload files
            <input type="file" id="media-upload" multiple hidden>
          </label>
        </div>
      </div>
      <p class="muted">Drop files anywhere on this page, paste an image, or use Upload files.</p>
      <details class="acc"><summary>How media is stored and published</summary>
      <p class="muted">Files stay in the studio (<code>sneeze/data/uploads</code>) until you publish. Images at or under the inline limit (8 KB by default, change in Settings) are embedded in the HTML. Larger files are copied into the site asset folder and referenced by relative path.</p></details>
      <div class="media-uploads hidden" id="media-uploads" aria-live="polite"></div>
      <div class="media-layout">
        <aside class="media-side" aria-label="Folders and tags">
          <h4 class="media-side__heading">Folders</h4>
          <nav class="media-folders" id="media-folders"></nav>
          <h4 class="media-side__heading">Tags</h4>
          <div class="media-tagcloud" id="media-tagcloud"></div>
        </aside>
        <div class="media-main">
          <div class="media-toolbar">
            <input type="search" id="media-search" placeholder="Search name, title, alt text, tags" aria-label="Search media">
            <select id="media-type" aria-label="File type">
              <option value="">All types</option>
              <option value="image">Images</option>
              <option value="video">Video</option>
              <option value="audio">Audio</option>
              <option value="document">Documents</option>
              <option value="font">Fonts</option>
            </select>
            <select id="media-sort" aria-label="Sort">
              <option value="newest">Newest</option>
              <option value="oldest">Oldest</option>
              <option value="name">Name</option>
              <option value="size">Largest</option>
            </select>
            <div class="media-view" role="group" aria-label="View">
              <button type="button" class="btn btn--ghost btn--sm is-active" data-media-view="grid">Grid</button>
              <button type="button" class="btn btn--ghost btn--sm" data-media-view="list">List</button>
            </div>
          </div>
          <div class="media-bulk hidden" id="media-bulk">
            <strong id="media-bulk-count"></strong>
            <select id="media-bulk-folder" aria-label="Move to folder"></select>
            <button type="button" class="btn btn--ghost btn--sm" id="media-bulk-move">Move</button>
            <input type="text" id="media-bulk-tags" placeholder="tags, comma separated" aria-label="Tags to add">
            <button type="button" class="btn btn--ghost btn--sm" id="media-bulk-tag">Add tags</button>
            <button type="button" class="btn btn--ghost btn--sm" id="media-bulk-delete">Delete</button>
            <button type="button" class="btn btn--ghost btn--sm" id="media-bulk-clear">Clear</button>
          </div>
          <div class="media-grid" id="media-grid"></div>
          <p class="muted media-empty hidden" id="media-empty"></p>
          <div class="media-more hidden" id="media-more">
            <button type="button" class="btn btn--ghost btn--sm" id="media-more-btn">Show more</button>
          </div>
        </div>
      </div>
      <div class="media-drop hidden" id="media-drop"><span>Drop files to upload</span></div>
    </section>
    <div id="media-plugin-slots" class="plugin-slots"></div>
  </div>

  <!-- Forms -->
  <div class="workspace workspace--scroll" id="workspace-forms">
    <section class="card card--flat">
      <h3>Form submissions</h3>
      <p class="muted">Messages sent from Form blocks that post to Sneeze.</p>
      <div class="contact-form__field">
        <label for="forms-filter">Form</label>
        <select id="forms-filter"><option value="">All forms</option></select>
      </div>
      <p class="muted hidden" id="forms-empty">No submissions yet. Add a Form block to a page and publish it: messages sent from it land here.</p>
      <div class="contact-form__actions"><a class="btn btn--ghost btn--sm" id="forms-export" href="#" download>Download CSV</a></div>
      <div id="forms-list"></div>
    </section>
    <section class="card card--flat admin-only hidden" style="margin-top:1.5rem">
      <h3>Form settings</h3>
      <form id="forms-settings-form">
        <div class="contact-form__field">
          <label for="forms-notify">Email new submissions to</label>
          <input type="email" id="forms-notify" placeholder="you@example.com">
          <p class="muted">Uses the server's PHP mail(). Leave empty to only store submissions.</p>
        </div>
        <div class="contact-form__field">
          <label><input type="checkbox" id="forms-honeypot"> Hidden trap field (honeypot) catches simple bots</label>
        </div>
        <div class="contact-form__field">
          <label><input type="checkbox" id="forms-rate-limit"> Limit how often one visitor, and the site as a whole, can send</label>
        </div>
        <div class="contact-form__field">
          <label for="forms-min-seconds">Minimum seconds before a form can be sent</label>
          <input type="number" id="forms-min-seconds" min="0" max="60">
        </div>
        <div class="contact-form__field">
          <label for="forms-captcha">Captcha provider (verifies the token the block sends)</label>
          <select id="forms-captcha">
            <option value="none">None</option>
            <option value="turnstile">Cloudflare Turnstile (recommended)</option>
            <option value="hcaptcha">hCaptcha</option>
            <option value="recaptcha">reCAPTCHA</option>
          </select>
        </div>
        <div class="contact-form__field">
          <label for="forms-captcha-secret">Captcha secret key</label>
          <input type="password" id="forms-captcha-secret" autocomplete="off" placeholder="Leave empty to keep the saved key">
        </div>
        <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Save</button></div>
        <p class="contact-form__status hidden" id="forms-settings-status" role="status"></p>
      </form>
    </section>
  </div>

  <!-- Users -->
  <div class="workspace workspace--scroll" id="workspace-users">
    <section class="card card--flat">
      <h3>Users</h3>
      <table class="users-table">
        <thead><tr><th>Username</th><th>Role</th><th>Email</th><th>Created</th><th></th></tr></thead>
        <tbody id="users-tbody"></tbody>
      </table>
      <details class="acc" style="margin-top:1.5rem">
      <summary>Add user</summary>
      <form id="add-user-form">
        <div class="contact-form__field">
          <label for="new-username">Username</label>
          <input type="text" id="new-username" required>
        </div>
        <div class="contact-form__field">
          <label for="new-password">Password</label>
          <input type="password" id="new-password" required minlength="8">
        </div>
        <div class="contact-form__field">
          <label for="new-email">Email (optional, for password reset)</label>
          <input type="email" id="new-email" autocomplete="off">
        </div>
        <div class="contact-form__field">
          <label for="new-role">Role</label>
          <select id="new-role">
            <option value="editor">Editor</option>
            <option value="admin">Admin</option>
          </select>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Add user</button>
        </div>
      </form>
      </details>
    </section>
  </div>

  <!-- Plugins -->
  <div class="workspace workspace--scroll" id="workspace-plugins">
    <section class="card card--flat">
      <h3>Plugins</h3>
      <p class="muted" id="plugins-api">Plugin API</p>
      <div id="plugin-list" class="plugin-list"></div>
      <details class="acc">
        <summary>Install from a zip</summary>
        <p class="muted">Drop a folder in <code>data/plugins/{id}</code> or upload a zip. Installed plugins survive Update Sneeze. Enable a plugin to load it.</p>
        <div class="contact-form__field">
          <label for="plugin-zip">Plugin zip</label>
          <input type="file" id="plugin-zip" accept=".zip,application/zip">
        </div>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary btn--sm" id="btn-install-plugin">Install</button>
        </div>
      </details>
    </section>
    <section class="card card--flat">
      <h3>Marketplace</h3>
      <p class="muted" id="marketplace-source">Plugins install from their newest stable release and stay disabled until you enable them. Plugins are trusted PHP: only install ones you trust.</p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary btn--sm" id="btn-marketplace-browse">Browse marketplace</button>
      </div>
      <div id="marketplace-list" class="plugin-list"></div>
    </section>
  </div>

  <!-- Settings -->
  <div class="workspace workspace--scroll" id="workspace-settings">
    <div class="settings-tools" id="settings-tools">
      <div class="settings-search">
        <label class="sr-only" for="settings-search">Find a setting</label>
        <input type="search" id="settings-search" placeholder="Find a setting…" autocomplete="off" spellcheck="false">
        <ul class="settings-search__results hidden" id="settings-search-results" aria-label="Matching settings"></ul>
      </div>
      <nav class="settings-toc" id="settings-toc" aria-label="On this page"></nav>
    </div>
    <section class="card card--flat" data-settings-group="general">
      <h3>General</h3>
      <p class="muted" id="settings-version">Sneeze</p>
      <form id="settings-form">
        <div class="settings-section" id="settings-sec-site" data-toc="Site" data-search="site title folder url address web base publish folder asset uploads">
          <h4 class="settings-section__title">Site &amp; folders</h4>
          <div class="contact-form__field">
            <label for="settings-title">Admin / site title</label>
            <input type="text" id="settings-title">
          </div>
          <div class="contact-form__field">
            <label for="settings-site-root">Publish folder (filesystem)</label>
            <input type="text" id="settings-site-root" readonly>
            <button type="button" class="btn btn--ghost btn--sm" id="btn-browse-root">Browse…</button>
          </div>
          <div class="contact-form__field">
            <label for="settings-web-base">Public URL base</label>
            <input type="text" id="settings-web-base">
          </div>
          <div class="contact-form__field">
            <label for="settings-upload-dir">Published asset folder</label>
            <input type="text" id="settings-upload-dir" placeholder="uploads">
            <p class="muted">Relative to the site folder. Used files are copied here on Publish.</p>
            <p class="muted" id="settings-draft-dir">Studio upload folder: <code>sneeze/data/uploads</code> (not public).</p>
          </div>
        </div>
        <div class="settings-section" id="settings-sec-people" data-toc="Editing &amp; review" data-search="editing review editors pro mode simple visual editors quill codemirror approve">
          <h4 class="settings-section__title">Editing &amp; review</h4>
          <div class="contact-form__field">
            <label for="settings-review-mode">Review before publishing</label>
            <select id="settings-review-mode">
              <option value="off">Off: editors publish directly</option>
              <option value="editors">On: an admin approves an editor's changes first</option>
            </select>
            <p class="muted">With review on, editors request a review and an admin approves the page as it is. Any change after that needs a new approval. Admins publish without review. Scheduled publishing waits for approval too.</p>
          </div>
          <label class="toolchain-check" for="settings-pro-editors">
            <input type="checkbox" id="settings-pro-editors" checked>
            Allow editors to use Pro mode
          </label>
          <p class="muted">Editors start in Simple mode. Turn this off to hide the Simple | Pro switch from them completely. Admins start in Pro mode.</p>
          <label class="toolchain-check" for="settings-visual-editors">
            <input type="checkbox" id="settings-visual-editors" checked>
            Visual editors
          </label>
          <p class="muted">Quill for rich text and multi-line prose. CodeMirror for HTML, CSS, and JavaScript. Turn off to use plain text boxes. Both ship with Sneeze and work offline.</p>
          <div class="contact-form__field hidden" id="settings-rich-editor-row">
            <label for="settings-rich-editor">Rich text editor</label>
            <select id="settings-rich-editor"></select>
            <p class="muted">Which editor writes rich text fields. Plugins can add more. The saved HTML is the same either way.</p>
          </div>
        </div>
        <div class="settings-section" id="settings-sec-images" data-toc="Images" data-search="images optimize optimise webp avif lazy loading srcset inline kb size width resize backup retention advanced">
          <h4 class="settings-section__title">Images</h4>
          <label class="toolchain-check" for="settings-image-optimize">
            <input type="checkbox" id="settings-image-optimize" checked>
            Optimize images on publish
          </label>
          <p class="muted">Makes published images smaller so pages load faster. Your uploaded originals are not changed. <span id="settings-image-support"></span></p>
          <label class="toolchain-check" for="settings-image-avif">
            <input type="checkbox" id="settings-image-avif" checked>
            Also write AVIF copies when the server supports it
          </label>
          <label class="toolchain-check" for="settings-image-lazy">
            <input type="checkbox" id="settings-image-lazy" checked>
            Load images lazily (the first image on each page loads at once)
          </label>
          <details class="settings-advanced">
            <summary>Advanced image and backup options</summary>
            <div class="contact-form__field">
              <label for="settings-image-max-width">Largest published image width (px)</label>
              <input type="number" id="settings-image-max-width" min="320" max="8000" step="10">
              <p class="muted">Wider images are scaled down, and smaller copies are written for <code>srcset</code>, with WebP copies where they are smaller.</p>
            </div>
            <div class="contact-form__field">
              <label for="settings-inline-kb">Embed images up to (KB)</label>
              <input type="number" id="settings-inline-kb" min="0" max="512" step="1">
              <p class="muted">Images this small are embedded in the page HTML. Larger images are copied into the asset folder. 0 never embeds. Default 8, maximum 512.</p>
            </div>
            <div class="contact-form__field">
              <label for="settings-retention">Publish backups to keep</label>
              <input type="number" id="settings-retention" min="1" max="100">
              <p class="muted">How many earlier published versions of the site are kept.</p>
            </div>
          </details>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save settings</button>
          <span class="settings-dirty hidden" id="settings-dirty" role="status">Unsaved changes</span>
        </div>
      </form>
    </section>
    <section class="card card--flat" id="publish-all-settings" data-settings-group="publishing">
      <h3>Publish everything</h3>
      <p class="muted">Publishes every page. Pages that have not changed since their last publish are skipped unless you rebuild them all.</p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-publish-all">Publish all pages</button>
        <label class="muted" style="display:inline-flex;gap:.35rem;align-items:center"><input type="checkbox" id="publish-all-full"> Rebuild every page</label>
        <progress id="publish-all-progress" class="hidden" max="1" value="0" aria-label="Publishing progress" style="width:10rem"></progress>
        <span class="muted hidden" id="publish-all-status" role="status"></span>
      </div>
    </section>
    <section class="card card--flat" id="schedule-settings" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Scheduled publishing</h3>
      <p class="muted">Pages with a publish or unpublish time are handled by <code>cron.php</code>. Without a cron job they still run, but only while someone is using the studio.</p>
      <p class="muted" id="schedule-status"></p>
      <div class="contact-form__field">
        <label for="schedule-cli">Command line (cron)</label>
        <input type="text" id="schedule-cli" readonly>
      </div>
      <div class="contact-form__field">
        <label for="schedule-url">URL (for a web cron or Coolify scheduled task)</label>
        <input type="text" id="schedule-url" readonly>
      </div>
      <button type="button" class="btn btn--ghost" id="schedule-regenerate">Regenerate token</button>
    </section>
    <section class="card card--flat" id="site-rollback-settings" data-settings-group="backup" style="margin-top:1.5rem">
      <h3>Site rollback</h3>
      <p class="muted">Put every page back to how it was live at a point in time. Each page goes back to the newest published version made at or before that time, with its draft. Pages first published later are left as they are. Every rolled-back page gets a new version, so you can undo it page by page from History.</p>
      <div class="contact-form__field">
        <label for="site-rollback-at">Roll back to (your local time)</label>
        <input type="datetime-local" id="site-rollback-at">
      </div>
      <div class="contact-form__field" id="site-rollback-points-field" hidden>
        <label for="site-rollback-points">Or pick a named or pinned version</label>
        <select id="site-rollback-points"></select>
      </div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost" id="btn-site-rollback-preview">Preview</button>
        <button type="button" class="btn btn--primary" id="btn-site-rollback-run" disabled>Roll back site</button>
      </div>
      <p class="contact-form__status hidden" id="site-rollback-status" role="status" aria-live="polite"></p>
      <ul id="site-rollback-plan" style="padding-left:1.25rem"></ul>
    </section>
    <section class="card card--flat" id="activity-settings" data-settings-group="backup" style="margin-top:1.5rem">
      <h3>Activity</h3>
      <p class="muted">Who changed what, and when: page edits, publishing, media, design, settings, plugins, users and sign-ins. Plugins can add their own entries.</p>
      <div class="activity__filters">
        <div class="contact-form__field">
          <label for="activity-user">User</label>
          <select id="activity-user"><option value="">Everyone</option></select>
        </div>
        <div class="contact-form__field">
          <label for="activity-category">Area</label>
          <select id="activity-category"><option value="">All areas</option></select>
        </div>
        <div class="contact-form__field">
          <label for="activity-from">From</label>
          <input type="date" id="activity-from">
        </div>
        <div class="contact-form__field">
          <label for="activity-to">To</label>
          <input type="date" id="activity-to">
        </div>
        <div class="contact-form__field activity__search">
          <label for="activity-q">Search</label>
          <input type="search" id="activity-q" placeholder="Page, file, plugin or action">
        </div>
      </div>
      <div class="contact-form__actions">
        <a class="btn btn--ghost" id="activity-export" href="#" download>Export CSV</a>
      </div>
      <p class="muted" id="activity-count" role="status" aria-live="polite"></p>
      <ul class="activity__list" id="activity-list"></ul>
      <button type="button" class="btn btn--ghost hidden" id="activity-more">Show more</button>
    </section>
    <section class="card card--flat" id="backup-settings" data-settings-group="backup" style="margin-top:1.5rem">
      <h3>Backup &amp; restore</h3>
      <p class="muted">A backup is one zip with the database (pages, templates, blocks, design, media records, users, plugin settings) and the studio uploads. Published HTML is not included: after a restore, use Publish all pages. Plugin code and server settings are not included either.</p>
      <div class="contact-form__actions">
        <a class="btn btn--primary" id="backup-download" href="#" download>Download backup</a>
      </div>
      <h4 style="margin-top:1.5rem">Scheduled backups</h4>
      <p class="muted">Sneeze makes a backup on its own schedule (it needs the cron job from Settings, or someone using the studio), keeps the newest ones here and can copy each to S3 or an SFTP server. Older copies are deleted in both places.</p>
      <div class="contact-form__field">
        <label for="backup-frequency">How often</label>
        <select id="backup-frequency"><option value="off">Off</option><option value="daily">Every day</option><option value="weekly">Every week</option></select>
      </div>
      <div class="contact-form__field">
        <label for="backup-keep">Backups to keep</label>
        <input type="number" id="backup-keep" min="1" max="100" value="7">
      </div>
      <div class="contact-form__field">
        <label for="backup-target">Off-site copy</label>
        <select id="backup-target"></select>
      </div>
      <div class="server-rules__row">
        <label class="sr-only" for="backup-add-type">Off-site type</label>
        <select id="backup-add-type"></select>
        <button type="button" class="btn btn--ghost" id="btn-backup-target-add">Add off-site target</button>
        <button type="button" class="btn btn--ghost" id="btn-backup-target-edit">Edit selected</button>
      </div>
      <form class="deploy__form hidden" id="backup-target-form" autocomplete="off">
        <h4 id="backup-target-title"></h4>
        <p class="muted">Use a private bucket or folder. A backup holds your database and uploads, so it must not be publicly readable. Keep it apart from the bucket that serves your website.</p>
        <div class="contact-form__field"><label for="backup-target-name">Name</label><input type="text" id="backup-target-name" maxlength="80"></div>
        <div id="backup-target-fields"></div>
        <p class="contact-form__status hidden" id="backup-target-status" role="status"></p>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save target</button>
          <button type="button" class="btn btn--ghost" id="btn-backup-target-test">Test connection</button>
          <button type="button" class="btn btn--ghost" id="btn-backup-target-delete">Delete</button>
          <button type="button" class="btn btn--ghost" id="btn-backup-target-close">Close</button>
        </div>
      </form>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-backup-schedule-save">Save schedule</button>
        <button type="button" class="btn btn--ghost" id="btn-backup-run">Back up now</button>
      </div>
      <p class="muted" id="backup-schedule-info" aria-live="polite"></p>
      <ul class="backup-safety-list" id="backup-scheduled-list" style="padding-left:1.25rem"></ul>
      <h4 style="margin-top:1.5rem">Restore from a backup</h4>
      <p class="muted">This replaces everything in the studio with the backup. A safety backup of the current site is saved first and listed below. <span id="backup-upload-limit"></span></p>
      <div class="contact-form__field">
        <label for="backup-restore-zip">Backup zip</label>
        <input type="file" id="backup-restore-zip" accept=".zip,application/zip">
      </div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost" id="btn-backup-restore">Restore backup</button>
      </div>
      <p class="contact-form__status hidden" id="backup-status" role="status" aria-live="polite"></p>
      <div id="backup-safety" hidden>
        <h4 style="margin-top:1.5rem">Safety backups</h4>
        <p class="muted">Taken automatically before each restore. The last 5 are kept.</p>
        <ul class="backup-safety-list" id="backup-safety-list" style="padding-left:1.25rem"></ul>
      </div>
    </section>
    <section class="card card--flat" id="languages-settings" data-settings-group="general" style="margin-top:1.5rem">
      <h3>Languages</h3>
      <p class="muted">One language per line: a code, then a name (<code>en English</code>). The first line is the default language and publishes at the top of the site; every other language publishes under its code (<code>/no/about.html</code>). Leave empty for a single-language site. Each page is then written in one language, and its translations are linked from the page editor. Search engines get hreflang links and sitemap alternates once the site address is set below.</p>
      <form id="languages-form">
        <div class="contact-form__field">
          <label for="languages-list">Languages</label>
          <textarea id="languages-list" rows="4" spellcheck="false" placeholder="en English&#10;no Norsk"></textarea>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save languages</button>
        </div>
        <p class="contact-form__status hidden" id="languages-status" role="status"></p>
      </form>
    </section>
    <section class="card card--flat" id="site-texts-settings" data-settings-group="general" style="margin-top:1.5rem">
      <h3>Site texts</h3>
      <p class="muted">The words the published site says on its own: form messages, “Back to top”, “Link copied” and the menu button label. The studio itself stays in English. Pick a language, then change any text you like; an empty box uses the language's text. Publish all pages to update the site.</p>
      <form id="site-texts-form">
        <div class="contact-form__field">
          <label for="site-texts-preset">Language</label>
          <select id="site-texts-preset"></select>
        </div>
        <div id="site-texts-fields"></div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save site texts</button>
        </div>
        <p class="contact-form__status hidden" id="site-texts-status" role="status"></p>
      </form>
    </section>
    <section class="card card--flat" id="site-details-settings" data-settings-group="general" style="margin-top:1.5rem">
      <h3>Site details</h3>
      <p class="muted">Who runs the site, entered once. Use them anywhere as <code>{{site.email}}</code>, <code>{{site.phone}}</code>, <code>{{site.org_number}}</code>, <code>{{site.address}}</code> and <code>{{site.legal_name}}</code>: in templates, the header and footer, and in the text of any block. The Contact section uses them when its own fields are empty, the Privacy notice block is written from them, and search engines get them as the site's organization. Publish all pages to update the site.</p>
      <form id="site-details-form">
        <div id="site-details-fields"></div>
        <div class="contact-form__field">
          <label for="site-details-social">Social profiles (one per line: Label | https://…)</label>
          <textarea id="site-details-social" rows="4" spellcheck="false" placeholder="Facebook | https://facebook.com/yourpage&#10;https://www.linkedin.com/company/yourcompany"></textarea>
          <p class="muted" style="margin-top:0.5rem">Loop over them in a template with <code>{{#each site.social}}&lt;a href="{{url}}"&gt;{{label}}&lt;/a&gt;{{/each}}</code>.</p>
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save site details</button>
        </div>
        <p class="contact-form__status hidden" id="site-details-status" role="status"></p>
      </form>
    </section>
    <section class="card card--flat" id="site-tools" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Site icon, security, speed &amp; maintenance</h3>
      <p class="muted">Static files and tags only: nothing here runs PHP for visitors. Publish all pages after saving to update the site.</p>
      <form id="site-tools-form">
        <h4>Site icon</h4>
        <p class="muted">One image becomes favicon.ico, the phone home-screen icons and <code>site.webmanifest</code>. Square images work best (at least 512 px).</p>
        <div class="contact-form__field"><label for="site-icon-media">Image from the media library</label><select id="site-icon-media"></select></div>
        <div class="contact-form__field"><label for="site-icon-color">Browser colour (like #1a73e8, optional)</label><input id="site-icon-color" type="text" maxlength="7" placeholder="#1a73e8"></div>
        <div class="contact-form__field"><label for="site-icon-short">Short name under the home-screen icon (optional)</label><input id="site-icon-short" type="text" maxlength="30"></div>
        <h4>Security headers</h4>
        <label class="check"><input type="checkbox" id="sec-enabled"> Write security headers (<code>_headers</code> for Netlify and Cloudflare Pages, and rules to paste for Apache, nginx and Caddy)</label>
        <div class="contact-form__field"><label for="sec-csp">Content Security Policy</label>
          <select id="sec-csp"><option value="off">Off</option><option value="report">Report only (the browser console lists what it would block)</option><option value="enforce">Enforce</option></select></div>
        <label class="check"><input type="checkbox" id="sec-hsts"> Force HTTPS for a year (Strict-Transport-Security). Only when the whole site is served over HTTPS.</label>
        <label class="check"><input type="checkbox" id="sec-txt"> Publish <code>.well-known/security.txt</code> with the email from Site details</label>
        <details><summary>Rules to paste for your web server</summary>
          <p class="muted">Apache (<code>.htaccess</code>)</p><pre id="sec-apache" class="muted" style="white-space:pre-wrap"></pre>
          <p class="muted">nginx (inside <code>server {}</code>)</p><pre id="sec-nginx" class="muted" style="white-space:pre-wrap"></pre>
          <p class="muted">Caddy</p><pre id="sec-caddy" class="muted" style="white-space:pre-wrap"></pre>
        </details>
        <h4>Speed</h4>
        <label class="check"><input type="checkbox" id="speed-speculation"> Instant page loads: browsers prefetch a page when a visitor hovers its link</label>
        <label class="check"><input type="checkbox" id="speed-preconnect"> Connect early to outside sites a page loads from</label>
        <label class="check"><input type="checkbox" id="speed-server"> Compression and browser caching rules (adds a marked block to the site's <code>.htaccess</code>; also shown in the nginx and Caddy rules)</label>
        <label class="check"><input type="checkbox" id="speed-minify"> Smaller HTML: remove comments and extra white space from published pages (code, pre and textarea blocks are untouched). Check your pages after turning it on: layouts that rely on white space between inline-block items may shift.</label>
        <label class="check"><input type="checkbox" id="speed-shared"> Shared files for big sites: write the design's CSS and JS once (<code>sz-assets/</code>) instead of inside every page, so visitors' browsers reuse it. Pages are no longer fully self-contained. Leave off for single-page and small sites.</label>
        <h4>Maintenance mode</h4>
        <label class="check"><input type="checkbox" id="maint-enabled"> Publish a holding page instead of every page (drafts and previews are not affected)</label>
        <div class="contact-form__field"><label for="maint-title">Title</label><input id="maint-title" type="text" maxlength="120" placeholder="Back soon"></div>
        <div class="contact-form__field"><label for="maint-message">Message</label><textarea id="maint-message" rows="2" maxlength="600" placeholder="We are making some changes. Please check back in a little while."></textarea></div>
        <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Save</button></div>
        <p class="contact-form__status hidden" id="site-tools-status" role="status"></p>
      </form>
    </section>
    <section class="card card--flat" id="external-links" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Outbound links</h3>
      <p class="muted">Checks the https links on your pages that lead to other sites and lists the ones that no longer answer. It runs from here only, never when someone visits the site or when you publish. Results are kept for a day and appear in the check before Publish all.</p>
      <div class="contact-form__actions"><button type="button" class="btn btn--ghost" id="btn-external-links">Check outbound links</button></div>
      <p class="muted" id="external-links-summary" aria-live="polite"></p>
      <ul id="external-links-list" class="server-rules__warnings"></ul>
    </section>
    <section class="card card--flat site-files" id="site-files" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Search engines &amp; AI</h3>
      <p class="muted">Sneeze writes <code>robots.txt</code>, an optional <code>llms.txt</code> and your 404 page to the publish folder when you save here and every time you publish.</p>
      <form id="site-files-form">
        <div class="contact-form__field">
          <label for="site-url">Site address</label>
          <input type="url" id="site-url" placeholder="https://example.com" spellcheck="false">
          <p class="muted" style="margin-top:0.5rem" id="site-url-hint">Used for full links in the sitemap, robots.txt and llms.txt. Leave empty to use the address you open the studio on.</p>
        </div>
        <div class="contact-form__field">
          <label for="site-404">404 page</label>
          <select id="site-404"></select>
          <p class="muted" style="margin-top:0.5rem">Published as <code>404.html</code> at the top of the site, left out of the menu and sitemap, and marked noindex. Your web server must still be set to show <code>404.html</code> for missing addresses.</p>
        </div>
        <h4>robots.txt</h4>
        <fieldset class="nav-settings__mode">
          <legend class="sr-only">robots.txt</legend>
          <label class="toolchain-check" for="robots-mode-generated">
            <input type="radio" name="robots-mode" id="robots-mode-generated" value="generated" checked>
            Generate it (allow search engines, link the sitemap, apply AI choices below)
          </label>
          <label class="toolchain-check" for="robots-mode-custom">
            <input type="radio" name="robots-mode" id="robots-mode-custom" value="custom">
            Write my own
          </label>
          <label class="toolchain-check" for="robots-mode-off">
            <input type="radio" name="robots-mode" id="robots-mode-off" value="off">
            Leave robots.txt alone
          </label>
        </fieldset>
        <div class="contact-form__field hidden" id="robots-custom-field">
          <label for="robots-custom">robots.txt contents</label>
          <textarea id="robots-custom" class="code-textarea" rows="10" spellcheck="false"></textarea>
        </div>
        <p class="contact-form__status contact-form__status--error hidden" id="robots-warning"></p>
        <div id="ai-bots-field">
          <h4>AI crawlers and agents</h4>
          <p class="muted">Ticked bots are told not to visit the site. Training bots collect pages to train models, search bots index pages for AI answers, and assistant agents fetch a page when someone asks about it. Well-behaved bots follow robots.txt; it does not stop the rest.</p>
          <div class="site-files__presets">
            <button type="button" class="btn btn--ghost btn--sm" data-ai-preset="none">Allow all</button>
            <button type="button" class="btn btn--ghost btn--sm" data-ai-preset="training">Block training only</button>
            <button type="button" class="btn btn--ghost btn--sm" data-ai-preset="all">Block all AI</button>
          </div>
          <div id="ai-bot-list" class="site-files__bots"></div>
        </div>
        <h4>llms.txt</h4>
        <label class="toolchain-check" for="llms-enabled">
          <input type="checkbox" id="llms-enabled">
          Publish llms.txt, a plain list of your published pages for AI assistants
        </label>
        <div class="contact-form__field">
          <label for="llms-summary">Short site summary</label>
          <textarea id="llms-summary" rows="3" maxlength="2000"></textarea>
        </div>
        <h4>More for AI assistants and people</h4>
        <label class="toolchain-check" for="markdown-pages">
          <input type="checkbox" id="markdown-pages">
          Publish a Markdown copy of every page (<code>about.html</code> also as <code>about.md</code>) and link it from the page
        </label>
        <label class="toolchain-check" for="llms-full-enabled">
          <input type="checkbox" id="llms-full-enabled">
          Publish <code>llms-full.txt</code>: the summary, contact details and the full text of every page in one file
        </label>
        <label class="toolchain-check" for="humans-enabled">
          <input type="checkbox" id="humans-enabled">
          Publish <code>humans.txt</code> from Site details and link it from every page
        </label>
        <label class="toolchain-check" for="describedby-link">
          <input type="checkbox" id="describedby-link">
          Add a <code>describedby</code> link to llms.txt (or llms-full.txt) in the head of every page
        </label>
        <p class="muted">Pages marked noindex and the 404 page are left out. Publish all pages to add the links to existing pages.</p>
        <h4>Structured data</h4>
        <p class="muted">Search engines and AI assistants read this from the head of each page. Add more per page in the page's SEO settings.</p>
        <label class="toolchain-check" for="jsonld-website">
          <input type="checkbox" id="jsonld-website">
          WebSite on the home page (name and address)
        </label>
        <label class="toolchain-check" for="jsonld-organization">
          <input type="checkbox" id="jsonld-organization">
          Organization on the home page, from Site details (contact, address, organization number, social profiles)
        </label>
        <label class="toolchain-check" for="jsonld-faq">
          <input type="checkbox" id="jsonld-faq">
          FAQ on every page with Accordion items (each item becomes a question and answer)
        </label>
        <label class="toolchain-check" for="print-css">
          <input type="checkbox" id="print-css">
          Print stylesheet on every page (no header, footer or banners, link addresses after links). A button or link set to <code>sz:print</code> opens the print dialog, which offers Save as PDF
        </label>
        <label class="toolchain-check" for="og-cards">
          <input type="checkbox" id="og-cards">
          Share cards: pages without a sharing image get a 1200×630 picture with their title and the site name (needs the site address and PHP's GD with FreeType)
        </label>
        <details class="site-files__preview">
          <summary>Preview robots.txt</summary>
          <pre id="robots-preview"></pre>
        </details>
        <details class="site-files__preview">
          <summary>Preview llms.txt</summary>
          <pre id="llms-preview"></pre>
        </details>
        <details class="site-files__preview">
          <summary>Preview humans.txt</summary>
          <pre id="humans-preview"></pre>
        </details>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save and write files</button>
        </div>
        <p class="contact-form__status hidden" id="site-files-status" role="status"></p>
      </form>
    </section>
    <section class="card card--flat admin-only hidden" id="webhooks-settings" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Webhooks</h3>
      <p class="muted">Sneeze sends a signed JSON message to an https address when the site is published, a form is sent or a page changes. Each request carries <code>X-Sneeze-Signature: t=…,v1=…</code>, an HMAC-SHA256 of <code>t.body</code> made with the webhook's secret.</p>
      <form class="server-rules__row" id="webhook-form" autocomplete="off">
        <label class="sr-only" for="webhook-url">Address</label>
        <input type="url" id="webhook-url" placeholder="https://example.com/hooks/sneeze" required spellcheck="false">
        <fieldset class="webhook-events" id="webhook-events"></fieldset>
        <button type="submit" class="btn btn--primary btn--sm">Add webhook</button>
      </form>
      <p class="contact-form__status hidden" id="webhooks-status" role="status"></p>
      <p class="muted" id="webhooks-empty">No webhooks yet.</p>
      <div id="webhooks-list"></div>
    </section>
    <section class="card card--flat admin-only hidden" id="privacy-settings" data-settings-group="general" style="margin-top:1.5rem">
      <h3>Personal data (GDPR)</h3>
      <p class="muted">Find everything Sneeze stores about one person by email address or username: form submissions and user accounts. Export gives you a JSON file; erase deletes it for good. The activity log keeps its security records.</p>
      <form class="server-rules__row" id="privacy-form" autocomplete="off">
        <label class="sr-only" for="privacy-subject">Email or username</label>
        <input type="text" id="privacy-subject" placeholder="person@example.com" required spellcheck="false">
        <button type="submit" class="btn btn--ghost btn--sm" id="privacy-export">Export</button>
        <button type="button" class="btn btn--ghost btn--sm" id="privacy-erase">Erase</button>
      </form>
      <p class="contact-form__status hidden" id="privacy-status" role="status"></p>
    </section>
    <section class="card card--flat redirects" id="redirects" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Redirects</h3>
      <p class="muted">Send visitors and search engines from an old address to a new one. Renaming a published page adds a 301 here by itself the next time you publish it. The rules are kept in a marked block of the site's <code>.htaccess</code>, and appear in the nginx, Caddy and Traefik rules below.</p>
      <form class="server-rules__row" id="redirect-form" autocomplete="off">
        <label class="sr-only" for="redirect-from">Old address</label>
        <input type="text" id="redirect-from" placeholder="/old-page" required spellcheck="false">
        <label class="sr-only" for="redirect-to">New address</label>
        <input type="text" id="redirect-to" placeholder="/new-page or https://example.com/" spellcheck="false">
        <label class="sr-only" for="redirect-status">Type</label>
        <select id="redirect-status">
          <option value="301">301 Moved permanently</option>
          <option value="302">302 Found (temporary)</option>
          <option value="307">307 Temporary</option>
          <option value="308">308 Permanent</option>
          <option value="410">410 Gone</option>
        </select>
        <button type="submit" class="btn btn--primary btn--sm" id="btn-redirect-add">Add</button>
      </form>
      <p class="contact-form__status hidden" id="redirects-status" role="status"></p>
      <ul class="server-rules__warnings hidden" id="redirects-report"></ul>
      <p class="muted" id="redirects-empty">No redirects yet.</p>
      <table class="users-table hidden" id="redirects-table">
        <thead><tr><th>Old address</th><th>New address</th><th>Type</th><th>Added by</th><th></th></tr></thead>
        <tbody id="redirects-body"></tbody>
      </table>
      <div class="contact-form__actions">
        <label class="btn btn--ghost btn--sm" for="redirects-file">Import CSV</label>
        <input type="file" id="redirects-file" accept=".csv,text/csv,text/plain" class="sr-only">
        <a class="btn btn--ghost btn--sm" id="redirects-export" href="#" download="redirects.csv">Export CSV</a>
      </div>
      <p class="muted">CSV columns: <code>from,to,status</code>. The status is optional and defaults to 301. Use 410 with an empty <code>to</code> for pages that are gone. Rows for an address that already has a redirect replace it.</p>
    </section>
    <section class="card card--flat server-rules" id="server-rules" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Server rules</h3>
      <p class="muted">The site's <code>.htaccess</code>: redirects, the 404 page and clean URLs. Apache and LiteSpeed read it. Other servers need the equivalent rules in their own config.</p>
      <div class="server-rules__check">
        <p id="server-check-summary" aria-live="polite">Not checked yet.</p>
        <p class="contact-form__status contact-form__status--error hidden" id="server-data-warning">The studio's <code>data/</code> folder can be downloaded from the web. It holds the database and settings. Block it with the server rules below.</p>
        <button type="button" class="btn btn--ghost btn--sm" id="btn-server-check">Check server</button>
      </div>
      <div class="contact-form__field">
        <label for="htaccess-content">.htaccess in the publish folder</label>
        <textarea id="htaccess-content" class="code-textarea" rows="14" spellcheck="false" autocomplete="off"></textarea>
        <p class="muted" id="htaccess-path" style="margin-top:0.5rem"></p>
      </div>
      <ul class="server-rules__warnings hidden" id="htaccess-warnings"></ul>
      <p class="contact-form__status hidden" id="htaccess-status" role="status"></p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-htaccess-save">Save .htaccess</button>
        <button type="button" class="btn btn--ghost" id="btn-htaccess-starter">Insert starter rules</button>
      </div>
      <div class="contact-form__field server-rules__backups">
        <label for="htaccess-backups">Earlier versions</label>
        <div class="server-rules__row">
          <select id="htaccess-backups"></select>
          <button type="button" class="btn btn--ghost btn--sm" id="btn-htaccess-restore" disabled>Restore</button>
        </div>
      </div>
      <details class="server-rules__other" id="server-other">
        <summary>Rules for nginx, Caddy and Traefik</summary>
        <p class="muted" id="server-other-note">Generated from the saved .htaccess: redirects, the 404 page (<code>404.html</code>), clean URLs, and blocking the studio's private folders.</p>
        <div class="server-rules__row" role="tablist" aria-label="Server type">
          <button type="button" class="btn btn--ghost btn--sm" role="tab" data-server-tab="nginx" aria-selected="true">nginx</button>
          <button type="button" class="btn btn--ghost btn--sm" role="tab" data-server-tab="caddy" aria-selected="false">Caddy</button>
          <button type="button" class="btn btn--ghost btn--sm" role="tab" data-server-tab="traefik" aria-selected="false">Traefik</button>
        </div>
        <ul class="server-rules__warnings hidden" id="server-skipped"></ul>
        <label class="sr-only" for="server-rules-output">Generated rules</label>
        <textarea id="server-rules-output" class="code-textarea" rows="18" readonly spellcheck="false"></textarea>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--ghost btn--sm" id="btn-server-copy">Copy</button>
        </div>
      </details>
    </section>
    <section class="card card--flat deploy" id="deploy" data-settings-group="publishing" style="margin-top:1.5rem">
      <h3>Deploy</h3>
      <p class="muted">Push the published site to a server or host after you publish. Only changed files are sent. Passwords and tokens are stored encrypted and are not in backups.</p>
      <ul class="deploy__targets" id="deploy-targets"></ul>
      <p class="muted hidden" id="deploy-empty">No deploy targets yet.</p>
      <div class="server-rules__row">
        <label class="sr-only" for="deploy-add-type">Target type</label>
        <select id="deploy-add-type"></select>
        <button type="button" class="btn btn--ghost" id="btn-deploy-add">Add target</button>
        <button type="button" class="btn btn--primary" id="btn-deploy-run">Deploy now</button>
      </div>
      <form class="deploy__form hidden" id="deploy-form" autocomplete="off">
        <h4 id="deploy-form-title"></h4>
        <p class="muted" id="deploy-form-summary"></p>
        <div class="contact-form__field">
          <label for="deploy-name">Name</label>
          <input type="text" id="deploy-name" maxlength="80">
        </div>
        <div id="deploy-fields"></div>
        <div class="contact-form__field">
          <label><input type="checkbox" id="deploy-auto"> Deploy automatically after publishing, rolling back or unpublishing</label>
          <label><input type="checkbox" id="deploy-enabled" checked> Enabled</label>
        </div>
        <p class="contact-form__status hidden" id="deploy-form-status" role="status"></p>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save target</button>
          <button type="button" class="btn btn--ghost" id="btn-deploy-test">Test connection</button>
          <button type="button" class="btn btn--ghost" id="btn-deploy-cancel">Close</button>
        </div>
      </form>
      <p class="contact-form__status hidden" id="deploy-status" role="status"></p>
      <details class="acc">
        <summary>Deploy log</summary>
        <ul class="deploy__log" id="deploy-log"></ul>
        <pre class="code-textarea hidden" id="deploy-log-detail"></pre>
      </details>
    </section>
    <section class="card card--flat" data-settings-group="backup" style="margin-top:1.5rem">
      <h3>Update Sneeze</h3>
      <h4>From GitHub</h4>
      <p class="muted">Check GitHub for a newer version and install it here. Nothing installs until you press Install. Runtime data (<code>data/</code>) is preserved.</p>
      <div class="contact-form__field">
        <label for="settings-update-channel">Get</label>
        <select id="settings-update-channel">
          <option value="stable">Latest stable release</option>
          <option value="prerelease">Latest release, prereleases included</option>
          <option value="tag">A specific tag</option>
        </select>
      </div>
      <div class="contact-form__field" id="settings-update-tag-field" hidden>
        <label for="settings-update-tag">Tag</label>
        <input type="text" id="settings-update-tag" list="settings-update-tags" placeholder="v2.0.0" autocomplete="off">
        <datalist id="settings-update-tags"></datalist>
      </div>
      <p class="muted" id="settings-update-status" aria-live="polite"></p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost" id="btn-update-check">Check for updates</button>
        <button type="button" class="btn btn--primary" id="btn-update-github" disabled>Install from GitHub</button>
      </div>
      <h4 style="margin-top:1.5rem">From a zip</h4>
      <p class="muted">Upload the zip from GitHub <strong>Code → Download ZIP</strong>. Runtime data (<code>data/</code>, database, uploads, backups) is preserved. Requires the PHP <code>zip</code> extension.</p>
      <div class="contact-form__field">
        <label for="settings-update-zip">Package zip</label>
        <input type="file" id="settings-update-zip" accept=".zip,application/zip">
      </div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-update-sneeze">Install update</button>
      </div>
    </section>
    <section class="card card--flat" id="system-settings" data-settings-group="backup" style="margin-top:1.5rem">
      <h3>System</h3>
      <p class="health-summary" id="system-summary" role="status" aria-live="polite"></p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost btn--sm" id="system-refresh">Check again</button>
        <button type="button" class="btn btn--ghost btn--sm" id="system-probe">Check the web server</button>
      </div>
      <p class="muted" id="system-probe-result" role="status" aria-live="polite"></p>
      <div id="system-checks"></div>
      <h4>About this install</h4>
      <pre class="system-pre" id="system-info"></pre>
      <h4>Error log</h4>
      <p class="muted">Newest first. Errors the studio shows with a reference are listed here with the same reference. Kept in <code>data/logs/error.log</code>.</p>
      <pre class="system-pre" id="system-log"></pre>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost btn--sm hidden" id="system-clear-log">Clear log</button>
      </div>
    </section>
    <div id="settings-plugin-slots" data-settings-group="general" class="plugin-slots"></div>
  </div>

  <dialog class="contact-modal" id="modal-browse">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Select publish folder</h2>
      <div class="breadcrumb" id="modal-breadcrumb"></div>
      <ul class="dir-list" id="modal-dir-list"></ul>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="modal-select-dir" disabled>Select folder</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-security">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Security</h2>

      <h3>Two-factor login</h3>
      <p class="muted" id="twofa-state"></p>
      <div id="twofa-start" class="hidden">
        <form id="twofa-start-form">
          <div class="contact-form__field">
            <label for="twofa-start-password">Your password</label>
            <input type="password" id="twofa-start-password" autocomplete="current-password" required>
          </div>
          <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Set up authenticator app</button></div>
        </form>
        <div id="twofa-setup" class="hidden">
          <p>Add this key to an authenticator app (time-based, 6 digits), then enter the code it shows.</p>
          <p><code id="twofa-secret"></code> <a id="twofa-uri" href="#">Open in app</a></p>
          <form id="twofa-enable-form">
            <div class="contact-form__field">
              <label for="twofa-enable-code">Code</label>
              <input type="text" id="twofa-enable-code" inputmode="numeric" autocomplete="one-time-code" maxlength="8" required>
            </div>
            <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Turn on</button></div>
          </form>
        </div>
      </div>
      <div id="twofa-manage" class="hidden">
        <form id="twofa-manage-form" onsubmit="return false">
          <div class="contact-form__field">
            <label for="twofa-manage-password">Your password</label>
            <input type="password" id="twofa-manage-password" autocomplete="current-password">
          </div>
          <div class="contact-form__field">
            <label for="twofa-manage-code">Authenticator or recovery code</label>
            <input type="text" id="twofa-manage-code" autocomplete="one-time-code">
          </div>
          <div class="contact-form__actions">
            <button type="button" class="btn btn--ghost" id="twofa-regenerate">New recovery codes</button>
            <button type="button" class="btn btn--ghost" id="twofa-disable">Turn off</button>
          </div>
        </form>
      </div>
      <div id="twofa-codes" class="hidden">
        <p><strong>Recovery codes.</strong> Each works once if you lose your device. They are shown only now.</p>
        <pre id="twofa-codes-list"></pre>
      </div>

      <h3>API tokens</h3>
      <p class="muted">Tokens let scripts call the studio API with <code>Authorization: Bearer &lt;token&gt;</code>. They act as you, limited to the scopes you pick. They cannot change passwords, two-factor settings or users.</p>
      <table class="users-table">
        <thead><tr><th>Name</th><th>Token</th><th>Scopes</th><th>Status</th><th></th></tr></thead>
        <tbody id="tokens-tbody"></tbody>
      </table>
      <div id="token-secret-box" class="hidden">
        <p><strong>Copy this token now.</strong> It is not shown again.</p>
        <pre id="token-secret"></pre>
      </div>
      <form id="token-form">
        <div class="contact-form__field">
          <label for="token-name">Name</label>
          <input type="text" id="token-name" maxlength="80" required placeholder="Deploy script">
        </div>
        <fieldset class="contact-form__field">
          <legend>Scopes</legend>
          <label><input type="checkbox" name="scope" value="read" checked> read: view pages, media, settings</label>
          <label><input type="checkbox" name="scope" value="write"> write: create and edit (includes read)</label>
          <label><input type="checkbox" name="scope" value="publish"> publish: publish and deploy</label>
          <?php if (($user['role'] ?? '') === 'admin'): ?>
          <label><input type="checkbox" name="scope" value="admin"> admin: plugins, server and deploy settings</label>
          <?php endif; ?>
        </fieldset>
        <div class="contact-form__field">
          <label for="token-days">Expires after (days, empty for never)</label>
          <input type="number" id="token-days" min="1" max="3650">
        </div>
        <div class="contact-form__actions"><button type="submit" class="btn btn--primary">Create token</button></div>
      </form>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-profile">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Profile of <span id="profile-username"></span></h2>
      <form id="profile-form">
        <p class="muted">Shown on the site where it lists authors. Leave a field empty to keep it private.</p>
        <div class="contact-form__field">
          <label for="profile-display-name">Display name</label>
          <input type="text" id="profile-display-name" maxlength="80" autocomplete="name">
        </div>
        <div class="contact-form__field">
          <label>Picture</label>
          <img id="profile-avatar-preview" class="hidden" alt="" width="64" height="64" style="border-radius:50%;object-fit:cover">
          <div>
            <button type="button" class="btn btn--ghost btn--sm" id="profile-avatar-pick">Choose from media</button>
            <button type="button" class="btn btn--ghost btn--sm hidden" id="profile-avatar-clear">Remove</button>
          </div>
        </div>
        <div class="contact-form__field">
          <label for="profile-email">Email</label>
          <input type="email" id="profile-email" autocomplete="email">
          <p class="muted">Private. Used only to email you a password reset link.</p>
        </div>
        <div class="contact-form__field">
          <label for="profile-bio">Bio</label>
          <textarea id="profile-bio" rows="4" maxlength="2000"></textarea>
        </div>
        <div class="contact-form__field">
          <label for="profile-links">Links</label>
          <textarea id="profile-links" rows="3" placeholder="Mastodon | https://example.social/@me"></textarea>
          <p class="muted">One per line as "Label | https://address". Up to 10.</p>
        </div>
        <div id="profile-plugin-fields" class="hidden"></div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Save profile</button>
        </div>
      </form>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-change-password">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Change password</h2>
      <form id="change-password-form">
        <div class="contact-form__field">
          <label for="current-password">Current password</label>
          <input type="password" id="current-password" autocomplete="current-password" required>
        </div>
        <div class="contact-form__field">
          <label for="changed-password">New password</label>
          <input type="password" id="changed-password" autocomplete="new-password" required minlength="8">
        </div>
        <div class="contact-form__field">
          <label for="changed-password-confirm">Confirm new password</label>
          <input type="password" id="changed-password-confirm" autocomplete="new-password" required minlength="8">
        </div>
        <p class="muted">Other signed-in sessions for your account will be signed out.</p>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Change password</button>
        </div>
      </form>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-trash">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Trash</h2>
      <p class="muted">Deleted pages and media files stay here for <span id="trash-days">30</span> days. Pages come back as drafts; publish them again. Revisions, comments and published files are not kept.</p>
      <p class="muted" id="trash-empty-note">Nothing in the trash.</p>
      <div id="trash-list"></div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost btn--sm hidden" id="trash-empty">Empty trash</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-find">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Find &amp; replace</h2>
      <form id="find-form">
        <div class="contact-form__field">
          <label for="find-needle">Find</label>
          <input type="text" id="find-needle" maxlength="200" required autocomplete="off">
        </div>
        <div class="contact-form__field">
          <label for="find-scope">Look in</label>
          <select id="find-scope">
            <option value="all">Blocks, titles and search fields</option>
            <option value="blocks">Block text only</option>
            <option value="fields">Page titles and search fields only</option>
          </select>
        </div>
        <label><input type="checkbox" id="find-case"> Match case</label>
        <label><input type="checkbox" id="find-whole"> Whole words only</label>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Find</button>
        </div>
      </form>
      <p class="contact-form__status" id="find-status" role="status"></p>
      <div id="find-results" class="find-results"></div>
      <div id="find-replace-box" class="hidden">
        <div class="contact-form__field">
          <label for="find-with">Replace with</label>
          <input type="text" id="find-with" maxlength="2000" autocomplete="off">
        </div>
        <p class="muted">Edits drafts only. Each page gets a checkpoint first, so Restore a draft undoes it. Nothing goes live until you publish.</p>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="find-replace-go" disabled>Replace</button>
        </div>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-reset-password">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Reset password for <span id="reset-password-username"></span></h2>
      <form id="reset-password-form">
        <div class="contact-form__field">
          <label for="reset-password">New password</label>
          <input type="password" id="reset-password" autocomplete="new-password" required minlength="8">
        </div>
        <div class="contact-form__field">
          <label for="reset-password-confirm">Confirm new password</label>
          <input type="password" id="reset-password-confirm" autocomplete="new-password" required minlength="8">
        </div>
        <p class="muted">This signs the user out everywhere. Share the new password with them securely.</p>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Reset password</button>
        </div>
      </form>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-add-section">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title" id="add-section-title">Add a section</h2>
      <input type="search" class="add-section__search" id="add-section-search" placeholder="Search blocks" aria-label="Search blocks">
      <div id="add-section-grid"></div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-unlock">
    <form method="dialog" class="contact-modal__inner">
      <h2 class="contact-modal__title">Unlock section layout to customize?</h2>
      <p>The <strong id="unlock-name">section</strong> is locked so its layout stays tidy. Unlock it to add or move blocks inside it. You can lock it again in Settings.</p>
      <label class="toolchain-check pro-only"><input type="checkbox" id="unlock-never"> Don't ask again</label>
      <div class="modal-actions">
        <button type="submit" value="cancel" class="btn btn--ghost">Keep locked</button>
        <button type="submit" value="unlock" class="btn btn--primary">Unlock</button>
      </div>
    </form>
  </dialog>

  <dialog class="contact-modal" id="modal-new-page">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">New page</h2>
      <form id="new-page-form">
        <div class="contact-form__field">
          <label for="new-page-title">Title</label>
          <input type="text" id="new-page-title" required>
        </div>
        <div class="contact-form__field">
          <label for="new-page-slug">Slug</label>
          <input type="text" id="new-page-slug" placeholder="about">
        </div>
        <div class="contact-form__actions">
          <button type="submit" class="btn btn--primary">Create</button>
        </div>
      </form>
    </div>
  </dialog>

  <dialog class="contact-modal contact-modal--wide" id="modal-import">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Import HTML</h2>
      <p class="contact-modal__lead">Turn an existing page into a Sneeze template (document chrome) plus a page whose main content is an HTML block. Local images are copied into the studio library.</p>
      <div class="contact-form__field">
        <label for="import-file">Upload an HTML file</label>
        <input type="file" id="import-file" accept=".html,.htm,text/html">
      </div>
      <p class="muted">Or browse the site folder:</p>
      <div class="breadcrumb" id="import-breadcrumb"></div>
      <ul class="dir-list" id="import-dir-list"></ul>
      <p class="muted" id="import-selected">No site file selected.</p>
      <div class="contact-form__field">
        <label for="import-name">Name</label>
        <input type="text" id="import-name" placeholder="About">
      </div>
      <label class="toolchain-check"><input type="checkbox" id="import-create-template" checked> Create a template from the document chrome</label>
      <label class="toolchain-check"><input type="checkbox" id="import-create-page" checked> Create a page from the main content</label>
      <label class="toolchain-check"><input type="checkbox" id="import-copy-assets" checked> Copy local images and other assets into the studio library</label>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-import-run">Import</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-import-site">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Import site</h2>
      <p class="contact-modal__lead">Bring in a Markdown folder, a static HTML folder or a WordPress export. Everything arrives as drafts. Blog posts go to your blog plugin when it supports imports; otherwise they become ordinary pages.</p>
      <div class="contact-form__field">
        <label for="import-site-file">Zip, Markdown, HTML or WordPress .xml</label>
        <input type="file" id="import-site-file" accept=".zip,.md,.markdown,.html,.htm,.xml">
      </div>
      <div class="contact-form__field">
        <label for="import-site-type">Kind</label>
        <select id="import-site-type">
          <option value="auto">Detect automatically</option>
          <option value="markdown">Markdown folder</option>
          <option value="html">HTML folder</option>
          <option value="wordpress">WordPress export</option>
        </select>
      </div>
      <label class="toolchain-check"><input type="checkbox" id="import-site-assets" checked> Copy images from the upload into the library</label>
      <p class="muted" id="import-site-result" hidden></p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-import-site-run">Import</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal contact-modal--history" id="modal-history">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Publish history</h2>
      <p class="contact-modal__lead">Each publish keeps a snapshot of the HTML that went live and the draft behind it (the last 30, plus any you pin). Rolling back puts a snapshot back on the site and in the editor. Draft checkpoints are saved automatically as you edit, so unpublished work can be recovered.</p>
      <div class="history-tabs" role="tablist" aria-label="History views">
        <button type="button" role="tab" id="history-tab-published" aria-selected="true" aria-controls="history-published">Published versions</button>
        <button type="button" role="tab" id="history-tab-drafts" aria-selected="false" aria-controls="history-drafts">Draft checkpoints</button>
      </div>
      <div id="history-published" role="tabpanel" aria-labelledby="history-tab-published">
        <div class="history-browser">
          <ul class="history-list" id="history-list" aria-label="Published versions"></ul>
          <div class="history-preview">
            <p class="muted" id="history-meta">Select a version to preview it.</p>
            <div class="history-actions" id="history-actions" hidden>
              <button type="button" class="btn btn--ghost btn--sm" id="btn-history-name">Name this version</button>
              <button type="button" class="btn btn--ghost btn--sm" id="btn-history-pin" aria-pressed="false">Pin</button>
              <label class="history-actions__compare">
                <span class="muted">Compare with</span>
                <select id="history-compare-with"></select>
              </label>
              <button type="button" class="btn btn--ghost btn--sm" id="btn-history-compare">Compare</button>
            </div>
            <iframe id="history-frame" title="Published version preview" sandbox=""></iframe>
            <div class="history-compare" id="history-compare" hidden>
              <div class="history-compare__frames">
                <figure><figcaption id="history-compare-from-label"></figcaption><iframe id="history-compare-from" title="Older version" sandbox=""></iframe></figure>
                <figure><figcaption id="history-compare-to-label"></figcaption><iframe id="history-compare-to" title="Newer version" sandbox=""></iframe></figure>
              </div>
              <div id="history-compare-diff" class="history-diff"></div>
              <button type="button" class="btn btn--ghost btn--sm" id="btn-history-compare-close">Back to preview</button>
            </div>
          </div>
        </div>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--primary" id="btn-history-restore" disabled>Roll back to this version</button>
        </div>
      </div>
      <div id="history-drafts" role="tabpanel" aria-labelledby="history-tab-drafts" hidden>
        <div class="history-browser">
          <ul class="history-list" id="checkpoint-list" aria-label="Draft checkpoints"></ul>
          <div class="history-preview">
            <p class="muted" id="checkpoint-meta">Select a checkpoint to see how it differs from the current draft.</p>
            <div id="checkpoint-diff" class="history-diff"></div>
          </div>
        </div>
        <div class="contact-form__actions">
          <button type="button" class="btn btn--ghost" id="btn-checkpoint-save">Save a checkpoint now</button>
          <button type="button" class="btn btn--primary" id="btn-checkpoint-restore" disabled>Restore this draft</button>
        </div>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-old-slug">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">This page has a new address</h2>
      <p class="contact-modal__lead">It is live at <code id="old-slug-from"></code> and will now publish to <code id="old-slug-to"></code>. What should happen to the old address?</p>
      <p class="muted">A redirect keeps old links and bookmarks working and sends visitors to the new address. Removing it makes the old address show your server's not found page.</p>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost" id="btn-old-slug-delete">Remove the old page</button>
        <button type="button" class="btn btn--primary" id="btn-old-slug-redirect">Leave a redirect</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-link-check">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title" id="link-check-title">Some links look broken</h2>
      <p class="contact-modal__lead" id="link-check-lead">Visitors would hit these after publishing. You can still publish and fix them later.</p>
      <div id="link-check-list"></div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--ghost" id="btn-link-check-cancel">Go back</button>
        <button type="button" class="btn btn--primary" id="btn-link-check-publish">Publish anyway</button>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal" id="modal-share-preview">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Share a preview</h2>
      <p class="contact-modal__lead">Anyone with the link sees the current draft of this page, without signing in. The link expires and can be revoked. It is not indexed by search engines.</p>
      <div class="contact-form__field">
        <label for="share-preview-ttl">Expires after</label>
        <select id="share-preview-ttl">
          <option value="86400">1 day</option>
          <option value="259200">3 days</option>
          <option value="604800" selected>7 days</option>
          <option value="2592000">30 days</option>
        </select>
      </div>
      <div class="contact-form__field">
        <label for="share-preview-label">Note (only you see it)</label>
        <input type="text" id="share-preview-label" maxlength="120" placeholder="For the client">
      </div>
      <div class="contact-form__actions">
        <button type="button" class="btn btn--primary" id="btn-share-preview-create">Create link</button>
      </div>
      <div class="contact-form__field hidden" id="share-preview-new">
        <label for="share-preview-url">New link (shown once)</label>
        <input type="text" id="share-preview-url" readonly>
        <button type="button" class="btn btn--ghost btn--sm" id="btn-share-preview-copy">Copy</button>
      </div>
      <h3 class="media-detail__heading">Links to this page</h3>
      <ul class="media-detail__usage" id="share-preview-list"></ul>
    </div>
  </dialog>

    <dialog class="contact-modal contact-modal--history" id="modal-media-detail">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title" id="media-detail-name"></h2>
      <div class="media-detail">
        <div class="media-detail__stage">
          <div class="media-detail__preview" id="media-detail-preview"></div>
          <div class="media-detail__nav">
            <button type="button" class="btn btn--ghost btn--sm" id="media-detail-prev">Previous</button>
            <span class="muted" id="media-detail-pos"></span>
            <button type="button" class="btn btn--ghost btn--sm" id="media-detail-next">Next</button>
          </div>
        </div>
        <div class="media-detail__side">
          <form id="media-detail-form" class="media-detail__form">
            <div class="contact-form__field">
              <label for="media-detail-filename">Name</label>
              <input type="text" id="media-detail-filename" maxlength="200" required>
            </div>
            <div class="contact-form__field">
              <label for="media-detail-title">Title</label>
              <input type="text" id="media-detail-title" maxlength="200">
            </div>
            <div class="contact-form__field" id="media-detail-alt-field">
              <label for="media-detail-alt">Alt text</label>
              <input type="text" id="media-detail-alt" maxlength="500" placeholder="Describe the image for screen readers">
            </div>
            <fieldset class="contact-form__field media-focus hidden" id="media-detail-focus-field">
              <legend>Focal point and crops</legend>
              <p class="muted media-focus__hint">Click the image to set the focal point. Pages that show the image cropped (object-fit: cover) keep it in view.</p>
              <div class="media-focus__row">
                <span class="muted" id="media-detail-focal-label">No focal point</span>
                <button type="button" class="btn btn--ghost btn--sm" id="media-detail-focal-clear">Clear</button>
              </div>
              <div class="media-focus__crops">
                <label for="media-detail-crop-sm">Phone crop (up to 640px)</label>
                <select id="media-detail-crop-sm" data-crop="sm"></select>
                <label for="media-detail-crop-md">Tablet crop (up to 1024px)</label>
                <select id="media-detail-crop-md" data-crop="md"></select>
              </div>
            </fieldset>
            <div class="contact-form__field">
              <label for="media-detail-caption">Caption</label>
              <textarea id="media-detail-caption" rows="2" maxlength="2000"></textarea>
            </div>
            <div class="contact-form__field">
              <label for="media-detail-folder">Folder</label>
              <select id="media-detail-folder"></select>
            </div>
            <div class="contact-form__field">
              <label for="media-detail-tags">Tags</label>
              <input type="text" id="media-detail-tags" list="media-tag-options" placeholder="logo, team, 2026">
              <datalist id="media-tag-options"></datalist>
            </div>
            <div class="contact-form__actions">
              <button type="submit" class="btn btn--primary btn--sm" id="btn-media-save">Save details</button>
            </div>
          </form>
          <p class="muted" id="media-detail-meta"></p>
          <div class="media-detail__path">
            <input type="text" id="media-detail-path" readonly aria-label="Path used in pages">
            <button type="button" class="btn btn--ghost btn--sm" id="btn-media-copy">Copy path</button>
          </div>
          <h3 class="media-detail__heading">Used on</h3>
          <ul class="media-detail__usage" id="media-detail-usage"></ul>
          <div class="contact-form__actions">
            <a class="btn btn--ghost btn--sm" id="btn-media-download" download>Download</a>
            <label class="btn btn--ghost btn--sm" title="Swap the file but keep every URL">
              Replace file
              <input type="file" id="media-replace" hidden>
            </label>
            <button type="button" class="btn btn--ghost btn--sm" id="btn-media-delete">Delete file</button>
          </div>
        </div>
      </div>
    </div>
  </dialog>

  <dialog class="contact-modal contact-modal--history" id="modal-media-pick">
    <div class="contact-modal__inner">
      <button type="button" class="contact-modal__close" data-close-modal aria-label="Close">&times;</button>
      <h2 class="contact-modal__title">Choose from the library</h2>
      <div class="media-toolbar">
        <input type="search" id="media-pick-search" placeholder="Search" aria-label="Search media">
        <select id="media-pick-folder" aria-label="Folder"></select>
        <select id="media-pick-type" aria-label="File type">
          <option value="">All types</option>
          <option value="image">Images</option>
          <option value="video">Video</option>
          <option value="audio">Audio</option>
          <option value="document">Documents</option>
          <option value="font">Fonts</option>
        </select>
        <label class="btn btn--primary btn--sm">
          Upload
          <input type="file" id="media-pick-upload" multiple hidden>
        </label>
      </div>
      <div class="media-uploads hidden" id="media-pick-uploads" aria-live="polite"></div>
      <div class="media-grid media-grid--pick" id="media-pick-grid"></div>
      <p class="muted media-empty hidden" id="media-pick-empty"></p>
      <div class="media-more hidden" id="media-pick-more">
        <button type="button" class="btn btn--ghost btn--sm" id="media-pick-more-btn">Show more</button>
      </div>
    </div>
  </dialog>

    </div>
  </div>

  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/codemirror.min.js"></script>
  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/xml.min.js"></script>
  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/htmlmixed.min.js"></script>
  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/css.min.js"></script>
  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/codemirror/javascript.min.js"></script>
  <script src="<?= htmlspecialchars($assetBase) ?>/vendor/quill/quill.js"></script>
  <script type="module" src="<?= htmlspecialchars($assetBase) ?>/js/admin.js"></script>
</body>
</html>
