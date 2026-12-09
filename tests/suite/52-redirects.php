<?php

declare(strict_types=1);

// Suite file (lines 3589-3678 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Redirects manager ----
@unlink(ServerConfig::htaccessPath());
Database::pdo()->exec('DELETE FROM redirects');
$rd = Redirects::upsert('/old-page.html/', '/new-page', 301, 'manual', null, false);
expect('redirect from normalised', $rd['row']['from_path'], '/old-page');
expect('redirect created', $rd['created'], true);
expect('redirect to a full url', Redirects::upsert('https://shop.test/legacy?x=1', 'https://example.com/a', 302)['row']['from_path'], '/legacy');
expect('redirect gone has empty target', Redirects::upsert('/gone', 'ignored', 410)['row']['to_url'], '');
foreach ([['/x', '/x', 301], ['', '/y', 301], ['/a b', '/y', 301], ['/../etc', '/y', 301], ['/z', '', 301], ['/z', 'javascript:alert(1)', 301], ['/z', '/y', 303], ['/', '/y', 301]] as [$f, $t, $c]) {
    $threw = false;
    try {
        Redirects::upsert($f, $t, $c);
    } catch (InvalidArgumentException) {
        $threw = true;
    }
    expect("redirect rejects {$f}|{$t}|{$c}", $threw, true);
}
$dupe = false;
try {
    Redirects::upsert('/old-page', '/elsewhere', 301, 'manual', null, false);
} catch (InvalidArgumentException) {
    $dupe = true;
}
expect('redirect duplicate refused when not replacing', $dupe, true);
$blockText = Redirects::htaccessBlock();
expectContains('block has marker', $blockText, Redirects::BEGIN);
expectContains('block exact match rule', $blockText, 'RedirectMatch 301 ^/old-page(?:\.html)?/?$ /new-page');
expectContains('block gone rule', $blockText, 'RedirectMatch 410 ^/gone(?:\.html)?/?$' . "\n");
expect('block validates', ServerConfig::validate($blockText)['errors'], []);
$parsedRd = ServerConfig::parse($blockText);
expect('block parses for other servers', count($parsedRd['redirects']), 3);
expect('block merge keeps other rules', Redirects::mergeBlock("ErrorDocument 404 /404.html\n", $blockText), "ErrorDocument 404 /404.html\n\n" . $blockText);
expect('block merge replaces in place', Redirects::mergeBlock("A\n\n" . $blockText . "B\n", Redirects::BEGIN . "\nX\n" . Redirects::END . "\n"), "A\n\n" . Redirects::BEGIN . "\nX\n" . Redirects::END . "\nB\n");
expect('block merge removes', Redirects::mergeBlock("A\n\n" . $blockText . "B\n", ''), "A\n\nB\n");

$csvReport = Redirects::importCsv("from,to,status\n/csv-a,/csv-b\n/csv-c,/csv-d,308\n\"/csv e\",/x\n/gone,/back,301\n");
expect('csv counts', [$csvReport['added'], $csvReport['updated'], count($csvReport['skipped'])], [2, 1, 1]);
expect('csv skip names the line', $csvReport['skipped'][0]['line'], 4);
$csvOut = Redirects::toCsv();
expectContains('csv export header', $csvOut, "from,to,status\n");
expectContains('csv export row', $csvOut, "/csv-a,/csv-b,301\n");
expectContains('csv replace row', $csvOut, "/gone,/back,301\n");
$tab = Redirects::importCsv("/t1\t/t2\n");
expect('csv tab separated', $tab['added'], 1);
expect('csv semicolon separated', Redirects::importCsv("/s1;/s2;302\n")['added'], 1);

$syncRd = Redirects::sync();
expect('sync ok', $syncRd['ok'], true);
$htRd = (string) file_get_contents(ServerConfig::htaccessPath());
expectContains('sync wrote block', $htRd, 'RedirectMatch 301 ^/csv-a');
Redirects::delete((int) Redirects::all()[0]['id']);
Database::pdo()->exec('DELETE FROM redirects');
Redirects::sync();
expect('sync removes empty block', str_contains((string) file_get_contents(ServerConfig::htaccessPath()), 'RedirectMatch'), false);

// A page rename adds a real redirect and collapses chains
$rnHome = PageRepository::get((int) $home['id']);
$rnPage = PageRepository::create(['title' => 'Chain page', 'slug' => 'chain-a', 'template_id' => $rnHome['template_id']]);
$rnId = (int) $rnPage['id'];
$rnPublisher = new Publisher();
Config::set('site_root', $serverRoot);
$rnPublisher->publishPage($rnId);
Redirects::upsert('/external-old', '/chain-a.html', 301);
PageRepository::update($rnId, ['slug' => 'chain-b']);
$rnPublisher->publishPage($rnId);
$rnRows = array_column(Redirects::all(), null, 'from_path');
expect('rename adds redirect', $rnRows['/chain-a']['to_url'] ?? null, '/chain-b.html');
expect('rename redirect is 301 from rename', [$rnRows['/chain-a']['status'] ?? 0, $rnRows['/chain-a']['source'] ?? ''], [301, 'rename']);
expect('rename repoints earlier redirects', $rnRows['/external-old']['to_url'] ?? null, '/chain-b.html');
expectContains('rename writes .htaccess', (string) file_get_contents(ServerConfig::htaccessPath()), 'RedirectMatch 301 ^/chain-a(?:\.html)?/?$ /chain-b.html');
$shadow = false;
try {
    Redirects::upsert('/chain-b', '/elsewhere');
} catch (InvalidArgumentException) {
    $shadow = true;
}
expect('redirect cannot shadow a live page', $shadow, true);
PageRepository::update($rnId, ['slug' => 'chain-a']);
$rnPublisher->publishPage($rnId);
expect('moving back drops redirect from live address', array_key_exists('/chain-a', array_column(Redirects::all(), null, 'from_path')), false);
$rnDel = PageRepository::update($rnId, ['slug' => 'chain-c']);
$rnPublisher->publishPage($rnId, null, Publisher::OLD_SLUG_DELETE);
expect('delete action still adds a 301', (array_column(Redirects::all(), null, 'from_path')['/chain-a']['to_url'] ?? null), '/chain-c.html');
Database::pdo()->exec('DELETE FROM redirects');
Redirects::sync();

ServerConfig::$fetcher = null;
unset($_SERVER['SERVER_SOFTWARE'], $_SERVER['HTTP_HOST'], $_SERVER['SERVER_PORT']);
Config::set('site_root', $savedSiteRoot);

