<?php

declare(strict_types=1);

/**
 * One Settings card group for the small site-wide switches that write files or change every page:
 * the site icon (SiteIcon), security headers (SecurityHeaders), maintenance mode (Maintenance) and speed (SiteSpeed).
 */
final class SiteTools
{
    /**
     * @param array<string, string> $report what the last save wrote
     * @return array<string, mixed>
     */
    public static function payload(array $report = []): array
    {
        $publisher = new Publisher();
        return [
            'icon' => SiteIcon::settings(),
            'security' => SecurityHeaders::stored() + ['snippets' => SecurityHeaders::snippets($publisher), 'has_email' => (string) (SiteDetails::stored()['email'] ?? '') !== ''],
            'maintenance' => Maintenance::stored(),
            'speed' => SiteSpeed::stored(),
            'report' => $report,
        ];
    }

    /**
     * @param array<string, mixed> $body any of icon, security, maintenance
     * @return array<string, string>
     */
    public static function save(array $body, Publisher $publisher): array
    {
        if (is_array($body['icon'] ?? null)) {
            SiteIcon::save($body['icon']);
        }
        if (is_array($body['security'] ?? null)) {
            SecurityHeaders::save($body['security']);
        }
        if (is_array($body['maintenance'] ?? null)) {
            Maintenance::save($body['maintenance']);
        }
        $report = SiteFiles::writeTextFiles($publisher);
        if (is_array($body['speed'] ?? null)) {
            SiteSpeed::save($body['speed']);
            $sync = SiteSpeed::sync();
            if (!$sync['ok']) {
                Response::error($sync['message']);
            }
        }
        return $report;
    }
}
