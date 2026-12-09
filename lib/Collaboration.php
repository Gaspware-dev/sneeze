<?php

declare(strict_types=1);

/**
 * Teamwork on a page: comments (on the page or on one block), an optional review step
 * before editors can publish, and "who else is editing" presence.
 *
 * Comments live in `page_comments`, review requests in `page_reviews`, and presence in
 * `page_presence`. Tables are created on connect (ensureTables), so there is no user_version
 * step. Review is a site setting (`review_mode` in config.json): "off" or "editors". With
 * "editors", an editor's publish needs an approval from an admin, and the approval only
 * counts for the draft it was given on: any later change to the draft needs a new one.
 * Admins publish without review.
 */
class Collaboration
{
    public const MODE_OFF = 'off';
    public const MODE_EDITORS = 'editors';

    /** Seconds without a heartbeat before someone no longer counts as editing. */
    public const PRESENCE_TTL = 45;

    public const MAX_BODY = 4000;

    public static function ensureTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_comments (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    block_id INTEGER,
    block_label TEXT NOT NULL DEFAULT '',
    parent_id INTEGER REFERENCES page_comments(id) ON DELETE CASCADE,
    user_id INTEGER,
    body TEXT NOT NULL,
    resolved_at TEXT,
    resolved_by INTEGER,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_page_comments_page ON page_comments(page_id)');
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_reviews (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    state TEXT NOT NULL DEFAULT 'requested'
        CHECK(state IN ('requested', 'approved', 'changes_requested', 'cancelled', 'superseded')),
    draft_hash TEXT NOT NULL,
    requested_by INTEGER,
    request_note TEXT NOT NULL DEFAULT '',
    reviewed_by INTEGER,
    review_note TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    decided_at TEXT
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_page_reviews_page ON page_reviews(page_id)');
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_presence (
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    user_id INTEGER NOT NULL,
    first_seen TEXT NOT NULL,
    last_seen TEXT NOT NULL,
    PRIMARY KEY (page_id, user_id)
)
SQL);
    }

    // ---- Review settings ---------------------------------------------------------------

    public static function mode(): string
    {
        return self::normalizeMode(Config::get(ConfigKeys::REVIEW_MODE, self::MODE_OFF));
    }

    public static function normalizeMode(mixed $mode): string
    {
        return $mode === self::MODE_EDITORS ? self::MODE_EDITORS : self::MODE_OFF;
    }

    public static function reviewRequired(): bool
    {
        return self::mode() === self::MODE_EDITORS;
    }

    // ---- Comments ----------------------------------------------------------------------

    /**
     * Comments on a page, oldest first, replies nested under their comment.
     *
     * @return list<array<string, mixed>>
     */
    public static function comments(int $pageId, bool $includeResolved = true): array
    {
        PageRepository::get($pageId, false);
        $stmt = Database::pdo()->prepare(
            'SELECT c.*, u.username,
                    (SELECT COUNT(*) FROM page_blocks b WHERE b.id = c.block_id AND b.page_id = c.page_id) AS block_exists
             FROM page_comments c LEFT JOIN users u ON u.id = c.user_id
             WHERE c.page_id = ? ORDER BY c.id'
        );
        $stmt->execute([$pageId]);
        $all = array_map(static fn (array $row): array => self::formatComment($row), $stmt->fetchAll());
        $replies = [];
        $ids = array_column($all, 'id');
        foreach ($all as $comment) {
            if ($comment['parent_id'] !== null && in_array($comment['parent_id'], $ids, true)) {
                $replies[$comment['parent_id']][] = $comment;
            }
        }
        $threads = [];
        foreach ($all as $comment) {
            if ($comment['parent_id'] !== null && in_array($comment['parent_id'], $ids, true)) {
                continue;
            }
            if (!$includeResolved && $comment['resolved_at'] !== null) {
                continue;
            }
            $comment['replies'] = $replies[$comment['id']] ?? [];
            $threads[] = $comment;
        }
        return $threads;
    }

    /** Open (unresolved) top-level comments per page, for badges. */
    public static function openCount(int $pageId): int
    {
        $stmt = Database::pdo()->prepare(
            'SELECT COUNT(*) FROM page_comments WHERE page_id = ? AND parent_id IS NULL AND resolved_at IS NULL'
        );
        $stmt->execute([$pageId]);
        return (int) $stmt->fetchColumn();
    }

