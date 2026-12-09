<?php

declare(strict_types=1);

// Suite file (lines 1526-1837 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Revision browser and rollback
$rollPage = PageRepository::create([
    'title' => 'Rollback v1',
    'slug' => 'rollback-test',
    'template_id' => $home['template_id'],
]);
$rollId = (int) $rollPage['id'];
expect('no revisions before publish', PageRepository::revisions($rollId), []);
(new Publisher())->publishPage($rollId);
$firstLive = file_get_contents($siteRoot . '/rollback-test.html') ?: '';
expectContains('rollback v1 live', $firstLive, 'Rollback v1');
$quoteNode = fn (string $text): array => [
    'block_type_id' => (int) $quoteType['id'],
    'slot' => 'content',
    'data' => ['quote' => $text],
    'children' => [],
];
PageRepository::update($rollId, ['blocks' => [$quoteNode('<p>First words</p>')]]);
(new Publisher())->publishPage($rollId);
// Re-read the v1 file after the block was added.
$firstLive = file_get_contents($siteRoot . '/rollback-test.html') ?: '';
expectContains('rollback v1 has block', $firstLive, 'First words');
Database::pdo()->exec("DELETE FROM page_revisions WHERE page_id = $rollId AND id < (SELECT MAX(id) FROM page_revisions WHERE page_id = $rollId)");
PageRepository::update($rollId, [
    'title' => 'Rollback v2',
    'seo_description' => 'Second description',
    'blocks' => [$quoteNode('<p>Second words</p>'), $quoteNode('<p>Extra block</p>')],
]);
(new Publisher())->publishPage($rollId);
$secondLive = file_get_contents($siteRoot . '/rollback-test.html') ?: '';
expectContains('rollback v2 live', $secondLive, 'Rollback v2');

$revs = PageRepository::revisions($rollId);
expect('two revisions listed', count($revs), 2);
expect('revisions newest first', $revs[0]['id'] > $revs[1]['id'], true);
expect('revision list omits html', array_key_exists('html', $revs[0]), false);
expect('revision bytes', $revs[0]['bytes'], strlen($secondLive));
expect('revision page id', $revs[1]['page_id'], $rollId);
$oldRev = PageRepository::revision($rollId, $revs[1]['id']);
expect('revision html matches first publish', $oldRev['html'], $firstLive);
expect('revision lists saved draft', $revs[1]['has_draft'], true);
expect('revision snapshot title', $oldRev['snapshot']['page']['title'] ?? null, 'Rollback v1');
expect('revision snapshot blocks', count($oldRev['snapshot']['blocks'] ?? []), 1);
expect('revision snapshot has no block ids', array_key_exists('id', $oldRev['snapshot']['blocks'][0] ?? []), false);
expect('revision snapshot keeps no slug', array_key_exists('slug', $oldRev['snapshot']['page'] ?? []), false);

$rolled = (new Publisher())->restoreRevision($rollId, $revs[1]['id'], null);
expect('rollback ok', $rolled['ok'], true);
expect('rollback path', $rolled['path'], 'rollback-test.html');
expect('rollback restored id', $rolled['restored_revision'], $revs[1]['id']);
expect('rollback writes snapshot', file_get_contents($siteRoot . '/rollback-test.html'), $firstLive);
expect('rollback adds a revision', count($rolled['revisions']), 3);
expect('rollback revision is newest', PageRepository::revision($rollId, $rolled['revisions'][0]['id'])['html'], $firstLive);
expect('rollback reports draft restored', $rolled['draft_restored'], true);
expect('rollback skipped nothing', $rolled['skipped_blocks'], 0);
$rolledPage = PageRepository::get($rollId);
expect('rollback restores draft title', $rolledPage['title'], 'Rollback v1');
expect('rollback restores draft settings', $rolledPage['seo_description'], '');
expect('rollback restores block count', count($rolledPage['blocks']), 1);
expectContains('rollback restores block data', $rolledPage['blocks'][0]['data']['quote'] ?? '', 'First words');
expect('rollback keeps slug', $rolledPage['slug'], 'rollback-test');
expect('rollback revision keeps draft', PageRepository::revisions($rollId)[0]['has_draft'], true);
expect('rollback marks published', $rolled['page']['status'], 'published');
$rollBackups = glob(Config::dataDir() . '/backups/rollback-test.html/*.html') ?: [];
expect('rollback keeps a backup', count($rollBackups) >= 1, true);
$auditStmt = Database::pdo()->prepare("SELECT target_path FROM audit_log WHERE action = 'rollback' ORDER BY id DESC LIMIT 1");
$auditStmt->execute();
expect('rollback audited', $auditStmt->fetchColumn(), 'rollback-test.html#' . $revs[1]['id']);
$auditStmt->closeCursor();
unset($auditStmt);

