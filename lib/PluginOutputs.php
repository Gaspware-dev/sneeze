<?php

declare(strict_types=1);

/**
 * Files under the site root that a plugin owns (API 7, PluginApi::declareOutput()).
 *
 * The registry is data/plugin-outputs.json: {"path": "owner"}. Owners are plugin ids, or "generated:<plugin id>" for
 * pages written by GeneratedPages. Sneeze uses it to keep a plugin's files out of "unused file" cleanups, to add them
 * to deploys, and to delete them when the plugin is uninstalled.
 */
class PluginOutputs
{
    private static function file(): string
    {
        return Config::dataDir() . '/plugin-outputs.json';
    }

    /** @return array<string, string> path => owner */
    public static function all(): array
    {
        $raw = is_file(self::file()) ? file_get_contents(self::file()) : false;
        $data = is_string($raw) ? json_decode($raw, true) : null;
        $out = [];
        foreach (is_array($data) ? $data : [] as $path => $owner) {
            if (is_string($path) && is_string($owner)) {
                $out[$path] = $owner;
            }
        }
        return $out;
    }

    /** @param array<string, string> $map */
    private static function save(array $map): void
    {
        ksort($map);
        file_put_contents(self::file(), json_encode($map, JSON_UNESCAPED_SLASHES | JSON_PRETTY_PRINT), LOCK_EX);
    }

    /** A site-relative path with no traversal, dotfiles or temp names, or null. */
    public static function clean(string $path): ?string
    {
        $path = ltrim(str_replace('\\', '/', trim($path)), '/');
        if ($path === '' || strlen($path) > 300 || str_contains($path, '..') || str_contains($path, '.tmp.')
            || preg_match('#(^|/)\.#', $path) === 1 || preg_match('#[\x00-\x1f]#', $path) === 1) {
            return null;
        }
        return $path;
    }

    /** @return bool false when another owner holds the path */
    public static function declare(string $path, string $owner): bool
    {
        $path = self::clean($path);
        if ($path === null) {
            throw new PluginException('Output path is invalid');
        }
        $map = self::all();
        $held = $map[$path] ?? null;
        if ($held !== null && self::base($held) !== self::base($owner)) {
            return false;
        }
        $map[$path] = $owner;
        self::save($map);
        return true;
    }

    /** Owner without the "generated:" prefix. */
    public static function base(string $owner): string
    {
        return str_starts_with($owner, 'generated:') ? substr($owner, 10) : $owner;
    }

    public static function ownerOf(string $path): ?string
    {
        $path = self::clean($path);
        return $path === null ? null : (self::all()[$path] ?? null);
    }

    /** @return list<string> */
    public static function pathsFor(string $owner, bool $withGenerated = true): array
    {
        $out = [];
        foreach (self::all() as $path => $held) {
            if ($held === $owner || ($withGenerated && $held === 'generated:' . $owner)) {
                $out[] = $path;
            }
        }
        return $out;
    }

    public static function release(string $path): void
    {
        $map = self::all();
        if (isset($map[$path])) {
            unset($map[$path]);
            self::save($map);
        }
    }

    /**
     * Delete a plugin's files and forget them (uninstall).
     *
     * @return list<string> removed paths
     */
    public static function purge(string $pluginId): array
    {
        $publisher = new Publisher();
        $removed = [];
        foreach (self::pathsFor($pluginId) as $path) {
            try {
                $publisher->removeSiteFile($path);
                $removed[] = $path;
            } catch (Throwable) {
            }
            self::release($path);
        }
        return $removed;
    }
}
