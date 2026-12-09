<?php

declare(strict_types=1);

// Suite file (lines 7718-7929 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Password reset by link, private email address, publish permission
$_SESSION = [];
$rsAdmin = Auth::createUser('rs-admin', 'rs-admin-pass', 'admin');
$rsEditor = Auth::createUser('rs-editor', 'rs-editor-pass', 'editor');
$sent = [];
Mailer::$transport = static function (string $to, string $subject, string $body, string $headers) use (&$sent): bool {
    $sent[] = compact('to', 'subject', 'body', 'headers');
    return true;
};
expect('email is trimmed and lower-cased', Auth::setEmail((int) $rsEditor['id'], '  Editor@Example.COM '), 'editor@example.com');
expect('email is stored', Auth::email((int) $rsEditor['id']), 'editor@example.com');
expectRejected('email must look like an address', $installDir, "Auth::setEmail({$rsEditor['id']}, 'not-an-address');", 'not a valid email');
expect('email can be cleared', Auth::setEmail((int) $rsEditor['id'], ''), '');
Auth::setEmail((int) $rsEditor['id'], 'editor@example.com');

// Asking for a link: nothing is sent until an admin has signed in and recorded where the studio lives
$rs = PasswordReset::request('rs-editor', '10.0.0.1');
expect('reset request sends nothing without a recorded studio address', [$rs['sent'], $sent], [false, []]);
Config::set('admin_origin', 'https://studio.example.test');
$rs = PasswordReset::request('rs-editor', '10.0.0.1');
expect('reset request by username mails the address on file', [$rs['sent'], count($sent), $sent[0]['to'] ?? null], [true, 1, 'editor@example.com']);
expectContains('reset mail links to the recorded studio address', $sent[0]['body'] ?? '', 'https://studio.example.test');
expectContains('reset mail carries a 64-character token', $sent[0]['body'] ?? '', '?token=');
preg_match('/token=([a-f0-9]{64})/', $sent[0]['body'] ?? '', $tm);
$token = $tm[1] ?? '';
expect('token is valid and names the account', PasswordReset::check($token), 'rs-editor');
expect('only a hash of the token is stored', (int) Database::pdo()->query("SELECT COUNT(*) FROM password_resets WHERE token_hash = '{$token}'")->fetchColumn(), 0);
$rs = PasswordReset::request('EDITOR@example.com', '10.0.0.2');
expect('reset request by email works too', count($sent), 2);
expect('a new link replaces the older one', PasswordReset::check($token), null);
$rs = PasswordReset::request('nobody-here', '10.0.0.3');
$rs2 = PasswordReset::request('rs-admin', '10.0.0.3');
expect('unknown names and accounts without an address send nothing', [$rs['sent'], $rs2['sent'], count($sent)], [false, false, 2]);
for ($i = 0; $i < PasswordReset::MAX_REQUESTS_PER_HOUR; $i++) {
    Database::pdo()->prepare("INSERT INTO password_resets (user_id, token_hash, ip, created_at, expires_at) VALUES (NULL, 'x', '10.0.0.9', ?, ?)")
        ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}
expectRejected('reset requests are limited per address', $installDir, "PasswordReset::request('rs-editor', '10.0.0.9');", 'Too many requests');

