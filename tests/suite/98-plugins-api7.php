<?php

declare(strict_types=1);

// Suite file (lines 7930-8156 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

// ---- Plugin API 7 ----
$a7Page = PageRepository::create(['title' => 'API 7 page', 'slug' => 'api7-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
expect('plugin api 7 still loads under api 9', PluginApi::supports(7) && PluginApi::supports(8) && PluginApi::supports(9) && !PluginApi::supports(10), true);
$a7Dir = $installDir . '/plugins/api7';
mkdir($a7Dir, 0755, true);
file_put_contents($a7Dir . '/Plugin.php', <<<'PHP'
<?php
class Api7Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->generatedPages(function () use ($api): array {
            $docs = $api->option('docs', []);
            return is_array($docs) ? $docs : [];
        });
        $api->declareOutput('api7-data.json');
        $api->registerBlockType([
            'slug' => 'badge', 'name' => 'API 7 badge', 'category' => 'content',
            'render' => static fn (array $data, array $ctx): string => '<p class="a7-badge">' . htmlspecialchars((string) ($data['text'] ?? 'none')) . '</p>',
        ]);
        $api->pageListColumn(['id' => 'state', 'label' => 'State', 'key' => 'state', 'badges' => ['live' => ['label' => 'Live', 'tone' => 'good']]]);
        $api->healthCheck(static fn () => ['status' => 'warn', 'message' => 'Key missing']);
        $api->filter('forms.fields', static fn (array $v): array => $v + ['stars' => ['html' => '<input type="number" id="{{id}}" name="{{name}}" {{required}} min="1" max="5">']]);
        $api->filter('forms.validate', static function (array $problems, array $ctx): array {
            if (($ctx['fields']['name'] ?? '') === 'Spammer') {
                $problems[] = 'We do not take that name.';
            }
            return $problems;
        });
        $api->filter('forms.respond', static fn (array $body): array => $body + ['message' => 'Thanks a lot', 'redirect' => '/thanks.html']);
        $api->filter('redirects.rules', static fn (array $v): array => array_merge($v, [['from' => '/old-blog', 'to' => '/blog', 'status' => 301]]));
        $api->filter('preflight.groups', static fn (array $v): array => $v + ['a7' => 'API 7 checks']);
        $api->filter('preflight.findings', static fn (array $v): array => array_merge($v, [['group' => 'a7', 'severity' => 'error', 'fix_url' => 'pages/about', 'title' => 'T', 'slug' => 's', 'detail' => 'Fix me']]));
        $api->filter('export.entries', static fn (array $v): array => array_merge($v, [['plugin' => 'api7', 'name' => 'notes/a.txt', 'content' => 'hello']]));
        $api->on('option.saved', static function (array $ctx) use ($api): void {
            $api->setOption('seen_key', $ctx['key']);
        });
        $api->on('scheduler.published', static function (array $ctx) use ($api): void {
            $api->setOption('scheduled_slug', $ctx['slug']);
        });
        $api->on('publish.finished', static function (array $ctx) use ($api): void {
            $api->setOption('finished_changed', $ctx['files_changed'] ?? null);
            $api->setOption('finished_removed', $ctx['files_removed'] ?? null);
        });
    }
}
PHP);
file_put_contents($a7Dir . '/plugin.json', json_encode([
    'id' => 'api7', 'name' => 'API 7', 'version' => '1.0.0', 'description' => 'API 7 fixture',
    'api' => 7, 'entry' => 'Plugin.php', 'class' => 'Api7Plugin', 'capabilities' => ['site.read', 'site.write', 'studio', 'compile'],
]));
Plugins::reboot();
$a7 = Plugins::enable('api7');
expect('api 7 plugin boots', [$a7['enabled'], $a7['error'] ?? null], [true, null]);
expect('api 7 health shows on the plugin', $a7['health'] ?? null, ['status' => 'warn', 'message' => 'Key missing']);
$a7Api = PluginApi::forPlugin(PluginManifest::parse($a7Dir), $a7Dir);

