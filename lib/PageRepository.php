<?php

declare(strict_types=1);

class PageRepository
{
    public static function all(): array
    {
        return self::queryPages("WHERE p.kind = 'page'");
    }

    /** Pages that are not archived. Navigation, sitemap, and publish-all use this list. */
    public static function active(): array
    {
        return self::$activeMemo ?? self::queryPages("WHERE p.kind = 'page' AND p.archived_at IS NULL");
    }

    /**
     * Pages a plugin kind has not hidden from a surface (see PageKinds::SURFACES), for the studio's lists.
     * all() and active() stay complete: publishing, the sitemap and search include every page.
     *
     * @return list<array<string, mixed>>
     */
    public static function listed(string $surface, bool $activeOnly = false): array
    {
        $pages = $activeOnly ? self::active() : self::all();
        return array_values(array_filter($pages, static fn (array $p): bool => PageKinds::listed((string) $p['page_kind'], $surface)));
    }

    /**
     * Pages of one plugin kind.
     *
     * @param array{status?: string, lang?: string, limit?: int, offset?: int} $filter
     * @return list<array<string, mixed>>
     */
    public static function ofKind(string $kind, array $filter = []): array
    {
        $kind = PageKinds::clean($kind);
        if ($kind === '') {
            return [];
        }
        $where = "WHERE p.kind = 'page' AND p.plugin_kind = " . Database::pdo()->quote($kind);
        if (isset($filter['status']) && in_array($filter['status'], ['draft', 'published'], true)) {
            $where .= ' AND p.status = ' . Database::pdo()->quote($filter['status']);
        }
        if (isset($filter['lang'])) {
            $where .= ' AND p.lang = ' . Database::pdo()->quote((string) $filter['lang']);
        }
        $pages = self::queryPages($where);
        $offset = max(0, (int) ($filter['offset'] ?? 0));
        $limit = isset($filter['limit']) ? max(1, (int) $filter['limit']) : null;
        return $offset > 0 || $limit !== null ? array_slice($pages, $offset, $limit) : $pages;
    }

    /** The page list held for the length of one compile, so menus and site context share one query. */
    private static ?array $activeMemo = null;
    private static int $memoDepth = 0;

    /**
     * Run $run with active() answered from one query. Nested calls share the first snapshot.
     * Nothing a compile does writes pages, so the list cannot go stale inside it.
     *
     * @template T
     * @param callable(): T $run
     * @return T
     */
    public static function withActiveMemo(callable $run): mixed
    {
        if (self::$memoDepth === 0) {
            self::$activeMemo = self::queryPages("WHERE p.kind = 'page' AND p.archived_at IS NULL");
        }
        self::$memoDepth++;
        try {
            return $run();
        } finally {
            self::$memoDepth--;
            if (self::$memoDepth === 0) {
                self::$activeMemo = null;
            }
        }
    }

    private static function queryPages(string $where): array
    {
        $rows = Database::pdo()->query(
            'SELECT p.*, t.name AS template_name, t.slug AS template_slug
             FROM pages p
             LEFT JOIN templates t ON t.id = p.template_id
             ' . $where . '
             ORDER BY CASE p.slug WHEN \'index\' THEN 0 ELSE 1 END, p.title'
        )->fetchAll();
        return array_map([self::class, 'formatPage'], $rows);
    }

