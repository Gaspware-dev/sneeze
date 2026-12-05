<?php

declare(strict_types=1);

/**
 * Structured data (schema.org JSON-LD) written into the <head> of every published page:
 *
 * - WebSite and Organization on the home page, built from the site title and Site details (contact points,
 *   address, organization number and social profiles).
 * - FAQPage on any page with Accordion items, one question per item.
 * - Extra types per page: a JSON-LD object (or list) typed into the page's Structured data setting, such as
 *   Article, Product, SoftwareApplication with an Offer, Service or Event. Name, description, url and
 *   image are filled from the page when the object leaves them out.
 *
 * Each part can be switched off in Settings > Search engines & AI. Plugins can change the final list with
 * the structured.data filter. A type the template or a plugin already wrote into the page is not added twice.
 */
final class StructuredData
{
    /** Types whose name, description and url are not the page's. They are never filled in from the page. */
    private const NO_AUTOFILL = [
        'Organization', 'LocalBusiness', 'WebSite', 'BreadcrumbList', 'FAQPage', 'QAPage', 'Person', 'Offer',
        'AggregateOffer', 'PostalAddress', 'ContactPoint', 'ItemList', 'Question', 'Answer',
    ];

    public const MAX_CUSTOM = 20000;

    /** @return array{website: bool, organization: bool, faq: bool} */
    public static function settings(): array
    {
        $s = SiteFiles::settings();
        return [
            'website' => (bool) $s['jsonld_website'],
            'organization' => (bool) $s['jsonld_organization'],
            'faq' => (bool) $s['jsonld_faq'],
        ];
    }

