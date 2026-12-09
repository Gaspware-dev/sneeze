<?php

declare(strict_types=1);

// ConfigKeys: the schema covers every constant, every key used in code, and defaults match types.

$ckRoot = dirname(__DIR__, 2);
$ckSchema = ConfigKeys::schema();
$ckConsts = (new ReflectionClass(ConfigKeys::class))->getConstants();

expect('every ConfigKeys constant is in the schema', array_values(array_diff(array_values($ckConsts), array_keys($ckSchema))), []);
expect('every schema key has a constant', array_values(array_diff(array_keys($ckSchema), array_values($ckConsts))), []);

$ckBadTypes = [];
foreach ($ckSchema as $ckKey => $ckDef) {
    $ckType = match (true) {
        is_bool($ckDef['default']) => 'bool',
        is_int($ckDef['default']) => 'int',
        is_string($ckDef['default']) => 'string',
        is_array($ckDef['default']) => 'array',
        default => 'other',
    };
    if ($ckType !== $ckDef['type'] || ($ckDef['description'] ?? '') === '') {
        $ckBadTypes[] = $ckKey;
    }
    if (isset($ckDef['normalize']) && !is_callable($ckDef['normalize'])) {
        $ckBadTypes[] = $ckKey . ' (normalize)';
    }
}
expect('schema defaults match declared types and have descriptions', $ckBadTypes, []);

if (!(new ReflectionProperty(Config::class, 'installDir'))->isInitialized()) {
    Config::init($installDir);
}
// Config::defaults() keys all exist in the schema, with matching defaults where fixed.
$ckMissing = array_values(array_diff(array_keys(Config::defaults()), array_keys($ckSchema)));
expect('Config::defaults keys are in the schema', $ckMissing, []);
$ckMismatch = [];
foreach (Config::defaults() as $ckKey => $ckVal) {
    if ($ckKey !== 'site_root' && ($ckSchema[$ckKey]['default'] ?? null) !== $ckVal) {
        $ckMismatch[] = $ckKey;
    }
}
expect('Config::defaults agree with the schema', $ckMismatch, []);

// No string-literal keys left at Config::get/set call sites, and any literal is in the schema.
$ckLiterals = [];
$ckFiles = array_merge(glob($ckRoot . '/lib/*.php') ?: [], glob($ckRoot . '/views/*.php') ?: [], glob($ckRoot . '/plugins/*/*.php') ?: [], [$ckRoot . '/index.php', $ckRoot . '/cli.php', $ckRoot . '/cron.php']);
foreach ($ckFiles as $ckFile) {
    if (!is_file($ckFile) || basename($ckFile) === 'ConfigKeys.php') {
        continue;
    }
    if (preg_match_all("/\bConfig::(?:get|set)\(\s*'([a-z_0-9]+)'/", (string) file_get_contents($ckFile), $ckM)) {
        foreach ($ckM[1] as $ckK) {
            $ckLiterals[] = basename($ckFile) . ':' . $ckK;
        }
    }
}
expect('no literal keys left at Config::get/set call sites', $ckLiterals, []);

expect('Config::typed falls back to the schema default', Config::typed('trash_days') === Config::get('trash_days', Trash::DEFAULT_DAYS), true);
expect('Config::typed of an unknown key is null', Config::typed('no_such_key_x'), null);
