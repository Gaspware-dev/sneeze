<?php

declare(strict_types=1);

/**
 * PluginApi facade: Routes. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiRoutes extends PluginApiPart
{
    /** @var array<string, list<string>> plugin id => hosts http() is limited to inside the running route */
    public static array $routeHosts = [];

    /**
     * Register an exact route under /api/plugin/{id}/.
     *
     * @param array{admin?: bool, stream?: bool, signed?: bool, http_hosts?: list<string>} $opts http_hosts (API 7)
     *        limits http() inside this route to those of the plugin's hosts, for example an AI route that may only reach one service
     */
    public function route(string $method, string $path, callable $handler, array $opts = []): void
    {
        $this->requireCapability('routes');
        if (isset($opts['http_hosts'])) {
            $limit = array_values(array_filter((array) $opts['http_hosts'], 'is_string'));
            if ($limit === []) {
                throw new PluginException('route http_hosts needs at least one host');
            }
            $inner = $handler;
            $plugin = $this->pluginId;
            $handler = static function (...$args) use ($inner, $limit, $plugin) {
                $before = PluginApiRoutes::$routeHosts[$plugin] ?? null;
                PluginApiRoutes::$routeHosts[$plugin] = $limit;
                $result = $inner(...$args);
                // A stream runs after this call returns, so its limit stays for the rest of the request.
                if (!($result instanceof Traversable)) {
                    if ($before === null) {
                        unset(PluginApiRoutes::$routeHosts[$plugin]);
                    } else {
                        PluginApiRoutes::$routeHosts[$plugin] = $before;
                    }
                }
                return $result;
            };
        }
        Plugins::addRoute(
            $this->pluginId,
            strtoupper($method),
            self::normalizeRoutePath($path),
            $handler,
            !empty($opts['admin']),
            !empty($opts['stream']),
            !empty($opts['signed'])
        );
    }

    /**
     * API 9. A route result that sends bytes as a file download.
     */
    public function download(string $bytes, string $filename, string $contentType = 'application/octet-stream'): PluginDownload
    {
        $this->requireCapability('routes');
        $this->requireApi(9, 'download');
        return PluginDownload::bytes($bytes, $filename, $contentType);
    }

    /**
     * API 9. A route result that streams a file as a download: a file in the plugin folder, one made with tempFile() or one returned by mediaFile().
     */
    public function downloadFile(string $path, string $filename, string $contentType = 'application/octet-stream'): PluginDownload
    {
        $this->requireCapability('routes');
        $this->requireApi(9, 'downloadFile');
        return PluginDownload::file($path, $this->directory, $filename, $contentType);
    }

    /**
     * API 9. A new temp file the plugin may fill and hand to downloadFile(); it is deleted once sent.
     */
    public function tempFile(): string
    {
        $this->requireCapability('routes');
        $this->requireApi(9, 'tempFile');
        return PluginDownload::tempFile($this->pluginId);
    }

    public function signedUrl(string $path, int $ttl = SignedLinks::DEFAULT_TTL, string $label = ''): string
    {
        $this->requireCapability('routes');
        $path = self::normalizeRoutePath($path);
        $registered = false;
        foreach (Plugins::routesOf($this->pluginId) as $route) {
            if ($route['path'] === $path && !empty($route['signed'])) {
                $registered = true;
            }
        }
        if (!$registered) {
            throw new PluginException('No signed GET route "' . $path . '". Register it with route("GET", path, handler, ["signed" => true]).');
        }
        $sig = SignedLinks::create($this->pluginId, $path, $ttl, $label);
        return Config::sneezeOrigin() . Config::routeUrl('api/plugin/' . $this->pluginId . ($path === '' ? '' : '/' . $path)) . '?sig=' . $sig;
    }

    /** @return list<array<string, mixed>> */
    public function signedUrls(?string $path = null): array
    {
        $this->requireCapability('routes');
        return SignedLinks::list($this->pluginId, $path === null ? null : self::normalizeRoutePath($path));
    }

    public function revokeSignedUrl(int $id): bool
    {
        $this->requireCapability('routes');
        return SignedLinks::revoke($this->pluginId, $id);
    }

    public function revokeSignedUrls(string $path): int
    {
        $this->requireCapability('routes');
        return SignedLinks::revokePath($this->pluginId, self::normalizeRoutePath($path));
    }

    private static function normalizeRoutePath(string $path): string
    {
        $path = str_replace('\\', '/', trim($path));
        $path = trim($path, '/');
        if ($path === '') {
            return '';
        }
        if (str_contains($path, "\0") || preg_match('#(^|/)\.\.(/|$)#', $path) || str_contains($path, '//')) {
            throw new PluginException('Route path is invalid');
        }
        if (!preg_match('#^[a-zA-Z0-9._/-]+$#', $path)) {
            throw new PluginException('Route path is invalid');
        }
        return $path;
    }
}
