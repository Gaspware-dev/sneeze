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

Stock blocks that were never edited are upgraded automatically (matched by a hash of their HTML and CSS). Edited blocks are left alone and still render, because the token layer is always present. When a stock block changes again, add the hash of its previous version to `Database::ensureStockBlockUpgrades()`.
