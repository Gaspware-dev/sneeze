<?php

declare(strict_types=1);

/**
 * A GitHub repository, through the REST API (no git program needed, so it works on shared hosting).
 * A run makes one commit on the chosen branch with every changed file and every removed file, so the
 * history reads like a list of publishes and a host that builds from the repository (GitHub Pages,
 * Netlify, Cloudflare Pages, Vercel) picks it up. A missing branch is created from the default branch.
 */
final class GitHubDeployTarget implements DeployTarget
{
    private const CHUNK = 400;
    private const MAX_FILE = 50 * 1024 * 1024;

    /** @var array<string, mixed> */
    private array $c;

    public static function describe(): array
    {
        return [
            'type' => 'github',
            'label' => 'GitHub repository',
            'summary' => 'Commits the published files to a branch of a GitHub repository. One commit per deploy, with changed files added and removed files deleted. Works with GitHub Pages and any host that builds from a repository.',
            'incremental' => true,
            'fields' => [
                ['key' => 'repo', 'label' => 'Repository', 'type' => 'text', 'required' => true, 'help' => 'owner/name, for example acme/website'],
                ['key' => 'branch', 'label' => 'Branch', 'type' => 'text', 'required' => true, 'default' => 'main', 'help' => 'For GitHub Pages often "gh-pages". Created from the default branch if it does not exist.'],
                ['key' => 'token', 'label' => 'Access token', 'type' => 'secret', 'required' => true, 'help' => 'A fine-grained personal access token for this repository with Contents: read and write.'],
                ['key' => 'folder', 'label' => 'Folder in the repository', 'type' => 'text', 'help' => 'Optional, for example "docs". Files go under it.'],
                ['key' => 'message', 'label' => 'Commit message', 'type' => 'text', 'default' => 'Publish from Sneeze'],
                ['key' => 'api_url', 'label' => 'API address', 'type' => 'text', 'help' => 'Only for GitHub Enterprise, for example https://github.example.com/api/v3. Leave empty for github.com.'],
            ],
        ];
    }

    public function __construct(array $config)
    {
        $this->c = $config;
    }

    public function test(): string
    {
        $repo = $this->call('GET', '');
        $this->expect($repo, [200], 'Look up the repository');
        $data = json_decode($repo['body'], true);
        if (is_array($data) && isset($data['permissions']['push']) && $data['permissions']['push'] === false) {
            throw new DeployException('The token can read ' . $this->repo() . ' but cannot push to it. Give it Contents: read and write.');
        }
        $ref = $this->call('GET', '/git/ref/heads/' . $this->branchPath());
        $note = $ref['status'] === 404 ? ' The branch ' . $this->branch() . ' does not exist yet and is created on the first deploy.' : '';
        if ($ref['status'] !== 404) {
            $this->expect($ref, [200], 'Look up the branch');
        }
        return 'Connected to ' . $this->repo() . '.' . $note;
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
        [$parent, $baseTree] = $this->head();
        $prefix = $this->folder();
        $entries = [];
        $sent = [];
        foreach ($plan->upload as $path) {
            $info = $plan->files[$path];
            if ($info['size'] > self::MAX_FILE) {
                $report->failed($path, 'Larger than 50 MB, which GitHub does not take through the API');
                continue;
            }
            $content = file_get_contents($info['file']);
            if ($content === false) {
                $report->failed($path, 'Could not read the file');
                continue;
            }
            try {
                $res = $this->call('POST', '/git/blobs', json_encode(['content' => base64_encode($content), 'encoding' => 'base64']));
                $this->expect($res, [201], 'Upload');
                $sha = (string) (json_decode($res['body'], true)['sha'] ?? '');
                if ($sha === '') {
                    throw new DeployException('GitHub did not return a blob id');
                }
                $entries[] = ['path' => $prefix . $path, 'mode' => '100644', 'type' => 'blob', 'sha' => $sha];
                $sent[$path] = $info['size'];
            } catch (DeployException $e) {
                if (str_contains($e->getMessage(), 'HTTP 401') || str_contains($e->getMessage(), 'HTTP 403')) {
                    throw $e;
                }
                $report->failed($path, $e->getMessage());
            }
        }
        foreach ($plan->delete as $path) {
            $entries[] = ['path' => $prefix . $path, 'mode' => '100644', 'type' => 'blob', 'sha' => null];
        }
        if ($entries === []) {
            $report->note('Nothing to commit.');
            return;
        }

        $tree = $baseTree;
        foreach (array_chunk($entries, self::CHUNK) as $chunk) {
            $res = $this->call('POST', '/git/trees', json_encode(['base_tree' => $tree, 'tree' => $chunk]));
            $this->expect($res, [201], 'Build the file tree');
            $tree = (string) (json_decode($res['body'], true)['sha'] ?? '');
            if ($tree === '') {
                throw new DeployException('GitHub did not return a tree id');
            }
        }
        $message = trim((string) ($this->c['message'] ?? '')) ?: 'Publish from Sneeze';
        $res = $this->call('POST', '/git/commits', json_encode(['message' => $message, 'tree' => $tree, 'parents' => $parent === '' ? [] : [$parent]]));
        $this->expect($res, [201], 'Create the commit');
        $commit = (string) (json_decode($res['body'], true)['sha'] ?? '');
        if ($parent === '') {
            $res = $this->call('POST', '/git/refs', json_encode(['ref' => 'refs/heads/' . $this->branch(), 'sha' => $commit]));
            $this->expect($res, [201], 'Create the branch');
        } else {
            $res = $this->call('PATCH', '/git/refs/heads/' . $this->branchPath(), json_encode(['sha' => $commit, 'force' => false]));
            if ($res['status'] === 422) {
                throw new DeployException('The branch ' . $this->branch() . ' changed while Sneeze was working. Run the deploy again.');
            }
            $this->expect($res, [200], 'Move the branch');
        }
        foreach ($sent as $path => $size) {
            $report->uploaded($path, $size);
        }
        foreach ($plan->delete as $path) {
            $report->deleted($path);
        }
        $report->note('Commit ' . substr($commit, 0, 7) . ' on ' . $this->branch());
    }

