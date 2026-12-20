<?php

declare(strict_types=1);

/**
 * Discovers, boots, installs, and dispatches plugins.
 *
 * User plugins live in data/plugins/{id} and survive self-update.
 * Bundled plugins live in plugins/{id}. A user copy with the same id wins.
 * Disabled plugins are not loaded. Boot errors are stored on the record
 * and do not stop other plugins.
 */
class Plugins
{
    /** @var list<string> */
    public const ASSET_EXTENSIONS = ['css', 'js', 'map', 'png', 'jpg', 'jpeg', 'gif', 'webp', 'svg', 'woff2', 'json'];

    private const MAX_ZIP_BYTES = 20971520;

    private const MAX_UNPACKED_BYTES = 31457280;

    private static bool $booted = false;

    /**
     * @var array<string, array<string, mixed>>
     */
    private static array $records = [];

    /**
     * @var array<string, array{plugin: string, handler: callable, admin: bool, stream: bool}>
     */
    private static array $routes = [];

    /**
     * Strip the front-controller directory from a request path.
     * Paths such as /plugin-assets/example/panel.js keep their file name:
     * the built-in server reports that URL as SCRIPT_NAME.
     */
    public static function normalizeUri(string $uri, string $scriptName): string
    {
        $uri = parse_url($uri, PHP_URL_PATH) ?: '/';
        $scriptName = str_replace('\\', '/', $scriptName);
        $basePath = '';
        if (str_ends_with($scriptName, '/index.php') || str_ends_with($scriptName, '/router.php')) {
            $basePath = rtrim(str_replace('\\', '/', dirname($scriptName)), '/');
        }
        if ($basePath !== '' && $basePath !== '/' && str_starts_with($uri, $basePath)) {
            $uri = substr($uri, strlen($basePath)) ?: '/';
        }
        // index.php/... addresses (no URL rewriting) route like the rewritten ones.
        if ($uri === '/index.php' || str_starts_with($uri, '/index.php/')) {
            $uri = substr($uri, strlen('/index.php')) ?: '/';
        }
        $uri = '/' . trim($uri, '/');
        if ($uri !== '/') {
            $uri = rtrim($uri, '/');
        }
        return $uri;
    }

    public static function boot(): void
    {
        if (self::$booted) {
            return;
        }
        self::$booted = true;
        self::discoverAndBoot();
    }

    public static function reboot(): void
    {
        self::$booted = false;
        self::$records = [];
        self::$routes = [];
        PluginHooks::reset();
        PageMeta::reset();
        UserProfiles::reset();
        UserPermissions::reset();
        PluginJobs::reset();
        self::$licenseVerifiers = [];
        self::$healthChecks = [];
        PageRepository::forgetPrefixes();
        PageKinds::reset();
        Starter::resetPlugins();
        Deploy::resetPlugins();
        NavDestinations::reset();
        GeneratedPages::reset();
        PluginBlockTypes::reset();
        PluginListColumns::reset();
        self::boot();
    }

    public static function reset(): void
    {
        self::$booted = false;
        self::$records = [];
        self::$routes = [];
        PluginHooks::reset();
        PageMeta::reset();
        UserProfiles::reset();
        UserPermissions::reset();
        PluginJobs::reset();
        PageRepository::forgetPrefixes();
        PageKinds::reset();
        Starter::resetPlugins();
        Deploy::resetPlugins();
        NavDestinations::reset();
        GeneratedPages::reset();
        PluginBlockTypes::reset();
        PluginListColumns::reset();
    }

    /**
     * @param array{name?: string, tmp_name?: string, error?: int, size?: int} $file
     * @return array<string, mixed>
     */
    public static function installZip(array $file): array
    {
        if (!class_exists('ZipArchive')) {
            throw new PluginException('PHP zip extension is required to install a plugin');
        }
        $error = (int) ($file['error'] ?? UPLOAD_ERR_NO_FILE);
        if ($error !== UPLOAD_ERR_OK) {
            throw new PluginException('Upload failed');
        }
        $tmp = (string) ($file['tmp_name'] ?? '');
        $name = (string) ($file['name'] ?? '');
        if ($tmp === '' || !is_file($tmp)) {
            throw new PluginException('Upload missing');
        }
        if (!str_ends_with(strtolower($name), '.zip')) {
            throw new PluginException('Only .zip files are accepted');
        }
        $size = (int) ($file['size'] ?? filesize($tmp) ?: 0);
        return self::installZipFile($tmp, $size);
    }

    /**
     * Install a plugin from a zip already on disk (upload or marketplace download).
     *
     * @return array<string, mixed>
     */
    public static function installZipFile(string $tmp, int $size, ?string $expectId = null): array
    {
        if ($size < 30 || $size > self::MAX_ZIP_BYTES) {
            throw new PluginException('Zip size out of range');
        }

        $zip = new ZipArchive();
        if ($zip->open($tmp) !== true) {
            throw new PluginException('Could not open zip archive');
        }
        $unpacked = 0;
        for ($i = 0; $i < $zip->numFiles; $i++) {
            $entry = $zip->getNameIndex($i);
            if (!is_string($entry) || self::unsafeZipName($entry)) {
                $zip->close();
                throw new PluginException('Zip contains an unsafe path');
            }
            $stat = $zip->statIndex($i);
            $unpacked += (int) ($stat['size'] ?? 0);
            if ($unpacked > self::MAX_UNPACKED_BYTES || $i > 500) {
                $zip->close();
                throw new PluginException('Zip is too large to unpack');
            }
        }

        $extractRoot = Config::dataDir() . '/plugin-install-' . bin2hex(random_bytes(6));
        if (!mkdir($extractRoot, 0750, true) && !is_dir($extractRoot)) {
            $zip->close();
            throw new PluginException('Could not create extract directory');
        }
        try {
            if (!$zip->extractTo($extractRoot)) {
                $zip->close();
                throw new PluginException('Could not extract zip archive');
            }
            $zip->close();
            $packageRoot = self::detectPackageRoot($extractRoot);
            $manifest = PluginManifest::validatePackage($packageRoot);
            $tooOld = self::sneezeVersionError($manifest);
            if ($tooOld !== null) {
                throw new PluginException($tooOld);
            }
            if ($expectId !== null && $manifest['id'] !== $expectId) {
                throw new PluginException("The download is plugin '{$manifest['id']}', not '{$expectId}'");
            }
            $dest = self::userDir() . '/' . $manifest['id'];
            self::replaceTree($packageRoot, $dest);
            $manifest = PluginManifest::parse($dest);
            self::touchInstalled($manifest['id']);
            self::reboot();
            $payload = self::onePayload($manifest['id'], true);
            $payload['warnings'] = self::manifestWarnings($manifest);
            return $payload;
        } finally {
            self::rmTree($extractRoot);
        }
    }

    public static function enable(string $id): array
    {
        self::boot();
        $record = self::record($id);
        if ($record['manifest'] === null) {
            throw new PluginException($record['error'] ?: 'Plugin cannot be enabled');
        }
        $tooOld = self::sneezeVersionError($record['manifest']);
        if ($tooOld !== null) {
            throw new PluginException($tooOld);
        }
        $wasEnabled = !empty($record['enabled']);
        self::remember($id, true);
        self::reboot();
        $record = self::record($id);
        if (!$wasEnabled && !empty($record['booted'])) {
            try {
                self::runLifecycle($record, 'onEnable');
            } catch (Throwable $e) {
                self::remember($id, false);
                self::reboot();
                throw new PluginException('Enable failed: ' . $e->getMessage());
            }
        }
        return self::onePayload($id, true);
    }

    /**
     * Turn a plugin off. Its onDisable hook runs first. A hook that throws
     * does not stop the disable: its message comes back as warning.
     *
     * @return array<string, mixed>
     */
    public static function disable(string $id): array
    {
        self::boot();
        $record = self::record($id);
        $warning = self::runDisableHook($record);
        self::remember($id, false);
        self::reboot();
        $payload = self::onePayload($id, true);
        if ($warning !== null) {
            $payload['warning'] = $warning;
        }
        return $payload;
    }

    /**
     * Remove a plugin's data and keep its files. Runs onDisable (when enabled)
     * and onUninstall, then deletes the plugin's options and its enabled flag,
     * so the plugin is disabled and back to a fresh install.
     *
     * Without $force, a cleanup that cannot run or throws changes nothing and
     * throws PluginCleanupException. With $force, the data core owns is still
     * removed and the reason comes back as warning.
     *
     * @return array{plugin: array<string, mixed>, cleanup: string, warning: string|null}
     */
    public static function uninstall(string $id, bool $force = false): array
    {
        self::boot();
        $record = self::record($id);
        $result = self::cleanup($record, $force);
        self::reboot();
        return [
            'plugin' => self::onePayload($id, true),
            'cleanup' => $result['cleanup'],
            'warning' => $result['warning'],
        ];
    }