    /**
     * @return array<string, mixed>
     */
    public static function addComment(int $pageId, int $userId, string $body, ?int $blockId = null, ?int $parentId = null): array
    {
        $page = PageRepository::get($pageId, false);
        $body = self::cleanBody($body);
        $pdo = Database::pdo();
        $label = '';
        if ($parentId !== null) {
            $parent = self::row($parentId);
            if ((int) $parent['page_id'] !== $pageId) {
                Response::error('Comment not found', 404);
            }
            // Replies stay one level deep and share the block of the comment they answer.
            if ($parent['parent_id'] !== null) {
                $parentId = (int) $parent['parent_id'];
                $parent = self::row($parentId);
            }
            $blockId = $parent['block_id'] !== null ? (int) $parent['block_id'] : null;
            $label = (string) $parent['block_label'];
        } elseif ($blockId !== null) {
            $stmt = $pdo->prepare(
                'SELECT bt.name FROM page_blocks b JOIN block_types bt ON bt.id = b.block_type_id WHERE b.id = ? AND b.page_id = ?'
            );
            $stmt->execute([$blockId, $pageId]);
            $name = $stmt->fetchColumn();
            if ($name === false) {
                Response::error('That block is not on this page', 404);
            }
            $label = (string) $name;
        }
        $pdo->prepare(
            'INSERT INTO page_comments (page_id, block_id, block_label, parent_id, user_id, body) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$pageId, $blockId, $label, $parentId, $userId, $body]);
        $comment = self::get((int) $pdo->lastInsertId());
        PluginHooks::action(PluginHooks::COMMENT_CREATED, [
            'comment_id' => $comment['id'],
            'page_id' => $pageId,
            'slug' => (string) $page['slug'],
            'page_kind' => PageRepository::kindOf($pageId),
            'block_id' => $comment['block_id'],
            'parent_id' => $comment['parent_id'],
            'user_id' => $userId,
            'body' => $comment['body'],
        ]);
        self::notifyComment($page, $comment, $userId, $parentId);
        return $comment;
    }

    /** @return array<string, mixed> */
    public static function editComment(int $id, array $user, string $body): array
    {
        $row = self::row($id);
        if ((int) $row['user_id'] !== (int) $user['id']) {
            Response::error('Only the author can edit a comment', 403);
        }
        Database::pdo()->prepare("UPDATE page_comments SET body = ?, updated_at = datetime('now') WHERE id = ?")
            ->execute([self::cleanBody($body), $id]);
        return self::get($id);
    }

    /** @return array<string, mixed> */
    public static function resolveComment(int $id, int $userId, bool $resolved): array
    {
        $row = self::row($id);
        if ($row['parent_id'] !== null) {
            Response::error('Resolve the comment this reply belongs to');
        }
        if ($resolved) {
            Database::pdo()->prepare("UPDATE page_comments SET resolved_at = datetime('now'), resolved_by = ? WHERE id = ?")
                ->execute([$userId, $id]);
        } else {
            Database::pdo()->prepare('UPDATE page_comments SET resolved_at = NULL, resolved_by = NULL WHERE id = ?')
                ->execute([$id]);
        }
        $comment = self::get($id);
        PluginHooks::action(PluginHooks::COMMENT_RESOLVED, [
            'comment_id' => $id,
            'page_id' => $comment['page_id'],
            'page_kind' => PageRepository::kindOf((int) $comment['page_id']),
            'resolved' => $resolved,
            'user_id' => $userId,
        ]);
        return $comment;
    }

    public static function deleteComment(int $id, array $user): int
    {
        $row = self::row($id);
        if ((int) $row['user_id'] !== (int) $user['id'] && $user['role'] !== 'admin') {
            Response::error('Only the author or an admin can delete a comment', 403);
        }
        Database::pdo()->prepare('DELETE FROM page_comments WHERE id = ?')->execute([$id]);
        return (int) $row['page_id'];
    }

    /** @return array<string, mixed> */
    public static function get(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT c.*, u.username,
                    (SELECT COUNT(*) FROM page_blocks b WHERE b.id = c.block_id AND b.page_id = c.page_id) AS block_exists
             FROM page_comments c LEFT JOIN users u ON u.id = c.user_id WHERE c.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Comment not found', 404);
        }
        return self::formatComment($row);
    }

