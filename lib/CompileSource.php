<?php

declare(strict_types=1);

/** Page and block-tree resolution: draft overrides, Global section expansion, hydrate, plugin filters, site/page template context. */
final class CompileSource
{
    public function __construct(private CompileContext $ctx)
    {
    }

    public function normalizePageAssetFields(array $page): array
    {
        $page['header_mode'] = PageRepository::normalizeMode($page['header_mode'] ?? 'inherit');
        $page['footer_mode'] = PageRepository::normalizeMode($page['footer_mode'] ?? 'inherit');
        $page['header_html'] = (string) ($page['header_html'] ?? '');
        $page['footer_html'] = (string) ($page['footer_html'] ?? '');
        $page['disabled_stylesheet_ids'] = PageRepository::idList($page['disabled_stylesheet_ids'] ?? []);
        $page['disabled_script_ids'] = PageRepository::idList($page['disabled_script_ids'] ?? []);
        return $page;
    }

    public function hydrateDraftTree(array $tree): array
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
     * @param array<int, mixed> $blocks
     * @param array<string, mixed> $page
     * @return array<int, mixed>
     */
    public function filterBlocks(array $blocks, array $page, bool $preview): array
    {
        $this->ctx->currentPage = $page;
        $next = PluginHooks::filter(PluginHooks::COMPILE_BLOCKS, $blocks, [
            'page' => $page,
            'preview' => $preview,
        ]);
        return is_array($next) ? $next : $blocks;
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
    public function expandGlobals(array $nodes, bool $preview): array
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

    /**
     * Question and answer pairs from the page's Accordion items, as {{#each page.faq}} with question and
     * answer. They become the FAQPage structured data (see StructuredData).
     *
     * @param array<string, mixed> $context
     * @param array<int, mixed> $blocks
     * @return array<string, mixed>
     */
    public function withFaq(array $context, array $blocks): array
    {
        if (isset($context['page']) && is_array($context['page'])) {
            $context['page']['faq'] = StructuredData::faqFromTree($blocks);
            $context['page']['events'] = ContentBlocks::eventsFromTree($blocks);
        }
        return $context;
    }

    /**
     * @param array<string, mixed> $context
     * @param array<string, mixed> $page
     * @return array<string, mixed>
     */
    public function filterContext(array $context, array $page, bool $preview, string $subject = 'page'): array
    {
        $next = PluginHooks::filter(PluginHooks::COMPILE_CONTEXT, $context, [
            'page' => $page,
            'preview' => $preview,
            'subject' => $subject,
        ]);
        return is_array($next) ? $next : $context;
    }

    public function siteContext(array $page): array
    {
        $webBase = Config::siteWebBase();
        $home = $webBase === '/' ? 'index.html' : $webBase . 'index.html';
        $multilingual = Languages::enabled();
        $lang = $multilingual ? Languages::pageLang($page) : '';
        if ($multilingual && !Languages::isDefault($lang)) {
            $langHome = Languages::homePage($lang);
            if ($langHome !== null) {
                $home = Compiler::pageUrl((string) $langHome['slug'], $webBase);
            }
        }
        $pages = [];
        foreach (PageRepository::active() as $item) {
            if (($multilingual && Languages::pageLang($item) !== $lang) || !PageKinds::listed((string) $item['page_kind'], 'nav_picker')) {
                continue;
            }
            $url = Compiler::pageUrl($item['slug'], $webBase);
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
        $siteTitle = (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze');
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
                'url' => Compiler::pageUrl((string) ($page['slug'] ?? 'index'), $webBase),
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

    /**
     * @param array<string, mixed> $spec
     * @return array<string, mixed>
     */
    public function documentTemplate(array $spec): array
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
}
