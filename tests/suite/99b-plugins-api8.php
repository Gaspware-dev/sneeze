<?php

declare(strict_types=1);

// Suite file: Plugin API 8 (registries, version gating, facades) and the compatibility fixtures for API 1 to 7
// (tests/fixtures/plugin-api/vN). Shares globals and database state with the files before it.

// ---- Compatibility fixtures: a plugin written for API N still loads and works under the current API ----
expect('plugin api 9 is current', PluginApi::VERSION, 9);
expect('plugin api policy is documented', is_file(SNEEZE_ROOT . '/docs/PLUGIN-API-POLICY.md'), true);
$c8Policy = (string) file_get_contents(SNEEZE_ROOT . '/docs/PLUGIN-API-POLICY.md');
foreach (['two API versions', 'PluginLog', 'MIN_VERSION', 'one release'] as $c8Phrase) {
    expectContains('policy mentions ' . $c8Phrase, $c8Policy, $c8Phrase);
}
for ($c8v = 1; $c8v <= 8; $c8v++) {
    copyPluginDir(SNEEZE_ROOT . '/tests/fixtures/plugin-api/v' . $c8v, $installDir . '/plugins/compat-v' . $c8v);
}
Plugins::reboot();
foreach (range(1, 8) as $c8v) {
    $c8Manifest = json_decode((string) file_get_contents(SNEEZE_ROOT . '/tests/fixtures/plugin-api/v' . $c8v . '/plugin.json'), true);
    expect('fixture v' . $c8v . ' declares its API', $c8Manifest['api'], $c8v);
    $c8Rec = Plugins::enable('compat-v' . $c8v);
    expect('api ' . $c8v . ' plugin boots under api 9', [$c8Rec['enabled'], $c8Rec['error'] ?? null], [true, null]);
    expect('api ' . $c8v . ' plugin ran boot()', pluginOption('compat-v' . $c8v, 'booted'), 'v' . $c8v);
}
expect('v1: apply() reaches a plugin filter', PluginHooks::filter('compat.v1.value', 'x'), 'x+v1');
expect('v1: pages() works', pluginOption('compat-v1', 'page_count') >= 1, true);
expect('v2: onEnable ran', pluginOption('compat-v2', 'enabled_hook'), 'ran');
expect('v3: media() and studioUrl() work', [pluginOption('compat-v3', 'media_is_list'), str_contains((string) pluginOption('compat-v3', 'studio_url'), 'pages')], [true, true]);
expect('v4: plugin deploy target is registered', isset(Deploy::types()['compat-v4']), true);
expect('v5: listSiteFiles() and secrets work', [pluginOption('compat-v5', 'files_is_list'), pluginOption('compat-v5', 'secret_roundtrip')], [true, 'abc']);
Scheduler::run('test');
expect('v5: scheduler.run reaches the plugin', pluginOption('compat-v5', 'scheduler_ran'), true);
expect('v6: page kind registered', [pluginOption('compat-v6', 'kind'), PageKinds::get('compat-v6.note') !== null], ['compat-v6.note', true]);
expect('v6: data store works', pluginOption('compat-v6', 'rows') >= 1, true);
expect('v7: generated pages and jsonLd work', [pluginOption('compat-v7', 'ld'), count(GeneratedPages::live())], ['Thing', 1]);
expect('v8: registries work', [pluginOption('compat-v8', 'kinds_is_list'), pluginOption('compat-v8', 'targets_have_ftp')], [true, true]);
// Every method the catalog lists still exists on PluginApi (the MIN_VERSION promise).
$c8Missing = [];
foreach (PluginApi::reference() as $c8M) {
    if (!method_exists(PluginApi::class, $c8M['method'])) {
        $c8Missing[] = $c8M['method'];
    }
}
expect('every catalogued PluginApi method exists', $c8Missing, []);

// ---- Facades: capability checks stay central ----
$c8Bare = PluginApi::forPlugin(['id' => 'c8bare', 'name' => 'x', 'version' => '1', 'capabilities' => []], $installDir . '/plugins/compat-v1');
foreach ([
    'site.read' => static fn () => $c8Bare->pages(),
    'site.write' => static fn () => $c8Bare->saveBlocks(1, []),
    'studio' => static fn () => $c8Bare->workspace(['id' => 'a', 'label' => 'A']),
    'routes' => static fn () => $c8Bare->route('GET', 'x', static fn () => null),
    'compile' => static fn () => $c8Bare->compileDocument([]),
    'deploy' => static fn () => $c8Bare->deployTarget('Nope'),
    'http' => static fn () => $c8Bare->http('GET', 'https://example.com'),
    'mail' => static fn () => $c8Bare->mail('a@example.com', 's', '<p>x</p>'),
] as $c8Cap => $c8Call) {
    expectThrows('facade call needs capability ' . $c8Cap, $c8Call, 'missing capability ' . $c8Cap);
}

