<?php

declare(strict_types=1);

/**
 * Global sections: a block tree kept once and shown on many pages.
 *
 * A global section is stored as a hidden page (pages.kind = 'global') so the Studio edits it
 * with the same editor, history and preview as any page. A page places one by adding a
 * "Global section" block (block type slug global-section) whose section_id points at it.
 * Compiler swaps that block for the section's blocks, so editing the section changes every
 * page that uses it the next time those pages are published.
 *
 * Sections do not nest: a global section cannot contain another one.
 */
class GlobalSections
{
    public const TYPE_SLUG = 'global-section';

    public static function typeId(): int
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM block_types WHERE slug = ?');
        $stmt->execute([self::TYPE_SLUG]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * Every section with how many pages use it.
     *
     * @return list<array<string, mixed>>
     */
    public static function all(): array
    {
        $usage = self::usageMap();
        $rows = Database::pdo()->query(
            "SELECT id, title, updated_at FROM pages WHERE kind = 'global' ORDER BY title COLLATE NOCASE, id"
        )->fetchAll();
        return array_map(static fn(array $row): array => self::summary($row, $usage), $rows);
    }

    /** @return array<string, mixed> */
    public static function get(int $id): array
    {
        $stmt = Database::pdo()->prepare("SELECT id, title, updated_at FROM pages WHERE id = ? AND kind = 'global'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Global section not found', 404);
        }
        return self::summary($row, self::usageMap());
    }

    /**
     * @param array<string, mixed> $row
     * @param array<int, list<int>> $usage
     * @return array<string, mixed>
     */
    private static function summary(array $row, array $usage): array
    {
        $id = (int) $row['id'];
        $pages = [];
        foreach ($usage[$id] ?? [] as $pageId) {
            $page = PageRepository::get($pageId, false);
            $pages[] = [
                'id' => $pageId,
                'title' => $page['title'],
                'slug' => $page['slug'],
                'status' => $page['status'],
                'archived' => $page['archived_at'] !== null,
            ];
        }
        return [
            'id' => $id,
            'name' => (string) $row['title'],
            'updated_at' => (string) $row['updated_at'],
            'uses' => count($pages),
            'pages' => $pages,
        ];
    }

    /**
     * Section id => ids of the real pages that place it.
     *
     * @return array<int, list<int>>
     */
    private static function usageMap(): array
    {
        $typeId = self::typeId();
        if ($typeId < 1) {
            return [];
        }
        $stmt = Database::pdo()->prepare(
            "SELECT b.page_id, b.data_json FROM page_blocks b JOIN pages p ON p.id = b.page_id
             WHERE b.block_type_id = ? AND p.kind = 'page'"
        );
        $stmt->execute([$typeId]);
        $map = [];
        foreach ($stmt->fetchAll() as $row) {
            $sectionId = (int) (Json::object($row['data_json'])['section_id'] ?? 0);
            if ($sectionId > 0 && !in_array((int) $row['page_id'], $map[$sectionId] ?? [], true)) {
                $map[$sectionId][] = (int) $row['page_id'];
            }
        }
        return $map;
    }

    /**
     * Create a section from a block tree (usually the one block being made global).
     *
     * @param list<array<string, mixed>> $tree
     * @return array<string, mixed>
     */
    public static function create(string $name, array $tree): array
    {
        $name = trim($name);
        if ($name === '') {
            Response::error('name required');
        }
        if ($tree === []) {
            Response::error('A global section needs at least one block');
        }
        self::assertNoReferences($tree);
        $template = Database::pdo()->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn();
        if (!$template) {
            Response::error('Create a template first');
        }
        $pdo = Database::pdo();
        $slug = 'global-section-' . bin2hex(random_bytes(4));
        $pdo->prepare("INSERT INTO pages (title, slug, template_id, seo_title, kind, noindex) VALUES (?, ?, ?, ?, 'global', 1)")
            ->execute([$name, $slug, (int) $template, $name]);
        $id = (int) $pdo->lastInsertId();
        PageRepository::saveTree($id, $tree);
        return self::get($id);
    }

    /** @return array<string, mixed> */
    public static function rename(int $id, string $name): array
    {
        $name = trim($name);
        if ($name === '') {
            Response::error('name required');
        }
        self::get($id);
        Database::pdo()->prepare("UPDATE pages SET title = ?, seo_title = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute([$name, $name, $id]);
        return self::get($id);
    }

    public static function delete(int $id): void
    {
        self::get($id);
        self::assertUnused($id);
        Trash::capturePage($id);
        Database::pdo()->prepare("DELETE FROM pages WHERE id = ? AND kind = 'global'")->execute([$id]);
    }

    /** Refuse to remove a section while a page still places it. */
    public static function assertUnused(int $id): void
    {
        $pages = self::pagesUsing($id);
        if ($pages !== []) {
            $titles = array_map(static fn(int $pageId): string => (string) PageRepository::get($pageId, false)['title'], $pages);
            Response::error('Still used on ' . implode(', ', $titles) . '. Detach it there first.', 409);
        }
    }

    /**
     * The blocks of a section, ready to render. Empty when the section no longer exists.
     *
     * @return list<array<string, mixed>>
     */
    public static function tree(int $id): array
    {
        $stmt = Database::pdo()->prepare("SELECT 1 FROM pages WHERE id = ? AND kind = 'global'");
        $stmt->execute([$id]);
        return $stmt->fetchColumn() === false ? [] : PageRepository::tree($id);
    }

    /** @return array{id: int, name: string}|null */
    public static function lookup(int $id): ?array
    {
        $stmt = Database::pdo()->prepare("SELECT id, title FROM pages WHERE id = ? AND kind = 'global'");
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row ? ['id' => (int) $row['id'], 'name' => (string) $row['title']] : null;
    }

    /**
     * Sections do not nest, so a tree headed for a section holds no Global section block.
     *
     * @param list<array<string, mixed>> $tree
     */
    public static function assertNoReferences(array $tree): void
    {
        if (self::containsReference($tree)) {
            Response::error('A global section cannot contain another global section', 422);
        }
    }

    /** @param list<array<string, mixed>> $tree */
    public static function containsReference(array $tree): bool
    {
        $typeId = self::typeId();
        foreach ($tree as $node) {
            if (!is_array($node)) {
                continue;
            }
            $id = (int) ($node['block_type_id'] ?? $node['block_type']['id'] ?? 0);
            if ($id === $typeId || ($node['block_type']['slug'] ?? '') === self::TYPE_SLUG) {
                return true;
            }
            if (is_array($node['children'] ?? null) && self::containsReference($node['children'])) {
                return true;
            }
        }
        return false;
    }

    /**
     * Ids of the pages that place the section.
     *
     * @return list<int>
     */
    public static function pagesUsing(int $id): array
    {
        return self::usageMap()[$id] ?? [];
    }

    /**
     * Republish every published page that uses the section, so the live site picks up the edit.
     *
     * @return array<string, mixed>
     */
    public static function publish(int $id, ?int $userId): array
    {
        $section = self::get($id);
        $ids = [];
        foreach ($section['pages'] as $page) {
            if ($page['status'] === 'published' && !$page['archived']) {
                $ids[] = (int) $page['id'];
            }
        }
        $result = (new Publisher())->publishPages($ids, $userId);
        return ['section' => self::get($id)] + $result;
    }
}
