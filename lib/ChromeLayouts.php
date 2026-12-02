<?php

declare(strict_types=1);

/**
 * Header and footer layout presets.
 *
 * The sitewide header and footer can come from a preset (a layout plus plain
 * settings) or from hand-written HTML. A preset renders to the same kind of
 * template the HTML mode stores, so {{site.*}} and {{#each nav}} work the
 * same way, plus scoped CSS and a small script for the mobile menu.
 */
class ChromeLayouts
{
    public const HEADER_LAYOUTS = [
        'classic' => 'Logo left, menu right',
        'centered' => 'Logo centered, menu below',
        'cta' => 'Logo, menu and a button',
        'minimal' => 'Logo and a button, no menu',
        'logotab' => 'Logo in a tab that overhangs the bar',
    ];

    public const FOOTER_LAYOUTS = [
        'simple' => 'One line',
        'columns' => 'About text and link columns',
        'centered' => 'Centered with links',
    ];

    public const HEADER_THEMES = ['dark', 'light', 'brand'];
    public const FOOTER_THEMES = ['light', 'dark'];

    private const MAX_COLUMNS = 4;
    private const MAX_LINKS = 12;

    /** @return array{header: array<string, mixed>, footer: array<string, mixed>, onepage: array<string, mixed>} */
    public static function defaults(): array
    {
        return [
            'header' => [
                'source' => 'preset',
                'layout' => 'classic',
                'theme' => 'dark',
                'logo_text' => '',
                'logo_image' => '',
                'logo_height' => 40,
                'show_menu' => true,
                'sticky' => false,
                'show_search' => false,
                'language_switcher' => true,
                'cta' => ['label' => '', 'page_id' => 0, 'url' => ''],
            ],
            'footer' => [
                'source' => 'preset',
                'layout' => 'simple',
                'theme' => 'light',
                'text' => '© {{site.year}} {{site.title}}',
                'about' => '',
                'show_menu' => false,
                'columns' => [],
                'links' => [],
            ],
            'onepage' => OnePage::defaults(),
        ];
    }

    /**
     * Fill gaps and drop anything unknown, so stored settings are always complete.
     *
     * @return array{header: array<string, mixed>, footer: array<string, mixed>, onepage: array<string, mixed>}
     */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $def = self::defaults();
        $h = is_array($raw['header'] ?? null) ? $raw['header'] : [];
        $f = is_array($raw['footer'] ?? null) ? $raw['footer'] : [];

        $header = [
            'source' => self::source($h['source'] ?? $def['header']['source']),
            'layout' => self::pick($h['layout'] ?? '', array_keys(self::HEADER_LAYOUTS), 'classic'),
            'theme' => self::pick($h['theme'] ?? '', self::HEADER_THEMES, 'dark'),
            'logo_text' => self::text($h['logo_text'] ?? '', 120),
            'logo_image' => self::text($h['logo_image'] ?? '', 500),
            'logo_height' => max(16, min(160, (int) ($h['logo_height'] ?? 40))),
            'show_menu' => self::flag($h['show_menu'] ?? true),
            'sticky' => self::flag($h['sticky'] ?? false),
            'show_search' => self::flag($h['show_search'] ?? false),
            'language_switcher' => self::flag($h['language_switcher'] ?? true),
            'cta' => self::link($h['cta'] ?? []),
        ];

        $columns = [];
        foreach (array_slice(is_array($f['columns'] ?? null) ? $f['columns'] : [], 0, self::MAX_COLUMNS) as $col) {
            if (!is_array($col)) {
                continue;
            }
            $columns[] = [
                'title' => self::text($col['title'] ?? '', 80),
                'links' => self::links($col['links'] ?? []),
            ];
        }

        $footer = [
            'source' => self::source($f['source'] ?? $def['footer']['source']),
            'layout' => self::pick($f['layout'] ?? '', array_keys(self::FOOTER_LAYOUTS), 'simple'),
            'theme' => self::pick($f['theme'] ?? '', self::FOOTER_THEMES, 'light'),
            'text' => self::text($f['text'] ?? $def['footer']['text'], 500),
            'about' => self::text($f['about'] ?? '', 2000),
            'show_menu' => self::flag($f['show_menu'] ?? false),
            'columns' => $columns,
            'links' => self::links($f['links'] ?? []),
        ];

