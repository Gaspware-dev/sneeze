<?php

declare(strict_types=1);

class Database
{
    private static ?PDO $pdo = null;

    public static function connect(string $dataDir): PDO
    {
        if (self::$pdo !== null) {
            return self::$pdo;
        }

        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0750, true);
        }
        self::protectDataDir($dataDir);

        if (!extension_loaded('pdo_sqlite')) {
            throw new RuntimeException(
                'PHP PDO SQLite driver is not installed. See README — apt install php8.3-sqlite3'
            );
        }

        $path = $dataDir . '/sneeze.db';
        self::$pdo = new PDO('sqlite:' . $path, null, null, [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
            PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
            // Wait for another request's write instead of failing with "database is locked".
            PDO::ATTR_TIMEOUT => 5,
        ]);
        self::migrate(self::$pdo);
        return self::$pdo;
    }

    /** Apache: keep data/ (database, config, backups) private even when mod_rewrite is off. */
    public const DATA_HTACCESS = "# Written by Sneeze. Runtime data is never served over the web.\n"
        . "<IfModule mod_authz_core.c>\n    Require all denied\n</IfModule>\n"
        . "<IfModule !mod_authz_core.c>\n    Order allow,deny\n    Deny from all\n</IfModule>\n";

    private static function protectDataDir(string $dataDir): void
    {
        $file = $dataDir . '/.htaccess';
        if (!is_file($file) && is_writable($dataDir)) {
            @file_put_contents($file, self::DATA_HTACCESS);
        }
    }

    private static function migrate(PDO $pdo): void
    {
        $pdo->exec('PRAGMA foreign_keys = ON');

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS users (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    username TEXT NOT NULL UNIQUE COLLATE NOCASE,
    password_hash TEXT NOT NULL,
    role TEXT NOT NULL DEFAULT 'editor' CHECK(role IN ('admin', 'editor')),
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS sessions (
    id TEXT PRIMARY KEY,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    token_hash TEXT NOT NULL,
    expires_at TEXT NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS audit_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER,
    action TEXT NOT NULL,
    target_path TEXT,
    ip TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS media (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    filename TEXT NOT NULL,
    path TEXT NOT NULL,
    mime TEXT NOT NULL,
    size INTEGER NOT NULL,
    uploaded_by INTEGER REFERENCES users(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS login_attempts (
    ip TEXT PRIMARY KEY,
    attempts INTEGER NOT NULL DEFAULT 0,
    locked_until TEXT
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS templates (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    html TEXT NOT NULL DEFAULT '',
    css TEXT NOT NULL DEFAULT '',
    js TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS block_types (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    category TEXT NOT NULL DEFAULT 'content',
    icon TEXT NOT NULL DEFAULT '■',
    schema_json TEXT NOT NULL DEFAULT '{}',
    html TEXT NOT NULL DEFAULT '',
    css TEXT NOT NULL DEFAULT '',
    js TEXT NOT NULL DEFAULT '',
    is_system INTEGER NOT NULL DEFAULT 0,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS stylesheets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    css TEXT NOT NULL DEFAULT '',
    sort_order INTEGER NOT NULL DEFAULT 0,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS scripts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    js TEXT NOT NULL DEFAULT '',
    placement TEXT NOT NULL DEFAULT 'footer' CHECK(placement IN ('head', 'footer')),
    sort_order INTEGER NOT NULL DEFAULT 0,
    enabled INTEGER NOT NULL DEFAULT 1,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS design_tokens (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    tokens_json TEXT NOT NULL DEFAULT '{}'
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS cms_sources (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    adapter TEXT NOT NULL DEFAULT 'http_json',
    config_json TEXT NOT NULL DEFAULT '{}',
    last_synced_at TEXT,
    last_error TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS pages (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    template_id INTEGER REFERENCES templates(id),
    seo_title TEXT,
    seo_description TEXT NOT NULL DEFAULT '',
    custom_css TEXT NOT NULL DEFAULT '',
    custom_js TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'published')),
    published_at TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_blocks (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    block_type_id INTEGER NOT NULL REFERENCES block_types(id),
    parent_id INTEGER REFERENCES page_blocks(id) ON DELETE CASCADE,
    slot TEXT NOT NULL DEFAULT 'content',
    sort_order INTEGER NOT NULL DEFAULT 0,
    data_json TEXT NOT NULL DEFAULT '{}',
    cms_source_id INTEGER REFERENCES cms_sources(id) ON DELETE SET NULL,
    cms_entry_key TEXT,
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_revisions (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    html TEXT NOT NULL,
    snapshot_json TEXT,
    created_by INTEGER REFERENCES users(id),
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS cms_entries (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    source_id INTEGER NOT NULL REFERENCES cms_sources(id) ON DELETE CASCADE,
    external_id TEXT NOT NULL,
    data_json TEXT NOT NULL DEFAULT '{}',
    synced_at TEXT NOT NULL DEFAULT (datetime('now')),
    UNIQUE(source_id, external_id)
)
SQL);

        $version = (int) $pdo->query('PRAGMA user_version')->fetchColumn();
        if ($version < 3) {
            self::runStep($pdo, 3, static function (): void {
            });
            $version = 3;
        }
        foreach ([4, 5, 6, 7, 8, 9, 10, 11] as $step) {
            if ($version < $step) {
                self::runStep($pdo, $step, static function (PDO $db) use ($step): void {
                    self::{'migrateToV' . $step}($db);
                });
                $version = $step;
            }
        }
        self::ensurePageSocialColumns($pdo);
        self::ensureMediaLibrary($pdo);
        self::ensurePageScheduleColumns($pdo);
        self::ensurePageLanguageColumns($pdo);
        self::ensurePageKindColumns($pdo);
        self::ensureHistoryTables($pdo);
        // Not tied to a user_version step, so it applies whatever order other schema steps land in.
        self::ensurePublishedSlugs($pdo);
        self::ensurePageFolders($pdo);
        self::ensureDeployTables($pdo);
        self::ensureDeployPurpose($pdo);
        ActivityLog::ensureColumns($pdo);
        self::ensureAuthTables($pdo);
        Redirects::ensureTable($pdo);
        Forms::ensureTable($pdo);
        Webhooks::ensureTables($pdo);
        Collaboration::ensureTables($pdo);
        Notifications::ensureTable($pdo);
        PageMeta::ensureTable($pdo);
        UserProfiles::ensureTables($pdo);
        UserPermissions::ensureTable($pdo);
        PasswordReset::ensureTable($pdo);
        Trash::ensureTable($pdo);
        SignedLinks::ensureTable($pdo);
        PublishCache::ensureTable($pdo);
        PluginStore::ensureTable($pdo);
        PluginJobs::ensureTable($pdo);
        PluginUsage::ensureTable($pdo);

        $count = (int) $pdo->query('SELECT COUNT(*) FROM templates')->fetchColumn();
        if ($count === 0) {
            Seed::run($pdo);
        }
        self::ensureSearchBlock($pdo);
        self::ensureHeroVariants($pdo);
        self::ensureStockBlockUpgrades($pdo);
        self::ensureGlobalSections($pdo);
        Seed::ensureFormBlockType($pdo);
        self::ensureCoreBlocks($pdo);

        DesignRepository::ensureChrome();
        ToolchainRepository::ensure();
    }

    /**
     * Run one versioned schema step all or nothing. SQLite DDL and PRAGMA user_version are
     * transactional, so a step that fails half-way leaves the database as it was and the version
     * unchanged, and the next connect starts the step again from the top.
     *
     * @param callable(PDO): void $migrate
     */
    public static function runStep(PDO $pdo, int $version, callable $migrate): void
    {
        $pdo->beginTransaction();
        try {
            $migrate($pdo);
            $pdo->exec('PRAGMA user_version = ' . $version);
            $pdo->commit();
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new RuntimeException('Database upgrade to version ' . $version . ' failed and was rolled back: ' . $e->getMessage(), 0, $e);
        }
    }

    private static function migrateToV4(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS site_chrome (
    id INTEGER PRIMARY KEY CHECK (id = 1),
    header_html TEXT NOT NULL DEFAULT '',
    footer_html TEXT NOT NULL DEFAULT '',
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);

        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        $alters = [
            'header_mode' => "ALTER TABLE pages ADD COLUMN header_mode TEXT NOT NULL DEFAULT 'inherit'",
            'footer_mode' => "ALTER TABLE pages ADD COLUMN footer_mode TEXT NOT NULL DEFAULT 'inherit'",
            'header_html' => "ALTER TABLE pages ADD COLUMN header_html TEXT NOT NULL DEFAULT ''",
            'footer_html' => "ALTER TABLE pages ADD COLUMN footer_html TEXT NOT NULL DEFAULT ''",
            'disabled_stylesheet_ids' => "ALTER TABLE pages ADD COLUMN disabled_stylesheet_ids TEXT NOT NULL DEFAULT '[]'",
            'disabled_script_ids' => "ALTER TABLE pages ADD COLUMN disabled_script_ids TEXT NOT NULL DEFAULT '[]'",
        ];
        foreach ($alters as $name => $sql) {
            if (!isset($cols[$name])) {
                $pdo->exec($sql);
            }
        }
    }

    private static function migrateToV5(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS cms_posts (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    title TEXT NOT NULL,
    slug TEXT NOT NULL UNIQUE,
    body_markdown TEXT NOT NULL DEFAULT '',
    body_html TEXT NOT NULL DEFAULT '',
    excerpt TEXT NOT NULL DEFAULT '',
    featured_image TEXT NOT NULL DEFAULT '',
    author_name TEXT NOT NULL DEFAULT '',
    author_url TEXT NOT NULL DEFAULT '',
    categories_json TEXT NOT NULL DEFAULT '[]',
    tags_json TEXT NOT NULL DEFAULT '[]',
    status TEXT NOT NULL DEFAULT 'draft' CHECK(status IN ('draft', 'published')),
    published_at TEXT,
    seo_title TEXT NOT NULL DEFAULT '',
    seo_description TEXT NOT NULL DEFAULT '',
    og_image TEXT NOT NULL DEFAULT '',
    canonical_url TEXT NOT NULL DEFAULT '',
    robots TEXT NOT NULL DEFAULT 'index,follow',
    created_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
    }

    private static function migrateToV6(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS plugins (
    id TEXT PRIMARY KEY,
    enabled INTEGER NOT NULL DEFAULT 0,
    installed_at TEXT NOT NULL DEFAULT (datetime('now')),
    updated_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS plugin_options (
    plugin_id TEXT NOT NULL,
    option_key TEXT NOT NULL,
    value_json TEXT NOT NULL,
    PRIMARY KEY (plugin_id, option_key)
)
SQL);
    }

    /**
     * Copy leftover built-in CMS rows into plugin_options for plugin id "cms".
     * Tables and page_blocks columns stay. Skip when that plugin already has posts.
     */
    private static function migrateToV7(PDO $pdo): void
    {
        if (!self::tableExists($pdo, 'plugin_options')) {
            return;
        }
        $exists = $pdo->query(
            "SELECT 1 FROM plugin_options WHERE plugin_id = 'cms' AND option_key = 'posts' LIMIT 1"
        )->fetch();
        if ($exists) {
            return;
        }

        $postCount = self::tableCount($pdo, 'cms_posts');
        $sourceCount = self::tableCount($pdo, 'cms_sources');
        $entryCount = self::tableCount($pdo, 'cms_entries');
        if ($postCount === 0 && $sourceCount === 0 && $entryCount === 0) {
            return;
        }

        $posts = [];
        $maxPostId = 0;
        if ($postCount > 0) {
            foreach ($pdo->query('SELECT * FROM cms_posts ORDER BY id') as $row) {
                $id = (int) $row['id'];
                $maxPostId = max($maxPostId, $id);
                $posts[] = [
                    'id' => $id,
                    'title' => (string) $row['title'],
                    'slug' => (string) $row['slug'],
                    'body_markdown' => (string) ($row['body_markdown'] ?? ''),
                    'body_html' => (string) ($row['body_html'] ?? ''),
                    'excerpt' => (string) ($row['excerpt'] ?? ''),
                    'featured_image' => (string) ($row['featured_image'] ?? ''),
                    'author_name' => (string) ($row['author_name'] ?? ''),
                    'author_url' => (string) ($row['author_url'] ?? ''),
                    'categories' => Json::decodeArray($row['categories_json'] ?? '[]'),
                    'tags' => Json::decodeArray($row['tags_json'] ?? '[]'),
                    'status' => (string) ($row['status'] ?? 'draft'),
                    'published_at' => $row['published_at'],
                    'seo_title' => (string) ($row['seo_title'] ?? ''),
                    'seo_description' => (string) ($row['seo_description'] ?? ''),
                    'og_image' => (string) ($row['og_image'] ?? ''),
                    'canonical_url' => (string) ($row['canonical_url'] ?? ''),
                    'robots' => (string) ($row['robots'] ?? ''),
                    'created_at' => (string) ($row['created_at'] ?? ''),
                    'updated_at' => (string) ($row['updated_at'] ?? ''),
                ];
            }
        }

        $sources = [];
        $maxSourceId = 0;
        if ($sourceCount > 0) {
            foreach ($pdo->query('SELECT * FROM cms_sources ORDER BY id') as $row) {
                $id = (int) $row['id'];
                $maxSourceId = max($maxSourceId, $id);
                $sources[] = [
                    'id' => $id,
                    'name' => (string) $row['name'],
                    'adapter' => (string) $row['adapter'],
                    'config' => Json::object($row['config_json'] ?? '{}'),
                    'last_synced_at' => $row['last_synced_at'],
                    'last_error' => $row['last_error'],
                ];
            }
        }

        $entries = [];
        if ($entryCount > 0) {
            foreach ($pdo->query('SELECT * FROM cms_entries ORDER BY source_id, external_id') as $row) {
                $entries[] = [
                    'source_id' => (int) $row['source_id'],
                    'external_id' => (string) $row['external_id'],
                    'data' => Json::object($row['data_json'] ?? '{}'),
                    'synced_at' => (string) ($row['synced_at'] ?? ''),
                ];
            }
        }

        if (self::tableExists($pdo, 'page_blocks')) {
            $blocks = $pdo->query(
                'SELECT id, data_json, cms_source_id, cms_entry_key FROM page_blocks WHERE cms_source_id IS NOT NULL'
            );
            $update = $pdo->prepare('UPDATE page_blocks SET data_json = ? WHERE id = ?');
            foreach ($blocks as $row) {
                $data = Json::object($row['data_json'] ?? '{}');
                $data['_cms'] = [
                    'source_id' => (int) $row['cms_source_id'],
                    'entry_key' => $row['cms_entry_key'] !== null ? (string) $row['cms_entry_key'] : null,
                ];
                $update->execute([Json::encode($data), (int) $row['id']]);
            }
        }

        self::putPluginOption($pdo, 'cms', 'posts', $posts);
        self::putPluginOption($pdo, 'cms', 'sources', $sources);
        self::putPluginOption($pdo, 'cms', 'entries', $entries);
        self::putPluginOption($pdo, 'cms', 'next_post_id', $maxPostId > 0 ? $maxPostId + 1 : 1);
        self::putPluginOption($pdo, 'cms', 'next_source_id', $maxSourceId > 0 ? $maxSourceId + 1 : 1);
    }

    /**
     * Publish snapshots also keep the page's draft (settings and block tree) so a
     * rollback can restore it. Older revisions keep a NULL snapshot.
     */
    private static function migrateToV10(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(page_revisions)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['snapshot_json'])) {
            $pdo->exec('ALTER TABLE page_revisions ADD COLUMN snapshot_json TEXT');
        }
    }

    private static function migrateToV8(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['archived_at'])) {
            $pdo->exec('ALTER TABLE pages ADD COLUMN archived_at TEXT');
        }
    }

    /**
     * Navigation settings column, plus an upgrade of the stock header and
     * base template CSS so existing sites get the menu with subitems. Headers
     * or CSS the user has edited are left alone.
     */
    private static function migrateToV9(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(site_chrome)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['nav_json'])) {
            $pdo->exec("ALTER TABLE site_chrome ADD COLUMN nav_json TEXT NOT NULL DEFAULT ''");
        }

        $header = $pdo->query('SELECT header_html FROM site_chrome WHERE id = 1')->fetchColumn();
        if (is_string($header) && trim($header) === trim(Seed::legacyHeaderV8())) {
            $pdo->prepare('UPDATE site_chrome SET header_html = ? WHERE id = 1')->execute([Seed::defaultHeader()]);
        }

        $rows = $pdo->query("SELECT id, css FROM templates WHERE slug = 'base'")->fetchAll();
        foreach ($rows as $row) {
            $css = (string) $row['css'];
            $legacy = Seed::legacyNavCssV8();
            if (str_contains($css, $legacy) && !str_contains($css, '.site-nav__list')) {
                $pdo->prepare('UPDATE templates SET css = ? WHERE id = ?')
                    ->execute([str_replace($legacy, Seed::navCss(), $css), $row['id']]);
            }
        }
    }

    /**
     * Header and footer layout presets. Sites still on the stock header or
     * footer move to the matching preset; edited HTML stays in HTML mode.
     * Layout settings already saved are kept.
     */
    private static function migrateToV11(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(site_chrome)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['layout_json'])) {
            $pdo->exec("ALTER TABLE site_chrome ADD COLUMN layout_json TEXT NOT NULL DEFAULT ''");
        }

        $row = $pdo->query('SELECT header_html, footer_html, layout_json FROM site_chrome WHERE id = 1')->fetch();
        if (!$row || trim((string) $row['layout_json']) !== '') {
            return;
        }
        $header = trim((string) $row['header_html']);
        $footer = trim((string) $row['footer_html']);
        $layout = ChromeLayouts::defaults();
        $stockHeaders = [trim(Seed::defaultHeader()), trim(Seed::legacyHeaderV8())];
        $layout['header']['source'] = in_array($header, $stockHeaders, true) ? 'preset' : 'html';
        $layout['footer']['source'] = $footer === trim(Seed::defaultFooter()) ? 'preset' : 'html';
        $pdo->prepare('UPDATE site_chrome SET layout_json = ? WHERE id = 1')->execute([Json::encode($layout)]);
    }

    /**
     * Adds the Search block to sites created before it existed. Not tied to a user_version step.
     */
    private static function ensureSearchBlock(PDO $pdo): void
    {
        $has = $pdo->prepare('SELECT 1 FROM block_types WHERE slug = ?');
        $has->execute(['search']);
        if ($has->fetchColumn() !== false) {
            return;
        }
        $type = Seed::searchBlockType();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
        )->execute([
            $type['name'], $type['slug'], $type['category'], $type['icon'],
            Json::encode($type['schema']), $type['html'], $type['css'], $type['js'], $now, $now,
        ]);
    }

    /**
     * Add core block types (CoreBlocks) that an install created before them lacks.
     * Existing slugs are never touched, so edits to a block survive. Runs on every connect.
     */
    private static function ensureCoreBlocks(PDO $pdo): void
    {
        $have = $pdo->query('SELECT slug FROM block_types')->fetchAll(PDO::FETCH_COLUMN);
        $now = date('Y-m-d H:i:s');
        foreach (CoreBlocks::types() as $type) {
            if (in_array($type['slug'], $have, true)) {
                continue;
            }
            $pdo->prepare(
                'INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
            )->execute([
                $type['name'], $type['slug'], $type['category'], $type['icon'],
                Json::encode($type['schema']), $type['html'], $type['css'], $type['js'], $now, $now,
            ]);
        }
    }

    /**
     * Global sections: pages.kind separates the hidden pages that hold a reusable block tree
     * ('global') from real pages ('page'), and the system Global section block type is the
     * reference a page places. Runs on every connect; no user_version step.
     */
    private static function ensureGlobalSections(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['kind'])) {
            $pdo->exec("ALTER TABLE pages ADD COLUMN kind TEXT NOT NULL DEFAULT 'page'");
        }
        $has = $pdo->prepare('SELECT 1 FROM block_types WHERE slug = ?');
        $has->execute([GlobalSections::TYPE_SLUG]);
        if ($has->fetchColumn() !== false) {
            return;
        }
        $type = Seed::globalSectionBlockType();
        $now = date('Y-m-d H:i:s');
        $pdo->prepare(
            'INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system, created_at, updated_at)
             VALUES (?, ?, ?, ?, ?, ?, ?, ?, 1, ?, ?)'
        )->execute([
            $type['name'], $type['slug'], $type['category'], $type['icon'],
            Json::encode($type['schema']), $type['html'], $type['css'], $type['js'], $now, $now,
        ]);
    }

    /**
     * Give an untouched stock Hero its Style and Layout variants. A Hero someone edited
     * (different HTML or CSS) is left alone. Runs on every connect; no user_version step.
     */
    private static function ensureHeroVariants(PDO $pdo): void
    {
        $row = $pdo->query("SELECT id, schema_json, html, css FROM block_types WHERE slug = 'hero' AND is_system = 1")->fetch();
        if (!$row || str_contains((string) $row['schema_json'], '"variants"')) {
            return;
        }
        $legacyHtml = <<<'HTML'
<section class="hero">
  {{#if image}}<div class="hero__media"><img src="{{image}}" alt="" decoding="async"></div>{{/if}}
  <div class="hero__inner wrap">
    <h1>{{title}}</h1>
    {{#if subtitle}}<div class="lede">{{{subtitle}}}</div>{{/if}}
    {{#if button_label}}<a class="btn" href="{{button_url}}">{{button_label}}</a>{{/if}}
  </div>
</section>
HTML;
        $legacyCss = <<<'CSS'
.hero { position: relative; padding: 4.5rem 0 4rem; background: var(--color-white); overflow: hidden; }
.hero__media { position: absolute; inset: 0; }
.hero__media img { width: 100%; height: 100%; object-fit: cover; opacity: .28; }
.hero__inner { position: relative; max-width: 40rem; margin-left: auto; margin-right: auto; text-align: center; }
.hero .btn { margin-top: .5rem; }
CSS;
        if (trim((string) $row['html']) !== trim($legacyHtml) || trim((string) $row['css']) !== trim($legacyCss)) {
            return;
        }
        foreach (Seed::blockTypes() as $type) {
            if ($type['slug'] === 'hero') {
                $pdo->prepare('UPDATE block_types SET schema_json = ?, html = ?, css = ? WHERE id = ?')
                    ->execute([Json::encode($type['schema']), $type['html'], $type['css'], $row['id']]);
            }
        }
    }

    /**
     * Bring untouched stock blocks up to their current definition (new variants, fixed markup).
     * A block counts as untouched when md5(trim(html) . "\n" . trim(css)) matches a version shipped
     * earlier; anything someone edited is left alone. Runs on every connect; no user_version step.
     */
    private static function ensureStockBlockUpgrades(PDO $pdo): void
    {
        $shipped = [
            'columns' => '208815c9a2d1a24a5ff495938e1827ce',
            'spacer' => 'a2b442d39a9be8046307c235404c6408',
            'button' => 'a73b66b0438a42b34ed4ddc5d92203ae',
            'buttons' => 'fb3a1dfc083eea197bacdeb2b9b4cb3a',
            'group' => 'd80b2367ca26ef70b0954887763f811a',
            'separator' => 'f80ea1c79136b13e3647e0dd817d6c57',
            'cover' => '23e4ec8258afddc9eedd4a933905ef96',
            'media-text' => 'd08e5cc65777054a4e30674ced4f88aa',
            'hero' => ['4e7e71b52b37774650eb84d80d587c30', 'bc4173ba1512781b2a772e9e1df3ac94'],
            'table' => '9efb2f53894890486d274ccac0827dc1',
            'richtext' => '6fb87d196db0c347e9b15923f8b5aa9d',
            'form' => 'eef93c8f38cf7383c3256c9891aa7e5e',
            'contact' => 'e88ba87b8403692cc527913cef386258',
            // Gallery before the lightbox got captions, arrows and a counter.
            'gallery' => '0fd6feefcb5aa2624e6535ca9c145df2',
        ];
        // Definitions shipped up to 2.1.0 before the block overhaul (shared tokens, hooks, more variants).
        $before21 = [
            'hero' => 'c83bfc2079b1c3ffebe06777ca871cb5',
            'heading' => '8fa3a7d3af2763fedd5d52edd259b21d',
            'richtext' => 'b0c319d11f77694f8fc3cb9fd141d37d',
            'image' => '5b6dbda4e0ffad49560add7bcf783917',
            'columns' => 'd1fa4f45d9a114102bb2803d351de285',
            'quote' => '428b3ceda41be6439431b22cb30c5a42',
            'cta' => '832eb4fb38c09af08bec39037405d136',
            'search' => '28a5913c48ae20966be84e2c08c96777',
            'spacer' => '76308e608912866fd978de8af282e34a',
            'html' => '687dec1c30415cc2f0d9617d32614361',
            'form' => '9a55efcc4897e24cb06788acf30f227d',
            'button' => '8ce5b32b3c623d549172f168fa5ab744',
            'buttons' => 'fb3a1dfc083eea197bacdeb2b9b4cb3a',
            'group' => '333a71f82f8920f838f66a5bedf1fc41',
            'list' => '6071db473bb17c0d08ebb484173bf29c',
            'separator' => '637e32e908eb986389a4fdcc77a63d8f',
            'section-heading' => 'dbd0f2153252fc9dc571677a80b7b8ba',
            'code' => '618d30ede84bed419185af4db6d4e1f0',
            'table' => '76f843d344a9884d154edc059606b18d',
            'video' => 'b9f21af6cbe0a89d79b3fa89909162bf',
            'audio' => '7668ddeed2aeba0206670bd930f4ba02',
            'embed' => 'b4939c1afcc9af88e74a3609b58e4733',
            'cookie-consent' => 'b12859d8b267bb7641ebb44df0795475',
            'cover' => '0a5f23d62ba1a6e7690a650ab775bfa8',
            'gallery' => 'c1da9147e3f8a2ecc28cc9872401f7bf',
            'accordion' => 'fae7f96010600be52ad42978f528862d',
            'accordion-item' => '4189689abd8657f6580f44dcbf47eb57',
            'privacy' => '32a8bcc7c56d4e95299e37c2bf5504f0',
            'tabs' => '17967064b2763fea77a54c297cc96b3b',
            'tab' => '4a07055cdb6a7438bb3fb1b650d8c843',
            'cards' => 'a5a147ea400e52c3b0a366df4d114320',
            'card' => 'e1dc30d65018cd153bc5a99dbdaa0987',
            'callout' => '5f55a11338f30d49ffe620c9bfac227a',
            'media-text' => 'd134f1c652740712207cb214061ba3bd',
            'contact' => '8871bf371d2cf9ea843dbe2ca563ef85',
            'global-section' => '68b329da9893e34099c7d8ad5cb9c940',
        ];
        foreach ($before21 as $slug => $hash) {
            $shipped[$slug] = array_values(array_unique([...(array) ($shipped[$slug] ?? []), $hash]));
        }
        $current = null;
        $rows = $pdo->query("SELECT id, slug, html, css FROM block_types WHERE is_system = 1 AND slug IN ('" . implode("','", array_keys($shipped)) . "')")->fetchAll();
        foreach ($rows as $row) {
            if (!in_array(md5(trim((string) $row['html']) . "\n" . trim((string) $row['css'])), (array) $shipped[$row['slug']], true)) {
                continue;
            }
            $current ??= array_column(array_merge(Seed::blockTypes(), CoreBlocks::types(), [Seed::formBlockType()]), null, 'slug');
            $type = $current[$row['slug']] ?? null;
            if ($type === null) {
                continue;
            }
            $pdo->prepare('UPDATE block_types SET schema_json = ?, html = ?, css = ?, js = ?, updated_at = ? WHERE id = ?')
                ->execute([Json::encode($type['schema']), $type['html'], $type['css'], $type['js'] ?? '', date('Y-m-d H:i:s'), $row['id']]);
        }
        // Cookie consent script from before window.sneeze.consent (API 7): refresh it when nobody edited it.
        $consent = $pdo->query("SELECT id, js FROM block_types WHERE is_system = 1 AND slug = 'cookie-consent'")->fetch();
        if ($consent && md5(trim((string) $consent['js'])) === 'e54d49991238ddecfc2a5e22d2e2d69e') {
            foreach (CoreBlocks::types() as $type) {
                if ($type['slug'] === 'cookie-consent') {
                    $pdo->prepare('UPDATE block_types SET js = ?, updated_at = ? WHERE id = ?')->execute([$type['js'] ?? '', date('Y-m-d H:i:s'), $consent['id']]);
                }
            }
        }
    }

    /**
     * Per-page social and indexing fields. Added by column check rather than a
     * user_version step, so it is safe to run on every connect and does not
     * compete with other schema versions.
     */
    private static function ensurePageSocialColumns(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        $alters = [
            'og_title' => "ALTER TABLE pages ADD COLUMN og_title TEXT NOT NULL DEFAULT ''",
            'og_image' => "ALTER TABLE pages ADD COLUMN og_image TEXT NOT NULL DEFAULT ''",
            'og_image_alt' => "ALTER TABLE pages ADD COLUMN og_image_alt TEXT NOT NULL DEFAULT ''",
            'canonical_url' => "ALTER TABLE pages ADD COLUMN canonical_url TEXT NOT NULL DEFAULT ''",
            'noindex' => 'ALTER TABLE pages ADD COLUMN noindex INTEGER NOT NULL DEFAULT 0',
            'schema_json' => "ALTER TABLE pages ADD COLUMN schema_json TEXT NOT NULL DEFAULT ''",
        ];
        foreach ($alters as $name => $sql) {
            if (!isset($cols[$name])) {
                $pdo->exec($sql);
            }
        }
    }

    /** Scheduled publish/unpublish times (UTC, 'Y-m-d H:i:s'). See Scheduler. */
    private static function ensurePageScheduleColumns(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        foreach (['publish_at', 'unpublish_at'] as $name) {
            if (!isset($cols[$name])) {
                $pdo->exec("ALTER TABLE pages ADD COLUMN {$name} TEXT");
            }
        }
    }

    /**
     * Media Manager: metadata columns on media, folders, and tags. Column and table checks
     * rather than a user_version step, so it is safe on every connect. Width, height, and the
     * content hash of older rows are filled later by MediaStore::backfillMeta(), which needs
     * the configured upload folder.
     */
    private static function ensureMediaLibrary(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS media_folders (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    name TEXT NOT NULL,
    parent_id INTEGER,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS media_tags (
    media_id INTEGER NOT NULL REFERENCES media(id) ON DELETE CASCADE,
    tag TEXT NOT NULL COLLATE NOCASE,
    PRIMARY KEY (media_id, tag)
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS media_tags_tag ON media_tags(tag)');
        // Things a plugin keeps outside pages (a podcast episode, say) that use a file, so usage and deletes see them.
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS media_refs (
    ref TEXT NOT NULL,
    media_id INTEGER NOT NULL REFERENCES media(id) ON DELETE CASCADE,
    plugin_id TEXT NOT NULL DEFAULT '',
    label TEXT NOT NULL DEFAULT '',
    PRIMARY KEY (ref, media_id)
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS media_refs_media ON media_refs(media_id)');

        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(media)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        $alters = [
            'title' => "ALTER TABLE media ADD COLUMN title TEXT NOT NULL DEFAULT ''",
            'alt' => "ALTER TABLE media ADD COLUMN alt TEXT NOT NULL DEFAULT ''",
            'caption' => "ALTER TABLE media ADD COLUMN caption TEXT NOT NULL DEFAULT ''",
            'folder_id' => 'ALTER TABLE media ADD COLUMN folder_id INTEGER',
            'width' => 'ALTER TABLE media ADD COLUMN width INTEGER',
            'height' => 'ALTER TABLE media ADD COLUMN height INTEGER',
            'sha1' => 'ALTER TABLE media ADD COLUMN sha1 TEXT',
            'updated_at' => 'ALTER TABLE media ADD COLUMN updated_at TEXT',
            'focal_x' => 'ALTER TABLE media ADD COLUMN focal_x REAL',
            'focal_y' => 'ALTER TABLE media ADD COLUMN focal_y REAL',
            'crops' => 'ALTER TABLE media ADD COLUMN crops TEXT',
        ];
        foreach ($alters as $name => $sql) {
            if (!isset($cols[$name])) {
                $pdo->exec($sql);
            }
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS media_folder ON media(folder_id)');
        $pdo->exec('CREATE INDEX IF NOT EXISTS media_sha1 ON media(sha1)');
    }

    /**
     * Multilingual sites: pages.lang is the page's language code ('' follows the default language)
     * and pages.translation_group ties the versions of one page together. Added by column check
     * so it does not compete with other schema versions.
     */
    /**
     * pages.plugin_kind labels a page a plugin owns ("cms.post"); '' is an ordinary page. slug_locked stops the
     * studio renaming a page whose address a plugin fixes. Added by column check, not by a user_version step.
     */
    private static function ensurePageKindColumns(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['plugin_kind'])) {
            $pdo->exec("ALTER TABLE pages ADD COLUMN plugin_kind TEXT NOT NULL DEFAULT ''");
        }
        if (!isset($cols['slug_locked'])) {
            $pdo->exec('ALTER TABLE pages ADD COLUMN slug_locked INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_pages_plugin_kind ON pages (plugin_kind)');
    }

    private static function ensurePageLanguageColumns(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['lang'])) {
            $pdo->exec("ALTER TABLE pages ADD COLUMN lang TEXT NOT NULL DEFAULT ''");
        }
        if (!isset($cols['translation_group'])) {
            $pdo->exec('ALTER TABLE pages ADD COLUMN translation_group INTEGER');
        }
    }

    /**
     * Version history extras, added by column/table check like the page social fields:
     * a name and a pin on each published version, and server-side draft checkpoints.
     */
    private static function ensureHistoryTables(PDO $pdo): void
    {
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(page_revisions)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['label'])) {
            $pdo->exec("ALTER TABLE page_revisions ADD COLUMN label TEXT NOT NULL DEFAULT ''");
        }
        if (!isset($cols['pinned'])) {
            $pdo->exec('ALTER TABLE page_revisions ADD COLUMN pinned INTEGER NOT NULL DEFAULT 0');
        }
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS draft_checkpoints (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    page_id INTEGER NOT NULL REFERENCES pages(id) ON DELETE CASCADE,
    kind TEXT NOT NULL DEFAULT 'auto',
    label TEXT NOT NULL DEFAULT '',
    snapshot_json TEXT NOT NULL,
    snapshot_hash TEXT NOT NULL,
    created_by INTEGER REFERENCES users(id) ON DELETE SET NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_draft_checkpoints_page ON draft_checkpoints (page_id, id)');
    }

    /**
     * pages.published_slug records which slug the live HTML file was written under, so a
     * renamed page can clean up its old file on the next publish. page_redirects holds old
     * slugs that keep a small redirect page pointing at the page's current address.
     * page_id has no foreign key on purpose: unpublishing a deleted page still needs the rows
     * to remove its redirect files, and Publisher drops them afterwards.
     */
    /** pages.folder groups pages in the Pages list; '' means no folder. Studio-only, never published. */
    private static function ensurePageFolders(PDO $pdo): void
    {
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            if ($col['name'] === 'folder') {
                return;
            }
        }
        $pdo->exec("ALTER TABLE pages ADD COLUMN folder TEXT NOT NULL DEFAULT ''");
    }

    private static function ensurePublishedSlugs(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS page_redirects (
    slug TEXT PRIMARY KEY,
    page_id INTEGER NOT NULL,
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $cols = [];
        foreach ($pdo->query('PRAGMA table_info(pages)')->fetchAll() as $col) {
            $cols[$col['name']] = true;
        }
        if (!isset($cols['published_slug'])) {
            $pdo->exec('ALTER TABLE pages ADD COLUMN published_slug TEXT');
            // Pages published before this column existed were written under their current slug.
            $pdo->exec('UPDATE pages SET published_slug = slug WHERE published_at IS NOT NULL AND archived_at IS NULL');
        }
    }

    /**
     * Deploy targets, the files each one last received, and the deploy log. Created on connect,
     * not by a user_version step, so it does not compete with other schema changes.
     */
    private static function ensureDeployTables(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS deploy_targets (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    type TEXT NOT NULL,
    name TEXT NOT NULL,
    enabled INTEGER NOT NULL DEFAULT 1,
    auto INTEGER NOT NULL DEFAULT 0,
    config_json TEXT NOT NULL DEFAULT '{}',
    secrets_enc TEXT NOT NULL DEFAULT '',
    created_at TEXT NOT NULL DEFAULT (datetime('now'))
)
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS deploy_files (
    target_id INTEGER NOT NULL,
    path TEXT NOT NULL,
    sha1 TEXT NOT NULL,
    size INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY (target_id, path)
)
SQL);
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS deploy_log (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    target_id INTEGER,
    target_name TEXT NOT NULL DEFAULT '',
    type TEXT NOT NULL DEFAULT '',
    status TEXT NOT NULL,
    trigger TEXT NOT NULL DEFAULT 'manual',
    user_id INTEGER,
    uploaded INTEGER NOT NULL DEFAULT 0,
    deleted INTEGER NOT NULL DEFAULT 0,
    skipped INTEGER NOT NULL DEFAULT 0,
    failed INTEGER NOT NULL DEFAULT 0,
    message TEXT NOT NULL DEFAULT '',
    details_json TEXT NOT NULL DEFAULT '{}',
    started_at TEXT NOT NULL,
    finished_at TEXT NOT NULL
)
SQL);
    }

    /** deploy_targets.purpose: 'site' pushes the published site, 'backup' receives scheduled backup zips. */
    private static function ensureDeployPurpose(PDO $pdo): void
    {
        $cols = array_column($pdo->query('PRAGMA table_info(deploy_targets)')->fetchAll(), 'name');
        if (!in_array('purpose', $cols, true)) {
            $pdo->exec("ALTER TABLE deploy_targets ADD COLUMN purpose TEXT NOT NULL DEFAULT 'site'");
        }
    }

    private static function tableExists(PDO $pdo, string $table): bool
    {
        $stmt = $pdo->prepare("SELECT 1 FROM sqlite_master WHERE type = 'table' AND name = ?");
        $stmt->execute([$table]);
        return (bool) $stmt->fetch();
    }

    private static function tableCount(PDO $pdo, string $table): int
    {
        if (!self::tableExists($pdo, $table)) {
            return 0;
        }
        return (int) $pdo->query('SELECT COUNT(*) FROM ' . $table)->fetchColumn();
    }

    private static function putPluginOption(PDO $pdo, string $pluginId, string $key, mixed $value): void
    {
        $pdo->prepare(
            'INSERT INTO plugin_options (plugin_id, option_key, value_json) VALUES (?, ?, ?)
             ON CONFLICT(plugin_id, option_key) DO UPDATE SET value_json = excluded.value_json'
        )->execute([$pluginId, $key, Json::encode($value)]);
    }

    /**
     * Drop the shared connection so the database file can be replaced (site restore).
     */
    public static function disconnect(): void
    {
        self::$pdo = null;
    }

    public static function pdo(): PDO
    {
        if (self::$pdo === null) {
            throw new RuntimeException('Database not connected');
        }
        return self::$pdo;
    }

    /**
     * Two-factor columns, recovery codes and API tokens. Runs on every connect rather than as a
     * user_version step, so it does not compete with other schema changes.
     */
    private static function ensureAuthTables(PDO $pdo): void
    {
        $have = array_column($pdo->query('PRAGMA table_info(users)')->fetchAll(), 'name');
        foreach (
            [
                'totp_secret' => 'TEXT',
                'totp_pending' => 'TEXT',
                'totp_enabled_at' => 'TEXT',
                'totp_last_step' => 'INTEGER NOT NULL DEFAULT 0',
            ] as $column => $type
        ) {
            if (!in_array($column, $have, true)) {
                $pdo->exec("ALTER TABLE users ADD COLUMN {$column} {$type}");
            }
        }
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS recovery_codes (
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    user_id INTEGER NOT NULL REFERENCES users(id) ON DELETE CASCADE,
    code_hash TEXT NOT NULL,
    used_at TEXT
)
SQL);
        $pdo->exec('CREATE INDEX IF NOT EXISTS idx_recovery_codes_user ON recovery_codes(user_id)');
        ApiTokens::ensureTable($pdo);
    }
}
