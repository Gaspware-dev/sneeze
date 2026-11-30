# Plugin-API: V2.0.0-RC1

Plugin API version **3**. Sneeze loads plugins written for API 1, 2, or 3. This page is the full contract for a Sneeze plugin on the v2.0.0-rc.1 product line: the manifest, every `PluginApi` method, every core hook, and the studio `boot(sneeze)` bridge.

An enabled plugin is trusted PHP. Capabilities guard `PluginApi`. They are not a sandbox. Core hooks in the catalog require the `compile` capability. `workspace`, `sideTab`, `writePanel`, `mediaPanel`, `settingsPanel`, and `toolbarItem` require `studio`. A listener that throws is recorded and skipped; the value passed into a filter is kept.

The machine-readable copy of this page is `GET /api/plugins/reference` (admin).

## Notes

- An enabled plugin is trusted PHP running inside Sneeze. Capabilities guard PluginApi. They are not a sandbox.
- Install plugins in data/plugins/{id} or upload a zip. That directory survives Update Sneeze. A copy there overrides plugins/{id}.
- Studio scripts are ES modules served from plugin-assets/{id}/. The default export is boot(sneeze).
- Plugin routes are /api/plugin/{id}/{path}. They require a signed-in user. Requests that are not GET require the studio CSRF header. The handler receives the JSON body, the query, and $_FILES.
- A JSON plugin route ends when PHP max_execution_time does, often 30 seconds. sneeze.api has no client timeout. A route with stream: true answers text/event-stream, lifts that limit for the request, and holds one PHP worker until the generator finishes. A reverse proxy can still close the connection. Read it with sneeze.stream.
- GET /api/plugins/reference returns this document. Render it for Plugin API documentation.
- Core hooks in PluginHooks::catalog() require the compile capability. writePanel, mediaPanel, settingsPanel, toolbarItem, workspace, and sideTab require studio. A listener that throws is recorded and skipped. The admin sidebar sections are content, site, system, and plugins.

## Manifest

Each plugin directory has `plugin.json`. `parse()` accepts only these fields.

### `id`

- Type: `string`
- required
- Stable id. Lowercase letters, digits, and hyphens. Must match the directory name.

### `name`

- Type: `string`
- required
- Name shown in the Plugins workspace.

### `version`

- Type: `string`
- required
- Plugin version string. Sneeze does not interpret it.

### `description`

- Type: `string`
- required
- One paragraph shown in the Plugins workspace. May be empty.

### `api`

- Type: `integer`
- required
- Plugin API version this plugin was written for. Sneeze loads PluginApi::MIN_VERSION through PluginApi::VERSION. Use 2 when the class implements SneezePluginLifecycle and 3 when the plugin uses the Media Manager methods.

### `entry`

- Type: `string`
- required
- PHP file inside the plugin directory. Loaded only when the plugin is enabled.

### `class`

- Type: `string`
- required
- Class defined by entry. Must implement SneezePlugin.

### `capabilities`

- Type: `list<string>`
- required
- Subset of site.read, site.write, studio, routes, compile. PluginApi refuses methods the list does not include.

### `settings`

- Type: `list<{key, label, type}>`
- optional
- Options the Plugins screen edits. type is text, secret, number, checkbox, or select. select requires options as strings or {value, label} pairs. Secret values are write-only in JSON.

Capabilities are `site.read`, `site.write`, `studio`, `routes`, and `compile`. Setting types are `text`, `secret`, `number`, `checkbox`, and `select`. A `select` setting requires an `options` list.

## PluginApi methods

The only host object a plugin receives is `PluginApi`, passed to `SneezePlugin::boot()`. Do not call `preview()`, `publish()`, `archivePage()`, `deletePage()`, `compileDocument()`, or `writeSiteFile()` from a compile hook.

### contract

#### `reference`

Catalog of every public method on PluginApi.

- Returns: `list of {group, method, summary, params, returns, capability}`
- Capability: none

#### `forPlugin`

