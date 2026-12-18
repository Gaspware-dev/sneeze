<?php

declare(strict_types=1);

/**
 * Every key stored in data/config.json: name, type, default and a short description.
 * Plugins keep their own settings in plugin options, not here.
 * Defaults mirror what the call sites pass; a few call sites keep an explicit default
 * of their own (for example an empty site_title) and stay as they were.
 */
final class ConfigKeys
{
    public const SETUP_COMPLETE = 'setup_complete';
    public const SITE_ROOT = 'site_root';
    public const SITE_WEB_BASE = 'site_web_base';
    public const UPLOAD_DIR = 'upload_dir';
    public const BACKUP_RETENTION = 'backup_retention';
    public const SITE_TITLE = 'site_title';
    public const SITE_NAME = 'site_name';
    public const SITE_SHORT_NAME = 'site_short_name';
    public const SITE_THEME_COLOR = 'site_theme_color';
    public const SITE_ICON_MEDIA_ID = 'site_icon_media_id';
    public const SITE_URL = 'site_url';
    public const SITE_DETAILS = 'site_details';
    public const SITE_TEXTS = 'site_texts';
    public const SITE_FILES_WRITTEN = 'site_files_written';
    public const VISUAL_EDITORS = 'visual_editors';
    public const RICH_EDITOR = 'rich_editor';
    public const STUDIO_PRO_FOR_EDITORS = 'studio_pro_for_editors';
    public const REVIEW_MODE = 'review_mode';
    public const INLINE_IMAGE_MAX_BYTES = 'inline_image_max_bytes';
    public const MEDIA_AUDIO_MAX_MB = 'media_audio_max_mb';
    public const IMAGE_OPTIMIZE = 'image_optimize';
    public const IMAGE_MAX_WIDTH = 'image_max_width';
    public const IMAGE_AVIF = 'image_avif';
    public const IMAGE_LAZY = 'image_lazy';
    public const ADMIN_ORIGIN = 'admin_origin';
    public const AI_BLOCKED_BOTS = 'ai_blocked_bots';
    public const BACKUP_SCHEDULE = 'backup_schedule';
    public const CRON_TOKEN = 'cron_token';
    public const DESCRIBEDBY_LINK = 'describedby_link';
    public const FONTS = 'fonts';
    public const FORMS_CAPTCHA_PROVIDER = 'forms_captcha_provider';
    public const FORMS_CAPTCHA_SECRET = 'forms_captcha_secret';
    public const FORMS_HONEYPOT = 'forms_honeypot';
    public const FORMS_MIN_SECONDS = 'forms_min_seconds';
    public const FORMS_NOTIFY_EMAIL = 'forms_notify_email';
    public const FORMS_RATE_LIMIT = 'forms_rate_limit';
    public const HUMANS_ENABLED = 'humans_enabled';
    public const JSONLD_FAQ = 'jsonld_faq';
    public const JSONLD_ORGANIZATION = 'jsonld_organization';
    public const JSONLD_WEBSITE = 'jsonld_website';
    public const LANGUAGES = 'languages';
    public const LLMS_ENABLED = 'llms_enabled';
    public const LLMS_FULL_ENABLED = 'llms_full_enabled';
    public const LLMS_SUMMARY = 'llms_summary';
    public const MAINTENANCE = 'maintenance';
    public const MARKDOWN_PAGES = 'markdown_pages';
    public const MARKETPLACE_PUBKEYS = 'marketplace_pubkeys';
    public const MARKETPLACE_REPO = 'marketplace_repo';
    public const MARKETPLACE_URL = 'marketplace_url';
    public const NOT_FOUND_PAGE_ID = 'not_found_page_id';
    public const OG_CARDS = 'og_cards';
    public const PRINT_CSS = 'print_css';
    public const ROBOTS_CUSTOM = 'robots_custom';
    public const ROBOTS_MODE = 'robots_mode';
    public const SECURITY = 'security';
    public const SPEED = 'speed';
    public const SPEED_BUDGET_KB = 'speed_budget_kb';
    public const TRASH_DAYS = 'trash_days';
    public const UPDATE_CHANNEL = 'update_channel';
    public const UPDATE_REPO = 'update_repo';
    public const TRUSTED_PROXIES = 'trusted_proxies';
    public const UPDATE_TAG = 'update_tag';

