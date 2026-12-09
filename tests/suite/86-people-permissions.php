<?php

declare(strict_types=1);

// Suite file (lines 6137-6454 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// People
$gWriter = Auth::createUser('g-writer', 'writer-pass-1', 'editor');
$gBoss = Auth::createUser('g-boss', 'boss-pass-123', 'admin');
$gPic = $tApi->importMediaBytes('avatar.jpg', $eJpg . "\2");
$gDoc = $tApi->importMediaBytes('doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$gList = $tApi->users();
expect('users lists studio users', in_array('g-writer', array_column($gList, 'username'), true), true);
$gOne = $tApi->userProfile((int) $gWriter['id']);
expect('profile falls back to the username', [$gOne['display_name'], $gOne['has_display_name'], $gOne['bio'], $gOne['avatar_media_id'], $gOne['links']], ['g-writer', false, '', null, []]);
expect('profile never carries secrets', array_intersect(array_keys($gOne), ['password_hash', 'totp_secret', 'totp_pending']), []);
UserProfiles::save((int) $gWriter['id'], [
    'display_name' => '  Ada   Writer ', 'bio' => 'Writes things.', 'avatar_media_id' => $gPic['id'],
    'links' => [['label' => 'Mastodon', 'url' => 'https://example.social/@ada'], ['label' => '', 'url' => 'https://ada.example/'], ['url' => '']],
]);
$gSaved = $tApi->userProfile((int) $gWriter['id']);
expect('profile saves name, bio and avatar', [$gSaved['display_name'], $gSaved['bio'], $gSaved['avatar_media_id']], ['Ada Writer', 'Writes things.', $gPic['id']]);
expect('profile links are cleaned', $gSaved['links'], [['label' => 'Mastodon', 'url' => 'https://example.social/@ada'], ['label' => 'ada.example', 'url' => 'https://ada.example/']]);
expect('users filter by ids', array_column($tApi->users(['ids' => [(int) $gWriter['id']]]), 'username'), ['g-writer']);
expect('users filter by role', in_array('g-writer', array_column($tApi->users(['role' => 'admin']), 'username'), true), false);
foreach ([
    'javascript link' => [['links' => [['label' => 'x', 'url' => 'javascript:alert(1)']]], 'http or https'],
    'avatar must be an image' => [['avatar_media_id' => $gDoc['id']], 'has to be an image'],
    'long name' => [['display_name' => str_repeat('a', 81)], '80 characters'],
    'unknown user' => [[], 'User not found'],
] as $label => [$data, $needle]) {
    try {
        UserProfiles::save($label === 'unknown user' ? 99999 : (int) $gWriter['id'], $data);
        expect('profile ' . $label . ' rejected', false, true);
    } catch (PluginException $e) {
        expectContains('profile ' . $label . ' rejected', $e->getMessage(), $needle);
    }
}
UserProfiles::save((int) $gWriter['id'], ['avatar_media_id' => null]);
expect('avatar can be cleared', $tApi->userProfile((int) $gWriter['id'])['avatar_media_id'], null);

$tApi->userField(['key' => 'mastodon', 'label' => 'Mastodon', 'type' => 'url']);
$tApi->userField(['key' => 'beat', 'label' => 'Beat', 'type' => 'select', 'options' => ['news', 'sport']]);
expect('declared user fields are listed', array_column(UserProfiles::declaredList(), 'key'), ['mastodon', 'beat']);
UserProfiles::save((int) $gWriter['id'], ['meta' => ['tissue2' => ['mastodon' => 'https://example.social/@ada', 'beat' => 'sport', 'ghost' => 'x'], 'other' => ['mastodon' => 'x']]]);
expect('declared user fields are saved', $tApi->userMeta((int) $gWriter['id']), ['beat' => 'sport', 'mastodon' => 'https://example.social/@ada']);
expect('users carries plugin meta', $tApi->userProfile((int) $gWriter['id'])['meta']['tissue2']['beat'] ?? '', 'sport');
try {
    UserProfiles::save((int) $gWriter['id'], ['meta' => ['tissue2' => ['beat' => 'weather']]]);
    expect('select user field is checked', false, true);
} catch (PluginException $e) {
    expectContains('select user field is checked', $e->getMessage(), 'one of the options');
}
$tApi->setUserMeta((int) $gWriter['id'], 'twitter_card', ['a' => 1]);
expect('setUserMeta stores any key', $tApi->userMeta((int) $gWriter['id'])['twitter_card'], ['a' => 1]);
$tApi->setUserMeta((int) $gWriter['id'], 'twitter_card', null);
expect('setUserMeta null removes', array_key_exists('twitter_card', $tApi->userMeta((int) $gWriter['id'])), false);
foreach (['Bad Key', ''] as $badKey) {
    try {
        $tApi->setUserMeta((int) $gWriter['id'], $badKey, 1);
        expect('setUserMeta rejects key "' . $badKey . '"', false, true);
    } catch (PluginException $e) {
        expectContains('setUserMeta rejects key "' . $badKey . '"', $e->getMessage(), 'invalid');
    }
}
UserProfiles::forget('tissue2');
expect('forgotten user fields are no longer accepted', UserProfiles::declaredList(), []);

// Permissions
$tApi->permission('tissue2.publish', ['admin'], 'Publish posts');
$tApi->permission('tissue2.draft', ['admin', 'editor'], 'Write drafts');
expect('editor lacks an admin-only permission', $tApi->can('tissue2.publish', (int) $gWriter['id']), false);
expect('editor has a role-default permission', $tApi->can('tissue2.draft', (int) $gWriter['id']), true);
expect('admin has everything', [$tApi->can('tissue2.publish', (int) $gBoss['id']), $tApi->can('nobody.declared', (int) $gBoss['id'])], [true, true]);
expect('an undeclared permission is admin only', $tApi->can('nobody.declared', (int) $gWriter['id']), false);
expect('unknown user has nothing', $tApi->can('tissue2.draft', 99999), false);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', true);
expect('a grant gives one person the permission', $tApi->can('tissue2.publish', (int) $gWriter['id']), true);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.draft', false);
expect('a refusal takes it from one person', $tApi->can('tissue2.draft', (int) $gWriter['id']), false);
$tApi->setUserPermission((int) $gBoss['id'], 'tissue2.publish', false);
expect('an admin cannot be locked out', $tApi->can('tissue2.publish', (int) $gBoss['id']), true);
expect('userPermissions lists every declared permission', $tApi->userPermissions((int) $gWriter['id']), ['tissue2.publish' => true, 'tissue2.draft' => false]);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', null);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.draft', null);
expect('null returns to the role default', [$tApi->can('tissue2.publish', (int) $gWriter['id']), $tApi->can('tissue2.draft', (int) $gWriter['id'])], [false, true]);
foreach ([
    'name must start with the plugin id' => fn () => $tApi->permission('cms.publish'),
    'permission needs a dot' => fn () => $tApi->permission('tissue2'),
    'only own permissions can be set' => fn () => $tApi->setUserPermission((int) $gWriter['id'], 'cms.publish', true),
    'unknown user' => fn () => $tApi->setUserPermission(99999, 'tissue2.draft', true),
] as $label => $call) {
    try {
        $call();
        expect('permission ' . $label, false, true);
    } catch (PluginException $e) {
        expect('permission ' . $label, true, true);
    }
}
$_SESSION = [];
expect('can() with nobody signed in is false', $tApi->can('tissue2.draft'), false);
Auth::login('g-writer', 'writer-pass-1');
expect('can() uses the signed-in user', [$tApi->can('tissue2.draft'), $tApi->can('tissue2.publish')], [true, false]);
expect('user() carries the display name', $tApi->user()['display_name'] ?? '', 'Ada Writer');
try {
    $tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', true);
    expect('an editor cannot change permissions', false, true);
} catch (PluginException $e) {
    expectContains('an editor cannot change permissions', $e->getMessage(), 'Only an admin');
}
$_SESSION = [];
Auth::createUser('g-gone', 'gone-pass-123', 'editor');
$goneId = (int) Database::pdo()->query("SELECT id FROM users WHERE username = 'g-gone'")->fetchColumn();
$tApi->setUserMeta($goneId, 'note', 'x');
Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$goneId]);
expect('user meta goes with the user', (int) Database::pdo()->query('SELECT COUNT(*) FROM user_meta WHERE user_id = ' . $goneId)->fetchColumn(), 0);
UserPermissions::forget('tissue2');
expect('forgotten permissions are gone', UserPermissions::declared(), []);
// The profile and permissions routes exist and guard writes with the CSRF token (a missing route would be a 404).
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::login('pw-admin', 'admin-pass-2');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
foreach (['/api/auth/profile', '/api/users/1/profile', '/api/users/1/permissions'] as $route) {
    expect('route ' . $route . ' exists and checks csrf', apiError('PUT', $route), [403, 'Invalid CSRF token']);
}
$_SESSION = [];
// source-check: guards front-end/markup text that has no PHP behaviour to call
expectContains('profile dialog is bound', adminJsSource(), 'bindProfile(toast');
expectContains('bridge exposes can()', (string) file_get_contents(SNEEZE_ROOT . '/assets/js/plugins.js'), 'can(permission)');
expectContains('profile dialog is in the page', (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php'), 'id="modal-profile"');

// Outside world
$hFix = $installDir . '/hosts-plugin';
@mkdir($hFix);
file_put_contents($hFix . '/Plugin.php', "<?php\nclass HostsPlugin {}\n");
$hBase = ['id' => 'hosts-plugin', 'name' => 'H', 'version' => '1', 'description' => '', 'api' => 6, 'entry' => 'Plugin.php', 'class' => 'HostsPlugin', 'capabilities' => ['http', 'routes', 'mail', 'site.read', 'site.write'],
    'settings' => [['key' => 'instance', 'label' => 'Instance', 'type' => 'text'], ['key' => 'token', 'label' => 'Token', 'type' => 'secret']]];
file_put_contents($hFix . '/plugin.json', json_encode($hBase + ['http_hosts_from_settings' => ['instance']]));
$hManifest = PluginManifest::parse($hFix);
expect('manifest parses http_hosts_from_settings', [$hManifest['http_hosts'], $hManifest['http_hosts_from_settings']], [[], ['instance']]);
foreach ([
    'must name a text setting' => [['http_hosts_from_settings' => ['token']], 'not a text setting'],
    'must name a declared setting' => [['http_hosts_from_settings' => ['nothing']], 'not a text setting'],
    'must be a list' => [['http_hosts_from_settings' => 'instance'], 'must be a list'],
    'keys must be plain' => [['http_hosts_from_settings' => ['Bad Key']], 'setting keys'],
] as $label => [$extra, $needle]) {
    file_put_contents($hFix . '/plugin.json', json_encode($hBase + $extra));
    try {
        PluginManifest::parse($hFix);
        expect('manifest ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('manifest ' . $label, $e->getMessage(), $needle);
    }
}
file_put_contents($hFix . '/plugin.json', json_encode($hBase));
try {
    PluginManifest::parse($hFix);
    expect('http still needs hosts', false, true);
} catch (PluginException $e) {
    expectContains('http still needs hosts', $e->getMessage(), 'http_hosts');
}
file_put_contents($hFix . '/plugin.json', json_encode($hBase + ['http_hosts' => ['api.example.com'], 'http_hosts_from_settings' => ['instance']]));
$hApi = PluginApi::forPlugin(PluginManifest::parse($hFix), $hFix);
expect('httpHosts starts with the manifest hosts', $hApi->httpHosts(), ['api.example.com']);
foreach ([
    'mastodon.social' => 'mastodon.social',
    'https://Social.Example.org/@me' => 'social.example.org',
    '  fosstodon.org ' => 'fosstodon.org',
    'http://insecure.example.org' => null,
    '10.0.0.5' => null,
    '127.0.0.1' => null,
    'localhost' => null,
    'printer.local' => null,
    '*.example.org' => null,
    'host.example.org/path' => null,
    'host.example.org:8443' => null,
    'user@host.example.org' => null,
    'not a host' => null,
] as $typed => $wanted) {
    $hApi->setOption('instance', $typed);
    expect('setting host "' . $typed . '"', array_values(array_diff($hApi->httpHosts(), ['api.example.com'])), $wanted === null ? [] : [$wanted]);
}
$hApi->setOption('instance', 'mastodon.social');
$hSeen = [];
PluginHttp::$handler = static function (array $req) use (&$hSeen): array {
    $hSeen[] = $req['host'];
    return ['status' => 200, 'headers' => [], 'body' => '{}'];
};
$hApi->http('GET', 'https://mastodon.social/api/v1/instance');
expect('http reaches the host an admin entered', $hSeen, ['mastodon.social']);
try {
    $hApi->http('GET', 'https://other.example.org/');
    expect('http refuses other hosts', false, true);
} catch (PluginException $e) {
    expectContains('http refuses other hosts', $e->getMessage(), 'not listed');
}
PluginHttp::$handler = null;

// forms.submitted and the submissions API
$fSeen = [];
PluginHooks::listen(PluginHooks::FORMS_SUBMITTED, static function (array $ctx) use (&$fSeen): void {
    $fSeen[] = $ctx;
}, 10, 'forms-h', 'action');
Config::set('forms_min_seconds', 0);
$fRes = Forms::submit(['form_id' => 'comments', 'name' => 'Ada', 'body' => 'Nice post', '_elapsed' => '5000'], '203.0.113.9', 'https://example.com/posts/hello.html');
expect('submission accepted', $fRes['status'], 200);
expect('forms.submitted fires once', count($fSeen), 1);
expect('forms.submitted carries the submission', [$fSeen[0]['form_id'], $fSeen[0]['fields'], $fSeen[0]['page_url']], ['comments', ['name' => 'Ada', 'body' => 'Nice post'], 'https://example.com/posts/hello.html']);
expect('forms.submitted gives an id and a hash, not the address', [$fSeen[0]['submission_id'] > 0, isset($fSeen[0]['ip']), strlen((string) $fSeen[0]['ip_hash'])], [true, false, 64]);
PluginHooks::listen(PluginHooks::FORMS_SPAM_CHECK, static fn (bool $ok, array $c): bool => ($c['fields']['body'] ?? '') !== 'spam', 10, 'forms-h2', 'filter');
$fSpam = Forms::submit(['form_id' => 'comments', 'name' => 'Bot', 'body' => 'spam', '_elapsed' => '5000'], '203.0.113.10');
expect('rejected submissions do not fire forms.submitted', [$fSpam['status'], count($fSeen)], [422, 1]);
PluginHooks::forget('forms-h');
PluginHooks::forget('forms-h2');
$hRead = PluginApi::forPlugin(['id' => 'hreader', 'name' => 'R', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$fRows = $hRead->formSubmissions(['form_id' => 'comments']);
expect('formSubmissions lists the stored row', [count($fRows), $fRows[0]['fields']['name'], $fRows[0]['read']], [1, 'Ada', false]);
Forms::submit(['form_id' => 'comments', 'name' => 'Bo', 'body' => 'Second', '_elapsed' => '5000'], '203.0.113.11');
expect('after_id returns newer rows oldest first', array_column($hRead->formSubmissions(['form_id' => 'comments', 'after_id' => $fRows[0]['id']]), 'fields')[0]['name'] ?? '', 'Bo');
$hRead->markFormSubmissionRead($fRows[0]['id']);
expect('unread filter skips read rows', array_column($hRead->formSubmissions(['form_id' => 'comments', 'unread' => true]), 'fields')[0]['name'] ?? '', 'Bo');
$hRead->deleteFormSubmission($fRows[0]['id']);
expect('deleteFormSubmission removes it', array_column($hRead->formSubmissions(['form_id' => 'comments']), 'id'), [$fRows[0]['id'] + 1]);
Config::set('forms_min_seconds', 3);

// Signed links
$sPlug = PluginApi::forPlugin(['id' => 'signer', 'name' => 'S', 'version' => '1', 'capabilities' => ['routes', 'site.read']], $installDir);
$sPlug->route('GET', 'preview/12', static fn (): string => '<p>draft</p>', ['signed' => true]);
$sPlug->route('GET', 'plain', static fn (): array => ['ok' => true]);
foreach ([
    'only GET' => fn () => $sPlug->route('POST', 'bad', static fn (): array => [], ['signed' => true]),
    'not admin' => fn () => $sPlug->route('GET', 'bad2', static fn (): array => [], ['signed' => true, 'admin' => true]),
] as $label => $call) {
    try {
        $call();
        expect('signed route ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('signed route ' . $label, $e->getMessage(), 'plain GET');
    }
}
$sUrl = $sPlug->signedUrl('preview/12', 3600, 'For the client');
expectContains('signed url points at the plugin route', $sUrl, 'api/plugin/signer/preview/12?sig=');
preg_match('/sig=(.+)$/', $sUrl, $sm);
$sSig = $sm[1];
expect('a fresh link is valid for its path', SignedLinks::valid('signer', 'preview/12', $sSig), true);
expect('a link is not valid for another path', SignedLinks::valid('signer', 'plain', $sSig), false);
expect('a link is not valid for another plugin', SignedLinks::valid('other', 'preview/12', $sSig), false);
expect('a wrong secret is refused', SignedLinks::valid('signer', 'preview/12', explode('.', $sSig)[0] . '.' . str_repeat('0', 48)), false);
expect('garbage is refused', [SignedLinks::valid('signer', 'preview/12', ''), SignedLinks::valid('signer', 'preview/12', 'abc'), SignedLinks::valid('signer', 'preview/12', "1.' OR 1=1")], [false, false, false]);
$sList = $sPlug->signedUrls('preview/12');
expect('signedUrls lists without secrets', [count($sList), $sList[0]['label'], $sList[0]['expired'], $sList[0]['revoked'], isset($sList[0]['token_hash'])], [1, 'For the client', false, false, false]);
expect('signed link secret is stored hashed', (int) Database::pdo()->query("SELECT COUNT(*) FROM signed_links WHERE token_hash LIKE '%" . explode('.', $sSig)[1] . "%'")->fetchColumn(), 0);
try {
    $sPlug->signedUrl('plain');
    expect('signedUrl needs a signed route', false, true);
} catch (PluginException $e) {
    expectContains('signedUrl needs a signed route', $e->getMessage(), 'No signed GET route');
}
Database::pdo()->exec("UPDATE signed_links SET expires_at = datetime('now', '-1 minute')");
expect('an expired link is refused', SignedLinks::valid('signer', 'preview/12', $sSig), false);
$sSig2 = explode('?sig=', $sPlug->signedUrl('preview/12'))[1];
expect('a new link works', SignedLinks::valid('signer', 'preview/12', $sSig2), true);
expect('revokeSignedUrls revokes live links', $sPlug->revokeSignedUrls('preview/12'), 1);
expect('a revoked link is refused', SignedLinks::valid('signer', 'preview/12', $sSig2), false);
$sSig3 = explode('?sig=', $sPlug->signedUrl('preview/12'))[1];
expect('revokeSignedUrl by id', [$sPlug->revokeSignedUrl((int) explode('.', $sSig3)[0]), $sPlug->revokeSignedUrl((int) explode('.', $sSig3)[0])], [true, false]);
$sSig4 = explode('?sig=', $sPlug->signedUrl('preview/12', 1))[1];
expect('ttl is at least a minute', (strtotime((string) Database::pdo()->query('SELECT expires_at FROM signed_links ORDER BY id DESC LIMIT 1')->fetchColumn() . ' UTC') - time()) >= 55, true);
expect('another plugin cannot revoke it', SignedLinks::revoke('other', (int) explode('.', $sSig4)[0]), false);
$sRoutes = array_column(Plugins::routesOf('signer'), 'signed', 'path');
expect('routesOf reports the signed flag', $sRoutes, ['preview/12' => true, 'plain' => false]);

// mail
$mSent = [];
Mailer::$transport = static function (string $to, string $subject, string $body, string $headers) use (&$mSent): bool {
    $mSent[] = compact('to', 'subject', 'body', 'headers');
    return true;
};
$mPlug = PluginApi::forPlugin(['id' => 'mailer-p', 'name' => 'M', 'version' => '1', 'capabilities' => ['mail']], $installDir);
expect('mail sends html and text', $mPlug->mail('reader@example.com', "Hello\r\nBcc: x@example.com", '<p>Hi</p>', 'Hi', ['reply_to' => 'editor@example.com', 'from_name' => 'The Site']), true);
expect('mail goes to the recipient', $mSent[0]['to'], 'reader@example.com');
expect('mail subject cannot inject headers', str_contains($mSent[0]['subject'], "\n"), false);
expectContains('mail is multipart when both bodies are given', $mSent[0]['headers'], 'multipart/alternative');
expectContains('mail has a reply-to', $mSent[0]['headers'], 'Reply-To: editor@example.com');
expect('mail is always from noreply at the host', preg_match('/^From: .+ <noreply@[a-z0-9.-]+>\r?$/m', $mSent[0]['headers']), 1);
$mPlug->mail(['a@example.com', 'b@example.com', 'a@example.com'], 'Two', '<p>x</p>');
expect('mail dedupes and sends one per recipient', array_column(array_slice($mSent, 1), 'to'), ['a@example.com', 'b@example.com']);
expectContains('html only mail is html', $mSent[1]['headers'], 'Content-Type: text/html');
foreach ([
    'bad address' => [fn () => $mPlug->mail('not-an-address', 'S', 'x'), 'valid email'],
    'header injection in address' => [fn () => $mPlug->mail("a@example.com\r\nBcc: b@example.com", 'S', 'x'), 'valid email'],
    'no recipients' => [fn () => $mPlug->mail([], 'S', 'x'), 'recipients'],
    'too many recipients' => [fn () => $mPlug->mail(array_map(static fn ($i) => "u$i@example.com", range(1, 11)), 'S', 'x'), 'recipients'],
    'empty subject' => [fn () => $mPlug->mail('a@example.com', ' ', 'x'), 'subject'],
    'empty body' => [fn () => $mPlug->mail('a@example.com', 'S', '', ' '), 'empty'],
    'bad reply-to' => [fn () => $mPlug->mail('a@example.com', 'S', 'x', '', ['reply_to' => 'nope']), 'reply_to'],
] as $label => [$call, $needle]) {
    try {
        $call();
        expect('mail ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('mail ' . $label, $e->getMessage(), $needle);
    }
}
$mBefore = count($mSent);
PluginUsage::record('mailer-p', 'mail.sent', Mailer::MAX_PER_DAY - 2);
try {
    $mPlug->mail('limit@example.com', 'S', 'x');
    $mPlug->mail('limit@example.com', 'S', 'x');
} catch (PluginException) {
}
try {
    $mPlug->mail('limit@example.com', 'S', 'x');
    expect('mail daily limit', false, true);
} catch (PluginException $e) {
    expectContains('mail daily limit', $e->getMessage(), 'limit');
}
Mailer::$transport = static fn (): bool => false;
Database::pdo()->exec("DELETE FROM plugin_usage WHERE plugin_id = 'mailer-p'");
expect('mail reports a refusal from the server', $mPlug->mail('a@example.com', 'S', 'x'), false);
Mailer::$transport = null;
$mNoCap = PluginApi::forPlugin(['id' => 'nomail', 'name' => 'N', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
try {
    $mNoCap->mail('a@example.com', 'S', 'x');
    expect('mail needs the capability', false, true);
} catch (PluginException $e) {
    expectContains('mail needs the capability', $e->getMessage(), 'capability mail');
}

