<?php

declare(strict_types=1);

/**
 * Core hook catalog and dispatcher.
 *
 * PluginHooks::catalog() is the contract a future documentation page should
 * render. Plugins may also emit their own dotted names through PluginApi::apply()
 * and PluginApi::do(). Those names are not part of this catalog.
 *
 * A listener that throws is recorded and skipped. The value passed in is kept.
 */
class PluginHooks
{
    public const COMPILE_CONTEXT = 'compile.context';
    public const COMPILE_BLOCKS = 'compile.blocks';
    public const COMPILE_ASSETS = 'compile.assets';
    public const COMPILE_HTML = 'compile.html';
    public const BLOCK_HTML = 'block.html';
    public const BLOCK_DATA = 'block.data';
    public const HEAD_TAGS = 'head.tags';
    public const ROBOTS_TXT = 'robots.txt';
    public const FEED_ENTRIES = 'feed.entries';
    public const PUBLISH_BEFORE = 'publish.before';
    public const PUBLISH_AFTER = 'publish.after';
    public const PUBLISH_FINISHED = 'publish.finished';
    public const PAGE_SAVED = 'page.saved';
    public const PAGE_DELETED = 'page.deleted';
    public const UNPUBLISH_AFTER = 'unpublish.after';
    public const SITEMAP_URLS = 'sitemap.urls';
    public const DASHBOARD_COUNTS = 'dashboard.counts';
    public const MEDIA_SAVED = 'media.saved';
    public const MEDIA_DELETED = 'media.deleted';
    public const MEDIA_UPDATED = 'media.updated';
    public const MEDIA_REPLACED = 'media.replaced';
    public const DEPLOY_FILES = 'deploy.files';
    public const DEPLOY_FINISHED = 'deploy.finished';
    public const FORMS_SPAM_CHECK = 'forms.spam_check';
    public const FORMS_SUBMITTED = 'forms.submitted';
    public const SEARCH_ENTRIES = 'search.entries';
    public const LLMS_ENTRIES = 'llms.entries';
    public const STRUCTURED_DATA = 'structured.data';
    public const SCHEDULER_RUN = 'scheduler.run';
    public const COMMENT_CREATED = 'comment.created';
    public const COMMENT_RESOLVED = 'comment.resolved';
    public const REVIEW_REQUESTED = 'review.requested';
    public const REVIEW_DECIDED = 'review.decided';
    public const IMPORT_POST = 'import.post';
    public const PRIVACY_DISCLOSURES = 'privacy.disclosures';
    public const PREFLIGHT_DOCUMENTS = 'preflight.documents';
    public const PREFLIGHT_FINDINGS = 'preflight.findings';
    public const PREFLIGHT_GROUPS = 'preflight.groups';
    public const GENERATED_PAGES = 'generated.pages';
    public const GENERATED_HTML = 'generated.html';
    public const REDIRECTS_RULES = 'redirects.rules';
    public const FORMS_FIELDS = 'forms.fields';
    public const FORMS_VALIDATE = 'forms.validate';
    public const FORMS_RESPOND = 'forms.respond';
    public const SCHEDULER_PUBLISHED = 'scheduler.published';
    public const SCHEDULER_UNPUBLISHED = 'scheduler.unpublished';
    public const OPTION_SAVED = 'option.saved';
    public const EXPORT_ENTRIES = 'export.entries';
    public const RESTORE_ENTRIES = 'restore.entries';
    public const PAGES_COLUMN_VALUES = 'pages.column_values';

    /**
     * @var array<string, list<array{priority: int, seq: int, plugin: string, kind: string, fn: callable}>>
     */
    private static array $listeners = [];

    private static int $seq = 0;

    /** @var array<string, string> */
    private static array $errors = [];

