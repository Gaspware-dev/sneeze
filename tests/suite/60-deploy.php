<?php

declare(strict_types=1);

// Suite file (lines 3935-4199 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Deploy targets ----
// AWS documents this exact request (GET object with a Range header) and its signature.
$awsSig = S3DeployTarget::sign(
    'GET',
    '/test.txt',
    '',
    ['host' => 'examplebucket.s3.amazonaws.com', 'range' => 'bytes=0-9', 'x-amz-content-sha256' => 'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855', 'x-amz-date' => '20130524T000000Z'],
    'e3b0c44298fc1c149afbf4c8996fb92427ae41e4649b934ca495991b7852b855',
    'AKIAIOSFODNN7EXAMPLE',
    'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
    'us-east-1',
    '20130524T000000Z'
);
expect('sigv4 matches the AWS documentation example', $awsSig['signature'], 'f0e8bdb87c964420e857bd35b5d6ed310bd44f0170aba48dd91039c6036bdb41');

expect('secrets round trip', DeploySecrets::open(DeploySecrets::seal(['password' => 'pässword', 'token' => 'abc'])), ['password' => 'pässword', 'token' => 'abc']);
// Windows has no POSIX file modes (chmod only toggles read-only), so modes are checked elsewhere.
$posixModes = DIRECTORY_SEPARATOR === '/';
if ($posixModes) {
    expect('secrets key file is private', substr(sprintf('%o', fileperms(Config::dataDir() . '/deploy.key')), -3), '600');
}
expect('tampered secrets open as empty', DeploySecrets::open(substr(DeploySecrets::seal(['a' => 'b']), 0, -3) . 'AAA'), []);

/** @var list<array<string, mixed>> $deployCalls */
$deployCalls = [];
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
DeployHttp::$handler = static function (array $req) use (&$deployCalls, &$deployReply): array {
    $deployCalls[] = $req;
    return $deployReply($req);
};

// Saved targets keep secrets out of what the studio sees.
$s3 = Deploy::save([
    'type' => 's3', 'name' => 'Bucket', 'auto' => true,
    'config' => ['bucket' => 'my-site', 'region' => 'eu-north-1', 'access_key' => 'AKIATEST', 'secret_key' => 'super-secret-key', 'prefix' => '/www/'],
], null);
expect('s3 target saved', $s3['name'], 'Bucket');
expect('secret is not returned', array_key_exists('secret_key', $s3['config']), false);
expect('secret is reported as set', $s3['secrets_set']['secret_key'], true);
$rawRow = Database::pdo()->query('SELECT config_json, secrets_enc FROM deploy_targets WHERE id = ' . $s3['id'])->fetch();
expect('database holds no plaintext secret', str_contains($rawRow['config_json'] . $rawRow['secrets_enc'], 'super-secret-key'), false);
$kept = Deploy::save(['name' => 'Bucket renamed', 'auto' => true, 'config' => ['bucket' => 'my-site', 'region' => 'eu-north-1', 'access_key' => 'AKIATEST', 'secret_key' => '', 'prefix' => 'www']], $s3['id']);
expect('blank secret keeps the stored one', Deploy::config(Deploy::row($kept['id']))['secret_key'], 'super-secret-key');
$badType = false;
try {
    Deploy::save(['type' => 'carrier-pigeon', 'config' => []], null);
} catch (InvalidArgumentException $e) {
    $badType = true;
}
expect('unknown type rejected', $badType, true);
$missing = '';
try {
    Deploy::save(['type' => 's3', 'config' => ['bucket' => '']], null);
} catch (InvalidArgumentException $e) {
    $missing = $e->getMessage();
}
expectContains('required field enforced', $missing, 'required');

// Publish everything, then deploy to S3: every file goes up once.
$deployPublisher = new Publisher();
$deployCalls = [];
$published = $deployPublisher->publishAll(1);
expect('auto target deploys after publish', $published['deploy'][0]['status'] ?? null, 'ok');
$puts = array_values(array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'PUT'));
expect('every published file was uploaded', count($puts), $published['deploy'][0]['uploaded']);
$indexPut = array_values(array_filter($puts, static fn (array $r): bool => str_ends_with(strtok($r['url'], '?'), '/www/index.html')))[0] ?? null;
expect('upload goes to the bucket and folder', $indexPut['url'] ?? '', 'https://my-site.s3.eu-north-1.amazonaws.com/www/index.html');
expectContains('upload is signed', implode("\n", $indexPut['headers'] ?? []), 'AWS4-HMAC-SHA256 Credential=AKIATEST/');
expectContains('upload has a content type', implode("\n", $indexPut['headers'] ?? []), 'Content-Type: text/html; charset=utf-8');
expect('secret key never goes over the wire', str_contains(json_encode($deployCalls), 'super-secret-key'), false);

