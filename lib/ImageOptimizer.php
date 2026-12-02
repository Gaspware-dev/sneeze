<?php

declare(strict_types=1);

/**
 * Publish-time image optimization. Oversized JPEG/PNG/WebP uploads are scaled down to the
 * configured max width, smaller srcset variants are written next to them, and WebP copies are
 * added when GD can encode WebP and the result is smaller. The studio's draft upload is never
 * changed. Without GD, or for formats GD cannot round-trip (GIF, SVG, AVIF), the caller copies
 * the file as-is.
 */
class ImageOptimizer
{
    /** Candidate srcset widths. Only widths below the published width are written. */
    public const WIDTHS = [480, 960, 1440];

    /**
     * Art-direction crops: breakpoint name => max viewport width in px the crop is used up to.
     * Ordered narrowest first so the first matching <source> wins.
     */
    public const CROP_BREAKPOINTS = ['sm' => 640, 'md' => 1024];

    /** Widest a cropped file is written. */
    private const CROP_MAX_WIDTH = 1200;

    private const QUALITY = 82;
    private const WEBP_QUALITY = 80;
    private const AVIF_QUALITY = 55;

    /**
     * @return array{gd: bool, webp: bool, avif: bool}
     */
    public static function support(): array
    {
        $gd = function_exists('imagecreatefromstring')
            && function_exists('imagecreatetruecolor')
            && function_exists('imagecopyresampled');
        $webp = $gd && function_exists('imagewebp') && !empty((gd_info())['WebP Support']);
        $avif = $gd && function_exists('imageavif') && !empty((gd_info())['AVIF Support']);
        return ['gd' => $gd, 'webp' => $webp, 'avif' => $avif];
    }

    public static function enabled(): bool
    {
        return Config::imageOptimize() && self::support()['gd'];
    }

