<?php

declare(strict_types=1);

// Suite file (lines 8157-8424 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Plugin API 7: additions for slider plugins (select options, assets, usage, consent, deep links) ----
$wRepo = SNEEZE_ROOT;
$wDir = $installDir . '/plugins/wipe';
mkdir($wDir . '/assets', 0755, true);
file_put_contents($wDir . '/assets/wipe.css', '.wipe{display:block}');
file_put_contents($wDir . '/assets/wipe.js', 'window.__wipe=1;');
file_put_contents($wDir . '/Plugin.php', <<<'PHP'
<?php
class WipePlugin implements SneezePlugin
{
    public static array $renderErrors = [];
    public static int $imageMedia = 0;

    public function boot(PluginApi $api): void
    {
        $api->registerBlockType([
            'slug' => 'slider', 'name' => 'Wipe slider', 'category' => 'content',
            'schema' => ['fields' => [
                ['name' => 'slider', 'label' => 'Slider', 'type' => 'select', 'options_route' => 'sliders'],
                ['name' => 'mode', 'label' => 'Mode', 'type' => 'select', 'options' => [['value' => 'fade', 'label' => 'Fade'], 'slide']],
                ['name' => 'slider_id', 'label' => 'Id', 'type' => 'text', 'hidden' => true],
            ]],
            'css' => '.wipe-inline{color:red}',
            'assets' => ['css' => 'assets/wipe.css', 'js' => 'assets/wipe.js'],
            'render' => static function (array $data, array $ctx) use ($api): string {
                $out = '<div class="wipe">' . htmlspecialchars((string) ($data['slider'] ?? '')) . '</div>';
                try {
                    if (self::$imageMedia > 0) {
                        $out .= $api->responsiveImage(self::$imageMedia, ['create' => false, 'from' => 'wipe-page']);
                    }
                } catch (Throwable $e) {
                    self::$renderErrors[] = $e->getMessage();
                }
                return $out;
            },
        ]);
    }
}
PHP);
file_put_contents($wDir . '/plugin.json', json_encode([
    'id' => 'wipe', 'name' => 'Wipe', 'version' => '1.0.0', 'description' => 'Slider fixture',
    'api' => 7, 'entry' => 'Plugin.php', 'class' => 'WipePlugin', 'capabilities' => ['site.read', 'site.write', 'studio', 'compile'],
]));
Plugins::reboot();
$wInfo = Plugins::enable('wipe');
expect('wipe fixture boots', [$wInfo['enabled'], $wInfo['error'] ?? null], [true, null]);
$wApi = PluginApi::forPlugin(PluginManifest::parse($wDir), $wDir);
$wType = Database::pdo()->query("SELECT * FROM block_types WHERE slug = 'wipe-slider'")->fetch();
$wSchema = Json::object($wType['schema_json']);

// 1. Schema keeps {value, label} options, options_route and hidden
expect('select options as pairs and strings are stored', $wSchema['fields'][1]['options'], [['value' => 'fade', 'label' => 'Fade'], 'slide']);
expect('options_route and hidden are stored', [$wSchema['fields'][0]['options_route'], $wSchema['fields'][2]['hidden']], ['sliders', true]);
expect('the schema names its plugin for options_route', $wSchema['plugin'], 'wipe');
$fieldsJs = (string) file_get_contents($wRepo . '/assets/js/fields.js');
expectContains('Write tab loads options from the plugin route', $fieldsJs, 'api/plugin/${encodeURIComponent(pluginId)}/');
expectContains('Write tab skips hidden fields', $fieldsJs, 'if (field.hidden) continue;');
$studioType = BlockTypeRepository::save(['name' => 'Studio slider', 'slug' => 'studio-slider', 'schema' => ['fields' => [
    ['name' => 'pick', 'type' => 'select', 'plugin' => 'wipe', 'options_route' => 'sliders'],
    ['name' => 'sel', 'type' => 'select', 'options' => [['value' => 'a', 'label' => 'A']]],
    ['name' => 'secret', 'type' => 'text', 'hidden' => true],
]], 'html' => '<p>{{pick}}</p>']);
$studioSchema = BlockTypeRepository::get((int) $studioType['id'])['schema'];
expect('a studio-made type keeps the new field keys', [$studioSchema['fields'][0]['options_route'], $studioSchema['fields'][1]['options'][0]['label'], $studioSchema['fields'][2]['hidden']], ['sliders', 'A', true]);

