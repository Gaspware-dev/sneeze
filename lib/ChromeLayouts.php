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

    /** Social networks with an inline icon, by id. */
    public const SOCIAL_NETWORKS = [
        'facebook' => 'Facebook',
        'instagram' => 'Instagram',
        'youtube' => 'YouTube',
        'linkedin' => 'LinkedIn',
        'x' => 'X',
        'tiktok' => 'TikTok',
    ];

    private const MAX_SOCIAL = 8;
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
                'logo_suffix' => '',
                'logo_image' => '',
                'logo_height' => 40,
                'show_menu' => true,
                'sticky' => false,
                'show_search' => false,
                'language_switcher' => true,
                'cta' => ['label' => '', 'page_id' => 0, 'url' => ''],
                'social' => [],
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
                'social' => [],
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
            'logo_suffix' => self::text($h['logo_suffix'] ?? '', 60),
            'logo_image' => self::text($h['logo_image'] ?? '', 500),
            'logo_height' => max(16, min(160, (int) ($h['logo_height'] ?? 40))),
            'show_menu' => self::flag($h['show_menu'] ?? true),
            'sticky' => self::flag($h['sticky'] ?? false),
            'show_search' => self::flag($h['show_search'] ?? false),
            'language_switcher' => self::flag($h['language_switcher'] ?? true),
            'cta' => self::link($h['cta'] ?? []),
            'social' => self::social($h['social'] ?? []),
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
            'social' => self::social($f['social'] ?? []),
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
        $out .= '  <a class="sz-skip" href="#main">' . SiteTexts::e('skip_link') . '</a>' . "\n";
        $out .= '  <div class="sz-hd__bar">' . "\n";
        $out .= '    ' . self::logo($h) . "\n";
        if ($withMenu) {
            $out .= '    <button type="button" class="sz-hd__toggle" aria-expanded="false" aria-controls="sz-menu" hidden>'
                . '<span class="sz-hd__toggle-bars" aria-hidden="true"></span><span class="sz-hd__sr">' . SiteTexts::e('menu_toggle') . '</span></button>' . "\n";
            $out .= self::menu('    ', 'sz-menu', SiteTexts::e('menu_label'));
        }
        $out .= self::socialList('    ', $h['social'], 'sz-hd__social');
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

        $out .= self::socialList('    ', $f['social'], 'sz-ft__social');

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
.sz-hd__logo-suffix { color: var(--sz-hd-muted); font-weight: 500; }
.sz-hd--logotab .sz-hd__logo-suffix { opacity: .65; color: inherit; }
.sz-skip { position: absolute; left: .75rem; top: .5rem; z-index: 100; padding: .55rem 1rem; border-radius: var(--radius-md, 8px); background: var(--color-white, #fff); color: var(--color-navy, #2a2438) !important; font-weight: 600; text-decoration: none; transform: translateY(-300%); }
.sz-skip:focus { transform: none; outline: 3px solid var(--color-brand, #d04c4c); outline-offset: 2px; }
.sz-hd a { color: inherit; }
.sz-nav__list { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .25rem 1.25rem; }
.sz-nav__item { position: relative; }
.sz-hd .sz-nav a { color: var(--sz-hd-muted); font-weight: 600; text-decoration: none; }
.sz-hd .sz-nav a:hover, .sz-hd .sz-nav a.is-current, .sz-hd .sz-nav a.is-active { color: var(--sz-hd-fg); }
.sz-nav__sub { list-style: none; margin: 0; padding: .5rem 0; position: absolute; top: 100%; left: -.75rem; min-width: 12rem; background: var(--sz-hd-bg); border-radius: 6px; box-shadow: 0 8px 24px rgba(0,0,0,.18); display: none; z-index: 40; }
.sz-nav__item:last-child > .sz-nav__sub { left: auto; right: -.75rem; }
.sz-nav__item:not(.is-dismissed):hover > .sz-nav__sub, .sz-nav__item.is-open > .sz-nav__sub, .sz-nav__item:not(.sz-nav__item--group):focus-within > .sz-nav__sub, .sz-hd:not(.sz-hd--dd) .sz-nav__item--group:focus-within > .sz-nav__sub { display: block; }
.sz-nav__group { display: inline-flex; align-items: center; gap: .35rem; background: none; border: 0; padding: 0; font: inherit; font-weight: 600; color: var(--sz-hd-muted); cursor: pointer; }
.sz-nav__group:hover, .sz-nav__group.is-active, .sz-nav__item.is-open > .sz-nav__group { color: var(--sz-hd-fg); }
.sz-nav__group:focus-visible, .sz-hd__toggle:focus-visible, .sz-social a:focus-visible { outline: 2px solid currentColor; outline-offset: 3px; }
.sz-nav__caret { width: .45em; height: .45em; border: solid currentColor; border-width: 0 2px 2px 0; transform: translateY(-.15em) rotate(45deg); transition: transform .15s; }
.sz-nav__item.is-open > .sz-nav__group .sz-nav__caret { transform: translateY(.1em) rotate(-135deg); }
.sz-social { list-style: none; margin: 0; padding: 0; display: flex; gap: .75rem; align-items: center; }
.sz-social a { display: inline-flex; padding: .25rem; color: inherit; opacity: .85; }
.sz-social a:hover { opacity: 1; }
.sz-hd .sz-social a { color: var(--sz-hd-muted); }
.sz-hd .sz-social a:hover { color: var(--sz-hd-fg); }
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
  .sz-hd--js .sz-nav__item--group:not(.is-open) > .sz-nav__sub { display: none; }
  .sz-hd--js .sz-nav__group { width: 100%; justify-content: space-between; padding: .25rem 0; }
  .sz-hd--js .sz-social { order: 3; flex-basis: 100%; }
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
.sz-ft .sz-nav__item--group > .sz-nav__sub { display: flex; flex-direction: column; list-style: none; margin: .4rem 0 0; padding: 0; gap: .3rem; }
.sz-ft .sz-nav__label { color: var(--sz-ft-fg); font-weight: 700; }
.sz-social { list-style: none; margin: 0; padding: 0; display: flex; flex-wrap: wrap; gap: .75rem; }
.sz-social a { display: inline-flex; padding: .25rem; }
.sz-ft--centered .sz-social { justify-content: center; }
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

    /** Mobile menu toggle and group dropdowns. Without it the menu just stays visible. */
    public static function headerJs(): string
    {
        return <<<'JS'
document.querySelectorAll("[data-sz-header]").forEach(function (header) {
  var toggle = header.querySelector(".sz-hd__toggle");
  var groups = [].slice.call(header.querySelectorAll(".sz-nav__item--group"));
  function setGroup(li, open) {
    var btn = li.querySelector(".sz-nav__group");
    li.classList.toggle("is-open", open);
    // Hover must not keep a dropdown open that was just closed by click or Escape.
    li.classList.toggle("is-dismissed", !open);
    if (btn) btn.setAttribute("aria-expanded", open ? "true" : "false");
  }
  function closeGroups(except) {
    groups.forEach(function (li) { if (li !== except && li.classList.contains("is-open")) setGroup(li, false); });
  }
  if (groups.length) header.classList.add("sz-hd--dd");
  groups.forEach(function (li) {
    var btn = li.querySelector(".sz-nav__group");
    if (!btn) return;
    btn.addEventListener("click", function () {
      var open = !li.classList.contains("is-open");
      closeGroups(li);
      setGroup(li, open);
    });
    ["mouseenter", "mouseleave"].forEach(function (ev) {
      li.addEventListener(ev, function () { li.classList.remove("is-dismissed"); });
    });
    li.addEventListener("focusout", function (e) {
      if (li.contains(e.relatedTarget)) return;
      setGroup(li, false);
      li.classList.remove("is-dismissed");
    });
  });
  document.addEventListener("click", function (e) {
    if (!header.contains(e.target)) closeGroups(null);
  });
  if (toggle) {
    header.classList.add("sz-hd--js");
    toggle.hidden = false;
    toggle.addEventListener("click", function () {
      var open = header.classList.toggle("is-open");
      toggle.setAttribute("aria-expanded", open ? "true" : "false");
    });
  }
  document.addEventListener("keydown", function (e) {
    if (e.key !== "Escape") return;
    var closed = false;
    groups.forEach(function (li) {
      if (!li.classList.contains("is-open") && !li.matches(":hover") && !li.contains(document.activeElement)) return;
      var inside = li.contains(document.activeElement);
      setGroup(li, false);
      if (inside) li.querySelector(".sz-nav__group").focus();
      closed = true;
    });
    if (closed) return;
    if (toggle && header.classList.contains("is-open")) {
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
    [].forEach.call(document.querySelectorAll(".sz-nav__item--group"), function (li) {
      var b = li.querySelector(".sz-nav__group");
      if (b) b.classList.toggle("is-active", !!li.querySelector("a.is-active, a.is-current"));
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
      [].forEach.call(document.querySelectorAll(".sz-nav__item--group.is-open"), function (li) {
        li.classList.remove("is-open");
        li.classList.add("is-dismissed");
        var b = li.querySelector(".sz-nav__group");
        if (b) b.setAttribute("aria-expanded", "false");
      });
    });
  });
  update();
})();
JS;
    }

    private static function logo(array $h): string
    {
        $text = $h['logo_text'] !== '' ? self::e($h['logo_text']) : '{{site.title}}';
        // Two-tone text logo: the main text plus a muted suffix (for example "Acme" + ".dev").
        $suffix = $h['logo_suffix'] !== '' ? '<span class="sz-hd__logo-suffix">' . self::e($h['logo_suffix']) . '</span>' : '';
        $text = $suffix !== '' ? '<span class="sz-hd__logo-main">' . $text . '</span>' . $suffix : $text;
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

    /**
     * The site menu from Navigation settings, as an {{#each nav}} loop. A group item (a label with
     * no link) is a button that opens its children; in the flat footer menu it is a plain heading
     * followed by its children.
     */
    private static function menu(string $pad, string $id, string $label, bool $flat = false): string
    {
        $link = '<a href="{{url}}"'
            . '{{#if current}} class="is-current" aria-current="page"{{/if}}'
            . '{{#unless current}}{{#if active}} class="is-active"{{/if}}{{/unless}}>{{title}}</a>';
        $childLink = '<a href="{{url}}"'
            . '{{#if current}} class="is-current" aria-current="page"{{/if}}'
            . '{{#unless current}}{{#if active}} class="is-active"{{/if}}{{/unless}}>{{title}}</a>';
        $head = $flat
            ? '<span class="sz-nav__label">{{title}}</span>'
            : '<button type="button" class="sz-nav__group{{#if active}} is-active{{/if}}" aria-expanded="false" aria-haspopup="true">'
                . '{{title}}<span class="sz-nav__caret" aria-hidden="true"></span></button>';

        $out = $pad . '<nav class="sz-nav"' . ($id !== '' ? ' id="' . $id . '"' : '') . ' aria-label="' . $label . '">' . "\n";
        $out .= $pad . '  <ul class="sz-nav__list">' . "\n";
        $out .= $pad . "    {{#each nav}}\n";
        $out .= $pad . '    <li class="sz-nav__item{{#if group}} sz-nav__item--group{{/if}}">'
            . '{{#if group}}' . $head . '{{/if}}{{#unless group}}' . $link . '{{/unless}}';
        if (!$flat) {
            $out .= "{{#if has_children}}\n";
            $out .= $pad . '      <ul class="sz-nav__sub">' . "\n";
            $out .= $pad . "        {{#each children}}<li>" . $childLink . "</li>{{/each}}\n";
            $out .= $pad . "      </ul>\n";
            $out .= $pad . '    {{/if}}';
        } else {
            $out .= "{{#if group}}\n";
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

    /** Icon links for the configured social profiles; nothing when there are none. */
    private static function socialList(string $pad, array $social, string $class): string
    {
        if ($social === []) {
            return '';
        }
        $out = $pad . '<ul class="sz-social ' . $class . '" aria-label="Social media">' . "\n";
        foreach ($social as $item) {
            $name = self::SOCIAL_NETWORKS[$item['network']];
            $out .= $pad . '  <li><a href="' . self::e($item['url']) . '" rel="noopener" target="_blank" aria-label="' . $name . '">'
                . self::socialIcon($item['network']) . "</a></li>\n";
        }
        return $out . $pad . "</ul>\n";
    }

    private static function socialIcon(string $network): string
    {
        $paths = [
            'facebook' => 'M14 8V6.5c0-.7.3-1 1-1h2V2h-3a4 4 0 0 0-4 4v2H7.5v3.5H10V22h4v-10.5h2.8L17.5 8z',
            'instagram' => 'M7.5 2h9A5.5 5.5 0 0 1 22 7.5v9a5.5 5.5 0 0 1-5.5 5.5h-9A5.5 5.5 0 0 1 2 16.5v-9A5.5 5.5 0 0 1 7.5 2zm0 2A3.5 3.5 0 0 0 4 7.5v9A3.5 3.5 0 0 0 7.5 20h9a3.5 3.5 0 0 0 3.5-3.5v-9A3.5 3.5 0 0 0 16.5 4zM12 7a5 5 0 1 1 0 10 5 5 0 0 1 0-10zm0 2a3 3 0 1 0 0 6 3 3 0 0 0 0-6zm5.3-3.3a1.2 1.2 0 1 1 0 2.4 1.2 1.2 0 0 1 0-2.4z',
            'youtube' => 'M21.6 7.2a2.5 2.5 0 0 0-1.8-1.8C18.2 5 12 5 12 5s-6.2 0-7.8.4A2.5 2.5 0 0 0 2.4 7.2C2 8.8 2 12 2 12s0 3.2.4 4.8a2.5 2.5 0 0 0 1.8 1.8C5.8 19 12 19 12 19s6.2 0 7.8-.4a2.5 2.5 0 0 0 1.8-1.8c.4-1.6.4-4.8.4-4.8s0-3.2-.4-4.8zM10 15V9l5.2 3z',
            'linkedin' => 'M4 9h3.8v11H4zM5.9 3.5a2.2 2.2 0 1 1 0 4.4 2.2 2.2 0 0 1 0-4.4zM10 9h3.6v1.5c.5-.9 1.8-1.8 3.7-1.8 3.8 0 4.7 2.4 4.7 5.6V20h-3.8v-5.2c0-1.3 0-2.9-1.8-2.9s-2.1 1.4-2.1 2.8V20H10z',
            'x' => 'M17.8 3h3.1l-6.8 7.7L22 21h-6.2l-4.9-6.3L5.300 21H2.200l7.300-8.300L2 3h6.400l4.400 5.800zm-1.100 16.200h1.700L7.400 4.700H5.600z',
            'tiktok' => 'M16.600 2h-3.400v13.200a2.900 2.900 0 1 1-2.900-2.900c.3 0 .6 0 .9.100V9a6.300 6.300 0 1 0 5.400 6.200V8.800a7.500 7.500 0 0 0 4.300 1.400V6.800a4.300 4.300 0 0 1-4.300-4.800z',
        ];
        return '<svg viewBox="0 0 24 24" width="20" height="20" fill="currentColor" aria-hidden="true" focusable="false"><path d="' . $paths[$network] . '"/></svg>';
    }

    /**
     * Language links from the {{#each languages}} list. Renders nothing unless the site has two
     * or more languages, so it is safe to leave on.
     */
    private static function languageSwitcher(string $pad): string
    {
        $link = '<a href="{{url}}" hreflang="{{code}}" lang="{{code}}" title="{{label}}"'
            . '{{#if current}} class="is-current" aria-current="true"{{/if}}>{{code}}</a>';
        return $pad . '{{#if languages}}<nav class="sz-lang" aria-label="' . SiteTexts::e('language_nav') . '"><ul class="sz-lang__list">'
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

    /** @return list<array{network: string, url: string}> */
    private static function social(mixed $raw): array
    {
        $out = [];
        foreach (array_slice(is_array($raw) ? $raw : [], 0, self::MAX_SOCIAL) as $item) {
            if (!is_array($item)) {
                continue;
            }
            $network = (string) ($item['network'] ?? '');
            $url = self::text($item['url'] ?? '', 500);
            // Profiles are web addresses: http(s) only, so a typo cannot become a script link.
            if (!isset(self::SOCIAL_NETWORKS[$network]) || preg_match('#^https?://[^\s]+$#i', $url) !== 1) {
                continue;
            }
            $out[] = ['network' => $network, 'url' => $url];
        }
        return $out;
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