    /** @return array<string, mixed> */
    private static function row(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM page_comments WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Comment not found', 404);
        }
        return $row;
    }

    private static function cleanBody(string $body): string
    {
        $body = trim($body);
        if ($body === '') {
            Response::error('Write a comment first');
        }
        if (mb_strlen($body) > self::MAX_BODY) {
            Response::error('A comment can be at most ' . self::MAX_BODY . ' characters');
        }
        return $body;
    }

    /** @return array<string, mixed> */
    private static function formatComment(array $row): array
    {
        $blockId = $row['block_id'] !== null ? (int) $row['block_id'] : null;
        return [
            'id' => (int) $row['id'],
            'page_id' => (int) $row['page_id'],
            'block_id' => $blockId,
            'block_label' => (string) $row['block_label'],
            'block_exists' => $blockId !== null && (int) ($row['block_exists'] ?? 0) > 0,
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'user_id' => $row['user_id'] !== null ? (int) $row['user_id'] : null,
            'username' => (string) ($row['username'] ?? 'Deleted user'),
            'body' => (string) $row['body'],
            'resolved_at' => $row['resolved_at'],
            'created_at' => (string) $row['created_at'],
            'updated_at' => (string) $row['updated_at'],
        ];
    }

    // ---- Review ------------------------------------------------------------------------

    /** Fingerprint of the draft an approval is given on. */
    public static function draftHash(int $pageId): string
    {
        return sha1((string) json_encode(PageRepository::draftSnapshot($pageId)));
    }

    /**
     * Latest review of a page, or null. `current` says whether it was given on the draft as it is now.
     *
     * @return array<string, mixed>|null
     */
    public static function latestReview(int $pageId): ?array
    {
        $stmt = Database::pdo()->prepare(
            "SELECT r.*, rq.username AS requested_by_name, rv.username AS reviewed_by_name
             FROM page_reviews r
             LEFT JOIN users rq ON rq.id = r.requested_by
             LEFT JOIN users rv ON rv.id = r.reviewed_by
             WHERE r.page_id = ? AND r.state != 'superseded' AND r.state != 'cancelled'
             ORDER BY r.id DESC LIMIT 1"
        );
        $stmt->execute([$pageId]);
        $row = $stmt->fetch();
        return $row ? self::formatReview($row, self::draftHash($pageId)) : null;
    }

    /**
     * Review state for the studio: the setting, the latest review, and what the signed-in user may do.
     *
     * @return array<string, mixed>
     */
    public static function reviewStatus(int $pageId, array $user): array
    {
        $page = PageRepository::get($pageId, false);
        $review = self::latestReview($pageId);
        $required = self::reviewRequired() && $page['kind'] !== 'global';
        $isAdmin = $user['role'] === 'admin';
        $approved = $review !== null && $review['state'] === 'approved' && $review['current'];
        return [
            'mode' => self::mode(),
            'required' => $required,
            'review' => $review,
            'approved' => $approved,
            'can_publish' => UserPermissions::can((int) $user['id'], UserPermissions::CORE_PUBLISH) && (!$required || $isAdmin || $approved),
            'can_request' => $required && !$isAdmin,
            'can_decide' => $required && $isAdmin,
        ];
    }

    /**
     * @return array<string, mixed> the new review
     */
    public static function requestReview(int $pageId, int $userId, string $note = ''): array
    {
        $page = PageRepository::get($pageId, false);
        self::assertReviewable($page);
        $pdo = Database::pdo();
        $pdo->prepare("UPDATE page_reviews SET state = 'superseded' WHERE page_id = ? AND state IN ('requested', 'changes_requested')")
            ->execute([$pageId]);
        $pdo->prepare('INSERT INTO page_reviews (page_id, draft_hash, requested_by, request_note) VALUES (?, ?, ?, ?)')
            ->execute([$pageId, self::draftHash($pageId), $userId, mb_substr(trim($note), 0, 1000)]);
        $review = self::reviewById((int) $pdo->lastInsertId());
        PluginHooks::action(PluginHooks::REVIEW_REQUESTED, [
            'review_id' => $review['id'],
            'page_id' => $pageId,
            'slug' => (string) $page['slug'],
            'page_kind' => PageRepository::kindOf($pageId),
            'user_id' => $userId,
            'note' => $review['request_note'],
        ]);
        Notifications::addForUsers(
            Notifications::userIdsWithRole('admin'),
            self::username($userId) . ' asked for a review of ' . $page['title'],
            [
                'kind' => 'review.requested', 'body' => $review['request_note'], 'link' => self::pageLink($page),
                'dedupe_key' => 'review:' . $review['id'],
            ],
            $userId
        );
        return $review;
    }

    /**
     * An admin approves the draft as it is now, or sends it back with a note. Approving a page
     * nobody asked a review for records the approval too, so an admin can clear a scheduled page.
     *
     * @return array<string, mixed>
     */
    public static function decide(int $pageId, int $adminId, bool $approve, string $note = ''): array
    {
        $page = PageRepository::get($pageId, false);
        self::assertReviewable($page);
        $note = mb_substr(trim($note), 0, 1000);
        if (!$approve && $note === '') {
            Response::error('Say what needs to change');
        }
        $pdo = Database::pdo();
        $stmt = $pdo->prepare("SELECT id FROM page_reviews WHERE page_id = ? AND state = 'requested' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$pageId]);
        $id = $stmt->fetchColumn();
        $state = $approve ? 'approved' : 'changes_requested';
        if ($id === false) {
            if (!$approve) {
                Response::error('There is no review request to send back');
            }
            $pdo->prepare('INSERT INTO page_reviews (page_id, draft_hash, requested_by) VALUES (?, ?, ?)')
                ->execute([$pageId, self::draftHash($pageId), $adminId]);
            $id = $pdo->lastInsertId();
        } elseif ($approve) {
            // The approval is given on the draft the admin is looking at, which may be newer than the request.
            $pdo->prepare('UPDATE page_reviews SET draft_hash = ? WHERE id = ?')->execute([self::draftHash($pageId), $id]);
        }
        $pdo->prepare("UPDATE page_reviews SET state = ?, reviewed_by = ?, review_note = ?, decided_at = datetime('now') WHERE id = ?")
            ->execute([$state, $adminId, $note, (int) $id]);
        $review = self::reviewById((int) $id);
        PluginHooks::action(PluginHooks::REVIEW_DECIDED, [
            'review_id' => $review['id'],
            'page_id' => $pageId,
            'slug' => (string) $page['slug'],
            'page_kind' => PageRepository::kindOf($pageId),
            'approved' => $approve,
            'user_id' => $adminId,
            'requested_by' => $review['requested_by'],
            'note' => $note,
        ]);
        if ($review['requested_by'] !== null) {
            Notifications::addForUsers(
                [(int) $review['requested_by']],
                $approve ? $page['title'] . ' was approved' : 'Changes requested on ' . $page['title'],
                [
                    'kind' => 'review.decided', 'level' => $approve ? 'success' : 'info', 'body' => $note,
                    'link' => self::pageLink($page), 'dedupe_key' => 'review-decided:' . $review['id'],
                ],
                $adminId
            );
        }
        return $review;
    }

    /**
     * Tell the people in the conversation about a new comment: for a reply, whoever wrote in the
     * thread; for a new comment, earlier commenters and the review requester, or the admins when
     * nobody else is involved yet. The author is never told about their own comment.
     *
     * @param array<string, mixed> $page
     * @param array<string, mixed> $comment
     */
    private static function notifyComment(array $page, array $comment, int $authorId, ?int $parentId): void
    {
        try {
            $pdo = Database::pdo();
            if ($parentId !== null) {
                $stmt = $pdo->prepare('SELECT DISTINCT user_id FROM page_comments WHERE (id = ? OR parent_id = ?) AND user_id IS NOT NULL');
                $stmt->execute([$parentId, $parentId]);
            } else {
                $stmt = $pdo->prepare('SELECT DISTINCT user_id FROM page_comments WHERE page_id = ? AND user_id IS NOT NULL');
                $stmt->execute([(int) $page['id']]);
            }
            $ids = array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN));
            $stmt = $pdo->prepare('SELECT requested_by FROM page_reviews WHERE page_id = ? AND requested_by IS NOT NULL');
            $stmt->execute([(int) $page['id']]);
            $ids = array_merge($ids, array_map('intval', $stmt->fetchAll(PDO::FETCH_COLUMN)));
            $ids = array_values(array_diff(array_unique($ids), [$authorId]));
            if ($ids === []) {
                $ids = array_values(array_diff(Notifications::userIdsWithRole('admin'), [$authorId]));
            }
            $on = $comment['block_label'] !== '' && $comment['block_label'] !== null ? ' (' . $comment['block_label'] . ')' : '';
            Notifications::addForUsers(
                $ids,
                self::username($authorId) . ($parentId !== null ? ' replied on ' : ' commented on ') . $page['title'] . $on,
                [
                    'kind' => 'comment', 'body' => mb_substr((string) $comment['body'], 0, 200), 'link' => self::pageLink($page),
                    'dedupe_key' => 'comment:' . $comment['id'],
                ],
                $authorId
            );
        } catch (Throwable $e) {
            error_log('Sneeze comment notification skipped: ' . $e->getMessage());
        }
    }

    private static function username(int $userId): string
    {
        $stmt = Database::pdo()->prepare('SELECT username FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        $name = $stmt->fetchColumn();
        return $name === false ? 'Someone' : (string) $name;
    }

    /** @param array<string, mixed> $page */
    private static function pageLink(array $page): string
    {
        return 'pages/' . rawurlencode((string) $page['slug']);
    }

    /** Withdraw an open request. The requester or an admin may. */
    public static function cancelReview(int $pageId, array $user): void
    {
        $stmt = Database::pdo()->prepare("SELECT id, requested_by FROM page_reviews WHERE page_id = ? AND state = 'requested' ORDER BY id DESC LIMIT 1");
        $stmt->execute([$pageId]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('There is no open review request');
        }
        if ((int) $row['requested_by'] !== (int) $user['id'] && $user['role'] !== 'admin') {
            Response::error('Only the requester or an admin can withdraw a request', 403);
        }
        Database::pdo()->prepare("UPDATE page_reviews SET state = 'cancelled', decided_at = datetime('now') WHERE id = ?")
            ->execute([(int) $row['id']]);
    }

    /**
     * Review requests waiting for an admin, oldest first.
     *
     * @return list<array<string, mixed>>
     */
    public static function pendingReviews(): array
    {
        $rows = Database::pdo()->query(
            "SELECT r.*, p.title AS page_title, p.slug AS page_slug, rq.username AS requested_by_name
             FROM page_reviews r JOIN pages p ON p.id = r.page_id
             LEFT JOIN users rq ON rq.id = r.requested_by
             WHERE r.state = 'requested' AND p.archived_at IS NULL ORDER BY r.id"
        )->fetchAll();
        return array_map(static function (array $row): array {
            $review = self::formatReview($row, self::draftHash((int) $row['page_id']));
            $review['page_title'] = (string) $row['page_title'];
            $review['page_slug'] = (string) $row['page_slug'];
            return $review;
        }, $rows);
    }

    /**
     * Throws unless this user may publish the page now. Admins always may; with review on,
     * an editor needs an approval given on the draft as it is.
     */
    public static function assertCanPublish(int $pageId, ?int $userId): void
    {
        if ($userId !== null && !UserPermissions::can($userId, UserPermissions::CORE_PUBLISH)) {
            throw new InvalidArgumentException('You are not allowed to publish. Ask an admin to publish this page or to give you the publish permission.');
        }
        if (!self::reviewRequired() || $userId === null) {
            return;
        }
        $stmt = Database::pdo()->prepare('SELECT role FROM users WHERE id = ?');
        $stmt->execute([$userId]);
        if ($stmt->fetchColumn() !== 'editor') {
            return;
        }
        self::assertApproved($pageId);
    }

    /** Throws unless the draft as it is now has an admin's approval (when review is on). */
    public static function assertApproved(int $pageId): void
    {
        if (!self::reviewRequired()) {
            return;
        }
        $review = self::latestReview($pageId);
        if ($review === null || $review['state'] !== 'approved') {
            throw new InvalidArgumentException('This page needs an admin\'s approval before it is published. Request a review first.');
        }
        if (!$review['current']) {
            throw new InvalidArgumentException('The page changed after it was approved. Request a review again.');
        }
    }

    /** @return array<string, mixed> */
    private static function reviewById(int $id): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT r.*, rq.username AS requested_by_name, rv.username AS reviewed_by_name
             FROM page_reviews r
             LEFT JOIN users rq ON rq.id = r.requested_by
             LEFT JOIN users rv ON rv.id = r.reviewed_by WHERE r.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return self::formatReview($row, self::draftHash((int) $row['page_id']));
    }

    /** @return array<string, mixed> */
    private static function formatReview(array $row, string $currentHash): array
    {
        return [
            'id' => (int) $row['id'],
            'page_id' => (int) $row['page_id'],
            'state' => (string) $row['state'],
            'requested_by' => $row['requested_by'] !== null ? (int) $row['requested_by'] : null,
            'requested_by_name' => (string) ($row['requested_by_name'] ?? ''),
            'request_note' => (string) $row['request_note'],
            'reviewed_by' => $row['reviewed_by'] !== null ? (int) $row['reviewed_by'] : null,
            'reviewed_by_name' => (string) ($row['reviewed_by_name'] ?? ''),
            'review_note' => (string) $row['review_note'],
            'created_at' => (string) $row['created_at'],
            'decided_at' => $row['decided_at'],
            'current' => hash_equals((string) $row['draft_hash'], $currentHash),
        ];
    }

    /** @param array<string, mixed> $page */
    private static function assertReviewable(array $page): void
    {
        if (!self::reviewRequired()) {
            Response::error('Review is turned off. Turn it on in Settings first.');
        }
        if ($page['kind'] === 'global') {
            Response::error('A global section is reviewed through the pages that use it');
        }
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before asking for a review');
        }
    }

    // ---- Presence ----------------------------------------------------------------------

    /**
     * Record that this user has the page open and return the others who do too.
     *
     * @return array{editors: list<array{user_id: int, username: string, since: string, last_seen: string}>, updated_at: string, saved_by: string|null}
     */
    public static function heartbeat(int $pageId, int $userId): array
    {
        $page = PageRepository::get($pageId, false);
        $pdo = Database::pdo();
        $now = gmdate('Y-m-d H:i:s');
        $cutoff = gmdate('Y-m-d H:i:s', time() - self::PRESENCE_TTL);
        $pdo->prepare('DELETE FROM page_presence WHERE last_seen < ?')->execute([gmdate('Y-m-d H:i:s', time() - 3600)]);
        $stmt = $pdo->prepare('SELECT first_seen, last_seen FROM page_presence WHERE page_id = ? AND user_id = ?');
        $stmt->execute([$pageId, $userId]);
        $mine = $stmt->fetch();
        // A gap longer than the TTL means the earlier visit ended, so "since" starts over.
        $first = $mine && $mine['last_seen'] >= $cutoff ? $mine['first_seen'] : $now;
        $pdo->prepare('INSERT OR REPLACE INTO page_presence (page_id, user_id, first_seen, last_seen) VALUES (?, ?, ?, ?)')
            ->execute([$pageId, $userId, $first, $now]);
        return [
            'editors' => self::editors($pageId, $userId),
            'updated_at' => (string) $page['updated_at'],
            'saved_by' => self::lastSaver((string) $page['slug']),
        ];
    }

    /** The user closed the page, so they stop counting as editing it. */
    public static function leave(int $pageId, int $userId): void
    {
        Database::pdo()->prepare('DELETE FROM page_presence WHERE page_id = ? AND user_id = ?')->execute([$pageId, $userId]);
    }

    /**
     * Other people with the page open right now.
     *
     * @return list<array{user_id: int, username: string, since: string, last_seen: string}>
     */
    public static function editors(int $pageId, ?int $exceptUserId = null): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT p.user_id, p.first_seen, p.last_seen, u.username
             FROM page_presence p JOIN users u ON u.id = p.user_id
             WHERE p.page_id = ? AND p.last_seen >= ? AND p.user_id != ? ORDER BY p.first_seen'
        );
        $stmt->execute([$pageId, gmdate('Y-m-d H:i:s', time() - self::PRESENCE_TTL), $exceptUserId ?? 0]);
        return array_map(static fn (array $row): array => [
            'user_id' => (int) $row['user_id'],
            'username' => (string) $row['username'],
            'since' => (string) $row['first_seen'],
            'last_seen' => (string) $row['last_seen'],
        ], $stmt->fetchAll());
    }

    private static function lastSaver(string $slug): ?string
    {
        $stmt = Database::pdo()->prepare(
            "SELECT u.username FROM audit_log a LEFT JOIN users u ON u.id = a.user_id
             WHERE a.action = 'save_page' AND a.target_path = ? ORDER BY a.id DESC LIMIT 1"
        );
        $stmt->execute([$slug]);
        $name = $stmt->fetchColumn();
        return $name === false || $name === null ? null : (string) $name;
    }
}