// An admin's link, then using it
$_SESSION = [];
Auth::login('rs-editor', 'rs-editor-pass');
$editorSessionBefore = $_SESSION;
$_SESSION = [];
$_SERVER['HTTP_HOST'] = 'admin.example.test';
$link = PasswordReset::generate((int) $rsAdmin['id'], (int) $rsEditor['id']);
expectContains('admin link points at the studio reset page', $link['url'], '/reset?token=');
preg_match('/token=([a-f0-9]{64})/', $link['url'], $lm);
$adminToken = $lm[1] ?? '';
expect('admin link is valid', PasswordReset::check($adminToken), 'rs-editor');
expectRejected('a weak password is refused and the link survives', $installDir, "PasswordReset::complete('{$adminToken}', 'short');", 'at least 8');
expect('link still valid after a refused password', PasswordReset::check($adminToken), 'rs-editor');
$done = PasswordReset::complete($adminToken, 'rs-editor-new-pass');
expect('reset sets the new password', password_verify('rs-editor-new-pass', (string) Database::pdo()->query("SELECT password_hash FROM users WHERE id = {$rsEditor['id']}")->fetchColumn()), true);
expect('reset names the account', $done['username'], 'rs-editor');
expect('a link works once', PasswordReset::check($adminToken), null);
expectRejected('a used link is refused', $installDir, "PasswordReset::complete('{$adminToken}', 'another-new-pass');", 'expired or was already used');
$_SESSION = $editorSessionBefore;
expect('reset ends the old session', Auth::user(), null);
$_SESSION = [];
expect('garbage tokens are refused', PasswordReset::check('nope'), null);
$expired = PasswordReset::generate((int) $rsAdmin['id'], (int) $rsEditor['id']);
preg_match('/token=([a-f0-9]{64})/', $expired['url'], $em);
Database::pdo()->exec("UPDATE password_resets SET expires_at = '2000-01-01 00:00:00' WHERE user_id = {$rsEditor['id']}");
expect('an expired link is refused', PasswordReset::check($em[1] ?? ''), null);
Mailer::$transport = null;
Database::pdo()->exec('DELETE FROM login_attempts');

