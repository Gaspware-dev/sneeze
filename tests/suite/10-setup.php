<?php

declare(strict_types=1);

// Suite file (lines 169-227 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.
// Initialises Config/Database for the temp install. Always run, even with --only.

Config::init(SNEEZE_ROOT);
expect('version current tree', Version::current(), '2.1.5');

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
    expect("vendored editor asset {$vendored}", is_file(SNEEZE_ROOT . '/assets/vendor/' . $vendored), true);
}
// source-check: guards front-end/markup text that has no PHP behaviour to call
$adminView = (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php');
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

