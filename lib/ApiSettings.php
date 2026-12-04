<?php

declare(strict_types=1);

/** Part of the studio API: see Api::handle(), which routes to this class. */
final class ApiSettings
{
    public static function handle(string $method, string $uri, array $user): void
    {
        $pathBrowser = new PathBrowser(Config::installDir());
        if ($uri === '/api/settings' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['settings' => Api::settingsPayload()]);
        }

        if ($uri === '/api/schedule' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        }

        if ($uri === '/api/schedule/token' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            Scheduler::regenerateToken();
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        }

        if ($uri === '/api/languages' && $method === 'GET') {
            Response::json(['languages' => Languages::settings()]);
        }

        if ($uri === '/api/languages' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $settings = Languages::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'languages', implode(',', array_column($settings['items'], 'code')));
            Response::json(['languages' => $settings]);
        }

        if ($uri === '/api/site-files' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(SiteFiles::payload());
        }

        if ($uri === '/api/site-files' && $method === 'PUT') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $report = SiteFiles::save(Api::jsonBody(), new Publisher());
            Auth::audit((int) $user['id'], 'site_files', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
            Response::json(SiteFiles::payload($report));
        }

        if ($uri === '/api/settings/browse' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json($pathBrowser->browse($_GET['path'] ?? null));
        }

        if ($uri === '/api/settings/update' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            if (!isset($_FILES['file'])) {
                Response::error('file required');
            }
            $result = Updater::applyUpload($_FILES['file']);
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version']);
            Response::json($result);
        }

        if ($uri === '/api/settings/update/github' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['settings' => GitHubUpdater::settings(), 'current' => Version::current()]);
        }

        if (in_array($uri, ['/api/settings/update/github/check', '/api/settings/update/github/install'], true) && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $channel = (string) ($body['channel'] ?? 'stable');
            $tag = trim((string) ($body['tag'] ?? ''));
            if (!in_array($channel, GitHubUpdater::CHANNELS, true)) {
                Response::error('Unknown update channel');
            }
            if ($channel === 'tag' && !GitHubUpdater::validTag($tag)) {
                Response::error('Enter a tag, for example v2.0.0');
            }
            // Remember the choice so the picker opens on it next time.
            Config::set('update_channel', $channel);
            Config::set('update_tag', $channel === 'tag' ? $tag : '');
            Config::save();
            try {
                if ($uri === '/api/settings/update/github/check') {
                    Response::json(GitHubUpdater::check($channel, $tag));
                }
                $result = GitHubUpdater::install($channel, $tag);
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version'] . ' (GitHub ' . $result['tag'] . ')');
            Response::json($result);
        }

        if ($uri === '/api/activity' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(ActivityLog::query($_GET) + ActivityLog::facets());
        }

        if ($uri === '/api/activity/export' && $method === 'GET') {
            Auth::requireAdmin();
            Auth::audit((int) $user['id'], 'export_activity');
            $out = fopen('php://temp', 'w+');
            fputcsv($out, ['time (UTC)', 'user', 'category', 'source', 'action', 'target', 'ip', 'details'], ',', '"', '');
            foreach (ActivityLog::export($_GET) as $e) {
                // A leading = + - @ would be run as a formula by a spreadsheet.
                $cell = static fn ($v) => is_string($v) && $v !== '' && strpbrk($v[0], "=+-@\t\r") !== false ? "'" . $v : (string) $v;
                fputcsv($out, [
                    $e['created_at'], $cell($e['username'] ?? ''), $e['category'], $e['source'], $cell($e['action']),
                    $cell($e['target'] ?? ''), $e['ip'], $e['details'] ? $cell(json_encode($e['details'], JSON_UNESCAPED_UNICODE)) : '',
                ], ',', '"', '');
            }
            rewind($out);
            $csv = (string) stream_get_contents($out);
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="sneeze-activity-' . gmdate('Ymd') . '.csv"');
            echo $csv;
            exit;
        }

        if ($uri === '/api/starters' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json(['themes' => Starter::themes()]);
        }

        if ($uri === '/api/starters/apply' && $method === 'POST') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            $body = Api::jsonBody();
            try {
                $result = Starter::apply((string) ($body['theme'] ?? ''), !empty($body['sample']));
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'apply_starter_theme', $result['theme']);
            Response::json($result);
        }

        if ($uri === '/api/theme/export' && $method === 'GET') {
            Auth::requireAdmin();
            $parts = isset($_GET['parts']) && $_GET['parts'] !== '' ? explode(',', (string) $_GET['parts']) : null;
            $pack = ThemePack::export($parts, trim((string) ($_GET['name'] ?? '')));
            $slug = TemplateRepository::slug((string) $pack['name']) ?: 'theme';
            http_response_code(200);
            header('Content-Type: application/json; charset=utf-8');
            header('X-Content-Type-Options: nosniff');
            header('Cache-Control: no-store');
            header('Content-Disposition: attachment; filename="' . $slug . '.sneeze-theme.json"');
            echo json_encode($pack, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            exit;
        }

        if ($uri === '/api/theme/import' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            $apply = !empty($body['apply']);
            try {
                $result = ThemePack::import(
                    is_array($body['pack'] ?? null) ? $body['pack'] : [],
                    isset($body['parts']) && is_array($body['parts']) ? $body['parts'] : null,
                    (string) ($body['mode'] ?? 'skip'),
                    $apply
                );
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            if ($apply) {
                Auth::audit((int) $user['id'], 'import_theme', (string) count($result['plan']));
            }
            Response::json($result + ['contents' => ThemePack::contents(is_array($body['pack'] ?? null) ? $body['pack'] : [])]);
        }

        if ($uri === '/api/backup' && $method === 'GET') {
            Auth::requireAdmin();
            Response::json([
                'safety_backups' => SiteBackup::safetyBackups(),
                'max_upload_bytes' => SiteBackup::maxUploadBytes(),
                'zip_available' => class_exists('ZipArchive'),
                'schedule' => BackupSchedule::status(),
                'scheduled' => BackupSchedule::list(),
                'targets' => Deploy::all('backup'),
                'types' => array_values(array_filter(Deploy::typeCatalog(), static fn (array $t): bool => in_array($t['type'], Deploy::BACKUP_TYPES, true))),
            ]);
        }

        if ($uri === '/api/backup/schedule' && $method === 'PUT') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            try {
                $schedule = BackupSchedule::save(Api::jsonBody());
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'backup_schedule_save', $schedule['frequency']);
            Response::json(['schedule' => BackupSchedule::status()]);
        }

        if ($uri === '/api/backup/run' && $method === 'POST') {
            Auth::requireAdmin();
            Auth::verifyCsrf();
            try {
                $result = BackupSchedule::run('manual', (int) $user['id']);
            } catch (Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
            Response::json(['result' => $result, 'schedule' => BackupSchedule::status(), 'scheduled' => BackupSchedule::list(), 'targets' => Deploy::all('backup')]);
        }

        if (preg_match('#^/api/backup/scheduled/([A-Za-z0-9.-]+)$#', $uri, $m) && $method === 'GET') {
            Auth::requireAdmin();
            $path = BackupSchedule::path($m[1]);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $m[1], false);
        }

        if ($uri === '/api/backup/download' && $method === 'GET') {
            Auth::requireAdmin();
            try {
                $zipPath = SiteBackup::create();
            } catch (RuntimeException $e) {
                Response::error($e->getMessage(), 500);
            }
            Auth::audit((int) $user['id'], 'download_site_backup');
            SiteBackup::send($zipPath, SiteBackup::downloadName(), true);
        }

        if (preg_match('#^/api/backup/safety/([A-Za-z0-9.-]+)$#', $uri, $m) && $method === 'GET') {
            Auth::requireAdmin();
            $path = SiteBackup::safetyPath($m[1]);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $m[1], false);
        }

        if ($uri === '/api/backup/restore' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $file = $_FILES['file'] ?? null;
            if (!is_array($file) || ($file['error'] ?? UPLOAD_ERR_NO_FILE) !== UPLOAD_ERR_OK) {
                $code = is_array($file) ? (int) ($file['error'] ?? 0) : UPLOAD_ERR_NO_FILE;
                Response::error(in_array($code, [UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE], true)
                    ? 'Backup is larger than this server accepts (PHP upload_max_filesize / post_max_size)'
                    : 'Choose a backup zip to upload');
            }
            if (($_POST['confirm'] ?? '') !== 'restore') {
                Response::error('Restore not confirmed');
            }
            @set_time_limit(0);
            try {
                $result = SiteBackup::restore((string) $file['tmp_name']);
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
            // User ids in the restored database may belong to someone else: sign in again.
            Auth::logout();
            Response::json(['ok' => true, 'relogin' => true] + $result);
        }

        if ($uri === '/api/settings' && $method === 'POST') {
            Auth::verifyCsrf();
            Auth::requireAdmin();
            $body = Api::jsonBody();
            if (isset($body['site_root'])) {
                $siteRoot = Api::stringField($body, 'site_root');
                $pathBrowser->validateSiteRoot($siteRoot);
                Config::set('site_root', realpath($siteRoot));
            }
            if (isset($body['site_web_base'])) {
                Config::set('site_web_base', Config::normalizeWebBase(Api::stringField($body, 'site_web_base')));
            }
            if (isset($body['upload_dir'])) {
                Config::set('upload_dir', Config::sanitizeUploadDir(Api::stringField($body, 'upload_dir')));
            }
            if (isset($body['backup_retention'])) {
                Config::set('backup_retention', max(1, min(500, (int) $body['backup_retention'])));
            }
            if (isset($body['site_title'])) {
                Config::set('site_title', Config::normalizeTitle(Api::stringField($body, 'site_title')));
            }
            if (array_key_exists('visual_editors', $body)) {
                Config::set('visual_editors', (bool) $body['visual_editors']);
            }
            if (array_key_exists('rich_editor', $body)) {
                $editor = is_string($body['rich_editor']) ? $body['rich_editor'] : '';
                Config::set('rich_editor', preg_match('/^[a-z][a-z0-9-]{1,30}$/', $editor) === 1 ? $editor : 'quill');
            }
            if (array_key_exists('review_mode', $body)) {
                Config::set('review_mode', Collaboration::normalizeMode($body['review_mode']));
            }
            if (array_key_exists('studio_pro_for_editors', $body)) {
                Config::set('studio_pro_for_editors', (bool) $body['studio_pro_for_editors']);
            }
            if (isset($body['inline_image_max_bytes'])) {
                Config::set('inline_image_max_bytes', Config::normalizeInlineImageMaxBytes($body['inline_image_max_bytes']));
            }
            if (isset($body['media_audio_max_mb'])) {
                Config::set('media_audio_max_mb', Config::normalizeMediaAudioMaxMb($body['media_audio_max_mb']));
            }
            if (array_key_exists('image_optimize', $body)) {
                Config::set('image_optimize', (bool) $body['image_optimize']);
            }
            foreach (['image_avif', 'image_lazy'] as $flag) {
                if (array_key_exists($flag, $body)) {
                    Config::set($flag, (bool) $body[$flag]);
                }
            }
            if (isset($body['image_max_width'])) {
                Config::set('image_max_width', Config::normalizeImageMaxWidth($body['image_max_width']));
            }
            Config::save();
            Auth::audit((int) $user['id'], 'save_settings', implode(', ', array_keys($body)));
            Response::json(['settings' => Api::settingsPayload()]);
        }
    }
}
