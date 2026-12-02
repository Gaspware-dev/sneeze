<?php

declare(strict_types=1);

/**
 * Shareable preview links for pages that are not published: signed, expiring URLs under the studio address that
 * show the current draft to anyone holding the link, without signing in. Built on SignedLinks (plugin id "core").
 * Links can be revoked, are never indexed, and library images in the draft are opened only for the page's link.
 */
final class SharedPreviews
{
    public const OWNER = 'core';
    public const TTL_CHOICES = [86400, 3 * 86400, 7 * 86400, 30 * 86400];

    public static function path(int $pageId): string
    {
        return 'preview/' . $pageId;
    }

    /** @return array{id: int, url: string, expires_at: string} */
    public static function create(int $pageId, int $ttl, string $label = ''): array
    {
        $page = PageRepository::get($pageId, false);
        if (($page['archived_at'] ?? null) !== null) {
            Response::error('Restore this page before sharing a preview');
        }
        $sig = SignedLinks::create(self::OWNER, self::path($pageId), $ttl, $label);
        $id = (int) explode('.', $sig, 2)[0];
        $expires = '';
        foreach (SignedLinks::list(self::OWNER, self::path($pageId)) as $row) {
            if ($row['id'] === $id) {
                $expires = $row['expires_at'];
            }
        }
        return [
            'id' => $id,
            'url' => Config::sneezeOrigin() . Config::routeUrl('api/shared-preview/' . $pageId) . '?sig=' . $sig,
            'expires_at' => $expires,
        ];
    }

    /** @return list<array<string, mixed>> */
    public static function list(int $pageId): array
    {
        return SignedLinks::list(self::OWNER, self::path($pageId));
    }

    public static function revoke(int $id): bool
    {
        return SignedLinks::revoke(self::OWNER, $id);
    }

    /** Drop every link to a page, for when it is deleted or archived. */
    public static function revokeAll(int $pageId): void
    {
        SignedLinks::revokePath(self::OWNER, self::path($pageId));
    }

    /**
     * Answer a public request for a shared preview or one of its images. Does nothing when the request is not
     * for one or the link is not live, so the normal sign-in check applies. Ends the request when it answers.
     */
    public static function dispatch(string $method, string $uri): void
    {
        if ($method !== 'GET') {
            return;
        }
        if (preg_match('#^/api/shared-preview/(\d+)$#', $uri, $m) === 1) {
            $sig = $_GET['sig'] ?? null;
            if (is_string($sig) && SignedLinks::valid(self::OWNER, self::path((int) $m[1]), $sig)) {
                self::serve((int) $m[1], $sig);
            }
            return;
        }
        if (preg_match('#^/api/media/file/(\d+)$#', $uri, $m) === 1 && is_string($_GET['sh'] ?? null)) {
            // sh = <sig>~<page id>~<proof for this file>
            $parts = explode('~', (string) $_GET['sh']);
            if (count($parts) === 3 && ctype_digit($parts[1])) {
                $proof = SignedLinks::proof(self::OWNER, self::path((int) $parts[1]), $parts[0], 'media:' . $m[1]);
                if ($proof !== null && hash_equals($proof, $parts[2])) {
                    header('X-Robots-Tag: noindex, nofollow');
                    header('Cache-Control: private, max-age=300');
                    (new MediaStore())->stream((int) $m[1]);
                }
            }
        }
    }

    private static function serve(int $pageId, string $sig): void
    {
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: private, no-store');
        try {
            $page = PageRepository::get($pageId, false);
            if (($page['archived_at'] ?? null) !== null) {
                Response::error('Not found', 404);
            }
            $html = (new Compiler())->compileView($pageId);
        } catch (Throwable) {
            Response::error('Not found', 404);
        }
        Response::html(self::withFileLinks($html, $pageId, $sig));
    }

    /** Give every library image in the page a proof that this link may open it. */
    public static function withFileLinks(string $html, int $pageId, string $sig): string
    {
        $html = preg_replace_callback(
            '#(api/media/file/)(\d+)(?![\d?])#',
            static function (array $m) use ($pageId, $sig): string {
                $proof = SignedLinks::proof(self::OWNER, self::path($pageId), $sig, 'media:' . $m[2]);
                return $proof === null ? $m[0] : $m[1] . $m[2] . '?sh=' . $sig . '~' . $pageId . '~' . $proof;
            },
            $html
        ) ?? $html;
        // A preview must not be indexed, whatever the page's own settings say.
        if (stripos($html, 'name="robots"') === false && preg_match('#<head\b[^>]*>#i', $html, $h) === 1) {
            $html = preg_replace('#<head\b[^>]*>#i', $h[0] . '<meta name="robots" content="noindex, nofollow">', $html, 1) ?? $html;
        }
        return $html;
    }
}
