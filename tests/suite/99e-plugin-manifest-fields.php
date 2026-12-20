<?php

declare(strict_types=1);

// plugin.json: min_sneeze, listing fields, unknown keys as warnings.
$mfBase = ['id' => 'mfplug', 'name' => 'Manifest', 'version' => '1.0.0', 'description' => '', 'api' => 6, 'entry' => 'Plugin.php', 'class' => 'MfPlugin', 'capabilities' => ['site.read']];
$mfMake = static function (array $extra) use ($mfBase): string {
    $dir = sys_get_temp_dir() . '/sneeze-mf-' . bin2hex(random_bytes(4)) . '/mfplug';
    mkdir($dir, 0755, true);
    file_put_contents($dir . '/Plugin.php', "<?php\nclass MfPlugin implements SneezePlugin { public function boot(PluginApi \$api): void {} }\n");
    file_put_contents($dir . '/plugin.json', json_encode(array_merge($mfBase, $extra)));
    return $dir;
};

expect('min_sneeze below current loads', PluginManifest::parse($mfMake(['min_sneeze' => '2.1.0']))['min_sneeze'], '2.1.0');
expect('min_sneeze takes a pre-release', PluginManifest::parse($mfMake(['min_sneeze' => '2.2.0-beta.1']))['min_sneeze'], '2.2.0-beta.1');
foreach (['2.1', 'latest', 21] as $bad) {
    expectThrows('bad min_sneeze ' . json_encode($bad), static fn () => PluginManifest::parse($mfMake(['min_sneeze' => $bad])), 'min_sneeze');
}

$mfInfo = PluginManifest::parse($mfMake(['author' => 'Ada', 'license' => 'MPL-2.0', 'homepage' => 'https://example.com/p', 'tags' => ['a', 'b']]));
expect('listing fields load', [$mfInfo['author'], $mfInfo['license'], $mfInfo['homepage'], $mfInfo['tags']], ['Ada', 'MPL-2.0', 'https://example.com/p', ['a', 'b']]);
expect('a non-https homepage is ignored', PluginManifest::parse($mfMake(['homepage' => 'http://example.com']))['homepage'], '');
expect('only 5 tags are kept', count(PluginManifest::parse($mfMake(['tags' => ['1', '2', '3', '4', '5', '6']]))['tags']), 5);
expectThrows('tags must be strings', static fn () => PluginManifest::parse($mfMake(['tags' => [1]])), 'tags');
expectThrows('author must be a string', static fn () => PluginManifest::parse($mfMake(['author' => []])), 'author');

$mfUnknown = PluginManifest::parse($mfMake(['future_field' => 1, 'other' => 'x']));
expect('unknown keys are listed and ignored', [$mfUnknown['unknown_fields'], isset($mfUnknown['future_field'])], [['future_field', 'other'], false]);
expect('unknown keys give a warning', Plugins::manifestWarnings($mfUnknown), ['plugin.json has fields this Sneeze does not use: future_field, other']);
expectThrows('a bad value in a known field still fails', static fn () => PluginManifest::parse($mfMake(['future' => 1, 'capabilities' => ['nope']])), 'Unknown capability');

// The marketplace creator guide example
$mfGuide = PluginManifest::parse($mfMake(['min_sneeze' => '2.1.0', 'api' => 6, 'capabilities' => ['http'], 'http_hosts' => ['api.example.com']]));
expect('creator guide manifest loads', [$mfGuide['min_sneeze'], $mfGuide['http_hosts']], ['2.1.0', ['api.example.com']]);

// Too new for this Sneeze: upload/install and enable refuse
$mfNeeds = 'Needs Sneeze 99.0.0 or newer (this is ' . Version::current() . ')';
$mfDir = $mfMake(['min_sneeze' => '99.0.0']);
$mfZipPath = sys_get_temp_dir() . '/sneeze-mf-' . bin2hex(random_bytes(4)) . '.zip';
$mfZip = new ZipArchive();
$mfZip->open($mfZipPath, ZipArchive::CREATE);
foreach (['Plugin.php', 'plugin.json'] as $mfFile) {
    $mfZip->addFile($mfDir . '/' . $mfFile, 'mfplug/' . $mfFile);
}
$mfZip->close();
expectThrows('zip install refuses a plugin that needs a newer Sneeze', static fn () => Plugins::installZipFile($mfZipPath, (int) filesize($mfZipPath)), $mfNeeds);
unlink($mfZipPath);
expect('the refused plugin was not installed', is_dir(Config::dataDir() . '/plugins' . '/mfplug'), false);

$mfLive = Config::dataDir() . '/plugins' . '/mfplug';
mkdir($mfLive, 0755, true);
copy($mfDir . '/Plugin.php', $mfLive . '/Plugin.php');
copy($mfDir . '/plugin.json', $mfLive . '/plugin.json');
Plugins::reboot();
expectThrows('enable refuses a plugin that needs a newer Sneeze', static fn () => Plugins::enable('mfplug'), $mfNeeds);
$mfListed = array_values(array_filter(Plugins::listPayload(false)['plugins'], static fn (array $p): bool => $p['id'] === 'mfplug'))[0] ?? [];
expect('the Plugins screen shows the reason', $mfListed['error'] ?? null, $mfNeeds);
expect('the payload carries min_sneeze', $mfListed['min_sneeze'] ?? null, '99.0.0');
Plugins::uninstall('mfplug', true);
