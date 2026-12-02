<?php

declare(strict_types=1);

/**
 * Self-hosted web fonts. A .woff2 file is uploaded to the media library, then registered here with a family
 * name, weight and style. At publish Sneeze writes an @font-face rule for each file, preloads the files of the
 * heading ("display") and body fonts, and puts the chosen family first in the font.display and font.body
 * design tokens. The stored tokens are not changed: remove the choice and the old font stack is back.
 *
 * Stored in config.json under "fonts": {"files": [{id, media_id, family, weight, weight_to?, style}], "display": "", "body": ""}.
 */
final class Fonts
{
    public const MAX_FILES = 24;

    /** At most this many files are preloaded per role, so the head stays small. */
    private const PRELOAD_PER_ROLE = 2;

    private const STYLES = ['normal', 'italic'];

    /** @return array{files: list<array{id: string, media_id: int, family: string, weight: int, weight_to: int, style: string}>, display: string, body: string} */
    public static function stored(): array
    {
        $raw = Config::get('fonts', []);
        $raw = is_array($raw) ? $raw : [];
        $files = [];
        foreach (is_array($raw['files'] ?? null) ? $raw['files'] : [] as $file) {
            $clean = is_array($file) ? self::cleanFile($file) : null;
            if ($clean !== null) {
                $files[] = $clean;
            }
        }
        $families = array_column($files, 'family');
        $role = static fn (mixed $v): string => is_string($v) && in_array($v, $families, true) ? $v : '';
        return ['files' => $files, 'display' => $role($raw['display'] ?? ''), 'body' => $role($raw['body'] ?? '')];
    }

    /** @param array<string, mixed> $file */
    private static function cleanFile(array $file): ?array
    {
        $family = self::cleanFamily($file['family'] ?? '');
        $mediaId = (int) ($file['media_id'] ?? 0);
        if ($family === '' || $mediaId < 1) {
            return null;
        }
        $weight = (int) ($file['weight'] ?? 400);
        $weight = max(100, min(900, (int) (round($weight / 100) * 100)));
        // A variable font covers a range of weights: weight_to is the top of it (the same as weight for one weight).
        $weightTo = max($weight, min(900, (int) (round((int) ($file['weight_to'] ?? $weight) / 100) * 100)));
        $style = is_string($file['style'] ?? null) && in_array($file['style'], self::STYLES, true) ? $file['style'] : 'normal';
        $id = is_string($file['id'] ?? null) && preg_match('/^[a-z0-9]{6,20}$/', $file['id']) ? $file['id'] : substr(bin2hex(random_bytes(6)), 0, 10);
        return ['id' => $id, 'media_id' => $mediaId, 'family' => $family, 'weight' => $weight, 'weight_to' => $weightTo, 'style' => $style];
    }

