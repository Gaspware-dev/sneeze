<?php

declare(strict_types=1);

/**
 * Bulk site import: a Markdown folder, a static HTML folder or a WordPress (WXR) export becomes Sneeze pages and
 * library media. Input is a .zip, or a single .md, .html or .xml file. Everything lands as a draft.
 *
 * Blog posts (WordPress posts, Markdown under posts/ or blog/ or with "type: post") belong to a CMS plugin. Each one
 * is offered to the "import.post" filter first. A listener that stores the post returns an array; that post is then
 * counted as handed off. When nobody takes it (no CMS plugin installed) the post is imported as an ordinary page.
 */
class SiteImporter
{
    public const MAX_ENTRIES = 5000;
    public const MAX_BYTES = 536870912;

    /** @var list<string> */
    private array $warnings = [];
    /** @var list<array<string, mixed>> */
    private array $pages = [];
    /** @var list<array<string, mixed>> */
    private array $posts = [];
    /** @var list<array<string, mixed>> */
    private array $media = [];
    /** @var list<string> */
    private array $skipped = [];
    private int $userId = 0;
    private int $templateId = 0;
    private bool $copyAssets = true;
    /** @var array<string, bool> */
    private array $usedSlugs = [];

    /**
     * @param array<string, mixed> $opts type (auto|markdown|html|wordpress), template_id, copy_assets, user_id,
     *        original_name (of an uploaded file, for its extension)
     * @return array<string, mixed>
     */
    public function import(string $path, array $opts = []): array
    {
        $this->userId = (int) ($opts['user_id'] ?? 0);
        $this->templateId = (int) ($opts['template_id'] ?? 0);
        $this->copyAssets = ($opts['copy_assets'] ?? true) !== false;
        $type = (string) ($opts['type'] ?? 'auto');
        $name = (string) ($opts['original_name'] ?? basename($path));
        $ext = strtolower(pathinfo($name, PATHINFO_EXTENSION));

        $tmp = null;
        try {
            if (is_dir($path)) {
                $root = $path;
            } elseif ($ext === 'zip') {
                $tmp = $this->tempDir();
                $this->extract($path, $tmp);
                $root = $tmp;
            } else {
                // A single file goes in a folder of its own so relative links resolve the same way.
                $tmp = $this->tempDir();
                $copyName = preg_replace('/[^A-Za-z0-9._-]+/', '-', $name) ?: 'import.' . ($ext ?: 'md');
                if (!@copy($path, $tmp . '/' . $copyName)) {
                    Response::error('Could not read the uploaded file');
                }
                $root = $tmp;
            }
            if ($type === 'auto') {
                $type = $this->detect($root);
            }
            match ($type) {
                'wordpress' => $this->wordpress($root),
                'html' => $this->htmlFolder($root),
                'markdown' => $this->markdownFolder($root),
                default => Response::error('Unknown import type. Use markdown, html or wordpress.'),
            };
        } finally {
            if ($tmp !== null) {
                self::rmTree($tmp);
            }
        }

        return [
            'type' => $type,
            'pages' => $this->pages,
            'posts' => $this->posts,
            'media' => $this->media,
            'skipped' => $this->skipped,
            'warnings' => $this->warnings,
            'counts' => [
                'pages' => count($this->pages),
                'posts_handed_off' => count(array_filter($this->posts, static fn (array $p): bool => ($p['handled'] ?? false) === true)),
                'posts_as_pages' => count(array_filter($this->posts, static fn (array $p): bool => ($p['handled'] ?? false) !== true)),
                'media' => count($this->media),
                'skipped' => count($this->skipped),
            ],
        ];
    }

    // ---------------------------------------------------------------- detection and files

