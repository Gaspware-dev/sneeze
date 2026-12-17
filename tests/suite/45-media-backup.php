<?php

declare(strict_types=1);

// Suite file (lines 1997-3413 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// Publish-time image optimization: resize, srcset variants, WebP.
$imgSupport = ImageOptimizer::support();
expect('gd detected', $imgSupport['gd'], function_exists('imagecreatetruecolor'));
if ($imgSupport['gd']) {
    $bigImg = imagecreatetruecolor(2400, 1200);
    for ($x = 0; $x < 2400; $x += 40) {
        imagefilledrectangle($bigImg, $x, 0, $x + 39, 1199, imagecolorallocate($bigImg, ($x * 7) % 256, ($x * 3) % 256, 120));
    }
    ob_start();
    imagejpeg($bigImg, null, 90);
    $bigBytes = (string) ob_get_clean();
    imagedestroy($bigImg);
    $bigMedia = addMediaFile($bigBytes, 'wide.jpg', 'image/jpeg');
    $optTpl = TemplateRepository::get((int) $home['template_id']);
    $optTpl['html'] = str_replace(
        '{{slot:content}}',
        '<img src="' . $bigMedia['path'] . '" alt="wide">'
        . '<picture><img src="' . $bigMedia['path'] . '" alt="in picture"></picture>'
        . '<img src="' . $bigMedia['path'] . '" srcset="custom.jpg 1x" alt="own srcset">{{slot:content}}',
        $optTpl['html']
    );
    Config::set('image_optimize', true);
    Config::set('image_max_width', 2000);
    $optHtml = (new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]);
    $bigKey = $bigMedia['storage_key'];
    $bigStem = substr($bigKey, 0, -4);
    expect('draft original untouched', getimagesize(MediaStore::draftAbs($bigKey))[0], 2400);
    expect('published image capped at max width', getimagesize(MediaStore::publishedAbs($bigKey))[0], 2000);
    expect('published image keeps aspect', getimagesize(MediaStore::publishedAbs($bigKey))[1], 1000);
    foreach ([480, 960, 1440] as $w) {
        expect("variant {$w}w written", @getimagesize(MediaStore::publishedAbs($bigStem . '-' . $w . 'w.jpg'))[0] ?? null, $w);
    }
    expectContains('img gets srcset', $optHtml, '-480w.jpg 480w, ');
    expectContains('srcset ends with full size', $optHtml, '.jpg 2000w"');
    expectContains('img gets sizes', $optHtml, 'sizes="(max-width: 2000px) 100vw, 2000px"');
    expectContains('own srcset left alone', $optHtml, 'srcset="custom.jpg 1x" alt="own srcset"');
    expectContains('later images load lazily', $optHtml, 'alt="own srcset" loading="lazy" decoding="async">');
    expect('first image stays eager', preg_match('/<img\b[^>]*alt="wide"[^>]*loading=/', $optHtml), 0);
    expect('avif support flag', is_bool($imgSupport['avif']), true);
    if ($imgSupport['avif']) {
        expect('avif copy written', is_file(MediaStore::publishedAbs($bigStem . '.avif')), true);
        expect('avif variant written', is_file(MediaStore::publishedAbs($bigStem . '-480w.avif')), true);
        expectContains('avif source comes before webp', $optHtml, 'type="image/avif" srcset="');
    } else {
        expect('no avif sources without encoder', str_contains($optHtml, 'image/avif'), false);
    }
    expect('addLazyLoading respects own loading', ImageOptimizer::addLazyLoading('<html><body><img src="a"><img src="b" loading="eager"><img src="c" fetchpriority="high"></body></html>'), '<html><body><img src="a"><img src="b" loading="eager" decoding="async"><img src="c" fetchpriority="high" decoding="async"></body></html>');
    Config::set('image_lazy', false);
    expect('lazy loading can be turned off', str_contains((new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]), 'loading="lazy" decoding="async">'), false);
    Config::set('image_lazy', true);
    if ($imgSupport['webp']) {
        expect('webp copy written', is_file(MediaStore::publishedAbs($bigStem . '.webp')), true);
        expect('webp variant written', is_file(MediaStore::publishedAbs($bigStem . '-480w.webp')), true);
        expectContains('img wrapped in picture', $optHtml, '<picture><source type="image/' . ($imgSupport['avif'] ? 'avif' : 'webp') . '" srcset="');
        expect('existing picture not double wrapped', substr_count($optHtml, '<picture>'), 2);
    }
    $before = filemtime(MediaStore::publishedAbs($bigStem . '-480w.jpg'));
    clearstatcache();
    (new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]);
    clearstatcache();
    expect('variants reused when fresh', filemtime(MediaStore::publishedAbs($bigStem . '-480w.jpg')), $before);

    Config::set('image_max_width', 1200);
    (new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]);
    expect('max width change regenerates', getimagesize(MediaStore::publishedAbs($bigKey))[0], 1200);

    Config::set('image_optimize', false);
    $plainHtml = (new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]);
    clearstatcache();
    expect('disabled copies original', getimagesize(MediaStore::publishedAbs($bigKey))[0], 2400);
    expect('disabled adds no srcset', str_contains($plainHtml, '-480w.jpg'), false);
    Config::set('image_optimize', true);

    $smallImg = imagecreatetruecolor(300, 200);
    ob_start();
    imagepng($smallImg);
    $smallMedia = addMediaFile((string) ob_get_clean() . str_repeat("\0", 9000), 'small.png', 'image/png');
    imagedestroy($smallImg);
    $smallTpl = TemplateRepository::get((int) $home['template_id']);
    $smallTpl['html'] = str_replace('{{slot:content}}', '<img src="' . $smallMedia['path'] . '" alt="s">{{slot:content}}', $smallTpl['html']);
    $smallHtml = (new Compiler())->compilePage((int) $home['id'], false, ['template' => $smallTpl]);
    expect('small image has no srcset variants', str_contains($smallHtml, '-480w'), false);
    expect('small image still published', is_file(MediaStore::publishedAbs($smallMedia['storage_key'])), true);

    // Focal point and art-direction crops.
    $ms = new MediaStore();
    $upd = $ms->update((int) $bigMedia['id'], [
        'focal' => ['x' => 30, 'y' => 120],
        'crops' => ['sm' => ['x' => 10, 'y' => 0, 'w' => 50, 'h' => 100], 'xx' => ['x' => 0, 'y' => 0, 'w' => 50, 'h' => 50], 'md' => ['x' => 0, 'y' => 0, 'w' => 1, 'h' => 1]],
    ]);
    expect('focal clamped', $upd['focal'], ['x' => 30.0, 'y' => 100.0]);
    expect('crops keep valid breakpoints only', array_keys($upd['crops']), ['sm']);
    $focalHtml = (new Compiler())->compilePage((int) $home['id'], false, ['template' => $optTpl]);
    expectContains('img gets object-position', $focalHtml, 'style="object-position:30% 100%"');
    expect('focal not applied to own-srcset duplicate twice', substr_count($focalHtml, 'object-position'), 3);
    $cropKey = $bigStem . '-crop-sm.jpg';
    expect('crop file written at crop size', [@getimagesize(MediaStore::publishedAbs($cropKey))[0] ?? 0, @getimagesize(MediaStore::publishedAbs($cropKey))[1] ?? 0], [1200, 1200]);
    expectContains('crop source with media query', $focalHtml, '<source media="(max-width: 640px)" srcset="');
    $cleared = $ms->update((int) $bigMedia['id'], ['focal' => null, 'crops' => null]);
    expect('focal and crops cleared', [$cleared['focal'], $cleared['crops']], [null, []]);

    (new MediaStore())->delete((int) $bigMedia['id']);
    expect('delete removes variants', ImageOptimizer::derivedFiles($bigKey), []);
}
expect('max width clamped low', Config::normalizeImageMaxWidth(10), 320);
expect('max width clamped high', Config::normalizeImageMaxWidth(99999), 8000);

// Media usage: deleting a file pages still use needs confirmation
$usedFile = addMediaFile($largeBytes, 'used.png', 'image/png');
$unusedFile = addMediaFile($largeBytes, 'unused.png', 'image/png');
$usagePage = PageRepository::create(['title' => 'Uses media', 'slug' => 'uses-media', 'template_id' => $home['template_id']]);
PageRepository::update((int) $usagePage['id'], ['custom_css' => 'body{background:url(' . $usedFile['path'] . ')}']);
$draftUsage = MediaStore::usage((int) $usedFile['id']);
expect('usage finds draft page', array_column($draftUsage, 'slug'), ['uses-media']);
expect('usage draft only before publish', [$draftUsage[0]['draft'], $draftUsage[0]['live']], [true, false]);
expect('unused file has no usage', MediaStore::usage((int) $unusedFile['id']), []);
(new Publisher())->publishPage((int) $usagePage['id']);
expect('usage sees live page', MediaStore::usage((int) $usedFile['id'])[0]['live'] ?? null, true);
PageRepository::update((int) $usagePage['id'], ['custom_css' => '']);
$liveOnly = MediaStore::usage((int) $usedFile['id']);
expect('usage keeps live-only page', [$liveOnly[0]['draft'] ?? null, $liveOnly[0]['live'] ?? null], [false, true]);
expectRejected('delete used media rejected', $installDir, '(new MediaStore())->delete(' . (int) $usedFile['id'] . ');', 'Used on: Uses media');
expect('rejected delete keeps published copy', is_file(MediaStore::publishedAbs($usedFile['storage_key'])), true);
(new MediaStore())->delete((int) $unusedFile['id']);
expect('unused media deletes without force', (int) Database::pdo()->query('SELECT COUNT(*) FROM media WHERE id = ' . (int) $unusedFile['id'])->fetchColumn(), 0);
(new MediaStore())->delete((int) $usedFile['id'], true);
expect('forced delete removes published copy', is_file(MediaStore::publishedAbs($usedFile['storage_key'])), false);
$hostApi->deletePage((int) $usagePage['id']);

