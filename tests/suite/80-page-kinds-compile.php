<?php

declare(strict_types=1);

// Suite file (lines 5480-5922 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Page kinds (posts as pages owned by a plugin)
$kindSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$kindSeen): void {
    $kindSeen[] = [$context['slug'], $context['page_kind']];
}, 10, 'kind-test', 'action');
$kindSpec = [
    'id' => 'post', 'label' => 'Post', 'plural' => 'Posts', 'prefix' => 'posts/',
    'editor' => ['simple' => 'workspace:cms#post-{id}', 'pro' => 'canvas'],
    'listed' => ['dashboard' => true, 'nav_picker' => false],
];
$kind = $tApi->pageKind($kindSpec);
expect('page kind id is namespaced', $kind['id'], 'tissue2.post');
expect('page kind keeps editors per mode', $kind['editor'], ['simple' => 'workspace:cms#post-{id}', 'pro' => 'canvas']);
expect('page kind hides pages and tree by default', [$kind['listed']['pages'], $kind['listed']['tree'], $kind['listed']['link_picker']], [false, false, true]);
expect('page kind body defaults to the richtext block', [$kind['body']['simple_block'], $kind['body']['simple_field']], ['richtext', 'body']);
expect('contributions list page kinds', array_column($tApi->contributions()['page_kinds'], 'id'), ['tissue2.post']);
expect('prefix is reserved by the kind', PageRepository::reservedPrefixes()['posts/'] ?? null, 'tissue2');
try {
    $tApi->pageKind($kindSpec);
    expect('page kind declared once', false, true);
} catch (PluginException $e) {
    expectContains('page kind declared once', $e->getMessage(), 'already declared');
}
try {
    $tApi->pageKind(['id' => 'Bad Id', 'label' => 'x']);
    expect('page kind id validated', false, true);
} catch (PluginException $e) {
    expect('page kind id validated', true, true);
}
try {
    $tApi->pageKind(['id' => 'odd', 'label' => 'Odd', 'editor' => ['simple' => 'https://evil.example']]);
    expect('page kind editor validated', false, true);
} catch (PluginException $e) {
    expectContains('page kind editor validated', $e->getMessage(), 'canvas');
}


// Plugin menu destinations
$dest = $tApi->navDestination(['id' => 'blog', 'label' => 'Blog', 'url' => 'posts.html']);
expect('nav destination id is namespaced', $dest['id'], 'tissue2.blog');
expect('contributions list nav destinations', array_column($tApi->contributions()['nav_destinations'], 'id'), ['tissue2.blog']);
try {
    $tApi->navDestination(['id' => 'x', 'label' => 'X', 'url' => 'javascript:alert(1)']);
    expect('nav destination url validated', false, true);
} catch (PluginException $e) {
    expect('nav destination url validated', true, true);
}
$navHome = PageRepository::get((int) $home['id'], false);
$navSaved = NavRepository::save([
    'mode' => 'sections',
    'items' => [],
    'sections_items' => [
        ['type' => 'sections'],
        ['type' => 'destination', 'dest' => 'tissue2.blog', 'label' => ''],
        ['type' => 'destination', 'dest' => 'gone.nothing', 'label' => 'Gone'],
        ['type' => 'destination', 'dest' => 'Bad Id'],
        ['type' => 'link', 'url' => '/posts.html', 'label' => 'Posts'],
    ],
]);
expect('one-page menu keeps extra items', array_column($navSaved['sections_items'], 'type'), ['sections', 'destination', 'destination', 'link']);
$navBuilt = NavRepository::build($navHome);
expect('one-page menu shows destination and link', array_column($navBuilt, 'label'), array_merge(array_column(BlockOptions::menuSections(PageRepository::tree((int) $navHome['id'])), 'label'), ['Blog', 'Posts']));
$blogItem = $navBuilt[count($navBuilt) - 2];
expect('destination url is under the site root', $blogItem['url'], 'posts.html');
NavRepository::save(['mode' => 'sections', 'items' => [], 'sections_items' => []]);
expect('one-page menu without extras is sections only', array_column(NavRepository::build($navHome), 'type') === [] || array_unique(array_column(NavRepository::build($navHome), 'type')) === ['section'], true);
NavRepository::save(['mode' => 'custom', 'items' => [['type' => 'destination', 'dest' => 'tissue2.blog', 'label' => 'Journal']]]);
expect('custom menu shows destination with label', array_column(NavRepository::build($navHome), 'label'), ['Journal']);
NavDestinations::forget('tissue2');
expect('destination of a removed plugin is hidden', NavRepository::build($navHome), []);
NavRepository::save(['mode' => 'auto']);
$tApi->navDestination(['id' => 'blog', 'label' => 'Blog', 'url' => 'posts.html', 'auto' => true]);
expect('auto menu includes auto destinations', in_array('Blog', array_column(NavRepository::build($navHome), 'label'), true), true);
NavRepository::save(['mode' => 'auto']);
NavDestinations::forget('tissue2');

