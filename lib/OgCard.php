<?php

declare(strict_types=1);

/**
 * Share cards. A page with no sharing image of its own gets a 1200×630 picture made at publish time from its
 * title, the site name and the brand colours (the design tokens), written to og/<slug>.png on the site and used
 * as the og:image. Visitors only ever load a plain PNG. Needs GD with FreeType; without it nothing is made and
 * the page simply has no sharing image, as before. Switched on in Settings → Site files.
 *
 * The fonts in assets/fonts/og are static Bold instances of Source Sans 3 and Playfair Display (SIL OFL).
 */
final class OgCard
{
    public const W = 1200;
    public const H = 630;

    public static function enabled(): bool
    {
        return (bool) Config::get(ConfigKeys::OG_CARDS, true);
    }

    public static function supported(): bool
    {
        return ImageOptimizer::support()['gd'] && function_exists('imagettftext') && !empty((gd_info())['FreeType Support']);
    }

    /** Where a page's card lives under the site root. */
    public static function relativePath(string $slug): string
    {
        $slug = trim($slug, '/');
        $slug = $slug === '' ? 'index' : $slug;
        return 'og/' . (preg_replace('/[^a-z0-9._-]+/i', '-', $slug) ?? 'page') . '.png';
    }

    /** The card's address for og:image, or '' when this page has no card on the site. */
    public static function url(string $slug, string $origin): string
    {
        if (!self::enabled() || $origin === '') {
            return '';
        }
        $rel = self::relativePath($slug);
        $root = (string) Config::get(ConfigKeys::SITE_ROOT, '');
        if ($root === '' || !is_file(rtrim($root, '/') . '/' . $rel)) {
            return '';
        }
        return $origin . rtrim(Config::siteWebBase(), '/') . '/' . $rel;
    }

    /**
     * Make (or refresh) the card for a page unless it has an image of its own. Removing the file when the
     * page gains an image or the feature is switched off is left to the page's next publish.
     *
     * @param array<string, mixed> $page
     */
    public static function ensure(Publisher $publisher, array $page): void
    {
        $slug = (string) ($page['slug'] ?? '');
        $rel = self::relativePath($slug);
        if (!self::enabled() || !self::supported() || trim((string) ($page['og_image'] ?? '')) !== '') {
            $publisher->removeSiteFile($rel);
            return;
        }
        try {
            $title = trim((string) ($page['og_title'] ?? '')) !== '' ? (string) $page['og_title'] : (string) ($page['title'] ?? '');
            $png = self::render($title, (string) Config::get(ConfigKeys::SITE_TITLE, ''));
            $publisher->writeSiteFile($rel, $png);
        } catch (Throwable $e) {
            error_log('Sneeze share card skipped: ' . $e->getMessage());
        }
    }

    public static function render(string $title, string $siteName): string
    {
        $tokens = DesignRepository::tokens()['color'] ?? [];
        $pick = static fn(string $key, string $fallback): string => preg_match('/^#[0-9a-f]{3}([0-9a-f]{3})?$/i', (string) ($tokens[$key] ?? '')) === 1 ? (string) $tokens[$key] : $fallback;
        $bg = $pick('navy', '#2a2438');
        $accent = $pick('brand', '#d04c4c');
        $text = self::isLight($bg) ? '#1a1620' : '#ffffff';
        $dir = dirname(__DIR__) . '/assets/fonts/og/';
        $layers = [
            ['rect' => [0, 0, 28, self::H], 'color' => $accent],
            ['text' => $title !== '' ? $title : $siteName, 'font_path' => $dir . 'PlayfairDisplay-Bold.ttf', 'size' => 84, 'shrink' => true, 'max_lines' => 4,
                'box' => [96, 90, 1008, 360], 'valign' => 'middle', 'color' => $text, 'line_height' => 1.3],
        ];
        if ($siteName !== '' && $siteName !== $title) {
            $layers[] = ['rect' => [96, 486, 72, 6], 'color' => $accent];
            $layers[] = ['text' => $siteName, 'font_path' => $dir . 'SourceSans3-Bold.ttf', 'size' => 38, 'shrink' => true, 'max_lines' => 1,
                'box' => [96, 512, 1008, 60], 'color' => $text, 'valign' => 'top'];
        }
        return ImageComposer::render(['w' => self::W, 'h' => self::H, 'background' => $bg, 'layers' => $layers]);
    }

    private static function isLight(string $hex): bool
    {
        [$r, $g, $b] = MediaRenditions::color($hex);
        return (0.2126 * $r + 0.7152 * $g + 0.0722 * $b) / 255 > 0.6;
    }
}
