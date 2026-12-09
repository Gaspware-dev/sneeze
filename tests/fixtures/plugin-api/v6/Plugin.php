<?php

declare(strict_types=1);

// API 6: page kinds, redirects, the data store.
class CompatV6Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v6');
        $kind = $api->pageKind(['id' => 'note', 'label' => 'Note', 'prefix' => 'compat-notes/']);
        $api->setOption('kind', $kind['id'] ?? null);
        $api->schema('notes', ['title' => 'text']);
        $api->table('notes')->insert(['title' => 'hello']);
        $api->setOption('rows', count($api->table('notes')->get()));
        $api->redirect('/compat-old', '/compat-new');
    }
}