// Nothing changed: nothing is sent.
$deployCalls = [];
$again = Deployer::run($s3['id'], 'manual', 1);
expect('unchanged site sends nothing', $deployCalls, []);
expect('unchanged site is reported up to date', $again[0]['message'], 'Already up to date.');

// One page changes: only that file is sent.
$aboutPage = PageRepository::create(['title' => 'Deploy about', 'slug' => 'deploy-about', 'template_id' => (int) $home['template_id']]);
$deployPublisher->publishPage((int) $aboutPage['id'], 1);
$deployCalls = [];
$deployPublisher->publishPage((int) $aboutPage['id'], 1);
expect('republishing identical HTML sends nothing', array_values(array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'PUT')), []);
PageRepository::update((int) $aboutPage['id'], ['title' => 'Deploy about changed']);
$deployCalls = [];
$deployPublisher->publishPage((int) $aboutPage['id'], 1);
$changed = array_values(array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'PUT'));
$changedNames = array_map(static fn (array $r): string => basename(strtok($r['url'], '?')), $changed);
sort($changedNames);
expect('only the changed page and the search index are uploaded', $changedNames, ['deploy-about.html', SiteSearch::FILE]);

// Unpublishing removes the file remotely.
$deployCalls = [];
$deployPublisher->unpublishPage(PageRepository::get((int) $aboutPage['id'], false));
$deletes = array_values(array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'DELETE'));
expect('unpublish deletes the remote file', array_map(static fn (array $r): string => strtok($r['url'], '?'), $deletes), ['https://my-site.s3.eu-north-1.amazonaws.com/www/deploy-about.html']);
expect('deleted file leaves the state', array_key_exists('deploy-about.html', Deployer::state($s3['id'])), false);

// A failing file is retried, others still go up.
file_put_contents($siteRoot . '/robots.txt', "User-agent: *\nDisallow:\n");
$deployReply = static fn (array $req): array => str_ends_with(strtok($req['url'], '?'), 'robots.txt')
    ? ['status' => 500, 'headers' => [], 'body' => '<Error><Code>InternalError</Code><Message>try later super-secret-key</Message></Error>', 'error' => '', 'errno' => 0]
    : ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
$partial = Deployer::run($s3['id'], 'manual', 1);
expect('one failed file makes the run partial', $partial[0]['status'], 'partial');
$partialLog = Deployer::logEntry($partial[0]['log_id']);
expect('failure is in the log with its path', $partialLog['details']['files'][0]['path'] ?? '', 'robots.txt');
expect('secrets are redacted from the log', str_contains(json_encode($partialLog), 'super-secret-key'), false);
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
$deployCalls = [];
$retry = Deployer::run($s3['id'], 'manual', 1);
expect('failed file is retried next run', array_map(static fn (array $r): string => basename(strtok($r['url'], '?')), $deployCalls), ['robots.txt']);
expect('retry succeeds', $retry[0]['status'], 'ok');

// Redeploy all ignores the saved state.
$deployCalls = [];
$fullRun = Deployer::run($s3['id'], 'manual', 1, true);
expect('full run sends every file', $fullRun[0]['uploaded'], count(Deployer::fileSet()));

// A broken target must not break publishing, and bad credentials stop the run early.
$deployReply = static fn (array $req): array => ['status' => 403, 'headers' => [], 'body' => '<Error><Code>SignatureDoesNotMatch</Code><Message>nope</Message></Error>', 'error' => '', 'errno' => 0];
PageRepository::update((int) $aboutPage['id'], ['title' => 'Deploy about again']);
$deployCalls = [];
$broken = $deployPublisher->publishPage((int) $aboutPage['id'], 1);
expect('publish still succeeds when deploy fails', $broken['ok'], true);
expect('deploy failure is reported', $broken['deploy'][0]['status'], 'failed');
expect('bad credentials stop after one request', count($deployCalls), 1);
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
Deploy::save(['name' => 'Bucket renamed', 'auto' => false, 'config' => ['bucket' => 'my-site', 'region' => 'eu-north-1', 'access_key' => 'AKIATEST', 'prefix' => 'www']], $s3['id']);
expect('auto off means publish does not deploy', array_key_exists('deploy', $deployPublisher->publishPage((int) $aboutPage['id'], 1)), false);

