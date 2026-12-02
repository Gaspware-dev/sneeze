<?php

declare(strict_types=1);

class Sanitizer
{
    private const ALLOWED_TAGS = [
        'a', 'abbr', 'b', 'blockquote', 'br', 'caption', 'code', 'col', 'colgroup',
        'div', 'em', 'figcaption', 'figure', 'h1', 'h2', 'h3', 'h4', 'h5', 'h6',
        'hr', 'i', 'img', 'li', 'ol', 'p', 'pre', 'section', 'span', 'strong',
        'sub', 'sup', 'table', 'tbody', 'td', 'tfoot', 'th', 'thead', 'tr', 'u', 'ul',
        'header', 'footer', 'main', 'nav', 'article', 'aside', 'small', 'time',
    ];

    private const ALLOWED_ATTRS = [
        'href', 'src', 'alt', 'title', 'class', 'id', 'data-sneeze-id', 'data-sneeze-section',
        'colspan', 'rowspan', 'width', 'height', 'loading', 'decoding', 'target', 'rel',
        'style', 'role', 'aria-label', 'aria-hidden', 'itemprop', 'itemscope', 'itemtype', 'datetime',
    ];

    /** Tags and attributes the "rich" profile adds: callouts, footnotes and audio/video players. */
    private const RICH_TAGS = ['details', 'summary', 'mark', 'audio', 'video', 'source', 'track'];

    private const RICH_ATTRS = [
        'open', 'controls', 'preload', 'loop', 'muted', 'poster', 'playsinline', 'type', 'kind', 'srclang', 'label', 'default',
    ];

    private const IFRAME_ATTRS = ['src', 'width', 'height', 'title', 'loading', 'class', 'id', 'allowfullscreen', 'referrerpolicy'];

    /** Hosts the "embed" profile accepts for iframes unless the caller passes its own list. */
    public const DEFAULT_EMBED_HOSTS = ['www.youtube-nocookie.com', 'player.vimeo.com', 'open.spotify.com', 'w.soundcloud.com'];

    /** @var list<string> */
    private array $embedHosts = [];
    private bool $rich = false;
    private bool $embed = false;

    /**
     * @param string $profile "basic" (default), "rich" (adds details, summary, mark, audio, video, source) or
     *        "embed" (rich plus iframes from an allowlist of https hosts)
     * @param list<string> $embedHosts hosts for iframes; empty means DEFAULT_EMBED_HOSTS. "*.example.com" matches subdomains.
     */
    public function __construct(string $profile = 'basic', array $embedHosts = [])
    {
        $this->embed = $profile === 'embed';
        $this->rich = $this->embed || $profile === 'rich';
        $hosts = [];
        foreach ($embedHosts !== [] ? $embedHosts : self::DEFAULT_EMBED_HOSTS as $host) {
            $host = strtolower(trim((string) $host));
            if (preg_match('/^(\*\.)?[a-z0-9]([a-z0-9.-]*[a-z0-9])?$/', $host) === 1) {
                $hosts[] = $host;
            }
        }
        $this->embedHosts = $hosts;
    }

