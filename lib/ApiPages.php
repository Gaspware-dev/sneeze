<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiPages
{
    public static function handle(string $method, string $uri, array $user): void
    {
        if ($uri === '/api/pages' && $method === 'GET') {
            // Pages a plugin kind keeps out of the page editor stay out unless ?kind= asks for that kind.
            $kind = PageKinds::clean($_GET['kind'] ?? '');
            $listed = $kind !== '' ? PageRepository::ofKind($kind) : PageRepository::listed('pages');
            Response::json([
                'pages' => $listed,
                'kinds' => array_values(PageKinds::all()),
                'columns' => PluginListColumns::all(),
                'column_values' => (object) PluginListColumns::values($listed),
            ]);
        }

        if ($uri === '/api/pages' && $method === 'POST') {
            Auth::verifyCsrf();
            $page = PageRepository::create(Api::jsonBody());
            Auth::audit((int) $user['id'], 'create_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if ($uri === '/api/pages/bulk' && $method === 'POST') {
            Auth::verifyCsrf();
            Response::json(self::bulkPages(Api::jsonBody(), $user));
        }

        if ($uri === '/api/dashboard' && $method === 'GET') {
            Response::json(self::dashboard($user));
        }

        if (preg_match('#^/api/pages/(\d+)/inbound-links$#', $uri, $m) && $method === 'GET') {
            $id = (int) $m[1];
            $page = PageRepository::get($id, false);
            Response::json(['links' => (new LinkChecker())->inbound($id), 'targets' => self::redirectTargets($id, (string) $page['slug'])]);
        }

        if (preg_match('#^/api/pages/(\d+)/archive$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $id = (int) $m[1];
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
        }

        if (preg_match('#^/api/pages/(\d+)/duplicate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $page = PageRepository::duplicate((int) $m[1]);
            Auth::audit((int) $user['id'], 'duplicate_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)/translate$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $page = Languages::translate((int) $m[1], (string) ($body['lang'] ?? ''));
            Auth::audit((int) $user['id'], 'translate_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $id = (int) $m[1];
            $page = PageRepository::restore($id);
            Auth::audit((int) $user['id'], 'restore_page', $page['slug']);
            Response::json(['page' => $page]);
        }

        if (preg_match('#^/api/pages/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['page' => PageRepository::get($id)]);
            }
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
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
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Auth::requireAdmin();
                $page = PageRepository::get($id, false);
                PageRepository::delete($id);
                (new Publisher())->unpublishPage($page);
                Auth::audit((int) $user['id'], 'delete_page', $page['slug']);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/pages/(\d+)/preview$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $html = (new Compiler())->compilePage((int) $m[1], true, Api::jsonBody() ?: null);
            Response::json(['html' => $html]);
        }

        if (preg_match('#^/api/pages/(\d+)/preview$#', $uri, $m) && $method === 'GET') {
            $html = (new Compiler())->compilePage((int) $m[1], true);
            Response::html($html);
        }

        if (preg_match('#^/api/pages/(\d+)/link-check$#', $uri, $m) && $method === 'GET') {
            Response::json(['pages' => [(new LinkChecker())->checkPage((int) $m[1])]]);
        }

        if (preg_match('#^/api/pages/(\d+)/a11y-check$#', $uri, $m) && $method === 'GET') {
            Response::json(['pages' => [(new AccessibilityChecker())->checkPage((int) $m[1])]]);
        }

        if ($uri === '/api/a11y-check' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['pages' => (new AccessibilityChecker())->checkAll()]);
        }

        if ($uri === '/api/link-check' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['pages' => (new LinkChecker())->checkAll()]);
        }

        if (preg_match('#^/api/pages/(\d+)/publish$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $oldSlugAction = Publisher::oldSlugAction(Api::jsonBody()['old_slug_action'] ?? null);
            try {
                $published = (new Publisher())->publishPage((int) $m[1], (int) $user['id'], $oldSlugAction);
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id'], (int) $m[1]);
                throw $e;
            }
            Response::json($published);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions$#', $uri, $m) && $method === 'GET') {
            Response::json(['revisions' => PageRepository::revisions((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['revision' => PageRepository::revision((int) $m[1], (int) $m[2])]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $oldSlugAction = Publisher::oldSlugAction(Api::jsonBody()['old_slug_action'] ?? null);
            Response::json((new Publisher())->restoreRevision((int) $m[1], (int) $m[2], (int) $user['id'], $oldSlugAction));
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/meta$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $label = array_key_exists('label', $body) ? (string) $body['label'] : null;
            $pinned = array_key_exists('pinned', $body) ? (bool) $body['pinned'] : null;
            Response::json(['revision' => PageHistory::setRevisionMeta((int) $m[1], (int) $m[2], $label, $pinned)]);
        }

        if (preg_match('#^/api/pages/(\d+)/revisions/(\d+)/compare/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['compare' => PageHistory::compare((int) $m[1], (int) $m[2], (int) $m[3])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints$#', $uri, $m) && $method === 'GET') {
            Response::json(['checkpoints' => PageHistory::checkpoints((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $label = (string) (Api::jsonBody()['label'] ?? '');
            PageRepository::get((int) $m[1], false);
            PageHistory::checkpoint((int) $m[1], PageHistory::KIND_MANUAL, (int) $user['id'], $label, true);
            Response::json(['checkpoints' => PageHistory::checkpoints((int) $m[1])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints/(\d+)$#', $uri, $m) && $method === 'GET') {
            Response::json(['checkpoint' => PageHistory::checkpointRow((int) $m[1], (int) $m[2])]);
        }

        if (preg_match('#^/api/pages/(\d+)/checkpoints/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Response::json(PageHistory::restoreCheckpoint((int) $m[1], (int) $m[2], (int) $user['id']));
        }

        if ($uri === '/api/site/restore-points' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['restore_points' => PageHistory::restorePoints()]);
        }

        if ($uri === '/api/site/rollback' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['plan' => Publisher::planSiteRestore((string) ($_GET['at'] ?? ''))]);
        }

        if ($uri === '/api/site/rollback' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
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
        }

        if (preg_match('#^/api/pages/(\d+)/comments$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                Response::json(['comments' => Collaboration::comments($pageId)]);
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                $body = Api::jsonBody();
                $comment = Collaboration::addComment(
                    $pageId,
                    (int) $user['id'],
                    Api::stringField($body, 'body'),
                    isset($body['block_id']) ? (int) $body['block_id'] : null,
                    isset($body['parent_id']) ? (int) $body['parent_id'] : null
                );
                Response::json(['comment' => $comment]);
            }
        }

        if (preg_match('#^/api/comments/(\d+)$#', $uri, $m)) {
            $id = (int) $m[1];
            if ($method === 'PUT' || $method === 'POST') {
                Auth::verifyCsrf();
                Response::json(['comment' => Collaboration::editComment($id, $user, Api::stringField(Api::jsonBody(), 'body'))]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                Collaboration::deleteComment($id, $user);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/comments/(\d+)/resolve$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            $resolved = (Api::jsonBody()['resolved'] ?? true) !== false;
            Response::json(['comment' => Collaboration::resolveComment((int) $m[1], (int) $user['id'], $resolved)]);
        }

        if (preg_match('#^/api/pages/(\d+)/review$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                Response::json(Collaboration::reviewStatus($pageId, $user));
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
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
            }
        }

        if ($uri === '/api/reviews' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['reviews' => Collaboration::pendingReviews()]);
        }

        if (preg_match('#^/api/pages/(\d+)/presence$#', $uri, $m) && in_array($method, ['POST', 'DELETE'], true)) {
            Auth::verifyCsrf();
            if ($method === 'DELETE') {
                Collaboration::leave((int) $m[1], (int) $user['id']);
                Response::json(['ok' => true]);
            }
            Response::json(Collaboration::heartbeat((int) $m[1], (int) $user['id']));
        }

        if ($uri === '/api/find' && $method === 'POST') {
            Auth::requireAdmin();
            $body = Api::jsonBody();
            Response::json(FindReplace::search(Api::stringField($body, 'needle'), Api::findOptions($body)));
        }

        if ($uri === '/api/replace' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $only = array_values(array_filter(array_map('strval', is_array($body['only'] ?? null) ? $body['only'] : []), static fn (string $k): bool => preg_match('/^(page:\d+:field:[a-z_]+|block:\d+:.+)$/', $k) === 1));
            $result = FindReplace::replace(Api::stringField($body, 'needle'), (string) ($body['replacement'] ?? ''), Api::findOptions($body), $only, (int) $user['id']);
            Auth::audit((int) $user['id'], 'find_replace', mb_substr(Api::stringField($body, 'needle'), 0, 60), $result);
            Response::json(['ok' => true] + $result);
        }

        if ($uri === '/api/trash' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['items' => Trash::items(), 'days' => Trash::days()]);
        }

        if ($uri === '/api/trash' && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $count = Trash::empty();
            Auth::audit((int) $user['id'], 'empty_trash', null, ['count' => $count]);
            Response::json(['ok' => true, 'removed' => $count]);
        }

        if (preg_match('#^/api/trash/(\d+)/restore$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $restored = Trash::restore((int) $m[1]);
            Auth::audit((int) $user['id'], 'restore_from_trash', (string) ($restored['page']['slug'] ?? $restored['media']['path'] ?? $m[1]), ['type' => $restored['type']]);
            Response::json(['ok' => true] + $restored);
        }

        if (preg_match('#^/api/trash/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            Trash::purge((int) $m[1]);
            Auth::audit((int) $user['id'], 'purge_trash_item', $m[1]);
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/system' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(SystemHealth::report() + ['log' => ErrorLog::recent(50)]);
        }

        if ($uri === '/api/system/log' && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            ErrorLog::clear();
            Auth::audit((int) $user['id'], 'clear_error_log');
            Response::json(['ok' => true]);
        }

        if ($uri === '/api/publish-all' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            try {
                $published = (new Publisher())->publishAll((int) $user['id'], !empty(Api::jsonBody()['full']));
            } catch (Throwable $e) {
                Api::publishFailed($e, (int) $user['id']);
                throw $e;
            }
            Response::json($published);
        }

        // Publish all in steps, for a progress bar: start lists the pages, batch publishes some of them, finish
        // writes the sitemap and runs the deploys. /api/publish-all does the same in one request.
        if ($uri === '/api/publish-all/start' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $pages = array_map(static fn (array $p): array => ['id' => (int) $p['id'], 'title' => (string) $p['title']], PageRepository::active());
            Response::json(['pages' => $pages, 'full' => !empty(Api::jsonBody()['full'])]);
        }

        if ($uri === '/api/publish-all/batch' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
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
        }

        if ($uri === '/api/publish-all/finish' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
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
        }

        if ($uri === '/api/publish-preflight' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json((new PublishPreflight())->run());
        }

        if (preg_match('#^/api/pages/(\d+)/shares$#', $uri, $m)) {
            $pageId = (int) $m[1];
            if ($method === 'GET') {
                PageRepository::get($pageId, false);
                Response::json(['links' => SharedPreviews::list($pageId)]);
            }
            if ($method === 'POST') {
                Auth::verifyCsrf();
                Auth::requirePermission(UserPermissions::CORE_PUBLISH);
                $body = Api::jsonBody();
                $ttl = (int) ($body['ttl'] ?? SignedLinks::DEFAULT_TTL);
                $link = SharedPreviews::create($pageId, $ttl, trim((string) ($body['label'] ?? '')));
                Auth::audit((int) $user['id'], 'share_preview', (string) PageRepository::get($pageId, false)['slug']);
                Response::json($link);
            }
        }

        if (preg_match('#^/api/pages/(\d+)/shares/(\d+)$#', $uri, $m) && $method === 'DELETE') {
            Auth::verifyCsrf();
            Auth::requirePermission(UserPermissions::CORE_PUBLISH);
            Response::json(['ok' => SharedPreviews::revoke((int) $m[2])]);
        }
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
