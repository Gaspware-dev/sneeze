<?php

declare(strict_types=1);

/**
 * Turns a published page into Markdown for the discovery files (a .md copy of each page and llms-full.txt):
 * the main content only, without menus, headers, footers, forms, scripts or anything hidden. Headings,
 * paragraphs, emphasis, links, images, lists (nested), block quotes, code, tables, details and rules are kept.
 * Links and images are made absolute against the page's address when it is known.
 */
final class HtmlToMarkdown
{
    /** Elements that are page furniture or cannot be read as text. */
    private const SKIP = [
        'script', 'style', 'noscript', 'template', 'svg', 'nav', 'header', 'footer', 'form', 'button', 'select',
        'textarea', 'input', 'iframe', 'dialog', 'canvas', 'audio', 'video', 'object', 'embed', 'head', 'meta', 'link',
    ];

    private const INLINE = [
        'a', 'span', 'strong', 'b', 'em', 'i', 'u', 's', 'small', 'mark', 'code', 'br', 'img', 'abbr', 'cite', 'q',
        'sub', 'sup', 'time', 'label', 'kbd', 'del', 'ins', 'wbr', 'data', 'bdi', 'bdo', 'picture',
    ];

    private string $pageUrl;

    private function __construct(string $pageUrl)
    {
        $this->pageUrl = $pageUrl;
    }