// Generated pages
$a7Api->setOption('docs', [
    ['slug' => 'blog', 'title' => 'Blog', 'html' => '<!DOCTYPE html><html lang="en"><head><title>Blog</title></head><body><h1>Blog</h1><p>Posts about sneezing</p></body></html>', 'weight' => 3, 'priority' => 0.7, 'changefreq' => 'daily', 'alternates' => [['hreflang' => 'nb', 'slug' => 'nb/blog']]],
    ['slug' => 'blog/page/2', 'title' => 'Blog 2', 'html' => '<!DOCTYPE html><html lang="en"><head><title>Blog 2</title></head><body><h1>Blog 2</h1></body></html>'],
    ['slug' => 'later', 'title' => 'Later', 'html' => '<p>soon</p>', 'publish_at' => '2999-01-01 00:00:00'],
    ['slug' => '../evil', 'title' => 'Evil', 'html' => '<p>x</p>'],
    ['slug' => 'blog', 'title' => 'Dupe', 'html' => '<p>dupe</p>'],
]);
GeneratedPages::refresh();
$a7Live = GeneratedPages::live();
expect('generated pages: live slugs (future, unsafe and duplicate slugs left out)', array_column($a7Live, 'slug'), ['blog', 'blog/page/2']);
expect('generated pages carry the plugin id', $a7Live[0]['owner'], 'api7');
(new Publisher())->publishPage((int) $a7Page['id']);
expect('generated page is written', is_file($siteRoot . '/blog.html'), true);
expect('generated page in a folder is written', is_file($siteRoot . '/blog/page/2.html'), true);
expect('future generated page is not written', is_file($siteRoot . '/later.html'), false);
expect('generated pages are declared outputs', PluginOutputs::ownerOf('blog.html'), 'generated:api7');
$a7Sitemap = (string) file_get_contents($siteRoot . '/sitemap.xml');
expectContains('generated page in sitemap', $a7Sitemap, 'blog.html');
expectContains('generated page priority in sitemap', $a7Sitemap, '<priority>0.7</priority>');
expectContains('generated page hreflang in sitemap', $a7Sitemap, 'nb/blog.html');
$a7Search = json_decode((string) file_get_contents($siteRoot . '/' . SiteSearch::FILE), true);
$a7Entry = array_values(array_filter($a7Search['pages'], static fn (array $e): bool => $e['t'] === 'Blog'))[0] ?? [];
expect('generated page in search with weight', [$a7Entry['u'] ?? null, $a7Entry['w'] ?? null], ['blog.html', 3]);
expect('generated page in llms entries', array_column(GeneratedPages::llmsEntries(), 'url')[0] ?? '', SiteFiles::absolute(Compiler::absoluteUrl('blog.html')));
expect('publish.finished lists changed files', in_array('blog.html', (array) pluginOption('api7', 'finished_changed'), true), true);
expect('deploy file set includes generated pages', isset(Deployer::fileSet()['blog.html']), true);
$a7Plan = $a7Api->publishPlan();
expect('publishPlan reports generated pages as unchanged', array_values(array_filter($a7Plan, static fn (array $r): bool => $r['slug'] === 'blog'))[0]['status'] ?? '', 'unchanged');
expect('publishPlan does not write', is_file($siteRoot . '/later.html'), false);
$a7Api->setOption('docs', [['slug' => 'blog', 'title' => 'Blog', 'html' => '<p>only</p>']]);
(new Publisher())->publishPage((int) $a7Page['id']);
expect('stale generated page is removed', is_file($siteRoot . '/blog/page/2.html'), false);
expect('stale generated page is forgotten', PluginOutputs::ownerOf('blog/page/2.html'), null);
expect('publish.finished lists removed files', in_array('blog/page/2.html', (array) pluginOption('api7', 'finished_removed'), true), true);
// A page address wins over a generated page.
$a7Api->setOption('docs', [['slug' => (string) $a7Page['slug'], 'title' => 'Clash', 'html' => '<p>clash</p>']]);
GeneratedPages::sync(new Publisher());
expect('generated page cannot take a page address', count(GeneratedPages::errors()) >= 1, true);
expect('page file is untouched by a clash', str_contains((string) file_get_contents($siteRoot . '/api7-page.html'), 'clash'), false);
// Scheduler: a document goes live by its own publish_at.
$a7Api->setOption('docs', [['slug' => 'soon', 'title' => 'Soon', 'html' => '<p>soon</p>', 'publish_at' => '2030-01-01 00:00:00']]);
Scheduler::run('test', new DateTimeImmutable('2029-12-31 00:00:00', new DateTimeZone('UTC')));
expect('generated page waits for its publish_at', is_file($siteRoot . '/soon.html'), false);
$a7Api->setOption('docs', [['slug' => 'soon', 'title' => 'Soon', 'html' => '<p>soon</p>', 'publish_at' => '2020-01-01 00:00:00']]);
Scheduler::run('test');
expect('scheduler writes a generated page that is due', is_file($siteRoot . '/soon.html'), true);
$a7Api->setOption('docs', []);
Scheduler::run('test');
expect('scheduler removes generated pages that are gone', is_file($siteRoot . '/soon.html'), false);

