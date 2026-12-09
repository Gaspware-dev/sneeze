<?php

declare(strict_types=1);

// Suite file (lines 1226-1525 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Duplicate pages, templates and block types
$typeIdBySlug = array_column(BlockTypeRepository::all(), 'id', 'slug');
$dupSource = PageRepository::create([
    'title' => 'Dup source',
    'slug' => 'dup-source',
    'template_id' => $home['template_id'],
    'custom_css' => '.dup{color:red}',
    'header_mode' => 'none',
]);
PageRepository::update((int) $dupSource['id'], ['blocks' => [
    ['block_type_id' => $typeIdBySlug['heading'], 'data' => ['text' => 'Dup heading']],
    ['block_type_id' => $typeIdBySlug['columns'], 'data' => [], 'children' => [
        ['block_type_id' => $typeIdBySlug['richtext'], 'slot' => 'left', 'data' => ['body' => '<p>Left side</p>']],
        ['block_type_id' => $typeIdBySlug['richtext'], 'slot' => 'right', 'data' => ['body' => '<p>Right side</p>']],
    ]],
]]);
(new Publisher())->publishPage((int) $dupSource['id']);
$dupSource = PageRepository::get((int) $dupSource['id']);
$dupCopy = PageRepository::duplicate((int) $dupSource['id']);
expect('duplicate new id', $dupCopy['id'] !== $dupSource['id'], true);
expect('duplicate title', $dupCopy['title'], 'Dup source (copy)');
expect('duplicate slug', $dupCopy['slug'], 'dup-source-copy');
expect('duplicate is draft', $dupCopy['status'], 'draft');
expect('duplicate not archived', $dupCopy['archived_at'], null);
expect('duplicate keeps css', $dupCopy['custom_css'], '.dup{color:red}');
expect('duplicate keeps header mode', $dupCopy['header_mode'], 'none');
expect('duplicate has no revisions', PageRepository::revisions((int) $dupCopy['id']), []);
$stripIds = function (array $nodes) use (&$stripIds): array {
    return array_map(static function (array $n) use ($stripIds): array {
        return [$n['block_type_id'], $n['slot'], $n['data'], $stripIds($n['children'])];
    }, $nodes);
};
expect('duplicate copies block tree', $stripIds($dupCopy['blocks']), $stripIds($dupSource['blocks']));
expect('duplicate nests children', count($dupCopy['blocks'][1]['children'] ?? []), 2);
expect(
    'duplicate blocks are new rows',
    $dupCopy['blocks'][1]['children'][0]['id'] !== $dupSource['blocks'][1]['children'][0]['id'],
    true
);
expect('duplicate source untouched', count(PageRepository::get((int) $dupSource['id'])['blocks']), 2);
expect('second duplicate slug', PageRepository::duplicate((int) $dupSource['id'])['slug'], 'dup-source-copy-2');
expect('duplicate home slug', PageRepository::duplicate((int) $home['id'])['slug'], 'index-copy');
$dupTpl = TemplateRepository::duplicate((int) $home['template_id']);
$srcTpl = TemplateRepository::get((int) $home['template_id']);
expect('template duplicate name', $dupTpl['name'], $srcTpl['name'] . ' (copy)');
expect('template duplicate slug', $dupTpl['slug'], $srcTpl['slug'] . '-copy');
expect('template duplicate html', $dupTpl['html'], $srcTpl['html']);
$dupType = BlockTypeRepository::duplicate((int) $typeIdBySlug['columns']);
$srcType = BlockTypeRepository::get((int) $typeIdBySlug['columns']);
expect('block type duplicate slug', $dupType['slug'], 'columns-copy');
expect('block type duplicate is custom', $dupType['is_system'], 0);
expect('block type duplicate schema', $dupType['schema'], $srcType['schema']);
expect('block type duplicate html', $dupType['html'], $srcType['html']);
expect('block type duplicate slug again', BlockTypeRepository::duplicate((int) $typeIdBySlug['columns'])['slug'], 'columns-copy-2');
PageRepository::update((int) $dupSource['id'], [
    'og_title' => 'Dup social',
    'og_image' => 'https://example.test/dup.png',
    'canonical_url' => 'https://example.test/dup-source.html',
    'noindex' => true,
]);
$dupSocial = PageRepository::duplicate((int) $dupSource['id']);
expect('duplicate keeps social title', $dupSocial['og_title'], 'Dup social');
expect('duplicate keeps social image', $dupSocial['og_image'], 'https://example.test/dup.png');
expect('duplicate keeps hide from search', $dupSocial['noindex'], true);
expect('duplicate drops canonical url', $dupSocial['canonical_url'], '');
expect('duplicate has no published slug', $dupSocial['published_slug'], null);

