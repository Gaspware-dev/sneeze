<?php

declare(strict_types=1);

/**
 * Finds Sneeze releases on GitHub and installs one through Updater.
 *
 * Channels:
 * - stable:     newest published release that is not a prerelease
 * - prerelease: newest published release, prereleases included
 * - tag:        one pinned git tag (with or without a GitHub release)
 *
 * Nothing runs on its own. The admin checks and installs from Settings.
 */
class GitHubUpdater
{
    public const DEFAULT_REPO = 'Gaspware-dev/sneeze';
    public const CHANNELS = ['stable', 'prerelease', 'tag'];

    public const API = 'https://api.github.com';
    public const MAX_ZIP_BYTES = 80 * 1024 * 1024;

    /**
     * Test seam. When set, called as fn(string $url, ?string $saveTo): string
     * instead of making a network request. Returns the body, or '' after saving.
     *
     * @var null|callable(string, ?string): string
     */
    public static $fetcher = null;

    /**
     * @return array{channel: string, tag: string, repo: string}
     */
    public static function settings(): array
    {
        $channel = (string) Config::get(ConfigKeys::UPDATE_CHANNEL, 'stable');
        if (!in_array($channel, self::CHANNELS, true)) {
            $channel = 'stable';
        }
        $repo = (string) Config::get(ConfigKeys::UPDATE_REPO, self::DEFAULT_REPO);
        if (!self::validRepo($repo)) {
            $repo = self::DEFAULT_REPO;
        }
        $tag = (string) Config::get(ConfigKeys::UPDATE_TAG, '');
        return [
            'channel' => $channel,
            'tag' => self::validTag($tag) ? $tag : '',
            'repo' => $repo,
        ];
    }

    public static function validTag(string $tag): bool
    {
        return preg_match('/^[A-Za-z0-9][A-Za-z0-9._-]{0,99}$/', $tag) === 1;
    }

    public static function validRepo(string $repo): bool
    {
        if (preg_match('#^[A-Za-z0-9_.-]+/[A-Za-z0-9_.-]+$#D', $repo) !== 1) {
            return false;
        }
        // "." and ".." would walk the API or raw.githubusercontent.com path out of the repository.
        foreach (explode('/', $repo) as $part) {
            if (trim($part, '.') === '') {
                return false;
            }
        }
        return true;
    }

    /**
     * Query GitHub and report what the chosen channel would install.
     *
     * @return array{
     *   current: string, channel: string, tag: string, repo: string,
     *   target: ?array{tag: string, version: string, name: string, prerelease: bool, published_at: string, url: string, assets?: array<string, string>},
     *   update_available: bool, message: string, tags: list<string>
     * }
     */
    public static function check(string $channel, string $tag = ''): array
    {
        $settings = self::settings();
        $repo = $settings['repo'];
        if (!in_array($channel, self::CHANNELS, true)) {
            throw new RuntimeException('Unknown update channel');
        }
        if ($channel === 'tag' && !self::validTag($tag)) {
            throw new RuntimeException('Enter a tag, for example v2.0.0');
        }

        $releases = self::releases($repo);
        $tags = self::tags($repo);
        $target = self::select($releases, $tags, $channel, $tag);
        $current = Version::current();

        $available = $target !== null && Version::compare($target['version'], $current) > 0;
        if ($target === null) {
            $message = match ($channel) {
                'stable' => 'No stable release is published on GitHub yet.',
                'prerelease' => 'No release is published on GitHub yet.',
                default => "Tag {$tag} was not found on GitHub.",
            };
        } elseif ($available) {
            $message = "Version {$target['tag']} is available.";
        } elseif (Version::compare($target['version'], $current) === 0) {
            $message = "You are on {$target['tag']}, the newest on this channel.";
        } else {
            $message = "{$target['tag']} is older than the installed v{$current}. Downgrades are not supported.";
        }

        return [
            'current' => $current,
            'channel' => $channel,
            'tag' => $tag,
            'repo' => $repo,
            'target' => $target,
            'update_available' => $available,
            'message' => $message,
            'tags' => array_slice(array_values(array_unique(array_merge(
                array_column($releases, 'tag'),
                $tags
            ))), 0, 50),
        ];
    }

