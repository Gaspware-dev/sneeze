<?php

declare(strict_types=1);

/**
 * Core block types added after the first seed (layout, media, lists, tables, embeds, accordions, tabs).
 *
 * All of them publish as plain HTML. Interactive ones (tabs, gallery lightbox, embed) start from
 * markup that works without script and use a few lines of inline JS to enhance it.
 * Database::ensureCoreBlocks() adds the missing ones to installs created earlier.
 */
final class CoreBlocks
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
        $f = static fn(string $name, string $label, string $type = 'text', array $extra = []): array => ['name' => $name, 'label' => $label, 'type' => $type] + $extra;
        $v = static fn(string $name, string $label, array $pairs): array => ['name' => $name, 'label' => $label, 'options' => $opt($pairs)];

        return BlockStyle::withHooks(array_merge([
            $t('Button', 'button', 'content', '▭',
                [$f('label', 'Label'), $f('url', 'URL', 'url')], [],
                [
                    $v('style', 'Style', ['primary' => 'Primary', 'secondary' => 'Secondary', 'outline' => 'Outline']),
                    $v('size', 'Size', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large']),
                    $v('align', 'Align', ['left' => 'Left', 'center' => 'Centered', 'right' => 'Right']),
                    $v('target', 'Opens in', ['same' => 'Same tab', 'new' => 'New tab']),
                ],
                '<div class="sz-button wrap {{variant_class}}"><a class="sz-btn {{variant_class}}" href="{{url}}"{{#if newtab}} target="_blank" rel="noopener"{{/if}}>{{label}}</a></div>',
                <<<'CSS'
.sz-button { padding: .5rem 0; }
.sz-button.v-align-left { text-align: left; }
.sz-button.v-align-center { text-align: center; }
.sz-button.v-align-right { text-align: right; }
.sz-btn { --sz-btn-bg: var(--sz-brand); --sz-btn-fg: var(--sz-on-brand); --sz-btn-radius: var(--sz-radius); --sz-btn-pad: .7rem 1.3rem; --sz-btn-size: 1em;
  display: inline-block; padding: var(--sz-btn-pad); border-radius: var(--sz-btn-radius); border: 2px solid var(--sz-btn-bg); background: var(--sz-btn-bg); color: var(--sz-btn-fg); font-size: var(--sz-btn-size); font-weight: 600; line-height: 1.3; text-align: center; text-decoration: none; cursor: pointer; transition: filter .15s, background-color .15s; }
.sz-btn.v-style-secondary { --sz-btn-bg: var(--sz-accent); --sz-btn-fg: var(--sz-on-accent); }
.sz-btn.v-style-outline { background: transparent; color: var(--sz-btn-bg); }
.sz-btn.v-size-s { --sz-btn-pad: .4rem .9rem; --sz-btn-size: .9rem; }
.sz-btn.v-size-l { --sz-btn-pad: .95rem 1.8rem; --sz-btn-size: 1.15rem; }
.sz-btn:hover { filter: brightness(.92); color: var(--sz-btn-fg); }
.sz-btn.v-style-outline:hover { color: var(--sz-btn-bg); background: color-mix(in srgb, var(--sz-btn-bg) 10%, transparent); filter: none; }
.sz-btn:focus-visible { outline: 3px solid var(--sz-focus); outline-offset: 2px; }
.sz-buttons .sz-button, .sz-buttons .wrap { width: auto; margin: 0; padding: 0; }
CSS),
            $t('Contact link', 'contact-link', 'content', '☎',
                [$f('kind', 'Type', 'select', ['options' => ['Phone', 'Email', 'WhatsApp', 'Map']]), $f('value', 'Number, address or place'), $f('label', 'Label'),
                    $f('hours', 'Open hours (one per line: Mon-Fri 09:00-17:00). Leave empty to always show', 'code', ['mode' => 'text']),
                    $f('timezone', 'Time zone for the hours (like Europe/Oslo)'), $f('closed_label', 'Text outside the hours (empty hides the link)')], [],
                [$v('style', 'Style', ['primary' => 'Primary', 'outline' => 'Outline', 'text' => 'Text link']), $v('align', 'Align', ['left' => 'Left', 'center' => 'Centered', 'right' => 'Right'])],
                '{{#if cl_href}}<div class="sz-clink wrap {{variant_class}}"><a class="sz-clink__a {{variant_class}}" href="{{cl_href}}"{{#if cl_external}} target="_blank" rel="noopener"{{/if}}{{#if cl_hours}} data-hours="{{cl_hours}}" data-tz="{{cl_tz}}" data-closed="{{closed_label}}"{{/if}}>{{cl_label}}</a></div>{{/if}}',
                <<<'CSS'
.sz-clink { padding: .5rem 0; }
.sz-clink.v-align-center { text-align: center; }
.sz-clink.v-align-right { text-align: right; }
.sz-clink__a { display: inline-block; padding: .7rem 1.3rem; border-radius: var(--sz-radius); border: 2px solid var(--sz-brand); background: var(--sz-brand); color: var(--sz-on-brand); font-weight: 600; text-decoration: none; }
.sz-clink__a.v-style-outline { background: transparent; color: var(--sz-brand); }
.sz-clink__a.v-style-text { background: none; border-color: transparent; color: var(--sz-brand); padding-left: 0; text-decoration: underline; }
.sz-clink__a.is-closed { opacity: .6; pointer-events: none; }
.sz-clink__a:focus-visible { outline: 3px solid var(--sz-focus); outline-offset: 2px; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-clink__a[data-hours]').forEach(function (a) {
  var rules; try { rules = JSON.parse(a.dataset.hours); } catch (e) { return; }
  var parts, tz = a.dataset.tz || undefined;
  try {
    parts = new Intl.DateTimeFormat('en-US', { timeZone: tz, weekday: 'short', hour: '2-digit', minute: '2-digit', hourCycle: 'h23' }).formatToParts(new Date());
  } catch (e) { return; }
  var get = function (t) { return (parts.filter(function (p) { return p.type === t; })[0] || {}).value; };
  var day = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'].indexOf(get('weekday'));
  var min = parseInt(get('hour'), 10) * 60 + parseInt(get('minute'), 10);
  var open = rules.some(function (r) { return r.d.indexOf(day) !== -1 && min >= r.f && min < r.t; });
  if (open) return;
  if (a.dataset.closed) { a.textContent = a.dataset.closed; a.classList.add('is-closed'); a.removeAttribute('href'); }
  else { a.parentNode.hidden = true; }
});
JS),
            $t('Buttons', 'buttons', 'layout', '▭▭', [], ['buttons'],
                [$v('align', 'Align', ['left' => 'Left', 'center' => 'Centered', 'right' => 'Right'])],
                '<div class="sz-buttons wrap {{variant_class}}">{{slot:buttons}}</div>',
                <<<'CSS'
.sz-buttons { display: flex; flex-wrap: wrap; gap: .75rem; padding: 1rem 0; }
.sz-buttons.v-align-center { justify-content: center; }
.sz-buttons.v-align-right { justify-content: flex-end; }
CSS),
            $t('Group', 'group', 'layout', '▦', [], ['content'],
                [
                    $v('layout', 'Layout', ['stack' => 'Stack', 'row' => 'Row', 'grid' => 'Grid']),
                    $v('columns', 'Grid columns', ['2' => '2', '3' => '3', '4' => '4']),
                    $v('gap', 'Gap', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large']),
                    $v('align', 'Align items', ['start' => 'Start', 'center' => 'Center', 'end' => 'End', 'stretch' => 'Stretch']),
                    $v('width', 'Width', ['wrap' => 'Page width', 'narrow' => 'Narrow', 'full' => 'Full']),
                ],
                '<div class="sz-group {{variant_class}}">{{slot:content}}</div>',
                <<<'CSS'
.sz-group { --sz-group-gap: var(--sz-gap); display: flex; flex-direction: column; gap: var(--sz-group-gap); margin: 1rem auto; width: min(100% - 2rem, var(--sz-wrap)); }
.sz-group.v-width-narrow { width: min(100% - 2rem, 42rem); }
.sz-group.v-width-full { width: 100%; }
.sz-group.v-gap-s { --sz-group-gap: var(--sz-gap-s); } .sz-group.v-gap-l { --sz-group-gap: var(--sz-gap-l); }
.sz-group.v-align-start { align-items: flex-start; } .sz-group.v-align-center { align-items: center; }
.sz-group.v-align-end { align-items: flex-end; } .sz-group.v-align-stretch { align-items: stretch; }
.sz-group.v-layout-row { flex-direction: row; flex-wrap: wrap; }
.sz-group.v-layout-row > * { flex: 1 1 14rem; }
.sz-group.v-layout-grid { display: grid; grid-template-columns: repeat(2, 1fr); }
.sz-group.v-layout-grid.v-columns-3 { grid-template-columns: repeat(3, 1fr); }
.sz-group.v-layout-grid.v-columns-4 { grid-template-columns: repeat(4, 1fr); }
@media (max-width: 800px) { .sz-group.v-layout-grid, .sz-group.v-layout-grid.v-columns-3, .sz-group.v-layout-grid.v-columns-4 { grid-template-columns: 1fr; } }
CSS),
            $t('List', 'list', 'content', '☰',
                [$f('items_text', 'Items (one per line)', 'code', ['mode' => 'text'])], [],
                [$v('style', 'Style', ['bullet' => 'Bullets', 'number' => 'Numbered', 'check' => 'Checklist'])],
                <<<'HTML'
{{#if ordered}}<ol class="sz-list wrap {{variant_class}}">{{#each items}}<li>{{text}}</li>{{/each}}</ol>{{/if}}{{#unless ordered}}<ul class="sz-list wrap {{variant_class}}">{{#each items}}<li>{{text}}</li>{{/each}}</ul>{{/unless}}
HTML,
                <<<'CSS'
.sz-list { padding-top: .5rem; padding-bottom: 1rem; }
.sz-list.v-style-check { list-style: none; padding-left: 0; }
.sz-list.v-style-check li { padding-left: 1.75rem; position: relative; }
.sz-list.v-style-check li::before { content: "✓"; position: absolute; left: 0; color: var(--sz-brand); font-weight: 700; }
CSS),
            $t('Separator', 'separator', 'layout', '―', [], [],
                [$v('style', 'Style', ['line' => 'Line', 'dots' => 'Dots', 'thick' => 'Thick'])],
                '<hr class="sz-sep {{variant_class}}">',
                <<<'CSS'
.sz-sep { border: 0; border-top: 1px solid var(--sz-border); margin: 2rem auto; width: min(100% - 2rem, var(--sz-wrap)); }
.sz-sep.v-style-thick { border-top-width: 4px; width: 6rem; }
.sz-sep.v-style-dots { border: 0; height: 1rem; text-align: center; width: auto; }
.sz-sep.v-style-dots::before { content: "···"; letter-spacing: .75em; color: var(--sz-muted); font-size: 1.5rem; }
CSS),
            $t('Section heading', 'section-heading', 'content', 'H¶',
                [$f('eyebrow', 'Eyebrow (small line above)'), $f('heading', 'Heading'), $f('intro', 'Intro', 'richtext')], [],
                [
                    $v('level', 'Heading level', ['h2' => 'H2', 'h1' => 'H1', 'h3' => 'H3', 'h4' => 'H4']),
                    $v('align', 'Align', ['left' => 'Left', 'center' => 'Centered']),
                    $v('eyebrow', 'Eyebrow style', ['plain' => 'Plain', 'badge' => 'Badge', 'pill' => 'Pill']),
                    $v('width', 'Text width', ['normal' => 'Normal', 'narrow' => 'Narrow']),
                    $v('size', 'Heading size', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large']),
                ],
                '<div class="sz-sh wrap {{variant_class}}">{{#if eyebrow}}<p class="sz-eyebrow">{{eyebrow}}</p>{{/if}}{{#if heading}}<{{sh_tag}} class="sz-sh__title">{{heading}}</{{sh_tag}}>{{/if}}{{#if intro}}<div class="sz-sh__intro">{{{intro}}}</div>{{/if}}</div>',
                self::eyebrowCss('.sz-sh') . <<<'CSS'

.sz-sh { padding: 2.5rem 0 1rem; }
.sz-sh__title { margin: 0 0 .5rem; font-family: var(--sz-font-display); }
.sz-sh.v-size-s .sz-sh__title { font-size: 1.4rem; }
.sz-sh.v-size-l .sz-sh__title { font-size: clamp(2rem, 4.5vw, 3rem); line-height: 1.1; }
.sz-sh__intro { color: var(--sz-muted); font-size: 1.1rem; max-width: 42rem; }
.sz-sh__intro > :first-child { margin-top: 0; } .sz-sh__intro > :last-child { margin-bottom: 0; }
.sz-sh.v-width-narrow { max-width: 40rem; }
.sz-sh.v-align-center { text-align: center; }
.sz-sh.v-align-center .sz-sh__intro { margin-inline: auto; }
.sz-sh.v-align-center.v-width-narrow { margin-inline: auto; }
CSS),
            $t('Code', 'code', 'content', '</>',
                [$f('code', 'Code', 'code', ['mode' => 'text']), $f('language', 'Language label (shown above the code)'), $f('caption', 'Caption')], [],
                [
                    $v('copy', 'Copy button', ['on' => 'Show', 'off' => 'Hide']),
                    $v('theme', 'Theme', ['dark' => 'Dark', 'light' => 'Light']),
                    $v('wrap', 'Long lines', ['scroll' => 'Scroll', 'wrap' => 'Wrap']),
                    $v('numbers', 'Line numbers', ['off' => 'Off', 'on' => 'On']),
                ],
                '<figure class="sz-code wrap {{variant_class}}">{{#if language}}<figcaption class="sz-code__lang">{{language}}</figcaption>{{/if}}{{#if copy}}<button type="button" class="sz-code__copy" data-sz-copy data-done="{{code_copied}}">{{code_copy}}</button>{{/if}}<pre tabindex="0"><code{{#if language_class}} class="{{language_class}}"{{/if}}>{{code}}</code></pre>{{#if caption}}<figcaption class="sz-code__cap">{{caption}}</figcaption>{{/if}}</figure>',
                <<<'CSS'
.sz-code { position: relative; margin: 1rem auto 1.5rem; --sz-code-bg: var(--sz-accent); --sz-code-fg: var(--sz-surface); --sz-code-muted: color-mix(in srgb, var(--sz-code-fg) 65%, transparent); }
.sz-code.v-theme-light { --sz-code-bg: var(--sz-surface-alt); --sz-code-fg: var(--sz-accent); --sz-code-muted: var(--sz-muted); }
.sz-code pre { margin: 0; padding: 1rem 1.1rem; background: var(--sz-code-bg); color: var(--sz-code-fg); border: 1px solid var(--color-border, transparent); border-radius: var(--sz-radius); overflow-x: auto; font-size: .92rem; line-height: 1.6; tab-size: 2; }
.sz-code.v-copy-on pre { padding-right: 5rem; }
.sz-code pre code { font-family: var(--sz-font-mono); background: none; padding: 0; color: inherit; }
.sz-code.v-wrap-wrap pre { white-space: pre-wrap; overflow-wrap: anywhere; }
.sz-code.v-numbers-on pre code { display: block; counter-reset: ln; }
.sz-code .sz-code__ln { display: inline-block; width: 2.2em; margin-right: 1em; text-align: right; color: var(--sz-code-muted); user-select: none; }
.sz-code__lang { position: absolute; top: .55rem; left: 1.1rem; font-size: .7rem; letter-spacing: .08em; text-transform: uppercase; color: var(--sz-code-muted); pointer-events: none; }
.sz-code__lang + pre, .sz-code__lang + .sz-code__copy + pre { padding-top: 1.9rem; }
.sz-code__copy { position: absolute; top: .45rem; right: .6rem; padding: .25rem .65rem; border: 1px solid var(--sz-code-muted); border-radius: 999px; background: transparent; color: var(--sz-code-fg); font: inherit; font-size: .75rem; cursor: pointer; }
.sz-code__copy:hover { background: color-mix(in srgb, currentColor 20%, transparent); }
.sz-code__cap { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
                <<<'JS'
(function () {
  var wraps = document.querySelectorAll('.sz-code');
  wraps.forEach(function (w) {
    var btn = w.querySelector('[data-sz-copy]');
    var code = w.querySelector('pre code');
    if (!code) return;
    var raw = code.textContent;
    if (w.classList.contains('v-numbers-on')) {
      code.innerHTML = code.innerHTML.split('\n').map(function (l, i) { return '<span class="sz-code__ln" aria-hidden="true">' + (i + 1) + '</span>' + l; }).join('\n');
    }
    if (!btn) return;
    var label = btn.textContent;
    btn.addEventListener('click', function () {
      var text = raw;
      var done = function () { btn.textContent = btn.dataset.done || 'Copied'; setTimeout(function () { btn.textContent = label; }, 1800); };
      if (navigator.clipboard && navigator.clipboard.writeText) navigator.clipboard.writeText(text).then(done, function () {});
    });
  });
})();
JS),
            $t('Table', 'table', 'content', '▤',
                [
                    $f('caption', 'Caption'),
                    $f('rows_text', 'Rows (one per line, cells split by |)', 'code', ['mode' => 'text']),
                    $f('highlight', 'Highlighted column (number, 1 = first; empty = none)', 'number'),
                ], [],
                [
                    $v('header', 'First row', ['header' => 'Header row', 'none' => 'No header']),
                    $v('stripes', 'Rows', ['plain' => 'Plain', 'striped' => 'Striped']),
                    $v('rowhead', 'First column', ['cell' => 'Normal cells', 'head' => 'Row headings']),
                    $v('density', 'Spacing', ['normal' => 'Normal', 'compact' => 'Compact', 'roomy' => 'Roomy']),
                ],
                <<<'HTML'
<div class="sz-table wrap {{variant_class}}" role="region" aria-label="{{table_label}}" tabindex="0"><table>{{#if caption}}<caption>{{caption}}</caption>{{/if}}{{#if head}}<thead><tr>{{#each head}}<th scope="col" class="{{cls}}">{{text}}</th>{{/each}}</tr></thead>{{/if}}<tbody>{{#each rows}}<tr>{{#each cells}}{{#if th}}<th scope="row" class="{{cls}}">{{text}}</th>{{/if}}{{#unless th}}<td class="{{cls}}">{{text}}</td>{{/unless}}{{/each}}</tr>{{/each}}</tbody></table></div>
HTML,
                <<<'CSS'
.sz-table { overflow-x: auto; padding: 1rem 0 2rem; }
.sz-table:focus-visible { outline: 2px solid var(--sz-brand); outline-offset: 2px; }
.sz-table table { width: 100%; border-collapse: collapse; }
.sz-table caption { text-align: left; color: var(--sz-muted); padding-bottom: .5rem; }
.sz-table th, .sz-table td { text-align: left; padding: .6rem .8rem; border-bottom: 1px solid var(--sz-border); }
.sz-table thead th { border-bottom-width: 2px; }
.sz-table tbody th { font-weight: 600; }
.sz-table.v-stripes-striped tbody tr:nth-child(even) { background: color-mix(in srgb, currentColor 8%, transparent); }
.sz-table.v-density-compact :is(th, td) { padding: .35rem .6rem; font-size: .92em; }
.sz-table.v-density-roomy :is(th, td) { padding: .9rem 1.1rem; }
.sz-table :is(th, td).is-hl { background: color-mix(in srgb, var(--sz-brand) 12%, transparent); box-shadow: inset 0 0 0 0 transparent; }
.sz-table thead th.is-hl { background: var(--sz-brand); color: var(--sz-on-brand); border-bottom-color: var(--sz-brand); }
CSS),
            $t('Video', 'video', 'media', '▶',
                [$f('src', 'Video file', 'image'), $f('poster', 'Poster image', 'image'), $f('caption', 'Caption'), $f('captions', 'Captions file (.vtt)', 'url')], [],
                [$v('loop', 'Playback', ['controls' => 'Controls', 'loop' => 'Looping, muted, no controls'])],
                '<figure class="sz-video wrap {{variant_class}}"><video {{#if poster}}poster="{{poster}}" {{/if}}preload="metadata" playsinline controls><source src="{{src}}">{{#if captions}}<track kind="captions" src="{{captions}}" default>{{/if}}</video>{{#if caption}}<figcaption>{{caption}}</figcaption>{{/if}}</figure>',
                <<<'CSS'
.sz-video { padding: 1rem 0 2rem; margin: 0 auto; }
.sz-video video { width: 100%; border-radius: var(--sz-radius); background: var(--sz-accent); }
.sz-video figcaption { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-video.v-loop-loop video').forEach(function (v) { v.controls = false; v.loop = v.muted = v.autoplay = true; v.play().catch(function () {}); });
JS),
            $t('Audio', 'audio', 'media', '♪',
                [$f('src', 'Audio file', 'image'), $f('title', 'Title'), $f('caption', 'Caption')], [], [],
                '<figure class="sz-audio wrap">{{#if title}}<strong>{{title}}</strong>{{/if}}<audio controls preload="none" src="{{src}}"></audio>{{#if caption}}<figcaption>{{caption}}</figcaption>{{/if}}</figure>',
                <<<'CSS'
.sz-audio { padding: 1rem 0 2rem; margin: 0 auto; }
.sz-audio audio { display: block; width: 100%; margin-top: .4rem; }
.sz-audio figcaption { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS),
            $t('Embed', 'embed', 'media', '⧉',
                [$f('url', 'Link (YouTube, Vimeo, Spotify, Dailymotion, TED, Google Maps, OpenStreetMap, Calendly)', 'url'), $f('title', 'Title (for screen readers)'), $f('caption', 'Caption')], [],
                [],
                <<<'HTML'
<figure class="sz-embed wrap">
  {{#if embed_src}}<div class="sz-embed__frame" data-src="{{embed_src}}" data-title="{{title}}" style="aspect-ratio: {{embed_ratio}}"><a class="sz-embed__play" href="{{url}}" rel="noopener">{{#if title}}{{title}}{{/if}}{{#unless title}}Load {{embed_provider}}{{/unless}}<small>Loads content from {{embed_provider}}</small></a></div>{{/if}}
  {{#unless embed_src}}{{#if url}}<p><a href="{{url}}" rel="noopener">{{url}}</a></p>{{/if}}{{/unless}}
  {{#if caption}}<figcaption>{{caption}}</figcaption>{{/if}}
</figure>
HTML,
                <<<'CSS'
.sz-embed { padding: 1rem 0 2rem; margin: 0 auto; }
.sz-embed__frame { position: relative; width: 100%; background: var(--sz-accent); border-radius: var(--sz-radius); overflow: hidden; }
.sz-embed__frame iframe { position: absolute; inset: 0; width: 100%; height: 100%; border: 0; }
.sz-embed__play { position: absolute; inset: 0; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .3rem; color: var(--sz-on-accent); text-decoration: none; font-weight: 600; }
.sz-embed__play small { font-weight: 400; opacity: .75; }
.sz-embed figcaption { margin-top: .5rem; color: var(--sz-muted); font-size: .9rem; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-embed__frame').forEach(function (box) {
  box.querySelector('a').addEventListener('click', function (e) {
    e.preventDefault();
    var f = document.createElement('iframe');
    f.src = box.dataset.src; f.title = box.dataset.title || 'Embedded content'; f.loading = 'lazy';
    f.allow = 'autoplay; fullscreen; encrypted-media; picture-in-picture'; f.allowFullscreen = true;
    box.innerHTML = ''; box.appendChild(f);
  });
});
JS),
            $t('Cookie consent', 'cookie-consent', 'content', '◔',
                [$f('message', 'Message', 'textarea'), $f('accept_label', 'Accept button'), $f('reject_label', 'Reject button'), $f('policy_url', 'Policy link', 'url'), $f('policy_label', 'Policy link text')], [],
                [$v('position', 'Position', ['bar' => 'Bar along the bottom', 'card' => 'Card in the corner'])],
                '<aside class="sz-consent {{variant_class}}" role="region" aria-label="Cookie consent" data-consent-key="sneeze-consent"><p class="sz-consent__text">{{c_message}}{{#if policy_url}} <a href="{{policy_url}}">{{c_policy}}</a>{{/if}}</p><div class="sz-consent__actions"><button type="button" class="sz-btn sz-consent__reject v-style-outline" data-consent="rejected">{{c_reject}}</button><button type="button" class="sz-btn sz-consent__accept" data-consent="accepted">{{c_accept}}</button></div></aside>',
                <<<'CSS'
.sz-consent { display: flex; flex-wrap: wrap; align-items: center; gap: .75rem 1.5rem; justify-content: space-between; padding: 1rem 1.25rem; background: var(--sz-accent); color: var(--sz-on-accent); border-radius: var(--sz-radius); }
.sz-consent a { color: inherit; text-decoration: underline; }
.sz-consent__text { margin: 0; flex: 1 1 18rem; }
.sz-consent__actions { display: flex; gap: .5rem; flex-wrap: wrap; }
.sz-consent .sz-btn.v-style-outline { color: inherit; border-color: currentColor; }
.sz-consent.is-floating { position: fixed; z-index: 1000; left: 1rem; right: 1rem; bottom: 1rem; box-shadow: var(--sz-shadow-lg); }
.sz-consent.is-floating.v-position-card { right: auto; max-width: 24rem; }
.sz-consent[hidden] { display: none; }
CSS,
                <<<'JS'
(function () {
  var KEY = 'sneeze-consent';
  function read() { try { return localStorage.getItem(KEY); } catch (e) { return null; } }
  function write(v) { try { if (v) { localStorage.setItem(KEY, v); } else { localStorage.removeItem(KEY); } } catch (e) {} }
  var boxes = document.querySelectorAll('.sz-consent');
  function activate() {
    document.documentElement.setAttribute('data-consent', read() || 'unset');
    if (read() !== 'accepted') { return; }
    document.querySelectorAll('script[type="text/plain"][data-sneeze-consent]').forEach(function (old) {
      if (old.dataset.consentDone) { return; }
      old.dataset.consentDone = '1';
      var s = document.createElement('script');
      Array.prototype.forEach.call(old.attributes, function (a) { if (a.name !== 'type' && a.name !== 'data-sneeze-consent') { s.setAttribute(a.name, a.value); } });
      s.text = old.text;
      old.parentNode.insertBefore(s, old.nextSibling);
    });
  }
  function show(box, open) { box.hidden = !open; box.classList.toggle('is-floating', open); }
  function sync() { boxes.forEach(function (b) { show(b, read() === null); }); activate(); }
  boxes.forEach(function (box) {
    box.querySelectorAll('[data-consent]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        write(btn.dataset.consent);
        sync();
        changed();
      });
    });
  });
  document.addEventListener('click', function (e) {
    var a = e.target.closest && e.target.closest('a[href="#cookie-settings"]');
    if (a) { e.preventDefault(); write(null); sync(); changed(); }
  });
  var CATEGORIES = ['necessary', 'preferences', 'statistics', 'marketing', 'embed'];
  function has(category) {
    if (category === 'necessary') { return true; }
    return CATEGORIES.indexOf(category) > 0 && read() === 'accepted';
  }
  function changed() {
    var choice = read();
    document.dispatchEvent(new CustomEvent('sneeze:consent', { detail: { choice: choice, accepted: choice === 'accepted' } }));
  }
  window.sneeze = window.sneeze || {};
  window.sneeze.consent = { has: has, get: read };
  window.sneezeConsent = { get: read, reset: function () { write(null); sync(); changed(); } };
  sync();
})();
JS),
            $t('Cover', 'cover', 'sections', '◩',
                [$f('image', 'Background image', 'image'), $f('min_height', 'Minimum height (px)', 'number')], ['content'],
                [$v('overlay', 'Overlay', ['dark' => 'Dark', 'light' => 'Light', 'none' => 'None']), $v('align', 'Text', ['center' => 'Centered', 'left' => 'Left'])],
                '<section class="sz-cover {{variant_class}}" {{#if min_height}} style="min-height: {{min_height}}px"{{/if}}>{{#if image}}<img class="sz-cover__img" src="{{image}}" alt="" sizes="100vw" decoding="async" loading="lazy">{{/if}}<div class="sz-cover__inner wrap">{{slot:content}}</div></section>',
                <<<'CSS'
.sz-cover { position: relative; display: flex; min-height: 22rem; align-items: center; overflow: hidden; background: var(--sz-accent); color: var(--sz-on-accent); padding: 3rem 0; }
.sz-cover__img { position: absolute; inset: 0; width: 100%; height: 100%; object-fit: cover; }
.sz-cover::before { content: ""; position: absolute; inset: 0; background: var(--sz-cover-overlay, var(--sz-overlay)); z-index: 1; }
.sz-cover.v-overlay-light { color: var(--sz-accent); }
.sz-cover.v-overlay-light::before { --sz-cover-overlay: var(--sz-overlay-light); }
.sz-cover.v-overlay-none::before { display: none; }
.sz-cover__inner { position: relative; z-index: 2; text-align: center; width: 100%; }
.sz-cover.v-align-left .sz-cover__inner { text-align: left; }
.sz-cover__inner .wrap { width: auto; margin-inline: 0; }
.sz-cover h1, .sz-cover h2, .sz-cover h3, .sz-cover p { color: inherit; }
CSS),
            $t('Gallery', 'gallery', 'media', '▦', [], ['images'],
                [$v('columns', 'Columns', ['3' => '3', '2' => '2', '4' => '4']), $v('lightbox', 'Click image', ['on' => 'Open larger', 'off' => 'Do nothing']), $v('ratio', 'Image shape', ['landscape' => 'Landscape (4:3)', 'square' => 'Square', 'wide' => 'Wide (16:9)', 'portrait' => 'Portrait (3:4)', 'natural' => 'Natural']), $v('gap', 'Gap', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large', 'none' => 'None'])],
                '<div class="sz-gallery wrap {{variant_class}}" data-t-prev="{{g_prev}}" data-t-next="{{g_next}}" data-t-close="{{g_close}}">{{slot:images}}</div>',
                <<<'CSS'
.sz-gallery { --sz-gallery-gap: var(--sz-gap-s); --sz-gallery-ratio: 4 / 3; display: grid; grid-template-columns: repeat(3, 1fr); gap: var(--sz-gallery-gap); padding: 1rem 0 2rem; }
.sz-gallery.v-columns-2 { grid-template-columns: repeat(2, 1fr); }
.sz-gallery.v-columns-4 { grid-template-columns: repeat(4, 1fr); }
.sz-gallery .figure { padding: 0; margin: 0; width: 100%; max-width: none; }
.sz-gallery .figure img { width: 100%; aspect-ratio: var(--sz-gallery-ratio); object-fit: cover; }
.sz-gallery.v-ratio-square { --sz-gallery-ratio: 1; } .sz-gallery.v-ratio-wide { --sz-gallery-ratio: 16 / 9; } .sz-gallery.v-ratio-portrait { --sz-gallery-ratio: 3 / 4; } .sz-gallery.v-ratio-natural { --sz-gallery-ratio: auto; }
.sz-gallery.v-gap-l { --sz-gallery-gap: var(--sz-gap); } .sz-gallery.v-gap-none { --sz-gallery-gap: 0; }
.sz-gallery.v-lightbox-on img { cursor: zoom-in; }
.sz-gallery.v-lightbox-on img:focus-visible { outline: 2px solid var(--sz-focus); outline-offset: 2px; }
@media (max-width: 700px) { .sz-gallery, .sz-gallery.v-columns-4 { grid-template-columns: repeat(2, 1fr); } }
.sz-lightbox { border: 0; padding: 0; background: transparent; max-width: 100vw; max-height: 100vh; width: 100vw; height: 100vh; color: var(--sz-on-accent); overflow: hidden; }
.sz-lightbox::backdrop { background: var(--sz-scrim); }
.sz-lightbox__fig { margin: 0; height: 100%; display: flex; flex-direction: column; align-items: center; justify-content: center; gap: .75rem; padding: 3.5rem 4rem; box-sizing: border-box; }
.sz-lightbox img { max-width: 100%; max-height: calc(100vh - 11rem); display: block; object-fit: contain; }
.sz-lightbox figcaption { max-width: 48rem; text-align: center; font-size: .95rem; min-height: 1.2em; }
.sz-lightbox button { position: absolute; border: 0; border-radius: 50%; width: 2.75rem; height: 2.75rem; background: var(--sz-overlay); color: var(--sz-on-accent); font-size: 1.6rem; line-height: 1; cursor: pointer; }
.sz-lightbox button:focus-visible { outline: 3px solid var(--sz-on-accent); outline-offset: 2px; }
.sz-lightbox__close { top: .75rem; right: .75rem; } .sz-lightbox__prev { left: .75rem; top: 50%; transform: translateY(-50%); } .sz-lightbox__next { right: .75rem; top: 50%; transform: translateY(-50%); }
.sz-lightbox__count { position: absolute; top: 1rem; left: 1rem; margin: 0; font-size: .85rem; }
@media (max-width: 600px) { .sz-lightbox__fig { padding: 3.5rem .5rem; } .sz-lightbox__prev, .sz-lightbox__next { top: auto; bottom: .75rem; transform: none; } }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-gallery.v-lightbox-on').forEach(function (g) {
  var imgs = [].slice.call(g.querySelectorAll('img')), idx = 0;
  imgs.forEach(function (im) { im.tabIndex = 0; im.setAttribute('role', 'button'); });
  function btn(cls, label, text) { var b = document.createElement('button'); b.type = 'button'; b.className = cls; b.setAttribute('aria-label', label); b.textContent = text; return b; }
  function open(start) {
    if (typeof HTMLDialogElement === 'undefined') return;
    var d = document.createElement('dialog'); d.className = 'sz-lightbox';
    var fig = document.createElement('figure'); fig.className = 'sz-lightbox__fig';
    var img = document.createElement('img'), cap = document.createElement('figcaption'); fig.append(img, cap);
    var count = document.createElement('p'); count.className = 'sz-lightbox__count'; count.setAttribute('aria-live', 'polite');
    var close = btn('sz-lightbox__close', g.getAttribute('data-t-close') || 'Close', '\u00d7');
    d.append(fig, count, close);
    var prev, next;
    if (imgs.length > 1) {
      prev = btn('sz-lightbox__prev', g.getAttribute('data-t-prev') || 'Previous image', '\u2039');
      next = btn('sz-lightbox__next', g.getAttribute('data-t-next') || 'Next image', '\u203a');
      d.append(prev, next);
    }
    function show(n) {
      idx = (n + imgs.length) % imgs.length;
      var im = imgs[idx], f = im.closest('figure'), c = f && f.querySelector('figcaption');
      img.src = im.currentSrc || im.src; img.alt = im.alt;
      cap.textContent = c ? c.textContent : '';
      d.setAttribute('aria-label', im.alt || (c && c.textContent) || 'Image');
      count.textContent = imgs.length > 1 ? (idx + 1) + ' / ' + imgs.length : '';
    }
    close.addEventListener('click', function () { d.close(); });
    if (prev) { prev.addEventListener('click', function () { show(idx - 1); }); next.addEventListener('click', function () { show(idx + 1); }); }
    d.addEventListener('click', function (e) { if (e.target === d || e.target === fig) d.close(); });
    d.addEventListener('keydown', function (e) {
      if (e.key === 'ArrowLeft') { e.preventDefault(); show(idx - 1); } else if (e.key === 'ArrowRight') { e.preventDefault(); show(idx + 1); }
    });
    var x0 = null;
    d.addEventListener('touchstart', function (e) { x0 = e.changedTouches[0].clientX; }, { passive: true });
    d.addEventListener('touchend', function (e) { if (x0 === null) return; var dx = e.changedTouches[0].clientX - x0; x0 = null; if (Math.abs(dx) > 50) show(idx + (dx < 0 ? 1 : -1)); }, { passive: true });
    d.addEventListener('close', function () { d.remove(); imgs[idx].focus(); });
    document.body.appendChild(d); show(start); d.showModal(); close.focus();
  }
  g.addEventListener('click', function (e) { var i = imgs.indexOf(e.target.closest('img')); if (i >= 0) open(i); });
  g.addEventListener('keydown', function (e) { var i = imgs.indexOf(e.target); if ((e.key === 'Enter' || e.key === ' ') && i >= 0) { e.preventDefault(); open(i); } });
});
JS),
            $t('Accordion', 'accordion', 'content', '≣', [], ['items'], [],
                '<div class="sz-accordion wrap">{{slot:items}}</div>',
                <<<'CSS'
.sz-accordion { padding: 1rem 0 2rem; }
.sz-accordion details { border-bottom: 1px solid var(--sz-border); padding: .9rem 0; }
.sz-accordion summary:focus-visible { outline: 2px solid var(--sz-focus); outline-offset: 4px; }
.sz-accordion summary { cursor: pointer; font-weight: 600; }
.sz-accordion details > div { padding-top: .6rem; }
CSS),
            $t('Accordion item', 'accordion-item', 'content', '▾',
                [$f('title', 'Title'), $f('body', 'Content', 'richtext')], [],
                [$v('open', 'Initially', ['closed' => 'Closed', 'open' => 'Open'])],
                '<details class="{{variant_class}}"{{#if open_attr}} open{{/if}}><summary>{{title}}</summary><div>{{{body}}}</div></details>',
                ''),
            $t('Privacy notice', 'privacy', 'sections', '§',
                [$f('heading', 'Heading (empty = "Privacy policy" in the chosen language)'), $f('retention', 'How long messages are kept (e.g. "12 months"; empty = as long as needed)'),
                    $f('extra', 'Extra text (cookies, analytics, embedded services, anything else)', 'richtext')],
                [],
                [$v('language', 'Language', ['auto' => 'Same as site texts', 'en' => 'English', 'nb' => 'Norwegian Bokmål'])],
                '<section class="sz-privacy wrap {{variant_class}}"><h2>{{p_heading}}</h2><div class="sz-privacy__body">{{{p_html}}}</div>{{#if extra}}<div class="sz-privacy__extra">{{{extra}}}</div>{{/if}}</section>',
                <<<'CSS'
.sz-privacy { padding: 2.5rem 0; max-width: 46rem; }
.sz-privacy h3 { margin: 1.6rem 0 .4rem; font-size: 1.1rem; }
.sz-privacy p { margin: .4rem 0; }
.sz-privacy__extra { margin-top: 1.6rem; }
CSS),
            $t('Tabs', 'tabs', 'content', '▭▭', [], ['tabs'], [],
                '<div class="sz-tabs wrap"><div class="sz-tabs__list" role="tablist" hidden></div>{{slot:tabs}}</div>',
                <<<'CSS'
.sz-tabs { padding: 1rem 0 2rem; }
.sz-tabs__list { display: flex; gap: .25rem; border-bottom: 1px solid var(--sz-border); margin-bottom: 1rem; flex-wrap: wrap; }
.sz-tabs__list button { background: none; border: 0; border-bottom: 3px solid transparent; padding: .6rem 1rem; font: inherit; cursor: pointer; color: inherit; }
.sz-tabs__list button[aria-selected="true"] { border-bottom-color: var(--sz-brand); font-weight: 600; }
.sz-tabs__list button:focus-visible { outline: 2px solid var(--sz-focus); outline-offset: -2px; }
.sz-tabs.is-ready .sz-tab > h3 { display: none; }
.sz-tabs.is-ready .sz-tab[hidden] { display: none; }
CSS,
                <<<'JS'
document.querySelectorAll('.sz-tabs').forEach(function (root, n) {
  var list = root.querySelector('.sz-tabs__list'), panels = root.querySelectorAll(':scope > .sz-tab');
  if (!panels.length) return;
  var tabs = [];
  panels.forEach(function (p, i) {
    var id = 'sz-tabs-' + n + '-' + i;
    var b = document.createElement('button'); b.type = 'button'; b.id = id + '-t'; b.setAttribute('role', 'tab'); b.setAttribute('aria-controls', id);
    b.textContent = p.querySelector('h3').textContent; p.id = id; p.setAttribute('role', 'tabpanel'); p.setAttribute('aria-labelledby', b.id); list.appendChild(b); tabs.push(b);
    b.addEventListener('click', function () { show(i, false); });
    b.addEventListener('keydown', function (e) {
      var k = { ArrowRight: i + 1, ArrowLeft: i - 1, Home: 0, End: tabs.length - 1 }[e.key];
      if (k === undefined) return;
      e.preventDefault(); show((k + tabs.length) % tabs.length, true);
    });
  });
  function show(n, focus) {
    panels.forEach(function (p, i) { p.hidden = i !== n; tabs[i].setAttribute('aria-selected', i === n ? 'true' : 'false'); tabs[i].tabIndex = i === n ? 0 : -1; });
    if (focus) tabs[n].focus();
  }
  list.hidden = false; root.classList.add('is-ready'); show(0, false);
});
JS),
            $t('Tab', 'tab', 'content', '▭',
                [$f('label', 'Tab label'), $f('body', 'Content', 'richtext')], [], [],
                '<div class="sz-tab"><h3>{{label}}</h3>{{{body}}}</div>',
                '.sz-tab .wrap { width: auto; margin-inline: 0; }'),
            $t('Cards', 'cards', 'sections', '▦', [], ['cards'],
                [
                    $v('columns', 'Columns', ['3' => '3', '2' => '2', '4' => '4']),
                    $v('style', 'Style', ['grid' => 'Cards', 'row' => 'Rows (event list)']),
                    $v('surface', 'Card surface', ['outlined' => 'Outlined', 'filled' => 'Filled', 'shadow' => 'Shadow', 'plain' => 'Plain']),
                    $v('align', 'Text', ['left' => 'Left', 'center' => 'Centered']),
                    $v('gap', 'Gap', ['m' => 'Medium', 's' => 'Small', 'l' => 'Large']),
                ],
                '<div class="sz-cards wrap {{variant_class}}">{{slot:cards}}</div>',
                <<<'CSS'
.sz-cards { --sz-cards-gap: var(--sz-gap); display: grid; grid-template-columns: repeat(3, minmax(0, 1fr)); gap: var(--sz-cards-gap); padding: 2rem 0; }
.sz-cards.v-gap-s { --sz-cards-gap: var(--sz-gap-s); } .sz-cards.v-gap-l { --sz-cards-gap: var(--sz-gap-l); }
.sz-cards.v-align-center { text-align: center; }
.sz-cards.v-align-center .sz-card { align-items: center; }
.sz-cards.v-columns-2 { grid-template-columns: repeat(2, minmax(0, 1fr)); }
.sz-cards.v-columns-4 { grid-template-columns: repeat(4, minmax(0, 1fr)); }
.sz-cards.v-style-row, .sz-cards.v-style-row.v-columns-2, .sz-cards.v-style-row.v-columns-4 { grid-template-columns: minmax(0, 1fr); gap: 0; }
.sz-cards .wrap { width: auto; margin-inline: 0; }
@media (max-width: 960px) { .sz-cards.v-columns-3, .sz-cards.v-columns-4 { grid-template-columns: repeat(2, minmax(0, 1fr)); } }
@media (max-width: 600px) { .sz-cards, .sz-cards.v-columns-2, .sz-cards.v-columns-3, .sz-cards.v-columns-4 { grid-template-columns: 1fr; } }
CSS),
            $t('Card', 'card', 'content', '▫',
                [$f('icon', 'Icon or emoji'), $f('title', 'Title'), $f('text', 'Text', 'richtext'), $f('link_label', 'Link label'), $f('url', 'Link URL', 'url')], [], [],
                '<article class="sz-card"><div class="sz-card__body">{{#if icon}}<span class="sz-card__icon" aria-hidden="true">{{icon}}</span>{{/if}}<h3 class="sz-card__title">{{title}}</h3><div class="sz-card__text">{{{text}}}</div></div>{{#if url}}<a class="sz-card__link" href="{{url}}">{{card_link}}</a>{{/if}}</article>',
                <<<'CSS'
.sz-card { --sz-card-bg: var(--sz-surface); --sz-card-border: var(--sz-border); --sz-card-radius: var(--sz-radius); --sz-card-pad: 1.5rem; display: flex; flex-direction: column; gap: .75rem; padding: var(--sz-card-pad); background: var(--sz-card-bg); border: 1px solid var(--sz-card-border); border-radius: var(--sz-card-radius); height: 100%; box-sizing: border-box; color: var(--sz-card-fg, inherit); }
.sz-cards.v-surface-filled .sz-card { --sz-card-bg: var(--sz-surface-alt); --sz-card-border: transparent; }
.sz-cards.v-surface-shadow .sz-card { --sz-card-border: transparent; box-shadow: var(--sz-shadow); }
.sz-cards.v-surface-plain .sz-card { --sz-card-bg: transparent; --sz-card-border: transparent; --sz-card-pad: 0; }
.sz-card__icon { display: block; font-size: 2rem; line-height: 1; margin-bottom: .5rem; }
.sz-card__title { margin: 0 0 .4rem; font-size: 1.15rem; }
.sz-card__text > :first-child { margin-top: 0; } .sz-card__text > :last-child { margin-bottom: 0; }
.sz-card__link { margin-top: auto; font-weight: 600; }
.sz-cards.v-style-row .sz-card { flex-direction: row; align-items: center; justify-content: space-between; gap: 1.5rem; height: auto; width: 100%; border: 0; border-bottom: 1px solid var(--sz-card-border); border-radius: 0; background: none; box-shadow: none; padding: 1.25rem 0; }
.sz-cards.v-style-row .sz-card__body { display: flex; align-items: baseline; flex-wrap: wrap; gap: .25rem 1.25rem; }
.sz-cards.v-style-row .sz-card__icon { font-size: 1.4rem; margin: 0; }
.sz-cards.v-style-row .sz-card__title { margin: 0; }
.sz-cards.v-style-row .sz-card__link { margin: 0; white-space: nowrap; }
@media (max-width: 600px) { .sz-cards.v-style-row .sz-card { flex-direction: column; align-items: flex-start; gap: .5rem; } }
CSS),
            $t('Callout', 'callout', 'content', '❝',
                [$f('icon', 'Icon or emoji'), $f('title', 'Title'), $f('body', 'Content', 'richtext')], [],
                [$v('tone', 'Tone', ['info' => 'Info', 'highlight' => 'Highlight', 'price' => 'Price'])],
                '<aside class="sz-callout wrap {{variant_class}}" role="note">{{#if icon}}<span class="sz-callout__icon" aria-hidden="true">{{icon}}</span>{{/if}}<div class="sz-callout__body">{{#if title}}<h3 class="sz-callout__title">{{title}}</h3>{{/if}}{{{body}}}</div></aside>',
                <<<'CSS'
.sz-callout { --sz-callout-accent: var(--sz-brand); --sz-callout-bg: var(--sz-surface-alt); display: flex; gap: 1rem; align-items: flex-start; margin-block: 1.5rem; padding: 1.25rem 1.5rem; border-left: 4px solid var(--sz-callout-accent); border-radius: var(--sz-radius); background: var(--sz-callout-bg); box-sizing: border-box; }
.sz-callout.v-tone-highlight { background: var(--sz-callout-accent); border-left-color: var(--sz-accent); color: var(--sz-on-brand); }
.sz-callout.v-tone-price { background: var(--sz-surface); border: 2px solid var(--sz-callout-accent); text-align: center; flex-direction: column; align-items: center; }
.sz-callout.v-tone-price .sz-callout__title { font-size: 1.6rem; }
.sz-callout__icon { font-size: 1.75rem; line-height: 1; }
.sz-callout__title { margin: 0 0 .4rem; }
.sz-callout__body > :last-child { margin-bottom: 0; }
.sz-callout.v-tone-highlight :is(h3, p, a) { color: inherit; }
CSS),
            $t('Media & text', 'media-text', 'sections', '◧',
                [$f('image', 'Image', 'image'), $f('alt', 'Alt text'), $f('body', 'Text', 'richtext')], [],
                [$v('side', 'Image side', ['left' => 'Left', 'right' => 'Right']), $v('valign', 'Align', ['center' => 'Center', 'top' => 'Top']), $v('media', 'Image width', ['half' => 'Half', 'third' => 'One third', 'twothirds' => 'Two thirds'])],
                '<section class="sz-mt wrap {{variant_class}}"><div class="sz-mt__media">{{#if image}}<img src="{{image}}" alt="{{alt}}" sizes="(max-width: 800px) 100vw, 50vw" loading="lazy" decoding="async">{{/if}}</div><div class="sz-mt__text">{{{body}}}</div></section>',
                <<<'CSS'
.sz-mt { display: grid; grid-template-columns: 1fr 1fr; gap: 2rem; align-items: center; padding: 2rem 0; }
.sz-mt.v-valign-top { align-items: start; }
.sz-mt.v-media-third { grid-template-columns: 1fr 2fr; }
.sz-mt.v-media-twothirds { grid-template-columns: 2fr 1fr; }
.sz-mt.v-side-right.v-media-third { grid-template-columns: 2fr 1fr; }
.sz-mt.v-side-right.v-media-twothirds { grid-template-columns: 1fr 2fr; }
.sz-mt.v-side-right .sz-mt__media { order: 2; }
.sz-mt__media img { width: 100%; border-radius: var(--sz-radius); }
@media (max-width: 800px) { .sz-mt, .sz-mt.v-media-third, .sz-mt.v-media-twothirds, .sz-mt.v-side-right.v-media-third, .sz-mt.v-side-right.v-media-twothirds { grid-template-columns: 1fr; } .sz-mt.v-side-right .sz-mt__media { order: 0; } }
CSS),
            $t('Contact section', 'contact', 'sections', '✉',
                [$f('heading', 'Heading'), $f('intro', 'Intro text', 'richtext'), $f('email', 'Email address'), $f('phone', 'Phone number'), $f('address', 'Address'),
                    $f('fields', 'Form fields (one per line: Label | type | required | if: Other field = value; a line --- Title starts a new step)', 'code', ['mode' => 'text']),
                    $f('submit_label', 'Button label'), $f('success_message', 'Success message'),
                    $f('destination', 'Send submissions to', 'select', ['options' => ['Sneeze', 'External URL']]),
                    $f('form_id', 'Form name (groups submissions in Sneeze)'), $f('endpoint', 'External URL (e.g. a Formspree endpoint)', 'url'),
                    $f('captcha', 'Captcha', 'select', ['options' => ['none', 'turnstile', 'hcaptcha', 'recaptcha']]), $f('captcha_site_key', 'Captcha site key'),
                    $f('modal_label', 'Open button label (when shown as a pop-up)')],
                [],
                [$v('show', 'Show as', ['inline' => 'On the page', 'modal' => 'Pop-up (opened by a button or an sz:form link)'])],
                <<<'HTML'
{{{f_open}}}<section class="sz-contact wrap"{{#if f_dom_id}} id="{{f_dom_id}}"{{/if}}>
  <div class="sz-contact__info">
    {{#if heading}}<h2>{{heading}}</h2>{{/if}}
    {{#if intro}}<div class="sz-contact__intro">{{{intro}}}</div>{{/if}}
    <ul class="sz-contact__details">
      {{#if email}}<li><a href="mailto:{{email}}">{{email}}</a></li>{{/if}}
      {{#if phone}}<li><a href="tel:{{phone}}">{{phone}}</a></li>{{/if}}
      {{#if address}}<li>{{address}}</li>{{/if}}
    </ul>
  </div>
  <form class="sz-contact__form" method="post" action="{{f_action}}" data-mode="{{f_mode}}" data-success="{{f_success}}" data-min-seconds="3" data-trap="{{f_trap}}"{{{f_texts}}}>
    {{{f_fields_html}}}
    <div class="sneeze-form__trap" aria-hidden="true"><label>{{f_trap_label}} <input type="text" name="{{f_trap}}" tabindex="-1" autocomplete="off"></label></div>
    {{{f_captcha_html}}}
    <button class="btn" type="submit">{{f_submit}}</button>
    <p class="sz-contact__status" role="status" aria-live="polite"></p>
    <noscript><p>{{f_noscript}}</p></noscript>
  </form>
</section>{{{f_close}}}
HTML,
                <<<'CSS'
.sz-contact { display: grid; grid-template-columns: 1fr 1fr; gap: 2.5rem; padding: 3rem 0; align-items: start; }
.sz-contact__details { list-style: none; margin: 1rem 0 0; padding: 0; }
.sz-contact__details li { margin: .35rem 0; }
.sz-contact .sneeze-form__field { margin-bottom: 1rem; }
.sz-contact .sneeze-form__field label { display: block; margin-bottom: .25rem; font-weight: 600; }
.sz-contact .sneeze-form__field--check label { font-weight: 400; }
.sz-contact .sneeze-form__field input:not([type=checkbox]), .sz-contact .sneeze-form__field textarea, .sz-contact .sneeze-form__field select { width: 100%; padding: .6rem .75rem; border: 1px solid var(--sz-border); border-radius: var(--sz-radius); font: inherit; box-sizing: border-box; }
.sz-contact .sneeze-form__trap { position: absolute; left: -10000px; width: 1px; height: 1px; overflow: hidden; }
.sz-contact__status { margin-top: 1rem; }
.sz-contact__status.is-error { color: var(--sz-danger); }
.sz-contact__status.is-ok { color: var(--sz-success); }
@media (max-width: 800px) { .sz-contact { grid-template-columns: 1fr; } }
CSS,
                <<<'JS'
(function () {
  var loaded = Date.now();
  document.querySelectorAll('.sz-contact__form').forEach(function (form) {
    form.addEventListener('submit', function (e) {
      e.preventDefault();
      var status = form.querySelector('.sz-contact__status');
      var btn = form.querySelector('button[type=submit]');
      var set = function (msg, cls) { status.textContent = msg; status.className = 'sz-contact__status ' + cls; };
      var elapsed = Date.now() - loaded;
      if (!form.getAttribute('action')) { set(form.dataset.tNoDestination || 'This form has no destination yet.', 'is-error'); return; }
      if (elapsed < Number(form.dataset.minSeconds || 3) * 1000) { set(form.dataset.tWait || 'Please take a moment to fill in the form.', 'is-error'); return; }
      var data = new FormData(form);
      if (form.dataset.mode === 'sneeze') data.append('_elapsed', String(elapsed));
      btn.disabled = true;
      var target = form.action;
      if (location.protocol === 'https:' && target.indexOf('http://') === 0) { target = 'https://' + target.slice(7); }
      fetch(target, { method: 'POST', body: data, headers: { Accept: 'application/json' } })
        .then(function (r) { return r.json().catch(function () { return {}; }).then(function (j) { return { ok: r.ok && !j.error, j: j }; }); })
        .then(function (res) {
          if (res.ok) { form.reset(); set(res.j.message || form.dataset.success, 'is-ok'); if (res.j.redirect) { window.location.href = res.j.redirect; } }
          else { set(res.j.error || res.j.message || form.dataset.tFailed || 'Sorry, that did not send. Please try again.', 'is-error'); }
        })
        .catch(function () { set(form.dataset.tNetwork || 'Network error. Please try again.', 'is-error'); })
        .then(function () { btn.disabled = false; });
    });
  });
})();
JS),
        ], ContentBlocks::types()));
    }

    /**
     * Extra template keys for a core block (list items, table rows, embed source, ...).
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public static function context(string $slug, array $data): array
    {
        switch ($slug) {
            case 'list':
                return [
                    'items' => array_map(static fn(string $l): array => ['text' => $l], self::lines((string) ($data['items_text'] ?? ''))),
                    'ordered' => ($data['variant_style'] ?? '') === 'number' ? '1' : '',
                ];
            case 'table':
                $hl = (int) ($data['highlight'] ?? 0);
                $rowHead = ($data['variant_rowhead'] ?? '') === 'head';
                $rows = [];
                foreach (self::lines((string) ($data['rows_text'] ?? '')) as $line) {
                    $cells = [];
                    foreach (explode('|', $line) as $i => $c) {
                        $cells[] = ['text' => trim($c), 'th' => $rowHead && $i === 0 ? '1' : '', 'cls' => $hl === $i + 1 ? 'is-hl' : ''];
                    }
                    $rows[] = $cells;
                }
                $head = [];
                if (($data['variant_header'] ?? 'header') !== 'none' && $rows) {
                    $head = array_map(static fn(array $c): array => ['text' => $c['text'], 'th' => '', 'cls' => $c['cls']], array_shift($rows));
                }
                $caption = trim((string) ($data['caption'] ?? ''));
                return [
                    'head' => $head,
                    'rows' => array_map(static fn(array $cells): array => ['cells' => $cells], $rows),
                    'table_label' => $caption !== '' ? $caption : SiteTexts::get('table_region'),
                ];
            case 'section-heading':
                $level = (string) ($data['variant_level'] ?? 'h2');
                return ['sh_tag' => in_array($level, ['h1', 'h2', 'h3', 'h4'], true) ? $level : 'h2'];
            case 'code':
                $lang = strtolower(trim((string) ($data['language'] ?? '')));
                return [
                    'copy' => ($data['variant_copy'] ?? 'on') === 'off' ? '' : '1',
                    'code_copy' => SiteTexts::get('code_copy'),
                    'code_copied' => SiteTexts::get('code_copied'),
                    'language_class' => preg_match('/^[a-z0-9+#-]{1,20}$/', $lang) ? 'language-' . $lang : '',
                ];
            case 'embed':
                $e = self::embed((string) ($data['url'] ?? ''));
                return $e ? ['embed_src' => $e['src'], 'embed_ratio' => $e['ratio'], 'embed_provider' => $e['provider']] : ['embed_src' => ''];
            case 'cookie-consent':
                $text = static fn(string $k, string $d): string => trim((string) ($data[$k] ?? '')) !== '' ? trim((string) $data[$k]) : $d;
                return [
                    'c_message' => $text('message', 'We use cookies to understand how the site is used. You can accept or reject them.'),
                    'c_accept' => $text('accept_label', 'Accept'),
                    'c_reject' => $text('reject_label', 'Reject'),
                    'c_policy' => $text('policy_label', 'Cookie policy'),
                ];
            case 'contact-link':
                return self::contactLink($data);
            case 'button':
                return ['newtab' => ($data['variant_target'] ?? '') === 'new' ? '1' : ''];
            case 'hero':
                return [
                    'h_icon1' => self::icon((string) ($data['button_icon'] ?? '')),
                    'h_icon2' => self::icon((string) ($data['button2_icon'] ?? '')),
                    'h_icon3' => self::icon((string) ($data['button3_icon'] ?? '')),
                ];
            case 'card':
                $label = trim((string) ($data['link_label'] ?? ''));
                return ['card_link' => $label !== '' ? $label : 'Read more'];
            case 'privacy':
                return PrivacyNotice::context($data);
            case 'accordion-item':
                return ['open_attr' => ($data['variant_open'] ?? '') === 'open' ? '1' : ''];
        }
        return ContentBlocks::context($slug, $data);
    }

    /**
     * Eyebrow (small line above a heading) rules, with plain, badge and pill styles. Shared by the
     * section heading and hero blocks, so both follow the same tokens.
     */
    public static function eyebrowCss(string $root): string
    {
        return <<<CSS
.sz-eyebrow { margin: 0 0 .75rem; font-size: .85rem; font-weight: 600; letter-spacing: .08em; text-transform: uppercase; color: var(--sz-eyebrow-color, var(--sz-brand)); }
{$root}.v-align-center .sz-eyebrow, {$root}.v-align-centered .sz-eyebrow { text-indent: .08em; }
{$root}.v-eyebrow-badge .sz-eyebrow { display: inline-block; padding: .25rem .6rem; border-radius: var(--sz-radius-sm); background: color-mix(in srgb, var(--sz-brand) 14%, transparent); }
{$root}.v-eyebrow-pill .sz-eyebrow { display: inline-block; padding: .3rem .9rem; border-radius: 999px; border: 1px solid currentColor; letter-spacing: .06em; }
CSS;
    }

    /** Inline SVG for a button icon (facebook, mail, phone, arrow); empty for anything else. */
    public static function icon(string $name): string
    {
        $paths = [
            'facebook' => 'M13.5 22v-8.2h2.8l.5-3.3h-3.3V8.4c0-.9.4-1.7 1.8-1.7h1.6V3.8S15.6 3.6 14.4 3.6c-2.6 0-4.2 1.5-4.2 4.3v2.6H7.4v3.3h2.8V22z',
            'mail' => 'M3 5h18a1 1 0 0 1 1 1v12a1 1 0 0 1-1 1H3a1 1 0 0 1-1-1V6a1 1 0 0 1 1-1zm9 7.2L4.6 7H4v.8l8 5.5 8-5.5V7h-.6z',
            'phone' => 'M6.6 10.8a15 15 0 0 0 6.6 6.6l2.2-2.2a1 1 0 0 1 1-.25 11.4 11.4 0 0 0 3.6.6 1 1 0 0 1 1 1V20a1 1 0 0 1-1 1A17 17 0 0 1 3 4a1 1 0 0 1 1-1h3.5a1 1 0 0 1 1 1c0 1.25.2 2.45.6 3.6a1 1 0 0 1-.25 1z',
            'arrow' => 'M4 11h12.2l-5.6-5.6L12 4l8 8-8 8-1.4-1.4 5.6-5.6H4z',
        ];
        return isset($paths[$name])
            ? '<svg viewBox="0 0 24 24" aria-hidden="true" focusable="false"><path d="' . $paths[$name] . '"/></svg>'
            : '';
    }

    /** @return list<string> */
    private static function lines(string $text): array
    {
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            $line = trim($line);
            if ($line !== '') {
                $out[] = $line;
            }
        }
        return $out;
    }

    /**
     * Link, label and hours rules for the Contact link block.
     *
     * @param array<string, mixed> $data
     * @return array<string, string>
     */
    public static function contactLink(array $data): array
    {
        $kind = (string) ($data['kind'] ?? 'Phone');
        $value = trim((string) ($data['value'] ?? ''));
        $href = '';
        $external = '';
        if ($value !== '') {
            switch ($kind) {
                case 'Email':
                    $href = filter_var($value, FILTER_VALIDATE_EMAIL) ? 'mailto:' . $value : '';
                    break;
                case 'WhatsApp':
                    $digits = preg_replace('/\D/', '', $value) ?? '';
                    $href = strlen($digits) >= 6 ? 'https://wa.me/' . $digits : '';
                    $external = $href !== '' ? '1' : '';
                    break;
                case 'Map':
                    $href = 'https://www.google.com/maps/search/?api=1&query=' . rawurlencode(mb_substr($value, 0, 200));
                    $external = '1';
                    break;
                default:
                    $digits = (string) preg_replace('/(?!^\+)[^0-9]/', '', $value);
                    $href = strlen($digits) >= 3 ? 'tel:' . $digits : '';
            }
        }
        $label = trim((string) ($data['label'] ?? ''));
        $rules = self::hoursRules((string) ($data['hours'] ?? ''));
        $tz = trim((string) ($data['timezone'] ?? ''));
        return [
            'cl_href' => $href,
            'cl_external' => $external,
            'cl_label' => $label !== '' ? $label : $value,
            'cl_hours' => $rules !== [] ? (string) json_encode($rules) : '',
            'cl_tz' => $rules !== [] && in_array($tz, timezone_identifiers_list(), true) ? $tz : '',
        ];
    }

    /**
     * "Mon-Fri 09:00-17:00" lines as [{d: [1..5], f: minutes, t: minutes}]. Lines that do not parse are skipped.
     *
     * @return list<array{d: list<int>, f: int, t: int}>
     */
    public static function hoursRules(string $text): array
    {
        $days = ['sun' => 0, 'mon' => 1, 'tue' => 2, 'wed' => 3, 'thu' => 4, 'fri' => 5, 'sat' => 6];
        $out = [];
        foreach (preg_split('/\R/', $text) ?: [] as $line) {
            if (preg_match('/^\s*([A-Za-z]{3})(?:\s*-\s*([A-Za-z]{3}))?\s+(\d{1,2}):(\d{2})\s*-\s*(\d{1,2}):(\d{2})\s*$/', $line, $m) !== 1) {
                continue;
            }
            $from = $days[strtolower($m[1])] ?? null;
            $to = $m[2] !== '' ? ($days[strtolower($m[2])] ?? null) : $from;
            if ($from === null || $to === null || (int) $m[3] > 24 || (int) $m[5] > 24 || (int) $m[4] > 59 || (int) $m[6] > 59) {
                continue;
            }
            $set = [];
            for ($d = $from, $n = 0; $n < 7; $n++, $d = ($d + 1) % 7) {
                $set[] = $d;
                if ($d === $to) {
                    break;
                }
            }
            $out[] = ['d' => $set, 'f' => (int) $m[3] * 60 + (int) $m[4], 't' => (int) $m[5] * 60 + (int) $m[6]];
        }
        return $out;
    }

    /**
     * Turn a share link into an iframe src from a fixed allowlist of providers.
     *
     * @return array{src: string, ratio: string, provider: string}|null
     */
    public static function embed(string $url): ?array
    {
        $url = trim($url);
        $p = parse_url($url);
        if (!$p || !in_array($p['scheme'] ?? '', ['http', 'https'], true) || empty($p['host'])) {
            return null;
        }
        $host = preg_replace('/^(www|m)\./', '', strtolower((string) $p['host']));
        $path = (string) ($p['path'] ?? '');
        parse_str((string) ($p['query'] ?? ''), $q);
        $id = static fn(string $s): bool => (bool) preg_match('/^[A-Za-z0-9_-]{3,64}$/', $s);

        if ($host === 'youtu.be') {
            $vid = trim($path, '/');
        } elseif ($host === 'youtube.com' || $host === 'youtube-nocookie.com') {
            $vid = (string) ($q['v'] ?? '');
            if ($vid === '' && preg_match('#^/(embed|shorts|live)/([^/]+)#', $path, $m)) {
                $vid = $m[2];
            }
        } else {
            $vid = '';
        }
        if ($vid !== '' && $id($vid)) {
            return ['src' => 'https://www.youtube-nocookie.com/embed/' . $vid . '?autoplay=1', 'ratio' => '16 / 9', 'provider' => 'YouTube'];
        }
        if (($host === 'vimeo.com' || $host === 'player.vimeo.com') && preg_match('#/(\d{4,12})(?:/|$)#', $path, $m)) {
            return ['src' => 'https://player.vimeo.com/video/' . $m[1] . '?dnt=1&autoplay=1', 'ratio' => '16 / 9', 'provider' => 'Vimeo'];
        }
        if ($host === 'open.spotify.com' && preg_match('#^/(track|album|playlist|episode|show|artist)/([A-Za-z0-9]{10,30})#', $path, $m)) {
            return ['src' => 'https://open.spotify.com/embed/' . $m[1] . '/' . $m[2], 'ratio' => in_array($m[1], ['track', 'episode'], true) ? '5 / 1' : '1 / 1', 'provider' => 'Spotify'];
        }
        if (($host === 'dailymotion.com' && preg_match('#^/video/([A-Za-z0-9]+)#', $path, $m)) || ($host === 'dai.ly' && preg_match('#^/([A-Za-z0-9]+)#', $path, $m))) {
            return ['src' => 'https://www.dailymotion.com/embed/video/' . $m[1], 'ratio' => '16 / 9', 'provider' => 'Dailymotion'];
        }
        if ($host === 'ted.com' && preg_match('#^/talks/([A-Za-z0-9_]+)#', $path, $m)) {
            return ['src' => 'https://embed.ted.com/talks/' . $m[1], 'ratio' => '16 / 9', 'provider' => 'TED'];
        }
        if (($host === 'google.com' || $host === 'maps.google.com') && ($path === '/maps' || str_starts_with($path, '/maps/embed')) && ($q['q'] ?? $q['pb'] ?? '') !== '') {
            $src = str_starts_with($path, '/maps/embed')
                ? 'https://www.google.com/maps/embed?pb=' . rawurlencode((string) $q['pb'])
                : 'https://maps.google.com/maps?q=' . rawurlencode(mb_substr((string) $q['q'], 0, 200)) . '&output=embed';
            return ['src' => $src, 'ratio' => '4 / 3', 'provider' => 'Google Maps'];
        }
        if ($host === 'openstreetmap.org' && $path === '/export/embed.html' && preg_match('/^[0-9.,-]+$/', (string) ($q['bbox'] ?? '')) === 1) {
            $marker = preg_match('/^[0-9.,-]+$/', (string) ($q['marker'] ?? '')) === 1 ? '&marker=' . rawurlencode((string) $q['marker']) : '';
            return ['src' => 'https://www.openstreetmap.org/export/embed.html?bbox=' . rawurlencode((string) $q['bbox']) . '&layer=mapnik' . $marker, 'ratio' => '4 / 3', 'provider' => 'OpenStreetMap'];
        }
        if ($host === 'calendly.com' && preg_match('#^/([A-Za-z0-9._-]{2,64})(?:/([A-Za-z0-9._-]{1,64}))?/?$#', $path, $m)) {
            $site = (string) parse_url(SiteFiles::siteUrl(), PHP_URL_HOST);
            return ['src' => 'https://calendly.com/' . $m[1] . (($m[2] ?? '') !== '' ? '/' . $m[2] : '') . ($site !== '' ? '?embed_domain=' . rawurlencode($site) . '&embed_type=Inline' : ''), 'ratio' => '3 / 4', 'provider' => 'Calendly'];
        }
        return null;
    }
}
