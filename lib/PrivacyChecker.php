<?php

declare(strict_types=1);

/**
 * Advisory privacy check for the page ready checker (Publish all). It reads each page's compiled HTML,
 * works out which privacy rules probably apply from the site's country or language, and reports what the
 * page does that needs a consent banner, a privacy notice or controller details. It never touches visitors:
 * everything runs in the studio or at publish time. It is a prompt to look, not legal advice.
 *
 * Plugins can add what they collect through the privacy.disclosures filter (see disclosures()).
 */
final class PrivacyChecker
{
    public const REGIMES = [
        'eu' => 'EU/EEA (GDPR and ePrivacy)',
        'no' => 'Norway (personopplysningsloven and ekomloven §2-7b)',
        'uk' => 'United Kingdom (UK GDPR and PECR)',
        'us' => 'United States (CCPA/CPRA and state laws)',
    ];

    /** Short legal basis for "needs consent" by regime. */
    private const CONSENT_LAW = [
        'eu' => 'ePrivacy Art. 5(3) and GDPR',
        'no' => 'ekomloven §2-7b',
        'uk' => 'PECR reg. 6',
    ];

    private const COUNTRIES = [
        'no' => ['no', 'nor', 'norway', 'norge'],
        'uk' => ['gb', 'uk', 'gbr', 'united kingdom', 'great britain', 'england', 'scotland', 'wales', 'northern ireland'],
        'us' => ['us', 'usa', 'united states', 'united states of america', 'america'],
        'eu' => ['at', 'be', 'bg', 'hr', 'cy', 'cz', 'dk', 'ee', 'fi', 'fr', 'de', 'gr', 'hu', 'ie', 'it', 'lv', 'lt', 'lu', 'mt', 'nl', 'pl', 'pt', 'ro', 'sk', 'si', 'es', 'se', 'is', 'li',
            'austria', 'belgium', 'bulgaria', 'croatia', 'cyprus', 'czechia', 'czech republic', 'denmark', 'danmark', 'estonia', 'finland', 'suomi', 'france', 'germany', 'deutschland', 'greece',
            'hungary', 'ireland', 'italy', 'italia', 'latvia', 'lithuania', 'luxembourg', 'malta', 'netherlands', 'poland', 'portugal', 'romania', 'slovakia', 'slovenia', 'spain', 'españa',
            'sweden', 'sverige', 'iceland', 'liechtenstein'],
    ];

    /** Hosts that identify visitors across sites or measure them. */
    private const TRACKERS = [
        'google-analytics.com' => 'Google Analytics', 'googletagmanager.com' => 'Google Tag Manager', 'doubleclick.net' => 'Google Ads',
        'googleadservices.com' => 'Google Ads', 'connect.facebook.net' => 'Meta Pixel', 'facebook.com/tr' => 'Meta Pixel', 'hotjar.com' => 'Hotjar',
        'clarity.ms' => 'Microsoft Clarity', 'matomo' => 'Matomo', 'plausible.io' => 'Plausible', 'static.cloudflareinsights.com' => 'Cloudflare Web Analytics',
        'linkedin.com/px' => 'LinkedIn Insight', 'snap.licdn.com' => 'LinkedIn Insight', 'analytics.tiktok.com' => 'TikTok Pixel', 'segment.com' => 'Segment',
        'mixpanel.com' => 'Mixpanel', 'fullstory.com' => 'FullStory', 'ads-twitter.com' => 'X Ads', 'hs-scripts.com' => 'HubSpot', 'hubspot.com' => 'HubSpot',
    ];

    private const FONT_HOSTS = ['fonts.googleapis.com' => 'Google Fonts', 'fonts.gstatic.com' => 'Google Fonts', 'use.typekit.net' => 'Adobe Fonts', 'fast.fonts.net' => 'Fonts.com', 'use.fontawesome.com' => 'Font Awesome'];

    private const EMBED_HOSTS = [
        'youtube.com' => 'YouTube', 'youtube-nocookie.com' => 'YouTube', 'youtu.be' => 'YouTube', 'vimeo.com' => 'Vimeo', 'spotify.com' => 'Spotify',
        'dailymotion.com' => 'Dailymotion', 'ted.com' => 'TED', 'openstreetmap.org' => 'OpenStreetMap', 'google.com/maps' => 'Google Maps', 'maps.google.com' => 'Google Maps',
        'soundcloud.com' => 'SoundCloud', 'facebook.com' => 'Facebook', 'instagram.com' => 'Instagram', 'twitter.com' => 'X', 'x.com' => 'X', 'tiktok.com' => 'TikTok',
    ];

