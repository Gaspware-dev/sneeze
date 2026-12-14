<?php

declare(strict_types=1);

/**
 * PluginApi facade: Site. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiSite extends PluginApiPart
{
    /**
     * @return array<string, mixed>
     */
    public function redirect(string $from, string $to, int $status = 301): array
    {
        $this->requireCapability('site.write');
        try {
            $existing = Redirects::findByFrom(Redirects::normalizeFrom($from));
            if ($existing !== null && $existing['source'] !== $this->pluginId) {
                throw new PluginException('There is already a redirect from ' . $existing['from_path'] . ' (source: ' . $existing['source'] . ')');
            }
            $row = Redirects::upsert($from, $to, $status, $this->pluginId)['row'];
        } catch (InvalidArgumentException $e) {
            throw new PluginException($e->getMessage());
        }
        Redirects::sync();
        return $row;
    }

    /** @return list<array<string, mixed>> */
    public function redirects(?string $source = null): array
    {
        $this->requireCapability('site.read');
        $rows = Redirects::all();
        return $source === null ? $rows : array_values(array_filter($rows, static fn (array $r): bool => $r['source'] === $source));
    }

    public function removeRedirect(int $id): void
    {
        $this->requireCapability('site.write');
        $row = Redirects::find($id);
        if ($row === null) {
            return;
        }
        if ($row['source'] !== $this->pluginId) {
            throw new PluginException('Redirect ' . $id . ' belongs to ' . $row['source'] . ', not to this plugin');
        }
        Redirects::delete($id);
        Redirects::sync();
    }

    /** @return array{enabled: bool, default: string, items: list<array{code: string, label: string}>} */
    public function languages(): array
    {
        $this->requireCapability('site.read');
        $enabled = Languages::enabled();
        $items = [];
        if ($enabled) {
            foreach (Languages::codes() as $code) {
                $items[] = ['code' => $code, 'label' => Languages::label($code)];
            }
        }
        return ['enabled' => $enabled, 'default' => Languages::defaultCode(), 'items' => $items];
    }

    public function langPath(string $slug, string $lang): string
    {
        $this->requireCapability('site.read');
        $lang = Languages::cleanCode($lang);
        if ($lang === '' || !Languages::enabled() || !in_array($lang, Languages::codes(), true)) {
            throw new PluginException('Unknown language');
        }
        return Languages::slugFor($slug, $lang);
    }

    /** @return list<array<string, string>> */
    public function checkLinks(string $html, string $slug): array
    {
        $this->requireCapability('site.read');
        return (new LinkChecker())->checkHtml($html, $slug);
    }

    /** @return list<array<string, string>> */
    public function checkAccessibility(string $html): array
    {
        $this->requireCapability('site.read');
        $issues = (new AccessibilityChecker())->checkHtml($html);
        if (stripos($html, '<html') === false) {
            // A fragment has no <html> element to carry a language.
            $issues = array_values(array_filter($issues, static fn (array $i): bool => $i['type'] !== AccessibilityChecker::MISSING_LANG));
        }
        return $issues;
    }

    /**
     * Keep page addresses that start with a prefix (such as "blog/") for this plugin. The studio and other plugins
     * get a 409 when they create or rename a page into it; this plugin's own createPage() and updatePage() calls pass.
     * Existing pages are not moved.
     */
    public function reserveSlugPrefix(string $prefix): void
    {
        $this->requireCapability('site.write');
        PageRepository::reservePrefix($this->pluginId, $prefix);
    }

    /**
     * Pages that have a value for one of this plugin's page meta keys, without block trees.
     *
     * @return list<array<string, mixed>>
     */
    public function pagesWithMeta(string $key, mixed $value = null): array
    {
        $this->requireCapability('site.read');
        $meta = PageMeta::forPlugin($this->pluginId);
        $out = [];
        foreach (PageRepository::all() as $page) {
            $values = $meta[(int) $page['id']] ?? [];
            if (!array_key_exists($key, $values) || ($value !== null && $values[$key] != $value)) {
                continue;
            }
            $page['meta'] = $values;
            $out[] = $page;
        }
        return $out;
    }

    /**
     * Republish published pages in one go, for example every page that lists a post after the post changes. Writes
     * sitemap.xml once and deploys once. filter: ids (list of page ids), meta ({key: value} on this plugin's page
     * fields), lang. Drafts, archived pages and global sections are skipped. Not allowed from a compile hook.
     *
     * @param array{ids?: list<int>, meta?: array<string, mixed>, lang?: string} $filter
     * @return array{ok: bool, pages: list<array<string, mixed>>}
     */
    public function rebuildPages(array $filter = []): array
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('rebuildPages() cannot be called from a compile hook');
        }
        $meta = PageMeta::forPlugin($this->pluginId);
        $ids = [];
        foreach (PageRepository::all() as $page) {
            $id = (int) $page['id'];
            if (($page['status'] ?? '') !== 'published' || ($page['kind'] ?? 'page') !== 'page' || ($page['archived_at'] ?? null) !== null) {
                continue;
            }
            if (isset($filter['ids']) && !in_array($id, array_map('intval', (array) $filter['ids']), true)) {
                continue;
            }
            if (isset($filter['lang']) && (string) ($page['lang'] ?? '') !== (string) $filter['lang']) {
                continue;
            }
            foreach ((array) ($filter['meta'] ?? []) as $key => $want) {
                if (!array_key_exists((string) $key, $meta[$id] ?? []) || $meta[$id][(string) $key] != $want) {
                    continue 2;
                }
            }
            $ids[] = $id;
        }
        $user = Auth::user();
        return (new Publisher())->publishPages($ids, $user ? (int) $user['id'] : null);
    }

    /**
     * Pages that are missing an SEO description, SEO title or social image, with the missing keys in "missing"
     * (seo_description, seo_title, og_image). Archived pages and global sections are left out.
     *
     * @return list<array<string, mixed>>
     */
    public function pagesMissingSeo(int $limit = 50): array
    {
        $this->requireCapability('site.read');
        $out = [];
        foreach (PageRepository::all() as $page) {
            if (($page['kind'] ?? 'page') !== 'page' || ($page['archived_at'] ?? null) !== null) {
                continue;
            }
            $missing = [];
            if (trim((string) ($page['seo_description'] ?? '')) === '') {
                $missing[] = 'seo_description';
            }
            $seoTitle = trim((string) ($page['seo_title'] ?? ''));
            if ($seoTitle === '' || $seoTitle === trim((string) ($page['title'] ?? ''))) {
                $missing[] = 'seo_title';
            }
            if (trim((string) ($page['og_image'] ?? '')) === '') {
                $missing[] = 'og_image';
            }
            if ($missing === []) {
                continue;
            }
            $page['missing'] = $missing;
            $out[] = $page;
            if (count($out) >= max(1, min(500, $limit))) {
                break;
            }
        }
        return $out;
    }

    /**
     * Values this plugin stored on one page with setPageMeta() or the studio page fields.
     *
     * @return array<string, mixed>
     */
    public function pageMeta(int $pageId): array
    {
        $this->requireCapability('site.read');
        return PageMeta::forPage($pageId)[$this->pluginId] ?? [];
    }

    /** Store one page value for this plugin. Null deletes it. */
    public function setPageMeta(int $pageId, string $key, mixed $value): void
    {
        $this->requireCapability('site.write');
        PageRepository::get($pageId, false);
        PageMeta::set($pageId, $this->pluginId, $key, $value);
    }

    /**
     * @param array<string, string|array<string, mixed>> $columns
     * @param array{indexes?: list<list<string>>} $options
     * @return array<string, array<string, mixed>>
     */
    public function schema(string $name, array $columns, array $options = []): array
    {
        $this->requireCapability('site.write');
        return PluginStore::schema($this->pluginId, $name, $columns, $options);
    }

    public function table(string $name): PluginTable
    {
        $this->requireCapability('site.read');
        return new PluginTable(PluginStore::tableName($this->pluginId, $name), fn (string $capability) => $this->requireCapability($capability));
    }

    /** @return list<string> */
    public function tables(): array
    {
        $this->requireCapability('site.read');
        $prefix = 'plug_' . str_replace('-', '_', $this->pluginId) . '_';
        return array_map(static fn (string $t): string => substr($t, strlen($prefix)), PluginStore::existingTables($this->pluginId));
    }

    public function dropTable(string $name): void
    {
        $this->requireCapability('site.write');
        PluginStore::drop($this->pluginId, $name);
    }

    public function transaction(callable $fn): mixed
    {
        $this->requireCapability('site.write');
        return PluginStore::transaction($fn);
    }

    /**
     * @param array{form_id?: string, after_id?: int, unread?: bool, limit?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function formSubmissions(array $filter = []): array
    {
        $this->requireCapability('site.read');
        return Forms::query($filter);
    }

    public function markFormSubmissionRead(int $id): void
    {
        $this->requireCapability('site.write');
        Forms::markRead($id);
    }

    public function deleteFormSubmission(int $id): void
    {
        $this->requireCapability('site.write');
        Forms::delete($id);
    }

    /**
     * Insert a block into a tree. Does not write the database.
     *
     * @param list<array<string, mixed>> $tree
     * @param array<string, mixed> $spec
     * @return list<array<string, mixed>>
     */
    public function insertBlock(array $tree, array $spec): array
    {
        return PluginDraft::insertBlock($tree, $spec);
    }

    /**
     * Replace one block's data. Does not write the database.
     *
     * @param list<array<string, mixed>> $tree
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function updateBlockData(array $tree, int|string $id, array $data): array
    {
        return PluginDraft::updateBlockData($tree, $id, $data);
    }

    /**
     * Merge keys into one block's data. Does not write the database.
     *
     * @param list<array<string, mixed>> $tree
     * @param array<string, mixed> $partial
     * @return list<array<string, mixed>>
     */
    public function patchBlockData(array $tree, int|string $id, array $partial): array
    {
        return PluginDraft::patchBlockData($tree, $id, $partial);
    }

    /**
     * Remove a block and its children. Does not write the database.
     *
     * @param list<array<string, mixed>> $tree
     * @return list<array<string, mixed>>
     */
    public function removeBlock(array $tree, int|string $id): array
    {
        return PluginDraft::removeBlock($tree, $id);
    }

    /**
     * @param array{kind?: string, status?: string, lang?: string, limit?: int, offset?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function pages(array $filter = []): array
    {
        $this->requireCapability('site.read');
        $meta = PageMeta::forPlugin($this->pluginId);
        $kind = PageKinds::clean($filter['kind'] ?? '');
        if (($filter['kind'] ?? '') !== '' && $kind === '') {
            return [];
        }
        $pages = $kind !== '' ? PageRepository::ofKind($kind, $filter) : PageRepository::listed('pages');
        if ($kind === '') {
            $pages = $this->filterPages($pages, $filter);
        }
        return array_map(static function (array $page) use ($meta): array {
            $page['meta'] = $meta[(int) $page['id']] ?? [];
            return $page;
        }, $pages);
    }

    /**
     * @param list<array<string, mixed>> $pages
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    private function filterPages(array $pages, array $filter): array
    {
        if (isset($filter['status'])) {
            $pages = array_values(array_filter($pages, static fn (array $p): bool => $p['status'] === $filter['status']));
        }
        if (isset($filter['lang'])) {
            $pages = array_values(array_filter($pages, static fn (array $p): bool => $p['lang'] === (string) $filter['lang']));
        }
        $offset = max(0, (int) ($filter['offset'] ?? 0));
        $limit = isset($filter['limit']) ? max(1, (int) $filter['limit']) : null;
        return $offset > 0 || $limit !== null ? array_slice($pages, $offset, $limit) : $pages;
    }

    /** @return array<string, mixed> */
    public function page(int $id): array
    {
        $this->requireCapability('site.read');
        return PageRepository::get($id);
    }

    /** @return list<array<string, mixed>> */
    public function globalSections(): array
    {
        $this->requireCapability('site.read');
        return GlobalSections::all();
    }

    /** @return array<string, mixed> */
    public function globalSection(int $id): array
    {
        $this->requireCapability('site.read');
        return GlobalSections::get($id) + ['blocks' => GlobalSections::tree($id)];
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        $this->requireCapability('site.read');
        return TemplateRepository::all();
    }

    /** @return array<string, mixed> */
    public function template(int $id): array
    {
        $this->requireCapability('site.read');
        return TemplateRepository::get($id);
    }

    /** @return list<array<string, mixed>> */
    public function blockTypes(): array
    {
        $this->requireCapability('site.read');
        return BlockTypeRepository::all();
    }

    /** @return array<string, mixed> */
    public function blockType(int $id): array
    {
        $this->requireCapability('site.read');
        return BlockTypeRepository::get($id);
    }

    /**
     * @return array{tokens: array<string, mixed>, stylesheets: list<array<string, mixed>>, scripts: list<array<string, mixed>>, chrome: array<string, mixed>, toolchain: array<string, mixed>}
     */
    public function design(): array
    {
        $this->requireCapability('site.read');
        return [
            'tokens' => DesignRepository::tokens(),
            'stylesheets' => DesignRepository::stylesheets(),
            'scripts' => DesignRepository::scripts(),
            'chrome' => DesignRepository::chrome(),
            'toolchain' => ToolchainRepository::settings(),
        ];
    }

    /**
     * @return array{title: string, web_base: string, home_url: string}
     */
    public function site(): array
    {
        $this->requireCapability('site.read');
        $webBase = Config::siteWebBase();
        $home = $webBase === '/' ? 'index.html' : $webBase . 'index.html';
        return [
            'title' => (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze'),
            'web_base' => $webBase,
            'home_url' => $home,
        ];
    }

    /** Public URL for a path relative to the site root. */
    public function publicPath(string $relative): string
    {
        $this->requireCapability('site.read');
        return Compiler::absoluteUrl($relative);
    }

    /** Public URL for a page slug. */
    public function pagePath(string $slug): string
    {
        $this->requireCapability('site.read');
        return Compiler::pageUrl($slug);
    }

    /** @return list<array<string, mixed>> */
    public function comments(int $pageId, bool $includeResolved = true): array
    {
        $this->requireCapability('site.read');
        return Collaboration::comments($pageId, $includeResolved);
    }

    /** @return array<string, mixed> */
    public function review(int $pageId): array
    {
        $this->requireCapability('site.read');
        $user = Auth::user() ?? ['id' => 0, 'role' => 'editor'];
        return Collaboration::reviewStatus($pageId, $user);
    }

    /** @return list<array<string, mixed>> */
    public function editors(int $pageId): array
    {
        $this->requireCapability('site.read');
        $user = Auth::user();
        return Collaboration::editors($pageId, $user ? (int) $user['id'] : null);
    }

    /** @return array<string, mixed> */
    public function addComment(int $pageId, string $body, ?int $blockId = null, ?int $parentId = null): array
    {
        $this->requireCapability('site.write');
        $user = Auth::user();
        if (!$user) {
            throw new PluginException('addComment() needs a signed-in user');
        }
        return Collaboration::addComment($pageId, (int) $user['id'], $body, $blockId, $parentId);
    }

    /**
     * @param array{ids?: list<int>, role?: string} $filter
     * @return list<array<string, mixed>>
     */
    public function users(array $filter = []): array
    {
        $this->requireCapability('site.read');
        return UserProfiles::all($filter);
    }

    /** @return array<string, mixed>|null */
    public function userProfile(int $id): ?array
    {
        $this->requireCapability('site.read');
        return UserProfiles::get($id);
    }

    /** @return array<string, mixed> */
    public function userMeta(int $userId): array
    {
        $this->requireCapability('site.read');
        return UserProfiles::meta($userId, $this->pluginId);
    }

    public function setUserMeta(int $userId, string $key, mixed $value): void
    {
        $this->requireCapability('site.write');
        UserProfiles::setMeta($userId, $this->pluginId, $key, $value);
    }

    /**
     * @param list<string> $roles
     */
    public function permission(string $key, array $roles = ['admin'], string $label = ''): void
    {
        $this->requireCapability('site.write');
        UserPermissions::declare($this->pluginId, $key, $roles, $label);
    }

    public function can(string $permission, ?int $userId = null): bool
    {
        $this->requireCapability('site.read');
        if ($userId === null) {
            $user = Auth::user();
            if (!$user) {
                return false;
            }
            $userId = (int) $user['id'];
        }
        return UserPermissions::can($userId, $permission);
    }

    public function setUserPermission(int $userId, string $permission, ?bool $allowed): void
    {
        $this->requireCapability('site.write');
        $declared = UserPermissions::declared()[$permission] ?? null;
        if ($declared === null || $declared['plugin_id'] !== $this->pluginId) {
            throw new PluginException('Permission ' . $permission . ' is not declared by this plugin');
        }
        $actor = Auth::user();
        if ($actor && ($actor['role'] ?? '') !== 'admin') {
            throw new PluginException('Only an admin can change permissions');
        }
        UserPermissions::set($userId, $permission, $allowed);
    }

    /** @return array<string, bool> */
    public function userPermissions(int $userId): array
    {
        $this->requireCapability('site.read');
        return UserPermissions::forUser($userId);
    }

    /**
     * @return array{id: int, username: string, role: string, display_name: string}|null
     */
    public function user(): ?array
    {
        $this->requireCapability('site.read');
        $user = Auth::user();
        if (!$user) {
            return null;
        }
        return [
            'id' => (int) $user['id'],
            'username' => (string) $user['username'],
            'role' => (string) $user['role'],
            'display_name' => (string) (UserProfiles::get((int) $user['id'])['display_name'] ?? $user['username']),
        ];
    }

    /** @param array<string, mixed> $data */
    public function createPage(array $data): array
    {
        $this->requireCapability('site.write');
        $meta = $this->flatMeta($data);
        return $this->asPlugin(function () use ($data, $meta): array {
            $page = PageRepository::create($data);
            return $this->storeMeta($page, $meta);
        });
    }

    /** @param array<string, mixed> $data */
    public function updatePage(int $id, array $data): array
    {
        $this->requireCapability('site.write');
        $meta = $this->flatMeta($data);
        return $this->asPlugin(function () use ($id, $data, $meta): array {
            $page = PageRepository::update($id, $data);
            return $this->storeMeta($page, $meta);
        });
    }

    /**
     * A plugin's createPage()/updatePage() meta is {key: value} for its own page meta. The studio's form shape
     * {plugin id: {key: value}} still goes to PageRepository, which saves declared fields only. The flat form is taken
     * out of $data here and stored without needing a declared field.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function flatMeta(array &$data): array
    {
        $meta = is_array($data['meta'] ?? null) ? $data['meta'] : [];
        // API 1-5 callers pass the nested form, which PageRepository still saves for declared fields.
        foreach (array_keys($meta) as $key) {
            if (is_array($meta[$key]) && isset(PageMeta::declared()[(string) $key])) {
                return [];
            }
        }
        unset($data['meta']);
        return $meta;
    }

    /**
     * @param array<string, mixed> $page
     * @param array<string, mixed> $meta
     * @return array<string, mixed>
     */
    private function storeMeta(array $page, array $meta): array
    {
        if ($meta === []) {
            return $page;
        }
        foreach ($meta as $key => $value) {
            PageMeta::set((int) $page['id'], $this->pluginId, (string) $key, $value);
        }
        $page['meta'] = PageMeta::forPage((int) $page['id']);
        return $page;
    }

    public function pageBody(int $pageId): string
    {
        $this->requireCapability('site.read');
        return PageRepository::bodyHtml($pageId);
    }

    /** @return array<string, mixed> */
    public function setPageBody(int $pageId, string $html): array
    {
        $this->requireCapability('site.write');
        PageRepository::setBodyHtml($pageId, $html);
        return PageRepository::get($pageId);
    }

    /**
     * Store a draft checkpoint with a past date, for importing history from a plugin's own store.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function importCheckpoint(int $pageId, array $snapshot, string $createdAt, ?int $userId = null): array
    {
        $this->requireCapability('site.write');
        return PageHistory::importCheckpoint($pageId, $snapshot, $createdAt, $userId);
    }

    public function deletePage(int $id): void
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('deletePage() cannot be called from a compile hook');
        }
        $page = PageRepository::get($id, false);
        PageRepository::delete($id);
        (new Publisher())->unpublishPage($page);
    }

    /** @return array<string, mixed> */
    public function archivePage(int $id): array
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('archivePage() cannot be called from a compile hook');
        }
        $page = PageRepository::archive($id);
        (new Publisher())->unpublishPage($page);
        return PageRepository::get($id, false);
    }

    /** @return array<string, mixed> */
    public function restorePage(int $id): array
    {
        $this->requireCapability('site.write');
        return PageRepository::restore($id);
    }

    /**
     * @param list<array<string, mixed>> $tree
     * @return list<array<string, mixed>>
     */
    public function saveBlocks(int $pageId, array $tree): array
    {
        $this->requireCapability('site.write');
        $saved = PageRepository::saveTree($pageId, $tree);
        PageRepository::announceSaved($pageId);
        return $saved;
    }

    /** @param array<string, mixed> $data */
    public function saveTemplate(array $data): array
    {
        $this->requireCapability('site.write');
        return TemplateRepository::save($data);
    }

    public function deleteTemplate(int $id): void
    {
        $this->requireCapability('site.write');
        TemplateRepository::delete($id);
    }

    /** @param array<string, mixed> $data */
    public function saveBlockType(array $data): array
    {
        $this->requireCapability('site.write');
        return BlockTypeRepository::save($data);
    }

    public function deleteBlockType(int $id): void
    {
        $this->requireCapability('site.write');
        BlockTypeRepository::delete($id);
    }

    /** @param array<string, mixed> $tokens */
    public function saveTokens(array $tokens): array
    {
        $this->requireCapability('site.write');
        return DesignRepository::saveTokens($tokens);
    }

    /** @param array<string, mixed> $data */
    public function saveChrome(array $data): array
    {
        $this->requireCapability('site.write');
        return DesignRepository::saveChrome($data);
    }

    /** @param array<string, mixed> $data */
    public function saveStylesheet(array $data): array
    {
        $this->requireCapability('site.write');
        return DesignRepository::saveStylesheet($data);
    }

    public function deleteStylesheet(int $id): void
    {
        $this->requireCapability('site.write');
        DesignRepository::deleteStylesheet($id);
    }

    /** @param array<string, mixed> $data */
    public function saveScript(array $data): array
    {
        $this->requireCapability('site.write');
        return DesignRepository::saveScript($data);
    }

    public function deleteScript(int $id): void
    {
        $this->requireCapability('site.write');
        DesignRepository::deleteScript($id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveToolchain(array $data): array
    {
        $this->requireCapability('site.write');
        return ToolchainRepository::save($data);
    }

    /** Write a file under the site root. */
    public function writeSiteFile(string $relativePath, string $content): void
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('writeSiteFile() cannot be called from a compile hook');
        }
        (new Publisher())->writeSiteFile($relativePath, $content);
    }

    /** @return array<string, mixed> */
    public function publish(int $pageId, string $oldSlugAction = Publisher::OLD_SLUG_REDIRECT): array
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('publish() cannot be called from a compile hook');
        }
        $user = Auth::user();
        return $this->failAsException(static fn (): array => (new Publisher())->publishPage(
            $pageId,
            $user ? (int) $user['id'] : null,
            Publisher::oldSlugAction($oldSlugAction)
        ));
    }

    /** Contents of a file under the site root, or null when it is not there. */
    public function readSiteFile(string $relativePath): ?string
    {
        $this->requireCapability('site.read');
        $full = (new Publisher())->siteFile($relativePath);
        if ($full === null || !is_file($full)) {
            return null;
        }
        if (filesize($full) > 5 * 1024 * 1024) {
            throw new PluginException('File is too large to read (max 5 MB)');
        }
        $content = file_get_contents($full);
        if ($content === false) {
            throw new PluginException('Could not read file');
        }
        return $content;
    }

    /** Delete a file under the site root, keeping a backup. */
    public function removeSiteFile(string $relativePath): void
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('removeSiteFile() cannot be called from a compile hook');
        }
        (new Publisher())->removeSiteFile($relativePath);
    }

    /**
     * Files and folders under a folder of the site root.
     *
     * @return list<array{path: string, name: string, type: string, size: int|null, modified: int}>
     */
    public function listSiteFiles(string $path = '', bool $recursive = false): array
    {
        $this->requireCapability('site.read');
        return (new Publisher())->listSiteFiles($path, $recursive);
    }

    /** Rewrite sitemap.xml, robots.txt, llms.txt and search-index.json, running their hooks. */
    public function refreshSiteFiles(): void
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling()) {
            throw new PluginException('refreshSiteFiles() cannot be called from a compile hook');
        }
        (new Publisher())->refreshSiteFiles();
    }

    /**
     * Add an entry to the activity log under this plugin's name.
     *
     * @param array<string, mixed> $details
     */
    public function audit(string $action, string $target = '', array $details = []): void
    {
        $this->requireCapability('site.write');
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $action)) {
            throw new PluginException('Audit action is invalid');
        }
        if (isset($details['label']) && !is_string($details['label'])) {
            throw new PluginException('Audit details.label must be a string');
        }
        if (isset($details['label'])) {
            $details['label'] = mb_substr($details['label'], 0, 200);
        }
        $user = Auth::user();
        Auth::audit($user ? (int) $user['id'] : 0, $this->pluginId . '.' . $action, substr($target, 0, 500), $details);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{entries: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function activity(array $filters = []): array
    {
        $this->requireCapability('site.read');
        $result = ActivityLog::query($filters);
        foreach ($result['entries'] as &$entry) {
            unset($entry['ip']);
        }
        return $result;
    }

    /**
     * Hand over generated static pages (see the method list). The provider runs on every publish and scheduler run.
     *
     * @param callable(): mixed $provider returns list<array<string, mixed>>
     */
    public function generatedPages(callable $provider): void
    {
        $this->requireCapability('site.write');
        PluginHooks::listen(GeneratedPages::FILTER, GeneratedPages::provider($this->pluginId, $provider), 10, $this->pluginId, 'filter');
    }

    /**
     * @param list<mixed> $items
     * @return list<array<string, mixed>>
     */
    public function paginate(array $items, int $perPage, string $base): array
    {
        $this->requireCapability('site.read');
        return GeneratedPages::paginate($items, $perPage, $base);
    }

    /** Declare a file under the site root as this plugin's. False when another plugin owns the path. */
    public function declareOutput(string $path): bool
    {
        $this->requireCapability('site.write');
        return PluginOutputs::declare($path, $this->pluginId);
    }

    /** @return list<string> */
    public function outputs(): array
    {
        $this->requireCapability('site.read');
        return PluginOutputs::pathsFor($this->pluginId);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function registerBlockType(array $spec): array
    {
        $this->requireCapability('site.write');
        $sources = [];
        $lazy = [];
        if (array_key_exists('assets', $spec)) {
            if (!is_array($spec['assets'])) {
                throw new PluginException('registerBlockType() assets must be {css?: path, js?: path, lazy?: {name: path}}');
            }
            foreach ($spec['assets'] as $kind => $relative) {
                if ($kind === 'lazy') {
                    $this->requireApi(9, 'registerBlockType() assets.lazy');
                    if (!is_array($relative) || $relative === []) {
                        throw new PluginException('registerBlockType() assets.lazy must be {name: path} with at least one file');
                    }
                    foreach ($relative as $name => $file) {
                        if (!is_string($name) || !preg_match('/^[a-z0-9][a-z0-9_-]{0,39}$/', $name)) {
                            throw new PluginException('registerBlockType() assets.lazy names are lower case letters, digits, - and _ (up to 40 characters)');
                        }
                        if (!is_string($file) || $file === '') {
                            throw new PluginException('registerBlockType() assets.lazy.' . $name . ' must be a file in the plugin folder');
                        }
                        $full = $this->api->path($file);
                        if (!is_file($full) || !in_array(strtolower(pathinfo($full, PATHINFO_EXTENSION)), ['js', 'css'], true)) {
                            throw new PluginException('registerBlockType() assets.lazy.' . $name . ' must be an existing .js or .css file in the plugin folder');
                        }
                        $lazy[$name] = $full;
                    }
                    continue;
                }
                if (!in_array($kind, ['css', 'js'], true) || !is_string($relative) || $relative === '') {
                    throw new PluginException('registerBlockType() assets takes css and js, each a file in the plugin folder');
                }
                $full = $this->api->path($relative);
                if (!is_file($full) || strtolower(pathinfo($full, PATHINFO_EXTENSION)) !== $kind) {
                    throw new PluginException('registerBlockType() assets.' . $kind . ' must be an existing .' . $kind . ' file in the plugin folder');
                }
                $sources[$kind] = $full;
            }
        }
        return PluginBlockTypes::register($this->pluginId, $spec, $sources, $lazy);
    }

    /**
     * API 9. Published URL of a lazy asset (assets.lazy) of a block type this plugin registered.
     */
    public function assetUrl(string $slug, string $name): string
    {
        $this->requireCapability('site.read');
        $this->requireApi(9, 'assetUrl');
        return PluginBlockTypes::lazyUrl(TemplateRepository::slug($this->pluginId . '-' . $slug), $name);
    }

    /**
     * @param array{key: string, value: mixed}|null $filter
     * @return list<array<string, mixed>>
     */
    public function blockUsage(string $slug, ?array $filter = null): array
    {
        $this->requireCapability('site.read');
        $own = TemplateRepository::slug($this->pluginId . '-' . $slug);
        $exists = Database::pdo()->prepare('SELECT 1 FROM block_types WHERE slug = ?');
        $exists->execute([$own]);
        return BlockUsage::find($exists->fetchColumn() !== false ? $own : $slug, $filter);
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function publishPlan(array $ids = []): array
    {
        $this->requireCapability('site.read');
        $publisher = new Publisher();
        $want = array_map('intval', $ids);
        $out = [];
        foreach (PageRepository::active() as $page) {
            $id = (int) $page['id'];
            if ($want !== [] && !in_array($id, $want, true)) {
                continue;
            }
            $path = Compiler::outputPath((string) $page['slug']);
            $row = ['page_id' => $id, 'slug' => (string) $page['slug'], 'path' => $path];
            try {
                $html = (new Compiler())->compilePage($id, false);
                $full = $publisher->siteFile($path);
                $row['status'] = $full === null || !is_file($full) ? 'new' : (file_get_contents($full) === $html ? 'unchanged' : 'changed');
            } catch (Throwable $e) {
                $row['status'] = 'error';
                $row['message'] = $e->getMessage();
            }
            $out[] = $row;
        }
        if ($want === []) {
            foreach (GeneratedPages::live() as $doc) {
                $path = Compiler::outputPath($doc['slug']);
                $full = $publisher->siteFile($path);
                $out[] = [
                    'page_id' => 0, 'slug' => $doc['slug'], 'path' => $path,
                    'status' => $full === null || !is_file($full) ? 'new' : (file_get_contents($full) === $doc['html'] ? 'unchanged' : 'changed'),
                ];
            }
        }
        return $out;
    }

    public function taxonomy(string $id): PluginTaxonomy
    {
        $this->requireCapability('site.write');
        if (!PluginTaxonomy::validId($id)) {
            throw new PluginException('Taxonomy id must be lowercase letters, digits and _ (20 at most)');
        }
        $taxonomy = new PluginTaxonomy($this->api, $id);
        $plugin = $this->pluginId;
        // {{page.terms.<id>}} in templates.
        PluginHooks::listen(PluginHooks::COMPILE_CONTEXT, static function (mixed $context) use ($taxonomy, $plugin, $id): mixed {
            if (is_array($context) && isset($context['page']['id']) && (int) $context['page']['id'] > 0) {
                $context['page']['terms'][$id] = $taxonomy->termsFor((int) $context['page']['id']);
            }
            return $context;
        }, 10, $plugin, 'filter');
        return $taxonomy;
    }
}
