<?php

declare(strict_types=1);

// API 1: options, hooks, routes, studio contributions and read calls.
class CompatV1Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v1');
        $api->filter('compat.v1.value', static fn (mixed $v): mixed => $v . '+v1');
        $api->route('GET', 'ping', static fn (): array => ['ok' => true, 'pages' => 'v1']);
        $api->toolbarItem(['id' => 'compat-v1', 'label' => 'Compat v1', 'html' => '<button type="button">v1</button>']);
        $api->setOption('page_count', count($api->pages()));
    }
}
