<?php

declare(strict_types=1);

/** Header/footer chrome: resolves the piece per page mode, renders it and records preset CSS/JS. */
final class CompileChrome
{
    public function __construct(private CompileContext $ctx, private Interpolator $interpolator)
    {
    }

    /**
     * @param array<string, mixed> $context
     */
    public function injectChrome(string $html, array $page, array $context, bool $preview = false): string
    {
        $this->ctx->chromeCss = [];
        $this->ctx->chromeJs = [];
        $this->ctx->curPreview = $preview;
        $this->ctx->onePageSections = OnePage::sectionsFromNav(is_array($context['nav'] ?? null) ? $context['nav'] : []);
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
                $this->ctx->chromeCss[] = "/* section menu */\n" . ChromeLayouts::sectionCss();
                $this->ctx->chromeJs[] = "/* section menu */\n" . ChromeLayouts::sectionJs();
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
                $this->ctx->chromeCss[] = "/* header preset */\n" . ChromeLayouts::headerCss();
                if (str_contains($rendered, 'sz-hd__toggle') || str_contains($rendered, 'sz-nav__group')) {
                    $this->ctx->chromeJs[] = "/* header preset */\n" . ChromeLayouts::headerJs();
                }
            }
        }
        if ($hasFooter) {
            $rendered = $footer !== '' ? $this->interpolator->render($footer, $context) : '';
            $html = str_replace('<!-- sneeze:footer -->', $rendered, $html);
            if ($rendered !== '' && $chrome['footer_preset'] && $inherits((string) ($page['footer_mode'] ?? 'inherit'))) {
                $this->ctx->chromeCss[] = "/* footer preset */\n" . ChromeLayouts::footerCss();
            }
        }
        return $html;
    }

    private function resolveChromePiece(string $mode, string $custom, string $sitewide): string
    {
        return match (PageRepository::normalizeMode($mode)) {
            'none' => '',
            'custom' => $custom,
            default => $sitewide,
        };
    }
}
