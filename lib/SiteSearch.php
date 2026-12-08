<?php

declare(strict_types=1);

/**
 * Serverless site search. Publishing writes search-index.json (one small entry per published
 * page, leaving out pages hidden from search) and the Search block or header search box
 * queries it in the visitor's browser.
 */
class SiteSearch
{
    public const FILE = 'search-index.json';
    public const MAX_TEXT = 3000;

    /** Elements that are page furniture, not content. */
    private const SKIP = ['script', 'style', 'noscript', 'template', 'svg', 'nav', 'header', 'footer', 'form', 'button', 'select', 'textarea'];

    /**
     * @return list<array{t: string, u: string, d: string, x: string, l?: string}>
     */
    public static function entries(): array
    {
        $notFound = SiteFiles::notFoundPageId();
        $entries = [];
        $multilingual = Languages::enabled();
        $cache = self::loadCache();
        $fresh = [];
        foreach (PageRepository::active() as $page) {
            $published = (string) ($page['published_slug'] ?? '');
            if ($published === '' || !empty($page['noindex']) || (int) $page['id'] === $notFound) {
                continue;
            }
            $html = self::readPublished(Compiler::outputPath($published));
            if ($html === null) {
                continue;
            }
            $entry = [
                't' => (string) $page['title'],
                'u' => Compiler::pageUrl($published),
                'd' => trim((string) ($page['seo_description'] ?? '')),
                'x' => $fresh[md5($html)] = $cache[md5($html)] ?? self::text($html),
            ];
            // On a multilingual site each entry carries its language so the search box
            // only offers pages in the language of the page it sits on.
            if ($multilingual) {
                $entry['l'] = Languages::pageLang($page);
            }
            $entries[] = $entry;
        }
        if ($fresh !== $cache) {
            self::saveCache($fresh);
        }
        array_push($entries, ...GeneratedPages::searchEntries($multilingual));
        return self::pluginEntries($entries, $multilingual);
    }