    /**
     * @return list<string>
     */
    public static function names(): array
    {
        return [
            self::COMPILE_CONTEXT,
            self::COMPILE_BLOCKS,
            self::COMPILE_ASSETS,
            self::COMPILE_HTML,
            self::BLOCK_HTML,
            self::BLOCK_DATA,
            self::HEAD_TAGS,
            self::ROBOTS_TXT,
            self::FEED_ENTRIES,
            self::PUBLISH_BEFORE,
            self::PUBLISH_AFTER,
            self::PUBLISH_FINISHED,
            self::PAGE_SAVED,
            self::PAGE_DELETED,
            self::UNPUBLISH_AFTER,
            self::SITEMAP_URLS,
            self::DASHBOARD_COUNTS,
            self::MEDIA_SAVED,
            self::MEDIA_DELETED,
            self::MEDIA_UPDATED,
            self::MEDIA_REPLACED,
            self::DEPLOY_FILES,
            self::DEPLOY_FINISHED,
            self::FORMS_SPAM_CHECK,
            self::FORMS_SUBMITTED,
            self::SEARCH_ENTRIES,
            self::LLMS_ENTRIES,
            self::STRUCTURED_DATA,
            self::SCHEDULER_RUN,
            self::COMMENT_CREATED,
            self::COMMENT_RESOLVED,
            self::REVIEW_REQUESTED,
            self::REVIEW_DECIDED,
            self::IMPORT_POST,
            self::PRIVACY_DISCLOSURES,
            self::PREFLIGHT_DOCUMENTS,
            self::PREFLIGHT_FINDINGS,
            self::PREFLIGHT_GROUPS,
            self::GENERATED_PAGES,
            self::GENERATED_HTML,
            self::REDIRECTS_RULES,
            self::FORMS_FIELDS,
            self::FORMS_VALIDATE,
            self::FORMS_RESPOND,
            self::SCHEDULER_PUBLISHED,
            self::SCHEDULER_UNPUBLISHED,
            self::OPTION_SAVED,
            self::EXPORT_ENTRIES,
            self::RESTORE_ENTRIES,
            self::PAGES_COLUMN_VALUES,
        ];
    }

