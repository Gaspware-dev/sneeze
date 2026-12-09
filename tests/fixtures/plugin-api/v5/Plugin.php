<?php

declare(strict_types=1);

// API 5: listSiteFiles(), notify(), scheduler.run, secrets.
class CompatV5Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->setOption('booted', 'v5');
        $api->setOption('files_is_list', is_array($api->listSiteFiles()));
        $api->setSecret('token', 'abc');
        $api->setOption('secret_roundtrip', $api->secret('token'));
        $api->on('scheduler.run', static function () use ($api): void {
            $api->setOption('scheduler_ran', true);
        });
        $api->notify('Compat v5 booted');
    }
}