    public static function get(int $id, bool $withTree = true): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT p.*, t.name AS template_name, t.slug AS template_slug
             FROM pages p
             LEFT JOIN templates t ON t.id = p.template_id
             WHERE p.id = ?'
        );
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Page not found', 404);
        }
        $page = self::formatPage($row);
        if ($withTree) {
            $page['meta'] = PageMeta::forPage($id);
            $page['blocks'] = self::tree($id);
        }
        return $page;
    }

    public static function formatPage(array $row): array
    {
        $row['id'] = (int) $row['id'];
        $row['kind'] = ($row['kind'] ?? 'page') === 'global' ? 'global' : 'page';
        $row['page_kind'] = (string) ($row['plugin_kind'] ?? '');
        unset($row['plugin_kind']);
        $row['slug_locked'] = !empty($row['slug_locked']);
        $row['template_id'] = $row['template_id'] !== null ? (int) $row['template_id'] : null;
        $row['header_mode'] = self::normalizeMode($row['header_mode'] ?? 'inherit');
        $row['footer_mode'] = self::normalizeMode($row['footer_mode'] ?? 'inherit');
        $row['header_html'] = (string) ($row['header_html'] ?? '');
        $row['footer_html'] = (string) ($row['footer_html'] ?? '');
        $row['disabled_stylesheet_ids'] = self::idList($row['disabled_stylesheet_ids'] ?? '[]');
        $row['disabled_script_ids'] = self::idList($row['disabled_script_ids'] ?? '[]');
        $row['og_title'] = (string) ($row['og_title'] ?? '');
        $row['og_image'] = (string) ($row['og_image'] ?? '');
        $row['og_image_alt'] = (string) ($row['og_image_alt'] ?? '');
        $row['canonical_url'] = (string) ($row['canonical_url'] ?? '');
        $row['schema_json'] = (string) ($row['schema_json'] ?? '');
        $row['noindex'] = !empty($row['noindex']);
        foreach (['publish_at', 'unpublish_at'] as $key) {
            $row[$key] = ($row[$key] ?? '') === '' ? null : (string) $row[$key];
        }
        $row['folder'] = (string) ($row['folder'] ?? '');
        $row['lang'] = (string) ($row['lang'] ?? '');
        $row['translation_group'] = !empty($row['translation_group']) ? (int) $row['translation_group'] : null;
        $publishedSlug = $row['published_slug'] ?? null;
        $row['published_slug'] = ($publishedSlug === null || $publishedSlug === '') ? null : (string) $publishedSlug;
        $archived = $row['archived_at'] ?? null;
        $row['archived_at'] = ($archived === null || $archived === '') ? null : (string) $archived;
        return $row;
    }

    /** A folder name: one level, trimmed, no control characters or slashes, 60 characters at most. */
    public static function normalizeFolder(mixed $value): string
    {
        $name = preg_replace('/[\x00-\x1f\x7f\/\\\\]+/u', ' ', trim((string) $value)) ?? '';
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        return mb_substr($name, 0, 60);
    }

    /** Put pages in a folder ('' removes them from any). Returns how many pages exist among the ids. */
    public static function setFolder(array $ids, string $folder): int
    {
        $folder = self::normalizeFolder($folder);
        $stmt = Database::pdo()->prepare("UPDATE pages SET folder = ? WHERE id = ? AND kind = 'page'");
        $n = 0;
        foreach ($ids as $id) {
            $stmt->execute([$folder, (int) $id]);
            $n += $stmt->rowCount();
        }
        return $n;
    }

    /** Pages for the dashboard: latest edits first. */
    public static function recent(int $limit = 8): array
    {
        $rows = Database::pdo()->query(
            "SELECT p.*, t.name AS template_name, t.slug AS template_slug
             FROM pages p LEFT JOIN templates t ON t.id = p.template_id
             WHERE p.kind = 'page' AND p.archived_at IS NULL
             ORDER BY p.updated_at DESC, p.id DESC LIMIT 200"
        )->fetchAll();
        $pages = array_filter(
            array_map([self::class, 'formatPage'], $rows),
            static fn (array $p): bool => PageKinds::listed($p['page_kind'], 'dashboard')
        );
        return array_slice(array_values($pages), 0, max(1, $limit));
    }

    public static function flag(mixed $value): bool
    {
        if (is_string($value)) {
            return in_array(strtolower(trim($value)), ['1', 'true', 'yes', 'on'], true);
        }
        return (bool) $value;
    }

    /**
     * The canonical URL to output: absolute http(s) or root-relative, no whitespace. Anything else
     * (including a half-typed value) yields an empty string so no tag is written.
     */
    public static function canonicalUrl(mixed $value): string
    {
        $url = trim((string) $value);
        if ($url === '' || preg_match('/\s/', $url) === 1) {
            return '';
        }
        $absolute = preg_match('#^https?://[^/?\#]+#i', $url) === 1;
        $rooted = str_starts_with($url, '/') && !str_starts_with($url, '//');
        return ($absolute || $rooted) ? $url : '';
    }

    public static function normalizeMode(mixed $mode): string
    {
        $mode = (string) $mode;
        return in_array($mode, ['inherit', 'custom', 'none'], true) ? $mode : 'inherit';
    }

    /**
     * @return list<int>
     */
    /** Alt text for the share image: one line, at most 420 characters (what Facebook reads). */
    private static function altText(mixed $value): string
    {
        return mb_substr(trim((string) preg_replace('/\s+/', ' ', is_scalar($value) ? (string) $value : '')), 0, 420);
    }

    /** A page's own structured data (JSON-LD): empty, or JSON that StructuredData accepts. Rejects anything else. */
    private static function schemaJson(mixed $value): string
    {
        $text = is_scalar($value) ? trim((string) $value) : '';
        $check = StructuredData::parseCustom($text);
        if ($check['error'] !== '') {
            Response::error($check['error'], 422);
        }
        return $text;
    }

    public static function idList(mixed $value): array
    {
        if (is_array($value)) {
            $raw = $value;
        } else {
            $decoded = json_decode((string) $value, true);
            $raw = is_array($decoded) ? $decoded : [];
        }
        $ids = [];
        foreach ($raw as $item) {
            $id = (int) $item;
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        return array_values(array_unique($ids));
    }

    public static function create(array $body): array
    {
        $title = trim((string) ($body['title'] ?? ''));
        $slug = self::slug((string) ($body['slug'] ?? $title), $title);
        if ($title === '' || $slug === '') {
            Response::error('title required');
        }
        $lang = self::requestedLang($body, '');
        if ($lang !== '') {
            $slug = Languages::slugFor($slug, $lang);
        }
        self::assertSlugAllowed($slug);
        $kind = self::requestedKind($body, '');
        $templateId = (int) ($body['template_id'] ?? 0);
        if ($templateId < 1 && $kind !== '' && ($kindTemplate = PageKinds::get($kind)['template_id'] ?? null) !== null) {
            $templateId = (int) $kindTemplate;
        }
        if ($templateId < 1) {
            $first = Database::pdo()->query('SELECT id FROM templates ORDER BY id LIMIT 1')->fetch();
            $templateId = $first ? (int) $first['id'] : 0;
            if ($templateId < 1) {
                Response::error('Create a template first');
            }
        } else {
            self::assertTemplate($templateId);
        }

        try {
            Database::pdo()->prepare(
                'INSERT INTO pages (title, slug, template_id, seo_title, seo_description, custom_css, custom_js,
                    header_mode, footer_mode, header_html, footer_html, disabled_stylesheet_ids, disabled_script_ids,
                    og_title, og_image, og_image_alt, canonical_url, noindex, schema_json)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)'
            )->execute([
                $title,
                $slug,
                $templateId,
                trim((string) ($body['seo_title'] ?? $title)),
                (string) ($body['seo_description'] ?? ''),
                (string) ($body['custom_css'] ?? ''),
                (string) ($body['custom_js'] ?? ''),
                self::normalizeMode($body['header_mode'] ?? 'inherit'),
                self::normalizeMode($body['footer_mode'] ?? 'inherit'),
                (string) ($body['header_html'] ?? ''),
                (string) ($body['footer_html'] ?? ''),
                Json::encode(self::idList($body['disabled_stylesheet_ids'] ?? [])),
                Json::encode(self::idList($body['disabled_script_ids'] ?? [])),
                trim((string) ($body['og_title'] ?? '')),
                trim((string) ($body['og_image'] ?? '')),
                self::altText($body['og_image_alt'] ?? ''),
                trim((string) ($body['canonical_url'] ?? '')),
                self::flag($body['noindex'] ?? false) ? 1 : 0,
                self::schemaJson($body['schema_json'] ?? ''),
            ]);
        } catch (PDOException $e) {
            Response::error('Page slug already exists', 409);
        }

        $newId = (int) Database::pdo()->lastInsertId();
        self::applyLanguage($newId, $body, $lang);
        if ($kind !== '') {
            Database::pdo()->prepare('UPDATE pages SET plugin_kind = ? WHERE id = ?')->execute([$kind, $newId]);
        }
        self::applySlugLock($newId, $body, $kind);
        if (isset($body['blocks']) && is_array($body['blocks'])) {
            self::saveTree($newId, $body['blocks']);
        }
        if (isset($body['body_html']) && is_string($body['body_html'])) {
            self::setBodyHtml($newId, $body['body_html']);
        }

        $page = self::get($newId);
        self::notifySaved($page, true);
        return $page;
    }

    /**
     * The language a request asks for, or $current when it does not mention one. Unknown codes
     * are refused; the default language is stored as given so it keeps working if the default moves.
     */
    private static function requestedLang(array $body, string $current): string
    {
        if (!array_key_exists('lang', $body)) {
            return $current;
        }
        $lang = Languages::cleanCode($body['lang']);
        if ($lang !== '' && !in_array($lang, Languages::codes(), true)) {
            Response::error('Unknown language "' . $lang . '"');
        }
        return $lang;
    }

    /** Store a page's language and translation link from a create or update request. */
    private static function applyLanguage(int $id, array $body, string $lang): void
    {
        Database::pdo()->prepare('UPDATE pages SET lang = ? WHERE id = ?')->execute([$lang, $id]);
        if (array_key_exists('translation_of', $body)) {
            $other = (int) $body['translation_of'];
            if ($other > 0) {
                Languages::link($id, $other);
            } else {
                Languages::unlink($id);
            }
        }
    }

    /** @var array<string, string> reserved slug prefix => plugin id */
    private static array $reservedPrefixes = [];

    /** Plugin whose PluginApi call is creating or updating a page right now. */
    public static ?string $actingPlugin = null;

    public static function reservePrefix(string $pluginId, string $prefix): void
    {
        $prefix = strtolower(trim($prefix));
        if (!preg_match('#^[a-z0-9][a-z0-9_-]*(/[a-z0-9_-]+)*/$#', $prefix)) {
            throw new PluginException('Slug prefix must look like "blog/"');
        }
        $owner = self::$reservedPrefixes[$prefix] ?? null;
        if ($owner !== null && $owner !== $pluginId) {
            throw new PluginException('Slug prefix ' . $prefix . ' is reserved by plugin ' . $owner);
        }
        self::$reservedPrefixes[$prefix] = $pluginId;
    }

    public static function forgetPrefixes(?string $pluginId = null): void
    {
        self::$reservedPrefixes = $pluginId === null
            ? []
            : array_filter(self::$reservedPrefixes, static fn (string $owner): bool => $owner !== $pluginId);
    }

    /** @return array<string, string> */
    public static function reservedPrefixes(): array
    {
        return self::$reservedPrefixes;
    }

    /**
     * The plugin kind a request asks for, or $current when it asks for nothing. Only the plugin that owns a kind
     * (the one whose API call is running) may set it on a page, move a page to it or clear it with "page". The
     * studio sends kind "page" back on every save of an ordinary page, so that value is ignored when it does not
     * come from the owner. A different plugin kind from anyone else is a 409.
     *
     * @param array<string, mixed> $body
     */
    private static function requestedKind(array $body, string $current): string
    {
        if (!array_key_exists('kind', $body)) {
            return $current;
        }
        $wanted = PageKinds::clean($body['kind']);
        $clearing = $wanted === '' && $body['kind'] === 'page';
        if ($wanted === '' && !$clearing) {
            return $current;
        }
        if ($wanted === $current) {
            return $current;
        }
        $owner = PageKinds::ownerOf($wanted !== '' ? $wanted : $current);
        $mayChange = self::$actingPlugin !== null && self::$actingPlugin === $owner;
        if (!$mayChange) {
            if ($clearing) {
                return $current;
            }
            Response::error('Only the ' . ($owner ?: 'owning') . ' plugin can change a page kind', 409);
        }
        if ($wanted !== '' && PageKinds::get($wanted) === null) {
            throw new PluginException('Page kind ' . $wanted . ' is not declared. Call pageKind() in boot()');
        }
        return $wanted;
    }

    /** slug_locked can be set and cleared by the plugin that owns the page's kind; the studio's value is ignored. */
    private static function applySlugLock(int $id, array $body, string $kind): void
    {
        if (!array_key_exists('slug_locked', $body) || $kind === '' || self::$actingPlugin !== PageKinds::ownerOf($kind)) {
            return;
        }
        Database::pdo()->prepare('UPDATE pages SET slug_locked = ? WHERE id = ?')
            ->execute([self::flag($body['slug_locked']) ? 1 : 0, $id]);
    }

    /**
     * A page of a plugin kind keeps its address: the studio cannot rename a locked page or move one out of its
     * kind's prefix (a language folder such as "nb/" in front is allowed). The owning plugin passes.
     *
     * @param array<string, mixed> $page
     */
    private static function assertKindAddress(array $page, string $kind, string $slug): void
    {
        if ($kind === '' || $slug === $page['slug'] || self::$actingPlugin === PageKinds::ownerOf($kind)) {
            return;
        }
        if ($page['slug_locked']) {
            Response::error('The address of this page is fixed by the ' . PageKinds::ownerOf($kind) . ' plugin', 409);
        }
        $prefix = (string) (PageKinds::get($kind)['prefix'] ?? '');
        if ($prefix !== '' && !PageKinds::inPrefix($slug, $prefix)) {
            Response::error('Pages of this kind keep addresses that start with ' . $prefix, 409);
        }
    }

    private static function assertSlugAllowed(string $slug, ?string $current = null, string $kind = ''): void
    {
        if ($slug === $current) {
            return;
        }
        foreach (self::$reservedPrefixes as $prefix => $owner) {
            // A page that already belongs to the prefix owner's kind may be renamed inside the prefix (assertKindAddress decides).
            if ($kind !== '' && PageKinds::ownerOf($kind) === $owner) {
                continue;
            }
            // The folder itself ("posts") is an ordinary address; only addresses inside it are reserved.
            if ($owner !== self::$actingPlugin && str_starts_with(strtolower($slug), $prefix)) {
                Response::error('The address ' . $prefix . ' is reserved by the ' . $owner . ' plugin', 409);
            }
        }
    }

    public static function update(int $id, array $body): array
    {
        $page = self::get($id, false);
        $before = $page;
        // Keep the draft as it is now before this save replaces it.
        PageHistory::autoCheckpoint($id);
        $title = trim((string) ($body['title'] ?? $page['title']));
        if ($title === '') {
            Response::error('title required');
        }
        $slug = isset($body['slug']) ? self::slug((string) $body['slug'], $title) : $page['slug'];
        if ($slug === '') {
            Response::error('Slug must contain letters or numbers');
        }
        if ($page['slug'] === 'index' && $slug !== 'index') {
            Response::error('The home page keeps the slug index');
        }
        $lang = self::requestedLang($body, (string) $page['lang']);
        if ($lang !== '' && ($lang !== $page['lang'] || isset($body['slug']))) {
            $slug = Languages::slugFor($slug, $lang);
        }
        $kind = self::requestedKind($body, (string) $page['page_kind']);
        self::assertSlugAllowed($slug, (string) $page['slug'], $kind);
        self::assertKindAddress($page, $kind, $slug);
        $templateId = (int) ($body['template_id'] ?? $page['template_id']);
        if ($templateId !== (int) $page['template_id']) {
            self::assertTemplate($templateId);
        }
        $seoTitle = array_key_exists('seo_title', $body) ? trim((string) $body['seo_title']) : ($page['seo_title'] ?: $title);
        if ($seoTitle === '') {
            $seoTitle = $title;
        }
        $headerMode = array_key_exists('header_mode', $body)
            ? self::normalizeMode($body['header_mode'])
            : $page['header_mode'];
        $footerMode = array_key_exists('footer_mode', $body)
            ? self::normalizeMode($body['footer_mode'])
            : $page['footer_mode'];
        $headerHtml = array_key_exists('header_html', $body)
            ? (string) $body['header_html']
            : $page['header_html'];
        $footerHtml = array_key_exists('footer_html', $body)
            ? (string) $body['footer_html']
            : $page['footer_html'];
        $disabledSheets = array_key_exists('disabled_stylesheet_ids', $body)
            ? self::idList($body['disabled_stylesheet_ids'])
            : $page['disabled_stylesheet_ids'];
        $disabledScripts = array_key_exists('disabled_script_ids', $body)
            ? self::idList($body['disabled_script_ids'])
            : $page['disabled_script_ids'];
        $ogTitle = array_key_exists('og_title', $body) ? trim((string) $body['og_title']) : $page['og_title'];
        $ogImage = array_key_exists('og_image', $body) ? trim((string) $body['og_image']) : $page['og_image'];
        $ogImageAlt = array_key_exists('og_image_alt', $body) ? self::altText($body['og_image_alt']) : $page['og_image_alt'];
        $canonical = array_key_exists('canonical_url', $body)
            ? trim((string) $body['canonical_url'])
            : $page['canonical_url'];
        $noindex = array_key_exists('noindex', $body) ? self::flag($body['noindex']) : $page['noindex'];
        $schemaJson = array_key_exists('schema_json', $body) ? self::schemaJson($body['schema_json']) : $page['schema_json'];
        $folder = array_key_exists('folder', $body) ? self::normalizeFolder($body['folder']) : $page['folder'];

        $publishAt = array_key_exists('publish_at', $body) ? Scheduler::normalize($body['publish_at']) : $page['publish_at'];
        $unpublishAt = array_key_exists('unpublish_at', $body) ? Scheduler::normalize($body['unpublish_at']) : $page['unpublish_at'];
        if ($publishAt !== null && $unpublishAt !== null && $unpublishAt <= $publishAt) {
            Response::error('Unpublish time must be after the publish time', 422);
        }

        try {
            Database::pdo()->prepare(
                'UPDATE pages SET title = ?, slug = ?, template_id = ?, seo_title = ?, seo_description = ?,
                    custom_css = ?, custom_js = ?, header_mode = ?, footer_mode = ?, header_html = ?, footer_html = ?,
                    disabled_stylesheet_ids = ?, disabled_script_ids = ?,
                    og_title = ?, og_image = ?, og_image_alt = ?, canonical_url = ?, noindex = ?, schema_json = ?, publish_at = ?, unpublish_at = ?, folder = ?,
                    updated_at = datetime(\'now\')
                 WHERE id = ?'
            )->execute([
                $title,
                $slug,
                $templateId,
                $seoTitle,
                (string) ($body['seo_description'] ?? $page['seo_description']),
                (string) ($body['custom_css'] ?? $page['custom_css']),
                (string) ($body['custom_js'] ?? $page['custom_js']),
                $headerMode,
                $footerMode,
                $headerHtml,
                $footerHtml,
                Json::encode($disabledSheets),
                Json::encode($disabledScripts),
                $ogTitle,
                $ogImage,
                $ogImageAlt,
                $canonical,
                $noindex ? 1 : 0,
                $schemaJson,
                $publishAt,
                $unpublishAt,
                $folder,
                $id,
            ]);
        } catch (PDOException $e) {
            Response::error('Page slug already exists', 409);
        }

        self::applyLanguage($id, $body, $lang);
        if ($kind !== $page['page_kind']) {
            Database::pdo()->prepare('UPDATE pages SET plugin_kind = ? WHERE id = ?')->execute([$kind, $id]);
        }
        self::applySlugLock($id, $body, $kind);
        if (isset($body['body_html']) && is_string($body['body_html'])) {
            self::setBodyHtml($id, $body['body_html']);
        }
        if (isset($body['meta']) && is_array($body['meta'])) {
            PageMeta::saveSubmitted($id, $body['meta']);
        }
        if (isset($body['blocks']) && is_array($body['blocks'])) {
            if ($page['kind'] === 'global') {
                GlobalSections::assertNoReferences($body['blocks']);
            }
            self::saveTree($id, $body['blocks']);
        }

        $page = self::get($id);
        self::notifySaved($page, false, (string) $before['slug']);
        return $page;
    }

    /**
     * Copy a page as a new draft: settings, chrome and the whole block tree. Revisions and the
     * archive flag are not copied. The copy gets "(copy)" in its title and a free "-copy" slug.
     */
    public static function duplicate(int $id): array
    {
        $source = self::get($id, false);
        $title = $source['title'] . ' (copy)';
        $seoTitle = (string) ($source['seo_title'] ?? '');
        $slug = TemplateRepository::uniqueSlug('pages', $source['slug'] . '-copy');
        $pdo = Database::pdo();

        $pdo->beginTransaction();
        try {
            $pdo->prepare(
                'INSERT INTO pages (title, slug, template_id, seo_title, seo_description, custom_css, custom_js,
                    header_mode, footer_mode, header_html, footer_html, disabled_stylesheet_ids, disabled_script_ids,
                    og_title, og_image, og_image_alt, noindex, lang, schema_json, status)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, \'draft\')'
            )->execute([
                $title,
                $slug,
                $source['template_id'],
                ($seoTitle === '' || $seoTitle === $source['title']) ? $title : $seoTitle,
                (string) $source['seo_description'],
                (string) $source['custom_css'],
                (string) $source['custom_js'],
                $source['header_mode'],
                $source['footer_mode'],
                $source['header_html'],
                $source['footer_html'],
                Json::encode($source['disabled_stylesheet_ids']),
                Json::encode($source['disabled_script_ids']),
                // Social title and image carry over; the canonical URL names the source page's address, so it does not.
                $source['og_title'],
                $source['og_image'],
                $source['og_image_alt'],
                $source['noindex'] ? 1 : 0,
                // The copy stays in the source's language (its slug keeps the language folder) but
                // starts its own translation group, and a schedule is never copied.
                (string) ($source['lang'] ?? ''),
                (string) ($source['schema_json'] ?? ''),
            ]);
            $newId = (int) $pdo->lastInsertId();

            $rows = $pdo->prepare('SELECT * FROM page_blocks WHERE page_id = ? ORDER BY sort_order, id');
            $rows->execute([$id]);
            $byParent = [];
            foreach ($rows->fetchAll() as $row) {
                $byParent[(int) ($row['parent_id'] ?? 0)][] = $row;
            }
            $insert = $pdo->prepare(
                'INSERT INTO page_blocks (page_id, block_type_id, parent_id, slot, sort_order, data_json, cms_source_id, cms_entry_key)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?)'
            );
            $copy = function (int $oldParent, ?int $newParent) use (&$copy, $byParent, $insert, $pdo, $newId): void {
                foreach ($byParent[$oldParent] ?? [] as $row) {
                    $insert->execute([
                        $newId,
                        (int) $row['block_type_id'],
                        $newParent,
                        $row['slot'],
                        (int) $row['sort_order'],
                        $row['data_json'],
                        $row['cms_source_id'],
                        $row['cms_entry_key'],
                    ]);
                    $copy((int) $row['id'], (int) $pdo->lastInsertId());
                }
            };
            $copy(0, null);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            if ($e instanceof PDOException) {
                Response::error('Could not duplicate the page', 409);
            }
            throw $e;
        }

        $page = self::get($newId);
        self::notifySaved($page, true);
        return $page;
    }

    public static function delete(int $id): void
    {
        $page = self::get($id, false);
        if ($page['slug'] === 'index') {
            Response::error('Cannot delete the home page');
        }
        if ($page['kind'] === 'global') {
            GlobalSections::assertUnused($id);
        }
        $pageId = (int) $page['id'];
        $slug = (string) $page['slug'];
        Trash::capturePage($pageId);
        Database::pdo()->prepare('DELETE FROM pages WHERE id = ?')->execute([$id]);
        PageMeta::deleteForPage($pageId);
        $user = Auth::user();
        PluginHooks::action(PluginHooks::PAGE_DELETED, [
            'page_id' => $pageId,
            'slug' => $slug,
            'page_kind' => (string) $page['page_kind'],
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
    }

    /** The plugin kind of a page ("cms.post"), or '' for an ordinary page or one that does not exist. */
    public static function kindOf(int $pageId): string
    {
        $stmt = Database::pdo()->prepare('SELECT plugin_kind FROM pages WHERE id = ?');
        $stmt->execute([$pageId]);
        return (string) ($stmt->fetchColumn() ?: '');
    }

    private static function assertTemplate(int $templateId): void
    {
        $stmt = Database::pdo()->prepare('SELECT 1 FROM templates WHERE id = ?');
        $stmt->execute([$templateId]);
        if ($stmt->fetchColumn() === false) {
            Response::error('Template not found', 404);
        }
    }

    /** Fire page.saved for a page changed without update(), such as a block tree saved by a plugin. */
    public static function announceSaved(int $id): void
    {
        self::notifySaved(self::get($id, false), false);
    }

    /**
     * @param array<string, mixed> $page
     */
    private static function notifySaved(array $page, bool $created, ?string $oldSlug = null): void
    {
        $user = Auth::user();
        PluginHooks::action(PluginHooks::PAGE_SAVED, [
            'page_id' => (int) $page['id'],
            'slug' => (string) $page['slug'],
            'old_slug' => $oldSlug,
            'page_kind' => (string) ($page['page_kind'] ?? ''),
            'created' => $created,
            'user_id' => $user ? (int) $user['id'] : null,
        ]);
    }

    public static function archive(int $id): array
    {
        $page = self::get($id, false);
        if ($page['slug'] === 'index') {
            Response::error('Cannot archive the home page');
        }
        Database::pdo()->prepare(
            'UPDATE pages SET archived_at = datetime(\'now\'), status = \'draft\', updated_at = datetime(\'now\') WHERE id = ?'
        )->execute([$id]);
        return self::get($id, false);
    }

    public static function restore(int $id): array
    {
        $page = self::get($id, false);
        if ($page['slug'] === 'index' || ($page['archived_at'] ?? null) === null) {
            return $page;
        }
        Database::pdo()->prepare(
            'UPDATE pages SET archived_at = NULL, status = \'draft\', updated_at = datetime(\'now\') WHERE id = ?'
        )->execute([$id]);
        return self::get($id, false);
    }

    public static function tree(int $pageId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT b.*, t.name AS type_name, t.slug AS type_slug, t.category, t.icon,
                    t.schema_json, t.html AS type_html, t.css AS type_css, t.js AS type_js, t.is_system
             FROM page_blocks b
             JOIN block_types t ON t.id = b.block_type_id
             WHERE b.page_id = ?
             ORDER BY b.parent_id IS NOT NULL, b.sort_order, b.id'
        );
        $stmt->execute([$pageId]);
        $rows = $stmt->fetchAll();

        $byParent = [];
        foreach ($rows as $row) {
            $block = self::formatBlock($row);
            $pid = $block['parent_id'] ?? 0;
            $byParent[$pid][] = $block;
        }

        $nest = function (int $parentId) use (&$nest, $byParent): array {
            $out = [];
            foreach ($byParent[$parentId] ?? [] as $node) {
                $node['children'] = $nest((int) $node['id']);
                $out[] = $node;
            }
            return $out;
        };

        return $nest(0);
    }

    public static function formatBlock(array $row): array
    {
        $schema = Json::object($row['schema_json'] ?? '{}');
        return [
            'id' => (int) $row['id'],
            'page_id' => (int) $row['page_id'],
            'block_type_id' => (int) $row['block_type_id'],
            'parent_id' => $row['parent_id'] !== null ? (int) $row['parent_id'] : null,
            'slot' => $row['slot'] ?: 'content',
            'sort_order' => (int) $row['sort_order'],
            'data' => Json::object($row['data_json'] ?? '{}'),
            'children' => [],
            'block_type' => [
                'id' => (int) $row['block_type_id'],
                'name' => $row['type_name'],
                'slug' => $row['type_slug'],
                'category' => $row['category'],
                'icon' => $row['icon'],
                'schema' => $schema,
                'html' => $row['type_html'],
                'css' => $row['type_css'],
                'js' => $row['type_js'],
                'is_system' => (int) ($row['is_system'] ?? 0),
            ],
        ];
    }

    public static function saveTree(int $pageId, array $tree): array
    {
        $pdo = Database::pdo();
        $keep = [];
        // One query for the ids this page owns and one statement per kind of write,
        // instead of a lookup and a fresh prepare for every block.
        $owned = $pdo->prepare('SELECT id FROM page_blocks WHERE page_id = ?');
        $owned->execute([$pageId]);
        $existing = array_flip(array_map('intval', $owned->fetchAll(PDO::FETCH_COLUMN)));
        $update = $pdo->prepare(
            'UPDATE page_blocks SET block_type_id = ?, parent_id = ?, slot = ?, sort_order = ?, data_json = ?,
                updated_at = datetime(\'now\')
             WHERE id = ?'
        );
        $insert = $pdo->prepare(
            'INSERT INTO page_blocks (page_id, block_type_id, parent_id, slot, sort_order, data_json)
             VALUES (?, ?, ?, ?, ?, ?)'
        );
        $types = [];

        $walk = function (array $nodes, ?int $parentId) use (&$walk, &$keep, &$types, &$existing, $pageId, $pdo, $update, $insert): void {
            foreach (array_values($nodes) as $index => $node) {
                if (!is_array($node)) {
                    continue;
                }
                $typeId = (int) ($node['block_type_id'] ?? $node['block_type']['id'] ?? 0);
                if ($typeId < 1) {
                    continue;
                }
                $slot = trim((string) ($node['slot'] ?? 'content')) ?: 'content';
                $data = $node['data'] ?? [];
                if (!is_array($data)) {
                    $data = [];
                }
                $types[$typeId] ??= BlockTypeRepository::get($typeId);
                $data = self::sanitizeData($types[$typeId], $data);

                $id = (int) ($node['id'] ?? 0);
                // An id is reused once: a tree that repeats an id gets a new row for the copy.
                if ($id > 0 && isset($existing[$id])) {
                    unset($existing[$id]);
                    $update->execute([$typeId, $parentId, $slot, $index, Json::encode($data), $id]);
                } else {
                    $insert->execute([$pageId, $typeId, $parentId, $slot, $index, Json::encode($data)]);
                    $id = (int) $pdo->lastInsertId();
                }

                $keep[] = $id;
                $children = $node['children'] ?? [];
                if (is_array($children) && $children !== []) {
                    $walk($children, $id);
                }
            }
        };

        $pdo->beginTransaction();
        try {
            $walk($tree, null);
            if ($keep === []) {
                $pdo->prepare('DELETE FROM page_blocks WHERE page_id = ?')->execute([$pageId]);
            } else {
                $placeholders = implode(',', array_fill(0, count($keep), '?'));
                $params = $keep;
                array_unshift($params, $pageId);
                $pdo->prepare("DELETE FROM page_blocks WHERE page_id = ? AND id NOT IN ($placeholders)")->execute($params);
            }
            $pdo->prepare('UPDATE pages SET updated_at = datetime(\'now\'), status = CASE WHEN status = \'published\' THEN \'draft\' ELSE status END WHERE id = ?')
                ->execute([$pageId]);
            $pdo->commit();
        } catch (Throwable $e) {
            $pdo->rollBack();
            throw $e;
        }

        return self::tree($pageId);
    }

    /**
     * The block a plugin kind edits as one rich text field in Simple mode: the first top-level block of the kind's
     * simple_block type (default "richtext", field "body"). Ordinary pages use the defaults.
     *
     * @param array<string, mixed> $page
     * @return array{0: ?array<string, mixed>, 1: string, 2: string} block, block type slug, field
     */
    private static function bodyBlock(array $page): array
    {
        $kind = PageKinds::get((string) ($page['page_kind'] ?? ''));
        $slug = (string) ($kind['body']['simple_block'] ?? 'richtext');
        $field = (string) ($kind['body']['simple_field'] ?? 'body');
        foreach ($page['blocks'] ?? [] as $block) {
            if (($block['block_type']['slug'] ?? '') === $slug && ($block['parent_id'] ?? null) === null) {
                return [$block, $slug, $field];
            }
        }
        return [null, $slug, $field];
    }

    /** The post body a writer sees in Simple mode: the main rich text block's HTML, '' when there is none. */
    public static function bodyHtml(int $pageId): string
    {
        [$block, , $field] = self::bodyBlock(self::get($pageId));
        return $block === null ? '' : (string) ($block['data'][$field] ?? '');
    }

    /**
     * Set the main rich text block's HTML (cleaned like any block field). The block is created at the top of the
     * tree when the page has none; other blocks, including ones a Pro user added, are left alone.
     */
    public static function setBodyHtml(int $pageId, string $html): void
    {
        $page = self::get($pageId);
        [$block, $slug, $field] = self::bodyBlock($page);
        $tree = $page['blocks'];
        if ($block !== null) {
            $replace = static function (array $nodes) use (&$replace, $block, $field, $html): array {
                foreach ($nodes as $i => $node) {
                    if ((int) $node['id'] === (int) $block['id']) {
                        $nodes[$i]['data'][$field] = $html;
                    }
                }
                return $nodes;
            };
            self::saveTree($pageId, $replace($tree));
            return;
        }
        $type = Database::pdo()->prepare('SELECT id FROM block_types WHERE slug = ?');
        $type->execute([$slug]);
        $typeId = (int) $type->fetchColumn();
        if ($typeId < 1) {
            throw new PluginException('Block type "' . $slug . '" does not exist, so the page body cannot be stored');
        }
        array_unshift($tree, ['block_type_id' => $typeId, 'slot' => 'content', 'data' => [$field => $html], 'children' => []]);
        self::saveTree($pageId, $tree);
    }

    public static function addBlock(int $pageId, array $body): array
    {
        $typeId = (int) ($body['block_type_id'] ?? 0);
        BlockTypeRepository::get($typeId);
        $parentId = isset($body['parent_id']) && $body['parent_id'] ? (int) $body['parent_id'] : null;
        $slot = trim((string) ($body['slot'] ?? 'content')) ?: 'content';
        $stmt = Database::pdo()->prepare(
            'SELECT COALESCE(MAX(sort_order), -1) + 1 FROM page_blocks WHERE page_id = ? AND IFNULL(parent_id, 0) = ? AND slot = ?'
        );
        $stmt->execute([$pageId, $parentId ?? 0, $slot]);
        $order = (int) $stmt->fetchColumn();

        $data = is_array($body['data'] ?? null) ? $body['data'] : [];
        Database::pdo()->prepare(
            'INSERT INTO page_blocks (page_id, block_type_id, parent_id, slot, sort_order, data_json) VALUES (?, ?, ?, ?, ?, ?)'
        )->execute([$pageId, $typeId, $parentId, $slot, $order, Json::encode($data)]);

        return self::get($pageId);
    }

    /**
     * @param array<string, mixed> $type a block type from BlockTypeRepository::get()
     */
    private static function sanitizeData(array $type, array $data): array
    {
        $fields = $type['schema']['fields'] ?? [];
        $sanitizer = null;
        $allowed = [];
        foreach ($fields as $field) {
            $name = $field['name'] ?? '';
            if ($name === '') {
                continue;
            }
            $value = $data[$name] ?? '';
            $kind = $field['type'] ?? 'text';
            if ($kind === 'richtext' || $kind === 'textarea' || $kind === 'code') {
                $allowed[$name] = ($kind === 'richtext' || $kind === 'textarea')
                    ? ($sanitizer ??= new Sanitizer())->clean(is_scalar($value) ? (string) $value : '')
                    : (is_scalar($value) ? (string) $value : '');
            } elseif ($kind === 'url' || $kind === 'image') {
                // Reaches href/src in block templates: refuse javascript: and other script-bearing schemes.
                $text = is_scalar($value) ? (string) $value : '';
                $allowed[$name] = Sanitizer::safeUrl($text, $kind === 'image') ? $text : '';
            } elseif ($kind === 'number') {
                $allowed[$name] = is_numeric($value) ? (0 + $value) : 0;
            } else {
                $allowed[$name] = is_scalar($value) ? (string) $value : '';
            }
        }
        foreach (['_design' => BlockOptions::cleanDesign($data['_design'] ?? null), '_settings' => BlockOptions::cleanSettings($data['_settings'] ?? null)] as $key => $clean) {
            if ($clean !== []) {
                $allowed[$key] = $clean;
            }
        }
        $choices = Compiler::variantChoices($type, $data);
        if ($choices !== []) {
            $allowed['_variants'] = [];
            foreach ($choices as $group) {
                $allowed['_variants'][$group['name']] = $group['value'];
            }
        }
        if (isset($data['_cms']) && is_array($data['_cms'])) {
            $entryKey = $data['_cms']['entry_key'] ?? null;
            $allowed['_cms'] = [
                'source_id' => (int) ($data['_cms']['source_id'] ?? 0),
                'entry_key' => ($entryKey === null || $entryKey === '') ? null : (string) $entryKey,
            ];
        }
        return $allowed;
    }

    /**
     * URL slug: lowercase letters, digits and hyphens, with "/" between folder segments.
     * "home" and "index" both mean the home page. Empty or dot-only segments are dropped,
     * so "a//b" and "a/-/b" become "a/b".
     */
    public static function slug(string $value, string $fallback = ''): string
    {
        $value = strtolower(trim($value !== '' ? $value : $fallback));
        $segments = [];
        foreach (explode('/', $value) as $segment) {
            $segment = trim((string) preg_replace('/[^a-z0-9-]+/', '-', $segment), '-');
            if ($segment !== '') {
                $segments[] = $segment;
            }
        }
        $value = implode('/', $segments);
        if ($value === 'index' || $value === 'home') {
            return 'index';
        }
        return $value;
    }

    public static function markPublished(int $id): void
    {
        Database::pdo()->prepare(
            'UPDATE pages SET status = \'published\', published_at = datetime(\'now\'), publish_at = NULL, updated_at = datetime(\'now\') WHERE id = ?'
        )->execute([$id]);
    }

    /** Page settings a publish snapshot keeps. The slug is left out: a rollback writes to the current path. */
    private const SNAPSHOT_FIELDS = [
        'title', 'template_id', 'seo_title', 'seo_description', 'custom_css', 'custom_js',
        'header_mode', 'footer_mode', 'header_html', 'footer_html',
        'disabled_stylesheet_ids', 'disabled_script_ids',
        'og_title', 'og_image', 'og_image_alt', 'canonical_url', 'noindex', 'schema_json',
    ];

    /**
     * Record a published version. $snapshot is the draft that produced the HTML (see draftSnapshot());
     * null means the revision can only restore the live HTML.
     *
     * @param array<string, mixed>|null $snapshot
     */
    public static function addRevision(int $pageId, string $html, ?int $userId, ?array $snapshot = null): void
    {
        Database::pdo()->prepare(
            'INSERT INTO page_revisions (page_id, html, snapshot_json, created_by) VALUES (?, ?, ?, ?)'
        )->execute([$pageId, $html, $snapshot === null ? null : Json::encode($snapshot), $userId]);

        // Pinned versions never count toward the limit and are never removed by it.
        $keep = Database::pdo()->prepare(
            'SELECT id FROM page_revisions WHERE page_id = ? AND pinned = 0 ORDER BY id DESC LIMIT ' . PageHistory::KEEP_REVISIONS
        );
        $keep->execute([$pageId]);
        $ids = $keep->fetchAll(PDO::FETCH_COLUMN);
        if ($ids) {
            $placeholders = implode(',', array_fill(0, count($ids), '?'));
            $params = $ids;
            array_unshift($params, $pageId);
            Database::pdo()->prepare(
                "DELETE FROM page_revisions WHERE page_id = ? AND pinned = 0 AND id NOT IN ($placeholders)"
            )->execute($params);
        }
    }

    /**
     * The page's current draft: its settings and block tree, without database ids.
     *
     * @return array{version: int, page: array<string, mixed>, blocks: list<array<string, mixed>>}
     */
    public static function draftSnapshot(int $pageId): array
    {
        $page = self::get($pageId, true);
        $fields = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            $fields[$field] = $page[$field] ?? null;
        }
        $strip = function (array $nodes) use (&$strip): array {
            $out = [];
            foreach ($nodes as $node) {
                $out[] = [
                    'block_type_id' => (int) $node['block_type_id'],
                    'slot' => (string) $node['slot'],
                    'data' => $node['data'],
                    'children' => $strip($node['children'] ?? []),
                ];
            }
            return $out;
        };
        return ['version' => 1, 'page' => $fields, 'blocks' => $strip($page['blocks'] ?? [])];
    }

    /**
     * Replace the page's draft with a snapshot from draftSnapshot(). Blocks whose type has since
     * been deleted are dropped with their children, and a deleted template keeps the current one.
     *
     * @param array<string, mixed> $snapshot
     * @return int number of blocks that could not be restored
     */
    public static function restoreDraft(int $pageId, array $snapshot): int
    {
        $typeIds = array_map('intval', Database::pdo()->query('SELECT id FROM block_types')->fetchAll(PDO::FETCH_COLUMN));
        $known = array_flip($typeIds);
        $skipped = 0;
        $count = function (array $nodes) use (&$count): int {
            $n = 0;
            foreach ($nodes as $node) {
                $n += 1 + (is_array($node['children'] ?? null) ? $count($node['children']) : 0);
            }
            return $n;
        };
        $filter = function (array $nodes) use (&$filter, &$skipped, $known, $count): array {
            $out = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $children = is_array($node['children'] ?? null) ? $node['children'] : [];
                if (!isset($known[(int) ($node['block_type_id'] ?? 0)])) {
                    $skipped += 1 + $count($children);
                    continue;
                }
                $out[] = [
                    'block_type_id' => (int) $node['block_type_id'],
                    'slot' => (string) ($node['slot'] ?? 'content'),
                    'data' => is_array($node['data'] ?? null) ? $node['data'] : [],
                    'children' => $filter($children),
                ];
            }
            return $out;
        };
        $blocks = $filter(is_array($snapshot['blocks'] ?? null) ? $snapshot['blocks'] : []);

        $fields = is_array($snapshot['page'] ?? null) ? $snapshot['page'] : [];
        $body = [];
        foreach (self::SNAPSHOT_FIELDS as $field) {
            if (array_key_exists($field, $fields) && $fields[$field] !== null) {
                $body[$field] = $fields[$field];
            }
        }
        if (isset($body['template_id'])) {
            $tpl = Database::pdo()->prepare('SELECT id FROM templates WHERE id = ?');
            $tpl->execute([(int) $body['template_id']]);
            if (!$tpl->fetch()) {
                unset($body['template_id']);
            }
        }
        $body['blocks'] = $blocks;
        self::update($pageId, $body);
        return $skipped;
    }

    /**
     * Published snapshots for a page, newest first, without their HTML.
     *
     * @return list<array<string, mixed>>
     */
    public static function revisions(int $pageId): array
    {
        self::get($pageId, false);
        $stmt = Database::pdo()->prepare(
            'SELECT r.id, r.page_id, r.created_by, r.created_at, LENGTH(CAST(r.html AS BLOB)) AS bytes,
                    r.snapshot_json IS NOT NULL AS has_draft, r.label, r.pinned, u.username AS created_by_name
             FROM page_revisions r
             LEFT JOIN users u ON u.id = r.created_by
             WHERE r.page_id = ?
             ORDER BY r.id DESC'
        );
        $stmt->execute([$pageId]);
        $rows = [];
        foreach ($stmt->fetchAll() as $row) {
            $rows[] = self::formatRevision($row);
        }
        return $rows;
    }

    /**
     * One published snapshot, including its HTML and saved draft (null for older revisions). 404 when it does not belong to the page.
     *
     * @return array<string, mixed>
     */
    public static function revision(int $pageId, int $revisionId): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT r.id, r.page_id, r.html, r.snapshot_json, r.created_by, r.created_at, LENGTH(CAST(r.html AS BLOB)) AS bytes,
                    r.snapshot_json IS NOT NULL AS has_draft, r.label, r.pinned, u.username AS created_by_name
             FROM page_revisions r
             LEFT JOIN users u ON u.id = r.created_by
             WHERE r.id = ? AND r.page_id = ?'
        );
        $stmt->execute([$revisionId, $pageId]);
        $row = $stmt->fetch();
        if (!$row) {
            Response::error('Revision not found', 404);
        }
        $revision = self::formatRevision($row);
        $revision['html'] = (string) $row['html'];
        $revision['snapshot'] = $row['snapshot_json'] !== null ? Json::object($row['snapshot_json']) : null;
        return $revision;
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function formatRevision(array $row): array
    {
        return [
            'id' => (int) $row['id'],
            'page_id' => (int) $row['page_id'],
            'created_by' => $row['created_by'] !== null ? (int) $row['created_by'] : null,
            'created_by_name' => $row['created_by_name'] !== null ? (string) $row['created_by_name'] : null,
            'created_at' => (string) $row['created_at'],
            'bytes' => (int) $row['bytes'],
            'has_draft' => (bool) $row['has_draft'],
            'label' => (string) ($row['label'] ?? ''),
            'pinned' => (bool) ($row['pinned'] ?? false),
        ];
    }
}
