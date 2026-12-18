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
 * Default source: the signed registry of https://marketplace.gaspware.dev (config marketplace_url). Its
 * registry.json is read together with registry.json.sig and only used when the Ed25519 signature matches a key
 * pinned in this file (PUBLIC_KEYS) or in config marketplace_pubkeys. Each plugin lists approved versions with a
 * SHA-256 and an absolute download URL; yanked versions are never offered. A last verified copy is cached in
 * data/. When the marketplace is empty of keys, off (marketplace_url empty), has no ext-sodium, or is
 * unreachable with no verified copy, the GitHub registry above is used.
 *
 * Nothing runs on its own. The admin browses, installs and updates from Plugins.
 */
class PluginMarketplace
{
    public const DEFAULT_REPO = 'Gaspware-dev/sneeze-plugins';
    public const REGISTRY_FILE = 'registry.json';
    public const DEFAULT_URL = 'https://marketplace.gaspware.dev';

    /**
     * Base64 Ed25519 public keys (32 bytes) that marketplace registries must be signed with. A list so a key
     * can be rotated: add the new key, release, drop the old one later. Fill in from <marketplace>/registry.pub.
     */
    public const PUBLIC_KEYS = [
        // marketplace.gaspware.dev, pinned 2026-12-18 from /registry.pub
        'UHOrMShcrVf8Uq/hAxhoMzsDC9fZXk8op+ltpklQwIo=',
    ];

    /** Tests only: replaces PUBLIC_KEYS and the config keys. @var list<string>|null */
    public static ?array $keysOverride = null;

    /**
     * Tests only: fn(string $url, int $maxBytes, ?string $etag, ?string $saveTo): ?array{status: int, body: string, etag: string}
     * Return null to use the real (SSRF-guarded) transport.
     *
     * @var callable|null
     */
    public static $transport = null;

    /** Set by registry(): 'marketplace' or 'github', and a warning to show, if any. */
    public static string $lastSource = 'github';
    public static string $lastWarning = '';

    /** Tests only: behave as if ext-sodium were missing. */
    public static bool $noSodium = false;

    private const REGISTRY_MAX_BYTES = 1048576;
    private const CACHE_FILE = 'marketplace-registry.json';
    private const CACHE_FRESH = 600;
    private const UNREACHABLE = 1;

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
     * @return list<array{id: string, name: string, description: string, repo: string, homepage: string, logo: string, author: string, license: string, tags: list<string>, featured: bool, verified: bool, min_sneeze: string, min_api: int, screenshots: list<string>, versions: array<string, string>, source: string, type: string, download: array<string, string>, yanked: list<string>}>
     */
    public static function registry(): array
    {
        self::$lastWarning = '';
        self::$lastSource = 'github';
        $base = self::baseUrl();
        if ($base !== '') {
            $keys = self::pinnedKeys();
            if (self::$noSodium || !function_exists('sodium_crypto_sign_verify_detached')) {
                // Allowed by the maintainer: no signature check is possible, so say so. The sha256 pin of every
                // download is still enforced.
                try {
                    $reg = self::httpGet($base . '/' . self::REGISTRY_FILE, self::REGISTRY_MAX_BYTES, null);
                    self::$lastSource = 'marketplace';
                    self::$lastWarning = 'The PHP sodium extension is missing, so the marketplace registry could not be signature-checked. Downloads are still checked against their SHA-256.';
                    return self::parseRegistry($reg['body'], 'marketplace');
                } catch (PluginException) {
                    self::$lastWarning = 'The marketplace could not be reached, so the GitHub registry is used.';
                }
            } elseif ($keys === []) {
                self::$lastWarning = 'No marketplace signing key is set in this copy of Sneeze, so the GitHub registry is used.';
            } else {
                try {
                    $body = self::signedRegistryBody($base, $keys);
                    self::$lastSource = 'marketplace';
                    return self::parseRegistry($body, 'marketplace');
                } catch (RuntimeException $e) {
                    if ($e->getCode() !== self::UNREACHABLE) {
                        throw $e;
                    }
                    self::$lastWarning = 'The marketplace could not be reached, so the GitHub registry is used.';
                }
            }
        }
        $url = 'https://raw.githubusercontent.com/' . self::repo() . '/HEAD/' . self::REGISTRY_FILE;
        return self::parseRegistry(trim(GitHubUpdater::fetch($url, null)), 'github');
    }

