# Changelog

## Unreleased

### Security hardening
- Uploaded SVGs are sanitized (scripts, event handlers, foreignObject, external references, DOCTYPE); the published copy of older SVGs is cleaned on publish.
- Plugin `importMediaFromUrl()` fetches only public addresses on ports 80/443 and re-checks every redirect.
- **Updates must be signed.** The GitHub updater installs only `sneeze-<tag>.zip` release assets with a valid Ed25519 `.sig` (`ReleaseSignature::PUBLIC_KEY`; see docs/RELEASING.md). Marketplace plugins install only when `registry.json` lists the SHA-256 of that exact version (`versions`).
- New `trusted_proxies` setting: `X-Forwarded-For` is believed only from listed proxies, so lockouts and form limits work behind a CDN. Logins also wait after 10 failures for one username, from any address.
- The form captcha secret is stored encrypted. SFTP deploy targets need a host key fingerprint (SHA-256, or MD5 for old servers).

### Plugin API 9 (slider plugins)
- `sneeze.studio.pickMedia({multiple, max})` chooses several library items at once.
- `registerBlockType()` `assets.lazy` ships extra JS/CSS files that are deployed but not linked; `assetUrl()` gives their URL.
- Plugin routes can send downloads with `download()`, `downloadFile()` and `tempFile()`.
- `mediaFile()` gives the path of a library item's original, published or not and with no 5 MB limit; `downloadFile()` also sends it and never deletes it.

## 2.1.5

### Internals and extendability
- Declarative route table (`php cli.php routes`); numbered schema migrations; compiler split into stage classes (byte-identical output).
- Plugin API 8: capability facades, `starterTheme()`, `pageKinds()` and `deployTargets()`; v1 to v7 stay compatible.
- `ConfigKeys` schema, `Db` helper, test suite split with `--only` and `--online`, PHPStan level 5 in CI.

### Behaviour changes
- Wrong method on a known API path returns 405 instead of 404.
- `Plugins::reboot()` and `reset()` clear plugin deploy targets.

## 2.1.0

### One-page sites and content blocks
- One-page starters (including an association starter), home page section menu, section backgrounds and widths, scheduling and a contact section.
- New landing blocks: stats, testimonials, steps, logos, pricing, map, events, before/after, newsletter, countdown, "On this page", section heading, code, cards, callout and Contact link with opening hours.
- Overhauled blocks with shared `--sz` tokens, style hooks, more variants and accessibility improvements.
- Announcement bar, light/dark switch, gallery lightbox, print styles, menu groups, dropdown buttons and social icons.

### Forms
- Multi-step forms, conditional fields, form pop-up, `sz:form` links and a floating contact button.

### SEO, privacy and speed
- Site details, structured data, discovery files, share cards, image sitemap and site icon.
- Privacy check, privacy summary on the dashboard and a site-wide consent banner switch.
- Speed settings, page-speed findings, optional smaller HTML and shared CSS/JS files.
- Google Fonts download, uploaded fonts and a font usage report.
- Security headers, maintenance mode, archive redirects and more embed providers.

### Studio
- Calmer layout across top bar, rail, dashboard, settings and palette.
- Bulk unpublish, duplicate and template actions; outbound link check.
- Accessibility findings can be clicked to locate them.
- Language choice in setup.

### Plugins
- Plugin API 8: plugin registries (starter themes, plus lists of registered page kinds and deploy targets), methods gated on the declared API version, the PluginApi calls split into per-capability facades with every existing method kept, compatibility fixtures for API 1 to 7 and a written deprecation policy (docs/PLUGIN-API-POLICY.md).
- Plugin API 7: generated pages, block types in code, forms, scheduler hooks, taxonomies, menu destinations, page-check findings and a rich text provider hook.
- Quill and CodeMirror are now served locally instead of from a CDN.

### Fixes
- Contact form "Network error" behind a proxy.
- Publish failing before the link check opened.
- Preview and inspector staying in sync after saving new blocks.
- Windows: admin addresses and login cookie when Sneeze is installed at the web root.
- Windows: restoring a site backup after a Publish all in the same process.
- Windows: nginx configuration now uses forward slashes in `root`.
