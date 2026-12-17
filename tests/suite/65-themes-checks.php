<?php

declare(strict_types=1);

// Suite file (lines 4200-4431 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Starter themes and the sample site.
expect('four starter themes', array_column(Starter::themes(), 'id'), ['daylight', 'midnight', 'riso', 'heritage']);
expect('one is dark', count(array_filter(Starter::themes(), static fn (array $t): bool => $t['mode'] === 'dark')), 1);
foreach (Starter::themes() as $theme) {
    expect('starter pack validates: ' . $theme['id'], is_array(ThemePack::validate(Starter::pack($theme['id']))), true);
}
$before = (int) Database::pdo()->query('SELECT COUNT(*) FROM pages')->fetchColumn();
$applied = Starter::apply('midnight', true);
expect('midnight sets the brand colour', DesignRepository::tokens()['color']['brand'], '#f5b84b');
expect('only missing sample pages are added', count($applied['pages']) === (int) Database::pdo()->query('SELECT COUNT(*) FROM pages')->fetchColumn() - $before, true);
expect('journal page exists', (int) Database::pdo()->query("SELECT COUNT(*) FROM pages WHERE slug = 'journal'")->fetchColumn(), 1);
expect('all sample slugs exist afterwards', (int) Database::pdo()->query("SELECT COUNT(*) FROM pages WHERE slug IN ('services','contact','journal')")->fetchColumn(), 3);
expect('new sample pages are drafts', (int) Database::pdo()->query("SELECT COUNT(*) FROM pages WHERE slug = 'journal' AND status = 'draft'")->fetchColumn(), 1);
expect('journal has its blocks', (int) Database::pdo()->query("SELECT COUNT(*) FROM page_blocks WHERE page_id = (SELECT id FROM pages WHERE slug = 'journal')")->fetchColumn(), 3);
expect('sample pages are not added twice', Starter::apply('daylight', true)['pages'], []);
expect('switching replaces the starter stylesheet', (int) Database::pdo()->query("SELECT COUNT(*) FROM stylesheets WHERE name = 'Starter theme'")->fetchColumn(), 1);
expect('daylight tokens now apply', DesignRepository::tokens()['color']['brand'], '#2563eb');
$unknown = '';
try {
    Starter::apply('nope', false);
} catch (InvalidArgumentException $e) {
    $unknown = $e->getMessage();
}
expectContains('unknown starter is refused', $unknown, 'Unknown starter');