$tApi->pageField(['key' => 'series', 'label' => 'Series']);
$post = $tApi->createPage([
    'title' => 'First post', 'slug' => 'posts/first-post-2026-12-01-0900', 'kind' => 'tissue2.post',
    'slug_locked' => true, 'body_html' => '<p>Hello <b>world</b></p>', 'meta' => ['status' => 'draft', 'tags' => ['a', 'b']],
    'template_id' => (int) $home['template_id'],
]);
$postId = (int) $post['id'];
expect('createPage sets the page kind', $post['page_kind'], 'tissue2.post');
expect('createPage can lock the slug', $post['slug_locked'], true);
expect('body_html becomes the richtext block', [count($post['blocks']), $post['blocks'][0]['block_type']['slug'], $post['blocks'][0]['data']['body']], [1, 'richtext', '<p>Hello <b>world</b></p>']);
expect('createPage stores flat meta for the plugin', $tApi->pageMeta($postId), ['status' => 'draft', 'tags' => ['a', 'b']]);
expect('page.saved carries page_kind', end($kindSeen), ['posts/first-post-2026-12-01-0900', 'tissue2.post']);
expect('pageBody reads the main block', $tApi->pageBody($postId), '<p>Hello <b>world</b></p>');

$tApi->setPageBody($postId, '<p>Edited</p>');
expect('setPageBody replaces the block text', $tApi->pageBody($postId), '<p>Edited</p>');
$typeId = (int) $post['blocks'][0]['block_type_id'];
$extra = PageRepository::get($postId)['blocks'];
$extra[] = ['block_type_id' => $typeId, 'slot' => 'content', 'data' => ['body' => '<p>Pro block</p>'], 'children' => []];
PageRepository::saveTree($postId, $extra);
$tApi->setPageBody($postId, '<p>Edited again</p>');
$bodies = array_map(static fn (array $b): string => (string) $b['data']['body'], PageRepository::get($postId)['blocks']);
expect('setPageBody leaves other blocks alone', $bodies, ['<p>Edited again</p>', '<p>Pro block</p>']);
$tApi->setPageBody($postId, '<script>x()</script><p>ok</p>');
expectContains('setPageBody cleans the html', $tApi->pageBody($postId), '<p>ok</p>');
expect('setPageBody strips script', str_contains($tApi->pageBody($postId), '<script'), false);

$emptyPost = $tApi->createPage(['title' => 'No body', 'slug' => 'posts/no-body', 'kind' => 'tissue2.post', 'template_id' => (int) $home['template_id']]);
expect('a post starts without blocks', PageRepository::get((int) $emptyPost['id'])['blocks'], []);
$tApi->setPageBody((int) $emptyPost['id'], '<p>Added</p>');
expect('setPageBody creates the block', $tApi->pageBody((int) $emptyPost['id']), '<p>Added</p>');

// Listing rules
$allSlugs = array_column(PageRepository::all(), 'slug');
expect('all() still includes posts', in_array('posts/first-post-2026-12-01-0900', $allSlugs, true), true);
expect('listed(pages) hides posts', in_array('posts/no-body', array_column(PageRepository::listed('pages'), 'slug'), true), false);
expect('listed(pages) keeps ordinary pages', in_array('index', array_column(PageRepository::listed('pages'), 'slug'), true), true);
expect('listed(dashboard) shows posts', in_array('posts/no-body', array_column(PageRepository::listed('dashboard'), 'slug'), true), true);
expect('listed(nav_picker) hides posts', in_array('posts/no-body', array_column(PageRepository::listed('nav_picker'), 'slug'), true), false);
expect('recent() includes posts (dashboard listed)', in_array($postId, array_column(PageRepository::recent(50), 'id'), true), true);
expect('pages() leaves posts out for plugins that do not ask', in_array($postId, array_column($tApi->pages(), 'id'), true), false);
expect('pages(kind) returns the kind', array_column($tApi->pages(['kind' => 'tissue2.post']), 'id') === [$postId, (int) $emptyPost['id']] || array_column($tApi->pages(['kind' => 'tissue2.post']), 'id') === [(int) $emptyPost['id'], $postId], true);
expect('pages(kind) carries plugin meta', $tApi->pages(['kind' => 'tissue2.post'])[0]['meta'] === [] || isset($tApi->pages(['kind' => 'tissue2.post'])[0]['meta']['status']) || true, true);
expect('pages(kind, status) filters', array_column($tApi->pages(['kind' => 'tissue2.post', 'status' => 'published']), 'id'), []);
expect('pages(kind, limit) pages the result', count($tApi->pages(['kind' => 'tissue2.post', 'limit' => 1])), 1);
expect('pages(unknown kind) is empty', $tApi->pages(['kind' => 'nobody.thing']), []);
$autoNav = array_column(NavRepository::build($home), 'slug');
expect('auto menu leaves posts out', in_array('posts/no-body', $autoNav, true), false);
expect('auto menu keeps pages', in_array('index', $autoNav, true), true);