    private const CAPTCHA_HOSTS = [
        'challenges.cloudflare.com' => ['Cloudflare Turnstile', false], 'hcaptcha.com' => ['hCaptcha', false],
        'google.com/recaptcha' => ['Google reCAPTCHA', true], 'gstatic.com/recaptcha' => ['Google reCAPTCHA', true],
    ];

    /** localStorage keys Sneeze itself writes, with why they need no consent. */
    private const CORE_STORAGE = [
        'sz-theme' => 'The light/dark switch remembers the visitor\'s own choice in localStorage. It is a preference the visitor asked for and is not sent anywhere, so it is normally exempt from consent.',
        'sz-announce-' => 'Closing the announcement bar stores a flag in localStorage so it stays closed. Visitor-requested and not sent anywhere, so it is normally exempt.',
        'sneeze-consent' => 'The cookie consent block stores the visitor\'s choice in localStorage. That is strictly necessary to honour the choice and is exempt.',
    ];

    /**
     * Which rule sets probably apply. The country in Site details wins; otherwise the site's languages.
     * An unknown place gets the EU rules, the strictest common set.
     *
     * @return list<string>
     */
    public static function regimes(): array
    {
        $country = mb_strtolower(trim((string) (SiteDetails::stored()['address_country'] ?? '')));
        if ($country !== '') {
            foreach (self::COUNTRIES as $regime => $names) {
                if (in_array($country, $names, true)) {
                    return [$regime];
                }
            }
            return ['eu'];
        }
        $codes = Languages::enabled() ? Languages::codes() : [Languages::defaultCode()];
        $found = [];
        foreach ($codes as $code) {
            $found[self::fromLanguage((string) $code)] = true;
        }
        return array_keys($found) ?: ['eu'];
    }

    public static function fromLanguage(string $code): string
    {
        $code = strtolower(str_replace('_', '-', trim($code)));
        if (in_array($code, ['nb', 'nn', 'no'], true) || str_starts_with($code, 'nb-') || str_starts_with($code, 'no-')) {
            return 'no';
        }
        if ($code === 'en-gb') {
            return 'uk';
        }
        if ($code === 'en-us') {
            return 'us';
        }
        return 'eu';
    }

