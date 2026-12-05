<?php

declare(strict_types=1);

class Publisher
{
    /** A renamed page leaves a small redirect page at its old address. */
    public const OLD_SLUG_REDIRECT = 'redirect';
    /** A renamed page removes the file at its old address. */
    public const OLD_SLUG_DELETE = 'delete';
    /** Most entries listSiteFiles() returns before it asks for a narrower folder. */
    public const MAX_LISTED = 20000;

    /** @var list<string> Files written since the last publish finished (for publish.finished). */
    private static array $written = [];

    /** @var list<string> */
    private static array $removed = [];

    public static function oldSlugAction(mixed $value): string
    {
        return $value === self::OLD_SLUG_DELETE ? self::OLD_SLUG_DELETE : self::OLD_SLUG_REDIRECT;
    }

    public function publishPage(int $pageId, ?int $userId = null, string $oldSlugAction = self::OLD_SLUG_REDIRECT): array
    {
        $page = PageRepository::get($pageId, false);
        if ($page['kind'] === 'global') {
            Response::error('A global section is published through the pages that use it');
        }
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before publishing');
        }
        Collaboration::assertCanPublish($pageId, $userId);
        $result = $this->publishPageWithoutFeeds($pageId, $userId, $oldSlugAction);
        $this->writeSitemap('page');
        $deploy = $this->finishPublish('page', $userId, [$pageId]);
        return $deploy === [] ? $result : $result + ['deploy' => $deploy];
    }

    /**
     * Publish a chosen set of pages in one go (one sitemap rewrite, one deploy), the way
     * Publish all does for every page. Used when a global section changes.
     *
     * @param list<int> $pageIds
     */
    public function publishPages(array $pageIds, ?int $userId = null): array
    {
        $results = [];
        foreach ($pageIds as $pageId) {
            $results[] = $this->publishPageWithoutFeeds((int) $pageId, $userId);
        }
        if ($results !== []) {
            $this->writeSitemap('pages');
            $deploy = $this->finishPublish('pages', $userId, $pageIds);
        } else {
            $deploy = [];
        }
        return ['ok' => true, 'pages' => $results] + ($deploy === [] ? [] : ['deploy' => $deploy]);
    }

    /**
     * Publish every page that is not archived. Unless $full is set, pages whose inputs and output file are
     * unchanged since their last publish are skipped (see PublishCache); their result has skipped: true.
     */
    public function publishAll(?int $userId = null, bool $full = false): array
    {
        $pageIds = $this->planAll();
        $results = $this->publishBatch($pageIds, $userId, $full);
        return $this->finishAll($userId, $pageIds, $results);
    }

    /**
     * The pages Publish all would handle, in order. A client that wants to show progress calls this, then
     * publishBatch() with slices of the list, then finishAll().
     *
     * @return list<int>
     */
    public function planAll(): array
    {
        return array_map(static fn (array $page): int => (int) $page['id'], PageRepository::active());
    }

    /**
     * Publish some pages as part of a Publish all run: no sitemap and no deploy until finishAll().
     *
     * @param list<int> $pageIds
     * @return list<array<string, mixed>> one result per page; skipped pages carry skipped: true
     */
    public function publishBatch(array $pageIds, ?int $userId = null, bool $full = false): array
    {
        $results = [];
        // One commit for the batch instead of an fsync per statement. A failure part-way still
        // commits what was published, matching the files already on disk.
        $pdo = Database::pdo();
        $batch = !$pdo->inTransaction() && $pdo->beginTransaction();
        // The shutdown hook must not keep the connection alive for the rest of the process:
        // a strong reference stops Database::disconnect() from closing the file, and Windows
        // then cannot swap sneeze.db (site restore).
        $pdoRef = WeakReference::create($pdo);
        unset($pdo);
        $commit = static function () use ($pdoRef, &$batch): void {
            $pdo = $pdoRef->get();
            if ($batch && $pdo !== null && $pdo->inTransaction()) {
                $pdo->commit();
            }
            $batch = false;
        };
        register_shutdown_function($commit);
        try {
            $siteHash = PublishCache::siteHash();
            foreach ($pageIds as $pageId) {
                // Publish all has no one to ask, so renamed pages keep a redirect at their old address.
                $results[] = $this->publishPageWithoutFeeds((int) $pageId, $userId, self::OLD_SLUG_REDIRECT, $siteHash, !$full);
            }
        } finally {
            $commit();
        }
        return $results;
    }

    /**
     * Close a Publish all run: sitemap, search index, plugin hook and automatic deploys.
     *
     * @param list<int> $pageIds
     * @param list<array<string, mixed>> $results
     */
    public function finishAll(?int $userId, array $pageIds, array $results = []): array
    {
        $this->writeSitemap('all');
        $deploy = $this->finishPublish('all', $userId, $pageIds);
        $skipped = count(array_filter($results, static fn (array $r): bool => !empty($r['skipped'])));
        return ['ok' => true, 'pages' => $results, 'skipped' => $skipped, 'built' => count($results) - $skipped]
            + ($deploy === [] ? [] : ['deploy' => $deploy]);
    }

    /**
     * Roll a page back to an earlier published snapshot. The snapshot HTML is written as-is
     * (no recompile), and a new revision records the rollback so it can be undone. When the
     * revision kept its draft, the page settings and block tree are restored too, so the next
     * publish keeps the rollback; older revisions without one leave the draft untouched.
     */
    public function restoreRevision(
        int $pageId,
        int $revisionId,
        ?int $userId = null,
        string $oldSlugAction = self::OLD_SLUG_REDIRECT
    ): array {
        $page = PageRepository::get($pageId, false);
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before rolling back');
        }
        $revision = PageRepository::revision($pageId, $revisionId);
        $snapshot = $revision['snapshot'];
        $skipped = 0;
        if (is_array($snapshot)) {
            // The draft about to be replaced stays recoverable from the Drafts list.
            PageHistory::checkpoint($pageId, PageHistory::KIND_BEFORE_RESTORE, $userId, 'Before rolling back to version ' . $revisionId, true);
            $skipped = PageRepository::restoreDraft($pageId, $snapshot);
            $snapshot = PageRepository::draftSnapshot($pageId);
        }
        $relative = Compiler::outputPath((string) $page['slug']);
        $this->writeSiteFile($relative, $revision['html']);
        if (SiteFiles::notFoundPageId() === $pageId) {
            SiteFiles::writeNotFound($this, (string) $page['slug'], $revision['html']);
        }
        PageRepository::addRevision($pageId, $revision['html'], $userId, $snapshot);
        PageRepository::markPublished($pageId);
        $moved = $this->settleSlug($page, $oldSlugAction);
        $this->writeSitemap('rollback');
        Auth::audit($userId ?? 0, 'rollback', $relative . '#' . $revisionId);
        $deploy = Deployer::auto('rollback', $userId);
        return ($deploy === [] ? [] : ['deploy' => $deploy]) + [
            'ok' => true,
            'path' => $relative,
            'url' => Compiler::pageUrl((string) $page['slug']),
            'restored_revision' => $revisionId,
            'draft_restored' => $snapshot !== null,
            'skipped_blocks' => $skipped,
            'moved' => $moved,
            'page' => PageRepository::get($pageId, false),
            'revisions' => PageRepository::revisions($pageId),
        ];
    }

    /** Accept 'YYYY-MM-DD HH:MM[:SS]' (UTC, a T separator or a trailing Z are fine) and return it as SQLite datetime text. */
    public static function normalizeRestoreTime(mixed $value): string
    {
        $text = trim((string) $value);
        if (!preg_match('/^(\d{4}-\d{2}-\d{2})[ T](\d{2}:\d{2})(:\d{2})?(?:\.\d+)?Z?$/', $text, $m)) {
            Response::error('Choose a date and time to restore to');
        }
        return $m[1] . ' ' . $m[2] . (($m[3] ?? '') !== '' ? $m[3] : ':59');
    }

    /**
     * What a site rollback to $at (UTC) would do: for each page that is not archived, the newest
     * published version made at or before $at. Pages already live on that version are unchanged,
     * pages first published after $at have no version to go back to and are left as they are.
     *
     * @return array{at: string, restore: list<array<string, mixed>>, unchanged: int, skipped: list<array<string, mixed>>}
     */
    public static function planSiteRestore(string $at): array
    {
        $at = self::normalizeRestoreTime($at);
        $pdo = Database::pdo();
        $pick = $pdo->prepare('SELECT id, created_at, label, html FROM page_revisions WHERE page_id = ? AND created_at <= ? ORDER BY id DESC LIMIT 1');
        $latest = $pdo->prepare('SELECT id, html FROM page_revisions WHERE page_id = ? ORDER BY id DESC LIMIT 1');
        $plan = ['at' => $at, 'restore' => [], 'unchanged' => 0, 'skipped' => []];
        foreach (PageRepository::active() as $page) {
            $pageId = (int) $page['id'];
            $latest->execute([$pageId]);
            $live = $latest->fetch();
            if (!$live) {
                continue;
            }
            $pick->execute([$pageId, $at]);
            $rev = $pick->fetch();
            $entry = ['page_id' => $pageId, 'title' => (string) $page['title'], 'slug' => (string) $page['slug']];
            if (!$rev) {
                $plan['skipped'][] = $entry + ['reason' => 'First published after this time'];
            } elseif ((int) $rev['id'] === (int) $live['id'] || $rev['html'] === $live['html']) {
                $plan['unchanged']++;
            } else {
                $plan['restore'][] = $entry + ['revision_id' => (int) $rev['id'], 'version_time' => (string) $rev['created_at'], 'label' => (string) $rev['label']];
            }
        }
        return $plan;
    }

    /**
     * Roll every page back to how it was live at $at. Each page is restored like a single
     * rollback (live HTML and draft, with a new revision so it can be undone page by page).
     *
     * @return array<string, mixed>
     */
    public function restoreSiteAt(string $at, ?int $userId = null, string $oldSlugAction = self::OLD_SLUG_REDIRECT): array
    {
        $plan = self::planSiteRestore($at);
        $done = [];
        $failed = [];
        foreach ($plan['restore'] as $entry) {
            try {
                $result = $this->restoreRevision((int) $entry['page_id'], (int) $entry['revision_id'], $userId, $oldSlugAction);
                $done[] = $entry + ['draft_restored' => $result['draft_restored'], 'skipped_blocks' => $result['skipped_blocks']];
            } catch (Throwable $e) {
                $failed[] = $entry + ['error' => $e->getMessage()];
            }
        }
        Auth::audit($userId ?? 0, 'site_rollback', $plan['at']);
        return ['ok' => $failed === [], 'at' => $plan['at'], 'restored' => $done, 'failed' => $failed, 'unchanged' => $plan['unchanged'], 'skipped' => $plan['skipped']];
    }

    /**
     * Remove a page's published HTML and the redirect pages at its old addresses, keep a backup
     * of each removed file, and rewrite the sitemap from pages that are not archived and not
     * hidden from search. Redirect rows are kept for an archived page, so publishing it again
     * brings them back.
     *
     * @param array<string, mixed> $page
     */
    public function unpublishPage(array $page): void
    {
        $pageId = (int) ($page['id'] ?? 0);
        $liveSlug = (string) (($page['published_slug'] ?? null) ?: ($page['slug'] ?? ''));
        $relative = Compiler::outputPath($liveSlug);
        if (!self::addressOwnedByOther($liveSlug, $pageId)) {
            $this->removeSiteFile($relative);
        }
        foreach (self::redirectSlugs($pageId) as $old) {
            if (!self::addressOwnedByOther($old, $pageId)) {
                $this->removeSiteFile(Compiler::outputPath($old));
            }
        }
        if (SiteFiles::isNotFoundPage($pageId)) {
            SiteFiles::removeNotFound($this);
        }
        $pdo = Database::pdo();
        $exists = $pdo->prepare('SELECT 1 FROM pages WHERE id = ?');
        $exists->execute([$pageId]);
        if ($exists->fetchColumn() === false) {
            $pdo->prepare('DELETE FROM page_redirects WHERE page_id = ?')->execute([$pageId]);
        } else {
            $pdo->prepare('UPDATE pages SET published_slug = NULL WHERE id = ?')->execute([$pageId]);
        }
        $this->writeSitemap('unpublish');
        $user = Auth::user();
        PluginHooks::action(PluginHooks::UNPUBLISH_AFTER, [
            'page_id' => (int) ($page['id'] ?? 0),
            'slug' => (string) ($page['slug'] ?? ''),
            'path' => $relative,
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
        Deployer::auto('unpublish', $user ? (int) $user['id'] : null);
    }

    /**
     * @param list<int> $pageIds
     * @return list<array<string, mixed>> deploy results for targets that deploy automatically
     */
    private function finishPublish(string $scope, ?int $userId, array $pageIds): array
    {
        $changed = array_values(array_unique(self::$written));
        $removed = array_values(array_unique(self::$removed));
        self::$written = [];
        self::$removed = [];
        PluginHooks::action(PluginHooks::PUBLISH_FINISHED, [
            'scope' => $scope,
            'user_id' => $userId,
            'page_ids' => array_values($pageIds),
            'files_changed' => $changed,
            'files_removed' => array_values(array_diff($removed, $changed)),
        ]);
        return Deployer::auto('publish', $userId);
    }

    /**
     * Rewrite sitemap.xml, robots.txt, llms.txt and search-index.json from the current site,
     * running their plugin hooks. For plugins that publish content outside the page tree.
     */
    public function refreshSiteFiles(): void
    {
        $this->writeSitemap('refresh');
    }

    private function writeSitemap(string $scope): void
    {
        GeneratedPages::sync($this);
        $entries = [];
        $notFound = SiteFiles::notFoundPageId();
        foreach (PageRepository::active() as $page) {
            if (!empty($page['noindex']) || (int) $page['id'] === $notFound) {
                continue;
            }
            $entry = [
                'loc' => SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl((string) ($page['slug'] ?? '')))),
                // The day the live page was last published, not the last draft edit.
                'lastmod' => substr((string) (($page['published_at'] ?? '') !== '' ? $page['published_at'] : ($page['updated_at'] ?? date('Y-m-d'))), 0, 10),
            ];
            $images = SiteSpeed::sitemapImages($this, (string) ($page['published_slug'] ?? $page['slug'] ?? ''));
            if ($images !== []) {
                $entry['images'] = $images;
            }
            // One-page sites: list the menu sections' anchors (written as a comment, since sitemaps ignore fragments).
            $anchors = array_column(BlockOptions::menuSections(PageRepository::tree((int) $page['id'])), 'anchor');
            if ($anchors !== []) {
                $entry['anchors'] = $anchors;
            }
            // Translations list each other, so search engines serve the right language.
            foreach (Languages::alternates($page) as $alt) {
                $entry['alternates'][] = [
                    'hreflang' => $alt['hreflang'],
                    'href' => SiteFiles::absolute($alt['path']),
                ];
            }
            $entries[] = $entry;
        }
        array_push($entries, ...GeneratedPages::sitemapEntries());
        $filtered = PluginHooks::filter(PluginHooks::SITEMAP_URLS, $entries, ['scope' => $scope]);
        if (!is_array($filtered)) {
            $filtered = $entries;
        }
        $this->writeSiteFile('sitemap.xml', (new Compiler())->compileSitemap($filtered));
        SiteFiles::writeTextFiles($this);
        SiteSearch::write($this);
        if ($scope === 'all' && SharedAssets::enabled()) {
            SharedAssets::prune();
        }
    }

    /**
     * Slugs this page used to be published under that now hold a redirect page.
     *
     * @return list<string>
     */
    public static function redirectSlugs(int $pageId): array
    {
        $stmt = Database::pdo()->prepare('SELECT slug FROM page_redirects WHERE page_id = ? ORDER BY slug');
        $stmt->execute([$pageId]);
        return array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN));
    }

    /**
     * After a page's file is written: deal with the file at its previous address (redirect or
     * delete), point every redirect the page owns at its current address, and record the slug
     * the live file now uses. Returns what happened to the old address, or null when the slug
     * did not change.
     *
     * @param array<string, mixed> $page
     * @return array{from: string, action: string}|null
     */
    private function settleSlug(array $page, string $oldSlugAction): ?array
    {
        $pageId = (int) $page['id'];
        $slug = (string) $page['slug'];
        $old = (string) ($page['published_slug'] ?? '');
        $pdo = Database::pdo();

        // This page now owns the file at its own address, so nothing may redirect from it.
        $pdo->prepare('DELETE FROM page_redirects WHERE slug = ?')->execute([$slug]);
        Redirects::pageNowLiveAt($slug);

        $moved = null;
        if ($old !== '' && $old !== $slug) {
            $from = Compiler::outputPath($old);
            if (self::addressOwnedByOther($old, $pageId)) {
                // Another page has already published to the old address. Leave its file alone.
                $moved = ['from' => $from, 'action' => 'taken'];
            } elseif (self::oldSlugAction($oldSlugAction) === self::OLD_SLUG_DELETE) {
                $this->removeSiteFile($from);
                $pdo->prepare('DELETE FROM page_redirects WHERE slug = ?')->execute([$old]);
                $moved = ['from' => $from, 'action' => self::OLD_SLUG_DELETE];
            } else {
                $pdo->prepare('INSERT OR REPLACE INTO page_redirects (slug, page_id) VALUES (?, ?)')
                    ->execute([$old, $pageId]);
                $moved = ['from' => $from, 'action' => self::OLD_SLUG_REDIRECT];
            }
        }

        foreach (self::redirectSlugs($pageId) as $redirect) {
            if (self::addressOwnedByOther($redirect, $pageId)) {
                $pdo->prepare('DELETE FROM page_redirects WHERE slug = ?')->execute([$redirect]);
                continue;
            }
            $this->writeRedirectFile($redirect, $slug, (string) ($page['title'] ?? ''));
        }

        $pdo->prepare('UPDATE pages SET published_slug = ? WHERE id = ?')->execute([$slug, $pageId]);
        if ($old !== '' && $old !== $slug && ($moved['action'] ?? '') !== 'taken') {
            // A real 301 for the old address, whether or not the small redirect page stays.
            Redirects::pageRenamed($pageId, $old, $slug);
        }
        Redirects::sync();
        return $moved;
    }

    /**
     * True when another page's live file, or another page's redirect, sits at this slug.
     */
    private static function addressOwnedByOther(string $slug, int $pageId): bool
    {
        $pdo = Database::pdo();
        $stmt = $pdo->prepare('SELECT 1 FROM pages WHERE published_slug = ? AND id != ? LIMIT 1');
        $stmt->execute([$slug, $pageId]);
        if ($stmt->fetchColumn() !== false) {
            return true;
        }
        $stmt = $pdo->prepare('SELECT 1 FROM page_redirects WHERE slug = ? AND page_id != ? LIMIT 1');
        $stmt->execute([$slug, $pageId]);
        return $stmt->fetchColumn() !== false;
    }

    private function writeRedirectFile(string $fromSlug, string $toSlug, string $title): void
    {
        $fromPath = Compiler::outputPath($fromSlug);
        $href = self::relativeUrlTo($fromPath, Compiler::outputPath($toSlug));
        $canonical = Compiler::absoluteUrl(Compiler::pageUrl($toSlug));
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
        $label = $title !== '' ? $title : $toSlug;
        $html = "<!DOCTYPE html>\n<html lang=\"en\">\n<head>\n<meta charset=\"utf-8\">\n"
            . '<title>' . $e($label) . "</title>\n"
            . "<meta name=\"robots\" content=\"noindex\">\n"
            . '<link rel="canonical" href="' . $e($canonical) . "\">\n"
            . '<meta http-equiv="refresh" content="0; url=' . $e($href) . "\">\n"
            . "</head>\n<body>\n"
            . '<p>This page has moved to <a href="' . $e($href) . '">' . $e($label) . "</a>.</p>\n"
            . "</body>\n</html>\n";
        $this->writeSiteFile($fromPath, $html);
    }

    private function publishPageWithoutFeeds(
        int $pageId,
        ?int $userId = null,
        string $oldSlugAction = self::OLD_SLUG_REDIRECT,
        ?string $siteHash = null,
        bool $skipUnchanged = false
    ): array {
        // Publish all passes the site hash: a page built from the same inputs whose file is intact is left alone.
        $inputHash = $siteHash !== null ? PublishCache::inputHash($pageId, $siteHash) : '';
        if ($skipUnchanged && PublishCache::isCurrent($pageId, $inputHash, $this)) {
            $page = PageRepository::get($pageId, false);
            if (($page['status'] ?? '') !== 'published') {
                PageRepository::markPublished($pageId);
                $page = PageRepository::get($pageId, false);
            }
            return [
                'ok' => true,
                'skipped' => true,
                'path' => Compiler::outputPath((string) $page['slug']),
                'moved' => null,
                'url' => Compiler::pageUrl((string) $page['slug']),
                'page' => $page,
            ];
        }
        PluginHooks::action(PluginHooks::PUBLISH_BEFORE, [
            'page_id' => $pageId,
            'page_kind' => PageRepository::kindOf($pageId),
            'user_id' => $userId,
        ]);
        $page = PageRepository::get($pageId, false);
        OgCard::ensure($this, $page);
        $html = (new Compiler())->compilePage($pageId, false);
        $relative = Compiler::outputPath((string) $page['slug']);
        $this->writeSiteFile($relative, $html);
        if (SiteFiles::notFoundPageId() === $pageId) {
            SiteFiles::writeNotFound($this, (string) $page['slug'], $html);
        }
        PageRepository::addRevision($pageId, $html, $userId, PageRepository::draftSnapshot($pageId));
        PageRepository::markPublished($pageId);
        PrivacyStatus::record($pageId, $page, $html);
        $moved = $this->settleSlug($page, $oldSlugAction);
        if ($inputHash !== '') {
            PublishCache::record($pageId, $inputHash, $html, $relative);
        }
        Auth::audit($userId ?? 0, 'publish', $relative);
        $result = [
            'ok' => true,
            'path' => $relative,
            'moved' => $moved,
            'url' => Compiler::pageUrl((string) $page['slug']),
            'page' => PageRepository::get($pageId, false),
        ];
        PluginHooks::action(PluginHooks::PUBLISH_AFTER, [
            'page_id' => $pageId,
            'page_kind' => PageRepository::kindOf($pageId),
            'user_id' => $userId,
            'result' => $result,
        ]);
        return $result;
    }

    /**
     * Write a file under the site root: back up the old one, then rename the new one into place.
     * A file that already holds exactly this content is left alone, so republishing an unchanged
     * page neither touches it nor pushes older backups out of the retention window.
     */
    public function writeSiteFile(string $relativePath, string $content): void
    {
        $full = $this->resolvePath($relativePath);

        if (is_file($full)) {
            if (filesize($full) === strlen($content) && file_get_contents($full) === $content) {
                return;
            }
            $this->backup($relativePath, $full);
        }

        $tmp = $full . '.tmp.' . bin2hex(random_bytes(4));
        if (file_put_contents($tmp, $content) === false) {
            Response::error('Failed to write file', 500);
        }
        if (!rename($tmp, $full)) {
            @unlink($tmp);
            Response::error('Failed to save file', 500);
        }
        self::$written[] = ltrim(str_replace('\\', '/', $relativePath), '/');
    }

    /**
     * Delete a published file, keeping a backup. Does nothing when the file does not exist.
     */
    public function removeSiteFile(string $relativePath): void
    {
        $full = $this->siteFile($relativePath);
        if ($full === null || !is_file($full)) {
            return;
        }
        $this->backup($relativePath, $full);
        if (!unlink($full)) {
            Response::error('Failed to remove published file', 500);
        }
        self::$removed[] = ltrim(str_replace('\\', '/', $relativePath), '/');
    }

    /**
     * Files and folders directly under a folder of the site root (or all below it when
     * $recursive). Skips dotfiles and symlinks. A folder that does not exist is empty.
     *
     * @return list<array{path: string, name: string, type: 'file'|'dir', size: int|null, modified: int}>
     */
    public function listSiteFiles(string $relativePath = '', bool $recursive = false): array
    {
        $root = realpath(Config::siteRoot());
        if ($root === false) {
            throw new PluginException('Invalid path');
        }
        $relative = trim(str_replace('\\', '/', $relativePath), '/');
        $dir = $root;
        if ($relative !== '') {
            $full = $this->siteFile($relative);
            if ($full === null || is_link($full) || !is_dir($full)) {
                return [];
            }
            $dir = realpath($full);
            if ($dir === false || ($dir !== $root && !str_starts_with($dir, $root . DIRECTORY_SEPARATOR))) {
                throw new PluginException('Path traversal denied');
            }
        }
        $out = [];
        $this->collectSiteFiles($dir, $relative, $recursive, $out);
        usort($out, static fn (array $a, array $b): int => strcmp($a['path'], $b['path']));
        return $out;
    }

    /**
     * @param list<array<string, mixed>> $out
     */
    private function collectSiteFiles(string $dir, string $relative, bool $recursive, array &$out): void
    {
        $names = scandir($dir);
        if ($names === false) {
            return;
        }
        foreach ($names as $name) {
            if ($name === '.' || $name === '..' || $name[0] === '.') {
                continue;
            }
            $full = $dir . DIRECTORY_SEPARATOR . $name;
            if (is_link($full)) {
                continue;
            }
            $path = $relative === '' ? $name : $relative . '/' . $name;
            $isDir = is_dir($full);
            if (!$isDir && !is_file($full)) {
                continue;
            }
            if (count($out) >= self::MAX_LISTED) {
                throw new PluginException('Too many files to list; list a narrower folder');
            }
            $out[] = [
                'path' => $path,
                'name' => $name,
                'type' => $isDir ? 'dir' : 'file',
                'size' => $isDir ? null : (int) filesize($full),
                'modified' => (int) filemtime($full),
            ];
            if ($isDir && $recursive) {
                $this->collectSiteFiles($full, $path, true, $out);
            }
        }
    }

    /**
     * Absolute path for a file under the site root, creating its folder when needed.
     * Rejects "..", empty paths and anything that resolves outside the site root.
     */
    public function resolvePath(string $relativePath): string
    {
        $full = $this->siteFile($relativePath);
        if ($full === null) {
            $relative = ltrim(str_replace('\\', '/', $relativePath), '/');
            $dir = dirname(Config::siteRoot() . '/' . $relative);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new PluginException('Could not create folder for ' . $relative);
            }
            $full = $this->siteFile($relativePath);
        }
        if ($full === null) {
            throw new PluginException('Invalid path');
        }
        return $full;
    }

    /**
     * Absolute path of a published file. Null when its directory does not exist yet.
     */
    public function siteFile(string $relativePath): ?string
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            throw new PluginException('Invalid path');
        }

        $root = realpath(Config::siteRoot());
        if ($root === false) {
            throw new PluginException('Invalid path');
        }
        $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $realDir = realpath(dirname($full));
        if ($realDir === false) {
            return null;
        }
        if ($realDir !== $root && !str_starts_with($realDir, $root . DIRECTORY_SEPARATOR)) {
            throw new PluginException('Path traversal denied');
        }
        return $realDir . DIRECTORY_SEPARATOR . basename($full);
    }

    public static function relativeUrlTo(string $fromFile, string $toPath): string
    {
        $fromDir = str_replace('\\', '/', dirname($fromFile));
        if ($fromDir === '.') {
            $fromDir = '';
        }
        $toPath = str_replace('\\', '/', ltrim($toPath, '/'));
        $fromParts = $fromDir === '' ? [] : explode('/', $fromDir);
        $toParts = explode('/', $toPath);
        while ($fromParts && $toParts && $fromParts[0] === $toParts[0]) {
            array_shift($fromParts);
            array_shift($toParts);
        }
        $prefix = count($fromParts) > 0 ? str_repeat('../', count($fromParts)) : '';
        return $prefix . implode('/', $toParts);
    }

    private function backup(string $relativePath, string $fullPath): void
    {
        $backupDir = Config::dataDir() . '/backups';
        if (!is_dir($backupDir)) {
            mkdir($backupDir, 0750, true);
        }
        $safe = str_replace(['/', '\\'], '__', $relativePath);
        $dir = $backupDir . '/' . $safe;
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        $ext = pathinfo($fullPath, PATHINFO_EXTENSION) ?: 'html';
        copy($fullPath, $dir . '/' . date('Y-m-d_His') . '.' . $ext);
        $files = glob($dir . '/*.' . $ext) ?: [];
        rsort($files);
        $keep = Config::backupRetention();
        foreach (array_slice($files, $keep) as $old) {
            @unlink($old);
        }
    }
}
