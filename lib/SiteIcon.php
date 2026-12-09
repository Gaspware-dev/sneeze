<?php

declare(strict_types=1);

/**
 * The site icon. One square-ish image from the media library becomes everything a browser, phone or
 * "add to home screen" asks for: favicon.ico, favicon-32.png, apple-touch-icon.png, icon-192.png,
 * icon-512.png and site.webmanifest, plus the matching tags in every page head. The files are written on
 * every publish (and when the setting is saved) and removed again when the icon is cleared. Sneeze only
 * replaces or removes files it wrote itself (see SiteFiles::writeManaged()).
 *
 * Stored in config.json: site_icon_media_id (int), site_theme_color (#rrggbb or ''), site_short_name.
 */
final class SiteIcon
{
    public const MANIFEST = 'site.webmanifest';

    /** file => pixel size */
    public const FILES = [
        'favicon-32.png' => 32,
        'apple-touch-icon.png' => 180,
        'icon-192.png' => 192,
        'icon-512.png' => 512,
    ];

    /** @return array{media_id: int, theme_color: string, short_name: string} */
    public static function stored(): array
    {
        $color = strtolower(trim((string) Config::get(ConfigKeys::SITE_THEME_COLOR, '')));
        return [
            'media_id' => max(0, (int) Config::get(ConfigKeys::SITE_ICON_MEDIA_ID, 0)),
            'theme_color' => preg_match('/^#[0-9a-f]{6}$/', $color) === 1 ? $color : '',
            'short_name' => mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) Config::get(ConfigKeys::SITE_SHORT_NAME, ''))), 0, 30),
        ];
    }

    public static function enabled(): bool
    {
        return self::stored()['media_id'] > 0 && self::source() !== null;
    }

    /** Every file path this feature may publish, for the deploy list. @return list<string> */
    public static function paths(): array
    {
        return array_merge(['favicon.ico', self::MANIFEST], array_keys(self::FILES));
    }

    /** Path of the stored source image, or null when it is missing or not a PNG/JPEG/WebP/GIF. */
    private static function source(): ?string
    {
        $id = self::stored()['media_id'];
        if ($id < 1) {
            return null;
        }
        $stmt = Database::pdo()->prepare('SELECT path, mime FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || !in_array((string) $row['mime'], ['image/png', 'image/jpeg', 'image/webp', 'image/gif'], true)) {
            return null;
        }
        $full = MediaStore::draftAbs((string) $row['path']);
        return is_file($full) ? $full : null;
    }

    /**
     * Head tags for a published page. Nothing in the studio preview or while no icon is set.
     *
     * @return list<string>
     */
    public static function headTags(bool $preview): array
    {
        if ($preview) {
            return [];
        }
        $s = self::stored();
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $url = static fn (string $path): string => Compiler::absoluteUrl($path);
        $tags = [];
        if (self::enabled()) {
            $tags[] = '<link rel="icon" href="' . $esc($url('favicon.ico')) . '" sizes="32x32">';
            $tags[] = '<link rel="icon" type="image/png" href="' . $esc($url('favicon-32.png')) . '" sizes="32x32">';
            $tags[] = '<link rel="apple-touch-icon" href="' . $esc($url('apple-touch-icon.png')) . '">';
            $tags[] = '<link rel="manifest" href="' . $esc($url(self::MANIFEST)) . '">';
        }
        if ($s['theme_color'] !== '') {
            $tags[] = '<meta name="theme-color" content="' . $esc($s['theme_color']) . '">';
        }
        return $tags;
    }

    /** The web app manifest as JSON. */
    public static function manifest(): string
    {
        $s = self::stored();
        $title = trim((string) Config::get(ConfigKeys::SITE_TITLE, '')) ?: 'Website';
        $manifest = [
            'name' => $title,
            'short_name' => $s['short_name'] !== '' ? $s['short_name'] : mb_substr($title, 0, 12),
            'start_url' => Compiler::absoluteUrl('/'),
            'scope' => Compiler::absoluteUrl('/'),
            'display' => 'browser',
            'icons' => [
                ['src' => Compiler::absoluteUrl('icon-192.png'), 'sizes' => '192x192', 'type' => 'image/png', 'purpose' => 'any'],
                ['src' => Compiler::absoluteUrl('icon-512.png'), 'sizes' => '512x512', 'type' => 'image/png', 'purpose' => 'any'],
            ],
        ];
        if ($s['theme_color'] !== '') {
            $manifest['theme_color'] = $s['theme_color'];
            $manifest['background_color'] = '#ffffff';
        }
        return json_encode($manifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) . "\n";
    }

    /** Resize the source to a centered square of $size pixels, keeping transparency. */
    public static function render(string $sourcePath, int $size): ?string
    {
        if (!function_exists('imagecreatefromstring')) {
            return null;
        }
        $data = @file_get_contents($sourcePath);
        $src = $data === false ? false : @imagecreatefromstring($data);
        if (!$src instanceof \GdImage) {
            return null;
        }
        $w = imagesx($src);
        $h = imagesy($src);
        $side = min($w, $h);
        $dst = imagecreatetruecolor($size, $size);
        imagealphablending($dst, false);
        imagesavealpha($dst, true);
        imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
        imagecopyresampled($dst, $src, 0, 0, intdiv($w - $side, 2), intdiv($h - $side, 2), $size, $size, $side, $side);
        ob_start();
        imagepng($dst);
        return (string) ob_get_clean();
    }

    /** favicon.ico holding one 32x32 PNG (supported by every current browser). */
    public static function ico(string $png32): string
    {
        return pack('vvv', 0, 1, 1) . pack('CCCCvvVV', 32, 32, 0, 0, 1, 32, strlen($png32), 22) . $png32;
    }

    /**
     * Write or remove the files to match the settings.
     *
     * @return array<string, string> what happened, per file
     */
    public static function write(Publisher $publisher): array
    {
        $report = [];
        $source = self::enabled() ? self::source() : null;
        $png32 = null;
        foreach (self::FILES as $file => $size) {
            $png = $source !== null ? self::render($source, $size) : null;
            if ($file === 'favicon-32.png') {
                $png32 = $png;
            }
            $report[$file] = $png !== null
                ? SiteFiles::writeManaged($publisher, $file, $png, false)
                : SiteFiles::removeGenerated($publisher, $file);
        }
        $report['favicon.ico'] = $png32 !== null
            ? SiteFiles::writeManaged($publisher, 'favicon.ico', self::ico($png32), false)
            : SiteFiles::removeGenerated($publisher, 'favicon.ico');
        $report[self::MANIFEST] = $png32 !== null
            ? SiteFiles::writeManaged($publisher, self::MANIFEST, self::manifest(), false)
            : SiteFiles::removeGenerated($publisher, self::MANIFEST);
        return $report;
    }

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        $images = [];
        foreach (Database::pdo()->query("SELECT id, filename FROM media WHERE mime IN ('image/png','image/jpeg','image/webp','image/gif') ORDER BY filename LIMIT 500")->fetchAll() as $row) {
            $images[] = ['id' => (int) $row['id'], 'name' => (string) $row['filename']];
        }
        return self::stored() + ['images' => $images, 'active' => self::enabled()];
    }

    /** @param array<string, mixed> $body */
    public static function save(array $body): void
    {
        $id = max(0, (int) ($body['media_id'] ?? 0));
        if ($id > 0) {
            $stmt = Database::pdo()->prepare("SELECT 1 FROM media WHERE id = ? AND mime IN ('image/png','image/jpeg','image/webp','image/gif')");
            $stmt->execute([$id]);
            if (!$stmt->fetchColumn()) {
                Response::error('Choose a PNG, JPEG, WebP or GIF image from the media library');
            }
        }
        $color = strtolower(trim((string) ($body['theme_color'] ?? '')));
        if ($color !== '' && preg_match('/^#[0-9a-f]{6}$/', $color) !== 1) {
            Response::error('The browser colour must look like #1a73e8');
        }
        Config::set(ConfigKeys::SITE_ICON_MEDIA_ID, $id);
        Config::set(ConfigKeys::SITE_THEME_COLOR, $color);
        Config::set(ConfigKeys::SITE_SHORT_NAME, mb_substr(trim((string) ($body['short_name'] ?? '')), 0, 30));
        Config::save();
    }
}
