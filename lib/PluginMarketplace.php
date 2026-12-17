<?php

declare(strict_types=1);

/**
 * Plugin marketplace: a registry file hosted on GitHub lists plugins, each
 * pointing at its own GitHub repository. Install and update download that
 * repository's newest stable release and hand the zip to Plugins.
 *
 * Registry (registry.json at the root of the marketplace repo):
 *   {"plugins": [{"id": "seo", "name": "SEO", "description": "...", "repo": "owner/name",
 *                 "homepage": "https://example.com/seo", "logo": "assets/logo.png"}]}
 *
 * description is plain text (never HTML). homepage must be an https URL. logo is a
 * path inside the plugin's own repo (png, jpg, webp or gif, at most 256 KB): Sneeze
 * downloads and validates it server-side and serves it from its own origin.
 *
 * Nothing runs on its own. The admin browses, installs and updates from Plugins.
 */
class PluginMarketplace
{
    public const DEFAULT_REPO = 'Gaspware-dev/sneeze-plugins';
    public const REGISTRY_FILE = 'registry.json';

    private const MAX_ENTRIES = 200;
    private const LOGO_MAX_BYTES = 262144;
    private const SHOT_MAX_BYTES = 1048576;
    private const LOGO_TTL = 86400;

    public static function repo(): string
    {
        $repo = (string) Config::get(ConfigKeys::MARKETPLACE_REPO, self::DEFAULT_REPO);
        return GitHubUpdater::validRepo($repo) ? $repo : self::DEFAULT_REPO;
    }

    /**
     * Registry entries, validated.
     *
     * @return list<array{id: string, name: string, description: string, repo: string, homepage: string, logo: string, author: string, license: string, tags: list<string>, featured: bool, verified: bool, min_sneeze: string, min_api: int, screenshots: list<string>, versions: array<string, string>}>
     */
    public static function registry(): array
    {
        $url = 'https://raw.githubusercontent.com/' . self::repo() . '/HEAD/' . self::REGISTRY_FILE;
        $body = trim(GitHubUpdater::fetch($url, null));
        if ($body === '' || $body === '{}' || $body === '[]') {
            return [];
        }
        $data = json_decode($body, true);
        $rows = is_array($data) && is_array($data['plugins'] ?? null) ? $data['plugins'] : null;
        if ($rows === null) {
            throw new RuntimeException('The marketplace registry is not valid JSON');
        }
        $out = [];
        $seen = [];
        foreach ($rows as $row) {
            if (!is_array($row)) {
                continue;
            }
            $id = (string) ($row['id'] ?? '');
            $repo = (string) ($row['repo'] ?? '');
            if (preg_match('/^[a-z][a-z0-9-]{0,40}$/', $id) !== 1
                || !GitHubUpdater::validRepo($repo)
                || isset($seen[$id])) {
                continue;
            }
            $seen[$id] = true;
            $out[] = [
                'id' => $id,
                'name' => mb_substr((string) ($row['name'] ?? '') ?: $id, 0, 80),
                'description' => mb_substr((string) ($row['description'] ?? ''), 0, 300),
                'repo' => $repo,
                'homepage' => self::cleanHomepage((string) ($row['homepage'] ?? '')),
                'logo' => self::cleanLogoPath((string) ($row['logo'] ?? '')),
                'author' => self::plain($row['author'] ?? '', 80),
                'license' => self::plain($row['license'] ?? '', 40),
                'tags' => self::cleanTags($row['tags'] ?? []),
                'featured' => ($row['featured'] ?? false) === true,
                'verified' => ($row['verified'] ?? false) === true,
                'min_sneeze' => preg_match('/^\d+\.\d+\.\d+(-[A-Za-z0-9.]+)?$/', (string) ($row['min_sneeze'] ?? '')) === 1 ? (string) $row['min_sneeze'] : '',
                'min_api' => max(0, min(1000, (int) ($row['min_api'] ?? 0))),
                'screenshots' => self::cleanScreenshots($row['screenshots'] ?? []),
            ];
            // Pins: the SHA-256 of each release zip the registry vouches for, by version.
            $pins = [];
            foreach ((array) ($row['versions'] ?? []) as $version => $hash) {
                $hash = strtolower((string) $hash);
                if (is_string($version) && GitHubUpdater::validTag($version) && preg_match('/^[a-f0-9]{64}$/', $hash) === 1) {
                    $pins[GitHubUpdater::versionFromTag($version)] = $hash;
                }
            }
            $legacy = strtolower((string) ($row['sha256'] ?? ''));
            $legacyVersion = GitHubUpdater::versionFromTag((string) ($row['version'] ?? ''));
            if ($legacyVersion !== '' && preg_match('/^[a-f0-9]{64}$/', $legacy) === 1) {
                $pins[$legacyVersion] = $legacy;
            }
            $out[array_key_last($out)]['versions'] = $pins;
            if (count($out) >= self::MAX_ENTRIES) {
                break;
            }
        }
        return $out;
    }

