<p align="center">
  <img src="assets/img/logo.png" alt="Sneeze" width="120">
</p>

<h1 align="center">Sneeze</h1>
<p align="center"><b>Build a beautiful website in a visual studio. Publish plain, fast HTML.</b><br>
A drop-in PHP + SQLite studio for static sites: no build step, no framework, no lock-in.</p>

<p align="center">
  <a href="https://gaspware-dev.github.io/sneeze/latest/">Docs</a> ·
  <a href="docs/STUDIO.md">Studio guide</a> ·
  <a href="docs/FEATURES.md">Full feature list</a> ·
  <a href="https://github.com/Gaspware-dev/sneeze/releases">Releases</a>
</p>

---

## Why Sneeze?

Most site builders trade speed and freedom for convenience. Sneeze doesn't. You design and edit in a friendly studio; when you press **Publish**, it writes ordinary, minified, validator-clean HTML files into your site. Visitors never touch PHP, a database or a CMS. Delete Sneeze tomorrow and your site keeps working.

- **Fast by default.** One HTML file per page, inlined CSS and JS, optimized images with `srcset` and WebP. Nothing to wait for.
- **Drop in anywhere.** Copy one folder next to your existing site, open it in the browser, finish a three-step setup. No Composer, no npm, no build pipeline.
- **Yours forever.** Plain HTML out, standard files in. Export themes, back up the whole site, leave whenever you like.
- **Safe for everyone on the team.** Roles, a publish permission, review, two-factor sign-in, audit log and 30-day trash.

## What you get

### A visual studio people enjoy using
Live preview on the left, blocks and inspector on the right. Drag blocks onto the canvas, edit text in place, undo and redo, preview on phone and tablet sizes, and lock sections you don't want touched. **Simple** mode keeps things tidy for non-technical editors; **Pro** adds code, Tailwind and TypeScript when you want them. Shareable preview links let clients review a draft without an account.

### Blocks and brand styling
A rich library of blocks (sections, columns, galleries, tabs, accordions, forms, search and more), with variants and per-block design controls. Set your brand once (colors, fonts, spacing) and it flows through every page as CSS variables. Global sections update many pages at once. Start from **three starter themes** (light, dark, experimental) and a sample site, or import and export your own theme packs.

### Header, footer, SEO and languages
Pick a header and footer layout and fill in plain fields. Every page gets titles, meta descriptions, Open Graph and Twitter tags, canonical URLs, a sitemap, `robots.txt` and optional `llms.txt` with AI crawler controls. Multi-language sites get hreflang, a language switcher and translation linking. Built-in client-side site search needs no server.

### Publishing you can trust
A pre-publish check flags broken links, accessibility errors, missing alt text and SEO gaps. Unchanged pages are skipped, previous files are backed up, and every page keeps revisions you can restore. Schedule pages to go live or expire, set 301 redirects, and edit server rules safely. Optionally **deploy** to GitHub, S3, SFTP/FTP or Netlify after each publish.

### Bring your content
Import Markdown folders, static HTML sites or a WordPress export in bulk, or turn a single existing page into a template and block. A media library with folders, tags, bulk actions, usage tracking and drag-and-drop uploads keeps assets organized.

### Forms and security built in
Contact forms with honeypot, minimum fill time and rate limiting, plus optional Cloudflare Turnstile. CSRF protection, strict security headers and CSP, two-factor sign-in, API tokens, admin-issued password reset links and a clear system health page with an error log.

### Backups and automation
One-click site backups, scheduled backups with copies to S3 or SFTP, and a safety backup before every restore. A full **command line** (`php cli.php`) covers publish, backup, deploy, health, users and cron for scripts and CI.