// robots.txt, llms.txt, AI crawler settings and the custom 404 page
$sfPublisher = new Publisher();
expect('site url normalized', SiteFiles::normalizeSiteUrl('HTTPS://Example.com:8443/blog/?x=1'), 'https://example.com:8443');
expect('site url rejects other schemes', SiteFiles::normalizeSiteUrl('ftp://example.com'), '');
expect('site url rejects credentials', SiteFiles::normalizeSiteUrl('https://a:b@example.com'), '');
$sfDefault = SiteFiles::settings();
expect('robots default mode', $sfDefault['robots_mode'], 'generated');
expect('ai bots default none', $sfDefault['ai_blocked_bots'], []);
expect('llms default off', $sfDefault['llms_enabled'], false);
(new Publisher())->publishPage((int) $home['id']);
$robots = file_get_contents($siteRoot . '/robots.txt') ?: '';
expect('robots generated on publish', str_starts_with($robots, SiteFiles::MARKER), true);
expectContains('robots allows all', $robots, "User-agent: *\nAllow: /");
expect('robots no sitemap without site url', str_contains($robots, 'Sitemap:'), false);
expect('llms not written by default', is_file($siteRoot . '/llms.txt'), false);

$sfReport = SiteFiles::save([
    'site_url' => 'https://example.test/',
    'ai_blocked_bots' => ['gptbot', 'ClaudeBot', 'NotARealBot', 'CCBot'],
    'llms_enabled' => true,
    'llms_summary' => "A test site.\nSecond line.",
], $sfPublisher);
expect('save reports robots written', $sfReport['robots.txt'], 'written');
expect('save reports llms written', $sfReport['llms.txt'], 'written');
expect('ai bots normalized', SiteFiles::settings()['ai_blocked_bots'], ['GPTBot', 'ClaudeBot', 'CCBot']);
$robots = file_get_contents($siteRoot . '/robots.txt') ?: '';
expectContains('robots blocks ai group', $robots, "User-agent: GPTBot\nUser-agent: ClaudeBot\nUser-agent: CCBot\nDisallow: /\n");
expect('robots skips unknown bot', str_contains($robots, 'NotARealBot'), false);
expectContains('robots sitemap absolute', $robots, 'Sitemap: https://example.test/sitemap.xml');
$llms = file_get_contents($siteRoot . '/llms.txt') ?: '';
expect('llms starts with title', str_starts_with($llms, '# Sneeze Admin'), true);
expectContains('llms summary quoted', $llms, "> A test site.\n> Second line.");
expectContains('llms lists home', $llms, '](https://example.test/index.html)');
$llmsHidden = PageRepository::create(['title' => 'Hidden from llms', 'slug' => 'llms-hidden', 'template_id' => $home['template_id']]);
PageRepository::update((int) $llmsHidden['id'], ['noindex' => true]);
(new Publisher())->publishPage((int) $llmsHidden['id']);
expect('llms skips page hidden from search', str_contains(SiteFiles::llmsTxt(), 'llms-hidden'), false);
$searchIndex = json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true);
expect('search index written', is_array($searchIndex['pages'] ?? null), true);
$searchUrls = array_column($searchIndex['pages'], 'u');
expect('search index has home', in_array('index.html', $searchUrls, true), true);
expect('search index skips hidden page', in_array('llms-hidden.html', $searchUrls, true), false);
$searchHome = $searchIndex['pages'][array_search('index.html', $searchUrls, true)];
expectContains('search index has page text', $searchHome['x'], 'How it works');
expect('search text drops scripts and css', str_contains($searchHome['x'], ':root') || str_contains($searchHome['x'], 'function'), false);
expectContains('header search markup', ChromeLayouts::renderHeader(['show_search' => true]), 'data-sz-search');
expect('header search off by default', str_contains(ChromeLayouts::renderHeader([]), 'data-sz-search'), false);
$searchPage = PageRepository::create(['title' => 'Find things', 'slug' => 'find', 'template_id' => (int) $home['template_id']]);
PageRepository::update((int) $searchPage['id'], ['blocks' => [['block_type_id' => (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'search'")->fetchColumn(), 'data' => []]]]);
(new Publisher())->publishPage((int) $searchPage['id']);
$searchHtml = file_get_contents($siteRoot . '/find.html') ?: '';
expectContains('search block form', $searchHtml, 'search-index.json');
expectContains('search block script', $searchHtml, 'querySelectorAll("[data-sz-search]")');
expectContains('search block styles', $searchHtml, 'sz-search__results');
expect('search page indexed', in_array('find.html', array_column(json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'], 'u'), true), true);
$searchType = Database::pdo()->query("SELECT is_system, html FROM block_types WHERE slug = 'search'")->fetch();
expect('search block exists', (int) ($searchType['is_system'] ?? 0), 1);
expectContains('search block markup', (string) $searchType['html'], 'data-sz-search');
// API 5: plugins add entries to search-index.json and llms.txt
PluginHooks::listen(PluginHooks::SEARCH_ENTRIES, static function (array $entries, array $context): array {
    $entries[] = ['t' => 'Plugin post', 'u' => '/posts/plugin-post.html', 'd' => 'A post', 'x' => "Body   of\nthe post"];
    $entries[] = ['t' => 'Hidden post', 'u' => '/posts/hidden.html', 'x' => 'hidden', 'noindex' => true];
    $entries[] = ['t' => '', 'u' => '/posts/untitled.html'];
    $entries[] = 'junk';
    return $entries;
}, 10, 'search-entries-test', 'filter');
PluginHooks::listen(PluginHooks::LLMS_ENTRIES, static function (array $entries): array {
    $entries[] = ['title' => 'Plugin [post]', 'url' => '/posts/plugin-post.html', 'description' => "Line one\nline two", 'section' => 'Posts'];
    $entries[] = ['title' => 'Hidden post', 'url' => '/posts/hidden.html', 'section' => 'Posts', 'noindex' => true];
    $entries[] = ['title' => 'No url', 'url' => ''];
    return $entries;
}, 10, 'llms-entries-test', 'filter');
$apiRefresh = PluginApi::forPlugin(['id' => 'refresher', 'version' => '1', 'capabilities' => ['site.write']], $installDir);
SiteFiles::save(['llms_enabled' => true], $sfPublisher);
$apiRefresh->refreshSiteFiles();
$hookSearch = json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'];
$hookSearchByUrl = array_column($hookSearch, null, 'u');
expect('search.entries adds an entry', $hookSearchByUrl['/posts/plugin-post.html']['t'] ?? null, 'Plugin post');
expect('search.entries entry text is flattened', $hookSearchByUrl['/posts/plugin-post.html']['x'] ?? null, 'Body of the post');
expect('search.entries drops noindex', isset($hookSearchByUrl['/posts/hidden.html']), false);
expect('search.entries drops entries without a title', isset($hookSearchByUrl['/posts/untitled.html']), false);
expect('search.entries keeps page entries', isset($hookSearchByUrl['index.html']), true);
$hookLlms = file_get_contents($siteRoot . '/llms.txt') ?: '';
expectContains('llms.entries adds a section', $hookLlms, "## Posts\n\n- [Plugin (post)](https://example.test/posts/plugin-post.html): Line one line two\n");
expectContains('llms.entries keeps the pages section', $hookLlms, "## Pages\n\n- [");
expect('llms.entries drops noindex', str_contains($hookLlms, 'Hidden post'), false);
expect('llms.entries drops entries without a url', str_contains($hookLlms, 'No url'), false);
$threwRefresh = false;
try {
    PluginApi::forPlugin(['id' => 'ro', 'version' => '1', 'capabilities' => ['site.read']], $installDir)->refreshSiteFiles();
} catch (PluginException $e) {
    $threwRefresh = true;
}
expect('refreshSiteFiles needs site.write', $threwRefresh, true);
PluginHooks::forget('search-entries-test');
PluginHooks::forget('llms-entries-test');
SiteFiles::save(['llms_enabled' => false], $sfPublisher);
$apiRefresh->refreshSiteFiles();
expect('search.entries listener removed', isset(array_column(json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'], null, 'u')['/posts/plugin-post.html']), false);
$hostApi->deletePage((int) $llmsHidden['id']);
(new Publisher())->publishPage((int) $home['id']);
expectContains('sitemap absolute with site url', file_get_contents($siteRoot . '/sitemap.xml') ?: '', '<loc>https://example.test/index.html</loc>');
expect('unchanged robots not rewritten', SiteFiles::writeTextFiles($sfPublisher)['robots.txt'], 'unchanged');

file_put_contents($siteRoot . '/robots.txt', "User-agent: *\nDisallow: /private/\n");
expect('foreign robots kept', str_starts_with(SiteFiles::writeTextFiles($sfPublisher)['robots.txt'], 'skipped'), true);
expect('foreign robots content kept', file_get_contents($siteRoot . '/robots.txt'), "User-agent: *\nDisallow: /private/\n");
SiteFiles::save(['robots_mode' => 'custom', 'robots_custom' => "User-agent: *\r\nDisallow: /secret/"], $sfPublisher);
expect('custom robots written', file_get_contents($siteRoot . '/robots.txt'), "User-agent: *\nDisallow: /secret/\n");
SiteFiles::save(['robots_mode' => 'generated'], $sfPublisher);
expect('generated replaces own custom file', str_starts_with(file_get_contents($siteRoot . '/robots.txt') ?: '', SiteFiles::MARKER), true);
SiteFiles::save(['robots_mode' => 'off'], $sfPublisher);
expect('off leaves robots alone', str_starts_with(file_get_contents($siteRoot . '/robots.txt') ?: '', SiteFiles::MARKER), true);
SiteFiles::save(['robots_mode' => 'generated', 'llms_enabled' => false], $sfPublisher);
expect('llms removed when disabled', is_file($siteRoot . '/llms.txt'), false);
expectRejected('bad site url rejected', $installDir, 'SiteFiles::save(["site_url" => "javascript:alert(1)"], new Publisher());', 'Site address');
expectRejected('bad robots mode rejected', $installDir, 'SiteFiles::save(["robots_mode" => "maybe"], new Publisher());', 'Unknown robots.txt mode');
expectRejected('home as 404 rejected', $installDir, 'SiteFiles::save(["not_found_page_id" => ' . (int) $home['id'] . '], new Publisher());', 'home page cannot');

$missing = PageRepository::create([
    'title' => 'Not found',
    'slug' => 'errors/missing',
    'template_id' => $home['template_id'],
]);
$missingId = (int) $missing['id'];
$sfReport = SiteFiles::save(['not_found_page_id' => $missingId], $sfPublisher);
expect('404 waits for publish', $sfReport['404.html'], 'publish the page to create 404.html');
expect('404 not written for draft', is_file($siteRoot . '/404.html'), false);
(new Publisher())->publishPage($missingId);
$notFoundHtml = file_get_contents($siteRoot . '/404.html') ?: '';
expect('404.html written on publish', $notFoundHtml !== '', true);
expectContains('404 base points at page folder', $notFoundHtml, '<base href="/errors/">');
expectContains('404 noindex', $notFoundHtml, '<meta name="robots" content="noindex">');
expect('404 page html still published', is_file($siteRoot . '/errors/missing.html'), true);
$sfSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expect('sitemap skips 404 page', str_contains($sfSitemap, 'errors/missing'), false);
expect('nav skips 404 page', in_array('Not found', array_column(NavRepository::build(PageRepository::get((int) $home['id'], false)), 'title'), true), false);
expect('base not doubled', substr_count(SiteFiles::notFoundHtml('x', '<html><head><base href="/y/"></head></html>'), '<base'), 1);
expect('404 cleared removes file', SiteFiles::save(['not_found_page_id' => 0], $sfPublisher)['404.html'], 'removed');
expect('404 file gone', is_file($siteRoot . '/404.html'), false);
expect('404 set again writes file', SiteFiles::save(['not_found_page_id' => $missingId], $sfPublisher)['404.html'], 'written');
$hostApi->archivePage($missingId);
expect('archiving 404 page removes 404.html', is_file($siteRoot . '/404.html'), false);
expect('archived 404 page not active', SiteFiles::notFoundPageId(), 0);
$hostApi->restorePage($missingId);
expect('restored 404 page active again', SiteFiles::notFoundPageId(), $missingId);
$hostApi->deletePage($missingId);
expect('deleted 404 page clears choice', SiteFiles::notFoundPageId(), 0);
SiteFiles::save(['site_url' => ''], $sfPublisher);

// Renamed pages: the old address redirects or is removed on the next publish
$renamed = PageRepository::create([
    'title' => 'Moving page',
    'slug' => 'old-name',
    'template_id' => $home['template_id'],
]);
$renamedId = (int) $renamed['id'];
expect('new page has no published slug', $renamed['published_slug'], null);
(new Publisher())->publishPage($renamedId);
expect('published slug recorded', PageRepository::get($renamedId, false)['published_slug'], 'old-name');
$afterRename = PageRepository::update($renamedId, ['slug' => 'new-name']);
expect('rename keeps old file until publish', is_file($siteRoot . '/old-name.html'), true);
expect('rename keeps published slug', $afterRename['published_slug'], 'old-name');
$movedPublish = (new Publisher())->publishPage($renamedId);
expect('renamed page written', is_file($siteRoot . '/new-name.html'), true);
expect('rename reports redirect', $movedPublish['moved'], ['from' => 'old-name.html', 'action' => 'redirect']);
$redirectHtml = file_get_contents($siteRoot . '/old-name.html') ?: '';
expectContains('redirect refreshes to new address', $redirectHtml, 'url=new-name.html');
expectContains('redirect is noindex', $redirectHtml, '<meta name="robots" content="noindex">');
expectContains('redirect has canonical', $redirectHtml, 'rel="canonical"');
expect('redirect is not the old page', str_contains($redirectHtml, 'site-main'), false);
expect('redirect recorded', Publisher::redirectSlugs($renamedId), ['old-name']);
expect('published slug follows rename', PageRepository::get($renamedId, false)['published_slug'], 'new-name');
$samePublish = (new Publisher())->publishPage($renamedId);
expect('unchanged slug reports nothing', $samePublish['moved'], null);

PageRepository::update($renamedId, ['slug' => 'newest-name']);
$deletePublish = (new Publisher())->publishPage($renamedId, null, Publisher::OLD_SLUG_DELETE);
expect('rename reports delete', $deletePublish['moved'], ['from' => 'new-name.html', 'action' => 'delete']);
expect('delete removes old file', is_file($siteRoot . '/new-name.html'), false);
expect('deleted old file backed up', count(glob(Config::dataDir() . '/backups/new-name.html/*.html') ?: []) >= 1, true);
expectContains('older redirect follows to newest address', file_get_contents($siteRoot . '/old-name.html') ?: '', 'url=newest-name.html');
expect('only old redirect kept', Publisher::redirectSlugs($renamedId), ['old-name']);
expect('unknown action means redirect', Publisher::oldSlugAction('nonsense'), Publisher::OLD_SLUG_REDIRECT);

$hostApi->archivePage($renamedId);
expect('archive removes renamed file', is_file($siteRoot . '/newest-name.html'), false);
expect('archive removes redirect file', is_file($siteRoot . '/old-name.html'), false);
expect('archive clears published slug', PageRepository::get($renamedId, false)['published_slug'], null);
expect('archive keeps redirect rows', Publisher::redirectSlugs($renamedId), ['old-name']);
$hostApi->restorePage($renamedId);
(new Publisher())->publishPage($renamedId);
expectContains('republish restores redirect', file_get_contents($siteRoot . '/old-name.html') ?: '', 'url=newest-name.html');

$claimer = PageRepository::create([
    'title' => 'Claims old address',
    'slug' => 'old-name',
    'template_id' => $home['template_id'],
]);
(new Publisher())->publishPage((int) $claimer['id']);
expectContains('new page takes over old address', file_get_contents($siteRoot . '/old-name.html') ?: '', 'Claims old address');
expect('taken redirect dropped', Publisher::redirectSlugs($renamedId), []);
(new Publisher())->publishAll(null);
expectContains('publish all leaves claimed address alone', file_get_contents($siteRoot . '/old-name.html') ?: '', 'Claims old address');

// Page A renamed in draft, page B publishes to A's old address before A republishes.
$swapA = PageRepository::create(['title' => 'Swap A', 'slug' => 'swap-a', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $swapA['id']);
PageRepository::update((int) $swapA['id'], ['slug' => 'swap-a2']);
$swapB = PageRepository::create(['title' => 'Swap B', 'slug' => 'swap-a', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $swapB['id']);
$swapResult = (new Publisher())->publishPage((int) $swapA['id']);
expect('taken old address reported', $swapResult['moved'], ['from' => 'swap-a.html', 'action' => 'taken']);
expectContains('taken old address keeps other page', file_get_contents($siteRoot . '/swap-a.html') ?: '', 'Swap B');

// Unpublishing a page renamed in draft removes the file it is live under, not the new slug.
$draftRename = PageRepository::create(['title' => 'Draft rename', 'slug' => 'live-here', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $draftRename['id']);
PageRepository::update((int) $draftRename['id'], ['slug' => 'not-yet']);
$hostApi->archivePage((int) $draftRename['id']);
expect('archive removes live file after draft rename', is_file($siteRoot . '/live-here.html'), false);

PageRepository::update($renamedId, ['slug' => 'final-name']);
(new Publisher())->publishPage($renamedId);
expect('redirect written before delete', is_file($siteRoot . '/newest-name.html'), true);
$hostApi->deletePage($renamedId);
expect('delete removes renamed page file', is_file($siteRoot . '/final-name.html'), false);
expect('delete removes redirect file', is_file($siteRoot . '/newest-name.html'), false);
expect('delete drops redirect rows', Publisher::redirectSlugs($renamedId), []);
foreach ([(int) $claimer['id'], (int) $swapA['id'], (int) $swapB['id'], (int) $draftRename['id']] as $cleanupId) {
    $hostApi->deletePage($cleanupId);
}