    /**
     * Run the uninstall procedure, then delete the plugin directory.
     * Bundled plugins cannot be deleted; use uninstall() to clear their data.
     *
     * @return array{cleanup: string, warning: string|null}
     */
    public static function delete(string $id, bool $force = false): array
    {
        self::boot();
        $record = self::record($id);
        if (($record['origin'] ?? '') !== 'user') {
            throw new PluginException('Cannot delete a bundled plugin');
        }
        $dir = self::userDir() . '/' . $id;
        $root = realpath(self::userDir());
        $real = realpath($dir);
        if ($root === false || $real === false || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            throw new PluginException('Plugin directory is missing');
        }
        $result = self::cleanup($record, $force);
        self::rmTree($real);
        self::reboot();
        return $result;
    }

    /**
     * @param array<string, mixed> $body
     * @return list<array<string, mixed>>
     */
    public static function saveSettings(string $id, array $body): array
    {
        self::boot();
        $record = self::record($id);
        $manifest = $record['manifest'];
        if (!is_array($manifest)) {
            throw new PluginException('Plugin has no valid manifest');
        }
        $api = PluginApi::forPlugin($manifest, (string) $record['directory']);
        foreach ($manifest['settings'] as $field) {
            $key = $field['key'];
            if (!array_key_exists($key, $body)) {
                continue;
            }
            if ($field['type'] === 'secret' && ($body[$key] === '' || $body[$key] === null)) {
                continue;
            }
            $api->setOption($key, self::coerceSetting($field, $body[$key]));
        }
        return self::settingsFor($manifest);
    }

