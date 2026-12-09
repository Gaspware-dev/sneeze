<?php

declare(strict_types=1);

// Suite file (lines 4432-5128 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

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