Build the object the loader passes to SneezePlugin::boot(). Plugins do not construct it.

- Params: `manifest: array, directory: string`
- Returns: `PluginApi`
- Capability: none

### identity

#### `id`

Plugin id from plugin.json.

- Returns: `string`
- Capability: none

#### `version`

Plugin version from plugin.json.

- Returns: `string`
- Capability: none

#### `path`

Absolute path inside this plugin directory. Rejects paths that escape it.

- Params: `relative?: string`
- Returns: `string`
- Capability: none

### storage

#### `option`

One value stored for this plugin, or the default when unset.

- Params: `key: string, default?: mixed`
- Returns: `mixed`
- Capability: none

#### `setOption`

Store a JSON value for this plugin. Null deletes the key.

- Params: `key: string, value: mixed`
- Returns: `void`
- Capability: none

#### `options`

Every stored value for this plugin, including secrets.

- Returns: `array<string, mixed>`
- Capability: none

### hooks

#### `filter`

Listen on a filter. Core compile and publish hook names require the compile capability. The listener is function (mixed $value, array $context): mixed.

- Params: `hook: string, listener: callable, priority?: int`
- Returns: `void`
- Capability: `compile when the hook is in PluginHooks::catalog()`

#### `on`

Listen on an action. The listener is function (array $context): void.

- Params: `hook: string, listener: callable, priority?: int`
- Returns: `void`
- Capability: `compile when the hook is in PluginHooks::catalog()`

#### `apply`

Run a filter, including a name this plugin invented. Lower priority runs first.

- Params: `hook: string, value: mixed, context?: array`
- Returns: `mixed`
- Capability: none

#### `do`

Run an action, including a name this plugin invented.

- Params: `hook: string, context?: array`
- Returns: `void`
- Capability: none

### routes

#### `route`

Handle /api/plugin/{id}/{path}. The handler is function (array $body, array $query, array $files): array|string. opts.stream returns a generator of event arrays and is sent as text/event-stream. Auth is required. Non-GET requests require CSRF. opts.admin requires an admin.

- Params: `method: string, path: string, handler: callable, opts?: {admin?: bool, stream?: bool}`
- Returns: `void`
- Capability: `routes`

### studio

#### `workspace`

Add a studio workspace button in the admin sidebar and a scrollable panel. script and style are files under assets/. The script module default-exports boot(sneeze). section is content, site, system, or plugins. An unknown section is plugins. order is an integer; lower numbers come first among plugin links in that section.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string, section?: string, order?: int}`
- Returns: `void`
- Capability: `studio`

#### `sideTab`

Add a tab beside Blocks, Write, and Code. Same spec as workspace(), except section and order are ignored.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}`
- Returns: `void`
- Capability: `studio`

#### `writePanel`

Mount HTML under the Write tab in #write-plugin-slots. The panel stays when the selected block changes. Listen with sneeze.studio.on("selection"). Requires studio.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}`
- Returns: `void`
- Capability: `studio`

#### `mediaPanel`

Mount HTML at the end of the Media workspace in #media-plugin-slots. Requires studio.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}`
- Returns: `void`
- Capability: `studio`

#### `settingsPanel`

Mount HTML at the end of the Settings workspace in #settings-plugin-slots. Requires studio.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}`
- Returns: `void`
- Capability: `studio`

#### `toolbarItem`

Mount HTML in the top bar, in #toolbar-plugin-slots, before the user menu. Requires studio.

- Params: `spec: {id: string, label: string, admin?: bool, html?: string, script?: string, style?: string}`
- Returns: `void`
- Capability: `studio`

#### `contributions`

Workspaces, side tabs, write panels, media panels, settings panels, and toolbar items registered during boot(). The loader reads this.

- Returns: `{workspaces: list, side_tabs: list, write_panels: list, media_panels: list, settings_panels: list, toolbar_items: list}`
- Capability: none

### draft

#### `insertBlock`

Return a new block tree with one block inserted. Does not write the database. index counts blocks in the same slot. A missing index appends. The new block uses a negative id, which saveBlocks stores as an insert.

