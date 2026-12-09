<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiPages
{
    /** Pages and everything around them: history, review, trash, publishing, shares, find and replace, system. */
    public static function routes(Router $r): void
    {
        $publishPerm = 'perm:' . UserPermissions::CORE_PUBLISH;

        $r->add('GET', '/api/pages', 'auth', static function (): void {
            // Pages a plugin kind keeps out of the page editor stay out unless ?kind= asks for that kind.
            $kind = PageKinds::clean($_GET['kind'] ?? '');
            $listed = $kind !== '' ? PageRepository::ofKind($kind) : PageRepository::listed('pages');
            Response::json([
                'pages' => $listed,
                'kinds' => array_values(PageKinds::all()),
                'columns' => PluginListColumns::all(),
                'column_values' => (object) PluginListColumns::values($listed),
            ]);
        });

        $r->add('POST', '/api/pages', 'csrf', static function (array $p, array $user): void {
            $page = PageRepository::create(Api::jsonBody());
            Auth::audit((int) $user['id'], 'create_page', $page['slug']);
            Response::json(['page' => $page]);
        });

        $r->add('POST', '/api/pages/bulk', 'csrf', static function (array $p, array $user): void {
            Response::json(self::bulkPages(Api::jsonBody(), $user));
        });

        $r->add('GET', '/api/dashboard', 'auth', static function (array $p, array $user): void {
            Response::json(self::dashboard($user));
        });

        $r->add('GET', '/api/pages/{id:int}/inbound-links', 'auth', static function (array $p): void {
            $id = $p['id'];
            $page = PageRepository::get($id, false);
            Response::json(['links' => (new LinkChecker())->inbound($id), 'targets' => self::redirectTargets($id, (string) $page['slug'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/archive', 'csrf', static function (array $p, array $user): void {
            $id = $p['id'];
            $redirectTo = trim((string) (Api::jsonBody()['redirect_to'] ?? ''));
            $page = PageRepository::archive($id);
            (new Publisher())->unpublishPage($page);
            if ($redirectTo !== '') {
                // Visitors and search engines that still use the old address are sent on (301), as with a renamed page.
                try {
                    Redirects::upsert(Compiler::pageUrl((string) $page['slug']), $redirectTo, 301, 'page-removed');
                    Redirects::sync();
                } catch (InvalidArgumentException $e) {
                    Response::error($e->getMessage());
                }
            }
            Auth::audit((int) $user['id'], 'archive_page', $page['slug']);
            Response::json(['page' => PageRepository::get($id, false)]);
        });

        $r->add('POST', '/api/pages/{id:int}/duplicate', 'csrf', static function (array $p, array $user): void {
            $page = PageRepository::duplicate($p['id']);
            Auth::audit((int) $user['id'], 'duplicate_page', $page['slug']);
            Response::json(['page' => $page]);
        });

        $r->add('POST', '/api/pages/{id:int}/translate', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $page = Languages::translate($p['id'], (string) ($body['lang'] ?? ''));
            Auth::audit((int) $user['id'], 'translate_page', $page['slug']);
            Response::json(['page' => $page]);
        });

        $r->add('POST', '/api/pages/{id:int}/restore', 'csrf', static function (array $p, array $user): void {
            $page = PageRepository::restore($p['id']);
            Auth::audit((int) $user['id'], 'restore_page', $page['slug']);
            Response::json(['page' => $page]);
        });

        $r->add('GET', '/api/pages/{id:int}', 'auth', static function (array $p): void {
            Response::json(['page' => PageRepository::get($p['id'])]);
        });

        $r->add(['PUT', 'POST'], '/api/pages/{id:int}', 'csrf', static function (array $p, array $user): void {
            $id = $p['id'];
            $before = PageRepository::get($id, false);
            $body = Api::jsonBody();
            if (trim((string) ($body['publish_at'] ?? '')) !== '' && trim((string) ($body['publish_at'] ?? '')) !== trim((string) ($before['publish_at'] ?? ''))) {
                // Scheduling a publish is publishing.
                Auth::requirePermission(UserPermissions::CORE_PUBLISH);
            }
            $page = PageRepository::update($id, $body);
            Auth::audit((int) $user['id'], 'save_page', $page['slug'], Api::changes($before, $page, [
                'title', 'slug', 'template_id', 'lang', 'seo_title', 'seo_description', 'status', 'noindex',
                'og_title', 'og_image', 'og_image_alt', 'canonical_url', 'schema_json', 'publish_at', 'unpublish_at',
            ]) + ['page_id' => $id]);
            Response::json(['page' => $page]);
        });

        $r->add('DELETE', '/api/pages/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            $id = $p['id'];
            $page = PageRepository::get($id, false);
            PageRepository::delete($id);
            (new Publisher())->unpublishPage($page);
            Auth::audit((int) $user['id'], 'delete_page', $page['slug']);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/pages/{id:int}/preview', 'csrf', static function (array $p): void {
            $html = (new Compiler())->compilePage($p['id'], true, Api::jsonBody() ?: null);
            Response::json(['html' => $html]);
        });

        $r->add('GET', '/api/pages/{id:int}/preview', 'auth', static function (array $p): void {
            $html = (new Compiler())->compilePage($p['id'], true);
            Response::html($html);
        });

        $r->add('GET', '/api/pages/{id:int}/link-check', 'auth', static function (array $p): void {
            Response::json(['pages' => [(new LinkChecker())->checkPage($p['id'])]]);
        });

        $r->add('GET', '/api/pages/{id:int}/a11y-check', 'auth', static function (array $p): void {
            Response::json(['pages' => [(new AccessibilityChecker())->checkPage($p['id'])]]);
        });

        $r->add('GET', '/api/a11y-check', 'admin', static function (): void {
            Response::json(['pages' => (new AccessibilityChecker())->checkAll()]);
        });

        $r->add('GET', '/api/link-check', 'admin', static function (): void {
            Response::json(['pages' => (new LinkChecker())->checkAll()]);
        });

        $r->add('POST', '/api/pages/{id:int}/publish', 'csrf', static function (array $p, array $user): void {
            $oldSlugAction = Publisher::oldSlugAction(Api::jsonBody()['old_slug_action'] ?? null);
            try {
                $published = (new Publisher())->publishPage($p['id'], (int) $user['id'], $oldSlugAction);
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id'], $p['id']);
                throw $e;
            }
            Response::json($published);
        });

        $r->add('GET', '/api/pages/{id:int}/revisions', 'auth', static function (array $p): void {
            Response::json(['revisions' => PageRepository::revisions($p['id'])]);
        });

        $r->add('GET', '/api/pages/{id:int}/revisions/{rev:int}', 'auth', static function (array $p): void {
            Response::json(['revision' => PageRepository::revision($p['id'], $p['rev'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/revisions/{rev:int}/restore', 'csrf', static function (array $p, array $user): void {
            $oldSlugAction = Publisher::oldSlugAction(Api::jsonBody()['old_slug_action'] ?? null);
            Response::json((new Publisher())->restoreRevision($p['id'], $p['rev'], (int) $user['id'], $oldSlugAction));
        });

        $r->add('POST', '/api/pages/{id:int}/revisions/{rev:int}/meta', 'csrf', static function (array $p): void {
            $body = Api::jsonBody();
            $label = array_key_exists('label', $body) ? (string) $body['label'] : null;
            $pinned = array_key_exists('pinned', $body) ? (bool) $body['pinned'] : null;
            Response::json(['revision' => PageHistory::setRevisionMeta($p['id'], $p['rev'], $label, $pinned)]);
        });

        $r->add('GET', '/api/pages/{id:int}/revisions/{rev:int}/compare/{other:int}', 'auth', static function (array $p): void {
            Response::json(['compare' => PageHistory::compare($p['id'], $p['rev'], $p['other'])]);
        });

        $r->add('GET', '/api/pages/{id:int}/checkpoints', 'auth', static function (array $p): void {
            Response::json(['checkpoints' => PageHistory::checkpoints($p['id'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/checkpoints', 'csrf', static function (array $p, array $user): void {
            $label = (string) (Api::jsonBody()['label'] ?? '');
            PageRepository::get($p['id'], false);
            PageHistory::checkpoint($p['id'], PageHistory::KIND_MANUAL, (int) $user['id'], $label, true);
            Response::json(['checkpoints' => PageHistory::checkpoints($p['id'])]);
        });

        $r->add('GET', '/api/pages/{id:int}/checkpoints/{cp:int}', 'auth', static function (array $p): void {
            Response::json(['checkpoint' => PageHistory::checkpointRow($p['id'], $p['cp'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/checkpoints/{cp:int}/restore', 'csrf', static function (array $p, array $user): void {
            Response::json(PageHistory::restoreCheckpoint($p['id'], $p['cp'], (int) $user['id']));
        });

        $r->add('GET', '/api/site/restore-points', 'admin', static function (): void {
            Response::json(['restore_points' => PageHistory::restorePoints()]);
        });

        $r->add('GET', '/api/site/rollback', 'admin', static function (): void {
            Response::json(['plan' => Publisher::planSiteRestore((string) ($_GET['at'] ?? ''))]);
        });

        $r->add('POST', '/api/site/rollback', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            if (($body['confirm'] ?? '') !== 'rollback') {
                Response::error('Site rollback not confirmed');
            }
            @set_time_limit(0);
            Response::json((new Publisher())->restoreSiteAt(
                Publisher::normalizeRestoreTime($body['at'] ?? ''),
                (int) $user['id'],
                Publisher::oldSlugAction($body['old_slug_action'] ?? null)
            ));
        });

        $r->add('GET', '/api/pages/{id:int}/comments', 'auth', static function (array $p): void {
            Response::json(['comments' => Collaboration::comments($p['id'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/comments', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $comment = Collaboration::addComment(
                $p['id'],
                (int) $user['id'],
                Api::stringField($body, 'body'),
                isset($body['block_id']) ? (int) $body['block_id'] : null,
                isset($body['parent_id']) ? (int) $body['parent_id'] : null
            );
            Response::json(['comment' => $comment]);
        });

        $r->add(['PUT', 'POST'], '/api/comments/{id:int}', 'csrf', static function (array $p, array $user): void {
            Response::json(['comment' => Collaboration::editComment($p['id'], $user, Api::stringField(Api::jsonBody(), 'body'))]);
        });

        $r->add('DELETE', '/api/comments/{id:int}', 'csrf', static function (array $p, array $user): void {
            Collaboration::deleteComment($p['id'], $user);
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/comments/{id:int}/resolve', 'csrf', static function (array $p, array $user): void {
            $resolved = (Api::jsonBody()['resolved'] ?? true) !== false;
            Response::json(['comment' => Collaboration::resolveComment($p['id'], (int) $user['id'], $resolved)]);
        });

        $r->add('GET', '/api/pages/{id:int}/review', 'auth', static function (array $p, array $user): void {
            Response::json(Collaboration::reviewStatus($p['id'], $user));
        });

        $r->add('POST', '/api/pages/{id:int}/review', 'csrf', static function (array $p, array $user): void {
            $pageId = $p['id'];
            $body = Api::jsonBody();
            $action = Api::stringField($body, 'action');
            $note = Api::stringField($body, 'note');
            if ($action === 'request') {
                Collaboration::requestReview($pageId, (int) $user['id'], $note);
                Auth::audit((int) $user['id'], 'request_review', PageRepository::get($pageId, false)['slug']);
            } elseif ($action === 'approve' || $action === 'changes') {
                Auth::requireAdmin();
                Collaboration::decide($pageId, (int) $user['id'], $action === 'approve', $note);
                Auth::audit((int) $user['id'], $action === 'approve' ? 'approve_page' : 'request_page_changes', PageRepository::get($pageId, false)['slug']);
            } elseif ($action === 'cancel') {
                Collaboration::cancelReview($pageId, $user);
            } else {
                Response::error('Unknown review action');
            }
            Response::json(Collaboration::reviewStatus($pageId, $user));
        });

        $r->add('GET', '/api/reviews', 'admin', static function (): void {
            Response::json(['reviews' => Collaboration::pendingReviews()]);
        });

        $r->add(['POST', 'DELETE'], '/api/pages/{id:int}/presence', 'csrf', static function (array $p, array $user, string $method): void {
            if ($method === 'DELETE') {
                Collaboration::leave($p['id'], (int) $user['id']);
                Response::json(['ok' => true]);
            }
            Response::json(Collaboration::heartbeat($p['id'], (int) $user['id']));
        });

        $r->add('POST', '/api/find', 'admin', static function (): void {
            $body = Api::jsonBody();
            Response::json(FindReplace::search(Api::stringField($body, 'needle'), Api::findOptions($body)));
        });

        $r->add('POST', '/api/replace', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $only = array_values(array_filter(array_map('strval', is_array($body['only'] ?? null) ? $body['only'] : []), static fn (string $k): bool => preg_match('/^(page:\d+:field:[a-z_]+|block:\d+:.+)$/', $k) === 1));
            $result = FindReplace::replace(Api::stringField($body, 'needle'), (string) ($body['replacement'] ?? ''), Api::findOptions($body), $only, (int) $user['id']);
            Auth::audit((int) $user['id'], 'find_replace', mb_substr(Api::stringField($body, 'needle'), 0, 60), $result);
            Response::json(['ok' => true] + $result);
        });

        $r->add('GET', '/api/trash', 'admin', static function (): void {
            Response::json(['items' => Trash::items(), 'days' => Trash::days()]);
        });

        $r->add('DELETE', '/api/trash', 'csrf+admin', static function (array $p, array $user): void {
            $count = Trash::empty();
            Auth::audit((int) $user['id'], 'empty_trash', null, ['count' => $count]);
            Response::json(['ok' => true, 'removed' => $count]);
        });

        $r->add('POST', '/api/trash/{id:int}/restore', 'csrf+admin', static function (array $p, array $user): void {
            $restored = Trash::restore($p['id']);
            Auth::audit((int) $user['id'], 'restore_from_trash', (string) ($restored['page']['slug'] ?? $restored['media']['path'] ?? $p['id']), ['type' => $restored['type']]);
            Response::json(['ok' => true] + $restored);
        });

        $r->add('DELETE', '/api/trash/{id:int}', 'csrf+admin', static function (array $p, array $user): void {
            Trash::purge($p['id']);
            Auth::audit((int) $user['id'], 'purge_trash_item', (string) $p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/system', 'admin', static function (): void {
            Response::json(SystemHealth::report() + ['log' => ErrorLog::recent(50)]);
        });

        $r->add('DELETE', '/api/system/log', 'csrf+admin', static function (array $p, array $user): void {
            ErrorLog::clear();
            Auth::audit((int) $user['id'], 'clear_error_log');
            Response::json(['ok' => true]);
        });

        $r->add('POST', '/api/publish-all', 'csrf+admin', static function (array $p, array $user): void {
            try {
                $published = (new Publisher())->publishAll((int) $user['id'], !empty(Api::jsonBody()['full']));
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            Response::json($published);
        });

        // Publish all in steps, for a progress bar: start lists the pages, batch publishes some of them, finish
        // writes the sitemap and runs the deploys. /api/publish-all does the same in one request.
        $r->add('POST', '/api/publish-all/start', 'csrf+admin', static function (): void {
            $pages = array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'title' => (string) $p['title']], PageRepository::active());
            Response::json(['pages' => $pages, 'full' => !empty(Api::jsonBody()['full'])]);
        });

        $r->add('POST', '/api/publish-all/batch', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $ids = array_values(array_filter(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : []), static fn (int $id): bool => $id > 0));
            try {
                $results = (new Publisher())->publishBatch(array_slice($ids, 0, 200), (int) $user['id'], !empty($body['full']));
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            Response::json(['results' => array_map(static fn (array $r): array => [
                'path' => $r['path'], 'skipped' => !empty($r['skipped']), 'title' => (string) ($r['page']['title'] ?? ''),
            ], $results)]);
        });

        $r->add('POST', '/api/publish-all/finish', 'csrf+admin', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $ids = array_values(array_filter(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : []), static fn (int $id): bool => $id > 0));
            try {
                $done = (new Publisher())->finishAll((int) $user['id'], $ids);
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            unset($done['pages']);
            Response::json($done);
        });

        $r->add('GET', '/api/publish-preflight', 'admin', static function (): void {
            Response::json((new PublishPreflight())->run());
        });

        $r->add('GET', '/api/pages/{id:int}/shares', 'auth', static function (array $p): void {
            PageRepository::get($p['id'], false);
            Response::json(['links' => SharedPreviews::list($p['id'])]);
        });

        $r->add('POST', '/api/pages/{id:int}/shares', 'csrf+' . $publishPerm, static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $ttl = (int) ($body['ttl'] ?? SignedLinks::DEFAULT_TTL);
            $link = SharedPreviews::create($p['id'], $ttl, trim((string) ($body['label'] ?? '')));
            Auth::audit((int) $user['id'], 'share_preview', (string) PageRepository::get($p['id'], false)['slug']);
            Response::json($link);
        });

        $r->add('DELETE', '/api/pages/{id:int}/shares/{share:int}', 'csrf+' . $publishPerm, static function (array $p): void {
            Response::json(['ok' => SharedPreviews::revoke($p['share'])]);
        });
    }

    /**
     * Bulk page actions for the Pages list: publish, archive, restore, move (folder).
     * Pages that cannot take the action are reported in "skipped" instead of failing the batch.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function bulkPages(array $body, array $user): array
    {
        $action = (string) ($body['action'] ?? '');
        $ids = array_values(array_unique(array_map('intval', is_array($body['ids'] ?? null) ? $body['ids'] : [])));
        if (!in_array($action, ['publish', 'archive', 'restore', 'move', 'unpublish', 'duplicate', 'template'], true) || $ids === []) {
            Response::error('Choose pages and an action');
        }
        if (count($ids) > 200) {
            Response::error('Select 200 pages or fewer at a time');
        }
        $userId = (int) $user['id'];
        if ($action === 'move') {
            $folder = PageRepository::normalizeFolder($body['folder'] ?? '');
            $hidden = array_flip(array_map(static fn (array $p): int => $p['id'], array_filter(
                PageRepository::all(),
                static fn (array $p): bool => !PageKinds::listed($p['page_kind'], 'pages')
            )));
            $n = PageRepository::setFolder(array_values(array_filter($ids, static fn (int $id): bool => !isset($hidden[$id]))), $folder);
            Auth::audit($userId, 'move_pages', $folder === '' ? '(no folder)' : $folder, ['count' => $n]);
            return ['done' => $ids, 'skipped' => [], 'folder' => $folder];
        }
        $done = [];
        $skipped = [];
        $toPublish = [];
        $publisher = new Publisher();
        $templateId = 0;
        if ($action === 'unpublish' && !UserPermissions::can($userId, UserPermissions::CORE_PUBLISH)) {
            Response::error('You do not have permission to unpublish pages', 403);
        }
        if ($action === 'template') {
            $templateId = (int) ($body['template_id'] ?? 0);
            try {
                TemplateRepository::get($templateId);
            } catch (Throwable) {
                Response::error('Choose a template');
            }
        }
        foreach ($ids as $id) {
            try {
                $page = PageRepository::get($id, false);
            } catch (Throwable) {
                continue;
            }
            $archived = ($page['archived_at'] ?? null) !== null;
            $reason = null;
            if ($page['kind'] !== 'page') {
                $reason = 'Not a page';
            } elseif (!PageKinds::listed($page['page_kind'], 'pages')) {
                $reason = 'Managed by a plugin';
            } elseif ($action === 'publish') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } else {
                    try {
                        Collaboration::assertCanPublish($id, $userId);
                        $toPublish[] = $id;
                    } catch (InvalidArgumentException $e) {
                        $reason = $e->getMessage();
                    }
                }
            } elseif ($action === 'unpublish') {
                if ($page['slug'] === 'index') {
                    $reason = 'The home page cannot be unpublished';
                } elseif ($archived || $page['status'] !== 'published') {
                    $reason = 'Not published';
                } else {
                    $publisher->unpublishPage($page);
                    Database::pdo()->prepare('UPDATE pages SET status = \'draft\', published_at = NULL, publish_at = NULL WHERE id = ?')->execute([$id]);
                    Auth::audit($userId, 'unpublish_page', $page['slug']);
                    $done[] = $id;
                }
            } elseif ($action === 'duplicate') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } else {
                    $copy = PageRepository::duplicate($id);
                    Auth::audit($userId, 'duplicate_page', $copy['slug']);
                    $done[] = $id;
                }
            } elseif ($action === 'template') {
                if ($archived) {
                    $reason = 'Archived. Restore it first';
                } elseif ((int) $page['template_id'] === $templateId) {
                    $reason = 'Already uses that template';
                } else {
                    PageRepository::update($id, ['template_id' => $templateId]);
                    Auth::audit($userId, 'save_page', $page['slug'], ['page_id' => $id, 'template_id' => $templateId]);
                    $done[] = $id;
                }
            } elseif ($action === 'archive') {
                if ($page['slug'] === 'index') {
                    $reason = 'The home page cannot be archived';
                } elseif ($archived) {
                    $reason = 'Already archived';
                } else {
                    $archivedPage = PageRepository::archive($id);
                    $publisher->unpublishPage($archivedPage);
                    Auth::audit($userId, 'archive_page', $page['slug']);
                    $done[] = $id;
                }
            } elseif (!$archived) {
                $reason = 'Not archived';
            } else {
                PageRepository::restore($id);
                Auth::audit($userId, 'restore_page', $page['slug']);
                $done[] = $id;
            }
            if ($reason !== null) {
                $skipped[] = ['id' => $id, 'title' => (string) $page['title'], 'reason' => $reason];
            }
        }
        if ($toPublish !== []) {
            $publisher->publishPages($toPublish, $userId);
            array_push($done, ...$toPublish);
        }
        return ['done' => $done, 'skipped' => $skipped];
    }

    /**
     * Places visitors can be sent when a page goes away: the home page, then the pages next to it in its folder.
     *
     * @return list<array{url: string, label: string}>
     */
    public static function redirectTargets(int $pageId, string $slug): array
    {
        $out = [['url' => Compiler::pageUrl('index'), 'label' => 'Home page']];
        $folder = str_contains($slug, '/') ? substr($slug, 0, (int) strrpos($slug, '/')) : '';
        foreach (PageRepository::active() as $page) {
            if ((int) $page['id'] === $pageId || (string) $page['slug'] === 'index' || ($page['status'] ?? '') !== 'published') {
                continue;
            }
            $pageFolder = str_contains((string) $page['slug'], '/') ? substr((string) $page['slug'], 0, (int) strrpos((string) $page['slug'], '/')) : '';
            if ($pageFolder === $folder) {
                $out[] = ['url' => Compiler::pageUrl((string) $page['slug']), 'label' => (string) $page['title']];
            }
        }
        return array_slice($out, 0, 40);
    }

    /**
     * Data for the Studio dashboard: counts, the latest edits, and pages waiting for review
     * (all of them for admins, your own requests for editors).
     *
     * @param array<string, mixed> $user
     * @return array<string, mixed>
     */
    public static function dashboard(array $user): array
    {
        $pages = PageRepository::listed('pages');
        $counts = ['pages' => 0, 'published' => 0, 'drafts' => 0, 'archived' => 0];
        foreach ($pages as $page) {
            if ($page['archived_at'] !== null) {
                $counts['archived']++;
                continue;
            }
            $counts['pages']++;
            $counts[$page['status'] === 'published' ? 'published' : 'drafts']++;
        }
        $reviews = [];
        if (Collaboration::reviewRequired()) {
            foreach (Collaboration::pendingReviews() as $review) {
                if (($user['role'] ?? '') === 'admin' || (int) $review['requested_by'] === (int) $user['id']) {
                    $reviews[] = $review;
                }
            }
        }
        $extraCounts = self::extraDashboardCounts($counts, $user);
        $recent = array_map(static fn (array $p): array => [
            'id' => $p['id'],
            'title' => $p['title'],
            'slug' => $p['slug'],
            'page_kind' => $p['page_kind'],
            'status' => $p['status'],
            'folder' => $p['folder'],
            'updated_at' => $p['updated_at'],
            'published_at' => $p['published_at'],
        ], PageRepository::recent(8));
        $drafts = array_values(array_filter($recent, static fn (array $p): bool => $p['status'] !== 'published'));
        return [
            'counts' => $counts,
            'extra_counts' => $extraCounts,
            'recent' => $recent,
            'reviews' => $reviews,
            'review_mode' => Collaboration::reviewRequired(),
            'drafts' => $drafts,
            'privacy' => ($user['role'] ?? '') === 'admin' ? PrivacyStatus::summary() : null,
        ];
    }

    /**
     * Tiles plugins add to the dashboard through the dashboard.counts filter. Core counts are not changeable;
     * each extra is {key, label, value, hint}. Anything that is not a number or a labelled value is dropped.
     *
     * @param array<string, int> $counts
     * @param array<string, mixed> $user
     * @return list<array{key: string, label: string, value: int|string, hint: string}>
     */
    private static function extraDashboardCounts(array $counts, array $user): array
    {
        $filtered = PluginHooks::filter(PluginHooks::DASHBOARD_COUNTS, $counts, [
            'user_id' => (int) ($user['id'] ?? 0),
            'role' => (string) ($user['role'] ?? ''),
        ]);
        if (!is_array($filtered)) {
            return [];
        }
        $out = [];
        foreach ($filtered as $key => $entry) {
            $key = (string) $key;
            if (array_key_exists($key, $counts) || count($out) >= 8) {
                continue;
            }
            $label = $key;
            $hint = '';
            $value = $entry;
            if (is_array($entry)) {
                $label = trim((string) ($entry['label'] ?? $key));
                $hint = mb_substr(trim((string) ($entry['hint'] ?? '')), 0, 60);
                $value = $entry['value'] ?? null;
            }
            if (is_string($value) && mb_strlen($value) <= 12) {
                $value = trim($value);
            } elseif (is_float($value) || is_int($value)) {
                $value = (int) $value;
            } else {
                continue;
            }
            $out[] = ['key' => $key, 'label' => mb_substr($label !== '' ? $label : $key, 0, 30), 'value' => $value, 'hint' => $hint];
        }
        return $out;
    }
}
