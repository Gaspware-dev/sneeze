<?php

declare(strict_types=1);

/**
 * Shared upload logic for the file-server targets (FTP, FTPS, SFTP), all driven through curl.
 * remote_path starting with "/" is an absolute path on the server. Anything else is relative to
 * the login folder (FTP) or home folder (SFTP).
 */
abstract class CurlDeployTarget implements DeployTarget
{
    /** @var array<string, mixed> */
    protected array $c;

    private ?string $keyFile = null;

    public function __construct(array $config)
    {
        $this->c = $config;
    }

    public function __destruct()
    {
        if ($this->keyFile !== null) {
            @unlink($this->keyFile);
        }
    }

    /** URL scheme: ftp, ftps or sftp. */
    abstract protected function scheme(): string;

    /** @return array<string, mixed> extra CURLOPT_* values for this protocol */
    abstract protected function curlOptions(): array;

    /** Quote command that deletes one remote file. */
    abstract protected function deleteCommand(string $remoteFile): string;

    public function test(): string
    {
        $res = DeployHttp::request($this->base([
            'url' => $this->url($this->basePath(), true),
            'curl' => ['CURLOPT_DIRLISTONLY' => true] + $this->curlOptions(),
        ]));
        if ($res['errno'] === 78 || ($res['errno'] === 19 && $this->scheme() !== 'sftp')) {
            return 'Connected. The folder ' . $this->shownPath() . ' does not exist yet. It is created on the first deploy.';
        }
        $this->check($res, 'Connect');
        return 'Connected to ' . $this->host() . '. Deploying to ' . $this->shownPath() . '.';
    }

    public function deploy(DeployPlan $plan, DeployReport $report): void
    {
        foreach ($plan->upload as $path) {
            $info = $plan->files[$path];
            $res = DeployHttp::request($this->base([
                'url' => $this->url(trim($this->basePath() . '/' . $path, '/')),
                'file' => $info['file'],
                'curl' => ['CURLOPT_FTP_CREATE_MISSING_DIRS' => 1] + $this->curlOptions(),
            ]));
            try {
                $this->check($res, 'Upload');
                $report->uploaded($path, $info['size']);
            } catch (DeployException $e) {
                if ($this->isFatal($res)) {
                    throw $e;
                }
                $report->failed($path, $e->getMessage());
            }
        }
        foreach ($plan->delete as $path) {
            $res = DeployHttp::request($this->base([
                'url' => $this->url('', true),
                'nobody' => true,
                'quote' => [$this->deleteCommand($this->remoteFile($path))],
                'curl' => $this->curlOptions(),
            ]));
            // A file that is already gone counts as deleted: 550 (FTP) and SFTP "no such file" both end here.
            if ($res['errno'] === 0 || in_array($res['errno'], [21, 78], true)) {
                $report->deleted($path);
                continue;
            }
            if ($this->isFatal($res)) {
                $this->check($res, 'Delete');
            }
            $report->failed($path, 'Delete failed: ' . $res['error']);
        }
    }

    protected function host(): string
    {
        $host = trim((string) ($this->c['host'] ?? ''));
        if ($host === '' || preg_match('#[/\s@]#', $host)) {
            throw new DeployException('Enter the host name only, for example ftp.example.com');
        }
        return $host;
    }

    protected function port(): int
    {
        $port = (int) ($this->c['port'] ?? 0);
        return $port > 0 && $port < 65536 ? $port : $this->defaultPort();
    }

    abstract protected function defaultPort(): int;

    protected function absolute(): bool
    {
        return str_starts_with(str_replace('\\', '/', trim((string) ($this->c['remote_path'] ?? ''))), '/');
    }

    /** Remote folder segments, without leading or trailing slash. */
    protected function basePath(): string
    {
        $parts = [];
        foreach (explode('/', str_replace('\\', '/', (string) ($this->c['remote_path'] ?? ''))) as $part) {
            $part = trim($part);
            if ($part === '' || $part === '.' || $part === '..') {
                continue;
            }
            $parts[] = $part;
        }
        return implode('/', $parts);
    }

    private function shownPath(): string
    {
        return ($this->absolute() ? '/' : '') . $this->basePath() . ($this->basePath() === '' ? '' : '/');
    }

    /** Full remote path of a published file, for quote commands. */
    private function remoteFile(string $path): string
    {
        return ($this->absolute() ? '/' : '') . trim($this->basePath() . '/' . $path, '/');
    }

    /** URL of a file, or with $folder of a folder (trailing slash). An empty path is the server root. */
    private function url(string $path, bool $folder = false): string
    {
        $prefix = $this->scheme() . '://' . $this->host() . ':' . $this->port() . '/';
        if ($this->scheme() === 'sftp') {
            $prefix .= $this->absolute() ? '' : '~/';
        } elseif ($this->absolute()) {
            $prefix .= '/';
        }
        $encoded = $path === '' ? '' : implode('/', array_map('rawurlencode', explode('/', $path)));
        return $prefix . $encoded . ($folder && $encoded !== '' ? '/' : '');
    }

    /**
     * @param array<string, mixed> $req
     * @return array<string, mixed>
     */
    protected function base(array $req): array
    {
        $user = (string) ($this->c['username'] ?? '');
        $pass = (string) ($this->c['password'] ?? '');
        $req['userpwd'] = $user . ':' . $pass;
        $req['timeout'] = 600;
        return $req;
    }

    protected function keyFile(): string
    {
        if ($this->keyFile === null) {
            $dir = Config::dataDir();
            $file = tempnam(is_dir($dir) ? $dir : sys_get_temp_dir(), 'dk');
            if ($file === false) {
                throw new DeployException('Could not prepare the private key');
            }
            chmod($file, 0600);
            file_put_contents($file, rtrim((string) $this->c['private_key']) . "\n");
            $this->keyFile = $file;
        }
        return $this->keyFile;
    }

    /** @param array{status: int, headers: array<string, string>, body: string, error: string, errno: int} $res */
    private function check(array $res, string $what): void
    {
        if ($res['errno'] === 0) {
            return;
        }
        $hint = match ($res['errno']) {
            6 => ' (host name not found)',
            7 => ' (cannot connect, check host and port)',
            67 => ' (login refused, check user name and password)',
            9, 78 => ' (folder or file not found, or no permission)',
            default => '',
        };
        throw new DeployException($what . ' failed: ' . $res['error'] . $hint);
    }

    /** @param array{status: int, headers: array<string, string>, body: string, error: string, errno: int} $res */
    private function isFatal(array $res): bool
    {
        // Resolve, connect, timeout, TLS and login failures affect every file, so stop instead of failing each one.
        return in_array($res['errno'], [6, 7, 28, 35, 51, 58, 60, 67, 90, 91], true);
    }
}