$undo = (new Publisher())->restoreRevision($rollId, $revs[0]['id'], null);
expect('rollback can be undone', file_get_contents($siteRoot . '/rollback-test.html'), $secondLive);
expect('undo adds a revision', count($undo['revisions']), 4);
expect('undo restores newer draft', PageRepository::get($rollId, false)['title'], 'Rollback v2');
expect('undo restores newer blocks', count(PageRepository::get($rollId)['blocks']), 2);

// Publishing after a rollback keeps the rolled-back content instead of the old draft.
(new Publisher())->restoreRevision($rollId, $revs[1]['id'], null);
(new Publisher())->publishPage($rollId);
$republished = file_get_contents($siteRoot . '/rollback-test.html') ?: '';
expectContains('republish keeps rollback', $republished, 'First words');
expect('republish drops newer block', str_contains($republished, 'Extra block'), false);

// Revisions from before drafts were saved only restore the live HTML.
$legacyId = (int) PageRepository::revisions($rollId)[2]['id'];
Database::pdo()->exec("UPDATE page_revisions SET snapshot_json = NULL WHERE id = $legacyId");
expect('legacy revision has no draft', PageRepository::revision($rollId, $legacyId)['has_draft'], false);
expect('legacy revision snapshot null', PageRepository::revision($rollId, $legacyId)['snapshot'], null);
$legacyHtml = PageRepository::revision($rollId, $legacyId)['html'];
$legacyRoll = (new Publisher())->restoreRevision($rollId, $legacyId, null);
expect('legacy rollback leaves draft', $legacyRoll['draft_restored'], false);
expect('legacy rollback writes html', file_get_contents($siteRoot . '/rollback-test.html'), $legacyHtml);
expect('legacy rollback keeps draft title', PageRepository::get($rollId, false)['title'], 'Rollback v1');
expect('legacy rollback revision has no draft', $legacyRoll['revisions'][0]['has_draft'], false);

// Blocks whose type was deleted after publishing are left out of the restored draft.
$tempType = BlockTypeRepository::save([
    'name' => 'Rollback temp',
    'slug' => 'rollback-temp',
    'schema' => ['fields' => [['name' => 'text', 'type' => 'text']]],
    'html' => '<p class="temp">{{text}}</p>',
]);
PageRepository::update($rollId, ['blocks' => [
    $quoteNode('<p>Kept quote</p>'),
    ['block_type_id' => (int) $tempType['id'], 'slot' => 'content', 'data' => ['text' => 'Gone'], 'children' => []],
]]);
(new Publisher())->publishPage($rollId);
$tempRevId = (int) PageRepository::revisions($rollId)[0]['id'];
PageRepository::update($rollId, ['blocks' => [$quoteNode('<p>Later</p>')]]);
BlockTypeRepository::delete((int) $tempType['id']);
$skipRoll = (new Publisher())->restoreRevision($rollId, $tempRevId, null);
expect('deleted type reported', $skipRoll['skipped_blocks'], 1);
$skipBlocks = PageRepository::get($rollId)['blocks'];
expect('deleted type block left out', count($skipBlocks), 1);
expectContains('other blocks restored', $skipBlocks[0]['data']['quote'] ?? '', 'Kept quote');

