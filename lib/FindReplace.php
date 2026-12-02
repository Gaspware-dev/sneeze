<?php

declare(strict_types=1);

/**
 * Find and replace across the drafts of every page and global section: block text, page titles and the
 * search/social fields. Nothing is written by a search. A replace saves a checkpoint of each page first
 * (so "Restore a draft" can undo it), edits drafts only, and leaves the live site alone until you publish.
 *
 * Block values are walked as text; keys that start with "_" (design and settings) and block types or slots
 * are never touched. Rich text is edited as its HTML, so a search for a word that is also a tag name can
 * change markup: the preview shows each hit in context.
 */
final class FindReplace
{
    public const MAX_HITS = 500;
    /** Page fields searched, key => label. */
    private const PAGE_FIELDS = [
        'title' => 'Page title',
        'seo_title' => 'Search title',
        'seo_description' => 'Search description',
        'og_title' => 'Social title',
    ];

    /**
     * @param array{case?: bool, whole?: bool, scope?: string} $opts scope: "all", "blocks" or "fields"
     * @return array{hits: list<array<string, mixed>>, total: int, pages: int, truncated: bool}
     */
    public static function search(string $needle, array $opts = []): array
    {
        $regex = self::regex($needle, $opts);
        $scope = (string) ($opts['scope'] ?? 'all');
        $hits = [];
        $total = 0;
        $pages = [];
        foreach (self::pages() as $page) {
            if ($scope !== 'blocks') {
                foreach (self::PAGE_FIELDS as $field => $label) {
                    $n = self::count($regex, (string) ($page[$field] ?? ''));
                    if ($n > 0) {
                        $total += $n;
                        $pages[$page['id']] = true;
                        if (count($hits) < self::MAX_HITS) {
                            $hits[] = self::hit($page, $label, 'field', $field, null, $regex, (string) $page[$field], $n);
                        }
                    }
                }
            }
            if ($scope === 'fields') {
                continue;
            }
            foreach (self::blocks((int) $page['id']) as $block) {
                $data = json_decode((string) $block['data_json'], true);
                if (!is_array($data)) {
                    continue;
                }
                foreach (self::leaves($data) as $path => $text) {
                    $n = self::count($regex, $text);
                    if ($n === 0) {
                        continue;
                    }
                    $total += $n;
                    $pages[$page['id']] = true;
                    if (count($hits) < self::MAX_HITS) {
                        $hits[] = self::hit($page, (string) $block['type_name'] . ' › ' . $path, 'block', $path, (int) $block['id'], $regex, $text, $n);
                    }
                }
            }
        }
        return ['hits' => $hits, 'total' => $total, 'pages' => count($pages), 'truncated' => $total > count($hits)];
    }

