<?php

declare(strict_types=1);

/**
 * Identity and capability state shared by PluginApi and its per-capability facades
 * (PluginApiSite, PluginApiStudio, PluginApiRoutes, PluginApiCompile, PluginApiDeploy,
 * PluginApiHttp, PluginApiMail, PluginApiMedia). Capability checks live here and nowhere else.
 */
final class PluginApiContext
{
    /** @var list<string> */
    public readonly array $capabilities;

    /**
     * @param array<string, mixed> $manifest parsed plugin.json
     */
    public function __construct(
        public readonly array $manifest,
        public readonly string $pluginId,
        public readonly string $pluginVersion,
        public readonly string $directory
    ) {
        $caps = $manifest['capabilities'] ?? [];
        $this->capabilities = is_array($caps) ? array_values($caps) : [];
    }

    /** The API version the plugin declared in plugin.json. */
    public function declaredApi(): int
    {
        return (int) ($this->manifest['api'] ?? 0);
    }

    public function requireCapability(string $capability): void
    {
        if (!in_array($capability, $this->capabilities, true)) {
            throw new PluginException('Plugin ' . $this->pluginId . ' is missing capability ' . $capability);
        }
    }

    /** Methods added in a newer API are refused for plugins that declared an older one. */
    public function requireApi(int $version, string $method): void
    {
        if ($this->declaredApi() < $version) {
            throw new PluginException($method . '() needs plugin API ' . $version . '; plugin ' . $this->pluginId . ' declares ' . $this->declaredApi());
        }
    }
}