    /**
     * Download the chosen channel's target and install it.
     *
     * @return array{version: string, previous_version: string, files_updated: int, tag: string}
     */
    public static function install(string $channel, string $tag = ''): array
    {
        $status = self::check($channel, $tag);
        $target = $status['target'];
        if ($target === null) {
            throw new RuntimeException($status['message']);
        }
        if (!$status['update_available']) {
            throw new RuntimeException($status['message']);
        }

        $dataDir = Config::dataDir();
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0750, true);
        }
        $zipPath = $dataDir . '/github-update-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            // Only a zip signed with the release key is installed: the signature, not the repo, is what is trusted.
            $assets = (array) ($target['assets'] ?? []);
            $zipName = 'sneeze-' . $target['tag'] . '.zip';
            if (!isset($assets[$zipName], $assets[$zipName . '.sig'])) {
                throw new RuntimeException("Release {$target['tag']} is not signed ({$zipName} and {$zipName}.sig are missing). Nothing was installed.");
            }
            $signature = self::fetch($assets[$zipName . '.sig'], null);
            self::fetch($assets[$zipName], $zipPath);
            $size = is_file($zipPath) ? (int) filesize($zipPath) : 0;
            if ($size < 100) {
                throw new RuntimeException('Downloaded update is empty');
            }
            ReleaseSignature::verifyFile($zipPath, $signature);
            $result = Updater::applyZip($zipPath);
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
        $result['tag'] = $target['tag'];
        return $result;
    }

    /**
     * Pick the release or tag a channel points at.
     *
     * @param list<array{tag: string, version: string, name: string, prerelease: bool, published_at: string, url: string, assets?: array<string, string>}> $releases
     * @param list<string> $tags
     * @return null|array{tag: string, version: string, name: string, prerelease: bool, published_at: string, url: string, assets?: array<string, string>}
     */
    public static function select(array $releases, array $tags, string $channel, string $tag = ''): ?array
    {
        if ($channel === 'tag') {
            foreach ($releases as $release) {
                if ($release['tag'] === $tag) {
                    return $release;
                }
            }
            if (in_array($tag, $tags, true)) {
                return [
                    'tag' => $tag,
                    'version' => self::versionFromTag($tag),
                    'name' => $tag,
                    'prerelease' => preg_match('/-(alpha|beta|rc)/i', $tag) === 1,
                    'published_at' => '',
                    'url' => '',
                ];
            }
            return null;
        }

        $best = null;
        foreach ($releases as $release) {
            if ($channel === 'stable' && $release['prerelease']) {
                continue;
            }
            if ($best === null || Version::compare($release['version'], $best['version']) > 0) {
                $best = $release;
            }
        }
        return $best;
    }

    public static function versionFromTag(string $tag): string
    {
        return ltrim(trim($tag), 'vV');
    }

    /**
     * @return list<array{tag: string, version: string, name: string, prerelease: bool, published_at: string, url: string, body?: string, assets?: array<string, string>}>
     */
    public static function releases(string $repo): array
    {
        $data = self::fetchJson(self::API . '/repos/' . $repo . '/releases?per_page=50');
        $out = [];
        foreach ($data as $row) {
            if (!is_array($row) || !empty($row['draft'])) {
                continue;
            }
            $tag = (string) ($row['tag_name'] ?? '');
            if (!self::validTag($tag)) {
                continue;
            }
            $out[] = [
                'tag' => $tag,
                'version' => self::versionFromTag($tag),
                'name' => (string) ($row['name'] ?? '') ?: $tag,
                'prerelease' => (bool) ($row['prerelease'] ?? false),
                'published_at' => (string) ($row['published_at'] ?? ''),
                'url' => (string) ($row['html_url'] ?? ''),
                'body' => mb_substr((string) ($row['body'] ?? ''), 0, 4000),
                'assets' => self::assetUrls($row['assets'] ?? []),
            ];
        }
        return $out;
    }

    /**
     * Release assets by file name, https download URLs only.
     *
     * @return array<string, string>
     */
    private static function assetUrls(mixed $assets): array
    {
        $out = [];
        foreach (is_array($assets) ? $assets : [] as $asset) {
            $name = is_array($asset) ? (string) ($asset['name'] ?? '') : '';
            $url = is_array($asset) ? (string) ($asset['browser_download_url'] ?? '') : '';
            if ($name !== '' && str_starts_with($url, 'https://github.com/')) {
                $out[$name] = $url;
            }
        }
        return $out;
    }

    /**
     * @return list<string>
     */
    private static function tags(string $repo): array
    {
        $data = self::fetchJson(self::API . '/repos/' . $repo . '/tags?per_page=100');
        $out = [];
        foreach ($data as $row) {
            $name = is_array($row) ? (string) ($row['name'] ?? '') : '';
            if (self::validTag($name)) {
                $out[] = $name;
            }
        }
        return $out;
    }

    private static function fetchJson(string $url): array
    {
        $body = self::fetch($url, null);
        $data = json_decode($body, true);
        if (!is_array($data)) {
            throw new RuntimeException('GitHub returned an unexpected response');
        }
        return $data;
    }

    /**
     * GET a URL. With $saveTo, stream the body to that file and return ''.
     */
    public static function fetch(string $url, ?string $saveTo): string
    {
        if (self::$fetcher !== null) {
            return (string) (self::$fetcher)($url, $saveTo);
        }
        if (!function_exists('curl_init')) {
            return self::fetchWithStreams($url, $saveTo);
        }

        $ch = curl_init($url);
        $out = null;
        $size = 0;
        $tooLarge = false;
        $body = '';
        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_REDIR_PROTOCOLS => CURLPROTO_HTTPS,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => $saveTo !== null ? 300 : 20,
            CURLOPT_HTTPHEADER => [
                'User-Agent: Sneeze-Updater',
                'Accept: application/vnd.github+json',
                'X-GitHub-Api-Version: 2022-11-28',
            ],
        ]);
        if ($saveTo !== null) {
            $out = fopen($saveTo, 'wb');
            if ($out === false) {
                throw new RuntimeException('Could not write the downloaded update');
            }
        }
        curl_setopt($ch, CURLOPT_WRITEFUNCTION, static function ($ch, string $chunk) use (&$out, &$size, &$tooLarge, &$body): int {
            $size += strlen($chunk);
            if ($size > self::MAX_ZIP_BYTES) {
                $tooLarge = true;
                return 0;
            }
            if ($out !== null) {
                return (int) fwrite($out, $chunk);
            }
            $body .= $chunk;
            return strlen($chunk);
        });
        $ok = curl_exec($ch);
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $error = curl_error($ch);
        curl_close($ch);
        if ($out !== null) {
            fclose($out);
        }
        if ($tooLarge) {
            throw new RuntimeException('Update is larger than 80 MB');
        }
        if ($ok === false) {
            throw new RuntimeException('Could not reach GitHub: ' . $error);
        }
        self::assertStatus($status, $url, $saveTo === null ? $body : '');
        return $body;
    }

    private static function fetchWithStreams(string $url, ?string $saveTo): string
    {
        if (!filter_var(ini_get('allow_url_fopen'), FILTER_VALIDATE_BOOLEAN)) {
            throw new RuntimeException('Updating from GitHub needs the PHP curl extension or allow_url_fopen');
        }
        $context = stream_context_create([
            'http' => [
                'method' => 'GET',
                'timeout' => $saveTo !== null ? 300 : 20,
                'follow_location' => 1,
                'max_redirects' => 5,
                'ignore_errors' => true,
                'header' => "User-Agent: Sneeze-Updater\r\nAccept: application/vnd.github+json\r\n",
            ],
        ]);
        $in = @fopen($url, 'rb', false, $context);
        if ($in === false) {
            throw new RuntimeException('Could not reach GitHub');
        }
        $status = 0;
        foreach ((array) (stream_get_meta_data($in)['wrapper_data'] ?? []) as $line) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', (string) $line, $m)) {
                $status = (int) $m[1];
            }
        }
        $out = null;
        $body = '';
        $size = 0;
        try {
            if ($saveTo !== null && $status >= 200 && $status < 300) {
                $out = fopen($saveTo, 'wb');
                if ($out === false) {
                    throw new RuntimeException('Could not write the downloaded update');
                }
            }
            while (!feof($in)) {
                $chunk = fread($in, 65536);
                if ($chunk === false) {
                    break;
                }
                $size += strlen($chunk);
                if ($size > self::MAX_ZIP_BYTES) {
                    throw new RuntimeException('Update is larger than 80 MB');
                }
                if ($out !== null) {
                    fwrite($out, $chunk);
                } else {
                    $body .= $chunk;
                }
            }
        } finally {
            fclose($in);
            if ($out !== null) {
                fclose($out);
            }
        }
        self::assertStatus($status, $url, $body);
        return $out !== null ? '' : $body;
    }

    private static function assertStatus(int $status, string $url, string $body): void
    {
        if ($status >= 200 && $status < 300) {
            return;
        }
        if ($status === 404) {
            throw new RuntimeException('Not found on GitHub');
        }
        if ($status === 403 || $status === 429) {
            throw new RuntimeException('GitHub rate limit reached. Try again in an hour.');
        }
        $detail = '';
        $json = json_decode($body, true);
        if (is_array($json) && isset($json['message'])) {
            $detail = ': ' . (string) $json['message'];
        }
        throw new RuntimeException("GitHub request failed ({$status}){$detail}");
    }
}
