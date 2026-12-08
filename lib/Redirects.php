<?php

declare(strict_types=1);

/**
 * Settings → Redirects: old addresses that answer with a real HTTP redirect (301 by default).
 *
 * Rows live in the `redirects` table. Whenever they change, a managed block between
 * BEGIN/END markers is rewritten inside the site's .htaccess; ServerConfig::rules() then
 * translates that block for nginx, Caddy and Traefik like any other redirect. Addresses are
 * stored relative to the site (`/old-page`), so changing the site's web base does not break them.
 * A renamed page adds its own row on publish, next to the small redirect page Publisher writes.
 */
class Redirects
{
    public const BEGIN = '# BEGIN Sneeze redirects (managed by the studio, edits here are overwritten)';
    public const END = '# END Sneeze redirects';
    public const STATUSES = [301, 302, 307, 308, 410];
    public const MAX_IMPORT_ROWS = 5000;
    public const MAX_IMPORT_BYTES = 1048576;
    /** Written into the static redirect pages, so Sneeze only ever touches files it made itself. */
    public const STATIC_MARKER = '<!-- sneeze-redirect -->';

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS redirects (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    from_path TEXT NOT NULL UNIQUE,
    to_url TEXT NOT NULL DEFAULT '',
    status INTEGER NOT NULL DEFAULT 301,
    source TEXT NOT NULL DEFAULT 'manual',
    page_id INTEGER,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
    }

