<?php

declare(strict_types=1);

/** Document assembly: asset injection, shared files, plugin hooks, language, head meta, preview chrome, HTML normalising. */
final class CompileDocument
{
    public function __construct(private CompileContext $ctx)
    {
    }

    /**
     * @param array<string, mixed> $page
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     */
    /**
     * @param array<string, mixed>|null $meta interpolated page context; when given, social and indexing
     *        tags the template does not already contain are added to <head>
     */
    public function sealDocument(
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
            $html = CompileHead::setHtmlLang($html, $forceLang);
        } elseif (Languages::enabled() && !empty($page['id'])) {
            $html = CompileHead::setHtmlLang($html, Languages::pageLang($page));
        }
        if ($meta !== null) {
            $html = CompileHead::injectHeadMeta($html, $meta, $preview, $coreHeadTags);
        }
        if ($previewChrome && !CompileContext::$viewOnly) {
            $html = CompilePreviewChrome::inject($html);
        }
        $next = PluginHooks::filter(PluginHooks::COMPILE_HTML, $html, $base);
        $html = is_string($next) ? $next : $html;
        return !$preview && SiteSpeed::stored()['minify_html'] ? Minifier::html($html) : $html;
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
                if ($css !== '' && ($split = SharedAssets::split($css, $this->ctx->sharedCssPrefix)) !== null) {
                    $cssLink = '<link rel="stylesheet" href="' . htmlspecialchars(Compiler::absoluteUrl(SharedAssets::store('css', Minifier::css($split['shared']))), ENT_QUOTES, 'UTF-8') . '">';
                    $css = $split['rest'];
                }
                if ($js !== '' && ($split = SharedAssets::split($js, $this->ctx->sharedJsPrefix)) !== null) {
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
}