// Pagination
$a7Pages = $a7Api->paginate(range(1, 25), 10, 'blog');
expect('paginate splits the items', array_map(static fn (array $p): int => count($p['items']), $a7Pages), [10, 10, 5]);
expect('paginate slugs and links', [$a7Pages[0]['slug'], $a7Pages[1]['slug'], $a7Pages[0]['prev'], $a7Pages[0]['next'], $a7Pages[2]['next'], $a7Pages[2]['last']], ['blog', 'blog/page/2', null, 'blog/page/2.html', null, 'blog/page/3.html']);
expect('paginate of nothing is one empty page', count($a7Api->paginate([], 10, 'blog')), 1);
expectThrows('paginate rejects a bad base', static fn () => $a7Api->paginate([1], 5, '../x'), 'base address');

// Outputs
expect('declareOutput claims a file', PluginOutputs::ownerOf('api7-data.json'), 'api7');
expect('outputs lists them', in_array('api7-data.json', $a7Api->outputs(), true), true);
expect('another plugin cannot claim it', PluginOutputs::declare('api7-data.json', 'someone-else'), false);
(new Publisher())->writeSiteFile('api7-data.json', '{}');
expect('declared outputs are deployed', in_array('api7-data.json', array_keys(PluginOutputs::all()), true), true);

// Block types in code
$a7Type = Database::pdo()->query("SELECT * FROM block_types WHERE slug = 'api7-badge'")->fetch();
expect('code block type is stored read-only', [(int) ($a7Type['is_system'] ?? 0), $a7Type['html'] ?? ''], [2, '{{{plugin_html}}}']);
$a7Block = (new ReflectionMethod(CompileBlocks::class, 'filterBlockData'))->invoke(new CompileBlocks(new CompileContext(), new Interpolator()), ['text' => 'Hi <b>'], ['slug' => 'api7-badge'], 1, 'content', false);
expect('code block type renders through block.data', $a7Block['plugin_html'] ?? '', '<p class="a7-badge">Hi &lt;b&gt;</p>');
expectRejected('code block type cannot be edited in the studio', $installDir, '$r = BlockTypeRepository::save(["id" => ' . (int) $a7Type['id'] . ', "name" => "x"]);', 'belongs to a plugin');

// Forms
$a7Fields = FormBlock::parseFields("Name | text | required\nRating | stars");
expect('custom form field type is accepted', array_column($a7Fields, 'type'), ['text', 'stars']);
expectContains('custom form field is rendered', FormBlock::fieldsHtml($a7Fields, 'f1'), 'type="number" id="sf-' . substr(md5('f1'), 0, 6) . '-rating" name="rating"');
expect('unknown field type falls back to text', FormBlock::parseFields('X | nope')[0]['type'], 'text');
Config::set('form_min_seconds', 0);
$a7Submit = Forms::submit(['form_id' => 'contact', '_elapsed' => 99999, 'name' => 'Spammer'], '203.0.113.9');
expect('forms.validate stops a submission', [$a7Submit['status'], $a7Submit['body']['error'] ?? ''], [422, 'We do not take that name.']);
$a7Ok = Forms::submit(['form_id' => 'contact', '_elapsed' => 99999, 'name' => 'Ada'], '203.0.113.10');
expect('forms.respond adds a message and a redirect', [$a7Ok['status'], $a7Ok['body']['message'] ?? null, $a7Ok['body']['redirect'] ?? null], [200, 'Thanks a lot', '/thanks.html']);