    /**
     * @return array{api_version: int, plugins: list<array<string, mixed>>}
     */
    public static function listPayload(bool $includeSettings): array
    {
        self::boot();
        $plugins = [];
        foreach (self::$records as $id => $_record) {
            $plugins[] = self::onePayload((string) $id, $includeSettings);
        }
        return [
            'api_version' => PluginApi::VERSION,
            'plugins' => $plugins,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public static function referencePayload(): array
    {
        return [
            'api_version' => PluginApi::VERSION,
            'manifest' => PluginManifest::describe(),
            'hooks' => PluginHooks::catalog(),
            'min_api_version' => PluginApi::MIN_VERSION,
            'methods' => PluginApi::reference(),
            'lifecycle' => self::lifecycleReference(),
            'client' => PluginClient::reference(),
            'notes' => [
                'An enabled plugin is trusted PHP running inside Sneeze. Capabilities guard PluginApi. They are not a sandbox.',
                'Install plugins in data/plugins/{id} or upload a zip. That directory survives Update Sneeze. A copy there overrides plugins/{id}.',
                'Studio scripts are ES modules served from plugin-assets/{id}/. The default export is boot(sneeze).',
                'Plugin routes are /api/plugin/{id}/{path}. They require a signed-in user. Requests that are not GET require the studio CSRF header. The handler receives the JSON body, the query, and $_FILES.',
                'A JSON plugin route ends when PHP max_execution_time does, often 30 seconds. sneeze.api has no client timeout. A route with stream: true answers text/event-stream, lifts that limit for the request, and holds one PHP worker until the generator finishes. A reverse proxy can still close the connection. Read it with sneeze.stream.',
                'GET /api/plugins/reference returns this document. Render it for Plugin API documentation.',
                'Sneeze loads plugins written for API ' . PluginApi::MIN_VERSION . ' through ' . PluginApi::VERSION . '. API 2 adds the optional SneezePluginLifecycle interface (onEnable, onDisable, onUninstall). A plugin that implements it should declare "api": 2. API 3 adds the Media Manager (media filters, folders, tags, metadata, replace and delete on PluginApi, the media.updated and media.replaced hooks, sneeze.studio.pickMedia and sneeze.studio.uploadMedia) plus readSiteFile, removeSiteFile, audit, studioUrl, the oldSlugAction argument of publish(), and sneeze.url() in the studio bridge; API 4 adds deployTarget() and the deploy capability for plugins that add a deploy target type; API 5 adds listSiteFiles(), refreshSiteFiles() and the search.entries, llms.entries and scheduler.run hooks (and fixes preview images that repeated the studio address); API 6 adds page kinds, compile and render calls, site services, studio editors, media and images, people and the outside world (each described below and in the method list); API 7 adds generated pages, code-registered block types, form fields and validation, redirect rules, scheduler hooks, a publish dry run, taxonomies, page list columns, responsive images, JSON-LD, plugin health, logging and requirements, studio dialogs and change proposals, rich text editor providers, and what slider style plugins need (select options from a route, block type asset files, block usage, consent, workspace deep links; see the API 7 notes below); API 8 adds starterTheme(), pageKinds() and deployTargets(); API 9 adds multiple selection in sneeze.studio.pickMedia, lazy block assets and file downloads from plugin routes (see the API 9 notes below); every API 1 to 8 plugin keeps working unchanged.',
                'Generated pages (API 7): generatedPages(provider) hands over static pages that have no page row, such as a blog index, tag and archive pages or a paginated list (paginate(items, per_page, base) splits the items; page 1 is at base, the rest at base/page/2). The provider runs on every publish and every scheduler run and returns documents {slug, title, html, description?, lang?, noindex?, weight?, lastmod?, priority?, changefreq?, alternates?, publish_at?, unpublish_at?}. Sneeze writes each one as <slug>.html and adds it to sitemap.xml (with hreflang alternates), search-index.json, llms.txt, the Publish all check and deploys. A document whose publish_at is still ahead stays out, one whose unpublish_at has passed is removed, and the scheduler notices without a page publish. Files of documents the provider stops returning are deleted, only while that plugin is loaded. A slug that is the address of a page is skipped. declareOutput(path) marks any other file a plugin writes with writeSiteFile() as its own: it is deployed, kept out of unused-file cleanups and deleted on uninstall. The result is plain HTML: visitors never load PHP for any of it.',
                'Blocks and forms (API 7): registerBlockType({slug, name, category, icon, schema, css, js, render}) ships a block type in code. It is stored read-only as "<plugin id>-<slug>", render(data, {preview, page, block}) returns its HTML at publish time, and the row is removed on uninstall when no page uses it. The Form block takes extra field types from the forms.fields filter ({type: {html, label?, wrap?}}), checks submissions with forms.validate (messages that stop the submission with status 422) and lets forms.respond add a message and a redirect to the answer. These run inside the public request to /api/forms/submit, the one place a published site may call PHP.',
                'Block schema fields (API 7): a block type schema is {fields: [...], slots: [...]}; each field is {name, label, type, ...}. A select field takes options as plain strings (value and label are the same) or as {value, label} pairs (values are stored as strings). options_route: "<path>" makes the Write tab load the options from the plugin route GET /api/plugin/<plugin id>/<path>, which returns [{value, label}] (strings work too; {options: [...]} is accepted); the tab shows "Loading options…" while it waits, "Nothing to choose from yet." for an empty list, and a message with a Try again button when the route fails, and a stored value that is no longer in the list stays selected as "<value> (not found)" so a failing or changed route never clears the field. The plugin id is the registering plugin (the schema.plugin that registerBlockType() sets); a block type made in the studio names it with a plugin key on the field, for example {name: "slider", type: "select", plugin: "wipe", options_route: "sliders"}. The route is a normal plugin route and must be registered with GET. hidden: true on any field stores the field in the block data but does not draw it, so a plugin panel can set it with sneeze.studio.setField(). These apply to registerBlockType() schemas and to block types made in the studio alike.',
                'Block data (API 7): when a page is saved, from the studio or through saveBlocks(), block data keeps only the keys of the block type schema fields plus Sneeze\'s own _design, _settings, _variants and _cms keys. Any other key is dropped, and a schema field that is missing from the data is stored empty (text and select as "", number as 0). Values are cleaned by field type: text, select and other scalar fields are stored as strings (an array or object becomes ""), number as a number, url and image refuse javascript: addresses, richtext and textarea are sanitized. A plugin that needs to keep a value with a block declares a field for it, hidden: true when the person should not see it.',
                'Block type assets (API 7): the css and js of a registerBlockType() type are added to a page only when the page contains a block of that type, once however many blocks it holds, and are inlined in the page (the studio preview too). assets: {css?: "path", js?: "path"} (files in the plugin folder, with a .css or .js extension) moves them to files: Sneeze writes them to plugin-assets/<plugin id>/<slug>.css and .js in the site folder when the plugin boots (only when the content changed), declares them with declareOutput() so they are deployed and removed on uninstall, and every page that uses the type links them with <link rel="stylesheet" href="..."> in the head and <script src="..." defer> before the end of the body, with a ?v=<hash> that changes with the file so browsers cache it and still pick up a new version. The studio preview inlines the file. Pages that do not use the type do not link the files. The files stay across publishes. Deferred scripts run after the inline scripts of the page, in order.',
                'Media picker (API 9): sneeze.studio.pickMedia({multiple: true, max: 30, type: "image"}) lets the person choose several items: click toggles an item, Shift-click chooses the range from the last item clicked, and Enter or Space on a focused item toggles it. Chosen items are numbered in the order they were chosen and the confirm button shows the count ("Add 3 selected"). The promise resolves an array of items in that order, or null when the dialog is closed without confirming (never an empty array). max stops the choice at that many. Without multiple, pickMedia resolves one item as before.',
                'Lazy block assets (API 9): registerBlockType() assets.lazy is {name: "path"}: .js or .css files in the plugin folder for features only some blocks use, such as a lightbox. Sneeze writes them to plugin-assets/<plugin id>/<block slug>--<name>.js or .css in the site folder (again only when the content changed) and declares them with declareOutput(), so they are deployed, kept and removed on uninstall, but no page links them. assetUrl(slug, name) returns the published URL with a ?v= hash; call it in render() and put the URL in the block markup (for example data-lightbox="..."), and let the block script load it with import() or by adding a script or link element, only when needed. The published site stays static: nothing here runs PHP for visitors. Public event beacons for published pages were considered and not added: a published page must never need PHP, except for form submissions.',
                'File downloads from routes (API 9): a route handler may return download(bytes, filename, contentType) or downloadFile(path, filename, contentType). Sneeze sends Content-Type, Content-Disposition: attachment, X-Content-Type-Options: nosniff and Cache-Control: private, no-store. download() holds the bytes in memory (up to 32 MB). downloadFile() reads in 64 KB chunks (up to 512 MB) and only accepts a file inside the plugin folder, one created with tempFile() (deleted after sending) or a library original returned by mediaFile() in the same request (never deleted), so a route cannot send arbitrary files. Uploads already arrive in the route\'s $files argument. Downloads need a signed-in user like any route, and do not work on signed (public link) routes.',
                'Library file access (API 9): mediaFile(id) returns a readable absolute path to the current original of a library item, whether or not it has been published. readSiteFile() only sees published copies and refuses files over 5 MB; mediaFile() has neither limit, so a plugin can pack videos and large photos, for example an export that adds every item a slider uses with ZipArchive::addFile(). Copy or stream the file, never load it whole. Pass the path to downloadFile() in the same request to send one library file directly (the 512 MB limit applies; the original is never deleted). The path is read-only by contract: never write to, move or delete it; use replaceMedia() and deleteMedia(). Unknown ids throw "Media not found" like mediaItem(). Needs site.read.',
                'plugin.json fields (API 9, no new API number): min_sneeze (semver such as "2.1.5" or "2.2.0-beta.1") keeps a plugin from running on an older Sneeze. Zip upload, marketplace install and enable refuse it, and a plugin already installed does not boot, with "Needs Sneeze X or newer (this is Y)" on the Plugins screen. api is the contract the plugin was written for; use min_sneeze when you need a bug fix or behaviour from a specific release. author (string), license (SPDX id such as MPL-2.0), homepage (https URL, anything else is ignored) and tags (up to 5 strings) are informational: the Plugins screen shows them and they change nothing at runtime. An unknown top-level key no longer stops a plugin: it is ignored and reported as a warning ("plugin.json has fields this Sneeze does not use: x, y") on the Plugins screen and in the warnings of the zip upload answer, so a field added in a later Sneeze never breaks an older one. The values of known fields (types, capabilities, http_hosts, requires, settings, min_sneeze) are still checked strictly. The list of known fields is PluginManifest::FIELDS (the manifest reference above); tools that check a plugin.json should read it from there.',
                'Responsive images in compile code (API 7): responsiveImage() and rendition() write files, so they throw "cannot be called from a compile hook" in compile hooks (the compile.* hooks and filters, and a registerBlockType() render() callback, which runs during compile). Pass create: false (responsiveImage(id, {create: false}), rendition(id, {..., create: false})) to use them there: they never write, responsiveImage() builds the picture from renditions that already exist (a width that has no file yet is left out of srcset, and with none at all the markup is a plain img of the original file) and rendition() returns null when the file is not there. Make the renditions beforehand, for example in the route a block panel calls when the person picks an image.',
                'Consent on published pages (API 7): a published page that has the consent banner (the Cookie consent block, or the site banner under Design → Header & footer → Consent and privacy) defines window.sneeze.consent = {has(category), get()}. has(category) returns true when the visitor may be given that category: category is one of necessary (always true), preferences, statistics, marketing and embed (true only after the visitor chose Accept; Reject and no choice yet give false; an unknown category gives false). get() returns "accepted", "rejected" or null (not chosen yet). The choice is kept in localStorage under sneeze-consent. When the choice changes (Accept, Reject, or the visitor reopens the banner from a #cookie-settings link) the page fires a sneeze:consent event on document with detail {choice: "accepted"|"rejected"|null, accepted: boolean}. On a page without the banner (no banner block, site banner off) window.sneeze and window.sneeze.consent may be undefined: check for them before use and fall back, for example to click-to-load for embeds. The script runs at the end of the body, so read has() after DOMContentLoaded or listen for the event. Scripts that must wait for consent can also be written as <script type="text/plain" data-sneeze-consent src="...">. Nothing here calls PHP.',
                'Deep links into plugin workspaces (API 7): sneeze.studio.openWorkspace(id, {params}) opens a workspace of the calling plugin by its id (the full name plugin-<plugin id>-<id> also works) and hands params to it: the workspace script hears sneeze.studio.on("route", fn) with {name: <workspace id>, workspace: <workspace id>, plugin_id, params} and can read sneeze.studio.params() at any time (the params of the open workspace, a copy; {} when none). The studio address of a workspace is /plugin/<plugin id>/<workspace id>?k=v (the short form /plugin/<workspace id> finds the first workspace with that id); opening such a link, reloading it or using the back button opens the workspace and delivers the query as params, whose values are strings. PluginApi::studioUrl("plugin/<workspace id>", params) builds the link. The route event also fires for a plugin page kind\'s workspace editor, as before, with {workspace, fragment, page_id, page_kind}.',
                'Errors that used to end the request (API 7): mediaItem() with an id that does not exist throws PluginException "Media not found"; publish() on an archived page ("Restore this page before publishing") or a global section ("A global section is published through the pages that use it") throws PluginException; importMedia(), importMediaBytes() and importMediaFromUrl() with a file type that is not allowed throw PluginException "File type not allowed". Before, these sent an HTTP error and exited, so a plugin could not catch them inside a hook, a job, a render() or a batch loop. The studio\'s own endpoints answer as before. notify() links may carry a query string after a studio route ("plugin/wipe/sliders?slider=12"; letters, digits, _ - . % = & only).',
                'Publishing (API 7): publish.finished carries files_changed and files_removed (site-relative paths written or deleted since the last publish finished). publishPlan(ids?) compiles pages without writing and says which would be new, changed or unchanged. The scheduler fires scheduler.published and scheduler.unpublished for every page it takes live or down. redirects.rules adds redirects without rows. The Publish all check takes severity (error, warning, info) and fix_url on findings, and preflight.groups adds groups. search.entries entries may carry w, a score multiplier from 0.1 to 10; the filter sees the core entries too, so a plugin can drop or replace them.',
                'Studio (API 7): pageListColumn({id, label, key, badges, order}) adds a column or badge to the Pages list, from a page meta key or from the pages.column_values filter. sneeze.studio.proposeChange({summary, source, changes}) shows a review of what a plugin wants to change (changes: {type: "page", partial}, {type: "block.update", id, data}, {type: "block.insert", spec}, {type: "block.remove", id}, each with label, before and after), applies the accepted changes as one undoable step and answers {accepted, undo}. sneeze.studio.confirm(message, options), prompt(message, options) and toast(message, {error}) are the studio dialogs. The route option http_hosts limits http() inside one route to some of the plugin\'s hosts. sneeze.editors.registerProvider({id, label, mount, registerFormat?, available?}) adds a rich text editor next to Quill (see the editor adapter below); when one is added, Settings shows a "Rich text editor" choice (config rich_editor) and every rich text field in the studio, plugin richText() editors included, mounts it. sneeze.editors.registerFormat(name, definition, providerId?) is no longer tied to Quill. Quill and CodeMirror ship with Sneeze in assets/vendor/ (no CDN), so the studio works offline.',
                'Helpers (API 7): taxonomy(id) keeps tags or categories in two plugin tables (addTerm, term, terms, removeTerm, assign, termsFor, pagesFor) and gives templates {{page.terms.<id>}}. responsiveImage(media_id, spec) returns static picture markup with srcset renditions. jsonLd(type, data, as_tag) builds Article, BreadcrumbList and FAQPage nodes. healthCheck(callable) shows a status on the Plugins screen, log(level, message) writes to Settings → Activity (a failing listener is logged there too), and the option.saved hook fires after any plugin option is saved. plugin.json requires ({"cms": "1.2.0"}) keeps a plugin from booting until the plugin it needs is installed, enabled and new enough. export.entries adds plugin files to site backups (plugin-data/<plugin id>/ in the zip) and restore.entries hands them back after a restore.',
                'Studio shell (API 6): dashboardPanel() adds a panel under the dashboard, ordered by its order field. The dashboard.counts filter adds count tiles (an int, or {label, value, hint}) that GET /api/dashboard returns as extra_counts. sneeze.editors gives plugins the studio rich text and code editors, sneeze.studio.setFocusMode hides the studio chrome, and registerCommand with bind: true runs the command on its shortcut.',
                'Media HTTP routes, for studio scripts through sneeze.api (all need a signed-in user; writes need the CSRF header sneeze.api already sends): GET api/media?folder=&tag=&type=&q=&sort=&limit=&offset= (folder is all, none, or an id; add recursive=1 for subfolders) answers {items, total}. GET api/media/library answers {folders, tags, limits, counts}. POST api/media (multipart: file, optional folder_id, tags, title, alt, allow_duplicate=1) answers {item, duplicate}. PUT api/media/{id} updates metadata. POST api/media/{id}/replace (multipart file). DELETE api/media/{id} takes {force}. GET api/media/{id}/usage. POST api/media/bulk takes {action: move|tag|untag|delete, ids, folder_id|tags|force}. GET/POST api/media/folders and PUT/DELETE api/media/folders/{id}. GET api/media/tags. POST api/media/chunk (multipart: upload_id of 16 to 64 hex characters, index, total, size of the whole file, name, the piece as chunk, and the folder_id, tags, title and alt of a normal upload) sends a file that is larger than one request can carry. GET api/media/library limits give max_bytes (one request), type_max_bytes (total size per type, audio is the media_audio_max_mb setting), chunk_bytes and extension_types; sneeze.studio.uploadMedia switches to pieces by itself.',
                'Pages workspace routes (signed-in user, writes need the CSRF header): GET /api/dashboard returns page counts, recently edited pages and pages waiting for review. POST /api/pages/bulk takes {action: "publish"|"archive"|"restore"|"move", ids: [int] (200 at most), folder?: string} and answers {done: [int], skipped: [{id, title, reason}]}. Page rows from GET /api/pages and PluginApi::pages() carry an additive folder string (a Studio-only label that never changes the URL); PUT /api/pages/{id} accepts folder.',
                'Media and images (API 6): mediaByPath() finds the library item behind a stored path. rendition() writes a resized copy into the published media folder (uploads/renditions/), so it is an ordinary file on the site and keeps working without the studio; it is not a library item and is removed with the original. renderImage() returns PNG bytes for cards and covers, and the plugin stores them with importMediaBytes() or writeSiteFile(). setMediaReferences() lets a plugin say which files something it owns uses, so mediaUsage() lists it and deleteMedia() asks first. Audio may be larger than 10 MB (setting media_audio_max_mb, default 100).',
                'People (API 6): users() lists studio users with a public profile (display name, bio, avatar, links; never a password or 2FA data). Everyone edits their own profile from Profile in the studio header, and userField() adds plugin fields to that form. Sneeze keeps two roles, admin and editor. A plugin declares its own permissions with permission("cms.publish", ["admin"]); an admin can grant or refuse one for a person (PUT /api/users/{id}/permissions {permission, allowed}, or setUserPermission()), admins always have every permission, and the plugin asks can() where it matters (a publish.before listener, a route). sneeze.studio.user() and sneeze.studio.can() give the studio script the same answers for hiding controls.',
                'Outside world (API 6): http_hosts_from_settings in plugin.json names text settings whose value (a host name an admin types, such as mastodon.social) is added to the hosts http() may call; httpHosts() shows the result. The forms.submitted hook fires after a Form block submission was stored, and formSubmissions() reads them. signedUrl() makes an expiring public link to a route registered with signed: true, for example a draft preview; it points into the studio folder, so a published page must never use one. mail() sends plain transactional email with the server\'s mail() (capability mail, 100 a day per plugin); newsletters belong with a mail provider reached through http(). Everything in this group runs in the studio folder and stops with it: a published site never depends on it.',
                'Data store (API 6): schema() creates a table the plugin owns (plug_{plugin id}_{name}) and table() queries it, for records that are not pages: subscribers, webmentions, counters, an import map. Posts, history, languages and redirects need no table because pages carry them, and a few values fit in options(). Tables are dropped on uninstall, not on disable. Back them up like the rest of data/.',
                'Secrets: a setting of type secret is stored encrypted (AES-256-GCM, key in data/deploy.key) and option() returns it as plain text. setSecret() and secret() store and read any other value the same way. Values saved before this change stay readable and are encrypted the next time they are saved.',
                'Outbound HTTP: the http capability and PluginApi::http() reach only the hosts in plugin.json http_hosts, over https, never to private addresses and without following redirects. on_chunk streams a response body, so a route with stream: true can pass an AI service answer on to the studio.',
                'Page fields: pageField() declares a custom page field. The value is page.meta[plugin id][key] in page(), pages() and the studio page, and {{page.meta.<plugin id>.<key>}} in templates. Only declared fields are saved from the studio, and setPageMeta() writes any key.',
                'Dynamic blocks: the block.data filter receives the data of each block before its template runs, with the page and block in the context. Add keys there and use them as {{key}} in a block type template.',
                'Jobs: job() registers a handler and queue() adds work. Jobs run at the end of every scheduler run (cron.php, /cron/run, or a studio visit) and when runJobs() is called, and a job that throws is retried after 1, 4, 9 minutes until max_attempts. A job runs only while its plugin is enabled.',
                'Slug prefixes: reserveSlugPrefix("blog/") keeps those addresses for the plugin. The studio and other plugins get 409 when they create or rename a page into it. page.saved now carries old_slug.',
                'Page kinds: pageKind() lets a plugin own a kind of page, such as posts. The page is an ordinary Sneeze page stored with page_kind "<plugin id>.<id>" (the existing kind field still says page or global). The studio hides pages of a kind from the Pages list, page tree, bulk actions and GET /api/pages unless ?kind=<page kind> asks for it, and GET /api/pages also returns the declared kinds. Publishing, the sitemap, search, history, comments, review, languages and redirects treat the page like any other. Only the owning plugin can set a page\'s kind or slug_locked, from createPage() and updatePage(); the studio gets 409 when it renames a locked page or moves one out of the kind\'s prefix. Hooks page.saved, page.deleted, publish.before, publish.after, comment.* and review.* carry page_kind. The body of a page of a kind is a block tree; pageBody() and setPageBody() read and write the one rich text block Simple mode edits. importCheckpoint() stores history from another store. Plugins written for API 1 to 5 see no change: pages() leaves hidden kinds out unless a filter names the kind.',
                'Compile and render: compileDocument() always runs the head.tags filter. The core canonical, Open Graph, Twitter and robots tags are added only with core_head_tags: true. lang, alternates, og_type and subject describe the document; subject reaches compile.context as context.subject ("page" for pages). renderBlocks(), renderGlobalSection() and blockPreview() render Sneeze blocks inside a plugin document. cleanHtml(html, {profile: "basic"|"rich"|"embed", hosts}) keeps details, summary, mark and audio/video with "rich", and iframes from allowlisted https hosts with "embed". saveBlocks() fires page.saved. reserveSlugPrefix("posts/") no longer blocks a page whose address is just "posts".',
                'Site services: redirect(from, to, status) stores a redirect owned by the plugin, writes it into the server rules and saves a small HTML redirect page at the old address (marked, so Sneeze never overwrites a file it did not write) for hosts that serve only static files. Redirects added in the studio get the same fallback page. A page rename keeps using the publisher\'s own redirect page. languages() and langPath() describe the site languages. checkLinks() and checkAccessibility() run the studio checks on HTML a plugin holds. sitemap.urls entries may carry priority, changefreq and alternates.',
                'Premium plugins: "premium": true in plugin.json and licenseVerifier() show a license badge on the Plugins screen. Sneeze does not sell, store or enforce licenses; the plugin decides what to do with license().',
                'Marketplace: the default source is the signed registry at https://marketplace.gaspware.dev (config marketplace_url; empty switches it off). Sneeze reads registry.json and registry.json.sig and uses the registry only when the Ed25519 signature matches a pinned key (PluginMarketplace::PUBLIC_KEYS plus config marketplace_pubkeys for rotation); the last verified copy is cached and revalidated by ETag. Each marketplace entry lists approved versions with a SHA-256, absolute download URLs, a yanked list, absolute logo and screenshot URLs on the marketplace host; a yanked version is never offered and an installed one is flagged. Without ext-sodium the registry is read unsigned with a warning; the SHA-256 of every download is always checked and downloads go through the same SSRF guard as plugin http. When the marketplace is off, has no key, or is unreachable with no verified copy, Sneeze falls back to the GitHub registry described next. To publish a plugin on the marketplace see https://marketplace.gaspware.dev/docs/creator-guide. GET /api/plugins/marketplace (admin) lists the plugins in registry.json of the fallback GitHub repo (config marketplace_repo, default Gaspware-dev/sneeze-plugins) with install state and the newest stable release of each plugin repo. POST /api/plugins/marketplace/install takes {id}, downloads that release and installs it like a zip upload, which also updates an installed plugin; settings are kept and the plugin stays disabled until enabled. Registry entries are {id, name, description, repo} plus optional author, license, tags (up to 5), featured, verified, min_sneeze, min_api, screenshots (up to 4 repo paths, 1 MB each, served like the logo with &n=1..4) and homepage (https URL, shown as a link). An entry that needs a newer Sneeze or Plugin API is shown as incompatible and refused on install. Listings sort featured plugins first and carry the notes of the newest release; also and logo (path to a png/jpg/webp/gif of at most 256 KB inside the plugin repo; Sneeze downloads, validates and caches it and serves it from GET /api/plugins/marketplace/logo?id=); listing entries carry homepage and logo_url. description is plain text. The repo needs a GitHub release whose zip holds plugin.json with the same id.',
                'Uninstall: POST /api/plugins/{id}/uninstall runs onDisable (when enabled) and onUninstall, then removes the plugin options and enabled flag and keeps the files. DELETE /api/plugins/{id} does the same and then deletes data/plugins/{id}. Bundled plugins cannot be deleted. When cleanup cannot run or throws, both answer 409 with cleanup_failed and change nothing; send force (body {"force": true}, or ?force=1 on DELETE) to remove core data anyway.',
                'Core hooks in PluginHooks::catalog() require the compile capability. writePanel, mediaPanel, settingsPanel, toolbarItem, workspace, and sideTab require studio. A listener that throws is recorded and skipped. The admin sidebar sections are content, site, system, and plugins.',
            ],
        ];
    }

    /**
     * Catalog of SneezePluginLifecycle methods for the reference document.
     *
     * @return list<array{method: string, when: string, on_error: string}>
     */
    public static function lifecycleReference(): array
    {
        return [
            [
                'method' => 'onEnable',
                'when' => 'After an admin enables the plugin and it boots. Create tables or seed options.',
                'on_error' => 'The plugin is disabled again and the enable request fails with the message.',
            ],
            [
                'method' => 'onDisable',
                'when' => 'Before an admin disables an enabled plugin, and before uninstalling an enabled plugin. Keep data.',
                'on_error' => 'The plugin is still disabled. The message comes back as warning.',
            ],
            [
                'method' => 'onUninstall',
                'when' => 'When an admin removes the plugin data or deletes the plugin, enabled or not. boot() has not run on that instance. Drop tables, remove files the plugin wrote, and delete what it owns. Core then deletes the plugin options and its enabled flag.',
                'on_error' => 'Nothing is removed and the request answers 409 cleanup_failed, unless the admin forces it.',
            ],
        ];
    }

    public static function addRoute(string $pluginId, string $method, string $path, callable $handler, bool $admin, bool $stream = false, bool $signed = false): void
    {
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE'], true)) {
            throw new PluginException('Route method is invalid');
        }
        if ($signed && ($method !== 'GET' || $admin || $stream)) {
            throw new PluginException('A signed route has to be a plain GET route');
        }
        $key = $method . ' ' . $pluginId . ' ' . $path;
        if (isset(self::$routes[$key])) {
            throw new PluginException('Duplicate route ' . $method . ' /' . $path);
        }
        self::$routes[$key] = [
            'plugin' => $pluginId,
            'handler' => $handler,
            'admin' => $admin,
            'stream' => $stream,
            'signed' => $signed,
        ];
    }

    /**
     * One Server-Sent Event. json_encode keeps the payload on a single data line.
     *
     * @param array<string, mixed> $event
     */
    public static function encodeEvent(array $event): string
    {
        $json = json_encode($event, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            $json = '{}';
        }
        return 'data: ' . $json . "\n\n";
    }

    /**
     * @return array{auth: bool, csrf: bool, admin: bool, plugin: string}|null
     */
    public static function accessFor(string $method, string $uri): ?array
    {
        $route = self::findRoute($method, $uri);
        if ($route === null) {
            return null;
        }
        $verb = strtoupper($method);
        return [
            'auth' => true,
            'csrf' => !in_array($verb, ['GET', 'HEAD'], true),
            'admin' => $route['admin'],
            'plugin' => $route['plugin'],
        ];
    }

    /**
     * Call a matched route handler. The HTTP layer checks auth and CSRF first.
     * A stream route returns its generator. dispatch() is what sends the events.
     *
     * @param array<string, mixed> $body
     * @param array<string, mixed> $query
     * @param array<string, mixed> $files
     */
    public static function invoke(string $method, string $uri, array $body = [], array $query = [], array $files = []): mixed
    {
        $route = self::findRoute($method, $uri);
        if ($route === null) {
            throw new PluginException('Plugin route not found');
        }
        return ($route['handler'])($body, $query, $files);
    }

    public static function routeStreams(string $method, string $uri): bool
    {
        $route = self::findRoute($method, $uri);
        return $route !== null && !empty($route['stream']);
    }

    /**
     * Serve a signed route to someone who is not signed in. Does nothing unless the route is registered with
     * signed: true and ?sig= is a live link for exactly this path, so the normal sign-in check applies to
     * everything else. Ends the request when it answers.
     */
    public static function dispatchSigned(string $method, string $uri): void
    {
        $sig = $_GET['sig'] ?? null;
        if (strtoupper($method) !== 'GET' || !is_string($sig) || !preg_match('#^/api/plugin/([a-z][a-z0-9-]{0,40})(?:/(.*))?$#', $uri, $m)) {
            return;
        }
        $route = self::findRoute('GET', $uri);
        $path = trim((string) ($m[2] ?? ''), '/');
        if ($route === null || empty($route['signed']) || !SignedLinks::valid($m[1], $path, $sig)) {
            return;
        }
        header('X-Robots-Tag: noindex, nofollow');
        header('Referrer-Policy: no-referrer');
        header('Cache-Control: private, no-store');
        $query = $_GET;
        unset($query['sig']);
        try {
            $result = ($route['handler'])([], $query, []);
        } catch (PluginException $e) {
            Response::error($e->getMessage());
        }
        if (is_string($result)) {
            Response::html($result);
        }
        if (is_array($result)) {
            Response::json($result);
        }
        Response::error('Plugin route must return an array or a string', 500);
    }

    public static function dispatch(string $method, string $uri): void
    {
        $route = self::findRoute($method, $uri);
        if ($route === null) {
            Response::error('Not found', 404);
        }
        if ($route['admin']) {
            Auth::requireAdmin();
        }
        $files = isset($_FILES) && is_array($_FILES) ? $_FILES : [];
        try {
            $result = ($route['handler'])(self::jsonBody(), $_GET, $files);
        } catch (PluginException $e) {
            Response::error($e->getMessage());
        }
        if (!empty($route['stream'])) {
            if ($result instanceof Traversable || (is_array($result) && array_is_list($result))) {
                self::sendStream($result);
            }
            Response::error('Plugin stream must return events', 500);
        }
        if ($result instanceof PluginDownload) {
            $result->send();
        }
        if (is_string($result)) {
            Response::html($result);
        }
        if (is_array($result)) {
            Response::json($result);
        }
        Response::error('Plugin route must return an array, a string or a download', 500);
    }

    /**
     * @param iterable<mixed> $events
     */
    public static function sendStream(iterable $events): void
    {
        set_time_limit(0);
        @ini_set('zlib.output_compression', '0');
        @ini_set('implicit_flush', '1');
        while (ob_get_level() > 0) {
            ob_end_flush();
        }
        http_response_code(200);
        header('Content-Type: text/event-stream; charset=utf-8');
        header('Cache-Control: no-cache');
        header('X-Accel-Buffering: no');
        try {
            foreach ($events as $event) {
                if (!is_array($event)) {
                    continue;
                }
                echo self::encodeEvent($event);
                flush();
            }
        } catch (PluginException $e) {
            echo self::encodeEvent(['error' => $e->getMessage()]);
            flush();
        }
        exit;
    }

    public static function serveAsset(string $uri): void
    {
        if (!preg_match('#^/plugin-assets/([a-z][a-z0-9-]{0,40})/(.+)$#', $uri, $m)) {
            Response::error('Not found', 404);
        }
        $path = self::resolveAsset($m[1], $m[2]);
        if ($path === null) {
            Response::error('Not found', 404);
        }
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
        $types = [
            'css' => 'text/css',
            'js' => 'text/javascript',
            'map' => 'application/json',
            'png' => 'image/png',
            'jpg' => 'image/jpeg',
            'jpeg' => 'image/jpeg',
            'gif' => 'image/gif',
            'webp' => 'image/webp',
            'svg' => 'image/svg+xml',
            'woff2' => 'font/woff2',
            'json' => 'application/json',
        ];
        Response::file($path, $types[$ext] ?? 'application/octet-stream');
    }

    public static function resolveAsset(string $id, string $relative): ?string
    {
        self::boot();
        $record = self::$records[$id] ?? null;
        if ($record === null || empty($record['enabled']) || empty($record['booted'])) {
            return null;
        }
        $relative = str_replace('\\', '/', $relative);
        if (
            $relative === ''
            || str_starts_with($relative, '/')
            || str_contains($relative, "\0")
            || preg_match('#(^|/)\.\.(/|$)#', $relative)
        ) {
            return null;
        }
        $ext = strtolower(pathinfo($relative, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ASSET_EXTENSIONS, true)) {
            return null;
        }
        $root = realpath((string) $record['directory'] . '/assets');
        if ($root === false) {
            return null;
        }
        $full = $root . '/' . $relative;
        $real = realpath($full);
        if ($real === false || !is_file($real) || !str_starts_with($real, $root . DIRECTORY_SEPARATOR)) {
            return null;
        }
        return $real;
    }

    /** @var array<string, callable> plugin id => license verifier registered with PluginApi::licenseVerifier() */
    public static array $licenseVerifiers = [];

    /** @var array<string, callable> plugin id => health check (API 7, PluginApi::healthCheck()) */
    public static array $healthChecks = [];

    /**
     * @return array<string, mixed>
     */
    private static function onePayload(string $id, bool $includeSettings): array
    {
        $record = self::$records[$id] ?? self::missingRecord($id);
        $manifest = is_array($record['manifest']) ? $record['manifest'] : [];
        $enabled = !empty($record['enabled']);
        $booted = !empty($record['booted']);
        $contributions = $enabled && $booted && is_array($record['contributions'] ?? null)
            ? $record['contributions']
            : self::emptyContributions();
        $hookError = PluginHooks::errors()[$id] ?? null;
        $error = $record['error'] ?? null;
        if ($hookError) {
            $error = $error ? $error . ' ' . $hookError : $hookError;
        }
        $item = [
            'id' => $id,
            'name' => (string) ($manifest['name'] ?? $id),
            'version' => (string) ($manifest['version'] ?? ''),
            'description' => (string) ($manifest['description'] ?? ''),
            'api' => $manifest['api'] ?? null,
            'enabled' => $enabled,
            'origin' => (string) ($record['origin'] ?? 'user'),
            'error' => $error,
            'capabilities' => $manifest['capabilities'] ?? [],
            'lifecycle' => ($record['instance'] ?? null) === null
                ? null
                : $record['instance'] instanceof SneezePluginLifecycle,
            'premium' => !empty($manifest['premium']),
            'license' => $enabled && $booted && !empty($manifest['premium']) ? self::licenseFor($id, $manifest) : null,
            'contributions' => $contributions,
            'requires' => $manifest['requires'] ?? [],
            'min_sneeze' => (string) ($manifest['min_sneeze'] ?? ''),
            'author' => (string) ($manifest['author'] ?? ''),
            'license_id' => (string) ($manifest['license'] ?? ''),
            'homepage' => (string) ($manifest['homepage'] ?? ''),
            'tags' => $manifest['tags'] ?? [],
            'warnings' => self::manifestWarnings($manifest),
            'health' => $enabled && $booted ? self::healthFor($id) : null,
        ];
        if ($includeSettings) {
            $item['settings'] = is_array($manifest['settings'] ?? null) ? self::settingsFor($manifest) : [];
        }
        return $item;
    }

    /**
     * What the plugin's healthCheck() says: {status: ok|warn|error, message}. Null when it has none. A check that
     * throws reports an error.
     *
     * @return array{status: string, message: string}|null
     */
    private static function healthFor(string $id): ?array
    {
        $check = self::$healthChecks[$id] ?? null;
        if ($check === null) {
            return null;
        }
        try {
            $result = $check();
        } catch (Throwable $e) {
            return ['status' => 'error', 'message' => mb_substr($e->getMessage(), 0, 300)];
        }
        if ($result === true || $result === null) {
            return ['status' => 'ok', 'message' => ''];
        }
        if ($result === false) {
            return ['status' => 'error', 'message' => 'The plugin reports a problem'];
        }
        $result = is_array($result) ? $result : ['status' => 'warn', 'message' => (string) $result];
        return [
            'status' => in_array($result['status'] ?? '', ['ok', 'warn', 'error'], true) ? $result['status'] : 'warn',
            'message' => mb_substr(trim((string) ($result['message'] ?? '')), 0, 300),
        ];
    }

    /**
     * @param array<string, mixed> $manifest
     * @return array{valid: bool, plan: string|null, expires: string|null}
     */
    private static function licenseFor(string $id, array $manifest): array
    {
        return PluginApi::forPlugin($manifest, (string) (self::$records[$id]['directory'] ?? ''))->license();
    }

    /**
     * @param array<string, mixed> $manifest
     * @return list<array<string, mixed>>
     */
    private static function settingsFor(array $manifest): array
    {
        $api = PluginApi::forPlugin($manifest, (string) (self::$records[$manifest['id']]['directory'] ?? ''));
        $out = [];
        foreach ($manifest['settings'] ?? [] as $field) {
            $value = $api->option($field['key'], null);
            $row = [
                'key' => $field['key'],
                'label' => $field['label'],
                'type' => $field['type'],
            ];
            if ($field['type'] === 'secret') {
                $row['set'] = $value !== null && $value !== '';
            } else {
                $row['value'] = $value;
            }
            if ($field['type'] === 'select') {
                $row['options'] = $field['options'] ?? [];
            }
            $out[] = $row;
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $field
     */
    private static function coerceSetting(array $field, mixed $value): mixed
    {
        $type = (string) ($field['type'] ?? '');
        return match ($type) {
            'number' => is_numeric($value) ? 0 + $value : throw new PluginException('Setting must be a number'),
            'checkbox' => (bool) $value,
            'secret', 'text' => is_scalar($value) ? (string) $value : throw new PluginException('Setting must be text'),
            'select' => self::coerceSelect(is_array($field['options'] ?? null) ? $field['options'] : [], $value),
            default => throw new PluginException('Setting type is invalid'),
        };
    }

    /**
     * @param list<array{value?: string, label?: string}> $options
     */
    private static function coerceSelect(array $options, mixed $value): string
    {
        if (!is_scalar($value)) {
            throw new PluginException('Setting must be one of the listed options');
        }
        $value = (string) $value;
        foreach ($options as $option) {
            if (is_array($option) && (string) ($option['value'] ?? '') === $value) {
                return $value;
            }
        }
        throw new PluginException('Setting must be one of the listed options');
    }

    private static function discoverAndBoot(): void
    {
        $found = self::scan(self::bundledDir(), 'bundled');
        foreach (self::scan(self::userDir(), 'user') as $id => $hit) {
            $found[$id] = $hit;
        }
        ksort($found);
        foreach ($found as $id => $hit) {
            self::bootOne((string) $id, $hit['directory'], $hit['origin']);
        }
    }

    /**
     * @return array<string, array{directory: string, origin: string}>
     */
    private static function scan(string $root, string $origin): array
    {
        if (!is_dir($root)) {
            return [];
        }
        $found = [];
        foreach (scandir($root) ?: [] as $name) {
            if ($name === '.' || $name === '..' || str_starts_with($name, '.')) {
                continue;
            }
            if (!preg_match(PluginManifest::ID_PATTERN, $name)) {
                continue;
            }
            $dir = $root . '/' . $name;
            if (!is_dir($dir)) {
                continue;
            }
            $found[$name] = ['directory' => $dir, 'origin' => $origin];
        }
        return $found;
    }

    /**
     * Notices about plugin.json that do not stop the plugin.
     *
     * @param array<string, mixed> $manifest
     * @return list<string>
     */
    public static function manifestWarnings(array $manifest): array
    {
        $unknown = (array) ($manifest['unknown_fields'] ?? []);
        return $unknown === [] ? [] : ['plugin.json has fields this Sneeze does not use: ' . implode(', ', $unknown)];
    }

    /**
     * Why a plugin cannot run on this Sneeze: plugin.json min_sneeze is newer than the installed version.
     *
     * @param array<string, mixed> $manifest
     */
    public static function sneezeVersionError(array $manifest): ?string
    {
        $min = (string) ($manifest['min_sneeze'] ?? '');
        if ($min !== '' && Version::compare(Version::current(), $min) < 0) {
            return 'Needs Sneeze ' . $min . ' or newer (this is ' . Version::current() . ')';
        }
        return null;
    }

    /**
     * Why a plugin cannot boot: a plugin it requires (plugin.json requires, API 7) is missing, off or too old.
     *
     * @param array<string, mixed> $manifest
     */
    public static function requirementError(array $manifest): ?string
    {
        foreach ((array) ($manifest['requires'] ?? []) as $reqId => $minimum) {
            $reqId = (string) $reqId;
            $dir = null;
            foreach ([self::userDir() . '/' . $reqId, Config::installDir() . '/plugins/' . $reqId] as $candidate) {
                if (is_file($candidate . '/plugin.json')) {
                    $dir = $candidate;
                    break;
                }
            }
            if ($dir === null) {
                return 'Requires the plugin "' . $reqId . '", which is not installed';
            }
            if (!self::isEnabled($reqId)) {
                return 'Requires the plugin "' . $reqId . '" to be enabled';
            }
            if ($minimum !== '*') {
                try {
                    $have = (string) PluginManifest::parse($dir)['version'];
                } catch (Throwable) {
                    return 'Requires the plugin "' . $reqId . '", which has an invalid plugin.json';
                }
                if (version_compare($have, (string) $minimum, '<')) {
                    return 'Requires the plugin "' . $reqId . '" ' . $minimum . ' or newer (' . $have . ' is installed)';
                }
            }
        }
        return null;
    }

    private static function bootOne(string $id, string $directory, string $origin): void
    {
        $record = [
            'id' => $id,
            'directory' => $directory,
            'origin' => $origin,
            'enabled' => self::isEnabled($id),
            'manifest' => null,
            'booted' => false,
            'error' => null,
            'contributions' => self::emptyContributions(),
            'instance' => null,
        ];
        try {
            $manifest = PluginManifest::parse($directory);
            $record['manifest'] = $manifest;
            if (!PluginApi::supports((int) $manifest['api'])) {
                $record['error'] = 'Plugin API ' . $manifest['api'] . ' is not supported (this Sneeze loads API '
                    . PluginApi::MIN_VERSION . ' to ' . PluginApi::VERSION . ')';
                self::$records[$id] = $record;
                return;
            }
            $tooOld = self::sneezeVersionError($manifest);
            if ($tooOld !== null) {
                $record['error'] = $tooOld;
                self::$records[$id] = $record;
                return;
            }
            if (!$record['enabled']) {
                self::$records[$id] = $record;
                return;
            }
            $missing = self::requirementError($manifest);
            if ($missing !== null) {
                $record['error'] = $missing;
                self::$records[$id] = $record;
                return;
            }
            $instance = self::loadInstance($manifest, $directory);
            $api = PluginApi::forPlugin($manifest, $directory);
            $instance->boot($api);
            $record['instance'] = $instance;
            $record['contributions'] = $api->contributions();
            $record['booted'] = true;
        } catch (Throwable $e) {
            PluginHooks::forget($id);
            PageMeta::forget($id);
            UserProfiles::forget($id);
            UserPermissions::forget($id);
            PluginJobs::forget($id);
            unset(self::$licenseVerifiers[$id], self::$healthChecks[$id]);
            PluginListColumns::forget($id);
            PageRepository::forgetPrefixes($id);
            PageKinds::forget($id);
            NavDestinations::forget($id);
            Deploy::forgetPlugin($id);
            Starter::forgetPlugin($id);
            self::forgetRoutes($id);
            $record['booted'] = false;
            $record['instance'] = null;
            $record['error'] = $e->getMessage();
            $record['contributions'] = self::emptyContributions();
        }
        self::$records[$id] = $record;
    }

    /**
     * @param array<string, mixed> $record
     * @return array{cleanup: string, warning: string|null}
     */
    private static function cleanup(array $record, bool $force): array
    {
        $id = (string) $record['id'];
        $warnings = [];
        $disableWarning = self::runDisableHook($record);
        if ($disableWarning !== null) {
            $warnings[] = $disableWarning;
        }
        $cleanup = 'none';
        $instance = null;
        try {
            $instance = self::instanceFor($record);
        } catch (Throwable $e) {
            if (!$force) {
                throw new PluginCleanupException('Cleanup could not run: ' . $e->getMessage());
            }
            $warnings[] = 'Cleanup could not run: ' . $e->getMessage();
            $cleanup = 'skipped';
        }
        if ($instance instanceof SneezePluginLifecycle) {
            try {
                $instance->onUninstall(PluginApi::forPlugin($record['manifest'], (string) $record['directory']));
                $cleanup = 'ran';
            } catch (Throwable $e) {
                if (!$force) {
                    throw new PluginCleanupException('Cleanup failed: ' . $e->getMessage());
                }
                $warnings[] = 'Cleanup failed: ' . $e->getMessage();
                $cleanup = 'failed';
            }
        }
        PluginOutputs::purge($id);
        PluginBlockTypes::purge($id);
        PluginHooks::forget($id);
        Deploy::forgetPlugin($id);
        Starter::forgetPlugin($id);
        self::forgetRoutes($id);
        Database::pdo()->prepare('DELETE FROM plugin_options WHERE plugin_id = ?')->execute([$id]);
        Database::pdo()->prepare('DELETE FROM media_refs WHERE plugin_id = ?')->execute([$id]);
        SignedLinks::deleteForPlugin($id);
        PluginStore::dropAll($id);
        Database::pdo()->prepare('DELETE FROM user_meta WHERE plugin_id = ?')->execute([$id]);
        Database::pdo()->prepare("DELETE FROM user_permissions WHERE permission LIKE ? ESCAPE '\\'")->execute([str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $id) . '.%']);
        Database::pdo()->prepare('DELETE FROM plugins WHERE id = ?')->execute([$id]);
        return [
            'cleanup' => $cleanup,
            'warning' => $warnings ? implode(' ', $warnings) : null,
        ];
    }

    /**
     * onDisable for an enabled, booted plugin. Returns the error message instead of throwing.
     *
     * @param array<string, mixed> $record
     */
    private static function runDisableHook(array $record): ?string
    {
        if (empty($record['enabled']) || empty($record['booted'])) {
            return null;
        }
        try {
            self::runLifecycle($record, 'onDisable');
        } catch (Throwable $e) {
            return 'onDisable failed: ' . $e->getMessage();
        }
        return null;
    }

    /**
     * @param array<string, mixed> $record
     */
    private static function runLifecycle(array $record, string $method): void
    {
        $instance = $record['instance'] ?? null;
        if (!$instance instanceof SneezePluginLifecycle) {
            return;
        }
        $instance->{$method}(PluginApi::forPlugin($record['manifest'], (string) $record['directory']));
    }

    /**
     * The plugin object, loading its class when the plugin is disabled.
     * boot() is not called on a freshly loaded instance.
     *
     * @param array<string, mixed> $record
     */
    private static function instanceFor(array $record): SneezePlugin
    {
        if (($record['instance'] ?? null) instanceof SneezePlugin) {
            return $record['instance'];
        }
        $manifest = $record['manifest'] ?? null;
        if (!is_array($manifest)) {
            throw new PluginException((string) ($record['error'] ?: 'Plugin has no valid manifest'));
        }
        if (!PluginApi::supports((int) $manifest['api'])) {
            throw new PluginException('Plugin API ' . $manifest['api'] . ' is not supported');
        }
        return self::loadInstance($manifest, (string) $record['directory']);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private static function loadInstance(array $manifest, string $directory): SneezePlugin
    {
        $entry = $directory . '/' . $manifest['entry'];
        $class = $manifest['class'];
        if (class_exists($class, false) && (new ReflectionClass($class))->getFileName() !== realpath($entry)) {
            throw new PluginException('Plugin class ' . $class . ' is already defined');
        }
        require_once $entry;
        if (!class_exists($class, false)) {
            throw new PluginException('Plugin class ' . $class . ' was not defined');
        }
        $instance = new $class();
        if (!$instance instanceof SneezePlugin) {
            throw new PluginException('Plugin class must implement SneezePlugin');
        }
        return $instance;
    }

    private static function forgetRoutes(string $pluginId): void
    {
        foreach (self::$routes as $key => $route) {
            if ($route['plugin'] === $pluginId) {
                unset(self::$routes[$key]);
            }
        }
    }

    /**
     * @return array{plugin: string, handler: callable, admin: bool, stream: bool}|null
     */
    /**
     * Routes one plugin registered, for PluginApi::signedUrl() to check.
     *
     * @return list<array{path: string, signed: bool}>
     */
    public static function routesOf(string $pluginId): array
    {
        $out = [];
        foreach (self::$routes as $key => $route) {
            if ($route['plugin'] === $pluginId && str_starts_with($key, 'GET ')) {
                $out[] = ['path' => substr($key, strlen('GET ' . $pluginId . ' ')), 'signed' => !empty($route['signed'])];
            }
        }
        return $out;
    }

    private static function findRoute(string $method, string $uri): ?array
    {
        if (!preg_match('#^/api/plugin/([a-z][a-z0-9-]{0,40})(?:/(.*))?$#', $uri, $m)) {
            return null;
        }
        $path = trim((string) ($m[2] ?? ''), '/');
        $key = strtoupper($method) . ' ' . $m[1] . ' ' . $path;
        return self::$routes[$key] ?? null;
    }

    /**
     * @return array<string, mixed>
     */
    private static function record(string $id): array
    {
        if (!isset(self::$records[$id])) {
            throw new PluginException('Plugin not found');
        }
        return self::$records[$id];
    }

    /**
     * @return array<string, mixed>
     */
    private static function missingRecord(string $id): array
    {
        return [
            'id' => $id,
            'origin' => 'user',
            'enabled' => false,
            'manifest' => null,
            'error' => 'Plugin not found',
            'contributions' => self::emptyContributions(),
        ];
    }

    /**
     * @return array{workspaces: list<mixed>, side_tabs: list<mixed>, write_panels: list<mixed>, media_panels: list<mixed>, settings_panels: list<mixed>, toolbar_items: list<mixed>}
     */
    private static function emptyContributions(): array
    {
        return [
            'workspaces' => [],
            'side_tabs' => [],
            'write_panels' => [],
            'media_panels' => [],
            'dashboard_panels' => [],
            'settings_panels' => [],
            'toolbar_items' => [],
            'page_fields' => [],
            'page_kinds' => [],
            'field_actions' => [],
            'page_settings_panels' => [],
        ];
    }

    private static function isEnabled(string $id): bool
    {
        $stmt = Database::pdo()->prepare('SELECT enabled FROM plugins WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        return $row && (int) $row['enabled'] === 1;
    }

    private static function touchInstalled(string $id): void
    {
        $stmt = Database::pdo()->prepare('SELECT id FROM plugins WHERE id = ?');
        $stmt->execute([$id]);
        if (!$stmt->fetch()) {
            self::remember($id, false);
            return;
        }
        Database::pdo()->prepare(
            'UPDATE plugins SET updated_at = datetime(\'now\') WHERE id = ?'
        )->execute([$id]);
    }

    private static function remember(string $id, bool $enabled): void
    {
        Database::pdo()->prepare(
            'INSERT INTO plugins (id, enabled, installed_at, updated_at) VALUES (?, ?, datetime(\'now\'), datetime(\'now\'))
             ON CONFLICT(id) DO UPDATE SET enabled = excluded.enabled, updated_at = datetime(\'now\')'
        )->execute([$id, $enabled ? 1 : 0]);
    }

    private static function bundledDir(): string
    {
        return Config::installDir() . '/plugins';
    }

    private static function userDir(): string
    {
        $dir = Config::dataDir() . '/plugins';
        if (!is_dir($dir)) {
            mkdir($dir, 0750, true);
        }
        return $dir;
    }

    private static function detectPackageRoot(string $extractRoot): string
    {
        if (is_file($extractRoot . '/plugin.json')) {
            return $extractRoot;
        }
        $entries = array_values(array_filter(
            scandir($extractRoot) ?: [],
            static fn ($entry) => $entry !== '.' && $entry !== '..'
        ));
        if (count($entries) === 1) {
            $only = $extractRoot . '/' . $entries[0];
            if (is_dir($only) && is_file($only . '/plugin.json')) {
                return $only;
            }
        }
        foreach ($entries as $entry) {
            $path = $extractRoot . '/' . $entry;
            if (is_dir($path) && is_file($path . '/plugin.json')) {
                return $path;
            }
        }
        throw new PluginException('Zip is missing plugin.json');
    }

    private static function replaceTree(string $from, string $to): void
    {
        $parent = dirname($to);
        if (!is_dir($parent)) {
            mkdir($parent, 0750, true);
        }
        $staging = $parent . '/.staging-' . basename($to) . '-' . bin2hex(random_bytes(4));
        try {
            self::copyTree($from, $staging);
        } catch (Throwable $e) {
            self::rmTree($staging);
            throw $e;
        }
        if (is_dir($to)) {
            self::rmTree($to);
        }
        if (!rename($staging, $to)) {
            self::rmTree($staging);
            throw new PluginException('Could not install plugin files');
        }
    }

    private static function copyTree(string $from, string $to): void
    {
        if (!mkdir($to, 0750, true) && !is_dir($to)) {
            throw new PluginException('Could not create plugin directory');
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($from, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::SELF_FIRST
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isLink()) {
                throw new PluginException('Zip contains a link');
            }
            $rel = str_replace('\\', '/', $iterator->getSubPathname());
            if ($rel === '' || self::unsafeZipName($rel)) {
                throw new PluginException('Zip contains an unsafe path');
            }
            $dest = $to . '/' . $rel;
            if ($item->isDir()) {
                if (!is_dir($dest) && !mkdir($dest, 0750, true) && !is_dir($dest)) {
                    throw new PluginException('Could not create plugin directory');
                }
                continue;
            }
            $destDir = dirname($dest);
            if (!is_dir($destDir)) {
                mkdir($destDir, 0750, true);
            }
            if (!copy($item->getPathname(), $dest)) {
                throw new PluginException('Could not copy plugin file');
            }
        }
    }

    /** True for a zip entry name that is empty, absolute, drive-qualified or climbs out with "..". */
    public static function unsafeZipName(string $name): bool
    {
        $name = str_replace('\\', '/', $name);
        if ($name === '' || str_contains($name, "\0")) {
            return true;
        }
        if (str_starts_with($name, '/') || preg_match('/^[A-Za-z]:/', $name)) {
            return true;
        }
        foreach (explode('/', $name) as $part) {
            if ($part === '..') {
                return true;
            }
        }
        return false;
    }

    private static function rmTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST
        );
        foreach ($iterator as $item) {
            /** @var SplFileInfo $item */
            if ($item->isDir()) {
                @rmdir($item->getPathname());
            } else {
                @unlink($item->getPathname());
            }
        }
        @rmdir($path);
    }

    /**
     * @return array<string, mixed>
     */
    private static function jsonBody(): array
    {
        $raw = file_get_contents('php://input') ?: '';
        $data = json_decode($raw, true);
        return is_array($data) ? $data : [];
    }
}
