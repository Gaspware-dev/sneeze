<?php

declare(strict_types=1);

/**
 * The one place deploy targets talk to the network, over curl: HTTP(S) for S3 and Netlify,
 * FTP(S) and SFTP for the file-server targets. Tests replace $handler with a fake.
 */
final class DeployHttp
{
    /** @var (callable(array<string, mixed>): array{status: int, headers: array<string, string>, body: string, error: string, errno: int})|null */
    public static $handler = null;

    /**
     * @param array{
     *   url: string,
     *   method?: string,
     *   headers?: list<string>,
     *   body?: string,
     *   file?: string,
     *   quote?: list<string>,
     *   nobody?: bool,
     *   userpwd?: string,
     *   curl?: array<string, mixed>,
     *   timeout?: int
     * } $req file is sent as the body (HTTP PUT) or uploaded (FTP/SFTP). curl maps CURLOPT_* constant names to values.
     * @return array{status: int, headers: array<string, string>, body: string, error: string, errno: int}
     */
    public static function request(array $req): array
    {
        if (self::$handler !== null) {
            return (self::$handler)($req);
        }
        if (!function_exists('curl_init')) {
            throw new DeployException('The PHP curl extension is needed to deploy');
        }
        $ch = curl_init($req['url']);
        $headers = [];
        $opts = [
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 20,
            CURLOPT_TIMEOUT => (int) ($req['timeout'] ?? 300),
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_HEADERFUNCTION => static function ($c, string $line) use (&$headers): int {
                if (str_contains($line, ':')) {
                    [$k, $v] = explode(':', $line, 2);
                    $headers[strtolower(trim($k))] = trim($v);
                }
                return strlen($line);
            },
        ];
        $method = strtoupper((string) ($req['method'] ?? 'GET'));
        $isHttp = (bool) preg_match('#^https?://#i', $req['url']);
        $handle = null;
        if (isset($req['file'])) {
            $handle = fopen($req['file'], 'rb');
            if ($handle === false) {
                throw new DeployException('Could not read ' . basename($req['file']));
            }
            $opts[CURLOPT_UPLOAD] = true;
            $opts[CURLOPT_INFILE] = $handle;
            $opts[CURLOPT_INFILESIZE] = (int) filesize($req['file']);
            if ($isHttp) {
                $opts[CURLOPT_CUSTOMREQUEST] = $method === 'GET' ? 'PUT' : $method;
            }
        } elseif ($method !== 'GET') {
            $opts[CURLOPT_CUSTOMREQUEST] = $method;
            if (isset($req['body'])) {
                $opts[CURLOPT_POSTFIELDS] = $req['body'];
            }
        }
        if (!empty($req['nobody'])) {
            $opts[CURLOPT_NOBODY] = true;
        }
        if (!empty($req['quote'])) {
            $opts[CURLOPT_QUOTE] = $req['quote'];
        }
        if (isset($req['userpwd'])) {
            $opts[CURLOPT_USERPWD] = $req['userpwd'];
        }
        if (!empty($req['headers'])) {
            $opts[CURLOPT_HTTPHEADER] = $req['headers'];
        }
        foreach ($req['curl'] ?? [] as $name => $value) {
            if (defined($name)) {
                $opts[constant($name)] = $value;
            }
        }
        curl_setopt_array($ch, $opts);
        $body = curl_exec($ch);
        $out = [
            'status' => (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE),
            'headers' => $headers,
            'body' => is_string($body) ? $body : '',
            'error' => curl_error($ch),
            'errno' => curl_errno($ch),
        ];
        curl_close($ch);
        if (is_resource($handle)) {
            fclose($handle);
        }
        return $out;
    }
}