// Redirect rules
$a7Rules = Redirects::effective();
expect('redirects.rules rows are added', array_values(array_filter($a7Rules, static fn (array $r): bool => $r['source'] === 'rule'))[0]['from_path'] ?? '', '/old-blog');
expectContains('redirect rules reach the server rules', Redirects::htaccessBlock(), 'old-blog');
Redirects::syncStatic();
expect('redirect rules get a static page', is_file($siteRoot . '/old-blog.html'), true);

// Publish all check
$a7Pre = (new PublishPreflight())->run();
$a7Items = $a7Pre['groups']['a7']['items'] ?? [];
expect('preflight shows plugin groups and severity', [$a7Pre['groups']['a7']['label'] ?? '', $a7Items[0]['severity'] ?? '', $a7Items[0]['fix_url'] ?? ''], ['API 7 checks', 'error', 'pages/about']);

// Search weight is clamped
expect('search weight is kept in range', array_values(array_filter(SiteSearch::entries(), static fn (array $e): bool => ($e['w'] ?? 1) > 10)), []);

// Page list columns
$a7Cols = PluginListColumns::all();
expect('page list column is declared', array_column($a7Cols, 'id'), ['api7.state']);
$a7Api->setPageMeta((int) $a7Page['id'], 'state', 'live');
$a7Vals = PluginListColumns::values([['id' => (int) $a7Page['id']]]);
expect('page list column values come from page meta', $a7Vals['api7.state'][(int) $a7Page['id']] ?? null, 'live');

// Taxonomy
$a7Tax = $a7Api->taxonomy('tag');
$a7Tax->assign((int) $a7Page['id'], ['PHP', 'Static sites']);
expect('taxonomy assigns terms to a page', array_column($a7Tax->termsFor((int) $a7Page['id']), 'slug'), ['php', 'static-sites']);
expect('taxonomy counts pages per term', array_column($a7Tax->terms(), 'count', 'slug'), ['php' => 1, 'static-sites' => 1]);
expect('taxonomy finds pages by term', $a7Tax->pagesFor('PHP'), [(int) $a7Page['id']]);
$a7Ctx = PluginHooks::filter(PluginHooks::COMPILE_CONTEXT, ['page' => ['id' => (int) $a7Page['id']]]);
expect('taxonomy terms reach templates', array_column($a7Ctx['page']['terms']['tag'] ?? [], 'name'), ['PHP', 'Static sites']);
$a7Tax->removeTerm('php');
expect('removing a term removes its assignments', array_column($a7Tax->termsFor((int) $a7Page['id']), 'slug'), ['static-sites']);

// jsonLd
$a7Ld = $a7Api->jsonLd('BlogPosting', ['title' => 'Hello', 'url' => 'blog/hello.html', 'author' => 'Ada', 'published' => '2026-12-01']);
expect('jsonLd builds an article', [$a7Ld['@type'], $a7Ld['headline'], $a7Ld['author']['name']], ['BlogPosting', 'Hello', 'Ada']);
expect('jsonLd builds breadcrumbs', count($a7Api->jsonLd('BreadcrumbList', ['items' => [['name' => 'Home', 'url' => 'index.html'], ['name' => 'Blog']]])['itemListElement']), 2);
expect('jsonLd builds an FAQ', $a7Api->jsonLd('FAQPage', ['items' => [['q' => 'Why?', 'a' => 'Because.']]])['mainEntity'][0]['acceptedAnswer']['text'], 'Because.');
expectContains('jsonLd can return the script tag', (string) $a7Api->jsonLd('FAQPage', ['items' => []], true), '<script type="application/ld+json">');

