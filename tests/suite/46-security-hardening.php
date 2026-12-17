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

// Client address: forwarded headers count only from a trusted proxy.
$savedServer = $_SERVER;
$_SERVER['REMOTE_ADDR'] = '203.0.113.9';
$_SERVER['HTTP_X_FORWARDED_FOR'] = '198.51.100.7';
Config::set(ConfigKeys::TRUSTED_PROXIES, []);
expect('forwarded header ignored without trusted proxies', ClientIp::get(), '203.0.113.9');
Config::set(ConfigKeys::TRUSTED_PROXIES, ['10.0.0.0/8']);
expect('forwarded header ignored from an untrusted sender', ClientIp::get(), '203.0.113.9');
$_SERVER['REMOTE_ADDR'] = '10.1.2.3';
expect('forwarded header used from a trusted proxy', ClientIp::get(), '198.51.100.7');
$_SERVER['HTTP_X_FORWARDED_FOR'] = '6.6.6.6, 198.51.100.7, 10.9.9.9';
expect('rightmost untrusted hop wins (spoofed prefix ignored)', ClientIp::get(), '198.51.100.7');
$_SERVER['HTTP_X_FORWARDED_FOR'] = 'garbage';
expect('garbage forwarded header falls back to the sender', ClientIp::get(), '10.1.2.3');
expect('cidr match', ClientIp::matches('192.168.5.9', ['192.168.4.0/23']), true);
expect('cidr miss', ClientIp::matches('192.168.6.9', ['192.168.4.0/23']), false);
expect('ipv6 match', ClientIp::matches('2001:db8::5', ['2001:db8::/32']), true);
expect('bad entries rejected', [ClientIp::validEntry('10.0.0.0/33'), ClientIp::validEntry('nope'), ClientIp::validEntry('10.0.0.1')], [false, false, true]);
Config::set(ConfigKeys::TRUSTED_PROXIES, []);
$_SERVER = $savedServer;

// One username cannot be guessed from many addresses.
$thUser = 'throttle-target';
Auth::createUser($thUser, 'correct horse battery 9', 'editor');
$thThrowBefore = Response::$throw;
Response::$throw = true;
$thLocked = false;
for ($i = 1; $i <= 12 && !$thLocked; $i++) {
    $_SERVER['REMOTE_ADDR'] = '198.18.0.' . $i;
    try {
        Auth::login($thUser, 'wrong-' . $i);
    } catch (Throwable $e) {
        $thLocked = str_contains($e->getMessage(), 'Too many');
    }
}
expect('username locks after repeated failures from different addresses', $thLocked, true);
$_SERVER['REMOTE_ADDR'] = '198.18.1.1';
$thMsg = '';
try {
    Auth::login($thUser, 'correct horse battery 9');
} catch (Throwable $e) {
    $thMsg = $e->getMessage();
}
expectContains('locked username waits even with the right password', $thMsg, 'Too many');
Response::$throw = $thThrowBefore;
$_SERVER = $savedServer;

// Secrets at rest: the captcha secret is encrypted in config.json and read back in plain text.
$capThrowBefore = Response::$throw;
Response::$throw = true;
Forms::saveSettings(['captcha_provider' => 'turnstile', 'captcha_secret' => 'sekrit-captcha-value']);
Response::$throw = $capThrowBefore;
expect('captcha secret is not stored in plain text', str_contains((string) Config::get(ConfigKeys::FORMS_CAPTCHA_SECRET, ''), 'sekrit'), false);
expect('captcha secret reads back', Forms::captchaSecret(), 'sekrit-captcha-value');
Config::set(ConfigKeys::FORMS_CAPTCHA_SECRET, 'old-plain-secret');
expect('a secret saved before encryption still works', Forms::captchaSecret(), 'old-plain-secret');
Config::set(ConfigKeys::FORMS_CAPTCHA_PROVIDER, 'none');
Config::set(ConfigKeys::FORMS_CAPTCHA_SECRET, '');

// SFTP needs a pinned host key.
$sftpOpts = new ReflectionMethod(SftpDeployTarget::class, 'curlOptions');
$sftpOpts->setAccessible(true);
expectThrows('sftp without a host key is refused', static fn () => $sftpOpts->invoke(new SftpDeployTarget(['host' => 'h', 'username' => 'u', 'password' => 'p'])), 'host key fingerprint');
$sftpMd5 = $sftpOpts->invoke(new SftpDeployTarget(['host' => 'h', 'username' => 'u', 'password' => 'p', 'host_key_md5' => str_repeat('ab', 16)]));
expect('sftp md5 fingerprint pinned', $sftpMd5['CURLOPT_SSH_HOST_PUBLIC_KEY_MD5'] ?? null, str_repeat('ab', 16));
if (defined('CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256')) {
    $b64 = rtrim(base64_encode(hash('sha256', 'key', true)), '=');
    $sftpSha = $sftpOpts->invoke(new SftpDeployTarget(['host' => 'h', 'username' => 'u', 'password' => 'p', 'host_key_sha256' => 'SHA256:' . $b64]));
    expect('sftp sha256 fingerprint pinned', $sftpSha['CURLOPT_SSH_HOST_PUBLIC_KEY_SHA256'] ?? null, $b64);
}
