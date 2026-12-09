<?php

declare(strict_types=1);

/**
 * Maintenance mode. While it is on, every published page is written as one plain holding page (a title and a
 * message, not indexed) instead of its content, so a rebuild or a move can happen without visitors seeing half
 * a site. Drafts, previews and the studio are not affected. Switch it off and publish again to bring the
 * pages back. Static HTML only: no PHP runs when a visitor loads the page.
 *
 * Stored in config.json under "maintenance": {"enabled": bool, "title": string, "message": string}.
 */
final class Maintenance
{
    public const MAX_TITLE = 120;
    public const MAX_MESSAGE = 600;

    /** @return array{enabled: bool, title: string, message: string} */
    public static function stored(): array
    {
        $raw = Config::get(ConfigKeys::MAINTENANCE, []);
        $raw = is_array($raw) ? $raw : [];
        $title = trim((string) ($raw['title'] ?? ''));
        $message = trim((string) ($raw['message'] ?? ''));
        return [
            'enabled' => !empty($raw['enabled']),
            'title' => $title !== '' ? $title : 'Back soon',
            'message' => $message !== '' ? $message : 'We are making some changes. Please check back in a little while.',
        ];
    }

    /** @param array<string, mixed> $body */
    public static function save(array $body): void
    {
        $title = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($body['title'] ?? ''))), 0, self::MAX_TITLE);
        $message = mb_substr(trim((string) preg_replace('/\s+/', ' ', (string) ($body['message'] ?? ''))), 0, self::MAX_MESSAGE);
        Config::set(ConfigKeys::MAINTENANCE, ['enabled' => !empty($body['enabled']), 'title' => $title, 'message' => $message]);
        Config::save();
    }

    /** Replace the page body with the holding message. Previews and pages without a body are left alone. */
    public static function apply(string $html, bool $preview): string
    {
        $m = self::stored();
        if ($preview || !$m['enabled'] || preg_match('/<body\b[^>]*>.*<\/body>/is', $html) !== 1) {
            return $html;
        }
        $e = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $body = '<body><main class="sz-maintenance" style="min-height:100vh;display:flex;flex-direction:column;align-items:center;justify-content:center;gap:.75rem;padding:2rem;text-align:center;font-family:system-ui,sans-serif">'
            . '<h1 style="margin:0">' . $e($m['title']) . '</h1><p style="margin:0;max-width:36rem">' . $e($m['message']) . '</p></main></body>';
        $html = preg_replace('/<body\b[^>]*>.*<\/body>/is', str_replace(['\\', '$'], ['\\\\', '\\$'], $body), $html, 1) ?? $html;
        $html = preg_replace('/<meta\s+name=["\']robots["\'][^>]*>\s*/i', '', $html) ?? $html;
        return preg_replace('/<\/head>/i', '<meta name="robots" content="noindex">' . "\n</head>", $html, 1) ?? $html;
    }
}
