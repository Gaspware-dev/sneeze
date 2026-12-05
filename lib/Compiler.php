<?php

declare(strict_types=1);

class Compiler
{
    private Interpolator $interpolator;

    /** @var list<string> Preset header/footer CSS used by the page being compiled. */
    private array $chromeCss = [];

    /** @var list<string> Preset header/footer JS used by the page being compiled. */
    private array $chromeJs = [];

    /** @var array<int|string, array<string, mixed>> One-page options per top-level section block id (alt, anim, share, title). */
    private array $sectionExtras = [];

    /** @var list<array{a: string, l: string}> Same-page menu sections of the page being compiled (dot navigation). */
    private array $onePageSections = [];

    private bool $curPreview = false;

    /** @var array<string, mixed> Page being compiled, passed to the block.data hook. */
    private array $currentPage = [];

    public function __construct(?Interpolator $interpolator = null)
    {
        $this->interpolator = $interpolator ?? new Interpolator();
    }

    private static int $compileDepth = 0;
    /** When set, a preview compile leaves out the studio's editing chrome (shared preview links). */
    private static bool $viewOnly = false;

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
        $previous = self::$viewOnly;
        self::$viewOnly = true;
        try {
            return $this->compilePage($pageId, true);
        } finally {
            self::$viewOnly = $previous;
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
                $page['blocks'] = $this->hydrateDraftTree($draft['blocks']);
            }
        }
        $page = $this->normalizePageAssetFields($page);

        $templateId = (int) ($page['template_id'] ?? 0);
        if ($templateId < 1) {
            Response::error('Page has no template');
        }
        $template = TemplateRepository::get($templateId);
        if (is_array($draft) && is_array($draft['template'] ?? null)) {
            $template = array_merge($template, $draft['template']);
        }
        $blocks = $this->filterBlocks($this->expandGlobals($page['blocks'] ?? [], $preview), $page, $preview);
        $this->planSections($blocks, $preview);

        $context = $this->withFaq($this->filterContext($this->siteContext($page), $page, $preview), $blocks);
        $slotHtml = [
            'content' => $this->renderBlocks($blocks, 'content', $preview),
        ];
        $context['_slots'] = $slotHtml;

        $html = $this->interpolator->render($template['html'], $context);
        $html = $this->injectChrome($html, $page, $context, $preview);
        $assets = $this->collectAssets($template, $blocks, $page, $preview);
        $assets = $this->compileLanguages($html, $assets);

        return $this->sealDocument($html, $page, $assets, $preview, $preview, $context['page']);
    }

    public function compileDraft(array $page, array $template, array $blocks, bool $preview = true): string
    {
        return $this->guarded(fn () => $this->compileDraftNow($page, $template, $blocks, $preview));
    }

    private function compileDraftNow(array $page, array $template, array $blocks, bool $preview = true): string
    {
        $page['blocks'] = $blocks;
        $page = $this->normalizePageAssetFields($page);
        $blocks = $this->filterBlocks($this->expandGlobals($blocks, $preview), $page, $preview);
        $this->planSections($blocks, $preview);
        $context = $this->withFaq($this->filterContext($this->siteContext($page), $page, $preview), $blocks);
        $context['_slots'] = [
            'content' => $this->renderBlocks($blocks, 'content', $preview),
        ];
        $html = $this->interpolator->render($template['html'], $context);
        $html = $this->injectChrome($html, $page, $context, $preview);
        $assets = $this->collectAssets($template, $blocks, $page, $preview);
        $assets = $this->compileLanguages($html, $assets);
        return $this->sealDocument($html, $page, $assets, $preview, $preview, $context['page']);
    }

    /** Nesting limit for renderTree(): a plugin hook that renders blocks from inside a render stops here. */
    private const MAX_RENDER_DEPTH = 6;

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
            $page = $this->normalizePageAssetFields($page + ['slug' => 'index', 'title' => '']);
            $blocks = $this->hydrateDraftTree($tree);
            $blocks = $this->filterBlocks($this->expandGlobals($blocks, false), $page, false);
            return $this->renderBlocks($blocks, 'content', false);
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
                    return $this->renderBlocks($this->hydrateDraftTree([$node]), 'content', false);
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
        $template = $this->documentTemplate($spec);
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
        $page = $this->normalizePageAssetFields($page);
        $subject = trim((string) ($spec['subject'] ?? ''));
        $subject = $subject !== '' ? mb_substr($subject, 0, 80) : 'document';
        $context = $this->filterContext($this->siteContext($page), $page, $preview, $subject);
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
        $html = $this->injectChrome($html, $page, $context, $preview);
        $assets = $this->collectAssets($template, [], $page, $preview);
        $extra = (string) ($spec['extra_css'] ?? '');
        if (trim($extra) !== '') {
            $assets['css'] .= ($assets['css'] !== '' ? "\n\n" : '') . $extra;
        }
        $assets = $this->compileLanguages($html, $assets);

        // head.tags always runs. The core canonical, Open Graph and robots tags are added only when the spec asks
        // (core_head_tags), so a plugin that already writes its own head keeps getting exactly that.
        return $this->sealDocument($html, $page, $assets, $preview, false, $context['page'], $lang, !empty($spec['core_head_tags']));
    }

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    private function documentTemplate(array $spec): array
    {
        $templateId = (int) ($spec['template_id'] ?? 0);
        $inline = is_array($spec['template'] ?? null) ? $spec['template'] : null;
        if ($templateId < 1 && $inline === null) {
            throw new PluginException('compileDocument requires a template');
        }
        if ($templateId > 0) {
            $template = TemplateRepository::get($templateId);
            if ($inline !== null) {
                foreach (['html', 'css', 'js'] as $key) {
                    if (array_key_exists($key, $inline)) {
                        $template[$key] = (string) $inline[$key];
                    }
                }
            }
            return $template;
        }
        if (!is_array($inline) || !is_string($inline['html'] ?? null)) {
            throw new PluginException('compileDocument requires template html');
        }
        return [
            'id' => 0,
            'html' => $inline['html'],
            'css' => (string) ($inline['css'] ?? ''),
            'js' => (string) ($inline['js'] ?? ''),
        ];
    }

    private function normalizePageAssetFields(array $page): array
    {
        $page['header_mode'] = PageRepository::normalizeMode($page['header_mode'] ?? 'inherit');
        $page['footer_mode'] = PageRepository::normalizeMode($page['footer_mode'] ?? 'inherit');
        $page['header_html'] = (string) ($page['header_html'] ?? '');
        $page['footer_html'] = (string) ($page['footer_html'] ?? '');
        $page['disabled_stylesheet_ids'] = PageRepository::idList($page['disabled_stylesheet_ids'] ?? []);
        $page['disabled_script_ids'] = PageRepository::idList($page['disabled_script_ids'] ?? []);
        return $page;
    }

    /**
     * @param array<string, mixed> $context
     */
    private function injectChrome(string $html, array $page, array $context, bool $preview = false): string
    {
        $this->chromeCss = [];
        $this->chromeJs = [];
        $this->curPreview = $preview;
        $this->onePageSections = OnePage::sectionsFromNav(is_array($context['nav'] ?? null) ? $context['nav'] : []);
        $hasHeader = str_contains($html, '<!-- sneeze:header -->');
        $hasFooter = str_contains($html, '<!-- sneeze:footer -->');
        if (!$hasHeader && !$hasFooter) {
            return $html;
        }

        $chrome = DesignRepository::effectiveChrome();
        $header = $this->resolveChromePiece(
            (string) ($page['header_mode'] ?? 'inherit'),
            (string) ($page['header_html'] ?? ''),
            (string) ($chrome['header_html'] ?? '')
        );
        $footer = $this->resolveChromePiece(
            (string) ($page['footer_mode'] ?? 'inherit'),
            (string) ($page['footer_html'] ?? ''),
            (string) ($chrome['footer_html'] ?? '')
        );

        $inherits = static fn (string $mode): bool => PageRepository::normalizeMode($mode) === 'inherit';
        foreach ($context['nav'] ?? [] as $navItem) {
            if (!empty($navItem['section'])) {
                $this->chromeCss[] = "/* section menu */\n" . ChromeLayouts::sectionCss();
                $this->chromeJs[] = "/* section menu */\n" . ChromeLayouts::sectionJs();
                break;
            }
        }
        if ($hasHeader) {
            $rendered = $header !== '' ? $this->interpolator->render($header, $context) : '';
            if (str_contains($rendered, 'sz-skip')) {
                // The skip link needs a target: give <main> an id, or point the link at the one it has.
                if (preg_match('/<main\b([^>]*)>/i', $html, $m)) {
                    if (preg_match('/\bid=["\']([^"\']+)["\']/i', $m[1], $idm)) {
                        $rendered = str_replace('href="#main"', 'href="#' . $idm[1] . '"', $rendered);
                    } else {
                        $html = preg_replace('/<main\b/i', '<main id="main" tabindex="-1"', $html, 1) ?? $html;
                    }
                } else {
                    $rendered = preg_replace('/<a class="sz-skip"[^>]*>.*?<\/a>\s*/s', '', $rendered, 1) ?? $rendered;
                }
            }
            $html = str_replace('<!-- sneeze:header -->', $rendered, $html);
            if ($rendered !== '' && $chrome['header_preset'] && $inherits((string) ($page['header_mode'] ?? 'inherit'))) {
                $this->chromeCss[] = "/* header preset */\n" . ChromeLayouts::headerCss();
                if (str_contains($rendered, 'sz-hd__toggle') || str_contains($rendered, 'sz-nav__group')) {
                    $this->chromeJs[] = "/* header preset */\n" . ChromeLayouts::headerJs();
                }
            }
        }
        if ($hasFooter) {
            $rendered = $footer !== '' ? $this->interpolator->render($footer, $context) : '';
            $html = str_replace('<!-- sneeze:footer -->', $rendered, $html);
            if ($rendered !== '' && $chrome['footer_preset'] && $inherits((string) ($page['footer_mode'] ?? 'inherit'))) {
                $this->chromeCss[] = "/* footer preset */\n" . ChromeLayouts::footerCss();
            }
        }
        return $html;
    }

    /**
     * One-page options for the page's "Show in menu" sections (top-level blocks): alternating colors, a
     * reveal animation, share buttons and titles that follow the section. Does nothing for pages without
     * menu sections, or while every switch is off.
     *
     * @param list<array<string, mixed>> $blocks
     */
    private function planSections(array $blocks, bool $preview): void
    {
        $this->sectionExtras = [];
        $this->curPreview = $preview;
        $one = OnePage::settings();
        $index = 0;
        foreach ($blocks as $block) {
            if (($block['slot'] ?? 'content') !== 'content') {
                continue;
            }
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $settings = BlockOptions::cleanSettings($data['_settings'] ?? null);
            if (empty($settings['menu'])) {
                continue;
            }
            $extra = [];
            if (!empty($one['alternate']) && $index % 2 === 1) {
                $extra['alt'] = true;
            }
            if (!empty($one['reveal'])) {
                $extra['anim'] = $one['reveal'];
            }
            if (!empty($one['share_links'])) {
                $extra['share'] = true;
            }
            if (!empty($one['hash_title'])) {
                $extra['title'] = ($settings['menu_label'] ?? '') !== '' ? $settings['menu_label'] : (string) ($block['block_type']['name'] ?? '');
            }
            if ($extra !== []) {
                $this->sectionExtras[$block['id'] ?? 0] = $extra;
            }
            $index++;
        }
    }

    /** @return array<string, mixed> */
    private function extrasFor(int|string $blockId): array
    {
        return ($this->sectionExtras[$blockId] ?? []) + ['preview' => $this->curPreview];
    }

    private function resolveChromePiece(string $mode, string $custom, string $sitewide): string
    {
        return match (PageRepository::normalizeMode($mode)) {
            'none' => '',
            'custom' => $custom,
            default => $sitewide,
        };
    }

    /**
     * Fill each Global section block with the blocks of the section it points at. A section
     * that no longer exists is left out of the published page and shown as a notice in the
     * preview. The blocks stay under the reference block, so asset collection sees them, and
     * the reference is the only thing the Studio selects. Sections do not nest.
     *
     * @param list<array<string, mixed>> $nodes
     * @return list<array<string, mixed>>
     */
    private function expandGlobals(array $nodes, bool $preview): array
    {
        $out = [];
        foreach ($nodes as $node) {
            if (!is_array($node)) {
                continue;
            }
            if (($node['block_type']['slug'] ?? '') === GlobalSections::TYPE_SLUG) {
                $sectionId = (int) (is_array($node['data'] ?? null) ? ($node['data']['section_id'] ?? 0) : 0);
                $section = $sectionId > 0 ? GlobalSections::lookup($sectionId) : null;
                if ($section === null && !$preview) {
                    continue;
                }
                $node['_global'] = $section;
                $node['children'] = $section === null ? [] : GlobalSections::tree($sectionId);
            } elseif (!empty($node['children']) && is_array($node['children'])) {
                $node['children'] = $this->expandGlobals($node['children'], $preview);
            }
            $out[] = $node;
        }
        return $out;
    }

    private function hydrateDraftTree(array $tree): array
    {
        $types = [];
        foreach (BlockTypeRepository::all() as $type) {
            $types[(int) $type['id']] = $type;
        }

        $walk = function (array $nodes) use (&$walk, $types): array {
            $out = [];
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $typeId = (int) ($node['block_type_id'] ?? $node['block_type']['id'] ?? 0);
                $type = $types[$typeId] ?? null;
                if (!$type) {
                    continue;
                }
                if (isset($node['block_type']) && is_array($node['block_type'])) {
                    $type = array_merge($type, $node['block_type']);
                    $type['schema'] = $node['block_type']['schema'] ?? $type['schema'];
                }
                $node['block_type'] = $type;
                $node['block_type_id'] = $typeId;
                $node['slot'] = $node['slot'] ?? 'content';
                $node['data'] = is_array($node['data'] ?? null) ? $node['data'] : [];
                $node['children'] = $walk($node['children'] ?? []);
                $out[] = $node;
            }
            return $out;
        };

        return $walk($tree);
    }

    /**
     * Question and answer pairs from the page's Accordion items, as {{#each page.faq}} with question and
     * answer. They become the FAQPage structured data (see StructuredData).
     *
     * @param array<string, mixed> $context
     * @param array<int, mixed> $blocks
     * @return array<string, mixed>
     */
    private function withFaq(array $context, array $blocks): array
    {
        if (isset($context['page']) && is_array($context['page'])) {
            $context['page']['faq'] = StructuredData::faqFromTree($blocks);
            $context['page']['events'] = ContentBlocks::eventsFromTree($blocks);
        }
        return $context;
    }

    private function siteContext(array $page): array
    {
        $webBase = Config::siteWebBase();
        $home = $webBase === '/' ? 'index.html' : $webBase . 'index.html';
        $multilingual = Languages::enabled();
        $lang = $multilingual ? Languages::pageLang($page) : '';
        if ($multilingual && !Languages::isDefault($lang)) {
            $langHome = Languages::homePage($lang);
            if ($langHome !== null) {
                $home = self::pageUrl((string) $langHome['slug'], $webBase);
            }
        }
        $pages = [];
        foreach (PageRepository::active() as $item) {
            if (($multilingual && Languages::pageLang($item) !== $lang) || !PageKinds::listed((string) $item['page_kind'], 'nav_picker')) {
                continue;
            }
            $url = self::pageUrl($item['slug'], $webBase);
            $pages[] = [
                'id' => $item['id'],
                'title' => $item['title'],
                'slug' => $item['slug'],
                'url' => $url,
                'current' => (string) $item['id'] === (string) $page['id'] || $item['slug'] === ($page['slug'] ?? ''),
            ];
        }

        $title = (string) ($page['title'] ?? '');
        $seoTitle = trim((string) ($page['seo_title'] ?? '')) ?: $title;
        $siteTitle = (string) Config::get('site_title', 'Sneeze');
        $ogTitle = trim((string) ($page['og_title'] ?? '')) ?: $seoTitle;
        $noindex = PageRepository::flag($page['noindex'] ?? false);

        return [
            'site' => [
                'title' => $siteTitle,
                'home_url' => $home,
                'web_base' => $webBase,
                'year' => date('Y'),
            ] + SiteDetails::tokens(),
            'page' => [
                'id' => $page['id'] ?? null,
                'title' => $title,
                'slug' => $page['slug'] ?? '',
                'seo_title' => $seoTitle,
                'seo_description' => (string) ($page['seo_description'] ?? ''),
                'url' => self::pageUrl((string) ($page['slug'] ?? 'index'), $webBase),
                'og_title' => $ogTitle,
                'og_image' => trim((string) ($page['og_image'] ?? '')),
                'og_image_alt' => trim((string) ($page['og_image_alt'] ?? '')),
                'site_name' => $siteTitle,
                'canonical' => PageRepository::canonicalUrl($page['canonical_url'] ?? ''),
                'schema_json' => (string) ($page['schema_json'] ?? ''),
                'noindex' => $noindex,
                'robots' => $noindex ? 'noindex' : '',
                'meta' => is_array($page['meta'] ?? null) ? $page['meta'] : [],
                'alternates' => $multilingual && !empty($page['id']) ? Languages::alternates($page) : [],
            ] + SiteSpeed::pageTokens($page, $lang),
            'lang' => [
                'code' => $lang,
                'label' => $multilingual ? Languages::label($lang) : '',
                'multilingual' => $multilingual,
            ],
            'languages' => $multilingual && !empty($page['id']) ? Languages::switcher($page, $webBase) : [],
            'pages' => $pages,
            'nav' => NavRepository::build($page, $webBase),
        ];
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

    /**
     * @param list<array<string, mixed>> $entries
     */
    public function compileSitemap(array $entries): string
    {
        $body = '';
        foreach ($entries as $entry) {
            if (!is_array($entry)) {
                continue;
            }
            $loc = $entry['loc'] ?? '';
            if (!is_string($loc) || $loc === '') {
                continue;
            }
            $last = $entry['lastmod'] ?? '';
            if (!is_string($last)) {
                $last = '';
            }
            $loc = htmlspecialchars($loc, ENT_QUOTES, 'UTF-8');
            $last = htmlspecialchars($last, ENT_QUOTES, 'UTF-8');
            $links = '';
            foreach (is_array($entry['alternates'] ?? null) ? $entry['alternates'] : [] as $alt) {
                // Plugins may write {lang, href}; core entries use {hreflang, href}.
                $hreflang = is_array($alt) ? ($alt['hreflang'] ?? $alt['lang'] ?? null) : null;
                if (!is_array($alt) || !is_string($hreflang) || $hreflang === '' || !is_string($alt['href'] ?? null)) {
                    continue;
                }
                $links .= '<xhtml:link rel="alternate" hreflang="' . htmlspecialchars($hreflang, ENT_QUOTES, 'UTF-8')
                    . '" href="' . htmlspecialchars($alt['href'], ENT_QUOTES, 'UTF-8') . '"/>';
                $hasAlternates = true;
            }
            $extra = '';
            foreach (array_slice(array_filter(is_array($entry['images'] ?? null) ? $entry['images'] : [], 'is_string'), 0, SiteSpeed::MAX_SITEMAP_IMAGES) as $img) {
                $extra .= '<image:image><image:loc>' . htmlspecialchars($img, ENT_QUOTES, 'UTF-8') . '</image:loc></image:image>';
                $hasImages = true;
            }
            $changefreq = $entry['changefreq'] ?? null;
            if (is_string($changefreq) && in_array($changefreq, ['always', 'hourly', 'daily', 'weekly', 'monthly', 'yearly', 'never'], true)) {
                $extra .= "<changefreq>{$changefreq}</changefreq>";
            }
            $priority = $entry['priority'] ?? null;
            if ((is_int($priority) || is_float($priority) || (is_string($priority) && is_numeric($priority))) && $priority >= 0 && $priority <= 1) {
                $extra .= '<priority>' . number_format((float) $priority, 1, '.', '') . '</priority>';
            }
            $note = '';
            if (is_array($entry['anchors'] ?? null) && $entry['anchors'] !== []) {
                $names = array_map(static fn ($a): string => '#' . trim((string) preg_replace('/-{2,}/', '-', (string) $a), '-'), $entry['anchors']);
                $note = '<!-- sections: ' . str_replace(['<', '>'], '', implode(' ', $names)) . ' -->';
            }
            $body .= "<url><loc>{$loc}</loc><lastmod>{$last}</lastmod>{$extra}{$links}</url>{$note}\n";
        }
        $xhtml = (!empty($hasAlternates) ? ' xmlns:xhtml="http://www.w3.org/1999/xhtml"' : '')
            . (!empty($hasImages) ? ' xmlns:image="http://www.google.com/schemas/sitemap-image/1.1"' : '');
        return "<?xml version=\"1.0\" encoding=\"UTF-8\"?>\n"
            . "<urlset xmlns=\"http://www.sitemaps.org/schemas/sitemap/0.9\"{$xhtml}>\n"
            . $body
            . "</urlset>\n";
    }

    private function renderBlocks(array $blocks, string $slot, bool $preview, int|string $parentId = 0): string
    {
        $matched = [];
        foreach ($blocks as $block) {
            if (($block['slot'] ?? 'content') !== $slot) {
                continue;
            }
            $matched[] = $block;
        }
        if ($preview && $matched === [] && !self::$viewOnly) {
            return $this->dropzoneHtml($parentId, $slot, 0, 'Add a block');
        }

        $html = '';
        foreach ($matched as $index => $block) {
            if ($preview && !self::$viewOnly) {
                $html .= $this->dropzoneHtml($parentId, $slot, $index, '');
            }
            $html .= $this->renderBlock($block, $preview, $parentId, $slot, $index);
        }
        if ($preview && !self::$viewOnly) {
            $html .= $this->dropzoneHtml($parentId, $slot, count($matched), '');
        }
        return $html;
    }

    /**
     * Let plugins compute or change the data a block renders with (the block.data hook).
     *
     * @param array<string, mixed> $data
     * @param array<string, mixed> $type
     * @return array<string, mixed>
     */
    private function filterBlockData(array $data, array $type, int|string $blockId, string $slot, bool $preview): array
    {
        $next = PluginHooks::filter(PluginHooks::BLOCK_DATA, $data, [
            'preview' => $preview,
            'page' => $this->currentPage,
            'block' => [
                'id' => $blockId,
                'slug' => (string) ($type['slug'] ?? ''),
                'slot' => $slot,
            ],
        ]);
        return is_array($next) ? $next : $data;
    }

    private function dropzoneHtml(int|string $parentId, string $slot, int $index, string $label): string
    {
        $labelAttr = $label !== '' ? htmlspecialchars($label, ENT_QUOTES, 'UTF-8') : 'Drop here';
        $cls = $label !== '' ? 'sneeze-dropzone' : 'sneeze-dropzone sneeze-dropzone--slim';
        return '<div class="' . $cls . '" data-sneeze-parent="' . htmlspecialchars((string) $parentId, ENT_QUOTES, 'UTF-8')
            . '" data-sneeze-slot="' . htmlspecialchars($slot, ENT_QUOTES, 'UTF-8')
            . '" data-sneeze-index="' . $index . '">' . $labelAttr . '</div>';
    }

    private function renderBlock(array $block, bool $preview, int|string $parentId = 0, string $slot = 'content', int $index = 0): string
    {
        $type = $block['block_type'] ?? null;
        if (!$type) {
            return '';
        }
        $blockId = $block['id'] ?? 0;
        $children = $block['children'] ?? [];
        if (($type['slug'] ?? '') === GlobalSections::TYPE_SLUG) {
            return $this->renderGlobalReference($block, $type, $preview, $parentId, $slot, $index);
        }
        $schemaSlots = $type['schema']['slots'] ?? [];
        $slots = [];
        if (is_array($schemaSlots)) {
            foreach ($schemaSlots as $name) {
                $slots[(string) $name] = $this->renderBlocks($children, (string) $name, $preview, $blockId);
            }
        }
        foreach ($children as $child) {
            $name = (string) ($child['slot'] ?? 'content');
            if (!array_key_exists($name, $slots)) {
                $slots[$name] = $this->renderBlocks($children, $name, $preview, $blockId);
            }
        }

        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $variants = self::variantChoices($type, $data);
        foreach ($variants as $group) {
            $data['variant_' . $group['name']] = $group['value'];
        }
        $data['variant_class'] = implode(' ', array_map(
            static fn(array $g): string => 'v-' . $g['name'] . '-' . $g['value'],
            $variants
        ));
        $data = $this->prepareData($type, $data, $preview);
        $data = $this->filterBlockData($data, $type, $blockId, $slot, $preview);
        $data['_slots'] = $slots;

        $templateHtml = $this->promoteHtmlFields((string) ($type['html'] ?? ''), $type, $preview, array_keys(BlockOptions::fieldColors($data)));
        $inner = $this->interpolator->render($templateHtml, $data);
        $filteredInner = PluginHooks::filter(PluginHooks::BLOCK_HTML, $inner, [
            'preview' => $preview,
            'block' => [
                'id' => $blockId,
                'slug' => (string) ($type['slug'] ?? ''),
                'slot' => $slot,
            ],
        ]);
        if (is_string($filteredInner)) {
            $inner = $filteredInner;
        }
        $wrap = BlockOptions::wrapper($blockId, $data, $this->extrasFor($blockId));
        if ($wrap !== null) {
            $inner = $wrap['open'] . $inner . '</div>';
        }
        if (!$preview || self::$viewOnly) {
            return $inner;
        }

        $id = htmlspecialchars((string) $blockId, ENT_QUOTES, 'UTF-8');
        $slug = htmlspecialchars((string) ($type['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
        $parentAttr = htmlspecialchars((string) $parentId, ENT_QUOTES, 'UTF-8');
        $slotAttr = htmlspecialchars($slot, ENT_QUOTES, 'UTF-8');
        $tools = ['variants' => $variants, 'image' => false];
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (($field['type'] ?? '') === 'image') {
                $tools['image'] = true;
                break;
            }
        }
        $toolsAttr = htmlspecialchars((string) json_encode($tools, JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
        $nameAttr = htmlspecialchars((string) ($type['name'] ?? $type['slug'] ?? ''), ENT_QUOTES, 'UTF-8');
        return '<div class="sneeze-block" draggable="true" data-sneeze-block="' . $id
            . '" data-sneeze-name="' . $nameAttr
            . '" data-sneeze-tools="' . $toolsAttr
            . '" data-sneeze-type="' . $slug
            . '" data-sneeze-parent="' . $parentAttr
            . '" data-sneeze-slot="' . $slotAttr
            . '" data-sneeze-index="' . $index . '">' . $inner . '</div>';
    }

    /**
     * A Global section block: the section's blocks rendered plainly in place. The preview
     * wraps them in one selectable block (so the page's own block can be moved or removed)
     * with a label; the section itself is edited by opening it from the inspector.
     *
     * @param array<string, mixed> $block
     * @param array<string, mixed> $type
     */
    private function renderGlobalReference(array $block, array $type, bool $preview, int|string $parentId, string $slot, int $index): string
    {
        $blockId = $block['id'] ?? 0;
        $section = $block['_global'] ?? null;
        $inner = '';
        foreach ($block['children'] ?? [] as $i => $child) {
            $inner .= $this->renderBlock($child, false, 0, 'content', $i);
        }
        $data = is_array($block['data'] ?? null) ? $block['data'] : [];
        $wrap = BlockOptions::wrapper($blockId, $data, $this->extrasFor($blockId));
        if ($wrap !== null) {
            $inner = $wrap['open'] . $inner . '</div>';
        }
        if (!$preview || self::$viewOnly) {
            return $inner;
        }

        $e = static fn(string $value): string => htmlspecialchars($value, ENT_QUOTES, 'UTF-8');
        $label = $section === null ? 'Global section not found' : 'Global section: ' . $section['name'];
        $tools = $e((string) json_encode(['variants' => [], 'image' => false, 'global' => $section['id'] ?? 0], JSON_UNESCAPED_UNICODE));
        return '<div class="sneeze-block sneeze-global" draggable="true" data-sneeze-block="' . $e((string) $blockId)
            . '" data-sneeze-name="Global section'
            . '" data-sneeze-tools="' . $tools
            . '" data-sneeze-type="' . $e((string) $type['slug'])
            . '" data-sneeze-parent="' . $e((string) $parentId)
            . '" data-sneeze-slot="' . $e($slot)
            . '" data-sneeze-index="' . $index . '">'
            . '<span class="sneeze-global__tag">' . $e($label) . '</span>' . $inner . '</div>';
    }

    /**
     * Variant groups a block type offers (schema.variants) with the value chosen for this
     * block (data._variants), falling back to the first option. A stale or unknown choice
     * also falls back, so removing an option never breaks a page.
     *
     * @return list<array{name: string, label: string, value: string, options: list<array{value: string, label: string}>}>
     */
    public static function variantChoices(array $type, array $data): array
    {
        $chosen = is_array($data['_variants'] ?? null) ? $data['_variants'] : [];
        $out = [];
        foreach ($type['schema']['variants'] ?? [] as $group) {
            $name = (string) ($group['name'] ?? '');
            if (!preg_match('/^[a-z0-9_-]+$/i', $name) || !is_array($group['options'] ?? null)) {
                continue;
            }
            $options = [];
            foreach ($group['options'] as $option) {
                $value = (string) ($option['value'] ?? '');
                if (preg_match('/^[a-z0-9_-]+$/i', $value)) {
                    $options[] = ['value' => $value, 'label' => (string) ($option['label'] ?? $value)];
                }
            }
            if ($options === []) {
                continue;
            }
            $values = array_column($options, 'value');
            $value = (string) ($chosen[$name] ?? '');
            $out[] = [
                'name' => $name,
                'label' => (string) ($group['label'] ?? $name),
                'value' => in_array($value, $values, true) ? $value : $values[0],
                'options' => $options,
            ];
        }
        return $out;
    }

    private function prepareData(array $type, array $data, bool $preview = false): array
    {
        // Site details as text: {{site.email}} typed into a field is replaced when the page is published, and a
        // block's own HTML can use {{site.email}}, {{site.phone}} and so on. The studio preview keeps the tokens
        // as typed so inline editing never saves a replaced value.
        if (!$preview) {
            $data = $this->expandSiteTokens($type, $data);
        }
        if (str_contains((string) ($type['html'] ?? ''), 'site.')) {
            $data['site'] = [
                'title' => (string) Config::get('site_title', 'Sneeze'),
                'web_base' => Config::siteWebBase(),
                'year' => date('Y'),
            ] + SiteDetails::tokens();
        }
        if (($type['slug'] ?? '') === 'heading') {
            $level = strtolower((string) ($data['level'] ?? 'h2'));
            if (!in_array($level, ['h1', 'h2', 'h3', 'h4'], true)) {
                $level = 'h2';
            }
            $text = htmlspecialchars((string) ($data['text'] ?? ''), ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if ($preview) {
                $text = '<span class="sneeze-editable" contenteditable="true" data-sneeze-field="text">' . $text . '</span>';
            }
            $hc = BlockOptions::fieldColors($data)['text'] ?? null;
            if ($hc !== null) {
                $text = '<span class="sz-fc" style="color:' . htmlspecialchars($hc, ENT_QUOTES, 'UTF-8') . '">' . $text . '</span>';
            }
            $data['heading_html'] = '<' . $level . '>' . $text . '</' . $level . '>';
        }
        if (in_array($type['slug'] ?? '', ['form', 'contact'], true)) {
            $data = array_merge($data, FormBlock::context($data, $preview));
        }
        $data = array_merge($data, CoreBlocks::context((string) ($type['slug'] ?? ''), $data));
        if (($type['slug'] ?? '') === 'contact' && !$preview) {
            // A Contact section with no details of its own shows the ones set once in Site details.
            $details = SiteDetails::tokens();
            foreach (['email', 'phone', 'address'] as $key) {
                if (trim((string) ($data[$key] ?? '')) === '') {
                    $data[$key] = (string) $details[$key];
                }
            }
        }
        if (($type['slug'] ?? '') === 'spacer' && empty($data['height'])) {
            $data['height'] = 48;
        }
        $plainText = $data;
        if ($preview) {
            $data = $this->wrapEditableFields($type, $data);
        }
        return $this->applyFieldColors($type, $data, $plainText, $preview);
    }

    /**
     * Replace {{site.*}} tokens in a block's text fields. Rich text and HTML fields get the value escaped.
     *
     * @param array<string, mixed> $type
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    private function expandSiteTokens(array $type, array $data): array
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            $name = is_array($field) ? (string) ($field['name'] ?? '') : '';
            if ($name === '' || !is_string($data[$name] ?? null) || !str_contains($data[$name], '{{site.')) {
                continue;
            }
            $data[$name] = SiteDetails::expand($data[$name], in_array($field['type'] ?? 'text', ['richtext', 'html'], true));
        }
        return $data;
    }

    /** Wraps fields that have a color (data._design.fields) so each can be colored on its own. */
    private function applyFieldColors(array $type, array $data, array $plain, bool $preview): array
    {
        $colors = BlockOptions::fieldColors($data);
        if ($colors === []) {
            return $data;
        }
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        foreach ($type['schema']['fields'] ?? [] as $field) {
            $name = is_array($field) ? (string) ($field['name'] ?? '') : '';
            $kind = (string) ($field['type'] ?? 'text');
            if (!isset($colors[$name]) || !in_array($kind, ['text', 'textarea', 'richtext'], true)) {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            if (!self::fieldInContent((string) ($type['html'] ?? ''), $name)) {
                continue;
            }
            $style = ' class="sz-fc" style="color:' . $esc($colors[$name]) . '"';
            if ($kind === 'text') {
                $inner = $preview ? (string) $data[$name] : $esc((string) ($plain[$name] ?? ''));
                $data[$name] = '<span' . $style . '>' . $inner . '</span>';
            } else {
                $data[$name] = '<div' . $style . '>' . (string) ($data[$name] ?? '') . '</div>';
            }
        }
        return $data;
    }

    /** True when a template prints the field as content, not inside an attribute. */
    private static function fieldInContent(string $html, string $name): bool
    {
        $tag = '\{\{\{?\s*' . preg_quote($name, '/') . '\s*\}?\}\}';
        if (preg_match('/=\s*["\'][^"\'<>]*' . $tag . '/', $html)) {
            return false;
        }
        return (bool) preg_match('/' . $tag . '/', $html);
    }

    private function wrapEditableFields(array $type, array $data): array
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $kind = (string) ($field['type'] ?? 'text');
            if ($name === '' || !in_array($kind, ['text', 'textarea', 'richtext'], true)) {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            $raw = (string) ($data[$name] ?? '');
            if ($kind === 'richtext' || $kind === 'textarea') {
                $data[$name] = '<div class="sneeze-editable sneeze-editable--rich" contenteditable="true" data-sneeze-field="'
                    . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '" data-sneeze-rich="1">' . $raw . '</div>';
            } else {
                $data[$name] = '<span class="sneeze-editable" contenteditable="true" data-sneeze-field="'
                    . htmlspecialchars($name, ENT_QUOTES, 'UTF-8') . '">'
                    . htmlspecialchars($raw, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8') . '</span>';
            }
        }
        return $data;
    }

    /**
     * Textarea fields store HTML, so publish and preview print them raw.
     * Preview also prints plain text fields raw so the editable wrapper is not escaped.
     * An existing triple-brace tag is left unchanged.
     */
    private function promoteHtmlFields(string $html, array $type, bool $preview, array $colored = []): string
    {
        foreach ($type['schema']['fields'] ?? [] as $field) {
            if (!is_array($field)) {
                continue;
            }
            $name = (string) ($field['name'] ?? '');
            $kind = (string) ($field['type'] ?? 'text');
            if ($name === '') {
                continue;
            }
            if (($type['slug'] ?? '') === 'heading' && $name === 'text') {
                continue;
            }
            if ($kind !== 'textarea' && !($preview && $kind === 'text') && !in_array($name, $colored, true)) {
                continue;
            }
            $pattern = '/(?<!\{)\{\{\s*' . preg_quote($name, '/') . '\s*\}\}(?!\})/';
            $html = preg_replace($pattern, '{{{' . $name . '}}}', $html) ?? $html;
        }
        return $html;
    }

    private string $sharedCssPrefix = '';
    private string $sharedJsPrefix = '';

    private function collectAssets(array $template, array $blocks, array $page, bool $preview = false): array
    {
        $disabledSheets = array_fill_keys(PageRepository::idList($page['disabled_stylesheet_ids'] ?? []), true);
        $disabledScripts = array_fill_keys(PageRepository::idList($page['disabled_script_ids'] ?? []), true);

        $cssParts = [DesignRepository::tokensToCss(Fonts::applyToTokens(DesignRepository::tokens()))];
        if ($blocks !== []) {
            $cssParts[] = "/* block tokens */\n" . BlockStyle::tokensCss() . "\n" . BlockStyle::baseCss();
        }
        $fontFaces = Fonts::css($preview);
        if ($fontFaces !== '') {
            array_unshift($cssParts, $fontFaces);
        }
        foreach (DesignRepository::stylesheets() as $sheet) {
            $id = (int) ($sheet['id'] ?? 0);
            if (isset($disabledSheets[$id])) {
                continue;
            }
            if ((int) $sheet['enabled'] === 1 && trim((string) $sheet['css']) !== '') {
                $cssParts[] = "/* {$sheet['name']} */\n" . $sheet['css'];
            }
        }
        // What every page gets from the design alone: the part "Shared files" can move to a file of its own.
        $this->sharedCssPrefix = implode("\n\n", array_filter($cssParts));
        if (trim((string) $template['css']) !== '') {
            $cssParts[] = "/* template */\n" . $template['css'];
        }

        $jsHead = [];
        $jsFoot = [];
        foreach (DesignRepository::scripts() as $script) {
            $id = (int) ($script['id'] ?? 0);
            if (isset($disabledScripts[$id])) {
                continue;
            }
            if ((int) $script['enabled'] !== 1 || trim((string) $script['js']) === '') {
                continue;
            }
            $chunk = "/* {$script['name']} */\n" . $script['js'];
            if (($script['placement'] ?? 'footer') === 'head') {
                $jsHead[] = $chunk;
            } else {
                $jsFoot[] = $chunk;
            }
        }
        $sharedHead = trim(implode("\n\n", $jsHead));
        $sharedFoot = implode("\n\n", $jsFoot);
        $this->sharedJsPrefix = $sharedHead !== '' && trim($sharedFoot) !== '' ? $sharedHead . "\n" . $sharedFoot : $sharedHead . $sharedFoot;
        if (trim((string) $template['js']) !== '') {
            $jsFoot[] = "/* template */\n" . $template['js'];
        }

        $seenTypes = [];
        $assetLinks = ['css' => [], 'js' => []];
        $optionCss = [];
        $usesAnim = false;
        $use = ['sections' => $this->onePageSections, 'share' => false, 'sched' => false, 'video' => false, 'titles' => false, 'bgm' => false];
        $walk = function (array $nodes) use (&$walk, &$seenTypes, &$cssParts, &$jsFoot, &$optionCss, &$usesAnim, &$use, &$assetLinks, $preview): void {
            foreach ($nodes as $block) {
                $wrap = BlockOptions::wrapper($block['id'] ?? 0, is_array($block['data'] ?? null) ? $block['data'] : [], $this->extrasFor($block['id'] ?? 0));
                if ($wrap !== null) {
                    $optionCss[] = $wrap['css'];
                    $usesAnim = $usesAnim || $wrap['anim'];
                    foreach (['share', 'sched', 'video', 'titles' => 'title', 'bgm'] as $to => $from) {
                        $use[is_int($to) ? $from : $to] = $use[is_int($to) ? $from : $to] || $wrap[$from];
                    }
                }
                $type = $block['block_type'] ?? null;
                if ($type) {
                    $id = (int) ($type['id'] ?? 0);
                    if ($id && !isset($seenTypes[$id])) {
                        $seenTypes[$id] = true;
                        if (!empty($type['schema']['assets'])) {
                            $files = PluginBlockTypes::assetsFor($type, $preview);
                            array_push($assetLinks['css'], ...$files['css']);
                            array_push($assetLinks['js'], ...$files['js']);
                            if ($files['inline_css'] !== '') {
                                $cssParts[] = "/* block: {$type['slug']} (file) */\n" . $files['inline_css'];
                            }
                            if ($files['inline_js'] !== '') {
                                $jsFoot[] = "/* block: {$type['slug']} (file) */\n" . $files['inline_js'];
                            }
                        }
                        if (trim((string) ($type['css'] ?? '')) !== '') {
                            $cssParts[] = "/* block: {$type['slug']} */\n" . $type['css'];
                        }
                        if (trim((string) ($type['js'] ?? '')) !== '') {
                            $jsFoot[] = "/* block: {$type['slug']} */\n" . $type['js'];
                        }
                    }
                }
                if (!empty($block['children']) && is_array($block['children'])) {
                    $walk($block['children']);
                }
            }
        };
        $walk($blocks);
        if ($optionCss !== []) {
            $cssParts[] = "/* block options */\n" . BlockOptions::baseCss() . "\n" . implode('', $optionCss);
            if ($usesAnim) {
                $jsFoot[] = BlockOptions::animJs();
            }
        }

        $one = OnePage::settings();
        $scripted = !$this->curPreview;
        $use['titles'] = $use['titles'] && !empty($one['hash_title']);
        $onePageCss = OnePage::css($one, $scripted);
        if ($use['share'] || $use['bgm'] || $use['sched']) {
            $onePageCss .= OnePage::blockCss();
        }
        if ($onePageCss !== '') {
            $cssParts[] = "/* one-page extras */\n" . $onePageCss;
        }
        if ($scripted) {
            $any = array_filter([
                !empty($one['back_to_top']), !empty($one['progress_bar']), !empty($one['shrink_header']),
                !empty($one['dot_nav']) && $use['sections'] !== [], $use['share'], $use['sched'], $use['video'], $use['titles'],
            ]);
            if ($any !== []) {
                $jsFoot[] = "/* one-page extras */\n" . OnePage::js($one, $use);
            }
        }
        // Preset header/footer styles go after template and block CSS so
        // page CSS can still override them.
        array_push($cssParts, ...$this->chromeCss);
        array_push($jsFoot, ...$this->chromeJs);

        if (trim((string) ($page['custom_css'] ?? '')) !== '') {
            $cssParts[] = "/* page */\n" . $page['custom_css'];
        }
        if (trim((string) ($page['custom_js'] ?? '')) !== '') {
            $jsFoot[] = "/* page */\n" . $page['custom_js'];
        }

        return [
            'css' => implode("\n\n", array_filter($cssParts)),
            'jsHead' => implode("\n\n", $jsHead),
            'jsFoot' => implode("\n\n", $jsFoot),
            'links' => $assetLinks,
        ];
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    private function filterContext(array $context, array $page, bool $preview, string $subject = 'page'): array
    {
        $next = PluginHooks::filter(PluginHooks::COMPILE_CONTEXT, $context, [
            'page' => $page,
            'preview' => $preview,
            'subject' => $subject,
        ]);
        return is_array($next) ? $next : $context;
    }

    /**
     * @param array<int, mixed> $blocks
     * @param array<string, mixed> $page
     * @return array<int, mixed>
     */
    private function filterBlocks(array $blocks, array $page, bool $preview): array
    {
        $this->currentPage = $page;
        $next = PluginHooks::filter(PluginHooks::COMPILE_BLOCKS, $blocks, [
            'page' => $page,
            'preview' => $preview,
        ]);
        return is_array($next) ? $next : $blocks;
    }

    /**
     * @param array<string, mixed> $page
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     */
    /**
     * @param array<string, mixed>|null $meta interpolated page context; when given, social and indexing
     *        tags the template does not already contain are added to <head>
     */
    private function sealDocument(
        string $html,
        array $page,
        array $assets,
        bool $preview,
        bool $previewChrome,
        ?array $meta = null,
        string $forceLang = '',
        bool $coreHeadTags = true
    ): string {
        $html = Toc::apply($html, $preview);
        [$html, $assets] = FormModal::apply($html, $assets, $preview, OnePage::settings());
        [$html, $assets] = PrintStyles::apply($html, $assets, $preview);
        [$html, $assets] = SiteExtras::apply($html, $assets, $preview, OnePage::settings());
        $html = Maintenance::apply($html, $preview);
        $base = ['page' => $page, 'preview' => $preview];
        $nextAssets = PluginHooks::filter(PluginHooks::COMPILE_ASSETS, $assets, $base + ['html' => $html]);
        if (
            is_array($nextAssets)
            && isset($nextAssets['css'], $nextAssets['jsHead'], $nextAssets['jsFoot'])
            && is_string($nextAssets['css'])
            && is_string($nextAssets['jsHead'])
            && is_string($nextAssets['jsFoot'])
        ) {
            $assets = array_merge($assets, $nextAssets);
        }
        $html = $this->inject($html, $assets['css'], $assets['jsHead'], $assets['jsFoot'], $preview, is_array($assets['links'] ?? null) ? $assets['links'] : []);
        $html = MediaStore::applyToDocument($html, $preview, (string) ($page['slug'] ?? 'index'));
        if ($forceLang !== '') {
            $html = $this->setHtmlLang($html, $forceLang);
        } elseif (Languages::enabled() && !empty($page['id'])) {
            $html = $this->setHtmlLang($html, Languages::pageLang($page));
        }
        if ($meta !== null) {
            $html = $this->injectHeadMeta($html, $meta, $preview, $coreHeadTags);
        }
        if ($previewChrome && !self::$viewOnly) {
            $html = $this->injectPreviewChrome($html);
        }
        $next = PluginHooks::filter(PluginHooks::COMPILE_HTML, $html, $base);
        $html = is_string($next) ? $next : $html;
        return !$preview && SiteSpeed::stored()['minify_html'] ? Minifier::html($html) : $html;
    }

    /** Set the lang attribute on <html> to the page's language. */
    private function setHtmlLang(string $html, string $lang): string
    {
        if ($lang === '' || !preg_match('/<html\b[^>]*>/i', $html, $m)) {
            return $html;
        }
        $tag = $m[0];
        $new = preg_match('/\blang\s*=/i', $tag)
            ? preg_replace('/\blang\s*=\s*("[^"]*"|\'[^\']*\'|[^\s>]+)/i', 'lang="' . $lang . '"', $tag, 1)
            : preg_replace('/<html\b/i', '<html lang="' . $lang . '"', $tag, 1);
        return $new === null ? $html : substr_replace($html, $new, (int) strpos($html, $tag), strlen($tag));
    }

    /** og:locale from a language code: "nb" -> nb_NO, "en-gb" -> en_GB. Codes with no known region are left out. */
    public static function ogLocale(string $lang): string
    {
        $lang = strtolower(str_replace('_', '-', trim($lang)));
        if (preg_match('/^([a-z]{2,3})-([a-z]{2})$/', $lang, $m)) {
            return $m[1] . '_' . strtoupper($m[2]);
        }
        $regions = [
            'en' => 'US', 'nb' => 'NO', 'no' => 'NO', 'nn' => 'NO', 'sv' => 'SE', 'da' => 'DK', 'fi' => 'FI', 'de' => 'DE',
            'fr' => 'FR', 'es' => 'ES', 'it' => 'IT', 'nl' => 'NL', 'pt' => 'PT', 'pl' => 'PL', 'is' => 'IS', 'cs' => 'CZ',
            'ja' => 'JP', 'zh' => 'CN', 'ko' => 'KR', 'ru' => 'RU', 'ar' => 'AR', 'tr' => 'TR', 'el' => 'GR', 'hu' => 'HU',
        ];
        $base = explode('-', $lang)[0];
        if ($base === 'no') {
            $base = 'nb';
        }
        return isset($regions[$base]) ? $base . '_' . $regions[$lang === 'no' ? 'nb' : $base] : '';
    }

    /**
     * Add robots, canonical, Open Graph and Twitter tags to <head>. Runs after the media rewrite so
     * og:image is never inlined as a data URI. A tag the template already outputs is left alone.
     *
     * @param array<string, mixed> $meta
     */
    private function injectHeadMeta(string $html, array $meta, bool $preview, bool $core = true): string
    {
        if (stripos($html, '</head>') === false) {
            return $html;
        }
        $has = static fn (string $attr, string $value): bool => preg_match(
            '/<(?:meta|link)\b[^>]*\b' . $attr . '\s*=\s*["\']?' . preg_quote($value, '/') . '["\'\s>]/i',
            $html
        ) === 1;
        $esc = static fn (string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');

        $canonical = (string) ($meta['canonical'] ?? '');
        $origin = preg_match('#^(https?://[^/?\#]+)#i', $canonical, $m) ? $m[1] : '';
        $title = (string) ($meta['og_title'] ?? '');
        $description = trim((string) ($meta['seo_description'] ?? ''));
        $image = MediaStore::shareUrl((string) ($meta['og_image'] ?? ''), $preview, $origin);
        $size = $image !== '' ? MediaStore::shareSize((string) ($meta['og_image'] ?? '')) : null;
        $imageAlt = $image !== '' ? trim((string) ($meta['og_image_alt'] ?? '')) : '';
        if ($image === '' && !$preview && $core) {
            // No sharing image of its own: use the card made at publish time (OgCard), when there is one.
            $card = OgCard::url((string) ($meta['slug'] ?? ''), $origin !== '' ? $origin : SiteFiles::siteUrl());
            if ($card !== '') {
                $image = $card;
                $size = ['width' => OgCard::W, 'height' => OgCard::H];
                $imageAlt = $title;
            }
        }
        $siteName = trim((string) ($meta['site_name'] ?? ''));
        $htmlLang = preg_match('/<html\b[^>]*\blang\s*=\s*["\']?([A-Za-z0-9-]+)/i', $html, $lm) ? $lm[1] : '';
        $locale = $htmlLang !== '' ? self::ogLocale($htmlLang) : '';
        $lang = $htmlLang;

        $tags = [];
        if (!$core) {
            // Only the head.tags filter below adds tags.
            $canonical = '';
            $meta['alternates'] = [];
            $title = $description = $image = $imageAlt = $siteName = $locale = '';
            $size = null;
            $meta['noindex'] = false;
        }
        if (!empty($meta['noindex']) && !$has('name', 'robots')) {
            $tags[] = '<meta name="robots" content="noindex">';
        }
        if ($canonical !== '' && !$has('rel', 'canonical')) {
            $tags[] = '<link rel="canonical" href="' . $esc($canonical) . '">';
        }
        // hreflang needs full addresses, so it waits until the site address is known.
        if (!empty($meta['alternates']) && preg_match('/<link\b[^>]*\bhreflang\s*=/i', $html) !== 1) {
            foreach ($meta['alternates'] as $alt) {
                $href = SiteFiles::absolute((string) $alt['path']);
                if (preg_match('#^https?://#i', $href)) {
                    $tags[] = '<link rel="alternate" hreflang="' . $esc((string) $alt['hreflang']) . '" href="' . $esc($href) . '">';
                }
            }
        }
        $og = [
            'og:type' => trim((string) ($meta['og_type'] ?? '')) ?: 'website',
            'og:title' => $title,
            'og:description' => $description,
            'og:url' => $canonical,
            'og:image' => $image,
            'og:image:width' => $size !== null ? (string) $size['width'] : '',
            'og:image:height' => $size !== null ? (string) $size['height'] : '',
            'og:image:alt' => $imageAlt,
            'og:site_name' => $siteName,
            'og:locale' => $locale,
        ];
        if (!$core) {
            $og = [];
        }
        foreach ($og as $property => $value) {
            if ($value !== '' && !$has('property', $property)) {
                $tags[] = '<meta property="' . $property . '" content="' . $esc($value) . '">';
            }
        }
        $twitter = [
            'twitter:card' => $image !== '' ? 'summary_large_image' : 'summary',
            'twitter:title' => $title,
            'twitter:description' => $description,
            'twitter:image' => $image,
            'twitter:image:alt' => $imageAlt,
        ];
        if (!$core) {
            $twitter = [];
        }
        foreach ($twitter as $name => $value) {
            if ($value !== '' && !$has('name', $name)) {
                $tags[] = '<meta name="' . $name . '" content="' . $esc($value) . '">';
            }
        }
        if ($core) {
            $tags = array_merge($tags, Fonts::preloadTags($preview), DiscoveryFiles::headTags($meta, $preview), SiteIcon::headTags($preview), SiteSpeed::headTags($html, $preview));
            if (!$preview) {
                $tags = array_merge($tags, StructuredData::tags(StructuredData::nodes($meta, $lang, $image, $html)));
            }
        }
        $filteredTags = PluginHooks::filter(PluginHooks::HEAD_TAGS, $tags, ['preview' => $preview, 'meta' => $meta]);
        if (is_array($filteredTags)) {
            $tags = array_values(array_filter($filteredTags, static fn ($t): bool => is_string($t) && $t !== ''));
        }
        if ($tags === []) {
            return $html;
        }
        // Before the first inline <style>/<script> in <head>, so styles stay last in the head.
        $headEnd = (int) stripos($html, '</head>');
        $at = $headEnd;
        if (preg_match('/<(?:style|script)\b/i', $html, $m, PREG_OFFSET_CAPTURE) && $m[0][1] < $headEnd) {
            $at = (int) $m[0][1];
        }
        return substr($html, 0, $at) . implode("\n", $tags) . "\n" . substr($html, $at);
    }

    /**
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @return array{css: string, jsHead: string, jsFoot: string}
     */
    private function compileLanguages(string $html, array $assets): array
    {
        if (str_contains($html, 'data-sz-search')) {
            $assets['css'] .= "\n\n/* search */\n" . SiteSearch::css();
            $assets['jsFoot'] .= "\n\n/* search */\n" . SiteSearch::js();
        }
        $tool = ToolchainRepository::settings();
        if (!empty($tool['typescript'])) {
            $assets['jsHead'] = TypeScriptCompiler::compile($assets['jsHead']);
            $assets['jsFoot'] = TypeScriptCompiler::compile($assets['jsFoot']);
        }
        if (!empty($tool['tailwind'])) {
            $assets['css'] = TailwindCompiler::compile($assets['css'], $html, $tool);
        }
        return $assets;
    }

    /** @param array{css?: list<string>, js?: list<string>} $links files that pages link instead of inlining (plugin block type assets) */
    private function inject(string $html, string $css, string $jsHead, string $jsFoot, bool $preview, array $links = []): string
    {
        $html = str_replace(['<!-- sneeze:css -->', '<!-- sneeze:js -->'], '', $html);

        $css = trim($css);
        // All JS runs after parse: head-placement first, then footer. Inline scripts
        // cannot use defer/async (invalid without src) so they belong before </body>.
        $js = trim($jsHead);
        $foot = trim($jsFoot);
        if ($js !== '' && $foot !== '') {
            $js .= "\n" . $foot;
        } elseif ($js === '') {
            $js = $foot;
        }

        // "Shared files": the design's part of the CSS and JS goes to files every page links to.
        $cssLink = '';
        $jsLink = '';
        if (!$preview && SharedAssets::enabled()) {
            try {
                if ($css !== '' && ($split = SharedAssets::split($css, $this->sharedCssPrefix)) !== null) {
                    $cssLink = '<link rel="stylesheet" href="' . htmlspecialchars(Compiler::absoluteUrl(SharedAssets::store('css', Minifier::css($split['shared']))), ENT_QUOTES, 'UTF-8') . '">';
                    $css = $split['rest'];
                }
                if ($js !== '' && ($split = SharedAssets::split($js, $this->sharedJsPrefix)) !== null) {
                    $jsLink = '<script src="' . htmlspecialchars(Compiler::absoluteUrl(SharedAssets::store('js', Minifier::js($split['shared']))), ENT_QUOTES, 'UTF-8') . '"></script>';
                    $js = $split['rest'];
                }
            } catch (RuntimeException) {
                // The folder is not writable: keep everything inline.
                $cssLink = $jsLink = '';
            }
        }

        if (!$preview) {
            if ($css !== '') {
                $css = Minifier::css($css);
            }
            if ($js !== '') {
                $js = Minifier::js($js);
            }
        }

        foreach (array_unique($links['css'] ?? []) as $href) {
            $cssLink .= '<link rel="stylesheet" href="' . htmlspecialchars($href, ENT_QUOTES, 'UTF-8') . '">';
        }
        foreach (array_unique($links['js'] ?? []) as $src) {
            $jsLink .= '<script src="' . htmlspecialchars($src, ENT_QUOTES, 'UTF-8') . '" defer></script>';
        }
        if ($css !== '' || $cssLink !== '') {
            $style = $cssLink . ($css !== '' ? '<style>' . Minifier::escapeInline($css, 'style') . '</style>' : '');
            if (preg_match('/<\/head>/i', $html)) {
                $html = preg_replace('/<\/head>/i', $style . "\n</head>", $html, 1) ?? ($html . $style);
            } else {
                $html = $style . $html;
            }
        }

        if ($js !== '' || $jsLink !== '') {
            $script = $jsLink . ($js !== '' ? '<script>' . Minifier::escapeInline($js, 'script') . '</script>' : '');
            if (preg_match('/<\/body>/i', $html)) {
                $html = preg_replace('/<\/body>/i', $script . "\n</body>", $html, 1) ?? ($html . $script);
            } else {
                $html .= $script;
            }
        }

        return $this->normalizeHtml($html);
    }

    private function normalizeHtml(string $html): string
    {
        $html = preg_replace('/\s+(class|id|style|title)="\s*"/i', '', $html) ?? $html;

        $html = preg_replace_callback('/<img\b([^>]*)>/i', static function (array $m): string {
            $attrs = $m[1];
            if (preg_match('/\balt\s*=/i', $attrs)) {
                return '<img' . $attrs . '>';
            }
            return '<img alt=""' . $attrs . '>';
        }, $html) ?? $html;

        if (!preg_match('/^\s*<!DOCTYPE html>/i', $html)) {
            $html = "<!DOCTYPE html>\n" . ltrim($html);
        }

        $html = preg_replace("/[ \t]+$/m", '', $html) ?? $html;
        $html = preg_replace("/\n{3,}/", "\n\n", $html) ?? $html;
        return rtrim($html) . "\n";
    }

    private function injectPreviewChrome(string $html): string
    {
        $chrome = <<<'HTML'
<style>
.sneeze-block { position: relative; outline: 1px solid transparent; cursor: grab; min-height: 1.75rem; }
.sneeze-block.is-hover { outline: 1px dashed #d04c4c; outline-offset: 2px; }
.sneeze-block.is-selected { outline: 2px solid #d04c4c; outline-offset: 2px; }
.sneeze-a11y-hit { outline: 3px solid #f5a623 !important; outline-offset: 3px; box-shadow: 0 0 0 6px rgba(245,166,35,.35); transition: box-shadow .3s; }
.sneeze-block.is-hover::after, .sneeze-block.is-selected::after {
  content: attr(data-sneeze-name); position: absolute; left: 0; top: 0; z-index: 45; transform: translateY(-100%);
  padding: 1px 7px; border-radius: 4px 4px 0 0; background: #d04c4c; color: #fff; pointer-events: none;
  font: 600 11px/1.5 system-ui, sans-serif; white-space: nowrap;
}
.sneeze-block.is-hover:not(.is-selected)::after { opacity: .8; }
.sneeze-block.sneeze-global.is-hover::after, .sneeze-block.sneeze-global.is-selected::after { content: none; }
.sneeze-block.is-dragging { opacity: .45; }
.sneeze-global { min-height: 2rem; }
.sneeze-global__tag { position: absolute; z-index: 5; top: 0; left: 0; padding: 2px 8px; font: 600 11px/1.4 system-ui, sans-serif; color: #fff; background: #5b3fd0; border-radius: 0 0 6px 0; opacity: .9; pointer-events: none; }
.sneeze-dropzone {
  border: 1px dashed rgba(208,76,76,.45);
  color: #8f3333;
  border-radius: 12px;
  padding: 1rem;
  text-align: center;
  font: 600 13px system-ui, sans-serif;
  background: rgba(208,76,76,.06);
  margin: .35rem 0;
  min-height: 1.5rem;
  transition: background .15s, padding .15s, border-color .15s;
}
.sneeze-dropzone--slim {
  padding: 0;
  min-height: 8px;
  border-color: transparent;
  background: transparent;
  color: transparent;
  font-size: 0;
  margin: 0;
}
.sneeze-dropzone.is-over,
.sneeze-dropzone--slim.is-over {
  border-color: rgba(208,76,76,.7);
  background: rgba(208,76,76,.14);
  padding: .65rem;
  min-height: 1.5rem;
  color: #8f3333;
  font-size: 12px;
}
/* While a block is dragged, every drop zone opens up so valid targets are obvious (opaque chips read on light and dark pages). */
.sneeze-dragging .sneeze-dropzone {
  display: block; box-sizing: border-box; min-height: 40px; padding: .55rem; margin: .35rem 0;
  border: 2px dashed #d04c4c; border-radius: 10px; background: #fff1f1; color: #8f3333;
  font: 600 12px/1.4 system-ui, sans-serif; text-align: center;
}
.sneeze-dragging .sneeze-dropzone--slim::before { top: -18px; bottom: -18px; }
.sneeze-dragging .sneeze-dropzone.is-over { background: #d04c4c; border-style: solid; color: #fff; min-height: 52px; }
.sneeze-dragging .sneeze-add { display: none !important; }
@media (prefers-reduced-motion: reduce) { .sneeze-dropzone { transition: none !important; } }
.sneeze-editable {
  outline: 1px dashed transparent;
  border-radius: 2px;
  min-width: .75em;
  cursor: text;
}
.sneeze-editable:hover,
.sneeze-editable:focus {
  outline-color: rgba(208,76,76,.55);
  background: rgba(208,76,76,.06);
}
.sneeze-editable--rich { display: block; }
.sneeze-block .sz-hide-mobile, .sneeze-block .sz-hide-desktop { display: block !important; opacity: .4; }
.sneeze-block .sz-anim-fade, .sneeze-block .sz-anim-slide { opacity: 1 !important; transform: none !important; }
.sneeze-bar {
  position: absolute; top: 6px; right: 6px; z-index: 50;
  width: max-content; max-width: min(calc(100vw - 24px), calc(100% - 8rem));
  display: flex; gap: 4px; align-items: center; flex-wrap: wrap; justify-content: flex-end;
  padding: 4px; border-radius: 10px; background: #2a2438; color: #fff;
  font: 600 12px system-ui, sans-serif; cursor: default; box-shadow: 0 4px 16px rgba(0,0,0,.25);
}
.sneeze-bar select, .sneeze-bar button {
  font: inherit; color: #fff; background: rgba(255,255,255,.12); border: 0;
  border-radius: 6px; padding: 4px 8px; cursor: pointer;
}
.sneeze-bar select option { color: #2a2438; }
.sneeze-bar select { max-width: 11rem; text-overflow: ellipsis; }
.sneeze-bar__styles { display: none; gap: 4px; flex-wrap: wrap; }
.sneeze-bar.is-open .sneeze-bar__styles { display: flex; flex-basis: 100%; }
.sneeze-bar button { white-space: nowrap; }
.sneeze-file-over { outline: 3px dashed #d04c4c !important; outline-offset: -3px; background-image: linear-gradient(rgba(208,76,76,.12), rgba(208,76,76,.12)); }
.sneeze-bar button:hover, .sneeze-bar select:hover { background: rgba(255,255,255,.24); }
.sneeze-dropzone--slim { position: relative; }
/* Inside a grid or flex slot a slim zone would take a cell / flex slot and shift the real blocks, so it leaves the flow; the wide empty-slot zone spans all columns. */
.sneeze-dropzone--out { position: absolute; width: 0; height: 0; min-height: 0; padding: 0; overflow: visible; }
.sneeze-dropzone:not(.sneeze-dropzone--slim) { grid-column: 1 / -1; }
.sneeze-dragging .sneeze-dropzone--out { position: relative; width: auto; height: auto; grid-column: 1 / -1; }
.sneeze-dropzone--slim::before { content: ""; position: absolute; left: 0; right: 0; top: -6px; bottom: -6px; }
.sneeze-add {
  display: none; position: absolute; left: 50%; top: 50%; transform: translate(-50%, -50%); z-index: 60;
  white-space: nowrap; border: 0; border-radius: 999px; padding: 5px 14px; cursor: pointer;
  font: 600 12px system-ui, sans-serif; color: #fff; background: #d04c4c; box-shadow: 0 2px 10px rgba(0,0,0,.25);
}
.sneeze-dropzone--slim:hover .sneeze-add, .sneeze-add:focus { display: block; }
.sneeze-dropzone:not(.sneeze-dropzone--slim) .sneeze-add { display: inline-block; position: static; transform: none; margin-left: .5rem; }
.sneeze-dropzone[data-sneeze-parent]:not([data-sneeze-parent="0"]):not(.sneeze-dropzone--slim) { cursor: pointer; }
.sneeze-pad {
  position: absolute; left: 50%; transform: translateX(-50%); z-index: 55;
  width: 48px; height: 8px; border-radius: 4px; background: #d04c4c; opacity: .85; cursor: ns-resize;
}
.sneeze-pad--top { top: 0; }
.sneeze-pad--bottom { bottom: 0; }
.sneeze-pad--margin { background: #e8a33d; width: 32px; }
.sneeze-pad--margin.sneeze-pad--top { top: -8px; }
.sneeze-pad--margin.sneeze-pad--bottom { bottom: -8px; }
.sneeze-pad-tip {
  position: absolute; left: 50%; transform: translateX(-50%); z-index: 56; padding: 2px 6px; border-radius: 6px;
  background: #2a2438; color: #fff; font: 600 11px system-ui, sans-serif; pointer-events: none;
}
.sneeze-guides {
  position: fixed; top: 0; bottom: 0; left: 50%; transform: translateX(-50%); z-index: 40; pointer-events: none;
  width: min(var(--width-wrap, 1100px), 100%);
  background-image: repeating-linear-gradient(to right, rgba(208,76,76,.10) 0, rgba(208,76,76,.10) calc((100% - 176px) / 12), transparent calc((100% - 176px) / 12), transparent calc((100% - 176px) / 12 + 16px));
}
</style>
<script>
(function () {
  var dragId = null;
  function select(id) {
    document.querySelectorAll(".sneeze-block.is-selected").forEach(function (el) {
      el.classList.remove("is-selected");
    });
    removeBar();
    if (!id) return;
    var target = document.querySelector('[data-sneeze-block="' + id + '"]');
    if (target) {
      target.classList.add("is-selected");
      buildBar(target);
      target.scrollIntoView({ block: "nearest", behavior: "smooth" });
    }
  }
  var bar = null;
  var barBlock = null;
  function post(msg) { parent.postMessage(msg, "*"); }
  function pick(id) {
    select(id);
    post({ type: "sneeze:select", id: id });
  }
  var hovered = null;
  function setHover(el) {
    if (hovered === el) return;
    if (hovered) hovered.classList.remove("is-hover");
    hovered = el;
    if (el) el.classList.add("is-hover");
  }
  document.addEventListener("mouseover", function (e) {
    if (e.target.closest && e.target.closest(".sneeze-bar, .sneeze-pad")) return;
    setHover(e.target.closest ? e.target.closest("[data-sneeze-block]") : null);
  }, true);
  document.addEventListener("mouseleave", function () { setHover(null); });
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:hover") return;
    setHover(e.data.id ? document.querySelector('[data-sneeze-block="' + String(e.data.id) + '"]') : null);
  });
  function removeBar() {
    document.querySelectorAll(".sneeze-pad, .sneeze-pad-tip").forEach(function (el) {
      el.parentNode.removeChild(el);
    });
    if (bar && bar.parentNode) bar.parentNode.removeChild(bar);
    bar = null;
    barBlock = null;
  }
  function buildBar(block) {
    removeBar();
    var tools = {};
    try { tools = JSON.parse(block.getAttribute("data-sneeze-tools") || "{}"); } catch (x) { tools = {}; }
    var id = block.getAttribute("data-sneeze-block");
    bar = document.createElement("div");
    bar.className = "sneeze-bar";
    bar.setAttribute("contenteditable", "false");
    var styles = document.createElement("span");
    styles.className = "sneeze-bar__styles";
    (tools.variants || []).forEach(function (group) {
      var sel = document.createElement("select");
      sel.title = group.label;
      sel.setAttribute("aria-label", group.label);
      group.options.forEach(function (o) {
        var opt = document.createElement("option");
        opt.value = o.value;
        opt.textContent = group.label + ": " + o.label;
        if (o.value === group.value) opt.selected = true;
        sel.appendChild(opt);
      });
      sel.addEventListener("change", function () {
        post({ type: "sneeze:variant", id: id, name: group.name, value: sel.value });
      });
      styles.appendChild(sel);
    });
    if ((tools.variants || []).length) {
      var styleBtn = document.createElement("button");
      styleBtn.type = "button";
      styleBtn.textContent = "Style";
      styleBtn.title = "Show style options for this block";
      styleBtn.setAttribute("aria-label", "Style options");
      styleBtn.addEventListener("click", function (e) {
        e.stopPropagation();
        bar.classList.toggle("is-open");
      });
      bar.appendChild(styleBtn);
      bar.appendChild(styles);
    }
    var outer = block.parentElement && block.parentElement.closest("[data-sneeze-block]");
    if (outer) {
      var up = document.createElement("button");
      up.type = "button";
      up.textContent = "\u21B0 " + (outer.getAttribute("data-sneeze-name") || "Parent");
      up.title = "Select the containing block (Esc)";
      up.setAttribute("aria-label", "Select parent block");
      up.addEventListener("click", function (e) {
        e.stopPropagation();
        pick(outer.getAttribute("data-sneeze-block"));
      });
      bar.appendChild(up);
    }
    [
      tools.global ? ["Edit", "edit-global", "Edit global section"] : null,
      tools.image ? ["Image", "image", "Change image"] : null,
      ["\u2191", "up", "Move up"],
      ["\u2193", "down", "Move down"],
      ["\u29C9", "duplicate", "Duplicate"],
      ["\u2715", "remove", "Remove"]
    ].forEach(function (def) {
      if (!def) return;
      var b = document.createElement("button");
      b.type = "button";
      b.textContent = def[0];
      b.title = def[2];
      b.setAttribute("aria-label", def[2]);
      b.addEventListener("click", function (e) {
        e.stopPropagation();
        post({ type: "sneeze:action", id: id, action: def[1] });
      });
      bar.appendChild(b);
    });
    bar.addEventListener("mousedown", function () {
      block.setAttribute("draggable", "false");
    });
    document.addEventListener("mouseup", function () {
      block.setAttribute("draggable", "true");
    }, { once: true });
    block.appendChild(bar);
    var room = block.getBoundingClientRect().top;
    if (room > bar.offsetHeight + 28) {
      bar.style.top = "auto";
      bar.style.bottom = "calc(100% + 6px)";
    }
    if (proMode) addPadHandles(block, id);
    barBlock = block;
  }
  document.querySelectorAll(".sneeze-dropzone").forEach(function (zone) {
    var top = zone.getAttribute("data-sneeze-parent") === "0";
    var btn = document.createElement("button");
    btn.type = "button";
    btn.className = "sneeze-add";
    btn.textContent = top ? "+ Add section" : "+ Add block";
    if (!top && !zone.classList.contains("sneeze-dropzone--slim")) {
      zone.textContent = "Empty: " + String(zone.getAttribute("data-sneeze-slot") || "content").replace(/[-_]+/g, " ");
    }
    btn.addEventListener("click", function (e) {
      e.preventDefault();
      e.stopPropagation();
      post({
        type: "sneeze:add-menu",
        parentId: zone.getAttribute("data-sneeze-parent") || "0",
        slot: zone.getAttribute("data-sneeze-slot") || "content",
        index: Number(zone.getAttribute("data-sneeze-index") || "0")
      });
    });
    zone.appendChild(btn);
    if (zone.classList.contains("sneeze-dropzone--slim") && zone.parentElement) {
      var pd = getComputedStyle(zone.parentElement).display;
      if (pd.indexOf("grid") > -1 || pd.indexOf("flex") > -1) zone.classList.add("sneeze-dropzone--out");
    }
  });
  var wasSelected = false;
  document.addEventListener("mousedown", function (e) {
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    wasSelected = !!(blk && blk.classList.contains("is-selected"));
  }, true);
  document.addEventListener("click", function (e) {
    if (e.target.closest && e.target.closest(".sneeze-bar, .sneeze-add")) return;
    var img = e.target.closest && e.target.closest("img");
    var blk = img && img.closest("[data-sneeze-block]");
    if (blk && wasSelected) {
      post({ type: "sneeze:action", id: blk.getAttribute("data-sneeze-block"), action: "image", src: img.getAttribute("src") || "" });
    }
  }, true);
  var proMode = false;
  var guidesOn = false;
  function cap(side) { return side === "top" ? "Top" : "Bottom"; }
  function addPadHandles(block, id) {
    [["padding", "top"], ["padding", "bottom"], ["margin", "top"], ["margin", "bottom"]].forEach(function (pair) {
      var prop = pair[0], side = pair[1];
      var h = document.createElement("div");
      h.className = "sneeze-pad sneeze-pad--" + side + (prop === "margin" ? " sneeze-pad--margin" : "");
      h.title = "Drag to change " + prop;
      h.setAttribute("contenteditable", "false");
      h.addEventListener("mousedown", function (e) {
        e.preventDefault();
        e.stopPropagation();
        var target = block.querySelector(".sz-b") || block;
        var start = parseFloat(getComputedStyle(target)[prop + cap(side)]) || 0;
        var y0 = e.clientY;
        var value = start;
        var tip = document.createElement("div");
        tip.className = "sneeze-pad-tip";
        tip.style[side] = "12px";
        block.appendChild(tip);
        function move(ev) {
          var d = ev.clientY - y0;
          value = Math.max(0, Math.round((side === "top" ? start + d : start - d) / 4) * 4);
          target.style[prop + cap(side)] = value + "px";
          tip.textContent = value + "px";
        }
        function up() {
          document.removeEventListener("mousemove", move, true);
          document.removeEventListener("mouseup", up, true);
          if (tip.parentNode) tip.parentNode.removeChild(tip);
          post({ type: "sneeze:padding", id: id, prop: prop, side: side, value: value });
        }
        document.addEventListener("mousemove", move, true);
        document.addEventListener("mouseup", up, true);
      });
      block.appendChild(h);
    });
  }
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:flags") return;
    proMode = e.data.mode === "pro";
    guidesOn = !!e.data.guides;
    var g = document.querySelector(".sneeze-guides");
    if (guidesOn && !g) {
      g = document.createElement("div");
      g.className = "sneeze-guides";
      document.body.appendChild(g);
    } else if (!guidesOn && g) {
      g.parentNode.removeChild(g);
    }
    if (barBlock) buildBar(barBlock);
  });
  document.addEventListener("keydown", function (e) {
    var editing = !!(e.target.closest && e.target.closest('[contenteditable="true"]'));
    var k = String(e.key || "").toLowerCase();
    if (k === "escape" && !editing && barBlock) {
      var outer = barBlock.parentElement && barBlock.parentElement.closest("[data-sneeze-block]");
      if (outer) { e.preventDefault(); pick(outer.getAttribute("data-sneeze-block")); }
      return;
    }
    var mod = e.ctrlKey || e.metaKey;
    var relevant = (mod && (k === "s" || (!editing && (k === "z" || k === "y" || k === "d")))) ||
      (!editing && (k === "delete" || (e.altKey && (k === "arrowup" || k === "arrowdown" || k === "m"))));
    if (!relevant) return;
    e.preventDefault();
    post({ type: "sneeze:key", key: e.key, ctrlKey: e.ctrlKey, metaKey: e.metaKey, altKey: e.altKey, shiftKey: e.shiftKey, editing: editing });
  }, true);
  function clearOver() {
    document.querySelectorAll(".sneeze-dropzone.is-over").forEach(function (el) {
      el.classList.remove("is-over");
    });
  }
  function emitEdit(fieldEl) {
    var block = fieldEl.closest("[data-sneeze-block]");
    if (!block) return;
    var rich = fieldEl.getAttribute("data-sneeze-rich") === "1";
    parent.postMessage({
      type: "sneeze:edit",
      id: block.getAttribute("data-sneeze-block"),
      field: fieldEl.getAttribute("data-sneeze-field"),
      value: rich ? fieldEl.innerHTML : (fieldEl.textContent || "")
    }, "*");
  }
  document.addEventListener("click", function (e) {
    if (e.target.closest(".sneeze-bar, .sneeze-add")) return;
    var field = e.target.closest(".sneeze-editable");
    if (field) {
      e.stopPropagation();
      var block = field.closest("[data-sneeze-block]");
      if (block) {
        var id = block.getAttribute("data-sneeze-block");
        select(id);
        parent.postMessage({ type: "sneeze:select", id: id }, "*");
      }
      return;
    }
    var el = e.target.closest("[data-sneeze-block]");
    if (!el) return;
    e.preventDefault();
    e.stopPropagation();
    var id = el.getAttribute("data-sneeze-block");
    select(id);
    parent.postMessage({ type: "sneeze:select", id: id }, "*");
  }, true);
  document.addEventListener("focusin", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    var block = field.closest("[data-sneeze-block]");
    if (block) block.setAttribute("draggable", "false");
  }, true);
  document.addEventListener("focusout", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    var block = field.closest("[data-sneeze-block]");
    if (block) block.setAttribute("draggable", "true");
    emitEdit(field);
  }, true);
  document.addEventListener("input", function (e) {
    var field = e.target.closest(".sneeze-editable");
    if (!field) return;
    emitEdit(field);
  }, true);
  document.addEventListener("dragstart", function (e) {
    var block = e.target.closest("[data-sneeze-block]");
    if (!block || e.target.closest(".sneeze-editable")) {
      e.preventDefault();
      return;
    }
    dragId = block.getAttribute("data-sneeze-block");
    block.classList.add("is-dragging");
    e.dataTransfer.effectAllowed = "move";
    e.dataTransfer.setData("application/x-sneeze-block", dragId);
    e.dataTransfer.setData("text/plain", dragId);
  }, true);
  function editingNow(e) {
    if (e.target && e.target.closest && e.target.closest('[contenteditable="true"]')) return true;
    var sel = window.getSelection && window.getSelection();
    return !!(sel && !sel.isCollapsed && String(sel).length);
  }
  ["copy", "cut"].forEach(function (name) {
    document.addEventListener(name, function (e) {
      if (editingNow(e) || !e.clipboardData) return;
      var api = null;
      try { api = parent.sneezeClipboard; } catch (x) { api = null; }
      var text = api && api.copy(name === "cut");
      if (!text) return;
      e.clipboardData.setData("text/plain", text);
      e.preventDefault();
    }, true);
  });
  document.addEventListener("paste", function (e) {
    if (editingNow(e) || !e.clipboardData) return;
    var text = e.clipboardData.getData("text/plain");
    if (!text || text.indexOf("sneeze-blocks") < 0) return;
    e.preventDefault();
    post({ type: "sneeze:paste", text: text });
  }, true);
  function hasFiles(e) {
    var t = e.dataTransfer && e.dataTransfer.types;
    return !!t && Array.prototype.indexOf.call(t, "Files") >= 0;
  }
  var fileOver = null;
  function clearFileOver() {
    if (fileOver) fileOver.classList.remove("sneeze-file-over");
    fileOver = null;
  }
  document.addEventListener("dragover", function (e) {
    if (!hasFiles(e)) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    e.dataTransfer.dropEffect = "copy";
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    if (blk === fileOver) return;
    clearFileOver();
    if (blk) { blk.classList.add("sneeze-file-over"); fileOver = blk; }
  }, true);
  document.addEventListener("dragleave", function (e) {
    if (hasFiles(e) && !e.relatedTarget) clearFileOver();
  }, true);
  document.addEventListener("drop", function (e) {
    if (!hasFiles(e)) return;
    e.preventDefault();
    e.stopImmediatePropagation();
    clearFileOver();
    var files = Array.prototype.slice.call(e.dataTransfer.files || []);
    if (!files.length) return;
    var blk = e.target.closest && e.target.closest("[data-sneeze-block]");
    var img = e.target.closest && e.target.closest("img");
    post({
      type: "sneeze:drop-files",
      id: blk ? blk.getAttribute("data-sneeze-block") : "",
      src: img ? (img.getAttribute("src") || "") : "",
      files: files
    });
  }, true);
  document.addEventListener("dragend", function () {
    document.querySelectorAll(".sneeze-block.is-dragging").forEach(function (el) {
      el.classList.remove("is-dragging");
    });
    setDragging(false);
    dragId = null;
  }, true);
  var activeZone = null;
  function isBlockDrag(e) {
    var t = e.dataTransfer && e.dataTransfer.types;
    if (!t) return false;
    return Array.prototype.indexOf.call(t, "application/x-sneeze-type") >= 0 ||
      Array.prototype.indexOf.call(t, "application/x-sneeze-block") >= 0;
  }
  function setDragging(on) {
    document.documentElement.classList.toggle("sneeze-dragging", on);
    if (!on) { clearOver(); activeZone = null; }
  }
  /* Generous hit area: the zone under the pointer, else the nearest one within 56px vertically. */
  function nearestZone(e) {
    var direct = e.target.closest && e.target.closest(".sneeze-dropzone");
    if (direct) return direct;
    var best = null, bestD = 56;
    document.querySelectorAll(".sneeze-dropzone").forEach(function (z) {
      var r = z.getBoundingClientRect();
      var d = e.clientY < r.top ? r.top - e.clientY : (e.clientY > r.bottom ? e.clientY - r.bottom : 0);
      if (d < bestD) { bestD = d; best = z; }
    });
    return best;
  }
  document.addEventListener("dragenter", function (e) {
    if (isBlockDrag(e)) setDragging(true);
  }, true);
  document.addEventListener("dragover", function (e) {
    if (!isBlockDrag(e) && !e.target.closest(".sneeze-dropzone")) return;
    setDragging(true);
    var zone = nearestZone(e);
    if (!zone) { clearOver(); activeZone = null; return; }
    e.preventDefault();
    e.dataTransfer.dropEffect = e.dataTransfer.types.indexOf("application/x-sneeze-type") >= 0 ? "copy" : "move";
    if (zone !== activeZone) {
      clearOver();
      zone.classList.add("is-over");
      activeZone = zone;
    }
  }, true);
  document.addEventListener("dragleave", function (e) {
    if (!e.relatedTarget) setDragging(false);
  }, true);
  document.addEventListener("drop", function (e) {
    var zone = activeZone || e.target.closest(".sneeze-dropzone");
    setDragging(false);
    if (!zone) return;
    e.preventDefault();
    clearOver();
    var parentId = zone.getAttribute("data-sneeze-parent") || "0";
    var slot = zone.getAttribute("data-sneeze-slot") || "content";
    var index = Number(zone.getAttribute("data-sneeze-index") || "0");
    var typeId = e.dataTransfer.getData("application/x-sneeze-type");
    if (typeId) {
      parent.postMessage({
        type: "sneeze:add",
        typeId: typeId,
        parentId: parentId,
        slot: slot,
        index: index
      }, "*");
      return;
    }
    var id = e.dataTransfer.getData("application/x-sneeze-block") || dragId;
    if (!id) return;
    parent.postMessage({
      type: "sneeze:drop",
      id: id,
      parentId: parentId,
      slot: slot,
      index: index
    }, "*");
  }, true);
  var flashed = null;
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:locate") return;
    var block = document.querySelector('[data-sneeze-block="' + String(e.data.id || "") + '"]');
    if (!block) return;
    var parts = String(e.data.locator || "").split(":");
    var el = parts[0] ? Array.prototype.filter.call(block.getElementsByTagName(parts[0]), function (n) {
      return !n.closest(".sneeze-bar, .sneeze-pad");
    })[parseInt(parts[1], 10) || 0] : null;
    el = el || block;
    if (flashed) flashed.classList.remove("sneeze-a11y-hit");
    flashed = el;
    el.classList.add("sneeze-a11y-hit");
    el.scrollIntoView({ block: "center", behavior: "smooth" });
    setTimeout(function () { el.classList.remove("sneeze-a11y-hit"); }, 4000);
  });
  window.addEventListener("message", function (e) {
    if (!e.data || e.data.type !== "sneeze:highlight") return;
    select(String(e.data.id || ""));
  });
})();
</script>
HTML;
        if (preg_match('/<\/body>/i', $html)) {
            return preg_replace('/<\/body>/i', $chrome . "\n</body>", $html, 1) ?? ($html . $chrome);
        }
        return $html . $chrome;
    }
}
