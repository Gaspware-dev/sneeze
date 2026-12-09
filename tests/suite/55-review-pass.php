<?php

declare(strict_types=1);

// Suite file (lines 3679-3934 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Review pass: routing without rewrite, slugs, auth cache, plugin API 3, docs ----
$_SESSION = [];
foreach ([['SNEEZE_NO_REWRITE', '1'], ['REDIRECT_SNEEZE_NO_REWRITE', '1']] as [$flagKey, $flagVal]) {
    $_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
    $_SERVER['REQUEST_URI'] = '/sneeze/';
    $_SERVER[$flagKey] = $flagVal;
    expect("route prefix when {$flagKey} set", Config::routePrefix(), 'index.php/');
    expect("route url when {$flagKey} set", Config::routeUrl('login'), '/sneeze/index.php/login');
    expect("route url home when {$flagKey} set", Config::routeUrl(), '/sneeze/');
    unset($_SERVER[$flagKey]);
}
$_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
$_SERVER['REQUEST_URI'] = '/sneeze/login';
expect('route prefix empty when rewriting works', Config::routePrefix(), '');
expect('route url plain when rewriting works', Config::routeUrl('api/auth/me'), '/sneeze/api/auth/me');
$_SERVER['REQUEST_URI'] = '/sneeze/index.php/login';
expect('route prefix when request came as index.php/', Config::routePrefix(), 'index.php/');
unset($_SERVER['REQUEST_URI']);
expect('index.php/ address routes like rewritten', Plugins::normalizeUri('/sneeze/index.php/api/pages', '/sneeze/index.php'), '/api/pages');
expect('index.php/ at root routes', Plugins::normalizeUri('/index.php/login', '/index.php'), '/login');
expect('bare index.php is home', Plugins::normalizeUri('/sneeze/index.php', '/sneeze/index.php'), '/');
expect('plugin asset via index.php/', Plugins::normalizeUri('/sneeze/index.php/plugin-assets/x/a.js', '/sneeze/index.php'), '/plugin-assets/x/a.js');
// source-check: guards front-end/markup text that has no PHP behaviour to call
expect('studio htaccess guards rewrite', str_contains((string) file_get_contents(SNEEZE_ROOT . '/.htaccess'), '<IfModule mod_rewrite.c>'), true);
expect('studio htaccess flags missing rewrite', str_contains((string) file_get_contents(SNEEZE_ROOT . '/.htaccess'), 'SNEEZE_NO_REWRITE'), true);
foreach (['lib', 'views', 'plugins', 'tests', 'docker'] as $guarded) {
    expect("{$guarded}/.htaccess denies web access", str_contains((string) file_get_contents(SNEEZE_ROOT . "/{$guarded}/.htaccess"), 'Require all denied'), true);
}
expect('data/.htaccess written', is_file(Config::dataDir() . '/.htaccess'), true);

expect('web base normal', Config::normalizeWebBase('/shop/'), '/shop/');
expect('web base adds slashes', Config::normalizeWebBase('shop'), '/shop/');
expect('web base empty', Config::normalizeWebBase(''), '/');
expect('web base drops dot segments', Config::normalizeWebBase('/a/../b//./c'), '/a/b/c/');
expect('web base backslashes', Config::normalizeWebBase('\\a\\b'), '/a/b/');
expect('title collapses whitespace', Config::normalizeTitle("  My \n  site "), 'My site');
expect('title empty falls back', Config::normalizeTitle('   '), 'Sneeze');
expect('title capped', mb_strlen(Config::normalizeTitle(str_repeat('é', 500))), 200);

expect('slug folders kept', PageRepository::slug('Blog/My Post'), 'blog/my-post');
expect('slug empty folder segments dropped', PageRepository::slug('a//b'), 'a/b');
expect('slug dash-only segment dropped', PageRepository::slug('a/-/b'), 'a/b');
expect('slug dots dropped', PageRepository::slug('../etc/passwd'), 'etc/passwd');
expect('slug home alias', PageRepository::slug('Home'), 'index');

