# Studio guide

## Simple and Pro

The switch in the top bar changes how much the Studio shows. The layout is the same in both modes.

| | Simple | Pro |
| --- | --- | --- |
| Left drawer | Sections, flat page outline, brand colors and font pairs | Adds primitives (Columns, Spacer, HTML), the full layer tree and every design token |
| Canvas | Block toolbar, variants, "+ Add section", click an image to swap it | Adds breadcrumb bar, padding (red) and margin (amber) drag handles on the selected block, column guides |
| Inspector | Content, Design presets, Settings (anchor, visibility, animation) | Adds custom background and per-breakpoint padding, CSS classes and `data-*`/`aria-*` attributes, header and footer overrides, Code tab |

Admins start in Pro and editors in Simple. Each person's last choice is remembered. Settings has "Allow editors to use Pro mode"; turned off, editors never see the switch. Plugins can read `document.body.dataset.mode` and listen with `sneeze.studio.on("mode", fn)`.

## Selecting and adding blocks in the preview

- **Hover** outlines only the innermost block under the cursor and labels it with its type. Hovering a row in the outline highlights that block on the canvas.
- **Click** selects the innermost block (including blocks nested in Columns, Group, Tabs and so on). To reach the container: use **↰ parent** on the block toolbar, press **Esc**, or click a name in the breadcrumb under the canvas (shown in Simple and Pro).
- **+ Add block** appears in every empty slot and between nested blocks (hover the gap). It opens the block picker, which also opens from the outline's **+ Add block** per slot. The picker has search, only offers what fits the slot, and adds directly when a slot takes one type (Buttons → Button, Gallery → Image, Accordion → Accordion item, Tabs → Tab). A block type can declare this itself with `schema.slot_types: { "slot": ["slug", ...] }`.
- **Simple mode** offers Columns, Buttons, Separator and Spacer from the drawer's *Layout & primitives*, in addition to every section/content/media block. Pro also lists Group and HTML.
- Stock blocks that were never edited are upgraded on connect (new Columns/Spacer/Button/Media & text variants, Cover and Spacer without an empty height); edited ones are left alone.

## Dashboard, Pages list and first-run tour

- **Dashboard** (`/dashboard`): page counts, **Recently edited** (latest eight pages), and **Waiting for review** (all pending reviews for admins, your own requests for editors). With review turned off the second card lists unpublished drafts. Data comes from `GET /api/dashboard`.
- **Pages** (`/all-pages`): every page in one list. Search matches title, address and folder; the filter shows Active, Published, Drafts, Archived or All. Select pages for **Publish**, **Archive**, **Restore** or **Move to folder**. Pages that cannot take the action (home page, archived, needs approval) are skipped and named in the notice. `POST /api/pages/bulk` takes `{ "action": "publish|archive|restore|move", "ids": [...], "folder": "..." }` (200 ids at most) and answers `{ done, skipped }`.
- **Folders** are a Studio-only label in `pages.folder` (one level, 60 characters). They never change a page's URL. Page rows from `GET /api/pages` and the plugin `pages()` call carry an additive `folder` string; `PUT /api/pages/{id}` accepts `folder`.
- **First-run tour:** a short, dismissible walkthrough shows once per person per browser. **Take the tour** on the dashboard starts it again.

## Device preview

**Desktop**, **Tablet** (768px) and **Phone** (390px) in the canvas toolbar resize the preview. Tablet and Phone keep their real width even when the canvas pane is narrower; the frame is scaled down to fit, so the page's media queries match a device. The readout beside the buttons shows the width and which image crop applies: small up to 640px, medium up to 1024px (the focal-crop breakpoints), otherwise the full image. The choice is remembered per browser, padding handles in Pro mode edit the active breakpoint, and plugins can listen with `sneeze.studio.on("device", fn)` (`"desktop"`, `"tablet"` or `"phone"`).

## Copy and paste blocks

