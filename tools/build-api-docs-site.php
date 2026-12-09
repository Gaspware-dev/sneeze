<?php

declare(strict_types=1);

/**
 * Build the versioned Plugin API docs site (plain static HTML, no dependencies).
 *
 *   php tools/build-api-docs-site.php [output-dir]     (default: _site)
 *
 * - The current API version (PluginApi::VERSION) is generated from the code, so it cannot drift.
 * - Older versions are frozen Markdown in docs/api/vN/PLUGIN-API.md.
 * - /latest/ is a copy of the current version; /index.html redirects to it.
 * - Every page has a version switcher. Older versions show a banner linking to the latest.
 *
 * When PluginApi::VERSION is bumped, freeze the old page first:
 *   mkdir -p docs/api/v7 && php tools/plugin-api-docs.php > docs/api/v7/PLUGIN-API.md
 * (with the old VERSION still in place), then bump.
 */

require __DIR__ . '/plugin-api-docs.php';

$root = dirname(__DIR__);
$out = rtrim($argv[1] ?? $root . '/_site', '/');
$current = PluginApi::VERSION;

/** @return array<int, string> version => markdown */
function collectVersions(string $root, int $current): array
{
    $docs = [];
    foreach (glob($root . '/docs/api/v*/PLUGIN-API.md') ?: [] as $file) {
        if (preg_match('~/v(\d+)/PLUGIN-API\.md$~', $file, $m) && (int) $m[1] < $current) {
            $docs[(int) $m[1]] = (string) file_get_contents($file);
        }
    }
    $docs[$current] = pluginApiMarkdown();
    ksort($docs);

    return $docs;
}