    /**
     * Registry entries with install state and the newest stable release.
     * A repo that cannot be queried keeps its entry with an error.
     *
     * @return array{repo: string, plugins: list<array<string, mixed>>}
     */
    public static function listing(): array
    {
        $installed = [];
        foreach (Plugins::listPayload(false)['plugins'] as $plugin) {
            $installed[(string) $plugin['id']] = $plugin;
        }
        $plugins = [];
        foreach (self::registry() as $entry) {
            $local = $installed[$entry['id']] ?? null;
            $latest = null;
            $error = null;
            try {
                $latest = self::latest($entry['repo']);
            } catch (RuntimeException $e) {
                $error = $e->getMessage();
            }
            $hasLogo = $entry['logo'] !== '' && self::warmImage($entry, 'logo', $entry['logo'], self::LOGO_MAX_BYTES);
            $shots = [];
            foreach ($entry['screenshots'] as $n => $shot) {
                if (self::warmImage($entry, 's' . $n, $shot, self::SHOT_MAX_BYTES)) {
                    $shots[] = 'api/plugins/marketplace/logo?id=' . rawurlencode($entry['id']) . '&n=' . ($n + 1);
                }
            }
            $incompatible = self::incompatibility($entry);
            $notes = '';
            if ($latest !== null) {
                $notes = mb_substr(trim((string) ($latest['body'] ?? '')), 0, 1500);
            }
            $isUser = $local !== null && ($local['origin'] ?? '') === 'user';
            unset($entry['logo'], $entry['screenshots']);
            $plugins[] = $entry + [
                'screenshot_urls' => $shots,
                'incompatible' => $incompatible,
                'release_notes' => $notes,
                'logo_url' => $hasLogo ? 'api/plugins/marketplace/logo?id=' . rawurlencode($entry['id']) : null,
                'installed' => $local !== null,
                'installed_version' => $local !== null ? (string) ($local['version'] ?? '') : null,
                'bundled' => $local !== null && ($local['origin'] ?? '') === 'bundled',
                'latest_version' => $latest['version'] ?? null,
                'latest_tag' => $latest['tag'] ?? null,
                'update_available' => $isUser && $latest !== null
                    && Version::compare($latest['version'], (string) ($local['version'] ?? '0')) > 0,
                'error' => $error,
            ];
        }
        // Featured first; otherwise registry order (usort is stable).
        usort($plugins, static fn (array $a, array $b): int => (int) $b['featured'] <=> (int) $a['featured']);
        return ['repo' => self::repo(), 'plugins' => $plugins];
    }