    /**
     * The branch's newest commit and its tree. A missing branch starts from the default branch's tree, with
     * no parent here: the commit that creates it still has the default branch's history behind its tree.
     *
     * @return array{0: string, 1: string} commit sha ('' when the branch is new) and tree sha
     */
    private function head(): array
    {
        $ref = $this->call('GET', '/git/ref/heads/' . $this->branchPath());
        if ($ref['status'] === 404) {
            $repo = json_decode($this->call('GET', '')['body'], true);
            $default = is_array($repo) ? (string) ($repo['default_branch'] ?? '') : '';
            if ($default === '') {
                throw new DeployException('The repository has no default branch to start from. Add a first commit on GitHub.');
            }
            $ref = $this->call('GET', '/git/ref/heads/' . rawurlencode($default));
            $this->expect($ref, [200], 'Look up the default branch');
            $commit = (string) (json_decode($ref['body'], true)['object']['sha'] ?? '');
            $res = $this->call('GET', '/git/commits/' . $commit);
            $this->expect($res, [200], 'Read the default branch');
            return ['', (string) (json_decode($res['body'], true)['tree']['sha'] ?? '')];
        }
        $this->expect($ref, [200], 'Look up the branch');
        $commit = (string) (json_decode($ref['body'], true)['object']['sha'] ?? '');
        $res = $this->call('GET', '/git/commits/' . $commit);
        $this->expect($res, [200], 'Read the branch');
        return [$commit, (string) (json_decode($res['body'], true)['tree']['sha'] ?? '')];
    }

    private function repo(): string
    {
        $repo = trim((string) ($this->c['repo'] ?? ''));
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#', $repo) !== 1) {
            throw new DeployException('Repository must look like owner/name');
        }
        return $repo;
    }

    private function branch(): string
    {
        $branch = trim((string) ($this->c['branch'] ?? '')) ?: 'main';
        if (preg_match('#^[A-Za-z0-9._/-]{1,100}$#', $branch) !== 1 || str_contains($branch, '..') || str_starts_with($branch, '/')) {
            throw new DeployException('That is not a usable branch name');
        }
        return $branch;
    }

    private function branchPath(): string
    {
        return implode('/', array_map('rawurlencode', explode('/', $this->branch())));
    }

    private function folder(): string
    {
        $folder = trim(str_replace('\\', '/', (string) ($this->c['folder'] ?? '')), '/');
        if ($folder !== '' && (str_contains($folder, '..') || preg_match('#^[A-Za-z0-9._/ -]+$#', $folder) !== 1)) {
            throw new DeployException('That is not a usable folder name');
        }
        return $folder === '' ? '' : $folder . '/';
    }

    private function api(): string
    {
        $url = rtrim(trim((string) ($this->c['api_url'] ?? '')), '/');
        if ($url === '') {
            return 'https://api.github.com';
        }
        if (preg_match('#^https://[A-Za-z0-9.-]+(:\d+)?(/[A-Za-z0-9._/-]*)?$#', $url) !== 1) {
            throw new DeployException('The API address must be an https:// address');
        }
        return $url;
    }

    /** @return array{status: int, headers: array<string, string>, body: string, error: string, errno: int} */
    private function call(string $method, string $path, ?string $json = null): array
    {
        $token = trim((string) ($this->c['token'] ?? ''));
        if ($token === '') {
            throw new DeployException('Access token is required');
        }
        $headers = ['Authorization: Bearer ' . $token, 'Accept: application/vnd.github+json', 'X-GitHub-Api-Version: 2022-11-28', 'User-Agent: Sneeze'];
        $req = ['url' => $this->api() . '/repos/' . $this->repo() . $path, 'method' => $method, 'headers' => $headers];
        if ($json !== null) {
            $req['headers'][] = 'Content-Type: application/json';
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
