<?php

declare(strict_types=1);

/**
 * Two site-wide extras, switched on in Design → Header & footer (stored with the one-page extras):
 *
 * - Announcement bar: one line above the header, with an optional link and last day. Published as plain
 *   HTML; a small script removes it once its last day has passed in the visitor's own date, or after the
 *   visitor dismisses it (remembered in the browser, per message). A bar whose last day has already
 *   passed is left out when the page is published.
 * - Light/dark switch: a small button that sets data-theme on <html>, remembered in the browser and applied
 *   before the page paints. Colours come from the --sz-* tokens; a theme can set --sz-dark-bg, --sz-dark-surface,
 *   --sz-dark-surface-alt, --sz-dark-text, --sz-dark-muted and --sz-dark-border.
 *
 * Neither needs PHP when a visitor loads the page.
 */
final class SiteExtras
{
    public const THEMES = ['auto', 'light', 'dark'];

    /**
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @param array<string, mixed> $onePage OnePage::settings()
     * @return array{0: string, 1: array<string, string>}
     */
    public static function apply(string $html, array $assets, bool $preview, array $onePage): array
    {
        $text = trim((string) ($onePage['announcement'] ?? ''));
        $until = (string) ($onePage['announcement_until'] ?? '');
        $bar = $text !== '' && ($until === '' || $until >= date('Y-m-d')) && stripos($html, 'class="sz-announce"') === false
            && preg_match('/<body\b[^>]*>/i', $html) === 1;
        $theme = (string) ($onePage['theme_toggle'] ?? '');
        $theme = in_array($theme, self::THEMES, true) ? $theme : '';

        if (!empty($onePage['privacy_site']) && stripos($html, 'data-consent-key') === false && preg_match('/<body\b[^>]*>/i', $html) === 1) {
            [$html, $assets] = self::consent($html, $assets, $preview);
        }
        if ($bar) {
            $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            $url = trim((string) ($onePage['announcement_url'] ?? ''));
            $markup = '<div class="sz-announce" data-sz-float role="region" aria-label="' . $e(SiteTexts::get('announce_label')) . '"'
                . ($until !== '' ? ' data-sz-until="' . $e($until) . '"' : '') . ' data-sz-key="' . substr(sha1($text . '|' . $url . '|' . $until), 0, 10) . '">'
                . '<p class="sz-announce__text">' . $e($text)
                . ($url !== '' ? ' <a href="' . $e($url) . '">' . $e(SiteTexts::get('event_more')) . '</a>' : '') . '</p>'
                . (!$preview ? '<button type="button" class="sz-announce__close" hidden aria-label="' . $e(SiteTexts::get('announce_close')) . '">&times;</button>' : '')
                . "</div>\n";
            $html = preg_replace('/(<body\b[^>]*>)/i', '$1' . "\n" . str_replace(['\\', '$'], ['\\\\', '\\$'], $markup), $html, 1) ?? $html;
            $assets['css'] = rtrim($assets['css']) . "\n\n/* announcement bar */\n" . self::announceCss();
            if (!$preview) {
                $assets['jsFoot'] = rtrim($assets['jsFoot']) . "\n\n/* announcement bar */\n" . self::announceJs();
            }
        }
        if ($theme !== '') {
            $assets['css'] = rtrim($assets['css']) . "\n\n/* light/dark */\n" . self::themeCss();
            if (!$preview) {
                $label = json_encode(SiteTexts::get('theme_toggle'), JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP) ?: '""';
                $assets['jsHead'] = rtrim($assets['jsHead']) . "\n\n/* light/dark */\n" . self::themeHeadJs($theme);
                $assets['jsFoot'] = rtrim($assets['jsFoot']) . "\n\n/* light/dark */\n" . self::themeJs($label);
            }
        }
        return [$html, $assets];
    }

