<?php

declare(strict_types=1);

// Suite file (lines 6918-7717 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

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

if (SNEEZE_ONLINE) {
    $errors = w3cErrors($written);
    expect('w3c errors', $errors, []);
} else {
    echo "skip w3c errors (needs network; pass --online)
";
}

// Studio: edits must survive preview refreshes and saves (regression: only the first word stuck).
// source-check: guards front-end/markup text that has no PHP behaviour to call
$adminJs = adminJsSource();
expectContains('studio: inline edits skip the iframe reload', $adminJs, 'markDirty({ preview: false });');
expectContains('studio: inspector writes to the live block, not a stale closure', $adminJs, 'const live = findBlock(nodeId);');
expectContains('studio: save keeps edits made while it was in flight', $adminJs, 'const editedMeanwhile = (state.rev || 0) !== revAtStart;');
expectContains('studio: stale preview responses are dropped', $adminJs, 'seq !== state.previewSeq');

// Studio: device preview, block clipboard and file drops.
$clipJs = (string) file_get_contents(SNEEZE_ROOT . '/assets/js/blockclip.js');
$compilerPhp = (string) file_get_contents(SNEEZE_ROOT . '/lib/CompilePreviewChrome.php');
$adminView = (string) file_get_contents(SNEEZE_ROOT . '/views/admin.php');
expectContains('studio: device widths stay inside the crop breakpoints', $adminJs, "const CROP_BREAKPOINTS = { sm: " . ImageOptimizer::CROP_BREAKPOINTS['sm'] . ", md: " . ImageOptimizer::CROP_BREAKPOINTS['md'] . " };");
expectContains('studio: device toggle has phone, tablet and desktop', $adminView, 'data-device="phone"');
expectContains('studio: block clips are plain JSON text', $clipJs, "export const CLIP_MARK = 'sneeze-blocks';");
expectContains('studio: canvas copy reads the clip inside its own copy event', $compilerPhp, 'parent.sneezeClipboard');
expectContains('studio: canvas forwards pasted block clips', $compilerPhp, 'type: "sneeze:paste"');
expectContains('studio: canvas forwards dropped files', $compilerPhp, 'type: "sneeze:drop-files"');
expectContains('studio: image drops refresh the canvas', $adminJs, 'function setBlockImage(node, field, url)');

