<?php

declare(strict_types=1);

class CompatV8Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v8');
        $api->setOption('kinds_is_list', array_is_list($api->pageKinds()));
        $api->setOption('targets_have_ftp', in_array('ftp', array_column($api->deployTargets(), 'type'), true));
    }
}