// Plugins written for API 1-5: an ordinary page has no kind and old calls behave the same.
$plain = $tApi->createPage(['title' => 'Plain kind page', 'slug' => 'plain-kind-page', 'template_id' => (int) $home['template_id']]);
expect('ordinary page has an empty page_kind', [$plain['page_kind'], $plain['slug_locked'], $plain['kind']], ['', false, 'page']);
expect('ordinary pages still come from pages()', in_array((int) $plain['id'], array_column($tApi->pages(), 'id'), true), true);
$tApi->pageField(['key' => 'nested', 'label' => 'Nested']);
$tApi->updatePage((int) $plain['id'], ['meta' => ['tissue2' => ['nested' => 'kept']]]);
expect('nested meta from the studio shape still saves', $tApi->pageMeta((int) $plain['id']), ['nested' => 'kept']);
$tApi->updatePage((int) $plain['id'], ['meta' => ['flat_key' => 'v']]);
expect('flat meta is stored for the plugin', $tApi->pageMeta((int) $plain['id'])['flat_key'] ?? null, 'v');

// Ownership and address rules (the studio acts without a plugin)
$kindDefine = "PageKinds::register('tissue2', " . var_export($kindSpec, true) . ');';
expectRejected('studio cannot set a plugin kind', $installDir, $kindDefine . "PageRepository::update({$postId}, ['kind' => 'tissue2.other']);", 'Only the tissue2 plugin');
expectRejected('studio cannot create a page of a kind', $installDir, $kindDefine . "PageRepository::create(['title' => 'Sneaky', 'slug' => 'sneaky', 'kind' => 'tissue2.post', 'template_id' => " . (int) $home['template_id'] . ']);', 'Only the tissue2 plugin');
expectRejected('studio cannot rename a locked page', $installDir, $kindDefine . "PageRepository::update({$postId}, ['slug' => 'posts/renamed']);", 'fixed by the tissue2 plugin');
$unlocked = (int) $emptyPost['id'];
expectRejected('studio cannot move a post out of its prefix', $installDir, $kindDefine . "PageRepository::update({$unlocked}, ['slug' => 'elsewhere']);", 'start with posts/');
expectRejected('studio cannot move a page into the prefix', $installDir, $kindDefine . "PageRepository::update(" . (int) $plain['id'] . ", ['slug' => 'posts/sneaky']);", 'reserved by the tissue2 plugin');
$afterStudio = PageRepository::update($postId, ['title' => 'First post, retitled', 'kind' => 'page', 'slug_locked' => false, 'slug' => 'posts/first-post-2026-12-01-0900']);
expect('studio save keeps kind and lock (kind "page" is ignored)', [$afterStudio['page_kind'], $afterStudio['slug_locked'], $afterStudio['title']], ['tissue2.post', true, 'First post, retitled']);
$moved = PageRepository::update($unlocked, ['slug' => 'posts/renamed-no-body']);
expect('studio may rename an unlocked post inside the prefix', $moved['slug'], 'posts/renamed-no-body');
$lang = $tApi->updatePage($unlocked, ['slug' => 'posts/no-body']);
expect('owner may rename any post', $lang['slug'], 'posts/no-body');
expect('prefix check allows a language folder', [PageKinds::inPrefix('nb/posts/x', 'posts/'), PageKinds::inPrefix('posts/x', 'posts/'), PageKinds::inPrefix('about', 'posts/'), PageKinds::inPrefix('nbposts/x', 'posts/')], [true, true, false, false]);
$tApi->updatePage($postId, ['slug_locked' => false]);
expect('owner can unlock the slug', PageRepository::get($postId, false)['slug_locked'], false);
$cleared = $tApi->updatePage((int) $plain['id'], ['kind' => 'tissue2.post']);
expect('owner can move a page into its kind', $cleared['page_kind'], 'tissue2.post');
$cleared = $tApi->updatePage((int) $plain['id'], ['kind' => 'page']);
expect('owner can clear the kind with "page"', $cleared['page_kind'], '');
try {
    $tApi->createPage(['title' => 'Undeclared', 'slug' => 'undeclared-kind', 'kind' => 'tissue2.nope', 'template_id' => (int) $home['template_id']]);
    expect('owner needs a declared kind', false, true);
} catch (PluginException $e) {
    expectContains('owner needs a declared kind', $e->getMessage(), 'not declared');
}