    /**
     * @return list<array{name: string, kind: string, summary: string, arguments: string}>
     */
    public static function catalog(): array
    {
        return [
            [
                'name' => self::COMPILE_CONTEXT,
                'kind' => 'filter',
                'summary' => 'Template context before a page or compiled document is rendered. context.subject says what is being compiled: "page" for a page, or the subject string a plugin passed to compileDocument() (default "document").',
                'arguments' => 'value: array context; context: {page: array, preview: bool, subject: string}',
            ],
            [
                'name' => self::COMPILE_BLOCKS,
                'kind' => 'filter',
                'summary' => 'Block tree of a page before it is rendered. compileDocument does not fire this hook.',
                'arguments' => 'value: list block tree; context: {page: array, preview: bool}',
            ],
            [
                'name' => self::COMPILE_ASSETS,
                'kind' => 'filter',
                'summary' => 'Collected CSS and JS after TypeScript and Tailwind run, before they are injected.',
                'arguments' => 'value: {css: string, jsHead: string, jsFoot: string}; context: {page: array, preview: bool, html: string}',
            ],
            [
                'name' => self::COMPILE_HTML,
                'kind' => 'filter',
                'summary' => 'Final HTML of a page or compiled document. Page preview includes selection chrome when preview is true. compileDocument never adds that chrome.',
                'arguments' => 'value: string html; context: {page: array, preview: bool}',
            ],
            [
                'name' => self::BLOCK_HTML,
                'kind' => 'filter',
                'summary' => 'HTML of one block before preview selection chrome is wrapped around it.',
                'arguments' => 'value: string html; context: {preview: bool, block: {id: int|string, slug: string, slot: string}}',
            ],
            [
                'name' => self::BLOCK_DATA,
                'kind' => 'filter',
                'summary' => 'Data one block renders with, after variants and built-in preparation and before its template runs. Add or change keys to build a dynamic block, for example a "latest posts" list, and read them in the block template as {{key}}. The returned array replaces the data; child slots are added afterwards. The same hook runs for preview and publish.',
                'arguments' => 'value: array data; context: {preview: bool, page: array, block: {id: int|string, slug: string, slot: string}}',
            ],
            [
                'name' => self::HEAD_TAGS,
                'kind' => 'filter',
                'summary' => 'Tags Sneeze adds to <head> (canonical, hreflang, Open Graph, Twitter, noindex), as a list of HTML strings, before they are inserted. Append tags such as a feed link (<link rel="alternate" type="application/atom+xml" ...>) or structured data, or remove ones you replace. Runs for preview and publish and also when the list is empty.',
                'arguments' => 'value: list<string> tags; context: {preview: bool, meta: {title, slug, seo_description, og_title, og_image, canonical, noindex, ...}}',
            ],
            [
                'name' => self::ROBOTS_TXT,
                'kind' => 'filter',
                'summary' => 'Text of robots.txt before it is written, for the generated and the custom mode. Append Disallow, Allow or Sitemap lines for content a plugin publishes.',
                'arguments' => 'value: string robots.txt; context: {mode: "generated"|"custom"}',
            ],
            [
                'name' => self::FEED_ENTRIES,
                'kind' => 'filter',
                'summary' => 'Entries of a feed rendered with PluginApi::renderFeed(), before they are sorted and written. Each entry is {title, url, date, summary?, content?, author?, id?}. Add, remove or edit entries; the context names the feed so listeners can tell feeds apart.',
                'arguments' => 'value: list<array> entries; context: {feed: string, format: "atom"|"rss"}',
            ],
            [
                'name' => self::PUBLISH_BEFORE,
                'kind' => 'action',
                'summary' => 'Runs before a page is compiled and written.',
                'arguments' => 'context: {page_id: int, page_kind: string, user_id: int|null}',
            ],
            [
                'name' => self::PUBLISH_AFTER,
                'kind' => 'action',
                'summary' => 'Runs after a page file is written.',
                'arguments' => 'context: {page_id: int, page_kind: string, user_id: int|null, result: array}',
            ],
            [
                'name' => self::PUBLISH_FINISHED,
                'kind' => 'action',
                'summary' => 'Runs once after a page publish has written that page and sitemap.xml, and once after publish-all has written every page and sitemap.xml. sitemap.urls has already run.',
                'arguments' => 'context: {scope: "page"|"pages"|"all"|"refresh"|string, user_id: int|null, page_ids: list<int>, files_changed: list<string> (API 7: files written since the last publish finished, relative to the site root), files_removed: list<string>}',
            ],
            [
                'name' => self::PAGE_SAVED,
                'kind' => 'action',
                'summary' => 'Runs after a page is created or updated. Fired from PageRepository::create and PageRepository::update, so the HTTP API and PluginApi both reach it.',
                'arguments' => 'context: {page_id: int, slug: string, old_slug: string|null, page_kind: string, created: bool, user_id: int|null}',
            ],
            [
                'name' => self::PAGE_DELETED,
                'kind' => 'action',
                'summary' => 'Runs after a page row is deleted. The slug is captured before the delete. unpublish.after runs separately when the published file is removed.',
                'arguments' => 'context: {page_id: int, slug: string, page_kind: string, user_id: int|null}',
            ],
            [
                'name' => self::UNPUBLISH_AFTER,
                'kind' => 'action',
                'summary' => 'Runs at the end of Publisher::unpublishPage, after the published file is removed and sitemap.xml is rewritten. Archive and delete both call unpublishPage.',
                'arguments' => 'context: {page_id: int, slug: string, path: string, user_id: int|null}',
            ],
            [
                'name' => self::SITEMAP_URLS,
                'kind' => 'filter',
                'summary' => 'URL entries for sitemap.xml before they are escaped and written. The default value is one entry per page that is not archived. Return the list to keep, append, or replace. An entry may also carry priority (0 to 1), changefreq (always, hourly, daily, weekly, monthly, yearly or never) and alternates ([{lang, href}], hreflang links to translations). Fired from Publisher::writeSitemap.',
                'arguments' => 'value: list<{loc: string, lastmod: string, priority?: float, changefreq?: string, alternates?: list<{lang: string, href: string}>}>; context: {scope: "page"|"all"|"unpublish"}',
            ],
            [
                'name' => self::DASHBOARD_COUNTS,
                'kind' => 'filter',
                'summary' => 'The counts on the studio dashboard. The value holds the core counts (pages, published, drafts, archived). Add an entry to show one more tile: a number, or {label: string, value: int|string, hint?: string} such as {label: "Posts", value: 12, hint: "3 scheduled"}. Entries are shown after the core tiles in the order added. Core keys are kept as they are. Fired from GET /api/dashboard.',
                'arguments' => 'value: array<string, int|array{label: string, value: int|string, hint?: string}>; context: {user_id: int, role: string}',
            ],
            [
                'name' => self::MEDIA_SAVED,
                'kind' => 'action',
                'summary' => 'Runs after a file is stored in the media library. Fired from MediaStore::storeFromPath, which covers uploads and ingest (plugin imports). Not fired when an upload matched a file already in the library (duplicate: true).',
                'arguments' => 'context: {id: int, path: string, filename: string, mime: string, folder_id: int|null, tags: list<string>, user_id: int|null}',
            ],
            [
                'name' => self::MEDIA_DELETED,
                'kind' => 'action',
                'summary' => 'Runs after a media row and its files are deleted. Fired once per file from MediaStore::delete and MediaStore::deleteMany.',
                'arguments' => 'context: {id: int, path: string, user_id: int|null}',
            ],
            [
                'name' => self::MEDIA_UPDATED,
                'kind' => 'action',
                'summary' => 'Runs after media metadata changes: name, title, alt text, caption, folder, or tags. changes lists the keys that changed. Fired from MediaStore::update, which also covers bulk moves and tagging.',
                'arguments' => 'context: {id: int, changes: list<"filename"|"title"|"alt"|"caption"|"folder_id"|"tags">, item: array, user_id: int|null}',
            ],
            [
                'name' => self::MEDIA_REPLACED,
                'kind' => 'action',
                'summary' => 'Runs after the file behind a media item is replaced. The id and path stay the same; the live site gets the new file on the next publish. Fired from MediaStore::replaceFromPath.',
                'arguments' => 'context: {id: int, path: string, item: array, user_id: int|null}',
            ],
            [
                'name' => self::DEPLOY_FILES,
                'kind' => 'filter',
                'summary' => 'Paths relative to the site root that a deploy sends to every target. The default list is the published pages and redirect pages, sitemap.xml, robots.txt, llms.txt, 404.html, search-index.json and the media folder. Add paths for files a plugin writes with writeSiteFile(). Missing files, dotfiles and paths outside the site root are dropped afterwards.',
                'arguments' => 'value: list<string> paths; context: {}',
            ],
            [
                'name' => self::DEPLOY_FINISHED,
                'kind' => 'action',
                'summary' => 'Runs after a deploy to one target finishes, whether it worked or not. Runs once per target.',
                'arguments' => 'context: {log_id: int, target_id: int, name: string, type: string, status: "ok"|"partial"|"failed", trigger: string, uploaded: int, deleted: int, skipped: int, failed: int, message: string, user_id: int|null}',
            ],
            [
                'name' => self::FORMS_SPAM_CHECK,
                'kind' => 'filter',
                'summary' => 'Runs on every submission to the Form block endpoint after the honeypot, minimum fill time, rate limit and captcha checks passed, and before the submission is stored. Return false to reject it as spam; any other value accepts it. The default value is true.',
                'arguments' => 'value: bool; context: {form_id: string, fields: array<string, string>, ip: string}',
            ],
            [
                'name' => self::FORMS_SUBMITTED,
                'kind' => 'action',
                'summary' => 'Runs after a Form block submission passed every spam check and was stored (it is already in the Forms list). Use it to file the submission somewhere else, for example as a comment to moderate or a newsletter sign-up, then mark or delete it with formSubmissions(), markFormSubmissionRead() and deleteFormSubmission(). It runs inside the public request to /api/forms/submit, so keep it quick and do not rely on a signed-in user. The visitor is never told what a listener did. The submission endpoint lives in the studio folder, so a form posting there stops working if that folder is deleted: for a form that must survive, post to a service that outlives it.',
                'arguments' => 'context: {submission_id: int, form_id: string, fields: array<string, string>, page_url: string, ip_hash: string, created_at: string}',
            ],
            [
                'name' => self::SEARCH_ENTRIES,
                'kind' => 'filter',
                'summary' => 'Entries of search-index.json, the file the Search block reads, before it is written. The default value is one entry per published page that is not marked noindex. Append entries for content a plugin publishes itself (for example posts). Each entry is {t: title, u: path as it is served (use PluginApi::publicPath()), d: short description, x: plain text to search, l: language code}. t and u are required; x is cut to 3000 characters; an entry with noindex: true is dropped. On a multilingual site give every entry its language in l, as page entries do; an entry without l shows on every language. Runs on every publish, and when a plugin calls refreshSiteFiles().',
                'arguments' => 'value: list<{t: string, u: string, d?: string, x?: string, l?: string, noindex?: bool, w?: float (API 7: score multiplier, 0.1 to 10, default 1)}>; context: {multilingual: bool}. The value already holds the core entries and the generated pages, so a listener may also remove or replace them',
            ],
            [
                'name' => self::LLMS_ENTRIES,
                'kind' => 'filter',
                'summary' => 'Links listed in llms.txt before it is written. The default value is one entry per published page that is not marked noindex, in section "Pages". Append entries for content a plugin publishes itself. Each entry is {title, url, description?, section?, lang?, noindex?}. title and url are required; url is a full address or a path as it is served (use PluginApi::publicPath()), and a path is made absolute with the site address; section defaults to "Pages" and each new section becomes its own "##" heading; an entry with noindex: true is dropped. lang is the language code on a multilingual site (llms.txt is one file for all languages, so core lists every language). Only runs while llms.txt is switched on, on every publish and when a plugin calls refreshSiteFiles().',
                'arguments' => 'value: list<{title: string, url: string, description?: string, section?: string, lang?: string, noindex?: bool}>; context: {}',
            ],
            [
                'name' => self::STRUCTURED_DATA,
                'kind' => 'filter',
                'summary' => 'The schema.org JSON-LD objects Sneeze writes into the head of a published page, before they become <script type="application/ld+json"> tags. The default value is the WebSite and Organization objects on the home page (from the site title and Site details), a FAQPage when the page has Accordion items, and the objects typed into the page\'s Structured data setting. Each object is an array with an "@type". Add objects for content a plugin publishes itself (an Article for a post, a Product, a BreadcrumbList) or change the ones core made; an empty or non-array entry is dropped. A type the document already carries in its own ld+json script is not added twice. Does not run in the studio preview. Runs while compiling, so keep it fast. Added in API 6.',
                'arguments' => 'value: list<array<string, mixed>>; context: {page: {slug: string, url: string, title: string, lang: string}}',
            ],
            [
                'name' => self::SCHEDULER_RUN,
                'kind' => 'action',
                'summary' => 'Runs at the end of every scheduler run, after due pages were published or unpublished, whether or not any were due. A run starts from cron.php (CLI), the token-protected /cron/run endpoint, or, when no cron job exists, from a studio request at most once a minute. A run that finds another run still going is skipped and does not fire. With a cron job calling every minute, a plugin gets a tick on the minute. Without one it only ticks while someone uses the studio. Keep the work short and safe to repeat; a throwing listener is recorded and skipped.',
                'arguments' => 'context: {source: "cli"|"http"|"studio"|string, now: string UTC "Y-m-d H:i:s", published: list<int>, unpublished: list<int>, errors: list<string>}',
            ],
            [
                'name' => self::COMMENT_CREATED,
                'kind' => 'action',
                'summary' => 'Runs after someone comments on a page or one of its blocks, or replies to a comment.',
                'arguments' => 'context: {comment_id: int, page_id: int, slug: string, page_kind: string, block_id: int|null, parent_id: int|null, user_id: int, body: string}',
            ],
            [
                'name' => self::COMMENT_RESOLVED,
                'kind' => 'action',
                'summary' => 'Runs after a comment thread is resolved or reopened.',
                'arguments' => 'context: {comment_id: int, page_id: int, page_kind: string, resolved: bool, user_id: int}',
            ],
            [
                'name' => self::REVIEW_REQUESTED,
                'kind' => 'action',
                'summary' => 'Runs after an editor asks for a review of a page draft (Settings → Review before publishing is on).',
                'arguments' => 'context: {review_id: int, page_id: int, slug: string, page_kind: string, user_id: int, note: string}',
            ],
            [
                'name' => self::REVIEW_DECIDED,
                'kind' => 'action',
                'summary' => 'Runs after an admin approves a page draft or sends it back with a note.',
                'arguments' => 'context: {review_id: int, page_id: int, slug: string, page_kind: string, approved: bool, user_id: int, requested_by: int|null, note: string}',
            ],
            [
                'name' => self::IMPORT_POST,
                'kind' => 'filter',
                'summary' => 'A blog post found by the site importer (WordPress export or Markdown under posts/ or blog/). Return an array (optionally with id and slug) once your plugin has stored the post; core then counts it as handed off and creates no page. Return the value unchanged (null) to leave it to core, which imports it as an ordinary draft page.',
                'arguments' => 'value: null|array; context: {title: string, slug: string, html: string (sanitized), excerpt: string, date: string, status: string (publish|draft|pending|future|private), categories: list<string>, tags: list<string>, author: string, source: string (wordpress|markdown), source_url: string, user_id: int}',
            ],
            [
                'name' => self::PRIVACY_DISCLOSURES,
                'kind' => 'filter',
                'summary' => 'What a plugin collects or loads on a page, for the page ready checker\'s privacy check (Publish all). Append entries to the list; core decides whether the site needs a consent banner or privacy notice for them under its jurisdiction. Advisory only: it changes nothing on the published site.',
                'arguments' => 'value: list<array{label: string, provider?: string, category?: string (necessary|preferences|statistics|marketing|embed|form|other), consent?: bool (default true unless category is necessary or form), personal_data?: bool (default true)}>; context: {page: {id: int, slug: string, page_kind: string}, regimes: list<string> (eu|no|uk|us)}',
            ],
            [
                'name' => self::PREFLIGHT_DOCUMENTS,
                'kind' => 'filter',
                'summary' => 'Pages your plugin generates that have no page row (a blog index, posts, collections). Append their compiled HTML and core runs the same checks as for ordinary pages in Publish all: broken links, accessibility and the privacy check (which also asks privacy.disclosures about them). Advisory only; nothing is published or changed.',
                'arguments' => 'value: list<array{title: string, slug: string, html: string}>; no context',
            ],
            [
                'name' => self::PREFLIGHT_FINDINGS,
                'kind' => 'filter',
                'summary' => 'Your plugin\'s own findings for the Publish all check. Append items and they show in the same list as core findings, under the group you name.',
                'arguments' => 'value: list<array{group: string (links|alt|a11y|seo|privacy, or an id from preflight.groups), title: string, slug: string, detail: string, severity?: string (error|warning|info, default warning; API 7), fix_url?: string (a studio address such as "pages/about" or an https address; API 7)}>; no context',
            ],
            [
                'name' => self::PREFLIGHT_GROUPS,
                'kind' => 'filter',
                'summary' => 'API 7. Your own groups for the Publish all check. Add {id: label}; findings from preflight.findings may then use the id as their group. An id is lowercase letters, digits, . _ or -, and cannot be one of the core groups.',
                'arguments' => 'value: array<string, string> id => label; no context',
            ],
            [
                'name' => self::GENERATED_PAGES,
                'kind' => 'filter',
                'summary' => 'API 7. Static pages your plugin generates that have no page row: a blog index, tag and archive pages, paginated lists (see paginate()). Append documents; Sneeze writes each one as an HTML file at its slug on every publish and on every scheduler run, adds it to sitemap.xml (with priority, changefreq and hreflang alternates), search-index.json, llms.txt, the Publish all check and deploys, and removes the files of documents you stop listing. A slug that is the address of a page is skipped. publish_at and unpublish_at (UTC dates) keep a document back or take it down on schedule; the scheduler notices. Prefer PluginApi::generatedPages(), which stamps the plugin id. Listing is cheap: keep the provider quick, it runs on every scheduler run.',
                'arguments' => 'value: list<array{slug: string, title: string, html: string, description?: string, lang?: string, noindex?: bool, weight?: float, lastmod?: string (Y-m-d), priority?: float, changefreq?: string, alternates?: list<array{hreflang: string, slug: string}>, publish_at?: string, unpublish_at?: string, text?: string (search text; default the html text), owner?: string}>; no context',
            ],
            [
                'name' => self::GENERATED_HTML,
                'kind' => 'filter',
                'summary' => 'API 7. The final HTML of a generated page before it is written, so a theme or a second plugin can change the layout of plugin pages (wrap it, add a header, change the head).',
                'arguments' => 'value: string html; context: {doc: array (the cleaned document: slug, title, owner, lang, ...)}',
            ],
            [
                'name' => self::REDIRECTS_RULES,
                'kind' => 'filter',
                'summary' => 'API 7. Redirects a plugin adds without storing rows, for example an old blog address pattern you can compute. They are written into the server rules and as small redirect pages next to the rows from Settings → Redirects, which win when both name the same address. Rules for the address of a live page, or with an invalid address, are ignored. Runs when redirects are written (a redirect saved, a publish).',
                'arguments' => 'value: list<array{from: string, to: string, status?: int (301 default, 302, 307, 308, 410)}>; no context',
            ],
            [
                'name' => self::FORMS_FIELDS,
                'kind' => 'filter',
                'summary' => 'API 7. Field types for the Form block beyond text, email, tel, url, number, textarea, select and checkbox. Add {type: {html, label?, wrap?}}. html is the control with {{id}}, {{name}}, {{label}} and {{required}} (the attribute or nothing) filled in; wrap: false makes the html the whole field. The author uses the type in the field list ("Rating | stars"). Runs when pages compile.',
                'arguments' => 'value: array<string, array{html: string, label?: string, wrap?: bool}>; no context',
            ],
            [
                'name' => self::FORMS_VALIDATE,
                'kind' => 'filter',
                'summary' => 'API 7. Server-side checks of a Form block submission, after the spam checks and before it is stored. Append a message for each problem; the first one is shown to the visitor with status 422 and nothing is stored. Runs inside the public request to /api/forms/submit, so keep it quick. The submission endpoint lives in the studio folder: a published page needs no PHP except this.',
                'arguments' => 'value: list<string> problems (empty); context: {form_id: string, fields: array<string, string>}',
            ],
            [
                'name' => self::FORMS_RESPOND,
                'kind' => 'filter',
                'summary' => 'API 7. The answer to a stored submission. Add message (shown to the visitor instead of the form\'s success text, 300 characters) and redirect (a site path or an https address the page goes to). Anything else is dropped.',
                'arguments' => 'value: array{ok: true, message?: string, redirect?: string}; context: {form_id: string, fields: array<string, string>, submission_id: int}',
            ],
            [
                'name' => self::SCHEDULER_PUBLISHED,
                'kind' => 'action',
                'summary' => 'API 7. A scheduled publish (a page with publish_at) went live. Runs once per page, inside the scheduler run, after the page and the site files were written.',
                'arguments' => 'context: {page_id: int, page_kind: string, slug: string}',
            ],
            [
                'name' => self::SCHEDULER_UNPUBLISHED,
                'kind' => 'action',
                'summary' => 'API 7. A scheduled unpublish (a page with unpublish_at) took a page down. Runs once per page, inside the scheduler run.',
                'arguments' => 'context: {page_id: int, page_kind: string, slug: string}',
            ],
            [
                'name' => self::OPTION_SAVED,
                'kind' => 'action',
                'summary' => 'API 7. A plugin option was saved (setOption(), or the Plugins screen). Fires for every plugin, so a plugin can react to another one\'s settings. The value of a secret is never passed.',
                'arguments' => 'context: {plugin: string, key: string, value: mixed|null (null when deleted or secret), secret: bool}',
            ],
            [
                'name' => self::EXPORT_ENTRIES,
                'kind' => 'filter',
                'summary' => 'API 7. Files a plugin wants in a site backup (Settings → Backup, scheduled backups, safety backups), kept under plugin-data/<plugin id>/ in the zip and listed as plugin_files in the manifest. Use it for content that is not in the database or the media folder. A file is at most 5 MB, all together 50 MB, and the name is a plain relative path. On restore the files come back through restore.entries.',
                'arguments' => 'value: list<array{plugin: string, name: string, content: string}>; context: {kind: "backup"}',
            ],
            [
                'name' => self::RESTORE_ENTRIES,
                'kind' => 'action',
                'summary' => 'API 7. After a restore, the plugin-data files of the backup (see export.entries). Ignore the entries that are not yours. Runs after the database was swapped in, so it can call table() and setOption().',
                'arguments' => 'context: {entries: list<array{plugin: string, name: string, content: string}>}',
            ],
            [
                'name' => self::PAGES_COLUMN_VALUES,
                'kind' => 'filter',
                'summary' => 'API 7. Values for the Pages list columns declared with pageListColumn(): {column id: {page id: value}}. Columns with a key already hold the page meta value; add or change values here for computed ones (for example "scheduled"). Runs when the studio loads the Pages list.',
                'arguments' => 'value: array<string, array<int, string>>; context: {columns: list<string>, page_ids: list<int>}',
            ],
        ];
    }