$reviewTemplate = (int) Database::pdo()->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn();
$reviewPage = PageRepository::create(['title' => 'Review page', 'template_id' => $reviewTemplate]);
expect('review page slug', $reviewPage['slug'], 'review-page');
expectRejected('page update rejects empty title', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["title" => "   "]);', 'title required');
expectRejected('page update rejects unknown template', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["template_id" => 99999]);', 'Template not found');
expectRejected('page create rejects unknown template', $installDir, 'PageRepository::create(["title" => "X", "template_id" => 99999]);', 'Template not found');
expectRejected('page update rejects punctuation-only slug', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["slug" => "!!!"]);', 'Slug must contain');
$homeRow = Database::pdo()->query("SELECT id FROM pages WHERE slug = 'index'")->fetchColumn();
expectRejected('home page keeps its slug', $installDir, 'PageRepository::update(' . (int) $homeRow . ', ["slug" => "start"]);', 'home page keeps');

// saveTree reuses ids once and still removes dropped blocks
$typeId = (int) Database::pdo()->query("SELECT id FROM block_types ORDER BY id LIMIT 1")->fetchColumn();
$first = PageRepository::saveTree((int) $reviewPage['id'], [
    ['block_type_id' => $typeId, 'data' => [], 'children' => []],
    ['block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('tree saved two blocks', count($first), 2);
$kept = PageRepository::saveTree((int) $reviewPage['id'], [
    ['id' => $first[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
    ['id' => $first[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('repeated id gets its own row', count($kept), 2);
expect('first id kept', $kept[0]['id'], $first[0]['id']);
expect('repeated id is a new block', $kept[1]['id'] !== $kept[0]['id'], true);
$stolen = PageRepository::saveTree((int) $homeRow, [
    ['id' => $kept[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('block id of another page is not taken over', $stolen[0]['id'] !== $kept[0]['id'], true);
expect('other page keeps its block', count(PageRepository::tree((int) $reviewPage['id'])), 2);

// Setup validation happens before anything is written
$usersBefore = Auth::userCount();
expectRejected('account needs username', $installDir, 'Auth::assertNewAccount("", "long-enough-1");', 'Username is required');
expectRejected('account username length', $installDir, 'Auth::assertNewAccount(str_repeat("x", 65), "long-enough-1");', 'at most 64');
expectRejected('account password length', $installDir, 'Auth::assertNewAccount("someone", "short");', 'at least 8');
expect('assertNewAccount writes nothing', Auth::userCount(), $usersBefore);

// Auth::user() is cached per request and follows password changes
$_SESSION = [];
Auth::createUser('cache-user', 'cache-pass-1', 'editor');
Auth::login('cache-user', 'cache-pass-1');
$u1 = Auth::user();
expect('auth user id is int', is_int($u1['id']), true);
expect('auth user cached', Auth::user() === $u1, true);
Auth::logout();
expect('auth user gone after logout', Auth::user(), null);
$_SESSION = [];

// Unchanged republish keeps backups and the file
$publisherCheck = new Publisher();
$publisherCheck->writeSiteFile('review-same.html', '<p>one</p>');
$publisherCheck->writeSiteFile('review-same.html', '<p>one</p>');
expect('unchanged write makes no backup', glob(Config::dataDir() . '/backups/review-same.html/*') ?: [], []);
$publisherCheck->writeSiteFile('review-same.html', '<p>two</p>');
expect('changed write backs up the old file', count(glob(Config::dataDir() . '/backups/review-same.html/*') ?: []), 1);
expect('changed write replaced content', file_get_contents(Config::siteRoot() . '/review-same.html'), '<p>two</p>');
$publisherCheck->removeSiteFile('review-same.html');
$publisherCheck->removeSiteFile('review-same.html');
expect('removeSiteFile removes the file', is_file(Config::siteRoot() . '/review-same.html'), false);

// PathBrowser compares whole path segments
$pbBase = sys_get_temp_dir() . '/sneeze-pb-' . bin2hex(random_bytes(3));
mkdir($pbBase . '/parent/studio', 0755, true);
mkdir($pbBase . '/parent-evil', 0755, true);
$pb = new PathBrowser($pbBase . '/parent/studio');
$pbRef = new ReflectionMethod(PathBrowser::class, 'isWithinAllowed');
expect('sibling with same prefix is outside', $pbRef->invoke($pb, $pbBase . '/parent-evil'), false);
expect('child is inside', $pbRef->invoke($pb, $pbBase . '/parent/studio'), true);
expect('root itself is inside', $pbRef->invoke($pb, $pbBase . '/parent'), true);

// Plugin API 3
expect('plugin api version', PluginApi::VERSION, 8);
expect('api 6 plugins load', PluginApi::supports(6), true);
expect('api 5 plugins load', PluginApi::supports(5), true);
expect('api 4 plugins load', PluginApi::supports(4), true);
expect('api 3 plugins load', PluginApi::supports(3), true);
$api3 = PluginApi::forPlugin(['id' => 'apithree', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$api3->writeSiteFile('api3/note.txt', 'hello');
expect('readSiteFile reads', $api3->readSiteFile('api3/note.txt'), 'hello');
expect('readSiteFile missing is null', $api3->readSiteFile('api3/none.txt'), null);
expect('readSiteFile missing folder is null', $api3->readSiteFile('nofolder/none.txt'), null);
$api3->removeSiteFile('api3/note.txt');
expect('removeSiteFile via api', $api3->readSiteFile('api3/note.txt'), null);
$api3->removeSiteFile('api3/note.txt');
$threwPath = false;
try {
    $api3->readSiteFile('../outside.txt');
} catch (PluginException $e) {
    $threwPath = true;
}
expect('readSiteFile rejects ..', $threwPath, true);
$readOnly = PluginApi::forPlugin(['id' => 'readonly', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
$threwCap = false;
try {
    $readOnly->removeSiteFile('x.txt');
} catch (PluginException $e) {
    $threwCap = true;
}
expect('removeSiteFile needs site.write', $threwCap, true);
// API 5: listSiteFiles
$api3->writeSiteFile('api5/posts/one.md', 'one');
$api3->writeSiteFile('api5/posts/two.md', 'two!');
$api3->writeSiteFile('api5/posts/deep/three.md', '3');
$api3->writeSiteFile('api5/.hidden', 'x');
$listed = $api3->listSiteFiles('api5/posts');
expect('listSiteFiles paths', array_column($listed, 'path'), ['api5/posts/deep', 'api5/posts/one.md', 'api5/posts/two.md']);
expect('listSiteFiles types', array_column($listed, 'type'), ['dir', 'file', 'file']);
expect('listSiteFiles size', array_column($listed, 'size'), [null, 3, 4]);
expect('listSiteFiles names', array_column($listed, 'name'), ['deep', 'one.md', 'two.md']);
expect('listSiteFiles has modified time', $listed[1]['modified'] > 0, true);
expect('listSiteFiles recursive', array_column($api3->listSiteFiles('api5/posts', true), 'path'), ['api5/posts/deep', 'api5/posts/deep/three.md', 'api5/posts/one.md', 'api5/posts/two.md']);
expect('listSiteFiles skips dotfiles', array_column($api3->listSiteFiles('api5'), 'path'), ['api5/posts']);
expect('listSiteFiles missing folder is empty', $api3->listSiteFiles('api5/none'), []);
expect('listSiteFiles on a file is empty', $api3->listSiteFiles('api5/posts/one.md'), []);
expect('listSiteFiles root lists the site folder', in_array('api5', array_column($api3->listSiteFiles(), 'path'), true), true);
$threwList = false;
try {
    $api3->listSiteFiles('../');
} catch (PluginException $e) {
    $threwList = true;
}
expect('listSiteFiles rejects ..', $threwList, true);
$outsideDir = sys_get_temp_dir() . '/sneeze-outside-' . bin2hex(random_bytes(4));
mkdir($outsideDir);
file_put_contents($outsideDir . '/secret.txt', 'no');
symlink($outsideDir, Config::siteRoot() . '/api5/link');
expect('listSiteFiles skips symlinks', array_column($api3->listSiteFiles('api5'), 'name'), ['posts']);
expect('listSiteFiles does not follow a symlink', $api3->listSiteFiles('api5/link'), []);
unlink(Config::siteRoot() . '/api5/link');
$threwListCap = false;
try {
    PluginApi::forPlugin(['id' => 'nolist', 'version' => '1', 'capabilities' => []], $installDir)->listSiteFiles();
} catch (PluginException $e) {
    $threwListCap = true;
}
expect('listSiteFiles needs site.read', $threwListCap, true);

$api3->audit('exported', 'file.csv');
$auditRow = Database::pdo()->query("SELECT action, target_path FROM audit_log WHERE action = 'apithree.exported'")->fetch();
expect('plugin audit action prefixed', $auditRow['action'] ?? null, 'apithree.exported');
expect('plugin audit target kept', $auditRow['target_path'] ?? null, 'file.csv');
$threwAction = false;
try {
    $api3->audit('Bad Action');
} catch (PluginException $e) {
    $threwAction = true;
}
expect('plugin audit rejects odd action', $threwAction, true);

// Activity log
$api3->audit('synced', 'feed.json', ['label' => 'Synced the feed', 'changes' => ['items' => [3, 5]]]);
$act = $api3->activity(['source' => 'apithree']);
expect('activity filters by plugin source', array_column($act['entries'], 'action'), ['apithree.synced', 'apithree.exported']);
expect('activity newest first', $act['entries'][0]['action'], 'apithree.synced');
expect('activity keeps plugin details', $act['entries'][0]['details']['label'] ?? null, 'Synced the feed');
expect('activity category for plugin', $act['entries'][0]['category'], 'plugins');
expect('plugin activity hides ip', array_key_exists('ip', $act['entries'][0]), false);
$threwActCap = false;
try {
    PluginApi::forPlugin(['id' => 'noact', 'version' => '1', 'capabilities' => []], $installDir)->activity();
} catch (PluginException $e) {
    $threwActCap = true;
}
expect('activity needs site.read', $threwActCap, true);
Auth::audit(1, 'save_page', 'about', ['changes' => ['title' => ['A', 'B']]]);
Auth::audit(1, 'publish', 'about.html');
$byCat = ActivityLog::query(['category' => 'publishing']);
expect('activity filters by category', array_unique(array_column($byCat['entries'], 'category')), ['publishing']);
$byQ = ActivityLog::query(['q' => 'about']);
expect('activity text search covers target', $byQ['total'] >= 2, true);
$byDetails = ActivityLog::query(['q' => '"title"']);
expect('activity text search covers details', $byDetails['entries'][0]['action'] ?? null, 'save_page');
expect('activity records username', ActivityLog::query(['user_id' => 1, 'action' => 'save_page'])['entries'][0]['username'] !== null, true);
expect('activity pages', count(ActivityLog::query(['limit' => 2])['entries']), 2);
expect('activity date filter excludes the future', ActivityLog::query(['from' => '2999-01-01'])['total'], 0);
expect('activity facets list categories', isset(ActivityLog::facets()['categories']['pages']), true);
expect('activity legacy row categorised', ActivityLog::categoryFor('core', 'rollback'), 'publishing');
expect('activity unknown action is other', ActivityLog::categoryFor('core', 'mystery'), 'other');
expect('review actions categorised', ActivityLog::categoryFor('core', 'approve_page'), 'publishing');
expect('2fa actions categorised', ActivityLog::categoryFor('core', 'enable_2fa'), 'users');
expect('token actions categorised', ActivityLog::categoryFor('core', 'create_api_token'), 'users');
Database::pdo()->exec("INSERT INTO audit_log (user_id, action, created_at) VALUES (NULL, 'ancient', datetime('now', '-400 days'))");
expect('activity prune removes old rows', ActivityLog::prune(365) >= 1, true);
$_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
unset($_SERVER['REQUEST_URI']);
expect('studioUrl', $api3->studioUrl('api/plugin/apithree/export'), '/sneeze/api/plugin/apithree/export');
$apiMethods = array_column(PluginApi::reference(), 'method');
foreach (['readSiteFile', 'removeSiteFile', 'audit', 'studioUrl', 'listSiteFiles', 'refreshSiteFiles'] as $newMethod) {
    expect("reference lists {$newMethod}", in_array($newMethod, $apiMethods, true), true);
}
$publicMethods = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(PluginApi::class))->getMethods(ReflectionMethod::IS_PUBLIC));
$undocumented = array_values(array_diff(array_filter($publicMethods, static fn (string $m): bool => $m !== '__construct'), $apiMethods));
expect('every public PluginApi method is in the reference', $undocumented, []);
expect('hook names are unique', count(PluginHooks::names()), count(array_unique(PluginHooks::names())));
expect('hook catalog matches names', array_column(PluginHooks::catalog(), 'name'), PluginHooks::names());

// docs/PLUGIN-API.md is generated from the code
require_once SNEEZE_ROOT . '/tools/plugin-api-docs.php';
expect(
    'docs/PLUGIN-API.md is up to date (php tools/plugin-api-docs.php > docs/PLUGIN-API.md)',
    (string) file_get_contents(SNEEZE_ROOT . '/docs/PLUGIN-API.md'),
    pluginApiMarkdown()
);

// API error handler hides internals
foreach ([
    ['PDO', 'new PDOException("SQLSTATE[HY000]: secret table")'],
    ['validation', 'new InvalidArgumentException("Bad value")'],
] as [$failedLabel, $failedExpr]) {
    expectRejected("api failure handler ({$failedLabel})", $installDir, 'Api::failed(' . $failedExpr . ');', $failedLabel === 'PDO' ? 'Internal error' : 'Bad value');
}

