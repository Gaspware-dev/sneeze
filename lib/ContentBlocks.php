<?php

declare(strict_types=1);

/**
 * Landing-page content blocks (v2.1.0): Stats, Testimonials, Steps / timeline, Logo strip, Pricing plans,
 * Map and Events. All output is static HTML, CSS and a little optional JS; nothing here needs PHP when a
 * visitor loads the page. They follow the shared token layer (--sz-*), so a theme restyles them.
 *
 * Time-based behaviour (past events) is decided at publish time and checked again in the browser, so a
 * site that is not republished does not show stale content.
 */
final class ContentBlocks
{
    /** @return list<array<string, mixed>> */
    public static function types(): array
    {
        $opt = static fn(array $pairs): array => array_map(
            static fn($v, $l): array => ['value' => $v, 'label' => $l],
            array_keys($pairs),
            array_values($pairs)
        );
        $t = static fn(string $name, string $slug, string $cat, string $icon, array $fields, array $slots, array $variants, string $html, string $css, string $js = ''): array => [
            'name' => $name, 'slug' => $slug, 'category' => $cat, 'icon' => $icon,
            'schema' => ['fields' => $fields, 'slots' => $slots] + ($variants ? ['variants' => $variants] : []),
            'html' => $html, 'css' => $css, 'js' => $js,
        ];
        $f = static fn(string $name, string $label, string $type = 'text'): array => ['name' => $name, 'label' => $label, 'type' => $type] + ($type === 'code' ? ['mode' => 'text'] : []);
        $v = static fn(string $name, string $label, array $pairs): array => ['name' => $name, 'label' => $label, 'options' => $opt($pairs)];

        $cols = $v('columns', 'Columns', ['4' => '4', '3' => '3', '2' => '2']);
        $colsCss = static fn(string $c): string => ".$c { display: grid; gap: var(--sz-gap); grid-template-columns: repeat(4, minmax(0, 1fr)); }\n"
            . ".$c.v-columns-3 { grid-template-columns: repeat(3, minmax(0, 1fr)); } .$c.v-columns-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }\n"
            . "@media (max-width: 900px) { .$c, .$c.v-columns-3 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }\n"
            . "@media (max-width: 560px) { .$c, .$c.v-columns-2, .$c.v-columns-3 { grid-template-columns: 1fr; } }\n";

        return [
            // ---- Stats ----
            $t('Stats', 'stats', 'sections', '№', [], ['stats'],
                [$cols, $v('align', 'Text', ['center' => 'Centered', 'left' => 'Left']), $v('divider', 'Dividers', ['none' => 'None', 'lines' => 'Lines'])],
                '<div class="sz-stats wrap {{variant_class}}">{{slot:stats}}</div>',
                $colsCss('sz-stats') . <<<'CSS'
.sz-stats { padding: 2.5rem 0; text-align: center; }
.sz-stats.v-align-left { text-align: left; }
.sz-stats.v-divider-lines .sz-stat + .sz-stat { border-left: 1px solid var(--sz-border); padding-left: var(--sz-gap); }
@media (max-width: 900px) { .sz-stats.v-divider-lines .sz-stat + .sz-stat { border-left: 0; padding-left: 0; } }
CSS),
            $t('Stat', 'stat', 'content', '№',
                [$f('value', 'Number (e.g. 1,200+ or 98%)'), $f('label', 'Label'), $f('note', 'Small note (optional)')], [], [],
                '<div class="sz-stat"><div class="sz-stat__value"{{#if st_to}} data-sz-count="{{st_to}}" data-sz-sep="{{st_sep}}" data-sz-pre="{{st_pre}}" data-sz-post="{{st_post}}"{{/if}}>{{value}}</div><div class="sz-stat__label">{{label}}</div>{{#if note}}<div class="sz-stat__note">{{note}}</div>{{/if}}</div>',
                <<<'CSS'
.sz-stat { --sz-stat-color: var(--sz-brand); }
.sz-stat__value { font-family: var(--sz-font-display); font-size: clamp(2.2rem, 5vw, 3.4rem); line-height: 1.05; font-weight: 700; color: var(--sz-stat-color); font-variant-numeric: tabular-nums; }
.sz-stat__label { margin-top: .35rem; font-weight: 600; }
.sz-stat__note { margin-top: .15rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
                <<<'JS'
(function () {
  var els = document.querySelectorAll('[data-sz-count]');
  if (!els.length) return;
  var reduce = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;
  function fmt(n, sep) { var s = String(Math.round(n)); return sep ? s.replace(/\B(?=(\d{3})+(?!\d))/g, sep) : s; }
  function run(e) {
    var to = Number(e.getAttribute('data-sz-count')), sep = e.getAttribute('data-sz-sep') || '', pre = e.getAttribute('data-sz-pre') || '', post = e.getAttribute('data-sz-post') || '';
    var start = null, ms = 1400;
    function step(t) {
      if (start === null) start = t;
      var p = Math.min(1, (t - start) / ms), eased = 1 - Math.pow(1 - p, 3);
      e.textContent = pre + fmt(to * eased, sep) + post;
      if (p < 1) requestAnimationFrame(step);
    }
    e.textContent = pre + fmt(0, sep) + post;
    requestAnimationFrame(step);
  }
  if (reduce || !('IntersectionObserver' in window)) return;
  var io = new IntersectionObserver(function (list) {
    list.forEach(function (x) { if (x.isIntersecting) { io.unobserve(x.target); run(x.target); } });
  }, { threshold: 0.4 });
  els.forEach(function (e) { io.observe(e); });
})();
JS),

            // ---- Testimonials ----
            $t('Testimonials', 'testimonials', 'sections', '❞', [], ['items'],
                [
                    $v('layout', 'Layout', ['grid' => 'Grid', 'scroll' => 'Swipe row', 'single' => 'One per row']),
                    $v('columns', 'Columns', ['3' => '3', '2' => '2']),
                    $v('surface', 'Surface', ['outlined' => 'Outlined', 'filled' => 'Filled', 'plain' => 'Plain']),
                ],
                '<div class="sz-testis wrap {{variant_class}}">{{slot:items}}</div>',
                <<<'CSS'
.sz-testis { display: grid; gap: var(--sz-gap); grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 2rem 0; }
.sz-testis.v-columns-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.sz-testis.v-layout-single { grid-template-columns: minmax(0, 1fr); max-width: 44rem; }
.sz-testis.v-layout-scroll { display: flex; overflow-x: auto; scroll-snap-type: x mandatory; padding-bottom: 1rem; }
.sz-testis.v-layout-scroll .sz-testi { flex: 0 0 min(22rem, 85%); scroll-snap-align: start; }
@media (max-width: 900px) { .sz-testis:not(.v-layout-scroll) { grid-template-columns: minmax(0, 1fr); } }
.sz-testi { --sz-testi-bg: var(--sz-surface); --sz-testi-border: var(--sz-border); margin: 0; display: flex; flex-direction: column; gap: 1rem; padding: 1.5rem; background: var(--sz-testi-bg); border: 1px solid var(--sz-testi-border); border-radius: var(--sz-radius); box-sizing: border-box; }
.sz-testis.v-surface-filled .sz-testi { --sz-testi-bg: var(--sz-surface-alt); --sz-testi-border: transparent; }
.sz-testis.v-surface-plain .sz-testi { --sz-testi-bg: transparent; --sz-testi-border: transparent; padding: 0; }
.sz-testi__quote { margin: 0; font-size: 1.05rem; line-height: 1.55; }
.sz-testi__quote::before { content: "\201C"; display: block; font-size: 2.5rem; line-height: .8; color: var(--sz-brand); font-family: var(--sz-font-display); }
.sz-testi__who { display: flex; align-items: center; gap: .75rem; margin-top: auto; }
.sz-testi__photo { width: 3rem; height: 3rem; border-radius: 50%; object-fit: cover; flex: none; }
.sz-testi__name { font-weight: 600; display: block; }
.sz-testi__role { color: var(--sz-muted); font-size: .9rem; display: block; }
CSS),
            $t('Testimonial', 'testimonial', 'content', '❞',
                [$f('quote', 'Quote', 'textarea'), $f('name', 'Name'), $f('role', 'Role or place'), $f('photo', 'Photo', 'image'), $f('alt', 'Photo alt text (empty = decorative)')], [], [],
                '<figure class="sz-testi"><blockquote class="sz-testi__quote">{{quote}}</blockquote><figcaption class="sz-testi__who">{{#if photo}}<img class="sz-testi__photo" src="{{photo}}" alt="{{alt}}" loading="lazy" decoding="async">{{/if}}<span>{{#if name}}<cite class="sz-testi__name">{{name}}</cite>{{/if}}{{#if role}}<span class="sz-testi__role">{{role}}</span>{{/if}}</span></figcaption></figure>',
                ''),

            // ---- Steps / timeline ----
            $t('Steps', 'steps', 'sections', '①', [], ['steps'],
                [
                    $v('layout', 'Layout', ['vertical' => 'Vertical', 'horizontal' => 'Horizontal']),
                    $v('marker', 'Marker', ['number' => 'Numbers', 'dot' => 'Dots']),
                ],
                '<div class="sz-steps wrap {{variant_class}}" role="list">{{slot:steps}}</div>',
                <<<'CSS'
.sz-steps { counter-reset: sz-step; margin: 0 auto; padding: 2rem 0; display: grid; gap: 0; max-width: 46rem; }
.sz-step { counter-increment: sz-step; position: relative; padding: 0 0 2rem 3.5rem; }
.sz-step::before { content: counter(sz-step); position: absolute; left: 0; top: 0; width: 2.25rem; height: 2.25rem; border-radius: 50%; background: var(--sz-brand); color: var(--sz-on-brand); display: grid; place-items: center; font-weight: 700; }
.sz-step::after { content: ""; position: absolute; left: 1.05rem; top: 2.5rem; bottom: .25rem; width: 2px; background: var(--sz-border); }
.sz-step:last-child::after { display: none; }
.sz-steps.v-marker-dot .sz-step::before { content: ""; width: .9rem; height: .9rem; top: .35rem; left: .7rem; }
.sz-steps.v-marker-dot .sz-step::after { left: 1.1rem; top: 1.4rem; }
.sz-step__label { display: block; color: var(--sz-brand); font-weight: 600; font-size: .85rem; text-transform: uppercase; letter-spacing: .06em; }
.sz-step__title { margin: .1rem 0 .35rem; font-size: 1.15rem; }
.sz-step__text > :first-child { margin-top: 0; } .sz-step__text > :last-child { margin-bottom: 0; }
.sz-steps.v-layout-horizontal { max-width: none; grid-auto-flow: column; grid-auto-columns: minmax(0, 1fr); gap: var(--sz-gap); }
.sz-steps.v-layout-horizontal .sz-step { padding: 3.25rem 0 0; }
.sz-steps.v-layout-horizontal .sz-step::after { left: 2.5rem; right: calc(var(--sz-gap) * -1); top: 1.05rem; bottom: auto; width: auto; height: 2px; }
.sz-steps.v-layout-horizontal.v-marker-dot .sz-step::after { top: 1.1rem; left: 1.2rem; }
@media (max-width: 760px) { .sz-steps.v-layout-horizontal { grid-auto-flow: row; max-width: 46rem; gap: 0; }
  .sz-steps.v-layout-horizontal .sz-step { padding: 0 0 2rem 3.5rem; }
  .sz-steps.v-layout-horizontal .sz-step::after { left: 1.05rem; right: auto; top: 2.5rem; bottom: .25rem; width: 2px; height: auto; } }
CSS),
            $t('Step', 'step', 'content', '①',
                [$f('label', 'Small label (e.g. a date or "Step 1")'), $f('title', 'Title'), $f('text', 'Text', 'richtext')], [], [],
                '<div class="sz-step" role="listitem">{{#if label}}<span class="sz-step__label">{{label}}</span>{{/if}}<h3 class="sz-step__title">{{title}}</h3><div class="sz-step__text">{{{text}}}</div></div>',
                ''),

            // ---- Logo strip ----
            $t('Logo strip', 'logos', 'sections', '▥', [$f('heading', 'Small heading (optional)')], ['logos'],
                [
                    $v('size', 'Logo height', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large']),
                    $v('tone', 'Colour', ['color' => 'Full colour', 'gray' => 'Grey until hover']),
                    $v('motion', 'Motion', ['still' => 'Still', 'marquee' => 'Scrolling']),
                    $v('align', 'Align', ['center' => 'Centered', 'left' => 'Left']),
                ],
                '<section class="sz-logos wrap {{variant_class}}">{{#if heading}}<p class="sz-logos__heading">{{heading}}</p>{{/if}}<div class="sz-logos__row">{{slot:logos}}</div></section>',
                <<<'CSS'
.sz-logos { --sz-logo-h: 3rem; padding: 2rem 0; text-align: center; }
.sz-logos.v-size-s { --sz-logo-h: 2rem; } .sz-logos.v-size-l { --sz-logo-h: 4.5rem; }
.sz-logos__heading { margin: 0 0 1.25rem; color: var(--sz-muted); font-size: .9rem; text-transform: uppercase; letter-spacing: .08em; }
.sz-logos__row { display: flex; flex-wrap: wrap; align-items: center; justify-content: center; gap: 1.5rem 3rem; }
.sz-logos.v-align-left .sz-logos__row { justify-content: flex-start; } .sz-logos.v-align-left { text-align: left; }
.sz-logo { display: inline-flex; align-items: center; }
.sz-logo img { display: block; height: var(--sz-logo-h); width: auto; max-width: 12rem; object-fit: contain; transition: filter .2s, opacity .2s; }
.sz-logos.v-tone-gray .sz-logo img { filter: grayscale(1); opacity: .65; }
.sz-logos.v-tone-gray .sz-logo:is(:hover, :focus-visible) img { filter: none; opacity: 1; }
.sz-logo:focus-visible { outline: 2px solid var(--sz-focus); outline-offset: 4px; }
.sz-logos.is-marquee { overflow: hidden; }
.sz-logos.is-marquee .sz-logos__row { flex-wrap: nowrap; justify-content: flex-start; width: max-content; animation: sz-marquee 30s linear infinite; }
.sz-logos.is-marquee:hover .sz-logos__row { animation-play-state: paused; }
@keyframes sz-marquee { to { transform: translateX(-50%); } }
@media (prefers-reduced-motion: reduce) { .sz-logos.is-marquee .sz-logos__row { animation: none; } }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-logos.v-motion-marquee').forEach(function (root) {
  if (window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches) return;
  var row = root.querySelector('.sz-logos__row');
  if (!row || row.children.length < 2) return;
  row.style.columnGap = row.style.paddingRight = '3rem';
  [].slice.call(row.children).forEach(function (c) {
    var k = c.cloneNode(true); k.setAttribute('aria-hidden', 'true'); k.tabIndex = -1;
    [].forEach.call(k.querySelectorAll('a'), function (a) { a.tabIndex = -1; });
    row.appendChild(k);
  });
  root.classList.add('is-marquee');
});
JS),
            $t('Logo', 'logo', 'content', '▥',
                [$f('image', 'Logo image', 'image'), $f('alt', 'Name (alt text)'), $f('url', 'Link (optional)', 'url')], [], [],
                '{{#if url}}<a class="sz-logo" href="{{url}}" rel="noopener"><img src="{{image}}" alt="{{alt}}" loading="lazy" decoding="async"></a>{{/if}}{{#unless url}}<span class="sz-logo"><img src="{{image}}" alt="{{alt}}" loading="lazy" decoding="async"></span>{{/unless}}',
                ''),

            // ---- Pricing ----
            $t('Pricing plans', 'pricing', 'sections', '€', [], ['plans'],
                [$v('columns', 'Columns', ['3' => '3', '2' => '2', '4' => '4']), $v('align', 'Text', ['left' => 'Left', 'center' => 'Centered'])],
                '<div class="sz-plans wrap {{variant_class}}">{{slot:plans}}</div>',
                <<<'CSS'
.sz-plans { display: grid; gap: var(--sz-gap); grid-template-columns: repeat(3, minmax(0, 1fr)); padding: 2rem 0; align-items: stretch; }
.sz-plans.v-columns-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); } .sz-plans.v-columns-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.sz-plans.v-align-center { text-align: center; } .sz-plans.v-align-center .sz-plan__features { text-align: left; }
@media (max-width: 960px) { .sz-plans, .sz-plans.v-columns-3, .sz-plans.v-columns-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .sz-plans, .sz-plans.v-columns-2, .sz-plans.v-columns-3, .sz-plans.v-columns-4 { grid-template-columns: 1fr; } }
CSS),
            $t('Plan', 'plan', 'content', '€',
                [
                    $f('badge', 'Badge (e.g. Most popular)'), $f('name', 'Plan name'), $f('price', 'Price'), $f('period', 'Per (e.g. month)'),
                    $f('summary', 'Short description'), $f('features_text', 'Features (one per line)', 'code'),
                    $f('button_label', 'Button label'), $f('button_url', 'Button link', 'url'),
                ], [],
                [$v('featured', 'Highlight', ['no' => 'Normal', 'yes' => 'Highlighted'])],
                '<article class="sz-plan {{variant_class}}">{{#if badge}}<span class="sz-plan__badge">{{badge}}</span>{{/if}}<h3 class="sz-plan__name">{{name}}</h3><p class="sz-plan__price"><span class="sz-plan__amount">{{price}}</span>{{#if period}} <span class="sz-plan__period">/ {{period}}</span>{{/if}}</p>{{#if summary}}<p class="sz-plan__summary">{{summary}}</p>{{/if}}{{#if features}}<ul class="sz-plan__features">{{#each features}}<li>{{text}}</li>{{/each}}</ul>{{/if}}{{#if button_label}}<a class="btn sz-plan__cta" href="{{button_url}}">{{button_label}}</a>{{/if}}</article>',
                <<<'CSS'
.sz-plan { --sz-plan-bg: var(--sz-surface); --sz-plan-border: var(--sz-border); --sz-plan-accent: var(--sz-brand); position: relative; display: flex; flex-direction: column; gap: .75rem; padding: 1.75rem; background: var(--sz-plan-bg); border: 1px solid var(--sz-plan-border); border-radius: var(--sz-radius); box-sizing: border-box; height: 100%; }
.sz-plan.v-featured-yes { --sz-plan-border: var(--sz-plan-accent); border-width: 2px; box-shadow: var(--sz-shadow); }
.sz-plan__badge { position: absolute; top: -.8rem; left: 50%; transform: translateX(-50%); padding: .2rem .8rem; border-radius: var(--sz-radius-pill); background: var(--sz-plan-accent); color: var(--sz-on-brand); font-size: .8rem; font-weight: 600; white-space: nowrap; }
.sz-plan__name { margin: 0; font-size: 1.2rem; }
.sz-plan__price { margin: 0; }
.sz-plan__amount { font-family: var(--sz-font-display); font-size: 2.4rem; font-weight: 700; line-height: 1; }
.sz-plan__period, .sz-plan__summary { color: var(--sz-muted); } .sz-plan__summary { margin: 0; }
.sz-plan__features { list-style: none; margin: .5rem 0; padding: 0; display: grid; gap: .45rem; }
.sz-plan__features li { position: relative; padding-left: 1.6rem; }
.sz-plan__features li::before { content: "\2713"; position: absolute; left: 0; color: var(--sz-plan-accent); font-weight: 700; }
.sz-plan__cta { margin-top: auto; text-align: center; }
CSS),