// Moving to another bucket folder forgets what the old one had.
Deploy::save(['name' => 'Bucket renamed', 'auto' => false, 'config' => ['bucket' => 'my-site', 'region' => 'eu-north-1', 'access_key' => 'AKIATEST', 'prefix' => 'other']], $s3['id']);
expect('changing the destination clears the state', Deployer::state($s3['id']), []);

// Test connection.
$deployCalls = [];
expect('s3 test ok', Deploy::instance($s3['id'])->test(), 'Connected to bucket my-site.');
expectContains('s3 test lists with the folder prefix', $deployCalls[0]['url'], 'list-type=2');
$deployReply = static fn (array $req): array => ['status' => 403, 'headers' => [], 'body' => '<Error><Code>AccessDenied</Code><Message>Access Denied</Message></Error>', 'error' => '', 'errno' => 0];
$denied = '';
try {
    Deploy::instance($s3['id'])->test();
} catch (DeployException $e) {
    $denied = $e->getMessage();
}
expectContains('s3 test explains the failure', $denied, 'AccessDenied');
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
Deploy::remove($s3['id']);
expect('removing a target removes its state', (int) Database::pdo()->query('SELECT COUNT(*) FROM deploy_files')->fetchColumn(), 0);

// Netlify: Netlify names the digests it is missing, and only those are uploaded.
$netlify = Deploy::save(['type' => 'netlify', 'name' => 'Netlify', 'auto' => false, 'config' => ['site_id' => 'abc-123', 'token' => 'nfp_secret_token']], null);
$allFiles = Deployer::fileSet();
$firstPath = array_key_first($allFiles);
$needed = $allFiles[$firstPath]['sha1'];
$deployCalls = [];
$deployReply = static function (array $req) use ($needed): array {
    if ($req['method'] === 'POST') {
        return ['status' => 200, 'headers' => [], 'body' => json_encode(['id' => 'dep1', 'required' => [$needed], 'deploy_ssl_url' => 'https://dep1--abc.netlify.app']), 'error' => '', 'errno' => 0];
    }
    return ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
};
$nRun = Deployer::run($netlify['id'], 'manual', 1)[0];
expect('netlify run ok', $nRun['status'], 'ok');
$digestBody = json_decode($deployCalls[0]['body'], true);
expect('netlify gets a digest for every file', array_keys($digestBody['files']), array_map(static fn (string $p): string => '/' . $p, array_keys($allFiles)));
expect('netlify header carries the token', in_array('Authorization: Bearer nfp_secret_token', $deployCalls[0]['headers'], true), true);
$nPuts = array_values(array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'PUT'));
expect('netlify uploads only the file it asked for', count($nPuts) >= 1 && count($nPuts) <= count(array_filter($allFiles, static fn (array $f): bool => $f['sha1'] === $needed)), true);
expect('netlify unchanged files count as skipped', $nRun['uploaded'] + $nRun['skipped'] >= count($allFiles), true);
expect('netlify state holds every file', count(Deployer::state($netlify['id'])), count($allFiles));
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => json_encode(['name' => 'my-site']), 'error' => '', 'errno' => 0];
expect('netlify test ok', Deploy::instance($netlify['id'])->test(), 'Connected to Netlify site my-site.');
Deploy::remove($netlify['id']);

// GitHub: one commit per deploy through blobs, a tree and a ref update.
$gh = Deploy::save(['type' => 'github', 'name' => 'GitHub', 'auto' => false, 'config' => ['repo' => 'acme/site', 'branch' => 'gh-pages', 'token' => 'ghp_secret', 'folder' => 'docs']], null);
$deployCalls = [];
$deployReply = static function (array $req): array {
    $ok = static fn (int $s, array $b): array => ['status' => $s, 'headers' => [], 'body' => json_encode($b), 'error' => '', 'errno' => 0];
    $u = $req['url'];
    if ($req['method'] === 'GET' && str_contains($u, '/git/ref/heads/')) {
        return $ok(200, ['object' => ['sha' => 'c0']]);
    }
    if ($req['method'] === 'GET' && str_contains($u, '/git/commits/')) {
        return $ok(200, ['tree' => ['sha' => 't0']]);
    }
    if (str_contains($u, '/git/blobs')) {
        return $ok(201, ['sha' => sha1($req['body'])]);
    }
    if (str_contains($u, '/git/trees')) {
        return $ok(201, ['sha' => 't1']);
    }
    if (str_contains($u, '/git/commits')) {
        return $ok(201, ['sha' => 'abcdef1234']);
    }
    if ($req['method'] === 'PATCH') {
        return $ok(200, []);
    }
    return $ok(200, ['permissions' => ['push' => true]]);
};
$gRun = Deployer::run($gh['id'], 'manual', 1)[0];
expect('github run ok', $gRun['status'], 'ok');
$gTree = null;
foreach ($deployCalls as $c) {
    if (str_contains($c['url'], '/git/trees')) {
        $gTree = json_decode($c['body'], true);
        break;
    }
}
expect('github tree builds on the branch tree', $gTree['base_tree'] ?? '', 't0');
expect('github files go under the folder', str_starts_with($gTree['tree'][0]['path'] ?? '', 'docs/'), true);
$gLast = end($deployCalls);
expect('github moves the branch last', $gLast['method'], 'PATCH');
expect('github header carries the token', in_array('Authorization: Bearer ghp_secret', $gLast['headers'], true), true);
Deploy::remove($gh['id']);