- Params: `tree: list, spec: {type_id?: int, slug?: string, parent_id?: int|string|null, slot?: string, index?: int, data?: array}`
- Returns: `list`
- Capability: none

#### `updateBlockData`

Return a new tree with one block data object replaced. Siblings stay. Does not write the database.

- Params: `tree: list, id: int|string, data: array`
- Returns: `list`
- Capability: none

#### `patchBlockData`

Return a new tree with keys merged into one block data object. Other keys and siblings stay. Does not write the database.

- Params: `tree: list, id: int|string, partial: array`
- Returns: `list`
- Capability: none

#### `removeBlock`

Return a new tree without that block or its children. Does not write the database.

- Params: `tree: list, id: int|string`
- Returns: `list`
- Capability: none

### html

#### `cleanHtml`

Strip disallowed tags and attributes. Same cleaner the studio uses for rich text.

- Params: `html: string`
- Returns: `string`
- Capability: none

### site.read

#### `pages`

Pages without block trees, including archived pages. Same rows as GET /api/pages. archived_at is null unless the page is archived.

- Returns: `list`
- Capability: `site.read`

#### `page`

One page, including its block tree. Same shape as GET /api/pages/{id}.

- Params: `id: int`
- Returns: `array`
- Capability: `site.read`

#### `templates`

Every template.

- Returns: `list`
- Capability: `site.read`

#### `template`

One template, including html, css, and js.

- Params: `id: int`
- Returns: `array`
- Capability: `site.read`

#### `blockTypes`

Every block type, including schema, html, css, and js.

- Returns: `list`
- Capability: `site.read`

#### `blockType`

One block type.

- Params: `id: int`
- Returns: `array`
- Capability: `site.read`

#### `design`

Tokens, stylesheets, scripts, chrome, and toolchain. Same payload as GET /api/design.

- Returns: `array`
- Capability: `site.read`

#### `site`

Site title, web base, and home URL. home_url uses the same shape as a compiled page.

- Returns: `{title: string, web_base: string, home_url: string}`
- Capability: `site.read`

#### `publicPath`

Public URL for a path relative to the site root.

- Params: `relative: string`
- Returns: `string`
- Capability: `site.read`

#### `pagePath`

Public URL for a page slug. The index slug is index.html.

- Params: `slug: string`
- Returns: `string`
- Capability: `site.read`

#### `media`

Studio media library, newest first. With a filter, only matching items: folder_id (omit for all, 0 for no folder, or an id), recursive, tag (string or list, all must match), type (image, video, audio, document, font), q (text search over name, title, alt text, caption, and tags), ids, sort (newest, oldest, name, size), limit (1 to 500), offset. Each item has id, filename, path, storage_key, mime, type, ext, size, width, height, title, alt, caption, folder_id, tags, url, published, thumb, created_at, and updated_at.

- Params: `filter?: array`
- Returns: `list`
- Capability: `site.read`

#### `mediaItem`

One media item. Same shape as an item in media(). Throws when the id does not exist.

- Params: `id: int`
- Returns: `array`
- Capability: `site.read`

#### `mediaFolders`

Every media folder with id, name, parent_id, path ("Photos / 2026"), depth, and its direct item count, sorted by path.

- Returns: `list`
- Capability: `site.read`

#### `mediaTags`

Every media tag in use with how many items carry it, most used first.

- Returns: `list<{tag: string, count: int}>`
- Capability: `site.read`

#### `mediaUsage`

Pages that use a media item: id, title, slug, draft (the page content references it), live (the published HTML references it).

- Params: `id: int`
- Returns: `list`
- Capability: `site.read`

#### `user`

The signed-in user (id, username, role), or null.

- Returns: `array|null`
- Capability: `site.read`

#### `preview`

Preview HTML for a page. draft uses the same keys as POST /api/pages/{id}/preview, including blocks and template. Includes preview chrome and is not minified.

- Params: `pageId: int, draft?: array|null`
- Returns: `string`
- Capability: `site.read`

