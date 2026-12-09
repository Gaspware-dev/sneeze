<?php

declare(strict_types=1);

/**
 * Facts about the site's owner, stored once and reused wherever they are needed: contact details, the
 * organization number, a postal address and social profiles. Templates, header, footer and block text read
 * them as tokens ({{site.email}}, {{site.phone}}, {{site.org_number}}, {{site.address}}, ...), the Contact
 * section falls back to them, the Privacy notice block fills itself from them and the published site's
 * structured data (Organization) and humans.txt are built from them.
 *
 * Stored in config.json under "site_details". Values are read at publish time.
 */
final class SiteDetails
{
    public const MAX_LENGTH = 200;
    public const MAX_SOCIAL = 12;

    /** key => label for the studio form */
    public const FIELDS = [
        'legal_name' => 'Organization or legal name',
        'email' => 'Email address',
        'phone' => 'Phone number',
        'org_number' => 'Organization number',
        'address_street' => 'Street address',
        'address_postal_code' => 'Postal code',
        'address_city' => 'City',
        'address_country' => 'Country',
    ];

    /** @return array<string, string> */
    private static function empty(): array
    {
        return array_fill_keys(array_keys(self::FIELDS), '');
    }

    /**
     * What is stored: every field as a string, and social as a list of {label, url}.
     *
     * @return array<string, mixed>
     */
    public static function stored(): array
    {
        $raw = Config::get(ConfigKeys::SITE_DETAILS, []);
        $raw = is_array($raw) ? $raw : [];
        $out = self::empty();
        foreach ($out as $key => $_) {
            $out[$key] = is_string($raw[$key] ?? null) ? trim($raw[$key]) : '';
        }
        $out['social'] = self::cleanSocial($raw['social'] ?? []);
        return $out;
    }

    /**
     * Template tokens: {{site.legal_name}}, {{site.email}}, {{site.phone}}, {{site.phone_link}} (digits and a
     * leading + for tel: links), {{site.org_number}}, {{site.address}} (one line), {{site.address_street}},
     * {{site.address_postal_code}}, {{site.address_city}}, {{site.address_country}}, {{site.url}} and the list
     * {{#each site.social}} with label and url. A value that is not set is an empty string.
     *
     * @return array<string, mixed>
     */
    public static function tokens(): array
    {
        $d = self::stored();
        $title = trim((string) Config::get(ConfigKeys::SITE_TITLE, ''));
        $d['legal_name'] = $d['legal_name'] !== '' ? $d['legal_name'] : $title;
        $d['phone_link'] = (string) preg_replace('/(?!^\+)[^0-9]/', '', $d['phone']);
        $d['address'] = self::addressLine($d);
        $d['url'] = SiteFiles::siteUrl();
        return $d;
    }

    /** Street, "postal code city" and country on one line; empty when none is set. */
    public static function addressLine(array $d): string
    {
        $city = trim(trim((string) ($d['address_postal_code'] ?? '')) . ' ' . trim((string) ($d['address_city'] ?? '')));
        $parts = array_filter([trim((string) ($d['address_street'] ?? '')), $city, trim((string) ($d['address_country'] ?? ''))], 'strlen');
        return implode(', ', $parts);
    }

    /**
     * Replace {{site.key}} tokens in a piece of text. Only scalar details are replaced; anything else
     * (including a token the site does not know) stays as typed. With $html the values are escaped for
     * HTML, for fields that hold markup.
     */
    public static function expand(string $text, bool $html = false): string
    {
        if (!str_contains($text, '{{')) {
            return $text;
        }
        $tokens = null;
        return (string) preg_replace_callback('/\{\{\s*site\.([a-z_]+)\s*\}\}/', static function (array $m) use (&$tokens, $html): string {
            $tokens ??= self::tokens();
            $value = $tokens[$m[1]] ?? null;
            if (!is_scalar($value)) {
                return $m[0];
            }
            return $html ? htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') : (string) $value;
        }, $text);
    }

    /** True when at least one detail (other than the social list) is filled in. */
    public static function any(): bool
    {
        $d = self::stored();
        foreach (array_keys(self::FIELDS) as $key) {
            if ($d[$key] !== '') {
                return true;
            }
        }
        return false;
    }