    public static function isCore(string $hook): bool
    {
        return in_array($hook, self::names(), true);
    }

    /**
     * @param 'filter'|'action' $kind
     */
    public static function listen(string $hook, callable $listener, int $priority, string $pluginId, string $kind): void
    {
        self::$listeners[$hook][] = [
            'priority' => $priority,
            'seq' => self::$seq++,
            'plugin' => $pluginId,
            'kind' => $kind,
            'fn' => $listener,
        ];
    }

    public static function filter(string $hook, mixed $value, array $context = []): mixed
    {
        foreach (self::ordered($hook) as $listener) {
            try {
                if ($listener['kind'] === 'action') {
                    ($listener['fn'])($context);
                    continue;
                }
                $value = ($listener['fn'])($value, $context);
            } catch (Throwable $e) {
                self::record($listener['plugin'], $e);
            }
        }
        return $value;
    }

    public static function action(string $hook, array $context = []): void
    {
        Webhooks::onAction($hook, $context);
        foreach (self::ordered($hook) as $listener) {
            try {
                if ($listener['kind'] === 'filter') {
                    ($listener['fn'])(null, $context);
                    continue;
                }
                ($listener['fn'])($context);
            } catch (Throwable $e) {
                self::record($listener['plugin'], $e);
            }
        }
    }

    public static function forget(string $pluginId): void
    {
        foreach (self::$listeners as $hook => $list) {
            self::$listeners[$hook] = array_values(array_filter(
                $list,
                static fn (array $listener): bool => $listener['plugin'] !== $pluginId
            ));
        }
        unset(self::$errors[$pluginId]);
    }

    /**
     * @return array<string, string> plugin id => latest listener error
     */
    public static function errors(): array
    {
        return self::$errors;
    }

    public static function reset(): void
    {
        self::$listeners = [];
        self::$seq = 0;
        self::$errors = [];
    }

    /**
     * @return list<array{priority: int, seq: int, plugin: string, kind: string, fn: callable}>
     */
    private static function ordered(string $hook): array
    {
        $list = self::$listeners[$hook] ?? [];
        usort($list, static function (array $a, array $b): int {
            return $a['priority'] <=> $b['priority'] ?: $a['seq'] <=> $b['seq'];
        });
        return $list;
    }

    private static function record(string $pluginId, Throwable $e): void
    {
        self::$errors[$pluginId] = $e->getMessage();
        if ($pluginId !== '' && $pluginId !== 'core') {
            PluginLog::write($pluginId, 'error', 'A hook listener failed: ' . $e->getMessage());
        }
    }
}