// Upgrading a v9 database adds the snapshot column and keeps existing revisions as HTML-only.
$revCount = count(PageRepository::revisions($rollId));
Database::pdo()->exec('ALTER TABLE page_revisions DROP COLUMN snapshot_json');
Database::pdo()->exec('PRAGMA user_version = 9');
remigrate();
$revCols = array_column(Database::pdo()->query('PRAGMA table_info(page_revisions)')->fetchAll(), 'name');
expect('upgrade adds snapshot column', in_array('snapshot_json', $revCols, true), true);
expect('upgrade sets the latest schema version', (int) Database::pdo()->query('PRAGMA user_version')->fetchColumn(), Database::LATEST_VERSION);
expect('Migrations::LATEST_VERSION matches the last step', Migrations::LATEST_VERSION, max(array_keys(Migrations::steps())));
$upgradedRevs = PageRepository::revisions($rollId);
expect('upgrade keeps revisions', count($upgradedRevs), $revCount);
expect('upgraded revisions are html only', $upgradedRevs[0]['has_draft'], false);

expectRejected(
    'revision from another page rejected',
    $installDir,
    'PageRepository::revision(' . (int) $home['id'] . ', ' . (int) $revs[0]['id'] . ');',
    'Revision not found'
);
expectRejected(
    'rollback to another page revision rejected',
    $installDir,
    '(new Publisher())->restoreRevision(' . (int) $home['id'] . ', ' . (int) $revs[0]['id'] . ');',
    'Revision not found'
);
expect('foreign rollback left home alone', str_contains(file_get_contents($siteRoot . '/index.html') ?: '', 'Rollback v'), false);
expectRejected(
    'rollback archived rejected',
    $installDir,
    '(new Publisher())->restoreRevision(' . (int) $hidden['id'] . ', ' . (int) $revs[0]['id'] . ');',
    'Restore this page before rolling back'
);
expectRejected('revisions missing page', $installDir, 'PageRepository::revisions(999999);', 'Page not found');
$hostApi->deletePage($rollId);
expect('delete drops revisions', (int) Database::pdo()->query('SELECT COUNT(*) FROM page_revisions WHERE page_id = ' . $rollId)->fetchColumn(), 0);

// Version history: names and pins, compare, draft checkpoints and site-wide rollback
$diff = TextDiff::hunks(TextDiff::diff(['a', 'b', 'c', 'd'], ['a', 'x', 'c', 'd', 'e']));
expect('text diff counts', [$diff['added'], $diff['removed']], [2, 1]);
expect('text diff keeps context', array_column($diff['hunks'][0], 't'), ['=', '-', '+', '=', '=', '+']);
expect('text diff of equal input has no hunks', TextDiff::hunks(TextDiff::diff(['a'], ['a']))['hunks'], []);
expect('html lines split on tags', TextDiff::htmlLines("<p>Hi <b>there</b></p>\n"), ['<p>', 'Hi', '<b>', 'there', '</b>', '</p>']);

$histPage = PageRepository::create(['title' => 'History v1', 'slug' => 'history-test', 'template_id' => $home['template_id']]);
$histId = (int) $histPage['id'];
(new Publisher())->publishPage($histId);
PageRepository::update($histId, ['title' => 'History v2', 'blocks' => [$quoteNode('<p>Compare me</p>')]]);
(new Publisher())->publishPage($histId);
$histRevs = PageRepository::revisions($histId);
expect('revision defaults unnamed', [$histRevs[1]['label'], $histRevs[1]['pinned']], ['', false]);
$named = PageHistory::setRevisionMeta($histId, (int) $histRevs[1]['id'], '  Launch   day ', true);
expect('revision name trimmed', $named['label'], 'Launch day');
expect('revision pinned', $named['pinned'], true);
expect('restore points list the named version', array_column(PageHistory::restorePoints(), 'id'), [(int) $histRevs[1]['id']]);
expectRejected('overlong revision name rejected', $installDir, 'PageHistory::setRevisionMeta(' . $histId . ', ' . (int) $histRevs[0]['id'] . ', ' . var_export(str_repeat('x', 121), true) . ', null);', 'Name is too long');
expectRejected('meta of another page revision rejected', $installDir, 'PageHistory::setRevisionMeta(' . (int) $home['id'] . ', ' . (int) $histRevs[1]['id'] . ', "x", null);', 'Revision not found');

