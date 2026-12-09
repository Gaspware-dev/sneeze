<?php

declare(strict_types=1);

// Suite file (lines 5923-6136 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Media and images
$eImg = imagecreatetruecolor(400, 200);
imagefill($eImg, 0, 0, (int) imagecolorallocate($eImg, 200, 60, 40));
imagefilledrectangle($eImg, 300, 0, 399, 199, (int) imagecolorallocate($eImg, 20, 80, 200));
ob_start();
imagejpeg($eImg, null, 90);
$eJpg = (string) ob_get_clean();
imagedestroy($eImg);
$eItem = $tApi->importMediaBytes('cat.jpg', $eJpg);
expect('mediaByPath finds the public path', $tApi->mediaByPath($eItem['path'])['id'] ?? 0, $eItem['id']);
expect('mediaByPath takes a leading slash and a query', $tApi->mediaByPath('/' . $eItem['path'] . '?v=2#x')['id'] ?? 0, $eItem['id']);
expect('mediaByPath takes a storage key', $tApi->mediaByPath($eItem['storage_key'])['id'] ?? 0, $eItem['id']);
expect('mediaByPath takes a page-relative path', $tApi->mediaByPath('../../' . $eItem['path'])['id'] ?? 0, $eItem['id']);
$eStem = substr($eItem['path'], 0, -4);
expect('mediaByPath maps a srcset variant to the item', $tApi->mediaByPath($eStem . '-960w.jpg')['id'] ?? 0, $eItem['id']);
expect('mediaByPath maps the webp copy to the item', $tApi->mediaByPath($eStem . '.webp')['id'] ?? 0, $eItem['id']);
expect('mediaByPath is null for an unknown file', $tApi->mediaByPath('uploads/2026/nothing.jpg'), null);
expect('mediaByPath refuses climbing out', $tApi->mediaByPath('uploads/../data/sneeze.db'), null);

