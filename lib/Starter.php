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
