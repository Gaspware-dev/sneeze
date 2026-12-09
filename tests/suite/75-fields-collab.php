<?php

declare(strict_types=1);

// Suite file (lines 5129-5479 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Page fields (Tissue)
$metaPage = PageRepository::create(['title' => 'Meta page', 'slug' => 'meta-page', 'template_id' => (int) $home['template_id']]);
$metaId = (int) $metaPage['id'];
$sparkApi->pageField(['key' => 'author', 'label' => 'Author']);
$sparkApi->pageField(['key' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => ['a', 'b']]);
$sparkApi->pageField(['key' => 'featured', 'label' => 'Featured', 'type' => 'checkbox']);
expect('contributions list page fields', array_column($sparkApi->contributions()['page_fields'], 'key'), ['author', 'level', 'featured']);
try {
    $sparkApi->pageField(['key' => 'Bad Key', 'label' => 'x']);
    expect('page field rejects bad key', false, true);
} catch (PluginException $e) {
    expect('page field rejects bad key', true, true);
}
$metaSaved = PageRepository::update($metaId, ['meta' => ['spark' => ['author' => 'Ada', 'level' => 'zzz', 'featured' => true, 'undeclared' => 'x'], 'other' => ['author' => 'no']]]);
expect('page meta saved from studio', $metaSaved['meta']['spark']['author'] ?? null, 'Ada');
expect('page meta select rejects unknown option', isset($metaSaved['meta']['spark']['level']), false);
expect('page meta checkbox saved', $metaSaved['meta']['spark']['featured'] ?? null, true);
expect('page meta ignores undeclared key', isset($metaSaved['meta']['spark']['undeclared']), false);
expect('page meta ignores other plugin', isset($metaSaved['meta']['other']), false);
expect('pageMeta reads own values', $sparkApi->pageMeta($metaId), ['author' => 'Ada', 'featured' => true]);
$sparkApi->setPageMeta($metaId, 'rank', 5);
expect('setPageMeta writes any key', $sparkApi->pageMeta($metaId)['rank'], 5);
expect('pages() carries meta', array_column($sparkApi->pages(), 'meta', 'id')[$metaId]['author'], 'Ada');
$sparkApi->setPageMeta($metaId, 'rank', null);
expect('setPageMeta null deletes', isset($sparkApi->pageMeta($metaId)['rank']), false);
PageRepository::update($metaId, ['title' => 'Meta page 2']);
expect('page meta survives update without meta', $sparkApi->pageMeta($metaId)['author'], 'Ada');
expectContains('page meta reaches templates', json_encode((new ReflectionMethod(CompileSource::class, 'siteContext'))->invoke(new CompileSource(new CompileContext()), PageRepository::get($metaId)))   ?: '', '"author":"Ada"');
try {
    $sparkApi->fieldAction(['id' => 'improve', 'label' => 'Improve', 'types' => ['text', 'textarea']]);
    expect('fieldAction registers', $sparkApi->contributions()['field_actions'][0]['types'], ['text', 'textarea']);
} catch (PluginException $e) {
    expect('fieldAction registers', $e->getMessage(), '');
}
PageRepository::delete($metaId);
expect('page meta removed with page', (int) Database::pdo()->query('SELECT COUNT(*) FROM page_meta WHERE page_id = ' . $metaId)->fetchColumn(), 0);
PageMeta::reset();

// block.data (Tissue dynamic blocks)
$dynType = BlockTypeRepository::save([
    'name' => 'Dyn',
    'slug' => 'dyn-block',
    'schema' => ['fields' => [['name' => 'text', 'type' => 'text']]],
    'html' => '<p class="dyn">{{text}} / {{extra}}</p>',
]);
$dynPage = PageRepository::create(['title' => 'Dyn page', 'slug' => 'dyn-page', 'template_id' => (int) $home['template_id']]);
PageRepository::update((int) $dynPage['id'], ['blocks' => [
    ['block_type_id' => (int) $dynType['id'], 'slot' => 'content', 'data' => ['text' => 'hello'], 'children' => []],
]]);
$dynSeen = [];
PluginHooks::listen(PluginHooks::BLOCK_DATA, static function (array $data, array $context) use (&$dynSeen): array {
    if (($context['block']['slug'] ?? '') === 'dyn-block') {
        $dynSeen = $context;
        $data['extra'] = 'computed for ' . ($context['page']['slug'] ?? '?');
    }
    return $data;
}, 10, 'block-data-test', 'filter');
$dynHtml = (new Compiler())->compilePage((int) $dynPage['id'], false);
expectContains('block.data adds keys for the template', $dynHtml, 'hello / computed for dyn-page');
expect('block.data context has block slug', $dynSeen['block']['slug'] ?? null, 'dyn-block');
expect('block.data context has preview flag', $dynSeen['preview'] ?? null, false);
PluginHooks::forget('block-data-test');
expect('block.data listener removed', str_contains((new Compiler())->compilePage((int) $dynPage['id'], false), 'computed for'), false);
expect('block.data in hook catalog', in_array('block.data', array_column(PluginHooks::catalog(), 'name'), true), true);
PageRepository::delete((int) $dynPage['id']);
BlockTypeRepository::delete((int) $dynType['id']);


