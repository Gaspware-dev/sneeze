<?php

declare(strict_types=1);

/**
 * Version history beyond the plain publish list: names and pins on published versions,
 * comparing two versions, and server-side draft checkpoints so unpublished work survives
 * an overwrite, a rollback or a bad edit.
 */
class PageHistory
{
    /** Published versions kept per page, not counting pinned ones. */
    public const KEEP_REVISIONS = 30;
    /** Automatic draft checkpoints kept per page. Manual and before-restore ones are kept until the page goes. */
    public const KEEP_AUTO_CHECKPOINTS = 25;
    /** Minimum seconds between two automatic checkpoints of one page. */
    public const AUTO_INTERVAL = 60;

    public const KIND_AUTO = 'auto';
    public const KIND_MANUAL = 'manual';
    public const KIND_BEFORE_RESTORE = 'before-restore';
    public const KIND_IMPORTED = 'imported';

    // ---- Names and pins -------------------------------------------------------------

    /**
     * Name and/or pin a published version. A pinned version is never removed by the
     * 30-version limit. Pass null to leave a value as it is.
     *
     * @return array<string, mixed> the updated revision (without html)
     */
    public static function setRevisionMeta(int $pageId, int $revisionId, ?string $label, ?bool $pinned): array
    {
        PageRepository::revision($pageId, $revisionId);
        $pdo = Database::pdo();
        if ($label !== null) {
            $label = trim(preg_replace('/\s+/', ' ', $label) ?? '');
            if (mb_strlen($label) > 120) {
                Response::error('Name is too long (120 characters at most)');
            }
            $pdo->prepare('UPDATE page_revisions SET label = ? WHERE id = ? AND page_id = ?')
                ->execute([$label, $revisionId, $pageId]);
        }
        if ($pinned !== null) {
            $pdo->prepare('UPDATE page_revisions SET pinned = ? WHERE id = ? AND page_id = ?')
                ->execute([$pinned ? 1 : 0, $revisionId, $pageId]);
        }
        foreach (PageRepository::revisions($pageId) as $rev) {
            if ($rev['id'] === $revisionId) {
                return $rev;
            }
        }
        Response::error('Revision not found', 404);
    }

    /**
     * Named or pinned versions across the site, newest first: the restore points for a site rollback.
     *
     * @return list<array<string, mixed>>
     */
    public static function restorePoints(): array
    {
        $rows = Database::pdo()->query(
            "SELECT r.id, r.page_id, r.label, r.pinned, r.created_at, p.title AS page_title, p.slug AS page_slug
             FROM page_revisions r JOIN pages p ON p.id = r.page_id
             WHERE r.pinned = 1 OR r.label <> ''
             ORDER BY r.created_at DESC, r.id DESC LIMIT 200"
        )->fetchAll();
        return array_map(static fn (array $r): array => [
            'id' => (int) $r['id'],
            'page_id' => (int) $r['page_id'],
            'page_title' => (string) $r['page_title'],
            'page_slug' => (string) $r['page_slug'],
            'label' => (string) $r['label'],
            'pinned' => (bool) $r['pinned'],
            'created_at' => (string) $r['created_at'],
        ], $rows);
    }

    // ---- Compare ----------------------------------------------------------------------

    /**
     * Compare two published versions of a page. $from is the older side in the report.
     * Returns a line diff of the published HTML and, when both versions kept their draft,
     * the page settings that changed and a line diff of the block tree.
     *
     * @return array<string, mixed>
     */
    public static function compare(int $pageId, int $fromId, int $toId): array
    {
        $from = PageRepository::revision($pageId, $fromId);
        $to = PageRepository::revision($pageId, $toId);

        $html = TextDiff::hunks(TextDiff::diff(TextDiff::htmlLines($from['html']), TextDiff::htmlLines($to['html'])));
        $result = [
            'from' => self::summary($from),
            'to' => self::summary($to),
            'identical' => $from['html'] === $to['html'],
            'html' => $html,
            'draft' => null,
        ];
        if (is_array($from['snapshot']) && is_array($to['snapshot'])) {
            $result['draft'] = self::compareSnapshots($from['snapshot'], $to['snapshot']);
        }
        return $result;
    }

