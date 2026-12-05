<?php

declare(strict_types=1);

class Seed
{
    public static function run(PDO $pdo): void
    {
        $now = date('Y-m-d H:i:s');

        $pdo->prepare('INSERT INTO design_tokens (id, tokens_json) VALUES (1, ?)')->execute([
            Json::encode(self::tokens()),
        ]);

        $pdo->prepare(
            'INSERT INTO stylesheets (name, css, sort_order, enabled) VALUES (?, ?, 0, 1)'
        )->execute(['Theme', self::themeCss()]);

        $pdo->prepare(
            'INSERT INTO site_chrome (id, header_html, footer_html, updated_at) VALUES (1, ?, ?, ?)'
        )->execute([self::defaultHeader(), self::defaultFooter(), $now]);

        $pdo->prepare(
            'INSERT INTO templates (name, slug, html, css, js, created_at, updated_at) VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            'Base',
            'base',
            self::baseTemplate(),
            self::templateCss(),
            '',
            $now,
            $now,
        ]);
        $templateId = (int) $pdo->lastInsertId();

        foreach (self::blockTypes() as $type) {
            $pdo->prepare(
                'INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
            )->execute([
                $type['name'],
                $type['slug'],
                $type['category'],
                $type['icon'],
                Json::encode($type['schema']),
                $type['html'],
                $type['css'],
                $type['js'] ?? '',
                $now,
                $now,
            ]);
        }

        $types = [];
        foreach ($pdo->query('SELECT id, slug FROM block_types')->fetchAll() as $row) {
            $types[$row['slug']] = (int) $row['id'];
        }

        $homeId = self::insertPage($pdo, [
            'title' => 'Home',
            'slug' => 'index',
            'template_id' => $templateId,
            'seo_description' => 'A static site designed in Sneeze.',
            'status' => 'draft',
        ], $now);

        $aboutId = self::insertPage($pdo, [
            'title' => 'About',
            'slug' => 'about',
            'template_id' => $templateId,
            'seo_description' => 'About this site.',
            'status' => 'draft',
        ], $now);

        self::insertBlock($pdo, $homeId, $types['hero'], null, 'content', 0, [
            'title' => 'Design in the studio. Publish a file.',
            'subtitle' => '<p>Sneeze stores templates, blocks, CSS and JS in a database, then merges them into a single HTML file when you publish.</p>',
            'button_label' => 'Read the idea',
            'button_url' => 'about.html',
            'image' => '',
        ]);

        $columnsId = self::insertBlock($pdo, $homeId, $types['columns'], null, 'content', 1, [
            'heading' => 'How it works',
        ]);
        self::insertBlock($pdo, $homeId, $types['richtext'], $columnsId, 'left', 0, [
            'body' => '<h3>Blocks &amp; templates</h3><p>Build pages from reusable blocks inside a layout template. Nested slots let you place content in columns without touching the published file.</p>',
        ]);
        self::insertBlock($pdo, $homeId, $types['richtext'], $columnsId, 'right', 0, [
            'body' => '<h3>One HTML file</h3><p>On publish, styles and scripts are inlined. Visitors get a static page — no PHP, no CMS round-trip, no client-side hydration required.</p>',
        ]);

        self::insertBlock($pdo, $homeId, $types['quote'], null, 'content', 2, [
            'quote' => '<p>The live site is just files. The studio is where the site is designed.</p>',
            'cite' => 'Sneeze',
        ]);

        self::insertBlock($pdo, $homeId, $types['cta'], null, 'content', 3, [
            'heading' => 'Ready when you are',
            'text' => '<p>Save drafts as you work. Publish writes index.html into your site folder.</p>',
            'button_label' => 'Open about',
            'button_url' => 'about.html',
        ]);

