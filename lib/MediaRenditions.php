<?php

declare(strict_types=1);

/**
 * Resized copies of library images for plugins (cards, thumbnails, Open Graph images). A rendition is a
 * plain file in the published media folder, next to the originals, named from the item and the options, so
 * asking again returns the same file and the site keeps working without the studio.
 */
final class MediaRenditions
{
    public const DIR = 'renditions';

    private const MAX_SIDE = 4096;

    private const FITS = ['cover', 'contain', 'inside'];

    private const FORMATS = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp'];

    /**
     * @param array<string, mixed> $row media row
     * @param array<string, mixed> $options w, h, fit (cover, contain, inside), format (jpg, png, webp), quality, background, from,
     *        create (default true; false only looks for a rendition that already exists and returns null when there is none)
     * @return array{media_id: int, path: string, url: string, width: int, height: int, mime: string, size: int, relative?: string}|null
     */
    public static function make(array $row, array $options): ?array
    {
        $create = ($options['create'] ?? true) !== false;
        if ($create && !ImageOptimizer::support()['gd']) {
            throw new PluginException('Renditions need the GD extension');
        }
        $id = (int) $row['id'];
        $mime = strtolower((string) $row['mime']);
        if (!in_array($mime, ['image/jpeg', 'image/png', 'image/gif', 'image/webp'], true)) {
            throw new PluginException('Only JPEG, PNG, GIF and WebP images can be resized');
        }
        $root = rtrim(Config::siteRoot(), '/\\');
        if ($root === '') {
            throw new PluginException('The site folder is not set');
        }
        $src = MediaStore::draftAbs(MediaStore::storageKey((string) $row['path']));
        if (!is_file($src)) {
            throw new PluginException('The media file is missing');
        }

        $w = self::side($options['w'] ?? null, 'w');
        $h = self::side($options['h'] ?? null, 'h');
        if ($w === 0 && $h === 0) {
            throw new PluginException('rendition needs w, h or both');
        }
        $fit = (string) ($options['fit'] ?? ($w > 0 && $h > 0 ? 'cover' : 'inside'));
        if (!in_array($fit, self::FITS, true)) {
            throw new PluginException('fit must be cover, contain or inside');
        }
        if (($w === 0 || $h === 0) && $fit !== 'inside') {
            throw new PluginException('fit ' . $fit . ' needs both w and h');
        }
        $default = match ($mime) {
            'image/jpeg' => 'jpg',
            'image/webp' => 'webp',
            default => 'png',
        };
        $format = strtolower((string) ($options['format'] ?? $default));
        if ($format === 'jpeg') {
            $format = 'jpg';
        }
        if (!isset(self::FORMATS[$format])) {
            throw new PluginException('format must be jpg, png or webp');
        }
        if ($create && $format === 'webp' && !ImageOptimizer::support()['webp']) {
            throw new PluginException('This server cannot write WebP');
        }
        $quality = max(1, min(100, (int) ($options['quality'] ?? 82)));
        $background = self::color((string) ($options['background'] ?? ($format === 'png' || $format === 'webp' ? 'transparent' : '#ffffff')));

        $hash = substr(sha1(json_encode([(string) ($row['sha1'] ?? ''), (int) @filemtime($src), $w, $h, $fit, $format, $quality, $background]) ?: ''), 0, 10);
        $key = self::DIR . '/' . $id . '-' . $hash . '.' . $format;
        $dest = MediaStore::publishedAbs($key);

        if (!is_file($dest)) {
            if (!$create) {
                return null;
            }
            self::render($src, $mime, $dest, $format, $quality, $w, $h, $fit, $background, $row);
        }
        $info = @getimagesize($dest);
        $path = MediaStore::publicPath($key);
        $result = [
            'media_id' => $id,
            'path' => $path,
            'url' => Config::siteWebBase() . $path,
            'width' => $info ? (int) $info[0] : 0,
            'height' => $info ? (int) $info[1] : 0,
            'mime' => self::FORMATS[$format],
            'size' => (int) @filesize($dest),
        ];
        $from = trim((string) ($options['from'] ?? ''));
        if ($from !== '') {
            $result['relative'] = Publisher::relativeUrlTo(Compiler::outputPath($from), $path);
        }
        return $result;
    }

