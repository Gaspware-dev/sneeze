<?php

declare(strict_types=1);

// Direct tests of the Compile* stage classes that Compiler orchestrates.

$cx = new CompileContext();

// CompileHead
expect('stage head: og locale from bare code', CompileHead::ogLocale('nb'), 'nb_NO');
expect('stage head: og locale from region code', CompileHead::ogLocale('en-gb'), 'en_GB');
expect('stage head: Compiler::ogLocale delegates', Compiler::ogLocale('sv'), CompileHead::ogLocale('sv'));
expectContains('stage head: lang attribute added', CompileHead::setHtmlLang('<html><head></head></html>', 'nb'), '<html lang="nb">');
expectContains('stage head: lang attribute replaced', CompileHead::setHtmlLang('<html lang="en"></html>', 'de'), 'lang="de"');
$headOut = CompileHead::injectHeadMeta('<html lang="en"><head></head><body></body></html>', ['canonical' => 'https://example.com/a.html', 'og_title' => 'Hi', 'noindex' => true], true, true);
expectContains('stage head: canonical added', $headOut, '<link rel="canonical" href="https://example.com/a.html">');
expectContains('stage head: noindex added', $headOut, '<meta name="robots" content="noindex">');
expect('stage head: no head means no change', CompileHead::injectHeadMeta('<p>x</p>', ['noindex' => true], true), '<p>x</p>');

// CompileSitemap
$sm = [['loc' => 'https://example.com/a.html', 'lastmod' => '2026-01-02', 'priority' => 0.5]];
expect('stage sitemap: Compiler delegates', (new Compiler())->compileSitemap($sm), CompileSitemap::build($sm));
expectContains('stage sitemap: priority', CompileSitemap::build($sm), '<priority>0.5</priority>');

// CompileContext
$cx->sectionExtras[7] = ['alt' => true];
$cx->curPreview = true;
expect('stage context: extrasFor merges preview flag', $cx->extrasFor(7), ['alt' => true, 'preview' => true]);
expect('stage context: extrasFor unknown block', $cx->extrasFor(8), ['preview' => true]);

// CompileBlocks
expect('stage blocks: variant falls back to first option', CompileBlocks::variantChoices(
    ['schema' => ['variants' => [['name' => 'size', 'options' => [['value' => 'sm'], ['value' => 'lg']]]]]],
    ['_variants' => ['size' => 'gone']]
)[0]['value'], 'sm');
expect('stage blocks: Compiler::variantChoices delegates', Compiler::variantChoices(['schema' => []], []), []);
$blocks = new CompileBlocks($cx, new Interpolator());
expect('stage blocks: empty slot publishes nothing', $blocks->renderBlocks([], 'content', false), '');
expectContains('stage blocks: empty slot shows dropzone in preview', $blocks->renderBlocks([], 'content', true), 'sneeze-dropzone');

// CompileSource
$src = new CompileSource($cx);
$norm = $src->normalizePageAssetFields(['header_mode' => 'bogus', 'disabled_script_ids' => ['3', 'x']]);
expect('stage source: bad mode falls back to inherit', $norm['header_mode'], 'inherit');
expect('stage source: id lists are cleaned', $norm['disabled_script_ids'], PageRepository::idList(['3', 'x']));
$gs = [['block_type' => ['slug' => GlobalSections::TYPE_SLUG], 'data' => ['section_id' => 999999], 'children' => []]];
expect('stage source: missing global section dropped on publish', $src->expandGlobals($gs, false), []);
expect('stage source: missing global section kept in preview', count($src->expandGlobals($gs, true)), 1);
$src->filterBlocks([], ['id' => 5], false);
expect('stage source: filterBlocks records current page', $cx->currentPage['id'], 5);

// CompileChrome
$chrome = new CompileChrome($cx, new Interpolator());
$cx->chromeCss = ['stale'];
expect('stage chrome: html without markers is untouched', $chrome->injectChrome('<p>x</p>', [], [], false), '<p>x</p>');
expect('stage chrome: state is reset per call', $cx->chromeCss, []);
expect('stage chrome: preview flag recorded', $cx->curPreview, false);

// CompileAssets
$assets = new CompileAssets($cx);
$compiled = $assets->compileLanguages('<div data-sz-search></div>', ['css' => '', 'jsHead' => '', 'jsFoot' => '']);
expectContains('stage assets: search assets added when used', $compiled['css'], '/* search */');
$collected = $assets->collectAssets(['css' => '.t{x:1}', 'js' => ''], [], ['custom_css' => '.p{y:2}'], false);
expectContains('stage assets: template css collected', $collected['css'], '/* template */');
expectContains('stage assets: page css collected last', $collected['css'], '/* page */');

// CompileDocument
$doc = new CompileDocument($cx);
$sealed = $doc->sealDocument('<html><head></head><body><p>hi</p></body></html>', ['slug' => 'x'], ['css' => 'p{color:red}', 'jsHead' => '', 'jsFoot' => ''], true, false);
expectContains('stage document: doctype added', $sealed, '<!DOCTYPE html>');
expectContains('stage document: css injected before </head>', $sealed, "<style>p{color:red}</style>\n</head>");

// CompilePreviewChrome
expectContains('stage preview chrome: injected before </body>', CompilePreviewChrome::inject('<body></body>'), "</script>\n</body>");
expect('stage preview chrome: view-only flag is static state', CompileContext::$viewOnly, false);