    /**
     * @param array<string, mixed> $a
     * @param array<string, mixed> $b
     * @return array{settings: list<array<string, mixed>>, blocks: array<string, mixed>}
     */
    public static function compareSnapshots(array $a, array $b): array
    {
        $settings = [];
        $fa = is_array($a['page'] ?? null) ? $a['page'] : [];
        $fb = is_array($b['page'] ?? null) ? $b['page'] : [];
        foreach (array_unique(array_merge(array_keys($fa), array_keys($fb))) as $field) {
            $x = $fa[$field] ?? null;
            $y = $fb[$field] ?? null;
            if ($x !== $y && Json::encode($x) !== Json::encode($y)) {
                $settings[] = ['field' => (string) $field, 'from' => $x, 'to' => $y];
            }
        }
        $blocks = TextDiff::hunks(TextDiff::diff(
            self::blockLines(is_array($a['blocks'] ?? null) ? $a['blocks'] : []),
            self::blockLines(is_array($b['blocks'] ?? null) ? $b['blocks'] : [])
        ));
        return ['settings' => $settings, 'blocks' => $blocks];
    }

    /**
     * @param array<int, mixed> $nodes
     * @return list<string>
     */
    private static function blockLines(array $nodes, int $depth = 0): array
    {
        $types = null;
        $lines = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if ($types === null) {
                $types = Database::pdo()->query('SELECT id, name FROM block_types')->fetchAll(PDO::FETCH_KEY_PAIR);
            }
            $typeId = (int) ($node['block_type_id'] ?? 0);
            $name = (string) ($types[$typeId] ?? ('type ' . $typeId));
            $data = is_array($node['data'] ?? null) ? $node['data'] : [];
            $lines[] = str_repeat('  ', $depth) . $name . ' [' . ($node['slot'] ?? 'content') . '] ' . Json::encode($data);
            if (is_array($node['children'] ?? null)) {
                foreach (self::blockLines($node['children'], $depth + 1) as $child) {
                    $lines[] = $child;
                }
            }
        }
        return $lines;
    }

    /**
     * @param array<string, mixed> $revision
     * @return array<string, mixed>
     */
    private static function summary(array $revision): array
    {
        return [
            'id' => $revision['id'],
            'created_at' => $revision['created_at'],
            'created_by_name' => $revision['created_by_name'],
            'label' => $revision['label'],
            'pinned' => $revision['pinned'],
        ];
    }

    // ---- Draft checkpoints --------------------------------------------------------------

    /**
     * Save the page's current draft as a checkpoint. Skipped when the draft is identical to the
     * newest checkpoint. $force bypasses the automatic checkpoint interval and the
     * "same as the last publish" check, for manual checkpoints and before a restore.
     *
     * @return array<string, mixed>|null the checkpoint, or null when nothing was stored
     */
    public static function checkpoint(int $pageId, string $kind, ?int $userId, string $label = '', bool $force = false): ?array
    {
        $pdo = Database::pdo();
        $snapshot = PageRepository::draftSnapshot($pageId);
        $json = Json::encode($snapshot);
        $hash = sha1($json);

        $latest = $pdo->prepare(
            'SELECT snapshot_hash, created_at, kind, CAST(strftime(\'%s\', \'now\') AS INTEGER) - CAST(strftime(\'%s\', created_at) AS INTEGER) AS age
             FROM draft_checkpoints WHERE page_id = ? ORDER BY id DESC LIMIT 1'
        );
        $latest->execute([$pageId]);
        $last = $latest->fetch();
        if ($last && $last['snapshot_hash'] === $hash) {
            return null;
        }
        if (!$force) {
            if ($last && $last['kind'] === self::KIND_AUTO && (int) $last['age'] < self::AUTO_INTERVAL) {
                return null;
            }
            // A draft that matches the live version has nothing to lose.
            $live = $pdo->prepare('SELECT snapshot_json FROM page_revisions WHERE page_id = ? ORDER BY id DESC LIMIT 1');
            $live->execute([$pageId]);
            $liveJson = $live->fetchColumn();
            if (is_string($liveJson) && sha1(Json::encode(Json::object($liveJson))) === $hash) {
                return null;
            }
        }

        $pdo->prepare(
            'INSERT INTO draft_checkpoints (page_id, kind, label, snapshot_json, snapshot_hash, created_by) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$pageId, $kind, mb_substr(trim($label), 0, 120), $json, $hash, $userId]);
        $id = (int) $pdo->lastInsertId();

        $old = $pdo->prepare(
            'SELECT id FROM draft_checkpoints WHERE page_id = ? AND kind = ? ORDER BY id DESC LIMIT -1 OFFSET ' . self::KEEP_AUTO_CHECKPOINTS
        );
        $old->execute([$pageId, self::KIND_AUTO]);
        $drop = $old->fetchAll(PDO::FETCH_COLUMN);
        if ($drop) {
            $pdo->exec('DELETE FROM draft_checkpoints WHERE id IN (' . implode(',', array_map('intval', $drop)) . ')');
        }
        return self::checkpointRow($pageId, $id, false);
    }

    /**
     * Store a checkpoint made elsewhere, with its own date and author, for moving history into Sneeze. The page's
     * draft is not touched. The snapshot must have a blocks list; block types that no longer exist are skipped when
     * the checkpoint is restored, like any other.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed> the checkpoint without its snapshot
     */
    public static function importCheckpoint(int $pageId, array $snapshot, string $createdAt, ?int $userId = null): array
    {
        PageRepository::get($pageId, false);
        if (!isset($snapshot['blocks']) || !is_array($snapshot['blocks'])) {
            throw new PluginException('importCheckpoint() needs a snapshot with a blocks list');
        }
        $when = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s', $createdAt, new DateTimeZone('UTC'));
        if ($when === false || $when->format('Y-m-d H:i:s') !== $createdAt) {
            throw new PluginException('importCheckpoint() created_at must look like "2026-12-01 09:30:00" (UTC)');
        }
        $snapshot = ['version' => (int) ($snapshot['version'] ?? 1), 'page' => (array) ($snapshot['page'] ?? []), 'blocks' => $snapshot['blocks']];
        $json = Json::encode($snapshot);
        $pdo = Database::pdo();
        $pdo->prepare(
            'INSERT INTO draft_checkpoints (page_id, kind, label, snapshot_json, snapshot_hash, created_by, created_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([$pageId, self::KIND_IMPORTED, 'Imported', $json, sha1($json), $userId, $createdAt]);
        $id = (int) $pdo->lastInsertId();
        return self::checkpointRow($pageId, $id, false);
    }

    /**
     * Checkpoint called before a draft is overwritten by an edit. Never lets a failure stop the save.
     */
    public static function autoCheckpoint(int $pageId): void
    {
        try {
            $user = Auth::user();
            self::checkpoint($pageId, self::KIND_AUTO, $user ? (int) $user['id'] : null);
        } catch (Throwable) {
            // History is a safety net, not a reason to refuse a save.
        }
    }

    /** @return list<array<string, mixed>> newest first, without snapshots */
    public static function checkpoints(int $pageId): array
    {
        PageRepository::get($pageId, false);
        $stmt = Database::pdo()->prepare(
            'SELECT c.id, c.page_id, c.kind, c.label, c.created_by, c.created_at, u.username AS created_by_name
             FROM draft_checkpoints c LEFT JOIN users u ON u.id = c.created_by
             WHERE c.page_id = ? ORDER BY c.id DESC'
        );
        $stmt->execute([$pageId]);
        return array_map([self::class, 'formatCheckpoint'], $stmt->fetchAll());
    }

    /**
     * One checkpoint. With $withSnapshot the draft comes along; $current also adds a diff against the page's draft today.
     *
     * @return array<string, mixed>
     */
    public static function checkpointRow(int $pageId, int $id, bool $withSnapshot = true): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT c.id, c.page_id, c.kind, c.label, c.created_by, c.created_at, c.snapshot_json, u.username AS created_by_name
             FROM draft_checkpoints c LEFT JOIN users u ON u.id = c.created_by
             WHERE c.id = ? AND c.page_id = ?'
        );
        $stmt->execute([$id, $pageId]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Checkpoint not found', 404);
        }
        $out = self::formatCheckpoint($row);
        if ($withSnapshot) {
            $snapshot = Json::object($row['snapshot_json']);
            $out['snapshot'] = $snapshot;
            $out['changes'] = self::compareSnapshots($snapshot, PageRepository::draftSnapshot($pageId));
        }
        return $out;
    }

    /**
     * Put a checkpoint back as the page's draft. The draft as it is now is checkpointed first,
     * so a restore can itself be undone. The live page is not touched.
     *
     * @return array<string, mixed>
     */
    public static function restoreCheckpoint(int $pageId, int $id, ?int $userId): array
    {
        $row = self::checkpointRow($pageId, $id);
        self::checkpoint($pageId, self::KIND_BEFORE_RESTORE, $userId, 'Before restoring a checkpoint', true);
        $skipped = PageRepository::restoreDraft($pageId, $row['snapshot']);
        return [
            'ok' => true,
            'skipped_blocks' => $skipped,
            'page' => PageRepository::get($pageId),
            'checkpoints' => self::checkpoints($pageId),
        ];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatCheckpoint(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'page_id' => (int) $row['page_id'],
            'kind' => (string) $row['kind'],
            'label' => (string) $row['label'],
            'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'created_by_name' => $row['created_by_name'] !== null ? (string) $row['created_by_name'] : null,
            'created_at' => (string) $row['created_at'],
        ];
    }
}
