<?php

declare(strict_types=1);

/**
 * Starter themes and the sample site. Three ready-made looks (light, dark and an experimental one) are
 * applied as ordinary theme packs: brand tokens plus one small stylesheet called "Starter theme" that
 * the next starter replaces. The sample site adds a few drafts that show the stock blocks. Nothing is
 * published and no existing page is touched.
 */
final class Starter
{
    public const STYLESHEET = 'Starter theme';

    /** Variable fonts shipped in assets/fonts, by the family name the site uses. */
    private const BUNDLED_FONTS = [
        'display' => ['family' => 'Playfair Display', 'file' => 'playfair-display-latin.woff2', 'weight' => 600, 'weight_to' => 700],
        'body' => ['family' => 'Source Sans 3', 'file' => 'source-sans-3-latin.woff2', 'weight' => 400, 'weight_to' => 700],
    ];

    /** @var array<string, array<string, mixed>> theme id ("<plugin>.<id>") => definition added by a plugin (API 8) */
    private static array $plugin = [];

    /**
     * Add a starter theme from a plugin (API 8, PluginApi::starterTheme()). The id is stored as "<plugin id>.<id>".
     *
     * @param array<string, mixed> $spec id, name, description?, mode? (light|dark), swatch? (up to 4 colours), tokens?, css?
     * @return array<string, mixed> the registered theme as themes() lists it
     */
    public static function registerTheme(string $pluginId, array $spec): array
    {
        $local = $spec['id'] ?? '';
        if (!is_string($local) || preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $local) !== 1) {
            throw new PluginException('Starter theme id must be lowercase letters, digits, - or _');
        }
        $name = trim((string) ($spec['name'] ?? ''));
        if ($name === '') {
            throw new PluginException('Starter theme name is required');
        }
        $mode = (string) ($spec['mode'] ?? 'light');
        if (!in_array($mode, ['light', 'dark'], true)) {
            throw new PluginException('Starter theme mode must be light or dark');
        }
        $swatch = array_values(array_filter((array) ($spec['swatch'] ?? []), static fn (mixed $c): bool => is_string($c) && preg_match('/^#[0-9a-fA-F]{3,8}$/', $c) === 1));
        $tokens = $spec['tokens'] ?? [];
        if (!is_array($tokens)) {
            throw new PluginException('Starter theme tokens must be an object');
        }
        $css = (string) ($spec['css'] ?? '');
        if (strlen($css) > 200000) {
            throw new PluginException('Starter theme css is too large');
        }
        $id = $pluginId . '.' . $local;
        if (isset(self::$plugin[$id]) || isset(self::definitions()[$id])) {
            throw new PluginException('Starter theme ' . $id . ' is already taken');
        }
        self::$plugin[$id] = [
            'name' => $name,
            'description' => trim((string) ($spec['description'] ?? '')),
            'mode' => $mode,
            'swatch' => array_slice($swatch, 0, 4),
            'tokens' => $tokens,
            'css' => $css,
            'plugin_id' => $pluginId,
        ];
        return ['id' => $id, 'name' => $name, 'description' => self::$plugin[$id]['description'], 'mode' => $mode, 'swatch' => self::$plugin[$id]['swatch'], 'plugin_id' => $pluginId];
    }

    public static function forgetPlugin(string $pluginId): void
    {
        foreach (self::$plugin as $id => $d) {
            if ($d['plugin_id'] === $pluginId) {
                unset(self::$plugin[$id]);
            }
        }
    }

    public static function resetPlugins(): void
    {
        self::$plugin = [];
    }

    /** @return array<string, array<string, mixed>> core definitions, then those added by plugins */
    private static function all(): array
    {
        return self::definitions() + self::$plugin;
    }

    /** @return list<array{id: string, name: string, description: string, mode: string, swatch: list<string>}> */
    public static function themes(): array
    {
        $out = [];
        foreach (self::all() as $id => $d) {
            $out[] = ['id' => $id, 'name' => $d['name'], 'description' => $d['description'], 'mode' => $d['mode'], 'swatch' => $d['swatch']];
        }
        return $out;
    }

    /**
     * @return array<string, mixed> the theme pack
     */
    public static function pack(string $id): array
    {
        $d = self::all()[$id] ?? null;
        if ($d === null) {
            throw new InvalidArgumentException('Unknown starter theme');
        }
        return [
            'format' => ThemePack::FORMAT,
            'version' => ThemePack::VERSION,
            'name' => $d['name'],
            'sneeze' => Version::current(),
            'tokens' => $d['tokens'],
            'stylesheets' => [['name' => self::STYLESHEET, 'css' => $d['css'], 'sort_order' => 50, 'enabled' => 1]],
        ];
    }

    /**
     * @return array{theme: string, pages: list<string>}
     */
    public static function apply(string $id, bool $sample): array
    {
        ThemePack::import(self::pack($id), ['tokens', 'stylesheets'], 'overwrite', true);
        self::applyFonts(self::all()[$id]['fonts'] ?? []);
        return ['theme' => $id, 'pages' => $sample ? self::samplePages() : []];
    }

    /**
     * Use the web fonts Sneeze ships with (assets/fonts): each file is added to the media library once, registered
     * under Design → Your own fonts, and chosen for headings and body text. An empty list lets go of a bundled font
     * a previous starter chose; fonts the owner picked themselves are left alone.
     *
     * @param array{display?: array<string, mixed>, body?: array<string, mixed>} $fonts role => {family, file, weight, weight_to}
     */
    private static function applyFonts(array $fonts): void
    {
        $stored = Fonts::stored();
        $bundled = array_column(self::BUNDLED_FONTS, 'family');
        $roles = ['display' => $stored['display'], 'body' => $stored['body']];
        $files = $stored['files'];
        foreach (['display', 'body'] as $role) {
            $font = $fonts[$role] ?? null;
            if ($font === null) {
                if (in_array($roles[$role], $bundled, true)) {
                    $roles[$role] = '';
                }
                continue;
            }
            $has = false;
            foreach ($files as $f) {
                $has = $has || ($f['family'] === $font['family'] && is_file(MediaStore::draftAbs((string) (self::mediaPath($f['media_id']) ?? ''))));
            }
            if (!$has) {
                $path = dirname(__DIR__) . '/assets/fonts/' . $font['file'];
                $item = is_file($path) ? (new MediaStore())->ingest($path, $font['file'], 0, false, ['dedupe' => true, 'title' => $font['family']]) : null;
                if ($item === null) {
                    continue;
                }
                $files[] = ['media_id' => (int) $item['id'], 'family' => $font['family'], 'weight' => $font['weight'], 'weight_to' => $font['weight_to'], 'style' => 'normal'];
            }
            $roles[$role] = $font['family'];
        }
        Fonts::install($files, $roles['display'], $roles['body']);
    }

    private static function mediaPath(int $id): ?string
    {
        $stmt = Database::pdo()->prepare('SELECT path FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $path = $stmt->fetchColumn();
        return is_string($path) ? $path : null;
    }

    /**
     * Add the sample pages that do not exist yet, as drafts.
     *
     * @return list<string> slugs created
     */
    public static function samplePages(): array
    {
        $pdo = Database::pdo();
        $now = date('Y-m-d H:i:s');
        $template = $pdo->query("SELECT id FROM templates WHERE slug = 'base' ORDER BY id LIMIT 1")->fetchColumn()
            ?: $pdo->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetchColumn();
        if ($template === false) {
            return [];
        }
        $types = [];
        foreach ($pdo->query('SELECT id, slug FROM block_types')->fetchAll() as $row) {
            $types[$row['slug']] = (int) $row['id'];
        }
        $exists = $pdo->prepare('SELECT 1 FROM pages WHERE slug = ?');
        $created = [];
        $pdo->beginTransaction();
        try {
            foreach (self::sample() as $page) {
                $exists->execute([$page['slug']]);
                if ($exists->fetchColumn()) {
                    continue;
                }
                $pageId = Seed::insertPage($pdo, [
                    'title' => $page['title'], 'slug' => $page['slug'], 'template_id' => (int) $template,
                    'seo_description' => $page['description'], 'status' => 'draft',
                ], $now);
                foreach ($page['blocks'] as $order => $block) {
                    self::insertTree($pdo, $pageId, $types, $block, null, 'content', $order);
                }
                $created[] = $page['slug'];
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        return $created;
    }

    /** @return list<array{id: string, name: string, description: string}> */
    public static function onePageTemplates(): array
    {
        $out = [];
        foreach (self::onePageDefinitions() as $id => $d) {
            $out[] = ['id' => $id, 'name' => $d['name'], 'description' => $d['description']];
        }
        return $out;
    }

    /**
     * Turn the home page into a one-page site: its blocks are replaced with the template's sections (each
     * "Show in menu"), the menu becomes the section menu, and the one-page extras the template suits are
     * switched on. Meant for a fresh install: setup calls it before anything is published.
     */
    public static function applyOnePage(string $id, string $lang = 'en'): void
    {
        $d = self::onePageDefinitions($lang === 'nb' ? 'nb' : 'en')[$id] ?? null;
        if ($d === null) {
            throw new InvalidArgumentException('Unknown one-page template');
        }
        $pdo = Database::pdo();
        $home = $pdo->query("SELECT id FROM pages WHERE slug = 'index' ORDER BY id LIMIT 1")->fetchColumn();
        if ($home === false) {
            throw new RuntimeException('There is no home page to fill');
        }
        $types = [];
        foreach ($pdo->query('SELECT id, slug FROM block_types')->fetchAll() as $row) {
            $types[$row['slug']] = (int) $row['id'];
        }
        $pdo->beginTransaction();
        try {
            $pdo->prepare('DELETE FROM page_blocks WHERE page_id = ?')->execute([(int) $home]);
            $pdo->prepare('UPDATE pages SET seo_description = ?, updated_at = ? WHERE id = ?')
                ->execute([$d['description'], date('Y-m-d H:i:s'), (int) $home]);
            foreach ($d['sections'] as $order => $block) {
                self::insertTree($pdo, (int) $home, $types, $block, null, 'content', $order);
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        if (isset($d['theme'])) {
            self::apply($d['theme'], false);
        }
        NavRepository::save($d['nav'] ?? ['mode' => 'sections', 'items' => []]);
        $layout = DesignRepository::chrome()['layout'];
        $layout['header'] = array_merge($layout['header'], ['source' => 'preset', 'show_menu' => true], $d['header'] ?? []);
        $layout['footer'] = array_merge($layout['footer'], ['source' => 'preset'], $d['footer'] ?? []);
        $layout['onepage'] = OnePage::normalize($d['onepage']);
        DesignRepository::saveChrome(['layout' => $layout]);
    }

    /**
     * Set the language of a new site: the public texts (form messages, "Back to top" and so on) come from
     * the Bokmål preset and the base template says lang="nb". The Studio stays English. Meant for setup.
     */
    public static function applyLanguage(string $lang): void
    {
        if (!isset(SiteTexts::PRESETS[$lang])) {
            throw new InvalidArgumentException('Unknown language');
        }
        Config::set(ConfigKeys::SITE_TEXTS, ['preset' => $lang, 'texts' => []]);
        Config::save();
        $code = $lang === 'nb' ? 'nb' : 'en';
        $pdo = Database::pdo();
        foreach ($pdo->query('SELECT id, html FROM templates')->fetchAll() as $row) {
            $html = preg_replace('/(<html\b[^>]*\blang=")[^"]*(")/i', '${1}' . $code . '$2', (string) $row['html'], 1);
            if (is_string($html) && $html !== $row['html']) {
                $pdo->prepare('UPDATE templates SET html = ? WHERE id = ?')->execute([$html, $row['id']]);
            }
        }
    }

    /**
     * Insert a block and, recursively, the blocks in its slots. Unknown block types are skipped.
     *
     * @param array<string, int> $types block type slug => id
     * @param array<string, mixed> $block {type, data, children?: array<slot, list<block>>}
     */
    private static function insertTree(PDO $pdo, int $pageId, array $types, array $block, ?int $parent, string $slot, int $order): void
    {
        if (!isset($types[$block['type']])) {
            return;
        }
        $id = Seed::insertBlock($pdo, $pageId, $types[$block['type']], $parent, $slot, $order, $block['data']);
        foreach ($block['children'] ?? [] as $childSlot => $kids) {
            foreach ($kids as $i => $kid) {
                self::insertTree($pdo, $pageId, $types, $kid, $id, (string) $childSlot, $i);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $design
     * @return array<string, mixed>
     */
    private static function section(string $type, string $label, string $anchor, array $data, array $settings = [], array $design = [], array $children = []): array
    {
        $data['_settings'] = $settings + ['menu' => true, 'menu_label' => $label, 'anchor' => $anchor];
        if ($design !== []) {
            $data['_design'] = $design;
        }
        return ['type' => $type, 'data' => $data, 'children' => $children];
    }

    /**
     * One-page templates. Each is content plus settings, nothing more: sections (blocks flagged "Show in menu"),
     * the one-page extras, and optionally a starter theme ("theme"), a custom menu ("nav", see NavRepository)
     * and header/footer layout settings ("header", "footer", see ChromeLayouts). The text comes out in English
     * or Norwegian Bokmål.
     *
     * @return array<string, array{name: string, description: string, onepage: array<string, mixed>, sections: list<array<string, mixed>>, theme?: string, nav?: array<string, mixed>, header?: array<string, mixed>, footer?: array<string, mixed>}>
     */
    private static function onePageDefinitions(string $lang = 'en'): array
    {
        $t = static fn (string $en, string $nb): string => $lang === 'nb' ? $nb : $en;
        $rich = static fn (string $html): array => ['type' => 'richtext', 'data' => ['body' => $html]];
        $contact = static fn (string $heading, string $intro, string $label = '', string $anchor = 'contact'): array => self::section('contact', $label !== '' ? $label : $t('Contact', 'Kontakt'), $anchor, [
            'heading' => $heading, 'intro' => $intro, 'email' => '', 'phone' => '', 'address' => '',
            'fields' => $t("Name | text | required\nEmail | email | required\nMessage | textarea | required", "Navn | text | required\nE-post | email | required\nMelding | textarea | required"),
            'submit_label' => $t('Send', 'Send'), 'success_message' => $t('Thank you. We will be in touch.', 'Takk! Vi tar kontakt.'), 'destination' => 'Sneeze',
            'form_id' => 'contact', 'endpoint' => '', 'captcha' => 'none', 'captcha_site_key' => '',
        ]);
        $gradient = static fn (string $from, string $to): array => ['bgm' => ['type' => 'gradient', 'from' => $from, 'to' => $to, 'angle' => 135, 'light' => true]];
        // A heading with an intro, then the section's content, in one group that carries the menu entry.
        $block = static fn (string $type, array $data, array $children = []): array => ['type' => $type, 'data' => $data, 'children' => $children];
        $heading = static fn (string $eyebrow, string $title, string $intro): array => $block('section-heading', [
            'eyebrow' => $eyebrow, 'heading' => $title, 'intro' => $intro === '' ? '' : '<p>' . $intro . '</p>', '_variants' => ['align' => 'center', 'eyebrow' => 'pill'],
        ]);
        $card = static fn (string $icon, string $title, string $text): array => $block('card', ['icon' => $icon, 'title' => $title, 'text' => '<p>' . $text . '</p>']);
        $cards = static fn (array $items, string $columns = '3', string $style = 'grid'): array => $block('cards', ['_variants' => ['columns' => $columns, 'style' => $style]], ['cards' => $items]);
        $group = static fn (string $label, string $anchor, array $inside, array $settings = []): array => self::section('group', $label, $anchor, ['_variants' => ['width' => 'wrap', 'gap' => 'l']], $settings, [], ['content' => $inside]);

        return [
            'landing' => [
                'name' => 'Landing page',
                'description' => 'One product or service: hero, benefits, proof, call to action and a contact form.',
                'onepage' => ['shrink_header' => true, 'back_to_top' => true, 'reveal' => 'fade', 'alternate' => true],
                'sections' => [
                    self::section('hero', $t('Home', 'Hjem'), 'home', ['title' => $t('One clear promise, in one line', 'Ett tydelig løfte, på én linje'), 'subtitle' => '<p>' . $t('Say what you offer and who it is for. Replace this text with your own.', 'Fortell hva du tilbyr og hvem det er for. Bytt ut denne teksten med din egen.') . '</p>', 'button_label' => $t('Get in touch', 'Ta kontakt'), 'button_url' => '#contact', 'image' => '']),
                    self::section('columns', $t('Benefits', 'Fordeler'), 'benefits', ['heading' => $t('Why it works', 'Derfor fungerer det')], [], [], [
                        'left' => [$rich('<h3>' . $t('Simple', 'Enkelt') . '</h3><p>' . $t('Explain the first benefit in a sentence or two.', 'Forklar den første fordelen med en setning eller to.') . '</p>')],
                        'right' => [$rich('<h3>' . $t('Fast', 'Raskt') . '</h3><p>' . $t('Explain the second benefit in a sentence or two.', 'Forklar den andre fordelen med en setning eller to.') . '</p>')],
                    ]),
                    self::section('quote', $t('Reviews', 'Omtaler'), 'reviews', ['quote' => '<p>' . $t('A short quote from a happy customer.', 'Et kort sitat fra en fornøyd kunde.') . '</p>', 'cite' => $t('Customer name', 'Kundens navn')]),
                    self::section('cta', $t('Get started', 'Kom i gang'), 'start', ['heading' => $t('Ready when you are', 'Klar når du er'), 'text' => '<p>' . $t('Tell people what happens next.', 'Fortell hva som skjer videre.') . '</p>', 'button_label' => $t('Contact us', 'Kontakt oss'), 'button_url' => '#contact']),
                    $contact($t('Say hello', 'Si hei'), '<p>' . $t('We usually reply within two working days.', 'Vi svarer vanligvis innen to virkedager.') . '</p>'),
                ],
            ],
            'portfolio' => [
                'name' => 'Portfolio',
                'description' => 'A person or studio: intro, selected work, services and a way to get in touch.',
                'onepage' => ['shrink_header' => true, 'dot_nav' => true, 'reveal' => 'slide'],
                'sections' => [
                    self::section('hero', $t('Intro', 'Intro'), 'intro', ['title' => $t('Hi, I am your name', 'Hei, jeg heter ditt navn'), 'subtitle' => '<p>' . $t('A designer, maker or photographer. One sentence about what you do.', 'Designer, håndverker eller fotograf. Én setning om hva du gjør.') . '</p>', 'button_label' => $t('See my work', 'Se arbeidene mine'), 'button_url' => '#work', 'image' => '']),
                    self::section('columns', $t('Work', 'Arbeider'), 'work', ['heading' => $t('Selected work', 'Utvalgte arbeider')], [], [], [
                        'left' => [$rich('<h3>' . $t('Project one', 'Prosjekt én') . '</h3><p>' . $t('What it was and what you did. Add an image block under it.', 'Hva det var og hva du gjorde. Legg til en bildeblokk under.') . '</p>')],
                        'right' => [$rich('<h3>' . $t('Project two', 'Prosjekt to') . '</h3><p>' . $t('What it was and what you did.', 'Hva det var og hva du gjorde.') . '</p>')],
                    ]),
                    self::section('richtext', $t('About', 'Om meg'), 'about', ['body' => '<h2>' . $t('About', 'Om meg') . '</h2><p>' . $t('A short story about you: where you work, what you care about.', 'En kort historie om deg: hvor du jobber og hva du brenner for.') . '</p>']),
                    self::section('columns', $t('Services', 'Tjenester'), 'services', ['heading' => $t('What I can do for you', 'Hva jeg kan gjøre for deg')], [], [], [
                        'left' => [$rich('<h3>' . $t('Service one', 'Tjeneste én') . '</h3><p>' . $t('One line.', 'En linje.') . '</p>')],
                        'right' => [$rich('<h3>' . $t('Service two', 'Tjeneste to') . '</h3><p>' . $t('One line.', 'En linje.') . '</p>')],
                    ]),
                    $contact($t('Let us work together', 'La oss jobbe sammen'), '<p>' . $t('Tell me about your project.', 'Fortell meg om prosjektet ditt.') . '</p>'),
                ],
            ],
            'event' => [
                'name' => 'Event',
                'description' => 'A single event: date and place, program, speakers and an RSVP form.',
                'onepage' => ['shrink_header' => true, 'progress_bar' => true, 'reveal' => 'fade'],
                'sections' => [
                    self::section('hero', $t('Event', 'Arrangement'), 'event', ['title' => $t('Event name', 'Navn på arrangementet'), 'subtitle' => '<p>' . $t('Saturday 12 June, 18:00. Venue name, City.', 'Lørdag 12. juni, kl. 18.00. Lokale, Sted.') . '</p>', 'button_label' => $t('RSVP', 'Meld deg på'), 'button_url' => '#rsvp', 'image' => ''], [], $gradient('#2a2438', '#d04c4c')),
                    self::section('richtext', $t('Program', 'Program'), 'program', ['body' => '<h2>' . $t('Program', 'Program') . '</h2><p><strong>' . $t('18:00', '18.00') . '</strong> ' . $t('Doors open', 'Dørene åpner') . '<br><strong>' . $t('19:00', '19.00') . '</strong> ' . $t('First talk', 'Første innlegg') . '<br><strong>' . $t('21:00', '21.00') . '</strong> ' . $t('Music', 'Musikk') . '</p>']),
                    self::section('columns', $t('Speakers', 'Innledere'), 'speakers', ['heading' => $t('Who is on stage', 'Hvem er på scenen')], [], [], [
                        'left' => [$rich('<h3>' . $t('Speaker one', 'Innleder én') . '</h3><p>' . $t('Role and a line about them.', 'Rolle og en linje om personen.') . '</p>')],
                        'right' => [$rich('<h3>' . $t('Speaker two', 'Innleder to') . '</h3><p>' . $t('Role and a line about them.', 'Rolle og en linje om personen.') . '</p>')],
                    ]),
                    self::section('richtext', $t('Venue', 'Sted'), 'venue', ['body' => '<h2>' . $t('Venue', 'Sted') . '</h2><p>' . $t('Address, how to get there and where to park.', 'Adresse, hvordan du kommer deg dit og hvor du kan parkere.') . '</p>']),
                    $contact($t('RSVP', 'Påmelding'), '<p>' . $t('Tell us you are coming and how many you are.', 'Si fra at du kommer og hvor mange dere er.') . '</p>', $t('RSVP', 'Påmelding'), 'rsvp'),
                ],
            ],
            'restaurant' => [
                'name' => 'Restaurant',
                'description' => 'A restaurant or café: welcome, menu, story, opening hours and a booking form.',
                'onepage' => ['shrink_header' => true, 'back_to_top' => true, 'alternate' => true],
                'sections' => [
                    self::section('hero', $t('Welcome', 'Velkommen'), 'welcome', ['title' => $t('Restaurant name', 'Navn på restauranten'), 'subtitle' => '<p>' . $t('Seasonal food, made from scratch.', 'Sesongmat, laget fra bunnen av.') . '</p>', 'button_label' => $t('Book a table', 'Bestill bord'), 'button_url' => '#book', 'image' => ''], [], $gradient('#3b2a1e', '#a4572e')),
                    self::section('columns', $t('Menu', 'Meny'), 'menu', ['heading' => $t('Menu', 'Meny')], [], [], [
                        'left' => [$rich('<h3>' . $t('Starters', 'Forretter') . '</h3><p>' . $t('Dish one, 120<br>Dish two, 140', 'Rett én, 120<br>Rett to, 140') . '</p>')],
                        'right' => [$rich('<h3>' . $t('Mains', 'Hovedretter') . '</h3><p>' . $t('Dish one, 240<br>Dish two, 260', 'Rett én, 240<br>Rett to, 260') . '</p>')],
                    ]),
                    self::section('richtext', $t('Our story', 'Vår historie'), 'story', ['body' => '<h2>' . $t('Our story', 'Vår historie') . '</h2><p>' . $t('Who cooks, where the food comes from, and why.', 'Hvem som lager maten, hvor råvarene kommer fra, og hvorfor.') . '</p>']),
                    self::section('richtext', $t('Hours', 'Åpningstider'), 'hours', ['body' => '<h2>' . $t('Opening hours', 'Åpningstider') . '</h2><p>' . $t('Tue–Sat 16:00–23:00<br>Sun–Mon closed', 'Tirs–lør 16.00–23.00<br>Søn–man stengt') . '</p><p>' . $t('Address, City', 'Adresse, Sted') . '</p>']),
                    $contact($t('Book a table', 'Bestill bord'), '<p>' . $t('Tell us the day, the time and how many you are.', 'Si fra om dag, tidspunkt og hvor mange dere er.') . '</p>', $t('Book', 'Bestill'), 'book'),
                ],
            ],
            'association' => [
                'name' => 'Association',
                'description' => 'A club, band or non-profit: about, groups, rehearsals, activities, how to join, support, contact and privacy. Grouped menu, logo tab and a floating contact button. Brand theme.',
                'theme' => 'heritage',
                'onepage' => ['shrink_header' => true, 'back_to_top' => true, 'reveal' => 'fade', 'alternate' => true, 'contact_button' => $t('Contact us', 'Kontakt oss'), 'contact_form' => 'contact'],
                'header' => ['layout' => 'logotab', 'theme' => 'dark', 'sticky' => true, 'show_menu' => true],
                'footer' => [
                    'layout' => 'centered', 'theme' => 'dark',
                    'text' => '© {{site.year}} {{site.title}}',
                    'links' => [['label' => $t('Privacy', 'Personvern'), 'url' => '#privacy']],
                ],
                'nav' => ['mode' => 'custom', 'items' => [
                    ['type' => 'group', 'label' => $t('About us', 'Om oss'), 'children' => [
                        ['type' => 'link', 'label' => $t('Who we are', 'Hvem vi er'), 'url' => '#about'],
                        ['type' => 'link', 'label' => $t('Groups', 'Grupper'), 'url' => '#groups'],
                    ]],
                    ['type' => 'group', 'label' => $t('Take part', 'Delta'), 'children' => [
                        ['type' => 'link', 'label' => $t('Rehearsals', 'Øvelser'), 'url' => '#rehearsals'],
                        ['type' => 'link', 'label' => $t('Activities', 'Aktiviteter'), 'url' => '#activities'],
                        ['type' => 'link', 'label' => $t('Join us', 'Bli med'), 'url' => '#join'],
                    ]],
                    ['type' => 'link', 'label' => $t('Support us', 'Støtt oss'), 'url' => '#support'],
                    ['type' => 'link', 'label' => $t('Contact', 'Kontakt'), 'url' => '#contact'],
                ]],
                'sections' => [
                    self::section('hero', $t('Home', 'Hjem'), 'home', [
                        'eyebrow' => $t('Since 1900 · Your town', 'Siden 1900 · Din by'),
                        'title' => $t('Association name', 'Foreningens navn'),
                        'subtitle' => '<p>' . $t('One or two sentences on what the association is and who it is for. Replace this text with your own.', 'Én eller to setninger om hva foreningen er og hvem den er for. Bytt ut denne teksten med din egen.') . '</p>',
                        'button_label' => $t('Join us', 'Bli med'), 'button_url' => '#join',
                        'button2_label' => $t('Contact us', 'Kontakt oss'), 'button2_url' => 'sz:form', 'button2_icon' => 'mail',
                        'note' => $t('New members are welcome all year.', 'Nye medlemmer er velkomne hele året.'),
                        'image' => '', '_variants' => ['style' => 'dark', 'align' => 'centered', 'eyebrow' => 'pill'],
                    ], [], $gradient('#1c2540', '#2a2438')),
                    $group($t('About us', 'Om oss'), 'about', [
                        $heading($t('About us', 'Om oss'), $t('Who we are', 'Hvem vi er'), $t('A short introduction to the association and what it stands for.', 'En kort introduksjon til foreningen og hva den står for.')),
                        $cards([
                            $card('🎯', $t('Our purpose', 'Vårt formål'), $t('What the association exists to do.', 'Hva foreningen er til for.')),
                            $card('📜', $t('Our history', 'Vår historie'), $t('When it started and how it has grown.', 'Når den ble startet og hvordan den har vokst.')),
                            $card('🤝', $t('Our community', 'Vårt fellesskap'), $t('Who takes part and what they get out of it.', 'Hvem som er med og hva de får ut av det.')),
                        ]),
                    ]),
                    $group($t('Groups', 'Grupper'), 'groups', [
                        $heading($t('Groups', 'Grupper'), $t('Find your group', 'Finn din gruppe'), $t('Something for every age and level.', 'Noe for alle aldre og nivåer.')),
                        $cards([
                            $card('🎺', $t('Group one', 'Gruppe én'), $t('Who it is for and what you do together.', 'Hvem den er for og hva dere gjør sammen.')),
                            $card('🥁', $t('Group two', 'Gruppe to'), $t('Who it is for and what you do together.', 'Hvem den er for og hva dere gjør sammen.')),
                            $card('🎶', $t('Group three', 'Gruppe tre'), $t('Who it is for and what you do together.', 'Hvem den er for og hva dere gjør sammen.')),
                            $card('⭐', $t('Group four', 'Gruppe fire'), $t('Who it is for and what you do together.', 'Hvem den er for og hva dere gjør sammen.')),
                        ], '4'),
                    ]),
                    $group($t('Rehearsals', 'Øvelser'), 'rehearsals', [
                        $heading($t('Rehearsals', 'Øvelser'), $t('When and where we meet', 'Når og hvor vi møtes'), ''),
                        $block('table', [
                            'caption' => '', 'highlight' => '',
                            'rows_text' => $t("Group | Day | Time | Place\nGroup one | Monday | 18:00–20:00 | Main hall\nGroup two | Wednesday | 17:00–18:30 | Room 2\nGroup three | Thursday | 19:00–21:00 | Main hall", "Gruppe | Dag | Tid | Sted\nGruppe én | Mandag | 18.00–20.00 | Storsalen\nGruppe to | Onsdag | 17.00–18.30 | Rom 2\nGruppe tre | Torsdag | 19.00–21.00 | Storsalen"),
                            '_variants' => ['header' => 'header', 'stripes' => 'striped', 'rowhead' => 'head', 'density' => 'roomy'],
                        ]),
                    ]),
                    $group($t('Activities', 'Aktiviteter'), 'activities', [
                        $heading($t('Activities', 'Aktiviteter'), $t('What is coming up', 'Hva som skjer'), ''),
                        $cards([
                            $card('', $t('Spring concert', 'Vårkonsert'), $t('March · Town hall', 'Mars · Rådhuset')),
                            $card('', $t('National Day parade', '17. mai-toget'), $t('17 May · Town centre', '17. mai · Sentrum')),
                            $card('', $t('Summer trip', 'Sommertur'), $t('June · Details to come', 'Juni · Mer informasjon kommer')),
                            $card('', $t('Christmas concert', 'Julekonsert'), $t('December · Church', 'Desember · Kirken')),
                        ], '1', 'row'),
                    ]),
                    $group($t('Join us', 'Bli med'), 'join', [
                        $heading($t('Join us', 'Bli med'), $t('Become a member', 'Bli medlem'), $t('Everyone is welcome. Here is how to start.', 'Alle er velkomne. Slik kommer du i gang.')),
                        $block('callout', ['icon' => '👋', 'title' => $t('Come and try it first', 'Kom og prøv først'), 'body' => '<p>' . $t('Visit a rehearsal for free. No sign-up needed.', 'Kom innom en øvelse uten kostnad. Du trenger ikke melde deg på.') . '</p>', '_variants' => ['tone' => 'highlight']]),
                        $block('list', ['items_text' => $t("Pick a group above and come to a rehearsal.\nTalk to the leader about what suits you.\nSign up and get your membership.", "Velg en gruppe over og kom på en øvelse.\nSnakk med lederen om hva som passer deg.\nMeld deg inn og bli medlem."), '_variants' => ['style' => 'number']]),
                    ]),
                    $group($t('Support us', 'Støtt oss'), 'support', [
                        $heading($t('Support us', 'Støtt oss'), $t('Help us keep going', 'Hjelp oss videre'), $t('Your support pays for instruments, uniforms and trips.', 'Støtten din går til instrumenter, uniformer og turer.')),
                        $block('callout', ['icon' => '💛', 'title' => $t('Give a gift', 'Gi en gave'), 'body' => '<p>' . $t('Account number or payment details. Say how a gift is used and whether it is tax deductible.', 'Kontonummer eller betalingsinformasjon. Fortell hva gaven brukes til og om den gir skattefradrag.') . '</p>', '_variants' => ['tone' => 'price']]),
                    ]),
                    self::section('cta', $t('Promo', 'Kampanje'), 'promo', [
                        'heading' => $t('A big day is coming', 'En stor dag nærmer seg'),
                        'text' => '<p>' . $t('Use this band for the next concert, a membership drive or any one thing you want people to notice.', 'Bruk dette feltet til neste konsert, en medlemskampanje eller noe annet du vil at folk skal legge merke til.') . '</p>',
                        'button_label' => $t('Read more', 'Les mer'), 'button_url' => '#activities',
                    ], ['menu' => false]),
                    self::section('contact', $t('Contact', 'Kontakt'), 'contact', [
                        'heading' => $t('Contact us', 'Kontakt oss'),
                        'intro' => '<p>' . $t('Questions about joining, concerts or hiring us? Write to us.', 'Spørsmål om medlemskap, konserter eller bestilling? Skriv til oss.') . '</p>',
                        'email' => '{{site.email}}', 'phone' => '{{site.phone}}', 'address' => '{{site.address}}',
                        'fields' => $t("Name | text | required\nEmail | email | required\nMessage | textarea | required", "Navn | text | required\nE-post | email | required\nMelding | textarea | required"),
                        'submit_label' => $t('Send', 'Send'), 'success_message' => $t('Thank you. We will be in touch.', 'Takk! Vi tar kontakt.'), 'destination' => 'Sneeze',
                        'form_id' => 'contact', 'endpoint' => '', 'captcha' => 'none', 'captcha_site_key' => '', 'modal_label' => $t('Write to us', 'Skriv til oss'),
                        '_variants' => ['show' => 'modal'],
                    ]),
                    self::section('privacy', $t('Privacy', 'Personvern'), 'privacy', ['heading' => '', 'retention' => '', 'extra' => '', '_variants' => ['language' => 'auto']], ['menu' => false]),
                ],
            ],
        ];
    }

    /** @return list<array{title: string, slug: string, description: string, blocks: list<array<string, mixed>>}> */
    private static function sample(): array
    {
        $rich = static fn (string $html): array => ['type' => 'richtext', 'data' => ['body' => $html]];
        return [
            [
                'title' => 'Services', 'slug' => 'services', 'description' => 'What we do and how we work.',
                'blocks' => [
                    ['type' => 'heading', 'data' => ['text' => 'What we do', 'level' => 'h1']],
                    ['type' => 'richtext', 'data' => ['body' => '<p class="lede">Three things done well. Replace this text with your own and publish when you are ready.</p>']],
                    ['type' => 'columns', 'data' => ['heading' => 'Our services'], 'children' => [
                        'left' => [$rich('<h3>Design</h3><p>Pages built from blocks and templates, so every page matches.</p>')],
                        'right' => [$rich('<h3>Build</h3><p>Fast static pages: no database lookups when a visitor arrives.</p>')],
                    ]],
                    ['type' => 'cta', 'data' => ['heading' => 'Have a project in mind?', 'text' => '<p>Tell us what you need.</p>', 'button_label' => 'Get in touch', 'button_url' => 'contact.html']],
                ],
            ],
            [
                'title' => 'Contact', 'slug' => 'contact', 'description' => 'Get in touch.',
                'blocks' => [
                    ['type' => 'heading', 'data' => ['text' => 'Get in touch', 'level' => 'h1']],
                    ['type' => 'richtext', 'data' => ['body' => '<p>We usually reply within two working days.</p>']],
                    ['type' => 'form', 'data' => [
                        'heading' => 'Send a message', 'intro' => '', 'fields' => "Name | text | required\nEmail | email | required\nMessage | textarea | required",
                        'submit_label' => 'Send', 'success_message' => 'Thank you. We will be in touch.', 'destination' => 'Sneeze', 'form_id' => 'contact',
                        'endpoint' => '', 'captcha' => 'none', 'captcha_site_key' => '',
                    ]],
                ],
            ],
            [
                'title' => 'Journal', 'slug' => 'journal', 'description' => 'News and notes.',
                'blocks' => [
                    ['type' => 'heading', 'data' => ['text' => 'Journal', 'level' => 'h1']],
                    ['type' => 'quote', 'data' => ['quote' => '<p>Write the first post, then delete this page or keep it as a template.</p>', 'cite' => 'Sneeze']],
                    ['type' => 'richtext', 'data' => ['body' => '<p>Posts, news and announcements go here. Install the Tissue plugin for a full blog with archives and feeds.</p>']],
                ],
            ],
        ];
    }

    /** @return array<string, array{name: string, description: string, mode: string, swatch: list<string>, tokens: array<string, mixed>, css: string, fonts?: array<string, array<string, mixed>>}> */
    private static function definitions(): array
    {
        $base = Seed::tokens();
        $font = ['display' => 'Georgia, "Times New Roman", serif', 'body' => 'system-ui, "Segoe UI", sans-serif'];
        return [
            'daylight' => [
                'name' => 'Daylight',
                'description' => 'Light and airy. White header, blue accent, generous space.',
                'mode' => 'light',
                'swatch' => ['#ffffff', '#f5f7fb', '#2563eb', '#0f172a'],
                'tokens' => [
                    'color' => ['brand' => '#2563eb', 'brand-dark' => '#1d4ed8', 'navy' => '#0f172a', 'cream' => '#f5f7fb', 'white' => '#ffffff', 'text' => '#1e293b', 'muted' => '#475569', 'border' => '#dbe2ee', 'gold' => '#b45309'],
                    'font' => ['display' => '"Iowan Old Style", Georgia, serif', 'body' => $font['body']],
                    'width' => $base['width'],
                    'radius' => ['md' => '10px'],
                ],
                'css' => <<<'CSS'
.site-header { background: var(--color-white); color: var(--color-text); border-bottom: 1px solid var(--color-border); }
.site-logo { color: var(--color-navy); }
.site-nav a { color: var(--color-muted); }
.site-nav a.is-current, .site-nav a.is-active, .site-nav a:hover { color: var(--color-brand); }
.site-nav__sub { background: var(--color-white); border: 1px solid var(--color-border); }
.site-footer { background: var(--color-white); }
CSS,
            ],
            'midnight' => [
                'name' => 'Midnight',
                'description' => 'Dark and calm. Deep blue surfaces with a warm amber accent.',
                'mode' => 'dark',
                'swatch' => ['#0d1020', '#171b30', '#f5b84b', '#e8eaf6'],
                'tokens' => [
                    'color' => ['brand' => '#f5b84b', 'brand-dark' => '#ffd07a', 'navy' => '#e8eaf6', 'cream' => '#0d1020', 'white' => '#171b30', 'text' => '#d7dbee', 'muted' => '#9aa3c4', 'border' => '#2b3152', 'gold' => '#f5b84b'],
                    'font' => $font,
                    'width' => $base['width'],
                    'radius' => ['md' => '12px'],
                ],
                'css' => <<<'CSS'
.site-header { background: var(--color-white); color: var(--color-text); border-bottom: 1px solid var(--color-border); }
.site-logo { color: var(--color-navy); }
.site-nav a { color: var(--color-muted); }
.site-nav a.is-current, .site-nav a.is-active, .site-nav a:hover { color: var(--color-brand); }
.site-nav__sub { background: var(--color-white); border: 1px solid var(--color-border); }
.btn, .btn:hover { color: #0d1020; }
.site-footer { border-color: var(--color-border); }
::selection { background: var(--color-brand); color: #0d1020; }
CSS,
            ],
            'riso' => [
                'name' => 'Riso',
                'description' => 'Experimental. Loud print-shop look: monospace type, thick outlines, hard shadows.',
                'mode' => 'light',
                'swatch' => ['#fff7e0', '#ff5d8f', '#1b1b1b', '#3b82f6'],
                'tokens' => [
                    'color' => ['brand' => '#ff5d8f', 'brand-dark' => '#e0457a', 'navy' => '#1b1b1b', 'cream' => '#fff7e0', 'white' => '#ffffff', 'text' => '#1b1b1b', 'muted' => '#4a4a4a', 'border' => '#1b1b1b', 'gold' => '#3b82f6'],
                    'font' => ['display' => '"Courier New", ui-monospace, monospace', 'body' => 'ui-monospace, "SFMono-Regular", Menlo, monospace'],
                    'width' => ['wrap' => '1040px'],
                    'radius' => ['md' => '0'],
                ],
                'css' => <<<'CSS'
body { font-size: 1rem; }
h1, h2, h3, h4 { text-transform: uppercase; letter-spacing: -0.02em; }
.site-header { background: var(--color-brand); border-bottom: 4px solid var(--color-navy); }
.site-logo { color: var(--color-navy); text-transform: uppercase; font-weight: 700; }
.site-nav a, .site-nav a.is-current, .site-nav a.is-active { color: var(--color-navy); text-decoration: underline; text-decoration-thickness: 3px; text-underline-offset: 4px; }
.site-nav a:hover { background: var(--color-navy); color: var(--color-cream); text-decoration: none; }
.site-nav__sub { background: var(--color-white); border: 3px solid var(--color-navy); border-radius: 0; box-shadow: 6px 6px 0 var(--color-navy); }
.btn { border: 3px solid var(--color-navy); border-radius: 0; background: var(--color-gold); color: var(--color-navy); box-shadow: 5px 5px 0 var(--color-navy); text-transform: uppercase; }
.btn:hover { background: var(--color-brand); color: var(--color-navy); transform: translate(2px, 2px); box-shadow: 3px 3px 0 var(--color-navy); }
a { text-decoration: underline; }
.site-footer { border-top: 4px solid var(--color-navy); }
@media (prefers-reduced-motion: reduce) { .btn:hover { transform: none; } }
CSS,
            ],
            'heritage' => [
                'name' => 'Heritage',
                'description' => 'Warm and traditional. Red and gold on cream, navy header and footer, Playfair Display headings and Source Sans text.',
                'mode' => 'light',
                'swatch' => ['#faf5ea', '#b5252f', '#c9a24b', '#1c2540'],
                'fonts' => ['display' => self::BUNDLED_FONTS['display'], 'body' => self::BUNDLED_FONTS['body']],
                'tokens' => [
                    'color' => ['brand' => '#b5252f', 'brand-dark' => '#8f1d25', 'navy' => '#1c2540', 'cream' => '#faf5ea', 'white' => '#ffffff', 'text' => '#232a3b', 'muted' => '#5b6275', 'border' => '#e4dcc8', 'gold' => '#c9a24b'],
                    'font' => ['display' => 'Georgia, "Times New Roman", serif', 'body' => $font['body']],
                    'width' => $base['width'],
                    'radius' => ['md' => '6px'],
                ],
                'css' => <<<'CSS'
h1, h2, h3 { font-weight: 700; letter-spacing: -0.01em; }
.site-header { background: var(--color-navy); }
.site-nav a.is-current, .site-nav a.is-active, .site-nav a:hover { color: var(--color-gold); }
.btn { background: var(--color-brand); border-radius: var(--radius-md); }
.btn:hover { background: var(--color-brand-dark); }
.sz-callout { border-left-color: var(--color-gold); }
.sz-table thead th.is-hl { background: var(--color-navy); border-bottom-color: var(--color-gold); }
CSS,
            ],
        ];
    }
}
