<?php

declare(strict_types=1);

/**
 * Orchestrates page compilation. The stages live in Compile*.php: CompileSource (page/block resolution),
 * CompileBlocks (block rendering), CompileChrome (header/footer), CompileAssets (CSS/JS pipeline),
 * CompileDocument (final assembly), CompileHead (head meta), CompilePreviewChrome, CompileSitemap.
 * Per-compile state is held in a CompileContext shared by the stages.
 */
class Compiler
{
    private CompileContext $ctx;
    private CompileSource $source;
    private CompileBlocks $blocks;
    private CompileChrome $chrome;
    private CompileAssets $assets;
    private CompileDocument $document;

    public function __construct(?Interpolator $interpolator = null)
    {
        $interpolator = $interpolator ?? new Interpolator();
        $this->ctx = new CompileContext();
        $this->source = new CompileSource($this->ctx);
        $this->blocks = new CompileBlocks($this->ctx, $interpolator);
        $this->chrome = new CompileChrome($this->ctx, $interpolator);
        $this->assets = new CompileAssets($this->ctx);
        $this->document = new CompileDocument($this->ctx);
        $this->interpolator = $interpolator;
    }

    private Interpolator $interpolator;
    private static int $compileDepth = 0;

    /** Nesting limit for renderTree(): a plugin hook that renders blocks from inside a render stops here. */
    private const MAX_RENDER_DEPTH = 6;

    /**
     * Variant groups a block type offers (schema.variants) with the value chosen for this block.
     *
     * @return list<array{name: string, label: string, value: string, options: list<array{value: string, label: string}>}>
     */
    public static function variantChoices(array $type, array $data): array
    {
        return CompileBlocks::variantChoices($type, $data);
    }

    /** og:locale from a language code: "nb" -> nb_NO, "en-gb" -> en_GB. Codes with no known region are left out. */
    public static function ogLocale(string $lang): string
    {
        return CompileHead::ogLocale($lang);
    }

    /**
     * @param list<array<string, mixed>> $entries
     */
    public function compileSitemap(array $entries): string
    {
        return CompileSitemap::build($entries);
    }

    public static function isCompiling(): bool
    {
        return self::$compileDepth > 0;
    }

    private function guarded(callable $run): string
    {
        self::$compileDepth++;
        try {
            return PageRepository::withActiveMemo($run);
        } finally {
            self::$compileDepth--;
        }
    }

    /**
     * The draft as a visitor would see it, without the studio's selection chrome. Nothing is written to the
     * site: library images keep their studio URLs, as in the studio preview.
     */
    public function compileView(int $pageId): string
    {
        $previous = CompileContext::$viewOnly;
        CompileContext::$viewOnly = true;
        try {
            return $this->compilePage($pageId, true);
        } finally {
            CompileContext::$viewOnly = $previous;
        }
    }

    /**
     * @param array<string, mixed>|null $draft page overrides: title, slug, template_id, seo_*, custom_css/js, chrome, blocks
     */
    public function compilePage(int $pageId, bool $preview = false, ?array $draft = null): string
    {
        return $this->guarded(fn () => $this->compilePageNow($pageId, $preview, $draft));
    }