            // ---- Map ----
            $t('Map and hours', 'map', 'sections', '⌖',
                [
                    $f('heading', 'Heading'), $f('address', 'Address (empty = the address in Site details)', 'textarea'),
                    $f('lat', 'Latitude (e.g. 59.9139)'), $f('lon', 'Longitude (e.g. 10.7522)'), $f('zoom', 'Zoom (1–18, default 15)', 'number'),
                    $f('hours_text', 'Opening hours (one per line, "Mon–Fri | 09:00–17:00")', 'code'),
                    $f('preview', 'Preview image shown before the map loads', 'image'),
                ], [],
                [$v('layout', 'Layout', ['side' => 'Details beside the map', 'stacked' => 'Details below the map']), $v('height', 'Map height', ['m' => 'Medium', 's' => 'Short', 'l' => 'Tall'])],
                '<section class="sz-map wrap {{variant_class}}"><div class="sz-map__info">{{#if heading}}<h2 class="sz-map__title">{{heading}}</h2>{{/if}}{{#if m_address}}<address class="sz-map__address">{{m_address}}</address>{{/if}}{{#if hours}}<dl class="sz-map__hours">{{#each hours}}<div><dt>{{day}}</dt><dd>{{time}}</dd></div>{{/each}}</dl>{{/if}}<a class="sz-map__open" href="{{m_link}}" rel="noopener">{{m_open}}</a></div>'
                . '{{#if m_embed}}<div class="sz-map__frame" data-sz-map="{{m_embed}}">{{#if preview}}<img class="sz-map__preview" src="{{preview}}" alt="" loading="lazy" decoding="async">{{/if}}<div class="sz-map__ask"><p>{{m_notice}}</p><button type="button" class="btn sz-map__load">{{m_load}}</button></div></div>{{/if}}</section>',
                <<<'CSS'
.sz-map { --sz-map-h: 24rem; display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 2fr); gap: var(--sz-gap-l); padding: 2.5rem 0; align-items: start; }
.sz-map.v-height-s { --sz-map-h: 16rem; } .sz-map.v-height-l { --sz-map-h: 32rem; }
.sz-map.v-layout-stacked { grid-template-columns: minmax(0, 1fr); }
.sz-map__title { margin: 0 0 .75rem; font-family: var(--sz-font-display); }
.sz-map__address { font-style: normal; white-space: pre-line; margin-bottom: 1rem; }
.sz-map__hours { margin: 0 0 1rem; display: grid; gap: .25rem; }
.sz-map__hours div { display: flex; justify-content: space-between; gap: 1rem; border-bottom: 1px solid var(--sz-border); padding: .3rem 0; }
.sz-map__hours dt { font-weight: 600; } .sz-map__hours dd { margin: 0; color: var(--sz-muted); }
.sz-map__open { font-weight: 600; }
.sz-map__frame { position: relative; min-height: var(--sz-map-h); border-radius: var(--sz-radius); overflow: hidden; background: var(--sz-surface-alt); border: 1px solid var(--sz-border); }
.sz-map__preview { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; opacity: .55; }
.sz-map__ask { position: relative; min-height: var(--sz-map-h); display: grid; place-content: center; justify-items: center; gap: .75rem; padding: 1.5rem; text-align: center; }
.sz-map__ask p { margin: 0; max-width: 28rem; color: var(--sz-muted); font-size: .9rem; }
.sz-map__frame iframe { display: block; width: 100%; height: var(--sz-map-h); border: 0; }
@media (max-width: 800px) { .sz-map { grid-template-columns: minmax(0, 1fr); } }
CSS,
                <<<'JS'
document.querySelectorAll('[data-sz-map]').forEach(function (box) {
  var btn = box.querySelector('.sz-map__load');
  if (!btn) return;
  btn.addEventListener('click', function () {
    var f = document.createElement('iframe');
    f.src = box.getAttribute('data-sz-map'); f.loading = 'lazy'; f.referrerPolicy = 'no-referrer'; f.title = 'Map';
    box.replaceChildren(f);
  });
});
JS),

            // ---- On this page (table of contents) ----
            $t('On this page', 'toc', 'content', '☷', [$f('title', 'Title (empty = "On this page" in the site language)')], [],
                [
                    $v('levels', 'Headings to list', ['2' => 'H2 only', '23' => 'H2 and H3', '234' => 'H2 to H4']),
                    $v('style', 'Style', ['plain' => 'Plain', 'boxed' => 'Boxed']),
                    $v('sticky', 'Position', ['flow' => 'In the flow', 'sticky' => 'Sticks while scrolling']),
                ],
                '<nav class="sz-toc wrap {{variant_class}}" aria-label="{{toc_title}}" data-sz-toc="{{toc_levels}}" data-sz-toc-title="{{toc_title}}"><p class="sz-toc__title">{{toc_title}}</p><ol class="sz-toc__list"></ol></nav>',
                <<<'CSS'
.sz-toc { padding: 1rem 0; }
.sz-toc__title { margin: 0 0 .5rem; font-weight: 700; font-family: var(--sz-font-display); }
.sz-toc__list { margin: 0; padding: 0; list-style: none; display: grid; gap: .3rem; }
.sz-toc__list a { text-decoration: none; color: var(--sz-muted); }
.sz-toc__list a:is(:hover, :focus-visible, [aria-current]) { color: var(--sz-brand); text-decoration: underline; }
.sz-toc__list a[aria-current] { font-weight: 600; }
.sz-toc__l3 { padding-left: 1rem; } .sz-toc__l4 { padding-left: 2rem; font-size: .92em; }
.sz-toc.v-style-boxed { padding: 1.1rem 1.4rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius); background: var(--sz-surface-alt); box-sizing: border-box; }
.sz-toc.v-sticky-sticky { position: sticky; top: 1rem; }
@media (max-width: 800px) { .sz-toc.v-sticky-sticky { position: static; } }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-toc').forEach(function (root) {
  var links = [].slice.call(root.querySelectorAll('a[href^="#"]'));
  if (!links.length || !('IntersectionObserver' in window)) return;
  var targets = links.map(function (a) { return document.getElementById(decodeURIComponent(a.getAttribute('href').slice(1))); });
  function mark() {
    var cur = -1;
    targets.forEach(function (t, i) { if (t && t.getBoundingClientRect().top <= window.innerHeight * 0.3) cur = i; });
    links.forEach(function (a, i) { if (i === cur) a.setAttribute('aria-current', 'location'); else a.removeAttribute('aria-current'); });
  }
  var tick = false;
  window.addEventListener('scroll', function () { if (tick) return; tick = true; requestAnimationFrame(function () { tick = false; mark(); }); }, { passive: true });
  mark();
});
JS),

            // ---- Countdown ----
            $t('Countdown', 'countdown', 'sections', '⏱',
                [$f('heading', 'Heading'), $f('date', 'Date', 'date'), $f('time', 'Time (e.g. 18:00; empty = start of the day)'), $f('done', 'Message when it has started')], [],
                [$v('units', 'Show', ['dhms' => 'Days, hours, minutes, seconds', 'dhm' => 'Days, hours, minutes', 'd' => 'Days only']), $v('align', 'Align', ['center' => 'Centered', 'left' => 'Left'])],
                '<section class="sz-cd wrap {{variant_class}}"{{#if cd_iso}} data-sz-until="{{cd_iso}}" data-sz-units="{{variant_units}}"{{/if}}>{{#if heading}}<h2 class="sz-cd__title">{{heading}}</h2>{{/if}}<p class="sz-cd__when">{{cd_when}}</p><div class="sz-cd__grid" role="timer" hidden><div class="sz-cd__cell"><span class="sz-cd__n" data-u="d">0</span><span class="sz-cd__l">{{cd_days}}</span></div><div class="sz-cd__cell" data-unit="h"><span class="sz-cd__n" data-u="h">0</span><span class="sz-cd__l">{{cd_hours}}</span></div><div class="sz-cd__cell" data-unit="m"><span class="sz-cd__n" data-u="m">0</span><span class="sz-cd__l">{{cd_minutes}}</span></div><div class="sz-cd__cell" data-unit="s"><span class="sz-cd__n" data-u="s">0</span><span class="sz-cd__l">{{cd_seconds}}</span></div></div>{{#if done}}<p class="sz-cd__done" hidden>{{done}}</p>{{/if}}</section>',
                <<<'CSS'
.sz-cd { padding: 2.5rem 0; text-align: center; }
.sz-cd.v-align-left { text-align: left; }
.sz-cd__title { margin: 0 0 .5rem; font-family: var(--sz-font-display); }
.sz-cd__when { margin: 0 0 1rem; color: var(--sz-muted); }
.sz-cd__grid { display: inline-flex; gap: var(--sz-gap); flex-wrap: wrap; justify-content: center; }
.sz-cd__grid[hidden] { display: none; }
.sz-cd__cell { min-width: 5.5rem; padding: 1rem .75rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius); background: var(--sz-surface); }
.sz-cd__n { display: block; font-family: var(--sz-font-display); font-size: clamp(2rem, 6vw, 3rem); font-weight: 700; line-height: 1; color: var(--sz-cd-accent, var(--sz-brand)); font-variant-numeric: tabular-nums; }
.sz-cd__l { display: block; margin-top: .35rem; color: var(--sz-muted); font-size: .85rem; text-transform: uppercase; letter-spacing: .06em; }
.sz-cd__done { margin: 0; font-size: 1.3rem; font-weight: 600; }
.sz-cd.is-done .sz-cd__when, .sz-cd.is-done .sz-cd__grid { display: none; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-cd[data-sz-until]').forEach(function (root) {
  var end = Date.parse(root.getAttribute('data-sz-until'));
  if (isNaN(end)) return;
  var units = root.getAttribute('data-sz-units') || 'dhms', grid = root.querySelector('.sz-cd__grid'), done = root.querySelector('.sz-cd__done');
  var cells = { d: root.querySelector('[data-u=d]'), h: root.querySelector('[data-u=h]'), m: root.querySelector('[data-u=m]'), s: root.querySelector('[data-u=s]') };
  ['h', 'm', 's'].forEach(function (u) { if (units.indexOf(u) < 0) cells[u].parentNode.hidden = true; });
  grid.hidden = false;
  var timer;
  function tick() {
    var left = Math.max(0, end - Date.now());
    if (left === 0) {
      root.classList.add('is-done'); if (done) done.hidden = false; else grid.hidden = true;
      clearInterval(timer); return;
    }
    var s = Math.floor(left / 1000);
    cells.d.textContent = Math.floor(s / 86400); cells.h.textContent = Math.floor(s % 86400 / 3600);
    cells.m.textContent = Math.floor(s % 3600 / 60); cells.s.textContent = s % 60;
  }
  tick();
  if (end > Date.now()) timer = setInterval(tick, units.indexOf('s') >= 0 ? 1000 : 30000);
});
JS),

            // ---- Before / after ----
            $t('Before and after', 'compare', 'media', '◐',
                [
                    $f('before', 'Before image', 'image'), $f('before_alt', 'Before: alt text'), $f('after', 'After image', 'image'), $f('after_alt', 'After: alt text'),
                    $f('before_label', 'Before label (empty = "Before")'), $f('after_label', 'After label (empty = "After")'), $f('caption', 'Caption'),
                ], [],
                [$v('start', 'Starting position', ['50' => 'Middle', '25' => 'Mostly after', '75' => 'Mostly before']), $v('ratio', 'Image shape', ['landscape' => 'Landscape (4:3)', 'wide' => 'Wide (16:9)', 'square' => 'Square'])],
                '<figure class="sz-cmp wrap {{variant_class}}" style="--sz-cmp-pos:{{variant_start}}%"><div class="sz-cmp__stage"><img class="sz-cmp__img sz-cmp__after" src="{{after}}" alt="{{after_alt}}" loading="lazy" decoding="async"><img class="sz-cmp__img sz-cmp__before" src="{{before}}" alt="{{before_alt}}" loading="lazy" decoding="async"><span class="sz-cmp__tag sz-cmp__tag--before">{{cmp_before}}</span><span class="sz-cmp__tag sz-cmp__tag--after">{{cmp_after}}</span><span class="sz-cmp__bar" aria-hidden="true"></span><input class="sz-cmp__range" type="range" min="0" max="100" value="{{variant_start}}" aria-label="{{cmp_label}}" hidden></div>{{#if caption}}<figcaption>{{caption}}</figcaption>{{/if}}</figure>',
                <<<'CSS'
.sz-cmp { --sz-cmp-pos: 50%; --sz-cmp-ratio: 4 / 3; margin: 1.5rem auto; max-width: 56rem; }
.sz-cmp.v-ratio-wide { --sz-cmp-ratio: 16 / 9; } .sz-cmp.v-ratio-square { --sz-cmp-ratio: 1; }
.sz-cmp__stage { position: relative; overflow: hidden; aspect-ratio: var(--sz-cmp-ratio); border-radius: var(--sz-radius); background: var(--sz-surface-alt); }
.sz-cmp__img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; display: block; }
.sz-cmp__before { clip-path: inset(0 calc(100% - var(--sz-cmp-pos)) 0 0); }
.sz-cmp__bar { position: absolute; top: 0; bottom: 0; left: var(--sz-cmp-pos); width: 3px; margin-left: -1.5px; background: var(--sz-on-brand); box-shadow: 0 0 0 1px var(--sz-overlay); pointer-events: none; }
.sz-cmp__bar::after { content: "\2194"; position: absolute; top: 50%; left: 50%; transform: translate(-50%, -50%); width: 2.5rem; height: 2.5rem; border-radius: 50%; background: var(--sz-brand); color: var(--sz-on-brand); display: grid; place-items: center; font-size: 1.1rem; }
.sz-cmp__tag { position: absolute; bottom: .75rem; padding: .2rem .65rem; border-radius: var(--sz-radius-pill); background: var(--sz-overlay); color: var(--sz-on-brand); font-size: .8rem; pointer-events: none; }
.sz-cmp__tag--before { left: .75rem; } .sz-cmp__tag--after { right: .75rem; }
.sz-cmp__range { position: absolute; inset: 0; width: 100%; height: 100%; margin: 0; opacity: 0; cursor: ew-resize; }
.sz-cmp__range:focus-visible ~ .sz-cmp__bar::after { outline: 3px solid var(--sz-focus); outline-offset: 3px; }
.sz-cmp figcaption { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-cmp').forEach(function (root) {
  var range = root.querySelector('.sz-cmp__range');
  if (!range) return;
  range.hidden = false;
  function set() { root.style.setProperty('--sz-cmp-pos', range.value + '%'); }
  range.addEventListener('input', set); set();
});
JS),

            // ---- Newsletter signup ----
            $t('Newsletter signup', 'newsletter', 'sections', '✉',
                [
                    $f('heading', 'Heading'), $f('text', 'Text', 'richtext'),
                    $f('action', 'Form address from your newsletter service (https://…; the block stays empty until this is set)', 'url'),
                    $f('email_name', 'Email field name the service expects (e.g. EMAIL for Mailchimp; empty = email)'),
                    $f('hidden_text', 'Hidden fields the service gives you (one per line, name=value)', 'code'),
                    $f('button_label', 'Button label'), $f('consent', 'Consent text with a checkbox (empty = none)'),
                ], [],
                [$v('layout', 'Layout', ['inline' => 'Field and button in a row', 'stacked' => 'Stacked']), $v('surface', 'Surface', ['filled' => 'Filled', 'outlined' => 'Outlined', 'plain' => 'Plain']), $v('target', 'After sending', ['same' => 'Same tab', 'new' => 'New tab'])],
                '{{#if nl_action}}<section class="sz-news wrap {{variant_class}}">{{#if heading}}<h2 class="sz-news__title">{{heading}}</h2>{{/if}}{{#if text}}<div class="sz-news__text">{{{text}}}</div>{{/if}}<form class="sz-news__form" action="{{nl_action}}" method="post"{{#if nl_newtab}} target="_blank" rel="noopener"{{/if}}><label class="sz-visually-hidden" for="{{nl_id}}">{{nl_label}}</label><input id="{{nl_id}}" class="sz-news__input" type="email" name="{{nl_email}}" placeholder="{{nl_label}}" autocomplete="email" required>{{#each nl_hidden}}<input type="hidden" name="{{name}}" value="{{value}}">{{/each}}<button class="btn sz-news__button" type="submit">{{nl_button}}</button>{{#if consent}}<label class="sz-news__consent"><input type="checkbox" required> <span>{{consent}}</span></label>{{/if}}</form></section>{{/if}}',
                <<<'CSS'
.sz-news { --sz-news-bg: var(--sz-surface-alt); padding: 2rem; margin-block: 1.5rem; border-radius: var(--sz-radius); background: var(--sz-news-bg); box-sizing: border-box; }
.sz-news.v-surface-outlined { background: transparent; border: 1px solid var(--sz-border); } .sz-news.v-surface-plain { background: transparent; padding-inline: 0; }
.sz-news__title { margin: 0 0 .4rem; font-family: var(--sz-font-display); }
.sz-news__text > :first-child { margin-top: 0; } .sz-news__text > :last-child { margin-bottom: 0; }
.sz-news__form { display: flex; flex-wrap: wrap; gap: .6rem; margin-top: 1rem; align-items: stretch; }
.sz-news__input { flex: 1 1 14rem; min-width: 0; padding: .7rem .9rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius-sm); font: inherit; background: var(--sz-surface); color: var(--sz-text); }
.sz-news__input:focus-visible { outline: 2px solid var(--sz-focus); outline-offset: 1px; }
.sz-news__consent { flex: 1 1 100%; display: flex; gap: .5rem; align-items: flex-start; color: var(--sz-muted); font-size: .88rem; }
.sz-news.v-layout-stacked .sz-news__form { flex-direction: column; } .sz-news.v-layout-stacked .sz-news__input { flex: none; }
CSS),

            // ---- Events ----
            $t('Events', 'events', 'sections', '▦', [$f('empty', 'Text when nothing is coming up')], ['events'],
                [
                    $v('past', 'Past events', ['hide' => 'Hide automatically', 'dim' => 'Show, dimmed']),
                    $v('style', 'Style', ['list' => 'List', 'cards' => 'Cards']),
                ],
                '<section class="sz-events wrap {{variant_class}}"><div class="sz-events__list">{{slot:events}}</div>{{#if empty}}<p class="sz-events__empty" hidden>{{empty}}</p>{{/if}}</section>',
                <<<'CSS'
.sz-events { padding: 2rem 0; }
.sz-events__list { display: grid; gap: 0; }
.sz-events.v-style-cards .sz-events__list { grid-template-columns: repeat(auto-fill, minmax(16rem, 1fr)); gap: var(--sz-gap); }
.sz-events.v-past-hide .sz-event.is-past { display: none; }
.sz-events.v-past-dim .sz-event.is-past { opacity: .55; }
.sz-events__empty { color: var(--sz-muted); }
.sz-event { display: grid; grid-template-columns: 4.5rem minmax(0, 1fr) auto; gap: 1rem; align-items: center; padding: 1.1rem 0; border-bottom: 1px solid var(--sz-border); }
.sz-events.v-style-cards .sz-event { grid-template-columns: minmax(0, 1fr); align-items: start; padding: 1.25rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius); background: var(--sz-surface); }
.sz-event__date { text-align: center; line-height: 1.1; }
.sz-events.v-style-cards .sz-event__date { text-align: left; display: flex; gap: .4rem; align-items: baseline; }
.sz-event__day { display: block; font-family: var(--sz-font-display); font-size: 1.9rem; font-weight: 700; color: var(--sz-brand); }
.sz-events.v-style-cards .sz-event__day { display: inline; font-size: 1.4rem; }
.sz-event__month { display: block; text-transform: uppercase; font-size: .8rem; letter-spacing: .06em; color: var(--sz-muted); }
.sz-events.v-style-cards .sz-event__month { display: inline; }
.sz-event__title { margin: 0 0 .15rem; font-size: 1.1rem; }
.sz-event__meta { color: var(--sz-muted); font-size: .9rem; }
.sz-event__text > :first-child { margin-top: .4rem; } .sz-event__text > :last-child { margin-bottom: 0; }
.sz-event__link { font-weight: 600; white-space: nowrap; }
@media (max-width: 600px) { .sz-event { grid-template-columns: 3.5rem minmax(0, 1fr); } .sz-event__link { grid-column: 2; } }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-events').forEach(function (root) {
  var now = new Date(), today = now.getFullYear() + '-' + ('0' + (now.getMonth() + 1)).slice(-2) + '-' + ('0' + now.getDate()).slice(-2);
  var items = root.querySelectorAll('.sz-event[data-sz-end]'), upcoming = 0;
  items.forEach(function (e) {
    var past = e.getAttribute('data-sz-end') < today;
    e.classList.toggle('is-past', past);
    if (!past) upcoming++;
  });
  var empty = root.querySelector('.sz-events__empty');
  if (empty) empty.hidden = upcoming > 0 || !root.classList.contains('v-past-hide');
});
JS),
            $t('Event', 'event', 'content', '▦',
                [
                    $f('date', 'Date', 'date'), $f('end_date', 'Last day (empty = same day)', 'date'), $f('time', 'Time (e.g. 18:00)'),
                    $f('title', 'Title'), $f('place', 'Place'), $f('text', 'Details', 'richtext'),
                    $f('link_label', 'Link label'), $f('url', 'Link', 'url'),
                ], [], [],
                '<article class="sz-event{{#if ev_past}} is-past{{/if}}" data-sz-end="{{ev_end}}"><div class="sz-event__date"><time datetime="{{ev_start}}"><span class="sz-event__day">{{ev_day}}</span> <span class="sz-event__month">{{ev_month}}</span></time></div><div class="sz-event__body"><h3 class="sz-event__title">{{title}}</h3><div class="sz-event__meta">{{ev_when}}{{#if place}} · {{place}}{{/if}}</div>{{#if text}}<div class="sz-event__text">{{{text}}}</div>{{/if}}</div>{{#if url}}<a class="sz-event__link" href="{{url}}">{{ev_link}}</a>{{/if}}</article>',
                ''),
        ];
    }

    /** Hooks for the Design → Block style panel. @return array<string, list<array<string, string>>> */
    public static function hooks(): array
    {
        $c = static fn(string $n, string $l): array => ['name' => $n, 'label' => $l, 'type' => 'color'];
        return [
            'stat' => [$c('--sz-stat-color', 'Number colour')],
            'testimonial' => [$c('--sz-testi-bg', 'Background'), $c('--sz-testi-border', 'Border')],
            'plan' => [$c('--sz-plan-bg', 'Background'), $c('--sz-plan-border', 'Border'), $c('--sz-plan-accent', 'Accent')],
            'logos' => [['name' => '--sz-logo-h', 'label' => 'Logo height', 'type' => 'length']],
            'countdown' => [$c('--sz-cd-accent', 'Number colour')],
            'newsletter' => [$c('--sz-news-bg', 'Background')],
            'map' => [['name' => '--sz-map-h', 'label' => 'Map height', 'type' => 'length']],
        ];
    }

    /**
     * Extra template keys for these blocks.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function context(string $slug, array $data): array
    {
        switch ($slug) {
            case 'stat':
                return self::statContext((string) ($data['value'] ?? ''));
            case 'plan':
                $lines = [];
                foreach (preg_split('/\R/', (string) ($data['features_text'] ?? '')) ?: [] as $line) {
                    if (trim($line) !== '') {
                        $lines[] = ['text' => trim($line)];
                    }
                }
                return ['features' => $lines];
            case 'map':
                return self::mapContext($data);
            case 'event':
                return self::eventContext($data);
            case 'gallery':
                return ['g_prev' => SiteTexts::get('gallery_prev'), 'g_next' => SiteTexts::get('gallery_next'), 'g_close' => SiteTexts::get('dialog_close')];
            case 'compare':
                $b = trim((string) ($data['before_label'] ?? ''));
                $a = trim((string) ($data['after_label'] ?? ''));
                return ['cmp_before' => $b !== '' ? $b : SiteTexts::get('compare_before'), 'cmp_after' => $a !== '' ? $a : SiteTexts::get('compare_after'), 'cmp_label' => SiteTexts::get('compare_label')];
            case 'newsletter':
                return self::newsletterContext($data);
            case 'toc':
                $levels = (string) ($data['variant_levels'] ?? '2');
                $title = trim((string) ($data['title'] ?? ''));
                return ['toc_levels' => in_array($levels, ['2', '23', '234'], true) ? $levels : '2', 'toc_title' => $title !== '' ? $title : SiteTexts::get('toc_label')];
            case 'countdown':
                return self::countdownContext($data);
        }
        return [];
    }

    /** Split "1,200+" into a prefix, an integer to count up to, its thousands separator and a suffix. */
    private static function statContext(string $value): array
    {
        $none = ['st_to' => '', 'st_sep' => '', 'st_pre' => '', 'st_post' => ''];
        if (preg_match('/^(\D*?)(\d{1,3}(?:([ ,.\x{00A0}])\d{3})+|\d+)(\D*)$/u', trim($value), $m) !== 1) {
            return $none;
        }
        $sep = $m[3] ?? '';
        $digits = preg_replace('/\D/', '', $m[2]) ?? '';
        if ($digits === '' || strlen($digits) > 12) {
            return $none;
        }
        return ['st_to' => $digits, 'st_sep' => $sep, 'st_pre' => $m[1], 'st_post' => $m[4]];
    }

    /** @param array<string, mixed> $data */
    private static function mapContext(array $data): array
    {
        $address = trim((string) ($data['address'] ?? ''));
        if ($address === '') {
            $address = trim(str_replace(', ', "\n", (string) (SiteDetails::tokens()['address'] ?? '')));
        }
        $lat = is_numeric($data['lat'] ?? null) ? (float) $data['lat'] : null;
        $lon = is_numeric($data['lon'] ?? null) ? (float) $data['lon'] : null;
        $ok = $lat !== null && $lon !== null && abs($lat) <= 90 && abs($lon) <= 180;
        $zoom = max(1, min(18, (int) ($data['zoom'] ?? 0) ?: 15));
        $embed = '';
        if ($ok) {
            $span = 360 / (2 ** $zoom) * 1.5;
            $bbox = sprintf('%.5f,%.5f,%.5f,%.5f', $lon - $span, $lat - $span / 2, $lon + $span, $lat + $span / 2);
            $embed = 'https://www.openstreetmap.org/export/embed.html?bbox=' . $bbox . '&layer=mapnik&marker=' . sprintf('%.5f,%.5f', $lat, $lon);
            $link = sprintf('https://www.openstreetmap.org/?mlat=%.5f&mlon=%.5f#map=%d/%.5f/%.5f', $lat, $lon, $zoom, $lat, $lon);
        } else {
            $link = 'https://www.openstreetmap.org/search?query=' . rawurlencode(str_replace("\n", ', ', $address));
        }
        $hours = [];
        foreach (preg_split('/\R/', (string) ($data['hours_text'] ?? '')) ?: [] as $line) {
            if (trim($line) === '') {
                continue;
            }
            $parts = array_map('trim', explode('|', $line, 2));
            $hours[] = ['day' => $parts[0], 'time' => $parts[1] ?? ''];
        }
        return [
            'm_address' => $address, 'm_embed' => $embed, 'm_link' => $link, 'hours' => $hours,
            'm_open' => SiteTexts::get('map_open'), 'm_load' => SiteTexts::get('map_load'), 'm_notice' => SiteTexts::get('map_notice'),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function newsletterContext(array $data): array
    {
        $action = trim((string) ($data['action'] ?? ''));
        $action = preg_match('#^https://[^\s"<>]+$#i', $action) === 1 ? $action : '';
        $name = trim((string) ($data['email_name'] ?? ''));
        $hidden = [];
        foreach (preg_split('/\R/', (string) ($data['hidden_text'] ?? '')) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z0-9_\-\[\]]{1,60})\s*=\s*(.*?)\s*$/', $line, $m) === 1) {
                $hidden[] = ['name' => $m[1], 'value' => $m[2]];
            }
        }
        $button = trim((string) ($data['button_label'] ?? ''));
        return [
            'nl_action' => $action,
            'nl_email' => preg_match('/^[A-Za-z0-9_\-\[\]]{1,60}$/', $name) === 1 ? $name : 'email',
            'nl_hidden' => array_slice($hidden, 0, 20),
            'nl_label' => SiteTexts::get('newsletter_email'),
            'nl_button' => $button !== '' ? $button : SiteTexts::get('newsletter_join'),
            'nl_newtab' => ($data['variant_target'] ?? '') === 'new' ? '1' : '',
            'nl_id' => 'sz-news-' . substr(md5($action . $name . (string) ($data['heading'] ?? '')), 0, 6),
        ];
    }

    /** @param array<string, mixed> $data */
    private static function countdownContext(array $data): array
    {
        $date = self::isoDate((string) ($data['date'] ?? ''));
        $time = trim((string) ($data['time'] ?? ''));
        $time = preg_match('/^\d{1,2}:\d{2}$/', $time) === 1 ? str_pad($time, 5, '0', STR_PAD_LEFT) : '00:00';
        $out = ['cd_days' => SiteTexts::get('cd_days'), 'cd_hours' => SiteTexts::get('cd_hours'), 'cd_minutes' => SiteTexts::get('cd_minutes'), 'cd_seconds' => SiteTexts::get('cd_seconds'), 'cd_iso' => '', 'cd_when' => ''];
        if ($date === '') {
            return $out;
        }
        try {
            // The date and time are in the site's own time zone, whoever opens the page.
            $at = new DateTimeImmutable($date . ' ' . $time . ':00');
        } catch (Throwable) {
            return $out;
        }
        $out['cd_iso'] = $at->format('c');
        $out['cd_when'] = self::longDate($date) . ($time !== '00:00' ? ', ' . $time : '');
        return $out;
    }

    /** @param array<string, mixed> $data */
    private static function eventContext(array $data): array
    {
        $start = self::isoDate((string) ($data['date'] ?? ''));
        $end = self::isoDate((string) ($data['end_date'] ?? ''));
        if ($end === '' || $end < $start) {
            $end = $start;
        }
        $label = trim((string) ($data['link_label'] ?? ''));
        $time = trim((string) ($data['time'] ?? ''));
        $when = $start === '' ? '' : self::longDate($start) . ($end !== $start ? ' – ' . self::longDate($end) : '') . ($time !== '' ? ', ' . $time : '');
        return [
            'ev_start' => $start, 'ev_end' => $end !== '' ? $end : '9999-12-31',
            'ev_past' => $end !== '' && $end < date('Y-m-d') ? '1' : '',
            'ev_day' => $start !== '' ? (string) (int) substr($start, 8, 2) : '',
            'ev_month' => $start !== '' ? self::monthName((int) substr($start, 5, 2), true) : '',
            'ev_when' => $when,
            'ev_link' => $label !== '' ? $label : SiteTexts::get('event_more'),
        ];
    }

    public static function isoDate(string $v): string
    {
        $v = trim($v);
        if (preg_match('/^(\d{4})-(\d{2})-(\d{2})/', $v, $m) === 1 && checkdate((int) $m[2], (int) $m[3], (int) $m[1])) {
            return $m[1] . '-' . $m[2] . '-' . $m[3];
        }
        return '';
    }

    private static function monthName(int $n, bool $short): string
    {
        $names = SiteTexts::get('months');
        $list = array_map('trim', explode(',', $names));
        $name = $list[$n - 1] ?? '';
        return $short && function_exists('mb_substr') && mb_strlen($name) > 4 ? mb_substr($name, 0, 3) : $name;
    }

    private static function longDate(string $iso): string
    {
        return (int) substr($iso, 8, 2) . '. ' . self::monthName((int) substr($iso, 5, 2), false) . ' ' . substr($iso, 0, 4);
    }

    /**
     * Event objects from a block tree, for the Event structured data. Past events are left out.
     *
     * @param array<int, mixed> $tree
     * @return list<array{name: string, start: string, end: string, place: string, url: string}>
     */
    public static function eventsFromTree(array $tree): array
    {
        $out = [];
        $today = date('Y-m-d');
        $walk = static function (array $nodes) use (&$walk, &$out, $today): void {
            foreach ($nodes as $node) {
                if (!is_array($node)) {
                    continue;
                }
                $data = is_array($node['data'] ?? null) ? $node['data'] : [];
                if (($node['block_type']['slug'] ?? '') === 'event') {
                    $start = self::isoDate((string) ($data['date'] ?? ''));
                    $end = self::isoDate((string) ($data['end_date'] ?? ''));
                    $name = trim(strip_tags((string) ($data['title'] ?? '')));
                    if ($start !== '' && $name !== '' && ($end === '' ? $start : $end) >= $today) {
                        $time = trim((string) ($data['time'] ?? ''));
                        $out[] = [
                            'name' => $name,
                            'start' => $start . (preg_match('/^\d{1,2}:\d{2}$/', $time) === 1 ? 'T' . str_pad($time, 5, '0', STR_PAD_LEFT) : ''),
                            'end' => $end,
                            'place' => trim(strip_tags((string) ($data['place'] ?? ''))),
                            'url' => trim((string) ($data['url'] ?? '')),
                        ];
                    }
                }
                if (is_array($node['children'] ?? null)) {
                    $walk($node['children']);
                }
            }
        };
        $walk($tree);
        return $out;
    }
}