    /**
     * Question and answer pairs from the Accordion items in a block tree, in page order.
     *
     * @param array<int, mixed> $tree
     * @return list<array{question: string, answer: string}>
     */
    public static function faqFromTree(array $tree): array
    {
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $data = is_array($node['data'] ?? null) ? $node['data'] : [];
                if (($node['block_type']['slug'] ?? '') === 'accordion-item') {
                    $question = self::plain((string) ($data['title'] ?? ''));
                    $answer = self::plain((string) ($data['body'] ?? ''));
                    if ($question !== '' && $answer !== '') {
                        $out[] = ['question' => $question, 'answer' => $answer];
                    }
                }
                if (is_array($node['children'] ?? null)) {
                    $walk($node['children']);
                }
            }
        };
        $walk($tree);
        return $out;
    }

    /**
     * Validate the page's own JSON-LD text. Returns the decoded list of objects, or an error message.
     *
     * @return array{nodes: list<array<string, mixed>>, error: string}
     */
    public static function parseCustom(string $text): array
    {
        $text = trim($text);
        if ($text === '') {
            return ['nodes' => [], 'error' => ''];
        }
        if (strlen($text) > self::MAX_CUSTOM) {
            return ['nodes' => [], 'error' => 'Structured data can be at most ' . self::MAX_CUSTOM . ' characters'];
        }
        $data = json_decode($text, true);
        if (!is_array($data)) {
            return ['nodes' => [], 'error' => 'Structured data must be valid JSON: an object like {"@type": "Product", ...}'];
        }
        $nodes = array_is_list($data) ? $data : [$data];
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node) || array_is_list($node) || !is_string($node['@type'] ?? null) && !is_array($node['@graph'] ?? null)) {
                return ['nodes' => [], 'error' => 'Each structured data object needs an "@type"'];
            }
            $out[] = $node;
        }
        return ['nodes' => $out, 'error' => ''];
    }

    /**
     * JSON-LD objects for a page, in the order they appear in the head.
     *
     * @param array<string, mixed> $meta the page context: slug, url, canonical, seo_title, seo_description, faq, schema_json
     * @param string $existingHtml the document so far, to avoid repeating a type it already carries
     * @return list<array<string, mixed>>
     */
    public static function nodes(array $meta, string $lang, string $image, string $existingHtml = ''): array
    {
        $on = self::settings();
        $origin = SiteFiles::siteUrl();
        $base = $origin !== '' ? $origin . Config::siteWebBase() : '';
        $pageUrl = (string) ($meta['canonical'] ?? '');
        if ($pageUrl === '') {
            $pageUrl = SiteFiles::absolute((string) ($meta['url'] ?? ''));
        }
        $pageUrl = preg_match('#^https?://#i', $pageUrl) === 1 ? $pageUrl : '';

        $nodes = [];
        if ($base !== '' && self::isHome((string) ($meta['slug'] ?? ''), $lang)) {
            $orgId = $base . '#organization';
            if ($on['website']) {
                $site = ['@context' => 'https://schema.org', '@type' => 'WebSite', '@id' => $base . '#website', 'url' => $base,
                    'name' => (string) ($meta['site_name'] ?? '')];
                if ($lang !== '') {
                    $site['inLanguage'] = $lang;
                }
                if ($on['organization']) {
                    $site['publisher'] = ['@id' => $orgId];
                }
                $nodes[] = $site;
            }
            if ($on['organization']) {
                $nodes[] = self::organization($base, $orgId, (string) ($meta['site_name'] ?? ''));
            }
        }

        $faq = is_array($meta['faq'] ?? null) ? $meta['faq'] : [];
        if ($on['faq'] && $faq !== []) {
            $entities = [];
            foreach ($faq as $item) {
                $entities[] = [
                    '@type' => 'Question',
                    'name' => (string) $item['question'],
                    'acceptedAnswer' => ['@type' => 'Answer', 'text' => (string) $item['answer']],
                ];
            }
            $nodes[] = ['@context' => 'https://schema.org', '@type' => 'FAQPage', 'mainEntity' => $entities];
        }

        $events = is_array($meta['events'] ?? null) ? $meta['events'] : [];
        foreach ($events as $ev) {
            $node = ['@context' => 'https://schema.org', '@type' => 'Event', 'name' => (string) $ev['name'], 'startDate' => (string) $ev['start'],
                'eventAttendanceMode' => 'https://schema.org/OfflineEventAttendanceMode', 'eventStatus' => 'https://schema.org/EventScheduled'];
            if ($ev['end'] !== '') {
                $node['endDate'] = (string) $ev['end'];
            }
            if ($ev['place'] !== '') {
                $node['location'] = ['@type' => 'Place', 'name' => (string) $ev['place'], 'address' => (string) $ev['place']];
            }
            $url = (string) $ev['url'];
            if ($url !== '') {
                $node['url'] = SiteFiles::absolute($url);
            }
            $nodes[] = $node;
        }

        $custom = self::parseCustom((string) ($meta['schema_json'] ?? ''));
        foreach ($custom['nodes'] as $node) {
            $nodes[] = self::fillFromPage($node, $meta, $pageUrl, $image);
        }

        $filtered = PluginHooks::filter(PluginHooks::STRUCTURED_DATA, $nodes, [
            'page' => ['slug' => (string) ($meta['slug'] ?? ''), 'url' => $pageUrl, 'title' => (string) ($meta['seo_title'] ?? ''), 'lang' => $lang],
        ]);
        if (is_array($filtered)) {
            $nodes = array_values(array_filter($filtered, static fn ($n): bool => is_array($n) && $n !== []));
        }

        // A type the document already carries (a template or plugin wrote it) is not added again.
        return array_values(array_filter($nodes, static function (array $node) use ($existingHtml): bool {
            $type = $node['@type'] ?? null;
            if (!is_string($type) || $existingHtml === '' || stripos($existingHtml, 'ld+json') === false) {
                return true;
            }
            return preg_match('/"@type"\s*:\s*"' . preg_quote($type, '/') . '"/i', $existingHtml) !== 1;
        }));
    }

    /**
     * A JSON-LD node for a plugin (API 7, PluginApi::jsonLd()).
     *
     * Article, BlogPosting and NewsArticle take title (headline), url, published, modified, author (a name or
     * {name, url}), image, description and publisher. BreadcrumbList takes items: list of {name, url}. FAQPage takes
     * items: list of {q, a}. Any other schema.org type name passes its data through as properties.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function build(string $type, array $data): array
    {
        if (preg_match('/^[A-Z][A-Za-z]{2,40}$/', $type) !== 1) {
            throw new PluginException('jsonLd() needs a schema.org type such as Article');
        }
        $str = static fn (mixed $v, int $max = 500): string => mb_substr(trim(is_scalar($v) ? (string) $v : ''), 0, $max);
        $node = ['@context' => 'https://schema.org', '@type' => $type];
        if (in_array($type, ['Article', 'BlogPosting', 'NewsArticle'], true)) {
            $map = ['headline' => $str($data['title'] ?? $data['headline'] ?? '', 110), 'description' => $str($data['description'] ?? ''),
                'datePublished' => $str($data['published'] ?? ''), 'dateModified' => $str($data['modified'] ?? '')];
            foreach ($map as $key => $value) {
                if ($value !== '') {
                    $node[$key] = $value;
                }
            }
            if (($data['url'] ?? '') !== '') {
                $node['mainEntityOfPage'] = ['@type' => 'WebPage', '@id' => SiteFiles::absolute($str($data['url']))];
            }
            $author = $data['author'] ?? null;
            if (is_string($author) && trim($author) !== '') {
                $node['author'] = ['@type' => 'Person', 'name' => $str($author, 120)];
            } elseif (is_array($author) && $str($author['name'] ?? '') !== '') {
                $node['author'] = array_filter(['@type' => 'Person', 'name' => $str($author['name'], 120), 'url' => $str($author['url'] ?? '')]);
            }
            if (($data['image'] ?? '') !== '') {
                $node['image'] = [SiteFiles::absolute($str($data['image']))];
            }
            if (($data['publisher'] ?? '') !== '') {
                $node['publisher'] = ['@type' => 'Organization', 'name' => $str($data['publisher'], 120)];
            }
            return $node;
        }
        if ($type === 'BreadcrumbList') {
            $n = 0;
            $node['itemListElement'] = [];
            foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
                if (is_array($item) && $str($item['name'] ?? '') !== '') {
                    $entry = ['@type' => 'ListItem', 'position' => ++$n, 'name' => $str($item['name'], 200)];
                    if (($item['url'] ?? '') !== '') {
                        $entry['item'] = SiteFiles::absolute($str($item['url']));
                    }
                    $node['itemListElement'][] = $entry;
                }
            }
            return $node;
        }
        if ($type === 'FAQPage') {
            $node['mainEntity'] = [];
            foreach (is_array($data['items'] ?? null) ? $data['items'] : [] as $item) {
                if (is_array($item) && $str($item['q'] ?? '') !== '' && $str($item['a'] ?? '', 2000) !== '') {
                    $node['mainEntity'][] = ['@type' => 'Question', 'name' => $str($item['q'], 300),
                        'acceptedAnswer' => ['@type' => 'Answer', 'text' => $str($item['a'], 2000)]];
                }
            }
            return $node;
        }
        foreach ($data as $key => $value) {
            if (is_string($key) && preg_match('/^[a-zA-Z][A-Za-z0-9]{0,40}$/', $key) === 1 && !in_array($key, ['context', 'type'], true)) {
                $node[$key] = $value;
            }
        }
        return $node;
    }

    /** One <script> tag per object. */
    public static function tags(array $nodes): array
    {
        $tags = [];
        foreach ($nodes as $node) {
            $json = json_encode($node, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_HEX_TAG);
            if (is_string($json)) {
                $tags[] = '<script type="application/ld+json">' . $json . '</script>';
            }
        }
        return $tags;
    }

    /** @return array<string, mixed> */
    private static function organization(string $base, string $id, string $siteName): array
    {
        $d = SiteDetails::stored();
        $org = [
            '@context' => 'https://schema.org',
            '@type' => 'Organization',
            '@id' => $id,
            'name' => $d['legal_name'] !== '' ? $d['legal_name'] : $siteName,
            'url' => $base,
        ];
        if ($d['legal_name'] !== '' && $siteName !== '' && $d['legal_name'] !== $siteName) {
            $org['alternateName'] = $siteName;
        }
        if ($d['org_number'] !== '') {
            $org['identifier'] = $d['org_number'];
        }
        if ($d['email'] !== '') {
            $org['email'] = $d['email'];
        }
        if ($d['phone'] !== '') {
            $org['telephone'] = $d['phone'];
        }
        $address = array_filter([
            '@type' => 'PostalAddress',
            'streetAddress' => $d['address_street'],
            'postalCode' => $d['address_postal_code'],
            'addressLocality' => $d['address_city'],
            'addressCountry' => $d['address_country'],
        ], static fn ($v): bool => $v !== '');
        if (count($address) > 1) {
            $org['address'] = $address;
        }
        if ($d['email'] !== '' || $d['phone'] !== '') {
            $contact = ['@type' => 'ContactPoint', 'contactType' => 'customer support'];
            if ($d['email'] !== '') {
                $contact['email'] = $d['email'];
            }
            if ($d['phone'] !== '') {
                $contact['telephone'] = $d['phone'];
            }
            $org['contactPoint'] = $contact;
        }
        if ($d['social'] !== []) {
            $org['sameAs'] = array_column($d['social'], 'url');
        }
        return $org;
    }

    /**
     * A page's own object gets @context, and name, description, url and image from the page when it has none.
     *
     * @param array<string, mixed> $node
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private static function fillFromPage(array $node, array $meta, string $pageUrl, string $image): array
    {
        $node = ['@context' => 'https://schema.org'] + $node;
        $type = $node['@type'] ?? null;
        if (!is_string($type) || in_array($type, self::NO_AUTOFILL, true)) {
            return $node;
        }
        $title = trim((string) ($meta['seo_title'] ?? ''));
        $isArticle = str_ends_with($type, 'Article') || $type === 'BlogPosting';
        $nameKey = $isArticle ? 'headline' : 'name';
        if (!isset($node[$nameKey]) && $title !== '') {
            $node[$nameKey] = $title;
        }
        $description = trim((string) ($meta['seo_description'] ?? ''));
        if (!isset($node['description']) && $description !== '') {
            $node['description'] = $description;
        }
        if (!isset($node['url']) && $pageUrl !== '' && !$isArticle) {
            $node['url'] = $pageUrl;
        }
        if ($isArticle && !isset($node['mainEntityOfPage']) && $pageUrl !== '') {
            $node['mainEntityOfPage'] = $pageUrl;
        }
        if (!isset($node['image']) && $image !== '') {
            $node['image'] = $image;
        }
        return $node;
    }

    /** The home page: "index", or "<language>/index" on a multilingual site. */
    private static function isHome(string $slug, string $lang): bool
    {
        return $slug === 'index' || $slug === '' || ($lang !== '' && $slug === $lang . '/index');
    }

    private static function plain(string $html): string
    {
        $text = html_entity_decode(strip_tags((string) preg_replace('#</(p|li|h[1-6]|div|br)\s*>|<br\s*/?>#i', "$0\n", $html)), ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = (string) preg_replace('/[ \t]+/u', ' ', $text);
        return trim((string) preg_replace('/\s*\n\s*/u', "\n", $text));
    }
}
