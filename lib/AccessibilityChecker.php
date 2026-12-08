<?php

declare(strict_types=1);

/**
 * Looks through a page's compiled draft for common accessibility problems: images without alt
 * text, skipped heading levels, links and buttons with no name, form fields without a label,
 * a missing page language, and text with too little colour contrast (from inline styles).
 * It only reads; the studio shows the result as a warning before publishing.
 */
class AccessibilityChecker
{
    public const MISSING_ALT = 'missing_alt';
    public const SKIPPED_HEADING = 'skipped_heading';
    public const MULTIPLE_H1 = 'multiple_h1';
    public const EMPTY_LINK = 'empty_link';
    public const EMPTY_BUTTON = 'empty_button';
    public const VAGUE_LINK = 'vague_link';
    public const UNLABELLED_FIELD = 'unlabelled_field';
    public const MISSING_LANG = 'missing_lang';
    public const LOW_CONTRAST = 'low_contrast';

    private const VAGUE = ['click here', 'here', 'read more', 'more', 'link', 'this link', 'learn more'];

    private const NAMED_COLORS = [
        'black' => [0, 0, 0], 'white' => [255, 255, 255], 'red' => [255, 0, 0], 'green' => [0, 128, 0],
        'blue' => [0, 0, 255], 'yellow' => [255, 255, 0], 'gray' => [128, 128, 128], 'grey' => [128, 128, 128],
        'orange' => [255, 165, 0], 'purple' => [128, 0, 128], 'silver' => [192, 192, 192],
        'navy' => [0, 0, 128], 'lightgray' => [211, 211, 211], 'lightgrey' => [211, 211, 211],
    ];

    /**
     * @return array{page_id: int, title: string, slug: string, issues: list<array<string, string>>}
     */
    public function checkPage(int $pageId): array
    {
        $page = PageRepository::get($pageId, false);
        try {
            $html = (new Compiler())->compilePage($pageId, true);
        } catch (Throwable) {
            $html = '';
        }
        return [
            'page_id' => $pageId,
            'title' => (string) $page['title'],
            'slug' => (string) $page['slug'],
            'issues' => $this->checkHtml($html),
        ];
    }

    /**
     * Pages with problems, among those that are not archived.
     *
     * @return list<array{page_id: int, title: string, slug: string, issues: list<array<string, string>>}>
     */
    public function checkAll(): array
    {
        $out = [];
        foreach (PageRepository::active() as $page) {
            $result = $this->checkPage((int) $page['id']);
            if ($result['issues'] !== []) {
                $out[] = $result;
            }
        }
        return $out;
    }