if (class_exists('ZipArchive')) {
    $pkgRoot = $installDir . '/pkg-src';
    mkdir($pkgRoot . '/lib', 0755, true);
    file_put_contents($pkgRoot . '/index.php', "<?php\necho 'updated';\n");
    file_put_contents($pkgRoot . '/VERSION', "2.0.0-rc.2\n");
    file_put_contents($pkgRoot . '/lib/Hello.php', "<?php\nclass Hello {}\n");
    file_put_contents($installDir . '/data/keep-me.txt', 'preserve');
    $nested = $installDir . '/zip-nested/andreherberth-sneeze-abc123';
    mkdir($nested . '/lib', 0755, true);
    foreach (['index.php', 'VERSION'] as $f) {
        copy($pkgRoot . '/' . $f, $nested . '/' . $f);
    }
    copy($pkgRoot . '/lib/Hello.php', $nested . '/lib/Hello.php');
    $zipPath = $installDir . '/update.zip';
    $zip = new ZipArchive();
    $zip->open($zipPath, ZipArchive::CREATE);
    $zipBase = 'andreherberth-sneeze-abc123';
    $zip->addFile($nested . '/index.php', $zipBase . '/index.php');
    $zip->addFile($nested . '/VERSION', $zipBase . '/VERSION');
    $zip->addFile($nested . '/lib/Hello.php', $zipBase . '/lib/Hello.php');
    $zip->close();
    $result = Updater::applyUpload([
        'name' => 'update.zip',
        'tmp_name' => $zipPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($zipPath),
        'type' => 'application/zip',
    ]);
    expect('update version', $result['version'], '2.0.0-rc.2');
    expect('update files', $result['files_updated'] > 0, true);
    expectContains('update wrote index', (string) file_get_contents($installDir . '/index.php'), 'updated');
    expect('update preserved data', is_file($installDir . '/data/keep-me.txt'), true);
    expect('update preserved db', is_file($installDir . '/data/sneeze.db'), true);

    // GitHub channel selection
    $ghReleases = [
        ['tag' => 'v2.1.0-beta.1', 'version' => '2.1.0-beta.1', 'name' => 'b', 'prerelease' => true, 'published_at' => '', 'url' => ''],
        ['tag' => 'v2.0.0', 'version' => '2.0.0', 'name' => 's', 'prerelease' => false, 'published_at' => '', 'url' => ''],
        ['tag' => 'v1.9.0', 'version' => '1.9.0', 'name' => 'o', 'prerelease' => false, 'published_at' => '', 'url' => ''],
    ];
    expect('github stable skips prerelease', GitHubUpdater::select($ghReleases, [], 'stable')['tag'] ?? null, 'v2.0.0');
    expect('github prerelease channel', GitHubUpdater::select($ghReleases, [], 'prerelease')['tag'] ?? null, 'v2.1.0-beta.1');
    expect('github tag from releases', GitHubUpdater::select($ghReleases, [], 'tag', 'v1.9.0')['tag'] ?? null, 'v1.9.0');
    expect('github tag without release', GitHubUpdater::select([], ['v2.0.0-rc.1'], 'tag', 'v2.0.0-rc.1')['version'] ?? null, '2.0.0-rc.1');
    expect('github tag missing', GitHubUpdater::select($ghReleases, [], 'tag', 'v9.9.9'), null);
    expect('github stable none', GitHubUpdater::select([$ghReleases[0]], [], 'stable'), null);
    expect('github tag validation', GitHubUpdater::validTag('../evil'), false);
    expect('github tag validation ok', GitHubUpdater::validTag('v2.0.0-rc.1'), true);

    // GitHub check + install through a fake fetcher (signatures need ext-sodium, which some PHP builds lack)
    if (function_exists('sodium_crypto_sign_keypair')) {
    $ghZip = $installDir . '/gh-update.zip';
    $zip = new ZipArchive();
    $zip->open($ghZip, ZipArchive::CREATE);
    $zip->addFromString('Gaspware-dev-sneeze-abc/index.php', "<?php\necho 'from github';\n");
    $zip->addFromString('Gaspware-dev-sneeze-abc/VERSION', "2.0.0\n");
    $zip->addFromString('Gaspware-dev-sneeze-abc/lib/Hello.php', "<?php\nclass Hello {}\n");
    $zip->close();
    $ghRequests = [];
    // Releases are installed only when signed with the release key: use a throwaway key pair.
    $ghKeys = sodium_crypto_sign_keypair();
    ReleaseSignature::$publicKey = bin2hex(sodium_crypto_sign_publickey($ghKeys));
    $ghSig = base64_encode(sodium_crypto_sign_detached((string) file_get_contents($ghZip), sodium_crypto_sign_secretkey($ghKeys)));
    $ghAssets = [
        ['name' => 'sneeze-v2.0.0.zip', 'browser_download_url' => 'https://github.com/Gaspware-dev/sneeze/releases/download/v2.0.0/sneeze-v2.0.0.zip'],
        ['name' => 'sneeze-v2.0.0.zip.sig', 'browser_download_url' => 'https://github.com/Gaspware-dev/sneeze/releases/download/v2.0.0/sneeze-v2.0.0.zip.sig'],
    ];
    $ghTamper = false;
    GitHubUpdater::$fetcher = static function (string $url, ?string $saveTo) use (&$ghRequests, $ghZip, $ghSig, $ghAssets, &$ghTamper): string {
        $ghRequests[] = $url;
        if (str_contains($url, '/releases?')) {
            return json_encode([
                ['tag_name' => 'v2.1.0-beta.1', 'prerelease' => true, 'draft' => false, 'name' => 'Beta'],
                ['tag_name' => 'v2.0.0', 'prerelease' => false, 'draft' => false, 'name' => 'Stable', 'published_at' => '2026-12-01T00:00:00Z', 'assets' => $ghAssets],
                ['tag_name' => 'v3.0.0', 'prerelease' => false, 'draft' => true, 'name' => 'Draft'],
            ]);
        }
        if (str_contains($url, '/tags')) {
            return json_encode([['name' => 'v2.0.0'], ['name' => 'v2.0.0-rc.1']]);
        }
        if (str_ends_with($url, '/sneeze-v2.0.0.zip.sig')) {
            return $ghSig;
        }
        if (str_ends_with($url, '/sneeze-v2.0.0.zip') && $saveTo !== null) {
            copy($ghZip, $saveTo);
            if ($ghTamper) {
                file_put_contents($saveTo, 'tamper', FILE_APPEND);
            }
            return '';
        }
        throw new RuntimeException('unexpected url ' . $url);
    };
    $ghCheck = GitHubUpdater::check('stable');
    expect('github check ignores drafts', $ghCheck['target']['tag'] ?? null, 'v2.0.0');
    expect('github check available', $ghCheck['update_available'], true);
    expect('github check lists tags', in_array('v2.0.0-rc.1', $ghCheck['tags'], true), true);
    $ghOld = GitHubUpdater::check('tag', 'v2.0.0-rc.1');
    expect('github older tag not offered', $ghOld['update_available'], false);
    $ghThrew = false;
    try {
        GitHubUpdater::install('tag', 'v2.0.0-rc.1');
    } catch (RuntimeException $e) {
        $ghThrew = true;
    }
    expect('github install refuses downgrade', $ghThrew, true);
    $ghTamper = true;
    expectThrows('github install refuses a zip that does not match its signature', static fn () => GitHubUpdater::install('stable'), 'does not match its signature');
    $ghTamper = false;
    ReleaseSignature::$publicKey = '';
    expectThrows('github install refuses without a release key', static fn () => GitHubUpdater::install('stable'), 'no release signing key');
    ReleaseSignature::$publicKey = bin2hex(sodium_crypto_sign_publickey($ghKeys));
    $ghResult = GitHubUpdater::install('stable');
    expect('github install version', $ghResult['version'], '2.0.0');
    expect('github install tag', $ghResult['tag'], 'v2.0.0');
    expect('github signed asset url', in_array('https://github.com/Gaspware-dev/sneeze/releases/download/v2.0.0/sneeze-v2.0.0.zip', $ghRequests, true), true);
    expectContains('github install wrote index', (string) file_get_contents($installDir . '/index.php'), 'from github');
    expect('github install preserved data', is_file($installDir . '/data/keep-me.txt'), true);
    expect('github temp zip removed', glob($installDir . '/data/github-update-*.zip'), []);
    expect('github stable now current', GitHubUpdater::check('stable')['update_available'], false);
    GitHubUpdater::$fetcher = null;
    ReleaseSignature::$publicKey = null;
    } else {
        echo "skip signed updater (ext-sodium missing)\n";
    }
} else {
    echo "skip updater (ZipArchive missing)\n";
}

$repoPlugins = SNEEZE_ROOT . '/plugins/example';
$parsedExample = PluginManifest::parse($repoPlugins);
expect('plugin asset uri kept', Plugins::normalizeUri('/plugin-assets/example/panel.js', '/plugin-assets/example/panel.js'), '/plugin-assets/example/panel.js');
expect('subdir api uri stripped', Plugins::normalizeUri('/sneeze/api/plugins', '/sneeze/index.php'), '/api/plugins');

// Admin URLs must never start with "//" (a protocol-relative URL to host "login").
$savedScript = $_SERVER['SCRIPT_NAME'] ?? null;
foreach ([
    'root index' => ['/index.php', '', '/login', '/', '/assets'],
    'root router' => ['/router.php', '', '/login', '/', '/assets'],
    'relative script' => ['index.php', '', '/login', '/', '/assets'],
    'windows root' => ['\\index.php', '', '/login', '/', '/assets'],
    'windows subfolder' => ['\\sneeze\\index.php', '/sneeze', '/sneeze/login', '/sneeze/', '/sneeze/assets'],
    'subfolder' => ['/sneeze/index.php', '/sneeze', '/sneeze/login', '/sneeze/', '/sneeze/assets'],
    'nested subfolder' => ['/site/sneeze/index.php', '/site/sneeze', '/site/sneeze/login', '/site/sneeze/', '/site/sneeze/assets'],
] as $auCase => [$auScript, $auBase, $auLogin, $auHome, $auAssets]) {
    $_SERVER['SCRIPT_NAME'] = $auScript;
    expect("admin base path {$auCase}", Config::sneezeBasePath(), $auBase);
    expect("admin login url {$auCase}", Config::adminUrl('login'), $auLogin);
    expect("admin login url leading slash {$auCase}", Config::adminUrl('/login'), $auLogin);
    expect("admin home url {$auCase}", Config::adminUrl(), $auHome);
    expect("admin asset base {$auCase}", Config::adminUrl('assets'), $auAssets);
    expect("admin url not protocol-relative {$auCase}", str_starts_with(Config::adminUrl('login'), '//'), false);
}
unset($auScript, $auBase, $auLogin, $auHome, $auAssets, $auCase);
if ($savedScript === null) {
    unset($_SERVER['SCRIPT_NAME']);
} else {
    $_SERVER['SCRIPT_NAME'] = $savedScript;
}
// source-check: guards front-end/markup text that has no PHP behaviour to call
expect('index.php has no hand-built base joins', str_contains((string) file_get_contents(SNEEZE_ROOT . '/index.php'), "?: '/') . '/"), false);
expect('example manifest id', $parsedExample['id'], 'example');
expect('example manifest api', $parsedExample['api'], PluginApi::VERSION);
$exampleTone = null;
foreach ($parsedExample['settings'] as $setting) {
    if (($setting['key'] ?? '') === 'tone') {
        $exampleTone = $setting;
    }
}
expect('example tone type', $exampleTone['type'] ?? '', 'select');
expect('example tone option', $exampleTone['options'][0]['value'] ?? '', 'plain');
expect('example tone label', $exampleTone['options'][0]['label'] ?? '', 'plain');

$publicMethods = [];
foreach ((new ReflectionClass(PluginApi::class))->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
    if ($method->getDeclaringClass()->getName() !== 'PluginApi') {
        continue;
    }
    $publicMethods[] = $method->getName();
}
$catalogued = array_column(PluginApi::reference(), 'method');
sort($publicMethods);
$sortedCatalog = $catalogued;
sort($sortedCatalog);
expect('api catalog matches methods', $sortedCatalog, $publicMethods);
expect('api catalog unique', count($catalogued) === count(array_unique($catalogued)), true);