        return ['header' => $header, 'footer' => $footer, 'onepage' => OnePage::normalize($raw['onepage'] ?? [])];
    }

    /** Header template (with {{…}} tags) for the given header settings. */
    public static function renderHeader(array $h): string
    {
        $h = self::normalize(['header' => $h])['header'];
        $layout = $h['layout'];
        $withMenu = $layout !== 'minimal' && $h['show_menu'];
        $withCta = in_array($layout, ['cta', 'minimal'], true) && $h['cta']['label'] !== '';

        $classes = 'sz-hd sz-hd--' . $layout . ' sz-hd--' . $h['theme'] . ($h['sticky'] ? ' sz-hd--sticky' : '');
        $out = '<header class="' . $classes . '" data-sz-header>' . "\n";
        $out .= '  <div class="sz-hd__bar">' . "\n";
        $out .= '    ' . self::logo($h) . "\n";
        if ($withMenu) {
            $out .= '    <button type="button" class="sz-hd__toggle" aria-expanded="false" aria-controls="sz-menu" hidden>'
                . '<span class="sz-hd__toggle-bars" aria-hidden="true"></span><span class="sz-hd__sr">Menu</span></button>' . "\n";
            $out .= self::menu('    ', 'sz-menu', 'Main');
        }
        if ($h['show_search']) {
            $out .= '    ' . SiteSearch::markup('sz-hd__search') . "\n";
        }
        if ($h['language_switcher']) {
            $out .= self::languageSwitcher('    ');
        }
        if ($withCta) {
            $out .= '    ' . self::anchor($h['cta'], 'sz-hd__cta') . "\n";
        }
        $out .= "  </div>\n</header>";
        return $out;
    }

    /** Footer template (with {{…}} tags) for the given footer settings. */
    public static function renderFooter(array $f): string
    {
        $f = self::normalize(['footer' => $f])['footer'];
        $layout = $f['layout'];
        $out = '<footer class="sz-ft sz-ft--' . $layout . ' sz-ft--' . $f['theme'] . '">' . "\n";
        $out .= '  <div class="sz-ft__inner">' . "\n";

        if ($layout === 'columns') {
            $out .= '    <div class="sz-ft__grid">' . "\n";
            $out .= '      <div class="sz-ft__about">' . "\n";
            $out .= '        <p class="sz-ft__brand"><a href="{{site.home_url}}">{{site.title}}</a></p>' . "\n";
            if ($f['about'] !== '') {
                $out .= '        ' . self::paragraphs($f['about']) . "\n";
            }
            $out .= "      </div>\n";
            foreach ($f['columns'] as $col) {
                if ($col['title'] === '' && $col['links'] === []) {
                    continue;
                }
                $out .= '      <div class="sz-ft__col">' . "\n";
                if ($col['title'] !== '') {
                    $out .= '        <p class="sz-ft__heading">' . self::e($col['title']) . "</p>\n";
                }
                $out .= self::linkList('        ', $col['links']);
                $out .= "      </div>\n";
            }
            $out .= "    </div>\n";
        } elseif ($layout === 'centered') {
            $out .= '    <p class="sz-ft__brand"><a href="{{site.home_url}}">{{site.title}}</a></p>' . "\n";
            if ($f['about'] !== '') {
                $out .= '    ' . self::paragraphs($f['about']) . "\n";
            }
        }

        if ($f['show_menu']) {
            $out .= self::menu('    ', '', 'Footer', true);
        }
        if ($layout !== 'columns' && $f['links'] !== []) {
            $out .= self::linkList('    ', $f['links']);
        }

        $out .= '    <div class="sz-ft__bottom">' . "\n";
        if ($f['text'] !== '') {
            $out .= '      <p class="sz-ft__text">' . self::e($f['text']) . "</p>\n";
        }
        if ($layout === 'columns' && $f['links'] !== []) {
            $out .= self::linkList('      ', $f['links']);
        }
        $out .= "    </div>\n";
        $out .= "  </div>\n</footer>";
        return $out;
    }

    public static function headerCss(): string
    {
        return <<<'CSS'
.sz-hd { --sz-hd-bg: var(--color-navy, #2a2438); --sz-hd-fg: var(--color-white, #fff); --sz-hd-muted: rgba(255,255,255,.8); background: var(--sz-hd-bg); color: var(--sz-hd-fg); position: relative; z-index: 30; }
.sz-hd--light { --sz-hd-bg: var(--color-white, #fff); --sz-hd-fg: var(--color-navy, #2a2438); --sz-hd-muted: var(--color-muted, #5c5468); border-bottom: 1px solid var(--color-border, #e8ddd9); }
.sz-hd--brand { --sz-hd-bg: var(--color-brand, #d04c4c); --sz-hd-fg: var(--color-white, #fff); --sz-hd-muted: rgba(255,255,255,.88); }
.sz-hd--sticky { position: sticky; top: 0; }
.sz-hd__bar { width: min(var(--width-wrap, 1100px), 92%); margin-inline: auto; min-height: 72px; display: flex; align-items: center; gap: 1rem 1.5rem; flex-wrap: wrap; }
.sz-hd__logo { display: inline-flex; align-items: center; gap: .6rem; color: var(--sz-hd-fg); font-family: var(--font-display, inherit); font-size: 1.35rem; font-weight: 700; text-decoration: none; margin-right: auto; }
.sz-hd__logo img { display: block; width: auto; }
.sz-hd a { color: inherit; }
.sz-nav__list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .25rem 1.25rem; }
.sz-nav__item { position: relative; }
.sz-hd .sz-nav a { color: var(--sz-hd-muted); font-weight: 600; text-decoration: none; }
.sz-hd .sz-nav a:hover, .sz-hd .sz-nav a.is-current, .sz-hd .sz-nav a.is-active { color: var(--sz-hd-fg); }
.sz-nav__sub { list-style: none; margin: 0; padding: .5rem 0; position: absolute; top: 100%; left: -.75rem; min-width: 12rem; background: var(--sz-hd-bg); border-radius: 6px; box-shadow: 0 8px 24px rgba(0,0,0,.18); display: none; z-index: 40; }
.sz-nav__item:last-child > .sz-nav__sub { left: auto; right: -.75rem; }
.sz-nav__item:hover > .sz-nav__sub, .sz-nav__item:focus-within > .sz-nav__sub { display: block; }
.sz-nav__sub a { display: block; padding: .4rem .75rem; font-weight: 500; }
.sz-lang__list { list-style: none; margin: 0; padding: 0; display: flex; gap: .25rem .6rem; }
.sz-hd .sz-lang a { color: var(--sz-hd-muted); font-size: .85rem; font-weight: 600; text-decoration: none; text-transform: uppercase; }
.sz-hd .sz-lang a:hover, .sz-hd .sz-lang a.is-current { color: var(--sz-hd-fg); }
.sz-hd__cta { display: inline-flex; align-items: center; padding: .55rem 1.15rem; border-radius: 999px; background: var(--color-brand, #d04c4c); color: var(--color-white, #fff) !important; font-weight: 600; text-decoration: none; white-space: nowrap; }
.sz-hd--brand .sz-hd__cta { background: var(--color-white, #fff); color: var(--color-brand, #d04c4c) !important; }
.sz-hd__cta:hover { filter: brightness(.94); }
.sz-hd--centered .sz-hd__bar { flex-direction: column; justify-content: center; padding: 1rem 0; }
.sz-hd--centered .sz-hd__logo { margin: 0; }
.sz-hd--centered .sz-nav__list { justify-content: center; }
.sz-hd--logotab .sz-hd__logo { align-self: flex-start; position: relative; z-index: 2; margin-bottom: -2.25rem; padding: 1rem 1.5rem 1.25rem; background: var(--sz-hd-fg); color: var(--sz-hd-bg); border-radius: 0 0 var(--radius-md, 8px) var(--radius-md, 8px); box-shadow: 0 6px 18px rgba(0,0,0,.18); }
.sz-hd--logotab .sz-nav { margin-left: auto; }
.sz-hd--cta .sz-nav { margin-left: auto; }
.sz-hd--cta .sz-hd__logo { margin-right: 0; }
.sz-hd__toggle { display: none; background: none; border: 0; color: inherit; padding: .5rem; cursor: pointer; }
.sz-hd__toggle-bars, .sz-hd__toggle-bars::before, .sz-hd__toggle-bars::after { display: block; width: 22px; height: 2px; background: currentColor; position: relative; content: ""; }
.sz-hd__toggle-bars::before { position: absolute; top: -7px; }
.sz-hd__toggle-bars::after { position: absolute; top: 7px; }
.sz-hd__sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
@media (max-width: 760px) {
  .sz-hd--js .sz-hd__toggle { display: inline-flex; }
  .sz-hd--js.sz-hd--centered .sz-hd__bar { flex-direction: row; justify-content: space-between; }
  .sz-hd--js .sz-nav { display: none; flex-basis: 100%; margin: 0; padding-bottom: 1rem; }
  .sz-hd--js.is-open .sz-nav { display: block; }
  .sz-hd--js .sz-nav__list { flex-direction: column; gap: .5rem; }
  .sz-hd--js .sz-nav__sub { position: static; display: block; box-shadow: none; background: none; padding: .25rem 0 0 1rem; min-width: 0; }
  .sz-hd--js .sz-hd__logo { margin-right: auto; }
  .sz-hd--js .sz-hd__cta { order: 1; padding: .45rem .9rem; font-size: .9rem; }
  .sz-hd--js .sz-hd__toggle { order: 2; margin-right: -.5rem; }
  .sz-hd--js .sz-nav { order: 3; }
}
CSS;
    }

    public static function footerCss(): string
    {
        return <<<'CSS'
.sz-ft { --sz-ft-bg: transparent; --sz-ft-fg: var(--color-text, #2c2438); --sz-ft-muted: var(--color-muted, #5c5468); background: var(--sz-ft-bg); color: var(--sz-ft-muted); border-top: 1px solid var(--color-border, #e8ddd9); padding: 2.5rem 0 2rem; font-size: .95rem; }
.sz-ft--dark { --sz-ft-bg: var(--color-navy, #2a2438); --sz-ft-fg: var(--color-white, #fff); --sz-ft-muted: rgba(255,255,255,.75); border-top: 0; }
.sz-ft__inner { width: min(var(--width-wrap, 1100px), 92%); margin-inline: auto; display: grid; gap: 1.25rem; }
.sz-ft a { color: var(--sz-ft-muted); text-decoration: none; }
.sz-ft a:hover { color: var(--sz-ft-fg); text-decoration: underline; }
.sz-ft p { margin: 0; }
.sz-ft__brand { font-family: var(--font-display, inherit); font-size: 1.2rem; font-weight: 700; }
.sz-ft .sz-ft__brand a { color: var(--sz-ft-fg); }
.sz-ft__heading { color: var(--sz-ft-fg); font-weight: 700; margin-bottom: .5rem !important; }
.sz-ft__links, .sz-ft .sz-nav__list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .4rem 1.25rem; }
.sz-ft .sz-nav__sub { display: none; }
.sz-ft__col .sz-ft__links { flex-direction: column; }
.sz-ft__grid { display: grid; gap: 2rem; grid-template-columns: repeat(auto-fit, minmax(160px, 1fr)); }
.sz-ft__about { display: grid; gap: .6rem; align-content: start; }
.sz-ft__bottom { display: flex; flex-wrap: wrap; justify-content: space-between; gap: .75rem 1.5rem; }
.sz-ft--columns .sz-ft__bottom { border-top: 1px solid var(--color-border, #e8ddd9); padding-top: 1.25rem; }
.sz-ft--dark.sz-ft--columns .sz-ft__bottom { border-color: rgba(255,255,255,.15); }
.sz-ft--centered .sz-ft__inner { text-align: center; justify-items: center; }
.sz-ft--centered .sz-ft__links, .sz-ft--centered .sz-nav__list, .sz-ft--centered .sz-ft__bottom { justify-content: center; }
CSS;
    }

    /** Mobile menu toggle. Without it the menu just stays visible. */
    public static function headerJs(): string
    {
        return <<<'JS'
document.querySelectorAll("[data-sz-header]").forEach(function (header) {
  var toggle = header.querySelector(".sz-hd__toggle");
  if (!toggle) return;
  header.classList.add("sz-hd--js");
  toggle.hidden = false;
  toggle.addEventListener("click", function () {
    var open = header.classList.toggle("is-open");
    toggle.setAttribute("aria-expanded", open ? "true" : "false");
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape" && header.classList.contains("is-open")) {
      header.classList.remove("is-open");
      toggle.setAttribute("aria-expanded", "false");
      toggle.focus();
    }
  });
});
JS;
    }

    /** Smooth scrolling and header offset for menus with section links. */
    public static function sectionCss(): string
    {
        return <<<'CSS'
@media (prefers-reduced-motion: no-preference) { html { scroll-behavior: smooth; } }
[id] { scroll-margin-top: var(--sz-scroll-offset, 5rem); }
CSS;
    }

    /**
     * Highlights the menu link of the section in view (is-active, aria-current),
     * keeps the hash in the address bar and closes the mobile menu after a tap.
     */
    public static function sectionJs(): string
    {
        return <<<'JS'
(function () {
  var links = [].slice.call(document.querySelectorAll('.sz-nav a[href*="#"], nav a[href*="#"]')).map(function (a) {
    var u = new URL(a.getAttribute("href"), location.href);
    var el = u.pathname === location.pathname && u.hash.length > 1 ? document.getElementById(decodeURIComponent(u.hash.slice(1))) : null;
    return el ? { a: a, el: el, hash: u.hash } : null;
  }).filter(Boolean);
  if (!links.length) return;
  var hdr = document.querySelector("[data-sz-header]");
  if (hdr && hdr.offsetHeight) document.documentElement.style.setProperty("--sz-scroll-offset", hdr.offsetHeight + 16 + "px");
  function mark(hash) {
    links.forEach(function (l) {
      var on = l.hash === hash;
      l.a.classList.toggle("is-active", on);
      if (on) l.a.setAttribute("aria-current", "location"); else l.a.removeAttribute("aria-current");
    });
  }
  function update() {
    var line = (hdr ? hdr.offsetHeight : 0) + window.innerHeight * 0.25, best = null;
    links.forEach(function (l) { if (l.el.getBoundingClientRect().top <= line) best = l; });
    if (window.innerHeight + window.scrollY >= document.documentElement.scrollHeight - 2) best = links[links.length - 1];
    mark(best ? best.hash : "");
  }
  var tick = false;
  window.addEventListener("scroll", function () {
    if (tick) return; tick = true;
    requestAnimationFrame(function () { tick = false; update(); });
  }, { passive: true });
  links.forEach(function (l) {
    l.a.addEventListener("click", function () {
      if (history.replaceState) history.replaceState(null, "", l.hash);
      if (hdr && hdr.classList.contains("is-open")) {
        hdr.classList.remove("is-open");
        var t = hdr.querySelector(".sz-hd__toggle");
        if (t) t.setAttribute("aria-expanded", "false");
      }
    });
  });
  update();
})();
JS;
    }

    private static function logo(array $h): string
    {
        $text = $h['logo_text'] !== '' ? self::e($h['logo_text']) : '{{site.title}}';
        $inner = $text;
        if ($h['logo_image'] !== '') {
            $alt = $h['logo_text'] !== '' ? self::e($h['logo_text']) : '{{site.title}}';
            $inner = '<img src="' . self::e($h['logo_image']) . '" alt="' . $alt . '" height="' . (int) $h['logo_height']
                . '" style="height:' . (int) $h['logo_height'] . 'px">';
            if ($h['logo_text'] !== '') {
                $inner = '<img src="' . self::e($h['logo_image']) . '" alt="" height="' . (int) $h['logo_height']
                    . '" style="height:' . (int) $h['logo_height'] . 'px"><span>' . $text . '</span>';
            }
        }
        return '<a class="sz-hd__logo" href="{{site.home_url}}">' . $inner . '</a>';
    }

    /** The site menu from Navigation settings, as an {{#each nav}} loop. */
    private static function menu(string $pad, string $id, string $label, bool $flat = false): string
    {
        $link = '<a href="{{url}}"'
            . '{{#if current}} class="is-current" aria-current="page"{{/if}}'
            . '{{#unless current}}{{#if active}} class="is-active"{{/if}}{{/unless}}>{{title}}</a>';
        $childLink = '<a href="{{url}}"'
            . '{{#if current}} class="is-current" aria-current="page"{{/if}}>{{title}}</a>';

        $out = $pad . '<nav class="sz-nav"' . ($id !== '' ? ' id="' . $id . '"' : '') . ' aria-label="' . $label . '">' . "\n";
        $out .= $pad . '  <ul class="sz-nav__list">' . "\n";
        $out .= $pad . "    {{#each nav}}\n";
        $out .= $pad . '    <li class="sz-nav__item">' . $link;
        if (!$flat) {
            $out .= "{{#if has_children}}\n";
            $out .= $pad . '      <ul class="sz-nav__sub">' . "\n";
            $out .= $pad . "        {{#each children}}<li>" . $childLink . "</li>{{/each}}\n";
            $out .= $pad . "      </ul>\n";
            $out .= $pad . '    {{/if}}';
        }
        $out .= "</li>\n";
        $out .= $pad . "    {{/each}}\n";
        $out .= $pad . "  </ul>\n";
        $out .= $pad . "</nav>\n";
        return $out;
    }

    /**
     * Language links from the {{#each languages}} list. Renders nothing unless the site has two
     * or more languages, so it is safe to leave on.
     */
    private static function languageSwitcher(string $pad): string
    {
        $link = '<a href="{{url}}" hreflang="{{code}}" lang="{{code}}" title="{{label}}"'
            . '{{#if current}} class="is-current" aria-current="true"{{/if}}>{{code}}</a>';
        return $pad . '{{#if languages}}<nav class="sz-lang" aria-label="Language"><ul class="sz-lang__list">'
            . '{{#each languages}}<li>' . $link . '</li>{{/each}}</ul></nav>{{/if}}' . "\n";
    }

    /** @param list<array{label: string, page_id: int, url: string}> $links */
    private static function linkList(string $pad, array $links): string
    {
        if ($links === []) {
            return '';
        }
        $out = $pad . '<ul class="sz-ft__links">' . "\n";
        foreach ($links as $link) {
            $out .= $pad . '  <li>' . self::anchor($link) . "</li>\n";
        }
        return $out . $pad . "</ul>\n";
    }

    /** @param array{label: string, page_id: int, url: string} $link */
    private static function anchor(array $link, string $class = ''): string
    {
        $href = self::href($link);
        $external = preg_match('#^https?://#i', $href) === 1;
        return '<a' . ($class !== '' ? ' class="' . $class . '"' : '') . ' href="' . self::e($href) . '"'
            . ($external ? ' rel="noopener"' : '') . '>' . self::e($link['label']) . '</a>';
    }

    /** Page links resolve to the page's published URL at compile time. */
    private static function href(array $link): string
    {
        $pageId = (int) ($link['page_id'] ?? 0);
        if ($pageId > 0) {
            foreach (PageRepository::active() as $page) {
                if ((int) $page['id'] === $pageId) {
                    return Compiler::pageUrl((string) $page['slug']);
                }
            }
        }
        $url = trim((string) ($link['url'] ?? ''));
        return $url !== '' && self::safeUrl($url) ? $url : '#';
    }

    private static function safeUrl(string $url): bool
    {
        return preg_match('#^\s*(javascript|data|vbscript):#i', $url) !== 1;
    }

    private static function paragraphs(string $text): string
    {
        $parts = preg_split('/\R{2,}/', trim($text)) ?: [];
        $html = '';
        foreach ($parts as $part) {
            $html .= '<p>' . nl2br(self::e(trim($part)), false) . '</p>';
        }
        return $html;
    }

    /** @return list<array{label: string, page_id: int, url: string}> */
    private static function links(mixed $raw): array
    {
        $out = [];
        foreach (array_slice(is_array($raw) ? $raw : [], 0, self::MAX_LINKS) as $item) {
            $link = self::link($item);
            if ($link['label'] !== '') {
                $out[] = $link;
            }
        }
        return $out;
    }

    /** @return array{label: string, page_id: int, url: string} */
    private static function link(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $url = self::text($raw['url'] ?? '', 500);
        return [
            'label' => self::text($raw['label'] ?? '', 80),
            'page_id' => max(0, (int) ($raw['page_id'] ?? 0)),
            'url' => self::safeUrl($url) ? $url : '',
        ];
    }

    private static function source(mixed $value): string
    {
        return $value === 'html' ? 'html' : 'preset';
    }

    /** @param list<string> $allowed */
    private static function pick(mixed $value, array $allowed, string $fallback): string
    {
        $value = (string) $value;
        return in_array($value, $allowed, true) ? $value : $fallback;
    }

    private static function flag(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    private static function text(mixed $value, int $max): string
    {
        $value = trim(is_scalar($value) ? (string) $value : '');
        return mb_substr($value, 0, $max);
    }

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }
}
