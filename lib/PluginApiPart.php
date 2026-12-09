<?php

declare(strict_types=1);

/**
 * Base of the PluginApi facades. Holds the PluginApi it serves (for calls into other groups) and the
 * shared PluginApiContext. Identity values read like properties ($this->pluginId, $this->manifest,
 * $this->directory, $this->capabilities).
 *
 * @property-read string $pluginId
 * @property-read string $pluginVersion
 * @property-read string $directory
 * @property-read array<string, mixed> $manifest
 * @property-read list<string> $capabilities
 */
abstract class PluginApiPart
{
    public function __construct(protected PluginApi $api, protected PluginApiContext $ctx)
    {
    }

    public function __get(string $name): mixed
    {
        return match ($name) {
            'pluginId' => $this->ctx->pluginId,
            'pluginVersion' => $this->ctx->pluginVersion,
            'directory' => $this->ctx->directory,
            'manifest' => $this->ctx->manifest,
            'capabilities' => $this->ctx->capabilities,
            default => throw new LogicException('Unknown property ' . $name),
        };
    }

    protected function requireCapability(string $capability): void
    {
        $this->ctx->requireCapability($capability);
    }

    /** Methods added in API N refuse plugins that declared an older api in plugin.json. */
    protected function requireApi(int $version, string $method): void
    {
        $this->ctx->requireApi($version, $method);
    }

    /**
     * @param callable(): array<string, mixed> $run
     * @return array<string, mixed>
     */
    protected function asPlugin(callable $run): array
    {
        $previous = PageRepository::$actingPlugin;
        PageRepository::$actingPlugin = $this->pluginId;
        try {
            return $run();
        } finally {
            PageRepository::$actingPlugin = $previous;
        }
    }

    /**
     * @template T
     * @param callable(): T $fn
     * @return T
     */
    protected function failAsException(callable $fn): mixed
    {
        $before = Response::$throw;
        Response::$throw = true;
        try {
            return $fn();
        } catch (PluginException $e) {
            throw $e;
        } catch (RuntimeException $e) {
            throw new PluginException($e->getMessage(), 0, $e);
        } finally {
            Response::$throw = $before;
        }
    }
}