$hookNames = array_column(PluginHooks::catalog(), 'name');
$hookConstants = [];
foreach ((new ReflectionClass(PluginHooks::class))->getReflectionConstants() as $constant) {
    if ($constant->getDeclaringClass()->getName() !== 'PluginHooks') {
        continue;
    }
    if (is_string($constant->getValue())) {
        $hookConstants[] = $constant->getValue();
    }
}
sort($hookNames);
sort($hookConstants);
expect('hook catalog matches constants', $hookNames, $hookConstants);
foreach (PluginHooks::catalog() as $hook) {
    expect('hook kind ' . $hook['name'], in_array($hook['kind'], ['filter', 'action'], true), true);
}

$described = array_column(PluginManifest::describe(), 'name');
expect('manifest describe covers fields', $described, array_keys(PluginManifest::FIELDS));
$exampleJson = json_decode((string) file_get_contents($repoPlugins . '/plugin.json'), true);
foreach (array_keys($exampleJson) as $field) {
    expect('example field documented ' . $field, in_array($field, $described, true), true);
}
$referenceDoc = Plugins::referencePayload();
expect('reference api version', $referenceDoc['api_version'], PluginApi::VERSION);
expect('reference min api version', $referenceDoc['min_api_version'], 1);
expect('api 1 still supported', PluginApi::supports(1), true);
expect('api 10 not supported', PluginApi::supports(10), false);
expect('api 6 supported', PluginApi::supports(6), true);
expect('api 2 still supported', PluginApi::supports(2), true);
expect('reference documents lifecycle', array_column($referenceDoc['lifecycle'], 'method'), ['onEnable', 'onDisable', 'onUninstall']);
expect('reference has client', count($referenceDoc['client']) >= 8, true);
expect('reference has notes', count($referenceDoc['notes']) >= 1, true);
$clientNames = array_column($referenceDoc['client'], 'name');
foreach (['sneeze.stream', 'sneeze.studio.patchBlockData', 'sneeze.studio.undoCheckpoint', 'sneeze.studio.openWorkspace', 'sneeze.studio.openSideTab'] as $clientName) {
    expect('client documents ' . $clientName, in_array($clientName, $clientNames, true), true);
}
$noteText = implode("\n", $referenceDoc['notes']);
expectContains('reference mentions execution time', $noteText, 'max_execution_time');
expectContains('reference mentions stream', $noteText, 'sneeze.stream');

$fixture = $installDir . '/manifest-fixtures';
mkdir($fixture . '/escape', 0755, true);
file_put_contents($fixture . '/escape/plugin.json', json_encode([
    'id' => 'escape',
    'name' => 'Escape',
    'version' => '1',
    'description' => '',
    'api' => 1,
    'entry' => '../index.php',
    'class' => 'EscapePlugin',
    'capabilities' => [],
]));
try {
    PluginManifest::parse($fixture . '/escape');
    expect('manifest rejects traversal', false, true);
} catch (PluginException $e) {
    expectContains('manifest rejects traversal', $e->getMessage(), 'escapes');
}