$pinnedId = (int) $histRevs[1]['id'];
for ($i = 0; $i < PageHistory::KEEP_REVISIONS + 5; $i++) {
    PageRepository::addRevision($histId, '<p>filler ' . $i . '</p>', null, null);
}
$afterLimit = PageRepository::revisions($histId);
expect('pinned version survives the limit', in_array($pinnedId, array_column($afterLimit, 'id'), true), true);
expect('limit keeps 30 unpinned plus the pin', count($afterLimit), PageHistory::KEEP_REVISIONS + 1);
expect('unpinned oldest dropped', in_array((int) $histRevs[0]['id'], array_column($afterLimit, 'id'), true), false);
PageHistory::setRevisionMeta($histId, $pinnedId, null, false);
PageRepository::addRevision($histId, '<p>one more</p>', null, null);
expect('unpinned version is pruned again', in_array($pinnedId, array_column(PageRepository::revisions($histId), 'id'), true), false);

// Compare two published versions.
Database::pdo()->exec("DELETE FROM page_revisions WHERE page_id = $histId");
$c1 = PageRepository::draftSnapshot($histId);
PageRepository::addRevision($histId, "<html><body><p>Hello</p><p>Same</p></body></html>", null, $c1);
$c2 = $c1;
$c2['page']['title'] = 'History v3';
$c2['blocks'][0]['data']['quote'] = '<p>Changed</p>';
PageRepository::addRevision($histId, "<html><body><p>Goodbye</p><p>Same</p></body></html>", null, $c2);
[$newer, $older] = PageRepository::revisions($histId);
$cmp = PageHistory::compare($histId, (int) $older['id'], (int) $newer['id']);
expect('compare html counts', [$cmp['html']['added'], $cmp['html']['removed']], [1, 1]);
expect('compare not identical', $cmp['identical'], false);
expect('compare reports the changed setting', array_column($cmp['draft']['settings'], 'field'), ['title']);
expect('compare reports the changed block', $cmp['draft']['blocks']['added'], 1);
expect('compare with itself is identical', PageHistory::compare($histId, (int) $older['id'], (int) $older['id'])['identical'], true);
expectRejected('compare with another page revision rejected', $installDir, 'PageHistory::compare(' . (int) $home['id'] . ', ' . (int) $older['id'] . ', ' . (int) $newer['id'] . ');', 'Revision not found');