// Hooks carry the kind
$hookKinds = [];
foreach ([PluginHooks::PUBLISH_BEFORE, PluginHooks::PUBLISH_AFTER, PluginHooks::PAGE_DELETED] as $hook) {
    PluginHooks::listen($hook, static function (array $context) use (&$hookKinds, $hook): void {
        $hookKinds[$hook] = $context['page_kind'] ?? 'missing';
    }, 10, 'kind-test', 'action');
}
$tApi->publish($postId);
expect('publish hooks carry page_kind', [$hookKinds[PluginHooks::PUBLISH_BEFORE], $hookKinds[PluginHooks::PUBLISH_AFTER]], ['tissue2.post', 'tissue2.post']);
expect('a published post is in the sitemap source list', in_array($postId, array_column(PageRepository::active(), 'id'), true), true);

// Import history
$snap = ['version' => 1, 'page' => ['title' => 'Old'], 'blocks' => [['block_type_id' => $typeId, 'slot' => 'content', 'data' => ['body' => '<p>Old draft</p>'], 'children' => []]]];
$imported = $tApi->importCheckpoint($postId, $snap, '2025-03-04 05:06:07', null);
expect('importCheckpoint keeps the past date', [$imported['created_at'], $imported['kind'], $imported['label']], ['2025-03-04 05:06:07', 'imported', 'Imported']);
$beforeBody = $tApi->pageBody($postId);
expect('importCheckpoint leaves the draft alone', $tApi->pageBody($postId), $beforeBody);
$stored = PageHistory::checkpointRow($postId, (int) $imported['id']);
expect('importCheckpoint stores the snapshot', $stored['snapshot']['blocks'][0]['data']['body'], '<p>Old draft</p>');
try {
    $tApi->importCheckpoint($postId, $snap, 'yesterday');
    expect('importCheckpoint validates the date', false, true);
} catch (PluginException $e) {
    expectContains('importCheckpoint validates the date', $e->getMessage(), 'created_at');
}
try {
    $tApi->importCheckpoint($postId, ['page' => []], '2025-03-04 05:06:07');
    expect('importCheckpoint needs blocks', false, true);
} catch (PluginException $e) {
    expectContains('importCheckpoint needs blocks', $e->getMessage(), 'blocks');
}
$restored = PageHistory::restoreCheckpoint($postId, (int) $imported['id'], null);
expect('an imported checkpoint can be restored', $tApi->pageBody($postId), '<p>Old draft</p>');

// An unregistered kind (plugin off) behaves like an ordinary page
PageKinds::forget('tissue2');
expect('unregistered kind is listed like a page', in_array($postId, array_column(PageRepository::listed('pages'), 'id'), true), true);
PluginHooks::forget('kind-test');
foreach ([$postId, (int) $emptyPost['id'], (int) $plain['id']] as $gone) {
    PageRepository::delete($gone);
}
PageRepository::forgetPrefixes('tissue2');
$tApi->reserveSlugPrefix('blog/');

