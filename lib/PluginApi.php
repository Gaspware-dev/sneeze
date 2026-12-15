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
     * API 8 made the registries uniform: starterTheme() adds a starter theme, pageKinds() and deployTargets() list what is registered
     * (deployTarget() and pageKind() already existed), and the calls are split into per-capability facades behind this class.
     * API 9 added what a slider plugin needs: pickMedia({multiple, max}) in the studio bridge, assets.lazy for
     * registerBlockType() with assetUrl(), file downloads from plugin routes with download(), downloadFile()
     * and tempFile(), and mediaFile() for reading a library original (published or not) by path.
     * Everything in API 1 to 8 keeps working unchanged.
     */
    public const VERSION = 9;

    /** Oldest plugin API this Sneeze still loads. */
    public const MIN_VERSION = 1;

    /** @var array<string, mixed> */
    private array $manifest;

    private string $pluginId;

    private string $pluginVersion;

    private string $directory;

    /** @var list<string> */
    private array $capabilities;

    private PluginApiContext $ctx;

    /** @var array<string, PluginApiPart> */
    private array $parts = [];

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
        $this->ctx = new PluginApiContext($manifest, $this->pluginId, $this->pluginVersion, $this->directory);
    }

    private function part(string $class): PluginApiPart
    {
        return $this->parts[$class] ??= new $class($this, $this->ctx);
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
            self::method('routes', 'route', 'Handle /api/plugin/{id}/{path}. The handler is function (array $body, array $query, array $files): array|string|PluginDownload (API 9: return download() or downloadFile() to send a file). opts.stream returns a generator of event arrays and is sent as text/event-stream. Auth is required. Non-GET requests require CSRF. opts.admin requires an admin. opts.signed (GET only, not with admin or stream) lets anyone with a link from signedUrl() read the route without signing in; the handler then runs with nobody signed in.', 'method: string, path: string, handler: callable, opts?: {admin?: bool, stream?: bool, signed?: bool}', 'void', 'routes'),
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
            self::method('site.read', 'mediaFile', 'API 9. A readable absolute path to the current original file of a library item, whether or not it has been published (an unpublished original lives in the private draft area, which readSiteFile() cannot see). There is no size limit, so it works for videos and large photos: copy the file into a zip with ZipArchive::addFile() or stream it, never load it whole. The path can be passed to downloadFile() in the same request, which sends it and never deletes it. The file is read-only by contract: never write to, move or delete it; use replaceMedia() or deleteMedia(). Throws PluginException ("Media not found") when the id does not exist, like mediaItem(), and "Media file is missing" when the item has no file on disk.', 'id: int', 'string (absolute path)', 'site.read'),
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
            self::method('site.write', 'registerBlockType', 'API 7. A block type shipped in code. spec: slug (stored as "<plugin id>-<slug>"), name, category, icon, schema (the same fields and slots as a block type made in the studio; see "Block schema fields (API 7)" in the notes), css, js, assets and render(data, context): string, which returns the block HTML at publish time (context: {preview, page, block}). render() runs during compile, so it cannot call responsiveImage() or rendition() unless it passes create: false. css and js are added to a page only when the page contains a block of this type, once per page, inlined in the page. assets: {css?: "path", js?: "path"} names files in the plugin folder instead: Sneeze copies each to plugin-assets/<plugin id>/<slug>.css or .js in the site folder (again only when the file changed), declares it with declareOutput() (so it is deployed, kept across publishes and removed on uninstall) and links it from every page that uses the type with <link rel="stylesheet"> and <script defer src>, with a ?v= hash so browsers fetch a changed file. In the studio preview the file content is inlined. API 9 adds assets.lazy: {name: "path"}, any number of .js or .css files in the plugin folder (names are lower case letters, digits, - and _). Sneeze copies them to plugin-assets/<plugin id>/<slug>--<name>.<js|css>, declares them with declareOutput() like the other assets (deployed, kept across publishes, removed on uninstall) but does not link them from any page. Get the published URL with assetUrl(slug, name) in render() and let the block script load it with import(), a script or a link only when needed. css/js and assets can be used together. The type is read-only in the studio and is removed on uninstall when no page uses it. Call it from boot().', 'spec: {slug: string, name: string, category?: string, icon?: string, schema?: array, css?: string, js?: string, assets?: {css?: string, js?: string, lazy?: array<string, string>}, render: callable}', 'array', 'site.write'),
            self::method('site.read', 'blockUsage', 'API 7. The pages that contain a block of a type. slug is the full block type slug or, for a type this plugin registered, the short slug given to registerBlockType(). filter {key, value} keeps blocks whose data[key] equals value (compared as strings, so 12 matches "12"). Returns [{page_id, slug, title, status, block_ids, via_global?, archived?}], one entry per page, ordered by page id. Blocks inside a Global section count for every page that places the section; via_global is then the section id and block_ids are the ids inside the section. The saved draft is searched, not the published HTML. Only ordinary pages are listed (not the pages that hold global sections), and a page in the trash is not.', 'slug: string, filter?: {key: string, value: scalar}', 'list<array>', 'site.read'),
            self::method('site.read', 'publishPlan', 'API 7. A dry run of publishing: compile the pages (all active pages, or the ids given) and report what would change on disk, without writing anything or touching history. Each entry is {page_id, slug, path, status: "new"|"changed"|"unchanged"|"error"}. Generated pages are listed with page_id 0.', 'ids?: list<int>', 'list<array>', 'site.read'),
            self::method('site.write', 'taxonomy', 'API 7. Tags, categories or any grouping of pages, stored in two tables the plugin owns. The object has addTerm(), term(), terms() (with counts), removeTerm(), assign(pageId, terms), termsFor(pageId) and pagesFor(slug). Pages get {{page.terms.<id>}} in templates (a list of {slug, name, parent, data}). id is lowercase letters, digits and _.', 'id: string', 'PluginTaxonomy', 'site.write'),
            self::method('studio', 'pageListColumn', 'API 7. A column or badge on the studio Pages list. spec: id, label, key (a page meta key of this plugin to show), badges ({value: {label, tone: neutral|good|warn|bad}} to draw values as badges) and order. Values for computed columns come from the pages.column_values filter.', 'spec: {id: string, label: string, key?: string, badges?: array, order?: int}', 'array', 'studio'),
            self::method('site.write', 'responsiveImage', 'API 7. Static picture markup for a library image: renditions at several widths as srcset (and WebP sources where the server can write them), width and height set, lazy loading. spec: widths (default 480, 960, 1600; never above the original), sizes, alt, class, loading, webp, from (the page slug the markup goes on, for relative paths), width, height, create. The files are ordinary files in the media folder. It writes renditions, so it throws "cannot be called from a compile hook" in compile hooks, in filters that run during compile and in a registerBlockType() render() callback. For compile code pass create: false: the markup then uses only renditions that already exist (make them earlier, for example when the item is chosen in the studio, with a call from a route or an action) and falls back to the original file without srcset; nothing is written.', 'media_id: int, spec?: array', 'string', 'site.write'),
            self::method('html', 'jsonLd', 'API 7. A schema.org node for structured data: Article, BlogPosting and NewsArticle (title, url, published, modified, author, image, description, publisher), BreadcrumbList (items: [{name, url}]), FAQPage (items: [{q, a}]), or any other type with its properties. Returns the array; with as_tag it returns the <script type="application/ld+json"> tag for the head.tags or structured.data filters.', 'type: string, data: array, as_tag?: bool', 'array|string', null),
            self::method('identity', 'healthCheck', 'API 7. A callback the Plugins screen runs to show the plugin\'s own status (a missing key, an unreachable service). Return true or null for ok, false for a problem, a string for a note, or {status: ok|warn|error, message}. A throw shows as an error. Keep it quick (no slow network calls). Call it from boot().', 'check: callable', 'void', null),
            self::method('identity', 'log', 'API 7. Write a line to Settings → Activity under this plugin\'s name, for what happened that an admin may need to see. level is info, warning or error.', 'level: string, message: string, context?: array', 'void', null),
            self::method('routes', 'download', 'API 9. Return this from a route handler to send bytes as a file download instead of JSON or HTML. Sneeze sends Content-Type (contentType, default application/octet-stream), Content-Disposition: attachment with the file name (an ASCII fallback plus filename*=UTF-8), X-Content-Type-Options: nosniff and Cache-Control: private, no-store. The route needs the usual sign-in and, for POST, CSRF; a GET route works as a plain link. The bytes are held in memory, so the limit is 32 MB: for anything larger write a file with tempFile() and return downloadFile(). The content type must look like type/subtype (an optional ; charset= is allowed). Downloads are not available on signed routes.', 'bytes: string, filename: string, contentType?: string', 'PluginDownload (return it from the handler)', 'routes'),
            self::method('routes', 'downloadFile', 'API 9. Like download(), but sends a file from disk in 64 KB chunks, so it is not held in memory; the limit is 512 MB. path has to be a file inside this plugin\'s folder, a file made with tempFile() in this request or a recent one, or a library original returned by mediaFile() in this request; any other path throws, so a handler cannot be made to send arbitrary files. A tempFile() file is deleted after it was sent; a mediaFile() original never is.', 'path: string, filename: string, contentType?: string', 'PluginDownload (return it from the handler)', 'routes'),
            self::method('routes', 'tempFile', 'API 9. A new empty temporary file (in the system temp folder, named sneeze-dl-<plugin id>-...) this plugin may write to, for example a zip built with ZipArchive, and then send with downloadFile(). Sneeze deletes it after sending; delete it yourself if you do not send it.', '', 'string (absolute path)', 'routes'),
            self::method('site.read', 'assetUrl', 'API 9. The published URL, with the ?v= hash, of a lazy asset of a block type this plugin registered with registerBlockType() assets.lazy. slug is the slug you registered; name is the key in assets.lazy. Call it in render() and put the URL in the markup (for example a data-lightbox-js attribute) for the block script to load. Throws when the type or name is unknown.', 'slug: string, name: string', 'string', 'site.read'),
            self::method('registry', 'starterTheme', 'API 8. Add a starter theme (name, description, mode light|dark, swatch colours, tokens, css) to the Starters list in Settings → Design. It is applied like a built-in starter and stored as "<plugin id>.<id>".', 'spec: array', 'array (the registered theme)', 'studio'),
            self::method('registry', 'pageKinds', 'API 8. Every page kind registered right now, with the plugin that owns it. Register your own with pageKind().', '', 'list of page kind arrays', 'site.read'),
            self::method('registry', 'deployTargets', 'API 8. The deploy target types available now: built-in ftp, sftp, s3, netlify and github plus those plugins added with deployTarget(). Each entry is {type, class, owner} with owner "core" or a plugin id.', '', 'list of {type, class, owner}', 'deploy'),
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
        $this->facadeRoutes()->route($method, $path, $handler, $opts);
    }

    /**
     * Add a deploy target type. The class must implement DeployTarget.
     *
     * @param class-string<DeployTarget> $class
     */
    public function deployTarget(string $class): void
    {
        $this->facadeDeploy()->deployTarget($class);
    }

    /**
     * Add a workspace to the studio navigation.
     *
     * @param array<string, mixed> $spec
     */
    public function workspace(array $spec): void
    {
        $this->facadeStudio()->workspace($spec);
    }

    /**
     * Add a tab to the studio side pane.
     *
     * @param array<string, mixed> $spec
     */
    public function sideTab(array $spec): void
    {
        $this->facadeStudio()->sideTab($spec);
    }

    /**
     * Mount a panel under the Write tab. It is not cleared when the selection changes.
     *
     * @param array<string, mixed> $spec
     */
    public function writePanel(array $spec): void
    {
        $this->facadeStudio()->writePanel($spec);
    }

    /**
     * Mount a panel at the end of the Media workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function mediaPanel(array $spec): void
    {
        $this->facadeStudio()->mediaPanel($spec);
    }

    /**
     * Mount a panel on the studio dashboard, below the core cards, in #dashboard-plugin-slots.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, order?: int} $spec
     */
    public function dashboardPanel(array $spec): void
    {
        $this->facadeStudio()->dashboardPanel($spec);
    }

    /**
     * Mount a panel at the end of the Settings workspace.
     *
     * @param array<string, mixed> $spec
     */
    public function settingsPanel(array $spec): void
    {
        $this->facadeStudio()->settingsPanel($spec);
    }

    /**
     * Mount controls in the top bar, before the user menu.
     *
     * @param array<string, mixed> $spec
     */
    public function toolbarItem(array $spec): void
    {
        $this->facadeStudio()->toolbarItem($spec);
    }

    /**
     * @return array{workspaces: list<array<string, mixed>>, side_tabs: list<array<string, mixed>>, write_panels: list<array<string, mixed>>, media_panels: list<array<string, mixed>>, settings_panels: list<array<string, mixed>>, toolbar_items: list<array<string, mixed>>}
     */
    public function contributions(): array
    {
        return $this->facadeStudio()->contributions();
    }

    /**
     * Declare a custom page field. The studio draws it in the page settings, state.page.meta carries its value,
     * and it is saved with the page. Read it with pageMeta(), or in templates as {{page.meta.<plugin id>.<key>}}.
     *
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function pageField(array $spec): void
    {
        $this->facadeStudio()->pageField($spec);
    }

    /**
     * Add a small action button next to block fields in the Write tab, for example an AI "improve" or "write alt text"
     * button. The button calls the handler the plugin script registers with sneeze.studio.onFieldAction(id, fn).
     *
     * @param array{id: string, label: string, types?: list<string>, script?: string, style?: string, admin?: bool, icon?: string} $spec
     */
    public function fieldAction(array $spec): void
    {
        $this->facadeStudio()->fieldAction($spec);
    }

    /**
     * Mount HTML in the page settings, below SEO & social, in #page-plugin-slots. Listen with
     * sneeze.studio.on("page") to fill it for the open page.
     *
     * @param array{id: string, label: string, admin?: bool, html?: string, script?: string, style?: string} $spec
     */
    public function pageSettingsPanel(array $spec): void
    {
        $this->facadeStudio()->pageSettingsPanel($spec);
    }

    /**
     * @return array<string, mixed>
     */
    public function redirect(string $from, string $to, int $status = 301): array
    {
        return $this->facadeSite()->redirect($from, $to, $status);
    }

    /** @return list<array<string, mixed>> */
    public function redirects(?string $source = null): array
    {
        return $this->facadeSite()->redirects($source);
    }

    public function removeRedirect(int $id): void
    {
        $this->facadeSite()->removeRedirect($id);
    }

    /** @return array{enabled: bool, default: string, items: list<array{code: string, label: string}>} */
    public function languages(): array
    {
        return $this->facadeSite()->languages();
    }

    public function langPath(string $slug, string $lang): string
    {
        return $this->facadeSite()->langPath($slug, $lang);
    }

    /** @return list<array<string, string>> */
    public function checkLinks(string $html, string $slug): array
    {
        return $this->facadeSite()->checkLinks($html, $slug);
    }

    /** @return list<array<string, string>> */
    public function checkAccessibility(string $html): array
    {
        return $this->facadeSite()->checkAccessibility($html);
    }

    /**
     * Own a kind of page. See the method list for the spec. The kind is stored as "<plugin id>.<id>" on pages.
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared kind
     */
    public function pageKind(array $spec): array
    {
        return $this->facadeStudio()->pageKind($spec);
    }

    /**
     * Offer a menu destination (see the method list for the spec). Stored as "<plugin id>.<id>".
     *
     * @param array<string, mixed> $spec
     * @return array<string, mixed> the declared destination
     */
    public function navDestination(array $spec): array
    {
        return $this->facadeStudio()->navDestination($spec);
    }

    /**
     * Keep page addresses that start with a prefix (such as "blog/") for this plugin. The studio and other plugins
     * get a 409 when they create or rename a page into it; this plugin's own createPage() and updatePage() calls pass.
     * Existing pages are not moved.
     */
    public function reserveSlugPrefix(string $prefix): void
    {
        $this->facadeSite()->reserveSlugPrefix($prefix);
    }

    /**
     * Pages that have a value for one of this plugin's page meta keys, without block trees.
     *
     * @return list<array<string, mixed>>
     */
    public function pagesWithMeta(string $key, mixed $value = null): array
    {
        return $this->facadeSite()->pagesWithMeta($key, $value);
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
        return $this->facadeSite()->rebuildPages($filter);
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
        return $this->facadeCompile()->renderFeed($spec);
    }

    /**
     * Images that have no alt text, newest first, for a plugin that writes alt text.
     *
     * @return list<array<string, mixed>>
     */
    public function mediaWithoutAlt(int $limit = 50, int $offset = 0): array
    {
        return $this->facadeMedia()->mediaWithoutAlt($limit, $offset);
    }

    /**
     * Pages that are missing an SEO description, SEO title or social image, with the missing keys in "missing"
     * (seo_description, seo_title, og_image). Archived pages and global sections are left out.
     *
     * @return list<array<string, mixed>>
     */
    public function pagesMissingSeo(int $limit = 50): array
    {
        return $this->facadeSite()->pagesMissingSeo($limit);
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
        return $this->facadeSite()->pageMeta($pageId);
    }

    /** Store one page value for this plugin. Null deletes it. */
    public function setPageMeta(int $pageId, string $key, mixed $value): void
    {
        $this->facadeSite()->setPageMeta($pageId, $key, $value);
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
        return $this->facadeHttp()->http($method, $url, $opts);
    }

    /**
     * Hosts http() may call now: plugin.json http_hosts plus the host names an admin typed into the settings
     * listed in http_hosts_from_settings (a bare host or an https address; anything else is ignored).
     *
     * @return list<string>
     */
    public function httpHosts(): array
    {
        return $this->facadeHttp()->httpHosts();
    }

    

    /**
     * @param array<string, string|array<string, mixed>> $columns
     * @param array{indexes?: list<list<string>>} $options
     * @return array<string, array<string, mixed>>
     */
    public function schema(string $name, array $columns, array $options = []): array
    {
        return $this->facadeSite()->schema($name, $columns, $options);
    }

    public function table(string $name): PluginTable
    {
        return $this->facadeSite()->table($name);
    }

    /** @return list<string> */
    public function tables(): array
    {
        return $this->facadeSite()->tables();
    }

    public function dropTable(string $name): void
    {
        $this->facadeSite()->dropTable($name);
    }

    public function transaction(callable $fn): mixed
    {
        return $this->facadeSite()->transaction($fn);
    }

    /**
     * @param string|list<string> $to
     * @param array{reply_to?: string, from_name?: string} $opts
     */
    public function mail(string|array $to, string $subject, string $html, string $text = '', array $opts = []): bool
    {
        return $this->facadeMail()->mail($to, $subject, $html, $text, $opts);
    }

    /**
     * @param array{form_id?: string, after_id?: int, unread?: bool, limit?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function formSubmissions(array $filter = []): array
    {
        return $this->facadeSite()->formSubmissions($filter);
    }

    public function markFormSubmissionRead(int $id): void
    {
        $this->facadeSite()->markFormSubmissionRead($id);
    }

    public function deleteFormSubmission(int $id): void
    {
        $this->facadeSite()->deleteFormSubmission($id);
    }

    public function signedUrl(string $path, int $ttl = SignedLinks::DEFAULT_TTL, string $label = ''): string
    {
        return $this->facadeRoutes()->signedUrl($path, $ttl, $label);
    }

    /** @return list<array<string, mixed>> */
    public function signedUrls(?string $path = null): array
    {
        return $this->facadeRoutes()->signedUrls($path);
    }

    public function revokeSignedUrl(int $id): bool
    {
        return $this->facadeRoutes()->revokeSignedUrl($id);
    }

    public function revokeSignedUrls(string $path): int
    {
        return $this->facadeRoutes()->revokeSignedUrls($path);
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
        return $this->facadeSite()->insertBlock($tree, $spec);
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
        return $this->facadeSite()->updateBlockData($tree, $id, $data);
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
        return $this->facadeSite()->patchBlockData($tree, $id, $partial);
    }

    /**
     * Remove a block and its children. Does not write the database.
     *
     * @param list<array<string, mixed>> $tree
     * @return list<array<string, mixed>>
     */
    public function removeBlock(array $tree, int|string $id): array
    {
        return $this->facadeSite()->removeBlock($tree, $id);
    }

    /**
     * @param array{kind?: string, status?: string, lang?: string, limit?: int, offset?: int} $filter
     * @return list<array<string, mixed>>
     */
    public function pages(array $filter = []): array
    {
        return $this->facadeSite()->pages($filter);
    }

    

    /** @return array<string, mixed> */
    public function page(int $id): array
    {
        return $this->facadeSite()->page($id);
    }

    /** @return list<array<string, mixed>> */
    public function globalSections(): array
    {
        return $this->facadeSite()->globalSections();
    }

    /** @return array<string, mixed> */
    public function globalSection(int $id): array
    {
        return $this->facadeSite()->globalSection($id);
    }

    /** @return list<array<string, mixed>> */
    public function templates(): array
    {
        return $this->facadeSite()->templates();
    }

    /** @return array<string, mixed> */
    public function template(int $id): array
    {
        return $this->facadeSite()->template($id);
    }

    /** @return list<array<string, mixed>> */
    public function blockTypes(): array
    {
        return $this->facadeSite()->blockTypes();
    }

    /** @return array<string, mixed> */
    public function blockType(int $id): array
    {
        return $this->facadeSite()->blockType($id);
    }

    /**
     * @return array{tokens: array<string, mixed>, stylesheets: list<array<string, mixed>>, scripts: list<array<string, mixed>>, chrome: array<string, mixed>, toolchain: array<string, mixed>}
     */
    public function design(): array
    {
        return $this->facadeSite()->design();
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
        return $this->facadeCompile()->cleanHtml($html, $options);
    }

    /**
     * Render a block tree as a published page does, without editor chrome. See the method list.
     *
     * @param list<array<string, mixed>> $tree
     * @param array<string, mixed> $page
     */
    public function renderBlocks(array $tree, array $page = []): string
    {
        return $this->facadeCompile()->renderBlocks($tree, $page);
    }

    /** @param array<string, mixed> $page */
    public function renderGlobalSection(int $id, array $page = []): string
    {
        return $this->facadeCompile()->renderGlobalSection($id, $page);
    }

    /** @param array<string, mixed> $data */
    public function blockPreview(string $slug, array $data): string
    {
        return $this->facadeCompile()->blockPreview($slug, $data);
    }

    /**
     * @return array{title: string, web_base: string, home_url: string}
     */
    public function site(): array
    {
        return $this->facadeSite()->site();
    }

    /** Public URL for a path relative to the site root. */
    public function publicPath(string $relative): string
    {
        return $this->facadeSite()->publicPath($relative);
    }

    /** Public URL for a page slug. */
    public function pagePath(string $slug): string
    {
        return $this->facadeSite()->pagePath($slug);
    }

    /**
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function media(array $filter = []): array
    {
        return $this->facadeMedia()->media($filter);
    }

    /** @return array<string, mixed> */
    public function mediaItem(int $id): array
    {
        return $this->facadeMedia()->mediaItem($id);
    }

    /**
     * API 9. Absolute path of a library item's current original file, published or not. Read-only: never write to,
     * move or delete it; use replaceMedia() or deleteMedia(). Copy it with ZipArchive::addFile() or stream it, or send
     * it with downloadFile().
     */
    public function mediaFile(int $id): string
    {
        return $this->facadeMedia()->mediaFile($id);
    }

    /** @return list<array<string, mixed>> */
    public function mediaFolders(): array
    {
        return $this->facadeMedia()->mediaFolders();
    }

    /** @return list<array{tag: string, count: int}> */
    public function mediaTags(): array
    {
        return $this->facadeMedia()->mediaTags();
    }

    /** @return array<string, mixed>|null */
    public function mediaByPath(string $path): ?array
    {
        return $this->facadeMedia()->mediaByPath($path);
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function renderImage(array $spec): string
    {
        return $this->facadeMedia()->renderImage($spec);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rendition(int $id, array $options): ?array
    {
        return $this->facadeMedia()->rendition($id, $options);
    }

    /**
     * @param list<int> $ids
     */
    public function setMediaReferences(string $ref, array $ids, string $label = ''): void
    {
        $this->facadeMedia()->setMediaReferences($ref, $ids, $label);
    }

    /** @return list<array<string, mixed>> */
    public function mediaUsage(int $id): array
    {
        return $this->facadeMedia()->mediaUsage($id);
    }

    /** @return list<array<string, mixed>> */
    public function comments(int $pageId, bool $includeResolved = true): array
    {
        return $this->facadeSite()->comments($pageId, $includeResolved);
    }

    /** @return array<string, mixed> */
    public function review(int $pageId): array
    {
        return $this->facadeSite()->review($pageId);
    }

    /** @return list<array<string, mixed>> */
    public function editors(int $pageId): array
    {
        return $this->facadeSite()->editors($pageId);
    }

    /** @return array<string, mixed> */
    public function addComment(int $pageId, string $body, ?int $blockId = null, ?int $parentId = null): array
    {
        return $this->facadeSite()->addComment($pageId, $body, $blockId, $parentId);
    }

    /**
     * @param array{ids?: list<int>, role?: string} $filter
     * @return list<array<string, mixed>>
     */
    public function users(array $filter = []): array
    {
        return $this->facadeSite()->users($filter);
    }

    /** @return array<string, mixed>|null */
    public function userProfile(int $id): ?array
    {
        return $this->facadeSite()->userProfile($id);
    }

    /** @return array<string, mixed> */
    public function userMeta(int $userId): array
    {
        return $this->facadeSite()->userMeta($userId);
    }

    public function setUserMeta(int $userId, string $key, mixed $value): void
    {
        $this->facadeSite()->setUserMeta($userId, $key, $value);
    }

    /**
     * @param array{key: string, label: string, type?: string, options?: list<string|array{value: string, label?: string}>, help?: string} $spec
     */
    public function userField(array $spec): void
    {
        $this->facadeStudio()->userField($spec);
    }

    /**
     * @param list<string> $roles
     */
    public function permission(string $key, array $roles = ['admin'], string $label = ''): void
    {
        $this->facadeSite()->permission($key, $roles, $label);
    }

    public function can(string $permission, ?int $userId = null): bool
    {
        return $this->facadeSite()->can($permission, $userId);
    }

    public function setUserPermission(int $userId, string $permission, ?bool $allowed): void
    {
        $this->facadeSite()->setUserPermission($userId, $permission, $allowed);
    }

    /** @return array<string, bool> */
    public function userPermissions(int $userId): array
    {
        return $this->facadeSite()->userPermissions($userId);
    }

    /**
     * @return array{id: int, username: string, role: string, display_name: string}|null
     */
    public function user(): ?array
    {
        return $this->facadeSite()->user();
    }

    /**
     * @param array<string, mixed>|null $draft
     */
    public function preview(int $pageId, ?array $draft = null): string
    {
        return $this->facadeCompile()->preview($pageId, $draft);
    }

    /** @param array<string, mixed> $data */
    public function createPage(array $data): array
    {
        return $this->facadeSite()->createPage($data);
    }

    /** @param array<string, mixed> $data */
    public function updatePage(int $id, array $data): array
    {
        return $this->facadeSite()->updatePage($id, $data);
    }

    

    

    public function pageBody(int $pageId): string
    {
        return $this->facadeSite()->pageBody($pageId);
    }

    /** @return array<string, mixed> */
    public function setPageBody(int $pageId, string $html): array
    {
        return $this->facadeSite()->setPageBody($pageId, $html);
    }

    /**
     * Store a draft checkpoint with a past date, for importing history from a plugin's own store.
     *
     * @param array<string, mixed> $snapshot
     * @return array<string, mixed>
     */
    public function importCheckpoint(int $pageId, array $snapshot, string $createdAt, ?int $userId = null): array
    {
        return $this->facadeSite()->importCheckpoint($pageId, $snapshot, $createdAt, $userId);
    }

    

    public function deletePage(int $id): void
    {
        $this->facadeSite()->deletePage($id);
    }

    /** @return array<string, mixed> */
    public function archivePage(int $id): array
    {
        return $this->facadeSite()->archivePage($id);
    }

    /** @return array<string, mixed> */
    public function restorePage(int $id): array
    {
        return $this->facadeSite()->restorePage($id);
    }

    /**
     * @param list<array<string, mixed>> $tree
     * @return list<array<string, mixed>>
     */
    public function saveBlocks(int $pageId, array $tree): array
    {
        return $this->facadeSite()->saveBlocks($pageId, $tree);
    }

    /** @param array<string, mixed> $data */
    public function saveTemplate(array $data): array
    {
        return $this->facadeSite()->saveTemplate($data);
    }

    public function deleteTemplate(int $id): void
    {
        $this->facadeSite()->deleteTemplate($id);
    }

    /** @param array<string, mixed> $data */
    public function saveBlockType(array $data): array
    {
        return $this->facadeSite()->saveBlockType($data);
    }

    public function deleteBlockType(int $id): void
    {
        $this->facadeSite()->deleteBlockType($id);
    }

    /** @param array<string, mixed> $tokens */
    public function saveTokens(array $tokens): array
    {
        return $this->facadeSite()->saveTokens($tokens);
    }

    /** @param array<string, mixed> $data */
    public function saveChrome(array $data): array
    {
        return $this->facadeSite()->saveChrome($data);
    }

    /** @param array<string, mixed> $data */
    public function saveStylesheet(array $data): array
    {
        return $this->facadeSite()->saveStylesheet($data);
    }

    public function deleteStylesheet(int $id): void
    {
        $this->facadeSite()->deleteStylesheet($id);
    }

    /** @param array<string, mixed> $data */
    public function saveScript(array $data): array
    {
        return $this->facadeSite()->saveScript($data);
    }

    public function deleteScript(int $id): void
    {
        $this->facadeSite()->deleteScript($id);
    }

    /** @return array<string, mixed> */
    public function importMedia(string $relativePath, array $options = []): array
    {
        return $this->facadeMedia()->importMedia($relativePath, $options);
    }

    /**
     * Store raw file bytes in the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaBytes(string $filename, string $contents, array $options = []): array
    {
        return $this->facadeMedia()->importMediaBytes($filename, $contents, $options);
    }

    /**
     * Download an http or https URL into the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaFromUrl(string $url, ?string $filename = null, array $options = []): array
    {
        return $this->facadeMedia()->importMediaFromUrl($url, $filename, $options);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMedia(int $id, array $data): array
    {
        return $this->facadeMedia()->updateMedia($id, $data);
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function updateMediaMany(array $ids, array $data): array
    {
        return $this->facadeMedia()->updateMediaMany($ids, $data);
    }

    /** @return array<string, mixed> */
    public function replaceMedia(int $id, string $relativePath): array
    {
        return $this->facadeMedia()->replaceMedia($id, $relativePath);
    }

    public function deleteMedia(int $id, bool $force = false): void
    {
        $this->facadeMedia()->deleteMedia($id, $force);
    }

    /** @return array<string, mixed> */
    public function createMediaFolder(string $name, ?int $parentId = null): array
    {
        return $this->facadeMedia()->createMediaFolder($name, $parentId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMediaFolder(int $id, array $data): array
    {
        return $this->facadeMedia()->updateMediaFolder($id, $data);
    }

    public function deleteMediaFolder(int $id): void
    {
        $this->facadeMedia()->deleteMediaFolder($id);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function saveToolchain(array $data): array
    {
        return $this->facadeSite()->saveToolchain($data);
    }

    /**
     * @return array<string, mixed>
     */
    

    

    

    /**
     * Compile one document from a template and slot HTML. No block tree.
     *
     * @param array<string, mixed> $spec
     */
    public function compileDocument(array $spec): string
    {
        return $this->facadeCompile()->compileDocument($spec);
    }

    /** Write a file under the site root. */
    public function writeSiteFile(string $relativePath, string $content): void
    {
        $this->facadeSite()->writeSiteFile($relativePath, $content);
    }

    /** @return array<string, mixed> */
    public function publish(int $pageId, string $oldSlugAction = Publisher::OLD_SLUG_REDIRECT): array
    {
        return $this->facadeSite()->publish($pageId, $oldSlugAction);
    }

    /** Contents of a file under the site root, or null when it is not there. */
    public function readSiteFile(string $relativePath): ?string
    {
        return $this->facadeSite()->readSiteFile($relativePath);
    }

    /** Delete a file under the site root, keeping a backup. */
    public function removeSiteFile(string $relativePath): void
    {
        $this->facadeSite()->removeSiteFile($relativePath);
    }

    /**
     * Files and folders under a folder of the site root.
     *
     * @return list<array{path: string, name: string, type: string, size: int|null, modified: int}>
     */
    public function listSiteFiles(string $path = '', bool $recursive = false): array
    {
        return $this->facadeSite()->listSiteFiles($path, $recursive);
    }

    /** Rewrite sitemap.xml, robots.txt, llms.txt and search-index.json, running their hooks. */
    public function refreshSiteFiles(): void
    {
        $this->facadeSite()->refreshSiteFiles();
    }

    /**
     * Add an entry to the activity log under this plugin's name.
     *
     * @param array<string, mixed> $details
     */
    public function audit(string $action, string $target = '', array $details = []): void
    {
        $this->facadeSite()->audit($action, $target, $details);
    }

    /**
     * @param array<string, mixed> $filters
     * @return array{entries: list<array<string, mixed>>, total: int, limit: int, offset: int}
     */
    public function activity(array $filters = []): array
    {
        return $this->facadeSite()->activity($filters);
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
        $this->facadeSite()->generatedPages($provider);
    }

    /**
     * @param list<mixed> $items
     * @return list<array<string, mixed>>
     */
    public function paginate(array $items, int $perPage, string $base): array
    {
        return $this->facadeSite()->paginate($items, $perPage, $base);
    }

    /** Declare a file under the site root as this plugin's. False when another plugin owns the path. */
    public function declareOutput(string $path): bool
    {
        return $this->facadeSite()->declareOutput($path);
    }

    /** @return list<string> */
    public function outputs(): array
    {
        return $this->facadeSite()->outputs();
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function registerBlockType(array $spec): array
    {
        return $this->facadeSite()->registerBlockType($spec);
    }

    /**
     * @param array{key: string, value: mixed}|null $filter
     * @return list<array<string, mixed>>
     */
    public function blockUsage(string $slug, ?array $filter = null): array
    {
        return $this->facadeSite()->blockUsage($slug, $filter);
    }

    /**
     * @param list<int> $ids
     * @return list<array<string, mixed>>
     */
    public function publishPlan(array $ids = []): array
    {
        return $this->facadeSite()->publishPlan($ids);
    }

    public function taxonomy(string $id): PluginTaxonomy
    {
        return $this->facadeSite()->taxonomy($id);
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function pageListColumn(array $spec): array
    {
        return $this->facadeStudio()->pageListColumn($spec);
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function responsiveImage(int $mediaId, array $spec = []): string
    {
        return $this->facadeMedia()->responsiveImage($mediaId, $spec);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|string
     */
    public function jsonLd(string $type, array $data, bool $asTag = false): array|string
    {
        return $this->facadeCompile()->jsonLd($type, $data, $asTag);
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

    /**
     * API 9. A route result that sends bytes as a file download (attachment, nosniff, no-store). Up to 32 MB; use
     * tempFile() and downloadFile() for more.
     */
    public function download(string $bytes, string $filename, string $contentType = 'application/octet-stream'): PluginDownload
    {
        return $this->facadeRoutes()->download($bytes, $filename, $contentType);
    }

    /**
     * API 9. A route result that streams a file in the plugin folder, one made with tempFile() or one returned by mediaFile(),
     * as a download (up to 512 MB). Only tempFile() files are deleted after sending.
     */
    public function downloadFile(string $path, string $filename, string $contentType = 'application/octet-stream'): PluginDownload
    {
        return $this->facadeRoutes()->downloadFile($path, $filename, $contentType);
    }

    /**
     * API 9. A new temp file to fill and send with downloadFile(); deleted after it was sent.
     */
    public function tempFile(): string
    {
        return $this->facadeRoutes()->tempFile();
    }

    /**
     * API 9. Published URL (with ?v= hash) of an assets.lazy file of a block type this plugin registered.
     */
    public function assetUrl(string $slug, string $name): string
    {
        return $this->facadeSite()->assetUrl($slug, $name);
    }

    /**
     * API 8. Add a starter theme to Settings → Design → Starters, next to the built-in ones. Stored as "<plugin id>.<id>".
     *
     * @param array<string, mixed> $spec id, name, description?, mode? (light|dark), swatch? (up to 4 colours), tokens?, css?
     * @return array<string, mixed> the registered theme
     */
    public function starterTheme(array $spec): array
    {
        return $this->facadeStudio()->starterTheme($spec);
    }

    /**
     * API 8. Every page kind registered right now (core and plugins).
     *
     * @return list<array<string, mixed>>
     */
    public function pageKinds(): array
    {
        return $this->facadeStudio()->pageKinds();
    }

    /**
     * API 8. Deploy target types available right now: the built-in ones and those plugins registered.
     *
     * @return list<array{type: string, class: string, owner: string}>
     */
    public function deployTargets(): array
    {
        return $this->facadeDeploy()->deployTargets();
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

    private function facadeSite(): PluginApiSite
    {
        /** @var PluginApiSite */
        return $this->part(PluginApiSite::class);
    }

    private function facadeStudio(): PluginApiStudio
    {
        /** @var PluginApiStudio */
        return $this->part(PluginApiStudio::class);
    }

    private function facadeRoutes(): PluginApiRoutes
    {
        /** @var PluginApiRoutes */
        return $this->part(PluginApiRoutes::class);
    }

    private function facadeCompile(): PluginApiCompile
    {
        /** @var PluginApiCompile */
        return $this->part(PluginApiCompile::class);
    }

    private function facadeDeploy(): PluginApiDeploy
    {
        /** @var PluginApiDeploy */
        return $this->part(PluginApiDeploy::class);
    }

    private function facadeHttp(): PluginApiHttp
    {
        /** @var PluginApiHttp */
        return $this->part(PluginApiHttp::class);
    }

    private function facadeMail(): PluginApiMail
    {
        /** @var PluginApiMail */
        return $this->part(PluginApiMail::class);
    }

    private function facadeMedia(): PluginApiMedia
    {
        /** @var PluginApiMedia */
        return $this->part(PluginApiMedia::class);
    }

    private function requireCapability(string $capability): void
    {
        $this->ctx->requireCapability($capability);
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

    

    

    
}
