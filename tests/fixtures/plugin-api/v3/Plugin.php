<?php

declare(strict_types=1);

// API 3: media manager reads, studioUrl, audit.
class CompatV3Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v3');
        $api->setOption('media_is_list', is_array($api->media()));
        $api->setOption('studio_url', $api->studioUrl('pages'));
        $api->audit('compat_v3', 'fixture', ['api' => 3]);
    }
}