### site.write

#### `createPage`

Create a page. Same fields as POST /api/pages.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `updatePage`

Update a page. Include blocks to replace the tree. Same fields as PUT /api/pages/{id}.

- Params: `id: int, data: array`
- Returns: `array`
- Capability: `site.write`

#### `deletePage`

Delete a page and remove its published HTML. The home page cannot be deleted. Throws if called while compiling.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `archivePage`

Archive a page, set it back to draft, and remove its published HTML. The page stays in the database. The home page cannot be archived. Throws if called while compiling.

- Params: `id: int`
- Returns: `array`
- Capability: `site.write`

#### `restorePage`

Restore an archived page as a draft. Does not publish it or write HTML.

- Params: `id: int`
- Returns: `array`
- Capability: `site.write`

#### `saveBlocks`

Replace a page block tree. Returns the stored tree.

- Params: `pageId: int, tree: list`
- Returns: `list`
- Capability: `site.write`

#### `saveTemplate`

Create or update a template. Pass id to update.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `deleteTemplate`

Delete a template that no page uses.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `saveBlockType`

Create or update a block type. Pass id to update. schema is the field schema object.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `deleteBlockType`

Delete a block type that is not in use.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `saveTokens`

Replace design tokens.

- Params: `tokens: array`
- Returns: `array`
- Capability: `site.write`

#### `saveChrome`

Replace sitewide header_html and footer_html.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `saveStylesheet`

Create or update a global stylesheet.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `deleteStylesheet`

Delete a global stylesheet.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `saveScript`

Create or update a global script. placement is head or footer.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `deleteScript`

Delete a global script.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `importMedia`

Copy a file from this plugin directory into the studio media library. options may set folder_id, tags, title, alt, caption, and dedupe (reuse an identical file already in the library).

- Params: `relativePath: string, options?: array`
- Returns: `array`
- Capability: `site.write`

#### `importMediaBytes`

Store file bytes in the media library. Same 10 MB and file-type limits as an upload. options as for importMedia().

- Params: `filename: string, contents: string, options?: array`
- Returns: `array`
- Capability: `site.write`

#### `importMediaFromUrl`

Download an http or https URL into the media library. Same 10 MB and file-type limits as an upload. options as for importMedia().

- Params: `url: string, filename?: string, options?: array`
- Returns: `array`
- Capability: `site.write`

#### `updateMedia`

Change media metadata. data accepts filename (display name only; the stored file and its URL stay), title, alt, caption, folder_id (null for no folder), tags (replaces all), add_tags, and remove_tags. Keys left out keep their value. Fires media.updated.

- Params: `id: int, data: array`
- Returns: `array`
- Capability: `site.write`

#### `updateMediaMany`

Move several media items to a folder and/or change their tags in one call. data accepts folder_id, tags, add_tags, and remove_tags.

- Params: `ids: list<int>, data: array`
- Returns: `list`
- Capability: `site.write`

#### `replaceMedia`

Swap the file behind a media item with a file from this plugin directory. The id, storage key, and URL stay, so every page that uses it shows the new file after the next publish. The new file must have the same extension. Fires media.replaced.

- Params: `id: int, relativePath: string`
- Returns: `array`
- Capability: `site.write`

#### `deleteMedia`

Delete a media item, its published copy, and its thumbnail. Without force, an item that pages still use is refused (the request ends with 409 and used_on). Fires media.deleted.

- Params: `id: int, force?: bool`
- Returns: `void`
- Capability: `site.write`

#### `createMediaFolder`

Create a media folder. parentId is null for the top level. Names are unique within their parent and cannot contain slashes.

- Params: `name: string, parentId?: int|null`
- Returns: `array`
- Capability: `site.write`

#### `updateMediaFolder`

Rename a media folder (name) and/or move it under another folder (parent_id, null for the top level).

- Params: `id: int, data: array`
- Returns: `array`
- Capability: `site.write`

#### `deleteMediaFolder`

