<?php

declare(strict_types=1);

/**
 * One-page site extras: optional, off by default, and loaded only when switched on.
 *
 * Site-wide switches live in the chrome layout JSON under "onepage" (Design → Header & footer):
 *   back_to_top, progress_bar, dot_nav, shrink_header, alternate, share_links, hash_title (bool)
 *   reveal ('' | 'fade' | 'slide' | 'zoom')
 *   contact_button (label; empty = off), contact_form (form id; empty = first form on the page): floating button that opens a form
 *
 * Alternating colors, reveal, share links and hash titles apply to the home page's "Show in menu"
 * sections (top-level blocks flagged for the menu). Everything that moves respects prefers-reduced-motion.
 * The script is left out of the Studio preview so the editor stays still.
 */
final class OnePage
{
    public const REVEALS = ['fade', 'slide', 'zoom'];

    /** @return array<string, mixed> */
    public static function defaults(): array
    {
        return [
            'privacy_site' => false,
            'back_to_top' => false,
            'progress_bar' => false,
            'dot_nav' => false,
            'shrink_header' => false,
            'alternate' => false,
            'share_links' => false,
            'hash_title' => false,
            'reveal' => '',
            'contact_button' => '',
            'contact_form' => '',
            'announcement' => '',
            'announcement_url' => '',
            'announcement_until' => '',
            'theme_toggle' => '',
        ];
    }

