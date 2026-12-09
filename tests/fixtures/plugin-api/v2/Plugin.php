<?php

declare(strict_types=1);

// API 2: SneezePluginLifecycle.
class CompatV2Plugin implements SneezePlugin, SneezePluginLifecycle
{
    public function onEnable(PluginApi $api): void
    {
        $api->setOption('enabled_hook', 'ran');
    }

    public function onDisable(PluginApi $api): void
    {
        $api->setOption('disabled_hook', 'ran');
    }

    public function onUninstall(PluginApi $api): void
    {
    }

    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v2');
    }
}