// Collaboration: comments, review before publishing, presence
$collabPage = PageRepository::create(['title' => 'Collab page', 'template_id' => $reviewTemplate]);
$collabId = (int) $collabPage['id'];
$collabBlocks = PageRepository::saveTree($collabId, [['block_type_id' => $typeId, 'data' => [], 'children' => []]]);
$collabBlock = (int) $collabBlocks[0]['id'];
$adminId = (int) $pwAdmin['id'];
$editorId = (int) $pwEditor['id'];
$commentEvents = [];
PluginHooks::listen(PluginHooks::COMMENT_CREATED, static function (array $context) use (&$commentEvents): void {
    $commentEvents[] = $context;
}, 10, 'collab-test', 'action');
$pageNote = Collaboration::addComment($collabId, $editorId, '  Check the headline  ');
expect('comment body is trimmed', $pageNote['body'], 'Check the headline');
expect('page comment has no block', $pageNote['block_id'], null);
$blockNote = Collaboration::addComment($collabId, $adminId, 'Wrong image', $collabBlock);
expect('block comment keeps block', $blockNote['block_id'], $collabBlock);
expect('block comment labelled with block type', $blockNote['block_label'] !== '', true);
expect('block comment knows its block exists', $blockNote['block_exists'], true);
$reply = Collaboration::addComment($collabId, $editorId, 'Fixed', null, $blockNote['id']);
$reply2 = Collaboration::addComment($collabId, $adminId, 'Thanks', null, $reply['id']);
expect('reply inherits block', $reply['block_id'], $collabBlock);
expect('reply to a reply stays one level deep', $reply2['parent_id'], $blockNote['id']);
expect('comment.created fired for each', count($commentEvents), 4);
$threads = Collaboration::comments($collabId);
expect('two threads', count($threads), 2);
expect('replies nest under thread', count($threads[1]['replies']), 2);
expect('open count counts threads', Collaboration::openCount($collabId), 2);
Collaboration::resolveComment($blockNote['id'], $adminId, true);
expect('resolved thread leaves open count', Collaboration::openCount($collabId), 1);
expect('open-only listing hides resolved', count(Collaboration::comments($collabId, false)), 1);
Collaboration::resolveComment($blockNote['id'], $adminId, false);
expect('reopened thread counts again', Collaboration::openCount($collabId), 2);
expectRejected('empty comment refused', $installDir, 'Collaboration::addComment(' . $collabId . ', 1, "   ");', 'Write a comment');
expectRejected('comment on foreign block refused', $installDir, 'Collaboration::addComment(' . $collabId . ', 1, "x", 99999);', 'not on this page');
expectRejected('only the author edits', $installDir, 'Collaboration::editComment(' . $pageNote['id'] . ', ["id" => 999, "role" => "admin"], "x");', 'Only the author');
expect('author edits', Collaboration::editComment($pageNote['id'], ['id' => $editorId, 'role' => 'editor'], 'Check the title')['body'], 'Check the title');
PageRepository::saveTree($collabId, []);
expect('comment outlives its removed block', Collaboration::comments($collabId)[1]['block_exists'], false);
$apiComments = PluginApi::forPlugin(['id' => 'collabread', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
expect('plugin api reads comments', count($apiComments->comments($collabId)), 2);

// Review gate
Config::set('review_mode', 'off');
Collaboration::assertCanPublish($collabId, $editorId);
expect('review off lets editors publish', true, true);
Config::set('review_mode', 'editors');
$gateError = static function (callable $fn): string {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
};
expectContains('editor blocked before review', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'approval');
Collaboration::assertCanPublish($collabId, $adminId);
expect('admin publishes without review', true, true);
$requested = Collaboration::requestReview($collabId, $editorId, 'Ready?');
expect('request is open', $requested['state'], 'requested');
expectContains('request alone does not unlock', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'approval');
expect('editor cannot publish yet', Collaboration::reviewStatus($collabId, ['id' => $editorId, 'role' => 'editor'])['can_publish'], false);
expect('admin sees pending queue', array_column(Collaboration::pendingReviews(), 'page_id'), [$collabId]);
$sentBack = Collaboration::decide($collabId, $adminId, false, 'Fix the title');
expect('sent back', $sentBack['state'], 'changes_requested');
expect('queue empty after decision', Collaboration::pendingReviews(), []);
Collaboration::requestReview($collabId, $editorId);
$approved = Collaboration::decide($collabId, $adminId, true);
expect('approved', $approved['state'], 'approved');
Collaboration::assertCanPublish($collabId, $editorId);
expect('approval unlocks the editor', Collaboration::reviewStatus($collabId, ['id' => $editorId, 'role' => 'editor'])['can_publish'], true);
Collaboration::assertApproved($collabId);
PageRepository::update($collabId, ['title' => 'Collab page changed']);
expectContains('edit after approval needs a new review', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'changed after');
expectContains('scheduler waits for approval', $gateError(static fn () => Collaboration::assertApproved($collabId)), 'changed after');
Collaboration::decide($collabId, $adminId, true);
Collaboration::assertCanPublish($collabId, $editorId);
expect('admin can approve a draft nobody asked about', true, true);
expect('plugin api reads review', $apiComments->review($collabId)['approved'], true);
Collaboration::requestReview($collabId, $editorId);
Collaboration::cancelReview($collabId, ['id' => $editorId, 'role' => 'editor']);
expect('withdrawn request leaves queue', Collaboration::pendingReviews(), []);
Config::set('review_mode', 'off');

// Presence
$beatA = Collaboration::heartbeat($collabId, $editorId);
expect('alone on the page', $beatA['editors'], []);
$beatB = Collaboration::heartbeat($collabId, $adminId);
expect('second user sees the first', array_column($beatB['editors'], 'username'), ['pw-editor']);
expect('first user sees the second', array_column(Collaboration::editors($collabId, $editorId), 'username'), ['pw-admin']);
Database::pdo()->prepare('UPDATE page_presence SET last_seen = ? WHERE user_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 120), $editorId]);
expect('stale presence expires', Collaboration::editors($collabId, $adminId), []);
Collaboration::leave($collabId, $adminId);
expect('leaving removes presence', Collaboration::editors($collabId, $editorId), []);
expect('plugin hook catalog lists collaboration hooks', array_intersect(['comment.created', 'comment.resolved', 'review.requested', 'review.decided'], PluginHooks::names()), ['comment.created', 'comment.resolved', 'review.requested', 'review.decided']);
// Notification center
$adminUser = ['id' => $adminId, 'role' => 'admin'];
$editorUser = ['id' => $editorId, 'role' => 'editor'];
$titles = static fn (array $list): array => array_column($list['notifications'], 'title');
$adminList = Notifications::forUser($adminUser, 100);
$editorList = Notifications::forUser($editorUser, 100);
expect('comment notifies the other person, not the author', in_array('pw-editor commented on Collab page', $titles($adminList), true), true);
expect('author is not told about their own comment', in_array('pw-editor commented on Collab page', $titles($editorList), true), false);
expect('replies notify the thread', in_array('pw-editor replied on Collab page (' . $blockNote['block_label'] . ')', $titles($editorList), true) || in_array('pw-admin replied on Collab page (' . $blockNote['block_label'] . ')', $titles($editorList), true) || in_array('pw-admin replied on Collab page', $titles($editorList), true), true);
expect('review request goes to admins', in_array('pw-editor asked for a review of Collab page', $titles($adminList), true), true);
expect('review decision goes to the requester', count(array_filter($titles($editorList), static fn (string $t): bool => $t === 'Collab page was approved' || str_starts_with($t, 'Changes requested on Collab page'))) > 0, true);
expect('comment notification links to the page', array_values(array_filter($adminList['notifications'], static fn (array $n): bool => $n['kind'] === 'comment'))[0]['link'], 'pages/collab-page');
expect('everything starts unread', [$adminList['unread'] > 0, $adminList['notifications'][0]['read']], [true, false]);

$noteId = Notifications::add('Test notice', ['body' => 'Hello', 'link' => 'settings/activity', 'dedupe_key' => 'test-notice']);
expect('notice added', is_int($noteId), true);
expect('dedupe_key skips an equal notice', Notifications::add('Test notice', ['dedupe_key' => 'test-notice']), null);
$unreadBefore = Notifications::unreadCount($editorUser);
Notifications::markRead($editorUser, [$noteId]);
expect('markRead lowers the unread count for that user only', [Notifications::unreadCount($editorUser), Notifications::unreadCount($adminUser) > 0], [$unreadBefore - 1, true]);
Notifications::dismiss($editorUser, [$noteId]);
expect('dismissed notice leaves the list', in_array('Test notice', $titles(Notifications::forUser($editorUser, 100)), true), false);
expect('dismissing is per user', in_array('Test notice', $titles(Notifications::forUser($adminUser, 100)), true), true);
$adminOnly = Notifications::add('Admins only', ['audience' => 'admins']);
$oneUser = Notifications::add('For the admin', ['audience' => 'user', 'user_id' => $adminId]);
expect('admin audience hidden from editors', in_array('Admins only', $titles(Notifications::forUser($editorUser, 100)), true), false);
expect('user audience reaches only that user', [
    in_array('For the admin', $titles(Notifications::forUser($adminUser, 100)), true),
    in_array('For the admin', $titles(Notifications::forUser($editorUser, 100)), true),
], [true, false]);
expect('unread filter', array_unique(array_column(Notifications::forUser($adminUser, 100, true)['notifications'], 'read')), [false]);
$page1 = Notifications::forUser($adminUser, 2);
$page2 = Notifications::forUser($adminUser, 2, false, (int) end($page1['notifications'])['id']);
expect('paging goes backwards', [$page1['has_more'], $page2['notifications'][0]['id'] < end($page1['notifications'])['id']], [true, true]);
Notifications::markRead($adminUser, null);
expect('mark all read', Notifications::unreadCount($adminUser), 0);
Notifications::dismiss($adminUser, null);
expect('clear all', Notifications::forUser($adminUser, 100)['notifications'], []);
expect('links are sanitised', array_map([Notifications::class, 'cleanLink'], ['javascript:alert(1)', '../etc', '/abs', 'pages/about', 'https://example.com/x', 'http://example.com']), ['', '', '', 'pages/about', 'https://example.com/x', '']);
foreach ([['title required', '  ', []], ['audience validated', 'x', ['audience' => 'everyone']], ['user audience needs user_id', 'x', ['audience' => 'user']]] as [$label, $t, $o]) {
    try {
        Notifications::add($t, $o);
        expect($label, false, true);
    } catch (InvalidArgumentException $e) {
        expect($label, true, true);
    }
}

$notifApi = PluginApi::forPlugin(['id' => 'notifier', 'version' => '1', 'capabilities' => []], $installDir);
$pluginNote = $notifApi->notify('Export ready', ['body' => 'Download it', 'link' => 'settings/plugins', 'level' => 'success', 'dedupe_key' => 'export-1']);
expect('plugin notice added', is_int($pluginNote), true);
expect('plugin notice dedupes per plugin', $notifApi->notify('Export ready', ['dedupe_key' => 'export-1']), null);
$mine = array_values(array_filter(Notifications::forUser($editorUser, 100)['notifications'], static fn (array $n): bool => $n['source'] === 'notifier'));
expect('plugin notice carries its source and level', [$mine[0]['title'], $mine[0]['level'], $mine[0]['kind']], ['Export ready', 'success', 'plugin']);
try {
    $notifApi->notify('Bad', ['level' => 'loud']);
    expect('plugin notice level validated', false, true);
} catch (PluginException $e) {
    expect('plugin notice level validated', true, true);
}
for ($i = 0; $i < 30; $i++) {
    try {
        $notifApi->notify('Spam ' . $i);
    } catch (PluginException $e) {
        break;
    }
}
expect('plugin notices are rate limited', $i < 30, true);
expect('notify is in the api catalog', in_array('notify', array_column(PluginApi::reference(), 'method'), true), true);

// Studio front end: save guard, undo toasts, notification center
// source-check: guards front-end/markup text that has no PHP behaviour to call
$adminJs = adminJsSource();
expectContains('studio: unsaved edits trigger the browser leave prompt', $adminJs, "window.addEventListener('beforeunload'");
expectContains('studio: guard covers saves still in flight', $adminJs, '(!state.dirty && !state.saving)');
expectContains('studio: hidden tab flushes the draft', $adminJs, 'if (document.hidden && state.dirty && !state.saving) saveDraft(true);');
expectContains('studio: logout saves first', $adminJs, 'flushSave()');
expectContains('studio: archive offers undo', $adminJs, 'undo: () => undoArchive(page)');
expectContains('studio: delete is deferred behind undo', $adminJs, 'state.pendingDeletes.add(leftId);');
expectContains('studio: markDirty still skips the preview for inline edits', $adminJs, 'markDirty({ preview: false });');
$toastsJs = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/toasts.js');
expectContains('toasts: pending deletes flush when the tab closes', $toastsJs, "window.addEventListener('pagehide'");
expectContains('api: global status routes into toasts', (string) file_get_contents(SNEEZE_ROOT . '/assets/js/api.js'), "el.id === 'global-status'");
expectContains('notification bell is in the studio header', (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php'), 'id="notif-bell"');

// Tissue/Spark API round two: rebuild, feeds, head tags, slug prefixes, jobs, usage, license
$tApi = PluginApi::forPlugin(['id' => 'tissue2', 'name' => 'Tissue2', 'version' => '1', 'capabilities' => ['site.read', 'site.write', 'studio', 'compile']], $installDir);
$mpA = PageRepository::create(['title' => 'Rb A', 'slug' => 'rb-a', 'template_id' => (int) $home['template_id']]);
$mpB = PageRepository::create(['title' => 'Rb B', 'slug' => 'rb-b', 'template_id' => (int) $home['template_id']]);
$mpC = PageRepository::create(['title' => 'Rb C', 'slug' => 'rb-c', 'template_id' => (int) $home['template_id']]);
(new Publisher())->publishPage((int) $mpA['id']);
(new Publisher())->publishPage((int) $mpB['id']);
$tApi->setPageMeta((int) $mpA['id'], 'kind', 'post');
$tApi->setPageMeta((int) $mpC['id'], 'kind', 'post');
expect('pagesWithMeta lists matches', array_column($tApi->pagesWithMeta('kind', 'post'), 'slug'), ['rb-a', 'rb-c']);
expect('pagesWithMeta key only', count($tApi->pagesWithMeta('kind')), 2);
unlink($siteRoot . '/rb-a.html');
$rebuilt = $tApi->rebuildPages(['meta' => ['kind' => 'post']]);
expect('rebuildPages publishes published matches only', count($rebuilt['pages']), 1);
expect('rebuildPages rewrote the file', is_file($siteRoot . '/rb-a.html'), true);
expect('rebuildPages leaves drafts', is_file($siteRoot . '/rb-c.html'), false);
expect('rebuildPages by ids', count($tApi->rebuildPages(['ids' => [(int) $mpB['id']]])['pages']), 1);
expect('rebuildPages none', $tApi->rebuildPages(['ids' => []])['pages'], []);

PluginHooks::listen(PluginHooks::HEAD_TAGS, static function (array $tags, array $context): array {
    $tags[] = '<link rel="alternate" type="application/atom+xml" href="/feed.xml">';
    return $tags;
}, 10, 'head-tags-test', 'filter');
expectContains('head.tags adds a tag', (new Compiler())->compilePage((int) $mpA['id'], false), '<link rel="alternate" type="application/atom+xml" href="/feed.xml">');
PluginHooks::forget('head-tags-test');
PluginHooks::listen(PluginHooks::ROBOTS_TXT, static fn (string $text): string => $text . "Disallow: /blog/drafts/\n", 10, 'robots-test', 'filter');
expectContains('robots.txt filter appends', SiteFiles::robotsTxt(), 'Disallow: /blog/drafts/');
PluginHooks::forget('robots-test');
expect('robots.txt filter removed', str_contains(SiteFiles::robotsTxt(), '/blog/drafts/'), false);

PluginHooks::listen(PluginHooks::FEED_ENTRIES, static function (array $entries, array $context): array {
    if ($context['feed'] === 'posts') {
        $entries[] = ['title' => 'Hooked <b>', 'url' => '/posts/hooked.html', 'date' => '2026-01-03'];
    }
    return $entries;
}, 10, 'feed-test', 'filter');
$atom = $tApi->renderFeed(['id' => 'posts', 'title' => 'Posts & more', 'url' => '/feed.xml', 'entries' => [
    ['title' => 'Old', 'url' => '/posts/old.html', 'date' => '2026-01-01', 'summary' => 'Sum'],
    ['title' => 'New', 'url' => '/posts/new.html', 'date' => '2026-01-02', 'author' => 'Ada', 'content' => '<p>Hi</p>'],
    ['title' => '', 'url' => '/skip.html'],
]]);
expect('atom is well-formed', simplexml_load_string($atom) !== false, true);
expectContains('atom escapes the title', $atom, 'Posts &amp; more');
expectContains('atom escapes hooked entries', $atom, 'Hooked &lt;b&gt;');
expect('atom sorts newest first', strpos($atom, 'Hooked') < strpos($atom, '>New<') && strpos($atom, '>New<') < strpos($atom, '>Old<'), true);
expect('atom skips entries without title', str_contains($atom, 'skip.html'), false);
$rss = $tApi->renderFeed(['id' => 'other', 'format' => 'rss', 'title' => 'R', 'entries' => [['title' => 'One', 'url' => '/one.html', 'date' => '2026-02-01']]]);
expect('rss is well-formed', simplexml_load_string($rss) !== false, true);
expectContains('rss has an item', $rss, '<item><title>One</title>');
expect('feed.entries filter is scoped by feed id', str_contains($rss, 'Hooked'), false);
PluginHooks::forget('feed-test');

$oldSlugSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$oldSlugSeen): void {
    $oldSlugSeen[] = [$context['slug'], $context['old_slug']];
}, 10, 'old-slug-test', 'action');
PageRepository::update((int) $mpC['id'], ['slug' => 'rb-c2']);
expect('page.saved carries old_slug', end($oldSlugSeen), ['rb-c2', 'rb-c']);
PluginHooks::forget('old-slug-test');

$tApi->reserveSlugPrefix('blog/');
$otherApi = PluginApi::forPlugin(['id' => 'other2', 'version' => '1', 'capabilities' => ['site.write']], $installDir);
try {
    $otherApi->reserveSlugPrefix('blog/');
    expect('prefix has one owner', false, true);
} catch (PluginException $e) {
    expectContains('prefix has one owner', $e->getMessage(), 'reserved');
}
try {
    $tApi->reserveSlugPrefix('Bad Prefix');
    expect('prefix validated', false, true);
} catch (PluginException $e) {
    expect('prefix validated', true, true);
}
$ownPost = $tApi->createPage(['title' => 'Post', 'slug' => 'blog/post', 'template_id' => (int) $home['template_id']]);
expect('owner can create under its prefix', $ownPost['slug'], 'blog/post');
expectRejected(
    'other plugin blocked from prefix',
    $installDir,
    "PageRepository::reservePrefix('tissue2', 'blog/'); PageRepository::create(['title' => 'Intruder', 'slug' => 'blog/intruder', 'template_id' => " . (int) $home['template_id'] . ']);',
    'reserved by the tissue2 plugin'
);
expectRejected(
    'studio rename into prefix blocked',
    $installDir,
    "PageRepository::reservePrefix('tissue2', 'blog/'); PageRepository::update(" . (int) $mpB['id'] . ", ['slug' => 'blog/moved']);",
    'reserved by the tissue2 plugin'
);
PageRepository::forgetPrefixes();
foreach ([$mpA, $mpB, $mpC, $ownPost] as $gone) {
    PageRepository::delete((int) $gone['id']);
}

$seoPage = PageRepository::create(['title' => 'Seo gap', 'slug' => 'seo-gap', 'template_id' => (int) $home['template_id']]);
$seoRows = array_column($tApi->pagesMissingSeo(500), 'missing', 'slug');
expect('pagesMissingSeo lists a bare page', $seoRows['seo-gap'] ?? null, ['seo_description', 'seo_title', 'og_image']);
PageRepository::update((int) $seoPage['id'], ['seo_description' => 'Described', 'seo_title' => 'Better title', 'og_image' => 'uploads/x.jpg']);
expect('pagesMissingSeo drops complete page', isset(array_column($tApi->pagesMissingSeo(500), 'missing', 'slug')['seo-gap']), false);
PageRepository::delete((int) $seoPage['id']);
$noAlt = $tApi->mediaWithoutAlt(5);
expect('mediaWithoutAlt returns a list', is_array($noAlt), true);
foreach ($noAlt as $item) {
    expect('mediaWithoutAlt item has no alt', trim((string) $item['alt']), '');
}