### Plugins and a marketplace
Extend Sneeze with plugins: studio panels, block types, deploy targets, hooks and routes, with a documented, versioned [Plugin API](https://gaspware-dev.github.io/sneeze/latest/) (currently version 8; plugins for API 1 to 7 keep working). Install from the built-in marketplace or a zip.

- **Tissue** is the CMS plugin: blog posts and collections that still publish as static files.
- **Spark** is the premium AI assist plugin for writing and layout help right in the studio.

## Quick start

Requirements: PHP 8.2+ with `pdo_sqlite`, DOM, JSON and fileinfo; Apache (or nginx, or PHP's built-in server for development). Optional: `zip` for backups, one-click updates and the tests, `gd` for image optimization and thumbnails.

1. Copy the `sneeze/` folder into your site, next to where `index.html` will be published.
2. Open `https://yoursite.example/sneeze/`.
3. Follow the setup wizard: choose the publish folder, the public URL path and asset folder, then create your admin account.
4. Build a page and press **Publish**.

Want to try it first?

```bash
docker compose -f docker/docker-compose.yml up --build
# Studio: http://localhost:8080/sneeze/
```

Details for Docker, Coolify, nginx, cron and updates are in the reference below and in the [docs](https://gaspware-dev.github.io/sneeze/latest/).

## Documentation

- [Plugin API docs](https://gaspware-dev.github.io/sneeze/latest/) (versioned)
- [Studio guide](docs/STUDIO.md)
- [Full feature reference](docs/FEATURES.md)
- [Architecture notes](docs/PLAN.md)

## Versioning

The product version lives in the root `VERSION` file (currently **2.1.5**), formatted `MAJOR.MINOR.PATCH[-alpha.N|-beta.N|-rc.N]`. Tags and the updater show it with a `v` prefix. The Plugin API version is separate (currently 8).

## Tests

```bash
php tests/run.php
```

---

## Reference

### Requirements

- PHP 8.2+ with **PDO SQLite** (`php-sqlite3` / `pdo_sqlite`), DOM, JSON, fileinfo
- Optional: **zip** (`php-zip` / `ZipArchive`) — needed for backups and restore, **Update Sneeze**, plugin zips and running the tests
- Apache (`mod_rewrite` recommended; without it the studio still works at `/sneeze/index.php/...` addresses), nginx equivalent, or PHP built-in server for local dev
- PHP write access to the folder where published HTML should land (and the published asset folder)

### Install steps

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

### Docker (rapid testing)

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

### Local development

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

### Command line

`php cli.php help` lists the commands: `status`, `health`, `publish --all` or `publish <slug>...`, `backup [file]`, `deploy [target-id] [--full]`, `cron`, `users`, `user:add`, `user:password`, `user:reset-link` and `trash:empty`. Passwords are never taken as arguments: give them in the `SNEEZE_PASSWORD` environment variable or with `--password-stdin`, or type them at the hidden prompt. Exit code 0 means done, 1 means the command failed, 2 means the command line was wrong, so scripts and CI can tell.

### Backups

Settings → Backup & rollback → Scheduled backups makes a backup every day or week (run `cron.php` from cron, or the studio does it when someone is using it), keeps the newest N on the server, and can copy each one to an S3 bucket or an SFTP server. Older copies are deleted in both places. Use a private bucket or folder, never the one that serves the site.

### Scheduled publishing

Each page has **Publish at** and **Unpublish at** fields (page settings, your local time). The saved draft goes live, or the live file is removed, once the time has passed. Publishing manually clears a pending publish time.

Something has to trigger the check. Use any of:

- **cron (CLI):** `* * * * * php /path/to/sneeze/cron.php` — prints a JSON summary, exits 1 on errors.
- **URL:** `GET /sneeze/cron/run?token=…` (or `Authorization: Bearer <token>`). The token is in Settings → Scheduled publishing, where it can be regenerated. Use this from a web cron service or a Coolify scheduled task.
- **Fallback:** with no cron at all, scheduled pages are processed (at most once a minute) while anyone is using the studio. Visitors to the published site do not trigger it, so use cron for anything time-critical.

Docker / Coolify: in Coolify add a **Scheduled Task** on the app, frequency `* * * * *`, command `php /var/www/html/sneeze/cron.php` (the container runs as root there; add `su www-data -s /bin/sh -c '…'` if file ownership matters, since published files should stay writable by `www-data`). With plain Docker, use the host crontab: `* * * * * docker exec -u www-data <container> php /var/www/html/sneeze/cron.php`.

### Updating Sneeze

#### From GitHub (one button)

1. Open **Settings → Update Sneeze → From GitHub**.
2. Pick what to get: **Latest stable release** (default), **Latest release, prereleases included**, or **A specific tag** (any git tag, with or without a GitHub release).
3. Press **Check for updates**. If the target is newer than the installed version, **Install vX** becomes active. Nothing installs until you press it.

Sneeze downloads the tag's source zip from `api.github.com` and applies it the same way as an uploaded zip. It needs the PHP `zip` extension plus `curl` (or `allow_url_fopen`), and outbound HTTPS to GitHub. Checks are unauthenticated, so GitHub allows about 60 per hour per server IP. The source repo defaults to `Gaspware-dev/sneeze`; set `update_repo` in `data/config.json` to use a fork. The last channel and tag you used are remembered (`update_channel`, `update_tag`).

#### From a zip

1. On GitHub, open the repo → **Code** → **Download ZIP** (or use a release zip with the same layout).
2. In the studio, open **Settings → Update Sneeze** and upload that zip.
3. Sneeze extracts the package (including GitHub’s nested `owner-repo-sha/` folder), overlays app files, and leaves `sneeze/data/` alone (config, SQLite, uploads, backups).
4. Downgrades are refused when the package `VERSION` is older than the installed version.

Current version is shown in Settings (this release: **v2.1.5**).

### Publish pipeline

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

### Apache configuration

If rewrite rules do not work, ensure `AllowOverride All` is set for the directory. The included `.htaccess` routes all requests through `index.php`. If Apache has no `mod_rewrite`, the `.htaccess` no longer fails: the studio switches to `/sneeze/index.php/...` addresses on its own. `lib/`, `views/`, `plugins/`, `tests/` and `data/` carry their own deny rules, so they stay private either way.

**Settings → Server rules** edits the published site's `.htaccess` (redirects, the `404.html` page, clean URLs). Saving checks the file for mistakes that would take the site down and keeps earlier versions under `data/backups/htaccess/`. **Check server** asks the live server whether it reads `.htaccess` and whether the studio's `data/` folder is publicly downloadable. On nginx, Caddy, or behind Traefik, the same screen shows equivalent rules generated from the `.htaccess`.

### nginx snippet

```nginx
location /sneeze/ {
    try_files $uri $uri/ /sneeze/index.php?$query_string;
}
```

### Security

- Session cookies scoped to `/sneeze/`
- CSRF protection on mutating requests
- Path traversal blocked on published-file writes
- Studio responses are sent `Cache-Control: no-store`, `X-Frame-Options`, `Referrer-Policy`, a `Permissions-Policy`, a Content-Security-Policy that blocks framing, plugins (`object-src`), `<base>` changes and cross-site form posts, and HSTS when served over HTTPS
- `data/`, `lib/`, `views/` blocked via `.htaccess`

### Removing Sneeze

Delete the `sneeze/` folder. Your last published HTML files and the published asset folder remain. Drafts, unpublished media, backups, and the database inside `sneeze/data/` are removed with the folder.
