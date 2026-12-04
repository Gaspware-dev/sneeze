<?php

declare(strict_types=1);

/**
 * Optional shared files for big sites. By default every published page carries all of its CSS and JS inline,
 * so a page is one self-contained file. With "Shared files" on (Settings → Site icon, security, speed &
 * maintenance), the part of the CSS and JS that every page gets from the design (fonts, brand tokens, global
 * stylesheets and scripts) is written once to sz-assets/site-<hash>.css and .js and linked from each page, so a
 * visitor's browser downloads it once and reuses it on every other page. What is specific to a page (template,
 * block and page CSS and JS) stays inline.
 *
 * File names carry a hash of their content, so a change publishes new files and pages that still point at old
 * ones keep working until they are rebuilt. After Publish all, files no published page links to are removed.
 * The studio preview never uses shared files. Off by default: small and single-page sites are better inline.
 */
final class SharedAssets
{
    public const DIR = 'sz-assets';

    public static function enabled(): bool
    {
        return !empty(SiteSpeed::stored()['shared']);
    }

    /**
     * Split a built stylesheet or script into the shared part and the rest. Returns null when the text does
     * not start with the shared part (a plugin or compiler changed it), so the caller keeps everything inline.
     *
     * @return array{shared: string, rest: string}|null
     */
    public static function split(string $text, string $prefix): ?array
    {
        $prefix = trim($prefix);
        $text = trim($text);
        if ($prefix === '' || !str_starts_with($text, $prefix)) {
            return null;
        }
        return ['shared' => $prefix, 'rest' => ltrim(substr($text, strlen($prefix)))];
    }

    /** Write a content-hashed file once and return its path relative to the site root. */
    public static function store(string $kind, string $content): string
    {
        $name = self::DIR . '/site-' . substr(sha1($content), 0, 10) . '.' . $kind;
        $full = rtrim(Config::siteRoot(), '/\\') . '/' . $name;
        if (!is_file($full)) {
            $dir = dirname($full);
            if (!is_dir($dir) && !@mkdir($dir, 0755, true) && !is_dir($dir)) {
                throw new RuntimeException('Could not create ' . self::DIR);
            }
            $tmp = $full . '.tmp.' . bin2hex(random_bytes(4));
            if (file_put_contents($tmp, $content) === false || !rename($tmp, $full)) {
                @unlink($tmp);
                throw new RuntimeException('Could not write ' . $name);
            }
        }
        return $name;
    }

    /** @return list<string> every file in the folder, relative to the site root, for the deploy list */
    public static function paths(): array
    {
        $dir = rtrim(Config::siteRoot(), '/\\') . '/' . self::DIR;
        $out = [];
        foreach (is_dir($dir) ? (scandir($dir) ?: []) : [] as $file) {
            if (preg_match('/^site-[0-9a-f]{10}\.(css|js)$/', $file) === 1) {
                $out[] = self::DIR . '/' . $file;
            }
        }
        return $out;
    }

    /**
     * Remove shared files that no page on the site links to. Reads every .html file under the site root once.
     *
     * @return int files removed
     */
    public static function prune(): int
    {
        $root = realpath(Config::siteRoot());
        $files = self::paths();
        if ($root === false || $files === []) {
            return 0;
        }
        $studio = realpath(Config::installDir());
        $wanted = array_flip($files);
        $used = [];
        $iterator = new RecursiveIteratorIterator(new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS),
            static function (SplFileInfo $f) use ($studio): bool {
                $real = $f->getRealPath();
                return !$f->isLink() && !($f->isDir() && ($f->getFilename() === self::DIR || $f->getFilename()[0] === '.' || ($studio !== false && $real === $studio)));
            }
        ));
        foreach ($iterator as $item) {
            if (!$item->isFile() || !preg_match('/\.html?$/i', $item->getFilename())) {
                continue;
            }
            $html = (string) file_get_contents($item->getPathname());
            if (preg_match_all('#' . preg_quote(self::DIR, '#') . '/site-[0-9a-f]{10}\.(?:css|js)#', $html, $m)) {
                foreach ($m[0] as $path) {
                    $used[$path] = true;
                }
            }
        }
        $removed = 0;
        foreach (array_keys($wanted) as $path) {
            if (!isset($used[$path]) && @unlink($root . '/' . $path)) {
                $removed++;
            }
        }
        return $removed;
    }
}
