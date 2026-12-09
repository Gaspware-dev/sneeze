<?php

declare(strict_types=1);

// Suite file (lines 1838-1996 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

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

