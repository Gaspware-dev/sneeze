<?php

declare(strict_types=1);

// Suite file: Plugin API 9 additions for slider plugins (multi-select media picker, lazy block assets, file downloads
// from routes). Shares globals and database state with the files before it.

// ---- Media picker: multiple selection ----
$p9Media = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/media.js');
$p9Admin = (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php');
expectContains('picker reads options.multiple', $p9Media, 'options.multiple === true');
expectContains('picker caps the choice with options.max', $p9Media, 'Number(options.max)');
expectContains('Shift-click chooses a range', $p9Media, 'event.shiftKey');
expectContains('cards in multi mode are toggle buttons', $p9Media, "aria-pressed");
expectContains('confirm shows the count', $p9Media, '`Add ${count} selected`');
expectContains('picker has a confirm button and count', $p9Admin, 'id="media-pick-confirm"');
expectContains('picker count is a live region', $p9Admin, 'id="media-pick-count" aria-live="polite"');
$p9Client = array_column(PluginClient::reference(), 'signature', 'name');
expectContains('client reference documents multiple and max', $p9Client['sneeze.studio.pickMedia'] ?? '', 'multiple?: boolean, max?: number');

// ---- Lazy block assets and downloads ----
$p9Dir = $installDir . '/plugins/wipe9';
mkdir($p9Dir . '/assets', 0755, true);
file_put_contents($p9Dir . '/assets/lightbox.js', 'export default 1;');
file_put_contents($p9Dir . '/assets/lightbox.css', '.lb{top:0}');
file_put_contents($p9Dir . '/assets/main.js', 'window.__w9=1;');
file_put_contents($p9Dir . '/secret.txt', 'plugin file');
file_put_contents($p9Dir . '/Plugin.php', <<<'PHP'
<?php
class Wipe9Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->registerBlockType([
            'slug' => 'show', 'name' => 'Wipe 9', 'category' => 'content',
            'assets' => ['js' => 'assets/main.js', 'lazy' => ['lightbox' => 'assets/lightbox.js', 'lightbox-css' => 'assets/lightbox.css']],
            'render' => static fn (array $data, array $ctx): string => '<div data-lb="' . htmlspecialchars($api->assetUrl('show', 'lightbox')) . '"></div>',
        ]);
    }
}
PHP);
file_put_contents($p9Dir . '/plugin.json', json_encode([
    'id' => 'wipe9', 'name' => 'Wipe 9', 'version' => '1.0.0', 'description' => 'API 9 fixture',
    'api' => 9, 'entry' => 'Plugin.php', 'class' => 'Wipe9Plugin', 'capabilities' => ['site.read', 'site.write', 'routes'],
]));
Plugins::reboot();
$p9Info = Plugins::enable('wipe9');
expect('api 9 fixture boots', [$p9Info['enabled'], $p9Info['error'] ?? null], [true, null]);
$p9Api = PluginApi::forPlugin(PluginManifest::parse($p9Dir), $p9Dir);

