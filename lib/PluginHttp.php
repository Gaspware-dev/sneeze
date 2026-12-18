<?php

declare(strict_types=1);

/**
 * Outbound HTTPS for plugins (PluginApi::http). Only hosts the plugin lists in plugin.json "http_hosts" are
 * reachable, only over https, never to private or local addresses, and redirects are not followed.
 * The resolved address is pinned for the request so a DNS answer cannot change between check and connect.
 * Tests replace $handler with a fake.
 */
final class PluginHttp
{
    /** @var (callable(array<string, mixed>): array{status: int, headers: array<string, string>, body: string})|null */
    public static $handler = null;

    private const MAX_BODY = 20 * 1024 * 1024;

    /**
     * @param list<string> $allowedHosts exact hosts, or "*.example.com" for any subdomain
     * @param array{headers?: array<string, string>, body?: string, json?: mixed, timeout?: int, on_chunk?: callable(string): void} $opts
     * @return array{status: int, headers: array<string, string>, body: string, json: mixed}
     */
    public static function request(array $allowedHosts, string $method, string $url, array $opts = []): array
    {
        $parts = parse_url($url);
        if (!is_array($parts) || strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || empty($parts['host'])) {
            throw new PluginException('Plugin HTTP requests must be https URLs');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new PluginException('Plugin HTTP URLs cannot carry credentials; send an Authorization header');
        }
        $host = strtolower((string) $parts['host']);
        if (!self::hostAllowed($host, $allowedHosts)) {
            throw new PluginException('Host ' . $host . ' is not listed in this plugin\'s http_hosts');
        }
        $method = strtoupper($method);
        if (!in_array($method, ['GET', 'POST', 'PUT', 'PATCH', 'DELETE', 'HEAD'], true)) {
            throw new PluginException('HTTP method is not allowed');
        }
        $headers = [];
        foreach ((array) ($opts['headers'] ?? []) as $name => $value) {
            if (!is_string($name) || !preg_match('/^[A-Za-z0-9-]{1,64}$/', $name) || !is_scalar($value)
                || preg_match('/[\r\n]/', (string) $value)) {
                throw new PluginException('HTTP header is invalid');
            }
            $headers[$name] = (string) $value;
        }
        $body = null;
        if (array_key_exists('json', $opts)) {
            $body = json_encode($opts['json'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
            if ($body === false) {
                throw new PluginException('HTTP json body cannot be encoded');
            }
            if (!isset(array_change_key_case($headers, CASE_LOWER)['content-type'])) {
                $headers['Content-Type'] = 'application/json';
            }
        } elseif (isset($opts['body'])) {
            $body = (string) $opts['body'];
        }
        $timeout = max(1, min(300, (int) ($opts['timeout'] ?? 60)));
        $onChunk = isset($opts['on_chunk']) && is_callable($opts['on_chunk']) ? $opts['on_chunk'] : null;

        $req = [
            'method' => $method,
            'url' => $url,
            'host' => $host,
            'port' => (int) ($parts['port'] ?? 443),
            'headers' => $headers,
            'body' => $body,
            'timeout' => $timeout,
            'on_chunk' => $onChunk,
        ];
        if (self::$handler !== null) {
            $res = (self::$handler)($req);
        } else {
            $req['ip'] = self::publicAddress($host);
            $res = self::curl($req);
        }
        $text = (string) ($res['body'] ?? '');
        $json = null;
        if ($text !== '' && $onChunk === null) {
            $decoded = json_decode($text, true);
            $json = json_last_error() === JSON_ERROR_NONE ? $decoded : null;
        }
        return [
            'status' => (int) ($res['status'] ?? 0),
            'headers' => (array) ($res['headers'] ?? []),
            'body' => $text,
            'json' => $json,
        ];
    }

    /** @var (callable(string, string, int): void)|null fn(url, destPath, maxBytes) for tests */
    public static $downloader = null;

    /**
     * Download a public http or https URL to a file: ports 80 and 443 only, public addresses only (the address is
     * pinned for the request), redirects followed by hand and checked again at every hop, size capped.
     *
     * $headers adds request headers (for example If-None-Match). $info, when given, receives the final
     * status and etag; a 304 answer is then returned as a success with nothing written.
     *
     * @param list<string> $headers
     * @param array<string, mixed>|null $info
     * @throws PluginException
     */
    public static function download(string $url, string $dest, int $maxBytes, int $maxRedirects = 3, array $headers = [], ?array &$info = null): void
    {
        if (self::$downloader !== null) {
            (self::$downloader)($url, $dest, $maxBytes);
            return;
        }
        if (!function_exists('curl_init')) {
            throw new PluginException('The PHP curl extension is needed to fetch files from a URL');
        }
        for ($hop = 0; $hop <= $maxRedirects; $hop++) {
            $parts = parse_url($url);
            $scheme = is_array($parts) ? strtolower((string) ($parts['scheme'] ?? '')) : '';
            if (!is_array($parts) || !in_array($scheme, ['http', 'https'], true) || empty($parts['host'])
                || isset($parts['user']) || isset($parts['pass'])) {
                throw new PluginException('Media URL must be http or https');
            }
            $host = strtolower((string) $parts['host']);
            $port = (int) ($parts['port'] ?? ($scheme === 'https' ? 443 : 80));
            if (!in_array($port, [80, 443], true)) {
                throw new PluginException('Media URL must use port 80 or 443');
            }
            $ip = self::publicAddress(trim($host, '[]'));
            $resolved = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
            $out = fopen($dest, 'wb');
            if ($out === false) {
                throw new PluginException('Could not store media');
            }
            $size = 0;
            $location = '';
            $etag = '';
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_RESOLVE => [$host . ':' . $port . ':' . $resolved],
                CURLOPT_FOLLOWLOCATION => false,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTP | CURLPROTO_HTTPS,
                CURLOPT_CONNECTTIMEOUT => 10,
                CURLOPT_TIMEOUT => 60,
                CURLOPT_USERAGENT => 'Sneeze',
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$location, &$etag): int {
                    if (stripos($line, 'etag:') === 0) {
                        $etag = trim(substr($line, 5));
                    }
                    if (stripos($line, 'location:') === 0) {
                        $location = trim(substr($line, 9));
                    }
                    return strlen($line);
                },
                CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use ($out, &$size, $maxBytes): int {
                    $size += strlen($chunk);
                    if ($size > $maxBytes) {
                        return -1;
                    }
                    return (int) fwrite($out, $chunk);
                },
            ]);
            $ok = curl_exec($ch);
            $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
            curl_close($ch);
            fclose($out);
            if ($size > $maxBytes) {
                throw new PluginException('File too large');
            }
            if ($status >= 300 && $status < 400 && $location !== '') {
                $url = self::absoluteUrl($url, $location);
                continue;
            }
            if ($info !== null) {
                $info = ['status' => $status, 'etag' => $etag];
                if ($status === 304 && $ok !== false) {
                    return;
                }
            }
            if ($ok === false || $status < 200 || $status >= 300) {
                throw new PluginException('Could not fetch media');
            }
            return;
        }
        throw new PluginException('Too many redirects');
    }

    private static function absoluteUrl(string $base, string $location): string
    {
        if (preg_match('#^[a-z][a-z0-9+.-]*://#i', $location) === 1) {
            return $location;
        }
        $p = parse_url($base);
        $origin = ($p['scheme'] ?? 'https') . '://' . ($p['host'] ?? '') . (isset($p['port']) ? ':' . $p['port'] : '');
        if (str_starts_with($location, '//')) {
            return ($p['scheme'] ?? 'https') . ':' . $location;
        }
        if (str_starts_with($location, '/')) {
            return $origin . $location;
        }
        $dir = rtrim(dirname((string) ($p['path'] ?? '/')), '/');
        return $origin . $dir . '/' . $location;
    }

    /** @param list<string> $allowed */
    public static function hostAllowed(string $host, array $allowed): bool
    {
        foreach ($allowed as $pattern) {
            $pattern = strtolower($pattern);
            if (str_starts_with($pattern, '*.')) {
                if (str_ends_with($host, substr($pattern, 1)) && strlen($host) > strlen($pattern) - 1) {
                    return true;
                }
            } elseif ($host === $pattern) {
                return true;
            }
        }
        return false;
    }

    public static function publicAddress(string $host): string
    {
        if (filter_var($host, FILTER_VALIDATE_IP) !== false) {
            $ips = [$host];
        } else {
            $records = @dns_get_record($host, DNS_A | DNS_AAAA) ?: [];
            $ips = [];
            foreach ($records as $record) {
                $ip = $record['ip'] ?? $record['ipv6'] ?? null;
                if (is_string($ip)) {
                    $ips[] = $ip;
                }
            }
            if ($ips === []) {
                $fallback = gethostbyname($host);
                if ($fallback !== $host) {
                    $ips[] = $fallback;
                }
            }
        }
        if ($ips === []) {
            throw new PluginException('Could not resolve ' . $host);
        }
        foreach ($ips as $ip) {
            if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
                throw new PluginException('Plugin HTTP requests cannot reach private or local addresses');
            }
        }
        return $ips[0];
    }

    /**
     * @param array<string, mixed> $req
     * @return array{status: int, headers: array<string, string>, body: string}
     */
    private static function curl(array $req): array
    {
        if (!function_exists('curl_init')) {
            throw new PluginException('The PHP curl extension is needed for plugin HTTP requests');
        }
        $ip = (string) $req['ip'];
        $resolved = str_contains($ip, ':') ? '[' . $ip . ']' : $ip;
        $headerLines = [];
        foreach ($req['headers'] as $name => $value) {
            $headerLines[] = $name . ': ' . $value;
        }
        $responseHeaders = [];
        $collected = '';
        $size = 0;
        $onChunk = $req['on_chunk'];
        $ch = curl_init((string) $req['url']);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $req['method'],
            CURLOPT_HTTPHEADER => $headerLines,
            CURLOPT_RESOLVE => [$req['host'] . ':' . $req['port'] . ':' . $resolved],
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 15,
            CURLOPT_TIMEOUT => (int) $req['timeout'],
            CURLOPT_USERAGENT => 'Sneeze-Plugin',
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$responseHeaders): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $responseHeaders[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
            CURLOPT_WRITEFUNCTION => static function ($c, string $chunk) use (&$collected, &$size, $onChunk): int {
                $size += strlen($chunk);
                if ($size > self::MAX_BODY) {
                    return -1;
                }
                if ($onChunk !== null) {
                    $onChunk($chunk);
                } else {
                    $collected .= $chunk;
                }
                return strlen($chunk);
            },
        ];
        if ($req['method'] === 'HEAD') {
            $opts[CURLOPT_NOBODY] = true;
        }
        if ($req['body'] !== null && $req['method'] !== 'GET') {
            $opts[CURLOPT_POSTFIELDS] = $req['body'];
        }
        curl_setopt_array($ch, $opts);
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($ok === false) {
            throw new PluginException('HTTP request failed: ' . ($error !== '' ? $error : 'unknown error'));
        }
        return ['status' => $status, 'headers' => $responseHeaders, 'body' => $collected];
    }
}
