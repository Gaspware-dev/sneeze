<?php

declare(strict_types=1);

/** Asset pipeline: collects design, template, block, option and chrome CSS/JS; TypeScript and Tailwind compilation. */
final class CompileAssets
{
    public function __construct(private CompileContext $ctx)
    {
    }

    public function collectAssets(array $template, array $blocks, array $page, bool $preview = false): array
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
        $this->ctx->sharedCssPrefix = implode("\n\n", array_filter($cssParts));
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
        $this->ctx->sharedJsPrefix = $sharedHead !== '' && trim($sharedFoot) !== '' ? $sharedHead . "\n" . $sharedFoot : $sharedHead . $sharedFoot;
        if (trim((string) $template['js']) !== '') {
            $jsFoot[] = "/* template */\n" . $template['js'];
        }

        $seenTypes = [];
        $assetLinks = ['css' => [], 'js' => []];
        $optionCss = [];
        $usesAnim = false;
        $use = ['sections' => $this->ctx->onePageSections, 'share' => false, 'sched' => false, 'video' => false, 'titles' => false, 'bgm' => false];
        $walk = function (array $nodes) use (&$walk, &$seenTypes, &$cssParts, &$jsFoot, &$optionCss, &$usesAnim, &$use, &$assetLinks, $preview): void {
            foreach ($nodes as $block) {
                $wrap = BlockOptions::wrapper($block['id'] ?? 0, is_array($block['data'] ?? null) ? $block['data'] : [], $this->ctx->extrasFor($block['id'] ?? 0));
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
        $scripted = !$this->ctx->curPreview;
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
        array_push($cssParts, ...$this->ctx->chromeCss);
        array_push($jsFoot, ...$this->ctx->chromeJs);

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
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @return array{css: string, jsHead: string, jsFoot: string}
     */
    public function compileLanguages(string $html, array $assets): array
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
}
