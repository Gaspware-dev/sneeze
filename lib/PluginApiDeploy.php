<?php

declare(strict_types=1);

/**
 * PluginApi facade: Deploy. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiDeploy extends PluginApiPart
{
    /**
     * Add a deploy target type. The class must implement DeployTarget.
     *
     * @param class-string<DeployTarget> $class
     */
    public function deployTarget(string $class): void
    {
        $this->requireCapability('deploy');
        Deploy::registerType($this->pluginId, $class);
    }

    /** @return list<array{type: string, class: string, owner: string}> */
    public function deployTargets(): array
    {
        $this->requireApi(8, 'deployTargets');
        $this->requireCapability('deploy');
        return Deploy::registry();
    }
}