    /**
     * @return list<array<string, string>>
     */
    public function checkHtml(string $html): array
    {
        if (trim($html) === '') {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $issues = [];
        $node = null;
        // `block` is the studio block holding the element and `locator` ("tag:n") its place inside it,
        // so the studio can select and scroll to it. Both are empty when the HTML has no block wrappers.
        $add = function (string $type, string $target, string $message) use (&$issues, &$node): void {
            $issue = ['type' => $type, 'target' => $target, 'message' => $message];
            if ($node instanceof DOMElement) {
                $issue += $this->locate($node);
            }
            $issues[] = $issue;
        };

        $root = $doc->documentElement;
        if ($root && strtolower($root->nodeName) === 'html' && trim($root->getAttribute('lang')) === '') {
            $add(self::MISSING_LANG, '<html>', 'The page does not declare a language.');
        }

        $labelled = [];
        foreach ($doc->getElementsByTagName('label') as $label) {
            $for = trim($label->getAttribute('for'));
            if ($for !== '') {
                $labelled[$for] = true;
            }
        }

        $previousLevel = 0;
        $h1 = 0;
        foreach ($doc->getElementsByTagName('*') as $node) {
            $tag = strtolower($node->nodeName);
            if (preg_match('/^h([1-6])$/', $tag, $m)) {
                $level = (int) $m[1];
                $text = $this->snippet($node->textContent);
                if ($level === 1 && ++$h1 === 2) {
                    $add(self::MULTIPLE_H1, $text, 'There is more than one main heading (h1).');
                }
                if ($previousLevel > 0 && $level > $previousLevel + 1) {
                    $add(self::SKIPPED_HEADING, $text, "Heading jumps from h{$previousLevel} to h{$level}.");
                }
                $previousLevel = $level;
            } elseif ($tag === 'img') {
                if (!$node->hasAttribute('alt') && !$this->hidden($node)) {
                    $add(self::MISSING_ALT, $this->snippet($node->getAttribute('src')), 'Image has no alt text. Use an empty alt if it is purely decorative.');
                }
            } elseif ($tag === 'a' && $node->hasAttribute('href')) {
                $name = $this->accessibleName($node);
                if ($name === '') {
                    $add(self::EMPTY_LINK, $this->snippet($node->getAttribute('href')), 'Link has no text or label.');
                } elseif (in_array(strtolower(rtrim($name, '.… ')), self::VAGUE, true)) {
                    $add(self::VAGUE_LINK, $name, 'Link text does not say where it goes.');
                }
            } elseif ($tag === 'button') {
                if ($this->accessibleName($node) === '') {
                    $add(self::EMPTY_BUTTON, '<button>', 'Button has no text or label.');
                }
            } elseif (in_array($tag, ['input', 'select', 'textarea'], true)) {
                $type = strtolower($node->getAttribute('type'));
                if (in_array($type, ['hidden', 'submit', 'button', 'reset', 'image'], true)) {
                    continue;
                }
                $id = $node->getAttribute('id');
                $hasLabel = ($id !== '' && isset($labelled[$id]))
                    || trim($node->getAttribute('aria-label')) !== ''
                    || trim($node->getAttribute('aria-labelledby')) !== ''
                    || trim($node->getAttribute('title')) !== '';
                if (!$hasLabel) {
                    for ($p = $node->parentNode; $p instanceof DOMElement; $p = $p->parentNode) {
                        if (strtolower($p->nodeName) === 'label') {
                            $hasLabel = true;
                            break;
                        }
                    }
                }
                if (!$hasLabel) {
                    $field = $node->getAttribute('name') ?: $tag;
                    $add(self::UNLABELLED_FIELD, $field, 'Form field has no label.');
                }
            }

            if ($node instanceof DOMElement && $this->ownText($node) !== '') {
                $contrast = $this->contrastFor($node);
                if ($contrast !== null) {
                    $add(self::LOW_CONTRAST, $this->snippet($this->ownText($node)), $contrast);
                }
            }
        }
        return $issues;
    }

    /** @return array{block?: string, locator?: string} */
    private function locate(DOMElement $node): array
    {
        for ($block = $node; $block instanceof DOMElement; $block = $block->parentNode) {
            if ($block->hasAttribute('data-sneeze-block')) {
                $tag = strtolower($node->nodeName);
                $n = 0;
                foreach ($block->getElementsByTagName($tag) as $candidate) {
                    if ($candidate->isSameNode($node)) {
                        break;
                    }
                    $n++;
                }
                return ['block' => $block->getAttribute('data-sneeze-block'), 'locator' => $tag . ':' . $n];
            }
        }
        return [];
    }

    private function snippet(string $text): string
    {
        $text = trim((string) preg_replace('/\s+/', ' ', $text));
        return mb_strlen($text) > 60 ? mb_substr($text, 0, 57) . '...' : $text;
    }

    private function hidden(DOMElement $node): bool
    {
        return $node->getAttribute('aria-hidden') === 'true' || $node->getAttribute('role') === 'presentation';
    }

    private function accessibleName(DOMElement $node): string
    {
        foreach (['aria-label', 'title'] as $attr) {
            if (trim($node->getAttribute($attr)) !== '') {
                return trim($node->getAttribute($attr));
            }
        }
        if (trim($node->getAttribute('aria-labelledby')) !== '') {
            return 'labelled';
        }
        $text = trim((string) preg_replace('/\s+/', ' ', $node->textContent));
        if ($text !== '') {
            return $text;
        }
        foreach ($node->getElementsByTagName('img') as $img) {
            if (trim($img->getAttribute('alt')) !== '') {
                return trim($img->getAttribute('alt'));
            }
        }
        return '';
    }

    private function ownText(DOMElement $node): string
    {
        $text = '';
        foreach ($node->childNodes as $child) {
            if ($child instanceof DOMText) {
                $text .= $child->nodeValue;
            }
        }
        return trim($text);
    }

    /** @return array<string, string> */
    private function style(DOMElement $node): array
    {
        $out = [];
        foreach (explode(';', $node->getAttribute('style')) as $decl) {
            if (!str_contains($decl, ':')) {
                continue;
            }
            [$k, $v] = explode(':', $decl, 2);
            $out[strtolower(trim($k))] = strtolower(trim($v));
        }
        return $out;
    }

    /** Only judges text whose colours are set inline, so theme CSS is never guessed at. */
    private function contrastFor(DOMElement $node): ?string
    {
        $fg = $bg = null;
        $size = null;
        $bold = false;
        for ($el = $node; $el instanceof DOMElement; $el = $el->parentNode) {
            $style = $this->style($el);
            if ($fg === null && isset($style['color'])) {
                $fg = $this->parseColor($style['color']);
                if ($fg === null) {
                    return null;
                }
            }
            if ($bg === null) {
                $value = $style['background-color'] ?? $style['background'] ?? null;
                if ($value !== null) {
                    $bg = $this->parseColor($value);
                    if ($bg === null) {
                        return null;
                    }
                }
            }
            if ($size === null && isset($style['font-size']) && preg_match('/^([\d.]+)(px|pt|rem|em)$/', $style['font-size'], $m)) {
                $size = (float) $m[1] * ['px' => 1, 'pt' => 1.333, 'rem' => 16, 'em' => 16][$m[2]];
            }
            if (isset($style['font-weight']) && ($style['font-weight'] === 'bold' || (int) $style['font-weight'] >= 700)) {
                $bold = true;
            }
        }
        if ($fg === null || $bg === null) {
            return null;
        }
        $ratio = self::contrastRatio($fg, $bg);
        $large = ($size ?? 16) >= 24 || ($bold && ($size ?? 16) >= 18.66);
        $need = $large ? 3.0 : 4.5;
        if ($ratio >= $need) {
            return null;
        }
        return sprintf('Contrast is %.1f:1; %.1f:1 is needed.', $ratio, $need);
    }

    /** @return array{int, int, int}|null */
    private function parseColor(string $value): ?array
    {
        $value = trim($value);
        if (isset(self::NAMED_COLORS[$value])) {
            return self::NAMED_COLORS[$value];
        }
        if (preg_match('/^#([0-9a-f]{3})$/', $value, $m)) {
            return [hexdec($m[1][0] . $m[1][0]), hexdec($m[1][1] . $m[1][1]), hexdec($m[1][2] . $m[1][2])];
        }
        if (preg_match('/^#([0-9a-f]{6})/', $value, $m)) {
            return [hexdec(substr($m[1], 0, 2)), hexdec(substr($m[1], 2, 2)), hexdec(substr($m[1], 4, 2))];
        }
        if (preg_match('/^rgba?\(\s*(\d+)[\s,]+(\d+)[\s,]+(\d+)\s*\)$/', $value, $m)) {
            return [min(255, (int) $m[1]), min(255, (int) $m[2]), min(255, (int) $m[3])];
        }
        return null;
    }

    /** WCAG relative-luminance contrast ratio. @param array{int, int, int} $a @param array{int, int, int} $b */
    public static function contrastRatio(array $a, array $b): float
    {
        $la = self::luminance($a);
        $lb = self::luminance($b);
        return (max($la, $lb) + 0.05) / (min($la, $lb) + 0.05);
    }

    /** @param array{int, int, int} $rgb */
    private static function luminance(array $rgb): float
    {
        $c = array_map(static function (int $v): float {
            $v /= 255;
            return $v <= 0.03928 ? $v / 12.92 : (($v + 0.055) / 1.055) ** 2.4;
        }, $rgb);
        return 0.2126 * $c[0] + 0.7152 * $c[1] + 0.0722 * $c[2];
    }
}
