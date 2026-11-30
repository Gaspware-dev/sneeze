<?php

declare(strict_types=1);

/**
 * S3-compatible object storage: AWS S3, Cloudflare R2, Backblaze B2, MinIO, DigitalOcean Spaces.
 * Requests are signed with AWS Signature Version 4. Only files that changed since the last run
 * are uploaded, and files the site no longer publishes are deleted.
 */
final class S3DeployTarget implements DeployTarget
{
    /** @var array<string, mixed> */
    private array $c;

    public static function describe(): array
    {
        return [
            'type' => 's3',
            'label' => 'S3-compatible storage',
            'summary' => 'Amazon S3, Cloudflare R2, Backblaze B2, MinIO, DigitalOcean Spaces. Uploads changed files and deletes removed ones.',
            'incremental' => true,
            'fields' => [
                ['key' => 'bucket', 'label' => 'Bucket', 'type' => 'text', 'required' => true],
                ['key' => 'region', 'label' => 'Region', 'type' => 'text', 'required' => true, 'default' => 'us-east-1', 'help' => 'Use "auto" for Cloudflare R2.'],
                ['key' => 'endpoint', 'label' => 'Endpoint', 'type' => 'text', 'help' => 'Leave empty for Amazon S3. Otherwise the provider URL, for example https://ACCOUNT.r2.cloudflarestorage.com'],
                ['key' => 'access_key', 'label' => 'Access key ID', 'type' => 'text', 'required' => true],
                ['key' => 'secret_key', 'label' => 'Secret access key', 'type' => 'secret', 'required' => true],
                ['key' => 'prefix', 'label' => 'Folder in the bucket', 'type' => 'text', 'help' => 'Optional, for example "www". Files go under it.'],
                ['key' => 'path_style', 'label' => 'Use path-style URLs', 'type' => 'checkbox', 'default' => true, 'help' => 'On for most S3-compatible providers. Only used with a custom endpoint.'],
                ['key' => 'cache_control', 'label' => 'Cache-Control header', 'type' => 'text', 'help' => 'Optional, for example "public, max-age=300".'],
            ],
        ];
    }

    public function __construct(array $config)
    {
        $this->c = $config;
    }

    public function test(): string
    {
        $res = $this->send('GET', '', ['list-type' => '2', 'max-keys' => '1', 'prefix' => $this->prefix()]);
        $this->expect($res, [200], 'List bucket');
        return 'Connected to bucket ' . $this->c['bucket'] . '.';
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
        foreach ($plan->upload as $path) {
            $info = $plan->files[$path];
            $headers = ['Content-Type: ' . DeployMime::forPath($path)];
            $cache = trim((string) ($this->c['cache_control'] ?? ''));
            if ($cache !== '') {
                $headers[] = 'Cache-Control: ' . $cache;
            }
            try {
                $res = $this->send('PUT', $this->prefix() . $path, [], $info['file'], $headers, hash_file('sha256', $info['file']));
                $this->expect($res, [200, 201, 204], 'Upload');
                $report->uploaded($path, $info['size']);
            } catch (DeployException $e) {
                if ($this->isAuthFailure($e)) {
                    throw $e;
                }
                $report->failed($path, $e->getMessage());
            }
        }
        foreach ($plan->delete as $path) {
            try {
                $res = $this->send('DELETE', $this->prefix() . $path);
                $this->expect($res, [200, 204, 404], 'Delete');
                $report->deleted($path);
            } catch (DeployException $e) {
                if ($this->isAuthFailure($e)) {
                    throw $e;
                }
                $report->failed($path, $e->getMessage());
            }
        }
    }

    /**
     * AWS Signature Version 4 "Authorization" header value and the headers it covers.
     *
     * @param array<string, string> $headers lowercase header name => value, all of which are signed
     * @return array{authorization: string, signature: string, canonical_request: string}
     */
    public static function sign(
        string $method,
        string $canonicalUri,
        string $canonicalQuery,
        array $headers,
        string $payloadHash,
        string $accessKey,
        string $secretKey,
        string $region,
        string $amzDate
    ): array {
        ksort($headers);
        $canonicalHeaders = '';
        foreach ($headers as $name => $value) {
            $canonicalHeaders .= $name . ':' . trim((string) preg_replace('/\s+/', ' ', $value)) . "\n";
        }
        $signedHeaders = implode(';', array_keys($headers));
        $canonicalRequest = implode("\n", [$method, $canonicalUri, $canonicalQuery, $canonicalHeaders, $signedHeaders, $payloadHash]);
        $day = substr($amzDate, 0, 8);
        $scope = $day . '/' . $region . '/s3/aws4_request';
        $toSign = implode("\n", ['AWS4-HMAC-SHA256', $amzDate, $scope, hash('sha256', $canonicalRequest)]);
        $key = hash_hmac('sha256', 'aws4_request', hash_hmac('sha256', 's3', hash_hmac('sha256', $region, hash_hmac('sha256', $day, 'AWS4' . $secretKey, true), true), true), true);
        $signature = hash_hmac('sha256', $toSign, $key);
        return [
            'authorization' => 'AWS4-HMAC-SHA256 Credential=' . $accessKey . '/' . $scope . ', SignedHeaders=' . $signedHeaders . ', Signature=' . $signature,
            'signature' => $signature,
            'canonical_request' => $canonicalRequest,
        ];
    }

