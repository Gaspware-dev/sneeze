<?php

declare(strict_types=1);

/**
 * PluginApi facade: Compile. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiCompile extends PluginApiPart
{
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

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>|string
     */
    public function jsonLd(string $type, array $data, bool $asTag = false): array|string
    {
        $node = StructuredData::build($type, $data);
        return $asTag ? (StructuredData::tags([$node])[0] ?? '') : $node;
    }
}