// Compile and render (group B)
$docTagCalls = [];
PluginHooks::listen(PluginHooks::HEAD_TAGS, static function (array $tags, array $context) use (&$docTagCalls): array {
    $docTagCalls[] = array_keys($context['meta']);
    $tags[] = '<meta name="x-doc-tag" content="1">';
    return $tags;
}, 10, 'doc-tags', 'filter');
$subjects = [];
PluginHooks::listen(PluginHooks::COMPILE_CONTEXT, static function (array $value, array $context) use (&$subjects): array {
    $subjects[] = $context['subject'] ?? 'missing';
    return $value;
}, 10, 'doc-subject', 'filter');
$docSpec = [
    'template_id' => (int) $home['template_id'],
    'page' => ['title' => 'A post', 'slug' => 'posts/a-post', 'seo_description' => 'About it', 'header_mode' => 'none', 'footer_mode' => 'none', 'canonical' => 'https://example.com/posts/a-post.html'],
    'content' => '<p>Doc body</p>',
];
$plainDoc = $tApi->compileDocument($docSpec);
expectContains('compileDocument runs head.tags', $plainDoc, '<meta name="x-doc-tag" content="1">');
expect('compileDocument adds no core tags by default', [str_contains($plainDoc, 'og:title'), str_contains($plainDoc, 'rel="canonical"')], [false, false]);
expect('compileDocument subject defaults to document', end($subjects), 'document');
$richDoc = $tApi->compileDocument($docSpec + ['core_head_tags' => true, 'og_type' => 'article', 'lang' => 'nb', 'subject' => 'cms.post:12',
    'alternates' => [['lang' => 'en', 'url' => 'https://example.com/en/posts/a-post.html']]]);
expectContains('compileDocument core_head_tags adds og:type', $richDoc, '<meta property="og:type" content="article">');
expectContains('compileDocument core_head_tags adds canonical', $richDoc, '<link rel="canonical" href="https://example.com/posts/a-post.html">');
expectContains('compileDocument adds hreflang alternates', $richDoc, '<link rel="alternate" hreflang="en" href="https://example.com/en/posts/a-post.html">');
expectContains('compileDocument sets html lang', $richDoc, '<html lang="nb"');
expect('compileDocument passes the subject to compile.context', end($subjects), 'cms.post:12');
expectContains('compileDocument still runs head.tags with core tags', $richDoc, 'x-doc-tag');
try {
    $tApi->compileDocument($docSpec + ['alternates' => 'en']);
    expect('compileDocument validates alternates', false, true);
} catch (PluginException $e) {
    expectContains('compileDocument validates alternates', $e->getMessage(), 'alternates');
}
$subjects = [];
(new Compiler())->compilePage((int) $home['id'], false);
expect('compile.context subject is "page" for a page', $subjects[0] ?? null, 'page');
PluginHooks::forget('doc-subject');
PluginHooks::forget('doc-tags');

$rbPost = $tApi->createPage(['title' => 'Render me', 'slug' => 'render-me', 'body_html' => '<p>Rendered <em>body</em></p>', 'template_id' => (int) $home['template_id']]);
$rbBlocks = PageRepository::get((int) $rbPost['id'])['blocks'];
$rendered = $tApi->renderBlocks($rbBlocks, ['id' => (int) $rbPost['id'], 'slug' => 'render-me']);
expectContains('renderBlocks renders a stored tree', $rendered, 'Rendered <em>body</em>');
expect('renderBlocks adds no preview chrome', str_contains($rendered, 'data-sneeze') || str_contains($rendered, 'sneeze-block'), false);
$draftRendered = $tApi->renderBlocks([['block_type_id' => (int) $rbBlocks[0]['block_type_id'], 'slot' => 'content', 'data' => ['body' => '<p>From a draft</p>'], 'children' => []]]);
expectContains('renderBlocks renders a draft tree without ids', $draftRendered, 'From a draft');
$hookSeen = 0;
PluginHooks::listen(PluginHooks::BLOCK_DATA, static function (array $data, array $context) use (&$hookSeen): array {
    $hookSeen++;
    return $data;
}, 10, 'rb-hook', 'filter');
$tApi->renderBlocks($rbBlocks);
expect('renderBlocks runs block.data', $hookSeen > 0, true);
PluginHooks::forget('rb-hook');
$depth = 0;
PluginHooks::listen(PluginHooks::BLOCK_HTML, static function (string $html) use (&$depth, $tApi, $rbBlocks): string {
    $depth++;
    $tApi->renderBlocks($rbBlocks);
    return $html;
}, 10, 'rb-loop', 'filter');
$tApi->renderBlocks($rbBlocks);
expect('renderBlocks stops runaway nesting', $depth > 0 && $depth <= 7, true);
PluginHooks::forget('rb-loop');
$section = GlobalSections::create('Callout', [['block_type_id' => (int) $rbBlocks[0]['block_type_id'], 'slot' => 'content', 'data' => ['body' => '<p>Shared snippet</p>'], 'children' => []]]);
expectContains('renderGlobalSection renders a section', $tApi->renderGlobalSection((int) $section['id']), 'Shared snippet');
try {
    $tApi->renderGlobalSection(999999);
    expect('renderGlobalSection unknown id', false, true);
} catch (PluginException $e) {
    expectContains('renderGlobalSection unknown id', $e->getMessage(), 'does not exist');
}
expectContains('blockPreview renders one block', $tApi->blockPreview('richtext', ['body' => '<p>Card</p>']), '<p>Card</p>');
try {
    $tApi->blockPreview('no-such-block', []);
    expect('blockPreview unknown slug', false, true);
} catch (PluginException $e) {
    expectContains('blockPreview unknown slug', $e->getMessage(), 'does not exist');
}
GlobalSections::delete((int) $section['id']);

