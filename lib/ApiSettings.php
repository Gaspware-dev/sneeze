<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiSettings
{
    /** Settings, schedule, languages, site files, updates, activity log, starter themes, theme packs and backups. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/settings', 'admin', static function (): void {
            Response::json(['settings' => Api::settingsPayload()]);
        });

        $r->add('GET', '/api/schedule', 'admin', static function (): void {
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        });

        $r->add('POST', '/api/schedule/token', 'csrf+admin', static function (): void {
            Scheduler::regenerateToken();
            Response::json(['schedule' => Scheduler::status() + ['token' => Scheduler::token()]]);
        });

        $r->add('GET', '/api/languages', 'auth', static function (): void {
            Response::json(['languages' => Languages::settings()]);
        });

        $r->add('PUT', '/api/languages', 'csrf+admin', static function (array $p, array $user): void {
            $settings = Languages::save(Api::jsonBody());
            Auth::audit((int) $user['id'], 'languages', implode(',', array_column($settings['items'], 'code')));
            Response::json(['languages' => $settings]);
        });

        $r->add('GET', '/api/site-files', 'admin', static function (): void {
            Response::json(SiteFiles::payload());
        });

        $r->add('PUT', '/api/site-files', 'csrf+admin', static function (array $p, array $user): void {
            $report = SiteFiles::save(Api::jsonBody(), new Publisher());
            Auth::audit((int) $user['id'], 'site_files', implode(', ', array_keys(array_filter($report, static fn ($r) => $r === 'written' || $r === 'removed'))));
            Response::json(SiteFiles::payload($report));
        });

        $r->add('GET', '/api/settings/browse', 'admin', static function (): void {
            Response::json((new PathBrowser(Config::installDir()))->browse($_GET['path'] ?? null));
        });

        $r->add('POST', '/api/settings/update', 'csrf+admin', static function (array $p, array $user): void {
            if (!isset($_FILES['file'])) {
                Response::error('file required');
            }
            $result = Updater::applyUpload($_FILES['file']);
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version']);
            Response::json($result);
        });

        $r->add('GET', '/api/settings/update/github', 'admin', static function (): void {
            Response::json(['settings' => GitHubUpdater::settings(), 'current' => Version::current()]);
        });

        foreach (['check', 'install'] as $action) {
            $r->add('POST', '/api/settings/update/github/' . $action, 'csrf+admin', static function (array $p, array $user) use ($action): void {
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
            Config::set(ConfigKeys::UPDATE_CHANNEL, $channel);
            Config::set(ConfigKeys::UPDATE_TAG, $channel === 'tag' ? $tag : '');
            Config::save();
            try {
                if ($action === 'check') {
                    Response::json(GitHubUpdater::check($channel, $tag));
                }
                $result = GitHubUpdater::install($channel, $tag);
            } catch (RuntimeException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'update_sneeze', $result['version'] . ' (GitHub ' . $result['tag'] . ')');
            Response::json($result);
            });
        }

        $r->add('GET', '/api/activity', 'admin', static function (): void {
            Response::json(ActivityLog::query($_GET) + ActivityLog::facets());
        });

        $r->add('GET', '/api/activity/export', 'admin', static function (array $p, array $user): void {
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
        });

        $r->add('GET', '/api/starters', 'admin', static function (): void {
            Response::json(['themes' => Starter::themes()]);
        });

        $r->add('POST', '/api/starters/apply', 'admin+csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            try {
                $result = Starter::apply((string) ($body['theme'] ?? ''), !empty($body['sample']));
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'apply_starter_theme', $result['theme']);
            Response::json($result);
        });

        $r->add('GET', '/api/theme/export', 'admin', static function (): void {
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
        });

        $r->add('POST', '/api/theme/import', 'csrf+admin', static function (array $p, array $user): void {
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
        });

        $r->add('GET', '/api/backup', 'admin', static function (): void {
            Response::json([
                'safety_backups' => SiteBackup::safetyBackups(),
                'max_upload_bytes' => SiteBackup::maxUploadBytes(),
                'zip_available' => class_exists('ZipArchive'),
                'schedule' => BackupSchedule::status(),
                'scheduled' => BackupSchedule::list(),
                'targets' => Deploy::all('backup'),
                'types' => array_values(array_filter(Deploy::typeCatalog(), static fn (array $t): bool => in_array($t['type'], Deploy::BACKUP_TYPES, true))),
            ]);
        });

        $r->add('PUT', '/api/backup/schedule', 'admin+csrf', static function (array $p, array $user): void {
            try {
                $schedule = BackupSchedule::save(Api::jsonBody());
            } catch (InvalidArgumentException $e) {
                Response::error($e->getMessage());
            }
            Auth::audit((int) $user['id'], 'backup_schedule_save', $schedule['frequency']);
            Response::json(['schedule' => BackupSchedule::status()]);
        });

        $r->add('POST', '/api/backup/run', 'admin+csrf', static function (array $p, array $user): void {
            try {
                $result = BackupSchedule::run('manual', (int) $user['id']);
            } catch (Throwable $e) {
                Response::error($e->getMessage(), 500);
            }
            Response::json(['result' => $result, 'schedule' => BackupSchedule::status(), 'scheduled' => BackupSchedule::list(), 'targets' => Deploy::all('backup')]);
        });

        $r->add('GET', '/api/backup/scheduled/{file:file}', 'admin', static function (array $p): void {
            $path = BackupSchedule::path($p['file']);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $p['file'], false);
        });

        $r->add('GET', '/api/backup/download', 'admin', static function (array $p, array $user): void {
            try {
                $zipPath = SiteBackup::create();
            } catch (RuntimeException $e) {
                Response::error($e->getMessage(), 500);
            }
            Auth::audit((int) $user['id'], 'download_site_backup');
            SiteBackup::send($zipPath, SiteBackup::downloadName(), true);
        });

        $r->add('GET', '/api/backup/safety/{file:file}', 'admin', static function (array $p): void {
            $path = SiteBackup::safetyPath($p['file']);
            if ($path === null) {
                Response::error('Not found', 404);
            }
            SiteBackup::send($path, $p['file'], false);
        });

        $r->add('POST', '/api/backup/restore', 'csrf+admin', static function (): void {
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
        });

        $r->add('POST', '/api/settings', 'csrf+admin', static function (array $p, array $user): void {
            $pathBrowser = new PathBrowser(Config::installDir());
            $body = Api::jsonBody();
            if (isset($body['site_root'])) {
                $siteRoot = Api::stringField($body, 'site_root');
                $pathBrowser->validateSiteRoot($siteRoot);
                Config::set(ConfigKeys::SITE_ROOT, realpath($siteRoot));
            }
            if (isset($body['site_web_base'])) {
                Config::set(ConfigKeys::SITE_WEB_BASE, Config::normalizeWebBase(Api::stringField($body, 'site_web_base')));
            }
            if (isset($body['upload_dir'])) {
                Config::set(ConfigKeys::UPLOAD_DIR, Config::sanitizeUploadDir(Api::stringField($body, 'upload_dir')));
            }
            if (isset($body['backup_retention'])) {
                Config::set(ConfigKeys::BACKUP_RETENTION, max(1, min(500, (int) $body['backup_retention'])));
            }
            if (isset($body['site_title'])) {
                Config::set(ConfigKeys::SITE_TITLE, Config::normalizeTitle(Api::stringField($body, 'site_title')));
            }
            if (array_key_exists('trusted_proxies', $body)) {
                $entries = is_array($body['trusted_proxies']) ? $body['trusted_proxies'] : preg_split('/[\s,]+/', (string) $body['trusted_proxies'], -1, PREG_SPLIT_NO_EMPTY);
                $clean = [];
                foreach ((array) $entries as $entry) {
                    $entry = trim((string) $entry);
                    if (!ClientIp::validEntry($entry)) {
                        Response::error('Not an IP address or range: ' . substr($entry, 0, 60));
                    }
                    $clean[] = $entry;
                }
                Config::set(ConfigKeys::TRUSTED_PROXIES, array_slice(array_values(array_unique($clean)), 0, 50));
            }
            if (array_key_exists('visual_editors', $body)) {
                Config::set(ConfigKeys::VISUAL_EDITORS, (bool) $body['visual_editors']);
            }
            if (array_key_exists('rich_editor', $body)) {
                $editor = is_string($body['rich_editor']) ? $body['rich_editor'] : '';
                Config::set(ConfigKeys::RICH_EDITOR, preg_match('/^[a-z][a-z0-9-]{1,30}$/', $editor) === 1 ? $editor : 'quill');
            }
            if (array_key_exists('review_mode', $body)) {
                Config::set(ConfigKeys::REVIEW_MODE, Collaboration::normalizeMode($body['review_mode']));
            }
            if (array_key_exists('studio_pro_for_editors', $body)) {
                Config::set(ConfigKeys::STUDIO_PRO_FOR_EDITORS, (bool) $body['studio_pro_for_editors']);
            }
            if (isset($body['inline_image_max_bytes'])) {
                Config::set(ConfigKeys::INLINE_IMAGE_MAX_BYTES, Config::normalizeInlineImageMaxBytes($body['inline_image_max_bytes']));
            }
            if (isset($body['media_audio_max_mb'])) {
                Config::set(ConfigKeys::MEDIA_AUDIO_MAX_MB, Config::normalizeMediaAudioMaxMb($body['media_audio_max_mb']));
            }
            if (array_key_exists('image_optimize', $body)) {
                Config::set(ConfigKeys::IMAGE_OPTIMIZE, (bool) $body['image_optimize']);
            }
            foreach ([ConfigKeys::IMAGE_AVIF, ConfigKeys::IMAGE_LAZY] as $flag) {
                if (array_key_exists($flag, $body)) {
                    Config::set($flag, (bool) $body[$flag]);
                }
            }
            if (isset($body['image_max_width'])) {
                Config::set(ConfigKeys::IMAGE_MAX_WIDTH, Config::normalizeImageMaxWidth($body['image_max_width']));
            }
            Config::save();
            Auth::audit((int) $user['id'], 'save_settings', implode(', ', array_keys($body)));
            Response::json(['settings' => Api::settingsPayload()]);
        });
    }
}