    /** @return array<string, mixed> */
    public static function normalize(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];
        $out = self::defaults();
        foreach ($out as $key => $default) {
            if (is_bool($default)) {
                $out[$key] = filter_var($raw[$key] ?? false, FILTER_VALIDATE_BOOLEAN);
            }
        }
        // Floating contact button: its label (empty = off) and the form it opens (empty = the first form on the page).
        $out['contact_button'] = self::label($raw['contact_button'] ?? '');
        $out['contact_form'] = trim((string) ($raw['contact_form'] ?? '')) === '' ? '' : FormBlock::formId((string) $raw['contact_form']);
        $out['announcement'] = self::label2($raw['announcement'] ?? '', 200);
        $url = trim(is_scalar($raw['announcement_url'] ?? null) ? (string) $raw['announcement_url'] : '');
        $out['announcement_url'] = preg_match('~^(https?://|/|#|mailto:|tel:)~i', $url) === 1 ? substr($url, 0, 500) : '';
        $out['announcement_until'] = ContentBlocks::isoDate((string) ($raw['announcement_until'] ?? ''));
        $out['theme_toggle'] = in_array($raw['theme_toggle'] ?? '', SiteExtras::THEMES, true) ? (string) $raw['theme_toggle'] : '';
        $out['reveal'] = in_array($raw['reveal'] ?? '', self::REVEALS, true) ? (string) $raw['reveal'] : '';
        return $out;
    }

    private static function label2(mixed $v, int $max): string
    {
        $v = trim(is_scalar($v) ? (string) $v : '');
        return function_exists('mb_substr') ? mb_substr($v, 0, $max) : substr($v, 0, $max);
    }

    private static function label(mixed $v): string
    {
        $v = trim(is_scalar($v) ? (string) $v : '');
        return function_exists('mb_substr') ? mb_substr($v, 0, 60) : substr($v, 0, 60);
    }

    /** @return array<string, mixed> */
    public static function settings(): array
    {
        return DesignRepository::chrome()['layout']['onepage'] ?? self::defaults();
    }

    /**
     * Sections for the dot navigation: the menu's same-page #links.
     *
     * @param array<int, array<string, mixed>> $nav
     * @return list<array{a: string, l: string}>
     */
    public static function sectionsFromNav(array $nav): array
    {
        $out = [];
        foreach ($nav as $item) {
            $url = (string) ($item['url'] ?? '');
            if (!empty($item['section']) && str_starts_with($url, '#') && strlen($url) > 1) {
                $out[] = ['a' => substr($url, 1), 'l' => (string) ($item['label'] ?? '')];
            }
        }
        return $out;
    }

    /**
     * Every anchor a block tree defines (explicit, or made for a menu or share link), in order.
     *
     * @param array<int, array<string, mixed>> $tree
     * @return list<string>
     */
    public static function anchors(array $tree): array
    {
        $out = [];
        $walk = static function (array $nodes) use (&$walk, &$out): void {
            foreach ($nodes as $block) {
                $settings = BlockOptions::cleanSettings(is_array($block['data'] ?? null) ? ($block['data']['_settings'] ?? null) : null);
                if (isset($settings['anchor'])) {
                    $out[] = $settings['anchor'];
                } elseif (!empty($settings['menu']) || !empty($settings['share'])) {
                    $out[] = BlockOptions::autoAnchor($block['id'] ?? 0, $settings);
                }
                if (!empty($block['children']) && is_array($block['children'])) {
                    $walk($block['children']);
                }
            }
        };
        $walk($tree);
        return $out;
    }

    /**
     * Anchors used more than once on a page, case-insensitively (the browser jumps to the first one).
     *
     * @param array<int, array<string, mixed>> $tree
     * @return list<string>
     */
    public static function duplicateAnchors(array $tree): array
    {
        $seen = [];
        $dupes = [];
        foreach (self::anchors($tree) as $anchor) {
            $key = strtolower($anchor);
            if (isset($seen[$key])) {
                $dupes[$key] = $anchor;
            }
            $seen[$key] = true;
        }
        return array_values($dupes);
    }

    public static function css(array $s, bool $scripted): string
    {
        $css = '';
        if (!empty($s['alternate'])) {
            $css .= ":where(.sz-alt:not([class*=\"sz-bg-\"])){background:var(--color-cream,#faf7f5)}\n";
        }
        if (!empty($s['progress_bar']) && $scripted) {
            $css .= ".sz-progress{position:fixed;top:0;left:0;right:0;height:3px;z-index:60;background:var(--color-brand,#d04c4c);transform:scaleX(0);transform-origin:0 50%;pointer-events:none}\n";
        }
        if (!empty($s['back_to_top']) && $scripted) {
            $css .= ".sz-top{position:fixed;right:1.25rem;bottom:1.25rem;z-index:50;width:2.75rem;height:2.75rem;border:0;border-radius:50%;background:var(--color-brand,#d04c4c);color:#fff;font-size:1.25rem;line-height:1;cursor:pointer;box-shadow:0 4px 16px rgba(0,0,0,.25);opacity:0;visibility:hidden;transition:opacity .25s,visibility .25s}\n"
                . ".sz-top.is-visible{opacity:1;visibility:visible}\n"
                . ".sz-top:focus-visible{outline:3px solid currentColor;outline-offset:3px}\n";
        }
        if (!empty($s['shrink_header']) && $scripted) {
            $css .= "[data-sz-header]{position:sticky;top:0;transition:box-shadow .25s}\n"
                . "[data-sz-header] .sz-hd__bar,[data-sz-header] .sz-hd__logo img{transition:min-height .25s,height .25s}\n"
                . "[data-sz-header].is-shrunk{box-shadow:0 2px 14px rgba(0,0,0,.22)}\n"
                . "[data-sz-header].is-shrunk .sz-hd__bar{min-height:48px}\n"
                . "[data-sz-header].is-shrunk .sz-hd__logo{font-size:1.1rem}\n"
                . "[data-sz-header].is-shrunk .sz-hd__logo img{height:28px}\n"
                . "@media (prefers-reduced-motion:reduce){[data-sz-header],[data-sz-header] .sz-hd__bar,[data-sz-header] .sz-hd__logo img{transition:none}}\n";
        }
        if (!empty($s['dot_nav']) && $scripted) {
            $css .= ".sz-dots{position:fixed;right:1rem;top:50%;transform:translateY(-50%);z-index:40;display:flex;flex-direction:column;gap:.7rem}\n"
                . ".sz-dots a{display:block;width:.7rem;height:.7rem;border-radius:50%;border:2px solid var(--color-brand,#d04c4c);background:transparent;box-sizing:border-box;transition:background .2s,transform .2s}\n"
                . ".sz-dots a:hover,.sz-dots a.is-active{background:var(--color-brand,#d04c4c);transform:scale(1.25)}\n"
                . ".sz-dots a:focus-visible{outline:3px solid currentColor;outline-offset:3px}\n"
                . "@media (max-width:760px){.sz-dots{display:none}}\n"
                . "@media (prefers-reduced-motion:reduce){.sz-dots a{transition:none}}\n";
        }
        return $css;
    }

    /** Share button and background layer rules, added once when a block uses them. */
    public static function blockCss(): string
    {
        return <<<'CSS'
.sz-bgm{position:relative;isolation:isolate;overflow:hidden}
.sz-bgm__layer{position:absolute;inset:0;z-index:-1}
.sz-bgm__media{display:block;width:100%;height:100%;object-fit:cover}
.sz-bgm--light,.sz-bgm--light :is(h1,h2,h3,h4,h5,h6,p,li,blockquote,figcaption){color:#fff}
.sz-bgm :is(.hero,.hero.v-style-dark){background:transparent}
.sz-share-host{position:relative}
.sz-share{position:absolute;top:.75rem;right:.75rem;z-index:2;width:2rem;height:2rem;border:1px solid currentColor;border-radius:50%;background:rgba(255,255,255,.85);color:#222;font:inherit;font-size:.95rem;line-height:1;cursor:pointer;opacity:.7}
.sz-share:hover,.sz-share:focus-visible{opacity:1}
.sz-share-note{position:fixed;left:50%;bottom:1.5rem;transform:translateX(-50%);z-index:70;padding:.5rem 1rem;border-radius:6px;background:#222;color:#fff;font-size:.9rem}
[data-sz-sched][hidden]{display:none!important}
CSS;
    }

    /**
     * @param array<string, mixed> $s site switches
     * @param array{sections: list<array{a: string, l: string}>, share: bool, sched: bool, video: bool, titles: bool} $use
     */
    public static function js(array $s, array $use): string
    {
        $cfg = [
            'top' => !empty($s['back_to_top']),
            'bar' => !empty($s['progress_bar']),
            'shrink' => !empty($s['shrink_header']),
            'dots' => !empty($s['dot_nav']) ? $use['sections'] : [],
            'share' => $use['share'],
            'sched' => $use['sched'],
            'video' => $use['video'],
            'titles' => $use['titles'],
            'text' => [
                'top' => SiteTexts::get('back_to_top'),
                'copied' => SiteTexts::get('link_copied'),
                'prompt' => SiteTexts::get('copy_link_prompt'),
                'sections' => SiteTexts::get('sections_nav'),
            ],
        ];
        $json = json_encode($cfg, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_HEX_TAG | JSON_HEX_AMP) ?: '{}';
        return '(function(C){' . self::script($cfg) . '})(' . $json . ');';
    }

    /** Only the parts the page needs: each switch that is off adds no code. */
    private static function script(array $cfg): string
    {
        $js = 'var d=document,w=window,root=d.documentElement,hdr=d.querySelector("[data-sz-header]");'
            . 'var reduce=w.matchMedia&&w.matchMedia("(prefers-reduced-motion: reduce)").matches;'
            . 'function el(t,c){var e=d.createElement(t);e.className=c;e.setAttribute("data-sz-float","");return e}'
            . 'var bar=null,top=null,dots=[],titled=[];';
        $update = 'var y=w.scrollY||root.scrollTop,max=root.scrollHeight-w.innerHeight,line=(hdr?hdr.offsetHeight:0)+w.innerHeight*0.25;';
        if ($cfg['bar']) {
            $js .= 'bar=el("div","sz-progress");bar.setAttribute("aria-hidden","true");d.body.appendChild(bar);';
            $update .= 'bar.style.transform="scaleX("+(max>0?Math.min(1,y/max):0)+")";';
        }
        if ($cfg['top']) {
            $js .= 'top=el("button","sz-top");top.type="button";top.setAttribute("aria-label",C.text.top);top.textContent="\u2191";'
                . 'top.addEventListener("click",function(){w.scrollTo({top:0,behavior:reduce?"auto":"smooth"});var t=d.querySelector("a,button");if(t&&t.focus)t.focus({preventScroll:true})});d.body.appendChild(top);';
            $update .= 'top.classList.toggle("is-visible",y>w.innerHeight*0.6);';
        }
        if ($cfg['shrink']) {
            $update .= 'if(hdr){var first=d.querySelector("main > :first-child")||hdr.nextElementSibling,lim=first?first.getBoundingClientRect().bottom+y-hdr.offsetHeight:80;hdr.classList.toggle("is-shrunk",y>Math.max(80,lim))}';
        }
        if ($cfg['dots']) {
            $js .= 'var nav=el("nav","sz-dots");nav.setAttribute("aria-label",C.text.sections);'
                . 'C.dots.forEach(function(s){var t=d.getElementById(s.a);if(!t)return;var a=el("a","");a.href="#"+s.a;a.title=s.l;a.setAttribute("aria-label",s.l);nav.appendChild(a);dots.push({a:a,t:t})});'
                . 'if(dots.length)d.body.appendChild(nav);';
            $update .= 'if(dots.length){var cur=null;dots.forEach(function(x){if(x.t.getBoundingClientRect().top<=line)cur=x});if(max>0&&y>=max-2)cur=dots[dots.length-1];'
                . 'dots.forEach(function(x){var on=x===cur;x.a.classList.toggle("is-active",on);if(on)x.a.setAttribute("aria-current","location");else x.a.removeAttribute("aria-current")})}';
        }
        if ($cfg['sched']) {
            $js .= 'function inWindow(e){var n=Date.now(),f=e.getAttribute("data-sz-from"),u=e.getAttribute("data-sz-until");if(f&&n<Date.parse(f))return false;if(u&&n>Date.parse(u))return false;return true}'
                . '[].forEach.call(d.querySelectorAll("[data-sz-sched]"),function(e){var on=inWindow(e);e.hidden=!on;'
                . 'if(e.id)[].forEach.call(d.querySelectorAll(\'a[href$="#\'+e.id+\'"]\'),function(a){var li=a.closest("li")||a;li.hidden=!on})});';
        }
        if ($cfg['video']) {
            // Background videos: still for reduced motion; on Save-Data or a very slow connection the poster is all that loads;
            // otherwise they play only while on screen.
            $js .= '[].forEach.call(d.querySelectorAll("video.sz-bgm__media"),function(v){var c=navigator.connection||{},slow=!!c.saveData||/(^|-)2g$/.test(c.effectiveType||"");'
                . 'if(reduce||slow){v.removeAttribute("autoplay");v.pause();if(slow&&v.getAttribute("poster")){v.removeAttribute("src");v.load()}return}'
                . 'if("IntersectionObserver" in w)new IntersectionObserver(function(l){l.forEach(function(x){if(x.isIntersecting){var p=v.play();if(p&&p.catch)p.catch(function(){})}else v.pause()})},{threshold:0.1}).observe(v)});';
        }
        if ($cfg['share']) {
            $js .= 'd.addEventListener("click",function(ev){var b=ev.target.closest&&ev.target.closest("[data-sz-share]");if(!b)return;'
                . 'var url=location.origin+location.pathname+location.search+"#"+b.getAttribute("data-sz-share");'
                . 'var done=function(){var n=el("div","sz-share-note");n.setAttribute("role","status");n.textContent=C.text.copied;d.body.appendChild(n);setTimeout(function(){n.remove()},1800)};'
                . 'if(navigator.share&&/Mobi|Android/i.test(navigator.userAgent)){navigator.share({title:d.title,url:url}).catch(function(){});return}'
                . 'if(navigator.clipboard&&navigator.clipboard.writeText)navigator.clipboard.writeText(url).then(done,function(){prompt(C.text.prompt,url)});else prompt(C.text.prompt,url)});';
        }
        if ($cfg['titles']) {
            $js .= 'titled=[].slice.call(d.querySelectorAll("[data-sz-title]"));var baseTitle=d.title,lastKey=null,'
                . 'baseOg=d.querySelector(\'meta[property="og:title"]\'),baseDesc=d.querySelector(\'meta[name="description"]\'),'
                . 'baseOgText=baseOg?baseOg.content:"",baseDescText=baseDesc?baseDesc.content:"";'
                . 'function setTitle(e){var key=e?e.id||"":"";if(key===lastKey)return;lastKey=key;var t=e?e.getAttribute("data-sz-title"):"",ds=e?e.getAttribute("data-sz-desc"):"";'
                . 'd.title=t?t+" \u2013 "+baseTitle:baseTitle;if(baseOg)baseOg.content=t?t:baseOgText;if(baseDesc)baseDesc.content=ds?ds:baseDescText}';
            $update .= 'var c=null;titled.forEach(function(e){if(!e.hidden&&e.getBoundingClientRect().top<=line)c=e});setTitle(c);';
        }
        if ($update === 'var y=w.scrollY||root.scrollTop,max=root.scrollHeight-w.innerHeight,line=(hdr?hdr.offsetHeight:0)+w.innerHeight*0.25;') {
            return $js;
        }
        return $js . 'var tick=false;function update(){tick=false;' . $update . '}'
            . 'function onScroll(){if(tick)return;tick=true;requestAnimationFrame(update)}'
            . 'w.addEventListener("scroll",onScroll,{passive:true});w.addEventListener("resize",onScroll);update();';
    }
}