// 8. Block data outside the schema is dropped on save, from the studio and from saveBlocks()
$wPage = PageRepository::create(['title' => 'Wipe page', 'slug' => 'wipe-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
$wBlock = ['block_type_id' => (int) $wType['id'], 'data' => ['slider' => '12', 'slider_id' => '12', 'stray' => 'x', 'nested' => ['a' => 1]], 'children' => []];
PageRepository::update((int) $wPage['id'], ['blocks' => [$wBlock]]);
$wSaved = PageRepository::tree((int) $wPage['id'])[0]['data'];
expect('studio save keeps schema fields (hidden too)', [$wSaved['slider'], $wSaved['slider_id']], ['12', '12']);
expect('studio save drops keys that are not schema fields', [array_key_exists('stray', $wSaved), array_key_exists('nested', $wSaved)], [false, false]);
expect('a schema field missing from the data is stored empty', $wSaved['mode'], '');
$wApi->saveBlocks((int) $wPage['id'], [$wBlock]);
$wSaved2 = PageRepository::tree((int) $wPage['id'])[0]['data'];
expect('saveBlocks drops keys that are not schema fields', [array_key_exists('stray', $wSaved2), $wSaved2['slider']], [false, '12']);
expect('both paths store the same data', $wSaved2, $wSaved);

// 3. Block type assets: files copied once, linked from pages that use the type, only those
expect('assets are copied to the site', file_get_contents($siteRoot . '/plugin-assets/wipe/wipe-slider.css'), '.wipe{display:block}');
expect('assets are declared outputs', [PluginOutputs::ownerOf('plugin-assets/wipe/wipe-slider.css'), PluginOutputs::ownerOf('plugin-assets/wipe/wipe-slider.js')], ['wipe', 'wipe']);
expect('assets join the deploy file set', isset(Deployer::fileSet()['plugin-assets/wipe/wipe-slider.js']), true);
expect('assets are in the schema', $wSchema['assets'], ['css' => 'plugin-assets/wipe/wipe-slider.css', 'js' => 'plugin-assets/wipe/wipe-slider.js']);
$wHtml = (new Compiler())->compilePage((int) $wPage['id'], false);
expect('a page with the type links the stylesheet', preg_match('#<link rel="stylesheet" href="[^"]*plugin-assets/wipe/wipe-slider\.css\?v=[0-9a-f]{8}">#', $wHtml), 1);
expect('a page with the type links the script with defer', preg_match('#<script src="[^"]*plugin-assets/wipe/wipe-slider\.js\?v=[0-9a-f]{8}" defer></script>#', $wHtml), 1);
expectContains('inline css of the type is still added', $wHtml, '.wipe-inline');
expect('the asset content is not inlined in published pages', str_contains($wHtml, '.wipe{display:block}'), false);
$wOther = PageRepository::create(['title' => 'No slider', 'slug' => 'no-slider', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
$wOtherHtml = (new Compiler())->compilePage((int) $wOther['id'], false);
expect('a page without the type links no asset and has no inline css', [str_contains($wOtherHtml, 'plugin-assets/wipe'), str_contains($wOtherHtml, '.wipe-inline')], [false, false]);
$wPreview = (new Compiler())->compilePage((int) $wPage['id'], true);
expect('the preview inlines the asset files', [str_contains($wPreview, '.wipe{display:block}'), str_contains($wPreview, 'window.__wipe=1;')], [true, true]);
file_put_contents($wDir . '/assets/wipe.css', '.wipe{display:none}');
Plugins::reboot();
expect('a changed asset is copied again', file_get_contents($siteRoot . '/plugin-assets/wipe/wipe-slider.css'), '.wipe{display:none}');
expectThrows('assets must exist in the plugin folder', static fn () => $wApi->registerBlockType(['slug' => 'bad', 'name' => 'Bad', 'render' => static fn (): string => '', 'assets' => ['css' => 'assets/missing.css']]), 'must be an existing .css file');
expectThrows('assets cannot leave the plugin folder', static fn () => $wApi->registerBlockType(['slug' => 'bad', 'name' => 'Bad', 'render' => static fn (): string => '', 'assets' => ['js' => '../Plugin.php']]), 'escapes');

// 4. blockUsage
$wApi->saveBlocks((int) $wPage['id'], [$wBlock, ['block_type_id' => (int) $wType['id'], 'data' => ['slider' => '7'], 'children' => []]]);
$wUse = $wApi->blockUsage('slider');
expect('blockUsage lists the page with both blocks', [count($wUse), $wUse[0]['page_id'], $wUse[0]['slug'], $wUse[0]['title'], $wUse[0]['status'], count($wUse[0]['block_ids'])], [1, (int) $wPage['id'], 'wipe-page', 'Wipe page', 'draft', 2]);
expect('blockUsage takes the full slug too', array_column($wApi->blockUsage('wipe-slider'), 'page_id'), [(int) $wPage['id']]);
$wFiltered = $wApi->blockUsage('slider', ['key' => 'slider', 'value' => 7]);
expect('blockUsage filter matches a data key (as a string)', [count($wFiltered), count($wFiltered[0]['block_ids'])], [1, 1]);
expect('blockUsage filter with no match is empty', $wApi->blockUsage('slider', ['key' => 'slider', 'value' => '99']), []);
expect('blockUsage of an unknown type is empty', $wApi->blockUsage('nothing-here'), []);
expectThrows('blockUsage filter needs key and value', static fn () => $wApi->blockUsage('slider', ['key' => '']), 'filter');
$wGlobal = GlobalSections::create('Wipe section', [['block_type_id' => (int) $wType['id'], 'data' => ['slider' => '31'], 'children' => []]]);
$wHost = PageRepository::create(['title' => 'Host', 'slug' => 'wipe-host', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $wHost['id'], ['blocks' => [['block_type_id' => GlobalSections::typeId(), 'data' => ['section_id' => (int) $wGlobal['id']], 'children' => []]]]);
$wVia = $wApi->blockUsage('slider', ['key' => 'slider', 'value' => '31']);
expect('blockUsage expands a Global section to the pages that place it', [count($wVia), $wVia[0]['page_id'], $wVia[0]['via_global']], [1, (int) $wHost['id'], (int) $wGlobal['id']]);
expect('the global section page itself is not listed', in_array((int) $wGlobal['id'], array_column($wApi->blockUsage('slider'), 'page_id'), true), false);

// 2. Responsive images during compile
$wImg = imagecreatetruecolor(1200, 600);
imagefill($wImg, 0, 0, (int) imagecolorallocate($wImg, 20, 120, 60));
ob_start();
imagejpeg($wImg, null, 90);
$wJpg = (string) ob_get_clean();
imagedestroy($wImg);
$wItem = $tApi->importMediaBytes('wipe.jpg', $wJpg);
$wMedia = $tApi->rendition($wItem['id'], ['w' => 480, 'format' => 'jpg']);
expect('rendition create:false returns an existing file', $wApi->rendition($wItem['id'], ['w' => 480, 'format' => 'jpg', 'create' => false])['path'], $wMedia['path']);
expect('rendition create:false returns null when there is none', $wApi->rendition($wItem['id'], ['w' => 333, 'format' => 'jpg', 'create' => false]), null);
$wRendDir = dirname(MediaStore::publishedAbs(MediaRenditions::DIR . '/x'));
$wBefore = count(glob($wRendDir . '/*') ?: []);
$wHtmlRo = $wApi->responsiveImage($wItem['id'], ['create' => false, 'widths' => [480, 960], 'webp' => false]);
expectContains('read-only responsiveImage uses the existing rendition', $wHtmlRo, basename($wMedia['path']) . ' 480w');
expect('read-only responsiveImage skips widths that have no file', str_contains($wHtmlRo, '960w'), false);
$wFallback = $wApi->responsiveImage($wItem['id'], ['create' => false, 'widths' => [200]]);
expect('with no rendition it falls back to the original file', [str_contains($wFallback, 'srcset'), str_contains($wFallback, 'src="' . $wItem['path'] . '"')], [false, true]);
expect('the fallback is relative to the page', str_contains($wApi->responsiveImage($wItem['id'], ['create' => false, 'widths' => [200], 'from' => 'posts/hello']), 'src="../' . $wItem['path'] . '"'), true);
expect('read-only calls create no files', count(glob($wRendDir . '/*') ?: []), $wBefore);
WipePlugin::$imageMedia = $wItem['id'];
WipePlugin::$renderErrors = [];
$wRendered = (new Compiler())->compilePage((int) $wPage['id'], false);
expect('render() can use responsiveImage(create:false) during compile', [WipePlugin::$renderErrors, str_contains($wRendered, '<picture>')], [[], true]);
$wCompileThrows = '';
PluginHooks::listen(PluginHooks::COMPILE_HTML, static function (mixed $html) use ($wApi, $wItem, &$wCompileThrows): mixed {
    try {
        $wApi->responsiveImage($wItem['id'], []);
    } catch (PluginException $e) {
        $wCompileThrows = $e->getMessage();
    }
    return $html;
}, 10, 'wipe-test', 'filter');
(new Compiler())->compilePage((int) $wPage['id'], false);
expectContains('responsiveImage without create:false still throws during compile', $wCompileThrows, 'cannot be called from a compile hook');
expectContains('the error names create:false', $wCompileThrows, 'create: false');
WipePlugin::$imageMedia = 0;

// 5. Consent contract on published pages
$wConsentJs = '';
foreach (CoreBlocks::types() as $wCore) {
    if ($wCore['slug'] === 'cookie-consent') {
        $wConsentJs = (string) $wCore['js'];
    }
}
foreach (['window.sneeze.consent = { has: has, get: read }', "['necessary', 'preferences', 'statistics', 'marketing', 'embed']", "new CustomEvent('sneeze:consent'", 'window.sneeze = window.sneeze || {}'] as $wNeedle) {
    expectContains('consent script: ' . $wNeedle, $wConsentJs, $wNeedle);
}
if (trim((string) shell_exec('command -v node')) !== '') {
    $wNode = 'const store={};global.localStorage={getItem:k=>k in store?store[k]:null,setItem:(k,v)=>{store[k]=String(v)},removeItem:k=>{delete store[k]}};'
        . 'const events=[];const buttons=[];const mk=v=>({dataset:{consent:v},addEventListener:(e,f)=>{buttons.push([v,f])}});'
        . 'const box={hidden:true,classList:{toggle(){}},querySelectorAll:()=>[mk("accepted"),mk("rejected")]};'
        . 'global.CustomEvent=class{constructor(n,o){this.type=n;this.detail=o.detail}};'
        . 'global.window=global;global.document={documentElement:{setAttribute(){}},querySelectorAll:s=>s==".sz-consent"?[box]:[],addEventListener(){},dispatchEvent:e=>events.push(e)};'
        . 'eval(process.argv[1]);'
        . 'const c=window.sneeze.consent;const out=[c.has("necessary"),c.has("marketing"),c.get()];'
        . 'buttons.find(b=>b[0]=="accepted")[1]();out.push(c.has("marketing"),c.has("nope"),c.get(),events.length,events[0].detail.choice);'
        . 'buttons.find(b=>b[0]=="rejected")[1]();out.push(c.has("embed"),events.length);console.log(JSON.stringify(out));';
    $wOut = shell_exec('node -e ' . escapeshellarg($wNode) . ' ' . escapeshellarg($wConsentJs) . ' 2>&1');
    expect('consent API: necessary always, others only after Accept, event per change', trim((string) $wOut), '[true,false,null,true,false,"accepted",1,"accepted",false,2]');
}
expectContains('the site banner reuses the same script', (string) file_get_contents($wRepo . '/lib/SiteExtras.php'), "\$type['js']");

// 6. Deep links into plugin workspaces
expect('studioUrl keeps its old form', $wApi->studioUrl('api/plugin/wipe/export'), Config::routeUrl('api/plugin/wipe/export'));
expect('studioUrl builds a workspace link with params', $wApi->studioUrl('plugin/sliders', ['slider' => 12]), Config::routeUrl('plugin/wipe/sliders') . '?slider=12');
expect('studioUrl takes a query in the path', $wApi->studioUrl('plugin/sliders?slider=3', ['tab' => 'a b']), Config::routeUrl('plugin/wipe/sliders') . '?slider=3&tab=a+b');
expect('studioUrl leaves the full workspace form alone', $wApi->studioUrl('plugin/other/panel'), Config::routeUrl('plugin/other/panel'));
expect('the studio shell answers plugin/<plugin>/<workspace>', str_contains((string) file_get_contents($wRepo . '/index.php'), '|plugin(?:/[^/]+){1,2})$#'), true);
$wPluginsJs = (string) file_get_contents($wRepo . '/assets/js/plugins.js');
foreach (['params() {', 'openWorkspace(name, options)', 'registerPluginWorkspace(name, workspace.plugin_id, workspace.id)'] as $wNeedle) {
    expectContains('studio bridge: ' . $wNeedle, $wPluginsJs, $wNeedle);
}
if (trim((string) shell_exec('command -v node')) !== '') {
    $wRoutes = (string) file_get_contents($wRepo . '/assets/js/routes.js');
    $wRoutes = str_replace("import { apiUrl } from './api.js';", 'const apiUrl = (p) => "/sneeze/" + p;', $wRoutes);
    $wTmp = sys_get_temp_dir() . '/sneeze-routes-' . getmypid();
    mkdir($wTmp);
    file_put_contents($wTmp . '/routes.mjs', $wRoutes);
    file_put_contents($wTmp . '/check.mjs', "import { parseRoute, routePath, registerPluginWorkspace, paramsQuery } from './routes.mjs';\n"
        . "registerPluginWorkspace('plugin-wipe-sliders', 'wipe', 'sliders');\n"
        . "console.log(JSON.stringify([parseRoute('/sneeze/plugin/wipe/sliders', '?slider=12'), parseRoute('/sneeze/plugin/sliders', '?a=1&b=x'), routePath({workspace: 'plugin-wipe-sliders'}), paramsQuery({slider: 12, skip: null, deep: {a: 1}}), parseRoute('/sneeze/plugin-wipe-sliders', ''), parseRoute('/sneeze/pages/about', '?x=1')]));\n");
    $wRouteOut = shell_exec('node ' . escapeshellarg($wTmp . '/check.mjs') . ' 2>&1');
    expect('routes: deep links parse, build and keep old addresses', trim((string) $wRouteOut), '[{"workspace":"plugin-wipe-sliders","params":{"slider":"12"}},{"workspace":"plugin-wipe-sliders","params":{"a":"1","b":"x"}},"plugin/wipe/sliders","?slider=12",{"workspace":"plugin-wipe-sliders"},{"workspace":"studio","slug":"about"}]');
    array_map('unlink', glob($wTmp . '/*') ?: []);
    rmdir($wTmp);
}

// 7. Studio dialogs are in the reference
$wClient = array_column(PluginClient::reference(), null, 'name');
foreach (['sneeze.studio.confirm', 'sneeze.studio.prompt', 'sneeze.studio.toast', 'sneeze.studio.proposeChange', 'sneeze.studio.params'] as $wName) {
    expect('reference has ' . $wName, isset($wClient[$wName]) && $wClient[$wName]['summary'] !== '' && $wClient[$wName]['signature'] !== '', true);
}
expectContains('confirm documents danger and the cancel result', $wClient['sneeze.studio.confirm']['summary'], 'danger');
expectContains('prompt documents the null on cancel', $wClient['sneeze.studio.prompt']['summary'], 'null');
expectContains('openWorkspace documents params', $wClient['sneeze.studio.openWorkspace']['signature'], 'params');

// The cookie consent script from before window.sneeze.consent is refreshed on connect, unless it was edited
$wOldConsent = <<<'JS'
(function () {
  var KEY = 'sneeze-consent';
  function read() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function write(v) { try { if (v) { localStorage.setItem(KEY, v); } else { localStorage.removeItem(KEY); } } catch (e) {} }
  var boxes = document.querySelectorAll('.sz-consent');
  function activate() {
    document.documentElement.setAttribute('data-consent', read() || 'unset');
    if (read() !== 'accepted') { return; }
    document.querySelectorAll('script[type="text/plain"][data-sneeze-consent]').forEach(function (old) {
      if (old.dataset.consentDone) { return; }
      old.dataset.consentDone = '1';
      var s = document.createElement('script');
      Array.prototype.forEach.call(old.attributes, function (a) { if (a.name !== 'type' && a.name !== 'data-sneeze-consent') { s.setAttribute(a.name, a.value); } });
      s.text = old.text;
      old.parentNode.insertBefore(s, old.nextSibling);
    });
  }
  function show(box, open) { box.hidden = !open; box.classList.toggle('is-floating', open); }
  function sync() { boxes.forEach(function (b) { show(b, read() === null); }); activate(); }
  boxes.forEach(function (box) {
    box.querySelectorAll('[data-consent]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        write(btn.dataset.consent);
        sync();
        document.dispatchEvent(new CustomEvent('sneeze:consent', { detail: { choice: btn.dataset.consent } }));
      });
    });
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href="#cookie-settings"]');
    if (a) { e.preventDefault(); write(null); sync(); }
  });
  window.sneezeConsent = { get: read, reset: function () { write(null); sync(); } };
  sync();
})();
JS;
Database::pdo()->prepare("UPDATE block_types SET js = ? WHERE slug = 'cookie-consent'")->execute([$wOldConsent . "// edited"]);
remigrate();
expect('an edited consent script is left alone', str_contains((string) Database::pdo()->query("SELECT js FROM block_types WHERE slug = 'cookie-consent'")->fetchColumn(), '// edited'), true);
Database::pdo()->prepare("UPDATE block_types SET js = ? WHERE slug = 'cookie-consent'")->execute([$wOldConsent]);
remigrate();
expect('an untouched old consent script gets window.sneeze.consent', str_contains((string) Database::pdo()->query("SELECT js FROM block_types WHERE slug = 'cookie-consent'")->fetchColumn(), 'window.sneeze.consent'), true);

// Uninstall removes the asset files
Plugins::uninstall('wipe');
expect('uninstall removes block type asset files', [is_file($siteRoot . '/plugin-assets/wipe/wipe-slider.css'), is_file($siteRoot . '/plugin-assets/wipe/wipe-slider.js')], [false, false]);

// Uninstall cleans up
$a7Uninstall = Plugins::uninstall('api7');
expect('uninstall removes declared outputs', is_file($siteRoot . '/api7-data.json'), false);
expect('uninstall removes the code block type', (int) Database::pdo()->query("SELECT COUNT(*) FROM block_types WHERE slug = 'api7-badge'")->fetchColumn(), 0);
expect('uninstall drops taxonomy tables', in_array('plug_api7_tax_tag', PluginStore::existingTables('api7'), true), false);