    /**
     * Install or update one registry plugin from its newest stable release.
     *
     * @return array<string, mixed> The plugin payload
     */
    public static function install(string $id): array
    {
        $entry = null;
        foreach (self::registry() as $candidate) {
            if ($candidate['id'] === $id) {
                $entry = $candidate;
                break;
            }
        }
        if ($entry === null) {
            throw new PluginException('That plugin is not in the marketplace');
        }
        foreach (Plugins::listPayload(false)['plugins'] as $plugin) {
            if ($plugin['id'] === $id && ($plugin['origin'] ?? '') === 'bundled') {
                throw new PluginException('A bundled plugin with this id is already part of Sneeze');
            }
        }
        $why = self::incompatibility($entry);
        if ($why !== null) {
            throw new PluginException($why);
        }
        $latest = self::latest($entry['repo']);
        if ($latest === null) {
            throw new PluginException('This plugin has no published release yet');
        }
        $pin = $entry['versions'][$latest['version']] ?? null;
        if ($pin === null) {
            throw new PluginException("The marketplace registry does not vouch for {$id} {$latest['version']} (no checksum listed). Nothing was installed.");
        }

        $dataDir = Config::dataDir();
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0750, true);
        }
        $zipPath = $dataDir . '/plugin-download-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            try {
                GitHubUpdater::fetch(
                    GitHubUpdater::API . '/repos/' . $entry['repo'] . '/zipball/' . rawurlencode($latest['tag']),
                    $zipPath
                );
            } catch (RuntimeException $e) {
                throw new PluginException($e->getMessage());
            }
            $size = is_file($zipPath) ? (int) filesize($zipPath) : 0;
            if (!hash_equals($pin, (string) hash_file('sha256', $zipPath))) {
                throw new PluginException('The download does not match the checksum in the marketplace registry. Nothing was installed.');
            }
            return Plugins::installZipFile($zipPath, $size, $id);
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
    }

    /** An https URL with a host, or ''. Shown as a link only, never fetched. */
    public static function cleanHomepage(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        if (strlen($url) > 300 || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https'
            || ($parts['host'] ?? '') === '' || isset($parts['user']) || isset($parts['pass'])
            || preg_match('/[\x00-\x20<>"\'\\\\]/', $url) === 1) {
            return '';
        }
        return $url;
    }

    /** A relative path to a raster image inside the plugin repo, or ''. */
    public static function cleanLogoPath(string $path): string
    {
        $path = trim($path);
        if (preg_match('#^[A-Za-z0-9_][A-Za-z0-9._/-]{0,99}\.(png|jpe?g|webp|gif)$#i', $path) !== 1
            || str_contains($path, '..') || str_contains($path, '//')) {
            return '';
        }
        return $path;
    }

    public static function logoCachePath(string $id, int $n = 0): ?string
    {
        return self::imageCachePath($id, $n > 0 ? 's' . ($n - 1) : 'logo');
    }

    private static function imageCachePath(string $id, string $slot): ?string
    {
        if (preg_match('/^[a-z][a-z0-9-]{0,40}$/', $id) !== 1 || preg_match('/^(logo|s[0-3])$/', $slot) !== 1) {
            return null;
        }
        return Config::dataDir() . '/marketplace-logos/' . $id . ($slot === 'logo' ? '' : '-' . $slot) . '.img';
    }

    /** Mime type of a cached logo from its magic bytes, or null. */
    public static function logoMime(string $path): ?string
    {
        $head = (string) @file_get_contents($path, false, null, 0, 12);
        return match (true) {
            str_starts_with($head, "\x89PNG\r\n\x1a\n") => 'image/png',
            str_starts_with($head, "\xFF\xD8\xFF") => 'image/jpeg',
            str_starts_with($head, 'GIF87a'), str_starts_with($head, 'GIF89a') => 'image/gif',
            str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WEBP' => 'image/webp',
            default => null,
        };
    }

    /** Plain text: tags stripped, control characters removed, cut to $max characters. */
    private static function plain(mixed $value, int $max): string
    {
        $text = preg_replace('/[\x00-\x1F\x7F<>]/u', '', (string) (is_scalar($value) ? $value : ''));
        return mb_substr(trim((string) $text), 0, $max);
    }

    /** @return list<string> */
    private static function cleanTags(mixed $tags): array
    {
        $out = [];
        foreach (is_array($tags) ? $tags : [] as $tag) {
            $tag = strtolower(trim((string) (is_scalar($tag) ? $tag : '')));
            if (preg_match('/^[a-z0-9][a-z0-9 -]{0,23}$/', $tag) === 1 && !in_array($tag, $out, true)) {
                $out[] = $tag;
            }
            if (count($out) >= 5) {
                break;
            }
        }
        return $out;
    }

    /** @return list<string> */
    private static function cleanScreenshots(mixed $paths): array
    {
        $out = [];
        foreach (is_array($paths) ? $paths : [] as $path) {
            $clean = self::cleanLogoPath((string) (is_scalar($path) ? $path : ''));
            if ($clean !== '') {
                $out[] = $clean;
            }
            if (count($out) >= 4) {
                break;
            }
        }
        return $out;
    }

    /** Why the entry cannot run on this Sneeze, or null. */
    private static function incompatibility(array $entry): ?string
    {
        if ($entry['min_sneeze'] !== '' && Version::compare(Version::current(), $entry['min_sneeze']) < 0) {
            return 'Needs Sneeze ' . $entry['min_sneeze'] . ' or newer (this is ' . Version::current() . ')';
        }
        if ($entry['min_api'] > PluginApi::VERSION) {
            return 'Needs Plugin API ' . $entry['min_api'] . ' (this Sneeze has ' . PluginApi::VERSION . ')';
        }
        return null;
    }

    /**
     * Make sure a fresh, validated copy of a repo image (logo or screenshot) is
     * cached. A failure only means the image is not shown.
     *
     * @param array{id: string, repo: string} $entry
     */
    private static function warmImage(array $entry, string $slot, string $path, int $maxBytes): bool
    {
        $cache = self::imageCachePath($entry['id'], $slot);
        if ($cache === null) {
            return false;
        }
        if (is_file($cache) && time() - (int) filemtime($cache) < self::LOGO_TTL) {
            return true;
        }
        $dir = dirname($cache);
        if (!is_dir($dir) && !@mkdir($dir, 0750, true) && !is_dir($dir)) {
            return false;
        }
        $tmp = $cache . '.' . bin2hex(random_bytes(6)) . '.tmp';
        try {
            GitHubUpdater::fetch(
                'https://raw.githubusercontent.com/' . $entry['repo'] . '/HEAD/' . $path,
                $tmp
            );
            $size = is_file($tmp) ? (int) filesize($tmp) : 0;
            if ($size < 1 || $size > $maxBytes || self::logoMime($tmp) === null) {
                @unlink($tmp);
                return is_file($cache);
            }
            return rename($tmp, $cache);
        } catch (RuntimeException) {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
            return is_file($cache);
        }
    }

    /**
     * @return null|array{tag: string, version: string, body: string}
     */
    private static function latest(string $repo): ?array
    {
        $best = null;
        foreach (GitHubUpdater::releases($repo) as $release) {
            if ($best === null || Version::compare($release['version'], $best['version']) > 0) {
                $best = ['tag' => $release['tag'], 'version' => $release['version'], 'body' => (string) ($release['body'] ?? '')];
            }
        }
        return $best;
    }
}