Delete a media folder. Its files and subfolders move up to its parent; no file is deleted.

- Params: `id: int`
- Returns: `void`
- Capability: `site.write`

#### `saveToolchain`

Save toolchain settings: typescript, tailwind, and tailwind_config_ts.

- Params: `data: array`
- Returns: `array`
- Capability: `site.write`

#### `writeSiteFile`

Write a file under the site root. Backs up an existing file, then renames the new file into place. Rejects ".." and paths outside the site root. Throws if called while compiling.

- Params: `relativePath: string, content: string`
- Returns: `void`
- Capability: `site.write`

#### `publish`

Publish one page. Same result as POST /api/pages/{id}/publish.

- Params: `pageId: int`
- Returns: `array`
- Capability: `site.write`

### compile

#### `compileDocument`

Compile one HTML document from a template and the HTML placed in {{slot:content}}. Runs compile.context, site chrome, design tokens, global CSS and JS, template CSS and JS, extra_css, TypeScript, Tailwind, media URL rewrite for page.slug, and minify when preview is false, then compile.html. No block tree and no preview selection chrome. template_id is an optional int. template ({html, css?, js?}) is required when template_id is omitted. page accepts title, slug, seo_title, seo_description, robots, canonical, og_image, json_ld, header_mode, footer_mode, header_html, and footer_html. preview defaults to false. Throws if called while compiling.

- Params: `spec: array`
- Returns: `string`
- Capability: `compile`

## Media Manager

Plugin API 3 turns the media library into something plugins can organise, not only add to. Every item looks the same wherever it appears (`media()`, `mediaItem()`, the `item` in `media.updated`, the picker result in the studio):

| Field | Meaning |
| --- | --- |
| `id`, `filename`, `title`, `alt`, `caption` | Identity and descriptive text. `filename` is a display name; renaming never changes the stored file or its URL. |
| `path`, `storage_key`, `url` | `path` is what pages use (`uploads/2026/abc.png`), `url` is the authenticated studio URL used in previews. |
| `mime`, `type`, `ext`, `size` | `type` is `image`, `video`, `audio`, `document`, `font`, or `other`. |
| `width`, `height` | Pixels for images (EXIF rotation applied), otherwise `null`. |
| `folder_id`, `tags` | Folder id or `null`, and a sorted list of lower-case tags. |
| `thumb`, `published`, `created_at`, `updated_at` | Thumbnail route (or `null`), whether the file is in the site asset folder, timestamps. |

Folders nest, have unique names within their parent, and cannot contain slashes. Deleting a folder moves its files and subfolders up one level and never deletes a file. Tags are lower-cased, trimmed, unique per item, at most 40 characters each and 30 per item. Folders and tags only organise the library: they never change a file's storage key, so no page URL changes.

Uploads from the studio skip a file whose bytes are already in the library and return the existing item with `duplicate: true`. Plugin imports (`importMedia*`) store a new copy unless `options.dedupe` is true. The size limit is 10 MB, lowered to PHP's `upload_max_filesize` and `post_max_size` when those are smaller. Allowed types: JPEG, PNG, GIF, WebP, AVIF, SVG, PDF, WOFF, WOFF2, MP4, WebM, MP3, OGG, and WAV.

`replaceMedia()` swaps the bytes behind an item and keeps its id, key, and URL. The new file must have the same extension. The live site keeps the old copy until the next publish.

`media()` accepts a filter array:

| Key | Meaning |
| --- | --- |
| `folder_id` | Omit for every folder, `0` for files in no folder, or a folder id. |
| `recursive` | With `folder_id`, include subfolders. |
| `tag` | A tag or a list of tags. An item must carry all of them. |
| `type` | `image`, `video`, `audio`, `document`, or `font`. |
| `q` | Words matched against name, title, alt text, caption, and tags. Every word must match. |
| `ids` | Only these ids. |
| `sort` | `newest` (default), `oldest`, `name`, or `size` (largest first). |
| `limit`, `offset` | Page through results (limit 1 to 500). |