    /**
     * Stored rows plus the rules plugins add through the redirects.rules filter (API 7). Rule rows have id 0 and
     * source "rule". A rule for an address that already has a stored row is ignored, so the studio list wins.
     *
     * @return list<array<string, mixed>>
     */
    public static function effective(): array
    {
        $rows = self::all();
        $taken = array_column($rows, 'from_path');
        $raw = PluginHooks::filter('redirects.rules', [], []);
        foreach (is_array($raw) ? $raw : [] as $rule) {
            if (!is_array($rule)) {
                continue;
            }
            try {
                $status = self::normalizeStatus($rule['status'] ?? 301);
                $from = self::normalizeFrom((string) ($rule['from'] ?? ''));
                $to = self::normalizeTo((string) ($rule['to'] ?? ''), $status);
            } catch (InvalidArgumentException) {
                continue;
            }
            if (in_array($from, $taken, true) || self::pageLivesAt($from)) {
                continue;
            }
            $taken[] = $from;
            $rows[] = ['id' => 0, 'from_path' => $from, 'to_url' => $to, 'status' => $status, 'source' => 'rule', 'page_id' => null];
        }
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public static function all(): array
    {
        $rows = Database::pdo()->query('SELECT * FROM redirects ORDER BY from_path')->fetchAll();
        return array_map(static function (array $row): array {
            $row['id'] = (int) $row['id'];
            $row['status'] = (int) $row['status'];
            $row['page_id'] = $row['page_id'] === null ? null : (int) $row['page_id'];
            return $row;
        }, $rows);
    }

    /** @return array<string, mixed>|null */
    public static function findByFrom(string $from): ?array
    {
        foreach (self::all() as $row) {
            if ($row['from_path'] === $from) {
                return $row;
            }
        }
        return null;
    }

    /** @return array<string, mixed>|null */
    public static function find(int $id): ?array
    {
        foreach (self::all() as $row) {
            if ($row['id'] === $id) {
                return $row;
            }
        }
        return null;
    }

    // ---- Normalising -----------------------------------------------------------------------

    /**
     * Site-relative old address: "/old-page". Accepts a full URL or a path under the site's
     * web base, drops the query and fragment, a trailing slash and a trailing ".html".
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeFrom(string $value): string
    {
        $value = trim($value);
        $value = (string) preg_replace('#^https?://[^/]+#i', '', $value);
        $value = (string) preg_replace('#[?\#].*$#', '', $value);
        if ($value === '') {
            throw new InvalidArgumentException('The old address is empty.');
        }
        $base = Config::siteWebBase();
        if ($base !== '/' && str_starts_with($value, $base)) {
            $value = '/' . substr($value, strlen($base));
        }
        if ($value[0] !== '/') {
            $value = '/' . $value;
        }
        $value = (string) preg_replace('#/{2,}#', '/', $value);
        if (preg_match('#^/[A-Za-z0-9._~%/-]*$#', $value) !== 1) {
            throw new InvalidArgumentException('The old address may only use letters, digits and . _ ~ % - /');
        }
        foreach (explode('/', $value) as $part) {
            if ($part === '..') {
                throw new InvalidArgumentException('The old address may not contain "..".');
            }
        }
        $value = rtrim($value, '/');
        $value = (string) preg_replace('#\.html$#i', '', $value);
        if ($value === '' || $value === '/') {
            throw new InvalidArgumentException('The home page cannot be redirected.');
        }
        return $value;
    }

    /**
     * New address: a site-relative path ("/new-page", "/new-page#team") or an http(s) URL.
     * Empty is only allowed for 410 Gone.
     *
     * @throws InvalidArgumentException
     */
    public static function normalizeTo(string $value, int $status): string
    {
        $value = trim($value);
        if ($status === 410) {
            return '';
        }
        if ($value === '') {
            throw new InvalidArgumentException('The new address is empty.');
        }
        if (preg_match('#^https?://[^\s"\'<>\\\\]+$#i', $value) === 1) {
            return $value;
        }
        if (
            preg_match('#^(/|[A-Za-z0-9])[^\s"\'<>\\\\]*$#', $value) !== 1
            || preg_match('#^[A-Za-z][A-Za-z0-9+.-]*:#', $value) === 1
            || str_starts_with($value, '//')
        ) {
            throw new InvalidArgumentException('The new address must be a path such as /new-page or a full http(s) URL.');
        }
        if ($value[0] !== '/') {
            $value = '/' . $value;
        }
        $base = Config::siteWebBase();
        if ($base !== '/' && str_starts_with($value, $base)) {
            $value = '/' . substr($value, strlen($base));
        }
        return $value;
    }

    /** @throws InvalidArgumentException */
    public static function normalizeStatus(mixed $value): int
    {
        $status = $value === null || $value === '' ? 301 : (int) $value;
        if (!in_array($status, self::STATUSES, true)) {
            throw new InvalidArgumentException('Status must be one of ' . implode(', ', self::STATUSES) . '.');
        }
        return $status;
    }

    /** Path part of a stored target, without "#fragment", for loop checks. */
    private static function targetPath(string $to): string
    {
        return self::stripHtml((string) preg_replace('#[?\#].*$#', '', $to));
    }

    private static function stripHtml(string $path): string
    {
        $path = (string) preg_replace('#\.html$#i', '', $path);
        return $path === '' ? '/' : (strlen($path) > 1 ? rtrim($path, '/') : $path);
    }

    // ---- Writing ---------------------------------------------------------------------------

    /**
     * Create or replace the redirect at one address.
     *
     * @return array{row: array<string, mixed>, created: bool}
     * @throws InvalidArgumentException
     */
    public static function upsert(string $from, string $to, mixed $status = 301, string $source = 'manual', ?int $pageId = null, bool $replace = true): array
    {
        $code = self::normalizeStatus($status);
        $from = self::normalizeFrom($from);
        $to = self::normalizeTo($to, $code);
        if ($code !== 410 && self::targetPath($to) === $from && !preg_match('#^https?://#i', $to)) {
            throw new InvalidArgumentException('The old and new address are the same.');
        }
        if (self::pageLivesAt($from)) {
            throw new InvalidArgumentException('A published page lives at ' . $from . '. Rename or unpublish the page first.');
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id FROM redirects WHERE from_path = ?');
        $stmt->execute([$from]);
        $existing = $stmt->fetchColumn();
        if ($existing !== false && !$replace) {
            throw new InvalidArgumentException('There is already a redirect from ' . $from . '.');
        }
        if ($existing === false) {
            $pdo->prepare('INSERT INTO redirects (from_path, to_url, status, source, page_id) VALUES (?, ?, ?, ?, ?)')
                ->execute([$from, $to, $code, $source, $pageId]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $id = (int) $existing;
            $pdo->prepare('UPDATE redirects SET to_url = ?, status = ?, source = ?, page_id = ? WHERE id = ?')
                ->execute([$to, $code, $source, $pageId, $id]);
        }
        return ['row' => self::find($id) ?? [], 'created' => $existing === false];
    }

    /** @throws InvalidArgumentException */
    public static function update(int $id, string $from, string $to, mixed $status): array
    {
        if (self::find($id) === null) {
            throw new InvalidArgumentException('Unknown redirect.');
        }
        $code = self::normalizeStatus($status);
        $from = self::normalizeFrom($from);
        $to = self::normalizeTo($to, $code);
        if ($code !== 410 && self::targetPath($to) === $from && !preg_match('#^https?://#i', $to)) {
            throw new InvalidArgumentException('The old and new address are the same.');
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id FROM redirects WHERE from_path = ? AND id != ?');
        $stmt->execute([$from, $id]);
        if ($stmt->fetchColumn() !== false) {
            throw new InvalidArgumentException('There is already a redirect from ' . $from . '.');
        }
        if (self::pageLivesAt($from)) {
            throw new InvalidArgumentException('A published page lives at ' . $from . '. Rename or unpublish the page first.');
        }
        $before = self::find($id);
        $pdo->prepare("UPDATE redirects SET from_path = ?, to_url = ?, status = ?, source = 'manual' WHERE id = ?")
            ->execute([$from, $to, $code, $id]);
        if ($before !== null && $before['from_path'] !== $from) {
            self::removeStatic((string) $before['from_path']);
        }
        return self::find($id) ?? [];
    }

    public static function delete(int $id): void
    {
        $row = self::find($id);
        Database::pdo()->prepare('DELETE FROM redirects WHERE id = ?')->execute([$id]);
        if ($row !== null) {
            self::removeStatic((string) $row['from_path']);
        }
    }

    // ---- Static fallback -------------------------------------------------------------------

    /**
     * Redirects also leave a small HTML page at the old address, so they keep working when only the static
     * files are deployed (no .htaccess, no server rules). A page Sneeze did not write is never replaced.
     */
    public static function staticPath(string $from): string
    {
        return Compiler::outputPath(ltrim($from, '/'));
    }

    /** @param array<string, mixed> $row */
    public static function staticHtml(array $row): string
    {
        $to = (string) $row['to_url'];
        if (preg_match('#^https?://#i', $to) === 1) {
            $href = $to;
        } else {
            [$path, $fragment] = array_pad(explode('#', $to, 2), 2, '');
            $path = trim($path, '/');
            $target = $path === '' ? 'index.html' : (str_contains(basename($path), '.') ? $path : $path . '.html');
            $href = Publisher::relativeUrlTo(self::staticPath((string) $row['from_path']), $target) . ($fragment !== '' ? '#' . $fragment : '');
        }
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $canonical = preg_match('#^https?://#i', $to) === 1 ? $to : SiteFiles::absolute(Compiler::absoluteUrl($to));
        return "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n" . self::STATIC_MARKER . "\n"
            . "<title>Moved</title>\n<meta name=\"robots\" content=\"noindex\">\n"
            . '<link rel="canonical" href="' . $e($canonical) . "\">\n"
            . '<meta http-equiv="refresh" content="0; url=' . $e($href) . "\">\n"
            . "</head>\n<body>\n<p>This page has moved to <a href=\"" . $e($href) . '">' . $e($href) . "</a>.</p>\n</body>\n</html>\n";
    }

    /** Write the static redirect page of every 3xx row. Never throws; a 410 has no static equivalent. */
    public static function syncStatic(): void
    {
        $root = Config::siteRoot();
        if ($root === '' || !is_dir($root) || !is_writable($root)) {
            return;
        }
        $publisher = new Publisher();
        $ruleFiles = [];
        foreach (self::effective() as $row) {
            // Renames keep or drop their small redirect page as the publisher was told; they are not written here.
            if ($row['status'] === 410 || (string) $row['to_url'] === '' || $row['source'] === 'rename') {
                continue;
            }
            $path = self::staticPath((string) $row['from_path']);
            try {
                $existing = $publisher->siteFile($path);
                if ($existing !== null && is_file($existing) && !str_contains((string) file_get_contents($existing), self::STATIC_MARKER)) {
                    continue;
                }
                $publisher->writeSiteFile($path, self::staticHtml($row));
                if ($row['source'] === 'rule') {
                    $ruleFiles[$path] = true;
                    PluginOutputs::declare($path, 'generated:redirect-rules');
                }
            } catch (Throwable) {
                // The redirect still works through the server rules.
            }
        }
        // A rule a plugin stopped adding leaves no page behind.
        foreach (PluginOutputs::pathsFor('redirect-rules') as $path) {
            if (!isset($ruleFiles[$path])) {
                self::removeStatic('/' . preg_replace('#\.html$#', '', $path));
                PluginOutputs::release($path);
            }
        }
    }

    /** Remove the static redirect page of an address, when Sneeze wrote it. */
    public static function removeStatic(string $from): void
    {
        try {
            $publisher = new Publisher();
            $path = self::staticPath($from);
            $existing = $publisher->siteFile($path);
            if ($existing !== null && is_file($existing) && str_contains((string) file_get_contents($existing), self::STATIC_MARKER)) {
                $publisher->removeSiteFile($path);
            }
        } catch (Throwable) {
            // A stray file is harmless.
        }
    }

    /** A published page's live file would be shadowed by a redirect from its own address. */
    private static function pageLivesAt(string $from): bool
    {
        $slug = ltrim($from, '/');
        $stmt = Database::pdo()->prepare(
            'SELECT 1 FROM pages WHERE published_slug = ? AND archived_at IS NULL LIMIT 1'
        );
        $stmt->execute([$slug]);
        return $stmt->fetchColumn() !== false;
    }

    // ---- Page renames ----------------------------------------------------------------------

    /**
     * A page is now live at $newSlug. Redirects from that address no longer apply.
     */
    public static function pageNowLiveAt(string $newSlug): void
    {
        $slug = trim($newSlug, '/');
        $path = ($slug === '' || $slug === 'index') ? '/' : '/' . $slug;
        Database::pdo()->prepare('DELETE FROM redirects WHERE from_path = ?')->execute([$path]);
    }

    /**
     * A published page moved from $oldSlug to $newSlug: add a 301 from the old address and
     * repoint redirects that already led to the old address, so visitors never go through a chain.
     * Returns true when the table changed.
     */
    public static function pageRenamed(int $pageId, string $oldSlug, string $newSlug): bool
    {
        $old = '/' . trim($oldSlug, '/');
        $new = trim($newSlug, '/');
        $newPath = ($new === '' || $new === 'index') ? '/' : '/' . $new;
        if ($old === '/' || $old === '/index' || $old === $newPath) {
            return false;
        }
        $to = '/' . Compiler::outputPath($newSlug);
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM redirects WHERE from_path = ?')->execute([$newPath]);
        foreach (self::all() as $row) {
            if ($row['status'] !== 410 && self::targetPath((string) $row['to_url']) === $old) {
                $pdo->prepare('UPDATE redirects SET to_url = ? WHERE id = ?')->execute([$to, $row['id']]);
            }
        }
        $pdo->prepare(
            "INSERT INTO redirects (from_path, to_url, status, source, page_id) VALUES (?, ?, 301, 'rename', ?)
             ON CONFLICT(from_path) DO UPDATE SET to_url = excluded.to_url, status = 301, source = 'rename', page_id = excluded.page_id"
        )->execute([$old, $to, $pageId]);
        return true;
    }

    // ---- CSV -------------------------------------------------------------------------------

    public static function toCsv(): string
    {
        $out = fopen('php://temp', 'w+');
        fputcsv($out, ['from', 'to', 'status'], ',', '"', '');
        foreach (self::all() as $row) {
            fputcsv($out, [$row['from_path'], $row['to_url'], $row['status']], ',', '"', '');
        }
        rewind($out);
        return (string) stream_get_contents($out);
    }

    /**
     * Import "from,to,status" rows. A header row, a ";" or tab separator and a missing status
     * (301) are accepted. Existing addresses are replaced.
     *
     * @return array{added: int, updated: int, skipped: list<array{line: int, reason: string}>}
     * @throws InvalidArgumentException
     */
    public static function importCsv(string $csv): array
    {
        if (strlen($csv) > self::MAX_IMPORT_BYTES) {
            throw new InvalidArgumentException('The CSV is larger than ' . (self::MAX_IMPORT_BYTES / 1024) . ' KB.');
        }
        $csv = (string) preg_replace('/^\xEF\xBB\xBF/', '', str_replace(["\r\n", "\r"], "\n", $csv));
        if (!mb_check_encoding($csv, 'UTF-8')) {
            throw new InvalidArgumentException('The CSV is not valid UTF-8.');
        }
        $firstLine = strtok($csv, "\n") ?: '';
        $delimiter = ',';
        foreach (["\t", ';'] as $candidate) {
            if (substr_count($firstLine, $candidate) > substr_count($firstLine, $delimiter)) {
                $delimiter = $candidate;
            }
        }

        $handle = fopen('php://temp', 'w+');
        fwrite($handle, $csv);
        rewind($handle);
        $added = 0;
        $updated = 0;
        $skipped = [];
        $line = 0;
        $rows = 0;
        $pdo = Database::pdo();
        $pdo->beginTransaction();
        try {
            while (($cells = fgetcsv($handle, 0, $delimiter, '"', '')) !== false) {
                $line++;
                if ($cells === [null] || trim(implode('', array_map('strval', $cells))) === '') {
                    continue;
                }
                $cells = array_map(static fn ($c): string => trim((string) $c), $cells);
                if ($line === 1 && in_array(strtolower($cells[0]), ['from', 'source', 'old', 'old url', 'old_url', 'url'], true)) {
                    continue;
                }
                if (++$rows > self::MAX_IMPORT_ROWS) {
                    throw new InvalidArgumentException('More than ' . self::MAX_IMPORT_ROWS . ' rows. Split the file.');
                }
                try {
                    $result = self::upsert($cells[0], $cells[1] ?? '', $cells[2] ?? '', 'import');
                    $result['created'] ? $added++ : $updated++;
                } catch (InvalidArgumentException $e) {
                    $skipped[] = ['line' => $line, 'reason' => $e->getMessage()];
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        } finally {
            fclose($handle);
        }
        return ['added' => $added, 'updated' => $updated, 'skipped' => $skipped];
    }

    // ---- .htaccess -------------------------------------------------------------------------

    /** The managed .htaccess block for the current rows, or '' when there are none. */
    public static function htaccessBlock(): string
    {
        $rows = self::effective();
        if (!$rows) {
            return '';
        }
        $base = Config::siteWebBase();
        $prefix = $base === '/' ? '' : rtrim($base, '/');
        $lines = [self::BEGIN];
        foreach ($rows as $row) {
            $from = (string) $row['from_path'];
            $pattern = '^' . preg_replace('#[.+*?\[\](){}|^$\\\\]#', '\\\\$0', $prefix . $from) . '(?:\.html)?/?$';
            $to = (string) $row['to_url'];
            if ($row['status'] !== 410 && $to !== '' && $to[0] === '/') {
                $to = $prefix . $to;
            }
            $lines[] = 'RedirectMatch ' . $row['status'] . ' ' . $pattern . ($row['status'] === 410 ? '' : ' ' . $to);
        }
        $lines[] = self::END;
        return implode("\n", $lines) . "\n";
    }

    /** $content with its managed block replaced (or added, or removed when there are no rows). */
    public static function mergeBlock(string $content, string $block): string
    {
        $pattern = '/^' . preg_quote(self::BEGIN, '/') . '\n.*?^' . preg_quote(self::END, '/') . '\n?/ms';
        if (preg_match($pattern, $content) === 1) {
            $content = (string) preg_replace_callback($pattern, static fn (): string => $block, $content, 1);
            return $content;
        }
        if ($block === '') {
            return $content;
        }
        $content = rtrim($content, "\n");
        return ($content === '' ? '' : $content . "\n\n") . $block;
    }

    /**
     * Write the managed block into the site's .htaccess. Never throws: the rows are saved
     * either way, and the result says whether the server file is up to date.
     *
     * @return array{ok: bool, message: string}
     */
    public static function sync(): array
    {
        self::syncStatic();
        $block = self::htaccessBlock();
        $path = ServerConfig::htaccessPath();
        $current = is_file($path) ? (string) file_get_contents($path) : '';
        if (!is_file($path) && $block === '') {
            return ['ok' => true, 'message' => ''];
        }
        $merged = self::mergeBlock(str_replace(["\r\n", "\r"], "\n", $current), $block);
        if (trim($merged) === trim(str_replace(["\r\n", "\r"], "\n", $current))) {
            return ['ok' => true, 'message' => ''];
        }
        try {
            ServerConfig::save($merged);
        } catch (InvalidArgumentException | RuntimeException $e) {
            return ['ok' => false, 'message' => 'Saved, but .htaccess was not updated: ' . $e->getMessage()];
        }
        return ['ok' => true, 'message' => ''];
    }

    /** @return array<string, mixed> */
    public static function payload(?array $sync = null, ?array $import = null): array
    {
        $htaccess = ServerConfig::htaccessPath();
        $out = [
            'redirects' => self::all(),
            'htaccess_writable' => is_file($htaccess) ? is_writable($htaccess) : is_writable(dirname($htaccess)),
            'sync' => $sync ?? ['ok' => true, 'message' => ''],
        ];
        if ($import !== null) {
            $out['import'] = $import;
        }
        return $out;
    }
}
