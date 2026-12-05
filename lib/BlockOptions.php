<?php

declare(strict_types=1);

/**
 * Per-block Design presets and Settings (the Studio inspector's Design and Settings tabs).
 *
 * Stored on a block as data._design and data._settings. A block with none of them renders
 * exactly as before. One that has any is wrapped in a div carrying the classes, id and
 * attributes, plus a scoped rule for custom values.
 */
final class BlockOptions
{
    public const BACKGROUNDS = ['surface', 'brand', 'dark'];
    public const SPACES = ['compact', 'spacious'];
    public const ALIGNS = ['left', 'center'];
    /** Section width; absent means the normal page width. */
    public const WIDTHS = ['narrow', 'wide'];
    public const ANIMATIONS = ['fade', 'slide', 'zoom'];
    public const BORDER_STYLES = ['solid', 'dashed', 'dotted'];
    public const SHADOWS = ['soft' => '0 4px 24px rgba(0,0,0,.08)', 'strong' => '0 12px 40px rgba(0,0,0,.22)'];
    public const TEXT_SIZES = ['small' => '.9em', 'large' => '1.15em', 'xlarge' => '1.3em'];
    public const BREAKPOINTS = ['desktop' => null, 'tablet' => 1023, 'mobile' => 639];

    /** @return array<string, mixed> */
    public static function cleanDesign(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (['bg' => self::BACKGROUNDS, 'space' => self::SPACES, 'align' => self::ALIGNS, 'width' => self::WIDTHS] as $key => $allowed) {
            if (in_array($raw[$key] ?? '', $allowed, true)) {
                $out[$key] = $raw[$key];
            }
        }
        $style = self::cleanStyle($raw['style'] ?? null);
        if ($style !== []) {
            $out['style'] = $style;
        }
        if (is_array($raw['fields'] ?? null)) {
            foreach ($raw['fields'] as $name => $value) {
                $c = self::cleanColor($value);
                if ($c !== null && preg_match('/^[A-Za-z][A-Za-z0-9_]{0,39}$/', (string) $name)) {
                    $out['fields'][(string) $name] = $c;
                }
            }
        }
        $vars = self::cleanVars($raw['vars'] ?? null);
        if ($vars !== []) {
            $out['vars'] = $vars;
        }
        $bgm = self::cleanBackground($raw['bgm'] ?? null);
        if ($bgm !== []) {
            $out['bgm'] = $bgm;
        }
        $custom = is_array($raw['custom'] ?? null) ? $raw['custom'] : [];
        if (!empty($custom['on'])) {
            $clean = ['on' => true];
            $bg = (string) ($custom['bg'] ?? '');
            if (preg_match('/^#[0-9a-f]{3,8}$/i', $bg) || preg_match('/^rgba?\(\s*[\d.\s,%]+\)$/i', $bg)) {
                $clean['bg'] = $bg;
            }
            foreach (['padding', 'margin'] as $prop) {
                foreach (array_keys(self::BREAKPOINTS) as $bp) {
                    foreach (['top', 'bottom'] as $side) {
                        $value = trim((string) ($custom[$prop][$bp][$side] ?? ''));
                        if (preg_match('/^\d{1,4}(\.\d{1,2})?(px|rem|em|%)?$/', $value)) {
                            $clean[$prop][$bp][$side] = $value;
                        }
                    }
                }
            }
            $out['custom'] = $clean;
        }
        return $out;
    }

