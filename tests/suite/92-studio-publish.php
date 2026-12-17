<?php

declare(strict_types=1);

// Suite file (lines 6676-6917 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Page folders, recent pages, studio tree/dashboard/tour wiring
expect('folder name cleaned', PageRepository::normalizeFolder("  Blog / News\n2026 "), 'Blog News 2026');
expect('folder name capped', mb_strlen(PageRepository::normalizeFolder(str_repeat('é', 100))), 60);
$fPage = PageRepository::create(['title' => 'Folder page', 'slug' => 'folder-page']);
expect('new page has no folder', $fPage['folder'], '');
expect('setFolder counts pages', PageRepository::setFolder([(int) $fPage['id'], 999999], 'Docs'), 1);
expect('folder stored', PageRepository::get((int) $fPage['id'], false)['folder'], 'Docs');
$fSaved = PageRepository::update((int) $fPage['id'], ['title' => 'Folder page renamed']);
expect('saving without folder keeps it', $fSaved['folder'], 'Docs');
$fSaved = PageRepository::update((int) $fPage['id'], ['folder' => 'Help']);
expect('saving with folder moves it', $fSaved['folder'], 'Help');
PageRepository::setFolder([(int) $fPage['id']], '');
expect('empty folder clears it', PageRepository::get((int) $fPage['id'], false)['folder'], '');
$fRecent = PageRepository::recent(3);
expect('recent is limited', count($fRecent) <= 3, true);
expect('recent excludes archived', in_array((int) $archivedLink['id'], array_column($fRecent, 'id'), true), false);
$bulk = new ReflectionMethod(ApiPages::class, 'bulkPages');
$bulk->setAccessible(true);
$bUser = ['id' => 1, 'role' => 'admin'];
$b1 = PageRepository::create(['title' => 'Bulk one', 'slug' => 'bulk-one']);
$b2 = PageRepository::create(['title' => 'Bulk two', 'slug' => 'bulk-two']);
$ids = [(int) $b1['id'], (int) $b2['id']];
$moved = $bulk->invoke(null, ['action' => 'move', 'ids' => $ids, 'folder' => 'Batch'], $bUser);
expect('bulk move', [$moved['done'], PageRepository::get($ids[1], false)['folder']], [$ids, 'Batch']);
$archived = $bulk->invoke(null, ['action' => 'archive', 'ids' => $ids], $bUser);
expect('bulk archive', [$archived['done'], $archived['skipped']], [$ids, []]);
$again = $bulk->invoke(null, ['action' => 'archive', 'ids' => $ids], $bUser);
expect('bulk archive skips archived', array_column($again['skipped'], 'reason'), ['Already archived', 'Already archived']);
$restored = $bulk->invoke(null, ['action' => 'restore', 'ids' => $ids], $bUser);
expect('bulk restore', $restored['done'], $ids);
$home = (int) Database::pdo()->query("SELECT id FROM pages WHERE slug = 'index'")->fetchColumn();
if ($home) {
    $homeTry = $bulk->invoke(null, ['action' => 'archive', 'ids' => [$home]], $bUser);
    expect('bulk archive keeps home', array_column($homeTry['skipped'], 'reason'), ['The home page cannot be archived']);
}
$dash = new ReflectionMethod(ApiPages::class, 'dashboard');
$dash->setAccessible(true);
$dashData = $dash->invoke(null, $bUser);
expect('dashboard keys', array_keys($dashData), ['counts', 'extra_counts', 'recent', 'reviews', 'review_mode', 'drafts', 'privacy']);
expect('dashboard recent has rows', count($dashData['recent']) > 0, true);
// source-check: guards front-end/markup text that has no PHP behaviour to call
$pagesJs = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/pages-list.js');
expectContains('pages list bulk endpoint', $pagesJs, "api('api/pages/bulk'");
$adminView = (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php');
foreach (['workspace-dashboard', 'workspace-all-pages', 'pages-bulk-publish'] as $needle) {
    expectContains("admin view has {$needle}", $adminView, $needle);
}

// Security review: sanitizer, scopes, repo names, forms abuse, marketplace pin, search cache
$san = new Sanitizer();
$dirty = $san->clean('<a href="javascript:alert(1)">a</a><a href=" jav&#x09;ascript:alert(2)">b</a><a href="jav&#x61;script:3">c</a>'
    . '<img src="data:text/html,x"><a href="https://ok.test/x" target="_blank">d</a><a href="/rel#top">e</a><a href="mailto:a@b.test">f</a>');
expect('sanitizer drops javascript: href', str_contains($dirty, 'javascript'), false);
expect('sanitizer drops obfuscated javascript: href', str_contains(strtolower($dirty), 'script:'), false);
expect('sanitizer drops data: src', str_contains($dirty, 'data:'), false);
expectContains('sanitizer keeps https href', $dirty, 'href="https://ok.test/x"');
expectContains('sanitizer keeps relative href', $dirty, 'href="/rel#top"');
expectContains('sanitizer keeps mailto', $dirty, 'href="mailto:a@b.test"');
expectContains('sanitizer adds noopener to _blank', $dirty, 'rel="noopener noreferrer"');
expect('sanitizer drops url() style', str_contains($san->clean('<p style="background:url(//e.test/x)">x</p>'), 'style'), false);
expect('sanitizer drops escaped url() style', str_contains($san->clean('<p style="background:u\\rl(x)">x</p>'), 'style'), false);
expect('sanitizer drops fixed overlay style', str_contains($san->clean('<div style="position: fixed;top:0">x</div>'), 'style'), false);
expectContains('sanitizer keeps plain style', $san->clean('<p style="color:red">x</p>'), 'style="color:red"');
expect('safeUrl javascript', Sanitizer::safeUrl('JaVa' . "\t" . 'Script:alert(1)'), false);
expect('safeUrl https', Sanitizer::safeUrl('https://example.com'), true);
expect('safeUrl relative', Sanitizer::safeUrl('about.html'), true);
expect('safeUrl data image only for images', [Sanitizer::safeUrl('data:image/png;base64,AA'), Sanitizer::safeUrl('data:image/png;base64,AA', true)], [false, true]);
expect('safeUrl data html never', Sanitizer::safeUrl('data:text/html;base64,AA', true), false);

foreach (['/api/backup', '/api/backup/download', '/api/settings', '/api/schedule', '/api/activity'] as $guarded) {
    expect("scope: GET {$guarded} needs admin", ApiTokens::requiredScope('GET', $guarded), 'admin');
}
expect('scope: POST settings needs admin', ApiTokens::requiredScope('POST', '/api/settings'), 'admin');
expect('scope: pages stay read', ApiTokens::requiredScope('GET', '/api/pages'), 'read');

foreach (['../..', 'owner/..', './x', 'a/b/c', 'owner'] as $badRepo) {
    expect("repo name rejected: {$badRepo}", GitHubUpdater::validRepo($badRepo), false);
}
expect('repo name accepted', GitHubUpdater::validRepo('Gaspware-dev/sneeze.v2'), true);

$formIp = 100;
$bigField = Forms::submit(['message' => str_repeat('x', 5000), 'b' => str_repeat('q', 5000), 'c' => str_repeat('q', 5000), 'd' => str_repeat('q', 5000), 'e' => str_repeat('q', 5000), '_elapsed' => '9000'], '10.9.0.' . $formIp++);
expect('forms: oversized submission refused', $bigField['status'], 413);
Database::pdo()->exec("DELETE FROM form_submissions");
for ($n = 0; $n < Forms::GLOBAL_RATE_LIMIT; $n++) {
    Forms::submit(['message' => 'hi ' . $n, '_elapsed' => '9000'], '10.8.' . intdiv($n, 200) . '.' . ($n % 200));
}
$flood = Forms::submit(['message' => 'one more', '_elapsed' => '9000'], '10.7.7.7');
expect('forms: global rate limit', $flood['status'], 429);
Database::pdo()->exec("DELETE FROM form_submissions");

$memoPages = PageRepository::withActiveMemo(static fn () => [PageRepository::active(), PageRepository::active()]);
expect('active memo gives one snapshot', $memoPages[0] === $memoPages[1] && count($memoPages[0]) > 0, true);
$memoCreated = PageRepository::create(['title' => 'Memo probe', 'slug' => 'memo-probe', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
expect('active memo cleared after use', in_array((int) (is_array($memoCreated) ? $memoCreated['id'] : $memoCreated), array_map(static fn ($p) => (int) $p['id'], PageRepository::active()), true), true);

$pin = hash('sha256', 'pinned zip');
GitHubUpdater::$fetcher = static function (string $url, ?string $saveTo) use ($pin): string {
    return json_encode(['plugins' => [
        ['id' => 'pinned', 'repo' => 'acme/pinned', 'versions' => ['v1.2.0' => strtoupper($pin), '1.3.0' => 'nope']],
        ['id' => 'loose', 'repo' => 'acme/loose', 'sha256' => 'nope'],
        ['id' => 'legacy', 'repo' => 'acme/legacy', 'version' => '2.0.0', 'sha256' => $pin],
    ]]);
};
$pinRows = PluginMarketplace::registry();
GitHubUpdater::$fetcher = null;
expect('registry keeps a valid pin per version', $pinRows[0]['versions'] ?? null, ['1.2.0' => $pin]);
expect('registry ignores a malformed pin', $pinRows[1]['versions'] ?? null, []);
expect('registry reads a legacy version+sha256 pin', $pinRows[2]['versions'] ?? null, ['2.0.0' => $pin]);

// Marketplace metadata: homepage and logo fields are validated.
expect('homepage accepts https', PluginMarketplace::cleanHomepage('https://example.com/x'), 'https://example.com/x');
expect('homepage rejects http', PluginMarketplace::cleanHomepage('http://example.com'), '');
expect('homepage rejects javascript', PluginMarketplace::cleanHomepage('javascript:alert(1)'), '');
expect('homepage rejects credentials', PluginMarketplace::cleanHomepage('https://a:b@example.com'), '');
expect('logo path accepts relative png', PluginMarketplace::cleanLogoPath('assets/logo.png'), 'assets/logo.png');
expect('logo path rejects traversal', PluginMarketplace::cleanLogoPath('../x.png'), '');
expect('logo path rejects svg', PluginMarketplace::cleanLogoPath('logo.svg'), '');
expect('logo path rejects absolute', PluginMarketplace::cleanLogoPath('/logo.png'), '');
GitHubUpdater::$fetcher = static fn (string $url, ?string $saveTo): string => json_encode(['plugins' => [
    ['id' => 'pretty', 'repo' => 'acme/pretty', 'homepage' => 'https://acme.test', 'logo' => 'l.png', 'description' => '<b>x</b>'],
    ['id' => 'plain', 'repo' => 'acme/plain'],
    ['id' => 'rich', 'repo' => 'acme/rich', 'author' => 'A <b>B</b>', 'license' => 'MIT', 'tags' => ['SEO', 'bad!', 'seo', 'forms'],
     'featured' => true, 'verified' => 'yes', 'min_sneeze' => '99.0.0', 'min_api' => 3, 'screenshots' => ['a.png', '../b.png', 'c.svg']],
]]);
$metaRows = PluginMarketplace::registry();
GitHubUpdater::$fetcher = null;
expect('registry keeps homepage and logo', [$metaRows[0]['homepage'], $metaRows[0]['logo']], ['https://acme.test', 'l.png']);
expect('registry cleans author, tags, flags', [$metaRows[2]['author'], $metaRows[2]['tags'], $metaRows[2]['featured'], $metaRows[2]['verified']], ['A bB/b', ['seo', 'forms'], true, false]);
expect('registry keeps min versions and good screenshots', [$metaRows[2]['min_sneeze'], $metaRows[2]['min_api'], $metaRows[2]['screenshots']], ['99.0.0', 3, ['a.png']]);
expect('old registry entries stay valid', [$metaRows[1]['homepage'], $metaRows[1]['logo']], ['', '']);

SiteSearch::entries();
$searchCache = Config::dataDir() . '/search-text-cache.json';
expect('search text cache written', is_file($searchCache), true);
$cacheBefore = (string) file_get_contents($searchCache);
$firstEntries = SiteSearch::entries();
expect('search cache stable between runs', (string) file_get_contents($searchCache), $cacheBefore);
file_put_contents($searchCache, 'not json');
expect('search cache survives corruption', SiteSearch::entries(), $firstEntries);

// Incremental publish, preflight and shared preview links (batch E).
$ixNames = Database::pdo()->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN);
expect('page_blocks has an index on page_id', in_array('idx_page_blocks_page', $ixNames, true), true);
expect('page_revisions has an index on page_id', in_array('idx_page_revisions_page', $ixNames, true), true);

$incPublisher = new Publisher();
$incFirst = $incPublisher->publishAll(null, true);
$incPages = count($incFirst['pages']);
expect('full publish builds every page', $incFirst['built'], $incPages);
$incSecond = $incPublisher->publishAll(null);
expect('second publish skips unchanged pages', $incSecond['skipped'], $incPages);
expect('skipped pages report their path', is_string($incSecond['pages'][0]['path']), true);
$revCount = static fn (): int => (int) Database::pdo()->query('SELECT COUNT(*) FROM page_revisions')->fetchColumn();
$revsBefore = $revCount();
$incPublisher->publishAll(null);
expect('skipped pages add no revisions', $revCount(), $revsBefore);

$incPage = PageRepository::create(['title' => 'Incremental one', 'slug' => 'inc-one', 'template_id' => (int) $home['template_id']]);
$incThird = $incPublisher->publishAll(null);
expect('a new page rebuilds the pages that list it', $incThird['built'] >= 1, true);
expect('then the site settles', $incPublisher->publishAll(null)['built'], 0);
$incHeading = (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'heading'")->fetchColumn();
PageRepository::update((int) $incPage['id'], ['blocks' => [['block_type_id' => $incHeading, 'data' => ['text' => 'Incremental one edited']]]]);
$incFourth = $incPublisher->publishAll(null);
expect('a block edit rebuilds only its page', $incFourth['built'], 1);
expectContains('edit reaches the file', file_get_contents($siteRoot . '/inc-one.html') ?: '', 'Incremental one edited');
unlink($siteRoot . '/inc-one.html');
$incFifth = $incPublisher->publishAll(null);
expect('a missing output file is rebuilt', $incFifth['built'], 1);
expect('the file is back', is_file($siteRoot . '/inc-one.html'), true);
file_put_contents($siteRoot . '/inc-one.html', 'edited by hand');
expect('a hand-edited output file is rebuilt', $incPublisher->publishAll(null)['built'], 1);
$incSteps = $incPublisher->planAll();
$incBatch = $incPublisher->publishBatch(array_slice($incSteps, 0, 2), null);
expect('batch publish skips unchanged pages', count(array_filter($incBatch, static fn (array $r): bool => !empty($r['skipped']))), 2);
expect('finishAll closes the run', $incPublisher->finishAll(null, $incSteps, $incBatch)['ok'], true);
Database::pdo()->exec("UPDATE stylesheets SET updated_at = datetime('now', '+1 second')");
$cssRow = Database::pdo()->query('SELECT id FROM stylesheets LIMIT 1')->fetchColumn();
if ($cssRow !== false) {
    Database::pdo()->prepare('UPDATE stylesheets SET css = css || ? WHERE id = ?')->execute(["\n/* changed */", $cssRow]);
    expect('a shared change rebuilds every page', $incPublisher->publishAll(null)['skipped'], 0);
}
expect('single page publish still compiles', ($incPublisher->publishPage((int) $incPage['id']))['ok'], true);
expect('publish-all steps need the publish scope', ApiTokens::requiredScope('POST', '/api/publish-all/batch'), 'publish');

$pre = (new PublishPreflight())->run();
expect('preflight reports page count', $pre['pages'] > 0, true);
expect('preflight finds missing SEO fields', isset($pre['groups']['seo']), true);
expect('preflight flags a page that was never published', array_key_exists('new_pages', $pre['counts']), true);
expect('seo gaps skip noindex pages', PublishPreflight::seoGaps(['noindex' => true, 'seo_title' => '']), []);
expect('seo gaps list a bare page', count(PublishPreflight::seoGaps(['seo_title' => '', 'seo_description' => '', 'og_image' => '', 'page_kind' => ''])), 3);

// Privacy check in the page ready checker.
expect('preflight lists the privacy group count', array_key_exists('privacy', $pre['counts']), true);
expect('preflight names its jurisdictions', count($pre['regimes']) >= 1, true);
expect('language picks Norway', PrivacyChecker::fromLanguage('nb'), 'no');
expect('language picks UK', PrivacyChecker::fromLanguage('en-GB'), 'uk');
expect('language picks US', PrivacyChecker::fromLanguage('en-us'), 'us');
expect('plain English falls back to EU', PrivacyChecker::fromLanguage('en'), 'eu');
$pcSite = ['privacy_page' => false, 'controller' => false];
$pcHtml = '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter"><script async src="https://www.googletagmanager.com/gtag/js?id=G-1"></script></head><body>'
    . '<iframe src="https://www.youtube.com/embed/abc"></iframe><div data-sz-map="https://www.openstreetmap.org/export/embed.html"></div>'
    . '<form><input type="email" name="email"></form><script>localStorage.setItem("mykey","1");localStorage.getItem("sz-theme")</script></body></html>';
$pcFacts = PrivacyChecker::scan($pcHtml);
expect('scan finds an analytics host', isset($pcFacts['trackers']['Google Tag Manager']), true);
expect('scan finds external fonts', isset($pcFacts['fonts']['Google Fonts']), true);
expect('scan finds an auto-loading iframe', isset($pcFacts['auto_embeds']['YouTube']), true);
expect('scan finds the click-to-load map', isset($pcFacts['click_embeds']['OpenStreetMap']), true);
expect('scan finds a personal-data form', $pcFacts['forms'], true);
expect('scan separates custom storage from core', array_keys($pcFacts['custom_storage']), ['mykey']);
$pcNo = PrivacyChecker::evaluate($pcFacts, ['no'], $pcSite);
$pcText = json_encode($pcNo);
expect('Norway cites ekomloven', str_contains((string) $pcText, 'ekomloven'), true);
expect('missing banner is reported', str_contains((string) $pcText, 'consent banner'), true);
expect('missing notice is reported', str_contains((string) $pcText, 'privacy notice'), true);
expect('missing controller details are reported', str_contains((string) $pcText, 'controller details'), true);
$pcFacts['banner'] = true;
$pcDone = PrivacyChecker::evaluate($pcFacts, ['eu'], ['privacy_page' => true, 'controller' => true]);
expect('banner, notice and controller silence the findings', $pcDone['actions'], []);
expect('theme switch is noted as exempt', count($pcDone['notes']) >= 1, true);
$pcUs = json_encode(PrivacyChecker::evaluate(PrivacyChecker::scan($pcHtml), ['us'], $pcSite));
expect('US asks for notice and opt-out, not a banner', str_contains((string) $pcUs, 'Do Not Sell') && !str_contains((string) $pcUs, 'consent banner'), true);
$pcClean = PrivacyChecker::evaluate(PrivacyChecker::scan('<html><body><p>Hello</p></body></html>'), ['eu'], $pcSite);
expect('plain page needs nothing', $pcClean['actions'], []);
$pcGated = PrivacyChecker::scan('<html><body><script type="text/plain" data-sneeze-consent src="https://www.googletagmanager.com/gtag/js"></script></body></html>');
expect('consent-gated scripts are not counted as running', $pcGated['trackers'], []);
expect('gated scripts without a banner are flagged', count(PrivacyChecker::evaluate($pcGated, ['eu'], $pcSite)['actions']), 1);
PluginHooks::listen(PluginHooks::PRIVACY_DISCLOSURES, static fn (array $v): array => array_merge($v, [['label' => 'Chat widget', 'category' => 'marketing'], ['label' => ''], 'junk']), 10, 'privacy-test', 'filter');
$pcPlugin = PrivacyChecker::disclosures(['id' => 1, 'slug' => 'x', 'page_kind' => ''], ['eu']);
expect('plugin disclosures are cleaned', count($pcPlugin), 1);
expect('plugin marketing defaults to consent', $pcPlugin[0]['consent'], true);
expect('privacy_site is off by default', OnePage::defaults()['privacy_site'], false);
expect('privacy_site normalizes to a bool', OnePage::normalize(['privacy_site' => '1'])['privacy_site'], true);
$pcInjected = SiteExtras::apply('<html><body><p>x</p></body></html>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false, ['privacy_site' => true]);
expect('site-wide banner is injected when on', str_contains($pcInjected[0], 'data-consent-key'), true);
expect('site-wide banner brings its script', str_contains($pcInjected[1]['jsFoot'], 'sneeze-consent'), true);
expect('banner is counted as present by the checker', PrivacyChecker::scan($pcInjected[0])['banner'], true);
$pcOff = SiteExtras::apply('<html><body><p>x</p></body></html>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false, ['privacy_site' => false]);
expect('no banner when off', str_contains($pcOff[0], 'data-consent-key'), false);
PluginHooks::listen(PluginHooks::PREFLIGHT_DOCUMENTS, static fn (array $v): array => array_merge($v, [['title' => 'Posts', 'slug' => 'posts', 'html' => '<html lang="en"><body><iframe src="https://www.youtube.com/embed/x"></iframe><a href="https://example.com/">x</a></body></html>'], ['html' => '']]), 10, 'privacy-test', 'filter');
PluginHooks::listen(PluginHooks::PREFLIGHT_FINDINGS, static fn (array $v): array => array_merge($v, [['group' => 'seo', 'title' => 'Posts', 'slug' => 'posts', 'detail' => 'No feed'], ['detail' => '']]), 10, 'privacy-test', 'filter');
$pcPre = (new PublishPreflight())->run();
expect('plugin documents get the privacy check', in_array('posts', array_column($pcPre['groups']['privacy']['items'] ?? [], 'slug'), true), true);
expect('plugin findings join the list', in_array('No feed', array_column($pcPre['groups']['seo']['items'] ?? [], 'detail'), true), true);
expect('plugin document title is kept', in_array('Posts', array_column($pcPre['groups']['privacy']['items'] ?? [], 'title'), true), true);
expect('plugin disclosure becomes a finding', count(PrivacyChecker::evaluate(PrivacyChecker::scan(''), ['eu'], $pcSite, $pcPlugin)['actions']), 1);

$shareLink = SharedPreviews::create((int) $incPage['id'], 3600, 'For the client');
expectContains('share link points at the shared preview route', $shareLink['url'], 'api/shared-preview/' . $incPage['id'] . '?sig=');
$shareSig = substr($shareLink['url'], strpos($shareLink['url'], 'sig=') + 4);
expect('share link is live', SignedLinks::valid('core', SharedPreviews::path((int) $incPage['id']), $shareSig), true);
expect('share link is not valid for another page', SignedLinks::valid('core', SharedPreviews::path((int) $home['id']), $shareSig), false);
$shareHtml = (new Compiler())->compileView((int) $incPage['id']);
expect('shared view has no editing chrome', str_contains($shareHtml, 'data-sneeze-block') || str_contains($shareHtml, 'sneeze-dropzone'), false);
$shareWithImg = SharedPreviews::withFileLinks('<head></head><img src="http://x/studio/api/media/file/7">', (int) $incPage['id'], $shareSig);
expectContains('shared view signs library images', $shareWithImg, 'api/media/file/7?sh=' . $shareSig . '~' . $incPage['id'] . '~');
expectContains('shared view is not indexed', $shareWithImg, 'noindex');
$proofParts = explode('~', substr($shareWithImg, strpos($shareWithImg, '?sh=') + 4));
$proofOk = SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:7');
expect('image proof matches the page link', $proofOk === explode('"', $proofParts[2])[0], true);
expect('image proof does not carry to another file', SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:8') === $proofOk, false);
expect('listing shows the link', count(SharedPreviews::list((int) $incPage['id'])), 1);
expect('revoking works', SharedPreviews::revoke($shareLink['id']), true);
expect('revoked link is dead', SignedLinks::valid('core', SharedPreviews::path((int) $incPage['id']), $shareSig), false);
expect('revoked link has no proof', SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:7'), null);