    /**
     * Facts about one page's HTML. No judgement yet.
     *
     * @return array<string, mixed>
     */
    public static function scan(string $html): array
    {
        $facts = [
            'trackers' => [], 'fonts' => [], 'external' => [], 'auto_embeds' => [], 'click_embeds' => [], 'captcha' => [],
            'gated' => 0, 'banner' => false, 'privacy_block' => false, 'privacy_link' => false, 'forms' => false,
            'storage' => [], 'custom_storage' => [], 'cookies' => false,
        ];
        if (trim($html) === '') {
            return $facts;
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $own = (string) parse_url(SiteFiles::siteUrl(), PHP_URL_HOST);
        $inline = '';
        foreach ($doc->getElementsByTagName('*') as $node) {
            $tag = strtolower($node->nodeName);
            $class = ' ' . $node->getAttribute('class') . ' ';
            if ($node->hasAttribute('data-consent-key')) {
                $facts['banner'] = true;
            }
            if (str_contains($class, ' sz-privacy ')) {
                $facts['privacy_block'] = true;
            }
            if ($tag === 'form' && self::collectsPersonalData($node)) {
                $facts['forms'] = true;
            }
            if ($tag === 'a' && preg_match('~privacy|personvern|personopplysning|datenschutz|cookie-?policy~i', $node->getAttribute('href') . ' ' . $node->textContent)) {
                $facts['privacy_link'] = true;
            }
            if ($node->hasAttribute('data-sz-map')) {
                $facts['click_embeds']['OpenStreetMap'] = true;
            }
            if ($node->hasAttribute('data-src') && preg_match('~^https?://~i', $node->getAttribute('data-src'))) {
                $facts['click_embeds'][self::providerOf($node->getAttribute('data-src'))] = true;
            }
            if ($tag === 'script') {
                $type = strtolower($node->getAttribute('type'));
                if ($type === 'text/plain' && $node->hasAttribute('data-sneeze-consent')) {
                    $facts['gated']++;
                    continue;
                }
                if (str_contains($type, 'json')) {
                    continue;
                }
                if ($node->getAttribute('src') === '') {
                    $inline .= "\n" . $node->textContent;
                    continue;
                }
            }
            if ($tag === 'style') {
                $inline .= "\n" . $node->textContent;
                continue;
            }
            foreach (self::urlsOf($node, $tag) as $url) {
                $host = strtolower((string) parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url, PHP_URL_HOST));
                if ($host === '' || $host === $own || !preg_match('~^(https?:)?//~i', $url)) {
                    continue;
                }
                self::classify($facts, $url, $host, $tag);
            }
        }
        if (preg_match_all('~https?://[^\s"\'()<>\\\\]+~i', (string) preg_replace('~/\*.*?\*/~s', '', $inline), $m)) {
            foreach ($m[0] as $url) {
                $host = strtolower((string) parse_url($url, PHP_URL_HOST));
                if ($host !== '' && $host !== $own && !str_contains($url, 'w3.org')) {
                    if (self::match($url, self::FONT_HOSTS) !== null) {
                        $facts['fonts'][self::match($url, self::FONT_HOSTS)] = true;
                    } elseif (self::match($url, self::TRACKERS) !== null) {
                        $facts['trackers'][self::match($url, self::TRACKERS)] = true;
                    }
                }
            }
        }
        if (preg_match('~\b(gtag\s*\(|fbq\s*\(|_paq\.push|hj\s*\(|clarity\s*\(|ga\s*\(\s*[\'"]create|dataLayer\.push|plausible\s*\()~', $inline)) {
            $facts['trackers']['an analytics snippet'] = true;
        }
        if (str_contains($inline, 'document.cookie')) {
            $facts['cookies'] = true;
        }
        if (preg_match_all('~(?:local|session)Storage\.(?:get|set|remove)Item\(\s*(["\'])(.*?)\1~', $inline, $m)) {
            foreach (array_unique($m[2]) as $key) {
                $core = false;
                foreach (array_keys(self::CORE_STORAGE) as $prefix) {
                    if (str_starts_with($key, $prefix)) {
                        $facts['storage'][$prefix] = true;
                        $core = true;
                    }
                }
                if (!$core) {
                    $facts['custom_storage'][$key] = true;
                }
            }
        }
        // The announcement bar builds its key at run time, so go by its markup.
        if (str_contains($html, 'sz-announce__close')) {
            $facts['storage']['sz-announce-'] = true;
        }
        if (str_contains($inline, 'sz-theme') || str_contains($html, 'sz-theme')) {
            $facts['storage']['sz-theme'] = true;
        }
        if ($facts['banner']) {
            $facts['storage']['sneeze-consent'] = true;
        }
        return $facts;
    }

