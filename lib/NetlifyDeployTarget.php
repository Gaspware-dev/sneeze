<?php

declare(strict_types=1);

/**
 * Netlify, through its file-digest deploy API: the site's file list goes up as SHA-1 digests,
 * Netlify answers with the files it does not have yet, and only those are uploaded. The deploy
 * replaces the whole site, so removed pages disappear without separate deletes.
 */
final class NetlifyDeployTarget implements DeployTarget
{
    private const API = 'https://api.netlify.com/api/v1';

    /** @var array<string, mixed> */
    private array $c;

    public static function describe(): array
    {
        return [
            'type' => 'netlify',
            'label' => 'Netlify',
            'summary' => 'Publishes the site as a Netlify deploy. Netlify tells Sneeze which files it already has, so only new or changed files are uploaded.',
            'incremental' => true,
            'fields' => [
                ['key' => 'site_id', 'label' => 'Site ID', 'type' => 'text', 'required' => true, 'help' => 'Site configuration → Site details → Project ID, or the site name such as my-site.netlify.app.'],
                ['key' => 'token', 'label' => 'Personal access token', 'type' => 'secret', 'required' => true, 'help' => 'User settings → Applications → Personal access tokens.'],
            ],
        ];
    }

    public function __construct(array $config)
    {
        $this->c = $config;
    }

    public function test(): string
    {
        $res = $this->call('GET', '/sites/' . rawurlencode($this->siteId()));
        $this->expect($res, [200], 'Look up site');
        $site = json_decode($res['body'], true);
        $name = is_array($site) ? (string) ($site['name'] ?? $site['url'] ?? '') : '';
        return 'Connected to Netlify site ' . ($name !== '' ? $name : $this->siteId()) . '.';
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
        $digests = [];
        foreach ($plan->files as $path => $info) {
            $digests['/' . $path] = $info['sha1'];
        }
        $res = $this->call('POST', '/sites/' . rawurlencode($this->siteId()) . '/deploys', json_encode(['files' => $digests], JSON_UNESCAPED_SLASHES));
        $this->expect($res, [200, 201], 'Create deploy');
        $deploy = json_decode($res['body'], true);
        $id = is_array($deploy) ? (string) ($deploy['id'] ?? '') : '';
        if ($id === '') {
            throw new DeployException('Netlify did not return a deploy id');
        }
        $required = array_flip(array_map('strval', (array) ($deploy['required'] ?? [])));
        $sent = [];
        foreach ($plan->files as $path => $info) {
            if (!isset($required[$info['sha1']])) {
                $report->skipped($path);
                continue;
            }
            if (isset($sent[$info['sha1']])) {
                // Netlify stores content by digest, so one upload covers every path with this content.
                $report->uploaded($path, 0);
                continue;
            }
            $segments = implode('/', array_map('rawurlencode', explode('/', $path)));
            $put = DeployHttp::request([
                'url' => self::API . '/deploys/' . rawurlencode($id) . '/files/' . $segments,
                'method' => 'PUT',
                'headers' => $this->headers(['Content-Type: application/octet-stream']),
                'file' => $info['file'],
            ]);
            if ($put['errno'] === 0 && in_array($put['status'], [200, 201, 204], true)) {
                $sent[$info['sha1']] = true;
                $report->uploaded($path, $info['size']);
            } else {
                $report->failed($path, 'Upload failed: ' . ($put['errno'] !== 0 ? $put['error'] : 'HTTP ' . $put['status']));
            }
        }
        $url = is_array($deploy) ? (string) ($deploy['deploy_ssl_url'] ?? $deploy['ssl_url'] ?? '') : '';
        $report->note('Netlify deploy ' . $id . ($url !== '' ? ' at ' . $url : ''));
        foreach ($plan->delete as $path) {
            $report->deleted($path);
        }
        if ($report->failures() !== []) {
            throw new DeployException('Some files did not upload, so the Netlify deploy was left unfinished');
        }
    }

    private function siteId(): string
    {
        $id = trim((string) ($this->c['site_id'] ?? ''));
        if ($id === '') {
            throw new DeployException('Site ID is required');
        }
        return $id;
    }

    /**
     * @param list<string> $extra
     * @return list<string>
     */
    private function headers(array $extra = []): array
    {
        $token = trim((string) ($this->c['token'] ?? ''));
        if ($token === '') {
            throw new DeployException('Access token is required');
        }
        return array_merge(['Authorization: Bearer ' . $token, 'User-Agent: Sneeze'], $extra);
    }

    /** @return array{status: int, headers: array<string, string>, body: string, error: string, errno: int} */
    private function call(string $method, string $path, ?string $json = null): array
    {
        $req = ['url' => self::API . $path, 'method' => $method, 'headers' => $this->headers($json !== null ? ['Content-Type: application/json'] : [])];
        if ($json !== null) {
            $req['body'] = $json;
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
        $data = json_decode($res['body'], true);
        $message = is_array($data) && isset($data['message']) ? ': ' . $data['message'] : '';
        throw new DeployException($what . ' failed, HTTP ' . $res['status'] . $message);
    }
}
