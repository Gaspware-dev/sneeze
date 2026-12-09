<?php

declare(strict_types=1);

// API 4: deployTarget() and the deploy capability.
final class CompatV4Target implements DeployTarget
{
    public static function describe(): array
    {
        return ['type' => 'compat-v4', 'label' => 'Compat v4', 'summary' => 'Fixture target.', 'incremental' => true, 'fields' => [
            ['key' => 'url', 'label' => 'URL', 'type' => 'text', 'required' => true],
        ]];
    }

    public function __construct(array $config)
    {
    }

    public function test(): string
    {
        return 'ok';
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
    }
}

class CompatV4Plugin implements SneezePlugin
{
    public function boot(PluginApi $api): void
    {
        $api->deployTarget(CompatV4Target::class);
        $api->setOption('booted', 'v4');
    }
}