    /**
     * What a plugin or the site must do, for one page.
     *
     * @param array<string, mixed> $facts from scan()
     * @param list<string> $regimes
     * @param array{privacy_page: bool, controller: bool} $site
     * @param list<array<string, mixed>> $extra plugin disclosures
     * @return array{actions: list<array{kind: string, what: string, missing: list<string>}>, notes: list<string>}
     */
    public static function evaluate(array $facts, array $regimes, array $site, array $extra = []): array
    {
        $actions = [];
        $notes = [];
        $consentLaw = [];
        foreach ($regimes as $r) {
            if (isset(self::CONSENT_LAW[$r])) {
                $consentLaw[] = self::CONSENT_LAW[$r];
            }
        }
        $needsOptIn = $consentLaw !== [];
        $law = implode(' / ', array_unique($consentLaw));
        $us = in_array('us', $regimes, true);
        $noticePresent = $site['privacy_page'] || !empty($facts['privacy_block']) || !empty($facts['privacy_link']);
        $banner = !empty($facts['banner']);

        $add = static function (string $kind, string $what, bool $consent, bool $notice) use (&$actions, $banner, $noticePresent, $needsOptIn, $us, $law): void {
            $missing = [];
            if ($consent && $needsOptIn && !$banner) {
                $missing[] = 'consent banner (turn on "Consent and privacy" in Design → Header & footer, and load this through a consent-gated script)';
            }
            if ($consent && $us && !$needsOptIn) {
                $missing[] = 'notice with an opt-out of sale/sharing ("Do Not Sell or Share My Personal Information") if the business meets CCPA thresholds';
            }
            if ($notice && !$noticePresent) {
                $missing[] = 'privacy notice (add the Privacy notice block or link to a privacy page)';
            }
            if ($missing !== []) {
                $actions[] = ['kind' => $kind, 'what' => $what . ($consent && $needsOptIn ? ' Consent is normally required (' . $law . ').' : ''), 'missing' => $missing];
            }
        };

        foreach (array_keys($facts['trackers'] ?? []) as $name) {
            $add('analytics', $name . ' runs on page load and tracks visitors.', true, true);
        }
        foreach (array_keys($facts['fonts'] ?? []) as $name) {
            $add('fonts', $name . ' is loaded from the provider\'s servers, which receive the visitor\'s IP address. Self-hosting the fonts avoids this.', true, true);
        }
        foreach (array_keys($facts['auto_embeds'] ?? []) as $name) {
            $add('embed', $name . ' content loads as soon as the page opens. Use the Embed or Map block, which loads it on click.', true, true);
        }
        foreach (array_keys($facts['external'] ?? []) as $host) {
            $add('external', 'Resources load from ' . $host . ', which receives the visitor\'s IP address. Consent depends on what the service does; at least name it in the privacy notice.', false, true);
        }
        foreach ($facts['captcha'] ?? [] as $name => $cookies) {
            $add('captcha', $name . ' protects a form.' . ($cookies ? ' It sets cookies and may profile visitors.' : ' It is generally treated as security-necessary and needs no banner.'), (bool) $cookies, true);
        }
        foreach (array_keys($facts['click_embeds'] ?? []) as $name) {
            $add('embed', $name . ' only loads after the visitor clicks, so no banner is needed for it. The notice should name it.', false, true);
        }
        if (!empty($facts['forms'])) {
            $add('form', 'A form collects personal data. The notice should say who is responsible, why it is collected and for how long.', false, true);
            if (!$site['controller']) {
                $actions[] = ['kind' => 'controller', 'what' => 'The site does not say who is responsible for personal data.', 'missing' => ['controller details (fill in Site details: legal name and email)']];
            }
        }
        foreach (array_keys($facts['custom_storage'] ?? []) as $key) {
            $add('storage', 'A script stores "' . $key . '" in the browser. Storage that is not strictly necessary needs consent.', true, true);
        }
        if (!empty($facts['cookies'])) {
            $add('cookies', 'A script sets cookies with document.cookie. Cookies that are not strictly necessary need consent.', true, true);
        }
        if (!empty($facts['gated']) && !$banner) {
            $actions[] = ['kind' => 'gated', 'what' => 'Scripts wait for consent, but this page has no consent banner, so they never run.', 'missing' => ['consent banner (turn on "Consent and privacy" in Design → Header & footer)']];
        }

        foreach ($extra as $d) {
            $label = (string) $d['label'];
            if (($d['category'] ?? '') === 'necessary') {
                $notes[] = $label . ' is marked strictly necessary by its plugin and is normally exempt from consent.';
                continue;
            }
            $add('plugin', $label . (($d['provider'] ?? '') !== '' ? ' (' . $d['provider'] . ')' : '') . ' is declared by a plugin (' . ($d['category'] ?? 'other') . ').', (bool) ($d['consent'] ?? true), (bool) ($d['personal_data'] ?? true));
        }

        foreach (array_keys($facts['storage'] ?? []) as $key) {
            if (isset(self::CORE_STORAGE[$key])) {
                $notes[] = self::CORE_STORAGE[$key];
            }
        }
        return ['actions' => $actions, 'notes' => array_values(array_unique($notes))];
    }

