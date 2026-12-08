<?php

declare(strict_types=1);

/**
 * The only host object a plugin receives.
 *
 * PluginApi::reference() lists every public method. A future documentation
 * page should render that catalog, PluginManifest::describe(),
 * PluginHooks::catalog(), and PluginClient::reference().
 *
 * Capabilities declared in plugin.json are checked before a method runs.
 * They are a contract, not a sandbox: an enabled plugin is trusted PHP.
 * Repository validation failures still end the request through Response::error,
 * the same JSON shape the studio API returns.
 *
 * Do not call preview(), publish(), archivePage(), deletePage(), compileDocument(),
 * writeSiteFile(), or removeSiteFile() from a compile hook. preview() and compileDocument()
 * re-enter the compiler. publish(), archivePage(), deletePage(), writeSiteFile(), and
 * removeSiteFile() write the site while a compile is still on the stack.
 */
class PluginApi
{
    /**
     * Plugin API this Sneeze speaks. API 2 added SneezePluginLifecycle. API 3 added the Media Manager methods,
     * readSiteFile, removeSiteFile, audit, studioUrl and the oldSlugAction argument of publish().
     * API 4 added deployTarget() and the deploy capability.
     * API 5 added listSiteFiles(), refreshSiteFiles() and the search.entries, llms.entries and scheduler.run hooks,
     * the activity() reader and a details argument on audit(), plus the comment and review hooks and
     * comments(), review(), editors() and addComment().
     * API 6 added what a CMS plugin needs: page kinds, compile and render calls, site services (redirects, languages,
     * link and accessibility checks), studio editors and shell, media and images, people (profiles and
     * permissions) and the outside world (host names from settings, form submissions, signed links, mail).
     * API 7 added generated pages (generatedPages(), paginate(), declareOutput()), registerBlockType(), forms
     * fields, validation and responses, redirect rules, scheduler hooks, a dry-run publishPlan(), taxonomy(),
     * pageListColumn(), responsiveImage(), jsonLd(), healthCheck(), log(), plugin requirements and per-route
     * http hosts, and the studio bridge calls proposeChange(), confirm(), prompt() and toast().
     * Everything in API 1 to 6 keeps working unchanged.
     */
    public const VERSION = 7;

    /** Oldest plugin API this Sneeze still loads. */
    public const MIN_VERSION = 1;

    /** @var array<string, list<string>> plugin id => hosts http() is limited to inside the running route */
    private static array $routeHosts = [];

    /** @var array<string, mixed> */
    private array $manifest;

    private string $pluginId;

    private string $pluginVersion;

    private string $directory;

    /** @var list<string> */
    private array $capabilities;

    /** @var list<array<string, mixed>> */
    private array $workspaces = [];

    /** @var list<array<string, mixed>> */
    private array $sideTabs = [];

    /** @var list<array<string, mixed>> */
    private array $writePanels = [];

    /** @var list<array<string, mixed>> */
    private array $mediaPanels = [];

    /** @var list<array<string, mixed>> */
    private array $dashboardPanels = [];

    /** @var list<array<string, mixed>> */
    private array $settingsPanels = [];

    /** @var list<array<string, mixed>> */
    private array $toolbarItems = [];

    /** @var list<array<string, mixed>> */
    private array $pageFields = [];

    /** @var list<array<string, mixed>> */
    private array $pageKinds = [];
    /** @var list<array<string, mixed>> */
    private array $navDestinations = [];

    /** @var list<array<string, mixed>> */
    private array $fieldActions = [];

    /** @var list<array<string, mixed>> */
    private array $pageSettingsPanels = [];

    /**
     * @param array<string, mixed> $manifest parsed plugin.json
     */
    public static function forPlugin(array $manifest, string $directory): self
    {
        return new self($manifest, $directory);
    }

    /**
     * @param array<string, mixed> $manifest
     */
    private function __construct(array $manifest, string $directory)
    {
        $this->manifest = $manifest;
        $this->pluginId = (string) $manifest['id'];
        $this->pluginVersion = (string) $manifest['version'];
        $this->directory = rtrim($directory, '/');
        $caps = $manifest['capabilities'] ?? [];
        $this->capabilities = is_array($caps) ? array_values($caps) : [];
    }