// ---- API 8 registries ----
$c8Dir = $installDir . '/plugins/api8';
mkdir($c8Dir, 0755, true);
file_put_contents($c8Dir . '/Plugin.php', <<<'PHP'
<?php
class Api8Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $theme = $api->starterTheme([
            'id' => 'warm', 'name' => 'Warm', 'description' => 'Warm paper tones', 'mode' => 'light',
            'swatch' => ['#fff8f0', '#c2410c', 'not-a-colour'],
            'tokens' => ['color' => ['brand' => '#c2410c']],
            'css' => '.site-header { border-bottom: 2px solid var(--color-brand); }',
        ]);
        $api->setOption('theme_id', $theme['id']);
        $api->setOption('kinds', count($api->pageKinds()));
        $api->setOption('targets', array_column($api->deployTargets(), 'owner', 'type'));
    }
}
PHP);
file_put_contents($c8Dir . '/plugin.json', json_encode([
    'id' => 'api8', 'name' => 'API 8', 'version' => '1.0.0', 'description' => 'API 8 fixture',
    'api' => 8, 'entry' => 'Plugin.php', 'class' => 'Api8Plugin', 'capabilities' => ['site.read', 'studio', 'deploy'],
]));
Plugins::reboot();
$c8 = Plugins::enable('api8');
expect('api 8 plugin boots', [$c8['enabled'], $c8['error'] ?? null], [true, null]);
expect('starterTheme returns a namespaced id', pluginOption('api8', 'theme_id'), 'api8.warm');
$c8Themes = array_column(Starter::themes(), null, 'id');
expect('plugin starter is listed after the built-in ones', array_keys($c8Themes), ['daylight', 'midnight', 'riso', 'heritage', 'api8.warm']);
expect('starter swatch keeps only valid colours', $c8Themes['api8.warm']['swatch'], ['#fff8f0', '#c2410c']);
expect('plugin starter pack validates', is_array(ThemePack::validate(Starter::pack('api8.warm'))), true);
expect('plugin starter applies', Starter::apply('api8.warm', false), ['theme' => 'api8.warm', 'pages' => []]);
expect('plugin starter css is the starter stylesheet', str_contains(Starter::pack('api8.warm')['stylesheets'][0]['css'], '--color-brand'), true);
expect('pageKinds() ran inside boot', is_int(pluginOption('api8', 'kinds')), true);
$c8Api = PluginApi::forPlugin(PluginManifest::parse($c8Dir), $c8Dir);
expect('pageKinds() lists registered kinds', in_array('compat-v6.note', array_column($c8Api->pageKinds(), 'id'), true), true);
$c8Targets = array_column($c8Api->deployTargets(), 'owner', 'type');
expect('deployTargets() lists core and plugin types with owners', [$c8Targets['ftp'] ?? null, $c8Targets['compat-v4'] ?? null], ['core', 'compat-v4']);
expectThrows('a starter id cannot be taken twice', static fn () => $c8Api->starterTheme(['id' => 'warm', 'name' => 'Again']), 'already taken');
expectThrows('a starter needs a valid id', static fn () => $c8Api->starterTheme(['id' => 'Bad Id', 'name' => 'x']), 'lowercase');
expectThrows('a starter needs a name', static fn () => $c8Api->starterTheme(['id' => 'noname']), 'name is required');
// API 8 methods refuse a plugin that declared an older API.
$c8Old = PluginApi::forPlugin(['id' => 'c8old', 'name' => 'x', 'version' => '1', 'api' => 7, 'capabilities' => ['site.read', 'studio', 'deploy']], $c8Dir);
foreach (['starterTheme' => static fn () => $c8Old->starterTheme(['id' => 'x', 'name' => 'x']), 'pageKinds' => static fn () => $c8Old->pageKinds(), 'deployTargets' => static fn () => $c8Old->deployTargets()] as $c8Name => $c8Call) {
    expectThrows($c8Name . '() needs api 8', $c8Call, 'needs plugin API 8');
}
Plugins::disable('api8');
expect('disabling a plugin removes its starter', in_array('api8.warm', array_column(Starter::themes(), 'id'), true), false);
Plugins::disable('compat-v4');
expect('disabling a plugin removes its deploy type', isset(Deploy::types()['compat-v4']), false);

// Leave nothing enabled for the rest of the run.
foreach (range(1, 8) as $c8v) {
    Plugins::disable('compat-v' . $c8v);
}
Plugins::reboot();

// ---- Deprecation notices (docs/PLUGIN-API-POLICY.md) ----
PluginLog::reset();
$c8Before = count(array_filter(ActivityLog::query(['limit' => 50])['entries'], static fn (array $r): bool => ($r['action'] ?? '') === 'api8.log'));
PluginLog::deprecated('api8', 'oldCall()', 'newCall()');
PluginLog::deprecated('api8', 'oldCall()', 'newCall()');
$c8After = count(array_filter(ActivityLog::query(['limit' => 50])['entries'], static fn (array $r): bool => ($r['action'] ?? '') === 'api8.log'));
expect('a deprecation notice is logged once per request', $c8After - $c8Before, 1);