    /**
     * Plugin declarations from the privacy.disclosures filter for one page, cleaned.
     *
     * @param array<string, mixed> $page
     * @param list<string> $regimes
     * @return list<array{label: string, provider: string, category: string, consent: bool, personal_data: bool}>
     */
    public static function disclosures(array $page, array $regimes): array
    {
        $raw = PluginHooks::filter(PluginHooks::PRIVACY_DISCLOSURES, [], [
            'page' => ['id' => (int) ($page['id'] ?? 0), 'slug' => (string) ($page['slug'] ?? ''), 'page_kind' => (string) ($page['page_kind'] ?? '')],
            'regimes' => $regimes,
        ]);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $d) {
            if (!is_array($d) || !is_string($d['label'] ?? null) || trim($d['label']) === '') {
                continue;
            }
            $category = in_array($d['category'] ?? '', ['necessary', 'preferences', 'statistics', 'marketing', 'embed', 'form', 'other'], true) ? $d['category'] : 'other';
            $out[] = [
                'label' => mb_substr(trim($d['label']), 0, 120),
                'provider' => mb_substr(trim((string) ($d['provider'] ?? '')), 0, 120),
                'category' => $category,
                'consent' => array_key_exists('consent', $d) ? (bool) $d['consent'] : !in_array($category, ['necessary', 'form'], true),
                'personal_data' => array_key_exists('personal_data', $d) ? (bool) $d['personal_data'] : true,
            ];
        }
        return $out;
    }

    /** Site-wide facts the per-page check needs: is there a privacy page, and does the site say who is responsible. */
    public static function siteFacts(bool $privacyPage): array
    {
        $d = SiteDetails::stored();
        return ['privacy_page' => $privacyPage, 'controller' => trim($d['legal_name']) !== '' && trim($d['email']) !== '' || trim((string) Config::get(ConfigKeys::SITE_TITLE, '')) !== '' && trim($d['email']) !== ''];
    }

    /** True for a page whose slug or title suggests it is the privacy page. */
    public static function looksLikePrivacyPage(array $page): bool
    {
        return (bool) preg_match('~privacy|personvern|personopplysning|datenschutz|cookie~i', (string) ($page['slug'] ?? '') . ' ' . (string) ($page['title'] ?? ''));
    }

    /** @param array<string, mixed> $facts */
    private static function classify(array &$facts, string $url, string $host, string $tag): void
    {
        if (($name = self::match($url, self::TRACKERS)) !== null) {
            $facts['trackers'][$name] = true;
        } elseif (($name = self::match($url, self::FONT_HOSTS)) !== null) {
            $facts['fonts'][$name] = true;
        } elseif (($captcha = self::match($url, self::CAPTCHA_HOSTS)) !== null) {
            $facts['captcha'][$captcha[0]] = $captcha[1];
        } elseif (($name = self::match($url, self::EMBED_HOSTS)) !== null) {
            if ($tag === 'iframe' || $tag === 'embed' || $tag === 'object' || $tag === 'script') {
                $facts['auto_embeds'][$name] = true;
            }
        } elseif (in_array($tag, ['script', 'link', 'iframe', 'img', 'source', 'video', 'audio', 'embed', 'object'], true)) {
            $facts['external'][preg_replace('~^www\.~', '', $host)] = true;
        }
    }

    /**
     * @param array<string, mixed> $map
     * @return mixed first value whose key occurs in the URL
     */
    private static function match(string $url, array $map): mixed
    {
        $lower = strtolower($url);
        foreach ($map as $needle => $value) {
            $host = (string) parse_url(str_starts_with($lower, '//') ? 'https:' . $lower : $lower, PHP_URL_HOST);
            if (str_contains($needle, '/') ? str_contains($lower, $needle) : ($host === $needle || str_ends_with($host, '.' . $needle) || ($needle === 'matomo' && str_contains($host, 'matomo')))) {
                return $value;
            }
        }
        return null;
    }

    private static function providerOf(string $url): string
    {
        return (string) (self::match($url, self::EMBED_HOSTS) ?? preg_replace('~^www\.~', '', strtolower((string) parse_url($url, PHP_URL_HOST))));
    }

    /** @return list<string> */
    private static function urlsOf(DOMNode $node, string $tag): array
    {
        if (!$node instanceof DOMElement) {
            return [];
        }
        $urls = [];
        if (in_array($tag, ['script', 'iframe', 'img', 'source', 'video', 'audio', 'embed', 'track'], true)) {
            $urls[] = $node->getAttribute('src');
        }
        if ($tag === 'object') {
            $urls[] = $node->getAttribute('data');
        }
        if ($tag === 'link' && in_array(strtolower($node->getAttribute('rel')), ['stylesheet', 'preload', 'preconnect', 'dns-prefetch', 'prefetch', 'modulepreload'], true)) {
            $urls[] = $node->getAttribute('href');
        }
        foreach (['img', 'source'] as $t) {
            if ($tag === $t && $node->getAttribute('srcset') !== '') {
                foreach (explode(',', $node->getAttribute('srcset')) as $part) {
                    $urls[] = trim(explode(' ', trim($part))[0]);
                }
            }
        }
        return array_values(array_filter($urls, static fn (string $u): bool => $u !== ''));
    }

    private static function collectsPersonalData(DOMElement $form): bool
    {
        foreach ($form->getElementsByTagName('*') as $field) {
            $tag = strtolower($field->nodeName);
            if (!in_array($tag, ['input', 'textarea', 'select'], true)) {
                continue;
            }
            $type = strtolower($field->getAttribute('type'));
            $name = strtolower($field->getAttribute('name'));
            if (in_array($type, ['hidden', 'submit', 'button', 'search', 'checkbox', 'radio'], true) || in_array($name, ['website', 'form_id', 'captcha_token', 'q', 's', 'search'], true)) {
                continue;
            }
            return true;
        }
        return false;
    }
}