// Draft checkpoints: the draft before a save is kept, throttled and deduplicated.
Database::pdo()->exec("DELETE FROM page_revisions WHERE page_id = $histId");
Database::pdo()->exec("DELETE FROM draft_checkpoints WHERE page_id = $histId");
PageRepository::update($histId, ['title' => 'Draft A']);
$cps = PageHistory::checkpoints($histId);
expect('first save checkpoints the previous draft', count($cps), 1);
expect('checkpoint kind', $cps[0]['kind'], 'auto');
PageRepository::update($histId, ['title' => 'Draft B']);
expect('saves within a minute share one checkpoint', count(PageHistory::checkpoints($histId)), 1);
Database::pdo()->exec("UPDATE draft_checkpoints SET created_at = datetime('now', '-120 seconds') WHERE page_id = $histId");
PageRepository::update($histId, ['title' => 'Draft C']);
$cps = PageHistory::checkpoints($histId);
expect('later save adds a checkpoint', count($cps), 2);
$cpB = PageHistory::checkpointRow($histId, (int) $cps[0]['id']);
expect('checkpoint holds the draft before the save', $cpB['snapshot']['page']['title'], 'Draft B');
expect('checkpoint compares with the current draft', array_column($cpB['changes']['settings'], 'field'), ['title']);
$manual = PageHistory::checkpoint($histId, PageHistory::KIND_MANUAL, null, 'Before big edit', true);
expect('manual checkpoint stored', $manual['label'] ?? null, 'Before big edit');
expect('identical draft is not checkpointed twice', PageHistory::checkpoint($histId, PageHistory::KIND_MANUAL, null, '', true), null);
PageRepository::update($histId, ['title' => 'Draft D']);
$restored = PageHistory::restoreCheckpoint($histId, (int) $cpB['id'], null);
expect('checkpoint restore sets the draft', $restored['page']['title'], 'Draft B');
expect('restore keeps the replaced draft', in_array('before-restore', array_column($restored['checkpoints'], 'kind'), true), true);
expectRejected('checkpoint of another page rejected', $installDir, 'PageHistory::checkpointRow(' . (int) $home['id'] . ', ' . (int) $cpB['id'] . ');', 'Checkpoint not found');
for ($i = 0; $i < PageHistory::KEEP_AUTO_CHECKPOINTS + 5; $i++) {
    Database::pdo()->exec("UPDATE draft_checkpoints SET created_at = datetime('now', '-120 seconds') WHERE page_id = $histId");
    PageRepository::update($histId, ['title' => 'Churn ' . $i]);
}
$autoCount = count(array_filter(PageHistory::checkpoints($histId), static fn (array $c): bool => $c['kind'] === 'auto'));
expect('automatic checkpoints are capped', $autoCount, PageHistory::KEEP_AUTO_CHECKPOINTS);
expect('manual checkpoints survive the cap', in_array('manual', array_column(PageHistory::checkpoints($histId), 'kind'), true), true);

// A draft that matches the live version is not checkpointed.
PageRepository::update($histId, ['title' => 'History live']);
(new Publisher())->publishPage($histId);
Database::pdo()->exec("DELETE FROM draft_checkpoints WHERE page_id = $histId");
PageRepository::update($histId, ['title' => 'History live']);
expect('draft equal to live is not checkpointed', PageHistory::checkpoints($histId), []);

// Rolling back keeps the replaced draft as a checkpoint.
PageRepository::update($histId, ['title' => 'Unpublished work']);
$liveRevId = (int) PageRepository::revisions($histId)[0]['id'];
(new Publisher())->restoreRevision($histId, $liveRevId, null);
$beforeRollback = array_values(array_filter(PageHistory::checkpoints($histId), static fn (array $c): bool => $c['kind'] === 'before-restore'));
expect('rollback checkpoints the replaced draft', count($beforeRollback), 1);
expect('rollback checkpoint has the unpublished work', PageHistory::checkpointRow($histId, (int) $beforeRollback[0]['id'])['snapshot']['page']['title'], 'Unpublished work');