function e(string $s): string
{
    return htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

function slugify(string $s): string
{
    $s = strtolower(trim(preg_replace('~[^a-z0-9]+~i', '-', strip_tags($s)) ?? '', '-'));

    return $s === '' ? 'section' : $s;
}

function inline(string $s): string
{
    $parts = preg_split('~(`[^`]+`)~', $s, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [];
    $html = '';
    foreach ($parts as $i => $p) {
        if ($i % 2 === 1) {
            $html .= '<code>' . e(substr($p, 1, -1)) . '</code>';
            continue;
        }
        $p = e($p);
        $p = preg_replace('~\*\*(.+?)\*\*~', '<strong>$1</strong>', $p) ?? $p;
        $p = preg_replace('~\[([^\]]+)\]\((https?://[^)\s]+)\)~', '<a href="$2">$1</a>', $p) ?? $p;
        $html .= $p;
    }

    return $html;
}

/** @return array{0: string, 1: list<array{0: int, 1: string, 2: string}>} html and table of contents */
function markdownToHtml(string $md): array
{
    $lines = explode("\n", str_replace("\r", '', $md));
    $html = [];
    $toc = [];
    $used = [];
    $n = count($lines);
    for ($i = 0; $i < $n; $i++) {
        $l = $lines[$i];
        if (preg_match('~^```(\w*)~', $l, $m)) {
            $code = [];
            for ($i++; $i < $n && !str_starts_with($lines[$i], '```'); $i++) {
                $code[] = $lines[$i];
            }
            $html[] = '<pre><code' . ($m[1] !== '' ? ' class="lang-' . e($m[1]) . '"' : '') . '>' . e(implode("\n", $code)) . '</code></pre>';
        } elseif (preg_match('~^(#{1,4}) (.+)$~', $l, $m)) {
            $lvl = strlen($m[1]);
            $id = slugify($m[2]);
            for ($k = 2; isset($used[$id]); $k++) {
                $id = slugify($m[2]) . '-' . $k;
            }
            $used[$id] = true;
            if ($lvl >= 2 && $lvl <= 3) {
                $toc[] = [$lvl, $id, $m[2]];
            }
            $html[] = "<h{$lvl} id=\"{$id}\">" . inline($m[2]) . "<a class=\"anchor\" href=\"#{$id}\" aria-label=\"Link to this section\">#</a></h{$lvl}>";
        } elseif (str_starts_with($l, '|')) {
            $rows = [];
            for (; $i < $n && str_starts_with($lines[$i], '|'); $i++) {
                $rows[] = $lines[$i];
            }
            $i--;
            $cells = static fn (string $r): array => array_map('trim', explode('|', trim(trim($r), '|')));
            $head = $cells(array_shift($rows));
            array_shift($rows); // separator
            $t = '<div class="table-wrap"><table><thead><tr>';
            foreach ($head as $c) {
                $t .= '<th>' . inline($c) . '</th>';
            }
            $t .= '</tr></thead><tbody>';
            foreach ($rows as $r) {
                $t .= '<tr>';
                foreach ($cells($r) as $c) {
                    $t .= '<td>' . inline($c) . '</td>';
                }
                $t .= '</tr>';
            }
            $html[] = $t . '</tbody></table></div>';
        } elseif (preg_match('~^[-*] ~', $l)) {
            $items = [];
            for (; $i < $n && preg_match('~^[-*] (.*)$~', $lines[$i], $m); $i++) {
                $items[] = '<li>' . inline($m[1]) . '</li>';
            }
            $i--;
            $html[] = '<ul>' . implode('', $items) . '</ul>';
        } elseif (trim($l) !== '') {
            $para = [$l];
            while ($i + 1 < $n && trim($lines[$i + 1]) !== '' && !preg_match('~^(#|```|\||[-*] )~', $lines[$i + 1])) {
                $para[] = $lines[++$i];
            }
            $html[] = '<p>' . inline(implode(' ', $para)) . '</p>';
        }
    }

    return [implode("\n", $html), $toc];
}

const CSS = <<<'CSS'
:root{--bg:#fff;--fg:#1b1f24;--muted:#5b6672;--line:#d9dee4;--accent:#0b5fff;--code:#f3f5f8;--banner:#fff4d6;--bannerfg:#5a4300}
@media (prefers-color-scheme:dark){:root{--bg:#10141a;--fg:#e6e9ed;--muted:#9aa5b1;--line:#2a313a;--accent:#6ea2ff;--code:#1a2029;--banner:#3a2f10;--bannerfg:#f3dc9a}}
*{box-sizing:border-box}body{margin:0;background:var(--bg);color:var(--fg);font:16px/1.6 system-ui,-apple-system,Segoe UI,sans-serif}
a{color:var(--accent)}header{position:sticky;top:0;z-index:5;background:var(--bg);border-bottom:1px solid var(--line);display:flex;gap:12px;align-items:center;padding:10px 16px;flex-wrap:wrap}
header strong{margin-right:auto}select{font:inherit;padding:4px 8px;border:1px solid var(--line);border-radius:6px;background:var(--bg);color:var(--fg)}
.layout{display:flex;max-width:1200px;margin:0 auto;padding:0 16px;gap:32px}nav.toc{width:260px;flex:none;position:sticky;top:60px;align-self:flex-start;max-height:calc(100vh - 70px);overflow:auto;font-size:14px;padding:16px 0}
nav.toc a{display:block;color:var(--muted);text-decoration:none;padding:2px 0}nav.toc a.l3{padding-left:14px}nav.toc a:hover{color:var(--accent)}
main{min-width:0;flex:1;padding:8px 0 64px}h1,h2,h3{line-height:1.25;scroll-margin-top:70px}h2{margin-top:2.2em;border-bottom:1px solid var(--line);padding-bottom:4px}
.anchor{margin-left:8px;color:var(--muted);text-decoration:none;opacity:0}h1:hover .anchor,h2:hover .anchor,h3:hover .anchor,h4:hover .anchor{opacity:1}
code{background:var(--code);padding:1px 5px;border-radius:4px;font:13.5px ui-monospace,SFMono-Regular,Menlo,monospace}pre{background:var(--code);padding:12px 14px;border-radius:8px;overflow:auto}pre code{padding:0;background:none}
.table-wrap{overflow-x:auto}table{border-collapse:collapse;width:100%;font-size:15px}th,td{border:1px solid var(--line);padding:6px 10px;text-align:left;vertical-align:top}th{background:var(--code)}
.banner{background:var(--banner);color:var(--bannerfg);padding:10px 14px;border-radius:8px;margin:16px 0}.banner a{color:inherit;font-weight:600}
.index li{margin:6px 0}@media(max-width:800px){nav.toc{display:none}}
CSS;

/** @param array<int, string> $versions */
function page(string $title, int $current, ?int $ver, array $versions, string $body, string $tocHtml, string $base, string $selectedValue): string
{
    $opts = '<option value="' . $base . 'latest/"' . ($selectedValue === 'latest' ? ' selected' : '') . '>latest (v' . $current . ')</option>';
    foreach (array_reverse(array_keys($versions)) as $v) {
        $opts .= '<option value="' . $base . 'v' . $v . '/"' . ($selectedValue === (string) $v ? ' selected' : '') . '>v' . $v . ($v === $current ? ' (current)' : ' (frozen)') . '</option>';
    }
    $banner = ($ver !== null && $ver < $current)
        ? '<div class="banner">This is the frozen reference for Plugin API v' . $ver . '. <a href="' . $base . 'latest/">Read the latest (v' . $current . ')</a>. Sneeze still loads plugins written for v' . $ver . '.</div>'
        : '';

    return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
        . '<title>' . e($title) . '</title><style>' . CSS . '</style></head><body>'
        . '<header><strong><a href="' . $base . 'latest/" style="text-decoration:none;color:inherit">Sneeze Plugin API</a></strong>'
        . '<label>Version <select aria-label="API version" onchange="location.href=this.value">' . $opts . '</select></label></header>'
        . '<div class="layout">' . ($tocHtml !== '' ? '<nav class="toc" aria-label="On this page">' . $tocHtml . '</nav>' : '')
        . '<main>' . $banner . $body . '</main></div></body></html>';
}

$versions = collectVersions($root, $current);
if (is_dir($out)) {
    foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($out, FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST) as $f) {
        $f->isDir() ? rmdir($f->getPathname()) : unlink($f->getPathname());
    }
}

foreach ($versions as $v => $md) {
    [$body, $toc] = markdownToHtml($md);
    $tocHtml = '';
    foreach ($toc as [$lvl, $id, $text]) {
        $tocHtml .= '<a class="l' . $lvl . '" href="#' . $id . '">' . inline($text) . '</a>';
    }
    $dirs = [$out . '/v' . $v => ['../', (string) $v]];
    if ($v === $current) {
        $dirs[$out . '/latest'] = ['../', 'latest'];
    }
    foreach ($dirs as $dir => [$base, $sel]) {
        if (!is_dir($dir) && !mkdir($dir, 0775, true)) {
            fwrite(STDERR, "cannot create {$dir}\n");
            exit(1);
        }
        file_put_contents($dir . '/index.html', page("Plugin API v{$v}", $current, $v, $versions, $body, $tocHtml, $base, $sel));
        file_put_contents($dir . '/PLUGIN-API.md', $md);
    }
}

$list = '';
foreach (array_reverse(array_keys($versions)) as $v) {
    $list .= '<li><a href="v' . $v . '/">Plugin API v' . $v . '</a>' . ($v === $current ? ' (current, also at <a href="latest/">latest</a>)' : ' (frozen)') . '</li>';
}
$index = '<h1>Sneeze Plugin API</h1><p>The contract for Sneeze plugins, one page per API version. '
    . 'The current version is generated from the code. Older versions are frozen. Sneeze loads plugins written for every version listed here.</p><ul class="index">' . $list . '</ul>';
file_put_contents($out . '/index.html', page('Sneeze Plugin API', $current, null, $versions, $index, '', '', 'latest'));
file_put_contents($out . '/.nojekyll', '');
echo 'Built ' . count($versions) . " versions into {$out} (latest = v{$current})\n";