Select a block and press Ctrl/Cmd+C (or **Copy** on its toolbar), then Ctrl/Cmd+V on any page, including in another browser tab. Ctrl/Cmd+X cuts. The block (with everything inside it) goes to the clipboard as text, so it also works between browsers; paste puts it after the selected block, or at the end of the page when nothing is selected. **Paste block** in the canvas toolbar does the same from a button. Blocks whose type does not exist on the site are skipped, and a global section can only be pasted if it exists here and the page is not itself a global section.

## Drop files to upload

Drop an image on the canvas to upload it to Media and use it: the image under the cursor, or the first image field of the block under it, is replaced. Dropping on a block without an image only uploads. Image fields in the inspector accept a dropped file too, and files dropped anywhere else in the Studio are uploaded to Media instead of being opened by the browser.

## Global sections

A global section is a block (with anything inside it) that you edit once and show on many pages.

- **Make one:** select a block, open Content, expand **Make global**, name it. The block on the page becomes a reference to the new section.
- **Place it elsewhere:** the left drawer's Sections tab lists them under **Global sections**. Click a name to add it after the selected section.
- **Edit it:** choose **Edit global section** in the inspector (or **Edit** in the drawer or on the canvas toolbar). The canvas then shows the section on its own, inside the template, with a banner that says how many pages use it. Rename it in the banner.
- **Go live:** pages pick up the new version the next time they are published. **Update N pages** (also the Publish button while editing a section) saves it and republishes every published page that uses it in one go.
- **Detach:** a reference's inspector has **Detach**, which swaps it for a normal editable copy on that page only.
- **Delete:** admins can delete a section from its banner, but only when no page uses it.

On a page, a global section previews as one block with a purple label; its contents are edited in the section, not in place. Sections cannot contain other sections. Plugins read them with `globalSections()` and `globalSection($id)` (`site.read`) or `GET /api/globals`. A section is stored as a hidden page with `kind = 'global'`, so it is left out of `pages()`, the sitemap and Publish all.

## Variants

A block type can offer layout or style variants in its schema:

```json
{
  "fields": [],
  "slots": [],
  "variants": [
    { "name": "style", "label": "Style", "options": [
      { "value": "light", "label": "Light" },
      { "value": "dark", "label": "Dark" }
    ] }
  ]
}
```

The choice is stored in `data._variants`. The first option is the default. Templates get `{{variant_class}}` (for example `v-style-dark`) and `{{variant_style}}`; style them in the block type's CSS. The stock Hero uses `class="hero {{variant_class}}"`.

## Block Design and Settings

`data._design` holds presets (`bg`: surface, brand, dark; `space`: compact, spacious; `align`: left, center; `width`: narrow, wide, absent = normal, which sets `--width-wrap` for the block) and an optional `custom` object (background color, top and bottom padding for desktop, tablet and mobile). `data._settings` holds `anchor`, `hide_mobile`, `hide_desktop`, `anim` (fade, slide), `class`, `attrs` and `locked`. Both are cleaned by `lib/BlockOptions.php`. A block with any of them (other than `locked`) is wrapped in one `div` on publish, and the page gets a small preset stylesheet.

`data._design.style` is simple styling open to everyone (Simple and Pro): `text` color, `border` (`width` 1 to 12 px, `style` solid/dashed/dotted, `color`), `radius` (px), `shadow` (soft, strong) and `size` (small, large, xlarge). Colors are `#hex`, `rgb()`/`rgba()` or `token:name`, which resolves to `var(--color-name)` so the block follows the brand when it changes. `data._design.fields` colors single text fields of a block (for example Title and Subtitle) with the same color values; the field's output is wrapped in an element with an inline `color`, and only for fields a template prints as content, not inside an attribute. Pro mode still has custom CSS, JS, classes and attributes.

The Brand drawer and Design, Colors & fonts show each color token with a plain name, a note on where it is used, and a live preview; hovering a color highlights the parts of the preview it drives. Names live in `assets/js/brand-info.js`.

