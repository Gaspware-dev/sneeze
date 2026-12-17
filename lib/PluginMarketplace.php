<?php

declare(strict_types=1);

/**
 * Plugin marketplace: a registry file hosted on GitHub lists plugins, each
 * pointing at its own GitHub repository. Install and update download that
 * repository's newest stable release and hand the zip to Plugins.
 *
 * Registry (registry.json at the root of the marketplace repo):
 *   {"plugins": [{"id": "seo", "name": "SEO", "description": "...", "repo": "owner/name"}]}
 *
 * Nothing runs on its own. The admin browses, installs and updates from Plugins.
 */
class PluginMarketplace
{
    public const DEFAULT_REPO = 'Gaspware-dev/sneeze-plugins';
    public const REGISTRY_FILE = 'registry.json';

    private const MAX_ENTRIES = 200;

    public static function repo(): string
    {
        $repo = (string) Config::get(ConfigKeys::MARKETPLACE_REPO, self::DEFAULT_REPO);
        return GitHubUpdater::validRepo($repo) ? $repo : self::DEFAULT_REPO;
    }

    /**
     * Registry entries, validated.
     *
     * @return list<array{id: string, name: string, description: string, repo: string, versions: array<string, string>}>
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
            $isUser = $local !== null && ($local['origin'] ?? '') === 'user';
            $plugins[] = $entry + [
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

    /**
     * @return null|array{tag: string, version: string}
     */
    private static function latest(string $repo): ?array
    {
        $best = null;
        foreach (GitHubUpdater::releases($repo) as $release) {
            if ($best === null || Version::compare($release['version'], $best['version']) > 0) {
                $best = ['tag' => $release['tag'], 'version' => $release['version']];
            }
        }
        return $best;
    }
}