// Option hook, log, health
$a7Api->setOption('anything', 1);
expect('option.saved fires (and a listener that sets options does not loop)', pluginOption('api7', 'seen_key'), 'anything');
$a7Api->log('warning', 'Something odd', ['x' => 1]);
expect('plugin log lands in the activity log', count(array_filter(ActivityLog::query(['limit' => 20])['entries'], static fn (array $e): bool => ($e['action'] ?? '') === 'api7.log')) >= 1, true);

// Requirements
$a7ReqDir = $installDir . '/plugins/api7req';
mkdir($a7ReqDir, 0755, true);
file_put_contents($a7ReqDir . '/Plugin.php', "<?php\nclass Api7ReqPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
file_put_contents($a7ReqDir . '/plugin.json', json_encode([
    'id' => 'api7req', 'name' => 'Needs things', 'version' => '1.0.0', 'description' => '', 'api' => 7, 'entry' => 'Plugin.php', 'class' => 'Api7ReqPlugin',
    'capabilities' => ['site.read'], 'requires' => ['api7' => '2.0.0'],
]));
Plugins::reboot();
$a7Req = pluginById(Plugins::enable('api7req') ? Plugins::listPayload(false)['plugins'] : [], 'api7req');
expectContains('a plugin with a too-old requirement does not boot', (string) ($a7Req['error'] ?? ''), 'api7" 2.0.0 or newer');
file_put_contents($a7ReqDir . '/plugin.json', json_encode([
    'id' => 'api7req', 'name' => 'Needs things', 'version' => '1.0.0', 'description' => '', 'api' => 7, 'entry' => 'Plugin.php', 'class' => 'Api7ReqPlugin',
    'capabilities' => ['site.read'], 'requires' => ['api7' => '1.0.0'],
]));
Plugins::reboot();
$a7Req = pluginById(Plugins::listPayload(false)['plugins'], 'api7req');
expect('a plugin whose requirement is met boots', $a7Req['error'] ?? null, null);
expect('requires is part of the payload', $a7Req['requires'] ?? null, ['api7' => '1.0.0']);
file_put_contents($a7ReqDir . '/plugin.json', json_encode(['id' => 'api7req', 'name' => 'n', 'version' => '1', 'description' => '', 'api' => 7, 'entry' => 'Plugin.php', 'class' => 'Api7ReqPlugin', 'capabilities' => ['site.read'], 'requires' => ['a', 'b']]));
expectThrows('requires must be an object', static fn () => PluginManifest::parse($a7ReqDir), 'requires');
file_put_contents($a7ReqDir . '/plugin.json', json_encode(['id' => 'api7req', 'name' => 'n', 'version' => '1', 'description' => '', 'api' => 7, 'entry' => 'Plugin.php', 'class' => 'Api7ReqPlugin', 'capabilities' => ['site.read'], 'requires' => ['api7' => '1.0.0']]));
Plugins::disable('api7req');

// Backups carry plugin files
$a7Zip = SiteBackup::create();
$a7Z = new ZipArchive();
$a7Z->open($a7Zip);
expect('backup holds export.entries files', $a7Z->getFromName('plugin-data/api7/notes/a.txt'), 'hello');
expect('backup manifest counts them', json_decode((string) $a7Z->getFromName('manifest.json'), true)['plugin_files'] ?? null, 1);
$a7Z->close();
unlink($a7Zip);

// Per-route http hosts
$a7Hosts = new ReflectionProperty(PluginApiRoutes::class, 'routeHosts');
$a7Hosts->setValue(null, ['api7' => ['only.example.com']]);
$a7HttpApi = PluginApi::forPlugin(['id' => 'api7', 'name' => 'x', 'version' => '1', 'capabilities' => ['http'], 'http_hosts' => ['only.example.com', 'other.example.com']], $a7Dir);
expect('a route with http_hosts narrows http()', $a7HttpApi->httpHosts(), ['only.example.com']);
$a7Hosts->setValue(null, []);
expect('without a route limit all hosts are open', $a7HttpApi->httpHosts(), ['only.example.com', 'other.example.com']);

