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
        $raw = Config::get(ConfigKeys::FONTS, []);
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

    /** Test hook: fn(string $url): string returns the body of a Google Fonts URL. */
    public static ?\Closure $fetcher = null;

    private const GOOGLE_HOSTS = ['fonts.googleapis.com', 'fonts.gstatic.com'];

    private static function fetchGoogle(string $url): string
    {
        if (self::$fetcher !== null) {
            return (string) (self::$fetcher)($url);
        }
        $res = PluginHttp::request(self::GOOGLE_HOSTS, 'GET', $url, [
            'timeout' => 30,
            // Without a browser User-Agent Google answers with .ttf files instead of .woff2.
            'headers' => ['User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/124.0 Safari/537.36'],
        ]);
        if ($res['status'] !== 200) {
            throw new PluginException('Google Fonts answered ' . $res['status']);
        }
        return $res['body'];
    }

    /**
     * Download a Google Fonts family into the media library and register it, so pages stop loading it from
     * Google. Only the "latin" part is fetched unless $subsets adds more (latin-ext, cyrillic, greek, vietnamese).
     *
     * @param list<int> $weights
     * @param list<string> $subsets
     * @return array<string, mixed> the studio form data
     */
    public static function importGoogle(string $family, array $weights, bool $italic, array $subsets, int $userId): array
    {
        $family = self::cleanFamily($family);
        if ($family === '') {
            Response::error('Enter a Google Fonts family name, like Inter or Playfair Display');
        }
        $weights = array_values(array_unique(array_filter(array_map(static fn ($w): int => max(100, min(900, (int) (round((int) $w / 100) * 100))), $weights))));
        $weights = $weights !== [] ? array_slice($weights, 0, 6) : [400];
        sort($weights);
        $allowed = ['latin', 'latin-ext', 'cyrillic', 'cyrillic-ext', 'greek', 'vietnamese'];
        $subsets = array_values(array_intersect($allowed, array_map('strval', $subsets ?: ['latin'])));
        $subsets = $subsets !== [] ? $subsets : ['latin'];
        $spec = [];
        foreach ($weights as $w) {
            $spec[] = '0,' . $w;
            if ($italic) {
                $spec[] = '1,' . $w;
            }
        }
        sort($spec);
        $css = self::fetchGoogle('https://fonts.googleapis.com/css2?family=' . str_replace('%20', '+', rawurlencode($family)) . ':ital,wght@' . implode(';', $spec) . '&display=swap');
        $faces = [];
        if (preg_match_all('#/\*\s*([a-z-]+)\s*\*/\s*@font-face\s*\{([^}]*)\}#i', $css, $m, PREG_SET_ORDER)) {
            foreach ($m as $face) {
                if (!in_array($face[1], $subsets, true)) {
                    continue;
                }
                if (preg_match('/font-style:\s*(normal|italic)/', $face[2], $st) && preg_match('/font-weight:\s*(\d{3})/', $face[2], $wt)
                    && preg_match('#url\((https://fonts\.gstatic\.com/[^)\s]+\.woff2)\)#', $face[2], $u)) {
                    $faces[] = ['subset' => $face[1], 'style' => $st[1], 'weight' => (int) $wt[1], 'url' => $u[1]];
                }
            }
        }
        if ($faces === []) {
            Response::error('Google Fonts has no family called ' . $family . ' with those weights');
        }
        $store = new MediaStore();
        $stored = self::stored();
        $files = $stored['files'];
        $tmpDir = sys_get_temp_dir();
        foreach ($faces as $face) {
            $data = self::fetchGoogle($face['url']);
            if (strncmp($data, 'wOF2', 4) !== 0) {
                continue;
            }
            $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '-', $family) ?? 'font');
            $name = $slug . '-' . $face['weight'] . ($face['style'] === 'italic' ? 'i' : '') . ($face['subset'] === 'latin' ? '' : '-' . $face['subset']) . '.woff2';
            $tmp = tempnam($tmpDir, 'szf');
            file_put_contents($tmp, $data);
            $item = $store->ingest($tmp, $name, $userId);
            @unlink($tmp);
            if (!$item || self::mediaRow((int) $item['id']) === null) {
                continue;
            }
            $files[] = self::cleanFile(['family' => $family, 'media_id' => (int) $item['id'], 'weight' => $face['weight'], 'style' => $face['style']]) ?? [];
        }
        $files = array_values(array_filter($files));
        if (count($files) > self::MAX_FILES) {
            Response::error('At most ' . self::MAX_FILES . ' font files. Remove some first.');
        }
        Config::set(ConfigKeys::FONTS, ['files' => $files, 'display' => $stored['display'], 'body' => $stored['body']]);
        Config::save();
        return self::settings();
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
        Config::set(ConfigKeys::FONTS, [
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
        Config::set(ConfigKeys::FONTS, [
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

    /**
     * The file a browser would pick for a weight (CSS font matching): the exact weight, else for under 400 the
     * next lighter then heavier, for over 500 the next heavier then lighter, and 400 and 500 look at each other first.
     *
     * @param list<array<string, mixed>> $set files of one family and style
     * @return array<string, mixed>|null
     */
    private static function nearest(array $set, int $w): ?array
    {
        foreach ($set as $f) {
            if ($w >= $f['weight'] && $w <= $f['weight_to']) {
                return $f;
            }
        }
        $lighter = array_values(array_filter($set, static fn (array $f): bool => $f['weight_to'] < $w));
        usort($lighter, static fn (array $a, array $b): int => $b['weight_to'] <=> $a['weight_to']);
        $heavier = array_values(array_filter($set, static fn (array $f): bool => $f['weight'] > $w));
        usort($heavier, static fn (array $a, array $b): int => $a['weight'] <=> $b['weight']);
        if ($w === 400 || $w === 500) {
            $near = array_values(array_filter($heavier, static fn (array $f): bool => $f['weight'] <= 500));
            return $near[0] ?? $lighter[0] ?? $heavier[0] ?? null;
        }
        return $w < 400 ? ($lighter[0] ?? $heavier[0] ?? null) : ($heavier[0] ?? $lighter[0] ?? null);
    }

    /**
     * Which registered font files the site's pages most likely use, so unused ones can be removed (each one
     * is a download for visitors). A heuristic, read from the compiled pages: weights come from font-weight
     * in the page CSS and inline styles, plus 400 always and 700 where there are headings, bold text or table
     * headers; italics from <em>, <i>, <cite> and font-style. The browser picks the nearest weight a family has.
     *
     * @return array{files: list<array<string, mixed>>, weights: list<int>, italic: bool, pages: int, unused_bytes: int}
     */
    public static function usageReport(): array
    {
        $stored = self::stored();
        $rows = self::rows($stored);
        $weights = [400 => true];
        $italic = false;
        $text = '';
        $pages = 0;
        if ($stored['files'] !== []) {
            foreach (PageRepository::active() as $page) {
                try {
                    $html = (new Compiler())->compilePage((int) $page['id'], true);
                } catch (Throwable) {
                    continue;
                }
                $pages++;
                $css = '';
                if (preg_match_all('~<style\b[^>]*>(.*?)</style>~is', $html, $m) > 0) {
                    $css = preg_replace('~@font-face\s*\{[^}]*\}~i', '', implode("\n", $m[1])) ?? '';
                }
                preg_match_all('~\sstyle="([^"]*)"~i', $html, $inline);
                $text .= "\n" . $css . "\n" . implode("\n", $inline[1]);
                if (preg_match('~<(h[1-6]|b|strong|th|dt)[\s>]~i', $html) === 1) {
                    $weights[700] = true;
                }
                if (preg_match('~<(em|i|cite|dfn)[\s>]~i', $html) === 1) {
                    $italic = true;
                }
                $text .= "\n" . strip_tags($html, '');
            }
            if (preg_match_all('~font-weight\s*:\s*([a-z0-9]+)~i', $text, $fw) > 0) {
                foreach ($fw[1] as $w) {
                    $w = strtolower($w);
                    $n = ctype_digit($w) ? (int) $w : ['bold' => 700, 'bolder' => 700, 'normal' => 400, 'lighter' => 300][$w] ?? 0;
                    if ($n >= 100 && $n <= 900) {
                        $weights[(int) (round($n / 100) * 100)] = true;
                    }
                }
            }
            if (preg_match_all('~\bfont\s*:\s*[^;}"]*?\b([1-9]00|bold)\b~i', $text, $sh) > 0) {
                foreach ($sh[1] as $w) {
                    $weights[strtolower($w) === 'bold' ? 700 : (int) $w] = true;
                }
            }
            if (preg_match('~font-style\s*:\s*(italic|oblique)~i', $text) === 1) {
                $italic = true;
            }
        }
        ksort($weights);
        $wanted = array_keys($weights);
        $roleFamilies = array_filter([$stored['display'], $stored['body']]);
        $used = [];
        $reason = [];
        foreach (array_unique(array_column($stored['files'], 'family')) as $family) {
            $inUse = in_array($family, $roleFamilies, true) || stripos($text, $family) !== false;
            foreach (['normal', 'italic'] as $style) {
                $set = array_values(array_filter($stored['files'], static fn (array $f): bool => $f['family'] === $family && $f['style'] === $style));
                if ($set === []) {
                    continue;
                }
                foreach ($set as $f) {
                    $reason[$f['id']] = !$inUse ? 'No page or heading/body choice uses this family'
                        : ($style === 'italic' && !$italic ? 'No page uses italic text' : 'No page seems to use this weight');
                }
                if (!$inUse || ($style === 'italic' && !$italic)) {
                    continue;
                }
                foreach ($wanted as $w) {
                    $best = self::nearest($set, $w);
                    if ($best !== null) {
                        $used[$best['id']] = true;
                    }
                }
            }
        }
        $files = [];
        $unused = 0;
        foreach ($stored['files'] as $f) {
            $row = $rows[(string) $f['media_id']] ?? null;
            $bytes = $row ? (int) $row['size'] : 0;
            $isUsed = isset($used[$f['id']]);
            if (!$isUsed) {
                $unused += $bytes;
            }
            $files[] = ['id' => $f['id'], 'family' => $f['family'], 'weight' => $f['weight'], 'weight_to' => $f['weight_to'], 'style' => $f['style'],
                'bytes' => $bytes, 'used' => $isUsed, 'why' => $isUsed ? '' : ($reason[$f['id']] ?? '')];
        }
        return ['files' => $files, 'weights' => $wanted, 'italic' => $italic, 'pages' => $pages, 'unused_bytes' => $unused];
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
