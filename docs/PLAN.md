# Sneeze Rework — Architecture Plan

> **Note (v2.0.0):** Headless CMS posts, sync, and the CMS studio workspace live in the separate **`cms` plugin**, not in core. See [README.md](../README.md) Plugins section.

Sneeze becomes a **drop-in static site studio**: the database is the source of truth. Editors design templates and blocks, write content, and **publish** compiled output as ordinary HTML files. The live site stays a flat-file website with no runtime PHP.

This document is the plan for the `/rework` branch. It replaces the previous “edit existing HTML files on disk” model.

---

## Product shift

| Before | After |
|---|---|
| HTML files on disk are the source of truth | SQLite is the source of truth |
| Open a file, edit sections, save back | Compose a page from **blocks** inside a **template** |
| CSS/JS live only in the site’s files | CSS, JS, and design tokens live in the database |
| Preview injects `<base href>` into existing HTML | Preview compiles the same pipeline as publish |
| No notion of draft vs live | **Save draft** to DB; **Publish** writes one HTML file per page |

Drop-in install is unchanged: copy the `sneeze/` folder next to the site, run setup, point at a writable site root. Published files land there (`index.html`, `about.html`, …). Delete `sneeze/` and the last published HTML remains.

---

## Studio UX

```
┌──────────────────────────────────────────────────────────────────┐
│ Brand   Pages ▾  [Home]     draft · saved    Desktop Tablet Phone │
│         Library  Design  Media  CMS  Users  Settings     Publish │
├────────────────────────────────┬─────────────────────────────────┤
│                                │  Blocks  │  Write  │  Code      │
│                                │─────────────────────────────────│
│      LIVE PREVIEW (iframe)     │  Page outline + block palette   │
│      Click a block to select   │  or field editor / code editors │
│                                │                                 │
└────────────────────────────────┴─────────────────────────────────┘
```

- **Left:** live preview of the compiled page (same compiler as publish, plus selection chrome).
- **Right:** working surface
  - **Blocks** — outline, reorder, add from palette, nested slots (e.g. columns).
  - **Write** — schema-driven fields for the selected block (text, rich text, image, URL, …).
  - **Code** — HTML / CSS / JS for the selected block type, or the page template / page CSS.
- **Library** — create and edit templates and block types (stored in DB); **import an existing HTML file** into a template + HTML block.
- **Design** — tokens (compiled to `:root` CSS variables), TypeScript/Tailwind toolchain (`tailwind.config.ts`), global stylesheets, global scripts.
- **Media** — studio library with multi-file upload, folders, tags, search, metadata, and preview; files stay in Sneeze until publish.
- **CMS** — headless sources fetched **in the admin**, cached in SQLite, never at visitor request time.

---

## Data model

All creative artifacts live in SQLite (`data/sneeze.db`).

- **templates** — full HTML document with `{{slot:content}}`, plus template CSS/JS.
- **block_types** — reusable definitions: JSON field schema, HTML snippet, optional CSS/JS, slots for children.
- **pages** — title, slug, template, SEO, page-level CSS/JS, draft/published. `published_slug` is the slug the live file was written under.
- **page_redirects** — old slugs of renamed pages that hold a redirect page to the page's current address.
- **page_blocks** — instances on a page: type, parent, slot, sort order, JSON field data; optional CMS binding.
- **stylesheets** / **scripts** — global assets concatenated at compile time. Scripts compile as TypeScript.
- **design_tokens** — JSON map flattened to CSS custom properties.
- **toolchain** — TypeScript and Tailwind toggles plus stored `tailwind.config.ts` (theme colors also come from design tokens).
- **page_revisions** — HTML snapshot on each publish, plus the draft (page settings and block tree) that produced it, so a rollback restores the editor too. Revisions from before schema v10 hold HTML only. `label` names a version and `pinned` keeps it out of the 30-version limit (added by column check on connect).
- **draft_checkpoints** — draft snapshots saved server-side before a page save overwrites the draft (automatic, at most one a minute, newest 25 kept), by hand, and before a rollback or checkpoint restore. Skipped when the draft equals the live version or the newest checkpoint.
- **cms_sources** / **cms_entries** — adapter config + cached payloads (includes built-in posts source).
- **cms_posts** — Markdown posts with SEO fields; sync into `cms_entries` when published.
- Existing **users**, **media**, **audit_log**, **login_attempts**.
- **settings** — site root, public URL base, asset folder, backup retention, site title, and the image-inline byte threshold. SQLite is authoritative after startup. `data/config.json` is only a bootstrap mirror written on save.

