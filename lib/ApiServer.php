<?php

declare(strict_types=1);

/** Part of the studio API: see Router, which serves these routes. */
final class ApiServer
{
    /** Settings → Server rules (the site's .htaccess and its nginx/Caddy/Traefik equivalents) and Redirects. Admin only. */
    public static function routes(Router $r): void
    {
        $r->add('GET', '/api/server', 'admin', static function (): void {
            Response::json([
                'htaccess' => ServerConfig::read(),
                'server' => ServerConfig::serverInfo(),
                'rules' => ServerConfig::rules(),
            ]);
        });

        $r->add('POST', '/api/server/check', 'admin+csrf', static function (): void {
            Response::json(['detection' => ServerConfig::detect()]);
        });

        $r->add('POST', '/api/server/rules', 'admin+csrf', static function (): void {
            $body = Api::jsonBody();
            Response::json(['rules' => ServerConfig::rules((string) ($body['content'] ?? ''))]);
        });

        $r->add('PUT', '/api/server/htaccess', 'admin+csrf', static fn (array $p, array $user) => self::writeHtaccess(true, $user));
        $r->add('POST', '/api/server/htaccess/restore', 'admin+csrf', static fn (array $p, array $user) => self::writeHtaccess(false, $user));

        // Redirects: 301/302/410 rules, CSV import and export.
        $r->add('GET', '/api/redirects', 'admin', static function (): void {
            Response::json(Redirects::payload());
        });

        $r->add('GET', '/api/redirects/export', 'admin', static function (): void {
            header('Content-Type: text/csv; charset=utf-8');
            header('Content-Disposition: attachment; filename="redirects.csv"');
            header('X-Content-Type-Options: nosniff');
            echo Redirects::toCsv();
            exit;
        });

        $r->add('POST', '/api/redirects/import', 'admin+csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            self::redirectGuard(static function () use ($body, $user): void {
                $report = Redirects::importCsv((string) ($body['csv'] ?? ''));
                Auth::audit((int) $user['id'], 'import_redirects', $report['added'] . ' added, ' . $report['updated'] . ' updated');
                Response::json(Redirects::payload(Redirects::sync(), $report));
            });
        });

        $r->add('POST', '/api/redirects', 'admin+csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            self::redirectGuard(static function () use ($body, $user): void {
                $result = Redirects::upsert(
                    (string) ($body['from'] ?? ''),
                    (string) ($body['to'] ?? ''),
                    $body['status'] ?? 301,
                    'manual',
                    null,
                    false
                );
                Auth::audit((int) $user['id'], 'create_redirect', (string) $result['row']['from_path']);
                Response::json(Redirects::payload(Redirects::sync()), 201);
            });
        });

        $r->add('PUT', '/api/redirects/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            $body = Api::jsonBody();
            self::redirectGuard(static function () use ($body, $user, $p): void {
                $row = Redirects::update($p['id'], (string) ($body['from'] ?? ''), (string) ($body['to'] ?? ''), $body['status'] ?? 301);
                Auth::audit((int) $user['id'], 'update_redirect', (string) $row['from_path']);
                Response::json(Redirects::payload(Redirects::sync()));
            });
        });

        $r->add('DELETE', '/api/redirects/{id:int}', 'admin+csrf', static function (array $p, array $user): void {
            Api::jsonBody();
            self::redirectGuard(static function () use ($user, $p): void {
                Redirects::delete($p['id']);
                Auth::audit((int) $user['id'], 'delete_redirect', (string) $p['id']);
                Response::json(Redirects::payload(Redirects::sync()));
            });
        });
    }

    /** Save the site's .htaccess from the request, or restore one of its backups. */
    private static function writeHtaccess(bool $isSave, array $user): void
    {
        $body = Api::jsonBody();
        try {
            $htaccess = $isSave
                ? ServerConfig::save((string) ($body['content'] ?? ''))
                : ServerConfig::restore((string) ($body['backup'] ?? ''));
        } catch (InvalidArgumentException | RuntimeException $e) {
            Response::error($e->getMessage());
        }
        Auth::audit((int) $user['id'], $isSave ? 'save_htaccess' : 'restore_htaccess', $isSave ? '' : (string) ($body['backup'] ?? ''));
        Response::json(['htaccess' => $htaccess, 'rules' => ServerConfig::rules()]);
    }

    /** Redirect rule problems are the visitor's to fix: answer them as 400 with the message. */
    private static function redirectGuard(callable $action): void
    {
        try {
            $action();
        } catch (InvalidArgumentException $e) {
            Response::error($e->getMessage());
        }
    }
}
