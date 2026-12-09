# Styling blocks

Every stock block is built on one shared layer, so a theme, a stylesheet or a few lines of custom CSS restyle all blocks at once.

## Design tokens (`--sz-*`)

Emitted once per page (only when the page has blocks), after the site's design tokens and before stylesheets. Each token falls back to the matching site token (`--color-brand`, `--radius-md`, ...) and then to a built-in default. Override them on `:root` in a stylesheet:

| Token | Meaning |
| --- | --- |
| `--sz-brand`, `--sz-brand-dark`, `--sz-on-brand` | Primary colour and the text colour on top of it |
| `--sz-accent`, `--sz-on-accent` | Dark/secondary colour and its text colour |
| `--sz-surface`, `--sz-surface-alt` | Card/page surfaces |
| `--sz-text`, `--sz-muted`, `--sz-border` | Text, secondary text, lines |
| `--sz-overlay`, `--sz-overlay-light`, `--sz-scrim` | Image overlays and lightbox backdrop |
| `--sz-success`, `--sz-danger` | Form status colours |
| `--sz-radius`, `--sz-radius-sm`, `--sz-radius-pill`, `--sz-shadow`, `--sz-shadow-lg` | Shape and depth |
| `--sz-gap`, `--sz-gap-s`, `--sz-gap-l`, `--sz-wrap` | Spacing and page width |
| `--sz-font-display`, `--sz-font-mono` | Fonts |
| `--sz-focus` | Focus ring colour |

Block CSS contains no raw colours; a test enforces it.

## Naming

- Block root: `sz-<block>` (older blocks also keep their original class, e.g. `hero`, `quote`, `cta`, so custom CSS keeps working).
- Parts: `sz-<block>__<part>`.
- Variants chosen in the inspector: `v-<group>-<value>` on the root.
- Each block's CSS/JS is loaded only on pages that use the block.

## Style hooks

A block declares hooks in `schema.hooks`: `[{"name": "--sz-card-bg", "label": "Background", "type": "color|length"}]`. Studio shows them in the Design tab under "Block style"; the value is stored in `data._design.vars` and published as a scoped rule on that block. In CSS, set the same property on the block or a parent to style it everywhere:

```css
.sz-card { --sz-card-radius: 24px; }
```

Stock hooks: `button` (`--sz-btn-bg`, `--sz-btn-fg`, `--sz-btn-radius`), `group`, `section-heading`, `code`, `cover`, `gallery`, `cards`, `card`, `callout`, `hero`, `cta`, `quote`. Custom blocks can declare their own (names must start with `--sz-`).

## Upgrades

Stock blocks that were never edited are upgraded automatically (matched by a hash of their HTML and CSS). Edited blocks are left alone and still render, because the token layer is always present. When a stock block changes again, add the hash of its previous version to `Migrations::syncStockBlockUpgrades()`.

## Landing blocks (v2.1.0)

Stats, Testimonials, Steps, Logo strip, Pricing plans, Map and hours, and Events follow the same tokens and style hooks. Everything is static: visitors load plain HTML, CSS and a little optional JavaScript, never PHP.

- **Stats**: a number like `1,200+` or `98%` counts up when it scrolls into view (not for visitors who ask for reduced motion; the final value is always in the HTML).
- **Events**: past events are marked at publish time and again in the browser, so a site that is not republished still hides them (or dims them, per the block's setting). Upcoming events also publish as `Event` structured data.
- **Map and hours**: the map loads from OpenStreetMap only after the visitor clicks "Show map", with a privacy notice. Without coordinates the block shows the address and a link.
- **Logo strip**: scrolling mode clones the row in the browser and stays still for reduced motion.

Site-wide, in Design → Header & footer:

- **Announcement bar**: one line above the header with an optional link and last day. Past its last day it is removed at publish time and in the browser. Visitors can dismiss it.
- **Light/dark switch**: a small button. `data-theme` is set on `<html>` before the page paints and remembered in the browser. A theme sets the dark colours with `--sz-dark-bg`, `--sz-dark-surface`, `--sz-dark-surface-alt`, `--sz-dark-text`, `--sz-dark-muted` and `--sz-dark-border`.

Already available and unchanged: FAQ structured data from Accordion items, the back-to-top button and the scroll progress bar.

## On this page and Countdown

- **On this page**: lists the page's H2–H4 headings (pick the depth) as plain links. The list is written into the HTML when the page is compiled, headings without an id get one, and a small script only highlights the section in view. Placed in the flow or sticky beside the text.
- **Countdown**: counts down to a date and time in the site's time zone, then shows a message. Without JavaScript the date is shown as text.

## Share cards and the privacy summary

- Pages without a sharing image get a 1200×630 PNG (`og/<slug>.png`) made at publish time from the page title, site name and the `navy` and `brand` design colours, and used as `og:image`. Needs GD with FreeType. Switch off in Settings → Site files.
- The dashboard shows an advisory privacy summary for admins. Each publish scans the published page and stores the facts in `data/privacy-status.json`; the dashboard evaluates them against the current country and language settings without compiling anything. Pages not published since the check started are counted as not covered yet.

## Before and after, Newsletter signup, gallery lightbox

- **Before and after**: two images with a slider (a native range input, so keyboard and touch work). Without JavaScript it shows the starting split.
- **Newsletter signup**: a plain HTML form that posts straight to your newsletter service (Mailchimp, Buttondown and similar). Paste the form address, the email field name the service expects and any hidden fields it gives you (`name=value`, one per line). Only `https://` addresses are accepted; with no address the block publishes nothing. No script, no tracking. The privacy check sees it as a form that collects an email address, so mention the service in your privacy notice.
- **Gallery lightbox**: captions, a counter, previous/next buttons, arrow keys and swipe. Image alt text names the dialog.

## Print, fonts report, removing pages, background video

- **Print**: every page gets a print stylesheet (no header, footer, banners or floating buttons; link addresses after links; no breaks inside cards, tables and figures). A button or link set to `sz:print` opens the print dialog (Save as PDF). Switch off in Settings → Site files.
- **Font usage** (Design → Your own fonts → Check which files pages use): estimates which uploaded font files the pages use, from the weights in the compiled CSS plus 400, and 700 where there are headings or bold text, and from italic use. Unused files are listed with their size. It is an estimate: check the site before deleting a file.
- **Archiving a page**: if other pages link to it, Studio lists them and offers a 301 redirect for the old address (home page by default) before archiving. Pages nobody links to are archived as before. Renaming a page already redirects the old address.
- **Background videos** play only while on screen, stay still for reduced motion, and on Save-Data or a very slow connection show the poster image instead of loading the video.
