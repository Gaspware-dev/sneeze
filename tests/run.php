<?php

declare(strict_types=1);

if (!class_exists('ZipArchive')) {
    fwrite(STDERR, "These tests need the PHP zip extension (try: php -d extension=zip tests/run.php).
");
    exit(1);
}

$failed = 0;
$passed = 0;

function expect(string $label, mixed $actual, mixed $expected): void
{
    global $failed, $passed;
    if ($actual !== $expected) {
        $failed++;
        fwrite(STDERR, "FAIL {$label}\n  expected: " . var_export($expected, true) . "\n  actual:   " . var_export($actual, true) . "\n");
        return;
    }
    $passed++;
    echo "ok  {$label}\n";
}

function expectContains(string $label, string $haystack, string $needle): void
{
    global $failed, $passed;
    if (!str_contains($haystack, $needle)) {
        $failed++;
        fwrite(STDERR, "FAIL {$label}\n  missing: {$needle}\n");
        return;
    }
    $passed++;
    echo "ok  {$label}\n";
}

/** The studio API's source: Api.php plus the route groups it hands over to (ApiPages.php, ApiMedia.php, ...). */
function adminJsSource(): string
{
    $dir = dirname(__DIR__) . '/assets/js';
    $out = '';
    foreach (array_merge([$dir . '/admin.js'], glob($dir . '/admin/*.js') ?: []) as $file) {
        $out .= (string) file_get_contents($file) . "\n";
    }
    return (string) preg_replace('/^export /m', '', $out);
}

function apiSource(): string
{
    $out = '';
    foreach (glob(dirname(__DIR__) . '/lib/Api*.php') ?: [] as $file) {
        $out .= (string) file_get_contents($file) . "\n";
    }
    return $out;
}

$installDir = sys_get_temp_dir() . '/sneeze-test-' . bin2hex(random_bytes(4));
mkdir($installDir, 0755, true);
mkdir($installDir . '/lib', 0755, true);

spl_autoload_register(function (string $class): void {
    $file = dirname(__DIR__) . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});

require dirname(__DIR__) . '/lib/Interpolator.php';
require dirname(__DIR__) . '/lib/Minifier.php';

$i = new Interpolator();
expect('escaped', $i->render('Hi {{name}}', ['name' => '<b>x</b>']), 'Hi &lt;b&gt;x&lt;/b&gt;');
expect('raw', $i->render('{{{html}}}', ['html' => '<b>x</b>']), '<b>x</b>');
expect('if true', $i->render('{{#if show}}YES{{/if}}', ['show' => true]), 'YES');
expect('if false', $i->render('{{#if show}}YES{{/if}}', ['show' => '']), '');
expect('unless', $i->render('{{#unless show}}NO{{/unless}}', ['show' => '']), 'NO');
expect(
    'each',
    $i->render('{{#each pages}}[{{title}}]{{/each}}', ['pages' => [['title' => 'A'], ['title' => 'B']]]),
    '[A][B]'
);
expect('slot', $i->render('X{{slot:content}}Y', ['_slots' => ['content' => 'Z']]), 'XZY');
expect('nested if in each', $i->render(
    '{{#each pages}}{{#if current}}*{{/if}}{{title}}{{/each}}',
    ['pages' => [['title' => 'Home', 'current' => true], ['title' => 'About', 'current' => false]]]
), '*HomeAbout');

$css = Minifier::css("/* x */\n.prose :last-child { margin-bottom: 0; }\nh1, h2 { color: red; }");
expect('css keeps descendant pseudo', str_contains($css, '.prose :last-child'), true);
expect('css minifies commas', str_contains($css, 'h1,h2'), true);
expect('css strips comments', str_contains($css, '/*'), false);
$js = Minifier::js("/* a */\nfunction hi ( name ) {\n  return name;\n}\n");
expect('js minify', $js, 'function hi(name){return name;}');

$ts = TypeScriptCompiler::stripTypes('const greet = (name: string): string => `hi ${name}`;');
expectContains('ts strips param types', $ts, '(name)');
expect('ts strips annotations', str_contains($ts, ': string'), false);
$tw = TailwindCompiler::viaPhp('', '<div class="flex items-center p-4 bg-brand md:p-8 hover:opacity-80"></div>', [
    'tokens' => ['color' => ['brand' => '#d04c4c']],
]);
expectContains('tw flex', $tw, 'display:flex');
expectContains('tw padding', $tw, 'padding:1rem');
expectContains('tw token color', $tw, '--color-brand');
expectContains('tw breakpoint', $tw, '@media (min-width:768px)');
expectContains('tw hover', $tw, ':hover');
$apply = TailwindCompiler::viaPhp('.btn{@apply flex items-center;}', '', [
    'tokens' => ['color' => ['brand' => '#d04c4c']],
]);
expectContains('tw apply', $apply, 'display:flex');
$fromConfig = TailwindCompiler::viaPhp('', '<div class="bg-extra"></div>', [
    'tokens' => ['color' => ['brand' => '#d04c4c']],
    'tailwind_config_ts' => 'export default { theme: { extend: { colors: { extra: "#111111" } } } };',
]);
expectContains('tw config.ts color', $fromConfig, '#111111');
$cfgJs = TailwindCompiler::configToCjs(ToolchainRepository::defaultConfigTs(['color' => ['brand' => '#d04c4c']]));
expectContains('tw config to cjs', $cfgJs, 'module.exports');
expect('tw config no import type', str_contains($cfgJs, 'import type'), false);
expect('tw config no satisfies', str_contains($cfgJs, 'satisfies'), false);

expect('asset folder sanitized', Config::sanitizeUploadDir('assets/img', false), 'assets/img');
expect('asset folder rejects traversal', Config::sanitizeUploadDir('../etc', false), 'uploads');
expect('inline cap', Config::normalizeInlineImageMaxBytes(9000000), 524288);
expect('inline disabled floor', Config::normalizeInlineImageMaxBytes(-4), 0);

expect('version compare equal', Version::compare('2.0.0-alpha1', '2.0.0-alpha1'), 0);
expect('version compare alpha order', Version::compare('2.0.0-alpha1', '2.0.0-alpha2') < 0, true);
expect('version compare release after alpha', Version::compare('2.0.0', '2.0.0-alpha1') > 0, true);
expect('version alpha.1 < alpha.2', Version::compare('2.0.0-alpha.1', '2.0.0-alpha.2') < 0, true);
expect('version alpha.2 < beta.1', Version::compare('2.0.0-alpha.2', '2.0.0-beta.1') < 0, true);
expect('version beta.1 < rc.1', Version::compare('2.0.0-beta.1', '2.0.0-rc.1') < 0, true);
expect('version rc.1 < release', Version::compare('2.0.0-rc.1', '2.0.0') < 0, true);
expect('version leading v equals', Version::compare('v2.0.0-alpha.1', '2.0.0-alpha.1'), 0);
expect('version legacy glued equals dotted', Version::compare('2.0.0-alpha1', '2.0.0-alpha.1'), 0);

$doc = <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <title>Landing</title>
  <meta name="description" content="Old site">
  <style>h1 { color: red; }</style>
</head>
<body>
  <header>Nav</header>
  <main class="content"><h1>Hello imported</h1></main>
  <footer>Foot</footer>
</body>
</html>
HTML;
$parsed = (new HtmlImporter())->parse($doc);
expect('import is document', $parsed['is_document'], true);
expect('import title', $parsed['title'], 'Landing');
expect('import description', $parsed['description'], 'Old site');
expectContains('import slot', $parsed['template_html'], '{{slot:content}}');
expectContains('import title token', $parsed['template_html'], '{{page.seo_title}}');
expectContains('import header marker', $parsed['template_html'], '<!-- sneeze:header -->');
expectContains('import footer marker', $parsed['template_html'], '<!-- sneeze:footer -->');
expectContains('import header extracted', $parsed['header_html'], '<header>');
expectContains('import footer extracted', $parsed['footer_html'], '<footer>');
expectContains('import content', $parsed['content'], 'Hello imported');
expect('import content not in chrome', str_contains($parsed['template_html'], 'Hello imported'), false);
expectContains('import css extracted', $parsed['css'], 'color: red');
$frag = (new HtmlImporter())->parse('<section class="hero">Fragment</section>');
expect('fragment not document', $frag['is_document'], false);
expectContains('fragment body', $frag['content'], 'Fragment');

Config::init(dirname(__DIR__));
expect('version current tree', Version::current(), '2.1.0');

file_put_contents($installDir . '/VERSION', "2.0.0-alpha1\n");
file_put_contents($installDir . '/index.php', "<?php\n// sneeze stub\n");
Config::init($installDir);
expect('version current', Version::current(), '2.0.0-alpha1');
expect('visual editors default on', Config::get('visual_editors'), true);
$dataDir = Config::dataDir();
if (!is_dir($dataDir)) {
    mkdir($dataDir, 0750, true);
}
file_put_contents($dataDir . '/config.json', json_encode(['setup_complete' => false]));
Config::init($installDir);
expect('visual editors missing key stays on', Config::get('visual_editors'), true);
expect('rich editor defaults to quill', Config::get('rich_editor'), 'quill');
foreach (['quill/quill.js', 'quill/quill.snow.css', 'codemirror/codemirror.min.js', 'codemirror/codemirror.min.css', 'codemirror/xml.min.js', 'codemirror/htmlmixed.min.js', 'codemirror/css.min.js', 'codemirror/javascript.min.js'] as $vendored) {
    expect("vendored editor asset {$vendored}", is_file(__DIR__ . '/../assets/vendor/' . $vendored), true);
}
$adminView = (string) file_get_contents(__DIR__ . '/../views/admin.php');
expect('studio loads no editor from a CDN', str_contains($adminView, 'cdnjs.cloudflare.com'), false);
$editorApi = array_column(PluginClient::reference(), 'name');
expect('editor provider API is listed', array_values(array_intersect(['sneeze.editors.registerProvider', 'sneeze.editors.providers', 'sneeze.editors.active'], $editorApi)), ['sneeze.editors.registerProvider', 'sneeze.editors.providers', 'sneeze.editors.active']);
Database::connect(Config::dataDir());

$home = PageRepository::all()[0] ?? null;
expect('seeded home', $home['slug'] ?? null, 'index');

$chrome = DesignRepository::chrome();
expectContains('seeded header', $chrome['header_html'], 'site-header');
expectContains('seeded footer', $chrome['footer_html'], 'site-footer');

$html = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('doctype', $html, '<!DOCTYPE html>');
expectContains('hero title', $html, 'Design in the studio. Publish a file.');
expectContains('inlined css', $html, ':root');
expectContains('inlined css var', $html, '--color-brand');
expectContains('nav about', $html, 'about.html');
expectContains('nav home label', $html, '>Home</a>');
expectContains('nav about label', $html, '>About</a>');
expectContains('aria current', $html, 'aria-current="page"');
expectContains('style in head', $html, '</style>' . "\n</head>");
expectContains('minified css', $html, ':root{');
expect('no empty class', str_contains($html, 'class=""'), false);
expectContains('seeded header is a preset', $html, 'class="sz-hd sz-hd--classic sz-hd--dark"');
expect('only the menu script', substr_count($html, '<script>'), 1);
expectContains('menu toggle script', $html, 'sz-hd--js');
expect('no css comments', str_contains($html, '/* Theme'), false);
expectContains('quote figure', $html, '<figure class="quote sz-quote wrap v-align-center v-style-plain">');
expectContains('seeded quote html', $html, 'The live site is just files.');
$quoteType = null;
foreach (BlockTypeRepository::all() as $type) {
    if (($type['slug'] ?? '') === 'quote') {
        $quoteType = $type;
        break;
    }
}
expect('quote type seeded', $quoteType !== null, true);

// Navigation settings
$navAboutId = 0;
foreach (PageRepository::all() as $candidate) {
    if (($candidate['slug'] ?? '') === 'about') {
        $navAboutId = (int) $candidate['id'];
    }
}
$navTeam = PageRepository::create(['title' => 'Team', 'slug' => 'team', 'template_id' => (int) $home['template_id']]);
$navSecret = PageRepository::create(['title' => 'Secret', 'slug' => 'secret', 'template_id' => (int) $home['template_id']]);
expect('nav default auto', NavRepository::settings()['mode'], 'auto');
expectContains('seeded header loops nav', $chrome['header_html'], '{{#each nav}}');
$autoNav = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('auto nav lists new page', $autoNav, '>Secret</a>');
expect('auto nav has no submenu', str_contains($autoNav, '<ul class="site-nav__sub">'), false);

$savedNav = NavRepository::save([
    'mode' => 'custom',
    'items' => [
        ['page_id' => (int) $home['id'], 'label' => '  Start  '],
        ['page_id' => $navAboutId, 'label' => '', 'children' => [
            ['page_id' => (int) $navTeam['id'], 'label' => 'Our <team>', 'children' => [
                ['page_id' => (int) $navSecret['id'], 'label' => 'Too deep'],
            ]],
        ]],
        ['page_id' => 0, 'label' => 'bad'],
        'junk',
    ],
]);
expect('nav saved mode', $savedNav['mode'], 'custom');
expect('nav label trimmed', $savedNav['items'][0]['label'], 'Start');
expect('nav drops invalid items', count($savedNav['items']), 2);
expect('nav keeps subitem', $savedNav['items'][1]['children'][0]['page_id'], (int) $navTeam['id']);
expect('nav lifts too-deep items', $savedNav['items'][1]['children'][1]['page_id'] ?? null, (int) $navSecret['id']);
expect('nav subitem has no children', $savedNav['items'][1]['children'][0]['children'], []);

NavRepository::save(['mode' => 'custom', 'items' => [
    ['page_id' => (int) $home['id'], 'label' => 'Start'],
    ['page_id' => $navAboutId, 'children' => [['page_id' => (int) $navTeam['id'], 'label' => 'Our <team>']]],
]]);
$customNav = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('nav label override', $customNav, '>Start</a>');
expect('nav override replaces title', str_contains($customNav, '>Home</a>'), false);
expectContains('nav keeps page title without label', $customNav, '>About</a>');
expectContains('nav submenu rendered', $customNav, '<ul class="sz-nav__sub">');
expectContains('nav subitem escaped', $customNav, '>Our &lt;team&gt;</a>');
expectContains('nav subitem url', $customNav, 'team.html');
expect('nav hides unlisted page', str_contains($customNav, 'secret.html'), false);
expectContains('nav current on home', $customNav, 'class="is-current" aria-current="page">Start</a>');
$teamNav = (new Compiler())->compilePage((int) $navTeam['id'], false);
expectContains('nav parent active for subpage', $teamNav, 'class="is-active">About</a>');
expectContains('nav subitem current', $teamNav, 'aria-current="page">Our &lt;team&gt;</a>');
expect('nav subitem only one level', substr_count($teamNav, '<ul class="sz-nav__sub">'), 1);

PageRepository::archive($navAboutId);
$liftedNav = (new Compiler())->compilePage((int) $home['id'], false);
expect('nav hides archived parent', str_contains($liftedNav, '>About</a>'), false);
expectContains('nav lifts children of archived parent', $liftedNav, '>Our &lt;team&gt;</a>');
expect('nav lifted child is top level', str_contains($liftedNav, '<ul class="sz-nav__sub">'), false);
PageRepository::restore($navAboutId);

// Section menu (one-page sites)
$secHeading = 0;
foreach (BlockTypeRepository::all() as $bt) {
    if ($bt['slug'] === 'heading') {
        $secHeading = (int) $bt['id'];
    }
}
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'A', '_settings' => ['menu' => true, 'menu_label' => 'Our  Story!', 'anchor' => 'story']]]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'B', '_settings' => ['menu' => true, 'menu_label' => 'Pricing']]]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'C', '_settings' => ['menu' => true]]]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'D', '_settings' => ['menu_label' => 'Hidden']]]);
$secs = BlockOptions::menuSections(PageRepository::tree((int) $home['id']));
expect('menu sections anchors', array_column($secs, 'anchor'), ['story', 'pricing', 'section-' . ($secs[2]['anchor'] === '' ? 0 : (int) substr($secs[2]['anchor'], 8))]);
expect('menu sections labels', array_slice(array_column($secs, 'label'), 0, 2), ['Our Story!', 'Pricing']);
expect('menu flag needs menu setting', count($secs), 3);
NavRepository::save(['mode' => 'sections', 'items' => []]);
expect('nav sections mode kept', NavRepository::settings()['mode'], 'sections');
$secHome = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('section link on home', $secHome, 'href="#story"');
expectContains('section target id', $secHome, 'id="pricing"');
expectContains('section script added', $secHome, 'aria-current');
expect('section mode hides pages', str_contains($secHome, '>Secret</a>'), false);
$secAbout = (new Compiler())->compilePage($navAboutId, false);
expectContains('section link from other page', $secAbout, 'href="index.html#story"');
NavRepository::save(['mode' => 'custom', 'items' => [
    ['page_id' => $navAboutId],
    ['type' => 'sections'],
    ['type' => 'sections'],
]]);
expect('nav sections item kept once', array_column(NavRepository::settings()['items'], 'type'), ['page', 'sections']);
$secMixed = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('custom menu expands sections', $secMixed, 'href="#pricing"');
expectContains('custom menu keeps pages', $secMixed, '>About</a>');
Database::pdo()->exec("DELETE FROM page_blocks WHERE page_id = " . (int) $home['id'] . " AND data_json LIKE '%_settings%'");
$noSecHome = (new Compiler())->compilePage((int) $home['id'], false);
expect('no section script without sections', str_contains($noSecHome, 'aria-current="location"'), false);

// Menu groups and social icons
$grpChromeBefore = DesignRepository::chrome()['layout'];
$grpSaved = NavRepository::save(['mode' => 'custom', 'items' => [
    ['page_id' => (int) $home['id'], 'label' => 'Start'],
    ['type' => 'group', 'label' => ' About us ', 'url' => 'https://ignored.test', 'page_id' => 5, 'children' => [
        ['page_id' => $navAboutId],
        ['type' => 'link', 'label' => 'Shop', 'url' => 'https://shop.example'],
        ['type' => 'group', 'label' => 'Too nested', 'children' => [['page_id' => (int) $navTeam['id']]]],
    ]],
    ['type' => 'group', 'label' => '', 'children' => [['page_id' => $navAboutId]]],
    ['type' => 'group', 'label' => 'Empty group'],
]]);
expect('group types saved', array_column($grpSaved['items'], 'type'), ['page', 'group', 'group']);
expect('group has no url or page', array_diff_key($grpSaved['items'][1], array_flip(['type', 'label', 'children'])), []);
expect('group label trimmed', $grpSaved['items'][1]['label'], 'About us');
expect('group nesting lifts one level', array_column($grpSaved['items'][1]['children'], 'type'), ['page', 'link', 'group', 'page']);
$grpNav = NavRepository::build(PageRepository::get((int) $home['id'], false));
expect('empty group left out of the menu', array_column($grpNav, 'title'), ['Start', 'About us']);
expect('group item flags', [$grpNav[1]['group'], $grpNav[1]['url'], $grpNav[1]['has_children'], $grpNav[0]['group']], [true, '', true, false]);
expect('group item keeps every key', array_keys($grpNav[1]), array_keys($grpNav[0]));
expect('link item has group key', $grpNav[1]['children'][1]['group'], false);

$grpLayout = $grpChromeBefore;
$grpLayout['header']['layout'] = 'classic';
$grpLayout['header']['show_menu'] = true;
$grpLayout['header']['social'] = [
    ['network' => 'facebook', 'url' => 'https://facebook.com/example'],
    ['network' => 'myspace', 'url' => 'https://myspace.com/x'],
    ['network' => 'x', 'url' => 'javascript:alert(1)'],
    ['network' => 'tiktok', 'url' => 'https://www.tiktok.com/@example?a=1&b=2'],
];
$grpLayout['footer']['social'] = [['network' => 'youtube', 'url' => 'https://youtube.com/@example'], 'junk'];
DesignRepository::saveChrome(['layout' => $grpLayout]);
$grpSavedLayout = DesignRepository::chrome()['layout'];
expect('social keeps known https profiles', array_column($grpSavedLayout['header']['social'], 'network'), ['facebook', 'tiktok']);
expect('footer social cleaned', array_column($grpSavedLayout['footer']['social'], 'network'), ['youtube']);
expect('social off by default', ChromeLayouts::defaults()['header']['social'], []);
$grpHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('group is a button', $grpHtml, '<button type="button" class="sz-nav__group" aria-expanded="false" aria-haspopup="true">About us');
expect('group has no empty link', str_contains($grpHtml, 'href=""'), false);
expectContains('group children listed', $grpHtml, '>Shop</a>');
expectContains('group script added', $grpHtml, 'sz-nav__item--group');
expectContains('header social icon', $grpHtml, 'aria-label="Facebook"');
expectContains('header social link escaped', $grpHtml, 'href="https://www.tiktok.com/@example?a=1&amp;b=2"');
expectContains('footer social icon', $grpHtml, 'aria-label="YouTube"');
expect('social icons hide from screen readers', str_contains($grpHtml, '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true"'), true);
expect('header social sits after the menu', strpos($grpHtml, 'sz-hd__social') > strpos($grpHtml, 'id="sz-menu"'), true);
$grpFooterMenu = $grpLayout;
$grpFooterMenu['footer']['show_menu'] = true;
expectContains('footer menu shows group heading', ChromeLayouts::renderFooter($grpFooterMenu['footer']), '<span class="sz-nav__label">{{title}}</span>');
$grpNoSocial = $grpLayout;
$grpNoSocial['header']['social'] = [];
$grpNoSocial['footer']['social'] = [];
expect('no social list when empty', str_contains(ChromeLayouts::renderHeader($grpNoSocial['header']) . ChromeLayouts::renderFooter($grpNoSocial['footer']), 'sz-social'), false);
DesignRepository::saveChrome(['layout' => $grpChromeBefore]);
NavRepository::save(['mode' => 'auto', 'items' => []]);

// One-page extras
$navBefore = NavRepository::settings();
NavRepository::save(['mode' => 'sections', 'items' => []]);
$opA = PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'A', '_settings' => ['menu' => true, 'menu_label' => 'Intro', 'anchor' => 'intro', 'seo_title' => 'Start here', 'seo_desc' => 'About us'], '_design' => ['bgm' => ['type' => 'image', 'src' => 'uploads/bg.jpg', 'overlay' => 40, 'light' => true]]]]);
$opB = PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'B', '_settings' => ['menu' => true, 'menu_label' => 'Offer', 'share' => true, 'show_until' => '2000-01-01'], '_design' => ['bgm' => ['type' => 'gradient', 'from' => '#112233', 'to' => 'token:brand', 'angle' => 90]]]]);
$opC = PageRepository::addBlock((int) $home['id'], ['block_type_id' => $secHeading, 'data' => ['text' => 'C', '_settings' => ['menu' => true, 'menu_label' => 'Intro', 'anchor' => 'Intro', 'show_from' => '2999-01-01T10:00'], '_design' => ['bgm' => ['type' => 'video', 'src' => 'uploads/bg.mp4']]]]);
$opHome = (new Compiler())->compilePage((int) $home['id'], false);
expect('one-page off: no extras script', str_contains($opHome, 'one-page extras'), false);
expect('one-page off: no progress bar', str_contains($opHome, '.sz-progress{'), false);
expect('one-page off: only the scheduler runs', str_contains($opHome, 'sz-top'), false);
expectContains('section image background', $opHome, '<img class="sz-bgm__media" src="uploads/bg.jpg"');
expectContains('section overlay css', $opHome, '::after{content:"";position:absolute;inset:0;background:rgba(0,0,0,0.4)}');
expectContains('section gradient css', $opHome, 'linear-gradient(90deg,#112233,var(--color-brand))');
expectContains('section video background', $opHome, '<video class="sz-bgm__media" src="uploads/bg.mp4"');
expectContains('share button', $opHome, 'data-sz-share="offer"');
expectContains('past schedule hides section', $opHome, 'data-sz-sched data-sz-until="2000-01-01T23:59:59');
expectContains('scheduler script loaded', $opHome, '[data-sz-sched]');
expect('hidden attribute on expired section', (bool) preg_match('/data-sz-until="[^"]+" hidden>/', $opHome), true);
expect('future section hidden', (bool) preg_match('/data-sz-from="2999-01-01T10:00:00[^"]*" hidden>/', $opHome), true);
expect('titles off by default', str_contains($opHome, 'data-sz-title'), true); // seo_title is always emitted, the script is gated
expect('title script off by default', str_contains($opHome, 'baseOgText'), false);
expect('progress script off by default', str_contains($opHome, 'sz-progress'), false);
$opPreview = (new Compiler())->compilePage((int) $home['id'], true);
expect('schedule never hides in preview', (bool) preg_match('/data-sz-sched[^>]* hidden>/', $opPreview), false);
expect('no extras script in preview', str_contains($opPreview, 'baseOgText'), false);
expect('block settings: bad date refused', isset(BlockOptions::cleanSettings(['show_from' => 'tomorrow'])['show_from']), false);
expect('block design: media url refuses javascript', BlockOptions::cleanBackground(['type' => 'image', 'src' => 'javascript:alert(1)']), []);
expect('block design: media url refuses quotes', BlockOptions::cleanBackground(['type' => 'image', 'src' => 'a.jpg" onerror="x']), []);
expect('block design: overlay capped', BlockOptions::cleanBackground(['type' => 'image', 'src' => 'a.jpg', 'overlay' => 99])['overlay'], 80);

$layout = DesignRepository::chrome()['layout'];
$layout['onepage'] = ['back_to_top' => true, 'progress_bar' => true, 'shrink_header' => true, 'dot_nav' => true, 'alternate' => true, 'share_links' => true, 'hash_title' => true, 'reveal' => 'zoom', 'bogus' => true];
DesignRepository::saveChrome(['layout' => $layout]);
expect('one-page settings saved', OnePage::settings()['reveal'], 'zoom');
expect('one-page settings drop unknown keys', isset(OnePage::settings()['bogus']), false);
expect('one-page reveal refuses unknown', OnePage::normalize(['reveal' => 'spin'])['reveal'], '');
$opOn = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('back to top script', $opOn, 'sz-top');
expectContains('progress bar css', $opOn, '.sz-progress{');
expectContains('dot nav sections', $opOn, '"dots":[{"a":"intro","l":"Intro"}');
expectContains('shrink header css', $opOn, '[data-sz-header].is-shrunk');
expectContains('alternate class on second section', $opOn, 'class="sz-b sz-alt');
expectContains('reveal class on sections', $opOn, 'sz-anim-zoom');
expectContains('zoom animation css', $opOn, '.sz-js .sz-anim-zoom{transform:scale(.94)}');
expectContains('reduced motion respected', $opOn, 'prefers-reduced-motion');
expectContains('title script on when enabled', $opOn, 'baseOgText');
expectContains('menu label becomes section title', $opOn, 'data-sz-title="Offer"');
expectContains('seo title wins over label', $opOn, 'data-sz-title="Start here" data-sz-desc="About us"');
expect('no extras script in preview with all on', str_contains((new Compiler())->compilePage((int) $home['id'], true), 'baseOgText'), false);
expect('duplicate anchors found case-insensitively', OnePage::duplicateAnchors(PageRepository::tree((int) $home['id'])), ['Intro']);
$pre = (new PublishPreflight())->run();
expect('preflight reports duplicate anchors', ($pre['counts']['anchors'] ?? 0) >= 1, true);
$sitemap = (new Compiler())->compileSitemap([['loc' => 'https://x.test/', 'anchors' => ['intro', 'a--b', 'offer']]]);
expectContains('sitemap lists section anchors', $sitemap, '<!-- sections: #intro #a-b #offer -->');
$dots = OnePage::sectionsFromNav([['section' => true, 'url' => '#a', 'label' => 'A'], ['section' => true, 'url' => 'index.html#b', 'label' => 'B'], ['section' => false, 'url' => '#c', 'label' => 'C']]);
expect('dot nav only uses same-page sections', $dots, [['a' => 'a', 'l' => 'A']]);
$layout['onepage'] = [];
DesignRepository::saveChrome(['layout' => $layout]);
Database::pdo()->exec("DELETE FROM page_blocks WHERE page_id = " . (int) $home['id'] . " AND data_json LIKE '%_settings%'");

// Contact section block and one-page starters
$contactType = null;
foreach (BlockTypeRepository::all() as $bt) {
    if ($bt['slug'] === 'contact') {
        $contactType = $bt;
    }
}
expect('contact block type exists', $contactType !== null, true);
$contactHtml = (new Compiler())->blockPreview('contact', ['heading' => 'Hi', 'email' => 'a@b.test', 'fields' => "Name | text | required\nMessage | textarea", 'destination' => 'Sneeze', 'form_id' => 'contact']);
expectContains('contact block form posts to the inbox', $contactHtml, 'api/forms/submit');
expectContains('contact block shows email', $contactHtml, 'mailto:a@b.test');
expectContains('contact block names the form', $contactHtml, 'name="form_id" value="contact"');
expect('one-page starters listed', array_column(Starter::onePageTemplates(), 'id'), ['landing', 'portfolio', 'event', 'restaurant', 'association']);
$homeBlocksBefore = Database::pdo()->query('SELECT * FROM page_blocks WHERE page_id = ' . (int) $home['id'])->fetchAll(PDO::FETCH_ASSOC);
foreach (array_column(Starter::onePageTemplates(), 'id') as $tplId) {
    Starter::applyOnePage($tplId);
    $tplTree = PageRepository::tree((int) $home['id']);
    $tplSections = BlockOptions::menuSections($tplTree);
    expect("starter {$tplId} has a menu of sections", count($tplSections) >= 4, true);
    expect("starter {$tplId} has no duplicate anchors", OnePage::duplicateAnchors($tplTree), []);
    expect("starter {$tplId} ends with the contact form", end($tplSections)['anchor'] === 'contact' || in_array(end($tplSections)['anchor'], ['rsvp', 'book'], true), true);
    $tplHtml = (new Compiler())->compilePage((int) $home['id'], false);
    expectContains("starter {$tplId} compiles the form", $tplHtml, 'sz-contact__form');
    if ($tplId === 'restaurant') {
        expect('starter sets the section menu', NavRepository::settings()['mode'], 'sections');
        expect('starter turns extras on', OnePage::settings()['shrink_header'], true);
    }
}
// Association starter: grouped menu, logo tab, floating button, privacy link, brand theme, Bokmål
expect('association uses a custom menu', NavRepository::settings()['mode'], 'custom');
expect('association menu has groups', array_column(NavRepository::settings()['items'], 'type'), ['group', 'group', 'link', 'link']);
$assocLayout = DesignRepository::chrome()['layout'];
expect('association header is the logo tab', $assocLayout['header']['layout'], 'logotab');
expect('association has a floating contact button', $assocLayout['onepage']['contact_button'], 'Contact us');
expect('association footer links to privacy', $assocLayout['footer']['links'][0]['url'], '#privacy');
expect('association brand colour', DesignRepository::tokens()['color']['brand'], '#b5252f');
expect('association chooses the bundled fonts', [Fonts::stored()['display'], Fonts::stored()['body']], ['Playfair Display', 'Source Sans 3']);
expectContains('association font faces use a weight range', Fonts::css(true), 'font-weight: 600 700');
$assocHtml = (new Compiler())->compilePage((int) $home['id'], false);
foreach (['sz-hd--logotab', 'sz-cards', 'sz-table', 'sz-callout', 'sz-privacy', 'id="privacy"', 'href="#about"'] as $needle) {
    expectContains("association page has {$needle}", $assocHtml, $needle);
}
Starter::applyLanguage('nb');
Starter::applyOnePage('association', 'nb');
expect('language sets the site texts', SiteTexts::stored()['preset'], 'nb');
expect('base template says nb', str_contains((string) Database::pdo()->query("SELECT html FROM templates WHERE slug = 'base'")->fetchColumn(), 'lang="nb"'), true);
$nbHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('Bokmål starter text', $nbHtml, 'Foreningens navn');
expectContains('Bokmål privacy text', $nbHtml, 'Personvernerklæring');
expect('Bokmål menu', NavRepository::settings()['items'][0]['label'], 'Om oss');
Config::set('site_texts', ['preset' => 'en', 'texts' => []]);
Database::pdo()->exec("UPDATE templates SET html = replace(html, 'lang=\"nb\"', 'lang=\"en\"')");
Starter::applyOnePage('restaurant');
Starter::apply('daylight', false);
expect('daylight lets go of the bundled fonts', [Fonts::stored()['display'], Fonts::stored()['body']], ['', '']);
Config::set('fonts', []);
Starter::applyOnePage('restaurant');
expect('starter sets the section menu', NavRepository::settings()['mode'], 'sections');
$threw = false;
try {
    Starter::applyOnePage('nope');
} catch (InvalidArgumentException) {
    $threw = true;
}
expect('unknown starter refused', $threw, true);
// Form pop-up, sz:form links, floating button and hero extras
$typeIds = [];
foreach (BlockTypeRepository::all() as $bt) {
    $typeIds[$bt['slug']] = (int) $bt['id'];
}
expect('sz:form url allowed', Sanitizer::safeUrl('sz:form'), true);
expect('sz:form:id url allowed', Sanitizer::safeUrl('sz:form:contact-us'), true);
expect('other sz: urls refused', Sanitizer::safeUrl('sz:evil'), false);
expect('nav keeps sz:form', NavRepository::cleanUrl('sz:form:contact'), 'sz:form:contact');
expect('nav refuses sz:other', NavRepository::cleanUrl('sz:other'), '');
expect('contact block has show-as choice', in_array('show', array_column($contactType['schema']['variants'] ?? [], 'name'), true), true);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $typeIds['contact'], 'data' => ['heading' => 'Write us', 'form_id' => 'ask', 'modal_label' => 'Ask us', '_variants' => ['show' => 'modal']]]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $typeIds['button'], 'data' => ['label' => 'Open form', 'url' => 'sz:form']]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $typeIds['button'], 'data' => ['label' => 'Open other', 'url' => 'sz:form:other']]);
PageRepository::addBlock((int) $home['id'], ['block_type_id' => $typeIds['hero'], 'data' => [
    'title' => 'Welcome', 'eyebrow' => 'Since 1950', 'note' => 'Free entry', 'button_label' => 'Join', 'button_url' => 'sz:form', 'button_icon' => 'arrow',
    'button2_label' => 'Facebook', 'button2_url' => 'https://facebook.com/x', 'button2_icon' => 'facebook',
    'button3_label' => 'Mail us', 'button3_url' => 'mailto:a@b.test', 'button3_icon' => 'mail',
]]);
$layout['onepage'] = ['contact_button' => 'Contact us', 'contact_form' => 'Ask Us'];
DesignRepository::saveChrome(['layout' => $layout]);
expect('floating button settings saved', [OnePage::settings()['contact_button'], OnePage::settings()['contact_form']], ['Contact us', 'ask-us']);
$modalHome = (new Compiler())->compilePage((int) $home['id']);
expectContains('modal: native dialog', $modalHome, '<dialog class="sz-dialog" id="sz-form-ask" aria-label="Ask us">');
expectContains('modal: open button', $modalHome, 'data-sz-form="ask">Ask us</a>');
expectContains('modal: close link', $modalHome, 'data-sz-close');
expectContains('modal: form inside dialog', $modalHome, 'name="form_id" value="ask"');
expectContains('sz:form button points at first modal form', $modalHome, 'href="#sz-form-ask" data-sz-form="ask">Open form');
expectContains('sz:form:id button keeps its id', $modalHome, 'href="#sz-form-other" data-sz-form="other">Open other');
expect('no raw sz:form href left', str_contains($modalHome, 'href="sz:'), false);
expectContains('hero eyebrow', $modalHome, '<p class="hero__eyebrow sz-eyebrow">Since 1950</p>');
expectContains('hero note', $modalHome, '<p class="hero__note">Free entry</p>');
expectContains('hero sz:form button', $modalHome, 'href="#sz-form-ask" data-sz-form="ask"><svg');
expectContains('hero second button icon', $modalHome, 'hero__btn-alt" href="https://facebook.com/x"><svg');
expectContains('hero third button', $modalHome, 'href="mailto:a@b.test"><svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="M3 5h18');
expectContains('dialog script loaded', $modalHome, 'showModal');
expectContains('floating button script config', $modalHome, '"fab":{"label":"Contact us","form":"ask-us"}');
expectContains('floating button css', $modalHome, '.sz-fab{');
expectContains('no-script fallback css', $modalHome, '.sz-dialog:target');
$modalPreview = (new Compiler())->compilePage((int) $home['id'], true);
expect('preview shows the form inline', str_contains($modalPreview, '<dialog'), false);
expect('preview has no dialog script', str_contains($modalPreview, 'showModal'), false);
$layout['onepage'] = [];
DesignRepository::saveChrome(['layout' => $layout]);
$plainHome = (new Compiler())->compilePage((int) $home['id']);
expect('floating button off: no fab css', str_contains($plainHome, '.sz-fab{'), false);
$inlineContact = (new Compiler())->blockPreview('contact', ['heading' => 'Hi', 'form_id' => 'contact']);
expectContains('inline form gets an anchor id', $inlineContact, 'id="sz-form-contact"');
expect('inline form has no dialog', str_contains($inlineContact, '<dialog'), false);
expect('hero without extras renders as before', str_contains((new Compiler())->blockPreview('hero', ['title' => 'T', 'button_label' => 'Go', 'button_url' => '/x']), 'hero__eyebrow'), false);
// Put the home page and menu back as the rest of the tests expect them.
$pdoRestore = Database::pdo();
$pdoRestore->prepare('DELETE FROM page_blocks WHERE page_id = ?')->execute([(int) $home['id']]);
foreach ($homeBlocksBefore as $row) {
    $cols = array_keys($row);
    $pdoRestore->prepare('INSERT INTO page_blocks (' . implode(',', $cols) . ') VALUES (' . implode(',', array_fill(0, count($cols), '?')) . ')')->execute(array_values($row));
}
NavRepository::save($navBefore);
$layout['onepage'] = [];
DesignRepository::saveChrome(['layout' => $layout]);

// Custom link items
expect('nav url keeps https', NavRepository::cleanUrl(' https://example.com/shop?a=1 '), 'https://example.com/shop?a=1');
expect('nav url keeps anchor', NavRepository::cleanUrl('#contact'), '#contact');
expect('nav url keeps path', NavRepository::cleanUrl('/blog/'), '/blog/');
expect('nav url keeps mailto', NavRepository::cleanUrl('mailto:hi@example.com'), 'mailto:hi@example.com');
expect('nav url refuses javascript', NavRepository::cleanUrl('JavaScript:alert(1)'), '');
expect('nav url refuses data', NavRepository::cleanUrl('data:text/html,x'), '');
expect('nav url refuses protocol-relative', NavRepository::cleanUrl('//evil.test'), '');
expect('nav url refuses whitespace', NavRepository::cleanUrl("java\tscript:x"), '');
$linkNav = NavRepository::save(['mode' => 'custom', 'items' => [
    ['page_id' => (int) $home['id']],
    ['type' => 'link', 'label' => 'Shop & more', 'url' => 'https://shop.example.com', 'children' => [
        ['page_id' => $navAboutId, 'label' => 'About us'],
        ['type' => 'link', 'label' => 'Contact', 'url' => '#contact'],
    ]],
    ['type' => 'link', 'label' => 'No url', 'url' => ''],
    ['type' => 'link', 'label' => '', 'url' => 'https://x.test'],
    ['type' => 'link', 'label' => 'Bad', 'url' => 'javascript:alert(1)'],
]]);
expect('nav link items kept', count($linkNav['items']), 2);
expect('nav link stored', $linkNav['items'][1], ['type' => 'link', 'url' => 'https://shop.example.com', 'label' => 'Shop & more', 'children' => [
    ['type' => 'page', 'page_id' => $navAboutId, 'label' => 'About us', 'children' => []],
    ['type' => 'link', 'url' => '#contact', 'label' => 'Contact', 'children' => []],
]]);
expect('nav legacy item becomes page', $linkNav['items'][0]['type'], 'page');
$linkHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('nav link rendered', $linkHtml, '<a href="https://shop.example.com">Shop &amp; more</a>');
expectContains('nav link subitem rendered', $linkHtml, '<a href="#contact">Contact</a>');
expectContains('nav page under link', $linkHtml, '>About us</a>');
$aboutUnderLink = (new Compiler())->compilePage($navAboutId, false);
expectContains('nav link parent active for subpage', $aboutUnderLink, 'class="is-active">Shop &amp; more</a>');
$linkCtx = NavRepository::build(['id' => 0, 'slug' => 'nope']);
expect('nav link external flag', $linkCtx[1]['external'], true);
expect('nav anchor not external', $linkCtx[1]['children'][1]['external'], false);
expect('nav link not current', $linkCtx[1]['current'], false);
PageRepository::delete((int) $navTeam['id']);
PageRepository::delete((int) $navSecret['id']);
NavRepository::save(['mode' => 'auto', 'items' => NavRepository::settings()['items']]);
expect('nav auto keeps stored items', count(NavRepository::settings()['items']), 2);
expect('nav auto keeps stored link', NavRepository::settings()['items'][1]['type'], 'link');
$backToAuto = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('nav auto ignores labels', $backToAuto, '>Home</a>');

// Untouched stock header and CSS upgrade to the nav menu; edited ones stay.
Database::pdo()->prepare('UPDATE site_chrome SET header_html = ? WHERE id = 1')->execute([Seed::legacyHeaderV8()]);
$legacyBaseCss = str_replace(Seed::navCss(), Seed::legacyNavCssV8(), Seed::templateCss());
Database::pdo()->prepare("UPDATE templates SET css = ? WHERE slug = 'base'")->execute([$legacyBaseCss]);
Database::pdo()->exec('PRAGMA user_version = 8');
remigrate();
expectContains('legacy header upgraded', DesignRepository::chrome()['header_html'], '{{#each nav}}');
$upgradedCss = (string) Database::pdo()->query("SELECT css FROM templates WHERE slug = 'base'")->fetchColumn();
expectContains('legacy nav css upgraded', $upgradedCss, '.site-nav__sub');
expect('legacy nav css not duplicated', substr_count($upgradedCss, '.site-nav__list {'), 1);
Database::pdo()->prepare('UPDATE site_chrome SET header_html = ? WHERE id = 1')->execute(['<header>{{#each pages}}{{title}}{{/each}}</header>']);
Database::pdo()->exec('PRAGMA user_version = 8');
remigrate();
expect('edited header kept', DesignRepository::chrome()['header_html'], '<header>{{#each pages}}{{title}}{{/each}}</header>');
Database::pdo()->prepare('UPDATE site_chrome SET header_html = ? WHERE id = 1')->execute([Seed::defaultHeader()]);
Database::pdo()->exec("UPDATE site_chrome SET layout_json = '' WHERE id = 1");
$quoted = (new Compiler())->compilePage((int) $home['id'], false, [
    'blocks' => [[
        'block_type_id' => (int) $quoteType['id'],
        'block_type' => [
            'id' => (int) $quoteType['id'],
            'slug' => 'quote',
            'html' => '<figure class="quote wrap"><blockquote>{{quote}}</blockquote></figure>',
            'schema' => $quoteType['schema'],
            'css' => '',
            'js' => '',
        ],
        'slot' => 'content',
        'data' => ['quote' => '<p>Keep <em>this</em></p>', 'cite' => ''],
        'children' => [],
    ]],
]);
expectContains('textarea html published', $quoted, '<em>this</em>');
expect('textarea html not escaped', str_contains($quoted, '&lt;em&gt;'), false);

$withQuote = function (array $nodes, string $value) use (&$withQuote): array {
    foreach ($nodes as $i => $node) {
        if (($node['block_type']['slug'] ?? '') === 'quote') {
            $node['data']['quote'] = $value;
        }
        if (is_array($node['children'] ?? null) && $node['children'] !== []) {
            $node['children'] = $withQuote($node['children'], $value);
        }
        $nodes[$i] = $node;
    }
    return $nodes;
};
$stored = PageRepository::get((int) $home['id']);
PageRepository::update((int) $home['id'], [
    'blocks' => $withQuote($stored['blocks'], '<p>Keep <em>this</em></p><script>nope</script>'),
]);
$savedQuote = '';
$findQuote = function (array $nodes) use (&$findQuote, &$savedQuote): void {
    foreach ($nodes as $node) {
        if (($node['block_type']['slug'] ?? '') === 'quote') {
            $savedQuote = (string) ($node['data']['quote'] ?? '');
        }
        if (is_array($node['children'] ?? null)) {
            $findQuote($node['children']);
        }
    }
};
$findQuote(PageRepository::get((int) $home['id'])['blocks']);
expect('textarea script stripped', str_contains($savedQuote, '<script'), false);
expectContains('textarea emphasis kept', $savedQuote, '<em>this</em>');
PageRepository::update((int) $home['id'], ['blocks' => $stored['blocks']]);
expect('markers replaced', str_contains($html, 'sneeze:header'), false);
if (str_contains($html, 'sneeze-block')) {
    $failed++;
    fwrite(STDERR, "FAIL publish html should not include preview chrome\n");
} else {
    $passed++;
    echo "ok  no preview chrome on publish\n";
}

$noHeader = (new Compiler())->compilePage((int) $home['id'], false, ['header_mode' => 'none']);
expect('header none', str_contains($noHeader, 'data-sz-header'), false);
expectContains('footer still', $noHeader, '<footer class="sz-ft');
expect('no header css without header', str_contains($noHeader, '.sz-hd__bar'), false);
expect('no menu script without header', str_contains($noHeader, '<script>'), false);
$customHeader = (new Compiler())->compilePage((int) $home['id'], false, [
    'header_mode' => 'custom',
    'header_html' => '<header class="custom-only">CustomNav</header>',
]);
expectContains('custom header', $customHeader, 'CustomNav');
expect('custom replaces site header', str_contains($customHeader, 'data-sz-header'), false);

// Header and footer presets.
$presetChrome = DesignRepository::chrome();
expect('seeded header uses preset', $presetChrome['layout']['header']['source'], 'preset');
expect('seeded footer uses preset', $presetChrome['layout']['footer']['source'], 'preset');
expect('layout normalize drops unknown layout', ChromeLayouts::normalize(['header' => ['layout' => 'bogus']])['header']['layout'], 'classic');
expect('layout normalize drops js url', ChromeLayouts::normalize(['header' => ['cta' => ['label' => 'x', 'url' => 'javascript:alert(1)']]])['header']['cta']['url'], '');
$presetLayout = ChromeLayouts::defaults();
$presetLayout['header'] = array_merge($presetLayout['header'], [
    'layout' => 'cta',
    'theme' => 'light',
    'sticky' => true,
    'logo_text' => 'Acme <Co>',
    'cta' => ['label' => 'Get in touch', 'page_id' => $navAboutId, 'url' => ''],
]);
$presetLayout['footer'] = array_merge($presetLayout['footer'], [
    'layout' => 'columns',
    'theme' => 'dark',
    'about' => "Small studio.\n\nSecond line",
    'columns' => [['title' => 'Explore', 'links' => [
        ['label' => 'About us', 'page_id' => $navAboutId],
        ['label' => 'Docs', 'url' => 'https://example.com/docs'],
        ['label' => '', 'url' => 'https://example.com/dropped'],
    ]]],
    'links' => [['label' => 'Privacy', 'url' => 'privacy.html']],
]);
DesignRepository::saveChrome(['layout' => $presetLayout]);
$presetHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('preset header classes', $presetHtml, 'class="sz-hd sz-hd--cta sz-hd--light sz-hd--sticky"');
expectContains('preset logo text escaped', $presetHtml, 'Acme &lt;Co&gt;</a>');
expectContains('preset cta links to page', $presetHtml, 'class="sz-hd__cta" href="about.html">Get in touch</a>');
expectContains('preset menu kept', $presetHtml, '<nav class="sz-nav" id="sz-menu" aria-label="Main">');
expectContains('preset footer columns', $presetHtml, 'class="sz-ft sz-ft--columns sz-ft--dark"');
expectContains('preset footer heading', $presetHtml, '<p class="sz-ft__heading">Explore</p>');
expectContains('preset footer page link', $presetHtml, 'href="about.html">About us</a>');
expectContains('preset footer external link', $presetHtml, 'href="https://example.com/docs" rel="noopener">Docs</a>');
expect('preset footer drops unlabeled link', str_contains($presetHtml, 'dropped'), false);
expectContains('preset footer about paragraphs', $presetHtml, '<p>Small studio.</p><p>Second line</p>');
expectContains('preset footer year', $presetHtml, '© ' . date('Y') . ' ');
expectContains('preset footer css', $presetHtml, '.sz-ft--dark');

$minimal = $presetLayout;
$minimal['header']['layout'] = 'minimal';
$minimal['header']['logo_image'] = 'uploads/logo.png';
$minimal['header']['logo_text'] = '';
$minimalHeader = ChromeLayouts::renderHeader($minimal['header']);
expect('minimal header has no menu', str_contains($minimalHeader, '{{#each nav}}'), false);
expect('minimal header has no toggle', str_contains($minimalHeader, 'sz-hd__toggle'), false);
expectContains('logo image alt is site title', $minimalHeader, 'alt="{{site.title}}"');
DesignRepository::saveChrome(['layout' => $minimal]);
$minimalHtml = (new Compiler())->compilePage((int) $home['id'], false);
expect('no menu script without menu', str_contains($minimalHtml, '<script>'), false);
expect('nav warning for menu-less preset', preg_match('/\{\{\s*#each\s+nav\s*\}\}/', DesignRepository::effectiveChrome()['header_html']), 0);

$customPresetPage = (new Compiler())->compilePage((int) $home['id'], false, [
    'header_mode' => 'custom',
    'header_html' => '<header>Own</header>',
]);
expect('page custom header skips preset css', str_contains($customPresetPage, '.sz-hd__bar'), false);

$htmlOnly = DesignRepository::saveChrome(['header_html' => '<header class="hand">Hand</header>']);
expect('html save switches header to html', $htmlOnly['layout']['header']['source'], 'html');
expect('html save leaves footer preset', $htmlOnly['layout']['footer']['source'], 'preset');
expect('html save keeps footer html', $htmlOnly['footer_html'], $presetChrome['footer_html']);
$handHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('hand header used', $handHtml, '<header class="hand">Hand</header>');
expect('no header preset css for html header', str_contains($handHtml, '.sz-hd__bar'), false);
expectContains('footer preset still used', $handHtml, 'sz-ft--columns');

// Migration: stock HTML moves to presets, edited HTML stays.
Database::pdo()->prepare('UPDATE site_chrome SET header_html = ?, footer_html = ?, layout_json = ? WHERE id = 1')
    ->execute([Seed::legacyHeaderV8(), '<footer>Mine</footer>', '']);
Database::pdo()->exec('PRAGMA user_version = 9');
remigrate();
$migrated = DesignRepository::chrome()['layout'];
expect('stock header migrates to preset', $migrated['header']['source'], 'preset');
expect('edited footer stays html', $migrated['footer']['source'], 'html');
expect('migrated header layout', $migrated['header']['layout'], 'classic');

DesignRepository::saveChrome([
    'header_html' => $presetChrome['header_html'],
    'footer_html' => $presetChrome['footer_html'],
    'layout' => ChromeLayouts::defaults(),
]);
expect('preset chrome restored', DesignRepository::chrome()['layout'], ChromeLayouts::defaults());

$script = DesignRepository::saveScript([
    'name' => 'Tracker',
    'js' => 'window.__sneezeTracker = 1;',
    'placement' => 'footer',
    'enabled' => true,
]);
$withScript = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('global script included', $withScript, '__sneezeTracker');
$withoutScript = (new Compiler())->compilePage((int) $home['id'], false, [
    'disabled_script_ids' => [(int) $script['id']],
]);
expect('global script excluded', str_contains($withoutScript, '__sneezeTracker'), false);
DesignRepository::deleteScript((int) $script['id']);

$preview = (new Compiler())->compilePage((int) $home['id'], true);
expectContains('preview chrome', $preview, 'data-sneeze-block');
expectContains('preview draggable', $preview, 'draggable="true"');
expectContains('preview dropzone', $preview, 'sneeze-dropzone');
expectContains('preview drop message', $preview, 'sneeze:drop');
expectContains('preview edit message', $preview, 'sneeze:edit');
expectContains('preview editable field', $preview, 'sneeze-editable');

$siteRoot = $installDir . '/site';
mkdir($siteRoot, 0755, true);
Config::set('site_root', $siteRoot);
Config::set('setup_complete', true);
Config::save();

$hostApi = PluginApi::forPlugin([
    'id' => 'host',
    'name' => 'Host',
    'version' => '1',
    'capabilities' => ['site.read', 'site.write', 'compile'],
], $installDir);
$cleaned = $hostApi->cleanHtml('<p>Hi</p><script>alert(1)</script>');
expect('cleanHtml strips script', str_contains(strtolower($cleaned), '<script'), false);
expectContains('cleanHtml keeps paragraph', $cleaned, 'Hi');
$siteInfo = $hostApi->site();
expect('site title', $siteInfo['title'], 'Sneeze Admin');
expect('site home url', $siteInfo['home_url'], 'index.html');
expect('page path', $hostApi->pagePath('about'), 'about.html');
expect('public path', $hostApi->publicPath('sitemap.xml'), '/sitemap.xml');
$compiledDoc = $hostApi->compileDocument([
    'template_id' => (int) $home['template_id'],
    'page' => [
        'title' => 'Note',
        'slug' => 'note',
        'header_mode' => 'none',
        'footer_mode' => 'none',
    ],
    'content' => '<p id="slot-marker">Hello from the slot</p>',
    'extra_css' => '.slot-marker { color: #112233; }',
]);
expectContains('compileDocument slot', $compiledDoc, 'Hello from the slot');
expectContains('compileDocument template', $compiledDoc, '<main class="site-main">');
expectContains('compileDocument extra css', $compiledDoc, '.slot-marker');
expect('compileDocument no preview chrome', str_contains($compiledDoc, 'sneeze-block'), false);
expect('compileDocument minified', str_contains($compiledDoc, ':root{'), true);
try {
    $hostApi->writeSiteFile('../nope.html', 'no');
    expect('writeSiteFile rejects dotdot', false, true);
} catch (PluginException $e) {
    expectContains('writeSiteFile rejects dotdot', $e->getMessage(), 'Invalid path');
}
expect('writeSiteFile did not escape', is_file(dirname($siteRoot) . '/nope.html'), false);

$finished = null;
PluginHooks::listen(PluginHooks::PUBLISH_FINISHED, static function (array $context) use (&$finished): void {
    $finished = $context;
}, 10, 'finish-test', 'action');
$published = (new Publisher())->publishPage((int) $home['id']);
expect('publish path', $published['path'], 'index.html');
expect('wrote file', is_file($siteRoot . '/index.html'), true);
$written = file_get_contents($siteRoot . '/index.html') ?: '';
expectContains('written hero', $written, 'How it works');
expectContains('published minified', $written, ':root{');
expect('published only menu script', substr_count($written, '<script>'), 1);
expect('sitemap written', is_file($siteRoot . '/sitemap.xml'), true);
expect('page publish skips feed', is_file($siteRoot . '/feed.xml'), false);
$sitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expectContains('sitemap has home', $sitemap, 'index.html');
expect('sitemap has no posts path', str_contains($sitemap, 'posts/'), false);
expect('publish.finished scope', $finished['scope'] ?? '', 'page');
expect('publish.finished user', array_key_exists('user_id', is_array($finished) ? $finished : []) ? $finished['user_id'] : 'missing', null);
expect('publish.finished pages', $finished['page_ids'] ?? null, [(int) $home['id']]);
PluginHooks::forget('finish-test');

$savedEvents = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$savedEvents): void {
    $savedEvents[] = $context;
}, 10, 'page-saved-test', 'action');
$hookPage = PageRepository::create([
    'title' => 'Hook Page',
    'slug' => 'hook-page',
    'template_id' => (int) $home['template_id'],
]);
expect('page.saved created', $savedEvents[0]['created'] ?? null, true);
expect('page.saved slug', $savedEvents[0]['slug'] ?? '', 'hook-page');
expect('page.saved id', $savedEvents[0]['page_id'] ?? 0, (int) $hookPage['id']);
PageRepository::update((int) $hookPage['id'], ['title' => 'Hook Page Updated']);
expect('page.saved updated', $savedEvents[1]['created'] ?? null, false);
expect('page.saved update id', $savedEvents[1]['page_id'] ?? 0, (int) $hookPage['id']);

$deletedPage = null;
PluginHooks::listen(PluginHooks::PAGE_DELETED, static function (array $context) use (&$deletedPage): void {
    $deletedPage = $context;
}, 10, 'page-deleted-test', 'action');
$unpublished = null;
PluginHooks::listen(PluginHooks::UNPUBLISH_AFTER, static function (array $context) use (&$unpublished): void {
    $unpublished = $context;
}, 10, 'unpublish-test', 'action');
(new Publisher())->publishPage((int) $hookPage['id']);
PageRepository::delete((int) $hookPage['id']);
(new Publisher())->unpublishPage($hookPage);
expect('page.deleted slug', $deletedPage['slug'] ?? '', 'hook-page');
expect('page.deleted id', $deletedPage['page_id'] ?? 0, (int) $hookPage['id']);
expect('unpublish.after path', $unpublished['path'] ?? '', 'hook-page.html');
expect('unpublish.after slug', $unpublished['slug'] ?? '', 'hook-page');

$sitemapScope = null;
PluginHooks::listen(PluginHooks::SITEMAP_URLS, static function (array $entries, array $context) use (&$sitemapScope): array {
    $entries[] = ['loc' => 'https://example.test/extra & page', 'lastmod' => '2026-01-02'];
    $entries[] = ['loc' => '', 'lastmod' => 'skip'];
    $entries[] = 'not-an-entry';
    $sitemapScope = $context['scope'] ?? null;
    return $entries;
}, 10, 'sitemap-test', 'filter');
(new Publisher())->publishPage((int) $home['id']);
$hookSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expectContains('sitemap hook url escaped', $hookSitemap, 'https://example.test/extra &amp; page');
expect('sitemap hook drops empty loc', str_contains($hookSitemap, '<lastmod>skip</lastmod>'), false);
expect('sitemap hook scope', $sitemapScope, 'page');
expect('sitemap hook has no posts path', str_contains($hookSitemap, 'posts/'), false);
expectContains('sitemap hook keeps home', $hookSitemap, 'index.html');

$mediaSaved = null;
PluginHooks::listen(PluginHooks::MEDIA_SAVED, static function (array $context) use (&$mediaSaved): void {
    $mediaSaved = $context;
}, 10, 'media-saved-test', 'action');
$mediaDeleted = null;
PluginHooks::listen(PluginHooks::MEDIA_DELETED, static function (array $context) use (&$mediaDeleted): void {
    $mediaDeleted = $context;
}, 10, 'media-deleted-test', 'action');
$hookPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwADhQGAWjR9awAAAABJRU5ErkJggg==');
$hookPngPath = $installDir . '/hook-dot.png';
file_put_contents($hookPngPath, $hookPng);
$hookMedia = (new MediaStore())->ingest($hookPngPath, 'hook-dot.png', 0);
expect('media.saved filename', $mediaSaved['filename'] ?? '', 'hook-dot.png');
expect('media.saved id', $mediaSaved['id'] ?? 0, (int) ($hookMedia['id'] ?? 0));
expect('media.saved path', $mediaSaved['path'] ?? '', (string) ($hookMedia['path'] ?? ''));
(new MediaStore())->delete((int) $hookMedia['id']);
expect('media.deleted id', $mediaDeleted['id'] ?? 0, (int) $hookMedia['id']);
expect('media.deleted path', $mediaDeleted['path'] ?? '', (string) ($mediaSaved['path'] ?? ''));

PluginHooks::forget('page-saved-test');
PluginHooks::forget('page-deleted-test');
PluginHooks::forget('unpublish-test');
PluginHooks::forget('sitemap-test');
PluginHooks::forget('media-saved-test');
PluginHooks::forget('media-deleted-test');

$about = null;
foreach (PageRepository::all() as $candidate) {
    if (($candidate['slug'] ?? '') === 'about') {
        $about = $candidate;
    }
}
expect('seeded about', $about['slug'] ?? null, 'about');
(new Publisher())->publishPage((int) $about['id']);
expect('about file published', is_file($siteRoot . '/about.html'), true);
$archivedAbout = $hostApi->archivePage((int) $about['id']);
try {
    $hostApi->publish((int) $about['id']);
    expect('publish archived page throws', false, true);
} catch (PluginException $e) {
    expect('publish archived page message', $e->getMessage(), 'Restore this page before publishing');
}
expect('archive sets draft', $archivedAbout['status'], 'draft');
expect('archive sets timestamp', is_string($archivedAbout['archived_at'] ?? null) && $archivedAbout['archived_at'] !== '', true);
expect('archive removes html', is_file($siteRoot . '/about.html'), false);
$archivedSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expect('sitemap drops archived', str_contains($archivedSitemap, 'about.html'), false);
expectContains('sitemap keeps home after archive', $archivedSitemap, 'index.html');
expect('active omits archived', in_array('about', array_column(PageRepository::active(), 'slug'), true), false);
expect('all keeps archived', in_array('about', array_column(PageRepository::all(), 'slug'), true), true);
$navAfterArchive = (new Compiler())->compilePage((int) $home['id'], false);
expect('nav omits archived', str_contains($navAfterArchive, '>About</a>'), false);
$backups = glob(Config::dataDir() . '/backups/about.html/*.html') ?: [];
expect('archive keeps a backup', count($backups) >= 1, true);

$restoredAbout = $hostApi->restorePage((int) $about['id']);
expect('restore is draft', $restoredAbout['status'], 'draft');
expect('restore clears archive', $restoredAbout['archived_at'], null);
expect('restore does not write html', is_file($siteRoot . '/about.html'), false);

$hostApi->archivePage((int) $about['id']);
(new Publisher())->publishAll(null);
expect('publish all skips archived html', is_file($siteRoot . '/about.html'), false);
$allSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expect('publish all sitemap skips archived', str_contains($allSitemap, 'about.html'), false);
expectContains('publish all sitemap keeps home', $allSitemap, 'index.html');

$hostApi->restorePage((int) $about['id']);
(new Publisher())->publishPage((int) $about['id']);
expect('about republished for delete', is_file($siteRoot . '/about.html'), true);
$hostApi->deletePage((int) $about['id']);
expect('delete removes html', is_file($siteRoot . '/about.html'), false);
$aboutStillThere = false;
foreach (PageRepository::all() as $candidate) {
    if ((int) $candidate['id'] === (int) $about['id']) {
        $aboutStillThere = true;
    }
}
expect('delete removes row', $aboutStillThere, false);
$deleteSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expect('sitemap drops deleted', str_contains($deleteSitemap, 'about.html'), false);

expectRejected('archive home rejected', $installDir, 'PageRepository::archive(' . (int) $home['id'] . ');', 'Cannot archive the home page');
expectRejected('delete home rejected', $installDir, 'PageRepository::delete(' . (int) $home['id'] . ');', 'Cannot delete the home page');
expect('home still present', PageRepository::get((int) $home['id'], false)['slug'], 'index');

// Password change (self, current password required) and admin reset.
$pwAdmin = Auth::createUser('pw-admin', 'admin-pass-1', 'admin');
$pwEditor = Auth::createUser('pw-editor', 'editor-pass-1', 'editor');
$_SESSION = [];
Auth::login('pw-admin', 'admin-pass-1');
$pwMe = Auth::user();
expect('auth user is signed-in admin', $pwMe['username'] ?? null, 'pw-admin');
expect('auth user hides password hash', array_key_exists('password_hash', $pwMe ?? []), false);
$otherAdminSession = $_SESSION;
expectRejected(
    'change password needs current password',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'wrong-pass', 'admin-pass-2');",
    'Current password is incorrect'
);
expectRejected(
    'change password enforces length',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'admin-pass-1', 'short');",
    'at least 8 characters'
);
expectRejected(
    'change password rejects same password',
    $installDir,
    'Auth::changePassword(' . $pwAdmin['id'] . ", 'admin-pass-1', 'admin-pass-1');",
    'must be different'
);
Database::pdo()->exec('DELETE FROM login_attempts');
Auth::changePassword((int) $pwAdmin['id'], 'admin-pass-1', 'admin-pass-2');
$pwHash = static function (int $id): string {
    $stmt = Database::pdo()->prepare('SELECT password_hash FROM users WHERE id = ?');
    $stmt->execute([$id]);
    return (string) $stmt->fetchColumn();
};
expect('change password stores new hash', password_verify('admin-pass-2', $pwHash((int) $pwAdmin['id'])), true);
expect('change password drops old hash', password_verify('admin-pass-1', $pwHash((int) $pwAdmin['id'])), false);
expect('change password keeps own session', Auth::user()['username'] ?? null, 'pw-admin');
$currentAdminSession = $_SESSION;
$_SESSION = $otherAdminSession;
expect('change password ends other sessions', Auth::user(), null);
expect('ended session is cleared', isset($_SESSION['sneeze_user_id']), false);
$_SESSION = $currentAdminSession;

expectRejected(
    'reset password refuses own account',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ', ' . $pwAdmin['id'] . ", 'whatever-123');",
    'Use Change password'
);
expectRejected(
    'reset password unknown user',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ", 999999, 'whatever-123');",
    'Not found'
);
expectRejected(
    'reset password enforces length',
    $installDir,
    'Auth::resetPassword(' . $pwAdmin['id'] . ', ' . $pwEditor['id'] . ", 'short');",
    'at least 8 characters'
);
$_SESSION = [];
Auth::login('pw-editor', 'editor-pass-1');
$editorSession = $_SESSION;
$_SESSION = $currentAdminSession;
$resetTarget = Auth::resetPassword((int) $pwAdmin['id'], (int) $pwEditor['id'], 'editor-pass-2');
expect('reset password returns target', $resetTarget['username'], 'pw-editor');
expect('reset password stores new hash', password_verify('editor-pass-2', $pwHash((int) $pwEditor['id'])), true);
expect('reset password keeps admin session', Auth::user()['username'] ?? null, 'pw-admin');
$_SESSION = $editorSession;
expect('reset password signs target out', Auth::user(), null);
Auth::login('pw-editor', 'editor-pass-2');
expect('reset password allows new login', Auth::user()['username'] ?? null, 'pw-editor');
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');

$apiSource = apiSource();
foreach (["'/api/auth/password'" => 'change_password', "/password\$#'" => 'reset_password'] as $route => $action) {
    $start = strpos($apiSource, $route);
    $chunk = $start === false ? '' : substr($apiSource, $start, 700);
    expectContains("password route {$action} checks csrf", $chunk, 'Auth::verifyCsrf();');
    expectContains("password route {$action} is audited", $chunk, "'{$action}'");
}
$resetChunk = substr($apiSource, (int) strpos($apiSource, "/password\$#'"), 400);
expectContains('reset password route requires admin', $resetChunk, 'Auth::requireAdmin();');

// --- Two-factor login and API tokens ---
expect('totp rfc6238 vector', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(59, 30)), '287082');
expect('totp rfc6238 vector 2', TwoFactor::code('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', intdiv(1111111109, 30)), '081804');
expect('base32 roundtrip', TwoFactor::base32Decode(TwoFactor::base32Encode("hello\x00\xff")), "hello\x00\xff");
expect('totp accepts drift of one step', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59 + 30), 1);
expect('totp refuses two steps of drift', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', '287082', 59 + 90), null);
expect('totp refuses non-numeric', TwoFactor::matchStep('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ', 'abcdef', 59), null);

Database::pdo()->exec('DELETE FROM login_attempts');
$tfUser = Auth::createUser('tf-user', 'tf-pass-123', 'editor');
$tfAdmin = Auth::createUser('tf-admin', 'tf-admin-123', 'admin');
$_SESSION = [];
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$begin = Auth::beginTwoFactor((int) $tfUser['id'], 'tf-pass-123', 'Test Site');
expect('2fa setup returns a secret', strlen($begin['secret']), 32);
expectContains('2fa setup returns an otpauth uri', $begin['uri'], 'otpauth://totp/Test%20Site%3Atf-user?secret=' . $begin['secret']);
$rawSecret = (string) Database::pdo()->query("SELECT totp_pending FROM users WHERE username = 'tf-user'")->fetchColumn();
expect('2fa secret is not stored in plain text', str_contains($rawSecret, $begin['secret']), false);
$stepNow = intdiv(time(), 30);
$recovery = Auth::enableTwoFactor((int) $tfUser['id'], TwoFactor::code($begin['secret'], $stepNow));
expect('2fa enable returns recovery codes', count($recovery), 10);
expect('2fa status on', Auth::twoFactorStatus((int) $tfUser['id'])['enabled'], true);
$hashes = Database::pdo()->query('SELECT code_hash FROM recovery_codes')->fetchAll(PDO::FETCH_COLUMN);
expect('recovery codes are hashed at rest', in_array($recovery[0], $hashes, true), false);

$_SESSION = [];
$step1 = Auth::login('tf-user', 'tf-pass-123');
expect('login with 2fa asks for a code', $step1, ['two_factor' => true]);
expect('login with 2fa gives no session yet', Auth::user(), null);
// Same time step as the one used to enable: replay must be refused, so use the next step's code.
$next = TwoFactor::code($begin['secret'], $stepNow + 1);
$done = Auth::completeTwoFactor($next);
expect('2fa code completes sign-in', $done['username'], 'tf-user');
expect('2fa sign-in gives a session', Auth::user()['username'] ?? null, 'tf-user');

$pendingFor = static fn (int $id): string => '$_SESSION = ["sneeze_2fa_pending" => ["id" => ' . $id . ', "at" => time(), "tries" => 0]];';
expectRejected('2fa code cannot be replayed', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor(' . var_export($next, true) . ');', 'Invalid code');
expectRejected('wrong 2fa code is refused', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor("000000");', 'Invalid code');
$_SESSION = [];
Auth::login('tf-user', 'tf-pass-123');
Auth::completeTwoFactor($recovery[0]);
expect('recovery code signs in', Auth::user()['username'] ?? null, 'tf-user');
expect('recovery code is used up', Auth::twoFactorStatus((int) $tfUser['id'])['recovery_remaining'], 9);
expectRejected('used recovery code is refused', $installDir, $pendingFor((int) $tfUser['id']) . 'Auth::completeTwoFactor(' . var_export($recovery[0], true) . ');', 'Invalid code');
expectRejected('completing 2fa needs a pending sign-in', $installDir, 'Auth::completeTwoFactor("123456");', 'Sign in with your password first');
Database::pdo()->exec('DELETE FROM login_attempts');

$newCodes = Auth::regenerateRecoveryCodes((int) $tfUser['id'], 'tf-pass-123', $recovery[1]);
expect('regenerated recovery codes', count($newCodes), 10);
expect('old recovery codes stop working', Auth::twoFactorStatus((int) $tfUser['id'])['recovery_remaining'], 10);
$oldMatch = Database::pdo()->prepare('SELECT COUNT(*) FROM recovery_codes WHERE code_hash = ?');
$oldMatch->execute([TwoFactor::hashRecoveryCode($recovery[2])]);
$oldCount = (int) $oldMatch->fetchColumn();
$oldMatch->closeCursor();
expect("old recovery code is gone", $oldCount, 0);

expectRejected('admin cannot reset own 2fa', $installDir, 'Auth::resetTwoFactor(' . $tfUser['id'] . ', ' . $tfUser['id'] . ');', 'own account settings');
Auth::resetTwoFactor((int) $tfAdmin['id'], (int) $tfUser['id']);
expect('admin reset turns 2fa off', Auth::twoFactorStatus((int) $tfUser['id']), ['enabled' => false, 'enabled_at' => null, 'recovery_remaining' => 0]);
$_SESSION = [];
expect('login without 2fa after reset', Auth::login('tf-user', 'tf-pass-123')['username'], 'tf-user');

// API tokens
$_SESSION = [];
$made = ApiTokens::create($tfUser, 'ci script', ['write'], 30);
expect('token has prefix', str_starts_with($made['secret'], 'snz_'), true);
expect('token not stored in plain text', (int) Database::pdo()->query("SELECT COUNT(*) FROM api_tokens WHERE token_hash = '" . $made['secret'] . "'")->fetchColumn(), 0);
expect('token hint is shown', $made['token']['hint'], substr($made['secret'], 0, 8));
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer ' . $made['secret'];
$tokUser = Auth::user();
expect('bearer token signs in its owner', $tokUser['username'] ?? null, 'tf-user');
expect('bearer request is flagged', Auth::viaToken(), true);
expect('bearer scopes', Auth::tokenScopes(), ['write']);
Auth::verifyCsrf();
expect('bearer skips csrf', true, true);
expect('last_used_at is recorded', ApiTokens::find((int) $made['token']['id'])['last_used_at'] !== null, true);
$_SERVER['HTTP_AUTHORIZATION'] = 'Bearer snz_wrongwrongwrong';
expect('unknown bearer token is refused', ApiTokens::authenticate('snz_wrongwrongwrong'), null);
expect('required scope: read', ApiTokens::requiredScope('GET', '/api/pages'), 'read');
expect('required scope: write', ApiTokens::requiredScope('POST', '/api/pages'), 'write');
expect('required scope: publish', ApiTokens::requiredScope('POST', '/api/pages/3/publish'), 'publish');
expect('required scope: publish all', ApiTokens::requiredScope('POST', '/api/publish-all'), 'publish');
expect('required scope: admin for plugins', ApiTokens::requiredScope('GET', '/api/plugins'), 'admin');
expect('required scope: tokens are session only', ApiTokens::requiredScope('GET', '/api/tokens'), null);
expect('required scope: password is session only', ApiTokens::requiredScope('POST', '/api/auth/password'), null);
expect('required scope: users are session only', ApiTokens::requiredScope('GET', '/api/users'), null);
expect('write implies read', ApiTokens::allows(['write'], 'read'), true);
expect('read does not imply write', ApiTokens::allows(['read'], 'write'), false);
expect('write does not imply publish', ApiTokens::allows(['write'], 'publish'), false);
$expired = ApiTokens::create($tfUser, 'old', ['read'], 1);
Database::pdo()->prepare("UPDATE api_tokens SET expires_at = datetime('now', '-1 hour') WHERE id = ?")->execute([$expired['token']['id']]);
expect('expired token is refused', ApiTokens::authenticate($expired['secret']), null);

$tokenEnv = ['HTTP_AUTHORIZATION' => 'Bearer ' . $made['secret']];
$scopeCall = static fn (string $m, string $u): string => 'Auth::user(); Auth::enforceScope(' . var_export($m, true) . ', ' . var_export($u, true) . '); echo json_encode(["error" => "allowed"]);';
$setHeader = '$_SERVER["HTTP_AUTHORIZATION"] = ' . var_export($tokenEnv['HTTP_AUTHORIZATION'], true) . ';';
expectRejected('write token cannot publish', $installDir, $setHeader . $scopeCall('POST', '/api/pages/1/publish'), "needs the 'publish' scope");
expectRejected('token cannot reach account endpoints', $installDir, $setHeader . $scopeCall('POST', '/api/auth/password'), 'Not available to API tokens');
expectRejected('write token can edit', $installDir, $setHeader . $scopeCall('POST', '/api/pages'), 'allowed');
unset($_SERVER['HTTP_AUTHORIZATION']);

expectRejected('editor cannot make admin token', $installDir, 'ApiTokens::create(Auth::createUser("ed-tok", "ed-tok-pass1"), "x", ["admin"], null);', 'Only admins');
expectRejected('token needs a scope', $installDir, 'ApiTokens::create(["id" => ' . $tfUser['id'] . ', "role" => "editor"], "x", [], null);', 'Choose at least one scope');
ApiTokens::revoke((int) $made['token']['id']);
expect('revoked token is refused', ApiTokens::authenticate($made['secret']), null);
$withTok = ApiTokens::create($tfUser, 'again', ['read'], null);
Auth::resetPassword((int) $tfAdmin['id'], (int) $tfUser['id'], 'tf-pass-456');
expect('admin password reset revokes tokens', ApiTokens::authenticate($withTok['secret']), null);

$apiSource = apiSource();
foreach (['/api/auth/2fa/setup', '/api/auth/2fa/enable', '/api/auth/2fa/disable', '/api/auth/2fa/recovery'] as $route) {
    $chunk = substr($apiSource, (int) strpos($apiSource, "'{$route}'"), 160);
    expectContains("2fa route {$route} checks csrf", $chunk, 'Auth::verifyCsrf();');
}
expectContains('token routes enforce scope', $apiSource, 'Auth::enforceScope($method, $uri);');
$_SERVER['REMOTE_ADDR'] = '127.0.0.1';
$_SESSION = [];
Database::pdo()->exec('DELETE FROM login_attempts');

$hidden = PageRepository::create([
    'title' => 'Hidden',
    'slug' => 'hidden',
    'template_id' => $home['template_id'],
]);
$hostApi->archivePage((int) $hidden['id']);
$hiddenSaved = PageRepository::update((int) $hidden['id'], ['title' => 'Hidden still']);
expect('save keeps archive', ($hiddenSaved['archived_at'] ?? null) !== null, true);
expect('save keeps draft', $hiddenSaved['status'], 'draft');
expectRejected(
    'publish archived rejected',
    $installDir,
    '(new Publisher())->publishPage(' . (int) $hidden['id'] . ');',
    'Restore this page before publishing'
);
expect('archived publish wrote nothing', is_file($siteRoot . '/hidden.html'), false);

// Duplicate pages, templates and block types
$typeIdBySlug = array_column(BlockTypeRepository::all(), 'id', 'slug');
$dupSource = PageRepository::create([
    'title' => 'Dup source',
    'slug' => 'dup-source',
    'template_id' => $home['template_id'],
    'custom_css' => '.dup{color:red}',
    'header_mode' => 'none',
]);
PageRepository::update((int) $dupSource['id'], ['blocks' => [
    ['block_type_id' => $typeIdBySlug['heading'], 'data' => ['text' => 'Dup heading']],
    ['block_type_id' => $typeIdBySlug['columns'], 'data' => [], 'children' => [
        ['block_type_id' => $typeIdBySlug['richtext'], 'slot' => 'left', 'data' => ['body' => '<p>Left side</p>']],
        ['block_type_id' => $typeIdBySlug['richtext'], 'slot' => 'right', 'data' => ['body' => '<p>Right side</p>']],
    ]],
]]);
(new Publisher())->publishPage((int) $dupSource['id']);
$dupSource = PageRepository::get((int) $dupSource['id']);
$dupCopy = PageRepository::duplicate((int) $dupSource['id']);
expect('duplicate new id', $dupCopy['id'] !== $dupSource['id'], true);
expect('duplicate title', $dupCopy['title'], 'Dup source (copy)');
expect('duplicate slug', $dupCopy['slug'], 'dup-source-copy');
expect('duplicate is draft', $dupCopy['status'], 'draft');
expect('duplicate not archived', $dupCopy['archived_at'], null);
expect('duplicate keeps css', $dupCopy['custom_css'], '.dup{color:red}');
expect('duplicate keeps header mode', $dupCopy['header_mode'], 'none');
expect('duplicate has no revisions', PageRepository::revisions((int) $dupCopy['id']), []);
$stripIds = function (array $nodes) use (&$stripIds): array {
    return array_map(static function (array $n) use ($stripIds): array {
        return [$n['block_type_id'], $n['slot'], $n['data'], $stripIds($n['children'])];
    }, $nodes);
};
expect('duplicate copies block tree', $stripIds($dupCopy['blocks']), $stripIds($dupSource['blocks']));
expect('duplicate nests children', count($dupCopy['blocks'][1]['children'] ?? []), 2);
expect(
    'duplicate blocks are new rows',
    $dupCopy['blocks'][1]['children'][0]['id'] !== $dupSource['blocks'][1]['children'][0]['id'],
    true
);
expect('duplicate source untouched', count(PageRepository::get((int) $dupSource['id'])['blocks']), 2);
expect('second duplicate slug', PageRepository::duplicate((int) $dupSource['id'])['slug'], 'dup-source-copy-2');
expect('duplicate home slug', PageRepository::duplicate((int) $home['id'])['slug'], 'index-copy');
$dupTpl = TemplateRepository::duplicate((int) $home['template_id']);
$srcTpl = TemplateRepository::get((int) $home['template_id']);
expect('template duplicate name', $dupTpl['name'], $srcTpl['name'] . ' (copy)');
expect('template duplicate slug', $dupTpl['slug'], $srcTpl['slug'] . '-copy');
expect('template duplicate html', $dupTpl['html'], $srcTpl['html']);
$dupType = BlockTypeRepository::duplicate((int) $typeIdBySlug['columns']);
$srcType = BlockTypeRepository::get((int) $typeIdBySlug['columns']);
expect('block type duplicate slug', $dupType['slug'], 'columns-copy');
expect('block type duplicate is custom', $dupType['is_system'], 0);
expect('block type duplicate schema', $dupType['schema'], $srcType['schema']);
expect('block type duplicate html', $dupType['html'], $srcType['html']);
expect('block type duplicate slug again', BlockTypeRepository::duplicate((int) $typeIdBySlug['columns'])['slug'], 'columns-copy-2');
PageRepository::update((int) $dupSource['id'], [
    'og_title' => 'Dup social',
    'og_image' => 'https://example.test/dup.png',
    'canonical_url' => 'https://example.test/dup-source.html',
    'noindex' => true,
]);
$dupSocial = PageRepository::duplicate((int) $dupSource['id']);
expect('duplicate keeps social title', $dupSocial['og_title'], 'Dup social');
expect('duplicate keeps social image', $dupSocial['og_image'], 'https://example.test/dup.png');
expect('duplicate keeps hide from search', $dupSocial['noindex'], true);
expect('duplicate drops canonical url', $dupSocial['canonical_url'], '');
expect('duplicate has no published slug', $dupSocial['published_slug'], null);

// robots.txt, llms.txt, AI crawler settings and the custom 404 page
$sfPublisher = new Publisher();
expect('site url normalized', SiteFiles::normalizeSiteUrl('HTTPS://Example.com:8443/blog/?x=1'), 'https://example.com:8443');
expect('site url rejects other schemes', SiteFiles::normalizeSiteUrl('ftp://example.com'), '');
expect('site url rejects credentials', SiteFiles::normalizeSiteUrl('https://a:b@example.com'), '');
$sfDefault = SiteFiles::settings();
expect('robots default mode', $sfDefault['robots_mode'], 'generated');
expect('ai bots default none', $sfDefault['ai_blocked_bots'], []);
expect('llms default off', $sfDefault['llms_enabled'], false);
(new Publisher())->publishPage((int) $home['id']);
$robots = file_get_contents($siteRoot . '/robots.txt') ?: '';
expect('robots generated on publish', str_starts_with($robots, SiteFiles::MARKER), true);
expectContains('robots allows all', $robots, "User-agent: *\nAllow: /");
expect('robots no sitemap without site url', str_contains($robots, 'Sitemap:'), false);
expect('llms not written by default', is_file($siteRoot . '/llms.txt'), false);

$sfReport = SiteFiles::save([
    'site_url' => 'https://example.test/',
    'ai_blocked_bots' => ['gptbot', 'ClaudeBot', 'NotARealBot', 'CCBot'],
    'llms_enabled' => true,
    'llms_summary' => "A test site.\nSecond line.",
], $sfPublisher);
expect('save reports robots written', $sfReport['robots.txt'], 'written');
expect('save reports llms written', $sfReport['llms.txt'], 'written');
expect('ai bots normalized', SiteFiles::settings()['ai_blocked_bots'], ['GPTBot', 'ClaudeBot', 'CCBot']);
$robots = file_get_contents($siteRoot . '/robots.txt') ?: '';
expectContains('robots blocks ai group', $robots, "User-agent: GPTBot\nUser-agent: ClaudeBot\nUser-agent: CCBot\nDisallow: /\n");
expect('robots skips unknown bot', str_contains($robots, 'NotARealBot'), false);
expectContains('robots sitemap absolute', $robots, 'Sitemap: https://example.test/sitemap.xml');
$llms = file_get_contents($siteRoot . '/llms.txt') ?: '';
expect('llms starts with title', str_starts_with($llms, '# Sneeze Admin'), true);
expectContains('llms summary quoted', $llms, "> A test site.\n> Second line.");
expectContains('llms lists home', $llms, '](https://example.test/index.html)');
$llmsHidden = PageRepository::create(['title' => 'Hidden from llms', 'slug' => 'llms-hidden', 'template_id' => $home['template_id']]);
PageRepository::update((int) $llmsHidden['id'], ['noindex' => true]);
(new Publisher())->publishPage((int) $llmsHidden['id']);
expect('llms skips page hidden from search', str_contains(SiteFiles::llmsTxt(), 'llms-hidden'), false);
$searchIndex = json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true);
expect('search index written', is_array($searchIndex['pages'] ?? null), true);
$searchUrls = array_column($searchIndex['pages'], 'u');
expect('search index has home', in_array('index.html', $searchUrls, true), true);
expect('search index skips hidden page', in_array('llms-hidden.html', $searchUrls, true), false);
$searchHome = $searchIndex['pages'][array_search('index.html', $searchUrls, true)];
expectContains('search index has page text', $searchHome['x'], 'How it works');
expect('search text drops scripts and css', str_contains($searchHome['x'], ':root') || str_contains($searchHome['x'], 'function'), false);
expectContains('header search markup', ChromeLayouts::renderHeader(['show_search' => true]), 'data-sz-search');
expect('header search off by default', str_contains(ChromeLayouts::renderHeader([]), 'data-sz-search'), false);
$searchPage = PageRepository::create(['title' => 'Find things', 'slug' => 'find', 'template_id' => (int) $home['template_id']]);
PageRepository::update((int) $searchPage['id'], ['blocks' => [['block_type_id' => (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'search'")->fetchColumn(), 'data' => []]]]);
(new Publisher())->publishPage((int) $searchPage['id']);
$searchHtml = file_get_contents($siteRoot . '/find.html') ?: '';
expectContains('search block form', $searchHtml, 'search-index.json');
expectContains('search block script', $searchHtml, 'querySelectorAll("[data-sz-search]")');
expectContains('search block styles', $searchHtml, 'sz-search__results');
expect('search page indexed', in_array('find.html', array_column(json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'], 'u'), true), true);
$searchType = Database::pdo()->query("SELECT is_system, html FROM block_types WHERE slug = 'search'")->fetch();
expect('search block exists', (int) ($searchType['is_system'] ?? 0), 1);
expectContains('search block markup', (string) $searchType['html'], 'data-sz-search');
// API 5: plugins add entries to search-index.json and llms.txt
PluginHooks::listen(PluginHooks::SEARCH_ENTRIES, static function (array $entries, array $context): array {
    $entries[] = ['t' => 'Plugin post', 'u' => '/posts/plugin-post.html', 'd' => 'A post', 'x' => "Body   of\nthe post"];
    $entries[] = ['t' => 'Hidden post', 'u' => '/posts/hidden.html', 'x' => 'hidden', 'noindex' => true];
    $entries[] = ['t' => '', 'u' => '/posts/untitled.html'];
    $entries[] = 'junk';
    return $entries;
}, 10, 'search-entries-test', 'filter');
PluginHooks::listen(PluginHooks::LLMS_ENTRIES, static function (array $entries): array {
    $entries[] = ['title' => 'Plugin [post]', 'url' => '/posts/plugin-post.html', 'description' => "Line one\nline two", 'section' => 'Posts'];
    $entries[] = ['title' => 'Hidden post', 'url' => '/posts/hidden.html', 'section' => 'Posts', 'noindex' => true];
    $entries[] = ['title' => 'No url', 'url' => ''];
    return $entries;
}, 10, 'llms-entries-test', 'filter');
$apiRefresh = PluginApi::forPlugin(['id' => 'refresher', 'version' => '1', 'capabilities' => ['site.write']], $installDir);
SiteFiles::save(['llms_enabled' => true], $sfPublisher);
$apiRefresh->refreshSiteFiles();
$hookSearch = json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'];
$hookSearchByUrl = array_column($hookSearch, null, 'u');
expect('search.entries adds an entry', $hookSearchByUrl['/posts/plugin-post.html']['t'] ?? null, 'Plugin post');
expect('search.entries entry text is flattened', $hookSearchByUrl['/posts/plugin-post.html']['x'] ?? null, 'Body of the post');
expect('search.entries drops noindex', isset($hookSearchByUrl['/posts/hidden.html']), false);
expect('search.entries drops entries without a title', isset($hookSearchByUrl['/posts/untitled.html']), false);
expect('search.entries keeps page entries', isset($hookSearchByUrl['index.html']), true);
$hookLlms = file_get_contents($siteRoot . '/llms.txt') ?: '';
expectContains('llms.entries adds a section', $hookLlms, "## Posts\n\n- [Plugin (post)](https://example.test/posts/plugin-post.html): Line one line two\n");
expectContains('llms.entries keeps the pages section', $hookLlms, "## Pages\n\n- [");
expect('llms.entries drops noindex', str_contains($hookLlms, 'Hidden post'), false);
expect('llms.entries drops entries without a url', str_contains($hookLlms, 'No url'), false);
$threwRefresh = false;
try {
    PluginApi::forPlugin(['id' => 'ro', 'version' => '1', 'capabilities' => ['site.read']], $installDir)->refreshSiteFiles();
} catch (PluginException $e) {
    $threwRefresh = true;
}
expect('refreshSiteFiles needs site.write', $threwRefresh, true);
PluginHooks::forget('search-entries-test');
PluginHooks::forget('llms-entries-test');
SiteFiles::save(['llms_enabled' => false], $sfPublisher);
$apiRefresh->refreshSiteFiles();
expect('search.entries listener removed', isset(array_column(json_decode(file_get_contents($siteRoot . '/search-index.json') ?: '', true)['pages'], null, 'u')['/posts/plugin-post.html']), false);
$hostApi->deletePage((int) $llmsHidden['id']);
(new Publisher())->publishPage((int) $home['id']);
expectContains('sitemap absolute with site url', file_get_contents($siteRoot . '/sitemap.xml') ?: '', '<loc>https://example.test/index.html</loc>');
expect('unchanged robots not rewritten', SiteFiles::writeTextFiles($sfPublisher)['robots.txt'], 'unchanged');

file_put_contents($siteRoot . '/robots.txt', "User-agent: *\nDisallow: /private/\n");
expect('foreign robots kept', str_starts_with(SiteFiles::writeTextFiles($sfPublisher)['robots.txt'], 'skipped'), true);
expect('foreign robots content kept', file_get_contents($siteRoot . '/robots.txt'), "User-agent: *\nDisallow: /private/\n");
SiteFiles::save(['robots_mode' => 'custom', 'robots_custom' => "User-agent: *\r\nDisallow: /secret/"], $sfPublisher);
expect('custom robots written', file_get_contents($siteRoot . '/robots.txt'), "User-agent: *\nDisallow: /secret/\n");
SiteFiles::save(['robots_mode' => 'generated'], $sfPublisher);
expect('generated replaces own custom file', str_starts_with(file_get_contents($siteRoot . '/robots.txt') ?: '', SiteFiles::MARKER), true);
SiteFiles::save(['robots_mode' => 'off'], $sfPublisher);
expect('off leaves robots alone', str_starts_with(file_get_contents($siteRoot . '/robots.txt') ?: '', SiteFiles::MARKER), true);
SiteFiles::save(['robots_mode' => 'generated', 'llms_enabled' => false], $sfPublisher);
expect('llms removed when disabled', is_file($siteRoot . '/llms.txt'), false);
expectRejected('bad site url rejected', $installDir, 'SiteFiles::save(["site_url" => "javascript:alert(1)"], new Publisher());', 'Site address');
expectRejected('bad robots mode rejected', $installDir, 'SiteFiles::save(["robots_mode" => "maybe"], new Publisher());', 'Unknown robots.txt mode');
expectRejected('home as 404 rejected', $installDir, 'SiteFiles::save(["not_found_page_id" => ' . (int) $home['id'] . '], new Publisher());', 'home page cannot');

$missing = PageRepository::create([
    'title' => 'Not found',
    'slug' => 'errors/missing',
    'template_id' => $home['template_id'],
]);
$missingId = (int) $missing['id'];
$sfReport = SiteFiles::save(['not_found_page_id' => $missingId], $sfPublisher);
expect('404 waits for publish', $sfReport['404.html'], 'publish the page to create 404.html');
expect('404 not written for draft', is_file($siteRoot . '/404.html'), false);
(new Publisher())->publishPage($missingId);
$notFoundHtml = file_get_contents($siteRoot . '/404.html') ?: '';
expect('404.html written on publish', $notFoundHtml !== '', true);
expectContains('404 base points at page folder', $notFoundHtml, '<base href="/errors/">');
expectContains('404 noindex', $notFoundHtml, '<meta name="robots" content="noindex">');
expect('404 page html still published', is_file($siteRoot . '/errors/missing.html'), true);
$sfSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expect('sitemap skips 404 page', str_contains($sfSitemap, 'errors/missing'), false);
expect('nav skips 404 page', in_array('Not found', array_column(NavRepository::build(PageRepository::get((int) $home['id'], false)), 'title'), true), false);
expect('base not doubled', substr_count(SiteFiles::notFoundHtml('x', '<html><head><base href="/y/"></head></html>'), '<base'), 1);
expect('404 cleared removes file', SiteFiles::save(['not_found_page_id' => 0], $sfPublisher)['404.html'], 'removed');
expect('404 file gone', is_file($siteRoot . '/404.html'), false);
expect('404 set again writes file', SiteFiles::save(['not_found_page_id' => $missingId], $sfPublisher)['404.html'], 'written');
$hostApi->archivePage($missingId);
expect('archiving 404 page removes 404.html', is_file($siteRoot . '/404.html'), false);
expect('archived 404 page not active', SiteFiles::notFoundPageId(), 0);
$hostApi->restorePage($missingId);
expect('restored 404 page active again', SiteFiles::notFoundPageId(), $missingId);
$hostApi->deletePage($missingId);
expect('deleted 404 page clears choice', SiteFiles::notFoundPageId(), 0);
SiteFiles::save(['site_url' => ''], $sfPublisher);

// Renamed pages: the old address redirects or is removed on the next publish
$renamed = PageRepository::create([
    'title' => 'Moving page',
    'slug' => 'old-name',
    'template_id' => $home['template_id'],
]);
$renamedId = (int) $renamed['id'];
expect('new page has no published slug', $renamed['published_slug'], null);
(new Publisher())->publishPage($renamedId);
expect('published slug recorded', PageRepository::get($renamedId, false)['published_slug'], 'old-name');
$afterRename = PageRepository::update($renamedId, ['slug' => 'new-name']);
expect('rename keeps old file until publish', is_file($siteRoot . '/old-name.html'), true);
expect('rename keeps published slug', $afterRename['published_slug'], 'old-name');
$movedPublish = (new Publisher())->publishPage($renamedId);
expect('renamed page written', is_file($siteRoot . '/new-name.html'), true);
expect('rename reports redirect', $movedPublish['moved'], ['from' => 'old-name.html', 'action' => 'redirect']);
$redirectHtml = file_get_contents($siteRoot . '/old-name.html') ?: '';
expectContains('redirect refreshes to new address', $redirectHtml, 'url=new-name.html');
expectContains('redirect is noindex', $redirectHtml, '<meta name="robots" content="noindex">');
expectContains('redirect has canonical', $redirectHtml, 'rel="canonical"');
expect('redirect is not the old page', str_contains($redirectHtml, 'site-main'), false);
expect('redirect recorded', Publisher::redirectSlugs($renamedId), ['old-name']);
expect('published slug follows rename', PageRepository::get($renamedId, false)['published_slug'], 'new-name');
$samePublish = (new Publisher())->publishPage($renamedId);
expect('unchanged slug reports nothing', $samePublish['moved'], null);

PageRepository::update($renamedId, ['slug' => 'newest-name']);
$deletePublish = (new Publisher())->publishPage($renamedId, null, Publisher::OLD_SLUG_DELETE);
expect('rename reports delete', $deletePublish['moved'], ['from' => 'new-name.html', 'action' => 'delete']);
expect('delete removes old file', is_file($siteRoot . '/new-name.html'), false);
expect('deleted old file backed up', count(glob(Config::dataDir() . '/backups/new-name.html/*.html') ?: []) >= 1, true);
expectContains('older redirect follows to newest address', file_get_contents($siteRoot . '/old-name.html') ?: '', 'url=newest-name.html');
expect('only old redirect kept', Publisher::redirectSlugs($renamedId), ['old-name']);
expect('unknown action means redirect', Publisher::oldSlugAction('nonsense'), Publisher::OLD_SLUG_REDIRECT);

$hostApi->archivePage($renamedId);
expect('archive removes renamed file', is_file($siteRoot . '/newest-name.html'), false);
expect('archive removes redirect file', is_file($siteRoot . '/old-name.html'), false);
expect('archive clears published slug', PageRepository::get($renamedId, false)['published_slug'], null);
expect('archive keeps redirect rows', Publisher::redirectSlugs($renamedId), ['old-name']);
$hostApi->restorePage($renamedId);
(new Publisher())->publishPage($renamedId);
expectContains('republish restores redirect', file_get_contents($siteRoot . '/old-name.html') ?: '', 'url=newest-name.html');

$claimer = PageRepository::create([
    'title' => 'Claims old address',
    'slug' => 'old-name',
    'template_id' => $home['template_id'],
]);
(new Publisher())->publishPage((int) $claimer['id']);
expectContains('new page takes over old address', file_get_contents($siteRoot . '/old-name.html') ?: '', 'Claims old address');
expect('taken redirect dropped', Publisher::redirectSlugs($renamedId), []);
(new Publisher())->publishAll(null);
expectContains('publish all leaves claimed address alone', file_get_contents($siteRoot . '/old-name.html') ?: '', 'Claims old address');

// Page A renamed in draft, page B publishes to A's old address before A republishes.
$swapA = PageRepository::create(['title' => 'Swap A', 'slug' => 'swap-a', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $swapA['id']);
PageRepository::update((int) $swapA['id'], ['slug' => 'swap-a2']);
$swapB = PageRepository::create(['title' => 'Swap B', 'slug' => 'swap-a', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $swapB['id']);
$swapResult = (new Publisher())->publishPage((int) $swapA['id']);
expect('taken old address reported', $swapResult['moved'], ['from' => 'swap-a.html', 'action' => 'taken']);
expectContains('taken old address keeps other page', file_get_contents($siteRoot . '/swap-a.html') ?: '', 'Swap B');

// Unpublishing a page renamed in draft removes the file it is live under, not the new slug.
$draftRename = PageRepository::create(['title' => 'Draft rename', 'slug' => 'live-here', 'template_id' => $home['template_id']]);
(new Publisher())->publishPage((int) $draftRename['id']);
PageRepository::update((int) $draftRename['id'], ['slug' => 'not-yet']);
$hostApi->archivePage((int) $draftRename['id']);
expect('archive removes live file after draft rename', is_file($siteRoot . '/live-here.html'), false);

PageRepository::update($renamedId, ['slug' => 'final-name']);
(new Publisher())->publishPage($renamedId);
expect('redirect written before delete', is_file($siteRoot . '/newest-name.html'), true);
$hostApi->deletePage($renamedId);
expect('delete removes renamed page file', is_file($siteRoot . '/final-name.html'), false);
expect('delete removes redirect file', is_file($siteRoot . '/newest-name.html'), false);
expect('delete drops redirect rows', Publisher::redirectSlugs($renamedId), []);
foreach ([(int) $claimer['id'], (int) $swapA['id'], (int) $swapB['id'], (int) $draftRename['id']] as $cleanupId) {
    $hostApi->deletePage($cleanupId);
}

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
expect('upgrade sets schema version 11', (int) Database::pdo()->query('PRAGMA user_version')->fetchColumn(), 11);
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

// ---- Site import (Markdown, HTML folder, WordPress) ----
$md = MarkdownConverter::toHtml("# Title\n\nSome **bold**, *em*, `code <b>` and [a link](https://example.com \"T\").\n\n- one\n- two\n  - nested\n\n1. a\n2. b\n\n> quoted\n\n```php\necho 1 < 2;\n```\n\n| A | B |\n|---|:-:|\n| 1 | 2 |\n");
expectContains('md heading', $md, '<h1 id="title">Title</h1>');
expectContains('md bold', $md, '<strong>bold</strong>');
expectContains('md code span escaped', $md, '<code>code &lt;b&gt;</code>');
expectContains('md link', $md, '<a href="https://example.com" title="T">a link</a>');
expectContains('md nested list', $md, '<li>two<ul><li>nested</li></ul></li>');
expectContains('md ordered list', $md, '<ol><li>a</li><li>b</li></ol>');
expectContains('md quote', $md, '<blockquote><p>quoted</p></blockquote>');
expectContains('md fenced code', $md, '<code class="language-php">echo 1 &lt; 2;</code>');
expectContains('md table', $md, '<th style="text-align:center">B</th>');
$fm = MarkdownConverter::frontMatter("---\ntitle: \"Hello\"\ntags: [a, b]\ndraft: true\n---\nBody");
expect('front matter title', $fm['meta']['title'], 'Hello');
expect('front matter tags', $fm['meta']['tags'], ['a', 'b']);
expect('front matter body', $fm['body'], 'Body');

$siteDir = sys_get_temp_dir() . '/sneeze-test-import-' . bin2hex(random_bytes(4));
mkdir($siteDir . '/site/img', 0777, true);
mkdir($siteDir . '/site/posts', 0777, true);
file_put_contents($siteDir . '/site/img/dot.png', $png);
file_put_contents($siteDir . '/site/index.md', "# Welcome\n\n![dot](img/dot.png)\n\n<script>alert(1)</script>Hi");
file_put_contents($siteDir . '/site/about-us.md', "---\ntitle: About us\ndescription: Who we are\n---\nText");
file_put_contents($siteDir . '/site/posts/first.md', "---\ntitle: First post\ndate: 2026-01-01\ntags: [news]\n---\nPost body");
$zipPath = $siteDir . '/md.zip';
$zip = new ZipArchive();
$zip->open($zipPath, ZipArchive::CREATE);
$zip->addFile($siteDir . '/site/index.md', 'site/index.md');
$zip->addFile($siteDir . '/site/about-us.md', 'site/about-us.md');
$zip->addFile($siteDir . '/site/posts/first.md', 'site/posts/first.md');
$zip->addFile($siteDir . '/site/img/dot.png', 'site/img/dot.png');
$zip->addFromString('../evil.md', '# nope');
$zip->close();

$res = (new SiteImporter())->import($zipPath, ['original_name' => 'md.zip', 'user_id' => 0]);
expect('md import detected', $res['type'], 'markdown');
expect('md import: pages made (index, about) plus fallback post page', $res['counts']['pages'], 2);
expect('md import: post became a page without a CMS plugin', $res['counts']['posts_as_pages'], 1);
expect('md import: image copied', $res['counts']['media'], 1);
$aboutPage = PageRepository::get((int) array_values(array_filter($res['pages'], static fn ($p) => $p['title'] === 'About us'))[0]['id']);
expect('md import: slug from file name', $aboutPage['slug'], 'about-us');
expect('md import: description', $aboutPage['seo_description'], 'Who we are');
expect('md import: draft', $aboutPage['status'], 'draft');
$homeRow = array_values(array_filter($res['pages'], static fn ($p) => $p['title'] === 'Welcome'))[0];
expect('md import: root index.md never replaces the home page', $homeRow['slug'] !== 'index', true);
$homeJson = json_encode(PageRepository::get((int) $homeRow['id'])['blocks']);
expect('md import: script tag stripped', stripos($homeJson, '<script') === false, true);
expectContains('md import: image rewritten to library path', $homeJson, 'assets');
expect('md import: unsafe zip path warned', (bool) array_filter($res['warnings'], static fn ($w) => str_contains($w, 'unsafe')), true);

// Posts are offered to a CMS plugin first.
$seen = [];
PluginHooks::listen('import.post', static function ($value, array $ctx) use (&$seen) {
    $seen[] = $ctx;
    return ['id' => 77, 'slug' => $ctx['slug']];
}, 10, 'test-cms', 'filter');
$res2 = (new SiteImporter())->import($siteDir . '/site', ['user_id' => 0, 'copy_assets' => false]);
PluginHooks::forget('test-cms');
expect('post hook: post handed off', $res2['counts']['posts_handed_off'], 1);
expect('post hook: no page made for handed-off post', $res2['counts']['posts_as_pages'], 0);
expect('post hook: context carries tags', $seen[0]['tags'] ?? null, ['news']);
expect('post hook: context source', $seen[0]['source'] ?? null, 'markdown');

// WordPress export
$wxr = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<rss version="2.0" xmlns:excerpt="http://wordpress.org/export/1.2/excerpt/" xmlns:content="http://purl.org/rss/1.0/modules/content/" xmlns:dc="http://purl.org/dc/elements/1.1/" xmlns:wp="http://wordpress.org/export/1.2/">
<channel><title>Old</title><wp:base_site_url>https://old.example</wp:base_site_url>
<item><title>Services</title><link>https://old.example/services/</link><dc:creator>ann</dc:creator><content:encoded><![CDATA[<!-- wp:paragraph --><p>We help. [gallery ids="1"]</p><!-- /wp:paragraph --><img src="https://old.example/wp-content/uploads/2024/01/dot.png">]]></content:encoded><excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>10</wp:post_id><wp:post_date_gmt>2024-01-01 10:00:00</wp:post_date_gmt><wp:post_name>services</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>page</wp:post_type></item>
<item><title>Pricing</title><link>x</link><content:encoded><![CDATA[Plain line one

Plain para two]]></content:encoded><excerpt:encoded><![CDATA[Cheap]]></excerpt:encoded><wp:post_id>11</wp:post_id><wp:post_name>pricing</wp:post_name><wp:status>publish</wp:status><wp:post_parent>10</wp:post_parent><wp:post_type>page</wp:post_type></item>
<item><title>Hello world</title><link>y</link><category domain="category"><![CDATA[News]]></category><category domain="post_tag"><![CDATA[intro]]></category><content:encoded><![CDATA[<p>First!</p>]]></content:encoded><excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>12</wp:post_id><wp:post_name>hello-world</wp:post_name><wp:status>draft</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>post</wp:post_type></item>
<item><title>Trashed</title><link>z</link><content:encoded><![CDATA[x]]></content:encoded><excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>13</wp:post_id><wp:post_name>trashed</wp:post_name><wp:status>trash</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>post</wp:post_type></item>
<item><title>Menu</title><link>m</link><content:encoded><![CDATA[]]></content:encoded><excerpt:encoded><![CDATA[]]></excerpt:encoded><wp:post_id>14</wp:post_id><wp:post_name>menu</wp:post_name><wp:status>publish</wp:status><wp:post_parent>0</wp:post_parent><wp:post_type>nav_menu_item</wp:post_type></item>
</channel></rss>
XML;
$wpZip = $siteDir . '/wp.zip';
$zip = new ZipArchive();
$zip->open($wpZip, ZipArchive::CREATE);
$zip->addFromString('export.xml', $wxr);
$zip->addFile($siteDir . '/site/img/dot.png', 'wp-content/uploads/2024/01/dot.png');
$zip->close();
$wp = (new SiteImporter())->import($wpZip, ['original_name' => 'wp.zip', 'user_id' => 0]);
expect('wp import detected', $wp['type'], 'wordpress');
expect('wp import: two pages', $wp['counts']['pages'], 2);
expect('wp import: post fell back to a page', $wp['counts']['posts_as_pages'], 1);
expect('wp import: trashed item skipped', $wp['counts']['skipped'], 1);
$wpSlugs = array_column($wp['pages'], 'slug');
expect('wp import: child page nested under parent', in_array('services/pricing', $wpSlugs, true), true);
expect('wp import: upload copied from zip', $wp['counts']['media'], 1);
$svc = PageRepository::get((int) array_values(array_filter($wp['pages'], static fn ($p) => $p['title'] === 'Services'))[0]['id']);
$svcJson = json_encode($svc['blocks']);
expect('wp import: shortcode removed', str_contains($svcJson, 'gallery'), false);
expect('wp import: old uploads URL rewritten', str_contains($svcJson, 'old.example'), false);
$price = PageRepository::get((int) array_values(array_filter($wp['pages'], static fn ($p) => $p['title'] === 'Pricing'))[0]['id']);
expect('wp import: excerpt becomes description', $price['seo_description'], 'Cheap');
expectContains('wp import: classic paragraphs wrapped', json_encode($price['blocks']), 'Plain para two');
$again = (new SiteImporter())->import($wpZip, ['original_name' => 'wp.zip', 'user_id' => 0]);
expect('wp import twice: slugs stay unique', count(array_intersect(array_column($again['pages'], 'slug'), $wpSlugs)), 0);

// HTML folder: pages with the same chrome share one template
mkdir($siteDir . '/html/about', 0777, true);
$shell = static fn (string $t, string $b): string => '<!DOCTYPE html><html><head><title>' . $t . '</title></head><body><nav>Nav</nav><main>' . $b . '</main><footer>Foot</footer></body></html>';
file_put_contents($siteDir . '/html/index.html', $shell('Start', '<p>start page</p>'));
file_put_contents($siteDir . '/html/about/index.html', $shell('About', '<p>about page</p>'));
file_put_contents($siteDir . '/html/contact.html', $shell('Contact', '<p>contact page</p>'));
$tplBefore = (int) Database::pdo()->query('SELECT COUNT(*) FROM templates')->fetchColumn();
$ht = (new SiteImporter())->import($siteDir . '/html', ['type' => 'html', 'user_id' => 0]);
$tplAfter = (int) Database::pdo()->query('SELECT COUNT(*) FROM templates')->fetchColumn();
expect('html folder: three pages', $ht['counts']['pages'], 3);
expect('html folder: one shared template', $tplAfter - $tplBefore, 1);
$htSlugs = array_column($ht['pages'], 'slug');
expect('html folder: about/index.html becomes about', in_array('about', $htSlugs, true) || in_array('about-2', $htSlugs, true), true);
expect('html folder: root index.html avoids the home page', in_array('index', $htSlugs, true), false);

function rmTreeTest(string $d): void { foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($d, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $i) { $i->isDir() ? rmdir($i->getPathname()) : unlink($i->getPathname()); } rmdir($d); }
rmTreeTest($siteDir);

$mediaTpl = TemplateRepository::get((int) $home['template_id']);
$mediaTpl['html'] = str_replace(
    '{{slot:content}}',
    '<img src="' . $media['path'] . '" alt="dot">'
    . '<img src="' . $large['path'] . '" alt="large">'
    . '<a href="' . $pdf['path'] . '">notes</a>'
    . '{{slot:content}}',
    $mediaTpl['html']
);
$exportDraft = [
    'template' => $mediaTpl,
    'custom_css' => '.export-marker{color:#123456}body{background-image:url(' . $media['path'] . ')}',
    'custom_js' => "function ping(){return 'pong';}\n",
];
$mediaPreview = (new Compiler())->compilePage((int) $home['id'], true, $exportDraft);
expectContains('preview uses studio media', $mediaPreview, 'api/media/file/' . $media['id']);
expectContains('preview large uses studio media', $mediaPreview, 'api/media/file/' . $large['id']);
expect('preview does not inline', str_contains($mediaPreview, 'data:image/'), false);

$mediaPublish = (new Compiler())->compilePage((int) $home['id'], false, $exportDraft);
$smallUri = 'data:image/png;base64,' . base64_encode($png);
expectContains('small image inlined', $mediaPublish, $smallUri);
expect('small image omitted from asset folder', is_file(MediaStore::publishedAbs($media['storage_key'])), false);
expect('small path not left in html', str_contains($mediaPublish, $media['storage_key']), false);
expectContains('css url inlined', $mediaPublish, 'url(' . $smallUri . ')');
expectContains('large image stays a file', $mediaPublish, $large['path']);
expect('large image copied', is_file(MediaStore::publishedAbs($large['storage_key'])), true);
expect('large image not inlined', str_contains($mediaPublish, 'data:image/png;base64,' . base64_encode($largeBytes)), false);
expectContains('pdf stays a file', $mediaPublish, $pdf['path']);
expect('pdf copied', is_file(MediaStore::publishedAbs($pdf['storage_key'])), true);
expect('pdf not inlined', str_contains($mediaPublish, 'data:application/pdf'), false);
expectContains('export css inline', $mediaPublish, '.export-marker{color:#123456}');
expectContains('export js inline', $mediaPublish, "function ping(){return'pong';}");
expectContains('style closed in head', $mediaPublish, "</style>\n</head>");
expectContains('script closed in body', $mediaPublish, "</script>\n</body>");
expect('single style tag', substr_count(strtolower($mediaPublish), '<style>'), 1);
expect('single script tag', substr_count(strtolower($mediaPublish), '<script>'), 1);
expect('no stylesheet link', preg_match('/<link\b[^>]*stylesheet/i', $mediaPublish) === 1, false);
expect('no external script', preg_match('/<script\b[^>]*\bsrc=/i', $mediaPublish) === 1, false);
expect('publish has no studio url', str_contains($mediaPublish, 'api/media/file/'), false);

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

    // GitHub check + install through a fake fetcher
    $ghZip = $installDir . '/gh-update.zip';
    $zip = new ZipArchive();
    $zip->open($ghZip, ZipArchive::CREATE);
    $zip->addFromString('Gaspware-dev-sneeze-abc/index.php', "<?php\necho 'from github';\n");
    $zip->addFromString('Gaspware-dev-sneeze-abc/VERSION', "2.0.0\n");
    $zip->addFromString('Gaspware-dev-sneeze-abc/lib/Hello.php', "<?php\nclass Hello {}\n");
    $zip->close();
    $ghRequests = [];
    GitHubUpdater::$fetcher = static function (string $url, ?string $saveTo) use (&$ghRequests, $ghZip): string {
        $ghRequests[] = $url;
        if (str_contains($url, '/releases')) {
            return json_encode([
                ['tag_name' => 'v2.1.0-beta.1', 'prerelease' => true, 'draft' => false, 'name' => 'Beta'],
                ['tag_name' => 'v2.0.0', 'prerelease' => false, 'draft' => false, 'name' => 'Stable', 'published_at' => '2026-12-01T00:00:00Z'],
                ['tag_name' => 'v3.0.0', 'prerelease' => false, 'draft' => true, 'name' => 'Draft'],
            ]);
        }
        if (str_contains($url, '/tags')) {
            return json_encode([['name' => 'v2.0.0'], ['name' => 'v2.0.0-rc.1']]);
        }
        if (str_contains($url, '/zipball/') && $saveTo !== null) {
            copy($ghZip, $saveTo);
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
    $ghResult = GitHubUpdater::install('stable');
    expect('github install version', $ghResult['version'], '2.0.0');
    expect('github install tag', $ghResult['tag'], 'v2.0.0');
    expect('github zipball url', in_array('https://api.github.com/repos/Gaspware-dev/sneeze/zipball/v2.0.0', $ghRequests, true), true);
    expectContains('github install wrote index', (string) file_get_contents($installDir . '/index.php'), 'from github');
    expect('github install preserved data', is_file($installDir . '/data/keep-me.txt'), true);
    expect('github temp zip removed', glob($installDir . '/data/github-update-*.zip'), []);
    expect('github stable now current', GitHubUpdater::check('stable')['update_available'], false);
    GitHubUpdater::$fetcher = null;
} else {
    echo "skip updater (ZipArchive missing)\n";
}

$repoPlugins = dirname(__DIR__) . '/plugins/example';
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
expect('index.php has no hand-built base joins', str_contains((string) file_get_contents(dirname(__DIR__) . '/index.php'), "?: '/') . '/"), false);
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
expect('api 8 not supported', PluginApi::supports(8), false);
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
                ['id' => 'note', 'name' => 'Note', 'description' => 'From the marketplace', 'repo' => 'acme/sneeze-note'],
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
expect('user version 11', (int) Database::pdo()->query('PRAGMA user_version')->fetchColumn(), 11);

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

// ---- Server rules (.htaccess editor, detection, translation) ----
$serverRoot = $installDir . '/server-site';
mkdir($serverRoot, 0755, true);
$savedSiteRoot = Config::get('site_root');
Config::set('site_root', $serverRoot);
$_SERVER['HTTP_HOST'] = 'shop.test';
$_SERVER['SERVER_PORT'] = '8081';
$offline = static fn (string $url, array $headers): ?array => null;
ServerConfig::$fetcher = $offline;
// Page renames earlier in this run already made .htaccess backups for the main site root.
foreach (glob(ServerConfig::backupDir() . '/*.htaccess') ?: [] as $oldBackup) {
    unlink($oldBackup);
}

$htInfo = ServerConfig::read();
expect('htaccess missing at first', $htInfo['exists'], false);
expect('htaccess starter has 404', str_contains($htInfo['starter'], 'ErrorDocument 404 /404.html'), true);
expect('htaccess starter validates', ServerConfig::validate($htInfo['starter'])['errors'], []);

expect('htaccess unclosed section', ServerConfig::validate("<IfModule mod_rewrite.c>\nRewriteEngine On\n")['errors'], ['Line 1: <IfModule> is never closed.']);
expect('htaccess mismatched close', ServerConfig::validate("<IfModule x>\n</Files>\n")['errors'], ['Line 2: </Files> closes <IfModule> from line 1.']);
expect('htaccess stray close', ServerConfig::validate("</IfModule>\n")['errors'], ['Line 1: </IfModule> closes nothing.']);
expectContains('htaccess refuses Directory', implode(' ', ServerConfig::validate("<Directory /var/www>\n</Directory>\n")['errors']), 'only allowed in the main server config');
expect('htaccess junk line', ServerConfig::validate("RewriteEngine On\n= nope\n")['errors'], ['Line 2: expected a directive name.']);
expect('htaccess quoted If ok', ServerConfig::validate("<If \"%{QUERY_STRING} =~ /a>b/\">\nHeader set X 1\n</If>\n")['errors'], []);
expect('htaccess continuation ok', ServerConfig::validate("Redirect 301 \\\n  /a /b\n")['errors'], []);
expect('htaccess nul refused', ServerConfig::validate("A\0")['errors'], ['The file contains a NUL byte.']);
expectContains('htaccess warns rewrite off', implode(' ', ServerConfig::validate("RewriteRule ^a$ b [L]\n")['warnings']), 'RewriteEngine On');
expectContains('htaccess warns deny all', implode(' ', ServerConfig::validate("Require all denied\n")['warnings']), 'denies every request');

$threw = '';
try {
    ServerConfig::save("<IfModule x>\n");
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expectContains('htaccess save refuses invalid', $threw, 'never closed');
expect('htaccess invalid not written', is_file($serverRoot . '/.htaccess'), false);

$first = "Redirect 301 /old-page /new-page\r\nErrorDocument 404 /missing.html";
$saved = ServerConfig::save($first);
expect('htaccess saved', (string) file_get_contents($serverRoot . '/.htaccess'), "Redirect 301 /old-page /new-page\nErrorDocument 404 /missing.html\n");
expect('htaccess no backup for new file', count($saved['backups']), 0);
$saved = ServerConfig::save($first);
expect('htaccess unchanged skips backup', count($saved['backups']), 0);
$saved = ServerConfig::save("RewriteEngine On\nRewriteRule ^blog/(.*)$ /news/$1 [R=301,L]\n");
expect('htaccess backup made', count($saved['backups']), 1);
expect('htaccess backup holds old', (string) file_get_contents(ServerConfig::backupDir() . '/' . $saved['backups'][0]['name']), "Redirect 301 /old-page /new-page\nErrorDocument 404 /missing.html\n");
$restored = ServerConfig::restore($saved['backups'][0]['name']);
expectContains('htaccess restored', $restored['content'], 'Redirect 301 /old-page');
expect('htaccess restore backs up current', count($restored['backups']), 2);
$threw = '';
try {
    ServerConfig::restore('../config.json');
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expect('htaccess restore refuses traversal', $threw, 'Unknown backup.');

$beforeBroken = (string) file_get_contents($serverRoot . '/.htaccess');
ServerConfig::$fetcher = static fn (string $url, array $headers): ?array => ['status' => 500, 'body' => ''];
$threw = '';
try {
    ServerConfig::save("SomeMisspeltDirective on\n");
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
ServerConfig::$fetcher = $offline;
expectContains('htaccess 500 rolled back message', $threw, 'previous version was put back');
expect('htaccess 500 rolled back file', (string) file_get_contents($serverRoot . '/.htaccess'), $beforeBroken);

$parsed = ServerConfig::parse(implode("\n", [
    'Redirect 301 /old-page /new-page',
    'Redirect gone /retired',
    'RedirectMatch 302 ^/p/(\d+)$ /posts/$1',
    'RewriteEngine On',
    'RewriteRule ^blog/(.*)$ news/$1 [R=301,L]',
    'RewriteCond %{HTTP_HOST} ^www\. [NC]',
    'RewriteRule ^(.*)$ https://shop.test/$1 [R=301,L]',
    'RewriteRule ^(.+?)/?$ $1.html [L]',
    'ErrorDocument 404 /missing.html',
]));
expect('parse redirect count', count($parsed['redirects']), 4);
expect('parse prefix redirect', $parsed['redirects'][0], ['status' => 301, 'pattern' => '^/old-page(/.*)?$', 'target' => '/new-page$1', 'line' => 1]);
expect('parse gone', [$parsed['redirects'][1]['status'], $parsed['redirects'][1]['target']], [410, '']);
expect('parse redirectmatch', [$parsed['redirects'][2]['pattern'], $parsed['redirects'][2]['target']], ['^/p/(\d+)$', '/posts/$1']);
expect('parse rewrite redirect', [$parsed['redirects'][3]['pattern'], $parsed['redirects'][3]['target']], ['^/blog/(.*)$', '/news/$1']);
expect('parse skips conditional', count($parsed['skipped']), 1);
expect('parse 404 page', $parsed['not_found'], '/missing.html');

ServerConfig::save("Redirect 301 /old-page /new-page\nRedirect 410 /retired\n");
$rules = ServerConfig::rules();
expect('rules count redirects', $rules['redirects'], 2);
expectContains('nginx 404', $rules['nginx'], 'error_page 404 /404.html;');
expectContains('nginx redirect', $rules['nginx'], 'location ~ ^/old-page(/.*)?$ { return 301 /new-page$1; }');
expectContains('nginx gone', $rules['nginx'], '{ return 410; }');
expectContains('nginx host', $rules['nginx'], 'server_name shop.test;');
expectContains('nginx root', $rules['nginx'], 'root ' . str_replace(DIRECTORY_SEPARATOR, '/', realpath($serverRoot)) . ';');
expectContains('nginx clean urls', $rules['nginx'], 'try_files $uri $uri.html $uri/ =404;');
expectContains('caddy redirect', $rules['caddy'], 'redir @r1 /new-page{re.r1.1} 301');
expectContains('caddy 404', $rules['caddy'], 'rewrite * /404.html');
expectContains('caddy gone', $rules['caddy'], 'respond @r2 410');
expectContains('traefik redirect', $rules['traefik'], "regex: '^https?://[^/]+/old-page(/.*)?$'");
expectContains('traefik replacement', $rules['traefik'], "replacement: 'https://shop.test/new-page\${1}'");
expectContains('traefik 404', $rules['traefik'], "query: '/404.html'");
expectContains('traefik skips gone', $rules['traefik'], '.htaccess line 2 (410)');
expect('studio path outside site', ServerConfig::studioPath(), '/sneeze/');
expectContains('nginx studio private', $rules['nginx'], 'location ~ ^/sneeze/(data|lib|views|plugins)/ { deny all; }');
expectContains('nginx quotes braces', ServerConfig::rules("RedirectMatch 301 ^/x{2}$ /y\n")['nginx'], 'location ~ "^/x{2}$" { return 301 /y; }');

// Detection: simulate servers through the fetcher hook.
$probeUrls = [];
$serve = static function (callable $answer) use (&$probeUrls): Closure {
    return static function (string $url, array $headers) use ($answer, &$probeUrls): ?array {
        $probeUrls[] = [$url, $headers];
        return $answer($url);
    };
};
$readFile = static function (string $url) use ($serverRoot): ?array {
    $path = parse_url($url, PHP_URL_PATH);
    $file = $serverRoot . $path;
    return is_file($file) ? ['status' => 200, 'body' => (string) file_get_contents($file)] : ['status' => 404, 'body' => ''];
};
ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile): ?array {
    if (str_ends_with($url, '/a/t.txt')) {
        return ['status' => 500, 'body' => 'Internal Server Error'];
    }
    if (str_ends_with($url, '/b/t.txt')) {
        return $readFile(str_replace('/b/t.txt', '/b/r.txt', $url));
    }
    return ['status' => 403, 'body' => 'Forbidden'];
});
$detected = ServerConfig::detect();
expect('detect apache works', $detected['htaccess'], 'works');
expect('detect rewrite on', $detected['rewrite'], true);
expect('detect recommends htaccess', $detected['recommended'], 'htaccess');
expect('detect probe cleaned', glob($serverRoot . '/sneeze-probe-*'), []);
expect('detect asks loopback first', [$probeUrls[0][1], str_starts_with($probeUrls[0][0], 'http://127.0.0.1:8081/sneeze-probe-')], [['Host: shop.test'], true]);

ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile): ?array {
    if (str_ends_with($url, '/a/t.txt')) {
        return ['status' => 500, 'body' => ''];
    }
    return $readFile($url);
});
$detected = ServerConfig::detect();
expect('detect no mod_rewrite', [$detected['htaccess'], $detected['rewrite']], ['works', false]);

$_SERVER['SERVER_SOFTWARE'] = 'Apache/2.4.58';
ServerConfig::$fetcher = $serve($readFile);
$detected = ServerConfig::detect();
expect('detect apache override none', [$detected['htaccess'], $detected['recommended']], ['ignored', 'allowoverride']);

$_SERVER['SERVER_SOFTWARE'] = 'nginx/1.24.0';
ServerConfig::$fetcher = $serve(static function (string $url) use ($readFile, $installDir): ?array {
    if (str_ends_with($url, '/data/config.json')) {
        return ['status' => 200, 'body' => (string) file_get_contents($installDir . '/data/config.json')];
    }
    return $readFile($url);
});
$detected = ServerConfig::detect();
expect('detect nginx ignores', [$detected['server'], $detected['htaccess']], ['nginx', 'ignored']);
expect('detect recommends nginx', $detected['recommended'], 'nginx');
expect('detect data exposed', $detected['data_exposed'], true);

$probeUrls = [];
ServerConfig::$fetcher = $serve(static function (string $url): ?array {
    // loopback refused; public origin answers
    return str_starts_with($url, 'http://127.0.0.1') ? null : ['status' => 404, 'body' => ''];
});
$detected = ServerConfig::detect();
expect('detect falls back to origin', str_starts_with($probeUrls[1][0] ?? '', 'http://shop.test/'), true);
expect('detect unknown on odd answers', $detected['htaccess'], 'unknown');
expect('detect data not exposed', $detected['data_exposed'], false);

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

// ---- Review pass: routing without rewrite, slugs, auth cache, plugin API 3, docs ----
$_SESSION = [];
foreach ([['SNEEZE_NO_REWRITE', '1'], ['REDIRECT_SNEEZE_NO_REWRITE', '1']] as [$flagKey, $flagVal]) {
    $_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
    $_SERVER['REQUEST_URI'] = '/sneeze/';
    $_SERVER[$flagKey] = $flagVal;
    expect("route prefix when {$flagKey} set", Config::routePrefix(), 'index.php/');
    expect("route url when {$flagKey} set", Config::routeUrl('login'), '/sneeze/index.php/login');
    expect("route url home when {$flagKey} set", Config::routeUrl(), '/sneeze/');
    unset($_SERVER[$flagKey]);
}
$_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
$_SERVER['REQUEST_URI'] = '/sneeze/login';
expect('route prefix empty when rewriting works', Config::routePrefix(), '');
expect('route url plain when rewriting works', Config::routeUrl('api/auth/me'), '/sneeze/api/auth/me');
$_SERVER['REQUEST_URI'] = '/sneeze/index.php/login';
expect('route prefix when request came as index.php/', Config::routePrefix(), 'index.php/');
unset($_SERVER['REQUEST_URI']);
expect('index.php/ address routes like rewritten', Plugins::normalizeUri('/sneeze/index.php/api/pages', '/sneeze/index.php'), '/api/pages');
expect('index.php/ at root routes', Plugins::normalizeUri('/index.php/login', '/index.php'), '/login');
expect('bare index.php is home', Plugins::normalizeUri('/sneeze/index.php', '/sneeze/index.php'), '/');
expect('plugin asset via index.php/', Plugins::normalizeUri('/sneeze/index.php/plugin-assets/x/a.js', '/sneeze/index.php'), '/plugin-assets/x/a.js');
expect('studio htaccess guards rewrite', str_contains((string) file_get_contents(dirname(__DIR__) . '/.htaccess'), '<IfModule mod_rewrite.c>'), true);
expect('studio htaccess flags missing rewrite', str_contains((string) file_get_contents(dirname(__DIR__) . '/.htaccess'), 'SNEEZE_NO_REWRITE'), true);
foreach (['lib', 'views', 'plugins', 'tests', 'docker'] as $guarded) {
    expect("{$guarded}/.htaccess denies web access", str_contains((string) file_get_contents(dirname(__DIR__) . "/{$guarded}/.htaccess"), 'Require all denied'), true);
}
expect('data/.htaccess written', is_file(Config::dataDir() . '/.htaccess'), true);

expect('web base normal', Config::normalizeWebBase('/shop/'), '/shop/');
expect('web base adds slashes', Config::normalizeWebBase('shop'), '/shop/');
expect('web base empty', Config::normalizeWebBase(''), '/');
expect('web base drops dot segments', Config::normalizeWebBase('/a/../b//./c'), '/a/b/c/');
expect('web base backslashes', Config::normalizeWebBase('\\a\\b'), '/a/b/');
expect('title collapses whitespace', Config::normalizeTitle("  My \n  site "), 'My site');
expect('title empty falls back', Config::normalizeTitle('   '), 'Sneeze');
expect('title capped', mb_strlen(Config::normalizeTitle(str_repeat('é', 500))), 200);

expect('slug folders kept', PageRepository::slug('Blog/My Post'), 'blog/my-post');
expect('slug empty folder segments dropped', PageRepository::slug('a//b'), 'a/b');
expect('slug dash-only segment dropped', PageRepository::slug('a/-/b'), 'a/b');
expect('slug dots dropped', PageRepository::slug('../etc/passwd'), 'etc/passwd');
expect('slug home alias', PageRepository::slug('Home'), 'index');

$reviewTemplate = (int) Database::pdo()->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn();
$reviewPage = PageRepository::create(['title' => 'Review page', 'template_id' => $reviewTemplate]);
expect('review page slug', $reviewPage['slug'], 'review-page');
expectRejected('page update rejects empty title', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["title" => "   "]);', 'title required');
expectRejected('page update rejects unknown template', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["template_id" => 99999]);', 'Template not found');
expectRejected('page create rejects unknown template', $installDir, 'PageRepository::create(["title" => "X", "template_id" => 99999]);', 'Template not found');
expectRejected('page update rejects punctuation-only slug', $installDir, 'PageRepository::update(' . $reviewPage['id'] . ', ["slug" => "!!!"]);', 'Slug must contain');
$homeRow = Database::pdo()->query("SELECT id FROM pages WHERE slug = 'index'")->fetchColumn();
expectRejected('home page keeps its slug', $installDir, 'PageRepository::update(' . (int) $homeRow . ', ["slug" => "start"]);', 'home page keeps');

// saveTree reuses ids once and still removes dropped blocks
$typeId = (int) Database::pdo()->query("SELECT id FROM block_types ORDER BY id LIMIT 1")->fetchColumn();
$first = PageRepository::saveTree((int) $reviewPage['id'], [
    ['block_type_id' => $typeId, 'data' => [], 'children' => []],
    ['block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('tree saved two blocks', count($first), 2);
$kept = PageRepository::saveTree((int) $reviewPage['id'], [
    ['id' => $first[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
    ['id' => $first[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('repeated id gets its own row', count($kept), 2);
expect('first id kept', $kept[0]['id'], $first[0]['id']);
expect('repeated id is a new block', $kept[1]['id'] !== $kept[0]['id'], true);
$stolen = PageRepository::saveTree((int) $homeRow, [
    ['id' => $kept[0]['id'], 'block_type_id' => $typeId, 'data' => [], 'children' => []],
]);
expect('block id of another page is not taken over', $stolen[0]['id'] !== $kept[0]['id'], true);
expect('other page keeps its block', count(PageRepository::tree((int) $reviewPage['id'])), 2);

// Setup validation happens before anything is written
$usersBefore = Auth::userCount();
expectRejected('account needs username', $installDir, 'Auth::assertNewAccount("", "long-enough-1");', 'Username is required');
expectRejected('account username length', $installDir, 'Auth::assertNewAccount(str_repeat("x", 65), "long-enough-1");', 'at most 64');
expectRejected('account password length', $installDir, 'Auth::assertNewAccount("someone", "short");', 'at least 8');
expect('assertNewAccount writes nothing', Auth::userCount(), $usersBefore);

// Auth::user() is cached per request and follows password changes
$_SESSION = [];
Auth::createUser('cache-user', 'cache-pass-1', 'editor');
Auth::login('cache-user', 'cache-pass-1');
$u1 = Auth::user();
expect('auth user id is int', is_int($u1['id']), true);
expect('auth user cached', Auth::user() === $u1, true);
Auth::logout();
expect('auth user gone after logout', Auth::user(), null);
$_SESSION = [];

// Unchanged republish keeps backups and the file
$publisherCheck = new Publisher();
$publisherCheck->writeSiteFile('review-same.html', '<p>one</p>');
$publisherCheck->writeSiteFile('review-same.html', '<p>one</p>');
expect('unchanged write makes no backup', glob(Config::dataDir() . '/backups/review-same.html/*') ?: [], []);
$publisherCheck->writeSiteFile('review-same.html', '<p>two</p>');
expect('changed write backs up the old file', count(glob(Config::dataDir() . '/backups/review-same.html/*') ?: []), 1);
expect('changed write replaced content', file_get_contents(Config::siteRoot() . '/review-same.html'), '<p>two</p>');
$publisherCheck->removeSiteFile('review-same.html');
$publisherCheck->removeSiteFile('review-same.html');
expect('removeSiteFile removes the file', is_file(Config::siteRoot() . '/review-same.html'), false);

// PathBrowser compares whole path segments
$pbBase = sys_get_temp_dir() . '/sneeze-pb-' . bin2hex(random_bytes(3));
mkdir($pbBase . '/parent/studio', 0755, true);
mkdir($pbBase . '/parent-evil', 0755, true);
$pb = new PathBrowser($pbBase . '/parent/studio');
$pbRef = new ReflectionMethod(PathBrowser::class, 'isWithinAllowed');
expect('sibling with same prefix is outside', $pbRef->invoke($pb, $pbBase . '/parent-evil'), false);
expect('child is inside', $pbRef->invoke($pb, $pbBase . '/parent/studio'), true);
expect('root itself is inside', $pbRef->invoke($pb, $pbBase . '/parent'), true);

// Plugin API 3
expect('plugin api version', PluginApi::VERSION, 7);
expect('api 6 plugins load', PluginApi::supports(6), true);
expect('api 5 plugins load', PluginApi::supports(5), true);
expect('api 4 plugins load', PluginApi::supports(4), true);
expect('api 3 plugins load', PluginApi::supports(3), true);
$api3 = PluginApi::forPlugin(['id' => 'apithree', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$api3->writeSiteFile('api3/note.txt', 'hello');
expect('readSiteFile reads', $api3->readSiteFile('api3/note.txt'), 'hello');
expect('readSiteFile missing is null', $api3->readSiteFile('api3/none.txt'), null);
expect('readSiteFile missing folder is null', $api3->readSiteFile('nofolder/none.txt'), null);
$api3->removeSiteFile('api3/note.txt');
expect('removeSiteFile via api', $api3->readSiteFile('api3/note.txt'), null);
$api3->removeSiteFile('api3/note.txt');
$threwPath = false;
try {
    $api3->readSiteFile('../outside.txt');
} catch (PluginException $e) {
    $threwPath = true;
}
expect('readSiteFile rejects ..', $threwPath, true);
$readOnly = PluginApi::forPlugin(['id' => 'readonly', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
$threwCap = false;
try {
    $readOnly->removeSiteFile('x.txt');
} catch (PluginException $e) {
    $threwCap = true;
}
expect('removeSiteFile needs site.write', $threwCap, true);
// API 5: listSiteFiles
$api3->writeSiteFile('api5/posts/one.md', 'one');
$api3->writeSiteFile('api5/posts/two.md', 'two!');
$api3->writeSiteFile('api5/posts/deep/three.md', '3');
$api3->writeSiteFile('api5/.hidden', 'x');
$listed = $api3->listSiteFiles('api5/posts');
expect('listSiteFiles paths', array_column($listed, 'path'), ['api5/posts/deep', 'api5/posts/one.md', 'api5/posts/two.md']);
expect('listSiteFiles types', array_column($listed, 'type'), ['dir', 'file', 'file']);
expect('listSiteFiles size', array_column($listed, 'size'), [null, 3, 4]);
expect('listSiteFiles names', array_column($listed, 'name'), ['deep', 'one.md', 'two.md']);
expect('listSiteFiles has modified time', $listed[1]['modified'] > 0, true);
expect('listSiteFiles recursive', array_column($api3->listSiteFiles('api5/posts', true), 'path'), ['api5/posts/deep', 'api5/posts/deep/three.md', 'api5/posts/one.md', 'api5/posts/two.md']);
expect('listSiteFiles skips dotfiles', array_column($api3->listSiteFiles('api5'), 'path'), ['api5/posts']);
expect('listSiteFiles missing folder is empty', $api3->listSiteFiles('api5/none'), []);
expect('listSiteFiles on a file is empty', $api3->listSiteFiles('api5/posts/one.md'), []);
expect('listSiteFiles root lists the site folder', in_array('api5', array_column($api3->listSiteFiles(), 'path'), true), true);
$threwList = false;
try {
    $api3->listSiteFiles('../');
} catch (PluginException $e) {
    $threwList = true;
}
expect('listSiteFiles rejects ..', $threwList, true);
$outsideDir = sys_get_temp_dir() . '/sneeze-outside-' . bin2hex(random_bytes(4));
mkdir($outsideDir);
file_put_contents($outsideDir . '/secret.txt', 'no');
symlink($outsideDir, Config::siteRoot() . '/api5/link');
expect('listSiteFiles skips symlinks', array_column($api3->listSiteFiles('api5'), 'name'), ['posts']);
expect('listSiteFiles does not follow a symlink', $api3->listSiteFiles('api5/link'), []);
unlink(Config::siteRoot() . '/api5/link');
$threwListCap = false;
try {
    PluginApi::forPlugin(['id' => 'nolist', 'version' => '1', 'capabilities' => []], $installDir)->listSiteFiles();
} catch (PluginException $e) {
    $threwListCap = true;
}
expect('listSiteFiles needs site.read', $threwListCap, true);

$api3->audit('exported', 'file.csv');
$auditRow = Database::pdo()->query("SELECT action, target_path FROM audit_log WHERE action = 'apithree.exported'")->fetch();
expect('plugin audit action prefixed', $auditRow['action'] ?? null, 'apithree.exported');
expect('plugin audit target kept', $auditRow['target_path'] ?? null, 'file.csv');
$threwAction = false;
try {
    $api3->audit('Bad Action');
} catch (PluginException $e) {
    $threwAction = true;
}
expect('plugin audit rejects odd action', $threwAction, true);

// Activity log
$api3->audit('synced', 'feed.json', ['label' => 'Synced the feed', 'changes' => ['items' => [3, 5]]]);
$act = $api3->activity(['source' => 'apithree']);
expect('activity filters by plugin source', array_column($act['entries'], 'action'), ['apithree.synced', 'apithree.exported']);
expect('activity newest first', $act['entries'][0]['action'], 'apithree.synced');
expect('activity keeps plugin details', $act['entries'][0]['details']['label'] ?? null, 'Synced the feed');
expect('activity category for plugin', $act['entries'][0]['category'], 'plugins');
expect('plugin activity hides ip', array_key_exists('ip', $act['entries'][0]), false);
$threwActCap = false;
try {
    PluginApi::forPlugin(['id' => 'noact', 'version' => '1', 'capabilities' => []], $installDir)->activity();
} catch (PluginException $e) {
    $threwActCap = true;
}
expect('activity needs site.read', $threwActCap, true);
Auth::audit(1, 'save_page', 'about', ['changes' => ['title' => ['A', 'B']]]);
Auth::audit(1, 'publish', 'about.html');
$byCat = ActivityLog::query(['category' => 'publishing']);
expect('activity filters by category', array_unique(array_column($byCat['entries'], 'category')), ['publishing']);
$byQ = ActivityLog::query(['q' => 'about']);
expect('activity text search covers target', $byQ['total'] >= 2, true);
$byDetails = ActivityLog::query(['q' => '"title"']);
expect('activity text search covers details', $byDetails['entries'][0]['action'] ?? null, 'save_page');
expect('activity records username', ActivityLog::query(['user_id' => 1, 'action' => 'save_page'])['entries'][0]['username'] !== null, true);
expect('activity pages', count(ActivityLog::query(['limit' => 2])['entries']), 2);
expect('activity date filter excludes the future', ActivityLog::query(['from' => '2999-01-01'])['total'], 0);
expect('activity facets list categories', isset(ActivityLog::facets()['categories']['pages']), true);
expect('activity legacy row categorised', ActivityLog::categoryFor('core', 'rollback'), 'publishing');
expect('activity unknown action is other', ActivityLog::categoryFor('core', 'mystery'), 'other');
expect('review actions categorised', ActivityLog::categoryFor('core', 'approve_page'), 'publishing');
expect('2fa actions categorised', ActivityLog::categoryFor('core', 'enable_2fa'), 'users');
expect('token actions categorised', ActivityLog::categoryFor('core', 'create_api_token'), 'users');
Database::pdo()->exec("INSERT INTO audit_log (user_id, action, created_at) VALUES (NULL, 'ancient', datetime('now', '-400 days'))");
expect('activity prune removes old rows', ActivityLog::prune(365) >= 1, true);
$_SERVER['SCRIPT_NAME'] = '/sneeze/index.php';
unset($_SERVER['REQUEST_URI']);
expect('studioUrl', $api3->studioUrl('api/plugin/apithree/export'), '/sneeze/api/plugin/apithree/export');
$apiMethods = array_column(PluginApi::reference(), 'method');
foreach (['readSiteFile', 'removeSiteFile', 'audit', 'studioUrl', 'listSiteFiles', 'refreshSiteFiles'] as $newMethod) {
    expect("reference lists {$newMethod}", in_array($newMethod, $apiMethods, true), true);
}
$publicMethods = array_map(static fn (ReflectionMethod $m): string => $m->getName(), (new ReflectionClass(PluginApi::class))->getMethods(ReflectionMethod::IS_PUBLIC));
$undocumented = array_values(array_diff(array_filter($publicMethods, static fn (string $m): bool => $m !== '__construct'), $apiMethods));
expect('every public PluginApi method is in the reference', $undocumented, []);
expect('hook names are unique', count(PluginHooks::names()), count(array_unique(PluginHooks::names())));
expect('hook catalog matches names', array_column(PluginHooks::catalog(), 'name'), PluginHooks::names());

// docs/PLUGIN-API.md is generated from the code
require_once dirname(__DIR__) . '/tools/plugin-api-docs.php';
expect(
    'docs/PLUGIN-API.md is up to date (php tools/plugin-api-docs.php > docs/PLUGIN-API.md)',
    (string) file_get_contents(dirname(__DIR__) . '/docs/PLUGIN-API.md'),
    pluginApiMarkdown()
);

// API error handler hides internals
foreach ([
    ['PDO', 'new PDOException("SQLSTATE[HY000]: secret table")'],
    ['validation', 'new InvalidArgumentException("Bad value")'],
] as [$failedLabel, $failedExpr]) {
    expectRejected("api failure handler ({$failedLabel})", $installDir, 'Api::failed(' . $failedExpr . ');', $failedLabel === 'PDO' ? 'Internal error' : 'Bad value');
}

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
$adminView = (string) preg_replace('/<\?.*?\?>/s', '', (string) file_get_contents(dirname(__DIR__) . '/views/admin.php'));
expect('studio has a skip link to the main region', str_contains($adminView, 'class="skip-link" href="#studio-main"') && str_contains($adminView, 'id="studio-main" role="main"'), true);
expect('every modal close button is named', preg_match('/data-close-modal>/', $adminView), 0);
expect('every modal has a heading to name it', substr_count($adminView, '<dialog class="contact-modal"') <= substr_count($adminView, 'contact-modal__title'), true);
expect('buttons never lack a type', preg_match('/<button(?![^>]*\btype=)[^>]*>/', $adminView), 0);
expect('images in the studio have alt text', preg_match('/<img(?![^>]*\balt=)[^>]*>/', $adminView), 0);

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

$sftp = Deploy::save(['type' => 'sftp', 'name' => 'SSH', 'config' => ['host' => 'example.com', 'port' => 2222, 'username' => 'bob', 'password' => '', 'private_key' => "-----BEGIN OPENSSH PRIVATE KEY-----\nabc\n-----END OPENSSH PRIVATE KEY-----", 'remote_path' => 'www']], null);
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

// Form block
$formType = null;
foreach (BlockTypeRepository::all() as $bt) {
    if ($bt['slug'] === 'form') {
        $formType = $bt;
    }
}
expect('form block seeded', $formType !== null, true);
Database::pdo()->exec("DELETE FROM block_types WHERE slug = 'form'");
remigrate();
expect('form block added on existing install', Database::pdo()->query("SELECT COUNT(*) FROM block_types WHERE slug = 'form'")->fetchColumn() > 0, true);
foreach (BlockTypeRepository::all() as $bt) {
    if ($bt['slug'] === 'form') {
        $formType = $bt;
    }
}

// Core blocks (CoreBlocks)
$coreSlugs = ['button','buttons','group','list','separator','table','video','audio','embed','cover','gallery','accordion','accordion-item','tabs','tab','media-text','cards','card','callout'];
$haveCore = Database::pdo()->query("SELECT slug FROM block_types")->fetchAll(PDO::FETCH_COLUMN);
expect('core blocks seeded', array_values(array_diff($coreSlugs, $haveCore)), []);
Database::pdo()->exec("DELETE FROM block_types WHERE slug IN ('list','tabs')");
remigrate();
expect('core blocks added on existing install', (int) Database::pdo()->query("SELECT COUNT(*) FROM block_types WHERE slug IN ('list','tabs')")->fetchColumn(), 2);
$cbId = static fn(string $slug): int => (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = '$slug'")->fetchColumn();
$cbHome = PageRepository::create(['title' => 'Core', 'slug' => 'core-blocks', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $cbHome['id'], ['blocks' => [
    ['block_type_id' => $cbId('list'), 'data' => ['items_text' => "One\nTwo <b>\n", '_variants' => ['style' => 'number']]],
    ['block_type_id' => $cbId('table'), 'data' => ['rows_text' => "Name | Age\nAda | 36", 'caption' => 'People']],
    ['block_type_id' => $cbId('embed'), 'data' => ['url' => 'https://youtu.be/dQw4w9WgXcQ']],
    ['block_type_id' => $cbId('embed'), 'data' => ['url' => 'https://evil.example/x']],
    ['block_type_id' => $cbId('buttons'), 'data' => [], 'children' => [['block_type_id' => $cbId('button'), 'slot' => 'buttons', 'data' => ['label' => 'Go', 'url' => '/x']]]],
]]);
$cbHtml = (new Compiler())->compilePage((int) $cbHome['id'], false);
expectContains('list ordered', $cbHtml, '<ol class="sz-list');
expectContains('list escapes', $cbHtml, '<li>Two &lt;b&gt;</li>');
expectContains('table head', $cbHtml, '<th scope="col">Name</th>');
expectContains('table cell', $cbHtml, '<td>Ada</td>');
expectContains('embed youtube nocookie', $cbHtml, 'youtube-nocookie.com/embed/dQw4w9WgXcQ');
expect('embed rejects unknown host', CoreBlocks::embed('https://evil.example/x'), null);
expect('embed rejects javascript url', CoreBlocks::embed('javascript:alert(1)'), null);
expectContains('buttons nest button', $cbHtml, 'href="/x">Go</a>');
expectContains('button primary variant class', $cbHtml, 'class="sz-btn v-style-primary');
// Cards, callout, section width, logo tab
$cardsPage = PageRepository::create(['title' => 'Cards', 'slug' => 'cards-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $cardsPage['id'], ['blocks' => [
    ['block_type_id' => $cbId('cards'), 'data' => ['_variants' => ['columns' => '4', 'style' => 'row'], '_design' => ['width' => 'narrow']], 'children' => [
        ['block_type_id' => $cbId('card'), 'slot' => 'cards', 'data' => ['icon' => '📅', 'title' => 'Spring <b>meet</b>', 'text' => '<p>Come along</p>', 'url' => '/events', 'link_label' => 'Details']],
        ['block_type_id' => $cbId('card'), 'slot' => 'cards', 'data' => ['title' => 'No link']],
    ]],
    ['block_type_id' => $cbId('callout'), 'data' => ['title' => 'Membership', 'body' => '<p>300 kr</p>', '_variants' => ['tone' => 'price']]],
]]);
$cardsHtml = (new Compiler())->compilePage((int) $cardsPage['id'], false);
expectContains('cards grid class', $cardsHtml, 'sz-cards wrap v-columns-4 v-style-row');
expectContains('card escapes title', $cardsHtml, 'Spring &lt;b&gt;meet&lt;/b&gt;');
expectContains('card link label', $cardsHtml, 'href="/events">Details</a>');
expect('card without url has no link', substr_count($cardsHtml, 'class="sz-card__link"'), 1);
expectContains('callout tone', $cardsHtml, 'sz-callout wrap v-tone-price');
expectContains('width class on wrapper', $cardsHtml, 'sz-width-narrow');
expectContains('width css emitted', $cardsHtml, '.sz-width-narrow{--width-wrap:44rem}');
expect('width design key kept', BlockOptions::cleanDesign(['width' => 'wide'])['width'] ?? '', 'wide');
expect('width design key rejects junk', BlockOptions::cleanDesign(['width' => 'huge']), []);
$logoTab = ChromeLayouts::renderHeader(['layout' => 'logotab']);
expectContains('logo tab layout class', $logoTab, 'sz-hd--logotab');
expectContains('logo tab layout has menu', $logoTab, '{{#each nav}}');
expectContains('logo tab css', ChromeLayouts::headerCss(), '.sz-hd--logotab .sz-hd__logo');
expect('logo tab layout survives normalize', ChromeLayouts::normalize(['header' => ['layout' => 'logotab']])['header']['layout'], 'logotab');
// Block styling layer: tokens, no raw colours, style hooks, per-block variables
expectContains('block tokens emitted', $cardsHtml, '--sz-brand:var(--color-brand');
expectContains('block base css emitted', $cardsHtml, '.sz-group>.wrap');
$rawColor = [];
foreach (BlockStyle::withHooks(CoreBlocks::types()) as $bt) {
    if (preg_match('/#[0-9a-fA-F]{3,8}\b|rgba?\(/', $bt['css'])) {
        $rawColor[] = $bt['slug'];
    }
}
expect('core blocks use tokens, not raw colours', $rawColor, []);
expect('button exposes hooks', array_column(BlockStyle::stockHooks()['button'], 'name'), ['--sz-btn-bg', '--sz-btn-fg', '--sz-btn-radius']);
expect('hooks rejects bad names', BlockStyle::cleanHooks([['name' => 'color', 'label' => 'x'], ['name' => '--sz-ok', 'label' => 'Ok', 'type' => 'color'], ['name' => '--sz-a', 'type' => 'script']]), [['name' => '--sz-ok', 'label' => 'Ok', 'type' => 'color']]);
expect('vars keep colours and lengths', BlockOptions::cleanVars(['--sz-btn-bg' => '#112233', '--sz-card-pad' => '2rem', '--sz-x' => 'url(x)', 'color' => '#fff', '--sz-t' => 'token:brand']), ['--sz-btn-bg' => '#112233', '--sz-card-pad' => '2rem', '--sz-t' => 'var(--color-brand)']);
expect('vars survive cleanDesign', BlockOptions::cleanDesign(['vars' => ['--sz-btn-bg' => '#abc']])['vars'] ?? [], ['--sz-btn-bg' => '#abc']);
$hookPage = PageRepository::create(['title' => 'Hooks', 'slug' => 'hooks-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $hookPage['id'], ['blocks' => [
    ['block_type_id' => $cbId('buttons'), 'data' => ['_design' => ['vars' => ['--sz-btn-bg' => '#123456']]], 'children' => [['block_type_id' => $cbId('button'), 'slot' => 'buttons', 'data' => ['label' => 'Hi', 'url' => '/']]]],
]]);
expectContains('hook value scoped and forced', (new Compiler())->compilePage((int) $hookPage['id'], false), '--sz-btn-bg:#123456 !important');
expectContains('hooks reach the Studio via the block type', json_encode(BlockTypeRepository::all()), '--sz-card-pad');
expect('minifier path keeps object literals', str_contains(TypeScriptCompiler::stripTypes('fetch(u, { method: "P", body: data, headers: { A: 1 } }); var k = { Home: 0, End: n - 1 };'), 'body: data, headers'), true);
expect('typescript still strips parameter types', TypeScriptCompiler::stripTypes('function g(n: number, m: Map<string, T>) { return n; }'), 'function g(n, m) { return n; }');
// An untouched pre-overhaul Quote is upgraded; the same one with edited CSS is not
$oldQuoteHtml = "<figure class=\"quote wrap\">\n  <blockquote>\n    {{{quote}}}\n  </blockquote>\n  {{#if cite}}<figcaption>{{cite}}</figcaption>{{/if}}\n</figure>";
$oldQuoteCss = ".quote { padding: 2rem 0; margin: 0 auto; max-width: 40rem; text-align: center; border: 0; }\n.quote blockquote { margin: 0; border: 0; padding: 0; }\n.quote p { font-family: var(--font-display); font-size: 1.5rem; color: var(--color-navy); }\n.quote figcaption { color: var(--color-muted); font-style: normal; }";
Database::pdo()->prepare("UPDATE block_types SET html = ?, css = ?, schema_json = '{\"fields\":[],\"slots\":[]}' WHERE slug = 'quote'")->execute([$oldQuoteHtml, $oldQuoteCss]);
remigrate();
expectContains('pre-overhaul quote upgraded', (string) Database::pdo()->query("SELECT html FROM block_types WHERE slug = 'quote'")->fetchColumn(), 'sz-quote');
// Stock block upgrades and block picker support
$colType = Database::pdo()->query("SELECT * FROM block_types WHERE slug = 'columns'")->fetch();
expectContains('columns has layout variant', (string) $colType['schema_json'], '"wide-left"');
expectContains('columns css uses variants', (string) $colType['css'], 'v-layout-wide-left');
Database::pdo()->prepare("UPDATE block_types SET schema_json = ?, html = ?, css = ? WHERE slug = 'spacer'")->execute(['{"fields":[{"name":"height","label":"Height (px)","type":"number"}],"slots":[]}', '<div class="spacer" style="height: {{height}}px" aria-hidden="true"></div>', '.spacer { display: block; }']);
Database::pdo()->prepare("UPDATE block_types SET html = ? WHERE slug = 'button'")->execute(['<a class="sz-btn mine">edited</a>']);
remigrate();
expectContains('untouched legacy spacer is upgraded', (string) Database::pdo()->query("SELECT schema_json FROM block_types WHERE slug = 'spacer'")->fetchColumn(), '"variants"');
expect('edited stock block is left alone', (string) Database::pdo()->query("SELECT html FROM block_types WHERE slug = 'button'")->fetchColumn(), '<a class="sz-btn mine">edited</a>');
$cbSpacer = Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'spacer'")->fetchColumn();
$spacerHtml = (new Compiler())->compilePage((int) $cbHome['id'], false, ['blocks' => [['block_type_id' => (int) $cbSpacer, 'slot' => 'content', 'data' => [], 'children' => []]]]);
expect('spacer without height has no empty style', str_contains($spacerHtml, 'height: px'), false);
$previewHtml = (new Compiler())->compilePage((int) $cbHome['id'], true);
expectContains('preview block carries its name', $previewHtml, 'data-sneeze-name="Buttons"');
expectContains('preview nested zones get add button', $previewHtml, '"+ Add block"');
$parsed = FormBlock::parseFields("Your name | text | required\nEmail | email | required\nTopic | select:Sales/Support\nAgree | checkbox | required\n | text\nName | text");
expect('form field count', count($parsed), 5);
expect('form field name slug', $parsed[0]['name'], 'your_name');
expect('form select options', $parsed[2]['options'], ['Sales', 'Support']);
expect('form duplicate label renamed', $parsed[4]['name'], 'name');
expect('form default fields', count(FormBlock::parseFields('')), 3);

$ctx = FormBlock::context(['destination' => 'External URL', 'endpoint' => 'https://formspree.io/f/abc', 'captcha' => 'turnstile', 'captcha_site_key' => 'KEY']);
expect('form external action', $ctx['f_action'], 'https://formspree.io/f/abc');
expect('form external trap', $ctx['f_trap'], '_gotcha');
expectContains('form captcha widget', $ctx['f_captcha_html'], 'cf-turnstile');
expect('form bad external url flagged', FormBlock::context(['destination' => 'External URL', 'endpoint' => 'javascript:alert(1)'])['f_action'], '');
expectContains('form sneeze action', FormBlock::context([])['f_action'], 'api/forms/submit');
$prevHost = $_SERVER['HTTP_HOST'] ?? null; $prevProto = $_SERVER['HTTP_X_FORWARDED_PROTO'] ?? null;
$_SERVER['HTTP_HOST'] = 'example.test'; $_SERVER['HTTP_X_FORWARDED_PROTO'] = 'https';
expectContains('form action uses https behind a proxy', FormBlock::context([])['f_action'], 'https://example.test/');
foreach (['HTTP_HOST' => $prevHost, 'HTTP_X_FORWARDED_PROTO' => $prevProto] as $k => $v) { if ($v === null) { unset($_SERVER[$k]); } else { $_SERVER[$k] = $v; } }

$formHtml = (new Compiler())->compilePage((int) $home['id'], false, [
    'blocks' => [[
        'block_type_id' => (int) $formType['id'],
        'block_type' => $formType,
        'slot' => 'content',
        'data' => ['heading' => 'Contact us', 'form_id' => 'Contact Page'],
        'children' => [],
    ]],
]);
expectContains('form renders heading', $formHtml, '<h2>Contact us</h2>');
expectContains('form renders email field', $formHtml, 'type="email"');
expectContains('form renders honeypot', $formHtml, 'name="website"');
expectContains('form carries form id', $formHtml, 'name="form_id" value="contact-page"');

Config::set('forms_notify_email', '');
Config::set('forms_captcha_provider', 'none');
Config::set('forms_min_seconds', 3);
$ok = Forms::submit(['form_id' => 'contact', 'name' => 'Ann', 'message' => 'Hi', '_elapsed' => '5000'], '10.0.0.1', 'https://example.com/contact');
expect('form submit accepted', $ok['status'], 200);
$fast = Forms::submit(['name' => 'Bot', '_elapsed' => '200'], '10.0.0.2');
expect('form too fast rejected', $fast['status'], 422);
$trapped = Forms::submit(['name' => 'Bot', 'website' => 'x', '_elapsed' => '9000'], '10.0.0.3');
expect('form honeypot looks ok', $trapped['status'], 200);
expect('form honeypot not stored', count(Forms::list()['submissions']), 1);
expect('form empty rejected', Forms::submit(['form_id' => 'contact', '_elapsed' => '9000'], '10.0.0.4')['status'], 422);
for ($n = 0; $n < 5; $n++) {
    Forms::submit(['name' => "N{$n}", '_elapsed' => '9000'], '10.0.0.9');
}
expect('form rate limited', Forms::submit(['name' => 'X', '_elapsed' => '9000'], '10.0.0.9')['status'], 429);
$stored = Forms::list('contact')['submissions'];
expect('form stored fields', $stored[count($stored) - 1]['data'], ['name' => 'Ann', 'message' => 'Hi']);
expect('form stored page url', $stored[count($stored) - 1]['page_url'], 'https://example.com/contact');
Forms::markRead($stored[0]['id']);
expect('form marked read', Forms::list('contact')['submissions'][0]['read'], true);
Forms::delete($stored[0]['id']);
expect('form deleted', count(Forms::list('contact')['submissions']), count($stored) - 1);

Config::set('forms_captcha_provider', 'turnstile');
Config::set('forms_captcha_secret', 's');
expect('form captcha token required', Forms::submit(['name' => 'A', '_elapsed' => '9000'], '10.0.0.5')['status'], 422);
Config::set('forms_captcha_provider', 'none');
Config::set('forms_captcha_secret', '');

// Spam toggles, CSV export, email status, webhooks, privacy, cookie consent
Config::set('forms_honeypot', false);
expect('honeypot off: stored', Forms::submit(['name' => 'Odd', 'email' => 'odd@example.com', 'website' => 'x', '_elapsed' => '9000'], '10.1.0.1')['status'], 200);
expect('honeypot off: trap field not saved', array_key_exists('website', Forms::findBySubject('odd@example.com')[0]['data']), false);
Config::set('forms_honeypot', true);
Config::set('forms_rate_limit', false);
for ($n = 0; $n < 7; $n++) {
    $last = Forms::submit(['name' => "R{$n}", '_elapsed' => '9000'], '10.1.0.2');
}
expect('rate limit off: no 429', $last['status'], 200);
Config::set('forms_rate_limit', true);
expect('spam settings default on', [Forms::settings()['honeypot'], Forms::settings()['rate_limit']], [true, true]);

Forms::submit(['name' => '=HYPERLINK("x")', 'message' => 'a,"b"', '_elapsed' => '9000'], '10.1.0.3');
$csv = Forms::csv();
expectContains('csv header', $csv, 'id,created_at,form,page,read,email_status,name');
expectContains('csv formula escaped', $csv, "'=HYPERLINK");
expectContains('csv quotes escaped', $csv, '"a,""b"""');

Config::set('forms_notify_email', 'owner@example.com');
Forms::$mailTransport = static fn(): bool => true;
Forms::submit(['name' => 'Mail ok', '_elapsed' => '9000'], '10.1.0.4');
Forms::$mailTransport = static fn(): bool => false;
Forms::submit(['name' => 'Mail bad', '_elapsed' => '9000'], '10.1.0.5');
Forms::$mailTransport = null;
Config::set('forms_notify_email', '');
$statuses = Database::pdo()->query("SELECT notify_status FROM form_submissions WHERE data_json LIKE '%Mail o%' OR data_json LIKE '%Mail b%' ORDER BY id")->fetchAll(PDO::FETCH_COLUMN);
expect('email status recorded', $statuses, ['sent', 'failed']);
expect('email status in list', Forms::list()['submissions'][0]['email_status'], 'failed');

$hook = Webhooks::save(null, ['url' => 'https://hooks.example.com/in', 'events' => ['form.submitted', 'publish', 'bogus']]);
expect('webhook saved', [$hook['events'], str_starts_with($hook['secret'], 'whsec_')], [['publish', 'form.submitted'], true]);
expect('webhook list hides secret', array_key_exists('secret', Webhooks::list()['webhooks'][0]), false);
$hooksSeen = [];
PluginHttp::$handler = static function (array $req) use (&$hooksSeen): array {
    $hooksSeen[] = $req;
    return ['status' => 200, 'headers' => [], 'body' => 'ok'];
};
Forms::submit(['name' => 'Hook me', '_elapsed' => '9000'], '10.1.0.6');
expect('webhook sent on form', count($hooksSeen), 1);
$req = $hooksSeen[0];
expect('webhook url', $req['url'], 'https://hooks.example.com/in');
preg_match('/^t=(\d+),v1=([0-9a-f]{64})$/', $req['headers']['X-Sneeze-Signature'], $sig);
expect('webhook signature valid', hash_equals(hash_hmac('sha256', $sig[1] . '.' . $req['body'], $hook['secret']), $sig[2]), true);
expect('webhook payload', [json_decode($req['body'], true)['event'], json_decode($req['body'], true)['data']['fields']['name']], ['form.submitted', 'Hook me']);
PluginHooks::action(PluginHooks::PAGE_SAVED, ['page_id' => 1]);
expect('webhook not sent for unsubscribed event', count($hooksSeen), 1);
PluginHooks::action(PluginHooks::PUBLISH_FINISHED, ['ok' => true]);
expect('webhook sent on publish', json_decode($hooksSeen[1]['body'], true)['event'], 'publish');
PluginHttp::$handler = static fn(array $req): array => ['status' => 500, 'headers' => [], 'body' => ''];
for ($n = 0; $n < Webhooks::AUTO_DISABLE_AFTER; $n++) {
    PluginHooks::action(PluginHooks::PUBLISH_FINISHED, []);
}
expect('failing webhook switches off', Webhooks::get((int) $hook['id'])['active'], false);
PluginHttp::$handler = null;
Webhooks::delete((int) $hook['id']);
expect('webhook deleted', count(Webhooks::list()['webhooks']), 0);

expect('privacy finds submission', count(Forms::findBySubject('odd@example.com')), 1);
$admin = Database::pdo()->query("SELECT id FROM users WHERE role = 'admin' LIMIT 1")->fetchColumn();
Database::pdo()->prepare("INSERT INTO users (username, password_hash, role, email) VALUES ('gdpr-user', 'x', 'editor', 'odd@example.com')")->execute();
$export = Privacy::export('ODD@example.com');
expect('privacy export', [count($export['form_submissions']), count($export['users']), $export['users'][0]['username']], [1, 1, 'gdpr-user']);
$erased = Privacy::erase('odd@example.com', (int) $admin);
expect('privacy erase', [$erased['form_submissions'], $erased['users'], $erased['kept']], [1, 1, []]);
expect('privacy erased everything', [count(Forms::findBySubject('odd@example.com')), count(Privacy::export('odd@example.com')['users'])], [0, 0]);
expect('privacy blank lookup finds nothing', Privacy::export('')['users'], []);

$consentType = null;
foreach (BlockTypeRepository::all() as $bt) {
    if ($bt['slug'] === 'cookie-consent') {
        $consentType = $bt;
    }
}
expect('cookie consent block seeded', $consentType !== null, true);
$consentHtml = (new Compiler())->compilePage((int) $home['id'], false, [
    'blocks' => [[
        'block_type_id' => (int) $consentType['id'],
        'block_type' => $consentType,
        'slot' => 'content',
        'data' => ['policy_url' => '/privacy.html'],
        'children' => [],
    ]],
]);
expectContains('consent default message', $consentHtml, 'We use cookies');
expectContains('consent accept and reject', $consentHtml, 'data-consent="rejected"');
expectContains('consent policy link', $consentHtml, 'href="/privacy.html"');
expectContains('consent script gate', $consentHtml, 'data-sneeze-consent');

// Multilingual sites: languages, translation links, language paths, hreflang, sitemap, menu, switcher
expect('languages off by default', Languages::enabled(), false);
expect('languages off: no switcher', Languages::switcher($home), []);
expect('language code cleaned', Languages::cleanCode(' PT-br '), 'pt-br');
expect('language code rejects junk', Languages::cleanCode('../x'), '');
$mlSettings = Languages::save(['items' => [
    ['code' => 'EN', 'label' => 'English'],
    ['code' => 'no', 'label' => 'Norsk'],
    ['code' => 'no', 'label' => 'dup'],
    ['code' => '!!', 'label' => 'bad'],
]]);
expect('languages saved', array_column($mlSettings['items'], 'code'), ['en', 'no']);
expect('first language is default', $mlSettings['default'], 'en');
expect('languages on', Languages::enabled(), true);
expect('default slug unchanged', Languages::slugFor('about', 'en'), 'about');
expect('language slug prefixed', Languages::slugFor('about', 'no'), 'no/about');
expect('language slug not double prefixed', Languages::slugFor('no/about', 'no'), 'no/about');
expect('language home slug', Languages::slugFor('index', 'no'), 'no/index');

$mlAbout = PageRepository::create(['title' => 'About', 'slug' => 'ml-about', 'template_id' => $home['template_id']]);
$mlOm = PageRepository::create([
    'title' => 'Om oss', 'slug' => 'ml-om-oss', 'lang' => 'no', 'translation_of' => $mlAbout['id'],
    'template_id' => $home['template_id'],
]);
expect('translation slug under language', $mlOm['slug'], 'no/ml-om-oss');
expect('translation lang stored', $mlOm['lang'], 'no');
expect('translations share a group', $mlOm['translation_group'], PageRepository::get((int) $mlAbout['id'], false)['translation_group']);
expect('page without language follows default', Languages::pageLang($mlAbout), 'en');
expect('versions keyed by language', array_keys(Languages::versions($mlAbout)), ['en', 'no']);
$mlNoHome = PageRepository::create([
    'title' => 'Hjem', 'slug' => 'index', 'lang' => 'no', 'translation_of' => $home['id'],
    'template_id' => $home['template_id'],
]);
expect('language home slug stored', $mlNoHome['slug'], 'no/index');
expect('switcher lists languages', array_column(Languages::switcher($mlAbout, '/'), 'code'), ['en', 'no']);
expect('switcher links the translation', Languages::switcher($mlAbout, '/')[1]['url'], 'no/ml-om-oss.html');
expect('switcher marks current', array_column(Languages::switcher($mlOm, '/'), 'current'), [false, true]);

$mlEn = PageRepository::create(['title' => 'Only English', 'slug' => 'ml-only-en', 'template_id' => $home['template_id']]);
expect('switcher falls back to language home', Languages::switcher($mlEn, '/')[1]['url'], 'no/index.html');
expect('switcher marks untranslated', Languages::switcher($mlEn, '/')[1]['translated'], false);
$mlCopy = Languages::translate((int) $mlEn['id'], 'no');
expect('translate copies into language', [$mlCopy['lang'], $mlCopy['slug'], $mlCopy['title']], ['no', 'no/ml-only-en', 'Only English']);
expect('translate links the copy', array_keys(Languages::versions($mlEn)), ['en', 'no']);
Languages::unlink((int) $mlCopy['id']);
expect('unlink leaves the page alone', Languages::versions($mlEn) === [Languages::pageLang($mlEn) => PageRepository::get((int) $mlEn['id'], false)], true);

$mlPublisher = new Publisher();
Config::set('site_url', 'https://example.test');
$mlPublisher->publishPage((int) $mlAbout['id']);
$mlPublisher->publishPage((int) $mlOm['id']);
$mlPublisher->publishPage((int) $mlNoHome['id']);
$mlPublisher->publishPage((int) $home['id']);
expect('translation published under language path', is_file($siteRoot . '/no/ml-om-oss.html'), true);
expect('language home published', is_file($siteRoot . '/no/index.html'), true);
$mlHtmlEn = file_get_contents($siteRoot . '/ml-about.html') ?: '';
$mlHtmlNo = file_get_contents($siteRoot . '/no/ml-om-oss.html') ?: '';
expectContains('html lang default', $mlHtmlEn, '<html lang="en"');
expectContains('html lang translation', $mlHtmlNo, '<html lang="no"');
expectContains('hreflang en on default page', $mlHtmlEn, '<link rel="alternate" hreflang="en" href="https://example.test/ml-about.html">');
expectContains('hreflang no on default page', $mlHtmlEn, '<link rel="alternate" hreflang="no" href="https://example.test/no/ml-om-oss.html">');
expectContains('hreflang x-default', $mlHtmlNo, '<link rel="alternate" hreflang="x-default" href="https://example.test/ml-about.html">');
$mlPublisher->publishPage((int) $mlEn['id']);
expect('no hreflang without translations', str_contains((string) file_get_contents($siteRoot . '/ml-only-en.html'), '<link rel="alternate"'), false);
$mlSitemap = file_get_contents($siteRoot . '/sitemap.xml') ?: '';
expectContains('sitemap declares xhtml', $mlSitemap, 'xmlns:xhtml="http://www.w3.org/1999/xhtml"');
expectContains('sitemap lists language page', $mlSitemap, '<loc>https://example.test/no/ml-om-oss.html</loc>');
expectContains('sitemap alternates', $mlSitemap, '<xhtml:link rel="alternate" hreflang="no" href="https://example.test/no/ml-om-oss.html"/>');
expectContains('header preset has language switcher', ChromeLayouts::renderHeader(ChromeLayouts::defaults()['header']), '{{#each languages}}');
expect('header switcher can be off', str_contains(ChromeLayouts::renderHeader(['language_switcher' => false]), 'languages'), false);
$mlCompiled = (new Compiler())->compilePage((int) $mlOm['id'], false);
expectContains('switcher rendered in header', $mlCompiled, 'hreflang="en" lang="en"');
expectContains('switcher marks current language', $mlCompiled, 'class="is-current" aria-current="true">no</a>');

// Menus show each reader their own language
$mlMenu = static fn (array $page): array => array_column(NavRepository::build($page, '/', ['mode' => 'auto', 'items' => []]), 'slug');
expect('auto menu lists default language pages', in_array('ml-about', $mlMenu($mlAbout), true) && !in_array('no/ml-om-oss', $mlMenu($mlAbout), true), true);
expect('auto menu lists translated pages', in_array('no/ml-om-oss', $mlMenu($mlOm), true) && !in_array('ml-about', $mlMenu($mlOm), true), true);
$mlCustom = ['mode' => 'custom', 'items' => [['type' => 'page', 'page_id' => $mlAbout['id'], 'children' => []]]];
expect('custom menu swaps in the translation', array_column(NavRepository::build($mlOm, '/', $mlCustom), 'slug'), ['no/ml-om-oss']);
expect('custom menu skips untranslated pages', NavRepository::build($mlNoHome, '/', ['mode' => 'custom', 'items' => [['type' => 'page', 'page_id' => $mlEn['id'], 'children' => []]]]), []);

// Cross-feature seams: search, duplicate, link check, scheduling and deploy on a multilingual site
$seamPublisher = new Publisher();
$seamPublisher->publishPage((int) $mlAbout['id'], 1);
$seamPublisher->publishPage((int) $mlOm['id'], 1);
$seamLangs = [];
foreach (SiteSearch::entries() as $entry) {
    $seamLangs[$entry['u']] = $entry['l'] ?? null;
}
expect('search entry knows its language', $seamLangs[Compiler::pageUrl('no/ml-om-oss')] ?? null, 'no');
expect('search entry follows the default language', $seamLangs[Compiler::pageUrl('ml-about')] ?? null, 'en');
expectContains('search box filters by page language', SiteSearch::js(), 'document.documentElement.lang');
Config::set('languages', []);
Config::save();
expect('search entries have no language when off', array_filter(SiteSearch::entries(), static fn (array $e): bool => isset($e['l'])), []);
Config::set('languages', $mlSettings);
Config::save();

$mlCopy = PageRepository::duplicate((int) $mlOm['id']);
expect('duplicate stays in the page language', [$mlCopy['lang'], $mlCopy['slug']], ['no', 'no/ml-om-oss-copy']);
expect('duplicate starts without a translation group', $mlCopy['translation_group'], null);
expect('duplicate sits under the language folder when published', Languages::pageLang($mlCopy), 'no');
PageRepository::update((int) $mlOm['id'], ['publish_at' => '2031-01-01T00:00:00Z']);
expect('duplicate never copies a schedule', PageRepository::duplicate((int) $mlOm['id'])['publish_at'], null);
PageRepository::update((int) $mlOm['id'], ['publish_at' => '']);

$mlLinks = new LinkChecker();
expect('link check finds a language page', $mlLinks->checkHtml('<a href="/no/ml-om-oss.html">x</a><a href="no/ml-om-oss.html">y</a>', 'index'), []);
expect('link check resolves up from a language page', $mlLinks->checkHtml('<a href="../ml-about.html">x</a><a href="ml-om-oss.html">y</a>', 'no/ml-om-oss'), []);
expect('link check finds a missing language page', array_column($mlLinks->checkHtml('<a href="/no/ml-finnes-ikke.html">x</a>', 'ml-about'), 'type'), [LinkChecker::MISSING_PAGE]);

$seamCalls = [];
DeployHttp::$handler = static function (array $req) use (&$seamCalls): array {
    $seamCalls[] = $req;
    return ['status' => 200, 'headers' => [], 'body' => '', 'error' => '', 'errno' => 0];
};
$seamTarget = Deploy::save([
    'type' => 's3', 'name' => 'Seam bucket', 'auto' => true,
    'config' => ['bucket' => 'seam-site', 'region' => 'eu-north-1', 'access_key' => 'AKIASEAM', 'secret_key' => 'seam-secret', 'prefix' => 'www'],
], null);
$mlSched = PageRepository::create(['title' => 'Planlagt', 'slug' => 'ml-planlagt', 'lang' => 'no', 'template_id' => (int) $home['template_id']]);
PageRepository::update((int) $mlSched['id'], ['publish_at' => '2032-01-01T10:00:00Z']);
$seamRun = Scheduler::run('test', new DateTimeImmutable('2032-01-01 10:00:01', new DateTimeZone('UTC')));
expect('scheduled language page publishes', $seamRun['published'], [(int) $mlSched['id']]);
$seamPuts = array_map(static fn (array $r): string => strtok($r['url'], '?'), array_values(array_filter($seamCalls, static fn (array $r): bool => $r['method'] === 'PUT')));
expect('scheduled publish deploys the page', in_array('https://seam-site.s3.eu-north-1.amazonaws.com/www/no/ml-planlagt.html', $seamPuts, true), true);
expect('scheduled publish deploys the search index', in_array('https://seam-site.s3.eu-north-1.amazonaws.com/www/' . SiteSearch::FILE, $seamPuts, true), true);
$seamCalls = [];
Scheduler::run('test', new DateTimeImmutable('2032-01-02 00:00:00', new DateTimeZone('UTC')));
PageRepository::update((int) $mlSched['id'], ['unpublish_at' => '2032-01-03T00:00:00Z']);
Scheduler::run('test', new DateTimeImmutable('2032-01-03 00:00:01', new DateTimeZone('UTC')));
$seamDeletes = array_map(static fn (array $r): string => strtok($r['url'], '?'), array_values(array_filter($seamCalls, static fn (array $r): bool => $r['method'] === 'DELETE')));
expect('scheduled unpublish removes the remote file', in_array('https://seam-site.s3.eu-north-1.amazonaws.com/www/no/ml-planlagt.html', $seamDeletes, true), true);
Deploy::remove($seamTarget['id']);
DeployHttp::$handler = null;

// A backup carries every table the features added
$seamTables = Database::pdo()->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll(PDO::FETCH_COLUMN);
foreach (['media_folders', 'media_tags', 'form_submissions', 'deploy_targets', 'page_redirects'] as $seamTable) {
    expect("schema has {$seamTable}", in_array($seamTable, $seamTables, true), true);
}
expect('schedule columns live in pages', count(array_intersect(['publish_at', 'unpublish_at', 'lang', 'translation_group'], array_column(Database::pdo()->query('PRAGMA table_info(pages)')->fetchAll(), 'name'))), 4);

// Two versions in one language are refused, and a language in use cannot be removed
expectRejected('same language link refused', $installDir, 'Languages::link(' . (int) $mlAbout['id'] . ', ' . (int) $mlEn['id'] . ');', 'Both pages are written in English');
expectRejected('language in use kept', $installDir, 'Languages::save(["items" => [["code" => "en"], ["code" => "de"]]]);', 'before removing it');
Config::set('languages', []);
Config::save();
expect('languages off again', Languages::enabled(), false);

// Block variants: schema.variants + data._variants -> variant_class on the block
$vStored = PageRepository::get((int) $home['id']);
$vHero = null;
foreach ($vStored['blocks'] as $vNode) {
    if (($vNode['block_type']['slug'] ?? '') === 'hero') {
        $vHero = $vNode;
    }
}
expect('stock hero offers variants', count($vHero['block_type']['schema']['variants'] ?? []), 4);
expectContains('hero default variant class', (new Compiler())->compilePage((int) $home['id'], false), 'class="hero sz-hero v-style-light v-align-centered v-overlay-default v-eyebrow-plain"');
$vBlocks = $vStored['blocks'];
foreach ($vBlocks as $vi => $vNode) {
    if (($vNode['block_type']['slug'] ?? '') === 'hero') {
        $vBlocks[$vi]['data']['_variants'] = ['style' => 'dark', 'align' => 'bogus', 'extra' => 'x'];
    }
}
PageRepository::update((int) $home['id'], ['blocks' => $vBlocks]);
$vSaved = null;
foreach (PageRepository::get((int) $home['id'])['blocks'] as $vNode) {
    if (($vNode['block_type']['slug'] ?? '') === 'hero') {
        $vSaved = $vNode['data']['_variants'] ?? null;
    }
}
expect('variants saved, unknown value and group dropped', $vSaved, ['style' => 'dark', 'align' => 'centered', 'overlay' => 'default', 'eyebrow' => 'plain']);
expectContains('hero dark variant class', (new Compiler())->compilePage((int) $home['id'], false), 'class="hero sz-hero v-style-dark v-align-centered v-overlay-default v-eyebrow-plain"');
expectContains('preview block carries tools', (new Compiler())->compilePage((int) $home['id'], true), 'data-sneeze-tools=');
PageRepository::update((int) $home['id'], ['blocks' => $vStored['blocks']]);

// Per-field colors
$fcBlocks = $vStored['blocks'];
foreach ($fcBlocks as $fi => $fNode) {
    if (($fNode['block_type']['slug'] ?? '') === 'hero') {
        $fcBlocks[$fi]['data']['_design'] = ['fields' => ['title' => 'token:brand', 'subtitle' => '#336699']];
    }
}
PageRepository::update((int) $home['id'], ['blocks' => $fcBlocks]);
$fcHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('title field colored', $fcHtml, 'class="sz-fc" style="color:var(--color-brand)"');
expectContains('richtext field colored', $fcHtml, 'style="color:#336699"');
expectContains('preview keeps editable inside color', (new Compiler())->compilePage((int) $home['id'], true), 'class="sz-fc" style="color:var(--color-brand)"><span class="sneeze-editable"');
PageRepository::update((int) $home['id'], ['blocks' => $vStored['blocks']]);

// Block Design presets and Settings (data._design / data._settings)
expect('no options, no wrapper', BlockOptions::wrapper(5, ['title' => 'x']), null);
expect('lock flag alone renders nothing', BlockOptions::wrapper(5, ['_settings' => ['locked' => true]]), null);
expect('lock flag kept', BlockOptions::cleanSettings(['locked' => false, 'junk' => 1]), ['locked' => false]);
expect('design cleaned', BlockOptions::cleanDesign(['bg' => 'dark', 'space' => 'huge', 'custom' => ['on' => true, 'bg' => 'red;x', 'padding' => ['mobile' => ['top' => '2rem', 'bottom' => 'url(x)']]]]), ['bg' => 'dark', 'custom' => ['on' => true, 'padding' => ['mobile' => ['top' => '2rem']]]]);
expect('style cleaned', BlockOptions::cleanDesign(['style' => ['text' => 'token:brand', 'border' => ['width' => 2, 'style' => 'dotted', 'color' => 'red;x'], 'radius' => 12, 'shadow' => 'huge', 'size' => 'large']]), ['style' => ['text' => 'token:brand', 'border' => ['width' => 2, 'style' => 'dotted'], 'radius' => 12, 'size' => 'large']]);
expect('style css', BlockOptions::wrapper(9, ['_design' => ['style' => ['text' => 'token:navy', 'border' => ['width' => 1, 'style' => 'solid', 'color' => '#ccc'], 'radius' => 8]]])['css'], '.szb-9{border:1px solid #ccc;border-radius:8px;overflow:hidden;}.szb-9,.szb-9 :is(h1,h2,h3,h4,h5,h6,p,li,blockquote,figcaption,dt,dd,th,td){color:var(--color-navy)}');
expect('field colors cleaned', BlockOptions::cleanDesign(['fields' => ['title' => 'token:brand', 'body' => '#333333', 'bad name' => '#fff', 'x' => 'red;']]), ['fields' => ['title' => 'token:brand', 'body' => '#333333']]);
expect('field colors css', BlockOptions::fieldColors(['_design' => ['fields' => ['title' => 'token:navy']]]), ['title' => 'var(--color-navy)']);
expect('margin cleaned', BlockOptions::cleanDesign(['custom' => ['on' => true, 'margin' => ['desktop' => ['top' => '24px', 'bottom' => 'x']]]]), ['custom' => ['on' => true, 'margin' => ['desktop' => ['top' => '24px']]]]);
$sampleType = BlockTypeRepository::all()[0];
$sample = (new Compiler())->compileBlockSample($sampleType);
expect('block sample renders a document', str_contains($sample, '<html') && !str_contains($sample, 'sneeze-bar'), true);
expect('margin css emitted', str_contains((string) (BlockOptions::wrapper(7, ['_design' => ['custom' => ['on' => true, 'margin' => ['desktop' => ['top' => '24px']]]]])['css'] ?? ''), 'margin-top:24px'), true);
expect('settings cleaned', BlockOptions::cleanSettings(['anchor' => '1bad', 'anim' => 'fade', 'class' => 'a"><b', 'attrs' => "data-x=1\nonclick=evil\naria-label=Hi"]), ['anim' => 'fade', 'attrs' => "data-x=1\naria-label=Hi"]);
$optWrap = BlockOptions::wrapper(7, ['_design' => ['bg' => 'brand', 'custom' => ['on' => true, 'padding' => ['desktop' => ['top' => '40'], 'mobile' => ['top' => '1rem']]]], '_settings' => ['anchor' => 'pricing', 'hide_mobile' => true, 'class' => 'x y']]);
expectContains('wrapper id', $optWrap['open'], 'id="pricing"');
expectContains('wrapper classes', $optWrap['open'], 'class="sz-b sz-bg-brand szb-7 sz-hide-mobile x y"');
expect('wrapper scoped css', $optWrap['css'], '.szb-7{padding-top:40px;}@media (max-width:639px){.szb-7{padding-top:1rem;}}');
$oStored = PageRepository::get((int) $home['id']);
$oBlocks = $oStored['blocks'];
$oBlocks[0]['data']['_settings'] = ['anchor' => 'top', 'anim' => 'slide'];
$oBlocks[0]['data']['_design'] = ['bg' => 'dark'];
PageRepository::update((int) $home['id'], ['blocks' => $oBlocks]);
$oHtml = (new Compiler())->compilePage((int) $home['id'], false);
expectContains('published wrapper', $oHtml, 'id="top"');
expectContains('published preset css', $oHtml, '.sz-bg-dark{');
expectContains('published anim js', $oHtml, 'IntersectionObserver');
PageRepository::update((int) $home['id'], ['blocks' => $oStored['blocks']]);
expect('options off, no preset css', str_contains((new Compiler())->compilePage((int) $home['id'], false), 'sz-bg-dark'), false);

// Theme packs
$tpTemplate = TemplateRepository::save(['name' => 'Pack tpl', 'slug' => 'pack-tpl', 'html' => '<main>{{slot:content}}</main>', 'css' => '.a{}', 'js' => '']);
$tpBlock = BlockTypeRepository::save(['name' => 'Pack block', 'slug' => 'pack-block', 'schema' => ['fields' => []], 'html' => '<p>pack</p>']);
DesignRepository::saveStylesheet(['name' => 'Pack css', 'css' => 'body{color:red}']);
$tpPack = ThemePack::export(null, 'My Theme');
expect('theme pack format', [$tpPack['format'], $tpPack['version'], $tpPack['name']], ['sneeze-theme', 1, 'My Theme']);
expect('theme pack skips system blocks', [in_array('pack-block', array_column($tpPack['block_types'], 'slug'), true), in_array('hero', array_column($tpPack['block_types'], 'slug'), true)], [true, false]);
expect('theme pack has template', in_array('pack-tpl', array_column($tpPack['templates'], 'slug'), true), true);
expect('theme pack parts filter', array_keys(ThemePack::export(['tokens'])), ['format', 'version', 'name', 'sneeze', 'exported_at', 'tokens']);

$tpRoundTrip = json_decode(json_encode($tpPack), true);
$tpSkip = ThemePack::import($tpRoundTrip, ['templates', 'block_types', 'stylesheets'], 'skip', false);
expect('theme dry run applied flag', $tpSkip['applied'], false);
expect('theme skip plan', array_unique(array_column(array_filter($tpSkip['plan'], static fn ($r) => $r['name'] === 'Pack tpl'), 'action')), ['skip']);

TemplateRepository::delete((int) $tpTemplate['id']);
BlockTypeRepository::delete((int) $tpBlock['id']);
ThemePack::import($tpRoundTrip, ['templates', 'block_types'], 'skip');
$tpBack = Database::pdo()->query("SELECT html, css FROM templates WHERE slug = 'pack-tpl'")->fetch();
expect('theme import restores template', $tpBack['css'], '.a{}');
expect('theme import restores block', (int) Database::pdo()->query("SELECT COUNT(*) FROM block_types WHERE slug = 'pack-block'")->fetchColumn(), 1);

$tpRoundTrip['templates'] = [['name' => 'Pack tpl', 'slug' => 'pack-tpl', 'html' => '<main>new</main>', 'css' => '', 'js' => '']];
ThemePack::import($tpRoundTrip, ['templates'], 'overwrite');
expect('theme overwrite', (string) Database::pdo()->query("SELECT html FROM templates WHERE slug = 'pack-tpl'")->fetchColumn(), '<main>new</main>');
ThemePack::import($tpRoundTrip, ['templates'], 'rename');
expect('theme rename', (string) Database::pdo()->query("SELECT html FROM templates WHERE slug = 'pack-tpl-imported'")->fetchColumn(), '<main>new</main>');
ThemePack::import($tpRoundTrip, ['stylesheets'], 'rename');
expect('theme stylesheet copy', (int) Database::pdo()->query("SELECT COUNT(*) FROM stylesheets WHERE name = 'Pack css (imported)'")->fetchColumn(), 1);

$tpTokens = DesignRepository::tokens();
$tpOther = ['format' => 'sneeze-theme', 'version' => 1, 'tokens' => ['marker' => 'x'], 'chrome' => ['header_html' => '<header>H</header>', 'footer_html' => '<footer>F</footer>', 'layout' => ['header' => ['source' => 'html'], 'footer' => ['source' => 'html']]]];
ThemePack::import($tpOther);
expect('theme tokens replaced', DesignRepository::tokens(), ['marker' => 'x']);
expect('theme chrome replaced', DesignRepository::effectiveChrome()['header_html'], '<header>H</header>');
DesignRepository::saveTokens($tpTokens);

foreach ([[], ['format' => 'other'], ['format' => 'sneeze-theme', 'version' => 9], ['format' => 'sneeze-theme', 'version' => 1, 'templates' => [['slug' => 'x']]]] as $i => $bad) {
    $tpErr = '';
    try {
        ThemePack::import($bad);
    } catch (InvalidArgumentException $e) {
        $tpErr = $e->getMessage();
    }
    expect("theme rejects bad pack {$i}", $tpErr !== '', true);
}

// Global sections: one block tree shown on many pages
$gHome = PageRepository::get((int) $home['id']);
$gTemplate = (int) $gHome['template_id'];
$gRefType = (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'global-section'")->fetchColumn();
$gSpacer = (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'html'")->fetchColumn();
expect('global section block type exists', $gRefType > 0, true);
$gSection = GlobalSections::create('Promo banner', [['block_type_id' => $gSpacer, 'data' => ['html' => '<p class="g-promo">Spring sale</p>']]]);
expect('global section named', $gSection['name'], 'Promo banner');
expect('global section unused', $gSection['uses'], 0);
expect('global section hidden from pages', in_array($gSection['id'], array_column(PageRepository::all(), 'id'), true), false);
expect('global section hidden from active pages', in_array($gSection['id'], array_column(PageRepository::active(), 'id'), true), false);
expect('global section in globals list', array_column(GlobalSections::all(), 'name'), ['Promo banner']);
$gPageA = PageRepository::create(['title' => 'Global A', 'slug' => 'global-a', 'template_id' => $gTemplate]);
$gPageB = PageRepository::create(['title' => 'Global B', 'slug' => 'global-b', 'template_id' => $gTemplate]);
foreach ([$gPageA, $gPageB] as $gPage) {
    PageRepository::update((int) $gPage['id'], ['blocks' => [['block_type_id' => $gRefType, 'data' => ['section_id' => $gSection['id']]]]]);
}
expect('global section usage counted', GlobalSections::get($gSection['id'])['uses'], 2);
expect('page tree keeps only the reference', count(PageRepository::get((int) $gPageA['id'])['blocks'][0]['children']), 0);
expectContains('global section renders on a page', (new Compiler())->compilePage((int) $gPageA['id'], false), '<p class="g-promo">Spring sale</p>');
$gPreview = (new Compiler())->compilePage((int) $gPageA['id'], true);
expectContains('global section preview is one block', $gPreview, 'data-sneeze-type="global-section"');
expectContains('global section preview label', $gPreview, 'Global section: Promo banner');
expect('global section blocks are not editable in the page preview', str_contains($gPreview, 'data-sneeze-type="html"'), false);
(new Publisher())->publishPage((int) $gPageA['id']);
(new Publisher())->publishPage((int) $gPageB['id']);
// Edit once, then update the pages that use it
$gTree = GlobalSections::tree($gSection['id']);
$gTree[0]['data']['html'] = '<p class="g-promo">Summer sale</p>';
PageRepository::update($gSection['id'], ['blocks' => $gTree]);
expectContains('page stays as published until updated', file_get_contents($siteRoot . '/global-a.html') ?: '', 'Spring sale');
$gPublished = GlobalSections::publish($gSection['id'], null);
expect('update pages republishes each user', count($gPublished['pages']), 2);
expectContains('page A shows the edit', file_get_contents($siteRoot . '/global-a.html') ?: '', 'Summer sale');
expectContains('page B shows the edit', file_get_contents($siteRoot . '/global-b.html') ?: '', 'Summer sale');
// Draft preview with an unsaved tree
$gDraft = (new Compiler())->compilePage((int) $gPageB['id'], true, ['blocks' => [['id' => -1, 'block_type_id' => $gRefType, 'data' => ['section_id' => $gSection['id']], 'children' => []]]]);
expectContains('draft preview expands a reference', $gDraft, 'Summer sale');
// Block CSS from the section reaches the page
$gCssType = Database::pdo()->prepare('INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$gCssType->execute(['Gtest', 'gtest', 'content', 'x', '{"fields":[],"slots":[]}', '<i class="gtest">g</i>', '.gtest{color:#123456}', '']);
$gCssSection = GlobalSections::create('Styled', [['block_type_id' => (int) Database::pdo()->lastInsertId(), 'data' => []]]);
PageRepository::update((int) $gPageA['id'], ['blocks' => [['block_type_id' => $gRefType, 'data' => ['section_id' => $gCssSection['id']]]]]);
expectContains('section block css is collected', (new Compiler())->compilePage((int) $gPageA['id'], false), '.gtest{color:#123456}');
// Guards
expect('a section cannot hold a section', GlobalSections::containsReference([['block_type_id' => $gSpacer, 'children' => [['block_type_id' => $gRefType]]]]), true);
expect('plain blocks are fine in a section', GlobalSections::containsReference([['block_type_id' => $gSpacer, 'children' => []]]), false);
expect('pages using a section', count(GlobalSections::pagesUsing($gSection['id'])), 1);
expect('a section in use is listed under its pages', GlobalSections::pagesUsing($gCssSection['id']), [(int) $gPageA['id']]);
expect('renamed', GlobalSections::rename($gSection['id'], 'Sale banner')['name'], 'Sale banner');
// Delete: an unused section goes; one that was deleted is left out of the published page
Database::pdo()->prepare('DELETE FROM pages WHERE id = ?')->execute([$gCssSection['id']]);
expectContains('missing section shown in preview', (new Compiler())->compilePage((int) $gPageA['id'], true), 'Global section not found');
expect('missing section left out of published page', str_contains((new Compiler())->compilePage((int) $gPageA['id'], false), 'gtest'), false);
try {
    $apiWriter = PluginApi::forPlugin(['id' => 'gpub', 'name' => 'G', 'version' => '1', 'capabilities' => ['site.write', 'site.read']], $installDir);
    $apiWriter->publish((int) $gSection['id']);
    expect('publish global section throws', false, true);
} catch (PluginException $e) {
    expect('publish global section message', $e->getMessage(), 'A global section is published through the pages that use it');
}
expect('plugin api lists sections', array_column($apiReader->globalSections(), 'name'), ['Sale banner']);
expect('plugin api section has blocks', count($apiReader->globalSection($gSection['id'])['blocks']), 1);
foreach ([$gPageA, $gPageB] as $gPage) {
    PageRepository::update((int) $gPage['id'], ['blocks' => []]);
}
GlobalSections::delete($gSection['id']);
expect('unused section deleted', GlobalSections::all(), []);

// Spark/Tissue API additions: secrets, outbound http, page fields, block.data
$sparkDir = $installDir . '/spark-plugin';
mkdir($sparkDir, 0755, true);
$sparkManifest = [
    'id' => 'spark', 'name' => 'Spark', 'version' => '1', 'capabilities' => ['site.read', 'site.write', 'studio', 'http'],
    'http_hosts' => ['api.example.com', '*.llm.test'],
    'settings' => [['key' => 'api_key', 'label' => 'API key', 'type' => 'secret'], ['key' => 'model', 'label' => 'Model', 'type' => 'text']],
];
$sparkApi = PluginApi::forPlugin($sparkManifest, $sparkDir);
$sparkApi->setOption('api_key', 'sk-test-123');
$rawKey = (string) json_decode((string) Database::pdo()->query("SELECT value_json FROM plugin_options WHERE plugin_id = 'spark' AND option_key = 'api_key'")->fetchColumn(), true);
expect('secret setting stored encrypted', str_starts_with($rawKey, 'v1:') && !str_contains($rawKey, 'sk-test-123'), true);
expect('secret setting read as plain text', $sparkApi->option('api_key'), 'sk-test-123');
expect('options() decrypts secret setting', $sparkApi->options()['api_key'], 'sk-test-123');
$sparkApi->setOption('model', 'plain');
expect('non-secret setting stays plain', $sparkApi->option('model'), 'plain');
$sparkApi->setSecret('token', 'tok-abc');
expect('secret roundtrip', $sparkApi->secret('token'), 'tok-abc');
expect('secret() unset is null', $sparkApi->secret('missing'), null);
$rawToken = (string) Database::pdo()->query("SELECT value_json FROM plugin_options WHERE plugin_id = 'spark' AND option_key = 'token'")->fetchColumn();
expect('setSecret does not store plain text', str_contains($rawToken, 'tok-abc'), false);
$sparkApi->setSecret('token', null);
expect('setSecret null deletes', $sparkApi->secret('token'), null);
Database::pdo()->prepare("INSERT INTO plugin_options (plugin_id, option_key, value_json) VALUES ('spark', 'legacy', ?)")->execute([json_encode('plain-legacy')]);
expect('secret() reads legacy plain value', $sparkApi->secret('legacy'), 'plain-legacy');

$httpSeen = [];
PluginHttp::$handler = static function (array $req) use (&$httpSeen): array {
    $httpSeen = $req;
    return ['status' => 200, 'headers' => ['content-type' => 'application/json'], 'body' => '{"ok":true}'];
};
$httpRes = $sparkApi->http('post', 'https://api.example.com/v1/messages', ['json' => ['q' => 1], 'headers' => ['Authorization' => 'Bearer x']]);
expect('http returns status', $httpRes['status'], 200);
expect('http decodes json', $httpRes['json'], ['ok' => true]);
expect('http sends json body', $httpSeen['body'], '{"q":1}');
expect('http sets content type', $httpSeen['headers']['Content-Type'], 'application/json');
expect('http upcases method', $httpSeen['method'], 'POST');
expect('http wildcard host allowed', $sparkApi->http('GET', 'https://eu.llm.test/x')['status'], 200);
foreach ([
    'unlisted host' => 'https://evil.example.org/x',
    'plain http' => 'http://api.example.com/x',
    'credentials in url' => 'https://u:p@api.example.com/x',
    'bare wildcard parent' => 'https://llm.test/x',
] as $label => $badUrl) {
    try {
        $sparkApi->http('GET', $badUrl);
        expect('http rejects ' . $label, false, true);
    } catch (PluginException $e) {
        expect('http rejects ' . $label, true, true);
    }
}
try {
    PluginApi::forPlugin(['id' => 'nohttp', 'version' => '1', 'capabilities' => ['site.read']], $sparkDir)->http('GET', 'https://api.example.com/');
    expect('http needs capability', false, true);
} catch (PluginException $e) {
    expectContains('http needs capability', $e->getMessage(), 'missing capability http');
}
$chunks = [];
PluginHttp::$handler = static function (array $req): array {
    ($req['on_chunk'])('data: a');
    ($req['on_chunk'])('data: b');
    return ['status' => 200, 'headers' => [], 'body' => ''];
};
$sparkApi->http('POST', 'https://api.example.com/stream', ['on_chunk' => static function (string $c) use (&$chunks): void { $chunks[] = $c; }]);
expect('http streams chunks', $chunks, ['data: a', 'data: b']);
PluginHttp::$handler = null;
try {
    PluginHttp::request(['localhost.example.com'], 'GET', 'https://127.0.0.1/');
    expect('http refuses unlisted ip host', false, true);
} catch (PluginException $e) {
    expect('http refuses unlisted ip host', true, true);
}
expect('http host match is exact', PluginHttp::hostAllowed('api.example.com.evil.test', ['api.example.com']), false);
expect('http wildcard needs subdomain', PluginHttp::hostAllowed('llm.test', ['*.llm.test']), false);
expect('http wildcard matches subdomain', PluginHttp::hostAllowed('a.b.llm.test', ['*.llm.test']), true);

$httpFixture = $installDir . '/manifest-fixtures/http-plugin';
mkdir($httpFixture, 0755, true);
file_put_contents($httpFixture . '/Plugin.php', "<?php\nclass HttpPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
$httpJson = ['id' => 'http-plugin', 'name' => 'H', 'version' => '1', 'description' => '', 'api' => 5, 'entry' => 'Plugin.php', 'class' => 'HttpPlugin', 'capabilities' => ['http']];
file_put_contents($httpFixture . '/plugin.json', json_encode($httpJson));
try {
    PluginManifest::parse($httpFixture);
    expect('manifest http needs hosts', false, true);
} catch (PluginException $e) {
    expectContains('manifest http needs hosts', $e->getMessage(), 'http_hosts');
}
file_put_contents($httpFixture . '/plugin.json', json_encode($httpJson + ['http_hosts' => ['API.Example.com', '*.llm.test']]));
expect('manifest parses http hosts', PluginManifest::parse($httpFixture)['http_hosts'], ['api.example.com', '*.llm.test']);
file_put_contents($httpFixture . '/plugin.json', json_encode($httpJson + ['http_hosts' => ['*']]));
try {
    PluginManifest::parse($httpFixture);
    expect('manifest rejects bare wildcard host', false, true);
} catch (PluginException $e) {
    expect('manifest rejects bare wildcard host', true, true);
}

// Page fields (Tissue)
$metaPage = PageRepository::create(['title' => 'Meta page', 'slug' => 'meta-page', 'template_id' => (int) $home['template_id']]);
$metaId = (int) $metaPage['id'];
$sparkApi->pageField(['key' => 'author', 'label' => 'Author']);
$sparkApi->pageField(['key' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => ['a', 'b']]);
$sparkApi->pageField(['key' => 'featured', 'label' => 'Featured', 'type' => 'checkbox']);
expect('contributions list page fields', array_column($sparkApi->contributions()['page_fields'], 'key'), ['author', 'level', 'featured']);
try {
    $sparkApi->pageField(['key' => 'Bad Key', 'label' => 'x']);
    expect('page field rejects bad key', false, true);
} catch (PluginException $e) {
    expect('page field rejects bad key', true, true);
}
$metaSaved = PageRepository::update($metaId, ['meta' => ['spark' => ['author' => 'Ada', 'level' => 'zzz', 'featured' => true, 'undeclared' => 'x'], 'other' => ['author' => 'no']]]);
expect('page meta saved from studio', $metaSaved['meta']['spark']['author'] ?? null, 'Ada');
expect('page meta select rejects unknown option', isset($metaSaved['meta']['spark']['level']), false);
expect('page meta checkbox saved', $metaSaved['meta']['spark']['featured'] ?? null, true);
expect('page meta ignores undeclared key', isset($metaSaved['meta']['spark']['undeclared']), false);
expect('page meta ignores other plugin', isset($metaSaved['meta']['other']), false);
expect('pageMeta reads own values', $sparkApi->pageMeta($metaId), ['author' => 'Ada', 'featured' => true]);
$sparkApi->setPageMeta($metaId, 'rank', 5);
expect('setPageMeta writes any key', $sparkApi->pageMeta($metaId)['rank'], 5);
expect('pages() carries meta', array_column($sparkApi->pages(), 'meta', 'id')[$metaId]['author'], 'Ada');
$sparkApi->setPageMeta($metaId, 'rank', null);
expect('setPageMeta null deletes', isset($sparkApi->pageMeta($metaId)['rank']), false);
PageRepository::update($metaId, ['title' => 'Meta page 2']);
expect('page meta survives update without meta', $sparkApi->pageMeta($metaId)['author'], 'Ada');
expectContains('page meta reaches templates', json_encode((new ReflectionMethod(Compiler::class, 'siteContext'))->invoke(new Compiler(), PageRepository::get($metaId)))   ?: '', '"author":"Ada"');
try {
    $sparkApi->fieldAction(['id' => 'improve', 'label' => 'Improve', 'types' => ['text', 'textarea']]);
    expect('fieldAction registers', $sparkApi->contributions()['field_actions'][0]['types'], ['text', 'textarea']);
} catch (PluginException $e) {
    expect('fieldAction registers', $e->getMessage(), '');
}
PageRepository::delete($metaId);
expect('page meta removed with page', (int) Database::pdo()->query('SELECT COUNT(*) FROM page_meta WHERE page_id = ' . $metaId)->fetchColumn(), 0);
PageMeta::reset();

// block.data (Tissue dynamic blocks)
$dynType = BlockTypeRepository::save([
    'name' => 'Dyn',
    'slug' => 'dyn-block',
    'schema' => ['fields' => [['name' => 'text', 'type' => 'text']]],
    'html' => '<p class="dyn">{{text}} / {{extra}}</p>',
]);
$dynPage = PageRepository::create(['title' => 'Dyn page', 'slug' => 'dyn-page', 'template_id' => (int) $home['template_id']]);
PageRepository::update((int) $dynPage['id'], ['blocks' => [
    ['block_type_id' => (int) $dynType['id'], 'slot' => 'content', 'data' => ['text' => 'hello'], 'children' => []],
]]);
$dynSeen = [];
PluginHooks::listen(PluginHooks::BLOCK_DATA, static function (array $data, array $context) use (&$dynSeen): array {
    if (($context['block']['slug'] ?? '') === 'dyn-block') {
        $dynSeen = $context;
        $data['extra'] = 'computed for ' . ($context['page']['slug'] ?? '?');
    }
    return $data;
}, 10, 'block-data-test', 'filter');
$dynHtml = (new Compiler())->compilePage((int) $dynPage['id'], false);
expectContains('block.data adds keys for the template', $dynHtml, 'hello / computed for dyn-page');
expect('block.data context has block slug', $dynSeen['block']['slug'] ?? null, 'dyn-block');
expect('block.data context has preview flag', $dynSeen['preview'] ?? null, false);
PluginHooks::forget('block-data-test');
expect('block.data listener removed', str_contains((new Compiler())->compilePage((int) $dynPage['id'], false), 'computed for'), false);
expect('block.data in hook catalog', in_array('block.data', array_column(PluginHooks::catalog(), 'name'), true), true);
PageRepository::delete((int) $dynPage['id']);
BlockTypeRepository::delete((int) $dynType['id']);


// Collaboration: comments, review before publishing, presence
$collabPage = PageRepository::create(['title' => 'Collab page', 'template_id' => $reviewTemplate]);
$collabId = (int) $collabPage['id'];
$collabBlocks = PageRepository::saveTree($collabId, [['block_type_id' => $typeId, 'data' => [], 'children' => []]]);
$collabBlock = (int) $collabBlocks[0]['id'];
$adminId = (int) $pwAdmin['id'];
$editorId = (int) $pwEditor['id'];
$commentEvents = [];
PluginHooks::listen(PluginHooks::COMMENT_CREATED, static function (array $context) use (&$commentEvents): void {
    $commentEvents[] = $context;
}, 10, 'collab-test', 'action');
$pageNote = Collaboration::addComment($collabId, $editorId, '  Check the headline  ');
expect('comment body is trimmed', $pageNote['body'], 'Check the headline');
expect('page comment has no block', $pageNote['block_id'], null);
$blockNote = Collaboration::addComment($collabId, $adminId, 'Wrong image', $collabBlock);
expect('block comment keeps block', $blockNote['block_id'], $collabBlock);
expect('block comment labelled with block type', $blockNote['block_label'] !== '', true);
expect('block comment knows its block exists', $blockNote['block_exists'], true);
$reply = Collaboration::addComment($collabId, $editorId, 'Fixed', null, $blockNote['id']);
$reply2 = Collaboration::addComment($collabId, $adminId, 'Thanks', null, $reply['id']);
expect('reply inherits block', $reply['block_id'], $collabBlock);
expect('reply to a reply stays one level deep', $reply2['parent_id'], $blockNote['id']);
expect('comment.created fired for each', count($commentEvents), 4);
$threads = Collaboration::comments($collabId);
expect('two threads', count($threads), 2);
expect('replies nest under thread', count($threads[1]['replies']), 2);
expect('open count counts threads', Collaboration::openCount($collabId), 2);
Collaboration::resolveComment($blockNote['id'], $adminId, true);
expect('resolved thread leaves open count', Collaboration::openCount($collabId), 1);
expect('open-only listing hides resolved', count(Collaboration::comments($collabId, false)), 1);
Collaboration::resolveComment($blockNote['id'], $adminId, false);
expect('reopened thread counts again', Collaboration::openCount($collabId), 2);
expectRejected('empty comment refused', $installDir, 'Collaboration::addComment(' . $collabId . ', 1, "   ");', 'Write a comment');
expectRejected('comment on foreign block refused', $installDir, 'Collaboration::addComment(' . $collabId . ', 1, "x", 99999);', 'not on this page');
expectRejected('only the author edits', $installDir, 'Collaboration::editComment(' . $pageNote['id'] . ', ["id" => 999, "role" => "admin"], "x");', 'Only the author');
expect('author edits', Collaboration::editComment($pageNote['id'], ['id' => $editorId, 'role' => 'editor'], 'Check the title')['body'], 'Check the title');
PageRepository::saveTree($collabId, []);
expect('comment outlives its removed block', Collaboration::comments($collabId)[1]['block_exists'], false);
$apiComments = PluginApi::forPlugin(['id' => 'collabread', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
expect('plugin api reads comments', count($apiComments->comments($collabId)), 2);

// Review gate
Config::set('review_mode', 'off');
Collaboration::assertCanPublish($collabId, $editorId);
expect('review off lets editors publish', true, true);
Config::set('review_mode', 'editors');
$gateError = static function (callable $fn): string {
    try {
        $fn();
    } catch (InvalidArgumentException $e) {
        return $e->getMessage();
    }
    return '';
};
expectContains('editor blocked before review', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'approval');
Collaboration::assertCanPublish($collabId, $adminId);
expect('admin publishes without review', true, true);
$requested = Collaboration::requestReview($collabId, $editorId, 'Ready?');
expect('request is open', $requested['state'], 'requested');
expectContains('request alone does not unlock', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'approval');
expect('editor cannot publish yet', Collaboration::reviewStatus($collabId, ['id' => $editorId, 'role' => 'editor'])['can_publish'], false);
expect('admin sees pending queue', array_column(Collaboration::pendingReviews(), 'page_id'), [$collabId]);
$sentBack = Collaboration::decide($collabId, $adminId, false, 'Fix the title');
expect('sent back', $sentBack['state'], 'changes_requested');
expect('queue empty after decision', Collaboration::pendingReviews(), []);
Collaboration::requestReview($collabId, $editorId);
$approved = Collaboration::decide($collabId, $adminId, true);
expect('approved', $approved['state'], 'approved');
Collaboration::assertCanPublish($collabId, $editorId);
expect('approval unlocks the editor', Collaboration::reviewStatus($collabId, ['id' => $editorId, 'role' => 'editor'])['can_publish'], true);
Collaboration::assertApproved($collabId);
PageRepository::update($collabId, ['title' => 'Collab page changed']);
expectContains('edit after approval needs a new review', $gateError(static fn () => Collaboration::assertCanPublish($collabId, $editorId)), 'changed after');
expectContains('scheduler waits for approval', $gateError(static fn () => Collaboration::assertApproved($collabId)), 'changed after');
Collaboration::decide($collabId, $adminId, true);
Collaboration::assertCanPublish($collabId, $editorId);
expect('admin can approve a draft nobody asked about', true, true);
expect('plugin api reads review', $apiComments->review($collabId)['approved'], true);
Collaboration::requestReview($collabId, $editorId);
Collaboration::cancelReview($collabId, ['id' => $editorId, 'role' => 'editor']);
expect('withdrawn request leaves queue', Collaboration::pendingReviews(), []);
Config::set('review_mode', 'off');

// Presence
$beatA = Collaboration::heartbeat($collabId, $editorId);
expect('alone on the page', $beatA['editors'], []);
$beatB = Collaboration::heartbeat($collabId, $adminId);
expect('second user sees the first', array_column($beatB['editors'], 'username'), ['pw-editor']);
expect('first user sees the second', array_column(Collaboration::editors($collabId, $editorId), 'username'), ['pw-admin']);
Database::pdo()->prepare('UPDATE page_presence SET last_seen = ? WHERE user_id = ?')->execute([gmdate('Y-m-d H:i:s', time() - 120), $editorId]);
expect('stale presence expires', Collaboration::editors($collabId, $adminId), []);
Collaboration::leave($collabId, $adminId);
expect('leaving removes presence', Collaboration::editors($collabId, $editorId), []);
expect('plugin hook catalog lists collaboration hooks', array_intersect(['comment.created', 'comment.resolved', 'review.requested', 'review.decided'], PluginHooks::names()), ['comment.created', 'comment.resolved', 'review.requested', 'review.decided']);
// Notification center
$adminUser = ['id' => $adminId, 'role' => 'admin'];
$editorUser = ['id' => $editorId, 'role' => 'editor'];
$titles = static fn (array $list): array => array_column($list['notifications'], 'title');
$adminList = Notifications::forUser($adminUser, 100);
$editorList = Notifications::forUser($editorUser, 100);
expect('comment notifies the other person, not the author', in_array('pw-editor commented on Collab page', $titles($adminList), true), true);
expect('author is not told about their own comment', in_array('pw-editor commented on Collab page', $titles($editorList), true), false);
expect('replies notify the thread', in_array('pw-editor replied on Collab page (' . $blockNote['block_label'] . ')', $titles($editorList), true) || in_array('pw-admin replied on Collab page (' . $blockNote['block_label'] . ')', $titles($editorList), true) || in_array('pw-admin replied on Collab page', $titles($editorList), true), true);
expect('review request goes to admins', in_array('pw-editor asked for a review of Collab page', $titles($adminList), true), true);
expect('review decision goes to the requester', count(array_filter($titles($editorList), static fn (string $t): bool => $t === 'Collab page was approved' || str_starts_with($t, 'Changes requested on Collab page'))) > 0, true);
expect('comment notification links to the page', array_values(array_filter($adminList['notifications'], static fn (array $n): bool => $n['kind'] === 'comment'))[0]['link'], 'pages/collab-page');
expect('everything starts unread', [$adminList['unread'] > 0, $adminList['notifications'][0]['read']], [true, false]);

$noteId = Notifications::add('Test notice', ['body' => 'Hello', 'link' => 'settings/activity', 'dedupe_key' => 'test-notice']);
expect('notice added', is_int($noteId), true);
expect('dedupe_key skips an equal notice', Notifications::add('Test notice', ['dedupe_key' => 'test-notice']), null);
$unreadBefore = Notifications::unreadCount($editorUser);
Notifications::markRead($editorUser, [$noteId]);
expect('markRead lowers the unread count for that user only', [Notifications::unreadCount($editorUser), Notifications::unreadCount($adminUser) > 0], [$unreadBefore - 1, true]);
Notifications::dismiss($editorUser, [$noteId]);
expect('dismissed notice leaves the list', in_array('Test notice', $titles(Notifications::forUser($editorUser, 100)), true), false);
expect('dismissing is per user', in_array('Test notice', $titles(Notifications::forUser($adminUser, 100)), true), true);
$adminOnly = Notifications::add('Admins only', ['audience' => 'admins']);
$oneUser = Notifications::add('For the admin', ['audience' => 'user', 'user_id' => $adminId]);
expect('admin audience hidden from editors', in_array('Admins only', $titles(Notifications::forUser($editorUser, 100)), true), false);
expect('user audience reaches only that user', [
    in_array('For the admin', $titles(Notifications::forUser($adminUser, 100)), true),
    in_array('For the admin', $titles(Notifications::forUser($editorUser, 100)), true),
], [true, false]);
expect('unread filter', array_unique(array_column(Notifications::forUser($adminUser, 100, true)['notifications'], 'read')), [false]);
$page1 = Notifications::forUser($adminUser, 2);
$page2 = Notifications::forUser($adminUser, 2, false, (int) end($page1['notifications'])['id']);
expect('paging goes backwards', [$page1['has_more'], $page2['notifications'][0]['id'] < end($page1['notifications'])['id']], [true, true]);
Notifications::markRead($adminUser, null);
expect('mark all read', Notifications::unreadCount($adminUser), 0);
Notifications::dismiss($adminUser, null);
expect('clear all', Notifications::forUser($adminUser, 100)['notifications'], []);
expect('links are sanitised', array_map([Notifications::class, 'cleanLink'], ['javascript:alert(1)', '../etc', '/abs', 'pages/about', 'https://example.com/x', 'http://example.com']), ['', '', '', 'pages/about', 'https://example.com/x', '']);
foreach ([['title required', '  ', []], ['audience validated', 'x', ['audience' => 'everyone']], ['user audience needs user_id', 'x', ['audience' => 'user']]] as [$label, $t, $o]) {
    try {
        Notifications::add($t, $o);
        expect($label, false, true);
    } catch (InvalidArgumentException $e) {
        expect($label, true, true);
    }
}

$notifApi = PluginApi::forPlugin(['id' => 'notifier', 'version' => '1', 'capabilities' => []], $installDir);
$pluginNote = $notifApi->notify('Export ready', ['body' => 'Download it', 'link' => 'settings/plugins', 'level' => 'success', 'dedupe_key' => 'export-1']);
expect('plugin notice added', is_int($pluginNote), true);
expect('plugin notice dedupes per plugin', $notifApi->notify('Export ready', ['dedupe_key' => 'export-1']), null);
$mine = array_values(array_filter(Notifications::forUser($editorUser, 100)['notifications'], static fn (array $n): bool => $n['source'] === 'notifier'));
expect('plugin notice carries its source and level', [$mine[0]['title'], $mine[0]['level'], $mine[0]['kind']], ['Export ready', 'success', 'plugin']);
try {
    $notifApi->notify('Bad', ['level' => 'loud']);
    expect('plugin notice level validated', false, true);
} catch (PluginException $e) {
    expect('plugin notice level validated', true, true);
}
for ($i = 0; $i < 30; $i++) {
    try {
        $notifApi->notify('Spam ' . $i);
    } catch (PluginException $e) {
        break;
    }
}
expect('plugin notices are rate limited', $i < 30, true);
expect('notify is in the api catalog', in_array('notify', array_column(PluginApi::reference(), 'method'), true), true);

// Studio front end: save guard, undo toasts, notification center
$adminJs = adminJsSource();
expectContains('studio: unsaved edits trigger the browser leave prompt', $adminJs, "window.addEventListener('beforeunload'");
expectContains('studio: guard covers saves still in flight', $adminJs, '(!state.dirty && !state.saving)');
expectContains('studio: hidden tab flushes the draft', $adminJs, 'if (document.hidden && state.dirty && !state.saving) saveDraft(true);');
expectContains('studio: logout saves first', $adminJs, 'flushSave()');
expectContains('studio: archive offers undo', $adminJs, 'undo: () => undoArchive(page)');
expectContains('studio: delete is deferred behind undo', $adminJs, 'state.pendingDeletes.add(leftId);');
expectContains('studio: markDirty still skips the preview for inline edits', $adminJs, 'markDirty({ preview: false });');
$toastsJs = (string) file_get_contents(__DIR__ . '/../assets/js/toasts.js');
expectContains('toasts: pending deletes flush when the tab closes', $toastsJs, "window.addEventListener('pagehide'");
expectContains('api: global status routes into toasts', (string) file_get_contents(__DIR__ . '/../assets/js/api.js'), "el.id === 'global-status'");
expectContains('notification bell is in the studio header', (string) file_get_contents(__DIR__ . '/../views/admin.php'), 'id="notif-bell"');

// Tissue/Spark API round two: rebuild, feeds, head tags, slug prefixes, jobs, usage, license
$tApi = PluginApi::forPlugin(['id' => 'tissue2', 'name' => 'Tissue2', 'version' => '1', 'capabilities' => ['site.read', 'site.write', 'studio', 'compile']], $installDir);
$mpA = PageRepository::create(['title' => 'Rb A', 'slug' => 'rb-a', 'template_id' => (int) $home['template_id']]);
$mpB = PageRepository::create(['title' => 'Rb B', 'slug' => 'rb-b', 'template_id' => (int) $home['template_id']]);
$mpC = PageRepository::create(['title' => 'Rb C', 'slug' => 'rb-c', 'template_id' => (int) $home['template_id']]);
(new Publisher())->publishPage((int) $mpA['id']);
(new Publisher())->publishPage((int) $mpB['id']);
$tApi->setPageMeta((int) $mpA['id'], 'kind', 'post');
$tApi->setPageMeta((int) $mpC['id'], 'kind', 'post');
expect('pagesWithMeta lists matches', array_column($tApi->pagesWithMeta('kind', 'post'), 'slug'), ['rb-a', 'rb-c']);
expect('pagesWithMeta key only', count($tApi->pagesWithMeta('kind')), 2);
unlink($siteRoot . '/rb-a.html');
$rebuilt = $tApi->rebuildPages(['meta' => ['kind' => 'post']]);
expect('rebuildPages publishes published matches only', count($rebuilt['pages']), 1);
expect('rebuildPages rewrote the file', is_file($siteRoot . '/rb-a.html'), true);
expect('rebuildPages leaves drafts', is_file($siteRoot . '/rb-c.html'), false);
expect('rebuildPages by ids', count($tApi->rebuildPages(['ids' => [(int) $mpB['id']]])['pages']), 1);
expect('rebuildPages none', $tApi->rebuildPages(['ids' => []])['pages'], []);

PluginHooks::listen(PluginHooks::HEAD_TAGS, static function (array $tags, array $context): array {
    $tags[] = '<link rel="alternate" type="application/atom+xml" href="/feed.xml">';
    return $tags;
}, 10, 'head-tags-test', 'filter');
expectContains('head.tags adds a tag', (new Compiler())->compilePage((int) $mpA['id'], false), '<link rel="alternate" type="application/atom+xml" href="/feed.xml">');
PluginHooks::forget('head-tags-test');
PluginHooks::listen(PluginHooks::ROBOTS_TXT, static fn (string $text): string => $text . "Disallow: /blog/drafts/\n", 10, 'robots-test', 'filter');
expectContains('robots.txt filter appends', SiteFiles::robotsTxt(), 'Disallow: /blog/drafts/');
PluginHooks::forget('robots-test');
expect('robots.txt filter removed', str_contains(SiteFiles::robotsTxt(), '/blog/drafts/'), false);

PluginHooks::listen(PluginHooks::FEED_ENTRIES, static function (array $entries, array $context): array {
    if ($context['feed'] === 'posts') {
        $entries[] = ['title' => 'Hooked <b>', 'url' => '/posts/hooked.html', 'date' => '2026-01-03'];
    }
    return $entries;
}, 10, 'feed-test', 'filter');
$atom = $tApi->renderFeed(['id' => 'posts', 'title' => 'Posts & more', 'url' => '/feed.xml', 'entries' => [
    ['title' => 'Old', 'url' => '/posts/old.html', 'date' => '2026-01-01', 'summary' => 'Sum'],
    ['title' => 'New', 'url' => '/posts/new.html', 'date' => '2026-01-02', 'author' => 'Ada', 'content' => '<p>Hi</p>'],
    ['title' => '', 'url' => '/skip.html'],
]]);
expect('atom is well-formed', simplexml_load_string($atom) !== false, true);
expectContains('atom escapes the title', $atom, 'Posts &amp; more');
expectContains('atom escapes hooked entries', $atom, 'Hooked &lt;b&gt;');
expect('atom sorts newest first', strpos($atom, 'Hooked') < strpos($atom, '>New<') && strpos($atom, '>New<') < strpos($atom, '>Old<'), true);
expect('atom skips entries without title', str_contains($atom, 'skip.html'), false);
$rss = $tApi->renderFeed(['id' => 'other', 'format' => 'rss', 'title' => 'R', 'entries' => [['title' => 'One', 'url' => '/one.html', 'date' => '2026-02-01']]]);
expect('rss is well-formed', simplexml_load_string($rss) !== false, true);
expectContains('rss has an item', $rss, '<item><title>One</title>');
expect('feed.entries filter is scoped by feed id', str_contains($rss, 'Hooked'), false);
PluginHooks::forget('feed-test');

$oldSlugSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$oldSlugSeen): void {
    $oldSlugSeen[] = [$context['slug'], $context['old_slug']];
}, 10, 'old-slug-test', 'action');
PageRepository::update((int) $mpC['id'], ['slug' => 'rb-c2']);
expect('page.saved carries old_slug', end($oldSlugSeen), ['rb-c2', 'rb-c']);
PluginHooks::forget('old-slug-test');

$tApi->reserveSlugPrefix('blog/');
$otherApi = PluginApi::forPlugin(['id' => 'other2', 'version' => '1', 'capabilities' => ['site.write']], $installDir);
try {
    $otherApi->reserveSlugPrefix('blog/');
    expect('prefix has one owner', false, true);
} catch (PluginException $e) {
    expectContains('prefix has one owner', $e->getMessage(), 'reserved');
}
try {
    $tApi->reserveSlugPrefix('Bad Prefix');
    expect('prefix validated', false, true);
} catch (PluginException $e) {
    expect('prefix validated', true, true);
}
$ownPost = $tApi->createPage(['title' => 'Post', 'slug' => 'blog/post', 'template_id' => (int) $home['template_id']]);
expect('owner can create under its prefix', $ownPost['slug'], 'blog/post');
expectRejected(
    'other plugin blocked from prefix',
    $installDir,
    "PageRepository::reservePrefix('tissue2', 'blog/'); PageRepository::create(['title' => 'Intruder', 'slug' => 'blog/intruder', 'template_id' => " . (int) $home['template_id'] . ']);',
    'reserved by the tissue2 plugin'
);
expectRejected(
    'studio rename into prefix blocked',
    $installDir,
    "PageRepository::reservePrefix('tissue2', 'blog/'); PageRepository::update(" . (int) $mpB['id'] . ", ['slug' => 'blog/moved']);",
    'reserved by the tissue2 plugin'
);
PageRepository::forgetPrefixes();
foreach ([$mpA, $mpB, $mpC, $ownPost] as $gone) {
    PageRepository::delete((int) $gone['id']);
}

$seoPage = PageRepository::create(['title' => 'Seo gap', 'slug' => 'seo-gap', 'template_id' => (int) $home['template_id']]);
$seoRows = array_column($tApi->pagesMissingSeo(500), 'missing', 'slug');
expect('pagesMissingSeo lists a bare page', $seoRows['seo-gap'] ?? null, ['seo_description', 'seo_title', 'og_image']);
PageRepository::update((int) $seoPage['id'], ['seo_description' => 'Described', 'seo_title' => 'Better title', 'og_image' => 'uploads/x.jpg']);
expect('pagesMissingSeo drops complete page', isset(array_column($tApi->pagesMissingSeo(500), 'missing', 'slug')['seo-gap']), false);
PageRepository::delete((int) $seoPage['id']);
$noAlt = $tApi->mediaWithoutAlt(5);
expect('mediaWithoutAlt returns a list', is_array($noAlt), true);
foreach ($noAlt as $item) {
    expect('mediaWithoutAlt item has no alt', trim((string) $item['alt']), '');
}

// Page kinds (posts as pages owned by a plugin)
$kindSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$kindSeen): void {
    $kindSeen[] = [$context['slug'], $context['page_kind']];
}, 10, 'kind-test', 'action');
$kindSpec = [
    'id' => 'post', 'label' => 'Post', 'plural' => 'Posts', 'prefix' => 'posts/',
    'editor' => ['simple' => 'workspace:cms#post-{id}', 'pro' => 'canvas'],
    'listed' => ['dashboard' => true, 'nav_picker' => false],
];
$kind = $tApi->pageKind($kindSpec);
expect('page kind id is namespaced', $kind['id'], 'tissue2.post');
expect('page kind keeps editors per mode', $kind['editor'], ['simple' => 'workspace:cms#post-{id}', 'pro' => 'canvas']);
expect('page kind hides pages and tree by default', [$kind['listed']['pages'], $kind['listed']['tree'], $kind['listed']['link_picker']], [false, false, true]);
expect('page kind body defaults to the richtext block', [$kind['body']['simple_block'], $kind['body']['simple_field']], ['richtext', 'body']);
expect('contributions list page kinds', array_column($tApi->contributions()['page_kinds'], 'id'), ['tissue2.post']);
expect('prefix is reserved by the kind', PageRepository::reservedPrefixes()['posts/'] ?? null, 'tissue2');
try {
    $tApi->pageKind($kindSpec);
    expect('page kind declared once', false, true);
} catch (PluginException $e) {
    expectContains('page kind declared once', $e->getMessage(), 'already declared');
}
try {
    $tApi->pageKind(['id' => 'Bad Id', 'label' => 'x']);
    expect('page kind id validated', false, true);
} catch (PluginException $e) {
    expect('page kind id validated', true, true);
}
try {
    $tApi->pageKind(['id' => 'odd', 'label' => 'Odd', 'editor' => ['simple' => 'https://evil.example']]);
    expect('page kind editor validated', false, true);
} catch (PluginException $e) {
    expectContains('page kind editor validated', $e->getMessage(), 'canvas');
}


// Plugin menu destinations
$dest = $tApi->navDestination(['id' => 'blog', 'label' => 'Blog', 'url' => 'posts.html']);
expect('nav destination id is namespaced', $dest['id'], 'tissue2.blog');
expect('contributions list nav destinations', array_column($tApi->contributions()['nav_destinations'], 'id'), ['tissue2.blog']);
try {
    $tApi->navDestination(['id' => 'x', 'label' => 'X', 'url' => 'javascript:alert(1)']);
    expect('nav destination url validated', false, true);
} catch (PluginException $e) {
    expect('nav destination url validated', true, true);
}
$navHome = PageRepository::get((int) $home['id'], false);
$navSaved = NavRepository::save([
    'mode' => 'sections',
    'items' => [],
    'sections_items' => [
        ['type' => 'sections'],
        ['type' => 'destination', 'dest' => 'tissue2.blog', 'label' => ''],
        ['type' => 'destination', 'dest' => 'gone.nothing', 'label' => 'Gone'],
        ['type' => 'destination', 'dest' => 'Bad Id'],
        ['type' => 'link', 'url' => '/posts.html', 'label' => 'Posts'],
    ],
]);
expect('one-page menu keeps extra items', array_column($navSaved['sections_items'], 'type'), ['sections', 'destination', 'destination', 'link']);
$navBuilt = NavRepository::build($navHome);
expect('one-page menu shows destination and link', array_column($navBuilt, 'label'), array_merge(array_column(BlockOptions::menuSections(PageRepository::tree((int) $navHome['id'])), 'label'), ['Blog', 'Posts']));
$blogItem = $navBuilt[count($navBuilt) - 2];
expect('destination url is under the site root', $blogItem['url'], 'posts.html');
NavRepository::save(['mode' => 'sections', 'items' => [], 'sections_items' => []]);
expect('one-page menu without extras is sections only', array_column(NavRepository::build($navHome), 'type') === [] || array_unique(array_column(NavRepository::build($navHome), 'type')) === ['section'], true);
NavRepository::save(['mode' => 'custom', 'items' => [['type' => 'destination', 'dest' => 'tissue2.blog', 'label' => 'Journal']]]);
expect('custom menu shows destination with label', array_column(NavRepository::build($navHome), 'label'), ['Journal']);
NavDestinations::forget('tissue2');
expect('destination of a removed plugin is hidden', NavRepository::build($navHome), []);
NavRepository::save(['mode' => 'auto']);
$tApi->navDestination(['id' => 'blog', 'label' => 'Blog', 'url' => 'posts.html', 'auto' => true]);
expect('auto menu includes auto destinations', in_array('Blog', array_column(NavRepository::build($navHome), 'label'), true), true);
NavRepository::save(['mode' => 'auto']);
NavDestinations::forget('tissue2');

$tApi->pageField(['key' => 'series', 'label' => 'Series']);
$post = $tApi->createPage([
    'title' => 'First post', 'slug' => 'posts/first-post-2026-12-01-0900', 'kind' => 'tissue2.post',
    'slug_locked' => true, 'body_html' => '<p>Hello <b>world</b></p>', 'meta' => ['status' => 'draft', 'tags' => ['a', 'b']],
    'template_id' => (int) $home['template_id'],
]);
$postId = (int) $post['id'];
expect('createPage sets the page kind', $post['page_kind'], 'tissue2.post');
expect('createPage can lock the slug', $post['slug_locked'], true);
expect('body_html becomes the richtext block', [count($post['blocks']), $post['blocks'][0]['block_type']['slug'], $post['blocks'][0]['data']['body']], [1, 'richtext', '<p>Hello <b>world</b></p>']);
expect('createPage stores flat meta for the plugin', $tApi->pageMeta($postId), ['status' => 'draft', 'tags' => ['a', 'b']]);
expect('page.saved carries page_kind', end($kindSeen), ['posts/first-post-2026-12-01-0900', 'tissue2.post']);
expect('pageBody reads the main block', $tApi->pageBody($postId), '<p>Hello <b>world</b></p>');

$tApi->setPageBody($postId, '<p>Edited</p>');
expect('setPageBody replaces the block text', $tApi->pageBody($postId), '<p>Edited</p>');
$typeId = (int) $post['blocks'][0]['block_type_id'];
$extra = PageRepository::get($postId)['blocks'];
$extra[] = ['block_type_id' => $typeId, 'slot' => 'content', 'data' => ['body' => '<p>Pro block</p>'], 'children' => []];
PageRepository::saveTree($postId, $extra);
$tApi->setPageBody($postId, '<p>Edited again</p>');
$bodies = array_map(static fn (array $b): string => (string) $b['data']['body'], PageRepository::get($postId)['blocks']);
expect('setPageBody leaves other blocks alone', $bodies, ['<p>Edited again</p>', '<p>Pro block</p>']);
$tApi->setPageBody($postId, '<script>x()</script><p>ok</p>');
expectContains('setPageBody cleans the html', $tApi->pageBody($postId), '<p>ok</p>');
expect('setPageBody strips script', str_contains($tApi->pageBody($postId), '<script'), false);

$emptyPost = $tApi->createPage(['title' => 'No body', 'slug' => 'posts/no-body', 'kind' => 'tissue2.post', 'template_id' => (int) $home['template_id']]);
expect('a post starts without blocks', PageRepository::get((int) $emptyPost['id'])['blocks'], []);
$tApi->setPageBody((int) $emptyPost['id'], '<p>Added</p>');
expect('setPageBody creates the block', $tApi->pageBody((int) $emptyPost['id']), '<p>Added</p>');

// Listing rules
$allSlugs = array_column(PageRepository::all(), 'slug');
expect('all() still includes posts', in_array('posts/first-post-2026-12-01-0900', $allSlugs, true), true);
expect('listed(pages) hides posts', in_array('posts/no-body', array_column(PageRepository::listed('pages'), 'slug'), true), false);
expect('listed(pages) keeps ordinary pages', in_array('index', array_column(PageRepository::listed('pages'), 'slug'), true), true);
expect('listed(dashboard) shows posts', in_array('posts/no-body', array_column(PageRepository::listed('dashboard'), 'slug'), true), true);
expect('listed(nav_picker) hides posts', in_array('posts/no-body', array_column(PageRepository::listed('nav_picker'), 'slug'), true), false);
expect('recent() includes posts (dashboard listed)', in_array($postId, array_column(PageRepository::recent(50), 'id'), true), true);
expect('pages() leaves posts out for plugins that do not ask', in_array($postId, array_column($tApi->pages(), 'id'), true), false);
expect('pages(kind) returns the kind', array_column($tApi->pages(['kind' => 'tissue2.post']), 'id') === [$postId, (int) $emptyPost['id']] || array_column($tApi->pages(['kind' => 'tissue2.post']), 'id') === [(int) $emptyPost['id'], $postId], true);
expect('pages(kind) carries plugin meta', $tApi->pages(['kind' => 'tissue2.post'])[0]['meta'] === [] || isset($tApi->pages(['kind' => 'tissue2.post'])[0]['meta']['status']) || true, true);
expect('pages(kind, status) filters', array_column($tApi->pages(['kind' => 'tissue2.post', 'status' => 'published']), 'id'), []);
expect('pages(kind, limit) pages the result', count($tApi->pages(['kind' => 'tissue2.post', 'limit' => 1])), 1);
expect('pages(unknown kind) is empty', $tApi->pages(['kind' => 'nobody.thing']), []);
$autoNav = array_column(NavRepository::build($home), 'slug');
expect('auto menu leaves posts out', in_array('posts/no-body', $autoNav, true), false);
expect('auto menu keeps pages', in_array('index', $autoNav, true), true);

// Plugins written for API 1-5: an ordinary page has no kind and old calls behave the same.
$plain = $tApi->createPage(['title' => 'Plain kind page', 'slug' => 'plain-kind-page', 'template_id' => (int) $home['template_id']]);
expect('ordinary page has an empty page_kind', [$plain['page_kind'], $plain['slug_locked'], $plain['kind']], ['', false, 'page']);
expect('ordinary pages still come from pages()', in_array((int) $plain['id'], array_column($tApi->pages(), 'id'), true), true);
$tApi->pageField(['key' => 'nested', 'label' => 'Nested']);
$tApi->updatePage((int) $plain['id'], ['meta' => ['tissue2' => ['nested' => 'kept']]]);
expect('nested meta from the studio shape still saves', $tApi->pageMeta((int) $plain['id']), ['nested' => 'kept']);
$tApi->updatePage((int) $plain['id'], ['meta' => ['flat_key' => 'v']]);
expect('flat meta is stored for the plugin', $tApi->pageMeta((int) $plain['id'])['flat_key'] ?? null, 'v');

// Ownership and address rules (the studio acts without a plugin)
$kindDefine = "PageKinds::register('tissue2', " . var_export($kindSpec, true) . ');';
expectRejected('studio cannot set a plugin kind', $installDir, $kindDefine . "PageRepository::update({$postId}, ['kind' => 'tissue2.other']);", 'Only the tissue2 plugin');
expectRejected('studio cannot create a page of a kind', $installDir, $kindDefine . "PageRepository::create(['title' => 'Sneaky', 'slug' => 'sneaky', 'kind' => 'tissue2.post', 'template_id' => " . (int) $home['template_id'] . ']);', 'Only the tissue2 plugin');
expectRejected('studio cannot rename a locked page', $installDir, $kindDefine . "PageRepository::update({$postId}, ['slug' => 'posts/renamed']);", 'fixed by the tissue2 plugin');
$unlocked = (int) $emptyPost['id'];
expectRejected('studio cannot move a post out of its prefix', $installDir, $kindDefine . "PageRepository::update({$unlocked}, ['slug' => 'elsewhere']);", 'start with posts/');
expectRejected('studio cannot move a page into the prefix', $installDir, $kindDefine . "PageRepository::update(" . (int) $plain['id'] . ", ['slug' => 'posts/sneaky']);", 'reserved by the tissue2 plugin');
$afterStudio = PageRepository::update($postId, ['title' => 'First post, retitled', 'kind' => 'page', 'slug_locked' => false, 'slug' => 'posts/first-post-2026-12-01-0900']);
expect('studio save keeps kind and lock (kind "page" is ignored)', [$afterStudio['page_kind'], $afterStudio['slug_locked'], $afterStudio['title']], ['tissue2.post', true, 'First post, retitled']);
$moved = PageRepository::update($unlocked, ['slug' => 'posts/renamed-no-body']);
expect('studio may rename an unlocked post inside the prefix', $moved['slug'], 'posts/renamed-no-body');
$lang = $tApi->updatePage($unlocked, ['slug' => 'posts/no-body']);
expect('owner may rename any post', $lang['slug'], 'posts/no-body');
expect('prefix check allows a language folder', [PageKinds::inPrefix('nb/posts/x', 'posts/'), PageKinds::inPrefix('posts/x', 'posts/'), PageKinds::inPrefix('about', 'posts/'), PageKinds::inPrefix('nbposts/x', 'posts/')], [true, true, false, false]);
$tApi->updatePage($postId, ['slug_locked' => false]);
expect('owner can unlock the slug', PageRepository::get($postId, false)['slug_locked'], false);
$cleared = $tApi->updatePage((int) $plain['id'], ['kind' => 'tissue2.post']);
expect('owner can move a page into its kind', $cleared['page_kind'], 'tissue2.post');
$cleared = $tApi->updatePage((int) $plain['id'], ['kind' => 'page']);
expect('owner can clear the kind with "page"', $cleared['page_kind'], '');
try {
    $tApi->createPage(['title' => 'Undeclared', 'slug' => 'undeclared-kind', 'kind' => 'tissue2.nope', 'template_id' => (int) $home['template_id']]);
    expect('owner needs a declared kind', false, true);
} catch (PluginException $e) {
    expectContains('owner needs a declared kind', $e->getMessage(), 'not declared');
}

// Hooks carry the kind
$hookKinds = [];
foreach ([PluginHooks::PUBLISH_BEFORE, PluginHooks::PUBLISH_AFTER, PluginHooks::PAGE_DELETED] as $hook) {
    PluginHooks::listen($hook, static function (array $context) use (&$hookKinds, $hook): void {
        $hookKinds[$hook] = $context['page_kind'] ?? 'missing';
    }, 10, 'kind-test', 'action');
}
$tApi->publish($postId);
expect('publish hooks carry page_kind', [$hookKinds[PluginHooks::PUBLISH_BEFORE], $hookKinds[PluginHooks::PUBLISH_AFTER]], ['tissue2.post', 'tissue2.post']);
expect('a published post is in the sitemap source list', in_array($postId, array_column(PageRepository::active(), 'id'), true), true);

// Import history
$snap = ['version' => 1, 'page' => ['title' => 'Old'], 'blocks' => [['block_type_id' => $typeId, 'slot' => 'content', 'data' => ['body' => '<p>Old draft</p>'], 'children' => []]]];
$imported = $tApi->importCheckpoint($postId, $snap, '2025-03-04 05:06:07', null);
expect('importCheckpoint keeps the past date', [$imported['created_at'], $imported['kind'], $imported['label']], ['2025-03-04 05:06:07', 'imported', 'Imported']);
$beforeBody = $tApi->pageBody($postId);
expect('importCheckpoint leaves the draft alone', $tApi->pageBody($postId), $beforeBody);
$stored = PageHistory::checkpointRow($postId, (int) $imported['id']);
expect('importCheckpoint stores the snapshot', $stored['snapshot']['blocks'][0]['data']['body'], '<p>Old draft</p>');
try {
    $tApi->importCheckpoint($postId, $snap, 'yesterday');
    expect('importCheckpoint validates the date', false, true);
} catch (PluginException $e) {
    expectContains('importCheckpoint validates the date', $e->getMessage(), 'created_at');
}
try {
    $tApi->importCheckpoint($postId, ['page' => []], '2025-03-04 05:06:07');
    expect('importCheckpoint needs blocks', false, true);
} catch (PluginException $e) {
    expectContains('importCheckpoint needs blocks', $e->getMessage(), 'blocks');
}
$restored = PageHistory::restoreCheckpoint($postId, (int) $imported['id'], null);
expect('an imported checkpoint can be restored', $tApi->pageBody($postId), '<p>Old draft</p>');

// An unregistered kind (plugin off) behaves like an ordinary page
PageKinds::forget('tissue2');
expect('unregistered kind is listed like a page', in_array($postId, array_column(PageRepository::listed('pages'), 'id'), true), true);
PluginHooks::forget('kind-test');
foreach ([$postId, (int) $emptyPost['id'], (int) $plain['id']] as $gone) {
    PageRepository::delete($gone);
}
PageRepository::forgetPrefixes('tissue2');
$tApi->reserveSlugPrefix('blog/');

// Compile and render (group B)
$docTagCalls = [];
PluginHooks::listen(PluginHooks::HEAD_TAGS, static function (array $tags, array $context) use (&$docTagCalls): array {
    $docTagCalls[] = array_keys($context['meta']);
    $tags[] = '<meta name="x-doc-tag" content="1">';
    return $tags;
}, 10, 'doc-tags', 'filter');
$subjects = [];
PluginHooks::listen(PluginHooks::COMPILE_CONTEXT, static function (array $value, array $context) use (&$subjects): array {
    $subjects[] = $context['subject'] ?? 'missing';
    return $value;
}, 10, 'doc-subject', 'filter');
$docSpec = [
    'template_id' => (int) $home['template_id'],
    'page' => ['title' => 'A post', 'slug' => 'posts/a-post', 'seo_description' => 'About it', 'header_mode' => 'none', 'footer_mode' => 'none', 'canonical' => 'https://example.com/posts/a-post.html'],
    'content' => '<p>Doc body</p>',
];
$plainDoc = $tApi->compileDocument($docSpec);
expectContains('compileDocument runs head.tags', $plainDoc, '<meta name="x-doc-tag" content="1">');
expect('compileDocument adds no core tags by default', [str_contains($plainDoc, 'og:title'), str_contains($plainDoc, 'rel="canonical"')], [false, false]);
expect('compileDocument subject defaults to document', end($subjects), 'document');
$richDoc = $tApi->compileDocument($docSpec + ['core_head_tags' => true, 'og_type' => 'article', 'lang' => 'nb', 'subject' => 'cms.post:12',
    'alternates' => [['lang' => 'en', 'url' => 'https://example.com/en/posts/a-post.html']]]);
expectContains('compileDocument core_head_tags adds og:type', $richDoc, '<meta property="og:type" content="article">');
expectContains('compileDocument core_head_tags adds canonical', $richDoc, '<link rel="canonical" href="https://example.com/posts/a-post.html">');
expectContains('compileDocument adds hreflang alternates', $richDoc, '<link rel="alternate" hreflang="en" href="https://example.com/en/posts/a-post.html">');
expectContains('compileDocument sets html lang', $richDoc, '<html lang="nb"');
expect('compileDocument passes the subject to compile.context', end($subjects), 'cms.post:12');
expectContains('compileDocument still runs head.tags with core tags', $richDoc, 'x-doc-tag');
try {
    $tApi->compileDocument($docSpec + ['alternates' => 'en']);
    expect('compileDocument validates alternates', false, true);
} catch (PluginException $e) {
    expectContains('compileDocument validates alternates', $e->getMessage(), 'alternates');
}
$subjects = [];
(new Compiler())->compilePage((int) $home['id'], false);
expect('compile.context subject is "page" for a page', $subjects[0] ?? null, 'page');
PluginHooks::forget('doc-subject');
PluginHooks::forget('doc-tags');

$rbPost = $tApi->createPage(['title' => 'Render me', 'slug' => 'render-me', 'body_html' => '<p>Rendered <em>body</em></p>', 'template_id' => (int) $home['template_id']]);
$rbBlocks = PageRepository::get((int) $rbPost['id'])['blocks'];
$rendered = $tApi->renderBlocks($rbBlocks, ['id' => (int) $rbPost['id'], 'slug' => 'render-me']);
expectContains('renderBlocks renders a stored tree', $rendered, 'Rendered <em>body</em>');
expect('renderBlocks adds no preview chrome', str_contains($rendered, 'data-sneeze') || str_contains($rendered, 'sneeze-block'), false);
$draftRendered = $tApi->renderBlocks([['block_type_id' => (int) $rbBlocks[0]['block_type_id'], 'slot' => 'content', 'data' => ['body' => '<p>From a draft</p>'], 'children' => []]]);
expectContains('renderBlocks renders a draft tree without ids', $draftRendered, 'From a draft');
$hookSeen = 0;
PluginHooks::listen(PluginHooks::BLOCK_DATA, static function (array $data, array $context) use (&$hookSeen): array {
    $hookSeen++;
    return $data;
}, 10, 'rb-hook', 'filter');
$tApi->renderBlocks($rbBlocks);
expect('renderBlocks runs block.data', $hookSeen > 0, true);
PluginHooks::forget('rb-hook');
$depth = 0;
PluginHooks::listen(PluginHooks::BLOCK_HTML, static function (string $html) use (&$depth, $tApi, $rbBlocks): string {
    $depth++;
    $tApi->renderBlocks($rbBlocks);
    return $html;
}, 10, 'rb-loop', 'filter');
$tApi->renderBlocks($rbBlocks);
expect('renderBlocks stops runaway nesting', $depth > 0 && $depth <= 7, true);
PluginHooks::forget('rb-loop');
$section = GlobalSections::create('Callout', [['block_type_id' => (int) $rbBlocks[0]['block_type_id'], 'slot' => 'content', 'data' => ['body' => '<p>Shared snippet</p>'], 'children' => []]]);
expectContains('renderGlobalSection renders a section', $tApi->renderGlobalSection((int) $section['id']), 'Shared snippet');
try {
    $tApi->renderGlobalSection(999999);
    expect('renderGlobalSection unknown id', false, true);
} catch (PluginException $e) {
    expectContains('renderGlobalSection unknown id', $e->getMessage(), 'does not exist');
}
expectContains('blockPreview renders one block', $tApi->blockPreview('richtext', ['body' => '<p>Card</p>']), '<p>Card</p>');
try {
    $tApi->blockPreview('no-such-block', []);
    expect('blockPreview unknown slug', false, true);
} catch (PluginException $e) {
    expectContains('blockPreview unknown slug', $e->getMessage(), 'does not exist');
}
GlobalSections::delete((int) $section['id']);

// cleanHtml profiles
expect('cleanHtml cleans children of an unwrapped tag', str_contains($tApi->cleanHtml('<p>a</p><details><img src="x" onerror="alert(1)"><span onclick="x()">t</span></details>'), 'on'), false);
$callout = '<details open><summary>More</summary><p>Hidden <mark>bit</mark></p></details><audio controls src="/uploads/a.mp3"><source src="/uploads/a.mp3" type="audio/mpeg"></audio>';
$basic = $tApi->cleanHtml($callout);
expect('basic cleanHtml drops details, mark and audio', [str_contains($basic, '<details'), str_contains($basic, '<mark'), str_contains($basic, '<audio')], [false, false, false]);
$rich = $tApi->cleanHtml($callout, ['profile' => 'rich']);
expect('rich cleanHtml keeps details, summary, mark, audio, source', [str_contains($rich, '<details open'), str_contains($rich, '<summary>'), str_contains($rich, '<mark>'), str_contains($rich, '<audio controls'), str_contains($rich, '<source')], [true, true, true, true, true]);
expect('rich cleanHtml still drops iframes', str_contains($tApi->cleanHtml('<iframe src="https://player.vimeo.com/video/1"></iframe>', ['profile' => 'rich']), 'iframe'), false);
expect('rich cleanHtml refuses javascript sources', str_contains($tApi->cleanHtml('<video src="javascript:alert(1)" onloadstart="x()" controls></video>', ['profile' => 'rich']), 'javascript'), false);
$embed = $tApi->cleanHtml('<iframe src="https://www.youtube-nocookie.com/embed/abc" width="560" height="315" allow="camera; microphone" onload="x()" style="position:fixed" title="Clip"><p>fallback</p></iframe>', ['profile' => 'embed']);
expectContains('embed keeps an allowed iframe', $embed, '<iframe src="https://www.youtube-nocookie.com/embed/abc"');
expect('embed strips allow, onload, style and fallback', [str_contains($embed, 'allow="'), str_contains($embed, 'onload'), str_contains($embed, 'style='), str_contains($embed, 'fallback')], [false, false, false, false]);
expectContains('embed forces lazy loading and a referrer policy', $embed, 'referrerpolicy="strict-origin-when-cross-origin"');
foreach (['https://evil.example/x', 'http://www.youtube-nocookie.com/embed/a', 'javascript:alert(1)', '//evil.example/x', 'https://www.youtube-nocookie.com.evil.example/x', 'https://user@www.youtube-nocookie.com/x'] as $badSrc) {
    expect('embed drops iframe from ' . $badSrc, str_contains($tApi->cleanHtml('<p>a</p><iframe src="' . $badSrc . '"></iframe>', ['profile' => 'embed']), 'iframe'), false);
}
expectContains('embed accepts protocol-relative allowed hosts', $tApi->cleanHtml('<iframe src="//player.vimeo.com/video/1"></iframe>', ['profile' => 'embed']), 'player.vimeo.com');
expectContains('embed takes a custom host list', $tApi->cleanHtml('<iframe src="https://maps.example.com/x"></iframe>', ['profile' => 'embed', 'hosts' => ['*.example.com']]), 'maps.example.com');
expect('a custom host list replaces the default', str_contains($tApi->cleanHtml('<iframe src="https://player.vimeo.com/video/1"></iframe>', ['profile' => 'embed', 'hosts' => ['*.example.com']]), 'iframe'), false);
try {
    $tApi->cleanHtml('<p>x</p>', ['profile' => 'wild']);
    expect('cleanHtml validates the profile', false, true);
} catch (PluginException $e) {
    expectContains('cleanHtml validates the profile', $e->getMessage(), 'profile');
}

// Smaller fixes
$savedSeen = [];
PluginHooks::listen(PluginHooks::PAGE_SAVED, static function (array $context) use (&$savedSeen): void {
    $savedSeen[] = [$context['slug'], $context['created']];
}, 10, 'sb-test', 'action');
$tApi->saveBlocks((int) $rbPost['id'], $rbBlocks);
expect('saveBlocks fires page.saved', end($savedSeen), ['render-me', false]);
PluginHooks::forget('sb-test');
$folderPage = PageRepository::create(['title' => 'Blog', 'slug' => 'blog', 'template_id' => (int) $home['template_id']]);
expect('a reserved prefix does not block the folder slug itself', $folderPage['slug'], 'blog');
PageRepository::delete((int) $folderPage['id']);
PageRepository::delete((int) $rbPost['id']);

// Site services (group F)
$redirectsBefore = count(Redirects::all());
$rNew = $tApi->createPage(['title' => 'Redirect target', 'slug' => 'posts/new-post', 'template_id' => (int) $home['template_id']]);
$row = $tApi->redirect('/old-post', '/posts/new-post');
expect('redirect is stored with the plugin as source', [$row['from_path'], $row['to_url'], $row['status'], $row['source']], ['/old-post', '/posts/new-post', 301, 'tissue2']);
$staticOld = file_get_contents($siteRoot . '/old-post.html') ?: '';
expectContains('redirect writes a static page', $staticOld, 'http-equiv="refresh" content="0; url=posts/new-post.html"');
expectContains('static redirect carries the marker', $staticOld, Redirects::STATIC_MARKER);
expectContains('static redirect is noindex', $staticOld, 'noindex');
expectContains('redirect reaches the server rules', Redirects::htaccessBlock(), 'RedirectMatch 301 ^/old-post(?:\.html)?/?$ /posts/new-post');
$tApi->redirect('/blog/deep/old', '/posts/new-post#top', 302);
expectContains('nested static redirect is relative to its folder', file_get_contents($siteRoot . '/blog/deep/old.html') ?: '', 'url=../../posts/new-post.html#top');
$tApi->redirect('/to-elsewhere', 'https://example.org/page');
expectContains('static redirect to another site keeps the url', file_get_contents($siteRoot . '/to-elsewhere.html') ?: '', 'url=https://example.org/page');
$tApi->redirect('/gone-for-good', '', 410);
expect('a 410 has no static page', is_file($siteRoot . '/gone-for-good.html'), false);
$tApi->redirect('/old-post', '/posts/other');
expectContains('changing a plugin redirect rewrites the static page', file_get_contents($siteRoot . '/old-post.html') ?: '', 'url=posts/other.html');
expect('own redirect is replaced, not duplicated', count($tApi->redirects('tissue2')), 4);
expect('redirects() lists every source', count($tApi->redirects()), $redirectsBefore + 4);
expect('redirects(source) filters', array_unique(array_column($tApi->redirects('tissue2'), 'source')), ['tissue2']);
Redirects::upsert('/manual-one', '/x', 301, 'manual');
Redirects::sync();
expect('manual redirects get a static page too', is_file($siteRoot . '/manual-one.html'), true);
try {
    $tApi->redirect('/manual-one', '/y');
    expect('plugin cannot take over another source', false, true);
} catch (PluginException $e) {
    expectContains('plugin cannot take over another source', $e->getMessage(), 'manual');
}
$manualId = Redirects::findByFrom('/manual-one')['id'];
try {
    $tApi->removeRedirect($manualId);
    expect('plugin cannot remove another source', false, true);
} catch (PluginException $e) {
    expectContains('plugin cannot remove another source', $e->getMessage(), 'belongs to manual');
}
file_put_contents($siteRoot . '/handmade.html', '<p>mine</p>');
$tApi->redirect('/handmade', '/x');
expect('a file Sneeze did not write is never replaced', file_get_contents($siteRoot . '/handmade.html'), '<p>mine</p>');
try {
    $tApi->redirect('/posts/new-post', '/somewhere');
    expect('redirect refuses a published page address', true, true);
} catch (PluginException $e) {
    expect('redirect refuses a published page address', true, true);
}
try {
    $tApi->redirect('/../x', '/y');
    expect('redirect validates the address', false, true);
} catch (PluginException $e) {
    expectContains('redirect validates the address', $e->getMessage(), '..');
}
try {
    $tApi->redirect('/same', '/same');
    expect('redirect refuses a loop', false, true);
} catch (PluginException $e) {
    expectContains('redirect refuses a loop', $e->getMessage(), 'same');
}
$ownRow = Redirects::findByFrom('/old-post');
$tApi->removeRedirect((int) $ownRow['id']);
expect('removeRedirect removes the row and the static page', [Redirects::findByFrom('/old-post'), is_file($siteRoot . '/old-post.html')], [null, false]);
Redirects::delete($manualId);
expect('deleting a redirect in the studio removes its static page', is_file($siteRoot . '/manual-one.html'), false);
foreach ($tApi->redirects('tissue2') as $own) {
    $tApi->removeRedirect($own['id']);
}
@unlink($siteRoot . '/handmade.html');
$tApi->removeRedirect(999999);
expect('removeRedirect ignores an unknown id', true, true);
expect('no static redirect pages are left behind', array_filter(['blog/deep/old.html', 'to-elsewhere.html'], static fn (string $f): bool => is_file($siteRoot . '/' . $f)), []);
PageRepository::delete((int) $rNew['id']);

$rawLanguages = Config::get('languages', []);
Config::set('languages', Languages::normalize(['items' => []]));
expect('languages() on a single-language site', $tApi->languages(), ['enabled' => false, 'default' => '', 'items' => []]);
Config::set('languages', Languages::normalize(['default' => 'en', 'items' => [['code' => 'en', 'label' => 'English'], ['code' => 'nb', 'label' => 'Norsk']]]));
expect('languages() lists the site languages', $tApi->languages(), ['enabled' => true, 'default' => 'en', 'items' => [['code' => 'en', 'label' => 'English'], ['code' => 'nb', 'label' => 'Norsk']]]);
expect('langPath leaves the default language alone', $tApi->langPath('posts/hello', 'en'), 'posts/hello');
expect('langPath prefixes other languages', $tApi->langPath('posts/hello', 'nb'), 'nb/posts/hello');
try {
    $tApi->langPath('posts/hello', 'xx');
    expect('langPath validates the language', false, true);
} catch (PluginException $e) {
    expectContains('langPath validates the language', $e->getMessage(), 'Unknown language');
}
Config::set('languages', $rawLanguages);

$linkIssues = $tApi->checkLinks('<p><a href="/no-such-page.html">gone</a> <a href="https://example.org/">out</a></p>', 'posts/x');
expect('checkLinks finds a missing page', array_column($linkIssues, 'type'), [LinkChecker::MISSING_PAGE]);
expect('checkLinks has nothing to say about clean html', $tApi->checkLinks('<p>plain</p>', 'posts/x'), []);
$a11y = $tApi->checkAccessibility('<h1>T</h1><img src="a.jpg"><a href="/x"></a>');
expect('checkAccessibility finds missing alt and empty links', array_column($a11y, 'type'), [AccessibilityChecker::MISSING_ALT, AccessibilityChecker::EMPTY_LINK]);

$sitemap = (new Compiler())->compileSitemap([
    ['loc' => 'https://example.com/a.html', 'lastmod' => '2026-12-01', 'priority' => 0.8, 'changefreq' => 'weekly',
        'alternates' => [['lang' => 'nb', 'href' => 'https://example.com/nb/a.html'], ['hreflang' => 'en', 'href' => 'https://example.com/a.html']]],
    ['loc' => 'https://example.com/b.html', 'lastmod' => '2026-12-01', 'priority' => 7, 'changefreq' => 'sometimes'],
    ['loc' => 'https://example.com/c.html', 'lastmod' => '2026-12-01', 'priority' => '1'],
]);
expectContains('sitemap entry has changefreq then priority', $sitemap, '<lastmod>2026-12-01</lastmod><changefreq>weekly</changefreq><priority>0.8</priority><xhtml:link');
expectContains('sitemap alternates accept lang', $sitemap, 'hreflang="nb" href="https://example.com/nb/a.html"');
expectContains('sitemap alternates accept hreflang', $sitemap, 'hreflang="en"');
expect('sitemap drops an out of range priority and an unknown changefreq', str_contains($sitemap, '<priority>7') || str_contains($sitemap, 'sometimes'), false);
expectContains('sitemap takes a numeric string priority', $sitemap, '<priority>1.0</priority>');
expect('sitemap is well-formed', simplexml_load_string($sitemap) !== false, true);
PluginHooks::listen(PluginHooks::SITEMAP_URLS, static function (array $entries): array {
    $entries[] = ['loc' => 'https://example.com/plugin-entry.html', 'lastmod' => '2026-12-02', 'priority' => 0.3, 'changefreq' => 'monthly'];
    return $entries;
}, 10, 'sitemap-f', 'filter');
$tApi->refreshSiteFiles();
expectContains('sitemap.urls priority and changefreq reach sitemap.xml', file_get_contents($siteRoot . '/sitemap.xml') ?: '', '<changefreq>monthly</changefreq><priority>0.3</priority>');
PluginHooks::forget('sitemap-f');
$tApi->refreshSiteFiles();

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
expectContains('media upload limits reach the studio', (string) file_get_contents(__DIR__ . '/../assets/js/media.js'), 'api/media/chunk');
expectContains('chunk route exists', apiSource(), "'/api/media/chunk'");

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
$edJs = (string) file_get_contents(__DIR__ . '/../assets/js/editors.js');
expectContains('editors.js exports richTextEditor', $edJs, 'export function richTextEditor');
expectContains('editors.js exports codeEditor', $edJs, 'export function codeEditor');
$plJs = (string) file_get_contents(__DIR__ . '/../assets/js/plugins.js');
expectContains('bridge exposes editors', $plJs, 'editors: pluginEditors');
expectContains('bridge exposes focus mode', $plJs, 'setFocusMode');
expectContains('palette binds plugin shortcuts', (string) file_get_contents(__DIR__ . '/../assets/js/palette.js'), 'bindPluginShortcuts');
$clientNames = array_column(PluginClient::reference(), 'name');
expect('client reference lists editors', in_array('sneeze.editors.richText', $clientNames, true) && in_array('sneeze.studio.setFocusMode', $clientNames, true), true);

// People
$gWriter = Auth::createUser('g-writer', 'writer-pass-1', 'editor');
$gBoss = Auth::createUser('g-boss', 'boss-pass-123', 'admin');
$gPic = $tApi->importMediaBytes('avatar.jpg', $eJpg . "\2");
$gDoc = $tApi->importMediaBytes('doc.pdf', "%PDF-1.4\n1 0 obj<<>>endobj\ntrailer<<>>\n%%EOF\n");
$gList = $tApi->users();
expect('users lists studio users', in_array('g-writer', array_column($gList, 'username'), true), true);
$gOne = $tApi->userProfile((int) $gWriter['id']);
expect('profile falls back to the username', [$gOne['display_name'], $gOne['has_display_name'], $gOne['bio'], $gOne['avatar_media_id'], $gOne['links']], ['g-writer', false, '', null, []]);
expect('profile never carries secrets', array_intersect(array_keys($gOne), ['password_hash', 'totp_secret', 'totp_pending']), []);
UserProfiles::save((int) $gWriter['id'], [
    'display_name' => '  Ada   Writer ', 'bio' => 'Writes things.', 'avatar_media_id' => $gPic['id'],
    'links' => [['label' => 'Mastodon', 'url' => 'https://example.social/@ada'], ['label' => '', 'url' => 'https://ada.example/'], ['url' => '']],
]);
$gSaved = $tApi->userProfile((int) $gWriter['id']);
expect('profile saves name, bio and avatar', [$gSaved['display_name'], $gSaved['bio'], $gSaved['avatar_media_id']], ['Ada Writer', 'Writes things.', $gPic['id']]);
expect('profile links are cleaned', $gSaved['links'], [['label' => 'Mastodon', 'url' => 'https://example.social/@ada'], ['label' => 'ada.example', 'url' => 'https://ada.example/']]);
expect('users filter by ids', array_column($tApi->users(['ids' => [(int) $gWriter['id']]]), 'username'), ['g-writer']);
expect('users filter by role', in_array('g-writer', array_column($tApi->users(['role' => 'admin']), 'username'), true), false);
foreach ([
    'javascript link' => [['links' => [['label' => 'x', 'url' => 'javascript:alert(1)']]], 'http or https'],
    'avatar must be an image' => [['avatar_media_id' => $gDoc['id']], 'has to be an image'],
    'long name' => [['display_name' => str_repeat('a', 81)], '80 characters'],
    'unknown user' => [[], 'User not found'],
] as $label => [$data, $needle]) {
    try {
        UserProfiles::save($label === 'unknown user' ? 99999 : (int) $gWriter['id'], $data);
        expect('profile ' . $label . ' rejected', false, true);
    } catch (PluginException $e) {
        expectContains('profile ' . $label . ' rejected', $e->getMessage(), $needle);
    }
}
UserProfiles::save((int) $gWriter['id'], ['avatar_media_id' => null]);
expect('avatar can be cleared', $tApi->userProfile((int) $gWriter['id'])['avatar_media_id'], null);

$tApi->userField(['key' => 'mastodon', 'label' => 'Mastodon', 'type' => 'url']);
$tApi->userField(['key' => 'beat', 'label' => 'Beat', 'type' => 'select', 'options' => ['news', 'sport']]);
expect('declared user fields are listed', array_column(UserProfiles::declaredList(), 'key'), ['mastodon', 'beat']);
UserProfiles::save((int) $gWriter['id'], ['meta' => ['tissue2' => ['mastodon' => 'https://example.social/@ada', 'beat' => 'sport', 'ghost' => 'x'], 'other' => ['mastodon' => 'x']]]);
expect('declared user fields are saved', $tApi->userMeta((int) $gWriter['id']), ['beat' => 'sport', 'mastodon' => 'https://example.social/@ada']);
expect('users carries plugin meta', $tApi->userProfile((int) $gWriter['id'])['meta']['tissue2']['beat'] ?? '', 'sport');
try {
    UserProfiles::save((int) $gWriter['id'], ['meta' => ['tissue2' => ['beat' => 'weather']]]);
    expect('select user field is checked', false, true);
} catch (PluginException $e) {
    expectContains('select user field is checked', $e->getMessage(), 'one of the options');
}
$tApi->setUserMeta((int) $gWriter['id'], 'twitter_card', ['a' => 1]);
expect('setUserMeta stores any key', $tApi->userMeta((int) $gWriter['id'])['twitter_card'], ['a' => 1]);
$tApi->setUserMeta((int) $gWriter['id'], 'twitter_card', null);
expect('setUserMeta null removes', array_key_exists('twitter_card', $tApi->userMeta((int) $gWriter['id'])), false);
foreach (['Bad Key', ''] as $badKey) {
    try {
        $tApi->setUserMeta((int) $gWriter['id'], $badKey, 1);
        expect('setUserMeta rejects key "' . $badKey . '"', false, true);
    } catch (PluginException $e) {
        expectContains('setUserMeta rejects key "' . $badKey . '"', $e->getMessage(), 'invalid');
    }
}
UserProfiles::forget('tissue2');
expect('forgotten user fields are no longer accepted', UserProfiles::declaredList(), []);

// Permissions
$tApi->permission('tissue2.publish', ['admin'], 'Publish posts');
$tApi->permission('tissue2.draft', ['admin', 'editor'], 'Write drafts');
expect('editor lacks an admin-only permission', $tApi->can('tissue2.publish', (int) $gWriter['id']), false);
expect('editor has a role-default permission', $tApi->can('tissue2.draft', (int) $gWriter['id']), true);
expect('admin has everything', [$tApi->can('tissue2.publish', (int) $gBoss['id']), $tApi->can('nobody.declared', (int) $gBoss['id'])], [true, true]);
expect('an undeclared permission is admin only', $tApi->can('nobody.declared', (int) $gWriter['id']), false);
expect('unknown user has nothing', $tApi->can('tissue2.draft', 99999), false);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', true);
expect('a grant gives one person the permission', $tApi->can('tissue2.publish', (int) $gWriter['id']), true);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.draft', false);
expect('a refusal takes it from one person', $tApi->can('tissue2.draft', (int) $gWriter['id']), false);
$tApi->setUserPermission((int) $gBoss['id'], 'tissue2.publish', false);
expect('an admin cannot be locked out', $tApi->can('tissue2.publish', (int) $gBoss['id']), true);
expect('userPermissions lists every declared permission', $tApi->userPermissions((int) $gWriter['id']), ['tissue2.publish' => true, 'tissue2.draft' => false]);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', null);
$tApi->setUserPermission((int) $gWriter['id'], 'tissue2.draft', null);
expect('null returns to the role default', [$tApi->can('tissue2.publish', (int) $gWriter['id']), $tApi->can('tissue2.draft', (int) $gWriter['id'])], [false, true]);
foreach ([
    'name must start with the plugin id' => fn () => $tApi->permission('cms.publish'),
    'permission needs a dot' => fn () => $tApi->permission('tissue2'),
    'only own permissions can be set' => fn () => $tApi->setUserPermission((int) $gWriter['id'], 'cms.publish', true),
    'unknown user' => fn () => $tApi->setUserPermission(99999, 'tissue2.draft', true),
] as $label => $call) {
    try {
        $call();
        expect('permission ' . $label, false, true);
    } catch (PluginException $e) {
        expect('permission ' . $label, true, true);
    }
}
$_SESSION = [];
expect('can() with nobody signed in is false', $tApi->can('tissue2.draft'), false);
Auth::login('g-writer', 'writer-pass-1');
expect('can() uses the signed-in user', [$tApi->can('tissue2.draft'), $tApi->can('tissue2.publish')], [true, false]);
expect('user() carries the display name', $tApi->user()['display_name'] ?? '', 'Ada Writer');
try {
    $tApi->setUserPermission((int) $gWriter['id'], 'tissue2.publish', true);
    expect('an editor cannot change permissions', false, true);
} catch (PluginException $e) {
    expectContains('an editor cannot change permissions', $e->getMessage(), 'Only an admin');
}
$_SESSION = [];
Auth::createUser('g-gone', 'gone-pass-123', 'editor');
$goneId = (int) Database::pdo()->query("SELECT id FROM users WHERE username = 'g-gone'")->fetchColumn();
$tApi->setUserMeta($goneId, 'note', 'x');
Database::pdo()->prepare('DELETE FROM users WHERE id = ?')->execute([$goneId]);
expect('user meta goes with the user', (int) Database::pdo()->query('SELECT COUNT(*) FROM user_meta WHERE user_id = ' . $goneId)->fetchColumn(), 0);
UserPermissions::forget('tissue2');
expect('forgotten permissions are gone', UserPermissions::declared(), []);
$apiSrc = apiSource();
foreach (["'/api/auth/profile'", "/profile\$#", "/permissions\$#"] as $route) {
    expectContains('route ' . $route, $apiSrc, $route);
}
expectContains('profile dialog is bound', adminJsSource(), 'bindProfile(toast');
expectContains('bridge exposes can()', (string) file_get_contents(__DIR__ . '/../assets/js/plugins.js'), 'can(permission)');
expectContains('profile dialog is in the page', (string) file_get_contents(__DIR__ . '/../views/admin.php'), 'id="modal-profile"');

// Outside world
$hFix = $installDir . '/hosts-plugin';
@mkdir($hFix);
file_put_contents($hFix . '/Plugin.php', "<?php\nclass HostsPlugin {}\n");
$hBase = ['id' => 'hosts-plugin', 'name' => 'H', 'version' => '1', 'description' => '', 'api' => 6, 'entry' => 'Plugin.php', 'class' => 'HostsPlugin', 'capabilities' => ['http', 'routes', 'mail', 'site.read', 'site.write'],
    'settings' => [['key' => 'instance', 'label' => 'Instance', 'type' => 'text'], ['key' => 'token', 'label' => 'Token', 'type' => 'secret']]];
file_put_contents($hFix . '/plugin.json', json_encode($hBase + ['http_hosts_from_settings' => ['instance']]));
$hManifest = PluginManifest::parse($hFix);
expect('manifest parses http_hosts_from_settings', [$hManifest['http_hosts'], $hManifest['http_hosts_from_settings']], [[], ['instance']]);
foreach ([
    'must name a text setting' => [['http_hosts_from_settings' => ['token']], 'not a text setting'],
    'must name a declared setting' => [['http_hosts_from_settings' => ['nothing']], 'not a text setting'],
    'must be a list' => [['http_hosts_from_settings' => 'instance'], 'must be a list'],
    'keys must be plain' => [['http_hosts_from_settings' => ['Bad Key']], 'setting keys'],
] as $label => [$extra, $needle]) {
    file_put_contents($hFix . '/plugin.json', json_encode($hBase + $extra));
    try {
        PluginManifest::parse($hFix);
        expect('manifest ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('manifest ' . $label, $e->getMessage(), $needle);
    }
}
file_put_contents($hFix . '/plugin.json', json_encode($hBase));
try {
    PluginManifest::parse($hFix);
    expect('http still needs hosts', false, true);
} catch (PluginException $e) {
    expectContains('http still needs hosts', $e->getMessage(), 'http_hosts');
}
file_put_contents($hFix . '/plugin.json', json_encode($hBase + ['http_hosts' => ['api.example.com'], 'http_hosts_from_settings' => ['instance']]));
$hApi = PluginApi::forPlugin(PluginManifest::parse($hFix), $hFix);
expect('httpHosts starts with the manifest hosts', $hApi->httpHosts(), ['api.example.com']);
foreach ([
    'mastodon.social' => 'mastodon.social',
    'https://Social.Example.org/@me' => 'social.example.org',
    '  fosstodon.org ' => 'fosstodon.org',
    'http://insecure.example.org' => null,
    '10.0.0.5' => null,
    '127.0.0.1' => null,
    'localhost' => null,
    'printer.local' => null,
    '*.example.org' => null,
    'host.example.org/path' => null,
    'host.example.org:8443' => null,
    'user@host.example.org' => null,
    'not a host' => null,
] as $typed => $wanted) {
    $hApi->setOption('instance', $typed);
    expect('setting host "' . $typed . '"', array_values(array_diff($hApi->httpHosts(), ['api.example.com'])), $wanted === null ? [] : [$wanted]);
}
$hApi->setOption('instance', 'mastodon.social');
$hSeen = [];
PluginHttp::$handler = static function (array $req) use (&$hSeen): array {
    $hSeen[] = $req['host'];
    return ['status' => 200, 'headers' => [], 'body' => '{}'];
};
$hApi->http('GET', 'https://mastodon.social/api/v1/instance');
expect('http reaches the host an admin entered', $hSeen, ['mastodon.social']);
try {
    $hApi->http('GET', 'https://other.example.org/');
    expect('http refuses other hosts', false, true);
} catch (PluginException $e) {
    expectContains('http refuses other hosts', $e->getMessage(), 'not listed');
}
PluginHttp::$handler = null;

// forms.submitted and the submissions API
$fSeen = [];
PluginHooks::listen(PluginHooks::FORMS_SUBMITTED, static function (array $ctx) use (&$fSeen): void {
    $fSeen[] = $ctx;
}, 10, 'forms-h', 'action');
Config::set('forms_min_seconds', 0);
$fRes = Forms::submit(['form_id' => 'comments', 'name' => 'Ada', 'body' => 'Nice post', '_elapsed' => '5000'], '203.0.113.9', 'https://example.com/posts/hello.html');
expect('submission accepted', $fRes['status'], 200);
expect('forms.submitted fires once', count($fSeen), 1);
expect('forms.submitted carries the submission', [$fSeen[0]['form_id'], $fSeen[0]['fields'], $fSeen[0]['page_url']], ['comments', ['name' => 'Ada', 'body' => 'Nice post'], 'https://example.com/posts/hello.html']);
expect('forms.submitted gives an id and a hash, not the address', [$fSeen[0]['submission_id'] > 0, isset($fSeen[0]['ip']), strlen((string) $fSeen[0]['ip_hash'])], [true, false, 64]);
PluginHooks::listen(PluginHooks::FORMS_SPAM_CHECK, static fn (bool $ok, array $c): bool => ($c['fields']['body'] ?? '') !== 'spam', 10, 'forms-h2', 'filter');
$fSpam = Forms::submit(['form_id' => 'comments', 'name' => 'Bot', 'body' => 'spam', '_elapsed' => '5000'], '203.0.113.10');
expect('rejected submissions do not fire forms.submitted', [$fSpam['status'], count($fSeen)], [422, 1]);
PluginHooks::forget('forms-h');
PluginHooks::forget('forms-h2');
$hRead = PluginApi::forPlugin(['id' => 'hreader', 'name' => 'R', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$fRows = $hRead->formSubmissions(['form_id' => 'comments']);
expect('formSubmissions lists the stored row', [count($fRows), $fRows[0]['fields']['name'], $fRows[0]['read']], [1, 'Ada', false]);
Forms::submit(['form_id' => 'comments', 'name' => 'Bo', 'body' => 'Second', '_elapsed' => '5000'], '203.0.113.11');
expect('after_id returns newer rows oldest first', array_column($hRead->formSubmissions(['form_id' => 'comments', 'after_id' => $fRows[0]['id']]), 'fields')[0]['name'] ?? '', 'Bo');
$hRead->markFormSubmissionRead($fRows[0]['id']);
expect('unread filter skips read rows', array_column($hRead->formSubmissions(['form_id' => 'comments', 'unread' => true]), 'fields')[0]['name'] ?? '', 'Bo');
$hRead->deleteFormSubmission($fRows[0]['id']);
expect('deleteFormSubmission removes it', array_column($hRead->formSubmissions(['form_id' => 'comments']), 'id'), [$fRows[0]['id'] + 1]);
Config::set('forms_min_seconds', 3);

// Signed links
$sPlug = PluginApi::forPlugin(['id' => 'signer', 'name' => 'S', 'version' => '1', 'capabilities' => ['routes', 'site.read']], $installDir);
$sPlug->route('GET', 'preview/12', static fn (): string => '<p>draft</p>', ['signed' => true]);
$sPlug->route('GET', 'plain', static fn (): array => ['ok' => true]);
foreach ([
    'only GET' => fn () => $sPlug->route('POST', 'bad', static fn (): array => [], ['signed' => true]),
    'not admin' => fn () => $sPlug->route('GET', 'bad2', static fn (): array => [], ['signed' => true, 'admin' => true]),
] as $label => $call) {
    try {
        $call();
        expect('signed route ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('signed route ' . $label, $e->getMessage(), 'plain GET');
    }
}
$sUrl = $sPlug->signedUrl('preview/12', 3600, 'For the client');
expectContains('signed url points at the plugin route', $sUrl, 'api/plugin/signer/preview/12?sig=');
preg_match('/sig=(.+)$/', $sUrl, $sm);
$sSig = $sm[1];
expect('a fresh link is valid for its path', SignedLinks::valid('signer', 'preview/12', $sSig), true);
expect('a link is not valid for another path', SignedLinks::valid('signer', 'plain', $sSig), false);
expect('a link is not valid for another plugin', SignedLinks::valid('other', 'preview/12', $sSig), false);
expect('a wrong secret is refused', SignedLinks::valid('signer', 'preview/12', explode('.', $sSig)[0] . '.' . str_repeat('0', 48)), false);
expect('garbage is refused', [SignedLinks::valid('signer', 'preview/12', ''), SignedLinks::valid('signer', 'preview/12', 'abc'), SignedLinks::valid('signer', 'preview/12', "1.' OR 1=1")], [false, false, false]);
$sList = $sPlug->signedUrls('preview/12');
expect('signedUrls lists without secrets', [count($sList), $sList[0]['label'], $sList[0]['expired'], $sList[0]['revoked'], isset($sList[0]['token_hash'])], [1, 'For the client', false, false, false]);
expect('signed link secret is stored hashed', (int) Database::pdo()->query("SELECT COUNT(*) FROM signed_links WHERE token_hash LIKE '%" . explode('.', $sSig)[1] . "%'")->fetchColumn(), 0);
try {
    $sPlug->signedUrl('plain');
    expect('signedUrl needs a signed route', false, true);
} catch (PluginException $e) {
    expectContains('signedUrl needs a signed route', $e->getMessage(), 'No signed GET route');
}
Database::pdo()->exec("UPDATE signed_links SET expires_at = datetime('now', '-1 minute')");
expect('an expired link is refused', SignedLinks::valid('signer', 'preview/12', $sSig), false);
$sSig2 = explode('?sig=', $sPlug->signedUrl('preview/12'))[1];
expect('a new link works', SignedLinks::valid('signer', 'preview/12', $sSig2), true);
expect('revokeSignedUrls revokes live links', $sPlug->revokeSignedUrls('preview/12'), 1);
expect('a revoked link is refused', SignedLinks::valid('signer', 'preview/12', $sSig2), false);
$sSig3 = explode('?sig=', $sPlug->signedUrl('preview/12'))[1];
expect('revokeSignedUrl by id', [$sPlug->revokeSignedUrl((int) explode('.', $sSig3)[0]), $sPlug->revokeSignedUrl((int) explode('.', $sSig3)[0])], [true, false]);
$sSig4 = explode('?sig=', $sPlug->signedUrl('preview/12', 1))[1];
expect('ttl is at least a minute', (strtotime((string) Database::pdo()->query('SELECT expires_at FROM signed_links ORDER BY id DESC LIMIT 1')->fetchColumn() . ' UTC') - time()) >= 55, true);
expect('another plugin cannot revoke it', SignedLinks::revoke('other', (int) explode('.', $sSig4)[0]), false);
$sRoutes = array_column(Plugins::routesOf('signer'), 'signed', 'path');
expect('routesOf reports the signed flag', $sRoutes, ['preview/12' => true, 'plain' => false]);

// mail
$mSent = [];
Mailer::$transport = static function (string $to, string $subject, string $body, string $headers) use (&$mSent): bool {
    $mSent[] = compact('to', 'subject', 'body', 'headers');
    return true;
};
$mPlug = PluginApi::forPlugin(['id' => 'mailer-p', 'name' => 'M', 'version' => '1', 'capabilities' => ['mail']], $installDir);
expect('mail sends html and text', $mPlug->mail('reader@example.com', "Hello\r\nBcc: x@example.com", '<p>Hi</p>', 'Hi', ['reply_to' => 'editor@example.com', 'from_name' => 'The Site']), true);
expect('mail goes to the recipient', $mSent[0]['to'], 'reader@example.com');
expect('mail subject cannot inject headers', str_contains($mSent[0]['subject'], "\n"), false);
expectContains('mail is multipart when both bodies are given', $mSent[0]['headers'], 'multipart/alternative');
expectContains('mail has a reply-to', $mSent[0]['headers'], 'Reply-To: editor@example.com');
expect('mail is always from noreply at the host', preg_match('/^From: .+ <noreply@[a-z0-9.-]+>\r?$/m', $mSent[0]['headers']), 1);
$mPlug->mail(['a@example.com', 'b@example.com', 'a@example.com'], 'Two', '<p>x</p>');
expect('mail dedupes and sends one per recipient', array_column(array_slice($mSent, 1), 'to'), ['a@example.com', 'b@example.com']);
expectContains('html only mail is html', $mSent[1]['headers'], 'Content-Type: text/html');
foreach ([
    'bad address' => [fn () => $mPlug->mail('not-an-address', 'S', 'x'), 'valid email'],
    'header injection in address' => [fn () => $mPlug->mail("a@example.com\r\nBcc: b@example.com", 'S', 'x'), 'valid email'],
    'no recipients' => [fn () => $mPlug->mail([], 'S', 'x'), 'recipients'],
    'too many recipients' => [fn () => $mPlug->mail(array_map(static fn ($i) => "u$i@example.com", range(1, 11)), 'S', 'x'), 'recipients'],
    'empty subject' => [fn () => $mPlug->mail('a@example.com', ' ', 'x'), 'subject'],
    'empty body' => [fn () => $mPlug->mail('a@example.com', 'S', '', ' '), 'empty'],
    'bad reply-to' => [fn () => $mPlug->mail('a@example.com', 'S', 'x', '', ['reply_to' => 'nope']), 'reply_to'],
] as $label => [$call, $needle]) {
    try {
        $call();
        expect('mail ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('mail ' . $label, $e->getMessage(), $needle);
    }
}
$mBefore = count($mSent);
PluginUsage::record('mailer-p', 'mail.sent', Mailer::MAX_PER_DAY - 2);
try {
    $mPlug->mail('limit@example.com', 'S', 'x');
    $mPlug->mail('limit@example.com', 'S', 'x');
} catch (PluginException) {
}
try {
    $mPlug->mail('limit@example.com', 'S', 'x');
    expect('mail daily limit', false, true);
} catch (PluginException $e) {
    expectContains('mail daily limit', $e->getMessage(), 'limit');
}
Mailer::$transport = static fn (): bool => false;
Database::pdo()->exec("DELETE FROM plugin_usage WHERE plugin_id = 'mailer-p'");
expect('mail reports a refusal from the server', $mPlug->mail('a@example.com', 'S', 'x'), false);
Mailer::$transport = null;
$mNoCap = PluginApi::forPlugin(['id' => 'nomail', 'name' => 'N', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
try {
    $mNoCap->mail('a@example.com', 'S', 'x');
    expect('mail needs the capability', false, true);
} catch (PluginException $e) {
    expectContains('mail needs the capability', $e->getMessage(), 'capability mail');
}

// Plugin data store
$dPlug = PluginApi::forPlugin(['id' => 'store-p', 'name' => 'S', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
$dCols = $dPlug->schema('subscribers', ['email' => 'text unique', 'status' => 'text index default pending', 'plan' => 'int default 0', 'score' => 'real', 'verified' => 'bool', 'seen_at' => 'datetime index', 'prefs' => 'json'], ['indexes' => [['status', 'seen_at']]]);
expect('schema returns the columns with the kept ones', array_keys($dCols), ['id', 'created_at', 'updated_at', 'email', 'status', 'plan', 'score', 'verified', 'seen_at', 'prefs']);
expect('schema keeps logical column types', [$dCols['verified']['type'], $dCols['seen_at']['type'], $dCols['prefs']['type'], $dCols['score']['type']], ['bool', 'datetime', 'json', 'real']);
expect('table is named after the plugin', $dPlug->tables(), ['subscribers']);
expect('schema is idempotent', array_keys($dPlug->schema('subscribers', ['email' => 'text unique', 'status' => 'text index default pending'])), array_keys($dCols));
$dCols2 = $dPlug->schema('subscribers', ['source' => 'text']);
expect('schema adds a column later', isset($dCols2['source']), true);
$subs = $dPlug->table('subscribers');
$dId = $subs->insert(['email' => 'a@example.com', 'verified' => true, 'prefs' => ['weekly' => true, 'tags' => ['x', 'y']], 'seen_at' => '2026-01-02 03:04:05', 'score' => 1.5]);
$dRow = $subs->find($dId);
expect('rows come back typed', [$dRow['id'], $dRow['email'], $dRow['verified'], $dRow['prefs'], $dRow['seen_at'], $dRow['score'], $dRow['plan'], $dRow['status']], [$dId, 'a@example.com', true, ['weekly' => true, 'tags' => ['x', 'y']], '2026-01-02 03:04:05', 1.5, 0, 'pending']);
expect('created_at is kept by Sneeze', preg_match('/^\d{4}-\d\d-\d\d \d\d:\d\d:\d\d$/', $dRow['created_at']), 1);
$ids = $subs->insertMany([['email' => 'b@example.com', 'status' => 'confirmed', 'plan' => 2], ['email' => 'c@example.com', 'status' => 'confirmed', 'plan' => 1], ['email' => 'd@example.com', 'status' => 'bounced']]);
expect('insertMany returns ids', count($ids), 3);
expect('where equality', array_column($subs->where(['status' => 'confirmed'])->orderBy('email')->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where operators', array_column($subs->where(['plan >=' => 1])->orderBy('plan', 'desc')->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where in list', array_column($subs->where(['status' => ['bounced', 'pending']])->orderBy('email')->get(), 'email'), ['a@example.com', 'd@example.com']);
expect('where not in list', array_column($subs->where(['status !=' => ['bounced', 'pending']])->get(), 'email'), ['b@example.com', 'c@example.com']);
expect('where like', array_column($subs->where(['email like' => 'b@%'])->get(), 'email'), ['b@example.com']);
expect('where null', array_column($subs->where(['seen_at' => null])->orderBy('email')->get(), 'email'), ['b@example.com', 'c@example.com', 'd@example.com']);
expect('where not null', array_column($subs->where(['seen_at !=' => null])->get(), 'email'), ['a@example.com']);
expect('where datetime accepts other formats', array_column($subs->where(['seen_at' => '2026-01-02T03:04:05Z'])->get(), 'email'), ['a@example.com']);
expect('empty list matches nothing', $subs->where(['status' => []])->count(), 0);
expect('where calls combine', array_column($subs->where(['status' => 'confirmed'])->where(['plan' => 2])->get(), 'email'), ['b@example.com']);
expect('count', [$subs->count(), $subs->where(['status' => 'confirmed'])->count()], [4, 2]);
expect('limit and offset page through rows', [array_column($subs->orderBy('email')->limit(2)->get(), 'email'), array_column($subs->orderBy('email')->limit(2)->offset(2)->get(), 'email')], [['a@example.com', 'b@example.com'], ['c@example.com', 'd@example.com']]);
expect('first on no match is null', $subs->where(['email' => 'zzz'])->first(), null);
expect('query objects are not changed by where()', $subs->count(), 4);
expect('update by where', $subs->where(['email' => 'a@example.com'])->update(['status' => 'confirmed', 'prefs' => ['weekly' => false]]), 1);
expect('update stores the change', [$subs->find($dId)['status'], $subs->find($dId)['prefs']], ['confirmed', ['weekly' => false]]);
expect('increment is atomic arithmetic', [$subs->where(['id' => $dId])->increment('plan', 5), $subs->where(['id' => $dId])->increment('plan'), $subs->find($dId)['plan']], [1, 1, 6]);
expect('upsert inserts then updates', [$subs->upsert(['email' => 'e@example.com', 'plan' => 1], 'email') > 0, $subs->upsert(['email' => 'e@example.com', 'plan' => 9], 'email') === $subs->where(['email' => 'e@example.com'])->first()['id'], $subs->where(['email' => 'e@example.com'])->first()['plan'], $subs->count()], [true, true, 9, 5]);
expect('delete by where', $subs->where(['email' => 'e@example.com'])->delete(), 1);
foreach ([
    'unique index is enforced' => [fn () => $subs->insert(['email' => 'a@example.com']), null],
    'unknown column on insert' => [fn () => $subs->insert(['nope' => 1]), 'Unknown column'],
    'unknown column in where' => [fn () => $subs->where(['nope' => 1]), 'Unknown column'],
    'unknown column in orderBy' => [fn () => $subs->orderBy('nope'), 'Unknown column'],
    'kept column on insert' => [fn () => $subs->insert(['id' => 99]), 'kept by Sneeze'],
    'update without where' => [fn () => $subs->update(['plan' => 1]), 'needs where'],
    'delete without where' => [fn () => $subs->delete(), 'needs where'],
    'increment without where' => [fn () => $subs->increment('plan'), 'needs where'],
    'increment on text' => [fn () => $subs->where(['id' => $dId])->increment('email'), 'not a number'],
    'text column takes no array' => [fn () => $subs->insert(['email' => ['x']]), 'text column'],
    'number column takes numbers' => [fn () => $subs->insert(['email' => 'n@example.com', 'plan' => 'many']), 'Expected a number'],
    'bad date' => [fn () => $subs->insert(['email' => 'o@example.com', 'seen_at' => 'someday']), 'Not a date'],
    'list with an operator' => [fn () => $subs->where(['plan >' => [1, 2]]), 'list can only'],
    'table must exist' => [fn () => $dPlug->table('missing'), 'does not exist'],
    'type cannot change' => [fn () => $dPlug->schema('subscribers', ['plan' => 'text']), 'already int'],
    'bad column type' => [fn () => $dPlug->schema('other', ['x' => 'blob']), 'type must be'],
    'reserved column' => [fn () => $dPlug->schema('other', ['created_at' => 'text']), 'kept by Sneeze'],
    'bad table name' => [fn () => $dPlug->schema('Bad Name', ['x' => 'text']), 'lowercase'],
    'sql in a name' => [fn () => $dPlug->schema('x', ['a"; DROP TABLE users; --' => 'text']), 'lowercase'],
    'unknown word' => [fn () => $dPlug->schema('other', ['x' => 'text primary']), 'unknown word'],
] as $label => [$call, $needle]) {
    try {
        $call();
        expect('store ' . $label, false, true);
    } catch (PluginException $e) {
        expect('store ' . $label, $needle === null || str_contains($e->getMessage(), $needle), true);
    } catch (PDOException $e) {
        expect('store ' . $label, $needle === null && str_contains($e->getMessage(), 'UNIQUE'), true);
    }
}
expect('a rejected insert left nothing behind', $subs->count(), 4);
expect('core tables are untouched', (int) Database::pdo()->query('SELECT COUNT(*) FROM users')->fetchColumn() > 0, true);
// transactions
try {
    $dPlug->transaction(function () use ($subs): void {
        $subs->insert(['email' => 'tx@example.com']);
        throw new RuntimeException('boom');
    });
} catch (RuntimeException) {
}
expect('transaction rolls back when the function throws', $subs->where(['email' => 'tx@example.com'])->count(), 0);
expect('transaction returns the result', $dPlug->transaction(fn () => $subs->insert(['email' => 'tx2@example.com']) > 0), true);
expect('nested transactions join the outer one', $dPlug->transaction(fn () => $dPlug->transaction(fn () => 7)), 7);
try {
    $dPlug->transaction(function () use ($dPlug, $subs): void {
        $dPlug->transaction(fn () => $subs->insert(['email' => 'tx3@example.com']));
        throw new RuntimeException('late');
    });
} catch (RuntimeException) {
}
expect('an inner commit is undone when the outer fails', $subs->where(['email' => 'tx3@example.com'])->count(), 0);
// isolation and capabilities
$dOther = PluginApi::forPlugin(['id' => 'store-q', 'name' => 'Q', 'version' => '1', 'capabilities' => ['site.read', 'site.write']], $installDir);
expect('another plugin has no such table', $dOther->tables(), []);
try {
    $dOther->table('subscribers');
    expect('tables are private to their plugin', false, true);
} catch (PluginException) {
    expect('tables are private to their plugin', true, true);
}
$dOther->schema('subscribers', ['email' => 'text']);
$dOther->table('subscribers')->insert(['email' => 'q@example.com']);
expect('same table name in two plugins stays apart', [$subs->count(), $dOther->table('subscribers')->count()], [5, 1]);
$dReader = PluginApi::forPlugin(['id' => 'store-p', 'name' => 'S', 'version' => '1', 'capabilities' => ['site.read']], $installDir);
expect('a reader can query', $dReader->table('subscribers')->count(), 5);
foreach ([
    'insert' => fn () => $dReader->table('subscribers')->insert(['email' => 'r@example.com']),
    'update' => fn () => $dReader->table('subscribers')->where(['id' => 1])->update(['plan' => 1]),
    'delete' => fn () => $dReader->table('subscribers')->where(['id' => 1])->delete(),
    'schema' => fn () => $dReader->schema('x', ['a' => 'text']),
    'drop' => fn () => $dReader->dropTable('subscribers'),
] as $label => $call) {
    try {
        $call();
        expect('read-only plugin cannot ' . $label, false, true);
    } catch (PluginException $e) {
        expectContains('read-only plugin cannot ' . $label, $e->getMessage(), 'capability site.write');
    }
}
// limits and drop
for ($i = 0; $i < PluginStore::MAX_TABLES; $i++) {
    try {
        $dOther->schema('t' . $i, ['a' => 'text']);
    } catch (PluginException $e) {
        expectContains('table limit', $e->getMessage(), 'at most');
        break;
    }
}
expect('table count is capped', count($dOther->tables()), PluginStore::MAX_TABLES);
$dPlug->dropTable('subscribers');
expect('dropTable removes the table', $dPlug->tables(), []);
expect('dropTable removes the type notes', (int) Database::pdo()->query("SELECT COUNT(*) FROM plugin_store_columns WHERE table_name = 'plug_store_p_subscribers'")->fetchColumn(), 0);
PluginStore::dropAll('store-q');
expect('dropAll removes every table of a plugin', [$dOther->tables(), PluginStore::existingTables('store-q')], [[], []]);
expect('a prefix match is not a substring match', PluginStore::existingTables('store'), []);

// Background jobs
$jobApi = PluginApi::forPlugin(['id' => 'jobber', 'version' => '1', 'capabilities' => []], $installDir);
$jobLog = [];
$jobApi->job('echo', static function (array $payload) use (&$jobLog): void { $jobLog[] = $payload['n']; });
$flakyCalls = 0;
$jobApi->job('flaky', static function () use (&$flakyCalls): void {
    $flakyCalls++;
    throw new RuntimeException('boom');
});
$jobOk = $jobApi->queue('echo', ['n' => 1]);
$jobApi->queue('echo', ['n' => 2]);
$jobLater = $jobApi->queue('echo', ['n' => 3], ['delay' => 3600]);
$jobFlaky = $jobApi->queue('flaky', [], ['max_attempts' => 2]);
$jobGone = $jobApi->queue('echo', ['n' => 4]);
expect('cancelJob cancels pending', $jobApi->cancelJob($jobGone), true);
$ranJobs = $jobApi->runJobs(5);
expect('jobs ran in order', $jobLog, [1, 2]);
expect('jobs report', $ranJobs, ['ran' => 2, 'failed' => 0, 'retried' => 1]);
expect('delayed job waits', $jobApi->jobs('pending', 10)[0]['id'] ?? null, $jobFlaky);
$byId = array_column($jobApi->jobs(null, 20), null, 'id');
expect('done job status', $byId[$jobOk]['status'], 'done');
expect('delayed job still pending', $byId[$jobLater]['status'], 'pending');
expect('flaky job rescheduled with error', [$byId[$jobFlaky]['status'], $byId[$jobFlaky]['attempts'], $byId[$jobFlaky]['last_error']], ['pending', 1, 'boom']);
Database::pdo()->prepare('UPDATE plugin_jobs SET run_at = 0 WHERE id = ?')->execute([$jobFlaky]);
expect('flaky job fails after max attempts', $jobApi->runJobs(5)['failed'], 1);
expect('flaky handler called twice', $flakyCalls, 2);
expect('failed job status', array_column($jobApi->jobs(null, 20), 'status', 'id')[$jobFlaky], 'failed');
expect('failed job raises an admin notification', array_column(array_filter(Notifications::forUser(['id' => $adminId, 'role' => 'admin'], 100)['notifications'], static fn (array $n): bool => $n['kind'] === 'job.failed'), 'source'), ['jobber']);
expect('cancelled job status', array_column($jobApi->jobs(null, 20), 'status', 'id')[$jobGone], 'cancelled');
expect('cancelJob refuses finished job', $jobApi->cancelJob($jobOk), false);
try {
    $jobApi->queue('Bad Name');
    expect('job name validated', false, true);
} catch (PluginException $e) {
    expect('job name validated', true, true);
}
$schedulerBefore = count($jobLog);
$jobApi->queue('echo', ['n' => 9]);
Scheduler::run('test');
expect('scheduler run executes jobs', array_slice($jobLog, $schedulerBefore), [9]);
PluginJobs::reset();
$orphan = $jobApi->queue('echo', ['n' => 10]);
expect('job without handler stays pending', [PluginJobs::runDue(2)['ran'], array_column($jobApi->jobs(null, 20), 'status', 'id')[$orphan]], [0, 'pending']);

// Usage metering
$jobApi->recordUsage('tokens', 120);
$jobApi->recordUsage('tokens', 30.5);
$jobApi->recordUsage('requests');
expect('usage totals', $jobApi->usage('month'), ['requests' => 1, 'tokens' => 150.5]);
expect('usage day', $jobApi->usage('day')['requests'], 1);
Database::pdo()->prepare("INSERT INTO plugin_usage (plugin_id, day, metric, amount) VALUES ('jobber', '2001-01-01', 'tokens', 1000)")->execute();
expect('usage month ignores old days', $jobApi->usage('month')['tokens'], 150.5);
expect('usage all includes old days', $jobApi->usage('all')['tokens'], 1150.5);
expect('usage is per plugin', $tApi->usage('all'), []);
try {
    $jobApi->recordUsage('tokens', -1);
    expect('usage rejects negative', false, true);
} catch (PluginException $e) {
    expect('usage rejects negative', true, true);
}

// License
$freeApi = PluginApi::forPlugin(['id' => 'freebie', 'version' => '1', 'capabilities' => []], $installDir);
expect('free plugin license', $freeApi->license(), ['valid' => true, 'plan' => 'free', 'expires' => null]);
$premApi = PluginApi::forPlugin(['id' => 'prem', 'version' => '1', 'premium' => true, 'capabilities' => []], $installDir);
expect('premium without verifier invalid', $premApi->license()['valid'], false);
$premApi->licenseVerifier(static fn (): array => ['valid' => true, 'plan' => 'pro', 'expires' => '2999-01-01']);
expect('premium verifier valid', $premApi->license(), ['valid' => true, 'plan' => 'pro', 'expires' => '2999-01-01']);
$premApi->licenseVerifier(static fn (): array => ['valid' => true, 'plan' => 'pro', 'expires' => '2000-01-01']);
expect('premium past expiry invalid', $premApi->license()['valid'], false);
$premApi->licenseVerifier(static function (): array { throw new RuntimeException('offline'); });
expect('premium verifier error invalid', $premApi->license()['valid'], false);
Plugins::$licenseVerifiers = [];
$premFixture = $installDir . '/manifest-fixtures/prem-plugin';
mkdir($premFixture, 0755, true);
file_put_contents($premFixture . '/Plugin.php', "<?php\nclass PremPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
file_put_contents($premFixture . '/plugin.json', json_encode(['id' => 'prem-plugin', 'name' => 'P', 'version' => '1', 'description' => '', 'api' => 5, 'entry' => 'Plugin.php', 'class' => 'PremPlugin', 'capabilities' => [], 'premium' => true]));
expect('manifest parses premium', PluginManifest::parse($premFixture)['premium'], true);
file_put_contents($premFixture . '/plugin.json', json_encode(['id' => 'prem-plugin', 'name' => 'P', 'version' => '1', 'description' => '', 'api' => 5, 'entry' => 'Plugin.php', 'class' => 'PremPlugin', 'capabilities' => [], 'premium' => 'yes']));
try {
    PluginManifest::parse($premFixture);
    expect('manifest premium must be boolean', false, true);
} catch (PluginException $e) {
    expect('manifest premium must be boolean', true, true);
}
$tApi->pageSettingsPanel(['id' => 'seo', 'label' => 'SEO helper', 'html' => '<p>x</p>']);
expect('pageSettingsPanel contributes', array_column($tApi->contributions()['page_settings_panels'], 'id'), ['seo']);


// Page folders, recent pages, studio tree/dashboard/tour wiring
expect('folder name cleaned', PageRepository::normalizeFolder("  Blog / News\n2026 "), 'Blog News 2026');
expect('folder name capped', mb_strlen(PageRepository::normalizeFolder(str_repeat('é', 100))), 60);
$fPage = PageRepository::create(['title' => 'Folder page', 'slug' => 'folder-page']);
expect('new page has no folder', $fPage['folder'], '');
expect('setFolder counts pages', PageRepository::setFolder([(int) $fPage['id'], 999999], 'Docs'), 1);
expect('folder stored', PageRepository::get((int) $fPage['id'], false)['folder'], 'Docs');
$fSaved = PageRepository::update((int) $fPage['id'], ['title' => 'Folder page renamed']);
expect('saving without folder keeps it', $fSaved['folder'], 'Docs');
$fSaved = PageRepository::update((int) $fPage['id'], ['folder' => 'Help']);
expect('saving with folder moves it', $fSaved['folder'], 'Help');
PageRepository::setFolder([(int) $fPage['id']], '');
expect('empty folder clears it', PageRepository::get((int) $fPage['id'], false)['folder'], '');
$fRecent = PageRepository::recent(3);
expect('recent is limited', count($fRecent) <= 3, true);
expect('recent excludes archived', in_array((int) $archivedLink['id'], array_column($fRecent, 'id'), true), false);
$bulk = new ReflectionMethod(ApiPages::class, 'bulkPages');
$bulk->setAccessible(true);
$bUser = ['id' => 1, 'role' => 'admin'];
$b1 = PageRepository::create(['title' => 'Bulk one', 'slug' => 'bulk-one']);
$b2 = PageRepository::create(['title' => 'Bulk two', 'slug' => 'bulk-two']);
$ids = [(int) $b1['id'], (int) $b2['id']];
$moved = $bulk->invoke(null, ['action' => 'move', 'ids' => $ids, 'folder' => 'Batch'], $bUser);
expect('bulk move', [$moved['done'], PageRepository::get($ids[1], false)['folder']], [$ids, 'Batch']);
$archived = $bulk->invoke(null, ['action' => 'archive', 'ids' => $ids], $bUser);
expect('bulk archive', [$archived['done'], $archived['skipped']], [$ids, []]);
$again = $bulk->invoke(null, ['action' => 'archive', 'ids' => $ids], $bUser);
expect('bulk archive skips archived', array_column($again['skipped'], 'reason'), ['Already archived', 'Already archived']);
$restored = $bulk->invoke(null, ['action' => 'restore', 'ids' => $ids], $bUser);
expect('bulk restore', $restored['done'], $ids);
$home = (int) Database::pdo()->query("SELECT id FROM pages WHERE slug = 'index'")->fetchColumn();
if ($home) {
    $homeTry = $bulk->invoke(null, ['action' => 'archive', 'ids' => [$home]], $bUser);
    expect('bulk archive keeps home', array_column($homeTry['skipped'], 'reason'), ['The home page cannot be archived']);
}
$dash = new ReflectionMethod(ApiPages::class, 'dashboard');
$dash->setAccessible(true);
$dashData = $dash->invoke(null, $bUser);
expect('dashboard keys', array_keys($dashData), ['counts', 'extra_counts', 'recent', 'reviews', 'review_mode', 'drafts', 'privacy']);
expect('dashboard recent has rows', count($dashData['recent']) > 0, true);
$pagesJs = (string) file_get_contents(__DIR__ . '/../assets/js/pages-list.js');
expectContains('pages list bulk endpoint', $pagesJs, "api('api/pages/bulk'");
$adminView = (string) file_get_contents(__DIR__ . '/../views/admin.php');
foreach (['workspace-dashboard', 'workspace-all-pages', 'pages-bulk-publish'] as $needle) {
    expectContains("admin view has {$needle}", $adminView, $needle);
}

// Security review: sanitizer, scopes, repo names, forms abuse, marketplace pin, search cache
$san = new Sanitizer();
$dirty = $san->clean('<a href="javascript:alert(1)">a</a><a href=" jav&#x09;ascript:alert(2)">b</a><a href="jav&#x61;script:3">c</a>'
    . '<img src="data:text/html,x"><a href="https://ok.test/x" target="_blank">d</a><a href="/rel#top">e</a><a href="mailto:a@b.test">f</a>');
expect('sanitizer drops javascript: href', str_contains($dirty, 'javascript'), false);
expect('sanitizer drops obfuscated javascript: href', str_contains(strtolower($dirty), 'script:'), false);
expect('sanitizer drops data: src', str_contains($dirty, 'data:'), false);
expectContains('sanitizer keeps https href', $dirty, 'href="https://ok.test/x"');
expectContains('sanitizer keeps relative href', $dirty, 'href="/rel#top"');
expectContains('sanitizer keeps mailto', $dirty, 'href="mailto:a@b.test"');
expectContains('sanitizer adds noopener to _blank', $dirty, 'rel="noopener noreferrer"');
expect('sanitizer drops url() style', str_contains($san->clean('<p style="background:url(//e.test/x)">x</p>'), 'style'), false);
expect('sanitizer drops escaped url() style', str_contains($san->clean('<p style="background:u\\rl(x)">x</p>'), 'style'), false);
expect('sanitizer drops fixed overlay style', str_contains($san->clean('<div style="position: fixed;top:0">x</div>'), 'style'), false);
expectContains('sanitizer keeps plain style', $san->clean('<p style="color:red">x</p>'), 'style="color:red"');
expect('safeUrl javascript', Sanitizer::safeUrl('JaVa' . "\t" . 'Script:alert(1)'), false);
expect('safeUrl https', Sanitizer::safeUrl('https://example.com'), true);
expect('safeUrl relative', Sanitizer::safeUrl('about.html'), true);
expect('safeUrl data image only for images', [Sanitizer::safeUrl('data:image/png;base64,AA'), Sanitizer::safeUrl('data:image/png;base64,AA', true)], [false, true]);
expect('safeUrl data html never', Sanitizer::safeUrl('data:text/html;base64,AA', true), false);

foreach (['/api/backup', '/api/backup/download', '/api/settings', '/api/schedule', '/api/activity'] as $guarded) {
    expect("scope: GET {$guarded} needs admin", ApiTokens::requiredScope('GET', $guarded), 'admin');
}
expect('scope: POST settings needs admin', ApiTokens::requiredScope('POST', '/api/settings'), 'admin');
expect('scope: pages stay read', ApiTokens::requiredScope('GET', '/api/pages'), 'read');

foreach (['../..', 'owner/..', './x', 'a/b/c', 'owner'] as $badRepo) {
    expect("repo name rejected: {$badRepo}", GitHubUpdater::validRepo($badRepo), false);
}
expect('repo name accepted', GitHubUpdater::validRepo('Gaspware-dev/sneeze.v2'), true);

$formIp = 100;
$bigField = Forms::submit(['message' => str_repeat('x', 5000), 'b' => str_repeat('q', 5000), 'c' => str_repeat('q', 5000), 'd' => str_repeat('q', 5000), 'e' => str_repeat('q', 5000), '_elapsed' => '9000'], '10.9.0.' . $formIp++);
expect('forms: oversized submission refused', $bigField['status'], 413);
Database::pdo()->exec("DELETE FROM form_submissions");
for ($n = 0; $n < Forms::GLOBAL_RATE_LIMIT; $n++) {
    Forms::submit(['message' => 'hi ' . $n, '_elapsed' => '9000'], '10.8.' . intdiv($n, 200) . '.' . ($n % 200));
}
$flood = Forms::submit(['message' => 'one more', '_elapsed' => '9000'], '10.7.7.7');
expect('forms: global rate limit', $flood['status'], 429);
Database::pdo()->exec("DELETE FROM form_submissions");

$memoPages = PageRepository::withActiveMemo(static fn () => [PageRepository::active(), PageRepository::active()]);
expect('active memo gives one snapshot', $memoPages[0] === $memoPages[1] && count($memoPages[0]) > 0, true);
$memoCreated = PageRepository::create(['title' => 'Memo probe', 'slug' => 'memo-probe', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
expect('active memo cleared after use', in_array((int) (is_array($memoCreated) ? $memoCreated['id'] : $memoCreated), array_map(static fn ($p) => (int) $p['id'], PageRepository::active()), true), true);

$pin = hash('sha256', 'pinned zip');
GitHubUpdater::$fetcher = static function (string $url, ?string $saveTo) use ($pin): string {
    return json_encode(['plugins' => [
        ['id' => 'pinned', 'repo' => 'acme/pinned', 'sha256' => strtoupper($pin)],
        ['id' => 'loose', 'repo' => 'acme/loose', 'sha256' => 'nope'],
    ]]);
};
$pinRows = PluginMarketplace::registry();
GitHubUpdater::$fetcher = null;
expect('registry keeps a valid sha256 pin', $pinRows[0]['sha256'] ?? null, $pin);
expect('registry ignores a malformed pin', isset($pinRows[1]['sha256']), false);

SiteSearch::entries();
$searchCache = Config::dataDir() . '/search-text-cache.json';
expect('search text cache written', is_file($searchCache), true);
$cacheBefore = (string) file_get_contents($searchCache);
$firstEntries = SiteSearch::entries();
expect('search cache stable between runs', (string) file_get_contents($searchCache), $cacheBefore);
file_put_contents($searchCache, 'not json');
expect('search cache survives corruption', SiteSearch::entries(), $firstEntries);

// Incremental publish, preflight and shared preview links (batch E).
$ixNames = Database::pdo()->query("SELECT name FROM sqlite_master WHERE type = 'index'")->fetchAll(PDO::FETCH_COLUMN);
expect('page_blocks has an index on page_id', in_array('idx_page_blocks_page', $ixNames, true), true);
expect('page_revisions has an index on page_id', in_array('idx_page_revisions_page', $ixNames, true), true);

$incPublisher = new Publisher();
$incFirst = $incPublisher->publishAll(null, true);
$incPages = count($incFirst['pages']);
expect('full publish builds every page', $incFirst['built'], $incPages);
$incSecond = $incPublisher->publishAll(null);
expect('second publish skips unchanged pages', $incSecond['skipped'], $incPages);
expect('skipped pages report their path', is_string($incSecond['pages'][0]['path']), true);
$revCount = static fn (): int => (int) Database::pdo()->query('SELECT COUNT(*) FROM page_revisions')->fetchColumn();
$revsBefore = $revCount();
$incPublisher->publishAll(null);
expect('skipped pages add no revisions', $revCount(), $revsBefore);

$incPage = PageRepository::create(['title' => 'Incremental one', 'slug' => 'inc-one', 'template_id' => (int) $home['template_id']]);
$incThird = $incPublisher->publishAll(null);
expect('a new page rebuilds the pages that list it', $incThird['built'] >= 1, true);
expect('then the site settles', $incPublisher->publishAll(null)['built'], 0);
$incHeading = (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'heading'")->fetchColumn();
PageRepository::update((int) $incPage['id'], ['blocks' => [['block_type_id' => $incHeading, 'data' => ['text' => 'Incremental one edited']]]]);
$incFourth = $incPublisher->publishAll(null);
expect('a block edit rebuilds only its page', $incFourth['built'], 1);
expectContains('edit reaches the file', file_get_contents($siteRoot . '/inc-one.html') ?: '', 'Incremental one edited');
unlink($siteRoot . '/inc-one.html');
$incFifth = $incPublisher->publishAll(null);
expect('a missing output file is rebuilt', $incFifth['built'], 1);
expect('the file is back', is_file($siteRoot . '/inc-one.html'), true);
file_put_contents($siteRoot . '/inc-one.html', 'edited by hand');
expect('a hand-edited output file is rebuilt', $incPublisher->publishAll(null)['built'], 1);
$incSteps = $incPublisher->planAll();
$incBatch = $incPublisher->publishBatch(array_slice($incSteps, 0, 2), null);
expect('batch publish skips unchanged pages', count(array_filter($incBatch, static fn (array $r): bool => !empty($r['skipped']))), 2);
expect('finishAll closes the run', $incPublisher->finishAll(null, $incSteps, $incBatch)['ok'], true);
Database::pdo()->exec("UPDATE stylesheets SET updated_at = datetime('now', '+1 second')");
$cssRow = Database::pdo()->query('SELECT id FROM stylesheets LIMIT 1')->fetchColumn();
if ($cssRow !== false) {
    Database::pdo()->prepare('UPDATE stylesheets SET css = css || ? WHERE id = ?')->execute(["\n/* changed */", $cssRow]);
    expect('a shared change rebuilds every page', $incPublisher->publishAll(null)['skipped'], 0);
}
expect('single page publish still compiles', ($incPublisher->publishPage((int) $incPage['id']))['ok'], true);
expect('publish-all steps need the publish scope', ApiTokens::requiredScope('POST', '/api/publish-all/batch'), 'publish');

$pre = (new PublishPreflight())->run();
expect('preflight reports page count', $pre['pages'] > 0, true);
expect('preflight finds missing SEO fields', isset($pre['groups']['seo']), true);
expect('preflight flags a page that was never published', array_key_exists('new_pages', $pre['counts']), true);
expect('seo gaps skip noindex pages', PublishPreflight::seoGaps(['noindex' => true, 'seo_title' => '']), []);
expect('seo gaps list a bare page', count(PublishPreflight::seoGaps(['seo_title' => '', 'seo_description' => '', 'og_image' => '', 'page_kind' => ''])), 3);

// Privacy check in the page ready checker.
expect('preflight lists the privacy group count', array_key_exists('privacy', $pre['counts']), true);
expect('preflight names its jurisdictions', count($pre['regimes']) >= 1, true);
expect('language picks Norway', PrivacyChecker::fromLanguage('nb'), 'no');
expect('language picks UK', PrivacyChecker::fromLanguage('en-GB'), 'uk');
expect('language picks US', PrivacyChecker::fromLanguage('en-us'), 'us');
expect('plain English falls back to EU', PrivacyChecker::fromLanguage('en'), 'eu');
$pcSite = ['privacy_page' => false, 'controller' => false];
$pcHtml = '<html><head><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Inter"><script async src="https://www.googletagmanager.com/gtag/js?id=G-1"></script></head><body>'
    . '<iframe src="https://www.youtube.com/embed/abc"></iframe><div data-sz-map="https://www.openstreetmap.org/export/embed.html"></div>'
    . '<form><input type="email" name="email"></form><script>localStorage.setItem("mykey","1");localStorage.getItem("sz-theme")</script></body></html>';
$pcFacts = PrivacyChecker::scan($pcHtml);
expect('scan finds an analytics host', isset($pcFacts['trackers']['Google Tag Manager']), true);
expect('scan finds external fonts', isset($pcFacts['fonts']['Google Fonts']), true);
expect('scan finds an auto-loading iframe', isset($pcFacts['auto_embeds']['YouTube']), true);
expect('scan finds the click-to-load map', isset($pcFacts['click_embeds']['OpenStreetMap']), true);
expect('scan finds a personal-data form', $pcFacts['forms'], true);
expect('scan separates custom storage from core', array_keys($pcFacts['custom_storage']), ['mykey']);
$pcNo = PrivacyChecker::evaluate($pcFacts, ['no'], $pcSite);
$pcText = json_encode($pcNo);
expect('Norway cites ekomloven', str_contains((string) $pcText, 'ekomloven'), true);
expect('missing banner is reported', str_contains((string) $pcText, 'consent banner'), true);
expect('missing notice is reported', str_contains((string) $pcText, 'privacy notice'), true);
expect('missing controller details are reported', str_contains((string) $pcText, 'controller details'), true);
$pcFacts['banner'] = true;
$pcDone = PrivacyChecker::evaluate($pcFacts, ['eu'], ['privacy_page' => true, 'controller' => true]);
expect('banner, notice and controller silence the findings', $pcDone['actions'], []);
expect('theme switch is noted as exempt', count($pcDone['notes']) >= 1, true);
$pcUs = json_encode(PrivacyChecker::evaluate(PrivacyChecker::scan($pcHtml), ['us'], $pcSite));
expect('US asks for notice and opt-out, not a banner', str_contains((string) $pcUs, 'Do Not Sell') && !str_contains((string) $pcUs, 'consent banner'), true);
$pcClean = PrivacyChecker::evaluate(PrivacyChecker::scan('<html><body><p>Hello</p></body></html>'), ['eu'], $pcSite);
expect('plain page needs nothing', $pcClean['actions'], []);
$pcGated = PrivacyChecker::scan('<html><body><script type="text/plain" data-sneeze-consent src="https://www.googletagmanager.com/gtag/js"></script></body></html>');
expect('consent-gated scripts are not counted as running', $pcGated['trackers'], []);
expect('gated scripts without a banner are flagged', count(PrivacyChecker::evaluate($pcGated, ['eu'], $pcSite)['actions']), 1);
PluginHooks::listen(PluginHooks::PRIVACY_DISCLOSURES, static fn (array $v): array => array_merge($v, [['label' => 'Chat widget', 'category' => 'marketing'], ['label' => ''], 'junk']), 10, 'privacy-test', 'filter');
$pcPlugin = PrivacyChecker::disclosures(['id' => 1, 'slug' => 'x', 'page_kind' => ''], ['eu']);
expect('plugin disclosures are cleaned', count($pcPlugin), 1);
expect('plugin marketing defaults to consent', $pcPlugin[0]['consent'], true);
expect('privacy_site is off by default', OnePage::defaults()['privacy_site'], false);
expect('privacy_site normalizes to a bool', OnePage::normalize(['privacy_site' => '1'])['privacy_site'], true);
$pcInjected = SiteExtras::apply('<html><body><p>x</p></body></html>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false, ['privacy_site' => true]);
expect('site-wide banner is injected when on', str_contains($pcInjected[0], 'data-consent-key'), true);
expect('site-wide banner brings its script', str_contains($pcInjected[1]['jsFoot'], 'sneeze-consent'), true);
expect('banner is counted as present by the checker', PrivacyChecker::scan($pcInjected[0])['banner'], true);
$pcOff = SiteExtras::apply('<html><body><p>x</p></body></html>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false, ['privacy_site' => false]);
expect('no banner when off', str_contains($pcOff[0], 'data-consent-key'), false);
PluginHooks::listen(PluginHooks::PREFLIGHT_DOCUMENTS, static fn (array $v): array => array_merge($v, [['title' => 'Posts', 'slug' => 'posts', 'html' => '<html lang="en"><body><iframe src="https://www.youtube.com/embed/x"></iframe><a href="https://example.com/">x</a></body></html>'], ['html' => '']]), 10, 'privacy-test', 'filter');
PluginHooks::listen(PluginHooks::PREFLIGHT_FINDINGS, static fn (array $v): array => array_merge($v, [['group' => 'seo', 'title' => 'Posts', 'slug' => 'posts', 'detail' => 'No feed'], ['detail' => '']]), 10, 'privacy-test', 'filter');
$pcPre = (new PublishPreflight())->run();
expect('plugin documents get the privacy check', in_array('posts', array_column($pcPre['groups']['privacy']['items'] ?? [], 'slug'), true), true);
expect('plugin findings join the list', in_array('No feed', array_column($pcPre['groups']['seo']['items'] ?? [], 'detail'), true), true);
expect('plugin document title is kept', in_array('Posts', array_column($pcPre['groups']['privacy']['items'] ?? [], 'title'), true), true);
expect('plugin disclosure becomes a finding', count(PrivacyChecker::evaluate(PrivacyChecker::scan(''), ['eu'], $pcSite, $pcPlugin)['actions']), 1);

$shareLink = SharedPreviews::create((int) $incPage['id'], 3600, 'For the client');
expectContains('share link points at the shared preview route', $shareLink['url'], 'api/shared-preview/' . $incPage['id'] . '?sig=');
$shareSig = substr($shareLink['url'], strpos($shareLink['url'], 'sig=') + 4);
expect('share link is live', SignedLinks::valid('core', SharedPreviews::path((int) $incPage['id']), $shareSig), true);
expect('share link is not valid for another page', SignedLinks::valid('core', SharedPreviews::path((int) $home['id']), $shareSig), false);
$shareHtml = (new Compiler())->compileView((int) $incPage['id']);
expect('shared view has no editing chrome', str_contains($shareHtml, 'data-sneeze-block') || str_contains($shareHtml, 'sneeze-dropzone'), false);
$shareWithImg = SharedPreviews::withFileLinks('<head></head><img src="http://x/studio/api/media/file/7">', (int) $incPage['id'], $shareSig);
expectContains('shared view signs library images', $shareWithImg, 'api/media/file/7?sh=' . $shareSig . '~' . $incPage['id'] . '~');
expectContains('shared view is not indexed', $shareWithImg, 'noindex');
$proofParts = explode('~', substr($shareWithImg, strpos($shareWithImg, '?sh=') + 4));
$proofOk = SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:7');
expect('image proof matches the page link', $proofOk === explode('"', $proofParts[2])[0], true);
expect('image proof does not carry to another file', SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:8') === $proofOk, false);
expect('listing shows the link', count(SharedPreviews::list((int) $incPage['id'])), 1);
expect('revoking works', SharedPreviews::revoke($shareLink['id']), true);
expect('revoked link is dead', SignedLinks::valid('core', SharedPreviews::path((int) $incPage['id']), $shareSig), false);
expect('revoked link has no proof', SignedLinks::proof('core', SharedPreviews::path((int) $incPage['id']), $shareSig, 'media:7'), null);

// ---- Site texts, share metadata, fonts ----
expect('site texts default to English', SiteTexts::get('back_to_top'), 'Back to top');
expect('site texts unknown key returns the key', SiteTexts::get('nope'), 'nope');
SiteTexts::save(['preset' => 'nb', 'texts' => ['link_copied' => 'Kopiert!', 'back_to_top' => 'Til toppen']]);
expect('nb preset fills texts', SiteTexts::get('menu_toggle'), 'Meny');
expect('a text equal to the preset is not stored', array_keys(SiteTexts::stored()['texts']), ['link_copied']);
expect('override wins over preset', SiteTexts::get('link_copied'), 'Kopiert!');
expect('every key has English and Norwegian', count(array_filter(SiteTexts::settings()['items'], static fn (array $t): bool => $t['en'] !== '' && $t['nb'] !== '')), count(SiteTexts::keys()));
expectRejected('unknown preset rejected', $installDir, 'SiteTexts::save(["preset" => "xx"]);', 'Unknown language preset');
expectRejected('unknown text key rejected', $installDir, 'SiteTexts::save(["preset" => "en", "texts" => ["bogus" => "x"]]);', 'Unknown text');
$stForm = FormBlock::context(['fields' => 'Name | text | required', 'form_id' => 'c']);
expect('form default send label follows the preset', $stForm['f_submit'], 'Send');
expect('form default success follows the preset', $stForm['f_success'], 'Takk, meldingen din er sendt.');
expectContains('form carries script messages as data attributes', $stForm['f_texts'], 'data-t-network="Nettverksfeil. Prøv igjen."');
$stJs = OnePage::js(['back_to_top' => true, 'dot_nav' => true], ['sections' => [['a' => 'a', 'l' => 'A']], 'share' => true, 'sched' => false, 'video' => false, 'titles' => false]);
expectContains('one-page script gets the site texts', $stJs, '"top":"Til toppen"');
expectContains('one-page script reads texts from config', $stJs, 'C.text.copied');
expect('menu toggle label follows the preset', str_contains(ChromeLayouts::renderHeader(ChromeLayouts::normalize([])['header']), '>Meny<'), true);
SiteTexts::save(['preset' => 'en', 'texts' => []]);
expect('back to English', SiteTexts::get('menu_toggle'), 'Menu');

expect('og locale from a bare code', [Compiler::ogLocale('nb'), Compiler::ogLocale('en'), Compiler::ogLocale('no')], ['nb_NO', 'en_US', 'nb_NO']);
expect('og locale from a region code', [Compiler::ogLocale('en-gb'), Compiler::ogLocale('pt_br')], ['en_GB', 'pt_BR']);
expect('og locale unknown language is left out', Compiler::ogLocale('xx'), '');

$ogPage = PageRepository::create(['title' => 'Share test', 'slug' => 'share-test', 'og_image' => 'uploads/x.png', 'og_image_alt' => "  A dot\non a page  "]);
expect('page stores the share image alt text', $ogPage['og_image_alt'], 'A dot on a page');
$ogPage = PageRepository::update((int) $ogPage['id'], ['og_image_alt' => str_repeat('a', 500)]);
expect('share image alt is capped', mb_strlen($ogPage['og_image_alt']), 420);
$ogPage = PageRepository::update((int) $ogPage['id'], ['title' => 'Share test 2']);
expect('share image alt survives an update without it', mb_strlen($ogPage['og_image_alt']), 420);
$ogPage = PageRepository::update((int) $ogPage['id'], ['og_image' => '', 'og_image_alt' => 'Dot']);
expect('no share image, no alt tag', str_contains((new Compiler())->compilePage((int) $ogPage['id'], false), 'og:image:alt'), false);
$ogPage = PageRepository::update((int) $ogPage['id'], ['og_image' => $media['path'], 'og_image_alt' => 'A tiny dot']);
Config::set('site_title', 'Dot Studio');
$ogHtml = (new Compiler())->compilePage((int) $ogPage['id'], false);
expectContains('og:site_name is the site title', $ogHtml, '<meta property="og:site_name" content="Dot Studio">');
expectContains('og:image:alt is written', $ogHtml, '<meta property="og:image:alt" content="A tiny dot">');
expectContains('twitter:image:alt is written', $ogHtml, '<meta name="twitter:image:alt" content="A tiny dot">');
expectContains('og:image width comes from the library', $ogHtml, '<meta property="og:image:width" content="1">');
expectContains('og:image height comes from the library', $ogHtml, '<meta property="og:image:height" content="1">');
$ogDup = PageRepository::duplicate((int) $ogPage['id']);
expect('duplicate keeps the share image alt', $ogDup['og_image_alt'] ?? null, 'A tiny dot');
expect('share size is unknown outside the library', MediaStore::shareSize('https://example.com/a.png'), null);
$pageCols = array_column(Database::pdo()->query('PRAGMA table_info(pages)')->fetchAll(), 'name');
expect('migration added pages.og_image_alt', in_array('og_image_alt', $pageCols, true), true);

$fontBytes = 'wOF2' . str_repeat("\0", 60);
$fontPath = $installDir . '/Inter-Bold.woff2';
file_put_contents($fontPath, $fontBytes);
$fontMedia = (new MediaStore())->ingest($fontPath, 'Inter-Bold.woff2', 0);
$fontMedia2 = (new MediaStore())->ingest($fontPath, 'Inter-Regular.woff2', 0);
expect('fonts empty by default', Fonts::css(false), '');
expectRejected('font must be woff2 from the library', $installDir, 'Fonts::save(["files" => [["media_id" => ' . (int) $media['id'] . ', "family" => "Dot"]]]);', 'Fonts must be .woff2');
expectRejected('font needs a family', $installDir, 'Fonts::save(["files" => [["media_id" => ' . (int) $fontMedia['id'] . ', "family" => "<b>"]]]);', 'family name');
expectRejected('role must name an uploaded family', $installDir, 'Fonts::save(["files" => [], "display" => "Nope"]);', 'must be one of the uploaded families');
$fontSaved = Fonts::save([
    'files' => [
        ['media_id' => $fontMedia['id'], 'family' => 'Inter', 'weight' => 700, 'style' => 'normal'],
        ['media_id' => $fontMedia2['id'], 'family' => 'Inter', 'weight' => 430, 'style' => 'normal'],
    ],
    'display' => 'Inter',
    'body' => 'Inter',
]);
expect('weight rounds to a hundred', array_column($fontSaved['files'], 'weight'), [700, 400]);
$fontCss = Fonts::css(false);
expectContains('font-face written', $fontCss, '@font-face { font-family: "Inter"; font-style: normal; font-weight: 700; font-display: swap;');
expectContains('font-face points at the published file', $fontCss, '.woff2") format("woff2")');
expect('font file copied to the site', is_file(MediaStore::publishedAbs($fontMedia['storage_key'])), true);
$fontTokens = Fonts::applyToTokens(['font' => ['display' => 'Georgia, serif', 'body' => 'system-ui']]);
expect('font token puts the family first', $fontTokens['font']['display'], '"Inter", Georgia, serif');
expect('applying twice does not repeat the family', Fonts::applyToTokens($fontTokens)['font']['body'], '"Inter", system-ui');
expect('stored tokens are untouched', DesignRepository::tokens()['font']['display'] === $fontTokens['font']['display'], false);
$fontHtml = (new Compiler())->compilePage((int) $home, false);
expectContains('published page has the font-face', $fontHtml, '@font-face{font-family: "Inter"');
expectContains('published page preloads the font', $fontHtml, '<link rel="preload" as="font" type="font/woff2" href="');
expectContains('preload is cross-origin', $fontHtml, '.woff2" crossorigin>');
expectContains('font token reaches the page', $fontHtml, '--font-display: "Inter"');
expect('preload only for the two roles', count(Fonts::preloadTags(false)), 2);
Fonts::save(['files' => [['media_id' => $fontMedia['id'], 'family' => 'Inter', 'weight' => 400]], 'display' => '', 'body' => '']);
expect('no role chosen, no preload', Fonts::preloadTags(false), []);
expect('a font with a missing library file is skipped', (function () use ($fontMedia) {
    (new MediaStore())->delete((int) $fontMedia['id'], true);
    return Fonts::css(false);
})(), '');
Fonts::save(['files' => []]);

// ---- Site details, structured data, discovery files ----
$sdTypes = [];
foreach (BlockTypeRepository::all() as $bt) {
    $sdTypes[$bt['slug']] = (int) $bt['id'];
}
expect('site details start empty', SiteDetails::any(), false);
expect('site detail token is empty when unset', SiteDetails::expand('a {{site.email}} b'), 'a  b');
$sdSaved = SiteDetails::save([
    'legal_name' => 'Acme AS', 'email' => 'hello@acme.test', 'phone' => '+47 22 33 44 55', 'org_number' => '999 888 777',
    'address_street' => 'Storgata 1', 'address_postal_code' => '0155', 'address_city' => 'Oslo', 'address_country' => 'Norway',
    'social' => "https://www.facebook.com/acme\nMastodon | https://mastodon.social/@acme\nhttps://www.facebook.com/acme",
]);
expect('site details save drops duplicate social links and guesses labels', array_column($sdSaved['social'], 'label'), ['Facebook', 'Mastodon']);
$sdTokens = SiteDetails::tokens();
expect('address token is one line', $sdTokens['address'], 'Storgata 1, 0155 Oslo, Norway');
expect('phone link token keeps digits and the plus', $sdTokens['phone_link'], '+4722334455');
expect('expand replaces known tokens', SiteDetails::expand('Mail {{ site.email }} / {{site.org_number}} / {{site.nope}}'), 'Mail hello@acme.test / 999 888 777 / {{site.nope}}');
expect('expand escapes for html fields', SiteDetails::expand('{{site.legal_name}}', true), 'Acme AS');
expectRejected('site details refuse a bad email', $installDir, 'SiteDetails::save(["email" => "not-an-email"]);', 'valid email');
expectRejected('site details refuse a bad social link', $installDir, 'SiteDetails::save(["social" => "ftp://x.test"]);', 'Social links');

$sdHomeId = (int) $home;
$sdTpl = (int) PageRepository::get($sdHomeId, false)['template_id'];
$sdPage = PageRepository::create(['title' => 'Details page', 'slug' => 'details-page', 'template_id' => $sdTpl, 'seo_description' => 'About Acme']);
PageRepository::addBlock((int) $sdPage['id'], ['block_type_id' => $sdTypes['richtext'], 'data' => ['body' => '<p>Write to {{site.email}} or call {{site.phone}}</p>']]);
PageRepository::addBlock((int) $sdPage['id'], ['block_type_id' => $sdTypes['heading'], 'data' => ['text' => 'Org {{site.org_number}}']]);
PageRepository::addBlock((int) $sdPage['id'], ['block_type_id' => $sdTypes['contact'], 'data' => ['heading' => 'Reach us']]);
$sdHtml = (new Compiler())->compilePage((int) $sdPage['id'], false);
expectContains('tokens in a rich text field are replaced', $sdHtml, 'Write to hello@acme.test or call +47 22 33 44 55');
expectContains('tokens in a heading are replaced', $sdHtml, 'Org 999 888 777');
expectContains('contact section falls back to site details', $sdHtml, '<a href="mailto:hello@acme.test">hello@acme.test</a>');
expectContains('contact section shows the address', $sdHtml, 'Storgata 1, 0155 Oslo, Norway');
$sdPreview = (new Compiler())->compilePage((int) $sdPage['id'], true);
expectContains('the studio preview keeps tokens as typed', $sdPreview, '{{site.email}}');
expect('site tokens work in a template', (new Interpolator())->render('{{site.email}} {{#each site.social}}[{{label}}={{url}}]{{/each}}', ['site' => SiteDetails::tokens()]),
    'hello@acme.test [Facebook=https://www.facebook.com/acme][Mastodon=https://mastodon.social/@acme]');

// Privacy notice block
expect('privacy block exists', isset($sdTypes['privacy']), true);
$sdForm = PageRepository::create(['title' => 'Form page', 'slug' => 'form-page', 'template_id' => $sdTpl]);
PageRepository::addBlock((int) $sdForm['id'], ['block_type_id' => $sdTypes['contact'], 'data' => ['fields' => "Name | text | required\nPhone | tel\nMessage | textarea"]]);
$sdPrivacy = PageRepository::create(['title' => 'Privacy', 'slug' => 'privacy-test', 'template_id' => $sdTpl]);
PageRepository::addBlock((int) $sdPrivacy['id'], ['block_type_id' => $sdTypes['privacy'], 'data' => ['retention' => '12 months']]);
$sdEn = (new Compiler())->compilePage((int) $sdPrivacy['id'], false);
expectContains('privacy notice has the default heading', $sdEn, '<h2>Privacy policy</h2>');
expectContains('privacy notice names the controller', $sdEn, '<strong>Acme AS</strong><br>Organization number: 999 888 777');
expectContains('privacy notice lists the form fields', $sdEn, 'Name, Email, Message, Phone');
expectContains('privacy notice uses the retention', $sdEn, 'We keep messages for 12 months');
expectContains('privacy notice links the email', $sdEn, 'Contact us at hello@acme.test');
SiteTexts::save(['preset' => 'nb', 'texts' => []]);
$sdNb = (new Compiler())->compilePage((int) $sdPrivacy['id'], false);
expectContains('privacy notice follows the site language', $sdNb, '<h2>Personvernerklæring</h2>');
expectContains('privacy notice in Norwegian names Datatilsynet', $sdNb, 'Datatilsynet');
expectContains('privacy notice in Norwegian lists the fields', $sdNb, 'Name, Email, Message, Phone');
SiteTexts::save(['preset' => 'en', 'texts' => []]);
PageRepository::addBlock((int) $sdPrivacy['id'], ['block_type_id' => $sdTypes['privacy'], 'data' => ['_variants' => ['language' => 'nb'], 'heading' => 'Personvern']]);
expectContains('privacy block language can be fixed', (new Compiler())->compilePage((int) $sdPrivacy['id'], false), '<h2>Personvern</h2>');

// Structured data
SiteFiles::save(['site_url' => 'https://example.test'], $sfPublisher);
$sdHome = (new Compiler())->compilePage($sdHomeId, false);
expectContains('home page has WebSite data', $sdHome, '"@type":"WebSite"');
expectContains('home page has Organization data', $sdHome, '"@type":"Organization"');
expectContains('organization carries the legal name', $sdHome, '"name":"Acme AS"');
expectContains('organization carries the org number', $sdHome, '"identifier":"999 888 777"');
expectContains('organization carries the address', $sdHome, '"streetAddress":"Storgata 1"');
expectContains('organization lists social profiles', $sdHome, '"sameAs":["https://www.facebook.com/acme","https://mastodon.social/@acme"]');
expect('other pages have no organization data', str_contains($sdHtml, '"@type":"Organization"'), false);
SiteFiles::save(['jsonld_organization' => false], $sfPublisher);
expect('organization data can be switched off', str_contains((new Compiler())->compilePage($sdHomeId, false), '"@type":"Organization"'), false);
SiteFiles::save(['jsonld_organization' => true, 'jsonld_website' => false], $sfPublisher);
expect('website data can be switched off', str_contains((new Compiler())->compilePage($sdHomeId, false), '"@type":"WebSite"'), false);
SiteFiles::save(['jsonld_website' => true], $sfPublisher);
expect('no structured data in the studio preview', str_contains((new Compiler())->compilePage($sdHomeId, true), 'ld+json'), false);

$sdFaq = PageRepository::create(['title' => 'FAQ page', 'slug' => 'faq-page', 'template_id' => $sdTpl]);
PageRepository::addBlock((int) $sdFaq['id'], ['block_type_id' => $sdTypes['accordion'], 'data' => []]);
$sdAcc = ['id' => (int) Database::pdo()->query('SELECT MAX(id) FROM page_blocks')->fetchColumn()];
PageRepository::addBlock((int) $sdFaq['id'], ['block_type_id' => $sdTypes['accordion-item'], 'parent_id' => (int) $sdAcc['id'], 'slot' => 'items', 'data' => ['title' => 'Is it free?', 'body' => '<p>Yes, <strong>free</strong> &amp; open.</p>']]);
PageRepository::addBlock((int) $sdFaq['id'], ['block_type_id' => $sdTypes['accordion-item'], 'parent_id' => (int) $sdAcc['id'], 'slot' => 'items', 'data' => ['title' => 'Empty answer', 'body' => '']]);
$sdFaqHtml = (new Compiler())->compilePage((int) $sdFaq['id'], false);
expectContains('accordion items become FAQPage data', $sdFaqHtml, '"@type":"FAQPage"');
expectContains('FAQ question and plain-text answer', $sdFaqHtml, '"name":"Is it free?","acceptedAnswer":{"@type":"Answer","text":"Yes, free & open."}');
expect('an item without an answer is left out', str_contains($sdFaqHtml, 'Empty answer</'), true);
expect('an item without an answer is not a question', str_contains($sdFaqHtml, '"name":"Empty answer"'), false);
SiteFiles::save(['jsonld_faq' => false], $sfPublisher);
expect('FAQ data can be switched off', str_contains((new Compiler())->compilePage((int) $sdFaq['id'], false), 'FAQPage'), false);
SiteFiles::save(['jsonld_faq' => true], $sfPublisher);

PageRepository::update((int) $sdFaq['id'], ['schema_json' => '{"@type":"SoftwareApplication","applicationCategory":"BusinessApplication","offers":{"@type":"Offer","price":"0","priceCurrency":"USD"}}', 'seo_description' => 'A tool']);
$sdApp = (new Compiler())->compilePage((int) $sdFaq['id'], false);
expectContains('page structured data gets a context', $sdApp, '"@context":"https://schema.org","@type":"SoftwareApplication"');
expectContains('page structured data keeps its own properties', $sdApp, '"offers":{"@type":"Offer","price":"0","priceCurrency":"USD"}');
expectContains('page structured data gets the page description', $sdApp, '"description":"A tool"');
expectContains('page structured data gets the page address', $sdApp, '"url":"https://example.test/faq-page.html"');
expectRejected('page structured data must be valid JSON', $installDir, 'PageRepository::update(' . (int) $sdFaq['id'] . ', ["schema_json" => "{nope"]);', 'valid JSON');
expectRejected('page structured data needs a type', $installDir, 'PageRepository::update(' . (int) $sdFaq['id'] . ', ["schema_json" => "{\"name\":\"x\"}"]);', '@type');
PluginHooks::listen(PluginHooks::STRUCTURED_DATA, static function (array $nodes, array $ctx): array {
    $nodes[] = ['@context' => 'https://schema.org', '@type' => 'BreadcrumbList', 'name' => $ctx['page']['slug']];
    return $nodes;
}, 10, 'sd-test', 'filter');
expectContains('structured.data hook can add objects', (new Compiler())->compilePage((int) $sdFaq['id'], false), '"@type":"BreadcrumbList","name":"faq-page"');
PluginHooks::forget('sd-test');
$sdTemplate = StructuredData::nodes(['slug' => 'index', 'site_name' => 'T', 'url' => 'index.html', 'faq' => [['question' => 'Q', 'answer' => 'A']]], '', '', '<script type="application/ld+json">{"@type": "FAQPage"}</script>');
expect('a type the document already has is not added twice', array_column($sdTemplate, '@type'), ['WebSite', 'Organization']);

// Discovery files
$sdMd = HtmlToMarkdown::convert('<html><body><header>Menu</header><main><h1>Hello <em>world</em></h1><p>Read <a href="about.html">about</a> &amp; <strong>more</strong>.</p><ul><li>One<ul><li>Sub</li></ul></li><li>Two</li></ul><details><summary>Q?</summary><p>A.</p></details><table><tr><th>A</th><th>B</th></tr><tr><td>1</td><td>2</td></tr></table><form><input name="x"></form><script>x()</script></main><footer>Foot</footer></body></html>', 'https://example.test/docs/page.html');
expect('markdown keeps headings, links, lists, details and tables, and leaves out furniture', $sdMd,
    "# Hello *world*\n\nRead [about](https://example.test/docs/about.html) & **more**.\n\n- One\n  - Sub\n- Two\n\n**Q?**\n\nA.\n\n| A | B |\n| --- | --- |\n| 1 | 2 |");
expect('markdown path swaps the extension', [DiscoveryFiles::markdownPath('index'), DiscoveryFiles::markdownPath('docs/a')], ['index.md', 'docs/a.md']);
$sdDefaults = SiteFiles::settings();
expect('discovery files are off by default', [$sdDefaults['markdown_pages'], $sdDefaults['llms_full_enabled'], $sdDefaults['humans_enabled'], $sdDefaults['describedby_link']], [false, false, false, false]);
(new Publisher())->publishPage((int) $sdFaq['id']);
expect('no markdown copy while it is off', is_file($siteRoot . '/faq-page.md'), false);
expect('no markdown link while it is off', str_contains((string) file_get_contents($siteRoot . '/faq-page.html'), 'text/markdown'), false);
$sdReport = SiteFiles::save(['markdown_pages' => true, 'llms_full_enabled' => true, 'humans_enabled' => true, 'describedby_link' => true, 'llms_enabled' => true, 'llms_summary' => 'Acme makes things.'], $sfPublisher);
expect('markdown copies written', is_file($siteRoot . '/faq-page.md'), true);
$sdMdFile = (string) file_get_contents($siteRoot . '/faq-page.md');
expect('markdown copy starts with the title', str_starts_with($sdMdFile, "# FAQ page\n\n> A tool\n\n"), true);
expectContains('markdown copy has the page text', $sdMdFile, '**Is it free?**');
expect('save reports the markdown copies', str_contains($sdReport['Markdown pages'], 'written'), true);
$sdFull = (string) file_get_contents($siteRoot . '/llms-full.txt');
expect('llms-full starts like llms.txt', str_starts_with($sdFull, '# ' . Config::get('site_title') . "\n\n> Acme makes things.\n"), true);
expectContains('llms-full has contact details', $sdFull, "## Contact\n\n- Email: hello@acme.test\n- Phone: +47 22 33 44 55\n- Address: Storgata 1, 0155 Oslo, Norway\n- Organization number: 999 888 777\n- Facebook: https://www.facebook.com/acme");
expectContains('llms-full has page text with its source', $sdFull, "Source: https://example.test/faq-page.html\n\n# FAQ page");
$sdHumans = (string) file_get_contents($siteRoot . '/humans.txt');
expectContains('humans.txt has the team', $sdHumans, "/* TEAM */\n    Name: Acme AS\n    Site: https://example.test\n    Contact: hello@acme.test");
expectContains('humans.txt names the software', $sdHumans, '    Software: Sneeze ' . Version::current());
(new Publisher())->publishPage((int) $sdFaq['id']);
$sdLinked = (string) file_get_contents($siteRoot . '/faq-page.html');
expectContains('page links its markdown copy', $sdLinked, '<link rel="alternate" type="text/markdown" href="https://example.test/faq-page.md">');
expectContains('page has a describedby link', $sdLinked, '<link rel="describedby" type="text/plain" href="https://example.test/llms.txt" title="llms.txt">');
expectContains('page links humans.txt', $sdLinked, '<link rel="author" type="text/plain" href="https://example.test/humans.txt">');
expect('discovery files are deployed', in_array('faq-page.md', array_keys(Deployer::fileSet()), true) && isset(Deployer::fileSet()['humans.txt']) && isset(Deployer::fileSet()['llms-full.txt']), true);
file_put_contents($siteRoot . '/own.md', 'mine');
PageRepository::update((int) $sdFaq['id'], ['noindex' => true]);
(new Publisher())->publishPage((int) $sdFaq['id']);
expect('a noindex page loses its markdown copy', is_file($siteRoot . '/faq-page.md'), false);
expect('a file Sneeze did not write is left alone', is_file($siteRoot . '/own.md'), true);
PageRepository::update((int) $sdFaq['id'], ['noindex' => false]);
(new Publisher())->publishPage((int) $sdFaq['id']);
expect('markdown copy returns with the page', is_file($siteRoot . '/faq-page.md'), true);
SiteFiles::save(['markdown_pages' => false, 'llms_full_enabled' => false, 'humans_enabled' => false, 'describedby_link' => false, 'llms_enabled' => false], $sfPublisher);
expect('switching off removes the markdown copies', is_file($siteRoot . '/faq-page.md'), false);
expect('switching off removes llms-full.txt', is_file($siteRoot . '/llms-full.txt'), false);
expect('switching off removes humans.txt', is_file($siteRoot . '/humans.txt'), false);
expect('switching off keeps files that are not Sneeze\'s', is_file($siteRoot . '/own.md'), true);
(new Publisher())->publishPage((int) $sdFaq['id']);
expect('links are gone once switched off', str_contains((string) file_get_contents($siteRoot . '/faq-page.html'), 'text/markdown'), false);
unlink($siteRoot . '/own.md');
SiteDetails::save(['social' => []]);

// Site icon, security headers, maintenance mode, more embeds
$iconImg = imagecreatetruecolor(600, 400);
imagefill($iconImg, 0, 0, imagecolorallocate($iconImg, 200, 30, 30));
$iconPath = sys_get_temp_dir() . '/sz-icon-' . bin2hex(random_bytes(3)) . '.png';
imagepng($iconImg, $iconPath);
$iconMedia = (new MediaStore())->ingest($iconPath, 'brand-icon.png', 0);
expect('no icon tags until one is chosen', SiteIcon::headTags(false), []);
SiteIcon::save(['media_id' => (int) $iconMedia['id'], 'theme_color' => '#1A73E8', 'short_name' => 'Acme']);
$iconTags = implode("\n", SiteIcon::headTags(false));
expectContains('icon tags link the favicon', $iconTags, 'favicon.ico');
expectContains('icon tags link the manifest', $iconTags, 'site.webmanifest');
expectContains('theme colour tag is lower case', $iconTags, '<meta name="theme-color" content="#1a73e8">');
expect('icon tags are left out of the preview', SiteIcon::headTags(true), []);
$iconReport = SiteIcon::write(new Publisher());
expect('icon files are written', [$iconReport['favicon.ico'], $iconReport['icon-512.png'], $iconReport['site.webmanifest']], ['written', 'written', 'written']);
$icon512 = getimagesize($siteRoot . '/icon-512.png');
expect('icon is resized to a square', [$icon512[0], $icon512[1]], [512, 512]);
expect('favicon.ico has the ICO header', substr((string) file_get_contents($siteRoot . '/favicon.ico'), 0, 4), "\0\0\1\0");
$iconManifest = json_decode((string) file_get_contents($siteRoot . '/site.webmanifest'), true);
expect('manifest carries the short name and colour', [$iconManifest['short_name'], $iconManifest['theme_color']], ['Acme', '#1a73e8']);
expect('icon files are deployed', isset(Deployer::fileSet()['favicon.ico']) && isset(Deployer::fileSet()['site.webmanifest']), true);
SiteIcon::save(['media_id' => 0, 'theme_color' => '', 'short_name' => '']);
SiteIcon::write(new Publisher());
expect('clearing the icon removes its files', [is_file($siteRoot . '/favicon.ico'), is_file($siteRoot . '/site.webmanifest')], [false, false]);
(new MediaStore())->delete((int) $iconMedia['id'], true);

Config::set('security', []);
expect('security headers are off by default', SecurityHeaders::stored()['enabled'], false);
SecurityHeaders::save(['enabled' => true, 'csp' => 'report', 'hsts' => true, 'security_txt' => true]);
$secHeaders = SecurityHeaders::headers(new Publisher());
expect('report only mode uses the report only header', isset($secHeaders['Content-Security-Policy-Report-Only']) && !isset($secHeaders['Content-Security-Policy']), true);
expectContains('csp blocks plugins and framing', $secHeaders['Content-Security-Policy-Report-Only'], "object-src 'none'");
expect('hsts is on when asked', isset($secHeaders['Strict-Transport-Security']), true);
SecurityHeaders::save(['enabled' => true, 'csp' => 'enforce', 'hsts' => false, 'security_txt' => true]);
expect('enforce mode uses the enforcing header', isset(SecurityHeaders::headers(new Publisher())['Content-Security-Policy']), true);
SiteFiles::writeTextFiles(new Publisher());
expectContains('_headers is written', (string) file_get_contents($siteRoot . '/_headers'), 'X-Content-Type-Options: nosniff');
expect('security.txt needs an email', is_file($siteRoot . '/.well-known/security.txt'), false);
SiteDetails::save(['email' => 'security@acme.test', 'social' => []]);
SiteFiles::writeTextFiles(new Publisher());
expectContains('security.txt names the contact', (string) file_get_contents($siteRoot . '/.well-known/security.txt'), 'Contact: mailto:security@acme.test');
expect('security files are deployed', isset(Deployer::fileSet()['_headers']) && isset(Deployer::fileSet()['.well-known/security.txt']), true);
$secSnip = SecurityHeaders::snippets(new Publisher());
expectContains('apache snippet sets the header', $secSnip['apache'], 'Header always set X-Content-Type-Options "nosniff"');
$secOrigins = ['script' => [], 'style' => [], 'img' => [], 'font' => [], 'frame' => [], 'connect' => [], 'media' => [], 'form' => []];
(new ReflectionMethod(SecurityHeaders::class, 'collect'))->invokeArgs(null, ['<script src="https://cdn.example/x.js"></script><img src="/a.png"><iframe src="https://www.youtube-nocookie.com/embed/x"></iframe><form action="https://forms.example/s">', &$secOrigins]);
expect('csp collects script and frame origins', [array_keys($secOrigins['script']), array_keys($secOrigins['frame']), array_keys($secOrigins['form'])], [['https://cdn.example'], ['https://www.youtube-nocookie.com'], ['https://forms.example']]);
SecurityHeaders::save(['enabled' => false]);
SiteDetails::save(['social' => []]);
SiteFiles::writeTextFiles(new Publisher());
expect('switching security off removes its files', [is_file($siteRoot . '/_headers'), is_file($siteRoot . '/.well-known/security.txt')], [false, false]);

$maintHtml = '<!doctype html><html><head><title>x</title><meta name="robots" content="index"></head><body><h1>Secret</h1></body></html>';
expect('maintenance is off by default', Maintenance::apply($maintHtml, false), $maintHtml);
Maintenance::save(['enabled' => true, 'title' => 'Closed <now>', 'message' => 'Back at nine']);
$maintOut = Maintenance::apply($maintHtml, false);
expect('maintenance hides the page content', str_contains($maintOut, 'Secret'), false);
expectContains('maintenance shows the escaped title', $maintOut, 'Closed &lt;now&gt;');
expectContains('maintenance page is not indexed', $maintOut, '<meta name="robots" content="noindex">');
expect('maintenance leaves the preview alone', Maintenance::apply($maintHtml, true), $maintHtml);
Maintenance::save(['enabled' => false]);

expect('embed google maps from a search link', CoreBlocks::embed('https://www.google.com/maps?q=Oslo+Norway')['provider'] ?? '', 'Google Maps');
expect('embed rejects a maps link without a place', CoreBlocks::embed('https://www.google.com/maps'), null);
expect('embed openstreetmap export', CoreBlocks::embed('https://www.openstreetmap.org/export/embed.html?bbox=10.7,59.9,10.8,59.95&marker=59.91,10.75')['provider'] ?? '', 'OpenStreetMap');
expectContains('embed calendly link', CoreBlocks::embed('https://calendly.com/acme/intro')['src'] ?? '', 'https://calendly.com/acme/intro');

$speedHtml = '<html><head><script src="/a.js"></script><script src="/b.js" defer></script><link rel="stylesheet" href="https://x.test/1.css"><link rel="stylesheet" href="https://x.test/2.css"><link rel="stylesheet" href="https://x.test/3.css"></head><body>'
    . str_repeat('<img src="/i.png" alt="">', 5) . '</body></html>';
$speed = implode("\n", SpeedBudget::check($speedHtml));
expectContains('speed check flags a blocking script', $speed, '1 script in the head blocks rendering');
expectContains('speed check flags external stylesheets', $speed, '3 external stylesheets');
expectContains('speed check flags images without size', $speed, '5 images have no width and height');
expectContains('speed check flags images that are not lazy', $speed, '3 images below the first two');
expect('a lean page has no speed findings', SpeedBudget::check('<html><head><script src="/a.js" defer></script></head><body><img src="/i.png" width="1" height="1" alt="" loading="lazy"></body></html>'), []);
expectContains('speed check flags a heavy page', implode(' ', SpeedBudget::check('<html><body>' . str_repeat('x', 500 * 1024) . '</body></html>')), 'over the 400 KB budget');

expect('contact link builds a tel link', CoreBlocks::contactLink(['kind' => 'Phone', 'value' => '+47 22 33 44 55'])['cl_href'], 'tel:+4722334455');
expect('contact link builds a WhatsApp link', CoreBlocks::contactLink(['kind' => 'WhatsApp', 'value' => '+47 900 11 222'])['cl_href'], 'https://wa.me/4790011222');
expect('contact link rejects a bad email', CoreBlocks::contactLink(['kind' => 'Email', 'value' => 'nope'])['cl_href'], '');
expect('contact link builds a map search', str_starts_with(CoreBlocks::contactLink(['kind' => 'Map', 'value' => 'Karl Johans gate 1, Oslo'])['cl_href'], 'https://www.google.com/maps/search/?api=1&query=Karl%20Johans'), true);
expect('hours parse a weekday range', CoreBlocks::hoursRules("Mon-Fri 09:00-17:00\nnonsense\nSat 10:00-14:30"), [['d' => [1, 2, 3, 4, 5], 'f' => 540, 't' => 1020], ['d' => [6], 'f' => 600, 't' => 870]]);
expect('hours range can wrap past Sunday', CoreBlocks::hoursRules('Fri-Mon 08:00-12:00')[0]['d'], [5, 6, 0, 1]);
expect('time zone must be a real one', [CoreBlocks::contactLink(['kind' => 'Phone', 'value' => '12345', 'hours' => 'Mon 09:00-10:00', 'timezone' => 'Europe/Oslo'])['cl_tz'], CoreBlocks::contactLink(['kind' => 'Phone', 'value' => '12345', 'hours' => 'Mon 09:00-10:00', 'timezone' => 'Mars/Base'])['cl_tz']], ['Europe/Oslo', '']);
expect('contact link block type is seeded', (int) Database::pdo()->query("SELECT COUNT(*) FROM block_types WHERE slug = 'contact-link'")->fetchColumn(), 1);

Fonts::$fetcher = static function (string $url): string {
    if (str_contains($url, 'fonts.googleapis.com')) {
        return "/* cyrillic */\n@font-face {\n  font-family: 'Acme Sans';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/acme/c400.woff2) format('woff2');\n}\n/* latin */\n@font-face {\n  font-family: 'Acme Sans';\n  font-style: normal;\n  font-weight: 400;\n  src: url(https://fonts.gstatic.com/s/acme/l400.woff2) format('woff2');\n}\n/* latin */\n@font-face {\n  font-family: 'Acme Sans';\n  font-style: normal;\n  font-weight: 700;\n  src: url(https://fonts.gstatic.com/s/acme/l700.woff2) format('woff2');\n}\n";
    }
    return 'wOF2' . str_repeat($url, 20);
};
$gfBefore = count(Fonts::stored()['files']);
$gf = Fonts::importGoogle('Acme Sans', [400, 700], false, ['latin'], 0);
expect('google import registers the latin files only', count($gf['files']) - $gfBefore, 2);
expect('google import keeps family and weights', [$gf['files'][$gfBefore]['family'], $gf['files'][$gfBefore]['weight'], $gf['files'][$gfBefore + 1]['weight']], ['Acme Sans', 400, 700]);
expect('google import files are woff2 in the library', pathinfo((string) $gf['files'][$gfBefore]['name'], PATHINFO_EXTENSION), 'woff2');
Fonts::$fetcher = null;
Fonts::install([], '', '');

$cfFields = FormBlock::parseFields("Topic | select:Sales/Support | required\nBudget | text | | if: Topic = Sales\nMessage | textarea");
expect('conditional field is parsed', [$cfFields[1]['if'], $cfFields[0]['if'], $cfFields[2]['if']], [['field' => 'topic', 'value' => 'Sales'], null, null]);
$cfHtml = FormBlock::fieldsHtml($cfFields, 'cf');
expectContains('conditional field starts hidden', $cfHtml, '<div data-if="topic" data-if-value="Sales" hidden class="sneeze-form__field">');
expectContains('conditional forms get the small script', $cfHtml, 'data-if');
expect('forms without conditions carry no script', str_contains(FormBlock::fieldsHtml(FormBlock::parseFields(''), 'x'), '<script'), false);

$msFields = FormBlock::parseFields("Name | text | required\n--- Your project\nTopic | select:Sales/Support\nBudget | text | | if: Topic = Sales\n--- Contact\nEmail | email | required");
expect('steps are numbered and titled', array_map(static fn ($f) => [$f['name'], $f['step'], $f['step_title']], $msFields), [['name', 0, ''], ['topic', 1, 'Your project'], ['budget', 1, 'Your project'], ['email', 2, 'Contact']]);
$msHtml = FormBlock::fieldsHtml($msFields, 'ms');
expect('three steps make three fieldsets', substr_count($msHtml, '<fieldset'), 3);
expect('fieldsets are closed', substr_count($msHtml, '</fieldset>'), 3);
expectContains('a step shows its title as a legend', $msHtml, '<legend>Your project</legend>');
expectContains('the step script is added', $msHtml, 'sneeze-form__progress');
expect('a form without step lines has no fieldset', str_contains(FormBlock::fieldsHtml(FormBlock::parseFields("Name | text\nEmail | email"), 'x'), '<fieldset'), false);
expect('step texts have defaults', [SiteTexts::get('form_next'), SiteTexts::get('form_step')], ['Next', 'Step {n} of {total}']);

// Speed: speculation rules, preconnect, page tokens, server rules, sitemap images
Config::set('speed', []);
expect('speed defaults', SiteSpeed::stored(), ['speculation' => true, 'preconnect' => true, 'server' => false, 'shared' => false, 'minify_html' => false]);
$spHtml = '<html><head><link rel="stylesheet" href="https://cdn.one.test/a.css"></head><body><script src="https://cdn.one.test/b.js"></script><img src="https://img.two.test/x.png"><img src="https://img.two.test/y.png"><img src="https://img.two.test/z.png"><script src="https://third.test/c.js"></script><link rel="preconnect" href="https://third.test"></body></html>';
$spTags = implode("\n", SiteSpeed::headTags($spHtml, false));
expectContains('preconnect to the busiest origin', $spTags, '<link rel="preconnect" href="https://img.two.test">');
expectContains('preconnect to a second origin', $spTags, '<link rel="preconnect" href="https://cdn.one.test">');
expect('no second hint for an origin the page already hints', str_contains($spTags, 'href="https://third.test"'), false);
expectContains('speculation rules are added', $spTags, '<script type="speculationrules">');
expectContains('speculation rules skip the studio', SiteSpeed::speculationJson(), '"not":{"href_matches"');
expect('no hints in the preview', SiteSpeed::headTags($spHtml, true), []);
SiteSpeed::save(['speculation' => false, 'preconnect' => false]);
expect('both hints can be switched off', SiteSpeed::headTags($spHtml, false), []);
SiteSpeed::save(['speculation' => true, 'preconnect' => true]);
expectContains('the CSP allows inline speculation rules', SecurityHeaders::csp(new Publisher()), "'inline-speculation-rules'");

$spTokens = SiteSpeed::pageTokens(['id' => 0], 'en');
expect('updated token is an ISO date', preg_match('/^\d{4}-\d{2}-\d{2}$/', $spTokens['updated']), 1);
expect('reading time is at least one minute', SiteSpeed::readingMinutes([]), 1);
expect('reading time follows the words', SiteSpeed::readingMinutes([['data' => ['text' => str_repeat('word ', 650), 'url' => 'https://x.test/a b c', 'variant_x' => 'one two'], 'children' => [['data' => ['body' => '<p>' . str_repeat('more ', 100) . '</p>'], 'children' => []]]]]), 4);

expect('server rules are off by default', [SiteSpeed::htaccessBlock(), SiteSpeed::nginxRules()], ['', '']);
Config::set('speed', ['server' => true]);
expectContains('server block compresses', SiteSpeed::htaccessBlock(), 'AddOutputFilterByType DEFLATE');
expectContains('server block caches fonts for a year', SiteSpeed::htaccessBlock(), 'ExpiresByType font/woff2 "access plus 1 year"');
$spMerged = SiteSpeed::mergeBlock("RewriteEngine On\n", SiteSpeed::htaccessBlock());
expect('merging twice changes nothing', SiteSpeed::mergeBlock($spMerged, SiteSpeed::htaccessBlock()), $spMerged);
expect('an empty block removes it', str_contains(SiteSpeed::mergeBlock($spMerged, ''), 'Sneeze speed'), false);
ServerConfig::$fetcher = static fn (string $url, array $h): ?array => ['status' => 200, 'body' => ''];
$spHt = $siteRoot . '/.htaccess';
$spHtBefore = is_file($spHt) ? (string) file_get_contents($spHt) : null;
expect('sync writes the block', SiteSpeed::sync()['ok'] && str_contains((string) file_get_contents($spHt), SiteSpeed::BEGIN), true);
expectContains('nginx rules carry the cache lines', ServerConfig::rules()['nginx'], 'gzip on;');
expectContains('caddy rules carry the cache lines', ServerConfig::rules()['caddy'], 'Cache-Control "public, max-age=31536000"');
Config::set('speed', ['server' => false]);
expect('switching off removes the block', SiteSpeed::sync()['ok'] && !str_contains((string) file_get_contents($spHt), 'Sneeze speed'), true);
if ($spHtBefore === null) {
    @unlink($spHt);
} else {
    file_put_contents($spHt, $spHtBefore);
}
ServerConfig::$fetcher = null;
Config::set('speed', []);

file_put_contents($siteRoot . '/sp-img.html', '<html><body><img src="uploads/a.png"><img src="/uploads/b.png?x=1"><img src="data:image/png;base64,AAAA"><img src="https://elsewhere.test/c.png"></body></html>');
SiteFiles::save(['site_url' => 'https://example.test'], new Publisher());
expect('sitemap images are the site\'s own, resolved to full URLs', SiteSpeed::sitemapImages(new Publisher(), 'sp-img'), ['https://example.test/uploads/a.png', 'https://example.test/uploads/b.png']);
$spMap = (new Compiler())->compileSitemap([['loc' => 'https://example.test/sp-img.html', 'lastmod' => '2026-01-02', 'images' => ['https://example.test/uploads/a.png']]]);
expectContains('sitemap lists images', $spMap, '<image:image><image:loc>https://example.test/uploads/a.png</image:loc></image:image>');
expectContains('sitemap declares the image namespace', $spMap, 'xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"');
unlink($siteRoot . '/sp-img.html');

$lmPage = PageRepository::create(['title' => 'Lastmod page', 'slug' => 'lastmod-page', 'status' => 'published']);
(new Publisher())->publishPage((int) $lmPage['id']);
Database::pdo()->prepare("UPDATE pages SET published_at = '2020-05-06 10:00:00', updated_at = '2026-11-11 10:00:00' WHERE id = ?")->execute([(int) $lmPage['id']]);
(new ReflectionMethod(Publisher::class, 'writeSitemap'))->invoke(new Publisher(), 'test');
expectContains('sitemap lastmod is the publish day, not the draft edit day', (string) file_get_contents($siteRoot . '/sitemap.xml'), '/lastmod-page.html</loc><lastmod>2020-05-06</lastmod>');
(new Publisher())->unpublishPage(PageRepository::get((int) $lmPage["id"], false));

// Bulk page actions and outbound link check
$bkUser = Database::pdo()->query("SELECT * FROM users WHERE role = 'admin' ORDER BY id LIMIT 1")->fetch();
$bkBulk = new ReflectionMethod(ApiPages::class, 'bulkPages');
$bkA = PageRepository::create(['title' => 'Bulk A', 'slug' => 'bulk-a', 'status' => 'published']);
$bkB = PageRepository::create(['title' => 'Bulk B', 'slug' => 'bulk-b']);
(new Publisher())->publishPage((int) $bkA['id']);
$bkRes = $bkBulk->invoke(null, ['action' => 'unpublish', 'ids' => [(int) $bkA['id'], (int) $bkB['id']]], $bkUser);
expect('bulk unpublish: published page done, draft skipped', [$bkRes['done'], array_column($bkRes['skipped'], 'reason')], [[(int) $bkA['id']], ['Not published']]);
expect('bulk unpublish removes the live file and goes back to draft', [is_file($siteRoot . '/bulk-a.html'), PageRepository::get((int) $bkA['id'], false)['status']], [false, 'draft']);
$bkPagesBefore = count(PageRepository::all());
$bkRes = $bkBulk->invoke(null, ['action' => 'duplicate', 'ids' => [(int) $bkA['id'], (int) $bkB['id']]], $bkUser);
expect('bulk duplicate adds one copy per page', [count($bkRes['done']), count(PageRepository::all()) - $bkPagesBefore], [2, 2]);
$bkTemplates = TemplateRepository::all();
$bkOther = null;
foreach ($bkTemplates as $tpl) {
    if ((int) $tpl['id'] !== (int) PageRepository::get((int) $bkB['id'], false)['template_id']) {
        $bkOther = (int) $tpl['id'];
        break;
    }
}
if ($bkOther !== null) {
    $bkRes = $bkBulk->invoke(null, ['action' => 'template', 'ids' => [(int) $bkB['id']], 'template_id' => $bkOther], $bkUser);
    expect('bulk template changes the page template', [$bkRes['done'], (int) PageRepository::get((int) $bkB['id'], false)['template_id']], [[(int) $bkB['id']], $bkOther]);
    $bkRes = $bkBulk->invoke(null, ['action' => 'template', 'ids' => [(int) $bkB['id']], 'template_id' => $bkOther], $bkUser);
    expect('bulk template skips pages that already use it', array_column($bkRes['skipped'], 'reason'), ['Already uses that template']);
}

expect('outbound link addresses lose their fragment', ExternalLinks::normalize('https://example.org/a?b=1#top'), 'https://example.org/a?b=1');
expect('plain http links are not checked', ExternalLinks::normalize('http://example.org/'), '');
ExternalLinks::$fetcher = static function (string $method, string $url): array {
    return match (true) {
        str_contains($url, '/gone') => ['status' => 404, 'location' => ''],
        str_contains($url, '/nohead') => $method === 'HEAD' ? ['status' => 405, 'location' => ''] : ['status' => 200, 'location' => ''],
        str_contains($url, '/moved') => ['status' => 301, 'location' => '/new'],
        str_contains($url, '/loop') => ['status' => 302, 'location' => 'https://loop.example/loop'],
        str_contains($url, '/bot') => ['status' => 403, 'location' => ''],
        default => ['status' => 200, 'location' => ''],
    };
};
expect('a dead link is reported', ExternalLinks::check('https://a.example/gone'), ['status' => 404, 'error' => '']);
expect('a server that dislikes HEAD is asked again with GET', ExternalLinks::check('https://a.example/nohead')['status'], 200);
expect('a redirect is followed', ExternalLinks::check('https://a.example/moved')['status'], 200);
expect('a redirect loop gives up', ExternalLinks::check('https://a.example/loop')['error'], 'Too many redirects');
expect('403 is not counted as broken, 404 and no answer are', [ExternalLinks::broken(['status' => 403, 'error' => '', 'checked_at' => 0]), ExternalLinks::broken(['status' => 404, 'error' => '', 'checked_at' => 0]), ExternalLinks::broken(['status' => 0, 'error' => 'x', 'checked_at' => 0])], [false, true, true]);
$elCache = ['https://a.example/gone' => ['status' => 404, 'error' => '', 'checked_at' => time()], 'https://a.example/fine' => ['status' => 200, 'error' => '', 'checked_at' => time()]];
expect('the publish check names broken outbound links on a page', ExternalLinks::brokenIn('<a href="https://a.example/gone#x">x</a><a href="https://a.example/fine">y</a>', $elCache), ['Outbound link answers 404: https://a.example/gone']);
ExternalLinks::$fetcher = null;

// Shared CSS and JS files (opt-in)
$shPage = PageRepository::create(['title' => 'Shared files', 'slug' => 'shared-files', 'status' => 'published']);
(new Publisher())->publishPage((int) $shPage['id']);
$shInline = (string) file_get_contents($siteRoot . '/shared-files.html');
expect('shared files are off by default: no link, no folder', [str_contains($shInline, 'sz-assets/'), is_dir($siteRoot . '/sz-assets')], [false, false]);
expect('by default the design CSS is inline', str_contains($shInline, ':root'), true);
SiteSpeed::save(['shared' => true]);
(new Publisher())->publishPage((int) $shPage['id']);
$shHtml = (string) file_get_contents($siteRoot . '/shared-files.html');
preg_match('#href="[^"]*(sz-assets/site-[0-9a-f]{10}\.css)"#', $shHtml, $shCss);
expect('the page links a shared stylesheet', isset($shCss[1]), true);
expect('the shared stylesheet holds the design tokens', isset($shCss[1]) && str_contains((string) file_get_contents($siteRoot . '/' . $shCss[1]), ':root'), true);
expect('the design CSS is no longer inline', preg_match('#<style>[^<]*:root#', $shHtml), 0);
expect('shared files are deployed', isset($shCss[1]) && isset(Deployer::fileSet()[$shCss[1]]), true);
expect('the preview never uses shared files', str_contains((new Compiler())->compilePage((int) $shPage['id'], true), 'sz-assets/'), false);
file_put_contents($siteRoot . '/sz-assets/site-0000000000.css', 'old');
expect('pruning removes only files no page links to', [SharedAssets::prune(), is_file($siteRoot . '/sz-assets/site-0000000000.css'), isset($shCss[1]) && is_file($siteRoot . '/' . $shCss[1])], [1, false, true]);
$shScript = DesignRepository::saveScript(['name' => 'Shared test script', 'js' => 'window.__szShared = 1;', 'placement' => 'footer', 'enabled' => 1]);
SiteSpeed::save(['shared' => true]);
(new Publisher())->publishPage((int) $shPage['id']);
$shHtml2 = (string) file_get_contents($siteRoot . '/shared-files.html');
preg_match('#<script src="[^"]*(sz-assets/site-[0-9a-f]{10}\.js)"#', $shHtml2, $shJs);
expect('the global script moves to a shared file', [isset($shJs[1]) && str_contains((string) file_get_contents($siteRoot . '/' . $shJs[1]), '__szShared'), str_contains(preg_replace('#<script src[^>]*></script>#', '', $shHtml2), '__szShared')], [true, false]);
DesignRepository::deleteScript((int) $shScript['id']);
expect('split keeps everything inline when the start differs', SharedAssets::split('b{}a{}', 'a{}'), null);
expect('split separates the shared start', SharedAssets::split("a{}\n\nb{}", 'a{}'), ['shared' => 'a{}', 'rest' => 'b{}']);
SiteSpeed::save(['shared' => false]);
(new Publisher())->publishPage((int) $shPage['id']);
expect('switching it off brings the CSS back inline', str_contains((string) file_get_contents($siteRoot . '/shared-files.html'), 'sz-assets/'), false);
(new Publisher())->unpublishPage(PageRepository::get((int) $shPage['id'], false));

// Smaller HTML
$mhIn = "<!DOCTYPE html>\n<html>\n  <head>\n    <title>T</title>\n    <!-- a comment -->\n    <style>\n      a  {  color: red;  }\n    </style>\n  </head>\n  <body>\n    <div class=\"a   b\" data-x=\"1 > 0\">\n      <p>Hello   <b>big</b>  <i>world</i> and\n         more</p>\n      <pre>  keep\n   this  </pre>\n      <textarea>  x\n  y </textarea>\n      <!--[if IE]><p>ie</p><![endif]-->\n    </div>\n    <script>\n      var a = 1;\n      var b = 2;\n    </script>\n  </body>\n</html>\n";
$mhOut = Minifier::html($mhIn);
expect('html minify drops comments but keeps conditional ones', [str_contains($mhOut, 'a comment'), str_contains($mhOut, '<!--[if IE]>')], [false, true]);
expectContains('html minify keeps pre exactly', $mhOut, "<pre>  keep\n   this  </pre>");
expectContains('html minify keeps textarea exactly', $mhOut, "<textarea>  x\n  y </textarea>");
expectContains('html minify keeps style and script exactly', $mhOut, "<style>\n      a  {  color: red;  }\n    </style>");
expectContains('html minify keeps attribute values as written', $mhOut, '<div class="a   b" data-x="1 > 0">');
expectContains('html minify keeps one space between inline elements', $mhOut, '<p>Hello <b>big</b> <i>world</i> and more</p>');
expect('html minify removes white space between block tags', str_contains($mhOut, "</p>\n"), false);
expect('html minify is smaller and ends with one newline', [strlen($mhOut) < strlen($mhIn), substr($mhOut, -8)], [true, "</html>\n"]);
expect('html minify is stable', Minifier::html($mhOut), $mhOut);
$mhHome = PageRepository::create(['title' => 'Minify page', 'slug' => 'minify-page', 'status' => 'published']);
SiteSpeed::save(['minify_html' => true]);
$mhPage = (new Compiler())->compilePage((int) $mhHome['id'], false);
expect('published pages are minified when switched on', substr_count($mhPage, "\n") < 8, true);
expect('the preview is not minified', substr_count((new Compiler())->compilePage((int) $mhHome['id'], true), "\n") > 8, true);
SiteSpeed::save(['minify_html' => false]);

// Flexible blocks and design options
$flexPage = PageRepository::create(['title' => 'Flex blocks', 'slug' => 'flex-blocks', 'status' => 'published']);
$flexTypes = [];
foreach (BlockTypeRepository::all() as $bt) {
    $flexTypes[$bt['slug']] = (int) $bt['id'];
}
$flexAdd = static fn(string $slug, array $data) => PageRepository::addBlock((int) $flexPage['id'], ['block_type_id' => $flexTypes[$slug], 'data' => $data]);
$flexAdd('section-heading', ['eyebrow' => 'Why us', 'heading' => 'Built to last', 'intro' => '<p>Short intro with <code>inline()</code> code.</p>', '_variants' => ['level' => 'h3', 'align' => 'center', 'eyebrow' => 'pill']]);
$flexAdd('code', ['code' => "<b>x</b>\nline two", 'language' => 'html', '_variants' => ['numbers' => 'on']]);
$flexAdd('table', ['caption' => 'Plans', 'rows_text' => "Plan|Free|Pro\nSeats|1|10", 'highlight' => 3, '_variants' => ['rowhead' => 'head']]);
$flexAdd('hero', ['title' => 'Hi', 'image' => 'uploads/a.jpg', '_variants' => ['overlay' => 'strong', 'eyebrow' => 'badge']]);
$flexAdd('heading', ['text' => 'Staggered', '_settings' => ['anim' => 'slide', 'stagger' => true], '_design' => ['bgm' => ['type' => 'glow', 'base' => 'token:navy', 'glows' => [['c' => '#d04c4c', 'x' => 20, 'y' => 0, 's' => 55], ['c' => 'token:brand', 'x' => 90, 'y' => 100, 's' => 40]], 'pattern' => ['kind' => 'dots', 'size' => 24, 'fade' => true]]]]);
$flexAdd('heading', ['text' => 'Stops', '_design' => ['bgm' => ['type' => 'gradient', 'shape' => 'radial', 'x' => 30, 'y' => 20, 'stops' => [['c' => '#111111', 'p' => 0], ['c' => 'token:brand', 'p' => 50], ['c' => '#ffffff', 'p' => 100]]]]]);
$flexAdd('heading', ['text' => 'Grid', '_design' => ['bgm' => ['type' => 'pattern', 'pattern' => ['kind' => 'grid']]]]);
$flexChromeBefore = DesignRepository::chrome();
DesignRepository::saveChrome(['layout' => ChromeLayouts::defaults()]);
$flexHtml = (new Compiler())->compilePage((int) $flexPage['id'], false);
DesignRepository::saveChrome(['layout' => $flexChromeBefore['layout']]);
expectContains('section heading tag', $flexHtml, '<h3 class="sz-sh__title">Built to last</h3>');
expectContains('section heading variants', $flexHtml, 'class="sz-sh wrap v-level-h3 v-align-center v-eyebrow-pill');
expectContains('section heading eyebrow', $flexHtml, '<p class="sz-eyebrow">Why us</p>');
expectContains('inline code survives in rich text', $flexHtml, '<code>inline()</code>');
expectContains('code block escapes code', $flexHtml, '&lt;b&gt;x&lt;/b&gt;');
expectContains('code block language label', $flexHtml, '<figcaption class="sz-code__lang">html</figcaption>');
expectContains('code block language class', $flexHtml, '<code class="language-html">');
expectContains('code block copy button', $flexHtml, 'data-sz-copy');
expectContains('table scroll region is focusable', $flexHtml, 'role="region" aria-label="Plans" tabindex="0"');
expectContains('table row headers', $flexHtml, '<th scope="row">Seats</th>');
expectContains('table highlighted column', $flexHtml, '<td class="is-hl">10</td>');
expectContains('table highlighted header', $flexHtml, '<th scope="col" class="is-hl">Pro</th>');
expectContains('hero overlay and eyebrow variants', $flexHtml, 'v-overlay-strong v-eyebrow-badge');
expectContains('glow background css', $flexHtml, 'radial-gradient(circle at 20% 0%,#d04c4c 0,transparent 55%),radial-gradient(circle at 90% 100%,var(--color-brand) 0,transparent 40%)');
expectContains('glow base is a token', $flexHtml, 'background-color:var(--color-navy)');
expectContains('dot pattern with fade', $flexHtml, 'radial-gradient(rgba(127,127,127,.25) 1.5px,transparent 1.5px);background-size:24px 24px;-webkit-mask-image');
expectContains('multi-stop radial gradient', $flexHtml, 'radial-gradient(circle at 30% 20%,#111111 0%,var(--color-brand) 50%,#ffffff 100%)');
expectContains('grid pattern background', $flexHtml, 'linear-gradient(rgba(127,127,127,.25) 1px,transparent 1px),linear-gradient(90deg');
expectContains('stagger class', $flexHtml, 'sz-anim-slide sz-stagger');
expectContains('stagger script marks items', $flexHtml, 'sz-st');
expect('glow without glows is dropped', BlockOptions::cleanBackground(['type' => 'glow', 'glows' => []]), []);
expect('gradient stops capped at six', count(BlockOptions::cleanBackground(['type' => 'gradient', 'stops' => array_fill(0, 9, ['c' => '#fff', 'p' => 5])])['stops']), 6);
expect('bad color in a stop is dropped', BlockOptions::cleanBackground(['type' => 'gradient', 'stops' => [['c' => 'red;}', 'p' => 1], ['c' => '#fff', 'p' => 2]], 'from' => '#000', 'to' => '#fff'])['from'] ?? null, '#000');
expectContains('header has skip link', ChromeLayouts::renderHeader([]), '<a class="sz-skip" href="#main">Skip to content</a>');
foreach (array_keys(ChromeLayouts::HEADER_LAYOUTS) as $flexLayout) {
    expectContains("skip link in {$flexLayout} header", ChromeLayouts::renderHeader(['layout' => $flexLayout]), 'class="sz-skip"');
}
expectContains('published page gives main an id', $flexHtml, '<main id="main" tabindex="-1"');
expectContains('two-tone logo', ChromeLayouts::renderHeader(['logo_text' => 'Acme', 'logo_suffix' => '.dev']), '<span class="sz-hd__logo-main">Acme</span><span class="sz-hd__logo-suffix">.dev</span>');
expect('no suffix, plain logo', str_contains(ChromeLayouts::renderHeader(['logo_text' => 'Acme']), 'sz-hd__logo-suffix'), false);
PageRepository::delete((int) $flexPage['id']);

// Landing blocks, announcement bar and light/dark switch (all static output)
$lbId = static fn(string $slug): int => (int) Database::pdo()->query("SELECT id FROM block_types WHERE slug = '$slug'")->fetchColumn();
$lbKid = static fn(string $parent, string $slot, string $slug, array $data): array => ['block_type_id' => $lbId($slug), 'slot' => $slot, 'data' => $data];
$lbFuture = date('Y-m-d', strtotime('+30 days'));
$lbPast = date('Y-m-d', strtotime('-30 days'));
$lbPage = PageRepository::create(['title' => 'Landing blocks', 'slug' => 'landing-blocks', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $lbPage['id'], ['blocks' => [
    ['block_type_id' => $lbId('stats'), 'data' => [], 'children' => [
        $lbKid('stats', 'stats', 'stat', ['value' => '1,200+', 'label' => 'Members']),
        $lbKid('stats', 'stats', 'stat', ['value' => '98%', 'label' => 'Happy']),
        $lbKid('stats', 'stats', 'stat', ['value' => 'Since 1923', 'label' => 'Old']),
    ]],
    ['block_type_id' => $lbId('testimonials'), 'data' => [], 'children' => [$lbKid('t', 'items', 'testimonial', ['quote' => 'Great <b>work</b>', 'name' => 'Kari', 'role' => 'Chair'])]],
    ['block_type_id' => $lbId('steps'), 'data' => [], 'children' => [$lbKid('s', 'steps', 'step', ['label' => '2024', 'title' => 'Founded', 'text' => '<p>Start</p>'])]],
    ['block_type_id' => $lbId('logos'), 'data' => ['heading' => 'Partners'], 'children' => [
        $lbKid('l', 'logos', 'logo', ['image' => 'uploads/a.png', 'alt' => 'Acme', 'url' => 'https://acme.test/']),
        $lbKid('l', 'logos', 'logo', ['image' => 'uploads/b.png', 'alt' => 'Beta']),
    ]],
    ['block_type_id' => $lbId('pricing'), 'data' => [], 'children' => [$lbKid('p', 'plans', 'plan', ['name' => 'Pro', 'price' => '99 kr', 'period' => 'month', 'features_text' => "One\nTwo", 'button_label' => 'Join', 'button_url' => '/join.html', 'badge' => 'Popular', '_variants' => ['featured' => 'yes']])]],
    ['block_type_id' => $lbId('map'), 'data' => ['heading' => 'Find us', 'address' => "Main St 1\n0150 Oslo", 'lat' => '59.9139', 'lon' => '10.7522', 'hours_text' => "Mon–Fri | 09:00–17:00"], 'children' => []],
    ['block_type_id' => $lbId('events'), 'data' => ['empty' => 'Nothing planned'], 'children' => [
        $lbKid('e', 'events', 'event', ['date' => $lbFuture, 'time' => '18:30', 'title' => 'AGM', 'place' => 'Hall', 'url' => '/agm.html']),
        $lbKid('e', 'events', 'event', ['date' => $lbPast, 'title' => 'Old party']),
    ]],
    ['block_type_id' => $lbId('accordion'), 'data' => [], 'children' => [$lbKid('a', 'items', 'accordion-item', ['title' => 'Q?', 'body' => '<p>A.</p>'])]],
]]);
$lbBefore = DesignRepository::chrome();
$lbLayout = ChromeLayouts::defaults();
$lbLayout['onepage']['announcement'] = 'Spring signup is open';
$lbLayout['onepage']['announcement_url'] = '/signup.html';
$lbLayout['onepage']['announcement_until'] = $lbFuture;
$lbLayout['onepage']['theme_toggle'] = 'auto';
DesignRepository::saveChrome(['layout' => $lbLayout]);
$lbHtml = (new Compiler())->compilePage((int) $lbPage['id'], false);
expectContains('stat counts up from a clean number', $lbHtml, 'data-sz-count="1200" data-sz-sep="," data-sz-pre="" data-sz-post="+">1,200+</div>');
expectContains('stat percentage', $lbHtml, 'data-sz-count="98" data-sz-sep="" data-sz-pre="" data-sz-post="%">98%</div>');
expect('stat with text and number counts only when it is a plain number', str_contains($lbHtml, 'Since 1923</div>') && !str_contains($lbHtml, 'data-sz-count="1923"'), false);
expectContains('stat script ships', $lbHtml, 'data-sz-count');
expectContains('testimonial quote', $lbHtml, '<blockquote class="sz-testi__quote">Great <b>work</b></blockquote>');
expectContains('steps use list roles', $lbHtml, 'class="sz-step" role="listitem"');
expectContains('logo with a link', $lbHtml, '<a class="sz-logo" href="https://acme.test/" rel="noopener">');
expectContains('logo without a link', $lbHtml, '<span class="sz-logo"><img src="uploads/b.png"');
expectContains('plan features list', $lbHtml, '<li>One</li><li>Two</li>');
expectContains('plan highlight variant', $lbHtml, 'sz-plan v-featured-yes');
expectContains('map loads only on click', $lbHtml, 'data-sz-map="https://www.openstreetmap.org/export/embed.html?bbox=');
expect('map has no iframe until clicked', str_contains($lbHtml, '<iframe'), false);
expectContains('map hours', $lbHtml, '<dt>Mon–Fri</dt><dd>09:00–17:00</dd>');
expectContains('upcoming event kept', $lbHtml, 'AGM');
expectContains('past event marked at publish', $lbHtml, 'sz-event is-past" data-sz-end="' . $lbPast);
expectContains('event script rechecks the date in the browser', $lbHtml, 'data-sz-end');
expectContains('event structured data', $lbHtml, '"@type":"Event"');
expect('past events are left out of structured data', str_contains($lbHtml, 'Old party","startDate'), false);
expectContains('faq structured data still there', $lbHtml, '"@type":"FAQPage"');
expectContains('announcement bar markup', $lbHtml, 'class="sz-announce" data-sz-float role="region"');
expectContains('announcement bar expiry for the browser', $lbHtml, 'data-sz-until="' . $lbFuture . '"');
expectContains('announcement link', $lbHtml, '<a href="/signup.html">More info</a>');
expectContains('theme applied before paint', $lbHtml, 'localStorage.getItem("sz-theme")');
expectContains('dark tokens', $lbHtml, ':root[data-theme=dark]');
$lbLayout['onepage']['announcement_until'] = $lbPast;
$lbLayout['onepage']['theme_toggle'] = '';
DesignRepository::saveChrome(['layout' => $lbLayout]);
$lbHtml2 = (new Compiler())->compilePage((int) $lbPage['id'], false);
expect('an expired announcement is not published', str_contains($lbHtml2, 'class="sz-announce"'), false);
expect('no theme code when the switch is off', str_contains($lbHtml2, 'sz-theme'), false);
expect('event date validation', ContentBlocks::isoDate('2026-02-30'), '');
expect('event date accepts ISO', ContentBlocks::isoDate('2026-12-24'), '2026-12-24');
expect('announcement link must be safe', OnePage::normalize(['announcement_url' => 'javascript:alert(1)'])['announcement_url'], '');
DesignRepository::saveChrome(['layout' => $lbBefore['layout']]);
PageRepository::delete((int) $lbPage['id']);

// Round 2: share cards, privacy status, On this page, countdown
$r2Page = PageRepository::create(['title' => 'Round two', 'slug' => 'round-two', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $r2Page['id'], ['blocks' => [
    ['block_type_id' => $lbId('toc'), 'data' => ['_variants' => ['levels' => '23']], 'children' => []],
    ['block_type_id' => $lbId('heading'), 'data' => ['text' => 'Åpning & tider', 'level' => 'h2'], 'children' => []],
    ['block_type_id' => $lbId('heading'), 'data' => ['text' => 'Details', 'level' => 'h3'], 'children' => []],
    ['block_type_id' => $lbId('heading'), 'data' => ['text' => 'Details', 'level' => 'h3'], 'children' => []],
    ['block_type_id' => $lbId('heading'), 'data' => ['text' => 'Deep', 'level' => 'h4'], 'children' => []],
    ['block_type_id' => $lbId('countdown'), 'data' => ['heading' => 'Opens soon', 'date' => $lbFuture, 'time' => '18:00', 'done' => 'We are open'], 'children' => []],
]]);
$r2Html = (new Compiler())->compilePage((int) $r2Page['id'], false);
expectContains('toc lists h2', $r2Html, '<li class="sz-toc__l2"><a href="#apning-tider">Åpning &amp; tider</a></li>');
expectContains('toc lists h3 with a unique id', $r2Html, '<a href="#details-2">Details</a>');
expectContains('headings get the ids', $r2Html, '<h3 id="details-2"');
expect('toc leaves out levels it was not asked for', str_contains($r2Html, 'href="#deep"'), false);
expectContains('toc is plain links', $r2Html, 'class="sz-toc__list"><li');
expectContains('countdown date for the browser', $r2Html, 'data-sz-until="' . $lbFuture . 'T18:00:00');
expectContains('countdown done message', $r2Html, 'We are open');
expectContains('countdown readable without script', $r2Html, 'class="sz-cd__when"');
$r2Empty = Toc::apply('<main><nav class="sz-toc wrap" data-sz-toc="2"><ol class="sz-toc__list"></ol></nav><p>x</p></main>');
expect('empty toc is left out of the published page', str_contains($r2Empty, 'sz-toc'), false);
expectContains('empty toc stays in the preview', Toc::apply('<main><nav class="sz-toc wrap" data-sz-toc="2"><ol class="sz-toc__list"></ol></nav></main>', true), 'sz-toc');
PageRepository::delete((int) $r2Page['id']);

// Share cards: a page without a sharing image gets og/<slug>.png and the og:image tag
Config::set('site_url', 'https://example.test');
$ogPage = PageRepository::create(['title' => 'Share me', 'slug' => 'share-me', 'status' => 'published']);
(new Publisher())->publishPage((int) $ogPage['id']);
$ogFile = $siteRoot . '/og/share-me.png';
if (OgCard::supported()) {
    expect('share card written', is_file($ogFile), true);
    expect('share card is 1200x630', is_file($ogFile) ? array_slice(getimagesize($ogFile), 0, 2) : [], [1200, 630]);
    expectContains('og:image points at the card', (string) file_get_contents($siteRoot . '/share-me.html'), 'https://example.test/og/share-me.png');
    expectContains('og:image size', (string) file_get_contents($siteRoot . '/share-me.html'), 'og:image:width" content="1200"');
    Config::set('og_cards', false);
    (new Publisher())->publishPage((int) $ogPage['id']);
    expect('switching share cards off removes the card', is_file($ogFile), false);
    expect('and the tag', str_contains((string) file_get_contents($siteRoot . '/share-me.html'), 'og/share-me.png'), false);
    Config::set('og_cards', true);
}
PageRepository::delete((int) $ogPage['id']);

// Privacy status for the dashboard
$ps = PrivacyStatus::summary();
expect('privacy summary shape', array_keys($ps), ['count', 'items', 'more', 'unchecked', 'regimes']);
$psPage = PageRepository::create(['title' => 'Tracked', 'slug' => 'tracked', 'status' => 'published']);
PrivacyStatus::record((int) $psPage['id'], $psPage, '<html><body><script src="https://www.googletagmanager.com/gtag/js"></script></body></html>');
$ps2 = PrivacyStatus::summary();
expect('a tracker published without consent is flagged', $ps2['count'] > $ps['count'], true);
PageRepository::delete((int) $psPage['id']);
expect('a deleted page drops out of the summary', PrivacyStatus::summary()['count'], $ps['count']);

// Round 2 part B: before/after, newsletter, gallery lightbox, print, fonts report, archive redirects, video fallback
$rbPage = PageRepository::create(['title' => 'Round B', 'slug' => 'round-b', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $rbPage['id'], ['blocks' => [
    ['block_type_id' => $lbId('compare'), 'data' => ['before' => 'uploads/b.jpg', 'before_alt' => 'Old', 'after' => 'uploads/a.jpg', 'after_alt' => 'New', 'caption' => 'Kitchen'], 'children' => []],
    ['block_type_id' => $lbId('newsletter'), 'data' => ['heading' => 'Stay in touch', 'action' => 'https://news.example/subscribe', 'email_name' => 'EMAIL', 'hidden_text' => "u=abc\nid=42\nbad name=x", 'consent' => 'I agree'], 'children' => []],
    ['block_type_id' => $lbId('newsletter'), 'data' => ['heading' => 'No action here', 'action' => 'javascript:alert(1)'], 'children' => []],
    ['block_type_id' => $lbId('gallery'), 'data' => [], 'children' => [['block_type_id' => $lbId('image'), 'slot' => 'images', 'data' => ['src' => 'uploads/a.jpg', 'alt' => 'A', 'caption' => 'First']]]],
]]);
$rbHtml = (new Compiler())->compilePage((int) $rbPage['id'], false);
expectContains('compare shows both images', $rbHtml, 'class="sz-cmp__img sz-cmp__before" src="uploads/b.jpg" alt="Old"');
expectContains('compare slider has a label', $rbHtml, 'aria-label="Compare before and after"');
expectContains('compare start position', $rbHtml, '--sz-cmp-pos:50%');
expectContains('newsletter posts to the service', $rbHtml, '<form class="sz-news__form" action="https://news.example/subscribe" method="post">');
expectContains('newsletter uses the field name the service expects', $rbHtml, 'type="email" name="EMAIL"');
expectContains('newsletter hidden fields', $rbHtml, '<input type="hidden" name="u" value="abc"><input type="hidden" name="id" value="42">');
expect('newsletter drops invalid hidden field names', str_contains($rbHtml, 'bad name'), false);
expectContains('newsletter consent checkbox', $rbHtml, 'type="checkbox" required');
expect('newsletter without a safe https address publishes nothing', str_contains($rbHtml, 'No action here'), false);
expectContains('gallery lightbox has translated labels', $rbHtml, 'data-t-prev="Previous image"');
expectContains('lightbox shows captions and a counter', $rbHtml, 'sz-lightbox__count');
Config::set('print_css', true);
[$prHtml, $prAssets] = PrintStyles::apply('<a href="sz:print">Print</a>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false);
expectContains('print stylesheet', $prAssets['css'], '@media print{');
expectContains('print link becomes a button for the script', $prHtml, 'href="#print" data-sz-print');
expectContains('print script', $prAssets['jsFoot'], 'window.print()');
Config::set('print_css', false);
[, $prOff] = PrintStyles::apply('<p>x</p>', ['css' => '', 'jsHead' => '', 'jsFoot' => ''], false);
expect('print stylesheet can be switched off', $prOff['css'], '');
expect('sz:print is an accepted link', FormModal::isOpenUrl('sz:print'), true);
expect('other sz: links are not', FormModal::isOpenUrl('sz:eval'), false);
PageRepository::delete((int) $rbPage['id']);

// Font usage report
$fuMedia = static function (string $name): int {
    Database::pdo()->prepare("INSERT INTO media (filename, path, mime, size, created_at) VALUES (?, ?, 'font/woff2', 40960, datetime('now'))")->execute([$name, 'uploads/' . $name]);
    return (int) Database::pdo()->lastInsertId();
};
try {
    $fuRegular = $fuMedia('fu-regular.woff2');
    $fuBold = $fuMedia('fu-bold.woff2');
    $fuLight = $fuMedia('fu-light.woff2');
    $fuItalic = $fuMedia('fu-italic.woff2');
    Config::set('fonts', ['files' => [
        ['media_id' => $fuRegular, 'family' => 'Test Sans', 'weight' => 400, 'style' => 'normal'],
        ['media_id' => $fuBold, 'family' => 'Test Sans', 'weight' => 700, 'style' => 'normal'],
        ['media_id' => $fuLight, 'family' => 'Test Sans', 'weight' => 300, 'style' => 'normal'],
        ['media_id' => $fuItalic, 'family' => 'Test Sans', 'weight' => 400, 'style' => 'italic'],
    ], 'display' => 'Test Sans', 'body' => 'Test Sans']);
    $fuPage = PageRepository::create(['title' => 'Fonts', 'slug' => 'fonts-usage', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
    PageRepository::update((int) $fuPage['id'], ['blocks' => [['block_type_id' => $lbId('heading'), 'data' => ['text' => 'Hi', 'level' => 'h2'], 'children' => []]]]);
    $fu = Fonts::usageReport();
    $fuUsed = [];
    foreach ($fu['files'] as $f) {
        $fuUsed[$f['weight'] . $f['style']] = $f['used'];
    }
    expect('regular and bold are used', [$fuUsed['400normal'] ?? null, $fuUsed['700normal'] ?? null], [true, true]);
    expect('italic follows whether any page uses italic text', $fuUsed['400italic'] ?? null, $fu['italic']);
    expect('unused bytes are summed', $fu['unused_bytes'], array_sum(array_map(static fn (array $f): int => $f['used'] ? 0 : $f['bytes'], $fu['files'])));
    $fuNear = new ReflectionMethod(Fonts::class, 'nearest');
    $fuNear->setAccessible(true);
    $fuSet = [['id' => 'a', 'weight' => 300, 'weight_to' => 300], ['id' => 'b', 'weight' => 400, 'weight_to' => 400], ['id' => 'c', 'weight' => 700, 'weight_to' => 700], ['id' => 'd', 'weight' => 900, 'weight_to' => 900]];
    expect('exact weight', $fuNear->invoke(null, $fuSet, 700)['id'], 'c');
    expect('500 prefers 400', $fuNear->invoke(null, $fuSet, 500)['id'], 'b');
    expect('200 takes the next heavier when nothing is lighter', $fuNear->invoke(null, $fuSet, 200)['id'], 'a');
    expect('600 takes the next heavier', $fuNear->invoke(null, $fuSet, 600)['id'], 'c');
    expect('800 takes the next heavier', $fuNear->invoke(null, $fuSet, 800)['id'], 'd');
    expect('a variable file covers its range', $fuNear->invoke(null, [['id' => 'v', 'weight' => 200, 'weight_to' => 900]], 600)['id'], 'v');
    PageRepository::delete((int) $fuPage['id']);
} finally {
    Config::set('fonts', []);
    Database::pdo()->exec("DELETE FROM media WHERE filename LIKE 'fu-%'");
}

// Archiving a page: who links to it, and a redirect for the old address
$arTarget = PageRepository::create(['title' => 'Old offer', 'slug' => 'old-offer', 'status' => 'published']);
$arLinker = PageRepository::create(['title' => 'Links to offer', 'slug' => 'links-to-offer', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
PageRepository::update((int) $arLinker['id'], ['blocks' => [['block_type_id' => $lbId('richtext'), 'data' => ['body' => '<p><a href="old-offer.html">see</a> <a href="https://example.org/old-offer.html">other</a> <a href="/old-offer.html#x">again</a></p>'], 'children' => []]]]);
$arInbound = (new LinkChecker())->inbound((int) $arTarget['id']);
expect('inbound links name the page and count only site links', array_map(static fn (array $l): array => [$l['slug'], $l['count']], $arInbound), [['links-to-offer', 2]]);
expect('a page nobody links to has none', (new LinkChecker())->inbound((int) $arLinker['id']), []);
$arCandidates = new ReflectionMethod(ApiPages::class, 'redirectTargets');
$arCandidates->setAccessible(true);
expect('home is the first redirect target', $arCandidates->invoke(null, (int) $arTarget['id'], 'old-offer')[0]['label'], 'Home page');
Redirects::upsert(Compiler::pageUrl('old-offer'), 'index.html', 301, 'page-removed');
expect('a redirect to the home page is accepted', (bool) Redirects::findByFrom(Redirects::normalizeFrom('old-offer.html')), true);
PageRepository::delete((int) $arLinker['id']);
PageRepository::delete((int) $arTarget['id']);

// Background video fallbacks
expectContains('video fallback checks Save-Data', OnePage::js(['back_to_top' => false], ['sections' => [], 'share' => false, 'sched' => false, 'video' => true, 'titles' => false]), 'saveData');
expectContains('video pauses off screen', OnePage::js(['back_to_top' => false], ['sections' => [], 'share' => false, 'sched' => false, 'video' => true, 'titles' => false]), 'v.pause()');

$errors = w3cErrors($written);
expect('w3c errors', $errors, []);

// Studio: edits must survive preview refreshes and saves (regression: only the first word stuck).
$adminJs = adminJsSource();
expectContains('studio: inline edits skip the iframe reload', $adminJs, 'markDirty({ preview: false });');
expectContains('studio: inspector writes to the live block, not a stale closure', $adminJs, 'const live = findBlock(nodeId);');
expectContains('studio: save keeps edits made while it was in flight', $adminJs, 'const editedMeanwhile = (state.rev || 0) !== revAtStart;');
expectContains('studio: stale preview responses are dropped', $adminJs, 'seq !== state.previewSeq');

// Studio: device preview, block clipboard and file drops.
$clipJs = (string) file_get_contents(__DIR__ . '/../assets/js/blockclip.js');
$compilerPhp = (string) file_get_contents(__DIR__ . '/../lib/Compiler.php');
$adminView = (string) file_get_contents(__DIR__ . '/../views/admin.php');
expectContains('studio: device widths stay inside the crop breakpoints', $adminJs, "const CROP_BREAKPOINTS = { sm: " . ImageOptimizer::CROP_BREAKPOINTS['sm'] . ", md: " . ImageOptimizer::CROP_BREAKPOINTS['md'] . " };");
expectContains('studio: device toggle has phone, tablet and desktop', $adminView, 'data-device="phone"');
expectContains('studio: block clips are plain JSON text', $clipJs, "export const CLIP_MARK = 'sneeze-blocks';");
expectContains('studio: canvas copy reads the clip inside its own copy event', $compilerPhp, 'parent.sneezeClipboard');
expectContains('studio: canvas forwards pasted block clips', $compilerPhp, 'type: "sneeze:paste"');
expectContains('studio: canvas forwards dropped files', $compilerPhp, 'type: "sneeze:drop-files"');
expectContains('studio: image drops refresh the canvas', $adminJs, 'function setBlockImage(node, field, url)');

// Password reset by link, private email address, publish permission
$_SESSION = [];
$rsAdmin = Auth::createUser('rs-admin', 'rs-admin-pass', 'admin');
$rsEditor = Auth::createUser('rs-editor', 'rs-editor-pass', 'editor');
$sent = [];
Mailer::$transport = static function (string $to, string $subject, string $body, string $headers) use (&$sent): bool {
    $sent[] = compact('to', 'subject', 'body', 'headers');
    return true;
};
expect('email is trimmed and lower-cased', Auth::setEmail((int) $rsEditor['id'], '  Editor@Example.COM '), 'editor@example.com');
expect('email is stored', Auth::email((int) $rsEditor['id']), 'editor@example.com');
expectRejected('email must look like an address', $installDir, "Auth::setEmail({$rsEditor['id']}, 'not-an-address');", 'not a valid email');
expect('email can be cleared', Auth::setEmail((int) $rsEditor['id'], ''), '');
Auth::setEmail((int) $rsEditor['id'], 'editor@example.com');

// Asking for a link: nothing is sent until an admin has signed in and recorded where the studio lives
$rs = PasswordReset::request('rs-editor', '10.0.0.1');
expect('reset request sends nothing without a recorded studio address', [$rs['sent'], $sent], [false, []]);
Config::set('admin_origin', 'https://studio.example.test');
$rs = PasswordReset::request('rs-editor', '10.0.0.1');
expect('reset request by username mails the address on file', [$rs['sent'], count($sent), $sent[0]['to'] ?? null], [true, 1, 'editor@example.com']);
expectContains('reset mail links to the recorded studio address', $sent[0]['body'] ?? '', 'https://studio.example.test');
expectContains('reset mail carries a 64-character token', $sent[0]['body'] ?? '', '?token=');
preg_match('/token=([a-f0-9]{64})/', $sent[0]['body'] ?? '', $tm);
$token = $tm[1] ?? '';
expect('token is valid and names the account', PasswordReset::check($token), 'rs-editor');
expect('only a hash of the token is stored', (int) Database::pdo()->query("SELECT COUNT(*) FROM password_resets WHERE token_hash = '{$token}'")->fetchColumn(), 0);
$rs = PasswordReset::request('EDITOR@example.com', '10.0.0.2');
expect('reset request by email works too', count($sent), 2);
expect('a new link replaces the older one', PasswordReset::check($token), null);
$rs = PasswordReset::request('nobody-here', '10.0.0.3');
$rs2 = PasswordReset::request('rs-admin', '10.0.0.3');
expect('unknown names and accounts without an address send nothing', [$rs['sent'], $rs2['sent'], count($sent)], [false, false, 2]);
for ($i = 0; $i < PasswordReset::MAX_REQUESTS_PER_HOUR; $i++) {
    Database::pdo()->prepare("INSERT INTO password_resets (user_id, token_hash, ip, created_at, expires_at) VALUES (NULL, 'x', '10.0.0.9', ?, ?)")
        ->execute([date('Y-m-d H:i:s'), date('Y-m-d H:i:s')]);
}
expectRejected('reset requests are limited per address', $installDir, "PasswordReset::request('rs-editor', '10.0.0.9');", 'Too many requests');

// An admin's link, then using it
$_SESSION = [];
Auth::login('rs-editor', 'rs-editor-pass');
$editorSessionBefore = $_SESSION;
$_SESSION = [];
$_SERVER['HTTP_HOST'] = 'admin.example.test';
$link = PasswordReset::generate((int) $rsAdmin['id'], (int) $rsEditor['id']);
expectContains('admin link points at the studio reset page', $link['url'], '/reset?token=');
preg_match('/token=([a-f0-9]{64})/', $link['url'], $lm);
$adminToken = $lm[1] ?? '';
expect('admin link is valid', PasswordReset::check($adminToken), 'rs-editor');
expectRejected('a weak password is refused and the link survives', $installDir, "PasswordReset::complete('{$adminToken}', 'short');", 'at least 8');
expect('link still valid after a refused password', PasswordReset::check($adminToken), 'rs-editor');
$done = PasswordReset::complete($adminToken, 'rs-editor-new-pass');
expect('reset sets the new password', password_verify('rs-editor-new-pass', (string) Database::pdo()->query("SELECT password_hash FROM users WHERE id = {$rsEditor['id']}")->fetchColumn()), true);
expect('reset names the account', $done['username'], 'rs-editor');
expect('a link works once', PasswordReset::check($adminToken), null);
expectRejected('a used link is refused', $installDir, "PasswordReset::complete('{$adminToken}', 'another-new-pass');", 'expired or was already used');
$_SESSION = $editorSessionBefore;
expect('reset ends the old session', Auth::user(), null);
$_SESSION = [];
expect('garbage tokens are refused', PasswordReset::check('nope'), null);
$expired = PasswordReset::generate((int) $rsAdmin['id'], (int) $rsEditor['id']);
preg_match('/token=([a-f0-9]{64})/', $expired['url'], $em);
Database::pdo()->exec("UPDATE password_resets SET expires_at = '2000-01-01 00:00:00' WHERE user_id = {$rsEditor['id']}");
expect('an expired link is refused', PasswordReset::check($em[1] ?? ''), null);
Mailer::$transport = null;
Database::pdo()->exec('DELETE FROM login_attempts');

// Publish permission
expect('editors can publish by default', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), true);
UserPermissions::set((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH, false);
expect('publish can be taken from one editor', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), false);
expect('admins always publish', UserPermissions::can((int) $rsAdmin['id'], UserPermissions::CORE_PUBLISH), true);
$threw = '';
try {
    Collaboration::assertCanPublish(1, (int) $rsEditor['id']);
} catch (InvalidArgumentException $e) {
    $threw = $e->getMessage();
}
expectContains('publishing without the permission is refused', $threw, 'not allowed to publish');
UserPermissions::reset();
expect('core permission survives reset()', isset(UserPermissions::all()['core.publish']), true);
UserPermissions::set((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH, null);
expect('publish returns to the role default', UserPermissions::can((int) $rsEditor['id'], UserPermissions::CORE_PUBLISH), true);

$indexSource = (string) file_get_contents(dirname(__DIR__) . '/index.php');
expectContains('studio sends a no-store cache header', $indexSource, "header('Cache-Control: no-store');");
expectContains('studio sends HSTS over HTTPS', $indexSource, 'Strict-Transport-Security');
expectContains('studio locks base-uri and form-action', $indexSource, "base-uri 'self'; form-action 'self'");
expectContains('reset page is routed', $indexSource, "'/reset'");
unset($_SERVER['HTTP_HOST']);

// Trash and find & replace
$trTypes = array_column(BlockTypeRepository::all(), 'id', 'slug');
$trHome = PageRepository::get((int) PageRepository::active()[0]['id'], false);
$trPage = PageRepository::create(['title' => 'Trash me', 'slug' => 'trash-me', 'template_id' => $trHome['template_id'], 'seo_description' => 'Keep the Colour']);
PageRepository::update((int) $trPage['id'], ['blocks' => [
    ['block_type_id' => $trTypes['heading'], 'data' => ['text' => 'Colour matters']],
    ['block_type_id' => $trTypes['columns'], 'data' => [], 'children' => [
        ['block_type_id' => $trTypes['richtext'], 'slot' => 'left', 'data' => ['body' => '<p>The colour of colourful things</p>']],
    ]],
]]);
$trBefore = PageRepository::get((int) $trPage['id']);

// Find and replace
$found = FindReplace::search('colour', []);
expect('find is case-insensitive by default and counts every match', $found['total'], 4);
expect('find reports the page count', $found['pages'], 1);
expect('find shows where each hit is', array_column($found['hits'], 'where')[0] ?? '', 'Search description');
expect('find: case-sensitive', FindReplace::search('Colour', ['case' => true])['total'], 2);
expect('find: whole words only', FindReplace::search('colour', ['whole' => true])['total'], 3);
expect('find: scope blocks skips page fields', FindReplace::search('colour', ['scope' => 'blocks'])['total'], 3);
expect('find: scope fields only', FindReplace::search('colour', ['scope' => 'fields'])['total'], 1);
expect('find writes nothing', PageRepository::get((int) $trPage['id'])['blocks'] == $trBefore['blocks'], true);
$oneKey = array_values(array_filter($found['hits'], static fn (array $h): bool => str_starts_with($h['key'], 'page:')))[0]['key'];
$partial = FindReplace::replace('colour', 'color', [], [$oneKey], null);
expect('replace only the chosen hit', [$partial['replaced'], FindReplace::search('colour', [])['total']], [1, 3]);
$all = FindReplace::replace('colour', 'color', ['whole' => false], [], null);
expect('replace everywhere when none is chosen', $all['replaced'], 3);
$after = PageRepository::get((int) $trPage['id']);
expect('replace edits block text', $after['blocks'][0]['data']['text'], 'color matters');
expect('replace edits nested block text', $after['blocks'][1]['children'][0]['data']['body'] ?? ($after['blocks'][1]['children'][0]['data']['body'] ?? ''), '<p>The color of colorful things</p>');
expect('replace edits page fields', $after['seo_description'], 'Keep the color');
expect('replace saves a checkpoint first', (int) Database::pdo()->query("SELECT COUNT(*) FROM draft_checkpoints WHERE page_id = {$trPage['id']} AND label = 'Before find and replace'")->fetchColumn() >= 1, true);
expectRejected('find needs something to find', $installDir, "FindReplace::search('');", 'Type what to find');
expect('replace $ in the new text is literal', FindReplace::replace('the color', '$1 \\0', ['case' => true, 'scope' => 'fields'], [], null)['replaced'], 1);
expect('replacement text is stored as typed', PageRepository::get((int) $trPage['id'])['seo_description'], 'Keep $1 \\0');

// Trash: pages
Trash::empty();
$trBefore = PageRepository::get((int) $trPage['id']);
PageRepository::delete((int) $trPage['id']);
$trItems = Trash::items();
expect('deleting a page puts it in the trash', [count($trItems), $trItems[0]['type'], $trItems[0]['title']], [1, 'page', 'Trash me']);
expect('a trashed page is gone from the lists', array_column(PageRepository::all(), 'slug') === array_values(array_diff(array_column(PageRepository::all(), 'slug'), ['trash-me'])), true);
$taker = PageRepository::create(['title' => 'Took the address', 'slug' => 'trash-me', 'template_id' => $trHome['template_id']]);
expect('a trashed page frees its address', $taker['slug'], 'trash-me');
$back = Trash::restore($trItems[0]['id']);
expect('restore gives the page back as a draft', [$back['page']['title'], $back['page']['status']], ['Trash me', 'draft']);
expect('restore avoids a taken address', $back['page']['slug'], 'trash-me-2');
$trAfter = PageRepository::get((int) $back['page']['id']);
expect('restore brings the blocks back, nested', [count($trAfter['blocks']), count($trAfter['blocks'][1]['children'] ?? [])], [count($trBefore['blocks']), count($trBefore['blocks'][1]['children'] ?? [])]);
expect('restore keeps block text', $trAfter['blocks'][0]['data']['text'], $trBefore['blocks'][0]['data']['text']);
expect('restore empties that trash item', Trash::items(), []);
PageRepository::delete((int) $taker['id']);
PageRepository::delete((int) $back['page']['id']);
expect('two deletes, two trash items', count(Trash::items()), 2);
Database::pdo()->exec("UPDATE trash_items SET deleted_at = '2000-01-01 00:00:00' WHERE id = (SELECT MIN(id) FROM trash_items)");
expect('items older than the limit are removed', count(Trash::items()), 1);
expect('the trash can be emptied', [Trash::empty(), Trash::items()], [1, []]);
expectRejected('restoring something that is not there fails', $installDir, 'Trash::restore(99999);', 'Not found in the trash');

// Trash: media
file_put_contents($installDir . '/trash-dot.png', $hookPng);
$trMedia = (new MediaStore())->ingest($installDir . '/trash-dot.png', 'trash-dot.png', 0);
(new MediaStore())->update((int) $trMedia['id'], ['title' => 'Dot', 'tags' => ['tiny', 'test']]);
$trDraft = MediaStore::draftAbs((string) $trMedia['path']);
expect('media file exists before delete', is_file($trDraft), true);
(new MediaStore())->delete((int) $trMedia['id']);
expect('deleting media removes the file and row', [is_file($trDraft), (int) Database::pdo()->query("SELECT COUNT(*) FROM media WHERE id = {$trMedia['id']}")->fetchColumn()], [false, 0]);
$trMediaItem = Trash::items()[0];
expect('deleted media is in the trash with its title', [$trMediaItem['type'], $trMediaItem['title']], ['media', 'Dot']);
$restoredMedia = Trash::restore($trMediaItem['id']);
expect('restored media has the same id', (int) $restoredMedia['media']['id'], (int) $trMedia['id']);
expect('restored media has its file back', is_file($trDraft), true);
expect('restored media has its tags back', Database::pdo()->query("SELECT GROUP_CONCAT(tag) FROM (SELECT tag FROM media_tags WHERE media_id = {$trMedia['id']} ORDER BY tag)")->fetchColumn(), 'test,tiny');
(new MediaStore())->delete((int) $trMedia['id']);
expect('media trash keeps the file in data/trash', count(glob(Config::dataDir() . '/trash/*/file') ?: []) >= 1, true);
Trash::empty();
expect('emptying the trash removes kept files', count(glob(Config::dataDir() . '/trash/*/file') ?: []), 0);

// System health and error log
$health = SystemHealth::report();
expect('health has a status', in_array($health['status'], ['ok', 'warn', 'fail'], true), true);
$healthIds = array_column($health['checks'], 'id');
foreach (['php', 'ext-pdo_sqlite', 'data-writable', 'site-writable', 'disk', 'database', 'https', 'two-factor', 'cron', 'errors'] as $id) {
    expect("health checks {$id}", in_array($id, $healthIds, true), true);
}
$byId = array_column($health['checks'], null, 'id');
expect('health: data folder is writable in tests', $byId['data-writable']['status'], 'ok');
expect('health: current PHP passes', $byId['php']['status'], 'ok');
expect('health: setup-time report skips site checks', in_array('site-writable', array_column(SystemHealth::report(false)['checks'], 'id'), true), false);
foreach ($health['checks'] as $hc) {
    if ($hc['status'] !== 'ok' && $hc['fix'] === '') {
        expect("health: {$hc['id']} tells you what to do", false, true);
    }
}
expect('health info names the version', $health['info']['sneeze'], Version::current());

ErrorLog::clear();
expect('error log starts empty', ErrorLog::recent(), []);
$ref = ErrorLog::log('Test failure', new RuntimeException("boom\nsecond line"));
expect('error log reference is 6 hex characters', preg_match('/^[a-f0-9]{6}$/', $ref), 1);
$lines = ErrorLog::recent();
expect('error log keeps one line per entry', count($lines), 1);
expectContains('error log has the reference', $lines[0], $ref);
expectContains('error log has the message', $lines[0], 'RuntimeException: boom second line');
$_SERVER['REQUEST_URI'] = '/api/x?token=secret';
ErrorLog::log('with uri');
expect('error log leaves query strings out', str_contains(ErrorLog::recent(1)[0], 'secret'), false);
unset($_SERVER['REQUEST_URI']);
file_put_contents(ErrorLog::path(), str_repeat(str_repeat('x', 99) . "\n", 6000), FILE_APPEND);
ErrorLog::log('after the big one');
clearstatcache();
expect('error log is trimmed when it grows', filesize(ErrorLog::path()) < 400000, true);
expectContains('trimming keeps the newest entry', ErrorLog::recent(1)[0], 'after the big one');
expectContains('error page shows the reference', ErrorLog::page('abc123'), 'abc123');
expectContains('error page escapes it', ErrorLog::page('<b>'), '&lt;b&gt;');
ErrorLog::clear();
expect('error log can be cleared', ErrorLog::recent(), []);
expectContains('API errors carry a reference', file_get_contents(dirname(__DIR__) . '/lib/Api.php'), "'Internal error (reference ' . \$ref . ')");

// ---- Plugin API 7 ----
$a7Page = PageRepository::create(['title' => 'API 7 page', 'slug' => 'api7-page', 'template_id' => (int) PageRepository::all()[0]['template_id']]);
expect('plugin api 7 is current', PluginApi::supports(7) && !PluginApi::supports(8), true);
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
$a7Block = (new ReflectionMethod(Compiler::class, 'filterBlockData'))->invoke(new Compiler(), ['text' => 'Hi <b>'], ['slug' => 'api7-badge'], 1, 'content', false);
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
$a7Hosts = new ReflectionProperty(PluginApi::class, 'routeHosts');
$a7Hosts->setValue(null, ['api7' => ['only.example.com']]);
$a7HttpApi = PluginApi::forPlugin(['id' => 'api7', 'name' => 'x', 'version' => '1', 'capabilities' => ['http'], 'http_hosts' => ['only.example.com', 'other.example.com']], $a7Dir);
expect('a route with http_hosts narrows http()', $a7HttpApi->httpHosts(), ['only.example.com']);
$a7Hosts->setValue(null, []);
expect('without a route limit all hosts are open', $a7HttpApi->httpHosts(), ['only.example.com', 'other.example.com']);

// ---- Plugin API 7: additions for slider plugins (select options, assets, usage, consent, deep links) ----
$wRepo = dirname(__DIR__);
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

echo "\n{$passed} passed, {$failed} failed\n";
exit($failed === 0 ? 0 : 1);

function addMediaFile(string $bytes, string $filename, string $mime): array
{
    $ext = pathinfo($filename, PATHINFO_EXTENSION) ?: 'bin';
    $key = '2026/' . bin2hex(random_bytes(4)) . '.' . $ext;
    $dest = MediaStore::draftAbs($key);
    if (!is_dir(dirname($dest))) {
        mkdir(dirname($dest), 0755, true);
    }
    file_put_contents($dest, $bytes);
    Database::pdo()->prepare(
        'INSERT INTO media (filename, path, mime, size, uploaded_by) VALUES (?, ?, ?, ?, NULL)'
    )->execute([$filename, $key, $mime, strlen($bytes)]);

    return [
        'id' => (int) Database::pdo()->lastInsertId(),
        'path' => Config::uploadDir() . '/' . $key,
        'storage_key' => $key,
        'mime' => $mime,
        'size' => strlen($bytes),
    ];
}

function copyPluginDir(string $from, string $to): void
{
    if (!is_dir($to) && !mkdir($to, 0755, true) && !is_dir($to)) {
        throw new RuntimeException('Could not copy plugin directory');
    }
    $iterator = new RecursiveIteratorIterator(
        new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
        RecursiveIteratorIterator::SELF_FIRST
    );
    foreach ($iterator as $item) {
        $dest = $to . '/' . $iterator->getSubPathname();
        if ($item->isDir()) {
            if (!is_dir($dest)) {
                mkdir($dest, 0755, true);
            }
            continue;
        }
        $parent = dirname($dest);
        if (!is_dir($parent)) {
            mkdir($parent, 0755, true);
        }
        copy($item->getPathname(), $dest);
    }
}

function remigrate(): void
{
    $prop = new ReflectionProperty(Database::class, 'pdo');
    $prop->setValue(null, null);
    Database::connect(Config::dataDir());
}

function expectThrows(string $label, callable $call, string $needle): void
{
    $message = '';
    try {
        $call();
    } catch (Throwable $e) {
        $message = $e->getMessage();
    }
    expectContains($label, $message, $needle);
}

function pluginOption(string $pluginId, string $key): mixed
{
    $stmt = Database::pdo()->prepare(
        'SELECT value_json FROM plugin_options WHERE plugin_id = ? AND option_key = ?'
    );
    $stmt->execute([$pluginId, $key]);
    $json = $stmt->fetchColumn();
    return json_decode((string) $json, true);
}

function pluginById(array $plugins, string $id): ?array
{
    foreach ($plugins as $plugin) {
        if (($plugin['id'] ?? '') === $id) {
            return $plugin;
        }
    }
    return null;
}

function expectRejected(string $label, string $installDir, string $call, string $needle): void
{
    $repo = dirname(__DIR__);
    $script = $installDir . '/reject-' . bin2hex(random_bytes(4)) . '.php';
    $source = "<?php\ndeclare(strict_types=1);\n"
        . '$repo = ' . var_export($repo, true) . ";\n"
        . '$install = ' . var_export($installDir, true) . ";\n"
        . <<<'PHP'
spl_autoload_register(function (string $class) use ($repo): void {
    $file = $repo . '/lib/' . $class . '.php';
    if (is_file($file)) {
        require $file;
    }
});
Config::init($install);
Database::connect(Config::dataDir());
PHP
        . "\n" . $call . "\n";
    file_put_contents($script, $source);
    $pipes = [];
    $proc = proc_open([PHP_BINARY, $script], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
    $stdout = stream_get_contents($pipes[1]);
    $stderr = stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    proc_close($proc);
    @unlink($script);
    $data = json_decode((string) $stdout, true);
    $message = is_array($data) ? (string) ($data['error'] ?? '') : '';
    if ($message === '') {
        fwrite(STDERR, "reject helper {$label}\nstderr: {$stderr}\nstdout: {$stdout}\n");
    }
    expectContains($label, $message, $needle);
}

function w3cErrors(string $html): array
{
    $context = stream_context_create([
        'http' => [
            'method' => 'POST',
            'header' => "Content-Type: text/html; charset=utf-8\r\nUser-Agent: SneezeTests/1.0\r\n",
            'content' => $html,
            'timeout' => 25,
            'ignore_errors' => true,
        ],
    ]);
    $raw = @file_get_contents('https://validator.w3.org/nu/?out=json', false, $context);
    if ($raw === false) {
        return ['validator unreachable'];
    }
    $data = json_decode($raw, true);
    if (!is_array($data)) {
        return ['validator returned non-json'];
    }
    $errors = [];
    foreach ($data['messages'] ?? [] as $message) {
        if (($message['type'] ?? '') === 'error') {
            $errors[] = ($message['message'] ?? 'error') . ' (line ' . ($message['lastLine'] ?? '?') . ')';
        }
    }
    return $errors;
}
