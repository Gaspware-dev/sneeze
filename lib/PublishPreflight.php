<?php

declare(strict_types=1);

/**
 * One look at the whole site before Publish all: broken links, accessibility errors (missing alt text on
 * its own line), missing SEO fields and pages that would go live for the first time. Each page is compiled
 * once and the link and accessibility checks share that HTML. It only reads.
 *
 * It also runs the advisory privacy check (PrivacyChecker): cookie banner, privacy notice and controller details
 * by the site's jurisdiction. Its exemptions and regimes come back as privacy_notes and regimes.
 *
 * Result: {pages: int, counts: {links, a11y, alt, anchors, seo, privacy, new_pages}, regimes, privacy_notes, groups: {key: {label, items: [...]}}}.
 * An item is {page_id, title, slug, detail}. SEO checks skip the pages a plugin hides from the pages list.
 */
final class PublishPreflight
{
    /** @return array<string, mixed> */
    public function run(): array
    {
        $links = new LinkChecker();
        $a11y = new AccessibilityChecker();
        $groups = [
            'links' => ['label' => 'Broken links', 'items' => []],
            'alt' => ['label' => 'Images without alt text', 'items' => []],
            'a11y' => ['label' => 'Other accessibility problems', 'items' => []],
            'anchors' => ['label' => 'Duplicate section anchors', 'items' => []],
            'seo' => ['label' => 'Missing search and sharing details', 'items' => []],
            'speed' => ['label' => 'Page speed (advisory)', 'items' => []],
            'privacy' => ['label' => 'Privacy: consent banner or notice may be needed (advisory, not legal advice)', 'items' => []],
            'new_pages' => ['label' => 'Pages that will go live for the first time', 'items' => []],
        ];
        // API 7: plugins add groups of their own, {id: label}.
        $extra = PluginHooks::filter('preflight.groups', []);
        foreach (is_array($extra) ? $extra : [] as $id => $label) {
            if (is_string($id) && preg_match('/^[a-z][a-z0-9_.-]{0,40}$/', $id) === 1 && !isset($groups[$id]) && is_string($label) && trim($label) !== '') {
                $groups[$id] = ['label' => mb_substr(trim($label), 0, 120), 'items' => []];
            }
        }
        $pages = PageRepository::active();
        $externalCache = ExternalLinks::cache();
        $regimes = PrivacyChecker::regimes();
        $privacyPage = false;
        $privacyFacts = [];
        $notes = [];
        foreach ($pages as $page) {
            $id = (int) $page['id'];
            $title = (string) $page['title'];
            $slug = (string) $page['slug'];
            $add = static function (string $group, string $detail) use (&$groups, $id, $title, $slug): void {
                $groups[$group]['items'][] = ['page_id' => $id, 'title' => $title, 'slug' => $slug, 'detail' => $detail];
            };
            try {
                $html = (new Compiler())->compilePage($id, true);
            } catch (Throwable $e) {
                $add('links', 'This page does not compile: ' . $e->getMessage());
                continue;
            }
            foreach ($links->checkHtml($html, $slug) as $issue) {
                $add('links', trim($issue['message'] . ' ' . $issue['url']));
            }
            foreach (ExternalLinks::brokenIn($html, $externalCache) as $message) {
                $add('links', $message);
            }
            foreach ($a11y->checkHtml($html) as $issue) {
                $add($issue['type'] === AccessibilityChecker::MISSING_ALT ? 'alt' : 'a11y', trim($issue['message'] . ' ' . ($issue['target'] ?? '')));
            }
            foreach (SpeedBudget::check($html) as $finding) {
                $add('speed', $finding);
            }
            $facts = PrivacyChecker::scan($html);
            $privacyPage = $privacyPage || $facts['privacy_block'] || PrivacyChecker::looksLikePrivacyPage($page);
            $privacyFacts[] = [$page, $facts, $add];
            foreach (OnePage::duplicateAnchors(PageRepository::tree($id)) as $anchor) {
                $add('anchors', '#' . $anchor . ' is used by more than one section; links jump to the first');
            }
            foreach (self::seoGaps($page) as $gap) {
                $add('seo', $gap);
            }
            if (empty($page['published_at'])) {
                $add('new_pages', $page['status'] === 'published' ? 'Published before without a record' : 'Still a draft');
            }
        }
        // Pages a plugin generates (blog index, posts, ...) have no page row. Plugins hand over their HTML so the
        // same checks run on it, and may report findings of their own.
        foreach (self::pluginDocuments() as $doc) {
            $add = static function (string $group, string $detail) use (&$groups, $doc): void {
                $groups[$group]['items'][] = ['page_id' => 0, 'title' => $doc['title'], 'slug' => $doc['slug'], 'detail' => $detail];
            };
            foreach ($links->checkHtml($doc['html'], $doc['slug']) as $issue) {
                $add('links', trim($issue['message'] . ' ' . $issue['url']));
            }
            foreach ($a11y->checkHtml($doc['html']) as $issue) {
                $add($issue['type'] === AccessibilityChecker::MISSING_ALT ? 'alt' : 'a11y', trim($issue['message'] . ' ' . ($issue['target'] ?? '')));
            }
            $facts = PrivacyChecker::scan($doc['html']);
            $privacyPage = $privacyPage || $facts['privacy_block'] || PrivacyChecker::looksLikePrivacyPage($doc);
            $privacyFacts[] = [['id' => 0, 'slug' => $doc['slug'], 'title' => $doc['title'], 'page_kind' => 'document'], $facts, $add];
        }
        foreach (self::pluginFindings() as $item) {
            $row = ['page_id' => 0, 'title' => $item['title'], 'slug' => $item['slug'], 'detail' => $item['detail'], 'severity' => $item['severity']];
            if ($item['fix_url'] !== '') {
                $row['fix_url'] = $item['fix_url'];
            }
            $groups[isset($groups[$item['group']]) ? $item['group'] : 'a11y']['items'][] = $row;
        }
        $site = PrivacyChecker::siteFacts($privacyPage);
        foreach ($privacyFacts as [$page, $facts, $add]) {
            $result = PrivacyChecker::evaluate($facts, $regimes, $site, PrivacyChecker::disclosures($page, $regimes));
            foreach ($result['actions'] as $action) {
                $add('privacy', $action['what'] . ' Missing: ' . implode('; ', $action['missing']) . '.');
            }
            $notes = array_merge($notes, $result['notes']);
        }
        $counts = [];
        foreach ($groups as $key => $group) {
            $counts[$key] = count($group['items']);
        }
        return [
            'pages' => count($pages),
            'counts' => $counts,
            'regimes' => array_map(static fn (string $r): string => PrivacyChecker::REGIMES[$r] ?? $r, $regimes),
            'privacy_site' => !empty(OnePage::settings()['privacy_site']),
            'privacy_notes' => array_values(array_unique($notes)),
            'groups' => array_filter($groups, static fn (array $g): bool => $g['items'] !== []),
            // Draft pages going live and missing SEO are worth a look; broken links and a11y errors too.
            'clean' => array_sum($counts) === 0,
        ];
    }