    /** The studio form: stored values and the field labels. */
    public static function settings(): array
    {
        $d = self::stored();
        $fields = [];
        foreach (self::FIELDS as $key => $label) {
            $fields[] = ['key' => $key, 'label' => $label, 'value' => $d[$key]];
        }
        return [
            'fields' => $fields,
            'social' => $d['social'],
            'title' => (string) Config::get(ConfigKeys::SITE_TITLE, ''),
        ];
    }

    /**
     * @param array<string, mixed> $body field values, and social: list of {label, url} or "Label | url" lines
     */
    public static function save(array $body): array
    {
        $out = [];
        foreach (self::FIELDS as $key => $_) {
            $value = $body[$key] ?? '';
            $value = is_scalar($value) ? trim((string) preg_replace('/\s+/', ' ', (string) $value)) : '';
            if (mb_strlen($value) > self::MAX_LENGTH) {
                Response::error('Site details can be at most ' . self::MAX_LENGTH . ' characters each');
            }
            $out[$key] = $value;
        }
        if ($out['email'] !== '' && filter_var($out['email'], FILTER_VALIDATE_EMAIL) === false) {
            Response::error('Enter a valid email address');
        }
        $social = $body['social'] ?? [];
        if (is_string($social)) {
            $social = self::parseSocial($social);
        }
        $clean = self::cleanSocial($social);
        foreach (is_array($social) ? $social : [] as $item) {
            $url = is_array($item) ? trim((string) ($item['url'] ?? '')) : '';
            if ($url !== '' && !self::validProfileUrl($url)) {
                Response::error('Social links must be full https:// addresses');
            }
        }
        $out['social'] = $clean;
        Config::set(ConfigKeys::SITE_DETAILS, $out);
        Config::save();
        return self::settings();
    }

    /**
     * "Label | https://..." or just "https://..." per line.
     *
     * @return list<array{label: string, url: string}>
     */
    public static function parseSocial(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, 2));
            $out[] = count($parts) === 2 ? ['label' => $parts[0], 'url' => $parts[1]] : ['label' => '', 'url' => $parts[0]];
        }
        return $out;
    }

    /**
     * Valid http(s) profile links, each with a label (guessed from the host when empty).
     *
     * @return list<array{label: string, url: string}>
     */
    private static function cleanSocial(mixed $raw): array
    {
        $out = [];
        $seen = [];
        foreach (is_array($raw) ? $raw : [] as $item) {
            if (!is_array($item)) {
                continue;
            }
            $url = trim((string) ($item['url'] ?? ''));
            if (!self::validProfileUrl($url) || isset($seen[$url])) {
                continue;
            }
            $parts = parse_url($url);
            $label = trim((string) preg_replace('/\s+/', ' ', (string) ($item['label'] ?? '')));
            if ($label === '') {
                $label = self::labelFromHost((string) $parts['host']);
            }
            $seen[$url] = true;
            $out[] = ['label' => mb_substr($label, 0, 60), 'url' => mb_substr($url, 0, 500)];
            if (count($out) >= self::MAX_SOCIAL) {
                break;
            }
        }
        return $out;
    }

    private static function validProfileUrl(string $url): bool
    {
        $parts = parse_url($url);
        return is_array($parts) && in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            && !empty($parts['host']) && !isset($parts['user']);
    }

    private static function labelFromHost(string $host): string
    {
        $host = strtolower((string) preg_replace('/^(www|m)\./i', '', $host));
        $names = [
            'facebook.com' => 'Facebook', 'instagram.com' => 'Instagram', 'linkedin.com' => 'LinkedIn', 'x.com' => 'X',
            'twitter.com' => 'X', 'youtube.com' => 'YouTube', 'tiktok.com' => 'TikTok', 'github.com' => 'GitHub',
            'mastodon.social' => 'Mastodon', 'bsky.app' => 'Bluesky', 'threads.net' => 'Threads', 'pinterest.com' => 'Pinterest',
        ];
        return $names[$host] ?? $host;
    }
}
