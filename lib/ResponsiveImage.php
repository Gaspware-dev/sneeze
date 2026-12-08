<?php

declare(strict_types=1);

/**
 * Static picture markup for a library image (API 7, PluginApi::responsiveImage()): renditions at several widths as
 * srcset, plus WebP sources where the server can write them. The files are ordinary files in the published media
 * folder, so the result works without the studio.
 */
final class ResponsiveImage
{
    public const DEFAULT_WIDTHS = [480, 960, 1600];

    /**
     * @param array<string, mixed> $spec widths (list of ints), sizes, alt, class, loading (lazy|eager), webp (bool,
     *        default true), from (the page slug the markup goes on, so paths are relative), width and height (the
     *        attributes of the img; default from the original), create (default true; false is the read-only form
     *        for compile code: it uses only renditions that already exist and falls back to the original file)
     */
    public static function html(int $mediaId, array $spec = []): string
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$mediaId]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new PluginException('Media not found');
        }
        $natural = (int) ($row['width'] ?? 0);
        $naturalH = (int) ($row['height'] ?? 0);
        $widths = [];
        foreach (is_array($spec['widths'] ?? null) ? $spec['widths'] : self::DEFAULT_WIDTHS as $w) {
            $w = (int) $w;
            if ($w >= 16 && $w <= 4096) {
                $widths[$w] = $w;
            }
        }
        if ($widths === []) {
            throw new PluginException('widths needs at least one width between 16 and 4096');
        }
        sort($widths);
        // Never ask for more pixels than the original has; keep one entry for the largest that fits.
        if ($natural > 0) {
            $fit = array_filter($widths, static fn (int $w): bool => $w <= $natural);
            $widths = $fit !== [] ? array_values($fit) : [$natural];
        }
        $from = (string) ($spec['from'] ?? '');
        $create = ($spec['create'] ?? true) !== false;
        $make = static function (string $format) use ($row, $widths, $from, $create): array {
            $out = [];
            foreach ($widths as $w) {
                $r = MediaRenditions::make($row, ['w' => $w, 'format' => $format, 'from' => $from, 'create' => $create]);
                if ($r === null) {
                    continue;
                }
                $out[] = ['url' => (string) ($r['relative'] ?? $r['path']), 'width' => $r['width'], 'mime' => $r['mime']];
            }
            return $out;
        };
        $mime = strtolower((string) $row['mime']);
        $base = $make($mime === 'image/webp' ? 'webp' : ($mime === 'image/png' || $mime === 'image/gif' ? 'png' : 'jpg'));
        if ($base === []) {
            // Read-only form and no rendition yet: the original file, without srcset.
            $original = MediaStore::publicPath(MediaStore::storageKey((string) $row['path']));
            if ($from !== '') {
                $original = Publisher::relativeUrlTo(Compiler::outputPath($from), $original);
            }
            $base = [['url' => $original, 'width' => $natural, 'mime' => $mime, 'original' => true]];
        }
        $srcset = static fn (array $list): string => implode(', ', array_map(static fn (array $i): string => $i['url'] . ' ' . $i['width'] . 'w', $list));
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $sizes = trim((string) ($spec['sizes'] ?? '100vw'));
        $html = '<picture>';
        $webp = ($spec['webp'] ?? true) && $mime !== 'image/webp' && ImageOptimizer::support()['webp'] && !isset($base[0]['original']) ? $make('webp') : [];
        if ($webp !== []) {
            $html .= '<source type="image/webp" srcset="' . $e($srcset($webp)) . '" sizes="' . $e($sizes) . '">';
        }
        $largest = $base[count($base) - 1];
        $alt = array_key_exists('alt', $spec) ? (string) $spec['alt'] : (string) ($row['alt'] ?? '');
        $w = (int) ($spec['width'] ?? $largest['width']);
        $h = (int) ($spec['height'] ?? ($natural > 0 && $naturalH > 0 ? (int) round($w * $naturalH / $natural) : 0));
        $original = isset($base[0]['original']);
        $html .= '<img src="' . $e($largest['url']) . '"' . ($original ? '' : ' srcset="' . $e($srcset($base)) . '" sizes="' . $e($sizes) . '"')
            . ' alt="' . $e($alt) . '"'
            . ($w > 0 ? ' width="' . $w . '"' : '') . ($h > 0 ? ' height="' . $h . '"' : '')
            . ' loading="' . (($spec['loading'] ?? 'lazy') === 'eager' ? 'eager' : 'lazy') . '" decoding="async"'
            . (($spec['class'] ?? '') !== '' ? ' class="' . $e((string) $spec['class']) . '"' : '') . '>';
        return $html . '</picture>';
    }
}
