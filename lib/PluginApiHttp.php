<?php

declare(strict_types=1);

/**
 * PluginApi facade: Http. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiHttp extends PluginApiPart
{
    /**
     * Call an https API. Only hosts in plugin.json "http_hosts" are allowed; private addresses are refused and
     * redirects are not followed. opts: headers, json or body, timeout (seconds, default 60, max 300), and
     * on_chunk (function (string $chunk): void) to receive a streamed body instead of buffering it.
     *
     * @param array<string, mixed> $opts
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public function http(string $method, string $url, array $opts = []): array
    {
        $this->requireCapability('http');
        return PluginHttp::request($this->httpHosts(), $method, $url, $opts);
    }

    /**
     * Hosts http() may call now: plugin.json http_hosts plus the host names an admin typed into the settings
     * listed in http_hosts_from_settings (a bare host or an https address; anything else is ignored).
     *
     * @return list<string>
     */
    public function httpHosts(): array
    {
        $this->requireCapability('http');
        $hosts = array_values(array_filter((array) ($this->manifest['http_hosts'] ?? []), 'is_string'));
        foreach ((array) ($this->manifest['http_hosts_from_settings'] ?? []) as $key) {
            $value = $this->api->option((string) $key);
            $host = is_string($value) ? self::hostFromSetting($value) : null;
            if ($host !== null) {
                $hosts[] = $host;
            }
        }
        $hosts = array_values(array_unique($hosts));
        // Inside a route with its own http_hosts only those hosts (that the plugin may call anyway) are open.
        if (isset(PluginApiRoutes::$routeHosts[$this->pluginId])) {
            $allowed = PluginApiRoutes::$routeHosts[$this->pluginId];
            $hosts = array_values(array_filter($hosts, static fn (string $h): bool => in_array($h, $allowed, true)));
        }
        return $hosts;
    }

    /** A host name from what an admin typed: "mastodon.social", "https://mastodon.social/@me". Null when it is not a plain public host name. */
    private static function hostFromSetting(string $value): ?string
    {
        $value = strtolower(trim($value));
        if (preg_match('#^https://#', $value) === 1) {
            $value = (string) parse_url($value, PHP_URL_HOST);
        } elseif (str_contains($value, '/') || str_contains($value, ':') || str_contains($value, '@')) {
            return null;
        }
        if (preg_match('/^[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?(\.[a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?)+$/', $value) !== 1) {
            return null;
        }
        // An address such as 10.0.0.1 or 127.1 is not a host name an admin picks for a service.
        if (preg_match('/^[0-9.]+$/', $value) === 1 || preg_match('/\.(local|internal|localhost|lan|home|corp)$/', $value) === 1) {
            return null;
        }
        return $value;
    }
}