// Site-wide rollback to a point in time.
$siteA = PageRepository::create(['title' => 'Site A v1', 'slug' => 'site-a', 'template_id' => $home['template_id']]);
$siteB = PageRepository::create(['title' => 'Site B', 'slug' => 'site-b', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $siteA['id']);
$siteAv1 = file_get_contents($siteRoot . '/site-a.html') ?: '';
PageRepository::update((int) $siteA['id'], ['title' => 'Site A v2']);
(new Publisher())->publishPage((int) $siteA['id']);
(new Publisher())->publishPage((int) $siteB['id']);
Database::pdo()->exec("UPDATE page_revisions SET created_at = '2020-01-01 10:00:00' WHERE page_id = " . (int) $siteA['id'] . ' AND id = (SELECT MIN(id) FROM page_revisions WHERE page_id = ' . (int) $siteA['id'] . ')');
$plan = Publisher::planSiteRestore('2020-06-01T12:00');
expect('plan normalizes the time', $plan['at'], '2020-06-01 12:00:59');
expect('plan restores the page with an earlier version', array_column($plan['restore'], 'slug'), ['site-a']);
expect('plan skips pages first published later', in_array('site-b', array_column($plan['skipped'], 'slug'), true), true);
expectContains('page is still on v2 before the rollback', file_get_contents($siteRoot . '/site-a.html') ?: '', 'Site A v2');
$siteResult = (new Publisher())->restoreSiteAt('2020-06-01 12:00', null);
expect('site rollback ok', $siteResult['ok'], true);
expect('site rollback restored one page', array_column($siteResult['restored'], 'slug'), ['site-a']);
expect('site rollback wrote the old html', file_get_contents($siteRoot . '/site-a.html') ?: '', $siteAv1);
expect('site rollback restored the draft', PageRepository::get((int) $siteA['id'], false)['title'], 'Site A v1');
expectContains('pages without an earlier version stay live', file_get_contents($siteRoot . '/site-b.html') ?: '', 'Site B');
expect('second site rollback finds nothing to do', Publisher::planSiteRestore('2020-06-01 12:00')['restore'], []);
expectRejected('site rollback needs a time', $installDir, 'Publisher::planSiteRestore("yesterday");', 'Choose a date and time');
foreach ([$histId, (int) $siteA['id'], (int) $siteB['id']] as $histCleanup) {
    $hostApi->deletePage($histCleanup);
}

$withJs = (new Compiler())->compilePage((int) $home['id'], false, [
    'custom_js' => "const greet = (name: string): string => `ok`;\nconsole.log(greet('a'));\n",
]);
expectContains('js before body end', $withJs, "</script>\n</body>");
preg_match('/<head[\s\S]*?<\/head>/i', $withJs, $headMatch);
expect('js not in head', str_contains(strtolower($headMatch[0] ?? ''), '<script>'), false);
expect('ts compiled away', str_contains($withJs, ': string'), false);

$tpl = TemplateRepository::get((int) $home['template_id']);
$tpl['html'] = str_replace('<main class="site-main">', '<main class="site-main flex p-4 bg-cream">', $tpl['html']);
$withTw = (new Compiler())->compilePage((int) $home['id'], false, ['template' => $tpl]);
expectContains('tailwind in publish', $withTw, 'display:flex');

$imported = (new HtmlImporter())->import($doc, ['name' => 'Landing']);
expect('import page created', $imported['page']['title'] ?? null, 'Landing');
expect('import slug not index', ($imported['page']['slug'] ?? 'index') !== 'index', true);
expectContains('import saved content', json_encode($imported['page']['blocks'] ?? []), 'Hello imported');
expectContains('import template slot', $imported['template']['html'] ?? '', '{{slot:content}}');

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg==');
$pngPath = $installDir . '/dot.png';
file_put_contents($pngPath, $png);
Config::set('upload_dir', 'assets');
Config::set('inline_image_max_bytes', 8192);
expect('inline threshold loaded', Config::inlineImageMaxBytes(), 8192);
$media = (new MediaStore())->ingest($pngPath, 'dot.png', 0);
expect('media draft exists', is_file(MediaStore::draftAbs($media['storage_key'])), true);
expect('media not public yet', is_file(MediaStore::publishedAbs($media['storage_key'])), false);
expectContains('media public path', $media['path'], 'assets/');

$largeBytes = $png . str_repeat('Z', 9000);
$large = addMediaFile($largeBytes, 'large.png', 'image/png');
expect('large image exceeds threshold', $large['size'] > 8192, true);
$pdfBytes = "%PDF-1.1\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$pdf = addMediaFile($pdfBytes, 'note.pdf', 'application/pdf');
expect('pdf is under image threshold', strlen($pdfBytes) < 8192, true);