    /** Marketplace base URL (https, no path), or '' when the marketplace is switched off. */
    public static function baseUrl(): string
    {
        $url = rtrim(trim((string) Config::get(ConfigKeys::MARKETPLACE_URL, self::DEFAULT_URL)), '/');
        $parts = parse_url($url);
        if ($url === '' || !is_array($parts) || ($parts['scheme'] ?? '') !== 'https' || ($parts['host'] ?? '') === ''
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || ($parts['path'] ?? '') !== '') {
            return '';
        }
        return $url;
    }

    /** @return list<string> raw 32-byte public keys */
    public static function pinnedKeys(): array
    {
        $list = self::$keysOverride;
        if ($list === null) {
            $list = self::PUBLIC_KEYS;
            foreach (preg_split('/[\s,]+/', (string) Config::get(ConfigKeys::MARKETPLACE_PUBKEYS, ''), -1, PREG_SPLIT_NO_EMPTY) ?: [] as $extra) {
                $list[] = $extra;
            }
        }
        $keys = [];
        foreach ($list as $b64) {
            $raw = base64_decode(trim((string) $b64), true);
            if ($raw !== false && strlen($raw) === 32) {
                $keys[] = $raw;
            }
        }
        return $keys;
    }

    /** Ed25519 check of the raw registry bytes against any pinned key. */
    public static function verifyRegistry(string $body, string $sigB64, array $keys): bool
    {
        $sig = base64_decode(trim($sigB64), true);
        if ($sig === false || strlen($sig) !== 64 || !function_exists('sodium_crypto_sign_verify_detached')) {
            return false;
        }
        foreach ($keys as $key) {
            if (is_string($key) && strlen($key) === 32 && sodium_crypto_sign_verify_detached($sig, $body, $key)) {
                return true;
            }
        }
        return false;
    }