    /**
     * @param array<string, mixed>|null $draft
     */
    private function compilePageNow(int $pageId, bool $preview = false, ?array $draft = null): string
    {
        $page = PageRepository::get($pageId, $draft === null || !isset($draft['blocks']));
        if (!isset($page['meta'])) {
            $page['meta'] = PageMeta::forPage($pageId);
        }
        if ($draft) {
            foreach ([
                'title', 'slug', 'template_id', 'seo_title', 'seo_description', 'custom_css', 'custom_js',
                'header_mode', 'footer_mode', 'header_html', 'footer_html',
                'disabled_stylesheet_ids', 'disabled_script_ids',
                'og_title', 'og_image', 'og_image_alt', 'canonical_url', 'noindex', 'lang', 'schema_json',
            ] as $key) {
                if (array_key_exists($key, $draft)) {
                    $page[$key] = $draft[$key];
                }
            }
            if (isset($draft['blocks']) && is_array($draft['blocks'])) {
                $page['blocks'] = $this->source->hydrateDraftTree($draft['blocks']);
            }
        }
        $page = $this->source->normalizePageAssetFields($page);

        $templateId = (int) ($page['template_id'] ?? 0);
        if ($templateId < 1) {
            Response::error('Page has no template');
        }
        $template = TemplateRepository::get($templateId);
        if (is_array($draft) && is_array($draft['template'] ?? null)) {
            $template = array_merge($template, $draft['template']);
        }
        $blocks = $this->source->filterBlocks($this->source->expandGlobals($page['blocks'] ?? [], $preview), $page, $preview);
        $this->blocks->planSections($blocks, $preview);

        $context = $this->source->withFaq($this->source->filterContext($this->source->siteContext($page), $page, $preview), $blocks);
        $slotHtml = [
            'content' => $this->blocks->renderBlocks($blocks, 'content', $preview),
        ];
        $context['_slots'] = $slotHtml;

        $html = $this->interpolator->render($template['html'], $context);
        $html = $this->chrome->injectChrome($html, $page, $context, $preview);
        $assets = $this->assets->collectAssets($template, $blocks, $page, $preview);
        $assets = $this->assets->compileLanguages($html, $assets);

        return $this->document->sealDocument($html, $page, $assets, $preview, $preview, $context['page']);
    }

    public function compileDraft(array $page, array $template, array $blocks, bool $preview = true): string
    {
        return $this->guarded(fn () => $this->compileDraftNow($page, $template, $blocks, $preview));
    }

    private function compileDraftNow(array $page, array $template, array $blocks, bool $preview = true): string
    {
        $page['blocks'] = $blocks;
        $page = $this->source->normalizePageAssetFields($page);
        $blocks = $this->source->filterBlocks($this->source->expandGlobals($blocks, $preview), $page, $preview);
        $this->blocks->planSections($blocks, $preview);
        $context = $this->source->withFaq($this->source->filterContext($this->source->siteContext($page), $page, $preview), $blocks);
        $context['_slots'] = [
            'content' => $this->blocks->renderBlocks($blocks, 'content', $preview),
        ];
        $html = $this->interpolator->render($template['html'], $context);
        $html = $this->chrome->injectChrome($html, $page, $context, $preview);
        $assets = $this->assets->collectAssets($template, $blocks, $page, $preview);
        $assets = $this->assets->compileLanguages($html, $assets);
        return $this->document->sealDocument($html, $page, $assets, $preview, $preview, $context['page']);
    }

    /**
     * Render a block tree to HTML the way a published page does: global sections expand, the compile.blocks,
     * block.data and block.html hooks run, and no preview chrome is added. For a plugin that puts Sneeze blocks
     * inside its own document. Allowed from a hook, up to MAX_RENDER_DEPTH levels deep.
     *
     * @param list<array<string, mixed>> $tree nodes with block_type_id (or block_type.id), slot, data, children
     * @param array<string, mixed> $page page the blocks belong to (id, slug, title, lang)
     */
    public function renderTree(array $tree, array $page = []): string
    {
        if (self::$compileDepth >= self::MAX_RENDER_DEPTH) {
            throw new PluginException('Blocks are nested too deeply to render');
        }
        return $this->guarded(function () use ($tree, $page): string {
            $page = $this->source->normalizePageAssetFields($page + ['slug' => 'index', 'title' => '']);
            $blocks = $this->source->hydrateDraftTree($tree);
            $blocks = $this->source->filterBlocks($this->source->expandGlobals($blocks, false), $page, false);
            return $this->blocks->renderBlocks($blocks, 'content', false);
        });
    }