Filesystem: published HTML lands in the site root. Binary media is uploaded into **`sneeze/data/uploads`** (studio-only). On publish, images at or under `inline_image_max_bytes` (default 8 KB, `0` disables) are embedded as base64 data URIs. Larger images and other media are copied into the configurable site **asset folder** (`uploads/` by default) and referenced by a relative path. Metadata stays in SQLite.

---

## Compile → single HTML file

On preview and on publish, `Compiler` builds one document:

1. Resolve the page’s template and block tree (nested by `parent_id` + `slot`).
2. Render each block: interpolate fields into the type’s HTML; replace `{{slot:name}}` with children.
3. Concatenate CSS in order: design tokens → global stylesheets → template CSS → CSS of used block types → page CSS.
4. Concatenate JS in order: global head scripts → global footer scripts → template JS → JS of used block types → page JS.
5. **TypeScript:** compile concatenated JS (`esbuild` when present, otherwise a built-in type stripper).
6. **Tailwind:** scan the rendered HTML (and `@apply` in CSS) and emit used utilities. Theme colors/fonts come from design tokens and `tailwind.config.ts`. Uses the Tailwind CLI when installed; otherwise a built-in engine.
7. Inject **one** minified `<style>` at the end of `<head>` (render-blocking CSS is correct for inlined critical styles; unused block-type CSS is omitted).
8. Inject **one** minified `<script>` immediately before `</body>`. Inline scripts cannot use `defer`/`async` (invalid without `src`), so they never go in `<head>` — including scripts marked “head”, which still run first in the footer bundle.
9. Normalize markup for [the W3C HTML checker](https://validator.w3.org/): strip empty `class`/`id`/`style`, ensure `alt` on images, require `<!DOCTYPE html>`, drop empty style/script tags.
10. Rewrite media references. Images at or under the configured byte threshold become `data:` URIs (including CSS `url()`). Larger images and non-images are copied into the asset folder and referenced with a path relative to the HTML file.
11. **Publish** writes `{slug}.html` (`index` → `index.html`) into the configured site root, atomically, with a backup of the previous file. If the slug changed since the last publish, the old file becomes a `noindex` redirect page to the new address, or is removed when the editor chooses that. Redirects follow later renames, and a page that publishes to an old address takes it over.

Preview skips minification so the iframe stays readable; published files are minified.

Template language (intentionally small, no Composer):

- `{{path.to.value}}` escaped text
- `{{{html}}}` raw HTML (rich text)
- `{{#if key}}…{{/if}}` / `{{#unless key}}` / `{{#each key}}`
- `{{slot:name}}` child blocks

Header and footer context also has `pages` (every page that is not archived) and `nav` (the site menu from **Settings → Navigation**). Each `nav` item has `title` (the label override, or the page title), `url`, `current`, `active` (current page or one of its subitems), `has_children`, and `children` (one level of subitems with the same keys). With navigation set to "Show all pages automatically", `nav` lists the same pages as `pages`. Navigation changes reach the live site on the next publish. Every item also has `section` (true for a one-page section link) and `anchor`. A **group** item (`group` true, `type` "group") is a label with no link: its `url` is empty, `has_children` is true and `children` holds its pages, links, section links or the sections placeholder. Custom templates that loop over `nav` should check `group` and render a heading instead of a link; the built-in header and footer presets do.

**One-page sites.** On the home page, a top-level block can be set to **Show in menu** (block Settings → Site menu, with an optional menu label and the existing anchor ID; without an anchor one is made from the label, or `section-<id>`). In **Settings → Navigation**, "One-page site" makes the menu those sections, or a custom menu can include them with "Add home page sections". Section links are `#anchor` on the home page and `index.html#anchor` from other pages. Pages with section links get smooth scrolling (not with reduced motion), a header scroll offset, `is-active` and `aria-current="location"` on the section in view, and the mobile menu closes after a tap. Use unique labels or set an anchor ID by hand, because two blocks with the same label would share an anchor.

**Menu groups and social icons.** In **Settings → Navigation** (custom mode), "Add group" adds a heading with no link; use → to move pages, links or the home page sections into it (one level, and a group with no visible child is left out of the menu). In the header preset a group is a `<button aria-expanded>`: click or tap toggles its dropdown, Escape or a click outside closes it, hover still opens it on desktop, and on small screens it is an accordion in the mobile menu. The section scroll-spy marks the group of the section in view. In the footer menu a group is a heading above its children. **Design → Header & footer → Social icons** takes up to eight profiles (Facebook, Instagram, YouTube, LinkedIn, X, TikTok; https addresses only) for the header (right of the menu) and the footer, as inline SVG links with an `aria-label` each. Stored as `social: [{network, url}]` in the header and footer layout; empty by default, so nothing changes for existing sites. The Plugin API stays at version 6: nav items gain `group` and the chrome layout gains `social`, both additive, and plugins for API 1–5 keep working.

**One-page extras.** Design → Header & footer → One-page extras holds switches, all off by default, and a switch that is off loads no script or CSS: sticky header that shrinks after the first section (preset header only), back-to-top button, scroll progress bar, dot navigation (the menu's same-page sections, hidden on phones), alternating section colors, a reveal animation (fade, slide up or zoom) for the menu sections, a copy-link button on every menu section, and a page title and sharing details that follow the section in view (set by script, so crawlers that do not run scripts see the page's own). Motion is skipped for visitors who ask for reduced motion, and none of it runs in the Studio preview. Per block: Design → Section background (image, looping video or gradient, dark overlay, light text; video stays paused with reduced motion), and Settings → Share & search (copy-link button, section title and description), Schedule (show from / until, hides the section and its menu link; the date is checked in the browser too, so no republish is needed) and Scroll animation (now with zoom). The **Contact section** block (name, email, phone, address plus a form) posts to the same form inbox as the Form block. Publish check lists duplicate anchors on a page, and sitemap.xml gets a comment listing each page's section anchors. New sites can start from a one-page template (landing page, portfolio, event, restaurant) on the last step of setup. The Plugin API stays at version 6: the chrome layout gains an optional `onepage` object and block settings gain keys, all additive.

**Site texts, share details and fonts.** Settings → Site texts holds the words the published site says on its own (form messages, "Back to top", "Link copied", "Copy link to this section", the menu button and menu labels, the dialog close label). Pick English or Norwegian Bokmål, then override any single text; an empty box keeps the language's text. Values are read at publish, so publish all pages after changing them. The Studio stays English. Share details: pages gain a **Social image description** (`pages.og_image_alt`, added by a column check on connect) written as `og:image:alt` and `twitter:image:alt`, and every page now gets `og:site_name` (the site title), `og:locale` (from the page language, such as `nb_NO`) and `og:image:width` / `og:image:height` (read from the library file). Design → Brand → Your own fonts: upload `.woff2` files, set family, weight and style, and pick the headings and body family. Publish writes an `@font-face` rule per file (`font-display: swap`), preloads up to two upright files per chosen role, and puts the family first in the `font.display` and `font.body` tokens (the stored tokens are unchanged). API: `GET/PUT /api/site-texts` and `GET/PUT /api/design/fonts` (admin only). The Plugin API stays at version 6: the page payload gains `og_image_alt` and `compileDocument` accepts `page.og_image_alt`, both additive. Forms and script texts that sit in templates saved before this release keep their English wording until the template is reset, because the form template now reads `{{{f_texts}}}`, `{{f_noscript}}` and `{{f_trap_label}}`.

**Form pop-up and hero extras.** The Form and Contact section blocks have a **Show as** choice: on the page (default) or pop-up. A pop-up renders the trigger button (label from "Open button label") and a native `<dialog>`: the browser traps focus, Escape closes it, a click outside or the × closes it, and the page behind does not scroll. Without script the button is a link to the dialog's anchor (`#sz-form-<form name>`) and a `:target` rule shows it, so the form still works. Any URL field can be `sz:form` (the first form on the page) or `sz:form:<form name>`: Button and Buttons blocks, the Hero, menu links and the header button. Publish turns them into anchor links with a `data-sz-form` attribute, so a page without that form falls back to `#sz-form-contact`. One-page extras gains a **Floating contact button** (label, and the form name; empty means the first form on the page). It is off while the label is empty, adds the button only on pages that have a form, and loads the dialog script only when a page needs it. The Studio preview always shows the form inline. The **Hero** block gains optional **Eyebrow** and **Note** lines and two more buttons, each with an optional icon (Facebook, mail, phone, arrow); the first button gets an icon too. Empty fields leave the hero markup as before. Stock Form, Contact and Hero blocks that were never edited are upgraded on connect; edited ones keep their markup and can copy the new template. The Plugin API stays at version 6: new block fields and variants, the `sz:form` link scheme, and two optional `onepage` keys (`contact_button`, `contact_form`), all additive.

**Site details, structured data and discovery files.** Settings → Site details stores the owner's legal name, email, phone, organization number, address and social profiles once (`site_details` in `config.json`; `GET/PUT /api/site-details`, admin only). They are template tokens, `{{site.legal_name}}`, `{{site.email}}`, `{{site.phone}}`, `{{site.phone_link}}`, `{{site.org_number}}`, `{{site.address}}` (one line), `{{site.address_street}}`, `{{site.address_postal_code}}`, `{{site.address_city}}`, `{{site.address_country}}`, `{{site.url}}` and `{{#each site.social}}` (label, url). The same tokens work in the text of any block field when a page is published (rich text and HTML fields get the value escaped; the studio preview keeps the token as typed), and in a block's own HTML. The Contact section shows them when its own email, phone and address are empty. The **Privacy notice** block (`privacy`) writes a starting privacy policy in English or Norwegian Bokmål (it follows Site texts unless the block's Language is set) from Site details and from the fields of every Form and Contact block on the site, with optional retention and extra text; it is a starting point, not legal advice. Structured data (`StructuredData`) writes schema.org JSON-LD into the head of every published page: WebSite and Organization on the home page (from the site title and Site details), a FAQPage for any page with Accordion items (also `{{#each page.faq}}` with question and answer), and whatever is typed into the page's **Structured data (JSON-LD)** setting (`pages.schema_json`, added by a column check on connect; one object or a list, each with an `@type`; name, description, url and image are filled from the page when left out, and the studio has examples such as SoftwareApplication with an Offer). A type the template already wrote is not repeated, and the studio preview has none. WebSite, Organization and FAQ can each be switched off in Settings → Search engines & AI (all on by default). Discovery files (`DiscoveryFiles`), each off by default and switched on in the same place: a Markdown copy of every published page next to it (`about.html` → `about.md`, with `<link rel="alternate" type="text/markdown">`; `HtmlToMarkdown` keeps the main content and leaves out menus, header, footer, forms and scripts), `llms-full.txt` (summary, contact details and the full text of every page), `humans.txt` (from Site details, linked with `rel="author"`) and a `rel="describedby"` link to `llms.txt` (or `llms-full.txt`) in every head. Pages marked noindex and the 404 page are left out; Sneeze only replaces and removes files it wrote itself, the files go with the deploy and remove themselves when switched off. Plugin API stays at 6; additive: the `structured.data` filter (the JSON-LD objects of a page, before they are written), page payloads gain `schema_json`, and `compile.context` gets `site.*` details, `page.faq` and `page.schema_json`.

The sitewide header and footer are edited in **Design → Header & footer**. Each is either a layout preset or custom HTML. A preset (header: classic, centered, with button, minimal; footer: simple, columns, centered) is rendered by `ChromeLayouts` into the same kind of template, using `{{#each nav}}` for the menu, and its scoped CSS (`sz-hd`, `sz-ft`, `sz-nav` classes) and mobile menu script are added only to pages that show it. Settings live in `site_chrome.layout_json`. Footer text can use `{{site.title}}` and `{{site.year}}`. "Start from the selected layout" copies a preset into the HTML editor as a starting point.

---

## Headless CMS (cached)

The built-in CMS described in this section now lives in the cms plugin.

Visitors never talk to a CMS. Content lands in SQLite (`cms_entries`), then binds into blocks or publishes as static files.

**Built-in posts:** Editors write Markdown posts in the CMS workspace (title, excerpt, featured image, author, categories/tags, SEO). Saving a published post syncs into the built-in `builtin_posts` source. **Publish posts** writes `posts/{slug}.html`, `posts/index.html`, `feed.xml`, and `sitemap.xml` with Open Graph, Twitter cards, and JSON-LD `BlogPosting`.

**Remote sources:** Admins configure an HTTP JSON source and click **Sync**:

1. Adapter fetches remote JSON (HTTP JSON in this phase).
2. Entries are stored in `cms_entries` (cache).
3. Page blocks bind `cms_source_id` + `cms_entry_key` in the Write tab; on sync, mapped fields overwrite that block’s `data_json`.
4. `cms_entry` / `cms_list` system blocks render single entries or filtered lists at compile time.
5. The page is still a **draft** until someone publishes.

Later adapters (Contentful, Sanity, WordPress REST) implement the same `CmsAdapter` contract. Mapping stays in Sneeze so the compile pipeline never changes.

## Preview editing

- Blocks are drag-and-drop reorderable in the preview iframe (including palette → dropzone).
- Text/textarea/richtext fields are contentEditable inline; edits post back to the studio draft.

---

## Security (unchanged principles)

- Session cookie scoped to `/sneeze/`
- CSRF on mutating requests
- Path traversal blocked when writing published files / uploads
- `data/`, `lib/`, `views/` not web-accessible
- Login lockout
- Editors can work on pages; admins own templates, block types, design, CMS, users, settings

---

## Phases

**This branch (foundation)**

- Schema, seed starter site, compiler, publisher
- Split studio with live preview
- Block / template library in DB
- Design tokens + global CSS/JS
- Import an existing HTML file into a template + HTML block
- Studio vs published media folders (draft uploads stay in `sneeze/data/uploads` until publish)
- HTTP JSON CMS sync + cache
- Setup writes to a **writable** folder (HTML files optional; they are generated)
- Revision browser / rollback, restoring the draft along with the live HTML
- Form block: posts to a Sneeze endpoint (stored, listed in the Forms workspace, optional email) or an external URL such as Formspree; honeypot, minimum fill time, rate limit, optional Turnstile/hCaptcha/reCAPTCHA, plugin filter `forms.spam_check`
- Version history: name and pin versions, compare two versions (preview side by side, HTML/block/settings diff), draft checkpoints, site-wide rollback to a point in time (Settings → Site rollback)

**Next**

- More remote CMS adapters (Contentful, Sanity, WordPress REST)

**Later**

- Multi-language, collaborative presence
- Scheduled publish for CMS posts (pages: done)

---

**Cards, callout, section width and logo tab.** The **Cards** block takes **Card** child blocks (icon or emoji, title, text, optional link and label), in 2, 3 or 4 columns, or as "Rows" for event lists; the grid collapses to fewer columns on small screens. The **Callout** block has an icon, title and text in a tone (info, highlight, price). Design → Width (narrow or wide) narrows or widens a block's content through the `--width-wrap` variable. The header layout **Logo tab** puts the logo in a box that overhangs the bar into the first section. The Plugin API stays at version 6: two new core block types, one new header layout (`logotab`) and one new `_design` key (`width`), all additive.

## Non-goals

- No PHP on the public site at request time
- No Node build required to run Sneeze (vanilla JS; Quill and CodeMirror are vendored in assets/vendor/)
- No replacing the host web server; Sneeze only writes files
