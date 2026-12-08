<?php

declare(strict_types=1);

/**
 * Looks through a page's draft for links that would be broken once published: internal links
 * to pages that do not exist or are archived, and links or images pointing at missing files.
 * It only reads; the studio shows the result as a warning before publishing.
 */
class LinkChecker
{
    public const MISSING_PAGE = 'missing_page';
    public const ARCHIVED_PAGE = 'archived_page';
    public const UNPUBLISHED_PAGE = 'unpublished_page';
    public const MISSING_MEDIA = 'missing_media';
    public const MISSING_FILE = 'missing_file';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $pagesBySlug = null;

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
            'issues' => $this->checkHtml($html, (string) $page['slug']),
        ];
    }

    /**
     * The other pages that link to this page, for "what breaks if I remove it". Reads each page's compiled
     * HTML (the same view the link check uses) and counts the links that resolve to this page's file.
     *
     * @return list<array{page_id: int, title: string, slug: string, count: int}>
     */
    public function inbound(int $pageId): array
    {
        $target = PageRepository::get($pageId, false);
        $file = Compiler::outputPath((string) $target['slug']);
        $out = [];
        foreach (PageRepository::active() as $page) {
            if ((int) $page['id'] === $pageId) {
                continue;
            }
            try {
                $html = (new Compiler())->compilePage((int) $page['id'], true);
            } catch (Throwable) {
                continue;
            }
            if (trim($html) === '') {
                continue;
            }
            $previous = libxml_use_internal_errors(true);
            $doc = new DOMDocument();
            $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
            libxml_clear_errors();
            libxml_use_internal_errors($previous);
            $count = 0;
            foreach ($doc->getElementsByTagName('a') as $a) {
                $href = trim($a->getAttribute('href'));
                if ($href === '' || $href[0] === '#' || preg_match('#^([a-z][a-z0-9+.-]*:|//)#i', $href) === 1) {
                    continue;
                }
                $path = preg_replace('/[?#].*$/s', '', $href) ?? '';
                if ($path !== '' && $this->resolve($path, (string) $page['slug']) === $file) {
                    $count++;
                }
            }
            if ($count > 0) {
                $out[] = ['page_id' => (int) $page['id'], 'title' => (string) $page['title'], 'slug' => (string) $page['slug'], 'count' => $count];
            }
        }
        return $out;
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
    public function checkHtml(string $html, string $slug): array
    {
        if (trim($html) === '') {
            return [];
        }
        $previous = libxml_use_internal_errors(true);
        $doc = new DOMDocument();
        $doc->loadHTML('<?xml encoding="utf-8" ?>' . $html);
        libxml_clear_errors();
        libxml_use_internal_errors($previous);

        $refs = [];
        foreach ($doc->getElementsByTagName('*') as $node) {
            $tag = strtolower($node->nodeName);
            foreach (self::attributesFor($tag) as $attr) {
                $value = trim($node->getAttribute($attr));
                if ($value === '') {
                    continue;
                }
                if ($attr === 'srcset') {
                    foreach (explode(',', $value) as $candidate) {
                        $url = preg_split('/\s+/', trim($candidate))[0] ?? '';
                        if ($url !== '') {
                            $refs[] = [$tag, $url];
                        }
                    }
                } else {
                    $refs[] = [$tag, $value];
                }
            }
        }

        $issues = [];
        $seen = [];
        foreach ($refs as [$tag, $url]) {
            $issue = $this->checkUrl($tag, $url, $slug);
            if ($issue === null) {
                continue;
            }
            $key = $issue['type'] . '|' . preg_replace('/[?#].*$/s', '', $issue['url']);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $issues[] = $issue;
        }
        return $issues;
    }

    /** @return list<string> */
    private static function attributesFor(string $tag): array
    {
        return match ($tag) {
            'a' => ['href'],
            'img' => ['src', 'srcset'],
            'source' => ['src', 'srcset'],
            'video' => ['src', 'poster'],
            'audio' => ['src'],
            default => [],
        };
    }

    /** @return array<string, string>|null */
    private function checkUrl(string $tag, string $url, string $slug): ?array
    {
        if (preg_match('#api/media/file/(\d+)#', $url, $m) === 1) {
            return $this->mediaExists((int) $m[1])
                ? null
                : $this->issue(self::MISSING_MEDIA, $url, 'The media file is not in the library any more.');
        }
        if ($url[0] === '#' || str_starts_with($url, '//') || preg_match('#^[a-z][a-z0-9+.\-]*:#i', $url) === 1) {
            return null;
        }

        $path = rawurldecode((string) preg_replace('/[?#].*$/s', '', $url));
        if ($path === '') {
            return null;
        }
        $resolved = $this->resolve($path, $slug);
        if ($resolved === null) {
            return null;
        }
        if ($resolved === '' || str_ends_with($resolved, '/')) {
            $resolved .= 'index.html';
        }

        if (str_ends_with($resolved, '.html')) {
            $pageSlug = substr($resolved, 0, -5);
            if (str_ends_with($pageSlug, '/index')) {
                $pageSlug = substr($pageSlug, 0, -6);
            }
            $target = $this->pages()[$pageSlug === '' ? 'index' : $pageSlug] ?? null;
            if ($target !== null) {
                if (($target['archived_at'] ?? null) !== null) {
                    return $this->issue(self::ARCHIVED_PAGE, $url, '"' . $target['title'] . '" is archived and not on the site.');
                }
                if (($target['published_slug'] ?? '') === '' && ($target['status'] ?? '') !== 'published') {
                    return $this->issue(self::UNPUBLISHED_PAGE, $url, '"' . $target['title'] . '" has not been published yet.');
                }
                return null;
            }
        }

        if ($this->fileExists($resolved)) {
            return null;
        }
        return str_ends_with($resolved, '.html')
            ? $this->issue(self::MISSING_PAGE, $url, 'No page has this address.')
            : $this->issue(self::MISSING_FILE, $url, 'This file is not on the site.');
    }

    /** Site-root-relative path, or null when the link does not point into this site. */
    private function resolve(string $path, string $slug): ?string
    {
        if ($path[0] === '/') {
            $base = Config::siteWebBase();
            if ($base !== '/') {
                if (!str_starts_with($path, $base)) {
                    return null;
                }
                $path = substr($path, strlen($base) - 1);
            }
            $segments = explode('/', ltrim($path, '/'));
        } else {
            $dir = dirname(Compiler::outputPath($slug));
            $segments = array_merge($dir === '.' ? [] : explode('/', $dir), explode('/', $path));
        }
        $trailing = str_ends_with($path, '/');
        $out = [];
        foreach ($segments as $segment) {
            if ($segment === '' || $segment === '.') {
                continue;
            }
            if ($segment === '..') {
                if ($out === []) {
                    return null;
                }
                array_pop($out);
                continue;
            }
            $out[] = $segment;
        }
        return implode('/', $out) . ($trailing && $out !== [] ? '/' : '');
    }

    private function fileExists(string $relative): bool
    {
        $root = rtrim(Config::siteRoot(), '/\\');
        if ($root !== '' && is_file($root . '/' . $relative)) {
            return true;
        }
        $upload = Config::uploadDir() . '/';
        return str_starts_with($relative, $upload)
            && is_file(MediaStore::draftAbs(substr($relative, strlen($upload))));
    }

    private function mediaExists(int $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT path FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $path = $stmt->fetchColumn();
        return is_string($path) && is_file(MediaStore::draftAbs($path));
    }

    /** @return array<string, array<string, mixed>> */
    private function pages(): array
    {
        if ($this->pagesBySlug === null) {
            $this->pagesBySlug = [];
            foreach (PageRepository::all() as $page) {
                $this->pagesBySlug[(string) $page['slug']] = $page;
            }
        }
        return $this->pagesBySlug;
    }

    /** @return array<string, string> */
    private function issue(string $type, string $url, string $message): array
    {
        return ['type' => $type, 'url' => $url, 'message' => $message];
    }
}