### HTTP routes for studio scripts

A studio script reaches the same features through `sneeze.api`. Every route needs a signed-in user, and `sneeze.api` already sends the CSRF header that writes require.

| Route | Purpose |
| --- | --- |
| `GET api/media?folder=&tag=&type=&q=&sort=&limit=&offset=` | Search. `folder` is `all`, `none`, or an id; add `recursive=1` for subfolders. Answers `{items, total}`. Without any query string it answers `{items}` with the whole library. |
| `GET api/media/library` | `{folders, tags, limits, counts}`. `limits` has `max_bytes`, `mime_types`, and `extensions`. |
| `POST api/media` | Multipart upload: `file`, and optionally `folder_id`, `tags` (comma separated), `title`, `alt`, `allow_duplicate=1`. Answers `{item, duplicate}`. |
| `GET api/media/{id}` / `PUT api/media/{id}` | Read, or update `filename`, `title`, `alt`, `caption`, `folder_id`, `tags`, `add_tags`, `remove_tags`. |
| `POST api/media/{id}/replace` | Multipart `file` replaces the bytes and keeps the URL. |
| `DELETE api/media/{id}` | Body `{force}`. Without `force`, an item that pages use answers 409 with `used_on`. |
| `GET api/media/{id}/usage` | `{used_on: [{id, title, slug, draft, live}]}`. |
| `POST api/media/bulk` | `{action: "move" \| "tag" \| "untag" \| "delete", ids, folder_id \| tags \| force}`. Deleting without `force` refuses everything when any file is in use. |
| `GET/POST api/media/folders`, `PUT/DELETE api/media/folders/{id}` | Folders: `{name, parent_id}`. |
| `GET api/media/tags` | `{tags: [{tag, count}]}`. |

In a studio script, `sneeze.studio.pickMedia({type})` opens the library picker and `sneeze.studio.uploadMedia(files, {folderId, tags})` uses the studio upload queue.

## Hooks

Register with `filter()` or `on()`. Lower priority runs first. Plugins may also emit their own dotted names through `apply()` and `do()`. Those names are not in this catalog. Listening on a catalog hook requires `compile`.

### `compile.context`

- Kind: `filter`
- Template context before a page or compiled document is rendered.
- Arguments: `value: array context; context: {page: array, preview: bool}`

### `compile.blocks`

- Kind: `filter`
- Block tree of a page before it is rendered. compileDocument does not fire this hook.
- Arguments: `value: list block tree; context: {page: array, preview: bool}`

### `compile.assets`

- Kind: `filter`
- Collected CSS and JS after TypeScript and Tailwind run, before they are injected.
- Arguments: `value: {css: string, jsHead: string, jsFoot: string}; context: {page: array, preview: bool, html: string}`

### `compile.html`

- Kind: `filter`
- Final HTML of a page or compiled document. Page preview includes selection chrome when preview is true. compileDocument never adds that chrome.
- Arguments: `value: string html; context: {page: array, preview: bool}`

### `block.html`

- Kind: `filter`
- HTML of one block before preview selection chrome is wrapped around it.
- Arguments: `value: string html; context: {preview: bool, block: {id: int|string, slug: string, slot: string}}`

### `publish.before`

- Kind: `action`
- Runs before a page is compiled and written.
- Arguments: `context: {page_id: int, user_id: int|null}`

### `publish.after`

- Kind: `action`
- Runs after a page file is written.
- Arguments: `context: {page_id: int, user_id: int|null, result: array}`

### `publish.finished`

- Kind: `action`
- Runs once after a page publish has written that page and sitemap.xml, and once after publish-all has written every page and sitemap.xml. sitemap.urls has already run.
- Arguments: `context: {scope: "page"|"all", user_id: int|null, page_ids: list<int>}`

### `page.saved`

- Kind: `action`
- Runs after a page is created or updated. Fired from PageRepository::create and PageRepository::update, so the HTTP API and PluginApi both reach it.
- Arguments: `context: {page_id: int, slug: string, created: bool, user_id: int|null}`

