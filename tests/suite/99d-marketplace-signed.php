<?php

declare(strict_types=1);

// Signed marketplace source: Ed25519 registry, sha256 pins, yanked versions, compatibility, fallback, SSRF guard.

if (class_exists('ZipArchive') && function_exists('sodium_crypto_sign_keypair')) {
    $mkDir = $installDir . '/mk-src';
    @mkdir($mkDir, 0755, true);
    file_put_contents($mkDir . '/Plugin.php', "<?php\nclass SignedMkPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
    file_put_contents($mkDir . '/plugin.json', json_encode([
        'id' => 'signedmk', 'name' => 'Signed', 'version' => '1.0.0', 'description' => 'x',
        'api' => 1, 'entry' => 'Plugin.php', 'class' => 'SignedMkPlugin', 'capabilities' => [],
    ]));
    $mkZip = $installDir . '/mk.zip';
    $z = new ZipArchive();
    $z->open($mkZip, ZipArchive::CREATE | ZipArchive::OVERWRITE);
    $z->addFile($mkDir . '/plugin.json', 'plugin.json');
    $z->addFile($mkDir . '/Plugin.php', 'Plugin.php');
    $z->close();
    $mkHash = hash_file('sha256', $mkZip);

    $kp = sodium_crypto_sign_keypair();
    $pub = base64_encode(sodium_crypto_sign_publickey($kp));
    $sec = sodium_crypto_sign_secretkey($kp);
    $other = base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
    $base = 'https://marketplace.test';

    $registry = static function (array $overrides = []) use ($base, $mkHash): array {
        $plugin = $overrides + [
            'id' => 'signedmk', 'name' => 'Signed', 'description' => 'From the marketplace', 'verified' => true,
            'logo' => $base . '/media/signedmk/a.png', 'screenshots' => [$base . '/media/signedmk/s.svg', 'https://evil.test/s.png'],
            'versions' => ['1.0.0' => $mkHash, '1.1.0' => str_repeat('a', 64)],
            'download' => ['1.0.0' => $base . '/download/signedmk/1.0.0.zip', '1.1.0' => $base . '/download/signedmk/1.1.0.zip'],
            'yanked' => ['1.1.0'],
        ];
        return ['plugins' => [$plugin, ['id' => 'future', 'name' => 'Future', 'min_sneeze' => '99.0.0', 'versions' => ['1.0.0' => $mkHash], 'download' => ['1.0.0' => $base . '/download/future/1.0.0.zip']]], 'generated_at' => '2026-12-18T00:00:00Z', 'new_key' => 1];
    };

    $state = ['body' => json_encode($registry(), JSON_PRETTY_PRINT), 'sig' => '', 'etag' => '"e1"', 'zip' => $mkZip, 'calls' => [], 'down' => false];
    $state['sig'] = base64_encode(sodium_crypto_sign_detached($state['body'], $sec));
    $transport = static function (string $url, int $max, ?string $etag, ?string $saveTo) use (&$state, $base): ?array {
        $state['calls'][] = [$url, $etag];
        if ($state['down']) {
            throw new PluginException('offline');
        }
        if ($url === $base . '/registry.json') {
            return $etag === $state['etag'] ? ['status' => 304, 'body' => '', 'etag' => $etag] : ['status' => 200, 'body' => $state['body'], 'etag' => $state['etag']];
        }
        if ($url === $base . '/registry.json.sig') {
            return ['status' => 200, 'body' => $state['sig'] . "\n", 'etag' => ''];
        }
        if (str_ends_with($url, '/download/signedmk/1.0.0.zip')) {
            copy($state['zip'], (string) $saveTo);
            return ['status' => 200, 'body' => '', 'etag' => ''];
        }
        if (str_ends_with($url, '.png')) {
            file_put_contents((string) $saveTo, "\x89PNG\r\n\x1a\n" . str_repeat('x', 20));
            return ['status' => 200, 'body' => '', 'etag' => ''];
        }
        return null;
    };
    $cacheFile = Config::dataDir() . '/marketplace-registry.json';
    $reset = static function () use ($cacheFile): void {
        @unlink($cacheFile);
    };
    PluginMarketplace::$transport = $transport;
    Config::set(ConfigKeys::MARKETPLACE_URL, $base);
    $keys = [sodium_crypto_sign_publickey($kp)];

    expect('shipped key is 32 bytes', array_map(static fn ($k) => strlen((string) base64_decode($k, true)), PluginMarketplace::PUBLIC_KEYS), [32]);

    // Signature primitive
    $body = $state['body'];
    $sig = $state['sig'];
    expect('signature accepted', PluginMarketplace::verifyRegistry($body, $sig, $keys), true);
    expect('signature with trailing newline accepted', PluginMarketplace::verifyRegistry($body, $sig . "\n", $keys), true);
    expect('tampered body rejected', PluginMarketplace::verifyRegistry($body . ' ', $sig, $keys), false);
    expect('wrong key rejected', PluginMarketplace::verifyRegistry($body, $sig, [base64_decode($other)]), false);
    expect('malformed signature rejected', PluginMarketplace::verifyRegistry($body, 'not base64!!', $keys), false);
    expect('short signature rejected', PluginMarketplace::verifyRegistry($body, base64_encode('short'), $keys), false);
    expect('second pinned key works (rotation)', PluginMarketplace::verifyRegistry($body, $sig, [base64_decode($other), $keys[0]]), true);

    // Default source needs a pinned key; none means the GitHub registry
    PluginMarketplace::$keysOverride = [];
    $reset();
    GitHubUpdater::$fetcher = static fn (string $url, ?string $saveTo): string => json_encode(['plugins' => [['id' => 'gh', 'repo' => 'acme/gh']]]);
    expect('no pinned key falls back to github', array_column(PluginMarketplace::registry(), 'id'), ['gh']);
    expectContains('no key warning', PluginMarketplace::$lastWarning, 'signing key');
    expect('no key makes no marketplace request', $state['calls'], []);

    // Verified registry
    PluginMarketplace::$keysOverride = [$pub];
    $rows = PluginMarketplace::registry();
    expect('marketplace source used', PluginMarketplace::$lastSource, 'marketplace');
    expect('unknown top-level keys ignored', array_column($rows, 'id'), ['signedmk', 'future']);
    expect('marketplace pins exclude yanked', $rows[0]['versions'], ['1.0.0' => $mkHash]);
    expect('marketplace keeps yanked list', $rows[0]['yanked'], ['1.1.0']);
    expect('marketplace logo is an absolute marketplace URL', $rows[0]['logo'], $base . '/media/signedmk/a.png');
    expect('marketplace drops svg and foreign screenshots', $rows[0]['screenshots'], []);

    // Cache: fresh copy makes no request; stale copy revalidates with If-None-Match
    $n = count($state['calls']);
    PluginMarketplace::registry();
    expect('fresh cache makes no request', count($state['calls']), $n);
    $cached = json_decode((string) file_get_contents($cacheFile), true);
    $cached['at'] = time() - 3600;
    file_put_contents($cacheFile, json_encode($cached));
    $state['calls'] = [];
    PluginMarketplace::registry();
    expect('stale cache revalidates with ETag', $state['calls'], [[$base . '/registry.json', '"e1"']]);

    // Listing: Verified, newest non-yanked, incompatibility, no GitHub releases call
    $list = PluginMarketplace::listing();
    expect('listing source', $list['source'], 'marketplace');
    expect('listing verified', $list['plugins'][0]['verified'], true);
    expect('listing latest skips yanked', $list['plugins'][0]['latest_version'], '1.0.0');
    expect('listing logo cached and served locally', str_contains((string) $list['plugins'][0]['logo_url'], 'api/plugins/marketplace/logo'), true);
    expectContains('listing incompatible reason', (string) $list['plugins'][1]['incompatible'], 'Needs Sneeze 99.0.0');

    // Install: compat gate, yanked, sha mismatch, success
    expectThrows('incompatible plugin refused', static fn () => PluginMarketplace::install('future'), 'Needs Sneeze');
    expectThrows('yanked version never installable', static fn () => PluginMarketplace::install('signedmk', '1.1.0'), 'withdrawn');
    $state['zip'] = $installDir . '/mk-bad.zip';
    copy($mkZip, $state['zip']);
    file_put_contents($state['zip'], 'tamper', FILE_APPEND);
    expectThrows('sha256 mismatch aborts', static fn () => PluginMarketplace::install('signedmk'), 'does not match the checksum');
    expect('mismatched zip deleted', glob(Config::dataDir() . '/plugin-download-*.zip'), []);
    $state['zip'] = $mkZip;
    $installedMk = PluginMarketplace::install('signedmk');
    expect('marketplace install dispatches plugin type', [$installedMk['id'], $installedMk['version']], ['signedmk', '1.0.0']);

    // Installed yanked version is flagged
    $state['body'] = json_encode($registry(['yanked' => ['1.0.0'], 'versions' => ['1.0.0' => $mkHash], 'download' => ['1.0.0' => $base . '/download/signedmk/1.0.0.zip']]));
    $state['sig'] = base64_encode(sodium_crypto_sign_detached($state['body'], $sec));
    $state['etag'] = '"e2"';
    $reset();
    $flag = PluginMarketplace::listing()['plugins'][0];
    expect('installed yanked version flagged', $flag['installed_yanked'], true);
    expect('only-yanked plugin has no latest', $flag['latest_version'], null);
    Plugins::delete('signedmk');

    // Bad signature: retry once, then refuse; with a verified cache, warn and keep it
    $good = $state['body'];
    $state['sig'] = base64_encode(str_repeat('z', 64));
    $reset();
    $state['calls'] = [];
    expectThrows('bad signature with no cache refuses', static fn () => PluginMarketplace::registry(), 'signature');
    expect('bad signature is retried once', count(array_filter($state['calls'], static fn ($c) => $c[0] === $base . '/registry.json')), 2);
    $state['sig'] = base64_encode(sodium_crypto_sign_detached($good, $sec));
    PluginMarketplace::registry();
    $cached = json_decode((string) file_get_contents($cacheFile), true);
    $cached['at'] = time() - 3600;
    $cached['etag'] = '';
    file_put_contents($cacheFile, json_encode($cached));
    $state['sig'] = base64_encode(str_repeat('z', 64));
    expect('bad signature with cache keeps the verified copy', count(PluginMarketplace::registry()), 2);
    expectContains('bad signature warning', PluginMarketplace::$lastWarning, 'signature');

    // Unreachable: cached copy, else GitHub fallback
    $cached['at'] = time() - 3600;
    file_put_contents($cacheFile, json_encode($cached));
    $state['sig'] = base64_encode(sodium_crypto_sign_detached($good, $sec));
    $state['down'] = true;
    expect('unreachable uses verified cache', PluginMarketplace::registry()[0]['id'], 'signedmk');
    $reset();
    expect('unreachable with no cache uses github', array_column(PluginMarketplace::registry(), 'id'), ['gh']);
    expect('github fallback source', PluginMarketplace::$lastSource, 'github');
    $state['down'] = false;

    // Marketplace off: GitHub only
    Config::set(ConfigKeys::MARKETPLACE_URL, '');
    $state['calls'] = [];
    expect('empty marketplace_url uses github', array_column(PluginMarketplace::registry(), 'id'), ['gh']);
    expect('empty marketplace_url makes no marketplace request', $state['calls'], []);
    Config::set(ConfigKeys::MARKETPLACE_URL, $base);

    // SSRF guard still applies to a registry-supplied download URL
    $state['body'] = json_encode($registry(['versions' => ['1.0.0' => $mkHash], 'yanked' => [], 'download' => ['1.0.0' => 'https://127.0.0.1/evil.zip']]));
    $state['sig'] = base64_encode(sodium_crypto_sign_detached($state['body'], $sec));
    $reset();
    expectThrows('private download address refused', static fn () => PluginMarketplace::install('signedmk'), 'private or local');

    // Old registry shape still parses when the legacy source is read
    GitHubUpdater::$fetcher = static fn (string $url, ?string $saveTo): string => json_encode(['plugins' => [['id' => 'old', 'repo' => 'acme/old', 'versions' => ['1.0.0' => $mkHash]]]]);
    PluginMarketplace::$keysOverride = [];
    $old = PluginMarketplace::registry();
    expect('legacy shape parses', [$old[0]['id'], $old[0]['source'], $old[0]['versions'], $old[0]['yanked']], ['old', 'github', ['1.0.0' => $mkHash], []]);

    // Without ext-sodium: unsigned registry is used with a warning; the sha256 pin still gates installs
    PluginMarketplace::$noSodium = true;
    $state['body'] = json_encode($registry());
    $state['sig'] = '';
    $reset();
    expect('no sodium uses the unsigned marketplace registry', array_column(PluginMarketplace::registry(), 'id'), ['signedmk', 'future']);
    expectContains('no sodium warns', PluginMarketplace::$lastWarning, 'sodium');
    expect('no sodium source', PluginMarketplace::$lastSource, 'marketplace');
    $state['zip'] = $installDir . '/mk-bad.zip';
    expectThrows('unsigned install still needs matching sha256', static fn () => PluginMarketplace::install('signedmk'), 'does not match the checksum');
    PluginMarketplace::$noSodium = false;

    // Types: only plugin installs today
    expectThrows('unknown type refused', static fn () => (new ReflectionMethod(PluginMarketplace::class, 'installArtifact'))->invoke(null, 'theme', $mkZip, 100, 'x'), 'type theme');

    PluginMarketplace::$transport = null;
    PluginMarketplace::$keysOverride = [];
    Config::set(ConfigKeys::MARKETPLACE_URL, PluginMarketplace::DEFAULT_URL);
    GitHubUpdater::$fetcher = null;
    @unlink($cacheFile);
} else {
    echo "skip signed marketplace (ZipArchive or sodium missing)\n";
}