        self::insertBlock($pdo, $aboutId, $types['heading'], null, 'content', 0, [
            'text' => 'A drop-in studio for static sites',
            'level' => 'h1',
        ]);
        self::insertBlock($pdo, $aboutId, $types['richtext'], null, 'content', 1, [
            'body' => '<p>Copy the Sneeze folder into an existing site. Design in the admin. When you publish, Sneeze merges templates, blocks, CSS and JavaScript into ordinary HTML at your site root.</p><p>Visitors only receive the last published file. Nothing is compiled when someone opens the page.</p>',
        ]);
        self::insertBlock($pdo, $aboutId, $types['html'], null, 'content', 2, [
            'html' => '<div class="wrap"><p class="lede">This block is raw HTML. Edit it in the Code tab.</p></div>',
        ]);
    }

    public static function insertPage(PDO $pdo, array $page, string $now): int
    {
        $pdo->prepare(
            'INSERT INTO pages (title, slug, template_id, seo_description, status, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?)'
        )->execute([
            $page['title'],
            $page['slug'],
            $page['template_id'],
            $page['seo_description'],
            $page['status'],
            $now,
            $now,
        ]);
        return (int) $pdo->lastInsertId();
    }

    public static function insertBlock(
        PDO $pdo,
        int $pageId,
        int $typeId,
        ?int $parentId,
        string $slot,
        int $order,
        array $data
    ): int {
        $pdo->prepare(
            'INSERT INTO page_blocks (page_id, block_type_id, parent_id, slot, sort_order, data_json)
             VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$pageId, $typeId, $parentId, $slot, $order, Json::encode($data)]);
        return (int) $pdo->lastInsertId();
    }

    public static function tokens(): array
    {
        return [
            'color' => [
                'brand' => '#d04c4c',
                'brand-dark' => '#b83f3f',
                'navy' => '#2a2438',
                'cream' => '#faf7f5',
                'white' => '#ffffff',
                'text' => '#2c2438',
                'muted' => '#5c5468',
                'border' => '#e8ddd9',
                'gold' => '#c9a227',
            ],
            'font' => [
                'display' => 'Georgia, "Times New Roman", serif',
                'body' => 'system-ui, "Segoe UI", sans-serif',
            ],
            'width' => [
                'wrap' => '1100px',
            ],
            'radius' => [
                'md' => '12px',
            ],
        ];
    }

    public static function themeCss(): string
    {
        return <<<'CSS'
*, *::before, *::after { box-sizing: border-box; }
html {
  scroll-behavior: smooth;
  -webkit-text-size-adjust: 100%;
  text-size-adjust: 100%;
}
@media (prefers-reduced-motion: reduce) {
  html { scroll-behavior: auto; }
}
body {
  margin: 0;
  font-family: var(--font-body);
  font-size: 1.0625rem;
  line-height: 1.65;
  color: var(--color-text);
  background: var(--color-cream);
}
img { max-width: 100%; height: auto; display: block; }
a { color: var(--color-brand); text-decoration: none; }
a:hover { color: var(--color-brand-dark); }
h1, h2, h3, h4 {
  font-family: var(--font-display);
  line-height: 1.2;
  color: var(--color-navy);
  font-weight: 700;
}
h1 { font-size: clamp(2rem, 5vw, 3.25rem); margin: 0 0 0.6rem; }
h2 { font-size: clamp(1.5rem, 3vw, 2rem); margin: 0 0 0.75rem; }
h3 { font-size: 1.25rem; margin: 0 0 0.5rem; }
p { margin: 0 0 1rem; }
.wrap { width: min(var(--width-wrap), 92%); margin-inline: auto; }
.lede { font-size: 1.2rem; color: var(--color-muted); }
.btn {
  display: inline-flex;
  align-items: center;
  justify-content: center;
  padding: 0.75rem 1.4rem;
  border-radius: 999px;
  background: var(--color-brand);
  color: var(--color-white);
  font-weight: 600;
  border: 0;
}
.btn:hover { background: var(--color-brand-dark); color: var(--color-white); }
.prose :last-child { margin-bottom: 0; }
CSS;
    }

    public static function templateCss(): string
    {
        $nav = self::navCss();
        return <<<CSS
.site-header {
  background: var(--color-navy);
  color: var(--color-white);
}
.site-header .wrap {
  display: flex;
  align-items: center;
  justify-content: space-between;
  gap: 1rem;
  min-height: 72px;
}
.site-logo {
  font-family: var(--font-display);
  font-size: 1.35rem;
  color: var(--color-white);
}
{$nav}
.site-main { padding: 0 0 4rem; }
.site-footer {
  border-top: 1px solid var(--color-border);
  padding: 2rem 0;
  color: var(--color-muted);
  font-size: 0.9rem;
}
CSS;
    }

    public static function defaultHeader(): string
    {
        return <<<'HTML'
<header class="site-header">
  <div class="wrap">
    <a class="site-logo" href="{{site.home_url}}">{{site.title}}</a>
    <nav class="site-nav" aria-label="Main">
      <ul class="site-nav__list">
        {{#each nav}}
        <li class="site-nav__item{{#if has_children}} has-children{{/if}}">
          <a href="{{url}}"{{#if current}} class="is-current" aria-current="page"{{/if}}{{#unless current}}{{#if active}} class="is-active"{{/if}}{{/unless}}>{{title}}</a>
          {{#if has_children}}
          <ul class="site-nav__sub">
            {{#each children}}
            <li><a href="{{url}}"{{#if current}} class="is-current" aria-current="page"{{/if}}>{{title}}</a></li>
            {{/each}}
          </ul>
          {{/if}}
        </li>
        {{/each}}
      </ul>
    </nav>
  </div>
</header>
HTML;
    }

    /** Stock header before navigation settings (schema v8). Used to upgrade untouched sites. */
    public static function legacyHeaderV8(): string
    {
        return <<<'HTML'
<header class="site-header">
  <div class="wrap">
    <a class="site-logo" href="{{site.home_url}}">{{site.title}}</a>
    <nav class="site-nav">
      {{#each pages}}
      <a href="{{url}}"{{#if current}} class="is-current" aria-current="page"{{/if}}>{{title}}</a>
      {{/each}}
    </nav>
  </div>
</header>
HTML;
    }

    public static function navCss(): string
    {
        return <<<'CSS'
.site-nav { display: flex; gap: 1.25rem; flex-wrap: wrap; }
.site-nav__list { list-style: none; margin: 0; padding: 0; display: flex; gap: 1.25rem; flex-wrap: wrap; }
.site-nav__item { position: relative; }
.site-nav a { color: rgba(255,255,255,.82); font-weight: 600; }
.site-nav a.is-current, .site-nav a.is-active, .site-nav a:hover { color: var(--color-white); }
.site-nav__sub {
  list-style: none;
  margin: 0;
  padding: 0.5rem 0;
  position: absolute;
  top: 100%;
  left: -0.75rem;
  min-width: 12rem;
  background: var(--color-navy);
  border-radius: 6px;
  box-shadow: 0 8px 24px rgba(0,0,0,.18);
  display: none;
  z-index: 20;
}
.site-nav__item:last-child > .site-nav__sub { left: auto; right: -0.75rem; }
.site-nav__item:hover > .site-nav__sub,
.site-nav__item:focus-within > .site-nav__sub { display: block; }
.site-nav__sub a { display: block; padding: 0.4rem 0.75rem; font-weight: 500; }
CSS;
    }

    /** Stock nav CSS before navigation settings (schema v8). Used to upgrade untouched templates. */
    public static function legacyNavCssV8(): string
    {
        return <<<'CSS'
.site-nav { display: flex; gap: 1.25rem; flex-wrap: wrap; }
.site-nav a { color: rgba(255,255,255,.82); font-weight: 600; }
.site-nav a.is-current, .site-nav a:hover { color: var(--color-white); }
CSS;
    }

    public static function defaultFooter(): string
    {
        return <<<'HTML'
<footer class="site-footer">
  <div class="wrap">
    <p>© {{site.title}}</p>
  </div>
</footer>
HTML;
    }

    public static function baseTemplate(): string
    {
        return <<<'HTML'
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="UTF-8">
  <meta name="viewport" content="width=device-width, initial-scale=1.0">
  <title>{{page.seo_title}}</title>
  <meta name="description" content="{{page.seo_description}}">
  <!-- sneeze:css -->
</head>
<body>
  <!-- sneeze:header -->
  <main class="site-main">
    {{slot:content}}
  </main>
  <!-- sneeze:footer -->
  <!-- sneeze:js -->
</body>
</html>
HTML;
    }

    /** @return array<string, mixed> */
    public static function searchBlockType(): array
    {
        return [
            'name' => 'Search',
            'slug' => 'search',
            'category' => 'sections',
            'icon' => '⌕',
            'schema' => ['fields' => [], 'slots' => []],
            'html' => '<div class="wrap" style="padding-block: 1.5rem">' . SiteSearch::markup() . '</div>',
            'css' => '',
            'js' => '',
        ];
    }

    /**
     * The reference a page places to show a global section. Its fields are not edited
     * directly; the Studio shows a panel for it and Compiler fills it from the section.
     *
     * @return array<string, mixed>
     */
    public static function globalSectionBlockType(): array
    {
        return [
            'name' => 'Global section',
            'slug' => GlobalSections::TYPE_SLUG,
            'category' => 'global',
            'icon' => '◎',
            'schema' => [
                'fields' => [['name' => 'section_id', 'label' => 'Global section', 'type' => 'number']],
                'slots' => [],
            ],
            'html' => '',
            'css' => '',
            'js' => '',
        ];
    }

    /**
     * Insert the Form block on installs created before it existed.
     */
    public static function ensureFormBlockType(PDO $pdo): void
    {
        $stmt = $pdo->prepare('SELECT COUNT(*) FROM block_types WHERE slug = ?');
        $stmt->execute(['form']);
        if ((int) $stmt->fetchColumn() > 0) {
            return;
        }
        $type = self::formBlockType();
        $pdo->prepare(
            'INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1)'
        )->execute([
            $type['name'], $type['slug'], $type['category'], $type['icon'],
            Json::encode($type['schema']), $type['html'], $type['css'], $type['js'],
        ]);
    }

    public static function formBlockType(): array
    {
        return [
            'name' => 'Form',
            'slug' => 'form',
            'category' => 'sections',
            'icon' => '✉',
            'schema' => [
                'fields' => [
                    ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                    ['name' => 'intro', 'label' => 'Intro text', 'type' => 'textarea'],
                    ['name' => 'fields', 'label' => 'Fields (one per line: Label | type | required)', 'type' => 'code', 'mode' => 'text'],
                    ['name' => 'submit_label', 'label' => 'Button label', 'type' => 'text'],
                    ['name' => 'success_message', 'label' => 'Success message', 'type' => 'text'],
                    ['name' => 'destination', 'label' => 'Send submissions to', 'type' => 'select', 'options' => ['Sneeze', 'External URL']],
                    ['name' => 'form_id', 'label' => 'Form name (groups submissions in Sneeze)', 'type' => 'text'],
                    ['name' => 'endpoint', 'label' => 'External URL (e.g. a Formspree endpoint)', 'type' => 'url'],
                    ['name' => 'captcha', 'label' => 'Captcha', 'type' => 'select', 'options' => ['none', 'turnstile', 'hcaptcha', 'recaptcha']],
                    ['name' => 'captcha_site_key', 'label' => 'Captcha site key', 'type' => 'text'],
                    ['name' => 'modal_label', 'label' => 'Open button label (when shown as a pop-up)', 'type' => 'text'],
                ],
                'slots' => [],
                'variants' => [
                    ['name' => 'show', 'label' => 'Show as', 'options' => [
                        ['value' => 'inline', 'label' => 'On the page'],
                        ['value' => 'modal', 'label' => 'Pop-up (opened by a button or an sz:form link)'],
                    ]],
                ],
            ],
            'html' => <<<'HTML'
{{{f_open}}}<section class="sneeze-form wrap"{{#if f_dom_id}} id="{{f_dom_id}}"{{/if}}>
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  {{#if intro}}<div class="sneeze-form__intro">{{{intro}}}</div>{{/if}}
  <form class="sneeze-form__form" method="post" action="{{f_action}}" data-mode="{{f_mode}}" data-success="{{f_success}}" data-min-seconds="3" data-trap="{{f_trap}}"{{{f_texts}}}>
    {{{f_fields_html}}}
    <div class="sneeze-form__trap" aria-hidden="true"><label>{{f_trap_label}} <input type="text" name="{{f_trap}}" tabindex="-1" autocomplete="off"></label></div>
    {{{f_captcha_html}}}
    <button class="btn" type="submit">{{f_submit}}</button>
    <p class="sneeze-form__status" role="status" aria-live="polite"></p>
    <noscript><p>{{f_noscript}}</p></noscript>
  </form>
</section>{{{f_close}}}
HTML,
            'css' => <<<'CSS'
.sneeze-form { padding: 2rem 0; max-width: 40rem; }
.sneeze-form__field { margin-bottom: 1rem; }
.sneeze-form__field label { display: block; margin-bottom: .25rem; font-weight: 600; }
.sneeze-form__field--check label { font-weight: 400; }
.sneeze-form__field input:not([type=checkbox]), .sneeze-form__field textarea, .sneeze-form__field select { width: 100%; padding: .6rem .75rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius); font: inherit; }
.sneeze-form__step { border: 0; margin: 0; padding: 0; min-width: 0; }
.sneeze-form__step legend { font-weight: 700; margin-bottom: .75rem; padding: 0; }
.sneeze-form__progress { margin: 0 0 1rem; color: var(--sz-muted); }
.sneeze-form__nav { display: flex; gap: .75rem; margin-bottom: .75rem; }
.sneeze-form__trap { position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden; }
.sneeze-form__status { margin-top: 1rem; }
.sneeze-form__status.is-error { color: var(--sz-danger); }
.sneeze-form__status.is-ok { color: var(--sz-success); }
CSS,
            'js' => <<<'JS'
(function () {
  var loaded = Date.now();
  document.querySelectorAll('.sneeze-form__form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var status = form.querySelector('.sneeze-form__status');
      var btn = form.querySelector('button[type=submit]');
      var set = function (msg, cls) { status.textContent = msg; status.className = 'sneeze-form__status ' + cls; };
      var elapsed = Date.now() - loaded;
      if (!form.getAttribute('action')) { set(form.dataset.tNoDestination || 'This form has no destination yet.', 'is-error'); return; }
      if (elapsed < Number(form.dataset.minSeconds || 3) * 1000) { set(form.dataset.tWait || 'Please take a moment to fill in the form.', 'is-error'); return; }
      var data = new FormData(form);
      if (form.dataset.mode === 'sneeze') data.append('_elapsed', String(elapsed));
      btn.disabled = true;
      fetch(form.action, { method: 'POST', body: data, headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok && !j.error, j: j }; }); })
        .then(function (res) {
          if (res.ok) { form.reset(); set(form.dataset.success, 'is-ok'); }
          else { set(res.j.error || res.j.message || form.dataset.tFailed || 'Sorry, that did not send. Please try again.', 'is-error'); }
        })
        .catch(function () { set(form.dataset.tNetwork || 'Network error. Please try again.', 'is-error'); })
        .then(function () { btn.disabled = false; });
    });
  });
})();
JS,
        ];
    }

    public static function blockTypes(): array
    {
        return BlockStyle::withHooks([
            [
                'name' => 'Hero',
                'slug' => 'hero',
                'category' => 'sections',
                'icon' => '▣',
                'schema' => [
                    'fields' => [
                        ['name' => 'title', 'label' => 'Title', 'type' => 'text'],
                        ['name' => 'subtitle', 'label' => 'Subtitle', 'type' => 'richtext'],
                        ['name' => 'button_label', 'label' => 'Button label', 'type' => 'text'],
                        ['name' => 'button_url', 'label' => 'Button URL', 'type' => 'url'],
                        ['name' => 'image', 'label' => 'Background image', 'type' => 'image'],
                        ['name' => 'eyebrow', 'label' => 'Eyebrow (small line above the title)', 'type' => 'text'],
                        ['name' => 'note', 'label' => 'Note (small line under the buttons)', 'type' => 'text'],
                        ['name' => 'button_icon', 'label' => 'Button icon', 'type' => 'select', 'options' => ['', 'facebook', 'mail', 'phone', 'arrow']],
                        ['name' => 'button2_label', 'label' => 'Second button label', 'type' => 'text'],
                        ['name' => 'button2_url', 'label' => 'Second button URL (sz:form opens a form)', 'type' => 'url'],
                        ['name' => 'button2_icon', 'label' => 'Second button icon', 'type' => 'select', 'options' => ['', 'facebook', 'mail', 'phone', 'arrow']],
                        ['name' => 'button3_label', 'label' => 'Third button label', 'type' => 'text'],
                        ['name' => 'button3_url', 'label' => 'Third button URL (sz:form opens a form)', 'type' => 'url'],
                        ['name' => 'button3_icon', 'label' => 'Third button icon', 'type' => 'select', 'options' => ['', 'facebook', 'mail', 'phone', 'arrow']],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'style', 'label' => 'Style', 'options' => [
                            ['value' => 'light', 'label' => 'Light'],
                            ['value' => 'dark', 'label' => 'Dark'],
                        ]],
                        ['name' => 'align', 'label' => 'Layout', 'options' => [
                            ['value' => 'centered', 'label' => 'Centered'],
                            ['value' => 'left', 'label' => 'Left aligned'],
                        ]],
                        ['name' => 'overlay', 'label' => 'Image overlay', 'options' => [
                            ['value' => 'default', 'label' => 'Faded image'],
                            ['value' => 'none', 'label' => 'None'],
                            ['value' => 'light', 'label' => 'Light'],
                            ['value' => 'medium', 'label' => 'Medium'],
                            ['value' => 'strong', 'label' => 'Strong'],
                        ]],
                        ['name' => 'eyebrow', 'label' => 'Eyebrow style', 'options' => [
                            ['value' => 'plain', 'label' => 'Plain'],
                            ['value' => 'badge', 'label' => 'Badge'],
                            ['value' => 'pill', 'label' => 'Pill'],
                        ]],
                    ],
                ],
                'html' => <<<'HTML'
<section class="hero sz-hero {{variant_class}}">
  {{#if image}}<div class="hero__media"><img src="{{image}}" alt="" decoding="async"></div>{{/if}}
  <div class="hero__inner sz-hero__inner wrap">
    {{#if eyebrow}}<p class="hero__eyebrow sz-eyebrow">{{eyebrow}}</p>{{/if}}
    <h1>{{title}}</h1>
    {{#if subtitle}}<div class="lede">{{{subtitle}}}</div>{{/if}}
    {{#if button_label}}<a class="btn" href="{{button_url}}">{{{h_icon1}}}{{button_label}}</a>{{/if}}
    {{#if button2_label}}<a class="btn hero__btn-alt" href="{{button2_url}}">{{{h_icon2}}}{{button2_label}}</a>{{/if}}
    {{#if button3_label}}<a class="btn hero__btn-alt" href="{{button3_url}}">{{{h_icon3}}}{{button3_label}}</a>{{/if}}
    {{#if note}}<p class="hero__note">{{note}}</p>{{/if}}
  </div>
</section>
HTML,
                'css' => <<<'CSS'
.hero { --sz-hero-bg: var(--sz-surface); --sz-hero-fg: inherit; --sz-hero-pad: 4.5rem 0 4rem; position: relative; padding: var(--sz-hero-pad); background: var(--sz-hero-bg); color: var(--sz-hero-fg); overflow: hidden; }
.hero__media { position: absolute; inset: 0; }
.hero__media img { width: 100%; height: 100%; object-fit: cover; opacity: .28; }
.hero__inner { position: relative; max-width: 40rem; margin-left: auto; margin-right: auto; text-align: center; }
.hero .btn { margin-top: .5rem; background: var(--sz-brand); color: var(--sz-on-brand); }
.hero .btn + .btn { margin-left: .5rem; }
CSS . "\n" . CoreBlocks::eyebrowCss('.hero') . <<<'CSS'

.hero .hero__eyebrow { color: inherit; opacity: .85; }
.hero.v-eyebrow-badge .hero__eyebrow { background: color-mix(in srgb, currentColor 20%, transparent); }
.hero__media::after { content: ""; position: absolute; inset: 0; background: var(--sz-hero-tint, var(--sz-accent)); opacity: var(--hero-scrim, 0); }
.hero:is(.v-overlay-none, .v-overlay-light, .v-overlay-medium, .v-overlay-strong) .hero__media img { opacity: 1; }
.hero.v-overlay-light { --hero-scrim: .25; }
.hero.v-overlay-medium { --hero-scrim: .5; color: var(--sz-on-accent); }
.hero.v-overlay-strong { --hero-scrim: .75; color: var(--sz-on-accent); }
.hero:is(.v-overlay-medium, .v-overlay-strong) .lede { color: inherit; opacity: .9; }
.hero__note { margin: 1rem 0 0; font-size: .9rem; opacity: .8; }
.hero .btn svg { width: 1.1em; height: 1.1em; margin-right: .45em; vertical-align: -.15em; fill: currentColor; }
.hero .hero__btn-alt { background: transparent; color: inherit; border: 2px solid currentColor; }
.hero.v-style-dark { --sz-hero-bg: var(--sz-accent); --sz-hero-fg: var(--sz-on-accent); }
.hero.v-style-dark .lede { color: inherit; opacity: .85; }
.hero.v-align-left .hero__inner { max-width: none; text-align: left; }
CSS,
            ],
            [
                'name' => 'Heading',
                'slug' => 'heading',
                'category' => 'content',
                'icon' => 'H',
                'schema' => [
                    'fields' => [
                        ['name' => 'text', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'level', 'label' => 'Level', 'type' => 'select', 'options' => ['h1', 'h2', 'h3']],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'align', 'label' => 'Align', 'options' => [['value' => 'left', 'label' => 'Left'], ['value' => 'center', 'label' => 'Centered'], ['value' => 'right', 'label' => 'Right']]],
                        ['name' => 'size', 'label' => 'Size', 'options' => [['value' => 'm', 'label' => 'Medium'], ['value' => 's', 'label' => 'Small'], ['value' => 'l', 'label' => 'Large']]],
                    ],
                ],
                'html' => '<div class="wrap heading-block sz-heading {{variant_class}}">{{{heading_html}}}</div>',
                'css' => <<<'CSS'
.heading-block { padding: 2.5rem 0 0; }
.heading-block.v-align-center { text-align: center; }
.heading-block.v-align-right { text-align: right; }
.heading-block.v-size-s > :is(h1, h2, h3, h4) { font-size: 1.25rem; }
.heading-block.v-size-l > :is(h1, h2, h3, h4) { font-size: clamp(2rem, 4.5vw, 3rem); line-height: 1.1; }
CSS,
            ],
            [
                'name' => 'Rich text',
                'slug' => 'richtext',
                'category' => 'content',
                'icon' => '¶',
                'schema' => [
                    'fields' => [
                        ['name' => 'body', 'label' => 'Body', 'type' => 'richtext'],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'align', 'label' => 'Align', 'options' => [['value' => 'left', 'label' => 'Left'], ['value' => 'center', 'label' => 'Centered']]],
                        ['name' => 'measure', 'label' => 'Text width', 'options' => [['value' => 'wide', 'label' => 'Full width'], ['value' => 'narrow', 'label' => 'Readable (narrow)']]],
                    ],
                ],
                'html' => '<div class="prose wrap richtext-block sz-richtext {{variant_class}}">{{{body}}}</div>',
                'css' => <<<'CSS'
.richtext-block { padding: 1.25rem 0 2rem; }
.richtext-block.v-align-center { text-align: center; }
.richtext-block.v-measure-narrow { max-width: 44rem; }
.richtext-block :not(pre) > code { padding: .1em .35em; border-radius: var(--sz-radius-sm); background: color-mix(in srgb, currentColor 15%, transparent); font-family: var(--sz-font-mono); font-size: .9em; }
CSS,
            ],
            [
                'name' => 'Image',
                'slug' => 'image',
                'category' => 'media',
                'icon' => '▣',
                'schema' => [
                    'fields' => [
                        ['name' => 'src', 'label' => 'Image', 'type' => 'image'],
                        ['name' => 'alt', 'label' => 'Alt text', 'type' => 'text'],
                        ['name' => 'caption', 'label' => 'Caption', 'type' => 'text'],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'align', 'label' => 'Align', 'options' => [['value' => 'left', 'label' => 'Left'], ['value' => 'center', 'label' => 'Centered']]],
                        ['name' => 'shape', 'label' => 'Corners', 'options' => [['value' => 'rounded', 'label' => 'Rounded'], ['value' => 'square', 'label' => 'Square'], ['value' => 'circle', 'label' => 'Circle']]],
                        ['name' => 'width', 'label' => 'Width', 'options' => [['value' => 'full', 'label' => 'Full'], ['value' => 'narrow', 'label' => 'Narrow']]],
                    ],
                ],
                'html' => <<<'HTML'
<figure class="figure sz-image wrap {{variant_class}}">
  {{#if src}}<img src="{{src}}" alt="{{alt}}" loading="lazy" decoding="async">{{/if}}
  {{#if caption}}<figcaption>{{caption}}</figcaption>{{/if}}
</figure>
HTML,
                'css' => <<<'CSS'
.figure { padding: 1rem 0 2rem; }
.figure img { border-radius: var(--sz-radius); }
.figure.v-align-center img { margin-inline: auto; }
.figure.v-align-center { text-align: center; }
.figure.v-shape-square img { border-radius: 0; }
.figure.v-shape-circle img { border-radius: 50%; aspect-ratio: 1; object-fit: cover; }
.figure.v-width-narrow { max-width: 40rem; }
.figure figcaption { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
            ],
            [
                'name' => 'Columns',
                'slug' => 'columns',
                'category' => 'layout',
                'icon' => '▥',
                'schema' => self::columnsSchema(),
                'html' => self::columnsHtml(),
                'css' => self::columnsCss(),
            ],
            [
                'name' => 'Quote',
                'slug' => 'quote',
                'category' => 'content',
                'icon' => '“',
                'schema' => [
                    'fields' => [
                        ['name' => 'quote', 'label' => 'Quote', 'type' => 'textarea'],
                        ['name' => 'cite', 'label' => 'Citation', 'type' => 'text'],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'align', 'label' => 'Align', 'options' => [['value' => 'center', 'label' => 'Centered'], ['value' => 'left', 'label' => 'Left']]],
                        ['name' => 'style', 'label' => 'Style', 'options' => [['value' => 'plain', 'label' => 'Plain'], ['value' => 'accent', 'label' => 'Accent bar']]],
                    ],
                ],
                'html' => <<<'HTML'
<figure class="quote sz-quote wrap {{variant_class}}">
  <blockquote>
    {{{quote}}}
  </blockquote>
  {{#if cite}}<figcaption>{{cite}}</figcaption>{{/if}}
</figure>
HTML,
                'css' => <<<'CSS'
.quote { padding: 2rem 0; margin: 0 auto; max-width: 40rem; text-align: center; border: 0; }
.quote blockquote { margin: 0; border: 0; padding: 0; }
.quote p { font-family: var(--sz-font-display); font-size: 1.5rem; color: var(--sz-quote-fg, var(--sz-accent)); }
.quote figcaption { color: var(--sz-muted); font-style: normal; }
.quote.v-align-left { text-align: left; margin-inline: auto; }
.quote.v-style-accent blockquote { padding-left: 1.25rem; border-left: 4px solid var(--sz-brand); }
CSS,
            ],
            [
                'name' => 'Call to action',
                'slug' => 'cta',
                'category' => 'sections',
                'icon' => '→',
                'schema' => [
                    'fields' => [
                        ['name' => 'heading', 'label' => 'Heading', 'type' => 'text'],
                        ['name' => 'text', 'label' => 'Text', 'type' => 'textarea'],
                        ['name' => 'button_label', 'label' => 'Button label', 'type' => 'text'],
                        ['name' => 'button_url', 'label' => 'Button URL', 'type' => 'url'],
                    ],
                    'slots' => [],
                    'variants' => [
                        ['name' => 'style', 'label' => 'Style', 'options' => [['value' => 'dark', 'label' => 'Dark'], ['value' => 'brand', 'label' => 'Brand colour'], ['value' => 'light', 'label' => 'Light']]],
                        ['name' => 'align', 'label' => 'Align', 'options' => [['value' => 'center', 'label' => 'Centered'], ['value' => 'left', 'label' => 'Left']]],
                    ],
                ],
                'html' => <<<'HTML'
<section class="cta sz-cta {{variant_class}}">
  <div class="wrap cta__inner">
    <h2>{{heading}}</h2>
    {{#if text}}{{{text}}}{{/if}}
    {{#if button_label}}<a class="btn" href="{{button_url}}">{{button_label}}</a>{{/if}}
  </div>
</section>
HTML,
                'css' => <<<'CSS'
.cta { --sz-cta-bg: var(--sz-accent); --sz-cta-fg: var(--sz-on-accent); background: var(--sz-cta-bg); color: var(--sz-cta-fg); padding: 3.5rem 0; text-align: center; }
.cta.v-style-brand { --sz-cta-bg: var(--sz-brand); --sz-cta-fg: var(--sz-on-brand); }
.cta.v-style-light { --sz-cta-bg: var(--sz-surface-alt); --sz-cta-fg: var(--sz-text); }
.cta.v-align-left { text-align: left; }
.cta.v-style-brand .btn { background: var(--sz-accent); color: var(--sz-on-accent); }
.cta h2 { color: inherit; }
.cta p { color: inherit; opacity: .85; }
.cta .btn { background: var(--sz-brand); color: var(--sz-on-brand); }
CSS,
            ],
            self::searchBlockType(),
            [
                'name' => 'Spacer',
                'slug' => 'spacer',
                'category' => 'layout',
                'icon' => '↕',
                'schema' => self::spacerSchema(),
                'html' => self::spacerHtml(),
                'css' => self::spacerCss(),
            ],
            [
                'name' => 'HTML',
                'slug' => 'html',
                'category' => 'advanced',
                'icon' => '</>',
                'schema' => [
                    'fields' => [
                        ['name' => 'html', 'label' => 'HTML', 'type' => 'code', 'mode' => 'html'],
                    ],
                    'slots' => [],
                ],
                'html' => '{{{html}}}',
                'css' => '',
            ],
            self::formBlockType(),
            ...CoreBlocks::types(),
        ]);
    }

    /** @return array<string, mixed> */
    public static function columnsSchema(): array
    {
        $opts = static fn(array $pairs): array => array_map(
            static fn($v, $l): array => ['value' => $v, 'label' => $l],
            array_keys($pairs),
            array_values($pairs)
        );
        return [
            'fields' => [
                ['name' => 'heading', 'label' => 'Optional heading', 'type' => 'text'],
            ],
            'slots' => ['left', 'right'],
            'variants' => [
                ['name' => 'layout', 'label' => 'Layout', 'options' => $opts(['equal' => 'Equal', 'wide-left' => 'Wide left', 'wide-right' => 'Wide right'])],
                ['name' => 'style', 'label' => 'Look', 'options' => $opts(['boxed' => 'Boxed', 'plain' => 'Plain'])],
                ['name' => 'gap', 'label' => 'Gap', 'options' => $opts(['m' => 'Medium', 's' => 'Small', 'l' => 'Large'])],
                ['name' => 'valign', 'label' => 'Align', 'options' => $opts(['stretch' => 'Stretch', 'start' => 'Top', 'center' => 'Center'])],
            ],
        ];
    }

    public static function columnsHtml(): string
    {
        return <<<'HTML'
<section class="columns wrap {{variant_class}}">
  {{#if heading}}<h2>{{heading}}</h2>{{/if}}
  <div class="columns__grid">
    <div class="columns__col">{{slot:left}}</div>
    <div class="columns__col">{{slot:right}}</div>
  </div>
</section>
HTML;
    }

    public static function columnsCss(): string
    {
        return <<<'CSS'
.columns { padding: 2rem 0; }
.columns__grid { display: grid; grid-template-columns: 1fr 1fr; gap: 2rem; align-items: stretch; }
.columns.v-layout-wide-left .columns__grid { grid-template-columns: 2fr 1fr; }
.columns.v-layout-wide-right .columns__grid { grid-template-columns: 1fr 2fr; }
.columns.v-gap-s .columns__grid { gap: .75rem; }
.columns.v-gap-l .columns__grid { gap: 3.5rem; }
.columns.v-valign-start .columns__grid { align-items: start; }
.columns.v-valign-center .columns__grid { align-items: center; }
@media (max-width: 800px) { .columns__grid, .columns.v-layout-wide-left .columns__grid, .columns.v-layout-wide-right .columns__grid { grid-template-columns: 1fr; } }
.columns__col { background: var(--sz-surface); border: 1px solid var(--sz-border); border-radius: var(--sz-radius); padding: 1.25rem 1.4rem; }
.columns.v-style-plain .columns__col { background: transparent; border: 0; padding: 0; }
.columns__col .wrap { width: auto; margin-inline: 0; }
CSS;
    }

    /** @return array<string, mixed> */
    public static function spacerSchema(): array
    {
        return [
            'fields' => [
                ['name' => 'height', 'label' => 'Exact height in px (optional)', 'type' => 'number'],
            ],
            'slots' => [],
            'variants' => [
                ['name' => 'size', 'label' => 'Size', 'options' => [
                    ['value' => 'm', 'label' => 'Medium'],
                    ['value' => 's', 'label' => 'Small'],
                    ['value' => 'l', 'label' => 'Large'],
                    ['value' => 'xl', 'label' => 'Extra large'],
                ]],
            ],
        ];
    }

    public static function spacerHtml(): string
    {
        return '<div class="spacer {{variant_class}}"{{#if height}} style="height: {{height}}px"{{/if}} aria-hidden="true"></div>';
    }

    public static function spacerCss(): string
    {
        return ".spacer { display: block; height: 3rem; }
.spacer.v-size-s { height: 1.5rem; }
.spacer.v-size-l { height: 6rem; }
.spacer.v-size-xl { height: 10rem; }";
    }
}