expect('lazy files are copied to the site', [
    file_get_contents($siteRoot . '/plugin-assets/wipe9/wipe9-show--lightbox.js'),
    file_get_contents($siteRoot . '/plugin-assets/wipe9/wipe9-show--lightbox-css.css'),
], ['export default 1;', '.lb{top:0}']);
expect('lazy files are declared outputs', [PluginOutputs::ownerOf('plugin-assets/wipe9/wipe9-show--lightbox.js'), PluginOutputs::ownerOf('plugin-assets/wipe9/wipe9-show--lightbox-css.css')], ['wipe9', 'wipe9']);
expect('lazy files join the deploy file set', isset(Deployer::fileSet()['plugin-assets/wipe9/wipe9-show--lightbox.js']), true);
$p9Type = Database::pdo()->query("SELECT * FROM block_types WHERE slug = 'wipe9-show'")->fetch();
$p9Schema = Json::object($p9Type['schema_json']);
expect('lazy files are not in the linked assets', array_keys($p9Schema['assets']), ['js']);
$p9Url = $p9Api->assetUrl('show', 'lightbox');
expect('assetUrl gives the published url with a version hash', preg_match('#plugin-assets/wipe9/wipe9-show--lightbox\.js\?v=[0-9a-f]{8}$#', $p9Url), 1);
expectThrows('assetUrl refuses an unknown name', static fn () => $p9Api->assetUrl('show', 'nope'), 'No lazy asset');
$p9Page = PageRepository::create(['title' => 'Wipe9 page', 'slug' => 'wipe9-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $p9Page['id'], ['blocks' => [['block_type_id' => (int) $p9Type['id'], 'data' => [], 'children' => []]]]);
$p9Html = (new Compiler())->compilePage((int) $p9Page['id'], false);
expect('the page links the main script but never a lazy file', [
    preg_match('#<script src="[^"]*wipe9-show\.js\?v=[0-9a-f]{8}" defer>#', $p9Html),
    preg_match('#<(script|link)[^>]*lightbox#', $p9Html),
], [1, 0]);
expectContains('render() puts the lazy url in the markup', $p9Html, 'data-lb="' . htmlspecialchars($p9Url) . '"');
file_put_contents($p9Dir . '/assets/lightbox.js', 'export default 2;');
Plugins::reboot();
expect('a changed lazy file is copied again', file_get_contents($siteRoot . '/plugin-assets/wipe9/wipe9-show--lightbox.js'), 'export default 2;');
$p9Api = PluginApi::forPlugin(PluginManifest::parse($p9Dir), $p9Dir);
expect('a changed lazy file changes the url hash', $p9Api->assetUrl('show', 'lightbox') !== $p9Url, true);
$p9Bad = static fn (array $lazy) => static fn () => $p9Api->registerBlockType(['slug' => 'bad', 'name' => 'Bad', 'render' => static fn (): string => '', 'assets' => ['lazy' => $lazy]]);
expectThrows('lazy name must be simple', $p9Bad(['Bad Name' => 'assets/lightbox.js']), 'lower case');
expectThrows('lazy file must exist', $p9Bad(['x' => 'assets/missing.js']), 'existing .js or .css');
expectThrows('lazy file must be js or css', $p9Bad(['x' => 'secret.txt']), 'existing .js or .css');
expectThrows('lazy file cannot leave the plugin folder', $p9Bad(['x' => '../Plugin.php']), 'escapes');
$p9Old = PluginApi::forPlugin(['id' => 'p9old', 'name' => 'x', 'version' => '1', 'api' => 8, 'capabilities' => ['site.read', 'site.write', 'routes']], $p9Dir);
expectThrows('lazy assets need api 9', static fn () => $p9Old->registerBlockType(['slug' => 'o', 'name' => 'O', 'render' => static fn (): string => '', 'assets' => ['lazy' => ['a' => 'assets/lightbox.js']]]), 'needs plugin API 9');
expectThrows('assetUrl needs api 9', static fn () => $p9Old->assetUrl('show', 'lightbox'), 'needs plugin API 9');

// ---- Downloads ----
array_map('unlink', glob(sys_get_temp_dir() . '/sneeze-dl-wipe9-*') ?: []);
$p9Zip = $p9Api->download('PK-bytes', 'slider.zip', 'application/zip');
expect('download() returns a marker', $p9Zip instanceof PluginDownload, true);
expect('disposition is an attachment with a safe name', $p9Zip->disposition(), 'attachment; filename="slider.zip"; filename*=UTF-8\'\'slider.zip');
expectContains('disposition keeps a unicode name and strips quotes and paths', $p9Api->download('x', "../ev\"il/Bilde æøå.zip", 'application/zip')->disposition(), "filename*=UTF-8''Bilde%20%C3%A6%C3%B8%C3%A5.zip");
expectThrows('download() refuses a bad content type', static fn () => $p9Api->download('x', 'a.zip', "text/html\r\nX: y"), 'content type');
expectThrows('download() refuses an empty name', static fn () => $p9Api->download('x', '..', 'application/zip'), 'file name');
expectThrows('download() refuses more than 32 MB', static fn () => $p9Api->download(str_repeat('a', PluginDownload::MAX_BYTES + 1), 'big.bin'), '32 MB');
$p9Tmp = $p9Api->tempFile();
file_put_contents($p9Tmp, 'zipdata');
expect('downloadFile() accepts a tempFile()', $p9Api->downloadFile($p9Tmp, 'a.zip', 'application/zip') instanceof PluginDownload, true);
expect('downloadFile() accepts a file in the plugin folder', $p9Api->downloadFile($p9Dir . '/secret.txt', 'a.txt', 'text/plain') instanceof PluginDownload, true);
expectThrows('downloadFile() refuses other paths', static fn () => $p9Api->downloadFile($installDir . '/data/config.json', 'c.json', 'application/json'), 'only sends files');
expectThrows('downloadFile() refuses ../ out of the plugin folder', static fn () => $p9Api->downloadFile($p9Dir . '/../wipe/Plugin.php', 'p.php', 'text/plain'), 'only sends files');
expectThrows('downloadFile() refuses a file that is not there', static fn () => $p9Api->downloadFile($p9Dir . '/none.txt', 'n.txt'), 'existing file');
$p9Foreign = tempnam(sys_get_temp_dir(), 'sneeze-foreign-');
expectThrows('downloadFile() refuses a temp file the plugin did not make', static fn () => $p9Api->downloadFile((string) $p9Foreign, 'f.txt'), 'only sends files');
@unlink((string) $p9Foreign);
expectThrows('download needs api 9', static fn () => $p9Old->download('x', 'a.zip'), 'needs plugin API 9');
expectThrows('downloadFile needs api 9', static fn () => $p9Old->downloadFile($p9Dir . '/secret.txt', 'a.txt'), 'needs plugin API 9');
expectThrows('tempFile needs api 9', static fn () => $p9Old->tempFile(), 'needs plugin API 9');
expect('every download method is in the reference', array_values(array_intersect(['download', 'downloadFile', 'tempFile', 'assetUrl'], array_column(PluginApi::reference(), 'method'))), ['download', 'downloadFile', 'tempFile', 'assetUrl']);

// What goes on the wire: send() ends the request, so run it in a child process for the body and read headers() for the rest.
$p9Run = static function (string $body) use ($installDir): string {
    $script = $installDir . '/dl-' . bin2hex(random_bytes(4)) . '.php';
    file_put_contents($script, "<?php\ndeclare(strict_types=1);\nspl_autoload_register(static function (string \$c): void { \$f = " . var_export(SNEEZE_ROOT . '/lib/', true) . " . \$c . '.php'; if (is_file(\$f)) { require \$f; } });\n" . $body);
    $out = (string) shell_exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($script) . ' 2>&1');
    @unlink($script);
    return $out;
};
expect('the download headers', $p9Zip->headers(), [
    'Content-Type: application/zip',
    'Content-Disposition: attachment; filename="slider.zip"; filename*=UTF-8\'\'slider.zip',
    'X-Content-Type-Options: nosniff',
    'Cache-Control: private, no-store',
    'Content-Length: 8',
]);
expect('send() writes the bytes and nothing else', $p9Run("PluginDownload::bytes('PK-bytes', 'slider.zip', 'application/zip')->send();"), 'PK-bytes');
@unlink($p9Tmp);
$p9Out = $p9Run('$t = PluginDownload::tempFile("wipe9"); file_put_contents($t, "filedata"); PluginDownload::file($t, "/nonexistent", "f.bin", "application/octet-stream")->send();');
expect('a tempFile() download streams the file', $p9Out, 'filedata');
$p9Left = glob(sys_get_temp_dir() . '/sneeze-dl-wipe9-*') ?: [];
expect('a sent tempFile() is deleted', count($p9Left), 0);

// ---- Library file access: mediaFile() ----
$p9Draft = addMediaFile(str_repeat('v', 6 * 1024 * 1024), 'clip.mp4', 'video/mp4');
$p9DraftPath = $p9Api->mediaFile($p9Draft['id']);
expect('mediaFile() gives the draft original of an unpublished item', [$p9DraftPath, $p9Api->mediaItem($p9Draft['id'])['published']], [realpath(MediaStore::draftAbs($p9Draft['storage_key'])), false]);
expect('mediaFile() has no 5 MB limit', filesize($p9DraftPath), 6 * 1024 * 1024);
expectThrows('readSiteFile() cannot see the unpublished original', static fn () => $p9Api->readSiteFile($p9Draft['path']) ?? throw new PluginException('not there'), 'not there');
$p9Pub = addMediaFile('published-bytes', 'doc.pdf', 'application/pdf');
MediaStore::copyToSite($p9Pub);
expect('the published fixture is published', $p9Api->mediaItem($p9Pub['id'])['published'], true);
expect('mediaFile() gives the original of a published item', file_get_contents($p9Api->mediaFile($p9Pub['id'])), 'published-bytes');
@unlink(MediaStore::draftAbs($p9Pub['storage_key']));
expect('mediaFile() falls back to the published copy when the draft is gone', $p9Api->mediaFile($p9Pub['id']), realpath(MediaStore::publishedAbs($p9Pub['storage_key'])));
expectThrows('mediaFile() throws for an unknown id', static fn () => $p9Api->mediaFile(999999), 'Media not found');
expectThrows('mediaFile needs api 9', static fn () => $p9Old->mediaFile($p9Draft['id']), 'needs plugin API 9');
$p9NoRead = PluginApi::forPlugin(['id' => 'p9noread', 'name' => 'x', 'version' => '1', 'api' => 9, 'capabilities' => ['routes']], $p9Dir);
expectThrows('mediaFile needs site.read', static fn () => $p9NoRead->mediaFile($p9Draft['id']), 'missing capability site.read');
expect('mediaFile is in the reference', in_array('mediaFile', array_column(PluginApi::reference(), 'method'), true), true);

$p9Send = $p9Api->downloadFile($p9DraftPath, 'clip.mp4', 'video/mp4');
expect('downloadFile() accepts a mediaFile() path and keeps it', [$p9Send->path, $p9Send->deleteAfter], [$p9DraftPath, false]);
expect('a mediaFile() download has the file size', in_array('Content-Length: ' . (6 * 1024 * 1024), $p9Send->headers(), true), true);
$p9Other = addMediaFile('other-bytes', 'other.mp4', 'video/mp4');
expectThrows('downloadFile() refuses a library file not handed out by mediaFile()', static fn () => $p9Api->downloadFile(MediaStore::draftAbs($p9Other['storage_key']), 'o.mp4'), 'only sends files');
expectThrows('downloadFile() still refuses other paths', static fn () => $p9Api->downloadFile($installDir . '/data/config.json', 'c.json', 'application/json'), 'only sends files');
$p9Small = $p9Api->mediaFile($p9Other['id']);
$p9Out = $p9Run('PluginDownload::allowMediaFile(' . var_export($p9Small, true) . '); PluginDownload::file(' . var_export($p9Small, true) . ', "/nonexistent", "o.mp4", "video/mp4")->send();');
expect('downloadFile(mediaFile()) sends the bytes', $p9Out, 'other-bytes');
expect('a sent mediaFile() original is not deleted', [is_file($p9Small), file_get_contents($p9Small)], [true, 'other-bytes']);

Plugins::uninstall('wipe9');
expect('uninstall removes lazy asset files', [is_file($siteRoot . '/plugin-assets/wipe9/wipe9-show--lightbox.js'), is_file($siteRoot . '/plugin-assets/wipe9/wipe9-show--lightbox-css.css')], [false, false]);