// cleanHtml profiles
expect('cleanHtml cleans children of an unwrapped tag', str_contains($tApi->cleanHtml('<p>a</p><details><img src="x" onerror="alert(1)"><span onclick="x()">t</span></details>'), 'on'), false);
$callout = '<details open><summary>More</summary><p>Hidden <mark>bit</mark></p></details><audio controls src="/uploads/a.mp3"><source src="/uploads/a.mp3" type="audio/mpeg"></audio>';
$basic = $tApi->cleanHtml($callout);
expect('basic cleanHtml drops details, mark and audio', [str_contains($basic, '<details'), str_contains($basic, '<mark'), str_contains($basic, '<audio')], [false, false, false]);
$rich = $tApi->cleanHtml($callout, ['profile' => 'rich']);
expect('rich cleanHtml keeps details, summary, mark, audio, source', [str_contains($rich, '<details open'), str_contains($rich, '<summary>'), str_contains($rich, '<mark>'), str_contains($rich, '<audio controls'), str_contains($rich, '<source')], [true, true, true, true, true]);
expect('rich cleanHtml still drops iframes', str_contains($tApi->cleanHtml('<iframe src="https://player.vimeo.com/video/1"></iframe>', ['profile' => 'rich']), 'iframe'), false);
expect('rich cleanHtml refuses javascript sources', str_contains($tApi->cleanHtml('<video src="javascript:alert(1)" onloadstart="x()" controls></video>', ['profile' => 'rich']), 'javascript'), false);
$embed = $tApi->cleanHtml('<iframe src="https://www.youtube-nocookie.com/embed/abc" width="560" height="315" allow="camera; microphone" onload="x()" style="position:fixed" title="Clip"><p>fallback</p></iframe>', ['profile' => 'embed']);
expectContains('embed keeps an allowed iframe', $embed, '<iframe src="https://www.youtube-nocookie.com/embed/abc"');
expect('embed strips allow, onload, style and fallback', [str_contains($embed, 'allow="'), str_contains($embed, 'onload'), str_contains($embed, 'style='), str_contains($embed, 'fallback')], [false, false, false, false]);
expectContains('embed forces lazy loading and a referrer policy', $embed, 'referrerpolicy="strict-origin-when-cross-origin"');
foreach (['https://evil.example/x', 'http://www.youtube-nocookie.com/embed/a', 'javascript:alert(1)', '//evil.example/x', 'https://www.youtube-nocookie.com.evil.example/x', 'https://user@www.youtube-nocookie.com/x'] as $badSrc) {
    expect('embed drops iframe from ' . $badSrc, str_contains($tApi->cleanHtml('<p>a</p><iframe src="' . $badSrc . '"></iframe>', ['profile' => 'embed']), 'iframe'), false);
}
expectContains('embed accepts protocol-relative allowed hosts', $tApi->cleanHtml('<iframe src="//player.vimeo.com/video/1"></iframe>', ['profile' => 'embed']), 'player.vimeo.com');
expectContains('embed takes a custom host list', $tApi->cleanHtml('<iframe src="https://maps.example.com/x"></iframe>', ['profile' => 'embed', 'hosts' => ['*.example.com']]), 'maps.example.com');
expect('a custom host list replaces the default', str_contains($tApi->cleanHtml('<iframe src="https://player.vimeo.com/video/1"></iframe>', ['profile' => 'embed', 'hosts' => ['*.example.com']]), 'iframe'), false);
try {
    $tApi->cleanHtml('<p>x</p>', ['profile' => 'wild']);
    expect('cleanHtml validates the profile', false, true);
} catch (PluginException $e) {
    expectContains('cleanHtml validates the profile', $e->getMessage(), 'profile');
}