$cover = $tApi->rendition($eItem['id'], ['w' => 300, 'h' => 150, 'fit' => 'cover', 'format' => 'jpg']);
expect('rendition cover is exactly w by h', [$cover['width'], $cover['height']], [300, 150]);
expect('rendition lives in the published media folder', str_starts_with($cover['path'], Config::uploadDir() . '/renditions/'), true);
expect('rendition file exists on the site', is_file(rtrim(Config::siteRoot(), '/\\') . '/' . $cover['path']), true);
expect('rendition url is site-relative, not a studio url', str_contains($cover['url'], 'api/') || str_contains($cover['url'], 'sneeze'), false);
expect('same options give the same file', $tApi->rendition($eItem['id'], ['w' => 300, 'h' => 150, 'fit' => 'cover', 'format' => 'jpg'])['path'], $cover['path']);
$coverImg = imagecreatefromjpeg(rtrim(Config::siteRoot(), '/\\') . '/' . $cover['path']);
expect('rendition cover keeps the middle (red) by default', ((imagecolorat($coverImg, 20, 75) >> 16) & 255) > 150, true);
imagedestroy($coverImg);
$inside = $tApi->rendition($eItem['id'], ['w' => 100]);
expect('rendition inside follows the ratio', [$inside['width'], $inside['height']], [100, 50]);
$noGrow = $tApi->rendition($eItem['id'], ['w' => 900]);
expect('rendition inside never enlarges', [$noGrow['width'], $noGrow['height']], [400, 200]);
$contain = $tApi->rendition($eItem['id'], ['w' => 200, 'h' => 200, 'fit' => 'contain', 'format' => 'png']);
expect('rendition contain fills the box', [$contain['width'], $contain['height'], $contain['mime']], [200, 200, 'image/png']);
$webpR = $tApi->rendition($eItem['id'], ['w' => 120, 'format' => 'webp']);
expect('rendition writes webp', [$webpR['mime'], str_ends_with($webpR['path'], '.webp')], ['image/webp', true]);
expect('rendition relative path from a page', $tApi->rendition($eItem['id'], ['w' => 300, 'h' => 150, 'format' => 'jpg', 'from' => 'posts/hello'])['relative'], '../' . $cover['path']);
foreach ([
    'needs a size' => [[], 'w, h or both'],
    'cover needs both sides' => [['w' => 100, 'fit' => 'cover'], 'needs both'],
    'size is capped' => [['w' => 9000], 'between 1 and 4096'],
    'format is checked' => [['w' => 10, 'format' => 'bmp'], 'format must be'],
] as $label => [$opts, $needle]) {
    try {
        $tApi->rendition($eItem['id'], $opts);
        expect('rendition ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('rendition ' . $label, $e->getMessage(), $needle);
    }
}

// Plugin references keep a file in use
$eAudio = $tApi->importMediaBytes('cover2.jpg', $eJpg . "\0");
$tApi->setMediaReferences('tissue2.episode:7', [$eItem['id'], $eAudio['id']], 'Episode 7');
$eUse = $tApi->mediaUsage($eAudio['id']);
expect('reference shows in usage', [$eUse[0]['ref'] ?? '', $eUse[0]['title'] ?? '', $eUse[0]['id'] ?? -1, $eUse[0]['plugin_id'] ?? ''], ['tissue2.episode:7', 'Episode 7', 0, 'tissue2']);
expect('reference shows in usageMap', count(MediaStore::usageMap([$eAudio['id']])[$eAudio['id']] ?? []), 1);
expectRejected('delete of a referenced file is refused', $installDir, '(new MediaStore())->delete(' . (int) $eAudio['id'] . ');', 'Used on: Episode 7');
$tApi->setMediaReferences('tissue2.episode:7', [$eItem['id']], 'Episode 7');
expect('reference list is replaced', $tApi->mediaUsage($eAudio['id']), []);
expect('reference still holds the other file', count($tApi->mediaUsage($eItem['id'])) >= 1, true);
foreach (['other.episode:1' => 'start with', 'tissue2' => 'start with', 'tissue2.x y' => 'letters, digits'] as $ref => $needle) {
    try {
        $tApi->setMediaReferences($ref, [$eItem['id']]);
        expect('reference ' . $ref . ' rejected', false, true);
    } catch (PluginException $e) {
        expectContains('reference ' . $ref . ' rejected', $e->getMessage(), $needle);
    }
}
try {
    $tApi->setMediaReferences('tissue2.episode:8', [999999]);
    expect('reference to a missing file rejected', false, true);
} catch (PluginException $e) {
    expectContains('reference to a missing file rejected', $e->getMessage(), 'not found');
}
$tApi->setMediaReferences('tissue2.episode:7', []);
expect('empty list clears a reference', array_column($tApi->mediaUsage($eItem['id']), 'ref'), []);
$tApi->setMediaReferences('tissue2.episode:9', [$eAudio['id']]);
(new MediaStore())->delete($eAudio['id'], true);
expect('deleting a file drops its references', (int) Database::pdo()->query("SELECT COUNT(*) FROM media_refs WHERE ref = 'tissue2.episode:9'")->fetchColumn(), 0);

// Deleting an item removes its renditions
$eRenditionFile = rtrim(Config::siteRoot(), '/\\') . '/' . $cover['path'];
(new MediaStore())->delete($eItem['id'], true);
expect('deleting an item removes its renditions', is_file($eRenditionFile), false);

// renderImage
$eBase = $tApi->importMediaBytes('bg.jpg', $eJpg . "\1");
$png1 = $tApi->renderImage(['w' => 120, 'h' => 60, 'background' => '#00ff00', 'layers' => [
    ['rect' => [0, 0, 60, 60], 'color' => '#ff0000'],
    ['image' => $eBase['id'], 'x' => 60, 'y' => 0, 'w' => 60, 'h' => 60, 'fit' => 'cover'],
]]);
$drawn = imagecreatefromstring($png1);
expect('renderImage returns a PNG of the size asked', [substr($png1, 0, 4) === "\x89PNG", imagesx($drawn), imagesy($drawn)], [true, 120, 60]);
expect('renderImage draws the rect', (imagecolorat($drawn, 10, 10) >> 16) & 255, 255);
expect('renderImage draws the image layer', ((imagecolorat($drawn, 70, 30) >> 16) & 255) > 150, true);
imagedestroy($drawn);
$half = imagecreatefromstring($tApi->renderImage(['w' => 10, 'h' => 10, 'background' => '#ffffff', 'layers' => [['rect' => [0, 0, 10, 10], 'color' => '#000000', 'opacity' => 0.5]]]));
$grey = imagecolorat($half, 5, 5) & 255;
expect('renderImage rect opacity blends', $grey > 100 && $grey < 160, true);
imagedestroy($half);
foreach ([
    'size is required' => [['w' => 0, 'h' => 10], 'between 1 and 4096'],
    'size is capped' => [['w' => 5000, 'h' => 10], 'between 1 and 4096'],
    'a layer needs a kind' => [['w' => 10, 'h' => 10, 'layers' => [['x' => 1]]], 'needs image, rect or text'],
    'a missing image is reported' => [['w' => 10, 'h' => 10, 'layers' => [['image' => 99999]]], 'not found'],
    'a text layer needs a font' => [['w' => 10, 'h' => 10, 'layers' => [['text' => 'Hi']]], 'needs a font'],
] as $label => [$spec, $needle]) {
    try {
        $tApi->renderImage($spec);
        expect('renderImage ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('renderImage ' . $label, $e->getMessage(), $needle);
    }
}
$ttf = '/usr/share/fonts/truetype/dejavu/DejaVuSans-Bold.ttf';
if (is_file($ttf)) {
    copy($ttf, $installDir . '/card-font.ttf');
    $textPng = imagecreatefromstring($tApi->renderImage(['w' => 400, 'h' => 120, 'background' => '#ffffff', 'layers' => [
        ['text' => 'A fairly long title that has to wrap onto several lines to fit', 'font' => 'card-font.ttf', 'size' => 40, 'color' => '#000000', 'box' => [10, 10, 380, 100], 'shrink' => true, 'max_lines' => 3],
    ]]));
    $dark = 0;
    for ($tx = 0; $tx < 400; $tx += 2) {
        for ($ty = 0; $ty < 120; $ty += 2) {
            if ((imagecolorat($textPng, $tx, $ty) & 255) < 80) {
                $dark++;
            }
        }
    }
    expect('renderImage draws text', $dark > 40, true);
    imagedestroy($textPng);
    try {
        $tApi->renderImage(['w' => 10, 'h' => 10, 'layers' => [['text' => 'x', 'font' => '../outside.ttf']]]);
        expect('renderImage font path stays in the plugin folder', false, true);
    } catch (PluginException $e) {
        expectContains('renderImage font path stays in the plugin folder', $e->getMessage(), 'escapes');
    }
    @unlink($installDir . '/card-font.ttf');
}

// Larger audio and chunked uploads
$eLimits = MediaStore::limits();
expect('limits carry per-type maximums', $eLimits['type_max_bytes']['audio'] > $eLimits['type_max_bytes']['image'], true);
expect('limits keep images at 10 MB', $eLimits['type_max_bytes']['image'], 10 * 1024 * 1024);
expect('limits map extensions to types', [$eLimits['extension_types']['mp3'] ?? '', $eLimits['extension_types']['jpg'] ?? ''], ['audio', 'image']);
expect('limits give a chunk size', $eLimits['chunk_bytes'] >= 64 * 1024 && $eLimits['chunk_bytes'] <= 8 * 1024 * 1024, true);
expect('audio limit is configurable', Config::normalizeMediaAudioMaxMb(5000), 2048);
expect('audio limit has a floor', Config::normalizeMediaAudioMaxMb(0), 1);
Config::set('media_audio_max_mb', 40);
expect('audio limit follows the setting', MediaStore::maxBytesForType('audio'), 40 * 1024 * 1024);
$wav = 'RIFF' . pack('V', 36 + 12 * 1024 * 1024) . 'WAVEfmt ' . pack('VvvVVvv', 16, 1, 1, 8000, 8000, 1, 8) . 'data' . pack('V', 12 * 1024 * 1024) . str_repeat("\x80", 12 * 1024 * 1024);
$bigAudio = $tApi->importMediaBytes('episode.wav', $wav);
expect('audio above 10 MB is accepted', [$bigAudio['type'], $bigAudio['size'] > 10 * 1024 * 1024], ['audio', true]);
Config::set('media_audio_max_mb', 1);
expect('audio is capped at 10 MB again when set lower', MediaStore::maxBytesForType('audio'), 10 * 1024 * 1024);
try {
    $tApi->importMediaBytes('big.wav', $wav);
    expect('audio over the limit rejected', false, true);
} catch (Throwable $e) {
    expect('audio over the limit rejected', true, true);
}
Config::set('media_audio_max_mb', 100);

$chunkId = bin2hex(random_bytes(16));
$piece = static function (int $i, int $total, string $bytes, string $name = 'chunked.png') use ($chunkId): array {
    $tmp = tempnam(sys_get_temp_dir(), 'chunk');
    file_put_contents($tmp, $bytes);
    return [
        ['upload_id' => $chunkId, 'index' => (string) $i, 'total' => (string) $total, 'size' => (string) strlen($GLOBALS['chunkWhole']), 'name' => $name, 'tags' => 'pieces'],
        ['name' => $i . '.part', 'tmp_name' => $tmp, 'error' => UPLOAD_ERR_OK, 'size' => strlen($bytes)],
    ];
};
$chunkWhole = $png . str_repeat("\0", 3000);
$chunkMs = new MediaStore();
[$post, $file] = $piece(1, 3, substr($chunkWhole, 1000, 1000));
$first = $chunkMs->receiveChunk($post, $file, 1);
expect('chunk answers progress', [$first['complete'], $first['received'], $first['total']], [false, 1, 3]);
[$post, $file] = $piece(0, 3, substr($chunkWhole, 0, 1000));
$chunkMs->receiveChunk($post, $file, 1);
[$post, $file] = $piece(2, 3, substr($chunkWhole, 2000));
$last = $chunkMs->receiveChunk($post, $file, 1);
expect('last chunk stores the file', [$last['complete'], $last['item']['mime'] ?? '', $last['item']['size'] ?? 0], [true, 'image/png', strlen($chunkWhole)]);
expect('chunk upload applies tags', $last['item']['tags'] ?? [], ['pieces']);
expect('chunk upload leaves no temp files', glob(Config::dataDir() . '/tmp/media-chunks/' . $chunkId . '/*') ?: [], []);
// source-check: guards front-end/markup text that has no PHP behaviour to call
expectContains('media upload limits reach the studio', (string) file_get_contents(SNEEZE_ROOT . '/assets/js/media.js'), 'api/media/chunk');
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::login('pw-admin', 'admin-pass-2');
unset($_SERVER['HTTP_X_CSRF_TOKEN']);
expect('chunk route exists and checks csrf', apiError('POST', '/api/media/chunk'), [403, 'Invalid CSRF token']);
$_SESSION = [];

// Studio editor and shell
$tApi->dashboardPanel(['id' => 'late', 'label' => 'Late', 'entry' => 'panel.js', 'order' => 5000]);
$tApi->dashboardPanel(['id' => 'early', 'label' => 'Early', 'entry' => 'panel.js', 'order' => -5]);
$panels = $tApi->contributions()['dashboard_panels'] ?? [];
expect('dashboard panels registered', array_column($panels, 'id'), ['late', 'early']);
expect('dashboard panel order is clamped', $panels[0]['order'], 1000);
PluginHooks::listen(PluginHooks::DASHBOARD_COUNTS, static fn (array $c): array => $c + ['posts' => 7, 'drafty' => ['label' => 'Drafty', 'value' => 3, 'hint' => 'h'], 'bad' => ['label' => 'Bad', 'value' => ['x']], 'pages' => 999], 10, 'dash-d', 'filter');
$bUser = ['id' => 1, 'role' => 'admin'];
$dashM = new ReflectionMethod(ApiPages::class, 'dashboard');
$dashM->setAccessible(true);
$dashPlug = $dashM->invoke(null, $bUser);
$dashBase = $dashM->invoke(null, $bUser);
PluginHooks::forget('dash-d');
$extraKeys = array_column($dashPlug['extra_counts'], 'key');
expect('dashboard.counts extras exposed', $extraKeys, ['posts', 'drafty']);
expect('dashboard.counts extra shape', $dashPlug['extra_counts'][1], ['key' => 'drafty', 'label' => 'Drafty', 'value' => 3, 'hint' => 'h']);
expect('dashboard.counts leaves core counts', $dashPlug['counts'], $dashBase['counts']);
// source-check: guards front-end/markup text that has no PHP behaviour to call
$edJs = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/editors.js');
expectContains('editors.js exports richTextEditor', $edJs, 'export function richTextEditor');
expectContains('editors.js exports codeEditor', $edJs, 'export function codeEditor');
$plJs = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/plugins.js');
expectContains('bridge exposes editors', $plJs, 'editors: pluginEditors');
expectContains('bridge exposes focus mode', $plJs, 'setFocusMode');
expectContains('palette binds plugin shortcuts', (string) file_get_contents(SNEEZE_ROOT . '/assets/js/palette.js'), 'bindPluginShortcuts');
$clientNames = array_column(PluginClient::reference(), 'name');
expect('client reference lists editors', in_array('sneeze.editors.richText', $clientNames, true) && in_array('sneeze.studio.setFocusMode', $clientNames, true), true);

