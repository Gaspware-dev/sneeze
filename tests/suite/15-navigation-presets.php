<?php

declare(strict_types=1);

// Suite file (lines 228-1003 of the former tests/run.php). Shares globals and database state with the files before it;
// with --only, the runner replays earlier files silently to rebuild this state.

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