    /**
     * Machine-readable catalog of this class. Keys match the public methods.
     *
     * @return list<array{group: string, method: string, summary: string, params: string, returns: string, capability: string|null}>
     */
    public static function reference(): array
    {
        return [
            self::method('contract', 'reference', 'Catalog of every public method on PluginApi.', '', 'list of {group, method, summary, params, returns, capability}', null),
            self::method('contract', 'supports', 'Whether this Sneeze loads a plugin written for that API version (MIN_VERSION through VERSION).', 'version: int', 'bool', null),
            self::method('contract', 'forPlugin', 'Build the object the loader passes to SneezePlugin::boot(). Plugins do not construct it.', 'manifest: array, directory: string', 'PluginApi', null),
            self::method('identity', 'id', 'Plugin id from plugin.json.', '', 'string', null),
            self::method('identity', 'version', 'Plugin version from plugin.json.', '', 'string', null),
            self::method('identity', 'path', 'Absolute path inside this plugin directory. Rejects paths that escape it.', 'relative?: string', 'string', null),
            self::method('storage', 'option', 'One value stored for this plugin, or the default when unset.', 'key: string, default?: mixed', 'mixed', null),
            self::method('storage', 'setOption', 'Store a JSON value for this plugin. Null deletes the key.', 'key: string, value: mixed', 'void', null),
            self::method('storage', 'options', 'Every stored value for this plugin, including secrets (decrypted).', '', 'array<string, mixed>', null),
            self::method('hooks', 'filter', 'Listen on a filter. Core compile and publish hook names require the compile capability. The listener is function (mixed $value, array $context): mixed.', 'hook: string, listener: callable, priority?: int', 'void', 'compile when the hook is in PluginHooks::catalog()'),
            self::method('hooks', 'on', 'Listen on an action. The listener is function (array $context): void.', 'hook: string, listener: callable, priority?: int', 'void', 'compile when the hook is in PluginHooks::catalog()'),
            self::method('hooks', 'apply', 'Run a filter, including a name this plugin invented. Lower priority runs first.', 'hook: string, value: mixed, context?: array', 'mixed', null),
            self::method('hooks', 'do', 'Run an action, including a name this plugin invented.', 'hook: string, context?: array', 'void', null),
            self::method('routes', 'route', 'Handle /api/plugin/{id}/{path}. The handler is function (array $body, array $query, array $files): array|string. opts.stream returns a generator of event arrays and is sent as text/event-stream. Auth is required. Non-GET requests require CSRF. opts.admin requires an admin. opts.signed (GET only, not with admin or stream) lets anyone with a link from signedUrl() read the route without signing in; the handler then runs with nobody signed in.', 'method: string, path: string, handler: callable, opts?: {admin?: bool, stream?: bool, signed?: bool}', 'void', 'routes'),
            self::method('studio', 'workspace', 'Add a studio workspace button in the admin sidebar and a scrollable panel. script and style are files under assets/. The script module default-exports boot(sneeze). section is content, site, system, or plugins. An unknown section is plugins. order is an integer; lower numbers come first among plugin links in that section.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, section?: string, order?: int}', 'void', 'studio'),
            self::method('studio', 'sideTab', 'Add a tab beside Blocks, Write, and Code. Same spec as workspace(), except section and order are ignored.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('studio', 'writePanel', 'Mount HTML under the Write tab in #write-plugin-slots. The panel stays when the selected block changes. Listen with sneeze.studio.on("selection"). Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('studio', 'dashboardPanel', 'Mount HTML on the studio dashboard, below the recently edited and review cards, in #dashboard-plugin-slots. Same spec as mediaPanel(), plus order (an integer; lower numbers come first). The script module default-exports boot(sneeze) like a workspace script and can fill the panel from its own routes. To add numbers to the core tiles, use the dashboard.counts filter instead. Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, order?: int}', 'void', 'studio'),
            self::method('studio', 'mediaPanel', 'Mount HTML at the end of the Media workspace in #media-plugin-slots. Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('studio', 'settingsPanel', 'Mount HTML at the end of the Settings workspace in #settings-plugin-slots. Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('studio', 'toolbarItem', 'Mount HTML in the top bar, in #toolbar-plugin-slots, before the user menu. Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('studio', 'contributions', 'Workspaces, side tabs, write panels, media panels, dashboard panels, settings panels, toolbar items, page fields, field actions, page settings panels and page kinds registered during boot(). The loader reads this.', '', '{workspaces: list, side_tabs: list, write_panels: list, media_panels: list, settings_panels: list, toolbar_items: list, page_fields: list, field_actions: list, page_settings_panels: list, page_kinds: list, nav_destinations: list, dashboard_panels: list}', null),
            self::method('draft', 'insertBlock', 'Return a new block tree with one block inserted. Does not write the database. index counts blocks in the same slot. A missing index appends. The new block uses a negative id, which saveBlocks stores as an insert.', 'tree: list, spec: {type_id?: int, slug?: string, parent_id?: int|string|null, slot?: string, index?: int, data?: array}', 'list', null),
            self::method('draft', 'updateBlockData', 'Return a new tree with one block data object replaced. Siblings stay. Does not write the database.', 'tree: list, id: int|string, data: array', 'list', null),
            self::method('draft', 'patchBlockData', 'Return a new tree with keys merged into one block data object. Other keys and siblings stay. Does not write the database.', 'tree: list, id: int|string, partial: array', 'list', null),
            self::method('draft', 'removeBlock', 'Return a new tree without that block or its children. Does not write the database.', 'tree: list, id: int|string', 'list', null),
            self::method('html', 'cleanHtml', 'Strip disallowed tags and attributes. Same cleaner the studio uses for rich text. options.profile is "basic" (the default), "rich" (also keeps details, summary, mark, audio, video, source and track) or "embed" (rich, plus iframes whose https src host is in options.hosts; default YouTube no-cookie, Vimeo, Spotify and SoundCloud; the iframe keeps only src, size, title and allowfullscreen and gets loading=lazy and a strict referrer policy).', 'html: string, options?: {profile?: string, hosts?: list<string>}', 'string', null),
            self::method('site.read', 'renderBlocks', 'Render a block tree to HTML the way a published page does: global sections expand, compile.blocks, block.data and block.html run, and no preview chrome is added. tree nodes are {block_type_id, slot, data, children}, as page().blocks or a draft snapshot has them. page ({id, slug, title, lang}) is passed to the hooks. Allowed inside a compile hook, but renders nested more than 6 deep throw.', 'tree: list, page?: array', 'string', 'site.read'),
            self::method('site.read', 'renderGlobalSection', 'Render one global section as a published page does. Throws when the id is unknown.', 'id: int, page?: array', 'string', 'site.read'),
            self::method('site.read', 'blockPreview', 'HTML for one block of a block type slug with the given data, for a card in a plugin editor. Runs the block template and the block.data and block.html hooks and adds no editor chrome. Throws for an unknown slug.', 'slug: string, data: array', 'string', 'site.read'),
            self::method('site.read', 'pages', 'Pages without block trees, including archived pages. Same rows as GET /api/pages, plus meta: this plugin\'s page fields as {key: value}. archived_at is null unless the page is archived. Pages of a plugin kind that hides them from the Pages list (see pageKind()) are left out unless filter.kind names that kind. filter: kind ("cms.post"), status (draft or published), lang, limit, offset.', 'filter?: {kind?: string, status?: string, lang?: string, limit?: int, offset?: int}', 'list', 'site.read'),
            self::method('site.read', 'page', 'One page, including its block tree. Same shape as GET /api/pages/{id}.', 'id: int', 'array', 'site.read'),
            self::method('site.read', 'globalSections', 'Global sections (reusable block trees placed on pages by a Global section block) with id, name, updated_at, uses, and the pages that use each. Same rows as GET /api/globals. They are not in pages().', '', 'list', 'site.read'),
            self::method('site.read', 'globalSection', 'One global section with its block tree in blocks.', 'id: int', 'array', 'site.read'),
            self::method('site.read', 'templates', 'Every template.', '', 'list', 'site.read'),
            self::method('site.read', 'template', 'One template, including html, css, and js.', 'id: int', 'array', 'site.read'),
            self::method('site.read', 'blockTypes', 'Every block type, including schema, html, css, and js.', '', 'list', 'site.read'),
            self::method('site.read', 'blockType', 'One block type.', 'id: int', 'array', 'site.read'),
            self::method('site.read', 'design', 'Tokens, stylesheets, scripts, chrome, and toolchain. Same payload as GET /api/design.', '', 'array', 'site.read'),
            self::method('site.read', 'site', 'Site title, web base, and home URL. home_url uses the same shape as a compiled page.', '', '{title: string, web_base: string, home_url: string}', 'site.read'),
            self::method('site.read', 'publicPath', 'Public URL for a path relative to the site root.', 'relative: string', 'string', 'site.read'),
            self::method('site.read', 'pagePath', 'Public URL for a page slug. The index slug is index.html.', 'slug: string', 'string', 'site.read'),
            self::method('site.read', 'media', 'Studio media library, newest first. With a filter, only matching items: folder_id (omit for all, 0 for no folder, or an id), recursive, tag (string or list, all must match), type (image, video, audio, document, font), q (text search over name, title, alt text, caption, and tags), ids, sort (newest, oldest, name, size), limit (1 to 500), offset. Each item has id, filename, path, storage_key, mime, type, ext, size, width, height, title, alt, caption, folder_id, tags, focal ({x, y} in percent, or null), crops (breakpoint sm or md => {x, y, w, h} in percent of the image), url, published, thumb, created_at, and updated_at.', 'filter?: array', 'list', 'site.read'),
            self::method('site.read', 'mediaItem', 'One media item. Same shape as an item in media(). Throws PluginException ("Media not found") when the id does not exist.', 'id: int', 'array', 'site.read'),
            self::method('site.read', 'mediaFolders', 'Every media folder with id, name, parent_id, path ("Photos / 2026"), depth, and its direct item count, sorted by path.', '', 'list', 'site.read'),
            self::method('site.read', 'mediaTags', 'Every media tag in use with how many items carry it, most used first.', '', 'list<{tag: string, count: int}>', 'site.read'),
            self::method('site.read', 'mediaUsage', 'Pages that use a media item: id, title, slug, draft (the page content references it), live (the published HTML references it). Rows for things a plugin recorded with setMediaReferences() come after them with id 0, an empty slug, and ref and plugin_id set.', 'id: int', 'list', 'site.read'),
            self::method('site.read', 'mediaByPath', 'The media item behind a file path as pages store it: "uploads/2026/cat.jpg", with a leading slash or the site base, a storage key, a "../uploads/..." path from a page, or a variant written at publish (cat-960w.jpg, cat.webp). A query string or fragment is ignored. Returns null when no library item matches.', 'path: string', '?array', 'site.read'),
            self::method('site.read', 'renderImage', 'Draw a picture and return PNG bytes. spec is {w, h (1 to 4096, at most 16 million pixels), background (#rgb, #rrggbb or transparent, default #ffffff), layers}. Layers draw in order, up to 20: {image: mediaId, x, y, w, h, fit: cover|contain, opacity}, {rect: [x, y, w, h], color, opacity} and {text, font, size, color, box: [x, y, w, h], align: left|center|right, valign: top|middle|bottom, line_height, max_lines, shrink}. font is the media id of a font (WOFF; GD cannot read WOFF2) or the path of a .ttf or .otf file in the plugin folder. Text wraps inside box; shrink lowers the size until it fits and max_lines ends the last line with an ellipsis. Nothing is stored: keep the bytes with importMediaBytes() or writeSiteFile().', 'spec: array', 'string', 'site.read'),
            self::method('site.read', 'comments', 'Comment threads on a page, oldest first, with replies nested under each. Each comment has id, block_id (null for the whole page), block_label, block_exists, parent_id, user_id, username, body, resolved_at, created_at. Pass includeResolved false for open threads only.', 'pageId: int, includeResolved?: bool', 'list', 'site.read'),
            self::method('site.read', 'review', 'Review state of a page when review before publishing is on: required, approved, can_publish, and review (the latest request or decision with state, notes, requester and reviewer, and current: whether it was given on the draft as it is now). Same payload as GET /api/pages/{id}/review.', 'pageId: int', 'array', 'site.read'),
            self::method('site.read', 'editors', 'Other people with a page open in the studio right now: user_id, username, since, last_seen.', 'pageId: int', 'list', 'site.read'),
            self::method('site.write', 'addComment', 'Comment on a page as the signed-in user. blockId pins it to one block of the page; parentId replies to a comment. Runs comment.created.', 'pageId: int, body: string, blockId?: int|null, parentId?: int|null', 'array', 'site.write'),
            self::method('site.read', 'user', 'The signed-in user (id, username, role, display_name), or null.', '', 'array|null', 'site.read'),
            self::method('site.read', 'users', 'Studio users with their public profile, ordered by username. Each is {id, username, role, display_name (the username when none is set), has_display_name, bio, avatar_media_id, links: [{label, url}], meta, created_at}. meta is {plugin id: {key: value}} for the values userField() inputs and setUserMeta() stored; a plugin normally reads its own. filter: ids (list of user ids) and role (admin or editor). No password, 2FA or session data is ever included. Use avatar_media_id with mediaItem() for the image.', 'filter?: {ids?: list<int>, role?: string}', 'list', 'site.read'),
            self::method('site.read', 'userProfile', 'One user as users() gives it, or null.', 'id: int', 'array|null', 'site.read'),
            self::method('site.read', 'userMeta', 'Values this plugin stored on one user, as {key: value}. Written by userField() inputs and setUserMeta().', 'userId: int', 'array', 'site.read'),
            self::method('site.write', 'setUserMeta', 'Store one value on a user for this plugin (JSON up to 20 KB). Null removes it. Not limited to declared fields. Values are removed with the user and when the plugin is uninstalled.', 'userId: int, key: string, value: mixed', 'void', 'site.write'),
            self::method('studio', 'userField', 'Add a field to the profile form every user sees in the studio ("Profile" in the header), for example a Mastodon address on an author. The value is saved with the profile and read with userMeta() or users()[..].meta. spec: key (lowercase, digits, underscore), label, type (text, textarea, number, checkbox, select, url), options for select, help. Call it from boot().', 'spec: {key: string, label: string, type?: string, options?: list, help?: string}', 'void', 'studio'),
            self::method('site.write', 'permission', 'Declare a permission for a feature of this plugin, such as "cms.publish" (the name starts with the plugin id and a dot). roles are the roles that have it by default, "admin" always does. An admin can then grant or refuse it for one person with setUserPermission(). Sneeze does not check plugin permissions itself: ask can() where it matters, for example in a publish.before listener. Call it from boot().', 'key: string, roles?: list<string>, label?: string', 'void', 'site.write'),
            self::method('site.read', 'can', 'Whether a user has a permission declared with permission(). userId defaults to the signed-in user; with nobody signed in the answer is false. Admins always may; a permission nobody declared is for admins only.', 'permission: string, userId?: int', 'bool', 'site.read'),
            self::method('site.write', 'setUserPermission', 'Grant (true), refuse (false) or return to the role default (null) one of this plugin\'s permissions for a user. Only an admin, or code running with nobody signed in (a job), may call it.', 'userId: int, permission: string, allowed: bool|null', 'void', 'site.write'),
            self::method('site.read', 'userPermissions', 'Every permission declared by any plugin and whether the user has it: {permission: bool}. For a settings screen.', 'userId: int', 'array', 'site.read'),
            self::method('site.read', 'preview', 'Preview HTML for a page. draft uses the same keys as POST /api/pages/{id}/preview, including blocks and template. Includes preview chrome and is not minified.', 'pageId: int, draft?: array|null', 'string', 'site.read'),
            self::method('site.write', 'createPage', 'Create a page. Same fields as POST /api/pages, plus kind (a page kind this plugin declared with pageKind(), such as "cms.post"), slug_locked, body_html (the page body as one rich text block, see setPageBody()), blocks and meta ({key: value} stored as this plugin\'s page meta). Returns the page with page_kind and slug_locked.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'updatePage', 'Update a page. Include blocks to replace the tree. Same fields as PUT /api/pages/{id}, plus kind, slug_locked, body_html and meta as in createPage(). Pass kind "page" to take a page out of this plugin\'s kind.', 'id: int, data: array', 'array', 'site.write'),
            self::method('site.write', 'deletePage', 'Delete a page and remove its published HTML. The home page cannot be deleted. Throws if called while compiling.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'archivePage', 'Archive a page, set it back to draft, and remove its published HTML. The page stays in the database. The home page cannot be archived. Throws if called while compiling.', 'id: int', 'array', 'site.write'),
            self::method('site.write', 'restorePage', 'Restore an archived page as a draft. Does not publish it or write HTML.', 'id: int', 'array', 'site.write'),
            self::method('site.write', 'saveBlocks', 'Replace a page block tree. Returns the stored tree. Fires page.saved.', 'pageId: int, tree: list', 'list', 'site.write'),
            self::method('site.write', 'saveTemplate', 'Create or update a template. Pass id to update.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'deleteTemplate', 'Delete a template that no page uses.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'saveBlockType', 'Create or update a block type. Pass id to update. schema is the field schema object.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'deleteBlockType', 'Delete a block type that is not in use.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'saveTokens', 'Replace design tokens.', 'tokens: array', 'array', 'site.write'),
            self::method('site.write', 'saveChrome', 'Save sitewide header_html, footer_html and/or layout (header and footer presets). Keys left out keep their value. Writing header_html or footer_html without layout switches that piece to HTML mode.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'saveStylesheet', 'Create or update a global stylesheet.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'deleteStylesheet', 'Delete a global stylesheet.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'saveScript', 'Create or update a global script. placement is head or footer.', 'data: array', 'array', 'site.write'),
            self::method('site.write', 'deleteScript', 'Delete a global script.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'importMedia', 'Copy a file from this plugin directory into the studio media library. options may set folder_id, tags, title, alt, caption, and dedupe (reuse an identical file already in the library).', 'relativePath: string, options?: array', 'array', 'site.write'),
            self::method('site.write', 'rendition', 'A resized copy of a library image, written into the published media folder (uploads/renditions/) so it survives deleting the studio. options: w and/or h (1 to 4096), fit (cover crops to exactly w by h around the focal point, contain fits inside w by h on a background, inside keeps the ratio and never enlarges; default cover with both sides, else inside), format (jpg, png or webp; default the source format, png for GIF), quality (1 to 100, default 82), background (#rgb, #rrggbb or transparent), from (a page slug: adds "relative", the path from that page), and create (API 7, default true). The same options on the same file return the same file. Returns {media_id, path, url, width, height, mime, size, relative?}. The file is not in the library; it is removed when the item is deleted or replaced. It writes a file, so it throws "cannot be called from a compile hook" in compile hooks and in a registerBlockType() render() callback. From compile code pass create: false (API 7): it returns the rendition when the file already exists and null when it does not, and never writes.', 'id: int, options: array', 'array|null', 'site.write'),
            self::method('site.write', 'setMediaReferences', 'Record the library files something this plugin owns uses, for example "podcast.episode:7" using a cover and an audio file. ref must start with this plugin id followed by "." or ":". The list replaces the one stored for the ref; an empty list clears it. mediaUsage() then reports the ref (id 0, "ref" and "plugin_id" set, title from label) and deleteMedia() refuses without force while it exists. Pages need no reference: their usage is read from the page.', 'ref: string, ids: list<int>, label?: string', 'void', 'site.write'),
            self::method('site.write', 'importMediaBytes', 'Store file bytes in the media library. Same size (10 MB, audio up to the audio limit) and file-type limits as an upload. options as for importMedia().', 'filename: string, contents: string, options?: array', 'array', 'site.write'),
            self::method('site.write', 'importMediaFromUrl', 'Download an http or https URL into the media library. Same size (10 MB, audio up to the audio limit) and file-type limits as an upload. options as for importMedia().', 'url: string, filename?: string, options?: array', 'array', 'site.write'),
            self::method('site.write', 'updateMedia', 'Change media metadata. data accepts filename (display name only; the stored file and its URL stay), title, alt, caption, folder_id (null for no folder), tags (replaces all), add_tags, remove_tags, focal ({x, y} in percent 0 to 100, null clears), and crops (map of sm (up to 640px) and md (up to 1024px) to {x, y, w, h} in percent, null clears; replaces all crops). Keys left out keep their value. Fires media.updated with focal or crops in changes.', 'id: int, data: array', 'array', 'site.write'),
            self::method('site.write', 'updateMediaMany', 'Move several media items to a folder and/or change their tags in one call. data accepts folder_id, tags, add_tags, and remove_tags.', 'ids: list<int>, data: array', 'list', 'site.write'),
            self::method('site.write', 'replaceMedia', 'Swap the file behind a media item with a file from this plugin directory. The id, storage key, and URL stay, so every page that uses it shows the new file after the next publish. The new file must have the same extension. Fires media.replaced.', 'id: int, relativePath: string', 'array', 'site.write'),
            self::method('site.write', 'deleteMedia', 'Delete a media item, its published copy, and its thumbnail. Without force, an item that pages still use is refused (the request ends with 409 and used_on). Fires media.deleted.', 'id: int, force?: bool', 'void', 'site.write'),
            self::method('site.write', 'createMediaFolder', 'Create a media folder. parentId is null for the top level. Names are unique within their parent and cannot contain slashes.', 'name: string, parentId?: int|null', 'array', 'site.write'),
            self::method('site.write', 'updateMediaFolder', 'Rename a media folder (name) and/or move it under another folder (parent_id, null for the top level).', 'id: int, data: array', 'array', 'site.write'),
            self::method('site.write', 'deleteMediaFolder', 'Delete a media folder. Its files and subfolders move up to its parent; no file is deleted.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'saveToolchain', 'Save toolchain settings: typescript, tailwind, and tailwind_config_ts.', 'data: array', 'array', 'site.write'),
            self::method('compile', 'compileDocument', 'Compile one HTML document from a template and the HTML placed in {{slot:content}}. Runs compile.context, site chrome, design tokens, global CSS and JS, template CSS and JS, extra_css, TypeScript, Tailwind, media URL rewrite for page.slug, and minify when preview is false, then compile.html. No block tree and no preview selection chrome. template_id is an optional int. template ({html, css?, js?}) is required when template_id is omitted. page accepts title, slug, seo_title, seo_description, robots, canonical, og_image, og_image_alt, og_type, json_ld, lang, header_mode, footer_mode, header_html, and footer_html. preview defaults to false. The head.tags filter always runs on the document. The core canonical, Open Graph, Twitter and robots tags are added only when core_head_tags is true; og_type (default website) sets og:type then. lang sets <html lang> and {{lang.code}}. alternates ([{lang, url}]) set page.alternates and, with core_head_tags, hreflang links. subject (a short string such as "cms.post:12") is passed to compile.context as context.subject, default "document". Throws if called while compiling.', 'spec: array', 'string', 'compile'),
            self::method('site.write', 'writeSiteFile', 'Write a file under the site root. Backs up an existing file, then renames the new file into place. Rejects ".." and paths outside the site root. Throws if called while compiling.', 'relativePath: string, content: string', 'void', 'site.write'),
            self::method('site.write', 'publish', 'Publish one page. Same result as POST /api/pages/{id}/publish. oldSlugAction says what happens to the file at the page\'s previous address after a rename: "redirect" (default, leaves a redirect page) or "delete". API 3 added oldSlugAction.', 'pageId: int, oldSlugAction?: string', 'array', 'site.write'),
            self::method('site.read', 'readSiteFile', 'Contents of a file under the site root, or null when it does not exist. Rejects ".." and paths outside the site root. Files over 5 MB throw. API 3.', 'relativePath: string', 'string|null', 'site.read'),
            self::method('site.write', 'removeSiteFile', 'Delete a file under the site root and keep a backup of it. Does nothing when the file does not exist. Rejects ".." and paths outside the site root. Throws if called while compiling. API 3.', 'relativePath: string', 'void', 'site.write'),
            self::method('site.write', 'audit', 'Add an entry to the studio activity log (Settings → Activity), attributed to the signed-in user. action is lowercase letters, digits and underscores, prefixed with the plugin id automatically. details is a small array of facts shown on the entry; details.label is a one-line summary shown instead of the action name, and details.changes may map a field name to [before, after]. Details over 4000 bytes are dropped. API 3; details argument added in API 5.', 'action: string, target?: string, details?: array', 'void', 'site.write'),
            self::method('site.read', 'activity', 'Read the activity log, newest first. filters may hold user_id, category (pages, publishing, media, design, settings, plugins, users, other), source ("core" or a plugin id), action (full name, such as "save_page" or "myplugin.synced"), q (text in the action, target or details), from and to (YYYY-MM-DD, UTC), limit (1 to 200, default 50) and offset. Returns {entries, total, limit, offset}; each entry is {id, user_id, username, action, target, source, category, details, created_at}. IP addresses are left out. API 5.', 'filters?: array', 'array', 'site.read'),
            self::method('deploy', 'deployTarget', 'Add a deploy target type next to the built-in FTP, SFTP, S3, Netlify and GitHub ones. class is a class that implements DeployTarget (see docs/PLUGIN-API.md, Deploy targets). Its describe() gives the type id, label and settings fields; the studio draws the form from them and keeps secret fields encrypted. The type id must be unused. API 4.', 'class: string', 'void', 'deploy'),
            self::method('site.read', 'listSiteFiles', 'List the files and folders under a folder of the site root, for example "posts". An empty path lists the site root. Each item is {path, name, type: "file"|"dir", size (null for a folder), modified (unix time)}, sorted by path. recursive: true lists everything below the folder. Skips dotfiles and symbolic links. A folder that does not exist gives an empty list. Rejects ".." and paths outside the site root. More than 20000 items throw; list a narrower folder. API 5.', 'path?: string, recursive?: bool', 'list<array>', 'site.read'),
            self::method('site.write', 'refreshSiteFiles', 'Rewrite sitemap.xml, robots.txt, llms.txt and search-index.json from the current site, running the sitemap.urls, llms.entries and search.entries hooks. Publishing does this by itself. Call it after a plugin writes content with writeSiteFile() or removeSiteFile() that those files should list. Throws if called while compiling. API 5.', '', 'void', 'site.write'),
            self::method('storage', 'secret', 'One encrypted value stored with setSecret(), or null. Encrypted with AES-256-GCM under data/deploy.key, apart from the database, so a copy of sneeze.db or a site backup does not carry it. Settings of type "secret" in plugin.json are stored the same way, and option() returns them as plain text.', 'key: string', 'string|null', null),
            self::method('storage', 'setSecret', 'Store an encrypted value. Null or an empty string deletes it. Needs the PHP openssl extension.', 'key: string, value: string|null', 'void', null),
            self::method('http', 'http', 'Call an https API. Only hosts in plugin.json "http_hosts" are reachable (exact or "*.example.com"). Private and local addresses are refused, redirects are not followed, and the resolved address is pinned for the request. opts: headers (name => value), json (encoded as the body) or body, timeout in seconds (default 60, max 300), on_chunk (function (string $chunk): void) to receive a streamed body, such as server-sent events, instead of buffering it. Returns {status, headers, body, json}; json is the decoded body or null. A non-2xx status is returned, not thrown. Requires the http capability.', 'method: string, url: string, opts?: array', '{status: int, headers: array, body: string, json: mixed}', 'http'),
            self::method('http', 'httpHosts', 'The hosts http() may call right now: http_hosts from plugin.json plus the host names an admin entered in the text settings listed in plugin.json "http_hosts_from_settings" (for a Mastodon instance or a PDS the person picks). A setting value is a bare host such as "mastodon.social" or an https address; IP addresses, local names and wildcards are ignored.', '', 'list<string>', 'http'),
            self::method('mail', 'mail', 'Send a plain transactional email with the server\'s mail(): a comment to approve, a draft link, a sign-up confirmation. to is one address or up to 10. html and text are the two bodies (either may be empty). opts: reply_to, from_name (default the site title). The From address is always noreply@ the site\'s host. Limited to 100 messages a plugin a day; it is not for newsletters, which belong with a mail provider reached through http(). Returns false when the server\'s mail() refused a message. Requires the mail capability.', 'to: string|list<string>, subject: string, html: string, text?: string, opts?: {reply_to?: string, from_name?: string}', 'bool', 'mail'),
            self::method('site.write', 'schema', 'Create a table this plugin owns, or add what it is missing (safe to call on every boot). For records that are not pages: subscribers, webmentions, counters, an import map. Pages, history, languages and redirects are already in core, and a few values fit in options(). columns is {name: "type [unique] [index] [default x]"} or {name: {type, unique?, index?, default?}}; types are text, int, real, bool, datetime (UTC) and json. Every table also has id, created_at and updated_at, kept by Sneeze. options.indexes is a list of multi-column indexes. schema() only adds: it never changes or drops a column, and refuses a column whose type differs. Names are lowercase letters, digits and _; at most 20 tables of 40 columns. The table is named plug_{plugin id}_{name} in the Sneeze database, so it cannot touch core tables or another plugin\'s, and it is dropped when the plugin is uninstalled (not when it is disabled). Returns the columns.', 'name: string, columns: array, options?: {indexes?: list<list<string>>}', 'array', 'site.write'),
            self::method('site.read', 'table', 'A query object for one table made with schema(). where(array) takes column => value (equality), "column op" => value (op is =, !=, <, <=, >, >=, like), null (IS NULL) or a list (IN); where(), orderBy(column, "asc"|"desc"), limit(n, at most 1000, default 100) and offset(n) return a changed copy. Then get(), first(), count(), find(id). Writes: insert(array): id, insertMany(list) (one transaction), upsert(array, uniqueColumn): id, where(...)->update(array), where(...)->increment(column, by) (atomic), where(...)->delete(), updateAll(array) and truncate(). update(), increment() and delete() without where() are refused. Values are bound as parameters; a column that does not exist is an error. Rows come back typed (int, float, bool, decoded json, datetime as "Y-m-d H:i:s" UTC). Reads need site.read and writes site.write.', 'name: string', 'PluginTable', 'site.read'),
            self::method('site.read', 'tables', 'The names of the tables this plugin made with schema().', '', 'list<string>', 'site.read'),
            self::method('site.write', 'dropTable', 'Drop one of this plugin\'s tables and everything in it.', 'name: string', 'void', 'site.write'),
            self::method('site.write', 'transaction', 'Run a function so that its changes happen together or not at all. If it throws, the changes made inside are rolled back and the exception continues. A transaction inside a transaction joins the outer one. Returns what the function returns.', 'fn: callable', 'mixed', 'site.write'),
            self::method('site.read', 'formSubmissions', 'Stored Form block submissions: {id, form_id, page_url, fields, created_at, read}. filter: form_id, after_id (oldest first from that id, to pick up new ones), unread, limit (1 to 500, default 100). Without after_id the newest come first. Pair it with the forms.submitted hook.', 'filter?: {form_id?: string, after_id?: int, unread?: bool, limit?: int}', 'list', 'site.read'),
            self::method('site.write', 'markFormSubmissionRead', 'Mark a stored submission as read.', 'id: int', 'void', 'site.write'),
            self::method('site.write', 'deleteFormSubmission', 'Delete a stored submission, for example after it was filed as a comment.', 'id: int', 'void', 'site.write'),
            self::method('routes', 'signedUrl', 'A public link to one of this plugin\'s routes that works for 7 days (ttl in seconds, 60 to 90 days) without signing in, for example a draft preview to send to a client. path is the route path; the route has to be registered with route("GET", path, handler, ["signed" => true]), and only that exact path opens with the link (other query parameters pass through). The answer is the URL with a secret in ?sig=; the secret cannot be read back, so keep the URL or make another. The link points at the studio folder, so it stops working if that folder is deleted: never put one in a published page. The response is sent noindex, no-store and without a referrer.', 'path: string, ttl?: int, label?: string', 'string', 'routes'),
            self::method('routes', 'signedUrls', 'Links made by this plugin, newest first, without their secrets: {id, path, label, expires_at, created_at, expired, revoked}. Pass a path to list only that route.', 'path?: string', 'list', 'routes'),
            self::method('routes', 'revokeSignedUrl', 'Revoke one link by id. Returns false when it was already revoked or is not this plugin\'s.', 'id: int', 'bool', 'routes'),
            self::method('routes', 'revokeSignedUrls', 'Revoke every live link to a route path, for example when a post is published or deleted. Returns how many.', 'path: string', 'int', 'routes'),
            self::method('studio', 'pageField', 'Declare a custom page field. The studio draws it in the page settings and saves it with the page. The value is in page.meta[plugin id][key] (also in pages() and page()), readable with pageMeta(), and in templates as {{page.meta.<plugin id>.<key>}}. spec: key (lowercase, digits, underscore), label, type (text, textarea, number, checkbox, select, date, image), options for select, help. Call it from boot().', 'spec: {key: string, label: string, type?: string, options?: list, help?: string}', 'void', 'studio'),
            self::method('studio', 'fieldAction', 'Add a small button next to block fields in the Write tab, for example "Improve" or "Write alt text". types lists the field types it shows on (default text, textarea, richtext; also image, url, number, select, code). The studio script registers the handler with sneeze.studio.onFieldAction(id, fn). A handler that returns a string replaces the selection, or the whole field when nothing is selected. icon is up to 4 characters shown before the label.', 'spec: {id: string, label: string, types?: list<string>, icon?: string, script?: string, style?: string, admin?: bool}', 'void', 'studio'),
            self::method('site.read', 'pageMeta', 'Values this plugin stored on one page, as {key: value}. Written by pageField() inputs in the studio and by setPageMeta().', 'pageId: int', 'array', 'site.read'),
            self::method('site.write', 'setPageMeta', 'Store one value on a page for this plugin. Null deletes it. Does not touch the page draft or fire page.saved.', 'pageId: int, key: string, value: mixed', 'void', 'site.write'),
            self::method('studio', 'pageSettingsPanel', 'Mount HTML in the page settings, below SEO & social, in #page-plugin-slots. Listen with sneeze.studio.on("page") to fill it for the open page. Requires studio.', 'spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}', 'void', 'studio'),
            self::method('site.write', 'redirect', 'Redirect an old address. from is a site address such as "/blog/old-post" (a full URL on this site or ".html" is accepted), to is a site path or an http(s) URL, status is 301 (default), 302, 307, 308 or 410 (no to). The row is stored with this plugin as its source, written into the server rules (.htaccess and the nginx, Caddy and Traefik translations) and also saved as a small static HTML redirect page at the old address, so the redirect still works when only the static files are deployed. Replaces this plugin\'s own redirect from the same address; throws when another source owns it or a published page lives there. Returns the row.', 'from: string, to: string, status?: int', 'array', 'site.write'),
            self::method('site.read', 'redirects', 'Redirect rows, ordered by address, as {id, from_path, to_url, status, source, page_id, created_at}. Pass a source such as this plugin\'s id to list only its rows.', 'source?: string', 'list', 'site.read'),
            self::method('site.write', 'removeRedirect', 'Remove one of this plugin\'s redirects, and its static redirect page. Redirects from other sources cannot be removed.', 'id: int', 'void', 'site.write'),
            self::method('site.read', 'languages', 'The site languages: {enabled, default, items: [{code, label}]}. items is empty and enabled false on a single-language site.', '', 'array', 'site.read'),
            self::method('site.read', 'langPath', 'The page address (slug) a page has in a language: unchanged for the default language, "nb/posts/hello" for Norwegian. The page URL is pagePath() of the result.', 'slug: string, lang: string', 'string', 'site.read'),
            self::method('site.read', 'checkLinks', 'Check the links, images and media in an HTML fragment the way the studio\'s link check does: missing or archived pages, missing media and files. slug is the address of the page the fragment belongs to, for relative links. Returns a list of issues {type, url, tag, message}. Reads only; external addresses are not fetched.', 'html: string, slug: string', 'list', 'site.read'),
            self::method('site.read', 'checkAccessibility', 'Check an HTML fragment or document with the studio\'s accessibility checks (missing alt text, heading order, link names, contrast and more). The missing-language check applies only to a full document. Returns a list of issues {type, target, message}.', 'html: string', 'list', 'site.read'),
            self::method('site.write', 'navDestination', 'Offer a menu destination that is not a row in pages, such as a blog index the plugin generates (posts.html) or a collection page. Settings → Navigation lists it in the custom menu and the one-page menu ("Add plugin link"); with auto: true it also joins the automatic menu. The menu stores the destination id, so a later change of url or label follows. A destination of a plugin that is off is left out of the menu. spec: id (stored as "<plugin id>.<id>"), label (the default menu label), url (a site path such as "posts.html", relative to the site root, or any address a custom menu link accepts), auto (bool, default false) and lang (language code; the destination only shows in that language\'s menu). Call it from boot(). Plain custom links to a path such as posts.html work without it.', 'spec: {id: string, label: string, url: string, auto?: bool, lang?: string}', 'array', 'site.write'),
            self::method('site.write', 'pageKind', 'Own a kind of page, such as posts. Pages of the kind are ordinary Sneeze pages (published, in the sitemap and search, with history, comments, languages and redirects) that the studio hides from the Pages list, page tree, bulk actions, GET /api/pages and the menu picker. spec: id (the kind is stored as "<plugin id>.<id>"), label, plural, prefix (reserves the address folder like reserveSlugPrefix(); the studio cannot move a page of the kind out of it), editor ({simple, pro}: "canvas" or "workspace:<workspace id>[#fragment]", where {id} in the fragment is the page id; Simple opens the plugin\'s writing editor, Pro the studio canvas), listed ({pages, tree, dashboard, link_picker, nav_picker} booleans; defaults pages false, tree false, dashboard true, link_picker true, nav_picker false), body ({simple_block, simple_field}: the one block Simple mode edits, default "richtext" and "body") and template_id (default template for new pages of the kind). Only this plugin can set a page\'s kind, from createPage() and updatePage(). Hooks carry page_kind. Call it from boot().', 'spec: {id: string, label: string, plural?: string, prefix?: string, editor?: {simple?: string, pro?: string}, listed?: array, body?: {simple_block?: string, simple_field?: string}, template_id?: int}', 'array', 'site.write'),
            self::method('site.read', 'pageBody', 'The HTML of the main rich text block of a page (the one Simple mode edits), or an empty string.', 'pageId: int', 'string', 'site.read'),
            self::method('site.write', 'setPageBody', 'Set the HTML of the main rich text block of a page. The block is created at the top of the tree when there is none; other blocks are left alone. The HTML is cleaned like any rich text field. Returns the page.', 'pageId: int, html: string', 'array', 'site.write'),
            self::method('site.write', 'importCheckpoint', 'Store a draft checkpoint with a past date and author, for moving history from another store into Sneeze. snapshot is a draft snapshot as returned by page checkpoints (page settings and blocks with block_type_id, slot, data, children). created_at is "YYYY-MM-DD HH:MM:SS" in UTC. The page draft is not changed. Returns the checkpoint without its snapshot.', 'pageId: int, snapshot: array, createdAt: string, userId?: int', 'array', 'site.write'),
            self::method('site.write', 'reserveSlugPrefix', 'Keep page addresses that start with a prefix such as "blog/" for this plugin. The studio and other plugins get a 409 when they create or rename a page into it; this plugin\'s own createPage() and updatePage() calls pass. Existing pages are not moved. A prefix has one owner.', 'prefix: string', 'void', 'site.write'),
            self::method('site.read', 'pagesWithMeta', 'Pages that have a value for one of this plugin\'s page meta keys (and equal to value when given), without block trees, each with meta.', 'key: string, value?: mixed', 'list<array>', 'site.read'),
            self::method('site.write', 'rebuildPages', 'Republish published pages in one call. filter: ids (list of page ids), meta ({key: value} on this plugin\'s page fields), lang. Drafts, archived pages and global sections are skipped. Writes sitemap.xml and deploys once. Throws if called while compiling.', 'filter?: {ids?: list<int>, meta?: array, lang?: string}', '{ok: bool, pages: list<array>}', 'site.write'),
            self::method('compile', 'renderFeed', 'Render an Atom or RSS feed as XML. spec: title, link, url (the feed\'s own address), description, format ("atom" default or "rss"), id (names the feed for the feed.entries hook) and entries, each {title, url, date, summary?, content?, author?, id?}. Sorted newest first. Write it with writeSiteFile() and link it from pages with the head.tags hook.', 'spec: array', 'string', null),
            self::method('site.read', 'mediaWithoutAlt', 'Images that have no alt text, newest first.', 'limit?: int, offset?: int', 'list<array>', 'site.read'),
            self::method('site.read', 'pagesMissingSeo', 'Pages missing an SEO description, SEO title (empty or the same as the title) or social image. Each row has missing: list of seo_description, seo_title, og_image. Archived pages and global sections are left out.', 'limit?: int', 'list<array>', 'site.read'),
            self::method('license', 'licenseVerifier', 'Register how this plugin checks its license: function (): array returning {valid: bool, plan?: string, expires?: string}. Use with "premium": true in plugin.json. Sneeze shows the result on the Plugins screen and does not sell or enforce licenses.', 'verifier: callable', 'void', null),
            self::method('license', 'license', 'Current license state {valid, plan, expires}. A plugin without premium is {valid: true, plan: "free"}. A premium plugin without a verifier, with a verifier that throws, or past its expiry is invalid.', '', '{valid: bool, plan: string|null, expires: string|null}', null),
            self::method('jobs', 'job', 'Register the handler of a background job, function (array $payload, array $job): void. Call it from boot(). A handler that throws makes the job retry.', 'name: string, handler: callable', 'void', null),
            self::method('jobs', 'queue', 'Queue a background job for a handler registered with job(). It runs at the end of the next scheduler run (cron.php, /cron/run or a studio visit) or when runJobs() is called. opts: delay (seconds), max_attempts (default 3; retried after 1, 4, 9 minutes). Returns the job id.', 'name: string, payload?: array, opts?: {delay?: int, max_attempts?: int}', 'int', null),
            self::method('jobs', 'runJobs', 'Run this plugin\'s due jobs now for up to this many seconds (max 120). Returns {ran, failed, retried}.', 'seconds?: int', '{ran: int, failed: int, retried: int}', null),
            self::method('jobs', 'jobs', 'This plugin\'s jobs, newest first, as {id, name, status (pending, running, done, failed, cancelled), attempts, max_attempts, run_at, last_error, payload}.', 'status?: string, limit?: int', 'list<array>', null),
            self::method('jobs', 'cancelJob', 'Cancel a pending job. False when it already started or finished.', 'id: int', 'bool', null),
            self::method('notifications', 'notify', 'Post a notice to the studio notification center (the bell in the header). opts: body, link (a studio route such as "pages/about" or "settings/plugins", or an https URL), level ("info" default, "success" or "error"), audience ("all" default, "admins", or "user" with user_id), dedupe_key (an equal notice posted in the last 24 hours is not added again). A plugin may post 30 notices an hour. Returns the id, or null for a duplicate. Added in API 5.', 'title: string, opts?: {body?: string, link?: string, level?: string, audience?: string, user_id?: int, dedupe_key?: string}', 'int|null', null),
            self::method('usage', 'recordUsage', 'Add to a usage counter of this plugin, such as "tokens" or "requests". Counters are summed per UTC day.', 'metric: string, amount?: float', 'void', null),
            self::method('usage', 'usage', 'Usage totals {metric: total} for "day", "month" (default) or "all", in UTC. Compare with a plan limit to enforce a quota.', 'period?: string', 'array<string, int|float>', null),
            self::method('studio', 'studioUrl', 'URL path of a studio route (for example "api/plugin/{id}/export"), correct under a sub-folder install and when the server has no URL rewriting. Use it for links a plugin writes into HTML; the studio client has sneeze.url() for the same job. API 3. API 7: a link to a plugin workspace is "plugin/<workspace id>" (one of this plugin\'s workspaces; the full form is plugin/<plugin id>/<workspace id>). Query parameters, given in the path or as params, reach the workspace script as sneeze.studio.params() and as the params of sneeze.studio.on("route"). Values are scalars (strings in the address). Example: studioUrl("plugin/sliders", {slider: 12}) gives /sneeze/plugin/wipe/sliders?slider=12.', 'path?: string, params?: array', 'string', null),

            self::method('site.write', 'generatedPages', 'API 7. Hand over static pages the plugin generates that have no page row (a blog index, tag and archive pages, paginated lists). provider is called on every publish and every scheduler run and returns a list of documents {slug, title, html, description?, lang?, noindex?, weight?, lastmod?, priority?, changefreq?, alternates?: [{hreflang, slug}], publish_at?, unpublish_at?, text?}. Sneeze writes each one as <slug>.html, adds it to sitemap.xml (with hreflang alternates), search-index.json, llms.txt, the Publish all check and deploys, and removes the files of documents the provider stops returning. A slug that is a page address is skipped. Call it from boot(). The generated.html filter lets a theme or another plugin change the layout.', 'provider: callable(): list<array>', 'void', 'site.write'),
            self::method('site.read', 'paginate', 'API 7. Split items into pages for a generated list. Page 1 is at base, the others at base/page/2 and so on. Returns one entry per page: {number, total, slug, path, items, prev, next, first, last}; slug goes into generatedPages(), path (as served) into links and rel="prev"/"next".', 'items: list, per_page: int, base: string', 'list<array>', 'site.read'),
            self::method('site.write', 'declareOutput', 'API 7. Say that a file under the site root belongs to this plugin. Declared files are added to deploys, are known to cleanups that look for unused files, and are deleted when the plugin is uninstalled. Returns false when another plugin owns the path. Files written for generatedPages() are declared by Sneeze.', 'path: string', 'bool', 'site.write'),
            self::method('site.read', 'outputs', 'API 7. The files declared with declareOutput() (and the generated pages written for this plugin), as paths relative to the site root.', '', 'list<string>', 'site.read'),
            self::method('site.write', 'registerBlockType', 'API 7. A block type shipped in code. spec: slug (stored as "<plugin id>-<slug>"), name, category, icon, schema (the same fields and slots as a block type made in the studio; see "Block schema fields (API 7)" in the notes), css, js, assets and render(data, context): string, which returns the block HTML at publish time (context: {preview, page, block}). render() runs during compile, so it cannot call responsiveImage() or rendition() unless it passes create: false. css and js are added to a page only when the page contains a block of this type, once per page, inlined in the page. assets: {css?: "path", js?: "path"} names files in the plugin folder instead: Sneeze copies each to plugin-assets/<plugin id>/<slug>.css or .js in the site folder (again only when the file changed), declares it with declareOutput() (so it is deployed, kept across publishes and removed on uninstall) and links it from every page that uses the type with <link rel="stylesheet"> and <script defer src>, with a ?v= hash so browsers fetch a changed file. In the studio preview the file content is inlined. css/js and assets can be used together. The type is read-only in the studio and is removed on uninstall when no page uses it. Call it from boot().', 'spec: {slug: string, name: string, category?: string, icon?: string, schema?: array, css?: string, js?: string, assets?: {css?: string, js?: string}, render: callable}', 'array', 'site.write'),
            self::method('site.read', 'blockUsage', 'API 7. The pages that contain a block of a type. slug is the full block type slug or, for a type this plugin registered, the short slug given to registerBlockType(). filter {key, value} keeps blocks whose data[key] equals value (compared as strings, so 12 matches "12"). Returns [{page_id, slug, title, status, block_ids, via_global?, archived?}], one entry per page, ordered by page id. Blocks inside a Global section count for every page that places the section; via_global is then the section id and block_ids are the ids inside the section. The saved draft is searched, not the published HTML. Only ordinary pages are listed (not the pages that hold global sections), and a page in the trash is not.', 'slug: string, filter?: {key: string, value: scalar}', 'list<array>', 'site.read'),
            self::method('site.read', 'publishPlan', 'API 7. A dry run of publishing: compile the pages (all active pages, or the ids given) and report what would change on disk, without writing anything or touching history. Each entry is {page_id, slug, path, status: "new"|"changed"|"unchanged"|"error"}. Generated pages are listed with page_id 0.', 'ids?: list<int>', 'list<array>', 'site.read'),
            self::method('site.write', 'taxonomy', 'API 7. Tags, categories or any grouping of pages, stored in two tables the plugin owns. The object has addTerm(), term(), terms() (with counts), removeTerm(), assign(pageId, terms), termsFor(pageId) and pagesFor(slug). Pages get {{page.terms.<id>}} in templates (a list of {slug, name, parent, data}). id is lowercase letters, digits and _.', 'id: string', 'PluginTaxonomy', 'site.write'),
            self::method('studio', 'pageListColumn', 'API 7. A column or badge on the studio Pages list. spec: id, label, key (a page meta key of this plugin to show), badges ({value: {label, tone: neutral|good|warn|bad}} to draw values as badges) and order. Values for computed columns come from the pages.column_values filter.', 'spec: {id: string, label: string, key?: string, badges?: array, order?: int}', 'array', 'studio'),
            self::method('site.write', 'responsiveImage', 'API 7. Static picture markup for a library image: renditions at several widths as srcset (and WebP sources where the server can write them), width and height set, lazy loading. spec: widths (default 480, 960, 1600; never above the original), sizes, alt, class, loading, webp, from (the page slug the markup goes on, for relative paths), width, height, create. The files are ordinary files in the media folder. It writes renditions, so it throws "cannot be called from a compile hook" in compile hooks, in filters that run during compile and in a registerBlockType() render() callback. For compile code pass create: false: the markup then uses only renditions that already exist (make them earlier, for example when the item is chosen in the studio, with a call from a route or an action) and falls back to the original file without srcset; nothing is written.', 'media_id: int, spec?: array', 'string', 'site.write'),
            self::method('html', 'jsonLd', 'API 7. A schema.org node for structured data: Article, BlogPosting and NewsArticle (title, url, published, modified, author, image, description, publisher), BreadcrumbList (items: [{name, url}]), FAQPage (items: [{q, a}]), or any other type with its properties. Returns the array; with as_tag it returns the <script type="application/ld+json"> tag for the head.tags or structured.data filters.', 'type: string, data: array, as_tag?: bool', 'array|string', null),
            self::method('identity', 'healthCheck', 'API 7. A callback the Plugins screen runs to show the plugin\'s own status (a missing key, an unreachable service). Return true or null for ok, false for a problem, a string for a note, or {status: ok|warn|error, message}. A throw shows as an error. Keep it quick (no slow network calls). Call it from boot().', 'check: callable', 'void', null),
            self::method('identity', 'log', 'API 7. Write a line to Settings → Activity under this plugin\'s name, for what happened that an admin may need to see. level is info, warning or error.', 'level: string, message: string, context?: array', 'void', null),
        ];
    }

    /**
     * @return array{group: string, method: string, summary: string, params: string, returns: string, capability: string|null}
     */
    private static function method(
        string $group,
        string $method,
        string $summary,
        string $params,
        string $returns,
        ?string $capability
    ): array {
        return [
            'group' => $group,
            'method' => $method,
            'summary' => $summary,
            'params' => $params,
            'returns' => $returns,
            'capability' => $capability,
        ];
    }

    /** Whether a plugin.json `api` value can load on this Sneeze. */
    public static function supports(int $version): bool
    {
        return $version >= self::MIN_VERSION && $version <= self::VERSION;
    }

    /** Plugin id from plugin.json. */
    public function id(): string
    {
        return $this->pluginId;
    }

    /** Plugin version from plugin.json. */
    public function version(): string
    {
        return $this->pluginVersion;
    }

    /**
     * Absolute path confined to this plugin directory.
     */
    public function path(string $relative = ''): string
    {
        $root = realpath($this->directory);
        if ($root === false) {
            throw new PluginException('Plugin directory is missing');
        }
        $relative = str_replace('\\', '/', $relative);
        if ($relative === '' || $relative === '.') {
            return $root;
        }
        if (
            str_starts_with($relative, '/')
            || str_contains($relative, "\0")
            || preg_match('#(^|/)\.\.(/|$)#', $relative)
        ) {
            throw new PluginException('Path escapes the plugin directory');
        }
        $full = $root . '/' . $relative;
        if (file_exists($full)) {
            $real = realpath($full);
            if ($real === false || ($real !== $root && !str_starts_with($real, $root . DIRECTORY_SEPARATOR))) {
                throw new PluginException('Path escapes the plugin directory');
            }
            return $real;
        }
        $parent = realpath(dirname($full));
        if ($parent === false || ($parent !== $root && !str_starts_with($parent, $root . DIRECTORY_SEPARATOR))) {
            throw new PluginException('Path escapes the plugin directory');
        }
        return $full;
    }

    /** One stored value, or $default when the key is unset. */
    public function option(string $key, mixed $default = null): mixed
    {
        $this->assertOptionKey($key);
        $stmt = Database::pdo()->prepare(
            'SELECT value_json FROM plugin_options WHERE plugin_id = ? AND option_key = ?'
        );
        $stmt->execute([$this->pluginId, $key]);
        $row = $stmt->fetch();
        if (!$row) {
            return $default;
        }
        return $this->unsealIfSecret($key, json_decode((string) $row['value_json'], true));
    }

    /**
     * One encrypted value. Stored with AES-256-GCM under data/deploy.key, apart from the database, so a copy
     * of sneeze.db does not carry it. Settings of type "secret" in plugin.json are stored this way too, and
     * option() returns their plain text.
     */
    public function secret(string $key): ?string
    {
        $this->assertOptionKey($key);
        $stmt = Database::pdo()->prepare(
            'SELECT value_json FROM plugin_options WHERE plugin_id = ? AND option_key = ?'
        );
        $stmt->execute([$this->pluginId, $key]);
        $row = $stmt->fetch();
        if (!$row) {
            return null;
        }
        $value = json_decode((string) $row['value_json'], true);
        if (!is_string($value) || $value === '') {
            return null;
        }
        return $this->unsealValue($value);
    }

    /** Store an encrypted value. Null or an empty string deletes it. */
    public function setSecret(string $key, ?string $value): void
    {
        $this->assertOptionKey($key);
        if ($value === null || $value === '') {
            $this->setOption($key, null);
            return;
        }
        $this->storeRaw($key, $this->sealValue($value));
    }

    private function sealValue(string $value): string
    {
        try {
            return DeploySecrets::seal(['v' => $value]);
        } catch (DeployException $e) {
            throw new PluginException($e->getMessage());
        }
    }

    private function unsealValue(string $stored): string
    {
        if (!str_starts_with($stored, 'v1:')) {
            return $stored;
        }
        $opened = DeploySecrets::open($stored);
        return $opened['v'] ?? $stored;
    }

    private function isSecretSetting(string $key): bool
    {
        foreach ((array) ($this->manifest['settings'] ?? []) as $field) {
            if (is_array($field) && ($field['key'] ?? '') === $key && ($field['type'] ?? '') === 'secret') {
                return true;
            }
        }
        return false;
    }

    private function unsealIfSecret(string $key, mixed $value): mixed
    {
        if (is_string($value) && $this->isSecretSetting($key)) {
            return $this->unsealValue($value);
        }
        return $value;
    }

    private function storeRaw(string $key, mixed $value): void
    {
        $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        if ($json === false) {
            throw new PluginException('Option value cannot be stored as JSON');
        }
        Database::pdo()->prepare(
            'INSERT INTO plugin_options (plugin_id, option_key, value_json) VALUES (?, ?, ?)
             ON CONFLICT(plugin_id, option_key) DO UPDATE SET value_json = excluded.value_json'
        )->execute([$this->pluginId, $key, $json]);
    }

    /** Store a JSON value. Null deletes the key. */
    public function setOption(string $key, mixed $value): void
    {
        $this->assertOptionKey($key);
        if ($value === null) {
            Database::pdo()->prepare(
                'DELETE FROM plugin_options WHERE plugin_id = ? AND option_key = ?'
            )->execute([$this->pluginId, $key]);
            $this->optionSaved($key, null, $this->isSecretSetting($key));
            return;
        }
        $secret = $this->isSecretSetting($key);
        $plain = $value;
        if (is_string($value) && $value !== '' && $secret) {
            $value = $this->sealValue($value);
        }
        $this->storeRaw($key, $value);
        $this->optionSaved($key, $secret ? null : $plain, $secret);
    }

    /**
     * @return array<string, mixed>
     */
    public function options(): array
    {
        $stmt = Database::pdo()->prepare(
            'SELECT option_key, value_json FROM plugin_options WHERE plugin_id = ? ORDER BY option_key'
        );
        $stmt->execute([$this->pluginId]);
        $out = [];
        foreach ($stmt->fetchAll() as $row) {
            $key = (string) $row['option_key'];
            $out[$key] = $this->unsealIfSecret($key, json_decode((string) $row['value_json'], true));
        }
        return $out;
    }

    /**
     * Listen on a filter. Core hooks require the compile capability.
     */
    public function filter(string $hook, callable $listener, int $priority = 10): void
    {
        $this->guardHook($hook);
        PluginHooks::listen($hook, $listener, $priority, $this->pluginId, 'filter');
    }

    /**
     * Listen on an action. Core hooks require the compile capability.
     */
    public function on(string $hook, callable $listener, int $priority = 10): void
    {
        $this->guardHook($hook);
        PluginHooks::listen($hook, $listener, $priority, $this->pluginId, 'action');
    }

    /**
     * Run a filter and return the resulting value.
     *
     * @param array<string, mixed> $context
     */
    public function apply(string $hook, mixed $value, array $context = []): mixed
    {
        $this->assertHookName($hook);
        return PluginHooks::filter($hook, $value, $context);
    }

    /**
     * Run an action.
     *
     * @param array<string, mixed> $context
     */
    public function do(string $hook, array $context = []): void
    {
        $this->assertHookName($hook);
        PluginHooks::action($hook, $context);
    }

    /**
     * Register an exact route under /api/plugin/{id}/.
     *
     * @param array{admin?: bool, stream?: bool, signed?: bool, http_hosts?: list<string>} $opts http_hosts (API 7)
     *        limits http() inside this route to those of the plugin's hosts, for example an AI route that may only reach one service
     */
    public function route(string $method, string $path, callable $handler, array $opts = []): void
    {
        $this->requireCapability('routes');
        if (isset($opts['http_hosts'])) {
            $limit = array_values(array_filter((array) $opts['http_hosts'], 'is_string'));
            if ($limit === []) {
                throw new PluginException('route http_hosts needs at least one host');
            }
            $inner = $handler;
            $plugin = $this->pluginId;
            $handler = static function (...$args) use ($inner, $limit, $plugin) {
                $before = self::$routeHosts[$plugin] ?? null;
                self::$routeHosts[$plugin] = $limit;
                $result = $inner(...$args);
                // A stream runs after this call returns, so its limit stays for the rest of the request.
                if (!($result instanceof Traversable)) {
                    if ($before === null) {
                        unset(self::$routeHosts[$plugin]);
                    } else {
                        self::$routeHosts[$plugin] = $before;
                    }
                }
                return $result;
            };
        }
        Plugins::addRoute(
            $this->pluginId,
            strtoupper($method),
            self::normalizeRoutePath($path),
            $handler,
            !empty($opts['admin']),
            !empty($opts['stream']),
            !empty($opts['signed'])
        );
    }

    /**
     * Add a deploy target type. The class must implement DeployTarget.
     *
     * @param class-string<DeployTarget> $class
     */
    public function deployTarget(string $class): void
    {
        $this->requireCapability('deploy');
        Deploy::registerType($this->pluginId, $class);
    }

    /**
     * Add a workspace to the studio navigation.
     *
     * @param array<string, mixed> $spec
     */
    public function workspace(array $spec): void
    {
        $this->requireCapability('studio');
        $item = $this->contribution($spec);
        $item['section'] = self::navSection($spec['section'] ?? 'plugins');
        $item['order'] = isset($spec['order']) ? (int) $spec['order'] : 0;
        $this->workspaces[] = $item;
    }

    /**
     * Add a tab to the studio side pane.
     *
     * @param array<string, mixed> $spec
     */
    public function sideTab(array $spec): void
    {
        $this->requireCapability('studio');
        $this->sideTabs[] = $this->contribution($spec);
    }

    /**
     * Mount a panel under the Write tab. It is not cleared when the selection changes.
     *
     * @param array<string, mixed> $spec
     */
    public function writePanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->writePanels[] = $this->contribution($spec);
    }

    /**
     * Mount a panel at the end of the Media workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function mediaPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->mediaPanels[] = $this->contribution($spec);
    }

    /**
     * Mount a panel on the studio dashboard, below the core cards, in #dashboard-plugin-slots.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, order?: int} $spec
     */
    public function dashboardPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $panel = $this->contribution($spec);
        $panel['order'] = max(-1000, min(1000, (int) ($spec['order'] ?? 0)));
        $this->dashboardPanels[] = $panel;
    }

    /**
     * Mount a panel at the end of the Settings workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function settingsPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->settingsPanels[] = $this->contribution($spec);
    }

    /**
     * Mount controls in the top bar, before the user menu.
     *
     * @param array<string, mixed> $spec
     */
    public function toolbarItem(array $spec): void
    {
        $this->requireCapability('studio');
        $this->toolbarItems[] = $this->contribution($spec);
    }

    /**
     * @return array{workspaces: list<array<string, mixed>>, side_tabs: list<array<string, mixed>>, write_panels: list<array<string, mixed>>, media_panels: list<array<string, mixed>>, settings_panels: list<array<string, mixed>>, toolbar_items: list<array<string, mixed>>}
     */
    public function contributions(): array
    {
        return [
            'workspaces' => $this->workspaces,
            'side_tabs' => $this->sideTabs,
            'write_panels' => $this->writePanels,
            'media_panels' => $this->mediaPanels,
            'dashboard_panels' => $this->dashboardPanels,
            'settings_panels' => $this->settingsPanels,
            'toolbar_items' => $this->toolbarItems,
            'page_fields' => $this->pageFields,
            'page_kinds' => $this->pageKinds,
            'nav_destinations' => $this->navDestinations,
            'field_actions' => $this->fieldActions,
            'page_settings_panels' => $this->pageSettingsPanels,
        ];
    }

    /**
     * Declare a custom page field. The studio draws it in the page settings, state.page.meta carries its value,
     * and it is saved with the page. Read it with pageMeta(), or in templates as {{page.meta.<plugin id>.<key>}}.
     *
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function pageField(array $spec): void
    {
        $this->requireCapability('studio');
        $this->pageFields[] = PageMeta::declare($this->pluginId, $spec);
    }

    /**
     * Add a small action button next to block fields in the Write tab, for example an AI "improve" or "write alt text"
     * button. The button calls the handler the plugin script registers with sneeze.studio.onFieldAction(id, fn).
     *
     * @param array{id: string, label: string, types?: list<string>, script?: string, style?: string, admin?: bool, icon?: string} $spec
     */
    public function fieldAction(array $spec): void
    {
        $this->requireCapability('studio');
        $item = $this->contribution($spec);
        $types = [];
        foreach ((array) ($spec['types'] ?? ['text', 'textarea', 'richtext']) as $type) {
            if (is_string($type) && preg_match('/^[a-z]{2,20}$/', $type)) {
                $types[$type] = $type;
            }
        }
        $item['types'] = array_values($types);
        $item['icon'] = mb_substr((string) ($spec['icon'] ?? ''), 0, 4);
        unset($item['html']);
        $this->fieldActions[] = $item;
    }

    /**
     * Mount HTML in the page settings, below SEO & social, in #page-plugin-slots. Listen with
     * sneeze.studio.on("page") to fill it for the open page.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string} $spec
     */
    public function pageSettingsPanel(array $spec): void
    {
        $this->requireCapability('studio');
        $this->pageSettingsPanels[] = $this->contribution($spec);
    }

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
     * Own a kind of page. See the method list for the spec. The kind is stored as "<plugin id>.<id>" on pages.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared kind
     */
    public function pageKind(array $spec): array
    {
        $this->requireCapability('site.write');
        $kind = PageKinds::register($this->pluginId, $spec);
        $this->pageKinds[] = $kind;
        return $kind;
    }

    /**
     * Offer a menu destination (see the method list for the spec). Stored as "<plugin id>.<id>".
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared destination
     */
    public function navDestination(array $spec): array
    {
        $this->requireCapability('site.write');
        $dest = NavDestinations::register($this->pluginId, $spec);
        $this->navDestinations[] = $dest;
        return $dest;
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
     * Render an Atom or RSS feed as XML. spec: title, link (the page the feed describes), url (the feed's own
     * address), description, format ("atom" default or "rss"), id (names the feed for the feed.entries hook) and
     * entries, each {title, url, date, summary?, content?, author?, id?}. Entries are sorted newest first. Write the
     * result with writeSiteFile() and link it with the head.tags hook.
     *
     * @param array<string, mixed> $spec
     */
    public function renderFeed(array $spec): string
    {
        return PluginFeed::render($spec);
    }

    /**
     * Images that have no alt text, newest first, for a plugin that writes alt text.
     *
     * @return list<array<string, mixed>>
     */
    public function mediaWithoutAlt(int $limit = 50, int $offset = 0): array
    {
        $this->requireCapability('site.read');
        $out = [];
        $skip = max(0, $offset);
        $limit = max(1, min(500, $limit));
        foreach ((new MediaStore())->list(['type' => 'image']) as $item) {
            if (trim((string) ($item['alt'] ?? '')) !== '') {
                continue;
            }
            if ($skip > 0) {
                $skip--;
                continue;
            }
            $out[] = $item;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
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
     * Register how this plugin checks its license. The verifier is function (): array and returns
     * {valid: bool, plan?: string, expires?: string|null (ISO date)}. Use it with "premium": true in plugin.json;
     * the Plugins screen shows the result. Sneeze does not store, sell or enforce licenses.
     */
    public function licenseVerifier(callable $verifier): void
    {
        Plugins::$licenseVerifiers[$this->pluginId] = $verifier;
    }

    /**
     * Current license state: {valid, plan, expires}. A plugin without "premium" in plugin.json is always
     * {valid: true, plan: "free"}. A premium plugin without a verifier, or whose verifier throws or has expired, is invalid.
     *
     * @return array{valid: bool, plan: string|null, expires: string|null}
     */
    public function license(): array
    {
        if (empty($this->manifest['premium'])) {
            return ['valid' => true, 'plan' => 'free', 'expires' => null];
        }
        $verifier = Plugins::$licenseVerifiers[$this->pluginId] ?? null;
        if ($verifier === null) {
            return ['valid' => false, 'plan' => null, 'expires' => null];
        }
        try {
            $raw = $verifier();
        } catch (Throwable $e) {
            return ['valid' => false, 'plan' => null, 'expires' => null];
        }
        $raw = is_array($raw) ? $raw : [];
        $expires = isset($raw['expires']) && is_string($raw['expires']) && $raw['expires'] !== '' ? $raw['expires'] : null;
        $valid = !empty($raw['valid']);
        if ($valid && $expires !== null) {
            $time = strtotime($expires);
            $valid = $time !== false && $time > time();
        }
        return [
            'valid' => $valid,
            'plan' => isset($raw['plan']) && is_string($raw['plan']) ? $raw['plan'] : null,
            'expires' => $expires,
        ];
    }

    /**
     * Register the handler of a background job, function (array $payload, array $job): void. Call it from boot().
     * A handler that throws makes the job retry later.
     */
    public function job(string $name, callable $handler): void
    {
        PluginJobs::register($this->pluginId, $name, $handler);
    }

    /**
     * Queue a background job for a handler registered with job(). It runs at the end of the next scheduler run
     * (cron.php, /cron/run or a studio visit) or when runJobs() is called. opts: delay (seconds) and max_attempts
     * (default 3, retried after 1, 4, 9... minutes). Returns the job id.
     *
     * @param array<string, mixed> $payload
     * @param array{delay?: int, max_attempts?: int} $opts
     */
    public function queue(string $name, array $payload = [], array $opts = []): int
    {
        return PluginJobs::queue($this->pluginId, $name, $payload, $opts);
    }

    /**
     * Run this plugin's due jobs now, for up to $seconds seconds. Returns {ran, failed, retried}.
     *
     * @return array{ran: int, failed: int, retried: int}
     */
    public function runJobs(int $seconds = 20): array
    {
        return PluginJobs::runDue(min(120, $seconds), $this->pluginId);
    }

    /**
     * This plugin's jobs, newest first, as {id, name, status (pending, running, done, failed, cancelled), attempts,
     * max_attempts, run_at, last_error, payload}.
     *
     * @return list<array<string, mixed>>
     */
    public function jobs(?string $status = null, int $limit = 50): array
    {
        return PluginJobs::list($this->pluginId, $status, $limit);
    }

    /** Cancel a pending job. Returns false when it already started or finished. */
    public function cancelJob(int $id): bool
    {
        return PluginJobs::cancel($this->pluginId, $id);
    }

    /**
     * Post a notice to the studio notification center (the bell in the header). opts: body, link (a studio
     * route such as "pages/about" or "settings/plugins", or an https URL), level ("info", "success" or
     * "error"), audience ("all" by default, "admins", or "user" with user_id), dedupe_key (an equal notice
     * posted in the last 24 hours is not added again). A plugin may post 30 notices an hour.
     * Returns the id, or null for a duplicate.
     *
     * @param array<string, mixed> $opts
     */
    public function notify(string $title, array $opts = []): ?int
    {
        foreach (['body', 'link', 'level', 'audience', 'dedupe_key'] as $key) {
            if (isset($opts[$key]) && !is_string($opts[$key])) {
                throw new PluginException('notify() option ' . $key . ' must be a string');
            }
        }
        $stmt = Database::pdo()->prepare("SELECT COUNT(*) FROM notifications WHERE source = ? AND created_at > datetime('now', '-1 hour')");
        $stmt->execute([$this->pluginId]);
        if ((int) $stmt->fetchColumn() >= 30) {
            throw new PluginException('Plugin ' . $this->pluginId . ' posted too many notifications this hour');
        }
        try {
            return Notifications::add($title, [
                'kind' => 'plugin',
                'source' => $this->pluginId,
                'body' => $opts['body'] ?? '',
                'link' => $opts['link'] ?? '',
                'level' => $opts['level'] ?? 'info',
                'audience' => $opts['audience'] ?? 'all',
                'user_id' => $opts['user_id'] ?? null,
                'dedupe_key' => isset($opts['dedupe_key']) ? $this->pluginId . ':' . $opts['dedupe_key'] : null,
            ]);
        } catch (InvalidArgumentException $e) {
            throw new PluginException($e->getMessage());
        }
    }

    /**
     * Add to a usage counter of this plugin, for example "tokens" or "requests". Counters are summed per UTC day.
     */
    public function recordUsage(string $metric, float $amount = 1): void
    {
        PluginUsage::record($this->pluginId, $metric, $amount);
    }

    /**
     * Usage totals as {metric: total} for "day" (today), "month" (this calendar month, default) or "all". UTC.
     * Compare them to a plan limit to enforce a quota.
     *
     * @return array<string, int|float>
     */
    public function usage(string $period = 'month'): array
    {
        return PluginUsage::totals($this->pluginId, $period);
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
     * Call an https API. Only hosts in plugin.json "http_hosts" are allowed; private addresses are refused and
     * redirects are not followed. opts: headers, json or body, timeout (seconds, default 60, max 300), and
     * on_chunk (function (string $chunk): void) to receive a streamed body instead of buffering it.
     *
     * @param array<string, mixed> $opts
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public function http(string $method, string $url, array $opts = []): array
    {
        $this->requireCapability('http');
        return PluginHttp::request($this->httpHosts(), $method, $url, $opts);
    }

    /**
     * Hosts http() may call now: plugin.json http_hosts plus the host names an admin typed into the settings
     * listed in http_hosts_from_settings (a bare host or an https address; anything else is ignored).
     *
     * @return list<string>
     */
    public function httpHosts(): array
    {
        $this->requireCapability('http');
        $hosts = array_values(array_filter((array) ($this->manifest['http_hosts'] ?? []), 'is_string'));
        foreach ((array) ($this->manifest['http_hosts_from_settings'] ?? []) as $key) {
            $value = $this->option((string) $key);
            $host = is_string($value) ? self::hostFromSetting($value) : null;
            if ($host !== null) {
                $hosts[] = $host;
            }
        }
        $hosts = array_values(array_unique($hosts));
        // Inside a route with its own http_hosts only those hosts (that the plugin may call anyway) are open.
        if (isset(self::$routeHosts[$this->pluginId])) {
            $allowed = self::$routeHosts[$this->pluginId];
            $hosts = array_values(array_filter($hosts, static fn (string $h): bool => in_array($h, $allowed, true)));
        }
        return $hosts;
    }

    /** A host name from what an admin typed: "mastodon.social", "https://mastodon.social/@me". Null when it is not a plain public host name. */
    private static function hostFromSetting(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (preg_match('#^https://#', $value) === 1) {
            $value = (string) parse_url($value, PHP_URL_HOST);
        } elseif (str_contains($value, '/') || str_contains($value, ':') || str_contains($value, '@')) {
            return null;
        }
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $value) !== 1) {
            return null;
        }
        // An address such as 10.0.0.1 or 127.1 is not a host name an admin picks for a service.
        if (preg_match('/^[0-9.]+$/', $value) === 1 || preg_match('/\.(local|internal|localhost|lan|home|corp)$/', $value) === 1) {
            return null;
        }
        return $value;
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
     * @param string|list<string> $to
     * @param array{reply_to?: string, from_name?: string} $opts
     */
    public function mail(string|array $to, string $subject, string $html, string $text = '', array $opts = []): bool
    {
        $this->requireCapability('mail');
        return Mailer::send($this->pluginId, $to, $subject, $html, $text, $opts);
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

    public function signedUrl(string $path, int $ttl = SignedLinks::DEFAULT_TTL, string $label = ''): string
    {
        $this->requireCapability('routes');
        $path = self::normalizeRoutePath($path);
        $registered = false;
        foreach (Plugins::routesOf($this->pluginId) as $route) {
            if ($route['path'] === $path && !empty($route['signed'])) {
                $registered = true;
            }
        }
        if (!$registered) {
            throw new PluginException('No signed GET route "' . $path . '". Register it with route("GET", path, handler, ["signed" => true]).');
        }
        $sig = SignedLinks::create($this->pluginId, $path, $ttl, $label);
        return Config::sneezeOrigin() . Config::routeUrl('api/plugin/' . $this->pluginId . ($path === '' ? '' : '/' . $path)) . '?sig=' . $sig;
    }

    /** @return list<array<string, mixed>> */
    public function signedUrls(?string $path = null): array
    {
        $this->requireCapability('routes');
        return SignedLinks::list($this->pluginId, $path === null ? null : self::normalizeRoutePath($path));
    }

    public function revokeSignedUrl(int $id): bool
    {
        $this->requireCapability('routes');
        return SignedLinks::revoke($this->pluginId, $id);
    }

    public function revokeSignedUrls(string $path): int
    {
        $this->requireCapability('routes');
        return SignedLinks::revokePath($this->pluginId, self::normalizeRoutePath($path));
    }

    private static function navSection(mixed $section): string
    {
        $section = is_string($section) ? $section : '';
        if (!in_array($section, ['content', 'site', 'system', 'plugins'], true)) {
            return 'plugins';
        }
        return $section;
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
     * Strip disallowed tags and attributes. options.profile: "basic" (default), "rich" (adds details, summary, mark,
     * audio, video, source) or "embed" (rich plus iframes from https hosts in options.hosts, default YouTube
     * no-cookie, Vimeo, Spotify and SoundCloud).
     *
     * @param array{profile?: string, hosts?: list<string>} $options
     */
    public function cleanHtml(string $html, array $options = []): string
    {
        $profile = (string) ($options['profile'] ?? 'basic');
        if (!in_array($profile, ['basic', 'rich', 'embed'], true)) {
            throw new PluginException('cleanHtml profile must be basic, rich or embed');
        }
        return (new Sanitizer($profile, array_values(array_map('strval', (array) ($options['hosts'] ?? [])))))->clean($html);
    }

    /**
     * Render a block tree as a published page does, without editor chrome. See the method list.
     *
     * @param list<array<string, mixed>> $tree
     * @param array<string, mixed> $page
     */
    public function renderBlocks(array $tree, array $page = []): string
    {
        $this->requireCapability('site.read');
        return (new Compiler())->renderTree($tree, $page);
    }

    /** @param array<string, mixed> $page */
    public function renderGlobalSection(int $id, array $page = []): string
    {
        $this->requireCapability('site.read');
        return (new Compiler())->renderGlobalSection($id, $page);
    }

    /** @param array<string, mixed> $data */
    public function blockPreview(string $slug, array $data): string
    {
        $this->requireCapability('site.read');
        return (new Compiler())->blockPreview($slug, $data);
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
            'title' => (string) Config::get('site_title', 'Sneeze'),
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

    /**
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function media(array $filter = []): array
    {
        $this->requireCapability('site.read');
        return (new MediaStore())->list($filter);
    }

    /** @return array<string, mixed> */
    public function mediaItem(int $id): array
    {
        $this->requireCapability('site.read');
        $store = new MediaStore();
        if ($store->list(['ids' => [$id]]) === []) {
            throw new PluginException('Media not found');
        }
        return $this->failAsException(static fn (): array => $store->get($id));
    }

    /** @return list<array<string, mixed>> */
    public function mediaFolders(): array
    {
        $this->requireCapability('site.read');
        return MediaStore::folders();
    }

    /** @return list<array{tag: string, count: int}> */
    public function mediaTags(): array
    {
        $this->requireCapability('site.read');
        return MediaStore::tags();
    }

    /** @return array<string, mixed>|null */
    public function mediaByPath(string $path): ?array
    {
        $this->requireCapability('site.read');
        return (new MediaStore())->byPath($path);
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function renderImage(array $spec): string
    {
        $this->requireCapability('site.read');
        foreach ($spec['layers'] ?? [] as $i => $layer) {
            if (is_array($layer) && isset($layer['text']) && is_string($layer['font'] ?? null)) {
                $spec['layers'][$i]['font_path'] = $this->path($layer['font']);
                unset($spec['layers'][$i]['font']);
            }
        }
        return ImageComposer::render($spec);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rendition(int $id, array $options): ?array
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling() && ($options['create'] ?? true) !== false) {
            throw new PluginException('rendition() cannot be called from a compile hook; pass create: false to look up an existing rendition');
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new PluginException('Media not found');
        }
        return MediaRenditions::make($row, $options);
    }

    /**
     * @param list<int> $ids
     */
    public function setMediaReferences(string $ref, array $ids, string $label = ''): void
    {
        $this->requireCapability('site.write');
        MediaStore::setReferences($this->pluginId, $ref, array_map('intval', $ids), $label);
    }

    /** @return list<array<string, mixed>> */
    public function mediaUsage(int $id): array
    {
        $this->requireCapability('site.read');
        return MediaStore::usage($id);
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
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function userField(array $spec): void
    {
        $this->requireCapability('studio');
        UserProfiles::declare($this->pluginId, $spec);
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

    /**
     * @param array<string, mixed>|null $draft
     */
    public function preview(int $pageId, ?array $draft = null): string
    {
        $this->requireCapability('site.read');
        if (Compiler::isCompiling()) {
            throw new PluginException('preview() cannot be called from a compile hook');
        }
        return (new Compiler())->compilePage($pageId, true, $draft);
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

    /** @param callable(): array<string, mixed> $run */
    private function asPlugin(callable $run): array
    {
        $previous = PageRepository::$actingPlugin;
        PageRepository::$actingPlugin = $this->pluginId;
        try {
            return $run();
        } finally {
            PageRepository::$actingPlugin = $previous;
        }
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

    /** @return array<string, mixed> */
    public function importMedia(string $relativePath, array $options = []): array
    {
        $this->requireCapability('site.write');
        $abs = $this->path($relativePath);
        if (!is_file($abs)) {
            throw new PluginException('File not found');
        }
        return $this->ingestFile($abs, basename($abs), $options);
    }

    /**
     * Store raw file bytes in the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaBytes(string $filename, string $contents, array $options = []): array
    {
        $this->requireCapability('site.write');
        if ($contents === '') {
            throw new PluginException('File is empty');
        }
        if (strlen($contents) > MediaStore::absoluteMaxBytes()) {
            throw new PluginException('File too large');
        }
        $filename = basename(str_replace('\\', '/', $filename));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            throw new PluginException('Filename is invalid');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'sneeze-media-');
        if ($tmp === false) {
            throw new PluginException('Could not store media');
        }
        try {
            if (file_put_contents($tmp, $contents) === false) {
                throw new PluginException('Could not store media');
            }
            return $this->ingestFile($tmp, $filename, $options);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Download an http or https URL into the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaFromUrl(string $url, ?string $filename = null, array $options = []): array
    {
        $this->requireCapability('site.write');
        $filename = $this->mediaNameFromUrl($url, $filename);
        $tmp = tempnam(sys_get_temp_dir(), 'sneeze-media-');
        if ($tmp === false) {
            throw new PluginException('Could not store media');
        }
        $in = null;
        $out = null;
        try {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 15,
                    'follow_location' => 1,
                    'max_redirects' => 3,
                    'header' => "User-Agent: Sneeze\r\n",
                ],
            ]);
            $in = @fopen($url, 'rb', false, $context);
            if ($in === false) {
                throw new PluginException('Could not fetch media');
            }
            $meta = stream_get_meta_data($in);
            $final = (string) ($meta['uri'] ?? $url);
            $finalScheme = strtolower((string) (parse_url($final, PHP_URL_SCHEME) ?: ''));
            if (!in_array($finalScheme, ['http', 'https'], true)) {
                throw new PluginException('Media URL must be http or https');
            }
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw new PluginException('Could not store media');
            }
            $size = 0;
            $max = MediaStore::absoluteMaxBytes();
            while (!feof($in)) {
                $chunk = fread($in, 8192);
                if ($chunk === false) {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $max) {
                    throw new PluginException('File too large');
                }
                fwrite($out, $chunk);
            }
            fclose($out);
            $out = null;
            fclose($in);
            $in = null;
            if ($size < 1) {
                throw new PluginException('File is empty');
            }
            return $this->ingestFile($tmp, $filename, $options);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMedia(int $id, array $data): array
    {
        $this->requireCapability('site.write');
        return (new MediaStore())->update($id, $data);
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function updateMediaMany(array $ids, array $data): array
    {
        $this->requireCapability('site.write');
        return (new MediaStore())->updateMany($ids, $data);
    }

    /** @return array<string, mixed> */
    public function replaceMedia(int $id, string $relativePath): array
    {
        $this->requireCapability('site.write');
        $abs = $this->path($relativePath);
        if (!is_file($abs)) {
            throw new PluginException('File not found');
        }
        $user = Auth::user();
        return (new MediaStore())->replaceFromPath($id, $abs, $user ? (int) $user['id'] : 0);
    }

    public function deleteMedia(int $id, bool $force = false): void
    {
        $this->requireCapability('site.write');
        (new MediaStore())->delete($id, $force);
    }

    /** @return array<string, mixed> */
    public function createMediaFolder(string $name, ?int $parentId = null): array
    {
        $this->requireCapability('site.write');
        return MediaStore::createFolder($name, $parentId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMediaFolder(int $id, array $data): array
    {
        $this->requireCapability('site.write');
        return MediaStore::updateFolder($id, $data);
    }

    public function deleteMediaFolder(int $id): void
    {
        $this->requireCapability('site.write');
        MediaStore::deleteFolder($id);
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

    /**
     * @return array<string, mixed>
     */
    /**
     * Run code that reports errors with Response::error() so that an error becomes a
     * PluginException (same message) instead of an HTTP response that ends the request.
     *
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    private function failAsException(callable $fn): mixed
    {
        $before = Response::$throw;
        Response::$throw = true;
        try {
            return $fn();
        } catch (PluginException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new PluginException($e->getMessage(), 0, $e);
        } finally {
            Response::$throw = $before;
        }
    }

    private function ingestFile(string $path, string $filename, array $options = []): array
    {
        $user = Auth::user();
        $meta = array_intersect_key($options, array_flip(['folder_id', 'tags', 'title', 'alt', 'caption', 'dedupe']));
        $item = $this->failAsException(static fn (): ?array => (new MediaStore())->ingest($path, $filename, $user ? (int) $user['id'] : 0, true, $meta));
        if ($item === null) {
            throw new PluginException('Could not import media');
        }
        return $item;
    }

    private function mediaNameFromUrl(string $url, ?string $filename): string
    {
        if (preg_match('/[\r\n\0]/', $url)) {
            throw new PluginException('Media URL must be http or https');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new PluginException('Media URL must be http or https');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new PluginException('Media URL must be http or https');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new PluginException('Media URL must be http or https');
        }
        $name = $filename ?? '';
        $name = basename(str_replace('\\', '/', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            $pathName = basename((string) ($parts['path'] ?? ''));
            $name = ($pathName !== '' && $pathName !== '.' && $pathName !== '..') ? $pathName : 'download';
        }
        return $name;
    }

    /**
     * Compile one document from a template and slot HTML. No block tree.
     *
     * @param array<string, mixed> $spec
     */
    public function compileDocument(array $spec): string
    {
        $this->requireCapability('compile');
        if (Compiler::isCompiling()) {
            throw new PluginException('compileDocument() cannot be called from a compile hook');
        }
        if (!is_array($spec['page'] ?? null)) {
            throw new PluginException('compileDocument requires a page');
        }
        $templateId = (int) ($spec['template_id'] ?? 0);
        $inline = $spec['template'] ?? null;
        if ($templateId < 1 && !is_array($inline)) {
            throw new PluginException('compileDocument requires a template');
        }
        if ($templateId < 1 && !is_string($inline['html'] ?? null)) {
            throw new PluginException('compileDocument requires template html');
        }
        if (array_key_exists('content', $spec) && !is_string($spec['content'])) {
            throw new PluginException('compileDocument content must be a string');
        }
        if (array_key_exists('extra_css', $spec) && !is_string($spec['extra_css'])) {
            throw new PluginException('compileDocument extra_css must be a string');
        }
        if (array_key_exists('alternates', $spec) && !is_array($spec['alternates'])) {
            throw new PluginException('compileDocument alternates must be a list of {lang, url}');
        }
        foreach (['lang', 'og_type', 'subject'] as $key) {
            if (array_key_exists($key, $spec) && !is_string($spec[$key])) {
                throw new PluginException('compileDocument ' . $key . ' must be a string');
            }
        }
        return (new Compiler())->compileDocument($spec);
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
     * URL path of a studio route. "plugin/<workspace id>" (one of this plugin's workspaces) opens that workspace;
     * params become its query string and reach the workspace script as sneeze.studio.params().
     *
     * @param array<string, scalar|null> $params
     */
    public function studioUrl(string $path = '', array $params = []): string
    {
        $path = ltrim($path, '/');
        $query = '';
        if (($cut = strpos($path, '?')) !== false) {
            $query = substr($path, $cut + 1);
            $path = substr($path, 0, $cut);
        }
        if (preg_match('#^plugin/[^/]+$#', $path) === 1) {
            $path = 'plugin/' . $this->pluginId . '/' . substr($path, 7);
        }
        $extra = http_build_query(array_filter($params, static fn (mixed $v): bool => $v !== null && is_scalar($v)));
        $query = implode('&', array_filter([$query, $extra], static fn (string $q): bool => $q !== ''));
        return Config::routeUrl($path) . ($query !== '' ? '?' . $query : '');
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
        if (array_key_exists('assets', $spec)) {
            if (!is_array($spec['assets'])) {
                throw new PluginException('registerBlockType() assets must be {css?: path, js?: path}');
            }
            foreach ($spec['assets'] as $kind => $relative) {
                if (!in_array($kind, ['css', 'js'], true) || !is_string($relative) || $relative === '') {
                    throw new PluginException('registerBlockType() assets takes css and js, each a file in the plugin folder');
                }
                $full = $this->path($relative);
                if (!is_file($full) || strtolower(pathinfo($full, PATHINFO_EXTENSION)) !== $kind) {
                    throw new PluginException('registerBlockType() assets.' . $kind . ' must be an existing .' . $kind . ' file in the plugin folder');
                }
                $sources[$kind] = $full;
            }
        }
        return PluginBlockTypes::register($this->pluginId, $spec, $sources);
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
        $taxonomy = new PluginTaxonomy($this, $id);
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

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function pageListColumn(array $spec): array
    {
        $this->requireCapability('studio');
        return PluginListColumns::register($this->pluginId, $spec);
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function responsiveImage(int $mediaId, array $spec = []): string
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling() && ($spec['create'] ?? true) !== false) {
            throw new PluginException('responsiveImage() cannot be called from a compile hook; pass create: false to use only existing renditions');
        }
        return ResponsiveImage::html($mediaId, $spec);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|string
     */
    public function jsonLd(string $type, array $data, bool $asTag = false): array|string
    {
        $node = StructuredData::build($type, $data);
        return $asTag ? (StructuredData::tags([$node])[0] ?? '') : $node;
    }

    /** @param callable(): mixed $check */
    public function healthCheck(callable $check): void
    {
        Plugins::$healthChecks[$this->pluginId] = $check;
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context = []): void
    {
        PluginLog::write($this->pluginId, $level, $message, $context);
    }

    /** Fire option.saved, but not again from inside one of its own listeners (a listener may set options). */
    private function optionSaved(string $key, mixed $value, bool $secret): void
    {
        static $firing = false;
        if ($firing) {
            return;
        }
        $firing = true;
        try {
            PluginHooks::action(PluginHooks::OPTION_SAVED, ['plugin' => $this->pluginId, 'key' => $key, 'value' => $value, 'secret' => $secret]);
        } finally {
            $firing = false;
        }
    }

    private function requireCapability(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new PluginException('Plugin ' . $this->pluginId . ' is missing capability ' . $capability);
        }
    }

    private function guardHook(string $hook): void
    {
        $this->assertHookName($hook);
        if (PluginHooks::isCore($hook)) {
            $this->requireCapability('compile');
        }
    }

    private function assertHookName(string $hook): void
    {
        if (!preg_match('/^[a-z][a-z0-9._-]{0,80}$/', $hook)) {
            throw new PluginException('Hook name is invalid');
        }
    }

    private function assertOptionKey(string $key): void
    {
        if (!preg_match('/^[a-z][a-z0-9_]{0,40}$/', $key)) {
            throw new PluginException('Option key is invalid');
        }
    }

    private static function normalizeRoutePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');
        if ($path === '') {
            return '';
        }
        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) || str_contains($path, '//')) {
            throw new PluginException('Route path is invalid');
        }
        if (!preg_match('#^[a-zA-Z0-9._/-]+$#', $path)) {
            throw new PluginException('Route path is invalid');
        }
        return $path;
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function contribution(array $spec): array
    {
        $id = $spec['id'] ?? '';
        $label = $spec['label'] ?? '';
        if (!is_string($id) || !preg_match(PluginManifest::ID_PATTERN, $id)) {
            throw new PluginException('Studio contribution id is invalid');
        }
        if (!is_string($label) || trim($label) === '') {
            throw new PluginException('Studio contribution label is required');
        }
        $html = (string) ($spec['html'] ?? '');
        if (strlen($html) > 200000) {
            throw new PluginException('Studio contribution HTML is too large');
        }
        return [
            'id' => $id,
            'label' => trim($label),
            'admin' => !empty($spec['admin']),
            'html' => $html,
            'script_url' => $this->assetUrl(isset($spec['script']) ? (string) $spec['script'] : ''),
            'style_url' => $this->assetUrl(isset($spec['style']) ? (string) $spec['style'] : ''),
            'plugin_id' => $this->pluginId,
            'plugin_name' => (string) ($this->manifest['name'] ?? $this->pluginId),
        ];
    }

    private function assetUrl(string $relative): ?string
    {
        if ($relative === '') {
            return null;
        }
        $relative = str_replace('\\', '/', $relative);
        if (!str_starts_with($relative, 'assets/')) {
            throw new PluginException('Studio assets must live under assets/');
        }
        $inside = substr($relative, strlen('assets/'));
        $abs = $this->path('assets/' . $inside);
        if (!is_file($abs)) {
            throw new PluginException('Studio asset not found: ' . $relative);
        }
        $ext = strtolower(pathinfo($abs, PATHINFO_EXTENSION));
        if (!in_array($ext, Plugins::ASSET_EXTENSIONS, true)) {
            throw new PluginException('Studio asset type is not allowed');
        }
        return 'plugin-assets/' . $this->pluginId . '/' . $inside;
    }
}