// A schema step that fails half-way leaves nothing behind and does not move the version.
$mem = new PDO('sqlite::memory:', null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$mem->exec('PRAGMA user_version = 5');
$stepError = '';
try {
    Database::runStep($mem, 6, static function (PDO $db): void {
        $db->exec('CREATE TABLE half_done (id INTEGER)');
        $db->exec('ALTER TABLE does_not_exist ADD COLUMN x TEXT');
    });
} catch (RuntimeException $e) {
    $stepError = $e->getMessage();
}
expectContains('failed step says it was rolled back', $stepError, 'rolled back');
expect('half-made table is gone', (int) $mem->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'half_done'")->fetchColumn(), 0);
expect('version did not move', (int) $mem->query('PRAGMA user_version')->fetchColumn(), 5);
expect('connection is usable after rollback', $mem->inTransaction(), false);
Database::runStep($mem, 6, static function (PDO $db): void {
    $db->exec('CREATE TABLE made (id INTEGER)');
});
expect('good step commits', [(int) $mem->query('PRAGMA user_version')->fetchColumn(), (int) $mem->query("SELECT COUNT(*) FROM sqlite_master WHERE name = 'made'")->fetchColumn()], [6, 1]);

// FTP / SFTP URLs, authentication and deletes.
$ftp = Deploy::save(['type' => 'ftp', 'name' => 'Host', 'config' => ['host' => 'ftp.example.com', 'username' => 'bob', 'password' => 'p@ss:word', 'remote_path' => '/public_html', 'security' => 'explicit']], null);
$deployCalls = [];
$deployReply = static fn (array $req): array => ['status' => 0, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
Deployer::run($ftp['id'], 'manual', 1);
$ftpUp = array_values(array_filter($deployCalls, static fn (array $r): bool => isset($r['file'])));
expect('ftp uploads use an absolute path', str_starts_with($ftpUp[0]['url'], 'ftp://ftp.example.com:21//public_html/'), true);
expect('ftp sends the login', $ftpUp[0]['userpwd'], 'bob:p@ss:word');
expect('ftp asks for TLS', array_key_exists('CURLOPT_USE_SSL', $ftpUp[0]['curl']), true);
expect('ftp creates missing folders', $ftpUp[0]['curl']['CURLOPT_FTP_CREATE_MISSING_DIRS'], 1);
unlink($siteRoot . '/robots.txt');
$deployCalls = [];
Deployer::run($ftp['id'], 'manual', 1);
$ftpDel = array_values(array_filter($deployCalls, static fn (array $r): bool => !empty($r['quote'])));
expect('ftp deletes removed files', $ftpDel[0]['quote'] ?? null, ['DELE /public_html/robots.txt']);
Deploy::remove($ftp['id']);

$sftp = Deploy::save(['type' => 'sftp', 'name' => 'SSH', 'config' => ['host' => 'example.com', 'port' => 2222, 'username' => 'bob', 'password' => '', 'host_key_md5' => str_repeat('0f', 16), 'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----", 'remote_path' => 'www']], null);
$deployCalls = [];
$sftpTarget = Deploy::instance($sftp['id']);
$sftpTarget->test();
expect('sftp lists the home-relative folder', $deployCalls[0]['url'], 'sftp://example.com:2222/~/www/');
$keyFile = $deployCalls[0]['curl']['CURLOPT_SSH_PRIVATE_KEYFILE'];
expect('sftp key goes to a temp file', is_file($keyFile), true);
if ($posixModes) {
    expect('sftp key temp file is private', substr(sprintf('%o', fileperms($keyFile)), -3), '600');
}
unset($sftpTarget);
expect('sftp key file is removed afterwards', is_file($keyFile), false);
Deploy::remove($sftp['id']);

// Plugins add target types.
final class FakeDeployTarget implements DeployTarget
{
    public static array $sent = [];

    public static function describe(): array
    {
        return ['type' => 'fake-host', 'label' => 'Fake host', 'summary' => 'Test double.', 'incremental' => true, 'fields' => [
            ['key' => 'url', 'label' => 'URL', 'type' => 'text', 'required' => true],
            ['key' => 'key', 'label' => 'Key', 'type' => 'secret', 'required' => true],
        ]];
    }

    public function __construct(private array $config)
    {
    }

    public function test(): string
    {
        return 'Fake ok ' . $this->config['url'];
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
        foreach ($plan->upload as $path) {
            self::$sent[] = $path;
            $report->uploaded($path, $plan->files[$path]['size']);
        }
        foreach ($plan->delete as $path) {
            $report->deleted($path);
        }
    }
}
$deployApi = PluginApi::forPlugin(['id' => 'deployer', 'version' => '1', 'capabilities' => ['deploy']], $installDir);
$deployApi->deployTarget(FakeDeployTarget::class);
expect('plugin type is listed', in_array('fake-host', array_column(Deploy::typeCatalog(), 'type'), true), true);
$taken = false;
try {
    $deployApi->deployTarget(FakeDeployTarget::class);
} catch (PluginException $e) {
    $taken = true;
}
expect('plugin type id cannot be registered twice', $taken, true);
$noCap = PluginApi::forPlugin(['id' => 'nocap', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
$threwDeploy = false;
try {
    $noCap->deployTarget(FakeDeployTarget::class);
} catch (PluginException $e) {
    $threwDeploy = true;
}
expect('deployTarget needs the deploy capability', $threwDeploy, true);
$notTarget = false;
try {
    $deployApi->deployTarget(stdClass::class);
} catch (PluginException $e) {
    $notTarget = true;
}
expect('deployTarget rejects other classes', $notTarget, true);
PluginHooks::listen(PluginHooks::DEPLOY_FILES, static fn (array $paths): array => array_merge($paths, ['api3/extra.txt', '../escape.txt', '.hidden']), 10, 'deployer', 'filter');
$siteApi = PluginApi::forPlugin(['id' => 'extra', 'version' => '1', 'capabilities' => ['site.write']], $installDir);
$siteApi->writeSiteFile('api3/extra.txt', 'extra');
$withExtra = Deployer::fileSet();
expect('deploy.files adds a plugin file', isset($withExtra['api3/extra.txt']), true);
expect('deploy.files cannot escape the site root', array_key_exists('../escape.txt', $withExtra) || array_key_exists('.hidden', $withExtra), false);
$fake = Deploy::save(['type' => 'fake-host', 'name' => 'Fake', 'auto' => false, 'config' => ['url' => 'https://x.test', 'key' => 'k']], null);
$fakeRun = Deployer::run($fake['id'], 'manual', 1)[0];
expect('plugin target runs', [$fakeRun['status'], $fakeRun['uploaded'] > 0], ['ok', true]);
expect('plugin target test', Deploy::instance($fake['id'])->test(), 'Fake ok https://x.test');
Deploy::forgetPlugin('deployer');
expect('plugin type is gone with its plugin', in_array('fake-host', array_column(Deploy::typeCatalog(), 'type'), true), false);
$orphan = Deployer::run($fake['id'], 'manual', 1)[0];
expect('target of a missing plugin fails cleanly', $orphan['status'], 'failed');
Deploy::remove($fake['id']);
$siteApi->removeSiteFile('api3/extra.txt');
DeployHttp::$handler = null;
expect('deploy log is capped and readable', count(Deployer::log(null, 5)) <= 5, true);
PluginHooks::reset();

// Broken link check
$linkCheck = new LinkChecker();
$linkPage = PageRepository::get((int) PageRepository::active()[0]['id'], false);
$linkMedia = addMediaFile('x', 'ok.txt', 'text/plain');
$linkHtml = '<a href="index.html">ok</a><a href="#top">anchor</a><a href="https://example.com/x">ext</a>'
    . '<a href="mailto:a@b.c">mail</a><a href="no-such-page.html">missing</a>'
    . '<a href="no-such-page.html#again">dup</a><img src="/api/media/file/' . $linkMedia['id'] . '">'
    . '<img src="/api/media/file/999999"><a href="files/gone.pdf">pdf</a>';
$linkIssues = $linkCheck->checkHtml($linkHtml, 'index');
expect('link check issue types', array_column($linkIssues, 'type'), [
    LinkChecker::MISSING_PAGE, LinkChecker::MISSING_MEDIA, LinkChecker::MISSING_FILE,
]);
$archivedLink = PageRepository::create(['title' => 'Linkcheck archived', 'slug' => 'linkcheck-archived']);
PageRepository::archive((int) $archivedLink['id']);
$archivedIssues = (new LinkChecker())->checkHtml('<a href="/linkcheck-archived.html">x</a>', 'index');
expect('link check archived page', array_column($archivedIssues, 'type'), [LinkChecker::ARCHIVED_PAGE]);
expect('link check page result', $linkCheck->checkPage((int) $linkPage['id'])['slug'], $linkPage['slug']);

// Accessibility check
$a11y = new AccessibilityChecker();
$located = $a11y->checkHtml('<html lang="en"><body><div data-sneeze-block="7"><img src="a.png"><p>x</p><img src="b.png"></div></body></html>');
expect('a11y issues name their block and element', [$located[1]['block'] ?? null, $located[1]['locator'] ?? null], ['7', 'img:1']);
$a11yIssues = $a11y->checkHtml('<html><body><h1>A</h1><h3>Skip</h3><img src="a.png"><img src="b.png" alt="">'
    . '<a href="/x"></a><a href="/y">click here</a><button></button><input name="q">'
    . '<label for="e">E</label><input id="e" name="e"><p style="color:#999;background-color:#fff">low</p>'
    . '<p style="color:#000;background-color:#fff">fine</p></body></html>');
expect('a11y issue types', array_column($a11yIssues, 'type'), [
    AccessibilityChecker::MISSING_LANG, AccessibilityChecker::SKIPPED_HEADING, AccessibilityChecker::MISSING_ALT,
    AccessibilityChecker::EMPTY_LINK, AccessibilityChecker::VAGUE_LINK, AccessibilityChecker::EMPTY_BUTTON,
    AccessibilityChecker::UNLABELLED_FIELD, AccessibilityChecker::LOW_CONTRAST,
]);
expect('a11y clean html', $a11y->checkHtml('<html lang="en"><body><h1>A</h1><h2>B</h2><img src="a" alt="x"></body></html>'), []);
expect('a11y page result', $a11y->checkPage((int) $linkPage['id'])['slug'], $linkPage['slug']);

// Scheduled publish / unpublish
$schedPage = PageRepository::create(['title' => 'Sched', 'slug' => 'sched-test', 'template_id' => (int) $home['template_id']]);
$schedId = (int) $schedPage['id'];
$schedSite = Config::siteRoot() . '/sched-test.html';
expect('schedule normalizes offsets', Scheduler::normalize('2030-01-01T12:00:00+02:00'), '2030-01-01 10:00:00');
expect('schedule empty clears', Scheduler::normalize(' '), null);
$sched = PageRepository::update($schedId, ['publish_at' => '2030-01-01T10:00:00Z', 'unpublish_at' => '2030-02-01T10:00:00Z']);
expect('schedule saved', [$sched['publish_at'], $sched['unpublish_at']], ['2030-01-01 10:00:00', '2030-02-01 10:00:00']);
$utc = new DateTimeZone('UTC');
$r = Scheduler::run('test', new DateTimeImmutable('2029-12-31 00:00:00', $utc));
expect('schedule not due', [$r['published'], $r['unpublished'], is_file($schedSite)], [[], [], false]);
$r = Scheduler::run('test', new DateTimeImmutable('2030-01-01 10:00:01', $utc));
expect('schedule publishes when due', [$r['published'], is_file($schedSite)], [[$schedId], true]);
$sched = PageRepository::get($schedId, false);
expect('publish_at cleared, unpublish_at kept', [$sched['publish_at'], $sched['unpublish_at'], $sched['status']], [null, '2030-02-01 10:00:00', 'published']);
$r = Scheduler::run('test', new DateTimeImmutable('2030-02-01 10:00:00', $utc));
$sched = PageRepository::get($schedId, false);
expect('schedule unpublishes when due', [$r['unpublished'], is_file($schedSite), $sched['status'], $sched['unpublish_at']], [[$schedId], false, 'draft', null]);
$schedTicks = [];
PluginHooks::listen(PluginHooks::SCHEDULER_RUN, static function (array $context) use (&$schedTicks): void {
    $schedTicks[] = $context;
}, 10, 'scheduler-run-test', 'action');
$r = Scheduler::run('cli', new DateTimeImmutable('2030-06-01 08:30:15', $utc));
expect('scheduler.run fires when nothing is due', count($schedTicks), 1);
expect('scheduler.run context', [$schedTicks[0]['source'], $schedTicks[0]['now'], $schedTicks[0]['published'], $schedTicks[0]['unpublished'], $schedTicks[0]['errors']], ['cli', '2030-06-01 08:30:15', [], [], []]);
PageRepository::update($schedId, ['publish_at' => '2030-07-01T00:00:00Z', 'unpublish_at' => null]);
Scheduler::run('http', new DateTimeImmutable('2030-07-01 00:00:05', $utc));
expect('scheduler.run reports what it published', [count($schedTicks), $schedTicks[1]['source'], $schedTicks[1]['published']], [2, 'http', [$schedId]]);
PluginHooks::listen(PluginHooks::SCHEDULER_RUN, static function (array $context): void {
    throw new RuntimeException('tick failed');
}, 5, 'scheduler-throws-test', 'action');
$r = Scheduler::run('cli', new DateTimeImmutable('2030-07-01 00:01:00', $utc));
expect('scheduler.run survives a throwing listener', [count($schedTicks), $r['errors']], [3, []]);
PluginHooks::forget('scheduler-run-test');
PluginHooks::forget('scheduler-throws-test');
PageRepository::update($schedId, ['publish_at' => null, 'unpublish_at' => null]);
$r = Scheduler::run('test', new DateTimeImmutable('2031-01-01 00:00:00', $utc));
expect('schedule idle once cleared', [$r['published'], $r['unpublished'], $r['errors']], [[], [], []]);
expectRejected('schedule rejects unpublish before publish', $installDir, "PageRepository::update({$schedId}, ['publish_at' => '2030-03-01T00:00:00Z', 'unpublish_at' => '2030-02-01T00:00:00Z']);", 'after the publish');
Config::set('cron_token', '');
$tok = Scheduler::token();
expect('cron token generated', [strlen($tok), Scheduler::checkToken($tok), Scheduler::checkToken('nope'), Scheduler::checkToken('')], [48, true, false, false]);

