<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiMedia
{
    /**
     * Media Manager routes. Every signed-in user may manage media; writes need the CSRF header.
     */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/media', 'auth', static function (): void {
            $media = new MediaStore();
            if ($_GET === []) {
                Response::json(['items' => $media->list()]);
            }
            Response::json($media->query(self::mediaFilter($_GET)));
        });

        $r->add('GET', '/api/media/library', 'auth', static function (): void {
            MediaStore::backfillMeta();
            $total = (int) Database::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
            $unfiled = (int) Database::pdo()->query('SELECT COUNT(*) FROM media WHERE folder_id IS NULL')->fetchColumn();
            Response::json([
                'folders' => MediaStore::folders(),
                'tags' => MediaStore::tags(),
                'limits' => MediaStore::limits(),
                'counts' => ['all' => $total, 'unfiled' => $unfiled],
            ]);
        });

        $r->add('POST', '/api/media', 'csrf', static function (array $p, array $user): void {
            $media = new MediaStore();
            $userId = (int) $user['id'];
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                Response::error('file required');
            }
            $meta = [
                'folder_id' => $_POST['folder_id'] ?? null,
                'tags' => (string) ($_POST['tags'] ?? ''),
                'title' => (string) ($_POST['title'] ?? ''),
                'alt' => (string) ($_POST['alt'] ?? ''),
                'dedupe' => ($_POST['allow_duplicate'] ?? '') !== '1',
            ];
            $item = $media->upload($_FILES['file'], $userId, $meta);
            if (empty($item['duplicate'])) {
                Auth::audit($userId, 'upload', $item['path']);
            }
            Response::json(['item' => $item, 'duplicate' => !empty($item['duplicate'])]);
        });

        $r->add('POST', '/api/media/chunk', 'csrf', static function (array $p, array $user): void {
            $userId = (int) $user['id'];
            $result = (new MediaStore())->receiveChunk($_POST, $_FILES['chunk'] ?? [], $userId);
            if (isset($result['item']) && empty($result['item']['duplicate'])) {
                Auth::audit($userId, 'upload', $result['item']['path']);
            }
            Response::json($result);
        });

        $r->add('POST', '/api/media/bulk', 'csrf', static function (array $p, array $user): void {
            $media = new MediaStore();
            $userId = (int) $user['id'];
            $body = Api::jsonBody();
            $ids = is_array($body['ids'] ?? null) ? $body['ids'] : [];
            if ($ids === []) {
                Response::error('ids required');
            }
            $action = (string) ($body['action'] ?? '');
            if ($action === 'delete') {
                $deleted = $media->deleteMany($ids, (bool) ($body['force'] ?? false));
                foreach ($deleted as $id) {
                    Auth::audit($userId, 'delete_media', (string) $id);
                }
                Response::json(['deleted' => $deleted]);
            }
            $data = match ($action) {
                'move' => ['folder_id' => $body['folder_id'] ?? null],
                'tag' => ['add_tags' => $body['tags'] ?? []],
                'untag' => ['remove_tags' => $body['tags'] ?? []],
                default => null,
            };
            if ($data === null) {
                Response::error('action must be move, tag, untag, or delete');
            }
            $items = $media->updateMany($ids, $data);
            Auth::audit($userId, 'media_bulk', $action . ' ' . count($ids) . ' item(s)', ['ids' => array_slice(array_map('intval', $ids), 0, 50)]);
            Response::json(['items' => $items]);
        });

        $r->add('GET', '/api/media/folders', 'auth', static function (): void {
            Response::json(['folders' => MediaStore::folders()]);
        });

        $r->add('POST', '/api/media/folders', 'csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            $parent = isset($body['parent_id']) && (int) $body['parent_id'] > 0 ? (int) $body['parent_id'] : null;
            $folder = MediaStore::createFolder((string) ($body['name'] ?? ''), $parent);
            Auth::audit((int) $user['id'], 'media_folder', 'create ' . (string) ($folder['name'] ?? ''));
            Response::json(['folder' => $folder]);
        });

        $r->add('PUT', '/api/media/folders/{id:int}', 'csrf', static function (array $p, array $user): void {
            $folder = MediaStore::updateFolder($p['id'], Api::jsonBody());
            Auth::audit((int) $user['id'], 'media_folder', 'update ' . (string) ($folder['name'] ?? $p['id']));
            Response::json(['folder' => $folder]);
        });

        $r->add('DELETE', '/api/media/folders/{id:int}', 'csrf', static function (array $p, array $user): void {
            MediaStore::deleteFolder($p['id']);
            Auth::audit((int) $user['id'], 'media_folder', 'delete #' . $p['id']);
            Response::json(['ok' => true]);
        });

        $r->add('GET', '/api/media/tags', 'auth', static function (): void {
            Response::json(['tags' => MediaStore::tags()]);
        });

        $r->add('GET', '/api/media/{id:int}/usage', 'auth', static function (array $p): void {
            Response::json(['used_on' => MediaStore::usage($p['id'])]);
        });

        $r->add('POST', '/api/media/{id:int}/replace', 'csrf', static function (array $p, array $user): void {
            $userId = (int) $user['id'];
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                Response::error('file required');
            }
            $item = (new MediaStore())->replace($p['id'], $_FILES['file'], $userId);
            Auth::audit($userId, 'replace_media', $item['path']);
            Response::json(['item' => $item]);
        });

        $r->add('GET', '/api/media/{id:int}', 'auth', static function (array $p): void {
            Response::json(['item' => (new MediaStore())->get($p['id'])]);
        });

        $r->add('PUT', '/api/media/{id:int}', 'csrf', static function (array $p, array $user): void {
            $item = (new MediaStore())->update($p['id'], Api::jsonBody());
            Auth::audit((int) $user['id'], 'update_media', (string) ($item['path'] ?? $p['id']), ['media_id' => $p['id']]);
            Response::json(['item' => $item]);
        });

        $r->add('DELETE', '/api/media/{id:int}', 'csrf', static function (array $p, array $user): void {
            (new MediaStore())->delete($p['id'], (bool) (Api::jsonBody()['force'] ?? false));
            Auth::audit((int) $user['id'], 'delete_media', (string) $p['id']);
            Response::json(['ok' => true]);
        });

        // The signed /api/media/file/... links are tried first (see Api::routes()); this serves signed-in sessions.
        $r->add('GET', '/api/media/file/{id:int}', 'auth', static function (array $p): void {
            (new MediaStore())->stream($p['id']);
        });

        $r->add('GET', '/api/media/thumb/{id:int}', 'auth', static function (array $p): void {
            (new MediaStore())->streamThumb($p['id']);
        });
    }

    /**
     * Query-string filter for GET /api/media. Keys match MediaStore::query().
     *
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    private static function mediaFilter(array $query): array
    {
        $filter = [];
        if (isset($query['folder']) && $query['folder'] !== '' && $query['folder'] !== 'all') {
            $filter['folder_id'] = $query['folder'] === 'none' ? 0 : (int) $query['folder'];
            $filter['recursive'] = ($query['recursive'] ?? '') === '1';
        }
        foreach (['type', 'q', 'sort', 'limit', 'offset'] as $key) {
            if (isset($query[$key]) && is_scalar($query[$key]) && $query[$key] !== '') {
                $filter[$key] = (string) $query[$key];
            }
        }
        if (isset($query['tag'])) {
            $filter['tag'] = is_array($query['tag']) ? $query['tag'] : (string) $query['tag'];
        }
        if (isset($query['ids']) && is_string($query['ids'])) {
            $filter['ids'] = explode(',', $query['ids']);
        }
        return $filter;
    }
}