### `page.deleted`

- Kind: `action`
- Runs after a page row is deleted. The slug is captured before the delete. unpublish.after runs separately when the published file is removed.
- Arguments: `context: {page_id: int, slug: string, user_id: int|null}`

### `unpublish.after`

- Kind: `action`
- Runs at the end of Publisher::unpublishPage, after the published file is removed and sitemap.xml is rewritten. Archive and delete both call unpublishPage.
- Arguments: `context: {page_id: int, slug: string, path: string, user_id: int|null}`

### `sitemap.urls`

- Kind: `filter`
- URL entries for sitemap.xml before they are escaped and written. The default value is one entry per page that is not archived. Return the list to keep, append, or replace. Fired from Publisher::writeSitemap.
- Arguments: `value: list<{loc: string, lastmod: string}>; context: {scope: "page"|"all"|"unpublish"}`

### `media.saved`

- Kind: `action`
- Runs after a file is stored in the media library. Fired from MediaStore::storeFromPath, which covers uploads and ingest (plugin imports). Not fired when an upload matched a file already in the library (duplicate: true).
- Arguments: `context: {id: int, path: string, filename: string, mime: string, folder_id: int|null, tags: list<string>, user_id: int|null}`

### `media.updated`

- Kind: `action`
- Runs after media metadata changes: name, title, alt text, caption, folder, or tags. changes lists the keys that changed. Fired from MediaStore::update, which also covers bulk moves and tagging.
- Arguments: `context: {id: int, changes: list<"filename"|"title"|"alt"|"caption"|"folder_id"|"tags">, item: array, user_id: int|null}`

### `media.replaced`

- Kind: `action`
- Runs after the file behind a media item is replaced. The id and path stay the same; the live site gets the new file on the next publish. Fired from MediaStore::replaceFromPath.
- Arguments: `context: {id: int, path: string, item: array, user_id: int|null}`

### `media.deleted`

- Kind: `action`
- Runs after a media row and its files are deleted. Fired once per file from MediaStore::delete and MediaStore::deleteMany.
- Arguments: `context: {id: int, path: string, user_id: int|null}`

## Studio slots and sidebar

Slots mount into the admin shell. HTML is the contribution `html`. A script under `assets/` is an ES module whose default export is `boot(sneeze)`. Admin-only contributions are hidden from editors.

| Method | Mount point |
| --- | --- |
| `workspace()` | Sidebar section `content`, `site`, `system`, or `plugins` (unknown sections become `plugins`). `order` sorts plugin links in that section. The panel is appended to `.studio-main`. |
| `sideTab()` | `#side-tabs`, beside Blocks, Write, and Code |
| `writePanel()` | `#write-plugin-slots`, after the Write fields. It stays mounted when the selection changes. |
| `mediaPanel()` | `#media-plugin-slots`, at the end of Media |
| `settingsPanel()` | `#settings-plugin-slots`, at the end of Settings |
| `toolbarItem()` | `#toolbar-plugin-slots`, in the top bar before the user menu |

The sidebar is hidable. Its toggle stores `sneeze-nav-collapsed` in `localStorage`. Below 1100px the sidebar overlays and starts collapsed until that preference is set.

## boot(sneeze)

A studio script is an ES module. Its default export is `boot(sneeze)`.

### `boot`

Default export of the module named by a workspace or side tab script.

```
export default function boot(sneeze): void | Promise<void>
```

### `sneeze.api`

Fetch helper used by the studio. Sends the CSRF header on requests that are not GET. JSON routes have no client timeout. They still end when PHP max_execution_time does.

```
api(path: string, options?: { method?: string, body?: string | FormData, headers?: object }): Promise<any>
```

### `sneeze.stream`

Read a plugin route registered with stream: true. Parses Server-Sent Events and calls onEvent for each JSON payload. The request holds one PHP worker until the generator finishes.

```
stream(path: string, options?: { method?: string, body?: string, headers?: object }, onEvent?: (event: object) => void): Promise<object[]>
```

