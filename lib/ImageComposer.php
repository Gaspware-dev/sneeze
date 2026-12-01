<?php

declare(strict_types=1);

/**
 * Draws a picture from layers (images, rectangles, text) and returns PNG bytes. Plugins use it for
 * Open Graph cards and covers. It writes nothing: the plugin stores the bytes with importMediaBytes() or
 * writeSiteFile(), so the result is an ordinary file on the published site.
 */
final class ImageComposer
{
    private const MAX_SIDE = 4096;

    private const MAX_PIXELS = 16_000_000;

    private const MAX_LAYERS = 20;

    /**
     * @param array<string, mixed> $spec w, h, background, layers
     */
    public static function render(array $spec): string
    {
        if (!ImageOptimizer::support()['gd']) {
            throw new PluginException('renderImage needs the GD extension');
        }
        $w = (int) ($spec['w'] ?? 0);
        $h = (int) ($spec['h'] ?? 0);
        if ($w < 1 || $h < 1 || $w > self::MAX_SIDE || $h > self::MAX_SIDE || $w * $h > self::MAX_PIXELS) {
            throw new PluginException('renderImage needs w and h between 1 and ' . self::MAX_SIDE . ' (at most 16 million pixels)');
        }
        if (!ImageOptimizer::fitsInMemory($w, $h)) {
            throw new PluginException('The image is too large for the memory limit');
        }
        $layers = $spec['layers'] ?? [];
        if (!is_array($layers) || count($layers) > self::MAX_LAYERS) {
            throw new PluginException('renderImage takes at most ' . self::MAX_LAYERS . ' layers');
        }

        $canvas = imagecreatetruecolor($w, $h);
        imagesavealpha($canvas, true);
        imagealphablending($canvas, false);
        [$r, $g, $b, $a] = MediaRenditions::color((string) ($spec['background'] ?? '#ffffff'));
        imagefill($canvas, 0, 0, imagecolorallocatealpha($canvas, $r, $g, $b, $a));
        imagealphablending($canvas, true);

        try {
            foreach (array_values($layers) as $i => $layer) {
                if (!is_array($layer)) {
                    throw new PluginException('Layer ' . $i . ' must be an array');
                }
                if (isset($layer['image'])) {
                    self::imageLayer($canvas, $layer, $w, $h);
                } elseif (isset($layer['rect'])) {
                    self::rectLayer($canvas, $layer);
                } elseif (isset($layer['text'])) {
                    self::textLayer($canvas, $layer, $w, $h);
                } else {
                    throw new PluginException('Layer ' . $i . ' needs image, rect or text');
                }
            }
            ob_start();
            imagepng($canvas, null, 6);
            return (string) ob_get_clean();
        } finally {
            imagedestroy($canvas);
        }
    }