    /**
     * Render one global section as a published page would.
     *
     * @param array<string, mixed> $page
     */
    public function renderGlobalSection(int $sectionId, array $page = []): string
    {
        if (GlobalSections::lookup($sectionId) === null) {
            throw new PluginException('Global section ' . $sectionId . ' does not exist');
        }
        return $this->renderTree(GlobalSections::tree($sectionId), $page);
    }

    /**
     * HTML for one block of a type with the given data, for a card in a plugin's own editor. Runs the block's
     * template and the block.data and block.html hooks, but not compile.blocks, and adds no editor chrome.
     *
     * @param array<string, mixed> $data
     */
    public function blockPreview(string $typeSlug, array $data): string
    {
        foreach (BlockTypeRepository::all() as $type) {
            if (($type['slug'] ?? '') === $typeSlug) {
                $node = ['block_type_id' => (int) $type['id'], 'slot' => 'content', 'data' => $data, 'children' => []];
                return $this->guarded(function () use ($node): string {
                    return $this->blocks->renderBlocks($this->source->hydrateDraftTree([$node]), 'content', false);
                });
            }
        }
        throw new PluginException('Block type "' . $typeSlug . '" does not exist');
    }

    /**
     * Static thumbnail document for one block type: sample text in every field, no editor chrome.
     *
     * @param array<string, mixed> $type
     */
    public function compileBlockSample(array $type): string
    {
        $data = [];
        foreach (($type['schema']['fields'] ?? []) as $field) {
            $name = (string) ($field['name'] ?? '');
            if ($name === '') {
                continue;
            }
            $label = (string) ($field['label'] ?? $name);
            $data[$name] = match ($field['type'] ?? 'text') {
                'number' => $name === 'height' ? 48 : 0,
                'textarea', 'richtext' => '<p>' . htmlspecialchars($label) . ': a short line of sample text.</p>',
                'url', 'link' => '#',
                'image', 'media', 'color' => '',
                default => $label,
            };
        }
        $templates = TemplateRepository::all();
        if (!$templates) {
            return '';
        }
        $block = [
            'id' => 0, 'block_type_id' => (int) $type['id'], 'block_type' => $type,
            'parent_id' => null, 'slot' => 'content', 'data' => $data, 'children' => [],
        ];
        return $this->compileDraft(
            ['id' => null, 'title' => 'Sample', 'slug' => 'sample', 'header_mode' => 'none', 'footer_mode' => 'none'],
            $templates[0],
            [$block],
            false
        );
    }

    /**
     * Render a template around slot HTML. No block tree and no preview selection chrome.
     *
     * @param array<string, mixed> $spec
     */
    public function compileDocument(array $spec): string
    {
        return $this->guarded(fn () => $this->compileDocumentNow($spec));
    }