    /**
     * @return array<string, array{type: string, default: mixed, description: string, normalize?: array{class-string, string}}>
     */
    public static function schema(): array
    {
        return [
            self::SETUP_COMPLETE => ['type' => 'bool', 'default' => false, 'description' => 'The setup wizard has finished.'],
            self::SITE_ROOT => ['type' => 'string', 'default' => '', 'description' => 'Folder the published site is written to.'],
            self::SITE_WEB_BASE => ['type' => 'string', 'default' => '/', 'description' => 'URL path the site is served under.', 'normalize' => [Config::class, 'normalizeWebBase']],
            self::UPLOAD_DIR => ['type' => 'string', 'default' => 'uploads', 'description' => 'Media folder inside the site root.'],
            self::BACKUP_RETENTION => ['type' => 'int', 'default' => 20, 'description' => 'Backups kept before the oldest are removed.'],
            self::SITE_TITLE => ['type' => 'string', 'default' => 'Sneeze Admin', 'description' => 'Site title (call sites pass their own fallback).', 'normalize' => [Config::class, 'normalizeTitle']],
            self::SITE_NAME => ['type' => 'string', 'default' => 'Sneeze theme', 'description' => 'Name stamped into exported theme packs.'],
            self::SITE_SHORT_NAME => ['type' => 'string', 'default' => '', 'description' => 'Short name for the web app manifest (30 characters).'],
            self::SITE_THEME_COLOR => ['type' => 'string', 'default' => '', 'description' => 'Theme colour for browsers and the manifest.'],
            self::SITE_ICON_MEDIA_ID => ['type' => 'int', 'default' => 0, 'description' => 'Media item used as the site icon.'],
            self::SITE_URL => ['type' => 'string', 'default' => '', 'description' => 'Public origin of the published site.'],
            self::SITE_DETAILS => ['type' => 'array', 'default' => [], 'description' => 'Business and contact details.'],
            self::SITE_TEXTS => ['type' => 'array', 'default' => [], 'description' => 'Built-in site texts: preset and overrides.'],
            self::SITE_FILES_WRITTEN => ['type' => 'array', 'default' => [], 'description' => 'Hashes of generated site files (robots.txt, .md copies).'],
            self::VISUAL_EDITORS => ['type' => 'bool', 'default' => true, 'description' => 'Visual editors are on in the studio.'],
            self::RICH_EDITOR => ['type' => 'string', 'default' => 'quill', 'description' => 'Rich text editor id.'],
            self::STUDIO_PRO_FOR_EDITORS => ['type' => 'bool', 'default' => true, 'description' => 'Editors may switch to Pro mode.'],
            self::REVIEW_MODE => ['type' => 'string', 'default' => 'off', 'description' => 'Publish review step: off or editors.', 'normalize' => [Collaboration::class, 'normalizeMode']],
            self::INLINE_IMAGE_MAX_BYTES => ['type' => 'int', 'default' => 8192, 'description' => 'Images up to this size are inlined as data URIs.', 'normalize' => [Config::class, 'normalizeInlineImageMaxBytes']],
            self::MEDIA_AUDIO_MAX_MB => ['type' => 'int', 'default' => 100, 'description' => 'Largest audio file in MB.', 'normalize' => [Config::class, 'normalizeMediaAudioMaxMb']],
            self::IMAGE_OPTIMIZE => ['type' => 'bool', 'default' => true, 'description' => 'Resize and write srcset variants on publish.'],
            self::IMAGE_MAX_WIDTH => ['type' => 'int', 'default' => 2000, 'description' => 'Widest published image in pixels.', 'normalize' => [Config::class, 'normalizeImageMaxWidth']],
            self::IMAGE_AVIF => ['type' => 'bool', 'default' => true, 'description' => 'Also write AVIF copies.'],
            self::IMAGE_LAZY => ['type' => 'bool', 'default' => true, 'description' => 'Lazy-load published images.'],
            self::ADMIN_ORIGIN => ['type' => 'string', 'default' => '', 'description' => 'Origin the studio was last signed in from.'],
            self::AI_BLOCKED_BOTS => ['type' => 'array', 'default' => [], 'description' => 'AI crawlers blocked in robots.txt.'],
            self::BACKUP_SCHEDULE => ['type' => 'array', 'default' => [], 'description' => 'Scheduled backup: frequency, keep, target_id.'],
            self::CRON_TOKEN => ['type' => 'string', 'default' => '', 'description' => 'Secret for the cron endpoint.'],
            self::DESCRIBEDBY_LINK => ['type' => 'bool', 'default' => false, 'description' => 'Add a describedby link to published pages.'],
            self::FONTS => ['type' => 'array', 'default' => [], 'description' => 'Self-hosted fonts: files, display, body.'],
            self::FORMS_CAPTCHA_PROVIDER => ['type' => 'string', 'default' => 'none', 'description' => 'Form captcha provider.'],
            self::FORMS_CAPTCHA_SECRET => ['type' => 'string', 'default' => '', 'description' => 'Form captcha secret.'],
            self::FORMS_HONEYPOT => ['type' => 'bool', 'default' => true, 'description' => 'Forms carry a honeypot field.'],
            self::FORMS_MIN_SECONDS => ['type' => 'int', 'default' => 3, 'description' => 'Minimum seconds before a form may be sent.'],
            self::FORMS_NOTIFY_EMAIL => ['type' => 'string', 'default' => '', 'description' => 'Address notified of form submissions.'],
            self::FORMS_RATE_LIMIT => ['type' => 'bool', 'default' => true, 'description' => 'Rate-limit form submissions.'],
            self::HUMANS_ENABLED => ['type' => 'bool', 'default' => false, 'description' => 'Publish humans.txt.'],
            self::JSONLD_FAQ => ['type' => 'bool', 'default' => true, 'description' => 'Emit FAQ structured data.'],
            self::JSONLD_ORGANIZATION => ['type' => 'bool', 'default' => true, 'description' => 'Emit Organization structured data.'],
            self::JSONLD_WEBSITE => ['type' => 'bool', 'default' => true, 'description' => 'Emit WebSite structured data.'],
            self::LANGUAGES => ['type' => 'array', 'default' => [], 'description' => 'Site languages settings.'],
            self::LLMS_ENABLED => ['type' => 'bool', 'default' => false, 'description' => 'Publish llms.txt.'],
            self::LLMS_FULL_ENABLED => ['type' => 'bool', 'default' => false, 'description' => 'Publish llms-full.txt.'],
            self::LLMS_SUMMARY => ['type' => 'string', 'default' => '', 'description' => 'Summary line for llms.txt.'],
            self::MAINTENANCE => ['type' => 'array', 'default' => [], 'description' => 'Maintenance page: enabled, title, message.'],
            self::MARKDOWN_PAGES => ['type' => 'bool', 'default' => false, 'description' => 'Publish a .md copy of each page.'],
            self::MARKETPLACE_PUBKEYS => ['type' => 'string', 'default' => '', 'description' => 'Extra base64 Ed25519 public keys (space or comma separated) that marketplace registries may be signed with, for key rotation.'],
            self::MARKETPLACE_REPO => ['type' => 'string', 'default' => PluginMarketplace::DEFAULT_REPO, 'description' => 'GitHub repo of the fallback plugin registry.'],
            self::MARKETPLACE_URL => ['type' => 'string', 'default' => PluginMarketplace::DEFAULT_URL, 'description' => 'Base URL of the signed plugin marketplace (empty = use the GitHub registry only).'],
            self::NOT_FOUND_PAGE_ID => ['type' => 'int', 'default' => 0, 'description' => 'Page used as the 404 page (0 = none).'],
            self::OG_CARDS => ['type' => 'bool', 'default' => true, 'description' => 'Generate social cards.'],
            self::PRINT_CSS => ['type' => 'bool', 'default' => true, 'description' => 'Add print styles.'],
            self::ROBOTS_CUSTOM => ['type' => 'string', 'default' => '', 'description' => 'Custom robots.txt body.'],
            self::ROBOTS_MODE => ['type' => 'string', 'default' => 'generated', 'description' => 'robots.txt mode.'],
            self::SECURITY => ['type' => 'array', 'default' => [], 'description' => 'Security header settings.'],
            self::SPEED => ['type' => 'array', 'default' => [], 'description' => 'Speed settings.'],
            self::SPEED_BUDGET_KB => ['type' => 'int', 'default' => SpeedBudget::DEFAULT_KB, 'description' => 'Page weight budget in KB.'],
            self::TRASH_DAYS => ['type' => 'int', 'default' => Trash::DEFAULT_DAYS, 'description' => 'Days items stay in the trash.'],
            self::UPDATE_CHANNEL => ['type' => 'string', 'default' => 'stable', 'description' => 'Update channel.'],
            self::UPDATE_REPO => ['type' => 'string', 'default' => GitHubUpdater::DEFAULT_REPO, 'description' => 'GitHub repo updates come from.'],
            self::TRUSTED_PROXIES => ['type' => 'array', 'default' => [], 'description' => 'Proxy or CDN addresses (IP or CIDR) whose X-Forwarded-For is believed.'],
            self::UPDATE_TAG => ['type' => 'string', 'default' => '', 'description' => 'Pinned release tag.'],
        ];
    }

    /** Schema default for a key, or null if unknown. */
    public static function defaultFor(string $key): mixed
    {
        return self::schema()[$key]['default'] ?? null;
    }
}
