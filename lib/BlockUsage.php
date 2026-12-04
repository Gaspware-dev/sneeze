<?php

declare(strict_types=1);

/**
 * Which pages contain a block of a type (API 7, PluginApi::blockUsage()).
 *
 * Blocks inside a Global section are counted for every page that places that section, flagged with via_global
 * (the section's id). The saved draft is searched, not the published HTML.
 */
final class BlockUsage
{
    /**
     * @param array{key: string, value: mixed}|null $filter match blocks whose data[key] equals value (compared as strings)
     * @return list<array{page_id: int, slug: string, title: string, status: string, block_ids: list<int>, via_global?: int, archived?: bool}>
     */
    public static function find(string $typeSlug, ?array $filter = null): array
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT id FROM block_types WHERE slug = ?');
        $stmt->execute([$typeSlug]);
        $typeId = (int) $stmt->fetchColumn();
        if ($typeId < 1) {
            return [];
        }
        $key = null;
        if ($filter !== null) {
            if (!isset($filter['key']) || !is_string($filter['key']) || $filter['key'] === '' || !array_key_exists('value', $filter)) {
                throw new PluginException('blockUsage filter must be {key: string, value: scalar}');
            }
            $key = $filter['key'];
        }
        $matches = static function (string $json) use ($key, $filter): bool {
            if ($key === null) {
                return true;
            }
            $data = Json::object($json);
            return array_key_exists($key, $data) && self::same($data[$key], $filter['value']);
        };

        $rows = $pdo->prepare(
            'SELECT b.id, b.page_id, b.data_json, p.kind FROM page_blocks b JOIN pages p ON p.id = b.page_id
             WHERE b.block_type_id = ? ORDER BY b.page_id, b.id'
        );
        $rows->execute([$typeId]);
        $direct = [];
        $inGlobal = [];
        foreach ($rows->fetchAll() as $row) {
            if (!$matches((string) $row['data_json'])) {
                continue;
            }
            if ($row['kind'] === 'global') {
                $inGlobal[(int) $row['page_id']][] = (int) $row['id'];
            } elseif ($row['kind'] === 'page') {
                $direct[(int) $row['page_id']][] = (int) $row['id'];
            }
        }

        $found = [];
        foreach ($direct as $pageId => $ids) {
            $found[$pageId] = ['block_ids' => $ids];
        }
        foreach ($inGlobal as $sectionId => $ids) {
            foreach (GlobalSections::pagesUsing($sectionId) as $pageId) {
                $found[$pageId]['block_ids'] = array_merge($found[$pageId]['block_ids'] ?? [], $ids);
                $found[$pageId]['via_global'] ??= $sectionId;
            }
        }
        if ($found === []) {
            return [];
        }

        $in = implode(',', array_map('intval', array_keys($found)));
        $out = [];
        foreach ($pdo->query("SELECT id, slug, title, status, archived_at FROM pages WHERE id IN ($in) ORDER BY id")->fetchAll() as $page) {
            $info = $found[(int) $page['id']];
            $entry = [
                'page_id' => (int) $page['id'],
                'slug' => (string) $page['slug'],
                'title' => (string) $page['title'],
                'status' => (string) $page['status'],
                'block_ids' => $info['block_ids'],
            ];
            if (isset($info['via_global'])) {
                $entry['via_global'] = $info['via_global'];
            }
            if ($page['archived_at'] !== null) {
                $entry['archived'] = true;
            }
            $out[] = $entry;
        }
        return $out;
    }

    private static function same(mixed $a, mixed $b): bool
    {
        if (is_scalar($a) && is_scalar($b)) {
            return (string) (is_bool($a) ? (int) $a : $a) === (string) (is_bool($b) ? (int) $b : $b);
        }
        return $a === $b;
    }
}