    /** @param array<string, mixed> $layer */
    private static function imageLayer(\GdImage $canvas, array $layer, int $cw, int $ch): void
    {
        $id = (int) $layer['image'];
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new PluginException('Media ' . $id . ' not found');
        }
        $path = MediaStore::draftAbs(MediaStore::storageKey((string) $row['path']));
        $mime = (string) $row['mime'];
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true) || !is_file($path)) {
            throw new PluginException('Media ' . $id . ' is not an image GD can read');
        }
        $info = @getimagesize($path);
        if ($info === false || !ImageOptimizer::fitsInMemory((int) $info[0], (int) $info[1])) {
            throw new PluginException('Media ' . $id . ' is too large to draw');
        }
        $src = @imagecreatefromstring((string) file_get_contents($path));
        if (!$src) {
            throw new PluginException('Media ' . $id . ' could not be read');
        }
        if (!imageistruecolor($src)) {
            imagepalettetotruecolor($src);
        }
        if ($mime === 'image/jpeg') {
            $src = ImageOptimizer::applyOrientation($src, ImageOptimizer::jpegOrientation($path));
        }
        $x = (int) ($layer['x'] ?? 0);
        $y = (int) ($layer['y'] ?? 0);
        $w = max(1, (int) ($layer['w'] ?? $cw));
        $h = max(1, (int) ($layer['h'] ?? $ch));
        $sw = imagesx($src);
        $sh = imagesy($src);
        $fit = (string) ($layer['fit'] ?? 'cover');
        $opacity = max(0.0, min(1.0, (float) ($layer['opacity'] ?? 1)));

        if ($fit === 'contain') {
            $scale = min($w / $sw, $h / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            $dx = $x + intdiv($w - $dw, 2);
            $dy = $y + intdiv($h - $dh, 2);
            [$sx, $sy, $srcW, $srcH] = [0, 0, $sw, $sh];
        } else {
            [$dx, $dy, $dw, $dh] = [$x, $y, $w, $h];
            $ratio = $w / $h;
            if ($sw / $sh > $ratio) {
                $srcH = $sh;
                $srcW = (int) round($sh * $ratio);
            } else {
                $srcW = $sw;
                $srcH = (int) round($sw / $ratio);
            }
            $focal = MediaStore::focalOf($row);
            $sx = (int) max(0, min($sw - $srcW, round((($focal['x'] ?? 50.0) / 100) * $sw - $srcW / 2)));
            $sy = (int) max(0, min($sh - $srcH, round((($focal['y'] ?? 50.0) / 100) * $sh - $srcH / 2)));
        }

        // Scale into a layer of its own first, so opacity applies to the picture and not to each pixel twice.
        $piece = imagecreatetruecolor($dw, $dh);
        imagealphablending($piece, false);
        imagesavealpha($piece, true);
        imagefill($piece, 0, 0, imagecolorallocatealpha($piece, 0, 0, 0, 127));
        imagecopyresampled($piece, $src, 0, 0, $sx, $sy, $dw, $dh, $srcW, $srcH);
        imagedestroy($src);
        if ($opacity < 1.0) {
            imagealphablending($piece, false);
            for ($py = 0; $py < $dh; $py++) {
                for ($px = 0; $px < $dw; $px++) {
                    $c = imagecolorat($piece, $px, $py);
                    $alpha = ($c >> 24) & 0x7F;
                    $new = (int) round(127 - (127 - $alpha) * $opacity);
                    imagesetpixel($piece, $px, $py, ($new << 24) | ($c & 0xFFFFFF));
                }
            }
        }
        imagealphablending($canvas, true);
        imagecopy($canvas, $piece, $dx, $dy, 0, 0, $dw, $dh);
        imagedestroy($piece);
    }

    /** @param array<string, mixed> $layer */
    private static function rectLayer(\GdImage $canvas, array $layer): void
    {
        $box = $layer['rect'];
        if (!is_array($box) || count($box) !== 4) {
            throw new PluginException('rect is [x, y, w, h]');
        }
        [$x, $y, $w, $h] = array_map('intval', array_values($box));
        [$r, $g, $b] = MediaRenditions::color((string) ($layer['color'] ?? '#000000'));
        $opacity = max(0.0, min(1.0, (float) ($layer['opacity'] ?? 1)));
        $alpha = (int) round(127 - 127 * $opacity);
        imagealphablending($canvas, true);
        imagefilledrectangle($canvas, $x, $y, $x + $w - 1, $y + $h - 1, (int) imagecolorallocatealpha($canvas, $r, $g, $b, $alpha));
    }

    /** @param array<string, mixed> $layer */
    private static function textLayer(\GdImage $canvas, array $layer, int $cw, int $ch): void
    {
        if (!function_exists('imagettftext') || empty((gd_info())['FreeType Support'])) {
            throw new PluginException('Text layers need GD with FreeType');
        }
        $text = trim((string) $layer['text']);
        if ($text === '') {
            return;
        }
        $font = self::fontPath($layer);
        $box = $layer['box'] ?? [0, 0, $cw, $ch];
        if (!is_array($box) || count($box) !== 4) {
            throw new PluginException('box is [x, y, w, h]');
        }
        [$bx, $by, $bw, $bh] = array_map('intval', array_values($box));
        if ($bw < 1 || $bh < 1) {
            throw new PluginException('box needs a width and height');
        }
        $size = max(6, min(400, (float) ($layer['size'] ?? 32)));
        $lineHeight = max(0.8, min(3.0, (float) ($layer['line_height'] ?? 1.25)));
        $maxLines = max(0, (int) ($layer['max_lines'] ?? 0));
        $shrink = (bool) ($layer['shrink'] ?? false);
        $align = (string) ($layer['align'] ?? 'left');
        $valign = (string) ($layer['valign'] ?? 'top');

        $lines = [];
        for (;;) {
            $lines = self::wrap($text, $font, $size, $bw, $maxLines);
            $height = (int) ceil(count($lines) * $size * $lineHeight);
            if (!$shrink || ($height <= $bh && !self::overflows($lines, $font, $size, $bw)) || $size <= 12) {
                break;
            }
            $size = max(12.0, $size - 2);
        }
        [$r, $g, $b, $a] = MediaRenditions::color((string) ($layer['color'] ?? '#000000'));
        $color = (int) imagecolorallocatealpha($canvas, $r, $g, $b, $a);
        $total = (int) ceil(count($lines) * $size * $lineHeight);
        $top = $by + match ($valign) {
            'middle' => intdiv(max(0, $bh - $total), 2),
            'bottom' => max(0, $bh - $total),
            default => 0,
        };
        imagealphablending($canvas, true);
        foreach ($lines as $n => $line) {
            $width = self::width($line, $font, $size);
            $x = $bx + match ($align) {
                'center' => intdiv($bw - $width, 2),
                'right' => $bw - $width,
                default => 0,
            };
            $baseline = (int) round($top + $n * $size * $lineHeight + $size);
            if ($baseline - $size > $by + $bh) {
                break;
            }
            imagettftext($canvas, $size, 0, $x, $baseline, $color, $font, $line);
        }
    }

    /** @param array<string, mixed> $layer */
    private static function fontPath(array $layer): string
    {
        if (is_string($layer['font_path'] ?? null) && is_file($layer['font_path'])) {
            return $layer['font_path'];
        }
        $id = (int) ($layer['font'] ?? 0);
        if ($id < 1) {
            throw new PluginException('A text layer needs a font: a media id, or a .ttf or .otf file in the plugin folder');
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || MediaStore::typeOf((string) $row['mime']) !== 'font') {
            throw new PluginException('Media ' . $id . ' is not a font');
        }
        $path = MediaStore::draftAbs(MediaStore::storageKey((string) $row['path']));
        if (!is_file($path)) {
            throw new PluginException('The font file is missing');
        }
        if (str_ends_with(strtolower($path), '.woff2')) {
            throw new PluginException('GD cannot read WOFF2 fonts. Use a WOFF media font, or a .ttf or .otf file in the plugin folder.');
        }
        return $path;
    }

    private static function width(string $line, string $font, float $size): int
    {
        $box = @imagettfbbox($size, 0, $font, $line);
        if ($box === false) {
            throw new PluginException('The font could not be read');
        }
        return (int) abs($box[2] - $box[0]);
    }

    /** @param list<string> $lines */
    private static function overflows(array $lines, string $font, float $size, int $width): bool
    {
        foreach ($lines as $line) {
            if (self::width($line, $font, $size) > $width) {
                return true;
            }
        }
        return false;
    }

    /** @return list<string> */
    private static function wrap(string $text, string $font, float $size, int $width, int $maxLines): array
    {
        $lines = [];
        foreach (preg_split('/\R/u', $text) ?: [] as $paragraph) {
            $current = '';
            foreach (preg_split('/\s+/u', trim($paragraph), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $word) {
                $try = $current === '' ? $word : $current . ' ' . $word;
                if ($current !== '' && self::width($try, $font, $size) > $width) {
                    $lines[] = $current;
                    $current = $word;
                } else {
                    $current = $try;
                }
            }
            $lines[] = $current;
        }
        if ($maxLines > 0 && count($lines) > $maxLines) {
            $lines = array_slice($lines, 0, $maxLines);
            $last = rtrim($lines[$maxLines - 1], " .,;:");
            while ($last !== '' && self::width($last . '…', $font, $size) > $width) {
                $last = mb_substr($last, 0, -1);
            }
            $lines[$maxLines - 1] = $last . '…';
        }
        return $lines;
    }
}
