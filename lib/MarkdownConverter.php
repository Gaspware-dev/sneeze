<?php

declare(strict_types=1);

/**
 * A small Markdown to HTML converter for imports: headings, paragraphs, emphasis, links, images, code (fenced and
 * inline), block quotes, ordered and unordered lists (nested by indent), tables, rules and raw HTML blocks.
 * It also reads the front matter block ("---" YAML-lite or "+++" TOML-lite) at the top of a file.
 * Output is not trusted; callers run it through Sanitizer.
 */
class MarkdownConverter
{
    /**
     * @return array{meta: array<string, string|list<string>|bool>, body: string}
     */
    public static function frontMatter(string $text): array
    {
        $text = ltrim($text, "\xEF\xBB\xBF");
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        if (preg_match('/\A(---|\+\+\+)[ \t]*\n(.*?)\n\1[ \t]*(?:\n|\z)/s', $text, $m) !== 1) {
            return ['meta' => [], 'body' => $text];
        }
        $meta = [];
        $key = null;
        foreach (explode("\n", $m[2]) as $line) {
            if (preg_match('/^\s+-\s+(.*)$/', $line, $item) === 1 && $key !== null) {
                if (!is_array($meta[$key] ?? null)) {
                    $meta[$key] = [];
                }
                $meta[$key][] = self::scalar($item[1]);
                continue;
            }
            if (preg_match('/^([A-Za-z0-9_-]+)\s*[:=]\s*(.*)$/', $line, $kv) !== 1) {
                continue;
            }
            $key = strtolower($kv[1]);
            $value = trim($kv[2]);
            if ($value === '') {
                $meta[$key] = '';
            } elseif (str_starts_with($value, '[') && str_ends_with($value, ']')) {
                $meta[$key] = array_values(array_filter(array_map(
                    static fn (string $v): string => self::scalar($v),
                    explode(',', substr($value, 1, -1))
                ), static fn (string $v): bool => $v !== ''));
            } else {
                $meta[$key] = self::scalar($value);
            }
        }
        return ['meta' => $meta, 'body' => substr($text, strlen($m[0]))];
    }

    private static function scalar(string $value): string
    {
        $value = trim($value);
        if (strlen($value) >= 2 && ($value[0] === '"' || $value[0] === "'") && $value[strlen($value) - 1] === $value[0]) {
            $value = substr($value, 1, -1);
        }
        return $value;
    }

    public static function toHtml(string $markdown): string
    {
        $markdown = str_replace(["\r\n", "\r", "\t"], ["\n", "\n", '    '], $markdown);
        return self::blocks(explode("\n", $markdown));
    }