// Scheduled backups: local retention, off-site copy, remote retention.
$bk = Deploy::save(['type' => 's3', 'purpose' => 'backup', 'name' => 'Offsite', 'config' => ['bucket' => 'bk', 'region' => 'eu-north-1', 'access_key' => 'AKIA', 'secret_key' => 'shh']], null);
expect('backup target has its own purpose', $bk['purpose'], 'backup');
expect('site target list leaves backup targets out', in_array($bk['id'], array_column(Deploy::all(), 'id'), true), false);
expect('backup targets list has it', array_column(Deploy::all('backup'), 'id'), [$bk['id']]);
$nlBackup = '';
try {
    Deploy::save(['type' => 'netlify', 'purpose' => 'backup', 'config' => ['site_id' => 'x', 'token' => 'y']], null);
} catch (InvalidArgumentException $e) {
    $nlBackup = $e->getMessage();
}
expectContains('netlify cannot hold backups', $nlBackup, 'S3 or SFTP');
expect('no backup is due while off', BackupSchedule::due(), false);
$sched = BackupSchedule::save(['frequency' => 'daily', 'keep' => 2, 'target_id' => $bk['id']]);
expect('schedule saved', [$sched['frequency'], $sched['keep'], $sched['target_id']], ['daily', 2, $bk['id']]);
expect('first backup is due', BackupSchedule::due(), true);
$deployCalls = [];
$deployReply = static fn (array $req): array => ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
$b1 = BackupSchedule::run('manual', 1);
expect('backup ok', $b1['ok'], true);
expect('backup zip exists', is_file(Config::dataDir() . '/scheduled-backups/' . $b1['name']), true);
expect('backup went off-site', $b1['offsite']['status'], 'ok');
expect('uploaded with PUT', in_array('PUT', array_column($deployCalls, 'method'), true), true);
expect('no backup is due right after one', BackupSchedule::due(), false);
expect('due again a day later', BackupSchedule::due(time() + 86400), true);
BackupSchedule::run('manual', 1);
BackupSchedule::run('manual', 1);
expect('local retention keeps 2', count(BackupSchedule::list()), 2);
expect('oldest backup name is not kept', in_array($b1['name'], array_column(BackupSchedule::list(), 'name'), true), false);
$deletes = array_filter($deployCalls, static fn (array $r): bool => $r['method'] === 'DELETE');
expect('older remote copies are deleted', count($deletes) >= 1, true);
expect('path guard', BackupSchedule::path('../sneeze.db'), null);
Deploy::remove($bk['id']);
expect('removing the target clears it from the schedule', BackupSchedule::settings()['target_id'], null);
BackupSchedule::save(['frequency' => 'off']);
foreach (BackupSchedule::list() as $f) {
    @unlink(Config::dataDir() . '/scheduled-backups/' . $f['name']);
}

// Studio accessibility basics that are easy to regress in the static markup.
// source-check: guards front-end/markup text that has no PHP behaviour to call
$adminView = (string) preg_replace('/<\?.*?\?>/s', '', (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php'));
expect('studio has a skip link to the main region', str_contains($adminView, 'class="skip-link" href="#studio-main"') && str_contains($adminView, 'id="studio-main" role="main"'), true);
expect('every modal close button is named', preg_match('/data-close-modal>/', $adminView), 0);
expect('every modal has a heading to name it', substr_count($adminView, '<dialog class="contact-modal"') <= substr_count($adminView, 'contact-modal__title'), true);
expect('buttons never lack a type', preg_match('/<button(?![^>]*\btype=)[^>]*>/', $adminView), 0);
expect('images in the studio have alt text', preg_match('/<img(?![^>]*\balt=)[^>]*>/', $adminView), 0);