    public static function cleanFamily(mixed $value): string
    {
        $family = trim((string) preg_replace('/\s+/', ' ', is_scalar($value) ? (string) $value : ''));
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9 _-]{0,59}$/', $family) === 1 ? $family : '';
    }

    /** @return array<string, mixed>|null the media row of a woff2 file */
    private static function mediaRow(int $id): ?array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row || strtolower(pathinfo((string) $row['path'], PATHINFO_EXTENSION)) !== 'woff2') {
            return null;
        }
        return $row;
    }

    /** The studio form data: registered files with their library names, and the two role choices. */
    public static function settings(): array
    {
        $stored = self::stored();
        $files = [];
        foreach ($stored['files'] as $file) {
            $row = self::mediaRow($file['media_id']);
            $files[] = $file + [
                'name' => $row ? basename((string) $row['path']) : '',
                'missing' => $row === null,
            ];
        }
        return ['files' => $files, 'display' => $stored['display'], 'body' => $stored['body']];
    }

    /** @param array<string, mixed> $body files: list of {media_id, family, weight, style}; display; body */
    public static function save(array $body): array
    {
        $files = [];
        foreach (is_array($body['files'] ?? null) ? $body['files'] : [] as $file) {
            if (!is_array($file)) {
                continue;
            }
            $clean = self::cleanFile($file);
            if ($clean === null) {
                Response::error('Each font needs a family name (letters, numbers, spaces) and a library file');
            }
            if (self::mediaRow($clean['media_id']) === null) {
                Response::error('Fonts must be .woff2 files from the library');
            }
            $files[] = $clean;
        }
        if (count($files) > self::MAX_FILES) {
            Response::error('At most ' . self::MAX_FILES . ' font files');
        }
        $families = array_column($files, 'family');
        foreach (['display', 'body'] as $role) {
            $value = trim((string) ($body[$role] ?? ''));
            if ($value !== '' && !in_array($value, $families, true)) {
                Response::error('The ' . $role . ' font must be one of the uploaded families');
            }
        }
        Config::set('fonts', [
            'files' => $files,
            'display' => trim((string) ($body['display'] ?? '')),
            'body' => trim((string) ($body['body'] ?? '')),
        ]);
        Config::save();
        return self::settings();
    }

    /**
     * Replace the registered files and the two role choices without a request (starters, import). Files that are
     * not valid are dropped, and a role that names no registered family is cleared.
     *
     * @param list<array<string, mixed>> $files
     */
    public static function install(array $files, string $display, string $body): void
    {
        $clean = [];
        foreach (array_slice($files, 0, self::MAX_FILES) as $file) {
            $one = is_array($file) ? self::cleanFile($file) : null;
            if ($one !== null) {
                $clean[] = $one;
            }
        }
        $families = array_column($clean, 'family');
        Config::set('fonts', [
            'files' => $clean,
            'display' => in_array($display, $families, true) ? $display : '',
            'body' => in_array($body, $families, true) ? $body : '',
        ]);
        Config::save();
    }

    /** @return array<string, array<string, mixed>> media id => row, for the registered files that still exist */
    private static function rows(array $stored): array
    {
        $rows = [];
        foreach ($stored['files'] as $file) {
            $row = self::mediaRow($file['media_id']);
            if ($row !== null) {
                $rows[(string) $file['media_id']] = $row;
            }
        }
        return $rows;
    }

    /** Public address of a font file. On publish the file is copied into the site. */
    private static function url(array $row, bool $preview): string
    {
        if ($preview) {
            return MediaStore::fileUrl((int) $row['id']);
        }
        MediaStore::copyToSite($row);
        return Compiler::absoluteUrl(MediaStore::publicPath((string) $row['path']));
    }

    /** @return string @font-face rules for every registered file, or '' when there are none */
    public static function css(bool $preview): string
    {
        $stored = self::stored();
        $rows = self::rows($stored);
        $out = '';
        foreach ($stored['files'] as $file) {
            $row = $rows[(string) $file['media_id']] ?? null;
            if ($row === null) {
                continue;
            }
            $out .= '@font-face { font-family: "' . $file['family'] . '"; font-style: ' . $file['style'] . '; font-weight: '
                . $file['weight'] . ($file['weight_to'] > $file['weight'] ? ' ' . $file['weight_to'] : '') . '; font-display: swap; src: url("' . self::url($row, $preview) . '") format("woff2"); }' . "\n";
        }
        return $out;
    }

    /**
     * The design tokens with the chosen families first in font.display and font.body.
     *
     * @param array<string, mixed> $tokens
     * @return array<string, mixed>
     */
    public static function applyToTokens(array $tokens): array
    {
        $stored = self::stored();
        foreach (['display', 'body'] as $role) {
            $family = $stored[$role];
            if ($family === '') {
                continue;
            }
            $font = is_array($tokens['font'] ?? null) ? $tokens['font'] : [];
            $fallback = trim((string) ($font[$role] ?? ''));
            $head = '"' . $family . '"';
            if (!str_starts_with($fallback, $head)) {
                $font[$role] = $fallback === '' ? $head : $head . ', ' . $fallback;
            }
            $tokens['font'] = $font;
        }
        return $tokens;
    }

    /** @return list<string> preload links for the display and body fonts (upright files, a few per role) */
    public static function preloadTags(bool $preview): array
    {
        $stored = self::stored();
        $rows = self::rows($stored);
        $tags = [];
        $seen = [];
        foreach (['display', 'body'] as $role) {
            if ($stored[$role] === '') {
                continue;
            }
            $count = 0;
            foreach ($stored['files'] as $file) {
                $row = $rows[(string) $file['media_id']] ?? null;
                if ($row === null || $file['family'] !== $stored[$role] || $file['style'] !== 'normal' || isset($seen[$file['id']])) {
                    continue;
                }
                if ($count++ >= self::PRELOAD_PER_ROLE) {
                    break;
                }
                $seen[$file['id']] = true;
                $href = htmlspecialchars(self::url($row, $preview), ENT_QUOTES, 'UTF-8');
                $tags[] = '<link rel="preload" as="font" type="font/woff2" href="' . $href . '" crossorigin>';
            }
        }
        return $tags;
    }
}
