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
            'privacy' => ['label' => 'Privacy: consent banner or notice may be needed (advisory, not legal advice)', 'items' => []],
            'new_pages' => ['label' => 'Pages that will go live for the first time', 'items' => []],
        ];
        $pages = PageRepository::active();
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
            foreach ($a11y->checkHtml($html) as $issue) {
                $add($issue['type'] === AccessibilityChecker::MISSING_ALT ? 'alt' : 'a11y', trim($issue['message'] . ' ' . ($issue['target'] ?? '')));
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
