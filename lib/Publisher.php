<?php

declare(strict_types=1);

class Publisher
{
    public function publishPage(int $pageId, ?int $userId = null): array
    {
        $page = PageRepository::get($pageId, false);
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before publishing');
        }
        $result = $this->publishPageWithoutFeeds($pageId, $userId);
        $this->writeSitemap('page');
        $this->finishPublish('page', $userId, [$pageId]);
        return $result;
    }

    public function publishAll(?int $userId = null): array
    {
        $results = [];
        $pageIds = [];
        foreach (PageRepository::active() as $page) {
            $pageIds[] = (int) $page['id'];
            $results[] = $this->publishPageWithoutFeeds((int) $page['id'], $userId);
        }
        $this->writeSitemap('all');
        $this->finishPublish('all', $userId, $pageIds);
        return ['ok' => true, 'pages' => $results];
    }

    /**
     * Roll a page back to an earlier published snapshot. The snapshot HTML is written as-is
     * (no recompile), and a new revision records the rollback so it can be undone. When the
     * revision kept its draft, the page settings and block tree are restored too, so the next
     * publish keeps the rollback; older revisions without one leave the draft untouched.
     */
    public function restoreRevision(int $pageId, int $revisionId, ?int $userId = null): array
    {
        $page = PageRepository::get($pageId, false);
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before rolling back');
        }
        $revision = PageRepository::revision($pageId, $revisionId);
        $snapshot = $revision['snapshot'];
        $skipped = 0;
        if (is_array($snapshot)) {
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
        $this->writeSitemap('rollback');
        Auth::audit($userId ?? 0, 'rollback', $relative . '#' . $revisionId);
        return [
            'ok' => true,
            'path' => $relative,
            'url' => Compiler::pageUrl((string) $page['slug']),
            'restored_revision' => $revisionId,
            'draft_restored' => $snapshot !== null,
            'skipped_blocks' => $skipped,
            'page' => PageRepository::get($pageId, false),
            'revisions' => PageRepository::revisions($pageId),
        ];
    }

    /**
     * Remove a page's published HTML, keep a backup when a file exists, and rewrite the sitemap
     * from pages that are not archived and not hidden from search.
     *
     * @param array<string, mixed> $page
     */
    public function unpublishPage(array $page): void
    {
        $relative = Compiler::outputPath((string) ($page['slug'] ?? ''));
        $this->removeSiteFile($relative);
        if (SiteFiles::isNotFoundPage((int) ($page['id'] ?? 0))) {
            SiteFiles::removeNotFound($this);
        }
        $this->writeSitemap('unpublish');
        $user = Auth::user();
        PluginHooks::action(PluginHooks::UNPUBLISH_AFTER, [
            'page_id' => (int) ($page['id'] ?? 0),
            'slug' => (string) ($page['slug'] ?? ''),
            'path' => $relative,
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
    }

    /**
     * @param list<int> $pageIds
     */
    private function finishPublish(string $scope, ?int $userId, array $pageIds): void
    {
        PluginHooks::action(PluginHooks::PUBLISH_FINISHED, [
            'scope' => $scope,
            'user_id' => $userId,
            'page_ids' => array_values($pageIds),
        ]);
    }

    private function writeSitemap(string $scope): void
    {
        $entries = [];
        $notFound = SiteFiles::notFoundPageId();
        foreach (PageRepository::active() as $page) {
            if (!empty($page['noindex']) || (int) $page['id'] === $notFound) {
                continue;
            }
            $entries[] = [
                'loc' => SiteFiles::absolute(Compiler::absoluteUrl(Compiler::pageUrl((string) ($page['slug'] ?? '')))),
                'lastmod' => substr((string) ($page['updated_at'] ?? date('Y-m-d')), 0, 10),
            ];
        }
        $filtered = PluginHooks::filter(PluginHooks::SITEMAP_URLS, $entries, ['scope' => $scope]);
        if (!is_array($filtered)) {
            $filtered = $entries;
        }
        $this->writeSiteFile('sitemap.xml', (new Compiler())->compileSitemap($filtered));
        SiteFiles::writeTextFiles($this);
    }

    private function publishPageWithoutFeeds(int $pageId, ?int $userId = null): array
    {
        PluginHooks::action(PluginHooks::PUBLISH_BEFORE, [
            'page_id' => $pageId,
            'user_id' => $userId,
        ]);
        $page = PageRepository::get($pageId, false);
        $html = (new Compiler())->compilePage($pageId, false);
        $relative = Compiler::outputPath((string) $page['slug']);
        $this->writeSiteFile($relative, $html);
        if (SiteFiles::notFoundPageId() === $pageId) {
            SiteFiles::writeNotFound($this, (string) $page['slug'], $html);
        }
        PageRepository::addRevision($pageId, $html, $userId, PageRepository::draftSnapshot($pageId));
        PageRepository::markPublished($pageId);
        Auth::audit($userId ?? 0, 'publish', $relative);
        $result = [
            'ok' => true,
            'path' => $relative,
            'url' => Compiler::pageUrl((string) $page['slug']),
            'page' => PageRepository::get($pageId, false),
        ];
        PluginHooks::action(PluginHooks::PUBLISH_AFTER, [
            'page_id' => $pageId,
            'user_id' => $userId,
            'result' => $result,
        ]);
        return $result;
    }

    public function writeSiteFile(string $relativePath, string $content): void
    {
        $full = $this->resolvePath($relativePath);
        $dir = dirname($full);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }

        if (is_file($full)) {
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
    }

    public function resolvePath(string $relativePath): string
    {
        $relativePath = str_replace('\\', '/', $relativePath);
        $relativePath = ltrim($relativePath, '/');
        if ($relativePath === '' || str_contains($relativePath, '..')) {
            throw new PluginException('Invalid path');
        }

        $siteRoot = Config::siteRoot();
        $full = $siteRoot . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relativePath);
        $dir = dirname($full);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        $realDir = realpath($dir);
        $root = realpath($siteRoot);
        if ($realDir === false || $root === false) {
            throw new PluginException('Invalid path');
        }
        $resolved = $realDir . DIRECTORY_SEPARATOR . basename($full);
        if (!str_starts_with($resolved, $root)) {
            throw new PluginException('Path traversal denied');
        }
        return $resolved;
    }

    /**
     * Absolute path of a published file. Null when its directory does not exist yet.
     */
    private function siteFile(string $relativePath): ?string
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