    /**
     * Replace in the chosen hits, or everywhere when none are chosen.
     *
     * @param array{case?: bool, whole?: bool, scope?: string} $opts
     * @param list<string> $only hit keys ("page:ID:field:NAME" or "block:ID:PATH") from search(); empty means all
     * @return array{replaced: int, pages: int}
     */
    public static function replace(string $needle, string $replacement, array $opts, array $only, ?int $userId): array
    {
        if (mb_strlen($replacement) > 2000) {
            Response::error('The replacement is too long (2000 characters at most)');
        }
        $regex = self::regex($needle, $opts);
        $scope = (string) ($opts['scope'] ?? 'all');
        $want = $only === [] ? null : array_flip($only);
        $swap = static fn (string $text): array => self::swap($regex, $replacement, $text);
        $pdo = Database::pdo();
        $replaced = 0;
        $touched = [];
        $pdo->beginTransaction();
        try {
            foreach (self::pages() as $page) {
                $pageId = (int) $page['id'];
                $changes = [];
                if ($scope !== 'blocks') {
                    foreach (self::PAGE_FIELDS as $field => $_) {
                        if ($want !== null && !isset($want["page:{$pageId}:field:{$field}"])) {
                            continue;
                        }
                        [$new, $n] = $swap((string) ($page[$field] ?? ''));
                        if ($n > 0) {
                            $changes[] = ['field', $field, $new, $n];
                        }
                    }
                }
                $blockChanges = [];
                if ($scope !== 'fields') {
                    foreach (self::blocks($pageId) as $block) {
                        $data = json_decode((string) $block['data_json'], true);
                        if (!is_array($data)) {
                            continue;
                        }
                        $n = 0;
                        $walk = static function (array $node, string $prefix) use (&$walk, $swap, $want, $block, &$n): array {
                            foreach ($node as $key => $value) {
                                if (is_string($key) && str_starts_with($key, '_')) {
                                    continue;
                                }
                                $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
                                if (is_array($value)) {
                                    $node[$key] = $walk($value, $path);
                                } elseif (is_string($value) && ($want === null || isset($want['block:' . (int) $block['id'] . ':' . $path]))) {
                                    [$new, $count] = $swap($value);
                                    if ($count > 0) {
                                        $node[$key] = $new;
                                        $n += $count;
                                    }
                                }
                            }
                            return $node;
                        };
                        $new = $walk($data, '');
                        if ($n > 0) {
                            $blockChanges[] = [(int) $block['id'], $new, $n];
                        }
                    }
                }
                if ($changes === [] && $blockChanges === []) {
                    continue;
                }
                PageHistory::checkpoint($pageId, 'manual', $userId, 'Before find and replace', true);
                foreach ($changes as [, $field, $new, $n]) {
                    $pdo->prepare("UPDATE pages SET {$field} = ?, updated_at = datetime('now') WHERE id = ?")->execute([$new, $pageId]);
                    $replaced += $n;
                }
                foreach ($blockChanges as [$blockId, $data, $n]) {
                    $pdo->prepare('UPDATE page_blocks SET data_json = ? WHERE id = ?')->execute([Json::encode($data), $blockId]);
                    $replaced += $n;
                }
                $pdo->prepare("UPDATE pages SET updated_at = datetime('now') WHERE id = ?")->execute([$pageId]);
                $touched[$pageId] = true;
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return ['replaced' => $replaced, 'pages' => count($touched)];
    }

    // ---- Helpers -----------------------------------------------------------------------------

    /** @param array<string, mixed> $opts */
    private static function regex(string $needle, array $opts): string
    {
        if ($needle === '' || mb_strlen($needle) > 200) {
            Response::error('Type what to find (200 characters at most)');
        }
        $pattern = preg_quote($needle, '/');
        if (!empty($opts['whole'])) {
            $pattern = '(?<![\p{L}\p{N}_])' . $pattern . '(?![\p{L}\p{N}_])';
        }
        return '/' . $pattern . '/u' . (!empty($opts['case']) ? '' : 'i');
    }

    private static function count(string $regex, string $text): int
    {
        return $text === '' ? 0 : (int) preg_match_all($regex, $text);
    }

    /** @return array{0: string, 1: int} */
    private static function swap(string $regex, string $replacement, string $text): array
    {
        if ($text === '') {
            return [$text, 0];
        }
        $n = 0;
        $out = preg_replace_callback($regex, static function () use ($replacement): string {
            return $replacement;
        }, $text, -1, $n);
        return [$out ?? $text, $n];
    }

    /** @return list<array<string, mixed>> pages and global sections that are not archived */
    private static function pages(): array
    {
        return Database::pdo()->query(
            'SELECT id, kind, title, slug, seo_title, seo_description, og_title FROM pages WHERE archived_at IS NULL ORDER BY kind, title'
        )->fetchAll();
    }

    /** @return list<array<string, mixed>> */
    private static function blocks(int $pageId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT b.id, b.data_json, t.name AS type_name FROM page_blocks b JOIN block_types t ON t.id = b.block_type_id WHERE b.page_id = ? ORDER BY b.id'
        );
        $stmt->execute([$pageId]);
        return $stmt->fetchAll();
    }

    /**
     * Every string in a block's data, by dotted path.
     *
     * @param array<mixed> $node
     * @return array<string, string>
     */
    private static function leaves(array $node, string $prefix = ''): array
    {
        $out = [];
        foreach ($node as $key => $value) {
            if (is_string($key) && str_starts_with($key, '_')) {
                continue;
            }
            $path = $prefix === '' ? (string) $key : $prefix . '.' . $key;
            if (is_array($value)) {
                $out += self::leaves($value, $path);
            } elseif (is_string($value) && $value !== '') {
                $out[$path] = $value;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private static function hit(array $page, string $where, string $type, string $name, ?int $blockId, string $regex, string $text, int $count): array
    {
        $plain = trim(preg_replace('/\s+/u', ' ', html_entity_decode(strip_tags($text))) ?? $text);
        $at = preg_match($regex, $plain, $m, PREG_OFFSET_CAPTURE) ? (int) $m[0][1] : 0;
        $start = max(0, mb_strlen(substr($plain, 0, $at)) - 40);
        $snippet = mb_substr($plain, $start, 120);
        return [
            'key' => $type === 'block' ? 'block:' . $blockId . ':' . $name : 'page:' . $page['id'] . ':field:' . $name,
            'page_id' => (int) $page['id'],
            'page_title' => (string) $page['title'],
            'page_kind' => (string) $page['kind'],
            'where' => $where,
            'snippet' => ($start > 0 ? '…' : '') . $snippet . (mb_strlen($plain) > $start + 120 ? '…' : ''),
            'count' => $count,
        ];
    }
}