    /** Remove every rendition of an item. Called when the item is deleted or its file replaced. */
    public static function purge(int $id): void
    {
        $dir = dirname(MediaStore::publishedAbs(self::DIR . '/x'));
        foreach (glob($dir . DIRECTORY_SEPARATOR . $id . '-*') ?: [] as $file) {
            if (preg_match('/^' . $id . '-[0-9a-f]{10}\.(jpg|png|webp)$/', basename($file)) === 1) {
                @unlink($file);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     */
    private static function render(string $src, string $mime, string $dest, string $format, int $quality, int $w, int $h, string $fit, array $background, array $row): void
    {
        $info = @getimagesize($src);
        if ($info === false || $info[0] < 1 || $info[1] < 1 || !ImageOptimizer::fitsInMemory((int) $info[0], (int) $info[1])) {
            throw new PluginException('The image cannot be resized here (too large for the memory limit)');
        }
        $data = file_get_contents($src);
        $image = $data === false ? false : @imagecreatefromstring($data);
        if (!$image) {
            throw new PluginException('The image could not be read');
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        if ($mime === 'image/jpeg') {
            $image = ImageOptimizer::applyOrientation($image, ImageOptimizer::jpegOrientation($src));
        }
        $sw = imagesx($image);
        $sh = imagesy($image);

        if ($fit === 'inside') {
            // Never enlarges. With one side given the other follows the ratio.
            $scale = min($w > 0 ? $w / $sw : INF, $h > 0 ? $h / $sh : INF, 1.0);
            $cw = $dw = max(1, (int) round($sw * $scale));
            $ch = $dh = max(1, (int) round($sh * $scale));
            [$sx, $sy, $srcW, $srcH, $dx, $dy] = [0, 0, $sw, $sh, 0, 0];
        } elseif ($fit === 'contain') {
            $cw = $w;
            $ch = $h;
            $scale = min($w / $sw, $h / $sh);
            $dw = max(1, (int) round($sw * $scale));
            $dh = max(1, (int) round($sh * $scale));
            [$sx, $sy, $srcW, $srcH, $dx, $dy] = [0, 0, $sw, $sh, intdiv($w - $dw, 2), intdiv($h - $dh, 2)];
        } else {
            $cw = $dw = $w;
            $ch = $dh = $h;
            $ratio = $w / $h;
            if ($sw / $sh > $ratio) {
                $srcH = $sh;
                $srcW = (int) round($sh * $ratio);
            } else {
                $srcW = $sw;
                $srcH = (int) round($sw / $ratio);
            }
            $focal = MediaStore::focalOf($row);
            $fx = ($focal['x'] ?? 50.0) / 100;
            $fy = ($focal['y'] ?? 50.0) / 100;
            $sx = (int) max(0, min($sw - $srcW, round($fx * $sw - $srcW / 2)));
            $sy = (int) max(0, min($sh - $srcH, round($fy * $sh - $srcH / 2)));
            [$dx, $dy] = [0, 0];
        }

        $out = imagecreatetruecolor($cw, $ch);
        imagealphablending($out, false);
        imagesavealpha($out, true);
        imagefill($out, 0, 0, imagecolorallocatealpha($out, $background[0], $background[1], $background[2], $background[3]));
        imagealphablending($out, true);
        imagecopyresampled($out, $image, $dx, $dy, $sx, $sy, $dw, $dh, $srcW, $srcH);
        imagedestroy($image);

        $dir = dirname($dest);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            throw new PluginException('Could not write the rendition');
        }
        $tmp = $dest . '.tmp.' . bin2hex(random_bytes(4));
        imagesavealpha($out, true);
        $ok = match ($format) {
            'jpg' => imagejpeg($out, $tmp, $quality),
            'png' => imagepng($out, $tmp, 9),
            default => imagewebp($out, $tmp, $quality),
        };
        imagedestroy($out);
        if (!$ok || !rename($tmp, $dest)) {
            @unlink($tmp);
            throw new PluginException('Could not write the rendition');
        }
    }

    private static function side(mixed $value, string $name): int
    {
        if ($value === null || $value === '' || $value === 0) {
            return 0;
        }
        if (!is_numeric($value) || (int) $value < 1 || (int) $value > self::MAX_SIDE) {
            throw new PluginException($name . ' must be between 1 and ' . self::MAX_SIDE);
        }
        return (int) $value;
    }

    /**
     * @return array{int, int, int, int} r, g, b and GD alpha (0 opaque to 127 clear)
     */
    public static function color(string $value): array
    {
        $value = strtolower(trim($value));
        if ($value === 'transparent') {
            return [255, 255, 255, 127];
        }
        if (preg_match('/^#([0-9a-f]{3})$/', $value, $m) === 1) {
            return [hexdec($m[1][0] . $m[1][0]), hexdec($m[1][1] . $m[1][1]), hexdec($m[1][2] . $m[1][2]), 0];
        }
        if (preg_match('/^#([0-9a-f]{6})$/', $value, $m) === 1) {
            return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2)), 0];
        }
        throw new PluginException('Colours are #rgb, #rrggbb or transparent');
    }
}