    /**
     * @param string $pageUrl full address of the page, for resolving relative links; empty keeps them as written
     */
    public static function convert(string $html, string $pageUrl = ''): string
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
        if (!$root instanceof DOMElement) {
            return '';
        }
        $self = new self($pageUrl);
        $text = implode("\n\n", $self->blocks($root));
        $text = (string) preg_replace("/[ \t]+\n/", "\n", $text);
        return trim((string) preg_replace("/\n{3,}/", "\n\n", $text));
    }

    /** @return list<string> */
    private function blocks(DOMNode $container): array
    {
        $out = [];
        $buffer = '';
        $flush = function () use (&$out, &$buffer): void {
            $text = trim((string) preg_replace('/[ \t\r\n]+/', ' ', $buffer));
            if ($text !== '') {
                $out[] = $this->tidyInline($text);
            }
            $buffer = '';
        };
        foreach ($container->childNodes as $child) {
            if ($child instanceof DOMText) {
                $buffer .= $child->nodeValue ?? '';
                continue;
            }
            if (!$child instanceof DOMElement || $this->skipped($child)) {
                continue;
            }
            $tag = strtolower($child->tagName);
            if (in_array($tag, self::INLINE, true)) {
                $buffer .= $this->inline($child);
                continue;
            }
            $flush();
            foreach ($this->block($child, $tag) as $piece) {
                if ($piece !== '') {
                    $out[] = $piece;
                }
            }
        }
        $flush();
        return $out;
    }

    /** @return list<string> */
    private function block(DOMElement $el, string $tag): array
    {
        if (preg_match('/^h([1-6])$/', $tag, $m) === 1) {
            $text = $this->inlineText($el);
            return $text === '' ? [] : [str_repeat('#', (int) $m[1]) . ' ' . $text];
        }
        switch ($tag) {
            case 'p':
            case 'figcaption':
            case 'caption':
            case 'dt':
            case 'summary':
                $text = $this->inlineText($el);
                if ($text === '') {
                    return [];
                }
                return [in_array($tag, ['dt', 'summary'], true) ? '**' . $text . '**' : $text];
            case 'ul':
            case 'ol':
                $list = $this->listMarkdown($el, $tag === 'ol');
                return $list === '' ? [] : [$list];
            case 'blockquote':
                $inner = implode("\n\n", $this->blocks($el));
                return $inner === '' ? [] : [implode("\n", array_map(static fn (string $l): string => rtrim('> ' . $l), explode("\n", $inner)))];
            case 'pre':
                $code = rtrim((string) $el->textContent, "\n");
                return trim($code) === '' ? [] : ["```\n" . $code . "\n```"];
            case 'table':
                $table = $this->tableMarkdown($el);
                return $table === '' ? [] : [$table];
            case 'hr':
                return ['---'];
            default:
                return $this->blocks($el);
        }
    }

    private function listMarkdown(DOMElement $list, bool $ordered): string
    {
        $items = [];
        $n = 1;
        foreach ($list->childNodes as $li) {
            if (!$li instanceof DOMElement || strtolower($li->tagName) !== 'li' || $this->skipped($li)) {
                continue;
            }
            $inner = implode("\n", $this->listItemBlocks($li));
            if (trim($inner) === '') {
                continue;
            }
            $marker = $ordered ? $n . '. ' : '- ';
            $lines = explode("\n", $inner);
            $first = array_shift($lines);
            $pad = str_repeat(' ', strlen($marker));
            $items[] = $marker . $first . ($lines !== [] ? "\n" . implode("\n", array_map(static fn (string $l): string => $l === '' ? '' : $pad . $l, $lines)) : '');
            $n++;
        }
        return implode("\n", $items);
    }

    /** @return list<string> */
    private function listItemBlocks(DOMElement $li): array
    {
        return $this->blocks($li);
    }

    private function tableMarkdown(DOMElement $table): string
    {
        $rows = [];
        foreach ($table->getElementsByTagName('tr') as $tr) {
            $cells = [];
            foreach ($tr->childNodes as $cell) {
                if ($cell instanceof DOMElement && in_array(strtolower($cell->tagName), ['td', 'th'], true)) {
                    $cells[] = str_replace('|', '\\|', $this->inlineText($cell));
                }
            }
            if ($cells !== []) {
                $rows[] = $cells;
            }
        }
        if ($rows === []) {
            return '';
        }
        $width = max(array_map('count', $rows));
        $line = static fn (array $cells): string => '| ' . implode(' | ', array_pad($cells, $width, '')) . ' |';
        $out = [$line(array_shift($rows)), '|' . str_repeat(' --- |', $width)];
        foreach ($rows as $row) {
            $out[] = $line($row);
        }
        return implode("\n", $out);
    }

    private function inlineText(DOMNode $node): string
    {
        $buffer = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $buffer .= $child->nodeValue ?? '';
            } elseif ($child instanceof DOMElement && !$this->skipped($child)) {
                $buffer .= $this->inline($child);
            }
        }
        return $this->tidyInline(trim((string) preg_replace('/[ \t\r\n]+/', ' ', $buffer)));
    }

    private function inline(DOMElement $el): string
    {
        $tag = strtolower($el->tagName);
        if ($tag === 'br') {
            return "  \n";
        }
        if ($tag === 'img') {
            $alt = trim((string) preg_replace('/\s+/', ' ', $el->getAttribute('alt')));
            $src = $this->resolve($el->getAttribute('src'));
            return $alt !== '' && $src !== '' && !str_starts_with($src, 'data:') ? '![' . $alt . '](' . $this->escapeUrl($src) . ')' : '';
        }
        $text = '';
        foreach ($el->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->nodeValue ?? '';
            } elseif ($child instanceof DOMElement && !$this->skipped($child)) {
                $text .= $this->inline($child);
            }
        }
        $trimmed = trim((string) preg_replace('/[ \t\r\n]+/', ' ', $text));
        if ($trimmed === '') {
            return $text === '' ? '' : ' ';
        }
        $lead = preg_match('/^\s/', $text) === 1 ? ' ' : '';
        $trail = preg_match('/\s$/', $text) === 1 ? ' ' : '';
        switch ($tag) {
            case 'a':
                $href = $this->resolve($el->getAttribute('href'));
                if ($href === '') {
                    return $lead . $trimmed . $trail;
                }
                return $lead . '[' . str_replace(['[', ']'], ['(', ')'], $trimmed) . '](' . $this->escapeUrl($href) . ')' . $trail;
            case 'strong':
            case 'b':
                return $lead . '**' . $trimmed . '**' . $trail;
            case 'em':
            case 'i':
                return $lead . '*' . $trimmed . '*' . $trail;
            case 'code':
            case 'kbd':
                return $lead . '`' . str_replace('`', "'", $trimmed) . '`' . $trail;
            default:
                return $text;
        }
    }

    /** Markdown line breaks inside a paragraph keep their two trailing spaces. */
    private function tidyInline(string $text): string
    {
        return trim((string) preg_replace('/ +/', ' ', $text));
    }

    private function skipped(DOMElement $el): bool
    {
        if (in_array(strtolower($el->tagName), self::SKIP, true)) {
            return true;
        }
        return $el->hasAttribute('hidden') || strtolower($el->getAttribute('aria-hidden')) === 'true';
    }

    private function escapeUrl(string $url): string
    {
        return str_replace([' ', '(', ')'], ['%20', '%28', '%29'], $url);
    }

    /** Absolute address for a link or image; javascript: links and empty values give ''. */
    private function resolve(string $href): string
    {
        $href = trim($href);
        if ($href === '' || preg_match('/^(javascript|data):/i', $href) === 1 && !str_starts_with(strtolower($href), 'data:image')) {
            return '';
        }
        if (preg_match('#^[a-z][a-z0-9+.-]*:#i', $href) === 1) {
            return $href;
        }
        $base = parse_url($this->pageUrl);
        if (!is_array($base) || !isset($base['scheme'], $base['host'])) {
            return $href;
        }
        $origin = $base['scheme'] . '://' . $base['host'] . (isset($base['port']) ? ':' . $base['port'] : '');
        if (str_starts_with($href, '//')) {
            return $base['scheme'] . ':' . $href;
        }
        $path = (string) ($base['path'] ?? '/');
        if (str_starts_with($href, '#')) {
            return $origin . $path . $href;
        }
        if (str_starts_with($href, '/')) {
            return $origin . $href;
        }
        $dir = substr($path, 0, (int) strrpos($path, '/') + 1);
        [$rel, $suffix] = array_pad(preg_split('/(?=[?#])/', $href, 2) ?: [$href], 2, '');
        $segments = [];
        foreach (explode('/', $dir . $rel) as $segment) {
            if ($segment === '..') {
                array_pop($segments);
            } elseif ($segment !== '.') {
                $segments[] = $segment;
            }
        }
        $joined = implode('/', $segments);
        return $origin . (str_starts_with($joined, '/') ? '' : '/') . $joined . $suffix;
    }
}