    /**
     * Write the optimized image and its variants into the site's asset folder.
     * Returns null when the image should be copied as-is instead.
     *
     * @param array<string, mixed> $row media row
     * @return array{width: int, variants: array<int, string>, webp: array<int, string>, avif: array<int, string>}|null
     *         variants/webp map width => storage key, including the full-size file
     */
    public static function publish(array $row): ?array
    {
        if (!self::enabled()) {
            return null;
        }
        $mime = strtolower((string) ($row['mime'] ?? ''));
        if (!self::canDecode($mime)) {
            return null;
        }
        $key = MediaStore::storageKey((string) ($row['path'] ?? ''));
        $src = MediaStore::draftAbs($key);
        if (!is_file($src)) {
            return null;
        }
        $info = @getimagesize($src);
        if ($info === false || $info[0] < 1 || $info[1] < 1) {
            return null;
        }
        $orientation = $mime === 'image/jpeg' ? self::jpegOrientation($src) : 1;
        $rotated = $orientation >= 5 && $orientation <= 8;
        $srcW = $rotated ? (int) $info[1] : (int) $info[0];
        $srcH = $rotated ? (int) $info[0] : (int) $info[1];
        if (!self::fitsInMemory((int) $info[0], (int) $info[1])) {
            return null;
        }

        $maxW = Config::imageMaxWidth();
        $mainW = min($srcW, $maxW);
        $widths = array_values(array_filter(self::WIDTHS, static fn(int $w): bool => $w < $mainW));
        $webp = self::support()['webp'] && $mime !== 'image/webp';
        $avif = Config::imageAvif() && self::support()['avif'];

        $ext = strtolower(pathinfo($key, PATHINFO_EXTENSION));
        $stem = substr($key, 0, -strlen($ext) - 1);
        $variants = [];
        $webps = [];
        $avifs = [];
        $jobs = [];
        // Full-size file keeps the original key so existing references stay valid.
        $variants[$mainW] = $key;
        $resizeMain = $mainW < $srcW || $orientation !== 1;
        if ($resizeMain) {
            $jobs[] = [$key, $mainW, $mime];
        }
        foreach ($widths as $w) {
            $variants[$w] = $stem . '-' . $w . 'w.' . $ext;
            $jobs[] = [$variants[$w], $w, $mime];
        }
        if ($webp) {
            $webps[$mainW] = $stem . '.webp';
            $jobs[] = [$webps[$mainW], $mainW, 'image/webp'];
            foreach ($widths as $w) {
                $webps[$w] = $stem . '-' . $w . 'w.webp';
                $jobs[] = [$webps[$w], $w, 'image/webp'];
            }
        }
        if ($avif) {
            $avifs[$mainW] = $stem . '.avif';
            $jobs[] = [$avifs[$mainW], $mainW, 'image/avif'];
            foreach ($widths as $w) {
                $avifs[$w] = $stem . '-' . $w . 'w.avif';
                $jobs[] = [$avifs[$w], $w, 'image/avif'];
            }
        }

        $stale = [];
        foreach ($jobs as $job) {
            if (self::isStale($src, MediaStore::publishedAbs($job[0]), $job[1])) {
                $stale[] = $job;
            }
        }
        if (!$resizeMain) {
            MediaStore::copyToSite($row);
        }
        if ($stale !== []) {
            $image = self::load($src, $orientation);
            if ($image === null) {
                return null;
            }
            foreach ($stale as [$outKey, $w, $outMime]) {
                $h = max(1, (int) round($srcH * $w / $srcW));
                if (!self::write($image, $w, $h, MediaStore::publishedAbs($outKey), $outMime)) {
                    imagedestroy($image);
                    return null;
                }
            }
            imagedestroy($image);
        }

        $cropResults = self::publishCrops($row, $src, $key, $stem, $ext, $mime, $orientation, $srcW, $srcH, $webp);

        // Keep WebP only when it actually saves bytes over the full-size file.
        if ($webps !== []) {
            $mainSize = @filesize(MediaStore::publishedAbs($key));
            $webpSize = @filesize(MediaStore::publishedAbs($webps[$mainW]));
            if ($mainSize === false || $webpSize === false || $webpSize >= $mainSize) {
                $webps = [];
            }
        }
        if ($avifs !== []) {
            $mainSize = @filesize(MediaStore::publishedAbs($key));
            $avifSize = @filesize(MediaStore::publishedAbs($avifs[$mainW]));
            if ($mainSize === false || $avifSize === false || $avifSize >= $mainSize) {
                $avifs = [];
            }
        }
        ksort($variants);
        ksort($webps);
        ksort($avifs);
        return ['width' => $mainW, 'variants' => $variants, 'webp' => $webps, 'avif' => $avifs, 'crops' => $cropResults];
    }

    /**
     * Write one cropped file (and a WebP copy) per art-direction crop of the row.
     *
     * @param array<string, mixed> $row
     * @return array<string, array{max: int, width: int, file: string, webp: ?string}>
     */
    private static function publishCrops(array $row, string $src, string $key, string $stem, string $ext, string $mime, int $orientation, int $srcW, int $srcH, bool $webp): array
    {
        $crops = MediaStore::cropsOf($row);
        if ($crops === []) {
            return [];
        }
        $updated = strtotime((string) ($row['updated_at'] ?? '') . ' UTC') ?: 0;
        $image = null;
        $out = [];
        foreach (self::CROP_BREAKPOINTS as $name => $max) {
            if (!isset($crops[$name])) {
                continue;
            }
            $box = $crops[$name];
            $cx = (int) round($srcW * $box['x'] / 100);
            $cy = (int) round($srcH * $box['y'] / 100);
            $cw = max(1, min($srcW - $cx, (int) round($srcW * $box['w'] / 100)));
            $ch = max(1, min($srcH - $cy, (int) round($srcH * $box['h'] / 100)));
            $outW = min($cw, self::CROP_MAX_WIDTH);
            $outH = max(1, (int) round($ch * $outW / $cw));
            $file = $stem . '-crop-' . $name . '.' . $ext;
            $targets = [[$file, $mime]];
            if ($webp) {
                $targets[] = [$stem . '-crop-' . $name . '.webp', 'image/webp'];
            }
            foreach ($targets as [$outKey, $outMime]) {
                $dest = MediaStore::publishedAbs($outKey);
                $fresh = is_file($dest) && filemtime($dest) >= max((int) filemtime($src), $updated)
                    && (@getimagesize($dest)[0] ?? 0) === $outW && (@getimagesize($dest)[1] ?? 0) === $outH;
                if ($fresh) {
                    continue;
                }
                if ($image === null) {
                    $image = self::load($src, $orientation);
                    if ($image === null) {
                        return $out;
                    }
                }
                $region = imagecrop($image, ['x' => $cx, 'y' => $cy, 'width' => $cw, 'height' => $ch]);
                if ($region === false || !self::write($region, $outW, $outH, $dest, $outMime)) {
                    return $out;
                }
                imagedestroy($region);
            }
            $out[$name] = [
                'max' => $max,
                'width' => $outW,
                'file' => $file,
                'webp' => $webp ? $stem . '-crop-' . $name . '.webp' : null,
            ];
        }
        if ($image !== null) {
            imagedestroy($image);
        }
        return $out;
    }