    /**
     * The raw, signature-verified registry JSON. Uses the cached copy while fresh, revalidates by ETag, retries
     * once on a bad signature (the two files are replaced one after the other), and falls back to the last
     * verified copy with a warning. Never returns unverified bytes.
     *
     * @param list<string> $keys
     */
    private static function signedRegistryBody(string $base, array $keys): string
    {
        $cacheFile = Config::dataDir() . '/' . self::CACHE_FILE;
        $cache = null;
        $saved = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($saved) && is_string($saved['body'] ?? null) && is_string($saved['sig'] ?? null)
            && self::verifyRegistry($saved['body'], $saved['sig'], $keys)) {
            $cache = ['body' => $saved['body'], 'sig' => $saved['sig'], 'etag' => (string) ($saved['etag'] ?? ''), 'at' => (int) ($saved['at'] ?? 0)];
            if (time() - $cache['at'] < self::CACHE_FRESH) {
                return $cache['body'];
            }
        }
        $badSignature = false;
        try {
            for ($attempt = 0; $attempt < 2; $attempt++) {
                $etag = $attempt === 0 && $cache !== null && $cache['etag'] !== '' ? $cache['etag'] : null;
                $reg = self::httpGet($base . '/' . self::REGISTRY_FILE, self::REGISTRY_MAX_BYTES, $etag);
                if ($reg['status'] === 304 && $cache !== null) {
                    $body = $cache['body'];
                    $sigB64 = $cache['sig'];
                    $regEtag = $cache['etag'];
                } else {
                    $body = $reg['body'];
                    $sig = self::httpGet($base . '/' . self::REGISTRY_FILE . '.sig', 4096, null);
                    $sigB64 = $sig['body'];
                    $regEtag = $reg['etag'];
                }
                if (self::verifyRegistry($body, $sigB64, $keys)) {
                    $dir = dirname($cacheFile);
                    if (is_dir($dir) || @mkdir($dir, 0750, true)) {
                        @file_put_contents($cacheFile, json_encode(['body' => $body, 'sig' => $sigB64, 'etag' => $regEtag, 'at' => time()]), LOCK_EX);
                    }
                    return $body;
                }
                $badSignature = true;
            }
        } catch (PluginException $e) {
            if ($cache !== null) {
                self::$lastWarning = 'The marketplace could not be reached. Showing the last verified copy.';
                return $cache['body'];
            }
            throw new RuntimeException($e->getMessage(), self::UNREACHABLE);
        }
        if ($badSignature && $cache !== null) {
            self::$lastWarning = 'The marketplace registry failed its signature check. Showing the last verified copy.';
            return $cache['body'];
        }
        throw new RuntimeException('The marketplace registry failed its signature check. Nothing was loaded.');
    }

    /**
     * GET through the SSRF guard (public addresses, ports 80/443, redirects re-checked), or through the test hook.
     *
     * @return array{status: int, body: string, etag: string}
     */
    private static function httpGet(string $url, int $maxBytes, ?string $etag, ?string $saveTo = null): array
    {
        if (self::$transport !== null) {
            $res = (self::$transport)($url, $maxBytes, $etag, $saveTo);
            if (is_array($res)) {
                return $res;
            }
        }
        $dest = $saveTo ?? (Config::dataDir() . '/marketplace-get-' . bin2hex(random_bytes(8)) . '.tmp');
        if (!is_dir(dirname($dest))) {
            @mkdir(dirname($dest), 0750, true);
        }
        $info = [];
        try {
            PluginHttp::download($url, $dest, $maxBytes, 3, $etag !== null ? ['If-None-Match: ' . $etag] : [], $info);
            $body = $saveTo === null && (int) ($info['status'] ?? 200) !== 304 ? (string) @file_get_contents($dest) : '';
        } finally {
            if ($saveTo === null && is_file($dest)) {
                @unlink($dest);
            }
        }
        return ['status' => (int) ($info['status'] ?? 200), 'body' => $body, 'etag' => (string) ($info['etag'] ?? '')];
    }

    /**
     * @return list<array{id: string, name: string, description: string, repo: string, homepage: string, logo: string, author: string, license: string, tags: list<string>, featured: bool, verified: bool, min_sneeze: string, min_api: int, screenshots: list<string>, versions: array<string, string>, source: string, type: string, download: array<string, string>, yanked: list<string>}>
     */
    private static function parseRegistry(string $body, string $source): array
    {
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
            $isMarket = $source === 'marketplace';
            if (preg_match('/^[a-z][a-z0-9-]{0,40}$/', $id) !== 1
                || (!$isMarket && !GitHubUpdater::validRepo($repo))
                || ($isMarket && $repo !== '' && !GitHubUpdater::validRepo($repo))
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
                'source' => $source,
                'type' => 'plugin',
                'logo' => $isMarket ? self::cleanImageUrl((string) ($row['logo'] ?? '')) : self::cleanLogoPath((string) ($row['logo'] ?? '')),
                'author' => self::plain($row['author'] ?? '', 80),
                'license' => self::plain($row['license'] ?? '', 40),
                'tags' => self::cleanTags($row['tags'] ?? []),
                'featured' => ($row['featured'] ?? false) === true,
                'verified' => ($row['verified'] ?? false) === true,
                'min_sneeze' => preg_match('/^\d+\.\d+\.\d+(-[A-Za-z0-9.]+)?$/', (string) ($row['min_sneeze'] ?? '')) === 1 ? (string) $row['min_sneeze'] : '',
                'min_api' => max(0, min(1000, (int) ($row['min_api'] ?? 0))),
                'screenshots' => self::cleanScreenshots($row['screenshots'] ?? [], $isMarket),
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
            $yanked = [];
            foreach (is_array($row['yanked'] ?? null) ? $row['yanked'] : [] as $v) {
                if (is_string($v) && GitHubUpdater::validTag($v)) {
                    $yanked[] = GitHubUpdater::versionFromTag($v);
                }
            }
            $downloads = [];
            if ($isMarket) {
                foreach (is_array($row['download'] ?? null) ? $row['download'] : [] as $version => $url) {
                    $version = GitHubUpdater::versionFromTag((string) $version);
                    $url = (string) (is_scalar($url) ? $url : '');
                    $parts = parse_url($url);
                    if (GitHubUpdater::validTag($version) && is_array($parts) && ($parts['scheme'] ?? '') === 'https'
                        && ($parts['host'] ?? '') !== '' && !isset($parts['user']) && !isset($parts['pass'])
                        && preg_match('/[\x00-\x20<>"\'\\\\]/', $url) !== 1) {
                        $downloads[$version] = $url;
                    }
                }
                // Yanked versions are never offered, whatever the pins say.
                $pins = array_diff_key($pins, array_flip($yanked));
            }
            $out[array_key_last($out)]['versions'] = $pins;
            $out[array_key_last($out)]['download'] = $downloads;
            $out[array_key_last($out)]['yanked'] = $yanked;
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
     * @return array{repo: string, source: string, warning: string, plugins: list<array<string, mixed>>}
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
                $latest = $entry['source'] === 'marketplace' ? self::latestPinned($entry) : self::latest($entry['repo']);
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
                $notes = mb_substr(trim($latest['body']), 0, 1500);
            }
            $isUser = $local !== null && ($local['origin'] ?? '') === 'user';
            $installedYanked = $local !== null && $isUser
                && in_array(GitHubUpdater::versionFromTag((string) ($local['version'] ?? '')), $entry['yanked'], true);
            unset($entry['logo'], $entry['screenshots'], $entry['download']);
            $plugins[] = $entry + [
                'installed_yanked' => $installedYanked,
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
        return [
            'repo' => self::$lastSource === 'marketplace' ? self::baseUrl() : self::repo(),
            'source' => self::$lastSource,
            'warning' => self::$lastWarning,
            'plugins' => $plugins,
        ];
    }

    /**
     * Install or update one registry plugin from its newest stable release.
     *
     * @return array<string, mixed> The plugin payload
     */
    public static function install(string $id, ?string $version = null): array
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
        $isMarket = $entry['source'] === 'marketplace';
        if ($isMarket && $version !== null) {
            $version = GitHubUpdater::versionFromTag($version);
            if (in_array($version, $entry['yanked'], true)) {
                throw new PluginException("{$id} {$version} was withdrawn by the marketplace and cannot be installed");
            }
            if (!isset($entry['versions'][$version])) {
                throw new PluginException("{$id} {$version} is not an approved release");
            }
            $latest = ['tag' => 'v' . $version, 'version' => $version, 'body' => ''];
        } else {
            $latest = $isMarket ? self::latestPinned($entry) : self::latest($entry['repo']);
        }
        if ($latest === null) {
            throw new PluginException('This plugin has no published release yet');
        }
        $pin = $entry['versions'][$latest['version']] ?? null;
        if ($pin === null) {
            throw new PluginException("The marketplace registry does not vouch for {$id} {$latest['version']} (no checksum listed). Nothing was installed.");
        }
        $url = $isMarket ? ($entry['download'][$latest['version']] ?? null) : null;
        if ($isMarket && $url === null) {
            throw new PluginException("The marketplace lists no download for {$id} {$latest['version']}. Nothing was installed.");
        }

        $dataDir = Config::dataDir();
        if (!is_dir($dataDir)) {
            mkdir($dataDir, 0750, true);
        }
        $zipPath = $dataDir . '/plugin-download-' . bin2hex(random_bytes(8)) . '.zip';
        try {
            try {
                if ($isMarket) {
                    try {
                        self::httpGet((string) $url, GitHubUpdater::MAX_ZIP_BYTES, null, $zipPath);
                    } catch (PluginException $e) {
                        throw new PluginException("Could not download {$id} {$latest['version']} from the marketplace. It may have been withdrawn. " . $e->getMessage());
                    }
                } else {
                    GitHubUpdater::fetch(
                        GitHubUpdater::API . '/repos/' . $entry['repo'] . '/zipball/' . rawurlencode($latest['tag']),
                        $zipPath
                    );
                }
            } catch (RuntimeException $e) {
                throw new PluginException($e->getMessage());
            }
            $size = is_file($zipPath) ? (int) filesize($zipPath) : 0;
            if (!hash_equals($pin, (string) hash_file('sha256', $zipPath))) {
                throw new PluginException('The download does not match the checksum in the marketplace registry. Nothing was installed.');
            }
            return self::installArtifact($entry['type'], $zipPath, $size, $id);
        } finally {
            if (is_file($zipPath)) {
                @unlink($zipPath);
            }
        }
    }

    /**
     * Hand a verified artifact to the installer for its type. Only plugins exist today; a theme type would add
     * its own target and manifest file here.
     *
     * @return array<string, mixed>
     */
    private static function installArtifact(string $type, string $zipPath, int $size, string $id): array
    {
        return match ($type) {
            'plugin' => Plugins::installZipFile($zipPath, $size, $id),
            default => throw new PluginException("This Sneeze cannot install extensions of type {$type}"),
        };
    }

    /**
     * Newest pinned, non-yanked version of a marketplace entry.
     *
     * @param array<string, mixed> $entry
     * @return null|array{tag: string, version: string, body: string}
     */
    private static function latestPinned(array $entry): ?array
    {
        $best = null;
        foreach (array_keys($entry['versions']) as $version) {
            $version = (string) $version;
            if (in_array($version, $entry['yanked'], true) || !isset($entry['download'][$version])) {
                continue;
            }
            if ($best === null || Version::compare($version, $best) > 0) {
                $best = $version;
            }
        }
        return $best === null ? null : ['tag' => 'v' . $best, 'version' => $best, 'body' => ''];
    }

    /** An https URL on the marketplace host to a raster image, or ''. */
    public static function cleanImageUrl(string $url): string
    {
        $url = trim($url);
        $parts = parse_url($url);
        $base = parse_url(self::baseUrl());
        if (strlen($url) > 300 || !is_array($parts) || !is_array($base) || ($parts['scheme'] ?? '') !== 'https'
            || strtolower((string) ($parts['host'] ?? '')) !== strtolower((string) ($base['host'] ?? '-'))
            || isset($parts['user']) || isset($parts['pass']) || isset($parts['query']) || isset($parts['fragment'])
            || preg_match('/[\x00-\x20<>"\'\\\\]/', $url) === 1
            || preg_match('/\.(png|jpe?g|webp|gif)$/i', (string) ($parts['path'] ?? '')) !== 1) {
            return '';
        }
        return $url;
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
    private static function cleanScreenshots(mixed $paths, bool $absolute = false): array
    {
        $out = [];
        foreach (is_array($paths) ? $paths : [] as $path) {
            $text = (string) (is_scalar($path) ? $path : '');
            $clean = $absolute ? self::cleanImageUrl($text) : self::cleanLogoPath($text);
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
            if (str_starts_with($path, 'https://')) {
                self::httpGet($path, $maxBytes, null, $tmp);
            } else {
                GitHubUpdater::fetch(
                    'https://raw.githubusercontent.com/' . $entry['repo'] . '/HEAD/' . $path,
                    $tmp
                );
            }
            $size = is_file($tmp) ? (int) filesize($tmp) : 0;
            if ($size < 1 || $size > $maxBytes || self::logoMime($tmp) === null) {
                @unlink($tmp);
                return is_file($cache);
            }
            return rename($tmp, $cache);
        } catch (RuntimeException | PluginException) {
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
                $best = ['tag' => $release['tag'], 'version' => $release['version'], 'body' => $release['body'] ?? ''];
            }
        }
        return $best;
    }
}
