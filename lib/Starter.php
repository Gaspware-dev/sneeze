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

    /** @return list<array{id: string, name: string, description: string, mode: string, swatch: list<string>}> */
    public static function themes(): array
    {
        $out = [];
        foreach (self::definitions() as $id => $d) {
            $out[] = ['id' => $id, 'name' => $d['name'], 'description' => $d['description'], 'mode' => $d['mode'], 'swatch' => $d['swatch']];
        }
        return $out;
    }

    /**
     * @return array<string, mixed> the theme pack
     */
    public static function pack(string $id): array
    {
        $d = self::definitions()[$id] ?? null;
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
        return ['theme' => $id, 'pages' => $sample ? self::samplePages() : []];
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
                    if (!isset($types[$block['type']])) {
                        continue;
                    }
                    $parent = Seed::insertBlock($pdo, $pageId, $types[$block['type']], null, 'content', $order, $block['data']);
                    foreach ($block['children'] ?? [] as $slot => $kids) {
                        foreach ($kids as $i => $kid) {
                            Seed::insertBlock($pdo, $pageId, $types[$kid['type']], $parent, (string) $slot, $i, $kid['data']);
                        }
                    }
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
    public static function applyOnePage(string $id): void
    {
        $d = self::onePageDefinitions()[$id] ?? null;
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
                if (!isset($types[$block['type']])) {
                    continue;
                }
                $parent = Seed::insertBlock($pdo, (int) $home, $types[$block['type']], null, 'content', $order, $block['data']);
                foreach ($block['children'] ?? [] as $slot => $kids) {
                    foreach ($kids as $i => $kid) {
                        if (isset($types[$kid['type']])) {
                            Seed::insertBlock($pdo, (int) $home, $types[$kid['type']], $parent, (string) $slot, $i, $kid['data']);
                        }
                    }
                }
            }
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }
        NavRepository::save(['mode' => 'sections', 'items' => []]);
        $layout = DesignRepository::chrome()['layout'];
        $layout['header']['source'] = 'preset';
        $layout['header']['show_menu'] = true;
        $layout['onepage'] = OnePage::normalize($d['onepage']);
        DesignRepository::saveChrome(['layout' => $layout]);
    }

    /**
     * @param array<string, mixed> $data
     * @param array<string, mixed> $settings
     * @param array<string, mixed> $design
     * @return array<string, mixed>
     */
    private static function section(string $type, string $label, string $anchor, array $data, array $settings = [], array $design = [], array $children = []): array
    {
        $data['_settings'] = ['menu' => true, 'menu_label' => $label, 'anchor' => $anchor] + $settings;
        if ($design !== []) {
            $data['_design'] = $design;
        }
        return ['type' => $type, 'data' => $data, 'children' => $children];
    }

    /** @return array<string, array{name: string, description: string, onepage: array<string, mixed>, sections: list<array<string, mixed>>}> */
    private static function onePageDefinitions(): array
    {
        $rich = static fn (string $html): array => ['type' => 'richtext', 'data' => ['body' => $html]];
        $contact = static fn (string $heading, string $intro, string $label = 'Contact', string $anchor = 'contact'): array => self::section('contact', $label, $anchor, [
            'heading' => $heading, 'intro' => $intro, 'email' => '', 'phone' => '', 'address' => '',
            'fields' => "Name | text | required\nEmail | email | required\nMessage | textarea | required",
            'submit_label' => 'Send', 'success_message' => 'Thank you. We will be in touch.', 'destination' => 'Sneeze',
            'form_id' => 'contact', 'endpoint' => '', 'captcha' => 'none', 'captcha_site_key' => '',
        ]);
        $gradient = static fn (string $from, string $to): array => ['bgm' => ['type' => 'gradient', 'from' => $from, 'to' => $to, 'angle' => 135, 'light' => true]];

        return [
            'landing' => [
                'name' => 'Landing page',
                'description' => 'One product or service: hero, benefits, proof, call to action and a contact form.',
                'onepage' => ['shrink_header' => true, 'back_to_top' => true, 'reveal' => 'fade', 'alternate' => true],
                'sections' => [
                    self::section('hero', 'Home', 'home', ['title' => 'One clear promise, in one line', 'subtitle' => '<p>Say what you offer and who it is for. Replace this text with your own.</p>', 'button_label' => 'Get in touch', 'button_url' => '#contact', 'image' => '']),
                    self::section('columns', 'Benefits', 'benefits', ['heading' => 'Why it works'], [], [], [
                        'left' => [$rich('<h3>Simple</h3><p>Explain the first benefit in a sentence or two.</p>')],
                        'right' => [$rich('<h3>Fast</h3><p>Explain the second benefit in a sentence or two.</p>')],
                    ]),
                    self::section('quote', 'Reviews', 'reviews', ['quote' => '<p>A short quote from a happy customer.</p>', 'cite' => 'Customer name']),
                    self::section('cta', 'Get started', 'start', ['heading' => 'Ready when you are', 'text' => '<p>Tell people what happens next.</p>', 'button_label' => 'Contact us', 'button_url' => '#contact']),
                    $contact('Say hello', '<p>We usually reply within two working days.</p>'),
                ],
            ],
            'portfolio' => [
                'name' => 'Portfolio',
                'description' => 'A person or studio: intro, selected work, services and a way to get in touch.',
                'onepage' => ['shrink_header' => true, 'dot_nav' => true, 'reveal' => 'slide'],
                'sections' => [
                    self::section('hero', 'Intro', 'intro', ['title' => 'Hi, I am your name', 'subtitle' => '<p>A designer, maker or photographer. One sentence about what you do.</p>', 'button_label' => 'See my work', 'button_url' => '#work', 'image' => '']),
                    self::section('columns', 'Work', 'work', ['heading' => 'Selected work'], [], [], [
                        'left' => [$rich('<h3>Project one</h3><p>What it was and what you did. Add an image block under it.</p>')],
                        'right' => [$rich('<h3>Project two</h3><p>What it was and what you did.</p>')],
                    ]),
                    self::section('richtext', 'About', 'about', ['body' => '<h2>About</h2><p>A short story about you: where you work, what you care about.</p>']),
                    self::section('columns', 'Services', 'services', ['heading' => 'What I can do for you'], [], [], [
                        'left' => [$rich('<h3>Service one</h3><p>One line.</p>')],
                        'right' => [$rich('<h3>Service two</h3><p>One line.</p>')],
                    ]),
                    $contact('Let us work together', '<p>Tell me about your project.</p>'),
                ],
            ],
            'event' => [
                'name' => 'Event',
                'description' => 'A single event: date and place, program, speakers and an RSVP form.',
                'onepage' => ['shrink_header' => true, 'progress_bar' => true, 'reveal' => 'fade'],
                'sections' => [
                    self::section('hero', 'Event', 'event', ['title' => 'Event name', 'subtitle' => '<p>Saturday 12 June, 18:00. Venue name, City.</p>', 'button_label' => 'RSVP', 'button_url' => '#rsvp', 'image' => ''], [], $gradient('#2a2438', '#d04c4c')),
                    self::section('richtext', 'Program', 'program', ['body' => '<h2>Program</h2><p><strong>18:00</strong> Doors open<br><strong>19:00</strong> First talk<br><strong>21:00</strong> Music</p>']),
                    self::section('columns', 'Speakers', 'speakers', ['heading' => 'Who is on stage'], [], [], [
                        'left' => [$rich('<h3>Speaker one</h3><p>Role and a line about them.</p>')],
                        'right' => [$rich('<h3>Speaker two</h3><p>Role and a line about them.</p>')],
                    ]),
                    self::section('richtext', 'Venue', 'venue', ['body' => '<h2>Venue</h2><p>Address, how to get there and where to park.</p>']),
                    $contact('RSVP', '<p>Tell us you are coming and how many you are.</p>', 'RSVP', 'rsvp'),
                ],
            ],
            'restaurant' => [
                'name' => 'Restaurant',
                'description' => 'A restaurant or café: welcome, menu, story, opening hours and a booking form.',
                'onepage' => ['shrink_header' => true, 'back_to_top' => true, 'alternate' => true],
                'sections' => [
                    self::section('hero', 'Welcome', 'welcome', ['title' => 'Restaurant name', 'subtitle' => '<p>Seasonal food, made from scratch.</p>', 'button_label' => 'Book a table', 'button_url' => '#book', 'image' => ''], [], $gradient('#3b2a1e', '#a4572e')),
                    self::section('columns', 'Menu', 'menu', ['heading' => 'Menu'], [], [], [
                        'left' => [$rich('<h3>Starters</h3><p>Dish one, 120<br>Dish two, 140</p>')],
                        'right' => [$rich('<h3>Mains</h3><p>Dish one, 240<br>Dish two, 260</p>')],
                    ]),
                    self::section('richtext', 'Our story', 'story', ['body' => '<h2>Our story</h2><p>Who cooks, where the food comes from, and why.</p>']),
                    self::section('richtext', 'Hours', 'hours', ['body' => '<h2>Opening hours</h2><p>Tue–Sat 16:00–23:00<br>Sun–Mon closed</p><p>Address, City</p>']),
                    $contact('Book a table', '<p>Tell us the day, the time and how many you are.</p>', 'Book', 'book'),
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

    /** @return array<string, array{name: string, description: string, mode: string, swatch: list<string>, tokens: array<string, mixed>, css: string}> */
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
        ];
    }
}