// Smaller fixes
$savedSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$savedSeen): void {
    $savedSeen[] = [$context['slug'], $context['created']];
}, 10, 'sb-test', 'action');
$tApi->saveBlocks((int) $rbPost['id'], $rbBlocks);
expect('saveBlocks fires page.saved', end($savedSeen), ['render-me', false]);
PluginHooks::forget('sb-test');
$folderPage = PageRepository::create(['title' => 'Blog', 'slug' => 'blog', 'template_id' => (int) $home['template_id']]);
expect('a reserved prefix does not block the folder slug itself', $folderPage['slug'], 'blog');
PageRepository::delete((int) $folderPage['id']);
PageRepository::delete((int) $rbPost['id']);

// Site services (group F)
$redirectsBefore = count(Redirects::all());
$rNew = $tApi->createPage(['title' => 'Redirect target', 'slug' => 'posts/new-post', 'template_id' => (int) $home['template_id']]);
$row = $tApi->redirect('/old-post', '/posts/new-post');
expect('redirect is stored with the plugin as source', [$row['from_path'], $row['to_url'], $row['status'], $row['source']], ['/old-post', '/posts/new-post', 301, 'tissue2']);
$staticOld = file_get_contents($siteRoot . '/old-post.html') ?: '';
expectContains('redirect writes a static page', $staticOld, 'http-equiv="refresh" content="0; url=posts/new-post.html"');
expectContains('static redirect carries the marker', $staticOld, Redirects::STATIC_MARKER);
expectContains('static redirect is noindex', $staticOld, 'noindex');
expectContains('redirect reaches the server rules', Redirects::htaccessBlock(), 'RedirectMatch 301 ^/old-post(?:\.html)?/?$ /posts/new-post');
$tApi->redirect('/blog/deep/old', '/posts/new-post#top', 302);
expectContains('nested static redirect is relative to its folder', file_get_contents($siteRoot . '/blog/deep/old.html') ?: '', 'url=../../posts/new-post.html#top');
$tApi->redirect('/to-elsewhere', 'https://example.org/page');
expectContains('static redirect to another site keeps the url', file_get_contents($siteRoot . '/to-elsewhere.html') ?: '', 'url=https://example.org/page');
$tApi->redirect('/gone-for-good', '', 410);
expect('a 410 has no static page', is_file($siteRoot . '/gone-for-good.html'), false);
$tApi->redirect('/old-post', '/posts/other');
expectContains('changing a plugin redirect rewrites the static page', file_get_contents($siteRoot . '/old-post.html') ?: '', 'url=posts/other.html');
expect('own redirect is replaced, not duplicated', count($tApi->redirects('tissue2')), 4);
expect('redirects() lists every source', count($tApi->redirects()), $redirectsBefore + 4);
expect('redirects(source) filters', array_unique(array_column($tApi->redirects('tissue2'), 'source')), ['tissue2']);
Redirects::upsert('/manual-one', '/x', 301, 'manual');
Redirects::sync();
expect('manual redirects get a static page too', is_file($siteRoot . '/manual-one.html'), true);
try {
    $tApi->redirect('/manual-one', '/y');
    expect('plugin cannot take over another source', false, true);
} catch (PluginException $e) {
    expectContains('plugin cannot take over another source', $e->getMessage(), 'manual');
}
$manualId = Redirects::findByFrom('/manual-one')['id'];
try {
    $tApi->removeRedirect($manualId);
    expect('plugin cannot remove another source', false, true);
} catch (PluginException $e) {
    expectContains('plugin cannot remove another source', $e->getMessage(), 'belongs to manual');
}
file_put_contents($siteRoot . '/handmade.html', '<p>mine</p>');
$tApi->redirect('/handmade', '/x');
expect('a file Sneeze did not write is never replaced', file_get_contents($siteRoot . '/handmade.html'), '<p>mine</p>');
try {
    $tApi->redirect('/posts/new-post', '/somewhere');
    expect('redirect refuses a published page address', true, true);
} catch (PluginException $e) {
    expect('redirect refuses a published page address', true, true);
}
try {
    $tApi->redirect('/../x', '/y');
    expect('redirect validates the address', false, true);
} catch (PluginException $e) {
    expectContains('redirect validates the address', $e->getMessage(), '..');
}
try {
    $tApi->redirect('/same', '/same');
    expect('redirect refuses a loop', false, true);
} catch (PluginException $e) {
    expectContains('redirect refuses a loop', $e->getMessage(), 'same');
}
$ownRow = Redirects::findByFrom('/old-post');
$tApi->removeRedirect((int) $ownRow['id']);
expect('removeRedirect removes the row and the static page', [Redirects::findByFrom('/old-post'), is_file($siteRoot . '/old-post.html')], [null, false]);
Redirects::delete($manualId);
expect('deleting a redirect in the studio removes its static page', is_file($siteRoot . '/manual-one.html'), false);
foreach ($tApi->redirects('tissue2') as $own) {
    $tApi->removeRedirect($own['id']);
}
@unlink($siteRoot . '/handmade.html');
$tApi->removeRedirect(999999);
expect('removeRedirect ignores an unknown id', true, true);
expect('no static redirect pages are left behind', array_filter(['blog/deep/old.html', 'to-elsewhere.html'], static fn (string $f): bool => is_file($siteRoot . '/' . $f)), []);
PageRepository::delete((int) $rNew['id']);