    /**
     * @param list<string> $lines
     */
    private static function blocks(array $lines): string
    {
        $out = [];
        $n = count($lines);
        $i = 0;
        while ($i < $n) {
            $line = $lines[$i];
            if (trim($line) === '') {
                $i++;
                continue;
            }
            // Fenced code.
            if (preg_match('/^\s{0,3}(```+|~~~+)\s*([A-Za-z0-9_+#.-]*)[^\n]*$/', $line, $f) === 1) {
                $fence = $f[1];
                $code = [];
                $i++;
                while ($i < $n && !preg_match('/^\s{0,3}' . preg_quote($fence[0], '/') . '{' . strlen($fence) . ',}\s*$/', $lines[$i])) {
                    $code[] = $lines[$i];
                    $i++;
                }
                $i++;
                $class = $f[2] !== '' ? ' class="language-' . htmlspecialchars($f[2], ENT_QUOTES) . '"' : '';
                $out[] = '<pre><code' . $class . '>' . htmlspecialchars(implode("\n", $code), ENT_NOQUOTES) . '</code></pre>';
                continue;
            }
            // ATX heading.
            if (preg_match('/^\s{0,3}(#{1,6})\s+(.*?)\s*#*\s*$/', $line, $h) === 1) {
                $level = strlen($h[1]);
                $text = self::inline($h[2]);
                $id = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(strip_tags($text))), '-');
                $out[] = '<h' . $level . ($id !== '' ? ' id="' . $id . '"' : '') . '>' . $text . '</h' . $level . '>';
                $i++;
                continue;
            }
            // Rule.
            if (preg_match('/^\s{0,3}([-*_])(\s*\1){2,}\s*$/', $line) === 1) {
                $out[] = '<hr>';
                $i++;
                continue;
            }
            // Block quote.
            if (preg_match('/^\s{0,3}>/', $line) === 1) {
                $quote = [];
                while ($i < $n && trim($lines[$i]) !== '' && preg_match('/^\s{0,3}>\s?(.*)$/', $lines[$i], $q) === 1) {
                    $quote[] = $q[1];
                    $i++;
                }
                $out[] = '<blockquote>' . self::blocks($quote) . '</blockquote>';
                continue;
            }
            // Raw HTML block.
            if (preg_match('/^\s{0,3}<(?:\/?[a-zA-Z][a-zA-Z0-9-]*[\s>\/]|!--)/', $line) === 1
                && preg_match('/^\s{0,3}<(?:a|b|i|em|strong|span|code|img|small|sup|sub|u|mark|abbr|br)[\s>\/]/i', $line) !== 1) {
                $html = [];
                while ($i < $n && trim($lines[$i]) !== '') {
                    $html[] = $lines[$i];
                    $i++;
                }
                $out[] = implode("\n", $html);
                continue;
            }
            // Table.
            if (str_contains($line, '|') && $i + 1 < $n
                && preg_match('/^\s*\|?\s*:?-+:?\s*(\|\s*:?-+:?\s*)*\|?\s*$/', $lines[$i + 1]) === 1) {
                $head = self::cells($line);
                $aligns = array_map(static function (string $c): string {
                    $c = trim($c);
                    return str_starts_with($c, ':') && str_ends_with($c, ':') ? 'center' : (str_ends_with($c, ':') ? 'right' : (str_starts_with($c, ':') ? 'left' : ''));
                }, self::cells($lines[$i + 1]));
                $i += 2;
                $rows = [];
                while ($i < $n && trim($lines[$i]) !== '' && str_contains($lines[$i], '|')) {
                    $rows[] = self::cells($lines[$i]);
                    $i++;
                }
                $cell = static function (string $tag, string $text, int $col) use ($aligns): string {
                    $a = ($aligns[$col] ?? '') !== '' ? ' style="text-align:' . $aligns[$col] . '"' : '';
                    return '<' . $tag . $a . '>' . self::inline($text) . '</' . $tag . '>';
                };
                $t = '<table><thead><tr>';
                foreach ($head as $c => $text) {
                    $t .= $cell('th', $text, $c);
                }
                $t .= '</tr></thead><tbody>';
                foreach ($rows as $row) {
                    $t .= '<tr>';
                    foreach ($row as $c => $text) {
                        $t .= $cell('td', $text, $c);
                    }
                    $t .= '</tr>';
                }
                $out[] = $t . '</tbody></table>';
                continue;
            }
            // Lists.
            if (preg_match('/^(\s{0,3})([-*+]|\d{1,9}[.)])\s+/', $line) === 1) {
                [$html, $i] = self::list($lines, $i);
                $out[] = $html;
                continue;
            }
            // Paragraph (with setext headings).
            $para = [];
            while ($i < $n && trim($lines[$i]) !== '') {
                if ($para !== [] && preg_match('/^\s{0,3}(=+|-+)\s*$/', $lines[$i], $s) === 1) {
                    $level = $s[1][0] === '=' ? 1 : 2;
                    $text = self::inline(trim(implode(' ', $para)));
                    $id = trim((string) preg_replace('/[^a-z0-9]+/', '-', strtolower(strip_tags($text))), '-');
                    $out[] = '<h' . $level . ($id !== '' ? ' id="' . $id . '"' : '') . '>' . $text . '</h' . $level . '>';
                    $para = [];
                    $i++;
                    continue 2;
                }
                if ($para !== [] && preg_match('/^\s{0,3}(#{1,6}\s|```|~~~|>|([-*+]|\d{1,9}[.)])\s)/', $lines[$i]) === 1) {
                    break;
                }
                $para[] = $lines[$i];
                $i++;
            }
            if ($para !== []) {
                $joined = implode("\n", array_map(static fn (string $l): string => rtrim($l, ' ') === $l ? trim($l) : trim($l) . '  ', $para));
                $out[] = '<p>' . self::inline($joined) . '</p>';
            }
        }
        return implode("\n", $out);
    }

    /**
     * @return list<string>
     */
    private static function cells(string $line): array
    {
        $line = trim($line);
        $line = preg_replace('/^\|/', '', $line) ?? $line;
        $line = preg_replace('/\|$/', '', $line) ?? $line;
        return array_map('trim', explode('|', $line));
    }

    /**
     * @param list<string> $lines
     * @return array{0: string, 1: int}
     */
    private static function list(array $lines, int $i): array
    {
        $n = count($lines);
        preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+/', $lines[$i], $first);
        $baseIndent = strlen($first[1]);
        $ordered = ctype_digit($first[2][0]);
        $items = [];
        $current = null;
        while ($i < $n) {
            $line = $lines[$i];
            if (trim($line) === '') {
                // A blank line continues the list only if an indented line or another item follows.
                $next = $i + 1 < $n ? $lines[$i + 1] : '';
                if ($current !== null && trim($next) !== '' && preg_match('/^\s*([-*+]|\d{1,9}[.)])\s+|^\s{2,}\S/', $next) === 1) {
                    $current[] = '';
                    $i++;
                    continue;
                }
                break;
            }
            if (preg_match('/^(\s*)([-*+]|\d{1,9}[.)])\s+(.*)$/', $line, $m) === 1 && strlen($m[1]) <= $baseIndent + 1) {
                if (ctype_digit($m[2][0]) !== $ordered) {
                    break;
                }
                if ($current !== null) {
                    $items[] = $current;
                }
                $current = [$m[3]];
                $i++;
                continue;
            }
            if ($current !== null && preg_match('/^\s{2,}/', $line) === 1) {
                $current[] = (string) preg_replace('/^\s{1,' . ($baseIndent + 4) . '}/', '', $line);
                $i++;
                continue;
            }
            if ($current !== null && preg_match('/^\s{0,3}(#{1,6}\s|```|~~~|>)/', $line) !== 1) {
                $current[] = $line; // lazy continuation
                $i++;
                continue;
            }
            break;
        }
        if ($current !== null) {
            $items[] = $current;
        }
        $tag = $ordered ? 'ol' : 'ul';
        $html = '<' . $tag . '>';
        foreach ($items as $item) {
            $text = implode("\n", $item);
            $inner = self::blocks(explode("\n", $text));
            // Tight items: unwrap a lone paragraph.
            if (substr_count($inner, '<p>') === 1 && str_starts_with($inner, '<p>') && str_ends_with($inner, '</p>')) {
                $inner = substr($inner, 3, -4);
            } elseif (str_starts_with($inner, '<p>') && ($pos = strpos($inner, '</p>')) !== false && !str_contains(substr($text, 0, strpos($text . "\n", "\n")), "\n\n")) {
                // Tight item followed by a nested list.
                $firstLine = substr($inner, 3, $pos - 3);
                $rest = substr($inner, $pos + 4);
                if (preg_match('/^\s*<(ul|ol)>/', $rest) === 1) {
                    $inner = $firstLine . ltrim($rest);
                }
            }
            $html .= '<li>' . $inner . '</li>';
        }
        return [$html . '</' . $tag . '>', $i];
    }

    public static function inline(string $text): string
    {
        $stash = [];
        $hold = static function (string $html) use (&$stash): string {
            $stash[] = $html;
            return "\x1A" . (count($stash) - 1) . "\x1A";
        };
        // Code spans first, so nothing inside them is touched.
        $text = (string) preg_replace_callback('/(`+)(.+?)\1/s', static function (array $m) use ($hold): string {
            return $hold('<code>' . htmlspecialchars(trim($m[2]), ENT_NOQUOTES) . '</code>');
        }, $text);
        // Inline HTML tags pass through (Sanitizer cleans them later); a lone "<" is escaped.
        $text = (string) preg_replace_callback('/<\/?[A-Za-z][^<>]*>|<!--.*?-->/s', static fn (array $m): string => $hold($m[0]), $text);
        $text = (string) preg_replace('/&(?![A-Za-z0-9#]+;)/', '&amp;', $text);
        $text = str_replace(['<', '>'], ['&lt;', '&gt;'], $text);
        // Images, then links.
        $text = (string) preg_replace_callback('/!\[([^\]]*)\]\(\s*<?([^)\s>]+)>?(?:\s+"([^"]*)")?\s*\)/', static function (array $m) use ($hold): string {
            $title = isset($m[3]) && $m[3] !== '' ? ' title="' . htmlspecialchars($m[3], ENT_QUOTES) . '"' : '';
            return $hold('<img src="' . htmlspecialchars($m[2], ENT_QUOTES) . '" alt="' . htmlspecialchars($m[1], ENT_QUOTES) . '"' . $title . '>');
        }, $text);
        $text = (string) preg_replace_callback('/\[([^\]]+)\]\(\s*<?([^)\s>]+)>?(?:\s+"([^"]*)")?\s*\)/', static function (array $m) use ($hold): string {
            $title = isset($m[3]) && $m[3] !== '' ? ' title="' . htmlspecialchars($m[3], ENT_QUOTES) . '"' : '';
            return $hold('<a href="' . htmlspecialchars($m[2], ENT_QUOTES) . '"' . $title . '>') . $m[1] . $hold('</a>');
        }, $text);
        $text = (string) preg_replace_callback('/&lt;(https?:\/\/[^\s&]+)&gt;/', static function (array $m) use ($hold): string {
            $u = htmlspecialchars($m[1], ENT_QUOTES);
            return $hold('<a href="' . $u . '">' . $u . '</a>');
        }, $text);
        $text = (string) preg_replace('/(\*\*|__)(?=\S)(.+?)(?<=\S)\1/s', '<strong>$2</strong>', $text);
        $text = (string) preg_replace('/(?<![\w*])\*(?=\S)(.+?)(?<=\S)\*(?!\*)/s', '<em>$1</em>', $text);
        $text = (string) preg_replace('/(?<![\w_])_(?=\S)(.+?)(?<=\S)_(?![\w_])/s', '<em>$1</em>', $text);
        $text = (string) preg_replace('/~~(?=\S)(.+?)(?<=\S)~~/s', '<del>$1</del>', $text);
        $text = (string) preg_replace('/ {2,}\n/', "<br>\n", $text);
        // Restore, innermost last (held links can wrap other held items).
        for ($pass = 0; $pass < 3; $pass++) {
            $text = (string) preg_replace_callback('/\x1A(\d+)\x1A/', static fn (array $m): string => $stash[(int) $m[1]] ?? '', $text);
        }
        return $text;
    }
}