    private function hostAllowed(string $url): bool
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $url = preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '';
        $parts = parse_url(str_starts_with($url, '//') ? 'https:' . $url : $url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host']) || isset($parts['user'])) {
            return false;
        }
        $host = strtolower((string) $parts['host']);
        foreach ($this->embedHosts as $allowed) {
            if ($host === $allowed || (str_starts_with($allowed, '*.') && str_ends_with($host, substr($allowed, 1)))) {
                return true;
            }
        }
        return false;
    }

    public function clean(string $html): string
    {
        $dom = new DOMDocument();
        libxml_use_internal_errors(true);
        $dom->loadHTML('<?xml encoding="UTF-8"><div id="root">' . $html . '</div>', LIBXML_HTML_NOIMPLIED | LIBXML_HTML_NODEFDTD);
        libxml_clear_errors();

        $root = $dom->getElementById('root');
        if ($root) {
            $this->cleanNode($root);
            $out = '';
            foreach ($root->childNodes as $child) {
                $out .= $dom->saveHTML($child);
            }
            return $out;
        }
        return $html;
    }

    private function cleanNode(DOMNode $node): void
    {
        if ($node->nodeType !== XML_ELEMENT_NODE) {
            return;
        }

        $tag = strtolower($node->nodeName);
        if ($tag === 'iframe' && $this->embed) {
            $src = $node instanceof DOMElement ? $node->getAttribute('src') : '';
            if (!$this->hostAllowed($src)) {
                $node->parentNode?->removeChild($node);
                return;
            }
            $this->cleanAttributes($node, self::IFRAME_ATTRS);
            if ($node instanceof DOMElement) {
                $node->setAttribute('loading', 'lazy');
                $node->setAttribute('referrerpolicy', 'strict-origin-when-cross-origin');
                // Whatever sits inside an iframe is only a fallback for old browsers.
                while ($node->firstChild) {
                    $node->removeChild($node->firstChild);
                }
            }
            return;
        }
        $allowedTag = in_array($tag, self::ALLOWED_TAGS, true) || ($this->rich && in_array($tag, self::RICH_TAGS, true));
        if (!$allowedTag) {
            $parent = $node->parentNode;
            if ($parent) {
                $moved = [];
                while ($node->firstChild) {
                    $moved[] = $node->firstChild;
                    $parent->insertBefore($node->firstChild, $node);
                }
                $parent->removeChild($node);
                // The unwrapped children are no longer in the caller's list, so clean them here.
                foreach ($moved as $child) {
                    $this->cleanNode($child);
                }
            }
            return;
        }

        $this->cleanAttributes($node, $this->rich ? array_merge(self::ALLOWED_ATTRS, self::RICH_ATTRS) : self::ALLOWED_ATTRS);

        $children = [];
        foreach ($node->childNodes as $child) {
            $children[] = $child;
        }
        foreach ($children as $child) {
            $this->cleanNode($child);
        }
    }

    /** @param list<string> $allowed */
    private function cleanAttributes(DOMNode $node, array $allowed): void
    {
        if (!$node->hasAttributes()) {
            return;
        }
        $remove = [];
        foreach (iterator_to_array($node->attributes) as $attr) {
            $name = strtolower($attr->nodeName);
            if (str_starts_with($name, 'on') || !in_array($name, $allowed, true)) {
                $remove[] = $attr->nodeName;
            } elseif (($name === 'href' || $name === 'src' || $name === 'poster') && !self::safeUrl($attr->nodeValue ?? '', $name !== 'href')) {
                $remove[] = $attr->nodeName;
            } elseif ($name === 'style' && !self::safeStyle($attr->nodeValue ?? '')) {
                $remove[] = $attr->nodeName;
            }
        }
        foreach ($remove as $name) {
            if ($node instanceof DOMElement) {
                $node->removeAttribute($name);
            }
        }
        if ($node instanceof DOMElement && strtolower($node->getAttribute('target')) === '_blank') {
            $rel = array_filter(preg_split('/\s+/', strtolower($node->getAttribute('rel'))) ?: []);
            $node->setAttribute('rel', implode(' ', array_unique(array_merge($rel, ['noopener', 'noreferrer']))));
        }
    }

    /**
     * A URL that is safe to put in href or src: http(s), mailto, tel, anchors, and relative or
     * protocol-relative paths. javascript:, vbscript: and data: are refused (data:image/* only when $image).
     * Browsers ignore tabs, newlines and control characters inside a scheme, so those are stripped before the check.
     */
    public static function safeUrl(string $url, bool $image = false): bool
    {
        $url = html_entity_decode($url, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $probe = preg_replace('/[\x00-\x20\x7f]+/', '', $url) ?? '';
        if ($probe === '') {
            return true;
        }
        if (preg_match('/^([a-z][a-z0-9+.\-]*):/i', $probe, $m) !== 1) {
            return true;
        }
        $scheme = strtolower($m[1]);
        if (in_array($scheme, ['http', 'https', 'mailto', 'tel'], true)) {
            return true;
        }
        // sz:form and sz:form:<id> open a form dialog; Compiler turns them into an anchor link at publish.
        if ($scheme === 'sz') {
            return FormModal::isOpenUrl($probe);
        }
        return $image && $scheme === 'data'
            && preg_match('#^data:image/(png|jpe?g|gif|webp|avif);#i', $probe) === 1;
    }

    /** Inline style without anything that can load or run code. */
    private static function safeStyle(string $style): bool
    {
        $probe = strtolower(preg_replace('~/\*.*?\*/|\s+|\\\\~s', '', $style) ?? '');
        foreach (['expression(', 'javascript:', 'vbscript:', '@import', 'behavior:', '-moz-binding', 'url(', 'position:fixed'] as $bad) {
            if (str_contains($probe, $bad)) {
                return false;
            }
        }
        return true;
    }
}
