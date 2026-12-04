<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiMedia
{
    /**
     * Media Manager routes. Every signed-in user may manage media; writes need the CSRF header.
     *
     * @param array<string, mixed> $user
     */
    public static function handle(string $method, string $uri, array $user): void
    {
        $media = new MediaStore();
        $userId = (int) $user['id'];

        if ($uri === '/api/media' && $method === 'GET') {
            if ($_GET === []) {
                Response::json(['items' => $media->list()]);
            }
            Response::json($media->query(self::mediaFilter($_GET)));
        }

        if ($uri === '/api/media/library' && $method === 'GET') {
            MediaStore::backfillMeta();
            $total = (int) Database::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
            $unfiled = (int) Database::pdo()->query('SELECT COUNT(*) FROM media WHERE folder_id IS NULL')->fetchColumn();
            Response::json([
                'folders' => MediaStore::folders(),
                'tags' => MediaStore::tags(),
                'limits' => MediaStore::limits(),
                'counts' => ['all' => $total, 'unfiled' => $unfiled],
            ]);
        }

        if ($uri === '/api/media' && $method === 'POST') {
            Auth::verifyCsrf();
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
        }

        if ($uri === '/api/media/chunk' && $method === 'POST') {
            Auth::verifyCsrf();
            $result = $media->receiveChunk($_POST, $_FILES['chunk'] ?? [], $userId);
            if (isset($result['item']) && empty($result['item']['duplicate'])) {
                Auth::audit($userId, 'upload', $result['item']['path']);
            }
            Response::json($result);
        }

        if ($uri === '/api/media/bulk' && $method === 'POST') {
            Auth::verifyCsrf();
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
        }

        if ($uri === '/api/media/folders' && $method === 'GET') {
            Response::json(['folders' => MediaStore::folders()]);
        }

        if ($uri === '/api/media/folders' && $method === 'POST') {
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            $parent = isset($body['parent_id']) && (int) $body['parent_id'] > 0 ? (int) $body['parent_id'] : null;
            $folder = MediaStore::createFolder((string) ($body['name'] ?? ''), $parent);
            Auth::audit($userId, 'media_folder', 'create ' . (string) ($folder['name'] ?? ''));
            Response::json(['folder' => $folder]);
        }

        if (preg_match('#^/api/media/folders/(\d+)$#', $uri, $m)) {
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $folder = MediaStore::updateFolder((int) $m[1], Api::jsonBody());
                Auth::audit($userId, 'media_folder', 'update ' . (string) ($folder['name'] ?? $m[1]));
                Response::json(['folder' => $folder]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                MediaStore::deleteFolder((int) $m[1]);
                Auth::audit($userId, 'media_folder', 'delete #' . $m[1]);
                Response::json(['ok' => true]);
            }
        }

        if ($uri === '/api/media/tags' && $method === 'GET') {
            Response::json(['tags' => MediaStore::tags()]);
        }

        if (preg_match('#^/api/media/(\d+)/usage$#', $uri, $m) && $method === 'GET') {
            Response::json(['used_on' => MediaStore::usage((int) $m[1])]);
        }

        if (preg_match('#^/api/media/(\d+)/replace$#', $uri, $m) && $method === 'POST') {
            Auth::verifyCsrf();
            if (!isset($_FILES['file']) || !is_array($_FILES['file'])) {
                Response::error('file required');
            }
            $item = $media->replace((int) $m[1], $_FILES['file'], $userId);
            Auth::audit($userId, 'replace_media', $item['path']);
            Response::json(['item' => $item]);
        }

        if (preg_match('#^/api/media/(\d+)$#', $uri, $m)) {
            if ($method === 'GET') {
                Response::json(['item' => $media->get((int) $m[1])]);
            }
            if ($method === 'PUT') {
                Auth::verifyCsrf();
                $item = $media->update((int) $m[1], Api::jsonBody());
                Auth::audit($userId, 'update_media', (string) ($item['path'] ?? $m[1]), ['media_id' => (int) $m[1]]);
                Response::json(['item' => $item]);
            }
            if ($method === 'DELETE') {
                Auth::verifyCsrf();
                $media->delete((int) $m[1], (bool) (Api::jsonBody()['force'] ?? false));
                Auth::audit($userId, 'delete_media', $m[1]);
                Response::json(['ok' => true]);
            }
        }

        if (preg_match('#^/api/media/file/(\d+)$#', $uri, $m) && $method === 'GET') {
            $media->stream((int) $m[1]);
        }

        if (preg_match('#^/api/media/thumb/(\d+)$#', $uri, $m) && $method === 'GET') {
            $media->streamThumb((int) $m[1]);
        }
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
