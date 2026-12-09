<?php

declare(strict_types=1);

// API 7: generated pages, log(), healthCheck(), jsonLd().
class CompatV7Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v7');
        $api->generatedPages(static fn (): array => [
            ['slug' => 'compat-v7', 'title' => 'Compat', 'html' => '<!DOCTYPE html><html lang="en"><head><title>Compat</title></head><body><h1>Compat</h1></body></html>'],
        ]);
        $api->healthCheck(static fn () => true);
        $api->log('info', 'compat v7 booted');
        $api->setOption('ld', $api->jsonLd('Thing', ['name' => 'x'])['@type'] ?? null);
    }
}