    /**
     * Add object-position to <img> tags pointing at $target so a cover-fit crop keeps the focal
     * point in view. A tag that already sets object-position is left alone.
     *
     * @param array{x: float, y: float} $focal
     */
    public static function applyFocal(string $html, string $target, array $focal): string
    {
        $pos = rtrim(rtrim(number_format($focal['x'], 2, '.', ''), '0'), '.') . '% '
            . rtrim(rtrim(number_format($focal['y'], 2, '.', ''), '0'), '.') . '%';
        return (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $m) use ($target, $pos): string {
            $tag = $m[0];
            if (!preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag, $src) || html_entity_decode($src[2]) !== $target) {
                return $tag;
            }
            if (preg_match('/\sstyle\s*=\s*(["\'])(.*?)\1/is', $tag, $style, PREG_OFFSET_CAPTURE)) {
                if (stripos($style[2][0], 'object-position') !== false) {
                    return $tag;
                }
                $existing = rtrim(trim($style[2][0]), ';');
                $new = ($existing === '' ? '' : $existing . ';') . 'object-position:' . $pos;
                return substr($tag, 0, $style[2][1]) . htmlspecialchars(html_entity_decode($new), ENT_QUOTES) . substr($tag, $style[2][1] + strlen($style[2][0]));
            }
            $selfClosing = str_ends_with($tag, '/>');
            return rtrim(substr($tag, 0, $selfClosing ? -2 : -1)) . ' style="object-position:' . $pos . '"' . ($selfClosing ? ' />' : '>');
        }, $html);
    }

    /**
     * Add srcset/sizes to <img> tags pointing at $target, and wrap them in <picture> with a
     * WebP <source> when WebP variants exist. Tags that already carry a srcset are left alone.
     *
     * @param array{width: int, variants: array<int, string>, webp: array<int, string>} $result
     */
    public static function rewriteImgTags(string $html, string $target, array $result, string $fromFile): string
    {
        $crops = $result['crops'] ?? [];
        $avifSet = ($result['avif'] ?? []) !== [];
        if (count($result['variants']) < 2 && $result['webp'] === [] && !$avifSet && $crops === []) {
            return $html;
        }
        $srcset = self::srcset($result['variants'], $fromFile);
        $webpSet = $result['webp'] !== [] ? self::srcset($result['webp'], $fromFile) : '';
        $avifSrcset = $avifSet ? self::srcset($result['avif'], $fromFile) : '';
        $sizes = '(max-width: ' . $result['width'] . 'px) 100vw, ' . $result['width'] . 'px';

        $out = '';
        $pos = 0;
        if (!preg_match_all('/<img\b[^>]*>/i', $html, $matches, PREG_OFFSET_CAPTURE)) {
            return $html;
        }
        foreach ($matches[0] as [$tag, $offset]) {
            if (!preg_match('/\ssrc\s*=\s*(["\'])(.*?)\1/i', $tag, $m) || html_entity_decode($m[2]) !== $target) {
                continue;
            }
            if (preg_match('/\ssrcset\s*=/i', $tag)) {
                continue;
            }
            $tagSizes = preg_match('/\ssizes\s*=\s*(["\'])(.*?)\1/i', $tag, $sm) ? html_entity_decode($sm[2]) : $sizes;
            $attrs = ' srcset="' . htmlspecialchars($srcset, ENT_QUOTES) . '"';
            if (!preg_match('/\ssizes\s*=/i', $tag)) {
                $attrs .= ' sizes="' . htmlspecialchars($sizes, ENT_QUOTES) . '"';
            }
            $selfClosing = str_ends_with($tag, '/>');
            $newTag = rtrim(substr($tag, 0, $selfClosing ? -2 : -1)) . $attrs . ($selfClosing ? ' />' : '>');
            if (($webpSet !== '' || $avifSrcset !== '' || $crops !== []) && !self::insidePicture($html, $offset)) {
                $sources = '';
                foreach ($crops as $crop) {
                    $media = ' media="(max-width: ' . $crop['max'] . 'px)"';
                    if ($crop['webp'] !== null) {
                        $sources .= '<source type="image/webp"' . $media . ' srcset="' . htmlspecialchars(self::relative($crop['webp'], $fromFile), ENT_QUOTES) . '">';
                    }
                    $sources .= '<source' . $media . ' srcset="' . htmlspecialchars(self::relative($crop['file'], $fromFile), ENT_QUOTES) . '">';
                }
                if ($avifSrcset !== '') {
                    $sources .= '<source type="image/avif" srcset="' . htmlspecialchars($avifSrcset, ENT_QUOTES)
                        . '" sizes="' . htmlspecialchars($tagSizes, ENT_QUOTES) . '">';
                }
                if ($webpSet !== '') {
                    $sources .= '<source type="image/webp" srcset="' . htmlspecialchars($webpSet, ENT_QUOTES)
                        . '" sizes="' . htmlspecialchars($tagSizes, ENT_QUOTES) . '">';
                }
                $newTag = '<picture>' . $sources . $newTag . '</picture>';
            }
            $out .= substr($html, $pos, $offset - $pos) . $newTag;
            $pos = $offset + strlen($tag);
        }
        return $out . substr($html, $pos);
    }

    /**
     * Add loading="lazy" and decoding="async" to <img> tags in the page body. The first image is
     * left eager because it is usually the largest one on screen. A tag that already sets loading,
     * fetchpriority or decoding keeps its own value.
     */
    public static function addLazyLoading(string $html): string
    {
        $bodyAt = stripos($html, '<body');
        if ($bodyAt === false) {
            return $html;
        }
        $head = substr($html, 0, $bodyAt);
        $first = true;
        $body = (string) preg_replace_callback('/<img\b[^>]*>/i', static function (array $m) use (&$first): string {
            $tag = $m[0];
            if ($first) {
                $first = false;
                return $tag;
            }
            $add = '';
            if (!preg_match('/\s(loading|fetchpriority)\s*=/i', $tag)) {
                $add .= ' loading="lazy"';
            }
            if (!preg_match('/\sdecoding\s*=/i', $tag)) {
                $add .= ' decoding="async"';
            }
            if ($add === '') {
                return $tag;
            }
            $selfClosing = str_ends_with($tag, '/>');
            return rtrim(substr($tag, 0, $selfClosing ? -2 : -1)) . $add . ($selfClosing ? ' />' : '>');
        }, substr($html, $bodyAt));
        return $head . $body;
    }

    /**
     * Published variant files derived from a storage key (not the key itself).
     *
     * @return list<string> absolute paths
     */
    public static function derivedFiles(string $storageKey): array
    {
        $key = MediaStore::storageKey($storageKey);
        $ext = pathinfo($key, PATHINFO_EXTENSION);
        if ($ext === '') {
            return [];
        }
        $stem = substr(MediaStore::publishedAbs($key), 0, -strlen($ext) - 1);
        $files = glob($stem . '-*w.{' . $ext . ',webp,avif}', GLOB_BRACE) ?: [];
        $files = array_merge($files, glob($stem . '-crop-*.{' . $ext . ',webp}', GLOB_BRACE) ?: []);
        if (strtolower($ext) !== 'webp' && is_file($stem . '.webp')) {
            $files[] = $stem . '.webp';
        }
        if (strtolower($ext) !== 'avif' && is_file($stem . '.avif')) {
            $files[] = $stem . '.avif';
        }
        return $files;
    }

    /**
     * @param array<int, string> $set width => storage key
     */
    private static function relative(string $key, string $fromFile): string
    {
        return Publisher::relativeUrlTo($fromFile, MediaStore::publicPath($key));
    }

    private static function srcset(array $set, string $fromFile): string
    {
        $parts = [];
        foreach ($set as $w => $key) {
            $parts[] = Publisher::relativeUrlTo($fromFile, MediaStore::publicPath($key)) . ' ' . $w . 'w';
        }
        return implode(', ', $parts);
    }

    private static function insidePicture(string $html, int $offset): bool
    {
        $before = strtolower(substr($html, 0, $offset));
        $open = strrpos($before, '<picture');
        if ($open === false) {
            return false;
        }
        $close = strrpos($before, '</picture');
        return $close === false || $close < $open;
    }

    private static function canDecode(string $mime): bool
    {
        return match ($mime) {
            'image/jpeg' => function_exists('imagecreatefromjpeg') && function_exists('imagejpeg'),
            'image/png' => function_exists('imagecreatefrompng') && function_exists('imagepng'),
            'image/webp' => function_exists('imagecreatefromwebp') && function_exists('imagewebp'),
            default => false,
        };
    }

    private static function isStale(string $src, string $dest, int $width): bool
    {
        if (!is_file($dest) || filemtime($src) > filemtime($dest)) {
            return true;
        }
        $info = @getimagesize($dest);
        return $info === false || (int) $info[0] !== $width;
    }

    /**
     * @return \GdImage|null
     */
    private static function load(string $path, int $orientation): ?object
    {
        $data = file_get_contents($path);
        if ($data === false) {
            return null;
        }
        $image = @imagecreatefromstring($data);
        if (!$image) {
            return null;
        }
        if (!imageistruecolor($image)) {
            imagepalettetotruecolor($image);
        }
        imagealphablending($image, false);
        imagesavealpha($image, true);
        $image = self::orient($image, $orientation);
        return $image;
    }

    /**
     * Rotate or flip a decoded image to match a JPEG EXIF orientation (1 to 8). Used for media thumbnails.
     */
    public static function applyOrientation(\GdImage $image, int $orientation): \GdImage
    {
        return self::orient($image, $orientation);
    }

    private static function orient(\GdImage $image, int $orientation): \GdImage
    {
        if (in_array($orientation, [2, 4, 5, 7], true)) {
            imageflip($image, IMG_FLIP_HORIZONTAL);
        }
        $angle = match ($orientation) {
            3, 4 => 180,
            5, 6 => 270,
            7, 8 => 90,
            default => 0,
        };
        if ($angle !== 0) {
            $rotated = imagerotate($image, $angle, 0);
            if ($rotated !== false) {
                imagedestroy($image);
                $image = $rotated;
            }
        }
        return $image;
    }

    private static function write(\GdImage $image, int $w, int $h, string $dest, string $mime): bool
    {
        $dir = dirname($dest);
        if (!is_dir($dir) && !mkdir($dir, 0755, true) && !is_dir($dir)) {
            return false;
        }
        if (imagesx($image) === $w && imagesy($image) === $h) {
            $dst = $image;
        } else {
            $dst = imagecreatetruecolor($w, $h);
            imagealphablending($dst, false);
            imagesavealpha($dst, true);
            imagefill($dst, 0, 0, imagecolorallocatealpha($dst, 0, 0, 0, 127));
            imagecopyresampled($dst, $image, 0, 0, 0, 0, $w, $h, imagesx($image), imagesy($image));
        }
        $tmp = $dest . '.tmp.' . bin2hex(random_bytes(4));
        $ok = match ($mime) {
            'image/jpeg' => imagejpeg($dst, $tmp, self::QUALITY),
            'image/png' => imagepng($dst, $tmp, 9),
            'image/webp' => imagewebp($dst, $tmp, self::WEBP_QUALITY),
            'image/avif' => function_exists('imageavif') && imageavif($dst, $tmp, self::AVIF_QUALITY),
            default => false,
        };
        if ($dst !== $image) {
            imagedestroy($dst);
        }
        if (!$ok || !rename($tmp, $dest)) {
            @unlink($tmp);
            return false;
        }
        return true;
    }

    /**
     * GD holds a decoded truecolor image at ~4-5 bytes per pixel, and resizing needs a second
     * buffer. Skip images that would blow the memory limit rather than fatal mid-publish.
     */
    public static function fitsInMemory(int $w, int $h): bool
    {
        $limit = self::bytes((string) ini_get('memory_limit'));
        if ($limit < 1) {
            return true;
        }
        $need = (int) ($w * $h * 5 * 2.2);
        return memory_get_usage() + $need < $limit;
    }

    private static function bytes(string $value): int
    {
        $value = trim($value);
        if ($value === '' || $value === '-1') {
            return -1;
        }
        $n = (int) $value;
        return match (strtolower(substr($value, -1))) {
            'g' => $n * 1024 ** 3,
            'm' => $n * 1024 ** 2,
            'k' => $n * 1024,
            default => $n,
        };
    }

    /**
     * EXIF orientation (1-8) of a JPEG, read without the exif extension. 1 when absent.
     */
    public static function jpegOrientation(string $path): int
    {
        $fh = @fopen($path, 'rb');
        if ($fh === false) {
            return 1;
        }
        $head = (string) fread($fh, 131072);
        fclose($fh);
        if (!str_starts_with($head, "\xFF\xD8")) {
            return 1;
        }
        $pos = 2;
        $len = strlen($head);
        while ($pos + 4 <= $len && $head[$pos] === "\xFF") {
            $marker = ord($head[$pos + 1]);
            $size = unpack('n', substr($head, $pos + 2, 2))[1];
            if ($marker === 0xE1 && substr($head, $pos + 4, 6) === "Exif\0\0") {
                return self::tiffOrientation(substr($head, $pos + 10, $size - 8));
            }
            if ($marker === 0xDA) {
                break;
            }
            $pos += 2 + $size;
        }
        return 1;
    }

    private static function tiffOrientation(string $tiff): int
    {
        if (strlen($tiff) < 8) {
            return 1;
        }
        $le = substr($tiff, 0, 2) === 'II';
        $u16 = static fn(int $o): int => (int) unpack($le ? 'v' : 'n', substr($tiff, $o, 2))[1];
        $u32 = static fn(int $o): int => (int) unpack($le ? 'V' : 'N', substr($tiff, $o, 4))[1];
        $ifd = $u32(4);
        if ($ifd + 2 > strlen($tiff)) {
            return 1;
        }
        $count = $u16($ifd);
        for ($i = 0; $i < $count; $i++) {
            $entry = $ifd + 2 + $i * 12;
            if ($entry + 12 > strlen($tiff)) {
                break;
            }
            if ($u16($entry) === 0x0112) {
                $value = $u16($entry + 8);
                return $value >= 1 && $value <= 8 ? $value : 1;
            }
        }
        return 1;
    }
}