    /**
     * @param array<string, mixed> $spec
     */
    private function compileDocumentNow(array $spec): string
    {
        $template = $this->source->documentTemplate($spec);
        $pageSpec = is_array($spec['page'] ?? null) ? $spec['page'] : [];
        $preview = !empty($spec['preview']);
        $slug = trim((string) ($pageSpec['slug'] ?? 'index'));
        $page = [
            'id' => null,
            'title' => (string) ($pageSpec['title'] ?? ''),
            'slug' => $slug !== '' ? $slug : 'index',
            'seo_title' => (string) ($pageSpec['seo_title'] ?? ''),
            'seo_description' => (string) ($pageSpec['seo_description'] ?? ''),
            'header_mode' => (string) ($pageSpec['header_mode'] ?? 'inherit'),
            'footer_mode' => (string) ($pageSpec['footer_mode'] ?? 'inherit'),
            'header_html' => (string) ($pageSpec['header_html'] ?? ''),
            'footer_html' => (string) ($pageSpec['footer_html'] ?? ''),
            'custom_css' => '',
            'custom_js' => '',
            'disabled_stylesheet_ids' => [],
            'disabled_script_ids' => [],
        ];
        $page = $this->source->normalizePageAssetFields($page);
        $subject = trim((string) ($spec['subject'] ?? ''));
        $subject = $subject !== '' ? mb_substr($subject, 0, 80) : 'document';
        $context = $this->source->filterContext($this->source->siteContext($page), $page, $preview, $subject);
        if (!isset($context['page']) || !is_array($context['page'])) {
            $context['page'] = [];
        }
        foreach (['robots', 'canonical', 'og_image', 'og_image_alt', 'json_ld', 'og_type'] as $key) {
            if (array_key_exists($key, $pageSpec) && is_scalar($pageSpec[$key])) {
                $context['page'][$key] = (string) $pageSpec[$key];
            }
        }
        if (array_key_exists('og_type', $spec) && is_scalar($spec['og_type'])) {
            $context['page']['og_type'] = (string) $spec['og_type'];
        }
        // A document has no page row, so its language and translations come from the spec.
        $lang = Languages::cleanCode($pageSpec['lang'] ?? $spec['lang'] ?? '');
        $alternates = [];
        foreach (is_array($spec['alternates'] ?? null) ? $spec['alternates'] : [] as $alt) {
            $altLang = is_array($alt) ? Languages::cleanCode($alt['lang'] ?? '') : '';
            $url = is_array($alt) ? trim((string) ($alt['url'] ?? '')) : '';
            if ($altLang !== '' && $url !== '') {
                $alternates[] = ['hreflang' => $altLang, 'path' => $url];
            }
        }
        if ($alternates !== []) {
            $context['page']['alternates'] = $alternates;
        }
        if ($lang !== '') {
            $context['lang'] = ['code' => $lang, 'label' => Languages::label($lang), 'multilingual' => Languages::enabled()]
                + (is_array($context['lang'] ?? null) ? $context['lang'] : []);
            $context['lang']['code'] = $lang;
            $context['lang']['label'] = Languages::label($lang);
        }
        $context['_slots'] = [
            'content' => (string) ($spec['content'] ?? ''),
        ];
        $html = $this->interpolator->render((string) ($template['html'] ?? ''), $context);
        $html = $this->chrome->injectChrome($html, $page, $context, $preview);
        $assets = $this->assets->collectAssets($template, [], $page, $preview);
        $extra = (string) ($spec['extra_css'] ?? '');
        if (trim($extra) !== '') {
            $assets['css'] .= ($assets['css'] !== '' ? "\n\n" : '') . $extra;
        }
        $assets = $this->assets->compileLanguages($html, $assets);

        // head.tags always runs. The core canonical, Open Graph and robots tags are added only when the spec asks
        // (core_head_tags), so a plugin that already writes its own head keeps getting exactly that.
        return $this->document->sealDocument($html, $page, $assets, $preview, false, $context['page'], $lang, !empty($spec['core_head_tags']));
    }

    public static function pageUrl(string $slug, ?string $webBase = null): string
    {
        $webBase = $webBase ?? Config::siteWebBase();
        $file = ($slug === '' || $slug === 'index') ? 'index.html' : $slug . '.html';
        if ($webBase === '/') {
            return $file;
        }
        return $webBase . ltrim($file, '/');
    }

    public static function absoluteUrl(string $relative, ?string $webBase = null): string
    {
        $webBase = $webBase ?? Config::siteWebBase();
        $relative = ltrim(str_replace('\\', '/', $relative), '/');
        if (preg_match('#^https?://#i', $relative)) {
            return $relative;
        }
        if ($webBase === '/') {
            return '/' . $relative;
        }
        return rtrim($webBase, '/') . '/' . $relative;
    }

    public static function outputPath(string $slug): string
    {
        $slug = trim($slug, '/');
        if ($slug === '' || $slug === 'index') {
            return 'index.html';
        }
        return $slug . '.html';
    }
}
