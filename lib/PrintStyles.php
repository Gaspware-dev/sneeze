<?php

declare(strict_types=1);

/**
 * Print output. Every published page gets a short print stylesheet (no header, footer, banners or floating
 * buttons; black on white; link addresses after links; no page breaks inside figures, tables and code), and a
 * button or link set to `sz:print` opens the browser's print dialog, which also offers "Save as PDF".
 * Without JavaScript an `sz:print` link does nothing, so pair it with a line telling visitors to use Ctrl+P if that matters.
 * Switch off in Settings → Site files.
 */
final class PrintStyles
{
    public static function enabled(): bool
    {
        return (bool) Config::get(ConfigKeys::PRINT_CSS, true);
    }

    /**
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @return array{0: string, 1: array<string, string>}
     */
    public static function apply(string $html, array $assets, bool $preview): array
    {
        $links = 0;
        $html = preg_replace_callback(
            '/href="sz:print"/i',
            static function () use (&$links, $preview): string {
                $links++;
                return $preview ? 'href="#print"' : 'href="#print" data-sz-print';
            },
            $html
        ) ?? $html;
        if (!$preview && self::enabled()) {
            $assets['css'] = rtrim($assets['css']) . "\n\n/* print */\n" . self::css();
        }
        if ($links > 0 && !$preview) {
            $assets['jsFoot'] = rtrim($assets['jsFoot']) . "\n\n/* print button */\n"
                . 'document.addEventListener("click",function(e){var a=e.target.closest&&e.target.closest("[data-sz-print]");if(a){e.preventDefault();window.print()}});';
        }
        return [$html, $assets];
    }

    public static function css(): string
    {
        return <<<'CSS'
@media print{
[data-sz-float],[data-sz-share],.sz-hd,.sz-ft,.sz-skip,.sz-consent,.sz-toc,.sz-bgm__layer,.sz-dialog,.sz-map__frame,[data-sz-print],video,audio,iframe{display:none!important}
html,body{background:#fff!important;color:#000!important}
body{font-size:12pt;line-height:1.45}
*{box-shadow:none!important;text-shadow:none!important}
.wrap{width:auto!important;max-width:none!important}
a{color:inherit;text-decoration:underline}
a[href^="http"]:not([href*="#"])::after{content:" (" attr(href) ")";font-size:.85em;word-break:break-all}
h1,h2,h3,h4{break-after:avoid}
img,figure,table,pre,blockquote,.sz-card,.sz-plan,.sz-event,.sz-testi,.sz-step{break-inside:avoid}
img{max-width:100%!important}
details>*{display:block!important}
.sz-anim-fade,.sz-anim-slide,.sz-anim-zoom,.sz-st{opacity:1!important;transform:none!important}
}
CSS;
    }
}