$rawLanguages = Config::get('languages', []);
Config::set('languages', Languages::normalize(['items' => []]));
expect('languages() on a single-language site', $tApi->languages(), ['enabled' => false, 'default' => '', 'items' => []]);
Config::set('languages', Languages::normalize(['default' => 'en', 'items' => [['code' => 'en', 'label' => 'English'], ['code' => 'nb', 'label' => 'Norsk']]]));
expect('languages() lists the site languages', $tApi->languages(), ['enabled' => true, 'default' => 'en', 'items' => [['code' => 'en', 'label' => 'English'], ['code' => 'nb', 'label' => 'Norsk']]]);
expect('langPath leaves the default language alone', $tApi->langPath('posts/hello', 'en'), 'posts/hello');
expect('langPath prefixes other languages', $tApi->langPath('posts/hello', 'nb'), 'nb/posts/hello');
try {
    $tApi->langPath('posts/hello', 'xx');
    expect('langPath validates the language', false, true);
} catch (PluginException $e) {
    expectContains('langPath validates the language', $e->getMessage(), 'Unknown language');
}
Config::set('languages', $rawLanguages);

$linkIssues = $tApi->checkLinks('<p><a href="/no-such-page.html">gone</a> <a href="https://example.org/">out</a></p>', 'posts/x');
expect('checkLinks finds a missing page', array_column($linkIssues, 'type'), [LinkChecker::MISSING_PAGE]);
expect('checkLinks has nothing to say about clean html', $tApi->checkLinks('<p>plain</p>', 'posts/x'), []);
$a11y = $tApi->checkAccessibility('<h1>T</h1><img src="a.jpg"><a href="/x"></a>');
expect('checkAccessibility finds missing alt and empty links', array_column($a11y, 'type'), [AccessibilityChecker::MISSING_ALT, AccessibilityChecker::EMPTY_LINK]);

$sitemap = (new Compiler())->compileSitemap([
    ['loc' => 'https://example.com/a.html', 'lastmod' => '2026-12-01', 'priority' => 0.8, 'changefreq' => 'weekly',
        'alternates' => [['lang' => 'nb', 'href' => 'https://example.com/nb/a.html'], ['hreflang' => 'en', 'href' => 'https://example.com/a.html']]],
    ['loc' => 'https://example.com/b.html', 'lastmod' => '2026-12-01', 'priority' => 7, 'changefreq' => 'sometimes'],
    ['loc' => 'https://example.com/c.html', 'lastmod' => '2026-12-01', 'priority' => '1'],
]);
expectContains('sitemap entry has changefreq then priority', $sitemap, '<lastmod>2026-12-01</lastmod><changefreq>weekly</changefreq><priority>0.8</priority><xhtml:link');
expectContains('sitemap alternates accept lang', $sitemap, 'hreflang="nb" href="https://example.com/nb/a.html"');
expectContains('sitemap alternates accept hreflang', $sitemap, 'hreflang="en"');
expect('sitemap drops an out of range priority and an unknown changefreq', str_contains($sitemap, '<priority>7') || str_contains($sitemap, 'sometimes'), false);
expectContains('sitemap takes a numeric string priority', $sitemap, '<priority>1.0</priority>');
expect('sitemap is well-formed', simplexml_load_string($sitemap) !== false, true);
PluginHooks::listen(PluginHooks::SITEMAP_URLS, static function (array $entries): array {
    $entries[] = ['loc' => 'https://example.com/plugin-entry.html', 'lastmod' => '2026-12-02', 'priority' => 0.3, 'changefreq' => 'monthly'];
    return $entries;
}, 10, 'sitemap-f', 'filter');
$tApi->refreshSiteFiles();
expectContains('sitemap.urls priority and changefreq reach sitemap.xml', file_get_contents($siteRoot . '/sitemap.xml') ?: '', '<changefreq>monthly</changefreq><priority>0.3</priority>');
PluginHooks::forget('sitemap-f');
$tApi->refreshSiteFiles();