mkdir($fixture . '/bad-api', 0755, true);
file_put_contents($fixture . '/bad-api/Plugin.php', "<?php\nclass BadApiPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
file_put_contents($fixture . '/bad-api/plugin.json', json_encode([
    'id' => 'bad-api',
    'name' => 'Bad',
    'version' => '1',
    'description' => '',
    'api' => '1',
    'entry' => 'Plugin.php',
    'class' => 'BadApiPlugin',
    'capabilities' => [],
]));
try {
    PluginManifest::parse($fixture . '/bad-api');
    expect('manifest rejects string api', false, true);
} catch (PluginException $e) {
    expectContains('manifest rejects string api', $e->getMessage(), 'integer');
}

$reader = PluginApi::forPlugin([
    'id' => 'reader',
    'name' => 'Reader',
    'version' => '1',
    'capabilities' => ['site.read'],
], $installDir);
$pageCount = count(PageRepository::all());
try {
    $reader->createPage(['title' => 'Nope']);
    expect('capability denied', false, true);
} catch (PluginException $e) {
    expectContains('capability denied', $e->getMessage(), 'site.write');
}
expect('capability wrote nothing', count(PageRepository::all()), $pageCount);
$reader->setOption('label', 'kept');
expect('option roundtrip', $reader->option('label'), 'kept');
expect('options map', $reader->options()['label'] ?? null, 'kept');
$reader->setOption('label', null);
expect('option deleted', $reader->option('label', 'gone'), 'gone');
try {
    $reader->path('../index.php');
    expect('path rejects traversal', false, true);
} catch (PluginException $e) {
    expectContains('path rejects traversal', $e->getMessage(), 'escapes');
}
expect('path stays inside', str_starts_with($reader->path(''), realpath($installDir)), true);

$oldDir = $installDir . '/plugins/oldapi';
mkdir($oldDir, 0755, true);
file_put_contents($oldDir . '/Plugin.php', "<?php\nclass OldApiPlugin implements SneezePlugin { public function boot(PluginApi \$api): void { \$api->setOption('booted', true); } }\n");
file_put_contents($oldDir . '/plugin.json', json_encode([
    'id' => 'oldapi',
    'name' => 'Old',
    'version' => '0',
    'description' => 'Wrong API',
    'api' => 99,
    'entry' => 'Plugin.php',
    'class' => 'OldApiPlugin',
    'capabilities' => ['compile'],
]));
copyPluginDir($repoPlugins, $installDir . '/plugins/example');
copyPluginDir($repoPlugins, $installDir . '/data/plugins/example');
$overrideManifest = json_decode((string) file_get_contents($installDir . '/data/plugins/example/plugin.json'), true);
$overrideManifest['version'] = '9.9.9';
// A distinct class name: deleting the override loads its class for cleanup in this same process.
$overrideManifest['class'] = 'ExampleOverridePlugin';
file_put_contents(
    $installDir . '/data/plugins/example/Plugin.php',
    str_replace('class ExamplePlugin ', 'class ExampleOverridePlugin ', (string) file_get_contents($installDir . '/data/plugins/example/Plugin.php'))
);
file_put_contents($installDir . '/data/plugins/example/plugin.json', json_encode($overrideManifest, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));

Plugins::boot();
$listed = Plugins::listPayload(true)['plugins'];
$old = pluginById($listed, 'oldapi');
expect('old api not enabled', $old['enabled'] ?? true, false);
expectContains('old api error', (string) ($old['error'] ?? ''), 'not supported');
expect('old api class not loaded', class_exists('OldApiPlugin', false), false);
$override = pluginById($listed, 'example');
expect('user plugin overrides bundled', $override['origin'] ?? '', 'user');
expect('user plugin version', $override['version'] ?? '', '9.9.9');
expect('override stays disabled', $override['enabled'] ?? true, false);
expect('disabled plugin has no route', Plugins::accessFor('GET', '/api/plugin/example/ping'), null);

Plugins::delete('example');
$afterDelete = pluginById(Plugins::listPayload(false)['plugins'], 'example');
expect('bundled remains after user delete', $afterDelete['origin'] ?? '', 'bundled');
expect('bundled version restored', $afterDelete['version'] ?? '', '1.0.0');
expect('user copy removed', is_dir($installDir . '/data/plugins/example'), false);

$enabled = Plugins::enable('example');
expect('example enabled', $enabled['enabled'], true);
$navPlugDir = $installDir . '/plugins/navdest';
mkdir($navPlugDir, 0755, true);
file_put_contents($navPlugDir . '/Plugin.php', "<?php\nclass NavDestPlugin implements SneezePlugin { public function boot(PluginApi \$api): void { \$api->navDestination(['id' => 'blog', 'label' => 'Blog', 'url' => 'posts.html']); } }\n");
file_put_contents($navPlugDir . '/plugin.json', json_encode([
    'id' => 'navdest', 'name' => 'NavDest', 'version' => '1.0.0', 'description' => 'Nav destination fixture',
    'api' => 6, 'entry' => 'Plugin.php', 'class' => 'NavDestPlugin', 'capabilities' => ['site.write'],
]));
Plugins::reboot();
$navDestEnabled = Plugins::enable('navdest');
expect('nav destination plugin enabled', $navDestEnabled['enabled'], true);
expect('nav destination registered by a real plugin boot', array_keys(NavDestinations::all()), ['navdest.blog']);
$navPayload = (new ReflectionMethod(Api::class, 'navigationPayload'))->invoke(null);
expect('navigation payload lists plugin destinations', array_column($navPayload['destinations'], 'id'), ['navdest.blog']);
Plugins::disable('navdest');
expect('disabled plugin destination is gone', NavDestinations::all(), []);
expect('example booted tab', count($enabled['contributions']['side_tabs'] ?? []) === 1, true);
expect('example write panel', count($enabled['contributions']['write_panels'] ?? []) === 1, true);
expect('example toolbar item', count($enabled['contributions']['toolbar_items'] ?? []) === 1, true);
expect('example media slot empty', count($enabled['contributions']['media_panels'] ?? []) === 0, true);
$slotApi = PluginApi::forPlugin(
    PluginManifest::parse($installDir . '/plugins/example'),
    $installDir . '/plugins/example'
);
$slotApi->workspace([
    'id' => 'misplaced',
    'label' => 'Misplaced',
    'section' => 'not-a-section',
    'order' => 7,
]);
$placed = $slotApi->contributions()['workspaces'][0] ?? [];
expect('bad section falls back', $placed['section'] ?? '', 'plugins');
expect('workspace order kept', $placed['order'] ?? null, 7);
expect('example class loaded', class_exists('ExamplePlugin', false), true);
$getAccess = Plugins::accessFor('GET', '/api/plugin/example/ping');
expect('route requires auth', $getAccess['auth'] ?? false, true);
expect('get skips csrf', $getAccess['csrf'] ?? true, false);
expect('get is not admin', $getAccess['admin'] ?? true, false);
$postAccess = Plugins::accessFor('POST', '/api/plugin/example/echo');
expect('post requires csrf', $postAccess['csrf'] ?? false, true);
expect('post requires auth', $postAccess['auth'] ?? false, true);
$adminAccess = Plugins::accessFor('GET', '/api/plugin/example/admin-ping');
expect('admin route flagged', $adminAccess['admin'] ?? false, true);
$pong = Plugins::invoke('GET', '/api/plugin/example/ping');
expect('ping ok', $pong['ok'] ?? false, true);
expect('ping id', $pong['plugin'] ?? '', 'example');
expect('asset traversal blocked', Plugins::resolveAsset('example', '../Plugin.php'), null);
expect('asset served from assets dir', is_file((string) Plugins::resolveAsset('example', 'panel.js')), true);
expect('disabled old api asset hidden', Plugins::resolveAsset('oldapi', 'Plugin.php'), null);

$exampleApi = PluginApi::forPlugin(
    PluginManifest::parse($installDir . '/plugins/example'),
    $installDir . '/plugins/example'
);
$exampleApi->setOption('note', 'hello');
$noted = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('compile hook note', $noted, '<!-- example:hello -->');
$previewNoted = (new Compiler())->compilePage((int) $home['id'], true);
expect('compile hook skips preview', str_contains($previewNoted, 'example:hello'), false);

PluginHooks::listen(PluginHooks::COMPILE_HTML, static function (): void {
    throw new RuntimeException('boom');
}, 5, 'bad', 'filter');
$isolated = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('throwing listener isolated', $isolated, '<!-- example:hello -->');
expectContains('listener error recorded', PluginHooks::errors()['bad'] ?? '', 'boom');
PluginHooks::forget('bad');

PluginHooks::listen(PluginHooks::PUBLISH_BEFORE, static function (): void {
    throw new RuntimeException('publish-boom');
}, 10, 'pub', 'action');
$republish = (new Publisher())->publishPage((int) $home['id']);
expect('publish survived listener', $republish['ok'] ?? false, true);
expectContains('publish listener error', PluginHooks::errors()['pub'] ?? '', 'publish-boom');
PluginHooks::forget('pub');
$exampleApi->setOption('note', null);

if (class_exists('ZipArchive')) {
    $slip = $installDir . '/slip.zip';
    $slipZip = new ZipArchive();
    $slipZip->open($slip, ZipArchive::CREATE);
    $slipZip->addFromString('../evil.php', '<?php echo 1;');
    $slipZip->addFromString('plugin.json', '{}');
    $slipZip->close();
    try {
        Plugins::installZip([
            'name' => 'slip.zip',
            'tmp_name' => $slip,
            'error' => UPLOAD_ERR_OK,
            'size' => filesize($slip),
        ]);
        expect('zip slip rejected', false, true);
    } catch (PluginException $e) {
        expectContains('zip slip rejected', $e->getMessage(), 'unsafe');
    }
    expect('zip slip did not escape', is_file($installDir . '/evil.php') || is_file($installDir . '/data/evil.php'), false);

    $noteSrc = $installDir . '/note-src';
    mkdir($noteSrc, 0755, true);
    file_put_contents($noteSrc . '/Plugin.php', "<?php\nclass NotePlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
    file_put_contents($noteSrc . '/plugin.json', json_encode([
        'id' => 'note',
        'name' => 'Note',
        'version' => '0.1.0',
        'description' => 'Installed from zip',
        'api' => 1,
        'entry' => 'Plugin.php',
        'class' => 'NotePlugin',
        'capabilities' => [],
    ]));
    $noteZipPath = $installDir . '/note.zip';
    $noteZip = new ZipArchive();
    $noteZip->open($noteZipPath, ZipArchive::CREATE);
    $noteZip->addFile($noteSrc . '/plugin.json', 'wrapped/plugin.json');
    $noteZip->addFile($noteSrc . '/Plugin.php', 'wrapped/Plugin.php');
    $noteZip->close();
    $installed = Plugins::installZip([
        'name' => 'note.zip',
        'tmp_name' => $noteZipPath,
        'error' => UPLOAD_ERR_OK,
        'size' => filesize($noteZipPath),
    ]);
    expect('zip install id', $installed['id'], 'note');
    expect('zip install disabled', $installed['enabled'], false);
    expect('zip install origin', $installed['origin'], 'user');
    expect('zip class not loaded yet', class_exists('NotePlugin', false), false);
    expect('example still enabled after install', pluginById(Plugins::listPayload(false)['plugins'], 'example')['enabled'] ?? false, true);
    $noteEnabled = Plugins::enable('note');
    expect('zip plugin enabled', $noteEnabled['enabled'], true);
    expect('zip class loaded', class_exists('NotePlugin', false), true);
    Plugins::delete('note');
    expect('zip plugin removed', pluginById(Plugins::listPayload(false)['plugins'], 'note'), null);
    expect('zip files removed', is_dir($installDir . '/data/plugins/note'), false);

    // Marketplace: registry on GitHub, plugin repos with releases
    $mpRequests = [];
    $mpVersion = '0.1.0';
    GitHubUpdater::$fetcher = static function (string $url, ?string $saveTo) use (&$mpRequests, &$mpVersion, $noteZipPath): string {
        $mpRequests[] = $url;
        if (str_contains($url, 'raw.githubusercontent.com/Gaspware-dev/sneeze-plugins/HEAD/registry.json')) {
            return json_encode(['plugins' => [
                ['id' => 'note', 'name' => 'Note', 'description' => 'From the marketplace', 'repo' => 'acme/sneeze-note', 'versions' => ['0.1.0' => hash_file('sha256', $noteZipPath)]],
                ['id' => 'example', 'name' => 'Clash', 'repo' => 'acme/clash'],
                ['id' => 'beta', 'name' => 'Beta', 'repo' => 'acme/beta'],
                ['id' => '../bad', 'repo' => 'acme/bad'],
                ['id' => 'nope', 'repo' => 'not a repo'],
            ]]);
        }
        if (str_contains($url, '/repos/acme/sneeze-note/releases')) {
            return json_encode([
                ['tag_name' => 'v0.1.0-beta.1', 'prerelease' => true, 'draft' => false],
                ['tag_name' => 'v' . $mpVersion, 'prerelease' => false, 'draft' => false],
            ]);
        }
        if (str_contains($url, '/repos/acme/beta/releases')) {
            return json_encode([['tag_name' => 'v0.2.0-rc.1', 'prerelease' => true, 'draft' => false]]);
        }
        if (str_contains($url, '/repos/acme/clash/releases')) {
            return json_encode([['tag_name' => 'v1.0.0', 'prerelease' => false, 'draft' => false]]);
        }
        if (str_contains($url, '/repos/acme/sneeze-note/zipball/')) {
            copy($noteZipPath, (string) $saveTo);
            return '';
        }
        throw new RuntimeException('Not found on GitHub');
    };
    $mpFull = GitHubUpdater::$fetcher;
    GitHubUpdater::$fetcher = static fn (string $url, ?string $saveTo): string => "\n";
    expect('marketplace blank registry', PluginMarketplace::listing()['plugins'], []);
    GitHubUpdater::$fetcher = $mpFull;
    $mpList = PluginMarketplace::listing();
    expect('marketplace skips invalid entries', array_column($mpList['plugins'], 'id'), ['note', 'example', 'beta']);
    expect('marketplace note not installed', $mpList['plugins'][0]['installed'], false);
    expect('marketplace stable outranks its prerelease', $mpList['plugins'][0]['latest_version'], '0.1.0');
    expect('marketplace offers prerelease-only plugin', $mpList['plugins'][2]['latest_version'], '0.2.0-rc.1');
    expect('marketplace bundled flagged', $mpList['plugins'][1]['bundled'], true);
    expect('marketplace bundled no update', $mpList['plugins'][1]['update_available'], false);
    $mpThrew = '';
    try {
        PluginMarketplace::install('example');
    } catch (PluginException $e) {
        $mpThrew = $e->getMessage();
    }
    expectContains('marketplace refuses bundled id', $mpThrew, 'bundled');
    try {
        PluginMarketplace::install('missing');
    } catch (PluginException $e) {
        expectContains('marketplace unknown id', $e->getMessage(), 'not in the marketplace');
    }
    expectThrows('marketplace refuses a release with no checksum in the registry', static fn () => PluginMarketplace::install('beta'), 'does not vouch');
    $mpInstalled = PluginMarketplace::install('note');
    expect('marketplace install id', $mpInstalled['id'], 'note');
    expect('marketplace install origin', $mpInstalled['origin'], 'user');
    expect('marketplace zipball url', in_array('https://api.github.com/repos/acme/sneeze-note/zipball/v0.1.0', $mpRequests, true), true);
    expect('marketplace temp zip removed', glob($installDir . '/data/plugin-download-*.zip'), []);
    expect('marketplace no update when current', PluginMarketplace::listing()['plugins'][0]['update_available'], false);
    $mpVersion = '0.2.0';
    $mpUpdate = PluginMarketplace::listing()['plugins'][0];
    expect('marketplace update available', $mpUpdate['update_available'], true);
    expect('marketplace installed version', $mpUpdate['installed_version'], '0.1.0');
    Plugins::delete('note');
    GitHubUpdater::$fetcher = null;
} else {
    echo "skip plugin zip (ZipArchive missing)\n";
}

$lifeDir = $installDir . '/data/plugins/lifecycle';
mkdir($lifeDir, 0755, true);
file_put_contents($lifeDir . '/Plugin.php', <<<'PHP'
<?php
class LifecyclePlugin implements SneezePlugin, SneezePluginLifecycle
{
    public static array $calls = [];
    public static bool $failUninstall = false;
    public function boot(PluginApi $api): void {}
    public function onEnable(PluginApi $api): void
    {
        self::$calls[] = 'enable';
        Database::pdo()->exec('CREATE TABLE IF NOT EXISTS lifecycle_rows (id INTEGER PRIMARY KEY)');
        $api->setOption('seeded', true);
        @mkdir($api->path('cache'));
        file_put_contents($api->path('cache/marker.txt'), 'x');
    }
    public function onDisable(PluginApi $api): void
    {
        self::$calls[] = 'disable';
    }
    public function onUninstall(PluginApi $api): void
    {
        self::$calls[] = 'uninstall';
        if (self::$failUninstall) {
            throw new RuntimeException('table locked');
        }
        Database::pdo()->exec('DROP TABLE IF EXISTS lifecycle_rows');
        @unlink($api->path('cache/marker.txt'));
    }
}
PHP);
file_put_contents($lifeDir . '/plugin.json', json_encode([
    'id' => 'lifecycle',
    'name' => 'Lifecycle',
    'version' => '1.0.0',
    'description' => 'Cleanup fixture',
    'api' => 2,
    'entry' => 'Plugin.php',
    'class' => 'LifecyclePlugin',
    'capabilities' => [],
]));
$lifeTable = static fn (): bool => (bool) Database::pdo()->query("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = 'lifecycle_rows'")->fetchColumn();
Plugins::reboot();
$lifeEnabled = Plugins::enable('lifecycle');
expect('lifecycle enabled', $lifeEnabled['enabled'], true);
expect('lifecycle flag reported', $lifeEnabled['lifecycle'], true);
expect('onEnable ran once', LifecyclePlugin::$calls, ['enable']);
expect('onEnable created table', $lifeTable(), true);
Plugins::enable('lifecycle');
expect('re-enable skips onEnable', LifecyclePlugin::$calls, ['enable']);
$lifeDisabled = Plugins::disable('lifecycle');
expect('lifecycle disabled', $lifeDisabled['enabled'], false);
expect('onDisable ran', LifecyclePlugin::$calls, ['enable', 'disable']);
expect('disable keeps table', $lifeTable(), true);
Plugins::disable('lifecycle');
expect('disabling twice skips onDisable', LifecyclePlugin::$calls, ['enable', 'disable']);

Plugins::enable('lifecycle');
LifecyclePlugin::$calls = [];
LifecyclePlugin::$failUninstall = true;
try {
    Plugins::delete('lifecycle');
    expect('failing cleanup blocks delete', false, true);
} catch (PluginCleanupException $e) {
    expectContains('failing cleanup blocks delete', $e->getMessage(), 'table locked');
}
expect('failed cleanup keeps files', is_dir($lifeDir), true);
expect('failed cleanup keeps options', (PluginApi::forPlugin(['id' => 'lifecycle', 'version' => '1'], $lifeDir))->option('seeded'), true);
expect('failed cleanup keeps table', $lifeTable(), true);

LifecyclePlugin::$failUninstall = false;
LifecyclePlugin::$calls = [];
$wiped = Plugins::uninstall('lifecycle');
expect('uninstall ran disable then cleanup', LifecyclePlugin::$calls, ['disable', 'uninstall']);
expect('uninstall cleanup ran', $wiped['cleanup'], 'ran');
expect('uninstall leaves plugin disabled', $wiped['plugin']['enabled'], false);
expect('uninstall keeps files', is_file($lifeDir . '/Plugin.php'), true);
expect('uninstall dropped table', $lifeTable(), false);
expect('uninstall removed plugin file', is_file($lifeDir . '/cache/marker.txt'), false);
expect('uninstall cleared options', (PluginApi::forPlugin(['id' => 'lifecycle', 'version' => '1'], $lifeDir))->options(), []);

Plugins::enable('lifecycle');
LifecyclePlugin::$failUninstall = true;
LifecyclePlugin::$calls = [];
$forced = Plugins::delete('lifecycle', true);
expect('forced delete reports failure', $forced['cleanup'], 'failed');
expectContains('forced delete warning', (string) $forced['warning'], 'table locked');
expect('forced delete removed files', is_dir($lifeDir), false);
expect('forced delete removed record', pluginById(Plugins::listPayload(false)['plugins'], 'lifecycle'), null);
expect('forced delete cleared options', (PluginApi::forPlugin(['id' => 'lifecycle', 'version' => '1'], $installDir))->options(), []);
Database::pdo()->exec('DROP TABLE IF EXISTS lifecycle_rows');
LifecyclePlugin::$failUninstall = false;

$failEnableDir = $installDir . '/data/plugins/badenable';
mkdir($failEnableDir, 0755, true);
file_put_contents($failEnableDir . '/Plugin.php', "<?php\nclass BadEnablePlugin implements SneezePlugin, SneezePluginLifecycle { public function boot(PluginApi \$api): void {} public function onEnable(PluginApi \$api): void { throw new RuntimeException('no db'); } public function onDisable(PluginApi \$api): void {} public function onUninstall(PluginApi \$api): void {} }\n");
file_put_contents($failEnableDir . '/plugin.json', json_encode([
    'id' => 'badenable',
    'name' => 'Bad enable',
    'version' => '1',
    'description' => '',
    'api' => 2,
    'entry' => 'Plugin.php',
    'class' => 'BadEnablePlugin',
    'capabilities' => [],
]));
Plugins::reboot();
try {
    Plugins::enable('badenable');
    expect('failing onEnable rejected', false, true);
} catch (PluginException $e) {
    expectContains('failing onEnable rejected', $e->getMessage(), 'no db');
}
expect('failing onEnable leaves plugin disabled', pluginById(Plugins::listPayload(false)['plugins'], 'badenable')['enabled'] ?? true, false);
$plainUninstall = Plugins::uninstall('example');
expect('bundled uninstall keeps plugin', $plainUninstall['plugin']['origin'], 'bundled');
expect('bundled uninstall disables', $plainUninstall['plugin']['enabled'], false);
try {
    Plugins::delete('example');
    expect('bundled delete refused', false, true);
} catch (PluginException $e) {
    expectContains('bundled delete refused', $e->getMessage(), 'bundled');
}
Plugins::delete('badenable');
Plugins::enable('example');

$headingType = null;
foreach (BlockTypeRepository::all() as $type) {
    if (($type['slug'] ?? '') === 'heading') {
        $headingType = $type;
    }
}
expect('heading type seeded', $headingType !== null, true);
$draftTree = [
    [
        'id' => 1,
        'block_type_id' => (int) $headingType['id'],
        'slot' => 'content',
        'data' => ['text' => 'A', 'level' => 'h2'],
        'children' => [],
    ],
    [
        'id' => 2,
        'block_type_id' => (int) $headingType['id'],
        'slot' => 'content',
        'data' => ['text' => 'B', 'level' => 'h2'],
        'children' => [
            [
                'id' => 3,
                'slot' => 'content',
                'data' => ['text' => 'C', 'level' => 'h3'],
                'children' => [],
            ],
        ],
    ],
];
$patchedTree = PluginDraft::patchBlockData($draftTree, 1, ['text' => 'A2']);
expect('patch changes target', $patchedTree[0]['data']['text'], 'A2');
expect('patch keeps other keys', $patchedTree[0]['data']['level'], 'h2');
expect('patch leaves sibling', $patchedTree[1]['data']['text'], 'B');
expect('patch leaves child', $patchedTree[1]['children'][0]['data']['text'], 'C');
expect('patch leaves source', $draftTree[0]['data']['text'], 'A');
$replacedTree = PluginDraft::updateBlockData($draftTree, 2, ['text' => 'only']);
expect('update replaces data', $replacedTree[1]['data'], ['text' => 'only']);
expect('update leaves sibling', $replacedTree[0]['data']['text'], 'A');
$removedTree = PluginDraft::removeBlock($draftTree, 2);
expect('remove drops block', count($removedTree), 1);
expect('remove keeps sibling', $removedTree[0]['id'], 1);
$insertedTree = PluginDraft::insertBlock($draftTree, [
    'slug' => 'heading',
    'index' => 0,
    'data' => ['text' => 'New'],
]);
expect('insert at index', $insertedTree[0]['data']['text'], 'New');
expect('insert uses negative id', $insertedTree[0]['id'] < 0, true);
expect('insert shifts sibling', $insertedTree[1]['id'], 1);
expect('insert keeps following', $insertedTree[2]['id'], 2);
expect('insert leaves source count', count($draftTree), 2);
$childTree = PluginDraft::insertBlock($draftTree, [
    'type_id' => (int) $headingType['id'],
    'parent_id' => 2,
    'index' => 0,
    'data' => ['text' => 'Child'],
]);
expect('insert under parent', $childTree[1]['children'][0]['data']['text'], 'Child');
expect('insert keeps previous child', $childTree[1]['children'][1]['id'], 3);
$writer = PluginApi::forPlugin([
    'id' => 'writer',
    'name' => 'Writer',
    'version' => '1',
    'capabilities' => ['site.write'],
], $installDir);
expect('api patch matches helper', $writer->patchBlockData($draftTree, 1, ['text' => 'A2'])[0]['data']['text'], 'A2');
try {
    PluginDraft::removeBlock($draftTree, 99);
    expect('missing block rejected', false, true);
} catch (PluginException $e) {
    expectContains('missing block rejected', $e->getMessage(), 'not found');
}
try {
    PluginDraft::insertBlock($draftTree, ['slug' => 'heading', 'parent_id' => 99]);
    expect('missing parent rejected', false, true);
} catch (PluginException $e) {
    expectContains('missing parent rejected', $e->getMessage(), 'Parent');
}

$png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
$imported = $writer->importMediaBytes('pixel.png', $png);
expect('media bytes mime', $imported['mime'] ?? '', 'image/png');
expect('media bytes stored', is_file(Config::dataDir() . '/uploads/' . ($imported['storage_key'] ?? '')), true);
$apiFolder = $writer->createMediaFolder('Plugin files');
$apiItem = $writer->importMediaBytes('tagged.png', $png . "\0", ['folder_id' => $apiFolder['id'], 'tags' => ['Imported', 'api'], 'title' => 'Tagged', 'alt' => 'one pixel']);
expect('import options set the folder', $apiItem['folder_id'] ?? null, $apiFolder['id']);
expect('import options set tags', $apiItem['tags'] ?? [], ['api', 'imported']);
expect('import options set alt', $apiItem['alt'] ?? '', 'one pixel');
expect('import ignores unknown options', array_key_exists('uploaded_by', $writer->importMediaBytes('other.png', $png . "\1", ['uploaded_by' => 99])), true);
// PluginApi calls that used to end the request now throw PluginException.
foreach ([
    'mediaItem missing id' => [static fn () => PluginApi::forPlugin(['id' => 'mreader2', 'name' => 'R', 'version' => '1', 'capabilities' => ['site.read']], $installDir)->mediaItem(99999999), 'Media not found'],
    'importMediaBytes bad type' => [static fn () => $writer->importMediaBytes('evil.exe', 'MZ not allowed'), 'File type not allowed'],
] as $label => [$call, $msg]) {
    try {
        $call();
        expect("$label throws", false, true);
    } catch (PluginException $e) {
        expect("$label throws PluginException", $e->getMessage(), $msg);
    }
}
expect('Response::$throw restored', Response::$throw, false);
foreach ([
    'plugin/wipe/sliders?slider=12' => 'plugin/wipe/sliders?slider=12',
    'plugin/wipe/sliders?a=1&b=x%20y' => 'plugin/wipe/sliders?a=1&b=x%20y',
    'pages/about?x=<b>' => '',
    'pages/../x?a=1' => '',
    '/pages?a=1' => '',
] as $in => $out) {
    expect("notice link $in", Notifications::cleanLink($in), $out);
}
$apiReader = PluginApi::forPlugin(['id' => 'mreader', 'name' => 'R', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
expect('reader finds media by tag', array_column($apiReader->media(['tag' => 'api']), 'id'), [$apiItem['id']]);
expect('reader gets one item', $apiReader->mediaItem($apiItem['id'])['title'], 'Tagged');
expect('reader lists folders', array_column($apiReader->mediaFolders(), 'name'), ['Plugin files']);
expect('reader lists tags', array_column($apiReader->mediaTags(), 'tag'), ['api', 'imported']);
expect('reader sees no usage', $apiReader->mediaUsage($apiItem['id']), []);
$apiUpdated = $writer->updateMedia($apiItem['id'], ['alt' => 'changed', 'add_tags' => ['x']]);
expect('plugin updates media', [$apiUpdated['alt'], $apiUpdated['tags']], ['changed', ['api', 'imported', 'x']]);
expect('plugin bulk update', $writer->updateMediaMany([$apiItem['id']], ['folder_id' => null])[0]['folder_id'], null);
try {
    $apiReader->updateMedia($apiItem['id'], ['alt' => 'nope']);
    expect('reader cannot update media', false, true);
} catch (PluginException $e) {
    expectContains('reader cannot update media', $e->getMessage(), 'site.write');
}
$apiRenamed = $writer->updateMediaFolder($apiFolder['id'], ['name' => 'Renamed']);
expect('plugin renames a folder', $apiRenamed['name'], 'Renamed');
$writer->deleteMediaFolder($apiFolder['id']);
expect('plugin deletes a folder', $apiReader->mediaFolders(), []);
$writer->deleteMedia($apiItem['id']);
expect('plugin deletes media', in_array($apiItem['id'], array_column($apiReader->media(), 'id'), true), false);
try {
    $writer->importMediaFromUrl('file:///etc/passwd');
    expect('media url rejects file scheme', false, true);
} catch (PluginException $e) {
    expectContains('media url rejects file scheme', $e->getMessage(), 'http');
}
try {
    $writer->importMediaFromUrl('ftp://example.com/a.png');
    expect('media url rejects ftp', false, true);
} catch (PluginException $e) {
    expectContains('media url rejects ftp', $e->getMessage(), 'http');
}
$toolchainOff = $writer->saveToolchain(['typescript' => false]);
expect('toolchain saved off', $toolchainOff['typescript'] ?? true, false);
$toolchainOn = $writer->saveToolchain(['typescript' => true]);
expect('toolchain saved on', $toolchainOn['typescript'] ?? false, true);

$selectDir = $installDir . '/plugins/selectdemo';
mkdir($selectDir, 0755, true);
file_put_contents($selectDir . '/Plugin.php', "<?php\nclass SelectDemoPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
file_put_contents($selectDir . '/plugin.json', json_encode([
    'id' => 'selectdemo',
    'name' => 'Select demo',
    'version' => '1',
    'description' => '',
    'api' => 1,
    'entry' => 'Plugin.php',
    'class' => 'SelectDemoPlugin',
    'capabilities' => [],
    'settings' => [[
        'key' => 'provider',
        'label' => 'Provider',
        'type' => 'select',
        'options' => ['openai', ['value' => 'mistral', 'label' => 'Mistral']],
    ]],
]));
$selectManifest = PluginManifest::parse($selectDir);
expect('select string option', $selectManifest['settings'][0]['options'][0], ['value' => 'openai', 'label' => 'openai']);
expect('select pair option', $selectManifest['settings'][0]['options'][1], ['value' => 'mistral', 'label' => 'Mistral']);
$badSelect = $selectDir . '-bad';
mkdir($badSelect, 0755, true);
copy($selectDir . '/Plugin.php', $badSelect . '/Plugin.php');
$badJson = json_decode((string) file_get_contents($selectDir . '/plugin.json'), true);
$badJson['id'] = 'selectdemo-bad';
$badJson['class'] = 'SelectDemoPlugin';
$badJson['settings'][0]['options'] = [];
file_put_contents($badSelect . '/plugin.json', json_encode($badJson));
try {
    PluginManifest::parse($badSelect);
    expect('select requires options', false, true);
} catch (PluginException $e) {
    expectContains('select requires options', $e->getMessage(), 'options');
}
Plugins::reboot();
Plugins::enable('selectdemo');
$selectSaved = Plugins::saveSettings('selectdemo', ['provider' => 'mistral']);
$providerRow = null;
foreach ($selectSaved as $row) {
    if (($row['key'] ?? '') === 'provider') {
        $providerRow = $row;
    }
}
expect('select setting saved', $providerRow['value'] ?? '', 'mistral');
try {
    Plugins::saveSettings('selectdemo', ['provider' => 'nope']);
    expect('select rejects unknown', false, true);
} catch (PluginException $e) {
    expectContains('select rejects unknown', $e->getMessage(), 'listed');
}
expect('select keeps previous', PluginApi::forPlugin($selectManifest, $selectDir)->option('provider'), 'mistral');

expect('slow route streams', Plugins::routeStreams('GET', '/api/plugin/example/slow'), true);
expect('ping route is json', Plugins::routeStreams('GET', '/api/plugin/example/ping'), false);
$slow = Plugins::invoke('GET', '/api/plugin/example/slow');
expect('slow returns generator', $slow instanceof Generator, true);
$slowEvents = [];
foreach ($slow as $event) {
    $slowEvents[] = $event;
}
expect('slow event count', count($slowEvents), 2);
expect('slow event done', $slowEvents[1]['done'] ?? false, true);
$encoded = Plugins::encodeEvent($slowEvents[0]) . Plugins::encodeEvent($slowEvents[1]);
expectContains('sse data line', $encoded, 'data: {"step":1}');
expect('sse frames', substr_count($encoded, "\n\n"), 2);

$legacyPdo = Database::pdo();
$legacyPdo->prepare(
    'INSERT INTO cms_sources (name, adapter, config_json, last_error) VALUES (?, ?, ?, ?)'
)->execute(['Legacy source', 'http_json', '{"url":"https://example.com/items"}', null]);
$legacySourceId = (int) $legacyPdo->lastInsertId();
$legacyPdo->prepare(
    'INSERT INTO cms_posts (
        title, slug, body_markdown, body_html, excerpt, featured_image, author_name, author_url,
        categories_json, tags_json, status, published_at, seo_title, seo_description, og_image,
        canonical_url, robots
     ) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
)->execute([
    'Legacy post',
    'legacy-post',
    '# Hi',
    '<h1>Hi</h1>',
    'An excerpt',
    'uploads/legacy.jpg',
    'Ada',
    'https://example.com/ada',
    '["news"]',
    '["seo"]',
    'published',
    '2026-01-02 03:04:05',
    'Legacy SEO',
    'Legacy description',
    'uploads/og.jpg',
    'https://example.com/legacy-post',
    'index,follow',
]);
$legacyPostId = (int) $legacyPdo->lastInsertId();
$legacyPdo->prepare(
    'INSERT INTO cms_entries (source_id, external_id, data_json) VALUES (?, ?, ?)'
)->execute([$legacySourceId, 'ext-1', '{"title":"Remote"}']);
$headingId = (int) $headingType['id'];
$legacyPdo->prepare(
    'INSERT INTO page_blocks (page_id, block_type_id, slot, sort_order, data_json, cms_source_id, cms_entry_key)
     VALUES (?, ?, ?, ?, ?, ?, ?)'
)->execute([
    (int) $home['id'],
    $headingId,
    'content',
    50,
    '{"text":"Bound","level":"h2"}',
    $legacySourceId,
    'ext-1',
]);
$legacyBlockId = (int) $legacyPdo->lastInsertId();
$legacyPdo->exec('PRAGMA user_version = 6');
unset($legacyPdo);
remigrate();
$copiedPosts = pluginOption('cms', 'posts');
expect('legacy post count', is_array($copiedPosts) ? count($copiedPosts) : 0, 1);
expect('legacy post slug', $copiedPosts[0]['slug'] ?? '', 'legacy-post');
expect('legacy post id', $copiedPosts[0]['id'] ?? 0, $legacyPostId);
expect('legacy post categories', $copiedPosts[0]['categories'] ?? null, ['news']);
expect('legacy post tags', $copiedPosts[0]['tags'] ?? null, ['seo']);
expect('legacy post markdown', $copiedPosts[0]['body_markdown'] ?? '', '# Hi');
expect('legacy post html', $copiedPosts[0]['body_html'] ?? '', '<h1>Hi</h1>');
expect('legacy post published at', $copiedPosts[0]['published_at'] ?? '', '2026-01-02 03:04:05');
expect('legacy next post id', pluginOption('cms', 'next_post_id'), $legacyPostId + 1);
$copiedSources = pluginOption('cms', 'sources');
expect('legacy source adapter', $copiedSources[0]['adapter'] ?? '', 'http_json');
expect('legacy source config url', $copiedSources[0]['config']['url'] ?? '', 'https://example.com/items');
expect('legacy next source id', pluginOption('cms', 'next_source_id'), $legacySourceId + 1);
$copiedEntries = pluginOption('cms', 'entries');
expect('legacy entry id', $copiedEntries[0]['external_id'] ?? '', 'ext-1');
expect('legacy entry title', $copiedEntries[0]['data']['title'] ?? '', 'Remote');
$bound = Database::pdo()->prepare('SELECT data_json, cms_source_id FROM page_blocks WHERE id = ?');
$bound->execute([$legacyBlockId]);
$boundRow = $bound->fetch();
$boundData = json_decode((string) ($boundRow['data_json'] ?? ''), true);
expect('legacy binding source', $boundData['_cms']['source_id'] ?? null, $legacySourceId);
expect('legacy binding key', $boundData['_cms']['entry_key'] ?? null, 'ext-1');
expect('legacy binding keeps text', $boundData['text'] ?? '', 'Bound');
expect('legacy column kept', $boundRow['cms_source_id'] !== null, true);
expect('legacy posts table kept', (int) Database::pdo()->query('SELECT COUNT(*) FROM cms_posts')->fetchColumn(), 1);

unset($bound);
Database::pdo()->prepare('UPDATE cms_posts SET title = ? WHERE id = ?')->execute(['Changed', $legacyPostId]);
Database::pdo()->exec('PRAGMA user_version = 6');
remigrate();
expect('legacy copy skipped', pluginOption('cms', 'posts')[0]['title'] ?? '', 'Legacy post');
expect('legacy table not dropped', (int) Database::pdo()->query('SELECT COUNT(*) FROM cms_posts')->fetchColumn(), 1);
expect('user version is latest', (int) Database::pdo()->query('PRAGMA user_version')->fetchColumn(), Database::LATEST_VERSION);

$socialCols = [];
foreach (Database::pdo()->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
    $socialCols[] = $col['name'];
}
expect('social columns after remigrate', array_values(array_intersect(['og_title', 'og_image', 'canonical_url', 'noindex'], $socialCols)), ['og_title', 'og_image', 'canonical_url', 'noindex']);

expectContains('default og title', $written, '<meta property="og:title"');
expectContains('default twitter card', $written, '<meta name="twitter:card" content="summary">');
expect('default no robots tag', str_contains($written, 'name="robots"'), false);
expect('default no canonical', str_contains($written, 'rel="canonical"'), false);

$social = PageRepository::create([
    'title' => 'Social Page',
    'slug' => 'social-page',
    'template_id' => (int) $home['template_id'],
    'seo_description' => 'Share "me" & more',
    'og_title' => 'Shared <title>',
    'og_image' => $large['path'],
    'canonical_url' => 'https://example.com/social-page.html',
    'noindex' => true,
]);
expect('social og_title stored', $social['og_title'], 'Shared <title>');
expect('social og_image stored', $social['og_image'], $large['path']);
expect('social canonical stored', $social['canonical_url'], 'https://example.com/social-page.html');
expect('social noindex stored', $social['noindex'], true);

$socialResult = (new Publisher())->publishPage((int) $social['id']);
$socialHtml = file_get_contents($siteRoot . '/' . $socialResult['path']) ?: '';
expectContains('robots noindex tag', $socialHtml, '<meta name="robots" content="noindex">');
expectContains('canonical tag', $socialHtml, '<link rel="canonical" href="https://example.com/social-page.html">');
expectContains('og:title escaped', $socialHtml, '<meta property="og:title" content="Shared &lt;title&gt;">');
expectContains('og:description escaped', $socialHtml, 'content="Share &quot;me&quot; &amp; more"');
expectContains('og:url from canonical', $socialHtml, '<meta property="og:url" content="https://example.com/social-page.html">');
expectContains('og:image absolute site file', $socialHtml, '<meta property="og:image" content="https://example.com/' . MediaStore::publicPath($large['storage_key']) . '">');
expectContains('twitter large card', $socialHtml, '<meta name="twitter:card" content="summary_large_image">');
expect('og:image not inlined', str_contains($socialHtml, 'content="data:'), false);
expect('og:image copied to site', is_file(MediaStore::publishedAbs($large['storage_key'])), true);
expect('meta tags before style', strpos($socialHtml, 'og:title') < strpos($socialHtml, '<style'), true);
$socialSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
$socialRev = PageRepository::revisions((int) $social['id'])[0] ?? [];
$socialSnap = PageRepository::revision((int) $social['id'], (int) ($socialRev['id'] ?? 0))['snapshot']['page'] ?? [];
expect('snapshot keeps noindex', $socialSnap['noindex'] ?? null, true);
expect('snapshot keeps canonical', $socialSnap['canonical_url'] ?? null, 'https://example.com/social-page.html');
expect('noindex page left out of sitemap', str_contains($socialSitemap, 'social-page'), false);
expectContains('sitemap keeps home', $socialSitemap, 'index.html');

$socialPreview = (new Compiler())->compilePage((int) $social['id'], true);
expectContains('preview og:image uses studio url', $socialPreview, 'api/media/file/' . $large['id'] . '">');

$socialDraft = (new Compiler())->compilePage((int) $social['id'], true, ['noindex' => false, 'canonical_url' => 'not a url', 'og_image' => 'https://cdn.example.com/x.png']);
expect('draft noindex off', str_contains($socialDraft, 'name="robots"'), false);
expect('invalid canonical skipped', str_contains($socialDraft, 'rel="canonical"'), false);
expectContains('external og:image kept', $socialDraft, '<meta property="og:image" content="https://cdn.example.com/x.png">');

$socialKept = PageRepository::update((int) $social['id'], ['title' => 'Social Page 2']);
expect('update keeps og_title', $socialKept['og_title'], 'Shared <title>');
expect('update keeps noindex', $socialKept['noindex'], true);
$socialOff = PageRepository::update((int) $social['id'], ['noindex' => 'false', 'og_title' => '']);
expect('update clears noindex', $socialOff['noindex'], false);
expect('update clears og_title', $socialOff['og_title'], '');
(new Publisher())->publishPage((int) $social['id']);
expectContains('indexed page back in sitemap', file_get_contents($siteRoot . '/sitemap.xml') ?: '', 'social-page');

$ownTpl = TemplateRepository::get((int) $home['template_id']);
$ownTpl['html'] = str_replace('</head>', '<meta property="og:title" content="{{page.og_title}} | custom"><link rel="canonical" href="{{page.canonical}}"></head>', $ownTpl['html']);
$ownHtml = (new Compiler())->compilePage((int) $social['id'], false, ['template' => $ownTpl]);
expect('template og:title not duplicated', substr_count($ownHtml, 'property="og:title"'), 1);
expectContains('template uses og_title context', $ownHtml, 'content="Social Page | custom"');
expect('template canonical not duplicated', substr_count($ownHtml, 'rel="canonical"'), 1);

// Site backup and restore
if ((int) Database::pdo()->query("SELECT COUNT(*) FROM users WHERE role = 'admin'")->fetchColumn() === 0) {
    Database::pdo()->prepare('INSERT INTO users (username, password_hash, role) VALUES (?, ?, ?)')
        ->execute(['backup-admin', password_hash('secret-pass', PASSWORD_DEFAULT), 'admin']);
}
$backupMedia = addMediaFile('backup-bytes', 'backup.txt', 'text/plain');
$backupHomeId = (int) Database::pdo()->query("SELECT id FROM pages WHERE slug = 'index'")->fetchColumn();
Database::pdo()->prepare('UPDATE pages SET title = ? WHERE id = ?')->execute(['Before backup', $backupHomeId]);
$backupZip = SiteBackup::create();
$zipCheck = new ZipArchive();
$zipCheck->open($backupZip);
$backupManifest = json_decode((string) $zipCheck->getFromName('manifest.json'), true);
expect('backup manifest format', $backupManifest['format'] ?? null, SiteBackup::FORMAT);
expect('backup manifest schema', $backupManifest['schema_version'] ?? null, (int) Database::pdo()->query('PRAGMA user_version')->fetchColumn());
expect('backup has database', $zipCheck->locateName('sneeze.db') !== false, true);
expect('backup has upload', $zipCheck->getFromName('uploads/' . $backupMedia['storage_key']), 'backup-bytes');
$zipCheck->close();

$homeTitle = static fn () => (string) Database::pdo()->query("SELECT title FROM pages WHERE id = {$backupHomeId}")->fetchColumn();
Database::pdo()->prepare('UPDATE pages SET title = ? WHERE id = ?')->execute(['After backup', $backupHomeId]);
@unlink(MediaStore::draftAbs($backupMedia['storage_key']));
file_put_contents(Config::draftUploadDir() . '/stray.txt', 'stray');

unset($pdoRestore, $legacyPdo, $oldMatch, $auditStmt, $bound);
$restored = SiteBackup::restore($backupZip);
expect('restore brings back page title', $homeTitle(), 'Before backup');
expect('restore brings back upload', (string) @file_get_contents(MediaStore::draftAbs($backupMedia['storage_key'])), 'backup-bytes');
expect('restore replaces uploads folder', is_file(Config::draftUploadDir() . '/stray.txt'), false);
expect('restore reports pages', $restored['pages'] > 0, true);
expect('restore logs audit', (int) Database::pdo()->query("SELECT COUNT(*) FROM audit_log WHERE action = 'restore_site_backup'")->fetchColumn(), 1);
$safety = SiteBackup::safetyBackups();
expect('safety backup listed', $safety[0]['name'] ?? null, $restored['safety_backup']);
expect('safety backup path', SiteBackup::safetyPath($restored['safety_backup']) !== null, true);
expect('safety path rejects traversal', SiteBackup::safetyPath('../sneeze.db'), null);
$zipCheck->open((string) SiteBackup::safetyPath($restored['safety_backup']));
expect('safety backup has stray upload', $zipCheck->getFromName('uploads/stray.txt'), 'stray');
$zipCheck->close();
expect('no restore leftovers', array_values(array_diff(
    glob(Config::dataDir() . '/{site-restore-*,site-backup-*,*.pre-restore-*}', GLOB_BRACE) ?: [],
    [$backupZip]
)), []);

$badBackup = static function (string $label, callable $mutate) use ($backupZip): string {
    $copy = Config::dataDir() . '/bad-' . bin2hex(random_bytes(4)) . '.zip';
    copy($backupZip, $copy);
    $zip = new ZipArchive();
    $zip->open($copy);
    $mutate($zip);
    $zip->close();
    try {
        SiteBackup::restore($copy);
        $message = '';
    } catch (RuntimeException $e) {
        $message = $e->getMessage();
    } finally {
        @unlink($copy);
    }
    return $message;
};
$dbWith = static function (string $sql) use ($backupZip): string {
    $zip = new ZipArchive();
    $zip->open($backupZip);
    $tmp = Config::dataDir() . '/bad-db-' . bin2hex(random_bytes(4)) . '.db';
    file_put_contents($tmp, (string) $zip->getFromName('sneeze.db'));
    $zip->close();
    $pdo = new PDO('sqlite:' . $tmp);
    $pdo->exec($sql);
    $pdo = null;
    $bytes = (string) file_get_contents($tmp);
    @unlink($tmp);
    return $bytes;
};
Database::pdo()->prepare('UPDATE pages SET title = ? WHERE id = ?')->execute(['Live', $backupHomeId]);
$safetyCount = count(SiteBackup::safetyBackups());
expectContains('restore rejects missing manifest', $badBackup('manifest', fn ($z) => $z->deleteName('manifest.json')), 'not a Sneeze site backup');
expectContains('restore rejects traversal', $badBackup('slip', fn ($z) => $z->addFromString('uploads/../../evil.php', 'x')), 'unexpected file');
expectContains('restore rejects other folders', $badBackup('plugins', fn ($z) => $z->addFromString('plugins/x/plugin.json', '{}')), 'unexpected file');
expectContains('restore rejects non-sqlite', $badBackup('junk', fn ($z) => $z->addFromString('sneeze.db', 'not a database')), 'not a SQLite file');
$newer = $dbWith('PRAGMA user_version = 999');
expectContains('restore rejects newer schema', $badBackup('newer', fn ($z) => $z->addFromString('sneeze.db', $newer)), 'newer than this Sneeze');
$noAdmin = $dbWith("UPDATE users SET role = 'editor'");
expectContains('restore rejects no admin', $badBackup('admin', fn ($z) => $z->addFromString('sneeze.db', $noAdmin)), 'no admin user');
expectContains('restore rejects non-zip', (function (): string {
    $junk = Config::dataDir() . '/junk.zip';
    file_put_contents($junk, 'nope');
    try {
        SiteBackup::restore($junk);
        return '';
    } catch (RuntimeException $e) {
        return $e->getMessage();
    } finally {
        @unlink($junk);
    }
})(), 'not a zip');
expect('rejected restore keeps live data', $homeTitle(), 'Live');
expect('rejected restore takes no safety backup', count(SiteBackup::safetyBackups()), $safetyCount);
expect('rejected restore leaves no work dirs', glob(Config::dataDir() . '/site-restore-*'), []);
@unlink($backupZip);

// ---- Media Manager: metadata, folders, tags, search, replace, bulk, hooks ----
$mm = new MediaStore();
$mmEvents = [];
foreach ([PluginHooks::MEDIA_SAVED, PluginHooks::MEDIA_UPDATED, PluginHooks::MEDIA_REPLACED, PluginHooks::MEDIA_DELETED] as $mmHook) {
    PluginHooks::listen($mmHook, static function (array $context) use (&$mmEvents, $mmHook): void {
        $mmEvents[] = [$mmHook, $context];
    }, 10, 'media-manager-test', 'action');
}
$mmGd = function_exists('imagecreatetruecolor');
$mmPng = static function (int $w, int $h, int $shade): string {
    $img = imagecreatetruecolor($w, $h);
    imagefill($img, 0, 0, imagecolorallocate($img, $shade, 40, 90));
    ob_start();
    imagepng($img);
    return (string) ob_get_clean();
};
$mmDir = sys_get_temp_dir() . '/sneeze-mm-' . bin2hex(random_bytes(3));
mkdir($mmDir, 0755, true);

$mmFolder = MediaStore::createFolder('Photos');
expect('folder created', $mmFolder['name'], 'Photos');
$mmChild = MediaStore::createFolder('2026', $mmFolder['id']);
expect('subfolder path', $mmChild['path'], 'Photos / 2026');
expect('subfolder depth', $mmChild['depth'], 1);
expect('folder list sorted by path', array_column(MediaStore::folders(), 'path'), ['Photos', 'Photos / 2026']);
expect('folder name unique per parent', Database::pdo()->query("SELECT COUNT(*) FROM media_folders WHERE name = 'Photos'")->fetchColumn() == 1, true);
if ($mmGd) {
    $mmFile = $mmDir . '/team photo.png';
    file_put_contents($mmFile, $mmPng(64, 32, 200));
    $mmEvents = [];
    $mmItem = $mm->ingest($mmFile, 'Team Photo.png', 0, true, ['folder_id' => $mmChild['id'], 'tags' => 'Team, Staff, team', 'title' => 'Our team', 'alt' => 'Six people', 'caption' => 'Spring offsite']);
    expect('ingest keeps metadata title', $mmItem['title'], 'Our team');
    expect('ingest alt', $mmItem['alt'], 'Six people');
    expect('ingest folder', $mmItem['folder_id'], $mmChild['id']);
    expect('tags are lower case and unique', $mmItem['tags'], ['staff', 'team']);
    expect('image dimensions stored', [$mmItem['width'], $mmItem['height']], [64, 32]);
    expect('item type', $mmItem['type'], 'image');
    expect('thumbnail written', is_string($mmItem['thumb']) && str_starts_with($mmItem['thumb'], 'api/media/thumb/'), true);
    expect('media.saved carries folder', $mmEvents[0][1]['folder_id'] ?? null, $mmChild['id']);
    expect('media.saved carries tags', $mmEvents[0][1]['tags'] ?? null, ['staff', 'team']);
    expect('duplicate flag false for new file', $mmItem['duplicate'], false);

    $mmSame = $mm->ingest($mmFile, 'copy.png', 0, true, ['dedupe' => true]);
    expect('identical bytes reuse the item', [$mmSame['id'], $mmSame['duplicate']], [$mmItem['id'], true]);
    $mmCount = (int) Database::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn();
    $mmAgain = $mm->ingest($mmFile, 'copy.png', 0);
    expect('ingest does not dedupe by default', $mmAgain['id'] !== $mmItem['id'], true);
    expect('second copy stored', (int) Database::pdo()->query('SELECT COUNT(*) FROM media')->fetchColumn(), $mmCount + 1);
    $mm->delete((int) $mmAgain['id'], true);

    expect('search by title', array_column($mm->list(['q' => 'our team']), 'id'), [$mmItem['id']]);
    expect('search by tag text', in_array($mmItem['id'], array_column($mm->list(['q' => 'staf']), 'id'), true), true);
    expect('search by caption', array_column($mm->list(['q' => 'offsite']), 'id'), [$mmItem['id']]);
    expect('search treats % literally', $mm->list(['q' => '%']), []);
    expect('filter by tag', array_column($mm->list(['tag' => 'team']), 'id'), [$mmItem['id']]);
    expect('filter by two tags needs both', $mm->list(['tag' => ['team', 'nope']]), []);
    expect('filter by folder', array_column($mm->list(['folder_id' => $mmChild['id']]), 'id'), [$mmItem['id']]);
    expect('parent folder alone is empty', $mm->list(['folder_id' => $mmFolder['id']]), []);
    expect('parent folder recursive finds child files', array_column($mm->list(['folder_id' => $mmFolder['id'], 'recursive' => true]), 'id'), [$mmItem['id']]);
    expect('folder 0 means unfiled', in_array($mmItem['id'], array_column($mm->list(['folder_id' => 0]), 'id'), true), false);
    expect('filter by type', in_array($mmItem['id'], array_column($mm->list(['type' => 'image']), 'id'), true), true);
    expect('filter by other type', in_array($mmItem['id'], array_column($mm->list(['type' => 'document']), 'id'), true), false);
    $mmPage = $mm->query(['limit' => 1]);
    expect('query pages with a limit', [count($mmPage['items']), $mmPage['total'] >= 1], [1, true]);
    expect('tag counts', array_values(array_filter(MediaStore::tags(), static fn(array $t): bool => $t['tag'] === 'team'))[0]['count'] ?? 0, 1);

    $mmEvents = [];
    $mmUpdated = $mm->update($mmItem['id'], ['title' => 'The team', 'add_tags' => ['2026'], 'remove_tags' => ['staff'], 'folder_id' => null]);
    expect('update title', $mmUpdated['title'], 'The team');
    expect('update tags add and remove', $mmUpdated['tags'], ['2026', 'team']);
    expect('update clears folder', $mmUpdated['folder_id'], null);
    expect('media.updated lists changes', $mmEvents[0][1]['changes'] ?? null, ['title', 'folder_id', 'tags']);
    $mmEvents = [];
    $mm->update($mmItem['id'], ['title' => 'The team']);
    expect('no media.updated when nothing changed', $mmEvents, []);
    $mmRenamed = $mm->update($mmItem['id'], ['filename' => '../../evil/name.png']);
    expect('filename loses directories', $mmRenamed['filename'], 'name.png');
    expect('rename keeps storage key', $mmRenamed['storage_key'], $mmItem['storage_key']);
    $mmReplaced = $mm->update($mmItem['id'], ['tags' => 'a, b']);
    expect('tags replace', $mmReplaced['tags'], ['a', 'b']);

    $mmMany = $mm->updateMany([$mmItem['id']], ['folder_id' => $mmChild['id'], 'add_tags' => 'bulk']);
    expect('bulk move and tag', [$mmMany[0]['folder_id'], in_array('bulk', $mmMany[0]['tags'], true)], [$mmChild['id'], true]);
    expect('folder count follows items', MediaStore::folder($mmChild['id'])['count'], 1);

    // Replace keeps id, key, and URL; only the bytes change.
    $mmNew = $mmDir . '/new.png';
    file_put_contents($mmNew, $mmPng(120, 60, 10));
    $mmEvents = [];
    $mmSwapped = $mm->replaceFromPath($mmItem['id'], $mmNew, 0);
    expect('replace keeps the storage key', $mmSwapped['storage_key'], $mmItem['storage_key']);
    expect('replace updates dimensions', [$mmSwapped['width'], $mmSwapped['height']], [120, 60]);
    expect('replace updates size', $mmSwapped['size'], filesize($mmNew));
    expect('replace fires media.replaced', $mmEvents[0][0] ?? '', PluginHooks::MEDIA_REPLACED);
    expect('replaced bytes on disk', sha1_file(MediaStore::draftAbs($mmItem['storage_key'])), sha1_file($mmNew));

    // Usage: ids that share a prefix are not confused (file/1 versus file/12).
    $mmUsage = MediaStore::usageMap([$mmItem['id']]);
    expect('usage map has the id', array_key_exists($mmItem['id'], $mmUsage), true);
    $mmHtml = '<img src="api/media/file/' . $mmItem['id'] . '"><img src="api/media/file/' . $mmItem['id'] . '0">';
    $mmRewritten = MediaStore::applyToDocument($mmHtml, true, 'index');
    expectContains('preview rewrites the exact id', $mmRewritten, 'api/media/file/' . $mmItem['id'] . '"');
    expectContains('preview leaves a longer id alone', $mmRewritten, 'api/media/file/' . $mmItem['id'] . '0"');

    // Preview URLs repeat neither the studio address nor the studio path
    $previewHostWas = $_SERVER['HTTP_HOST'] ?? null;
    $_SERVER['HTTP_HOST'] = 'studio.example.test';
    $mmFileUrl = MediaStore::fileUrl((int) $mmItem['id']);
    $mmAgain = MediaStore::applyToDocument('<img src="' . $mmFileUrl . '"><img src="/api/media/file/' . $mmItem['id'] . '">', true, 'index');
    expect('preview media url is not repeated', $mmAgain, '<img src="' . $mmFileUrl . '"><img src="' . $mmFileUrl . '">');
    expect('preview media url has one studio address', substr_count($mmAgain, 'studio.example.test'), 2);
    if ($previewHostWas === null) {
        unset($_SERVER['HTTP_HOST']);
    } else {
        $_SERVER['HTTP_HOST'] = $previewHostWas;
    }

    // Bulk delete: used files are refused unless forced.
    $mmSecondFile = $mmDir . '/second.png';
    file_put_contents($mmSecondFile, $mmPng(8, 8, 99));
    $mmSecond = $mm->ingest($mmSecondFile, 'second.png', 0);
    $mmEvents = [];
    $mmDeleted = $mm->deleteMany([$mmItem['id'], $mmSecond['id'], 999999], true);
    expect('bulk delete returns deleted ids', $mmDeleted, [$mmItem['id'], $mmSecond['id']]);
    expect('bulk delete fires media.deleted per file', count(array_filter($mmEvents, static fn(array $e): bool => $e[0] === PluginHooks::MEDIA_DELETED)), 2);
    expect('delete removes tags', (int) Database::pdo()->query('SELECT COUNT(*) FROM media_tags WHERE media_id = ' . (int) $mmItem['id'])->fetchColumn(), 0);
    expect('delete removes the file', is_file(MediaStore::draftAbs($mmItem['storage_key'])), false);
    expect('delete removes the thumbnail', is_file(Config::dataDir() . '/thumbs/' . $mmItem['id'] . '.jpg'), false);
}

// Folder delete moves children and files up.
$mmGrand = MediaStore::createFolder('Grand', $mmChild['id']);
$mmPdfBytes = "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n";
$mmPdf = addMediaFile($mmPdfBytes, 'folder.pdf', 'application/pdf');
Database::pdo()->prepare('UPDATE media SET folder_id = ? WHERE id = ?')->execute([$mmChild['id'], $mmPdf['id']]);
MediaStore::deleteFolder($mmChild['id']);
expect('deleted folder is gone', in_array('Photos / 2026', array_column(MediaStore::folders(), 'path'), true), false);
expect('subfolder moved up', MediaStore::folder($mmGrand['id'])['parent_id'], $mmFolder['id']);
expect('files moved up', $mm->get($mmPdf['id'])['folder_id'], $mmFolder['id']);
expect('pdf type', $mm->get($mmPdf['id'])['type'], 'document');
expect('pdf has no dimensions', $mm->get($mmPdf['id'])['width'], null);
expect('type filter document', in_array($mmPdf['id'], array_column($mm->list(['type' => 'document']), 'id'), true), true);

// Replacement must keep the extension, or pages that link the file would break.
$mmBad = $mmDir . '/bad.pdf';
file_put_contents($mmBad, $mmPdfBytes);
expect('mime to type', [MediaStore::typeOf('video/mp4'), MediaStore::typeOf('audio/mpeg'), MediaStore::typeOf('font/woff2'), MediaStore::typeOf('text/plain')], ['video', 'audio', 'font', 'other']);
expect('tags normalise', MediaStore::normalizeTags(" Hello,  WORLD ,hello,,a,b\n"), ['hello', 'world', 'a', 'b']);
expect('tags accept a list', MediaStore::normalizeTags(['X', 'x', ' y ']), ['x', 'y']);
expect('tags cap length', mb_strlen(MediaStore::normalizeTags([str_repeat('z', 90)])[0]), 40);
$mmLimits = MediaStore::limits();
expect('limits cap at the library maximum', $mmLimits['max_bytes'] <= 10 * 1024 * 1024, true);
expect('limits list extensions', in_array('pdf', $mmLimits['extensions'], true) && in_array('webm', $mmLimits['extensions'], true), true);

$mm->deleteMany([$mmPdf['id']], true);
MediaStore::deleteFolder($mmGrand['id']);
MediaStore::deleteFolder($mmFolder['id']);
expect('all test folders removed', MediaStore::folders(), []);
PluginHooks::forget('media-manager-test');
foreach (glob($mmDir . '/*') ?: [] as $mmTmp) {
    @unlink($mmTmp);
}
@rmdir($mmDir);

// Plugin API: media methods and the reference stay in step.
$mmApiNames = array_column(PluginApi::reference(), 'method');
foreach (['media', 'mediaItem', 'mediaFolders', 'mediaTags', 'mediaUsage', 'updateMedia', 'updateMediaMany', 'replaceMedia', 'deleteMedia', 'createMediaFolder', 'updateMediaFolder', 'deleteMediaFolder'] as $mmMethod) {
    expect('reference lists ' . $mmMethod, in_array($mmMethod, $mmApiNames, true), true);
    expect('PluginApi has ' . $mmMethod, method_exists(PluginApi::class, $mmMethod), true);
}
expect('media hooks are core hooks', [PluginHooks::isCore('media.updated'), PluginHooks::isCore('media.replaced')], [true, true]);
$mmClient = array_column(PluginClient::reference(), 'name');
expect('client documents pickMedia and uploadMedia', [in_array('sneeze.studio.pickMedia', $mmClient, true), in_array('sneeze.studio.uploadMedia', $mmClient, true)], [true, true]);