// Publish permission
expect('editors can publish by default', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), true);
UserPermissions::set((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH, false);
expect('publish can be taken from one editor', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), false);
expect('admins always publish', UserPermissions::can((int) $rsAdmin['id'], UserPermissions::CORE_PUBLISH), true);
$threw = '';
try {
    Collaboration::assertCanPublish(1, (int) $rsEditor['id']);
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expectContains('publishing without the permission is refused', $threw, 'not allowed to publish');
UserPermissions::reset();
expect('core permission survives reset()', isset(UserPermissions::all()['core.publish']), true);
UserPermissions::set((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH, null);
expect('publish returns to the role default', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), true);

// source-check: guards front-end/markup text that has no PHP behaviour to call
$indexSource = (string) file_get_contents(SNEEZE_ROOT . '/index.php');
expectContains('studio sends a no-store cache header', $indexSource, "header('Cache-Control: no-store');");
expectContains('studio sends HSTS over HTTPS', $indexSource, 'Strict-Transport-Security');
expectContains('studio locks base-uri and form-action', $indexSource, "base-uri 'self'; form-action 'self'");
expectContains('reset page is routed', $indexSource, "'/reset'");
unset($_SERVER['HTTP_HOST']);

// Trash and find & replace
$trTypes = array_column(BlockTypeRepository::all(), 'id', 'slug');
$trHome = PageRepository::get((int) PageRepository::active()[0]['id'], false);
$trPage = PageRepository::create(['title' => 'Trash me', 'slug' => 'trash-me', 'template_id' => $trHome['template_id'], 'seo_description' => 'Keep the Colour']);
PageRepository::update((int) $trPage['id'], ['blocks' => [
    ['block_type_id' => $trTypes['heading'], 'data' => ['text' => 'Colour matters']],
    ['block_type_id' => $trTypes['columns'], 'data' => [], 'children' => [
        ['block_type_id' => $trTypes['richtext'], 'slot' => 'left', 'data' => ['body' => '<p>The colour of colourful things</p>']],
    ]],
]]);
$trBefore = PageRepository::get((int) $trPage['id']);

// Find and replace
$found = FindReplace::search('colour', []);
expect('find is case-insensitive by default and counts every match', $found['total'], 4);
expect('find reports the page count', $found['pages'], 1);
expect('find shows where each hit is', array_column($found['hits'], 'where')[0] ?? '', 'Search description');
expect('find: case-sensitive', FindReplace::search('Colour', ['case' => true])['total'], 2);
expect('find: whole words only', FindReplace::search('colour', ['whole' => true])['total'], 3);
expect('find: scope blocks skips page fields', FindReplace::search('colour', ['scope' => 'blocks'])['total'], 3);
expect('find: scope fields only', FindReplace::search('colour', ['scope' => 'fields'])['total'], 1);
expect('find writes nothing', PageRepository::get((int) $trPage['id'])['blocks'] == $trBefore['blocks'], true);
$oneKey = array_values(array_filter($found['hits'], static fn (array $h): bool => str_starts_with($h['key'], 'page:')))[0]['key'];
$partial = FindReplace::replace('colour', 'color', [], [$oneKey], null);
expect('replace only the chosen hit', [$partial['replaced'], FindReplace::search('colour', [])['total']], [1, 3]);
$all = FindReplace::replace('colour', 'color', ['whole' => false], [], null);
expect('replace everywhere when none is chosen', $all['replaced'], 3);
$after = PageRepository::get((int) $trPage['id']);
expect('replace edits block text', $after['blocks'][0]['data']['text'], 'color matters');
expect('replace edits nested block text', $after['blocks'][1]['children'][0]['data']['body'] ?? ($after['blocks'][1]['children'][0]['data']['body'] ?? ''), '<p>The color of colorful things</p>');
expect('replace edits page fields', $after['seo_description'], 'Keep the color');
expect('replace saves a checkpoint first', (int) Database::pdo()->query("SELECT COUNT(*) FROM draft_checkpoints WHERE page_id = {$trPage['id']} AND label = 'Before find and replace'")->fetchColumn() >= 1, true);
expectRejected('find needs something to find', $installDir, "FindReplace::search('');", 'Type what to find');
expect('replace $ in the new text is literal', FindReplace::replace('the color', '$1 \\0', ['case' => true, 'scope' => 'fields'], [], null)['replaced'], 1);
expect('replacement text is stored as typed', PageRepository::get((int) $trPage['id'])['seo_description'], 'Keep $1 \\0');

// Trash: pages
Trash::empty();
$trBefore = PageRepository::get((int) $trPage['id']);
PageRepository::delete((int) $trPage['id']);
$trItems = Trash::items();
expect('deleting a page puts it in the trash', [count($trItems), $trItems[0]['type'], $trItems[0]['title']], [1, 'page', 'Trash me']);
expect('a trashed page is gone from the lists', array_column(PageRepository::all(), 'slug') === array_values(array_diff(array_column(PageRepository::all(), 'slug'), ['trash-me'])), true);
$taker = PageRepository::create(['title' => 'Took the address', 'slug' => 'trash-me', 'template_id' => $trHome['template_id']]);
expect('a trashed page frees its address', $taker['slug'], 'trash-me');
$back = Trash::restore($trItems[0]['id']);
expect('restore gives the page back as a draft', [$back['page']['title'], $back['page']['status']], ['Trash me', 'draft']);
expect('restore avoids a taken address', $back['page']['slug'], 'trash-me-2');
$trAfter = PageRepository::get((int) $back['page']['id']);
expect('restore brings the blocks back, nested', [count($trAfter['blocks']), count($trAfter['blocks'][1]['children'] ?? [])], [count($trBefore['blocks']), count($trBefore['blocks'][1]['children'] ?? [])]);
expect('restore keeps block text', $trAfter['blocks'][0]['data']['text'], $trBefore['blocks'][0]['data']['text']);
expect('restore empties that trash item', Trash::items(), []);
PageRepository::delete((int) $taker['id']);
PageRepository::delete((int) $back['page']['id']);
expect('two deletes, two trash items', count(Trash::items()), 2);
Database::pdo()->exec("UPDATE trash_items SET deleted_at = '2000-01-01 00:00:00' WHERE id = (SELECT MIN(id) FROM trash_items)");
expect('items older than the limit are removed', count(Trash::items()), 1);
expect('the trash can be emptied', [Trash::empty(), Trash::items()], [1, []]);
expectRejected('restoring something that is not there fails', $installDir, 'Trash::restore(99999);', 'Not found in the trash');

// Trash: media
file_put_contents($installDir . '/trash-dot.png', $hookPng);
$trMedia = (new MediaStore())->ingest($installDir . '/trash-dot.png', 'trash-dot.png', 0);
(new MediaStore())->update((int) $trMedia['id'], ['title' => 'Dot', 'tags' => ['tiny', 'test']]);
$trDraft = MediaStore::draftAbs((string) $trMedia['path']);
expect('media file exists before delete', is_file($trDraft), true);
(new MediaStore())->delete((int) $trMedia['id']);
expect('deleting media removes the file and row', [is_file($trDraft), (int) Database::pdo()->query("SELECT COUNT(*) FROM media WHERE id = {$trMedia['id']}")->fetchColumn()], [false, 0]);
$trMediaItem = Trash::items()[0];
expect('deleted media is in the trash with its title', [$trMediaItem['type'], $trMediaItem['title']], ['media', 'Dot']);
$restoredMedia = Trash::restore($trMediaItem['id']);
expect('restored media has the same id', (int) $restoredMedia['media']['id'], (int) $trMedia['id']);
expect('restored media has its file back', is_file($trDraft), true);
expect('restored media has its tags back', Database::pdo()->query("SELECT GROUP_CONCAT(tag) FROM (SELECT tag FROM media_tags WHERE media_id = {$trMedia['id']} ORDER BY tag)")->fetchColumn(), 'test,tiny');
(new MediaStore())->delete((int) $trMedia['id']);
expect('media trash keeps the file in data/trash', count(glob(Config::dataDir() . '/trash/*/file') ?: []) >= 1, true);
Trash::empty();
expect('emptying the trash removes kept files', count(glob(Config::dataDir() . '/trash/*/file') ?: []), 0);

// System health and error log
$health = SystemHealth::report();
expect('health has a status', in_array($health['status'], ['ok', 'warn', 'fail'], true), true);
$healthIds = array_column($health['checks'], 'id');
foreach (['php', 'ext-pdo_sqlite', 'data-writable', 'site-writable', 'disk', 'database', 'https', 'two-factor', 'cron', 'errors'] as $id) {
    expect("health checks {$id}", in_array($id, $healthIds, true), true);
}
$byId = array_column($health['checks'], null, 'id');
expect('health: data folder is writable in tests', $byId['data-writable']['status'], 'ok');
expect('health: current PHP passes', $byId['php']['status'], 'ok');
expect('health: setup-time report skips site checks', in_array('site-writable', array_column(SystemHealth::report(false)['checks'], 'id'), true), false);
foreach ($health['checks'] as $hc) {
    if ($hc['status'] !== 'ok' && $hc['fix'] === '') {
        expect("health: {$hc['id']} tells you what to do", false, true);
    }
}
expect('health info names the version', $health['info']['sneeze'], Version::current());

ErrorLog::clear();
expect('error log starts empty', ErrorLog::recent(), []);
$ref = ErrorLog::log('Test failure', new RuntimeException("boom\nsecond line"));
expect('error log reference is 6 hex characters', preg_match('/^[a-f0-9]{6}$/', $ref), 1);
$lines = ErrorLog::recent();
expect('error log keeps one line per entry', count($lines), 1);
expectContains('error log has the reference', $lines[0], $ref);
expectContains('error log has the message', $lines[0], 'RuntimeException: boom second line');
$_SERVER['REQUEST_URI'] = '/api/x?token=secret';
ErrorLog::log('with uri');
expect('error log leaves query strings out', str_contains(ErrorLog::recent(1)[0], 'secret'), false);
unset($_SERVER['REQUEST_URI']);
file_put_contents(ErrorLog::path(), str_repeat(str_repeat('x', 99) . "\n", 6000), FILE_APPEND);
ErrorLog::log('after the big one');
clearstatcache();
expect('error log is trimmed when it grows', filesize(ErrorLog::path()) < 400000, true);
expectContains('trimming keeps the newest entry', ErrorLog::recent(1)[0], 'after the big one');
expectContains('error page shows the reference', ErrorLog::page('abc123'), 'abc123');
expectContains('error page escapes it', ErrorLog::page('<b>'), '&lt;b&gt;');
ErrorLog::clear();
expect('error log can be cleared', ErrorLog::recent(), []);
// source-check: Api::failed() returns early once headers are sent, which is always true under the CLI runner
expectContains('API errors carry a reference', file_get_contents(SNEEZE_ROOT . '/lib/Api.php'), "'Internal error (reference ' . \$ref . ')");