## Locked sections

Adding or moving a block into a locked section asks "Unlock section layout to customize?". Stock sections that have slots start locked; any block can be locked or unlocked under Settings → Layout lock. In Pro the prompt has "Don't ask again".

## Undo and shortcuts

Undo and Redo cover structure, text, presets and page fields for the open page (40 steps; typing counts as one step per pause). The Versions button opens the published-version history to revert.

| Key | Action |
| --- | --- |
| Ctrl/Cmd+Z, Ctrl/Cmd+Shift+Z or Y | Undo, redo |
| Ctrl/Cmd+S | Save draft |
| Ctrl/Cmd+D | Duplicate the selected block |
| Ctrl/Cmd+C, X, V | Copy, cut and paste the selected block |
| Alt+Up / Alt+Down | Move the selected block |
| Delete | Remove the selected block (undoable) |
| Alt+M | Switch Simple and Pro |
| `[` / `]` | Show or hide the sections panel / the inspector |
| `\` | Hide or show both panels (focus on the canvas) |

Shortcuts leave text fields alone, except Ctrl/Cmd+S.

## Panels

The canvas toolbar has **Sections** and **Inspector** buttons that close and open the two side panels, so the preview can use the full width. Each choice is remembered per browser. On screens up to 1100px wide the panels start closed and slide over the canvas; Esc or a click outside closes them. The command palette has the same actions plus "Focus on the canvas".

## Section previews

Section cards (left drawer and "+ Add section") show a scaled, lazy-loaded render of the section with sample text, served by `GET /api/block-types/{id}/sample`. The icon shows until it loads.

## Two-factor login and API tokens

Open **Security** in the header.

**Two-factor login.** Enter your password, add the shown key to an authenticator app (TOTP, 6 digits), then confirm with a code. You get 10 one-time recovery codes, shown once and stored hashed. Sign-in then asks for a code after the password; a recovery code works instead of an app code. The secret is encrypted at rest with `data/deploy.key`, so a copy of `sneeze.db` alone does not carry it. An admin who is locked out can be helped from Users → **Reset 2FA** (not available for your own account; turn it off from Security).

**API tokens.** Create a token with a name, scopes and an optional expiry. It is shown once; only a SHA-256 hash is stored. Send it as `Authorization: Bearer snz_…` to any `/api/` route (no CSRF header needed).

| Scope | Allows |
|-------|--------|
| `read` | GET requests |
| `write` | Changes (includes `read`) |
| `publish` | Publish a page, a global section, or all; deploy runs |
| `admin` | Plugins, server rules, forms, deploy and site settings, backups (download and restore), the schedule token and the activity log. The owner must be an admin |

Tokens never reach account endpoints: password, two-factor, token management and users need a browser session. An admin password reset revokes that user's tokens, and deleting a user removes theirs.

## Collaboration

- **Comments** (left drawer, Comments tab): comment on the whole page or on the selected block, reply, resolve and reopen. Clicking a block tag selects that block. A comment outlives its block and is marked "removed".
- **Review before publishing** (Settings → General): with it on, an editor's Publish needs an admin's approval. Editors use Request review; admins Approve or Send back with a note. An approval only counts for the draft it was given on, so any later change needs a new one. Admins publish without review. Scheduled publishing waits for approval too.
- **Presence**: the studio pings the page every 15 seconds. A banner says who else has the page open, and warns when someone else saved it after you opened it (Reload page).
- API: `GET/POST /api/pages/{id}/comments`, `PUT/DELETE /api/comments/{id}`, `POST /api/comments/{id}/resolve`, `GET/POST /api/pages/{id}/review`, `GET /api/reviews` (admin), `POST/DELETE /api/pages/{id}/presence`. Plugins get the `comment.created`, `comment.resolved`, `review.requested` and `review.decided` hooks plus `comments()`, `review()`, `editors()` and `addComment()` (Plugin API stays at version 5).

## Command palette, shortcuts and dark mode

- **Command palette:** `Ctrl/Cmd+K` (or the Search button) opens a fuzzy search over pages, panels and settings routes, and actions (new page, save, publish, switch mode, change theme, log out). Entries respect what the signed-in user can see. Plugins add entries with `sneeze.studio.registerCommand({ id, label, hint, keywords, shortcut, run })`.
- **Shortcut sheet:** `?` (outside text fields) opens the list of keyboard shortcuts, including `shortcut` text declared by plugin commands.
- **Dark mode:** the Theme button cycles Auto (follow the system), Light and Dark; the choice is kept in `localStorage` (`sneeze.studio.appearance`). Colors come from the tokens in `assets/css/tokens.css`; `assets/css/dark.css` overrides them under `html[data-theme="dark"]`. The page preview stays light because it shows the published site.

## Saving, undo and notifications

- **Save indicator** (top bar): "Unsaved changes", "Saving…", "Saved just now" and "Save failed. Click to retry". Drafts save a moment after you stop typing, when the tab is hidden, and when the connection comes back. Closing the tab with unsaved or in-flight edits asks first.
- **Undo toasts**: archiving a page shows an Undo that restores it as a draft. Deleting a page hides it at once and removes it on the server when the toast closes (about 10 seconds, or when you close the tab or start another delete). Undo within that time brings it back untouched.
- **Notifications** (bell in the top bar): comments and replies, review requests and decisions, failed publishes (including scheduled ones), failed deploys, failed background jobs and notices from plugins (`PluginApi::notify()`). Each person has their own read and dismissed state. Notices are kept for 90 days.

## Forms, webhooks and personal data

- **Forms → Form settings** (admins): the hidden trap field (honeypot), the rate limit and the minimum fill time are on by default and each can be switched off. Cloudflare Turnstile (or hCaptcha, reCAPTCHA) is optional; paste the secret key there and the site key in the Form block.
- **Submissions** list the email status (sent or failed) when a notification address is set. **Download CSV** exports every submission of the chosen form; cells that start with `=`, `+`, `-` or `@` get a leading apostrophe so spreadsheets don't run them.
- **Settings → Webhooks** (admins): up to 10 https addresses, each subscribed to `publish`, `form.submitted`, `page.saved` and `page.deleted`. Every request carries `X-Sneeze-Event` and `X-Sneeze-Signature: t=<unix time>,v1=<hex>`, where `v1` is HMAC-SHA256 of `<t>.<raw body>` with the webhook's secret (shown once when created; "New secret" replaces it). Reject a `t` older than a few minutes. Private addresses are refused. A webhook that fails 10 times in a row switches itself off; turning it on again resets the count.
- **Settings → Personal data**: look up a person by email or username, export their form submissions and user accounts as JSON, or erase them. Your own account and the last admin are kept. The activity log keeps its security records.
- **Cookie consent block**: a banner with equal Accept and Reject buttons; the choice is kept in `localStorage` (`sneeze-consent`). Put analytics or embeds in `<script type="text/plain" data-sneeze-consent src="…">`: they only run after Accept. A link to `#cookie-settings` reopens the banner. The page fires `sneeze:consent` and sets `data-consent` on `<html>`. Scripts can ask `window.sneeze.consent.has("marketing")` (categories: necessary, preferences, statistics, marketing, embed; only `necessary` is true before Accept); it is undefined on pages without a banner (see the Plugin API notes). Published pages need no `/sneeze/` folder.


## Button tiers

Each screen has at most one **primary** (filled) button for its main action. **Secondary** (outlined, `btn--ghost`) is for the other important actions. **Quiet** buttons (top bar, workspace and panel headers, folder rows, bulk bar) show no border until hovered, and rarely used actions live under a "More" or "Actions" menu (`details.row-menu`).
