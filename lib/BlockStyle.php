<?php

declare(strict_types=1);

/**
 * The shared styling layer every block builds on.
 *
 * Block CSS never uses a raw colour. It reads `--sz-*` tokens, and each token falls back to the
 * site's design tokens (`--color-brand`, `--radius-md`, ...) and then to a built-in default. A theme,
 * a stylesheet or custom CSS restyles every block by overriding a token on :root (or on one
 * block through its `szb-*` scope or its own `--sz-<block>-*` hooks).
 *
 * Emitted once per page, after the design tokens and before stylesheets, and only when the
 * page has at least one block.
 */
final class BlockStyle
{
    /**
     * Hook names a block may expose as Studio controls (schema.hooks[].type): color, length.
     * Anything else is dropped.
     */
    public const HOOK_TYPES = ['color', 'length'];

    /** Style hooks the stock blocks expose (Studio Design tab, themes, custom CSS). @return array<string, list<array<string, string>>> */
    public static function stockHooks(): array
    {
        $c = static fn(string $n, string $l): array => ['name' => $n, 'label' => $l, 'type' => 'color'];
        $l = static fn(string $n, string $l): array => ['name' => $n, 'label' => $l, 'type' => 'length'];
        return [
            'button' => [$c('--sz-btn-bg', 'Button colour'), $c('--sz-btn-fg', 'Button text'), $l('--sz-btn-radius', 'Corner radius')],
            'group' => [$l('--sz-group-gap', 'Gap')],
            'section-heading' => [$c('--sz-eyebrow-color', 'Eyebrow colour')],
            'code' => [$c('--sz-code-bg', 'Background'), $c('--sz-code-fg', 'Text')],
            'cover' => [$c('--sz-cover-overlay', 'Overlay colour')],
            'gallery' => [$l('--sz-gallery-gap', 'Gap')],
            'cards' => [$l('--sz-cards-gap', 'Gap')],
            'card' => [$c('--sz-card-bg', 'Background'), $c('--sz-card-border', 'Border'), $c('--sz-card-fg', 'Text'), $l('--sz-card-radius', 'Corner radius'), $l('--sz-card-pad', 'Padding')],
            'callout' => [$c('--sz-callout-accent', 'Accent'), $c('--sz-callout-bg', 'Background')],
            'hero' => [$c('--sz-hero-bg', 'Background'), $c('--sz-hero-fg', 'Text'), $c('--sz-hero-tint', 'Image tint')],
            'cta' => [$c('--sz-cta-bg', 'Background'), $c('--sz-cta-fg', 'Text')],
            'quote' => [$c('--sz-quote-fg', 'Quote colour')],
        ] + ContentBlocks::hooks();
    }

    /**
     * Attach the stock style hooks to block definitions that have none.
     *
     * @param list<array<string, mixed>> $types
     * @return list<array<string, mixed>>
     */
    public static function withHooks(array $types): array
    {
        $map = self::stockHooks();
        foreach ($types as $i => $type) {
            if (isset($map[$type['slug']]) && empty($type['schema']['hooks'])) {
                $types[$i]['schema']['hooks'] = $map[$type['slug']];
            }
        }
        return $types;
    }

    public static function tokensCss(): string
    {
        return <<<'CSS'
:root{
--sz-brand:var(--color-brand,#d04c4c);
--sz-brand-dark:var(--color-brand-dark,var(--sz-brand));
--sz-on-brand:#fff;
--sz-accent:var(--color-navy,#2a2438);
--sz-on-accent:#fff;
--sz-gold:var(--color-gold,#c9a227);
--sz-surface:var(--color-white,#fff);
--sz-surface-alt:var(--color-cream,#faf7f5);
--sz-text:var(--color-text,#2c2438);
--sz-muted:var(--color-muted,#5c5468);
--sz-border:var(--color-border,#e8ddd9);
--sz-tint:color-mix(in srgb,currentColor 12%,transparent);
--sz-overlay:rgba(0,0,0,.5);
--sz-overlay-light:rgba(255,255,255,.6);
--sz-scrim:rgba(0,0,0,.85);
--sz-success:#1b6e2d;
--sz-danger:#b00020;
--sz-radius:var(--radius-md,8px);
--sz-radius-sm:calc(var(--sz-radius) / 2);
--sz-radius-pill:999px;
--sz-shadow:0 4px 24px rgba(0,0,0,.08);
--sz-shadow-lg:0 8px 30px rgba(0,0,0,.3);
--sz-gap:1.5rem;
--sz-gap-s:.75rem;
--sz-gap-l:2.5rem;
--sz-pad-y:1rem;
--sz-wrap:var(--width-wrap,72rem);
--sz-font-display:var(--font-display,inherit);
--sz-font-mono:ui-monospace,SFMono-Regular,Menlo,Consolas,monospace;
--sz-focus:var(--sz-brand);
}
CSS;
    }

    /** Layout rules shared by all blocks. */
    public static function baseCss(): string
    {
        return <<<'CSS'
.wrap :where(a,button,summary,[tabindex]):focus-visible{outline:2px solid var(--sz-focus);outline-offset:2px}
.sz-group>.wrap,.sz-group>.sz-b{width:100%;max-width:100%;margin-inline:0;align-self:stretch}
.sz-group.v-layout-row>.wrap,.sz-group.v-layout-grid>.wrap{width:auto}
.sz-visually-hidden{position:absolute!important;width:1px;height:1px;margin:-1px;padding:0;overflow:hidden;clip:rect(0 0 0 0);white-space:nowrap;border:0}
CSS;
    }

    /**
     * Clean a schema's `hooks` list: [{name: '--sz-btn-bg', label, type, default?}].
     *
     * @return list<array<string, string>>
     */
    public static function cleanHooks(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $h) {
            if (!is_array($h)) {
                continue;
            }
            $name = (string) ($h['name'] ?? '');
            $type = (string) ($h['type'] ?? 'color');
            if (!preg_match('/^--sz-[a-z0-9-]{1,40}$/', $name) || !in_array($type, self::HOOK_TYPES, true)) {
                continue;
            }
            $out[] = ['name' => $name, 'label' => mb_substr(trim((string) ($h['label'] ?? $name)), 0, 60), 'type' => $type];
        }
        return $out;
    }

    /** A hook value that is safe inside a CSS declaration: colour, token reference or length. */
    public static function cleanHookValue(string $type, mixed $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if ($type === 'color') {
            if (preg_match('/^#[0-9a-f]{3,8}$/i', $v) || preg_match('/^rgba?\(\s*[\d.\s,%\/]+\)$/i', $v)) {
                return $v;
            }
            if (preg_match('/^token:([a-z0-9_-]{1,40})$/i', $v, $m)) {
                return 'var(--color-' . $m[1] . ')';
            }
            return null;
        }
        return preg_match('/^\d{1,4}(\.\d{1,3})?(px|rem|em|%|vw|vh)?$/', $v) ? $v : null;
    }
}