    private function detect(string $root): string
    {
        $html = 0;
        $md = 0;
        foreach ($this->files($root) as $file) {
            $ext = strtolower(pathinfo($file, PATHINFO_EXTENSION));
            if ($ext === 'xml' && $this->looksLikeWxr($file)) {
                return 'wordpress';
            }
            if ($ext === 'html' || $ext === 'htm') {
                $html++;
            } elseif ($ext === 'md' || $ext === 'markdown') {
                $md++;
            }
        }
        if ($md > 0 && $md >= $html) {
            return 'markdown';
        }
        if ($html > 0) {
            return 'html';
        }
        Response::error('Nothing to import: no .md, .html or WordPress .xml files found');
        return '';
    }

    private function looksLikeWxr(string $file): bool
    {
        $head = (string) @file_get_contents($file, false, null, 0, 4096);
        return str_contains($head, 'xmlns:wp=') || str_contains($head, 'wordpress.org/export');
    }

    /**
     * @return list<string> absolute paths, sorted, without hidden or tooling folders
     */
    private function files(string $root): array
    {
        $out = [];
        $it = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));
        foreach ($it as $info) {
            if (!$info->isFile() || $info->isLink()) {
                continue;
            }
            $rel = $this->relative($root, $info->getPathname());
            foreach (explode('/', $rel) as $part) {
                if ($part !== '' && ($part[0] === '.' || $part === 'node_modules' || $part === '__MACOSX')) {
                    continue 2;
                }
            }
            $out[] = $info->getPathname();
        }
        sort($out);
        return $out;
    }

    private function relative(string $root, string $path): string
    {
        return ltrim(str_replace('\\', '/', substr($path, strlen(rtrim($root, '/\\')))), '/');
    }

    private function tempDir(): string
    {
        $dir = sys_get_temp_dir() . '/sneeze-import-' . bin2hex(random_bytes(8));
        if (!@mkdir($dir, 0700, true)) {
            Response::error('Could not create a temporary folder', 500);
        }
        return $dir;
    }

    private function extract(string $zipPath, string $dest): void
    {
        if (!class_exists('ZipArchive')) {
            Response::error('The PHP zip extension is required to import a .zip');
        }
        $zip = new ZipArchive();
        if ($zip->open($zipPath) !== true) {
            Response::error('Could not open the zip file');
        }
        if ($zip->numFiles > self::MAX_ENTRIES) {
            $zip->close();
            Response::error('The zip has too many files (max ' . self::MAX_ENTRIES . ')');
        }
        $total = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $stat = $zip->statIndex($i);
            if ($stat === false) {
                continue;
            }
            $name = str_replace('\\', '/', (string) $stat['name']);
            if (Plugins::unsafeZipName($name)) {
                $this->warnings[] = 'Skipped unsafe path in zip: ' . $name;
                continue;
            }
            if (str_ends_with($name, '/')) {
                continue;
            }
            $total += (int) $stat['size'];
            if ($total > self::MAX_BYTES) {
                $zip->close();
                Response::error('The zip is too large when unpacked');
            }
            $target = $dest . '/' . $name;
            if (!is_dir(dirname($target))) {
                @mkdir(dirname($target), 0700, true);
            }
            $in = $zip->getStream((string) $stat['name']);
            $out = $in ? @fopen($target, 'wb') : false;
            if ($in && $out) {
                stream_copy_to_stream($in, $out);
            }
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
        }
        $zip->close();
    }

    private static function rmTree(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        ) as $info) {
            $info->isDir() && !$info->isLink() ? @rmdir($info->getPathname()) : @unlink($info->getPathname());
        }
        @rmdir($dir);
    }

    // ---------------------------------------------------------------- Markdown

    private function markdownFolder(string $root): void
    {
        $files = array_values(array_filter($this->files($root), static fn (string $f): bool => in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['md', 'markdown'], true)));
        if ($files === []) {
            Response::error('No Markdown files found');
        }
        // A lone top-level folder (a zipped project folder) is not part of the address.
        $prefix = $this->commonFolder($root, $files);
        foreach ($files as $file) {
            $rel = $this->relative($root, $file);
            $rel = $prefix !== '' && str_starts_with($rel, $prefix) ? substr($rel, strlen($prefix)) : $rel;
            $parsed = MarkdownConverter::frontMatter((string) file_get_contents($file));
            $meta = $parsed['meta'];
            $body = $parsed['body'];

            $slugPath = (string) preg_replace('/\.(md|markdown)$/i', '', $rel);
            $slugPath = (string) preg_replace('#(^|/)(index|readme)$#i', '', $slugPath);
            $slugPath = (string) preg_replace('#(^|/)_posts/\d{4}-\d{2}-\d{2}-#', '$1', $slugPath);
            $title = (string) ($meta['title'] ?? '');
            if ($title === '' && preg_match('/^\s*#\s+(.+?)\s*#*\s*$/m', $body, $h) === 1) {
                $title = trim($h[1]);
                // The title becomes the page title; drop the first heading so it is not shown twice.
                $body = (string) preg_replace('/^\s*#\s+.+?\s*#*\s*$/m', '', $body, 1);
            }
            if ($title === '') {
                $title = ucfirst(str_replace(['-', '_'], ' ', basename($slugPath !== '' ? $slugPath : pathinfo($file, PATHINFO_FILENAME))));
            }
            $slug = (string) ($meta['slug'] ?? '');
            if ($slug === '') {
                $slug = $slugPath;
            }

            $html = MarkdownConverter::toHtml($body);
            $html = $this->localMedia($html, dirname($file), $root);
            $isPost = in_array(strtolower((string) ($meta['type'] ?? $meta['layout'] ?? '')), ['post', 'blog', 'article'], true)
                || preg_match('#(^|/)(_posts|posts|blog)/#i', $rel) === 1;
            $draft = in_array(strtolower((string) ($meta['draft'] ?? '')), ['true', 'yes', '1'], true)
                || strtolower((string) ($meta['published'] ?? '')) === 'false';

            $this->store([
                'title' => $title,
                'slug' => $slug,
                'html' => $html,
                'excerpt' => (string) ($meta['description'] ?? $meta['summary'] ?? $meta['excerpt'] ?? ''),
                'date' => (string) ($meta['date'] ?? ''),
                'status' => $draft ? 'draft' : 'publish',
                'categories' => $this->listMeta($meta['categories'] ?? $meta['category'] ?? []),
                'tags' => $this->listMeta($meta['tags'] ?? []),
                'author' => (string) ($meta['author'] ?? ''),
                'source' => 'markdown',
                'source_path' => $rel,
            ], $isPost);
        }
    }

    /**
     * @return list<string>
     */
    private function listMeta(mixed $v): array
    {
        if (is_array($v)) {
            return array_values(array_map('strval', $v));
        }
        $v = trim((string) $v);
        return $v === '' ? [] : array_values(array_filter(array_map('trim', preg_split('/[,\s]\s*/', $v) ?: [])));
    }

    /**
     * @param list<string> $files
     */
    private function commonFolder(string $root, array $files): string
    {
        $first = null;
        foreach ($files as $file) {
            $parts = explode('/', $this->relative($root, $file));
            if (count($parts) < 2) {
                return '';
            }
            if ($first === null) {
                $first = $parts[0];
            } elseif ($first !== $parts[0]) {
                return '';
            }
        }
        return $first !== null ? $first . '/' : '';
    }

    // ---------------------------------------------------------------- HTML folder

    private function htmlFolder(string $root): void
    {
        $files = array_values(array_filter($this->files($root), static fn (string $f): bool => in_array(strtolower(pathinfo($f, PATHINFO_EXTENSION)), ['html', 'htm'], true)));
        if ($files === []) {
            Response::error('No HTML files found');
        }
        $prefix = $this->commonFolder($root, $files);
        $importer = new HtmlImporter();
        /** @var array<string, int> $templates chrome hash => template id */
        $templates = [];
        foreach ($files as $file) {
            $rel = $this->relative($root, $file);
            $rel = $prefix !== '' && str_starts_with($rel, $prefix) ? substr($rel, strlen($prefix)) : $rel;
            $html = (string) file_get_contents($file);
            if (trim($html) === '') {
                $this->skipped[] = $rel . ' (empty)';
                continue;
            }
            $slugPath = (string) preg_replace('/\.html?$/i', '', $rel);
            $slugPath = (string) preg_replace('#(^|/)index$#i', '', $slugPath);
            $parsed = $importer->parse($html, $file);
            $hash = $parsed['is_document'] ? md5($parsed['template_html'] . "\0" . $parsed['css'] . "\0" . $parsed['js']) : '';
            $slug = $this->uniqueSlug($slugPath);
            $opts = [
                'name' => $parsed['title'] !== 'Imported' ? $parsed['title'] : ucfirst(basename($slugPath !== '' ? $slugPath : 'home')),
                'slug' => $slug,
                'source_path' => $file,
                'copy_assets' => $this->copyAssets,
                'user_id' => $this->userId,
                'create_template' => $hash !== '' && !isset($templates[$hash]),
                'template_id' => $hash !== '' && isset($templates[$hash]) ? $templates[$hash] : $this->templateId,
            ];
            $result = $importer->import($html, $opts);
            if ($hash !== '' && !isset($templates[$hash]) && isset($result['template']['id'])) {
                $templates[$hash] = (int) $result['template']['id'];
            }
            $this->usedSlugs[(string) ($result['page']['slug'] ?? $slug)] = true;
            foreach ($result['media'] as $item) {
                $this->media[] = ['id' => $item['id'] ?? null, 'path' => $item['path'] ?? ''];
            }
            if (!empty($result['page'])) {
                $this->pages[] = [
                    'id' => (int) $result['page']['id'],
                    'title' => (string) $result['page']['title'],
                    'slug' => (string) $result['page']['slug'],
                    'source' => $rel,
                ];
            }
        }
        if ($templates !== []) {
            $this->warnings[] = count($templates) . ' template(s) created from the HTML chrome. Pages that share the same header and footer share a template.';
        }
    }

    // ---------------------------------------------------------------- WordPress

    private function wordpress(string $root): void
    {
        $xmlFiles = array_values(array_filter($this->files($root), fn (string $f): bool => strtolower(pathinfo($f, PATHINFO_EXTENSION)) === 'xml' && $this->looksLikeWxr($f)));
        if ($xmlFiles === []) {
            Response::error('No WordPress export (.xml) found');
        }
        foreach ($xmlFiles as $xmlFile) {
            $this->wxr($xmlFile, $root);
        }
    }

    private function wxr(string $xmlFile, string $root): void
    {
        $prev = libxml_use_internal_errors(true);
        $xml = simplexml_load_file($xmlFile, 'SimpleXMLElement', LIBXML_NONET | LIBXML_COMPACT | LIBXML_PARSEHUGE);
        libxml_clear_errors();
        libxml_use_internal_errors($prev);
        if ($xml === false || !isset($xml->channel)) {
            Response::error('That file is not a valid WordPress export');
        }
        $channel = $xml->channel;
        $ns = $channel->getNamespaces(true);
        $wpNs = $ns['wp'] ?? 'http://wordpress.org/export/1.2/';
        $contentNs = $ns['content'] ?? 'http://purl.org/rss/1.0/modules/content/';
        $excerptNs = $ns['excerpt'] ?? 'http://wordpress.org/export/1.2/excerpt/';
        $dcNs = $ns['dc'] ?? 'http://purl.org/dc/elements/1.1/';

        $items = [];
        foreach ($channel->item as $item) {
            $wp = $item->children($wpNs);
            $type = (string) $wp->post_type;
            $id = (int) $wp->post_id;
            $categories = [];
            $tags = [];
            foreach ($item->category as $cat) {
                $domain = (string) $cat['domain'];
                if ($domain === 'category') {
                    $categories[] = (string) $cat;
                } elseif ($domain === 'post_tag') {
                    $tags[] = (string) $cat;
                }
            }
            $items[$id] = [
                'id' => $id,
                'type' => $type,
                'title' => trim((string) $item->title),
                'slug' => (string) $wp->post_name,
                'parent' => (int) $wp->post_parent,
                'status' => (string) $wp->status,
                'date' => (string) $wp->post_date_gmt !== '' && (string) $wp->post_date_gmt !== '0000-00-00 00:00:00' ? (string) $wp->post_date_gmt : (string) $wp->post_date,
                'content' => (string) $item->children($contentNs)->encoded,
                'excerpt' => (string) $item->children($excerptNs)->encoded,
                'author' => (string) $item->children($dcNs)->creator,
                'categories' => $categories,
                'tags' => $tags,
                'link' => (string) $item->link,
                'attachment_url' => (string) $wp->attachment_url,
            ];
        }

        $fileIndex = $this->uploadIndex($root);
        $siteLink = rtrim((string) ($channel->children($wpNs)->base_site_url ?? ''), '/');
        $imported = 0;
        $ignored = [];
        $shortcodes = 0;

        foreach ($items as $id => $it) {
            if (!in_array($it['type'], ['page', 'post'], true)) {
                if ($it['type'] !== '' && $it['type'] !== 'attachment') {
                    $ignored[$it['type']] = ($ignored[$it['type']] ?? 0) + 1;
                }
                continue;
            }
            if (!in_array($it['status'], ['publish', 'draft', 'pending', 'future', 'private'], true)) {
                $this->skipped[] = ($it['title'] ?: '#' . $id) . ' (' . ($it['status'] ?: 'no status') . ')';
                continue;
            }
            $html = $this->wpContent($it['content'], $shortcodes);
            $html = $this->mapUploads($html, $fileIndex);
            $excerpt = trim(strip_tags($this->wpContent($it['excerpt'], $shortcodes)));

            $slug = $it['slug'];
            if ($it['type'] === 'page') {
                $parts = [$slug !== '' ? $slug : $it['title']];
                $parent = $it['parent'];
                for ($depth = 0; $parent > 0 && isset($items[$parent]) && $depth < 8; $depth++) {
                    array_unshift($parts, $items[$parent]['slug'] !== '' ? $items[$parent]['slug'] : $items[$parent]['title']);
                    $parent = $items[$parent]['parent'];
                }
                $slug = implode('/', $parts);
            }
            $this->store([
                'title' => $it['title'] !== '' ? $it['title'] : 'Untitled',
                'slug' => $slug,
                'html' => $html,
                'excerpt' => $excerpt,
                'date' => $it['date'],
                'status' => $it['status'],
                'categories' => $it['categories'],
                'tags' => $it['tags'],
                'author' => $it['author'],
                'source' => 'wordpress',
                'source_url' => $it['link'],
                'source_id' => $id,
            ], $it['type'] === 'post');
            $imported++;
        }

        if ($shortcodes > 0) {
            $this->warnings[] = $shortcodes . ' WordPress shortcode(s) were removed (their output needs WordPress).';
        }
        foreach ($ignored as $type => $count) {
            $this->warnings[] = $count . ' "' . $type . '" item(s) not imported (menus, custom post types and widgets are not part of this import).';
        }
        $remote = 0;
        foreach ($this->pages as $p) {
            $remote += (int) ($p['remote_images'] ?? 0);
        }
        if ($remote > 0) {
            $this->warnings[] = $remote . ' image(s) still point at the old site. Include wp-content/uploads in the zip next to the export to copy them into the library.';
        }
        if ($imported === 0) {
            $this->warnings[] = 'The export held no pages or posts' . ($siteLink !== '' ? ' for ' . $siteLink : '') . '.';
        }
    }

    /**
     * Files under an "uploads" folder in the archive, keyed by their path after "uploads/".
     *
     * @return array<string, string>
     */
    private function uploadIndex(string $root): array
    {
        $index = [];
        foreach ($this->files($root) as $file) {
            $rel = $this->relative($root, $file);
            if (preg_match('#(?:^|/)uploads/(.+)$#', $rel, $m) === 1) {
                $index[$m[1]] = $file;
            }
        }
        return $index;
    }

    /**
     * @param array<string, string> $index
     */
    private function mapUploads(string $html, array $index): string
    {
        if ($index === [] || !$this->copyAssets) {
            return $html;
        }
        return (string) preg_replace_callback(
            '#(?<=["\'(])(?:https?:)?//[^"\'\s)]+?/wp-content/uploads/([^"\'\s)?]+)#i',
            function (array $m) use ($index): string {
                $rel = urldecode($m[1]);
                $file = $index[$rel] ?? null;
                if ($file === null) {
                    // A resized copy ("name-300x200.jpg") falls back to the original when only that was exported.
                    $orig = (string) preg_replace('/-\d+x\d+(\.[A-Za-z0-9]+)$/', '$1', $rel);
                    $file = $index[$orig] ?? null;
                }
                if ($file === null) {
                    return $m[0];
                }
                return $this->ingest($file) ?? $m[0];
            },
            $html
        );
    }

    private function wpContent(string $content, int &$shortcodes): string
    {
        $content = str_replace(["\r\n", "\r"], "\n", $content);
        $content = (string) preg_replace('/<!--\s*\/?wp:[^>]*?-->\n?/', '', $content);
        $content = (string) preg_replace('/<!--\s*more\s*-->/', '', $content);
        // Captions keep their content; every other shortcode goes.
        $content = (string) preg_replace('/\[\/?caption[^\]]*\]/', '', $content);
        $content = (string) preg_replace('/\[\/?[a-zA-Z_][\w-]*(?:\s[^\]]*)?\]/', '', $content, -1, $count);
        $shortcodes += $count;
        $content = trim($content);
        if ($content === '') {
            return '';
        }
        // Classic editor content is plain text with blank lines between paragraphs.
        $block = '(?:p|div|h[1-6]|ul|ol|li|table|thead|tbody|tr|blockquote|pre|figure|section|article|aside|hr|details|iframe|video|audio|form)';
        $chunks = preg_split('/\n{2,}/', $content) ?: [];
        $out = [];
        foreach ($chunks as $chunk) {
            $chunk = trim($chunk);
            if ($chunk === '') {
                continue;
            }
            if (preg_match('/^<\/?' . $block . '[\s>\/]/i', $chunk) === 1) {
                $out[] = $chunk;
            } else {
                $out[] = '<p>' . nl2br($chunk, false) . '</p>';
            }
        }
        return implode("\n", $out);
    }

    // ---------------------------------------------------------------- storing

    /**
     * @param array<string, mixed> $doc title, slug, html, excerpt, date, status, categories, tags, author, source, ...
     */
    private function store(array $doc, bool $isPost): void
    {
        $doc['html'] = $this->clean((string) $doc['html']);
        $doc['remote_images'] = preg_match_all('#<img[^>]+src="https?://#i', (string) $doc['html']);

        if ($isPost) {
            $handled = PluginHooks::filter('import.post', null, [
                'title' => $doc['title'],
                'slug' => PageRepository::slug((string) $doc['slug'], (string) $doc['title']),
                'html' => $doc['html'],
                'excerpt' => $doc['excerpt'],
                'date' => $doc['date'],
                'status' => $doc['status'],
                'categories' => $doc['categories'],
                'tags' => $doc['tags'],
                'author' => $doc['author'],
                'source' => $doc['source'],
                'source_url' => $doc['source_url'] ?? '',
                'user_id' => $this->userId,
            ]);
            if (is_array($handled)) {
                $this->posts[] = [
                    'title' => $doc['title'],
                    'slug' => (string) ($handled['slug'] ?? $doc['slug']),
                    'id' => $handled['id'] ?? null,
                    'handled' => true,
                ];
                return;
            }
        }

        $slug = $this->uniqueSlug((string) $doc['slug'] !== '' ? (string) $doc['slug'] : (string) $doc['title']);
        $page = PageRepository::create([
            'title' => $doc['title'],
            'slug' => $slug,
            'template_id' => $this->templateId,
            'seo_title' => $doc['title'],
            'seo_description' => mb_substr((string) $doc['excerpt'], 0, 300),
        ]);
        $this->usedSlugs[(string) $page['slug']] = true;
        $typeStmt = Database::pdo()->query("SELECT id FROM block_types WHERE slug = 'richtext' LIMIT 1");
        $type = $typeStmt ? $typeStmt->fetch() : false;
        if ($type && $doc['html'] !== '') {
            PageRepository::saveTree((int) $page['id'], [[
                'block_type_id' => (int) $type['id'],
                'slot' => 'content',
                'data' => ['body' => $doc['html']],
                'children' => [],
            ]]);
        }
        $row = [
            'id' => (int) $page['id'],
            'title' => (string) $page['title'],
            'slug' => (string) $page['slug'],
            'source' => (string) ($doc['source_path'] ?? $doc['source_url'] ?? ''),
            'remote_images' => $doc['remote_images'],
        ];
        if ($isPost) {
            $this->posts[] = $row + ['handled' => false];
        } else {
            $this->pages[] = $row;
        }
    }

    private function clean(string $html): string
    {
        return $html === '' ? '' : (new Sanitizer('embed'))->clean($html);
    }

    private function uniqueSlug(string $wanted): string
    {
        $base = PageRepository::slug($wanted);
        if ($base === '' || $base === 'index') {
            $base = 'imported';
        }
        foreach (array_keys(PageRepository::reservedPrefixes()) as $prefix) {
            if (str_starts_with($base, strtolower($prefix))) {
                $base = str_replace('/', '-', $base);
                break;
            }
        }
        $try = $base;
        $n = 2;
        $stmt = Database::pdo()->prepare('SELECT 1 FROM pages WHERE slug = ?');
        while (true) {
            $stmt->execute([$try]);
            if (!$stmt->fetch() && !isset($this->usedSlugs[$try])) {
                return $try;
            }
            $try = $base . '-' . $n++;
        }
    }

    // ---------------------------------------------------------------- media

    /**
     * Copy local images referenced from Markdown into the library and rewrite their URLs.
     */
    private function localMedia(string $html, string $dir, string $root): string
    {
        if (!$this->copyAssets) {
            return $html;
        }
        return (string) preg_replace_callback(
            '/(<img\b[^>]*?\bsrc=")([^"]+)(")/i',
            function (array $m) use ($dir, $root): string {
                $src = html_entity_decode($m[2]);
                if (preg_match('#^([a-z][a-z0-9+.-]*:|//|data:|/?$)#i', $src) === 1) {
                    return $m[0];
                }
                $src = urldecode((string) preg_replace('/[?#].*$/', '', $src));
                $base = str_starts_with($src, '/') ? $root : $dir;
                $abs = realpath($base . '/' . ltrim($src, '/'));
                $rootReal = realpath($root);
                if ($abs === false || $rootReal === false || !str_starts_with($abs, $rootReal . DIRECTORY_SEPARATOR) || !is_file($abs)) {
                    $this->warnings[] = 'Image not found: ' . $m[2];
                    return $m[0];
                }
                $path = $this->ingest($abs);
                return $path === null ? $m[0] : $m[1] . htmlspecialchars($path, ENT_QUOTES) . $m[3];
            },
            $html
        );
    }

    /** @var array<string, string> */
    private array $ingested = [];

    private function ingest(string $abs): ?string
    {
        if (isset($this->ingested[$abs])) {
            return $this->ingested[$abs];
        }
        $item = (new MediaStore())->ingest($abs, basename($abs), $this->userId, false);
        if ($item === null) {
            $this->warnings[] = 'Could not import media file ' . basename($abs);
            return null;
        }
        $this->media[] = ['id' => $item['id'] ?? null, 'path' => $item['path']];
        return $this->ingested[$abs] = (string) $item['path'];
    }
}