    private function prefix(): string
    {
        $prefix = trim(str_replace('\\', '/', (string) ($this->c['prefix'] ?? '')), '/');
        return $prefix === '' ? '' : $prefix . '/';
    }

    /**
     * @param array<string, string> $query
     * @param list<string> $extraHeaders
     * @return array{status: int, headers: array<string, string>, body: string, error: string, errno: int}
     */
    private function send(string $method, string $key, array $query = [], ?string $file = null, array $extraHeaders = [], ?string $payloadHash = null): array
    {
        $bucket = (string) ($this->c['bucket'] ?? '');
        $region = (string) ($this->c['region'] ?? 'us-east-1');
        $endpoint = trim((string) ($this->c['endpoint'] ?? ''));
        if ($bucket === '') {
            throw new DeployException('Bucket is required');
        }
        if ($endpoint === '') {
            $virtual = !str_contains($bucket, '.');
            $host = $virtual ? $bucket . '.s3.' . $region . '.amazonaws.com' : 's3.' . $region . '.amazonaws.com';
            $scheme = 'https';
            $base = $virtual ? '' : '/' . $bucket;
        } else {
            if (!preg_match('#^(https?)://([^/]+)(/.*)?$#i', $endpoint, $m)) {
                throw new DeployException('Endpoint must start with https://');
            }
            $scheme = strtolower($m[1]);
            $pathStyle = !empty($this->c['path_style']);
            $host = $pathStyle ? $m[2] : $bucket . '.' . $m[2];
            $base = rtrim($m[3] ?? '', '/') . ($pathStyle ? '/' . $bucket : '');
        }
        $uri = $base . '/' . ($key === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $key))));
        ksort($query);
        $pairs = [];
        foreach ($query as $k => $v) {
            $pairs[] = rawurlencode((string) $k) . '=' . rawurlencode((string) $v);
        }
        $queryString = implode('&', $pairs);
        $hash = $payloadHash ?? hash('sha256', '');
        $date = gmdate('Ymd\THis\Z');
        $signed = ['host' => $host, 'x-amz-content-sha256' => $hash, 'x-amz-date' => $date];
        $sig = self::sign($method, $uri, $queryString, $signed, $hash, (string) ($this->c['access_key'] ?? ''), (string) ($this->c['secret_key'] ?? ''), $region, $date);
        $headers = array_merge([
            'x-amz-content-sha256: ' . $hash,
            'x-amz-date: ' . $date,
            'Authorization: ' . $sig['authorization'],
        ], $extraHeaders);
        $req = [
            'url' => $scheme . '://' . $host . $uri . ($queryString === '' ? '' : '?' . $queryString),
            'method' => $method,
            'headers' => $headers,
        ];
        if ($file !== null) {
            $req['file'] = $file;
        }
        return DeployHttp::request($req);
    }

    /**
     * @param array{status: int, headers: array<string, string>, body: string, error: string, errno: int} $res
     * @param list<int> $ok
     */
    private function expect(array $res, array $ok, string $what): void
    {
        if ($res['errno'] !== 0) {
            throw new DeployException($what . ' failed: ' . $res['error']);
        }
        if (in_array($res['status'], $ok, true)) {
            return;
        }
        $message = '';
        if (preg_match('#<Message>(.*?)</Message>#s', $res['body'], $m)) {
            $message = ': ' . html_entity_decode(trim($m[1]));
        }
        $code = '';
        if (preg_match('#<Code>(.*?)</Code>#s', $res['body'], $m)) {
            $code = ' (' . trim($m[1]) . ')';
        }
        throw new DeployException($what . ' failed, HTTP ' . $res['status'] . $code . $message);
    }

    private function isAuthFailure(DeployException $e): bool
    {
        return (bool) preg_match('/HTTP (401|403)|SignatureDoesNotMatch|InvalidAccessKeyId|NoSuchBucket|failed: (Could not resolve|Failed to connect)/', $e->getMessage());
    }
}
