<?php

declare(strict_types=1);

/**
 * Page-speed findings for the publish check. Advisory, never blocking: one line per kind of problem per page,
 * from the compiled HTML alone (no network, no browser).
 *
 * - Page weight: the HTML (with inlined CSS, JS and base64 images) over the budget, 400 KB by default
 *   (config.json "speed_budget_kb", 50 to 5000).
 * - Large inlined images: a base64 image over 100 KB should be a library file instead.
 * - Render-blocking scripts: <script src> in the head without defer, async or type=module.
 * - Render-blocking styles: more than two external stylesheets.
 * - Images without width and height: the page jumps while they load.
 * - Many images without lazy loading: all but the first two should load on scroll.
 * - Very large pages: more than 2500 elements.
 */
final class SpeedBudget
{
    public const DEFAULT_KB = 400;

    public static function budgetKb(): int
    {
        $kb = (int) Config::get(ConfigKeys::SPEED_BUDGET_KB, self::DEFAULT_KB);
        return $kb >= 50 && $kb <= 5000 ? $kb : self::DEFAULT_KB;
    }

    /** @return list<string> */
    public static function check(string $html): array
    {
        $out = [];
        $kb = (int) round(strlen($html) / 1024);
        if ($kb > self::budgetKb()) {
            $out[] = 'The page is ' . $kb . ' KB of HTML, over the ' . self::budgetKb() . ' KB budget. Large inlined images, scripts or styles are the usual cause.';
        }
        $big = 0;
        if (preg_match_all('#<img\b[^>]*\bsrc=["\']data:image/[^"\']*#i', $html, $inline)) {
            foreach ($inline[0] as $tag) {
                $big += strlen($tag) > 140000 ? 1 : 0;
            }
        }
        if ($big > 0) {
            $out[] = $big . ' image' . ($big === 1 ? ' is' : 's are') . ' inlined as base64 and over 100 KB. Lower the inline limit in Settings → Publishing so large images load as separate files.';
        }
        $head = preg_match('#<head\b.*?</head>#is', $html, $h) === 1 ? $h[0] : '';
        $blocking = 0;
        if (preg_match_all('#<script\b[^>]*\bsrc=["\'][^"\']+["\'][^>]*>#i', $head, $scripts)) {
            foreach ($scripts[0] as $tag) {
                if (preg_match('/\b(defer|async)\b|type=["\']module["\']/i', $tag) !== 1) {
                    $blocking++;
                }
            }
        }
        if ($blocking > 0) {
            $out[] = $blocking . ' script' . ($blocking === 1 ? ' in the head blocks' : 's in the head block') . ' rendering. Add defer or move ' . ($blocking === 1 ? 'it' : 'them') . ' to the end of the page.';
        }
        $styles = preg_match_all('#<link\b[^>]*\brel=["\']stylesheet["\'][^>]*\bhref=["\']https?:#i', $html);
        if ($styles > 2) {
            $out[] = $styles . ' external stylesheets block rendering. Self-host or merge them.';
        }
        $images = preg_match_all('#<img\b[^>]*>#i', $html, $imgs) ? $imgs[0] : [];
        $noSize = 0;
        $noLazy = 0;
        foreach ($images as $i => $tag) {
            if (preg_match('/\bwidth=/i', $tag) !== 1 || preg_match('/\bheight=/i', $tag) !== 1) {
                $noSize++;
            }
            if ($i >= 2 && preg_match('/\bloading=["\']lazy["\']/i', $tag) !== 1) {
                $noLazy++;
            }
        }
        if ($noSize > 0) {
            $out[] = $noSize . ' image' . ($noSize === 1 ? ' has' : 's have') . ' no width and height, so the page jumps while ' . ($noSize === 1 ? 'it loads' : 'they load') . '.';
        }
        if ($noLazy > 2) {
            $out[] = $noLazy . ' images below the first two do not load lazily (loading="lazy").';
        }
        $elements = preg_match_all('#<[a-z][a-z0-9-]*[\s>/]#i', $html);
        if ($elements > 2500) {
            $out[] = 'The page has ' . $elements . ' elements. Pages over 2500 are slow on phones.';
        }
        return $out;
    }
}
