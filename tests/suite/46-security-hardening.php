<?php

declare(strict_types=1);

// Security hardening: SVG sanitizing, outbound fetch limits, update integrity, proxy-aware throttling, secrets at rest.

$evilSvg = '<svg xmlns="http://www.w3.org/2000/svg" xmlns:xlink="http://www.w3.org/1999/xlink" width="10" height="10" onload="alert(1)">'
    . '<script>alert(1)</script><foreignObject><div>x</div></foreignObject>'
    . '<a xlink:href="javascript:alert(1)"><rect width="5" height="5" fill="url(http://evil.test/x)" onclick="x()"/></a>'
    . '<image href="https://evil.test/track.png"/><use href="#ok"/><circle id="ok" r="2" style="fill:red"/></svg>';
$cleanSvg = (string) SvgSanitizer::clean($evilSvg);
foreach (['<script', 'onload', 'onclick', 'foreignObject', 'javascript:', 'evil.test'] as $bad) {
    expect("svg sanitizer strips {$bad}", stripos($cleanSvg, $bad), false);
}
expectContains('svg sanitizer keeps shapes', $cleanSvg, '<circle');
expectContains('svg sanitizer keeps local use', $cleanSvg, 'href="#ok"');
expect('svg with DOCTYPE refused', SvgSanitizer::clean('<!DOCTYPE svg [<!ENTITY a "b">]><svg xmlns="http://www.w3.org/2000/svg"/>'), null);
expect('non-svg xml refused', SvgSanitizer::clean('<html><body/></html>'), null);
expect('garbage refused', SvgSanitizer::clean('not xml'), null);

$svgTmpIn = tempnam(sys_get_temp_dir(), 'svgin');
file_put_contents($svgTmpIn, $evilSvg);
$svgIngested = (new MediaStore())->ingest($svgTmpIn, 'evil.svg', 1);
unlink($svgTmpIn);
$svgDraft = (string) file_get_contents(MediaStore::draftAbs(MediaStore::storageKey((string) $svgIngested['path'])));
expect('ingested svg is stored clean', stripos($svgDraft, '<script'), false);
expectContains('ingested svg keeps shapes', $svgDraft, '<circle');

$legacySvg = addMediaFile($evilSvg, 'legacy.svg', 'image/svg+xml');
$legacyRow = Database::pdo()->query('SELECT * FROM media WHERE id = ' . (int) $legacySvg['id'])->fetch();
MediaStore::copyToSite($legacyRow);
$legacyPub = (string) file_get_contents(MediaStore::publishedAbs($legacySvg['storage_key']));
expect('published copy of an old svg is cleaned', stripos($legacyPub, '<script'), false);
expect('published svg keeps shapes', str_contains($legacyPub, '<circle'), true);

// Plugin URL imports never reach private or local addresses.
foreach (['http://127.0.0.1/a.png', 'http://169.254.169.254/latest/meta-data', 'http://[::1]/a.png', 'http://10.0.0.5/a.png', 'http://localhost/a.png'] as $internalUrl) {
    $dest = tempnam(sys_get_temp_dir(), 'dl');
    expectThrows("download refuses {$internalUrl}", static fn () => PluginHttp::download($internalUrl, $dest, 1024), 'private or local');
    @unlink($dest);
}
$dest = tempnam(sys_get_temp_dir(), 'dl');
expectThrows('download refuses odd ports', static fn () => PluginHttp::download('http://example.com:8080/a.png', $dest, 1024), 'port 80 or 443');
expectThrows('download refuses file urls', static fn () => PluginHttp::download('file:///etc/passwd', $dest, 1024), 'http or https');
@unlink($dest);