### `sneeze.plugin`

The plugin that registered the script.

```
{ id: string, name: string }
```

### `sneeze.studio.getState`

JSON copy of the open page, the selected block id, templates, and block types.

```
(): { page: object | null, selectedId: number | string | null, templates: object[], blockTypes: object[] }
```

### `sneeze.studio.applyPage`

Merge a partial into the open draft, refresh the preview immediately, and mark the draft unsaved. The studio autosave writes it. Pushes an undo checkpoint unless options.checkpoint is false.

```
(partial: { title?: string, slug?: string, seo_title?: string, seo_description?: string, template_id?: number, custom_css?: string, custom_js?: string, header_mode?: string, footer_mode?: string, header_html?: string, footer_html?: string, disabled_stylesheet_ids?: number[], disabled_script_ids?: number[], blocks?: object[] }, options?: { checkpoint?: boolean }): boolean
```

### `sneeze.studio.insertBlock`

Insert a block into the open draft and refresh the preview. typeId or slug picks the block type. index counts blocks in the same slot. A missing index appends.

```
(spec: { typeId?: number, slug?: string, parentId?: number|string|null, slot?: string, index?: number, data?: object }, options?: { checkpoint?: boolean }): number|string|null
```

### `sneeze.studio.updateBlockData`

Replace one block data object in the open draft. Sibling blocks stay. Refreshes the preview.

```
(id: number|string, data: object, options?: { checkpoint?: boolean }): boolean
```

### `sneeze.studio.patchBlockData`

Merge keys into one block data object in the open draft. Other keys and sibling blocks stay. Refreshes the preview.

```
(id: number|string, partial: object, options?: { checkpoint?: boolean }): boolean
```

### `sneeze.studio.removeBlock`

Remove a block and its children from the open draft and refresh the preview.

```
(id: number|string, options?: { checkpoint?: boolean }): boolean
```

### `sneeze.studio.selectBlock`

Select a block in the outline and highlight it in the preview.

```
(id: number|string): void
```

### `sneeze.studio.openPage`

Open a page in the studio by id. Clears the undo stack.

```
(id: number): Promise<void>
```

### `sneeze.studio.openSideTab`

Show a studio side tab: blocks, write, code, or a plugin tab id plugin-{pluginId}-{tabId}.

```
(name: "blocks" | "write" | "code" | string): boolean
```

### `sneeze.studio.openWorkspace`

Show a studio workspace: studio, library, design, media, users, plugins, settings, or a plugin workspace id.

```
(name: string): boolean
```

### `sneeze.studio.pushCheckpoint`

Remember the open page so undoCheckpoint can restore it. The stack holds 20 snapshots in this browser tab.

```
(): boolean
```

### `sneeze.studio.undoCheckpoint`

Restore the previous open-page snapshot, refresh the preview, and mark the draft unsaved.

```
(): boolean
```

### `sneeze.studio.notify`

Show a toast in the studio.

```
(message: string, isError?: boolean): void
```

### `sneeze.studio.pickMedia`

Open the media library picker (search, folders, upload) and resolve with the chosen item, the same shape as PluginApi::media() items, or null when the person closes it. options.type limits the files shown to image, video, audio, document, or font. Plugin API 3.

```
(options?: { type?: "image" | "video" | "audio" | "document" | "font" }): Promise<object | null>
```

### `sneeze.studio.uploadMedia`

Upload files into the media library with the studio upload queue (progress, size and type checks, duplicate detection). Resolves with the stored items; an item that matched a file already in the library has duplicate: true. options.folderId files them in a folder and options.tags adds tags. Plugin API 3.

```
(files: File[] | FileList, options?: { folderId?: number, tags?: string[] }): Promise<object[]>
```

### `sneeze.studio.on`

Subscribe to studio events. page receives the opened page, selection receives {id, block}, saved receives the page after a draft save. Returns an unsubscribe function.

```
(event: "page" | "selection" | "saved", fn: (payload: any) => void): () => void
```
