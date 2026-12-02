![image](https://github.com/andreherberth/sneeze/blob/main/assets/img/logo.png)
# Sneeze — Drop-in static site studio

A self-contained PHP + SQLite folder you copy into any existing website. Sneeze is the **source of truth** for templates, blocks, CSS, and JavaScript. The public site stays a set of ordinary HTML files: nothing is compiled on visitor request.

See [PLAN.md](docs/PLAN.md) for the redesign architecture.

## Requirements

- PHP 8.2+ with **PDO SQLite** (`php-sqlite3` / `pdo_sqlite`), DOM, JSON, fileinfo
- Optional for self-update: **zip** (`php-zip` / `ZipArchive`) — required only when using **Update Sneeze**
- Apache (`mod_rewrite` recommended; without it the studio still works at `/sneeze/index.php/...` addresses), nginx equivalent, or PHP built-in server for local dev
- PHP write access to the folder where published HTML should land (and the published asset folder)

## Installation

1. Copy the entire `sneeze/` folder into your site (e.g. next to where `index.html` will be published):

```
yoursite/
├── index.html       ← written on Publish
├── uploads/         ← published assets (configurable)
└── sneeze/          ← copy here
    └── data/uploads ← studio drafts (not public)
```

2. Visit `https://yoursite.example/sneeze/` in your browser.

3. Complete the setup wizard:
   - **Step 1:** Choose the writable folder for published HTML (defaults to `../`)
   - **Step 2:** Set the public URL path (usually `/`) and the **published asset folder** (e.g. `uploads` or `assets`)
   - **Step 3:** Create your admin account

Studio uploads go to `sneeze/data/uploads` and are not public. **Publish** copies files used on a page into `{site}/{asset-folder}/`. Existing HTML with the same names is backed up under `sneeze/data/backups/` first.

You can **import a preexisting HTML file** from the studio (or Library): Sneeze builds a template from the document chrome (`<header>`, `<nav>`, `<footer>`, …), puts `<main>` into an HTML block on a new page, and copies local images into the studio library.

### PHP extensions

| Extension | Package (Ubuntu/Debian) |
|-----------|-------------------------|
| `pdo_sqlite` | `php8.3-sqlite3` |
| `dom` (DOMDocument) | `php8.3-xml` |
| `fileinfo` | usually bundled with PHP |
| `zip` (optional) | `php8.3-zip` |

```bash
sudo apt install php8.3-sqlite3 php8.3-xml php8.3-zip
php -m | grep -iE 'sqlite|dom|zip'
```

Optional: `php8.3-gd` for upload thumbnails.

## Docker (rapid testing)

The `Dockerfile` in `docker/` copies Sneeze into `/sneeze/` under Apache’s document root so the public site is served from `/` and the studio from `/sneeze/` — the same drop-in layout as a real install.

```bash
docker compose -f docker/docker-compose.yml up --build
# Studio:  http://localhost:8080/sneeze/
# Site:    http://localhost:8080/  (after Publish)
```

During setup, choose site folder `/var/www/html`, public URL path `/`, and asset folder `uploads`. `docker compose` bind-mounts the repo over `/var/www/html/sneeze` so code changes apply without rebuilding.

### Coolify

`docker/docker-compose.coolify.yml` is that same layout for a Coolify Docker Compose application. Set **Base Directory** to `/docker` and **Docker Compose Location** to `/docker-compose.coolify.yml`. Coolify's proxy routes the generated domain to Apache port 80 (`SERVICE_URL_SNEEZE_80`), with no published host port.

The public site is `https://<domain>/`. The studio is `https://<domain>/sneeze/`. A volume on `/var/www/html` keeps published HTML, uploads, and `sneeze/data` across redeploys; startup refreshes the `/sneeze` app files and leaves `sneeze/data` in place.

Use the same setup paths: site folder `/var/www/html`, public URL path `/`, asset folder `uploads`.

## Local development

PHP's built-in server does not read `.htaccess`. Save a `router.php` file in your site root (alongside the `sneeze/` folder), then start the server from there:

```bash
php -S localhost:8080 router.php
```

Then open `http://localhost:8080/sneeze/`.

### Dev router (`router.php`)

Create this file at your site root if you use PHP's built-in server:

```php
<?php
// Dev router for PHP built-in server — not needed on Apache/nginx with .htaccess
$uri = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);

if (str_starts_with($uri, '/sneeze')) {
    $sneezeUri = substr($uri, strlen('/sneeze')) ?: '/';
    $_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
    $_SERVER['REQUEST_URI'] = '/sneeze' . ($sneezeUri === '/' ? '/' : $sneezeUri);
    chdir(__DIR__ . '/sneeze');
    require __DIR__ . '/sneeze/index.php';
    return true;
}

$file = __DIR__ . $uri;
if ($uri !== '/' && is_file($file)) {
    return false;
}

if ($uri === '/' || $uri === '') {
    $index = __DIR__ . '/index.html';
    if (is_file($index)) {
        readfile($index);
        return true;
    }
}

http_response_code(404);
echo 'Not found';
return true;
```

## Features

- **Drop-in subfolder** — does not take over site serving
- **Versioned updates** — Settings → Update Sneeze installs a GitHub release (stable, prerelease, or a pinned tag) with one button, or accepts a **Code → Download ZIP**; `data/` is preserved
- **Studio** — live preview on the left; blocks, writing, and code on the right
- **Preview DnD & inline edit** — drag blocks in the iframe; edit text fields in place
- **Visual editors** — Quill rich text in Write, CodeMirror for HTML/CSS/JS in Code
- **Page archive & delete** — archive studio pages from the Pages workspace, or delete them
- **Trash** — deleted pages, global sections and media files wait in Trash (Pages and Media headers, admins only) for 30 days (`trash_days` in `data/config.json`, 1 to 365). Restoring brings back the same ids: pages return as drafts with their blocks and plugin fields (revisions, comments and published files are not kept; a taken address gets a number), media files return with their tags and thumbnail. Items older than the limit are removed the next time anyone deletes something or opens the Trash
- **Find & replace** — Pages → Find & replace searches block text, page titles and search/social fields across every page and global section, with match case and whole word options and a list of hits in context. Untick hits you want to keep, then replace. Admins only. It edits drafts, saves a checkpoint of each page first (so Restore a draft undoes it), and changes the live site only when you publish
- **Templates & blocks** — stored in SQLite, including HTML/CSS/JS for each definition
- **Header & footer** — pick a layout (logo, menu, button, footer columns and links, mobile menu) and fill in plain fields, or write custom HTML; pages can inherit, override, or hide them
- **Design tokens** — JSON tokens compile to `:root` CSS variables and are inlined on publish
- **Global CSS/JS** — Design stylesheets and scripts, with per-page excludes
- **Draft vs publish** — save to the database; publish merges one HTML file per page
- **Backup on publish** — previous files copied to `sneeze/data/backups/`
- **Theme import & export** — Design → Themes → Theme import & export downloads a `.sneeze-theme.json` with brand tokens, header & footer, stylesheets, scripts, templates and custom block types (system block types, pages, media and users are left out). Import previews a plan first; existing templates/block types (by slug) and stylesheets/scripts (by name) can be kept, replaced or imported as copies; tokens and header & footer replace. The import runs in one transaction. API: `GET /api/theme/export?parts=&name=`, `POST /api/theme/import` (`pack`, `parts`, `mode`, `apply`)
- **Site backup & restore** — Settings → Backup & restore downloads one zip with a consistent snapshot of `sneeze.db` plus studio uploads and thumbnails. Restoring validates the zip (allowed paths only, SQLite integrity check, schema not newer than this install, at least one admin), saves a safety backup of the current site to `sneeze/data/site-backups/` (last 5 kept), swaps the files in, runs migrations, and signs you out. Published HTML, plugin code and `config.json` are not included: run Publish all after restoring
- **Media library** — studio uploads stay in `sneeze/data/uploads`. Upload several files at once by drag and drop, paste, or the file picker, with per-file progress, size and type checks, and duplicate detection (an identical file is not stored twice). Organise with folders (nested; deleting one moves its files up) and tags, search by name, title, alt text, caption, or tag, filter by type, and sort. Each file has a title, alt text, caption, dimensions, and a preview for images, video, audio, PDFs, and fonts. Select several files to move, tag, or delete them together, or replace a file's bytes while keeping its URL. Click a file to see which pages use it; deleting a file that live or draft pages use asks for confirmation first. On publish, images at or under a configurable size (default 8 KB) are inlined as base64; larger files are copied into the site asset folder. Folders and tags never change a file's URL
- **Faster, safer Publish all** — pages whose draft, shared inputs (templates, design, chrome, global sections, media, plugin data, settings, Sneeze version) and output file are unchanged since their last publish are skipped: no compile, no new revision, no `publish.before`/`publish.after` hooks for them (`publish.finished` still lists every page). Tick "Rebuild every page" in Settings → Publishing to force a full run. A progress bar shows the run, and before it starts one screen lists broken links, accessibility errors, images without alt text, missing SEO fields and drafts that would go live for the first time. Indexes were added on the main tables.
- **Shareable preview links** — Page ⋯ → Share preview makes an expiring (1–30 days), revocable link that shows a page's current draft without signing in. It lives under the studio address, is never indexed, shows no editing chrome and opens only that page's library images. Needs the publish permission. Published pages never link to it.
- **Renamed pages** — after changing a published page's slug, the next publish asks whether to leave a small redirect page at the old address (the default, and what Publish all does) or remove the old file
- **Redirects** — Settings → Redirects lists old addresses that answer with a real 301 (or 302, 307, 308, 410). Renaming a published page adds its 301 on the next publish. Rows are kept in a marked block of the site's `.htaccess` (edits inside the block are overwritten) and show up in the generated nginx, Caddy and Traefik rules. Import and export CSV with the columns `from,to,status`.
- **Page builder** — drag blocks from the palette onto the outline or the live preview, reorder with the drag handle, and undo/redo edits (toolbar or Ctrl+Z / Ctrl+Shift+Z)
- **HTML import** — turn an existing page into a template + HTML block
- **SEO** — each published page includes its title and meta description, plus Open Graph and Twitter card tags. Pages can set a social title, a social image, a canonical URL, and "Hide from search engines" (adds `<meta name="robots" content="noindex">` and leaves the page out of `sitemap.xml`). Templates that already output one of these tags keep theirs, and can use `{{page.og_title}}`, `{{page.og_image}}`, `{{page.canonical}}`, and `{{page.robots}}`.
- **Site search** — every publish writes `search-index.json` (title, address, description and the main text of each published page; pages marked "Hide from search engines and site search" and the 404 page are left out). Add the **Search** block to a page, or tick "Show a search box" in the header settings, and small built-in JavaScript searches that file in the visitor's browser. No server needed
- **Search engines & AI** — Settings → Search engines & AI generates `robots.txt` (sitemap link, studio folder hidden) or takes your own, blocks chosen AI crawlers and agents (GPTBot, ClaudeBot, Google-Extended, CCBot, PerplexityBot and more), optionally publishes `llms.txt`, and sets a site address for absolute sitemap URLs
- **Languages** — Settings → Languages takes one language per line (`en English`, `no Norsk`); the first is the default and publishes at the top of the site, every other language publishes under its code (`/no/about.html`, home page `no/index`). Each page is written in one language; the page editor links translations and can create a draft copy for another language. Published pages get `<html lang>`, hreflang links (with `x-default`) and sitemap alternates once a site address is set. The menu shows each reader their own language (custom menus swap in the translation and skip untranslated items). Templates can use `{{#each languages}}` (`code`, `label`, `url`, `current`) and `{{lang.code}}`; the header presets include a language switcher that stays hidden on single-language sites
- **Custom 404 page** — mark any page as the 404 page and it is also published as `404.html` (noindex, left out of the menu and sitemap). Point your web server's error page at `/404.html`
- **CMS plugin** — posts and remote sources are a separate plugin with id `cms`. It publishes static files. Visitors never call a CMS
- **System checks & error log** — Settings → Updates & system lists what this host offers and what is likely to go wrong (PHP version and extensions, memory and upload limits, writable data/site/uploads folders, free disk, HTTPS, admins without two-factor, people without an email address, mail, cron for scheduled pages), with what to do about each. "Check the web server" tests whether `.htaccess` works and whether the studio database can be downloaded. Setup shows the same problems before the folder step. An uncaught error shows a page with a short reference instead of a blank screen; the details are in `data/logs/error.log` (trimmed at 512 KB) and in the System card
- **Getting started** — admins see a short checklist on the dashboard (publish a page, add an email, turn on two-factor) until it is done or hidden
- **Users** — admin and editor roles. An admin can take the **publish** permission from one editor (Users → Remove publish): that editor can still save drafts and request review, but publishing, scheduling and Update pages are refused until an admin or another publisher does it
- **Password reset** — "Forgot your password?" on the sign-in page mails a one-hour, single-use link to the email address on the account (set in Profile, or by an admin when adding a user). The answer never says whether an account exists, requests are limited to 5 an hour per IP address, and the link goes to the address recorded when an admin last signed in, not to the request's Host header. Where mail does not work, an admin uses Users → Reset link and hands the link over. Using a link signs the person out everywhere, revokes their API tokens, and still asks for their two-factor code at the next sign-in
- **TypeScript** — page/block/global scripts compile to JS on preview and publish
- **Tailwind CSS** — utility classes in HTML (and `@apply` in CSS) compile against `tailwind.config.ts` and design tokens
- **Plugins** — addons in `data/plugins/{id}` (or a zip from the Plugins workspace); dedicated Plugins workspace and settings slots for plugin options. Plugin API version 5 (loads API 1 to 4 plugins)

## Plugins

Addons are PHP packages an admin enables. They survive **Update Sneeze** because they live in `data/plugins/{id}`. A copy there overrides a bundled plugin with the same id (`plugins/example` is a disabled reference).

Each plugin has a `plugin.json` and a class that implements `SneezePlugin`. The only host object it receives is `PluginApi`. Capabilities in the manifest (`site.read`, `site.write`, `studio`, `routes`, `compile`) are the contract for that object.

The CMS is not built into Sneeze. A separate plugin with id `cms` replaces it and publishes static files only. Visitors never call a CMS. That plugin can sanitize HTML, read the site title and public URLs, compile a document from a template and slot HTML, and write files under the site root. After a page publish or a full publish, core fires `publish.finished`. Core also fires `page.saved`, `page.deleted`, `unpublish.after`, `media.saved`, `media.updated`, `media.replaced`, and `media.deleted`, and filters `sitemap.urls` before writing `sitemap.xml`. Core does not write `feed.xml` and does not know about posts.

Plugins with the `studio` capability can add a sidebar workspace (`section` is `content`, `site`, `system`, or `plugins`), a side tab, a Write panel, a Media panel, a Settings panel, and a top-bar item. Core catalog hooks require `compile`. A listener that throws is skipped.

Admins can disable a plugin, remove its data, or delete it from the Plugins workspace. A plugin class can also implement `SneezePluginLifecycle` (Plugin API 2) to take part: `onEnable` runs after it is enabled, `onDisable` runs before it is disabled, and `onUninstall` runs before its data is removed or it is deleted, enabled or not, so it can drop its tables and remove files it wrote. Core then deletes the plugin's options. `POST /api/plugins/{id}/uninstall` removes the data and keeps the files; `DELETE /api/plugins/{id}` also deletes `data/plugins/{id}`. If cleanup throws, nothing is removed and the request answers 409; the studio then offers to force it. Plugins written for API 1 still load unchanged.

`GET /api/plugins/reference` (admin) returns the manifest fields, core hooks, `PluginApi` methods, and the studio `boot(sneeze)` bridge. That payload is the source for Plugin API documentation. The full write-up is [docs/PLUGIN-API.md](docs/PLUGIN-API.md), generated from that payload with `php tools/plugin-api-docs.php > docs/PLUGIN-API.md` (the test suite fails when it is stale) and published as versioned pages at <https://gaspware-dev.github.io/sneeze/latest/>.

A JSON plugin route runs until PHP’s `max_execution_time` (often 30 seconds). The studio fetch has no client timeout. A route registered with `stream: true` answers as server-sent events, lifts that limit for the one request, and holds a PHP worker until it finishes. A reverse proxy can still close the connection. Studio scripts read it with `sneeze.stream`.

`insertBlock`, `updateBlockData`, `patchBlockData`, and `removeBlock` edit a block tree in memory. The same names on `sneeze.studio` edit the open draft, refresh the preview, and keep an undo stack (`pushCheckpoint` / `undoCheckpoint`). `importMedia`, `importMediaBytes`, and `importMediaFromUrl` add files to the media library (optionally into a folder, with tags, title, and alt text). Plugin API 3 adds the rest of the Media Manager: `media($filter)` searches by folder, tag, type, and text; `mediaItem`, `mediaFolders`, `mediaTags`, and `mediaUsage` read; `updateMedia`, `updateMediaMany`, `replaceMedia`, `deleteMedia`, and the `*MediaFolder` methods write. In the studio, `sneeze.studio.pickMedia()` opens the library picker and `sneeze.studio.uploadMedia()` uploads with the studio queue. `saveToolchain` writes the design toolchain. A setting of type `select` takes an `options` list.

## Backups

Settings → Backup & rollback → Scheduled backups makes a backup every day or week (run `cron.php` from cron, or the studio does it when someone is using it), keeps the newest N on the server, and can copy each one to an S3 bucket or an SFTP server. Older copies are deleted in both places. Use a private bucket or folder, never the one that serves the site.

## Command line

`php cli.php help` lists the commands: `status`, `health`, `publish --all` or `publish <slug>...`, `backup [file]`, `deploy [target-id] [--full]`, `cron`, `users`, `user:add`, `user:password`, `user:reset-link` and `trash:empty`. Passwords are never taken as arguments: give them in the `SNEEZE_PASSWORD` environment variable or with `--password-stdin`, or type them at the hidden prompt. Exit code 0 means done, 1 means the command failed, 2 means the command line was wrong, so scripts and CI can tell.

## Scheduled publishing

Each page has **Publish at** and **Unpublish at** fields (page settings, your local time). The saved draft goes live, or the live file is removed, once the time has passed. Publishing manually clears a pending publish time.

Something has to trigger the check. Use any of:

- **cron (CLI):** `* * * * * php /path/to/sneeze/cron.php` — prints a JSON summary, exits 1 on errors.
- **URL:** `GET /sneeze/cron/run?token=…` (or `Authorization: Bearer <token>`). The token is in Settings → Scheduled publishing, where it can be regenerated. Use this from a web cron service or a Coolify scheduled task.
- **Fallback:** with no cron at all, scheduled pages are processed (at most once a minute) while anyone is using the studio. Visitors to the published site do not trigger it, so use cron for anything time-critical.

Docker / Coolify: in Coolify add a **Scheduled Task** on the app, frequency `* * * * *`, command `php /var/www/html/sneeze/cron.php` (the container runs as root there; add `su www-data -s /bin/sh -c '…'` if file ownership matters, since published files should stay writable by `www-data`). With plain Docker, use the host crontab: `* * * * * docker exec -u www-data <container> php /var/www/html/sneeze/cron.php`.

## Updating Sneeze

### From GitHub (one button)

1. Open **Settings → Update Sneeze → From GitHub**.
2. Pick what to get: **Latest stable release** (default), **Latest release, prereleases included**, or **A specific tag** (any git tag, with or without a GitHub release).
3. Press **Check for updates**. If the target is newer than the installed version, **Install vX** becomes active. Nothing installs until you press it.

Sneeze downloads the tag's source zip from `api.github.com` and applies it the same way as an uploaded zip. It needs the PHP `zip` extension plus `curl` (or `allow_url_fopen`), and outbound HTTPS to GitHub. Checks are unauthenticated, so GitHub allows about 60 per hour per server IP. The source repo defaults to `Gaspware-dev/sneeze`; set `update_repo` in `data/config.json` to use a fork. The last channel and tag you used are remembered (`update_channel`, `update_tag`).

### From a zip

1. On GitHub, open the repo → **Code** → **Download ZIP** (or use a release zip with the same layout).
2. In the studio, open **Settings → Update Sneeze** and upload that zip.
3. Sneeze extracts the package (including GitHub’s nested `owner-repo-sha/` folder), overlays app files, and leaves `sneeze/data/` alone (config, SQLite, uploads, backups).
4. Downgrades are refused when the package `VERSION` is older than the installed version.

Current version is shown in Settings (this release: **v2.0.0-rc.1**).

## Versioning

The product version lives in the root `VERSION` file (no leading `v`):

`MAJOR.MINOR.PATCH[-alpha.N|-beta.N|-rc.N]`

Example: `2.0.0-rc.1`. Git tags, Settings, and the updater show that string with a `v` prefix (`v2.0.0-rc.1`). The stored prerelease form is dotted (`2.0.0-rc.1`). `Version::compare` still accepts the legacy glued form, so `2.0.0-rc1` compares equal to `2.0.0-rc.1`. Plugin API version is separate (currently 5; API 1 to 4 plugins still load).

## Publish pipeline

On **Publish**, Sneeze concatenates design tokens, global CSS/JS, template CSS/JS, CSS/JS of used block types, and page CSS/JS, then writes a single HTML file. The file does not depend on Sneeze running:

- One minified `<style>` in `<head>` (only CSS for blocks actually on the page). No external stylesheets.
- One minified `<script>` at the end of `<body>` (inline scripts cannot use `defer` without `src`). No external scripts.
- Images at or under **Settings → Inline images** (default `8192` bytes) are embedded as `data:image/...;base64,...`, including CSS `url(...)`. Set the threshold to `0` to never inline. The maximum is 512 KB.
- Larger JPEG, PNG and WebP images are optimized when **Settings → Optimize images on publish** is on (default) and PHP has GD: images wider than the max width (default 2000 px) are scaled down, 480/960/1440 px variants are written for `srcset`, and WebP copies are added when GD can encode WebP and they come out smaller (`<img>` is wrapped in `<picture>` with a WebP `<source>`). Studio originals are never changed. GIF, SVG and AVIF, and any image on a server without GD, are copied unchanged.
- Larger images, and files that are not images (PDF, video, fonts), are copied into the published asset folder and referenced by a relative path such as `uploads/2026/ab12.png`.
- Markup normalized so the file can pass [validator.w3.org](https://validator.w3.org/)
- TypeScript compiled to JS; Tailwind utilities generated from the page’s classes
- `sitemap.xml`, `robots.txt` and (when turned on) `llms.txt` are rewritten after every publish. A generated `robots.txt` or `llms.txt` never replaces a file Sneeze did not write

Preview uses the same compiler without minifying, plus selection chrome, and keeps media on authenticated studio URLs so drafts are not written to the public folder. Optional: install `esbuild` and `tailwindcss` on the server PATH (or in `sneeze/node_modules`) for the official compilers.

## Data

SQLite file: `sneeze/data/sneeze.db`. It holds users, pages, blocks, templates, design tokens, global CSS/JS, media metadata, CMS cache, audit log, and settings (publish folder, asset folder, inline threshold, site title). The file is created on first request. `data/config.json` is a bootstrap copy updated whenever settings are saved; after startup the database wins.

To back the studio up, use Settings → Backup & restore rather than copying `sneeze.db` while Sneeze is running.

## Tests

```bash
php tests/run.php
```

The suite covers template rendering and the publish/export step: inline CSS and JS, the image size threshold (including the exact boundary), and separation of larger images and non-image files into the asset folder.

## Security

- Session cookies scoped to `/sneeze/`
- CSRF protection on mutating requests
- Path traversal blocked on published-file writes
- Studio responses are sent `Cache-Control: no-store`, `X-Frame-Options`, `Referrer-Policy`, a `Permissions-Policy`, a Content-Security-Policy that blocks framing, plugins (`object-src`), `<base>` changes and cross-site form posts, and HSTS when served over HTTPS
- `data/`, `lib/`, `views/` blocked via `.htaccess`

## Removing Sneeze

Delete the `sneeze/` folder. Your last published HTML files and the published asset folder remain. Drafts, unpublished media, backups, and the database inside `sneeze/data/` are removed with the folder.

## Apache configuration

If rewrite rules do not work, ensure `AllowOverride All` is set for the directory. The included `.htaccess` routes all requests through `index.php`. If Apache has no `mod_rewrite`, the `.htaccess` no longer fails: the studio switches to `/sneeze/index.php/...` addresses on its own. `lib/`, `views/`, `plugins/`, `tests/` and `data/` carry their own deny rules, so they stay private either way.

**Settings → Server rules** edits the published site's `.htaccess` (redirects, the `404.html` page, clean URLs). Saving checks the file for mistakes that would take the site down and keeps earlier versions under `data/backups/htaccess/`. **Check server** asks the live server whether it reads `.htaccess` and whether the studio's `data/` folder is publicly downloadable. On nginx, Caddy, or behind Traefik, the same screen shows equivalent rules generated from the `.htaccess`.

## nginx snippet

```nginx
location /sneeze/ {
    try_files $uri $uri/ /sneeze/index.php?$query_string;
}
```