    /**
     * Section background: an image, a looping video, a gradient (linear or radial, up to six stops),
     * soft radial glows or a grid/dot pattern, with an optional dark overlay. Colors are #hex, rgb()/rgba()
     * or `token:name`, so a background follows the site's colors when they change.
     *
     * {type: image|video|gradient|glow|pattern, overlay 0-80, light,
     *  image/video: src, poster
     *  gradient: from, to (or stops [{c, p 0-100}]), angle, shape linear|radial, x, y (radial center, %)
     *  glow: base, glows [{c, x, y, s}] (x, y = position %, s = size %)
     *  pattern: base, pattern {kind grid|dots, color, size 8-120, fade}; also allowed on gradient, glow and image}
     *
     * @return array<string, mixed>
     */
    /**
     * Style hook values (data._design.vars): custom property name => colour or length.
     *
     * @return array<string, string>
     */
    public static function cleanVars(mixed $raw): array
    {
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $name => $value) {
            if (!is_string($name) || !preg_match('/^--sz-[a-z0-9-]{1,40}$/', $name) || count($out) >= 24) {
                continue;
            }
            $clean = BlockStyle::cleanHookValue('color', $value) ?? BlockStyle::cleanHookValue('length', $value);
            if ($clean !== null) {
                $out[$name] = $clean;
            }
        }
        return $out;
    }

    public static function cleanBackground(mixed $raw): array
    {
        if (!is_array($raw) || !in_array($raw['type'] ?? '', ['image', 'video', 'gradient', 'glow', 'pattern'], true)) {
            return [];
        }
        $out = ['type' => (string) $raw['type']];
        $pct = static fn(mixed $v, int $d): int => max(0, min(100, is_numeric($v) ? (int) $v : $d));
        if ($out['type'] === 'gradient') {
            $stops = [];
            if (is_array($raw['stops'] ?? null)) {
                foreach (array_slice(array_values($raw['stops']), 0, 6) as $i => $stop) {
                    $c = is_array($stop) ? self::cleanColor($stop['c'] ?? null) : null;
                    if ($c !== null) {
                        $stops[] = ['c' => $c, 'p' => $pct($stop['p'] ?? null, (int) round($i * 100 / 5))];
                    }
                }
            }
            if (count($stops) >= 2) {
                $out['stops'] = $stops;
            } else {
                $from = self::cleanColor($raw['from'] ?? null);
                $to = self::cleanColor($raw['to'] ?? null);
                if ($from === null || $to === null) {
                    return [];
                }
                $out += ['from' => $from, 'to' => $to];
            }
            $out['angle'] = max(0, min(360, (int) ($raw['angle'] ?? 135)));
            if (($raw['shape'] ?? '') === 'radial') {
                $out['shape'] = 'radial';
                $out['x'] = $pct($raw['x'] ?? null, 50);
                $out['y'] = $pct($raw['y'] ?? null, 50);
            }
        } elseif ($out['type'] === 'glow') {
            $glows = [];
            if (is_array($raw['glows'] ?? null)) {
                foreach (array_slice(array_values($raw['glows']), 0, 4) as $g) {
                    $c = is_array($g) ? self::cleanColor($g['c'] ?? null) : null;
                    if ($c !== null) {
                        $glows[] = ['c' => $c, 'x' => $pct($g['x'] ?? null, 50), 'y' => $pct($g['y'] ?? null, 0), 's' => max(10, $pct($g['s'] ?? null, 60))];
                    }
                }
            }
            if ($glows === []) {
                return [];
            }
            $out['glows'] = $glows;
            $out['base'] = self::cleanColor($raw['base'] ?? null) ?? 'token:navy';
        } elseif ($out['type'] === 'pattern') {
            $out['base'] = self::cleanColor($raw['base'] ?? null) ?? 'token:navy';
        } else {
            $src = self::cleanMediaUrl($raw['src'] ?? '');
            if ($src === '') {
                return [];
            }
            $out['src'] = $src;
            if ($out['type'] === 'video' && ($poster = self::cleanMediaUrl($raw['poster'] ?? '')) !== '') {
                $out['poster'] = $poster;
            }
        }
        $pat = is_array($raw['pattern'] ?? null) ? $raw['pattern'] : [];
        if (in_array($pat['kind'] ?? '', ['grid', 'dots'], true) || $out['type'] === 'pattern') {
            $out['pattern'] = [
                'kind' => in_array($pat['kind'] ?? '', ['grid', 'dots'], true) ? (string) $pat['kind'] : 'grid',
                'color' => self::cleanColor($pat['color'] ?? null) ?? 'rgba(127,127,127,.25)',
                'size' => max(8, min(120, is_numeric($pat['size'] ?? null) ? (int) $pat['size'] : 40)),
                'fade' => !empty($pat['fade']),
            ];
        }
        $overlay = (int) ($raw['overlay'] ?? 0);
        if ($overlay > 0) {
            $out['overlay'] = min(80, $overlay);
        }
        if (!empty($raw['light'])) {
            $out['light'] = true;
        }
        return $out;
    }

    /** Scoped CSS for a section background's layer (gradient, glows, pattern, overlay). */
    private static function backgroundCss(string $scope, array $bgm): string
    {
        $layer = '.' . $scope . ' .sz-bgm__layer';
        $css = '';
        if ($bgm['type'] === 'gradient') {
            if (isset($bgm['stops'])) {
                $stops = implode(',', array_map(fn(array $s): string => self::cssColor($s['c']) . ' ' . $s['p'] . '%', $bgm['stops']));
            } else {
                $stops = self::cssColor($bgm['from']) . ',' . self::cssColor($bgm['to']);
            }
            $fn = ($bgm['shape'] ?? '') === 'radial'
                ? 'radial-gradient(circle at ' . $bgm['x'] . '% ' . $bgm['y'] . '%,' . $stops . ')'
                : 'linear-gradient(' . $bgm['angle'] . 'deg,' . $stops . ')';
            $css .= $layer . '{background:' . $fn . '}';
        } elseif ($bgm['type'] === 'glow') {
            $layers = array_map(
                fn(array $g): string => 'radial-gradient(circle at ' . $g['x'] . '% ' . $g['y'] . '%,' . self::cssColor($g['c']) . ' 0,transparent ' . $g['s'] . '%)',
                $bgm['glows']
            );
            $css .= $layer . '{background-color:' . self::cssColor($bgm['base']) . ';background-image:' . implode(',', $layers) . '}';
        } elseif ($bgm['type'] === 'pattern') {
            $css .= $layer . '{background:' . self::cssColor($bgm['base']) . '}';
        }
        if (isset($bgm['pattern'])) {
            $p = $bgm['pattern'];
            $c = self::cssColor($p['color']);
            $img = $p['kind'] === 'dots'
                ? 'radial-gradient(' . $c . ' 1.5px,transparent 1.5px)'
                : 'linear-gradient(' . $c . ' 1px,transparent 1px),linear-gradient(90deg,' . $c . ' 1px,transparent 1px)';
            $css .= $layer . '::before{content:"";position:absolute;inset:0;background-image:' . $img . ';background-size:' . $p['size'] . 'px ' . $p['size'] . 'px'
                . ($p['fade'] ? ';-webkit-mask-image:radial-gradient(ellipse at 50% 40%,#000 25%,transparent 75%);mask-image:radial-gradient(ellipse at 50% 40%,#000 25%,transparent 75%)' : '') . '}';
        }
        if (isset($bgm['overlay'])) {
            $css .= $layer . '::after{content:"";position:absolute;inset:0;background:rgba(0,0,0,' . ($bgm['overlay'] / 100) . ')}';
        }
        return $css;
    }

    /** A site path or http(s) address with no characters that could break out of an attribute. */
    public static function cleanMediaUrl(mixed $v): string
    {
        $v = trim((string) $v);
        if ($v === '' || strlen($v) > 500 || !preg_match('#^(https?://)?[A-Za-z0-9_\-./%@+~:]+$#', $v) || str_contains($v, '..')) {
            return '';
        }
        return preg_match('#^[a-z][a-z0-9+.-]*:#i', $v) && !preg_match('#^https?://#i', $v) ? '' : $v;
    }

    /**
     * Simple styling: text color, border, corners, shadow, text size. Colors are #hex, rgb()/rgba()
     * or `token:name`, a brand token that follows the site's colors when they change.
     *
     * @return array<string, mixed>
     */
    public static function cleanStyle(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $color = static fn(mixed $v): ?string => self::cleanColor($v);
        if (($c = $color($raw['text'] ?? null)) !== null) {
            $out['text'] = $c;
        }
        $border = is_array($raw['border'] ?? null) ? $raw['border'] : [];
        $width = (int) ($border['width'] ?? 0);
        if ($width >= 1 && $width <= 12) {
            $out['border']['width'] = $width;
            $out['border']['style'] = in_array($border['style'] ?? '', self::BORDER_STYLES, true) ? $border['style'] : 'solid';
            if (($c = $color($border['color'] ?? null)) !== null) {
                $out['border']['color'] = $c;
            }
        }
        $radius = $raw['radius'] ?? null;
        if (is_numeric($radius) && (int) $radius >= 1 && (int) $radius <= 64) {
            $out['radius'] = (int) $radius;
        }
        if (isset(self::SHADOWS[$raw['shadow'] ?? ''])) {
            $out['shadow'] = $raw['shadow'];
        }
        if (isset(self::TEXT_SIZES[$raw['size'] ?? ''])) {
            $out['size'] = $raw['size'];
        }
        return $out;
    }

    public static function cleanColor(mixed $v): ?string
    {
        $v = trim((string) $v);
        if (preg_match('/^#[0-9a-f]{3,8}$/i', $v) || preg_match('/^rgba?\(\s*[\d.\s,%]+\)$/i', $v) || preg_match('/^token:[a-z0-9_-]{1,40}$/i', $v)) {
            return $v;
        }
        return null;
    }

    /** Per-field text colors (data._design.fields), as CSS colors keyed by field name. @return array<string, string> */
    public static function fieldColors(array $data): array
    {
        $out = [];
        foreach (self::cleanDesign($data['_design'] ?? null)['fields'] ?? [] as $name => $c) {
            $out[$name] = self::cssColor($c);
        }
        return $out;
    }

    private static function cssColor(string $v): string
    {
        return str_starts_with($v, 'token:') ? 'var(--color-' . substr($v, 6) . ')' : $v;
    }

    /** @return array<string, mixed> */
    public static function cleanSettings(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        $anchor = trim((string) ($raw['anchor'] ?? ''));
        if (preg_match('/^[A-Za-z][A-Za-z0-9_-]{0,63}$/', $anchor)) {
            $out['anchor'] = $anchor;
        }
        foreach (['hide_mobile', 'hide_desktop', 'menu', 'share'] as $flag) {
            if (!empty($raw[$flag])) {
                $out[$flag] = true;
            }
        }
        $menuLabel = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($raw['menu_label'] ?? ''))) ?? '');
        if ($menuLabel !== '') {
            $out['menu_label'] = function_exists('mb_substr') ? mb_substr($menuLabel, 0, 100) : substr($menuLabel, 0, 100);
        }
        foreach (['show_from', 'show_until'] as $key) {
            $when = trim((string) ($raw[$key] ?? ''));
            if (preg_match('/^\d{4}-\d{2}-\d{2}(T\d{2}:\d{2})?$/', $when) && strtotime($when) !== false) {
                $out[$key] = $when;
            }
        }
        foreach (['seo_title' => 120, 'seo_desc' => 300] as $key => $max) {
            $text = trim(preg_replace('/\s+/', ' ', strip_tags((string) ($raw[$key] ?? ''))) ?? '');
            if ($text !== '') {
                $out[$key] = function_exists('mb_substr') ? mb_substr($text, 0, $max) : substr($text, 0, $max);
            }
        }
        if (in_array($raw['anim'] ?? '', self::ANIMATIONS, true)) {
            $out['anim'] = $raw['anim'];
        }
        if (!empty($raw['stagger'])) {
            $out['stagger'] = true;
        }
        if (is_bool($raw['locked'] ?? null)) {
            $out['locked'] = $raw['locked'];
        }
        $class = trim(preg_replace('/\s+/', ' ', (string) ($raw['class'] ?? '')) ?? '');
        if ($class !== '' && preg_match('/^[A-Za-z0-9_ -]{1,200}$/', $class)) {
            $out['class'] = $class;
        }
        $attrs = [];
        foreach (preg_split('/\R/', (string) ($raw['attrs'] ?? '')) ?: [] as $line) {
            if (preg_match('/^\s*((?:data|aria)-[a-z0-9-]{1,40})\s*=\s*(.{0,200}?)\s*$/i', $line, $m)) {
                $attrs[] = strtolower($m[1]) . '=' . $m[2];
            }
        }
        if ($attrs !== []) {
            $out['attrs'] = implode("\n", array_slice($attrs, 0, 12));
        }
        return $out;
    }

    /** Anchor for a menu section without one: the label as a slug, or section-<id>. */
    public static function autoAnchor(int|string $blockId, array $settings): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^a-z0-9]+/i', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', (string) ($settings['menu_label'] ?? ''))), '-'));
        return preg_match('/^[a-z]/', $slug) ? substr($slug, 0, 60) : 'section-' . abs((int) $blockId);
    }

    /**
     * Top-level blocks flagged "Show in menu", in order, as [anchor, label].
     *
     * @param array<int, array<string, mixed>> $tree
     * @return list<array{anchor: string, label: string}>
     */
    public static function menuSections(array $tree): array
    {
        $out = [];
        $seen = [];
        foreach ($tree as $block) {
            $data = is_array($block['data'] ?? null) ? $block['data'] : [];
            $settings = self::cleanSettings($data['_settings'] ?? null);
            if (empty($settings['menu'])) {
                continue;
            }
            $anchor = $settings['anchor'] ?? self::autoAnchor($block['id'] ?? 0, $settings);
            $label = $settings['menu_label'] ?? '';
            if ($label === '') {
                $label = (string) ($block['block_type']['name'] ?? $anchor);
            }
            if (isset($seen[$anchor])) {
                continue;
            }
            $seen[$anchor] = true;
            $out[] = ['anchor' => $anchor, 'label' => $label];
        }
        return $out;
    }

    /**
     * Opening tag and scoped CSS for a block, or null when it has no options.
     *
     * @param array<string, mixed> $data
     * @return array{open: string, css: string, anim: bool}|null
     */
    public static function wrapper(int|string $blockId, array $data, array $extra = []): ?array
    {
        $design = self::cleanDesign($data['_design'] ?? null);
        $settings = self::cleanSettings($data['_settings'] ?? null);
        unset($settings['locked']); // Studio-only flag, nothing to render
        $share = !empty($settings['share']) || !empty($extra['share']);
        if ((!empty($settings['menu']) || $share) && !isset($settings['anchor'])) {
            $settings['anchor'] = self::autoAnchor($blockId, $settings);
        }
        // One-page extras: site-wide switches arrive in $extra (alt, anim, share, title, preview).
        if (!isset($settings['anim']) && in_array($extra['anim'] ?? '', self::ANIMATIONS, true)) {
            $settings['anim'] = $extra['anim'];
        }
        $title = (string) ($settings['seo_title'] ?? '');
        if ($title === '' && !empty($extra['title'])) {
            $title = (string) $extra['title'];
        }
        $desc = (string) ($settings['seo_desc'] ?? '');
        $from = $settings['show_from'] ?? null;
        $until = $settings['show_until'] ?? null;
        unset($settings['menu'], $settings['menu_label'], $settings['share'], $settings['seo_title'], $settings['seo_desc'], $settings['show_from'], $settings['show_until']);
        $alt = !empty($extra['alt']);
        if ($design === [] && $settings === [] && !$alt && !$share && $from === null && $until === null && $title === '' && $desc === '') {
            return null;
        }
        $classes = ['sz-b'];
        if ($alt) {
            $classes[] = 'sz-alt';
        }
        if ($share) {
            $classes[] = 'sz-share-host';
        }
        foreach (['bg', 'space', 'align', 'width'] as $key) {
            if (isset($design[$key])) {
                $classes[] = 'sz-' . $key . '-' . $design[$key];
            }
        }
        $css = '';
        $layer = '';
        $video = false;
        if (isset($design['bgm'])) {
            $bgm = $design['bgm'];
            $classes[] = 'sz-bgm';
            if (!empty($bgm['light'])) {
                $classes[] = 'sz-bgm--light';
            }
            $esc0 = static fn(string $t): string => htmlspecialchars($t, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
            if ($bgm['type'] === 'image') {
                $layer = '<img class="sz-bgm__media" src="' . $esc0($bgm['src']) . '" alt="" loading="lazy" decoding="async">';
            } elseif ($bgm['type'] === 'video') {
                $video = true;
                $layer = '<video class="sz-bgm__media" src="' . $esc0($bgm['src']) . '"'
                    . (isset($bgm['poster']) ? ' poster="' . $esc0($bgm['poster']) . '"' : '')
                    . ' autoplay muted loop playsinline preload="metadata" aria-hidden="true" tabindex="-1"></video>';
            }
            $layer = '<div class="sz-bgm__layer" aria-hidden="true">' . $layer . '</div>';
        }
        if (isset($design['custom']) || isset($design['style']) || isset($design['bgm']) || isset($design['vars'])) {
            $scope = 'szb-' . abs((int) $blockId);
            $classes[] = $scope;
            if (isset($design['style'])) {
                $st = $design['style'];
                $decl = '';
                if (isset($st['border'])) {
                    $decl .= 'border:' . $st['border']['width'] . 'px ' . $st['border']['style'] . ' '
                        . (isset($st['border']['color']) ? self::cssColor($st['border']['color']) : 'var(--color-border,#e8ddd9)') . ';';
                }
                if (isset($st['radius'])) {
                    $decl .= 'border-radius:' . $st['radius'] . 'px;overflow:hidden;';
                }
                if (isset($st['shadow'])) {
                    $decl .= 'box-shadow:' . self::SHADOWS[$st['shadow']] . ';';
                }
                if (isset($st['size'])) {
                    $decl .= 'font-size:' . self::TEXT_SIZES[$st['size']] . ';';
                }
                if ($decl !== '') {
                    $css .= '.' . $scope . '{' . $decl . '}';
                }
                if (isset($st['text'])) {
                    $c = self::cssColor($st['text']);
                    $css .= '.' . $scope . ',.' . $scope . ' :is(h1,h2,h3,h4,h5,h6,p,li,blockquote,figcaption,dt,dd,th,td){color:' . $c . '}';
                }
            }
        }
        if (isset($design['vars'])) {
            $decl = '';
            foreach ($design['vars'] as $name => $value) {
                $decl .= $name . ':' . $value . ' !important;';
            }
            $css .= '.' . $scope . ',.' . $scope . ' *{' . $decl . '}';
        }
        if (isset($design['bgm'])) {
            $css .= self::backgroundCss($scope, $design['bgm']);
        }
        if (isset($design['custom'])) {
            foreach (self::BREAKPOINTS as $bp => $max) {
                $decl = '';
                if ($bp === 'desktop' && isset($design['custom']['bg'])) {
                    $decl .= 'background:' . $design['custom']['bg'] . ';';
                }
                foreach (['padding', 'margin'] as $prop) {
                    foreach (['top', 'bottom'] as $side) {
                        $v = $design['custom'][$prop][$bp][$side] ?? null;
                        if ($v !== null) {
                            $decl .= $prop . '-' . $side . ':' . (ctype_digit($v) ? $v . 'px' : $v) . ';';
                        }
                    }
                }
                if ($decl !== '') {
                    $rule = '.' . $scope . '{' . $decl . '}';
                    $css .= $max === null ? $rule : '@media (max-width:' . $max . 'px){' . $rule . '}';
                }
            }
        }
        if (!empty($settings['hide_mobile'])) {
            $classes[] = 'sz-hide-mobile';
        }
        if (!empty($settings['hide_desktop'])) {
            $classes[] = 'sz-hide-desktop';
        }
        if (isset($settings['anim'])) {
            $classes[] = 'sz-anim-' . $settings['anim'];
            if (!empty($settings['stagger'])) {
                $classes[] = 'sz-stagger'; // child items reveal one after another
            }
        }
        if (isset($settings['class'])) {
            $classes[] = $settings['class'];
        }
        $esc = static fn(string $s): string => htmlspecialchars($s, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $open = '<div';
        if (isset($settings['anchor'])) {
            $open .= ' id="' . $esc($settings['anchor']) . '"';
        }
        $open .= ' class="' . $esc(implode(' ', $classes)) . '"';
        foreach (explode("\n", (string) ($settings['attrs'] ?? '')) as $line) {
            if ($line !== '' && str_contains($line, '=')) {
                [$name, $value] = explode('=', $line, 2);
                $open .= ' ' . $name . '="' . $esc($value) . '"';
            }
        }
        $sched = $from !== null || $until !== null;
        if ($title !== '') {
            $open .= ' data-sz-title="' . $esc($title) . '"';
            if ($desc !== '') {
                $open .= ' data-sz-desc="' . $esc($desc) . '"';
            }
        }
        if ($sched) {
            $zone = new DateTimeZone(date_default_timezone_get());
            $iso = static function (string $when, bool $end) use ($zone): string {
                $when = strlen($when) === 10 ? $when . ($end ? 'T23:59:59' : 'T00:00:00') : $when;
                return (new DateTimeImmutable($when, $zone))->format('c');
            };
            $open .= ' data-sz-sched';
            $now = time();
            $startAt = $from !== null ? strtotime($iso($from, false)) : null;
            $endAt = $until !== null ? strtotime($iso($until, true)) : null;
            if ($from !== null) {
                $open .= ' data-sz-from="' . $esc($iso($from, false)) . '"';
            }
            if ($until !== null) {
                $open .= ' data-sz-until="' . $esc($iso($until, true)) . '"';
            }
            if (empty($extra['preview']) && (($startAt !== null && $now < $startAt) || ($endAt !== null && $now > $endAt))) {
                $open .= ' hidden';
            }
        }
        $open .= '>' . $layer;
        if ($share) {
            $open .= '<button type="button" class="sz-share" data-sz-share="' . $esc((string) $settings['anchor'])
                . '" aria-label="' . SiteTexts::e('copy_link_section') . '" title="' . SiteTexts::e('copy_link_section') . '">#</button>';
        }
        return [
            'open' => $open,
            'css' => $css,
            'anim' => isset($settings['anim']),
            'share' => $share,
            'sched' => $sched,
            'video' => $video,
            'title' => $title !== '',
            'bgm' => isset($design['bgm']),
        ];
    }

    /** Preset rules, added to a page once when any block uses options. */
    public static function baseCss(): string
    {
        return <<<'CSS'
.sz-bg-surface{background:var(--color-cream,#faf7f5)}
.sz-bg-brand{background:var(--color-brand,#d04c4c);color:#fff}
.sz-bg-dark{background:var(--color-navy,#2a2438);color:#fff}
.sz-space-compact{padding-top:1rem;padding-bottom:1rem}
.sz-space-spacious{padding-top:4rem;padding-bottom:4rem}
.sz-align-left{text-align:left}
.sz-align-center{text-align:center}
.sz-width-narrow{--width-wrap:44rem}
.sz-width-wide{--width-wrap:1400px}
.sz-fc :is(h1,h2,h3,h4,h5,h6,p,li,blockquote,figcaption){color:inherit}
@media (max-width:767px){.sz-hide-mobile{display:none!important}}
@media (min-width:768px){.sz-hide-desktop{display:none!important}}
.sz-js .sz-anim-fade,.sz-js .sz-anim-slide,.sz-js .sz-anim-zoom{opacity:0;transition:opacity .6s ease,transform .6s ease}
.sz-js .sz-anim-slide{transform:translateY(1.5rem)}
.sz-js .sz-anim-zoom{transform:scale(.94)}
.sz-js .sz-anim-fade.sz-in,.sz-js .sz-anim-slide.sz-in,.sz-js .sz-anim-zoom.sz-in{opacity:1;transform:none}
.sz-js .sz-stagger.sz-anim-fade,.sz-js .sz-stagger.sz-anim-slide,.sz-js .sz-stagger.sz-anim-zoom{opacity:1;transform:none;transition:none}
.sz-js .sz-stagger .sz-st{opacity:0;transition:opacity .6s ease,transform .6s ease;transition-delay:calc(var(--sz-i,0)*90ms)}
.sz-js .sz-stagger.sz-anim-slide .sz-st{transform:translateY(1.5rem)}
.sz-js .sz-stagger.sz-anim-zoom .sz-st{transform:scale(.94)}
.sz-js .sz-stagger.sz-in .sz-st{opacity:1;transform:none}
@media (prefers-reduced-motion:reduce){.sz-js .sz-anim-fade,.sz-js .sz-anim-slide,.sz-js .sz-anim-zoom,.sz-js .sz-stagger .sz-st{opacity:1;transform:none;transition:none}}
CSS;
    }

    /** Reveals animated blocks as they scroll into view. */
    public static function animJs(): string
    {
        return <<<'JS'
(function(){var els=document.querySelectorAll(".sz-anim-fade,.sz-anim-slide,.sz-anim-zoom");if(!els.length||!("IntersectionObserver" in window))return;document.documentElement.classList.add("sz-js");[].forEach.call(document.querySelectorAll(".sz-stagger"),function(w){var c=[w],i,items=[];while(c.length&&items.length<2){var n=c.shift(),k=[].filter.call(n.children,function(x){return x.tagName!=="BUTTON"&&!x.classList.contains("sz-bgm__layer")});if(n!==w&&k.length>1){items=k;break}c.push.apply(c,k)}items.forEach(function(x,j){x.classList.add("sz-st");x.style.setProperty("--sz-i",j)})});var io=new IntersectionObserver(function(es){es.forEach(function(e){if(e.isIntersecting){e.target.classList.add("sz-in");io.unobserve(e.target)}})},{threshold:.12});els.forEach(function(el){io.observe(el)})})();
JS;
    }
}