    /**
     * Documents plugins want checked: {title, slug, html} from the preflight.documents filter.
     *
     * @return list<array{title: string, slug: string, html: string}>
     */
    private static function pluginDocuments(): array
    {
        $out = [];
        foreach (GeneratedPages::live() as $doc) {
            $out[] = ['title' => $doc['title'], 'slug' => $doc['slug'], 'html' => $doc['html']];
        }
        $raw = PluginHooks::filter(PluginHooks::PREFLIGHT_DOCUMENTS, []);
        foreach (is_array($raw) ? $raw : [] as $d) {
            if (is_array($d) && is_string($d['html'] ?? null) && trim($d['html']) !== '') {
                $slug = is_string($d['slug'] ?? null) ? mb_substr($d['slug'], 0, 200) : '';
                $out[] = ['title' => mb_substr(is_string($d['title'] ?? null) && $d['title'] !== '' ? $d['title'] : ($slug !== '' ? $slug : 'Plugin page'), 0, 200), 'slug' => $slug, 'html' => $d['html']];
            }
        }
        return $out;
    }

    /**
     * Findings plugins report themselves: {group, title, slug, detail} from the preflight.findings filter.
     * group is one of links, alt, a11y, seo, privacy (anything else becomes a11y).
     *
     * @return list<array{group: string, severity: string, fix_url: string, title: string, slug: string, detail: string}>
     */
    private static function pluginFindings(): array
    {
        $out = [];
        $raw = PluginHooks::filter(PluginHooks::PREFLIGHT_FINDINGS, []);
        foreach (is_array($raw) ? $raw : [] as $f) {
            if (!is_array($f) || !is_string($f['detail'] ?? null) || trim($f['detail']) === '') {
                continue;
            }
            $fix = is_string($f['fix_url'] ?? null) ? trim($f['fix_url']) : '';
            $out[] = [
                // Any group declared by preflight.groups is kept; self::run() falls back to a11y for unknown ones.
                'group' => is_string($f['group'] ?? null) && preg_match('/^[a-z][a-z0-9_.-]{0,40}$/', $f['group']) === 1 ? $f['group'] : 'a11y',
                'severity' => in_array($f['severity'] ?? '', ['error', 'warning', 'info'], true) ? $f['severity'] : 'warning',
                // A studio address ("pages/about") or an https address; anything else is dropped.
                'fix_url' => preg_match('#^(https://[^\s"\'<>]+|[A-Za-z0-9][A-Za-z0-9/_\-.\#?=&%]*)$#', $fix) === 1 ? mb_substr($fix, 0, 300) : '',
                'title' => mb_substr(is_string($f['title'] ?? null) ? $f['title'] : 'Plugin page', 0, 200),
                'slug' => is_string($f['slug'] ?? null) ? mb_substr($f['slug'], 0, 200) : '',
                'detail' => mb_substr(trim($f['detail']), 0, 500),
            ];
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $page
     * @return list<string>
     */
    public static function seoGaps(array $page): array
    {
        if (!empty($page['noindex']) || !PageKinds::listed((string) ($page['page_kind'] ?? ''), 'pages')) {
            return [];
        }
        $gaps = [];
        if (trim((string) ($page['seo_title'] ?? '')) === '') {
            $gaps[] = 'No SEO title (the page title is used)';
        }
        $description = trim((string) ($page['seo_description'] ?? ''));
        if ($description === '') {
            $gaps[] = 'No meta description';
        } elseif (mb_strlen($description) > 170) {
            $gaps[] = 'Meta description is longer than 170 characters';
        }
        if (trim((string) ($page['og_image'] ?? '')) === '') {
            $gaps[] = 'No share image';
        }
        return $gaps;
    }
}