    /**
     * Extracted page text keyed by the page's HTML hash. Parsing every page on each publish is the
     * slow part of a publish, and most pages have not changed since the last one.
     *
     * @return array<string, string>
     */
    private static function loadCache(): array
    {
        $raw = @file_get_contents(self::cachePath());
        $data = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($data) || ($data['v'] ?? 0) !== 1 || !is_array($data['text'] ?? null)) {
            return [];
        }
        return array_filter($data['text'], 'is_string');
    }

    /** @param array<string, string> $text */
    private static function saveCache(array $text): void
    {
        $path = self::cachePath();
        $tmp = $path . '.' . bin2hex(random_bytes(4));
        if (@file_put_contents($tmp, json_encode(['v' => 1, 'text' => $text], JSON_UNESCAPED_UNICODE)) !== false && !@rename($tmp, $path)) {
            @unlink($tmp);
        }
    }

    private static function cachePath(): string
    {
        return Config::dataDir() . '/search-text-cache.json';
    }

    /**
     * Let plugins add entries (search.entries). Entries without a title or URL, and entries
     * marked noindex, are dropped; the rest are cut to the same shape as page entries.
     *
     * @param list<array<string, string>> $entries
     * @return list<array<string, string>>
     */
    private static function pluginEntries(array $entries, bool $multilingual): array
    {
        $filtered = PluginHooks::filter(PluginHooks::SEARCH_ENTRIES, $entries, ['multilingual' => $multilingual]);
        if (!is_array($filtered)) {
            return $entries;
        }
        $out = [];
        foreach ($filtered as $entry) {
            if (!is_array($entry) || !empty($entry['noindex'])) {
                continue;
            }
            $title = trim((string) ($entry['t'] ?? ''));
            $url = trim((string) ($entry['u'] ?? ''));
            if ($title === '' || $url === '') {
                continue;
            }
            $clean = [
                't' => $title,
                'u' => $url,
                'd' => trim((string) ($entry['d'] ?? '')),
                'x' => mb_substr(trim((string) preg_replace('/\s+/u', ' ', (string) ($entry['x'] ?? ''))), 0, self::MAX_TEXT),
            ];
            $lang = trim((string) ($entry['l'] ?? ''));
            if ($multilingual && $lang !== '') {
                $clean['l'] = $lang;
            }
            // API 7: w multiplies the score of the entry (0.1 to 10, default 1).
            if (isset($entry['w']) && is_numeric($entry['w']) && (float) $entry['w'] !== 1.0) {
                $clean['w'] = round(max(0.1, min(10.0, (float) $entry['w'])), 2);
            }
            $out[] = $clean;
        }
        return $out;
    }

    public static function write(Publisher $publisher): void
    {
        $json = Json::encode(['v' => 1, 'pages' => self::entries()]);
        $root = realpath(Config::siteRoot());
        if ($root !== false && is_file($root . DIRECTORY_SEPARATOR . self::FILE)
            && file_get_contents($root . DIRECTORY_SEPARATOR . self::FILE) === $json) {
            return;
        }
        $publisher->writeSiteFile(self::FILE, $json);
    }

    /** Visible text of a published page: the main content, without menus, forms and scripts. */
    public static function text(string $html): string
    {
        if (trim($html) === '') {
            return '';
        }
        $dom = new DOMDocument();
        $previous = libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="utf-8"?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $root = $dom->getElementsByTagName('main')->item(0) ?? $dom->getElementsByTagName('body')->item(0);
        if (!$root instanceof DOMNode) {
            return '';
        }
        $parts = [];
        self::collect($root, $parts);
        $text = trim((string) preg_replace('/\s+/u', ' ', implode(' ', $parts)));
        return mb_substr($text, 0, self::MAX_TEXT);
    }

    /** @param list<string> $parts */
    private static function collect(DOMNode $node, array &$parts): void
    {
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $parts[] = $child->nodeValue ?? '';
            } elseif ($child instanceof DOMElement && !in_array(strtolower($child->tagName), self::SKIP, true)) {
                self::collect($child, $parts);
            }
        }
    }

    private static function readPublished(string $relative): ?string
    {
        $root = realpath(Config::siteRoot());
        if ($root === false || str_contains($relative, '..')) {
            return null;
        }
        $full = $root . DIRECTORY_SEPARATOR . str_replace('/', DIRECTORY_SEPARATOR, $relative);
        $content = is_file($full) ? file_get_contents($full) : false;
        return $content === false ? null : $content;
    }

    /** Search box template (with {{…}} tags). Hidden until the script runs. */
    public static function markup(string $class = ''): string
    {
        return '<form class="sz-search' . ($class !== '' ? ' ' . $class : '') . '" role="search" hidden data-sz-search data-index="{{site.web_base}}' . self::FILE . '">'
            . '<label class="sz-search__label"><span class="sz-search__sr">Search this site</span>'
            . '<input class="sz-search__input" type="search" name="q" placeholder="Search…" autocomplete="off"></label>'
            . '<ul class="sz-search__results" hidden></ul></form>';
    }

    public static function css(): string
    {
        return <<<'CSS'
.sz-search { position: relative; }
.sz-search__sr { position: absolute; width: 1px; height: 1px; overflow: hidden; clip: rect(0 0 0 0); white-space: nowrap; }
.sz-search__input { width: 100%; box-sizing: border-box; padding: .5rem .9rem; border: 1px solid var(--color-border, #e8ddd9); border-radius: 999px; font: inherit; color: var(--color-navy, #2a2438); background: var(--color-white, #fff); }
.sz-search__results { list-style: none; margin: .35rem 0 0; padding: .25rem 0; position: absolute; left: 0; right: 0; min-width: min(22rem, 90vw); max-height: 70vh; overflow: auto; z-index: 50; background: var(--color-white, #fff); color: var(--color-navy, #2a2438); border: 1px solid var(--color-border, #e8ddd9); border-radius: 8px; box-shadow: 0 8px 24px rgba(0,0,0,.18); text-align: left; }
.sz-search__results a { display: block; padding: .5rem .85rem; color: inherit !important; text-decoration: none; }
.sz-search__results a:hover, .sz-search__results a:focus { background: rgba(0,0,0,.05); }
.sz-search__results strong { display: block; }
.sz-search__results span { display: block; font-size: .85rem; color: var(--color-muted, #5c5468); }
.sz-search__none { padding: .5rem .85rem; color: var(--color-muted, #5c5468); }
.sz-hd__search { margin-left: auto; width: 14rem; }
.sz-hd__search + .sz-nav, .sz-nav + .sz-hd__search { margin-left: 0; }
@media (max-width: 760px) { .sz-hd__search { flex-basis: 100%; order: 4; width: auto; margin: 0 0 1rem; } }
CSS;
    }

    public static function js(): string
    {
        return <<<'JS'
document.querySelectorAll("[data-sz-search]").forEach(function (form) {
  var input = form.querySelector("input");
  var list = form.querySelector(".sz-search__results");
  var pages = null, loading = null;
  var lang = (document.documentElement.lang || "").toLowerCase();
  form.hidden = false;
  function load() {
    if (!loading) {
      loading = fetch(form.getAttribute("data-index")).then(function (r) { return r.json(); })
        .then(function (d) { pages = d.pages || []; }).catch(function () { pages = []; });
    }
    return loading;
  }
  function terms(q) { return q.toLowerCase().split(/\s+/).filter(Boolean); }
  function score(p, ts) {
    var t = p.t.toLowerCase(), d = (p.d || "").toLowerCase(), x = p.x.toLowerCase(), s = 0;
    for (var i = 0; i < ts.length; i++) {
      var w = (t.indexOf(ts[i]) > -1 ? 6 : 0) + (d.indexOf(ts[i]) > -1 ? 3 : 0) + (x.indexOf(ts[i]) > -1 ? 1 : 0);
      if (!w) return 0;
      s += w;
    }
    return s * (p.w || 1);
  }
  function snippet(p, ts) {
    var at = p.x.toLowerCase().indexOf(ts[0]);
    if (at < 0) return p.d || p.x.slice(0, 120);
    var from = Math.max(0, at - 40);
    return (from ? "…" : "") + p.x.slice(from, from + 140) + "…";
  }
  function show(q) {
    var ts = terms(q);
    list.textContent = "";
    if (!ts.length) { list.hidden = true; return; }
    var hits = pages.map(function (p) { return { p: p, s: score(p, ts) }; })
      .filter(function (h) { return h.s > 0 && (!h.p.l || !lang || h.p.l.toLowerCase() === lang); })
      .sort(function (a, b) { return b.s - a.s; }).slice(0, 8);
    if (!hits.length) {
      var none = document.createElement("li");
      none.className = "sz-search__none";
      none.textContent = "No results";
      list.appendChild(none);
    }
    hits.forEach(function (h) {
      var li = document.createElement("li"), a = document.createElement("a");
      var b = document.createElement("strong"), s = document.createElement("span");
      a.href = h.p.u;
      b.textContent = h.p.t;
      s.textContent = snippet(h.p, ts);
      a.appendChild(b); a.appendChild(s); li.appendChild(a); list.appendChild(li);
    });
    list.hidden = false;
  }
  input.addEventListener("focus", load);
  input.addEventListener("input", function () { load().then(function () { show(input.value); }); });
  form.addEventListener("submit", function (e) {
    e.preventDefault();
    var first = list.querySelector("a");
    if (first) window.location.href = first.href;
  });
  document.addEventListener("keydown", function (e) {
    if (e.key === "Escape") { list.hidden = true; }
  });
  document.addEventListener("click", function (e) {
    if (!form.contains(e.target)) { list.hidden = true; }
  });
});
JS;
    }
}