    /**
     * Site-wide consent banner (Design → Header & footer → Consent and privacy). Same banner, script and consent
     * gating as the Cookie consent block, on every page that does not already carry that block. It links to the
     * site's privacy page when one exists.
     *
     * @param array{css: string, jsHead: string, jsFoot: string} $assets
     * @return array{0: string, 1: array<string, string>}
     */
    private static function consent(string $html, array $assets, bool $preview): array
    {
        $type = null;
        foreach (CoreBlocks::types() as $candidate) {
            if ($candidate['slug'] === 'cookie-consent') {
                $type = $candidate;
            }
        }
        if ($type === null) {
            return [$html, $assets];
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $policy = '';
        foreach (PageRepository::active() as $page) {
            if (PrivacyChecker::looksLikePrivacyPage($page)) {
                $policy = ' <a href="' . $e(Compiler::pageUrl((string) $page['slug'])) . '">' . $e(SiteTexts::get('consent_policy')) . '</a>';
                break;
            }
        }
        $markup = '<aside class="sz-consent v-position-bar" role="region" aria-label="Cookie consent" data-consent-key="sneeze-consent" hidden>'
            . '<p class="sz-consent__text">' . $e(SiteTexts::get('consent_message')) . $policy . '</p><div class="sz-consent__actions">'
            . '<button type="button" class="sz-btn sz-consent__reject v-style-outline" data-consent="rejected">' . $e(SiteTexts::get('consent_reject')) . '</button>'
            . '<button type="button" class="sz-btn sz-consent__accept" data-consent="accepted">' . $e(SiteTexts::get('consent_accept')) . '</button></div></aside>' . "\n";
        $html = preg_replace('/(<\/body>)/i', str_replace(['\\', '$'], ['\\\\', '\\$'], $markup) . '$1', $html, 1) ?? $html;
        $assets['css'] = rtrim($assets['css']) . "\n\n/* consent banner */\n" . $type['css'];
        if (!$preview) {
            $assets['jsFoot'] = rtrim($assets['jsFoot']) . "\n\n/* consent banner */\n" . $type['js'];
        }
        return [$html, $assets];
    }

    public static function announceCss(): string
    {
        return <<<'CSS'
.sz-announce{position:relative;display:flex;align-items:center;justify-content:center;gap:.75rem;padding:.55rem 2.75rem;background:var(--sz-accent,var(--color-navy,#2a2438));color:var(--sz-on-accent,#fff);font-size:.92rem;text-align:center}
.sz-announce__text{margin:0}
.sz-announce a{color:inherit;font-weight:600;text-decoration:underline}
.sz-announce__close{position:absolute;right:.5rem;top:50%;transform:translateY(-50%);width:2rem;height:2rem;border:0;border-radius:50%;background:transparent;color:inherit;font-size:1.4rem;line-height:1;cursor:pointer}
.sz-announce__close:hover{background:rgba(255,255,255,.18)}
.sz-announce__close:focus-visible,.sz-announce a:focus-visible{outline:2px solid currentColor;outline-offset:2px}
CSS;
    }

    public static function announceJs(): string
    {
        return <<<'JS'
(function () {
  var bar = document.querySelector('.sz-announce');
  if (!bar) return;
  var n = new Date(), today = n.getFullYear() + '-' + ('0' + (n.getMonth() + 1)).slice(-2) + '-' + ('0' + n.getDate()).slice(-2);
  var until = bar.getAttribute('data-sz-until'), key = 'sz-announce-' + bar.getAttribute('data-sz-key');
  if (until && until < today) { bar.remove(); return; }
  try { if (localStorage.getItem(key)) { bar.remove(); return; } } catch (e) {}
  var close = bar.querySelector('.sz-announce__close');
  if (!close) return;
  close.hidden = false;
  close.addEventListener('click', function () {
    try { localStorage.setItem(key, '1'); } catch (e) {}
    bar.remove();
  });
})();
JS;
    }

    public static function themeCss(): string
    {
        return <<<'CSS'
:root[data-theme=dark]{color-scheme:dark;--sz-surface:var(--sz-dark-surface,#1d1927);--sz-surface-alt:var(--sz-dark-surface-alt,#262033);--sz-text:var(--sz-dark-text,#ece8f2);--sz-muted:var(--sz-dark-muted,#b3abc0);--sz-border:var(--sz-dark-border,#3a3348);--sz-shadow:0 4px 24px rgba(0,0,0,.45)}
:root[data-theme=dark] body{background:var(--sz-dark-bg,#15121c);color:var(--sz-text)}
:root[data-theme=dark] .sz-hd--light{--sz-hd-bg:var(--sz-surface);--sz-hd-fg:var(--sz-text);--sz-hd-muted:var(--sz-muted);border-color:var(--sz-border)}
:root[data-theme=dark] .sz-ft{--sz-ft-fg:var(--sz-text);--sz-ft-muted:var(--sz-muted);border-color:var(--sz-border)}
.sz-theme{position:fixed;left:1.25rem;bottom:1.25rem;z-index:50;width:2.75rem;height:2.75rem;border:1px solid var(--sz-border,#ddd);border-radius:50%;background:var(--sz-surface,#fff);color:var(--sz-text,#222);font-size:1.2rem;line-height:1;cursor:pointer;box-shadow:var(--sz-shadow,0 2px 10px rgba(0,0,0,.15))}
.sz-theme:focus-visible{outline:3px solid currentColor;outline-offset:3px}
CSS;
    }

    public static function themeHeadJs(string $default): string
    {
        $d = json_encode($default) ?: '"auto"';
        return '(function(){var m=' . $d . ',t=null;try{t=localStorage.getItem("sz-theme")}catch(e){}'
            . 'if(t!=="light"&&t!=="dark")t=m==="auto"?(window.matchMedia&&matchMedia("(prefers-color-scheme: dark)").matches?"dark":"light"):m;'
            . 'document.documentElement.setAttribute("data-theme",t)})();';
    }

    public static function themeJs(string $labelJson): string
    {
        return '(function(){var r=document.documentElement,b=document.createElement("button");b.type="button";b.className="sz-theme";b.setAttribute("data-sz-float","");b.setAttribute("data-sz-float","");b.setAttribute("aria-label",' . $labelJson . ');'
            . 'function paint(){var dark=r.getAttribute("data-theme")==="dark";b.setAttribute("aria-pressed",dark?"true":"false");b.textContent=dark?"☀":"☾"}'
            . 'b.addEventListener("click",function(){var n=r.getAttribute("data-theme")==="dark"?"light":"dark";r.setAttribute("data-theme",n);try{localStorage.setItem("sz-theme",n)}catch(e){}paint()});'
            . 'paint();document.body.appendChild(b)})();';
    }
}
