<?php

declare(strict_types=1);

class PathBrowser
{
    private string $installDir;
    private string $allowedRoot;

    public function __construct(string $installDir)
    {
        $this->installDir = realpath($installDir) ?: $installDir;
        $parent = realpath($this->installDir . '/..') ?: dirname($this->installDir);
        $this->allowedRoot = $parent;
    }

    public function defaultPath(): string
    {
        return realpath($this->installDir . '/..') ?: dirname($this->installDir);
    }

    public function browse(?string $path = null): array
    {
        $target = $this->resolveSafe($path ?? $this->defaultPath());
        if (!is_dir($target)) {
            Response::error('Directory not found', 404);
        }

        $dirs = [];
        $htmlFiles = [];

        foreach (scandir($target) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $target . DIRECTORY_SEPARATOR . $entry;
            if ($this->isBlocked($full)) {
                continue;
            }
            if (is_dir($full)) {
                $dirs[] = [
                    'name' => $entry,
                    'path' => $full,
                ];
            } elseif (is_file($full) && str_ends_with(strtolower($entry), '.html')) {
                $htmlFiles[] = [
                    'name' => $entry,
                    'path' => $full,
                ];
            }
        }

        usort($dirs, fn($a, $b) => strcasecmp($a['name'], $b['name']));
        usort($htmlFiles, fn($a, $b) => strnatcasecmp($a['name'], $b['name']));

        $parent = dirname($target);
        $canGoUp = $this->isWithinAllowed($parent) && $parent !== $target;

        return [
            'path' => $target,
            'parent' => $canGoUp ? $parent : null,
            'directories' => $dirs,
            'html_files' => $htmlFiles,
            'writable' => is_writable($target),
            'valid' => is_writable($target),
        ];
    }

    public function validateSiteRoot(string $path): array
    {
        $resolved = $this->resolveSafe($path);
        if (!is_dir($resolved)) {
            Response::error('Path is not a directory');
        }
        if (!is_readable($resolved)) {
            Response::error('Directory is not readable');
        }

        if (!is_writable($resolved)) {
            Response::error('Directory is not writable');
        }

        $htmlCount = $this->countHtmlFiles($resolved);

        return [
            'path' => $resolved,
            'html_count' => $htmlCount,
            'writable' => true,
        ];
    }

    public function readHtmlFile(string $path): array
    {
        $resolved = $this->resolveSafe($path);
        if (!is_file($resolved) || !str_ends_with(strtolower($resolved), '.html')) {
            Response::error('Not an HTML file');
        }
        if ($this->isBlocked($resolved)) {
            Response::error('Path outside allowed area', 403);
        }
        $html = file_get_contents($resolved);
        if ($html === false) {
            Response::error('Unable to read file', 500);
        }
        return [
            'path' => $resolved,
            'name' => basename($resolved),
            'html' => $html,
        ];
    }

    private function resolveSafe(string $path): string
    {
        $real = realpath($path);
        if ($real === false) {
            Response::error('Invalid path', 400);
        }
        if (!$this->isWithinAllowed($real)) {
            Response::error('Path outside allowed area', 403);
        }
        return $real;
    }

    private function isWithinAllowed(string $path): bool
    {
        $allowed = rtrim(realpath($this->allowedRoot) ?: $this->allowedRoot, DIRECTORY_SEPARATOR);
        $check = realpath($path) ?: $path;
        // "/var/www2" is not inside "/var/www": compare whole path segments.
        return $check === $allowed
            || str_starts_with($check, $allowed . DIRECTORY_SEPARATOR)
            || $allowed === '';
    }

    private function isBlocked(string $path): bool
    {
        $real = realpath($path);
        if ($real === false) {
            return false;
        }
        $install = realpath($this->installDir) ?: $this->installDir;
        if (str_starts_with($real, $install . DIRECTORY_SEPARATOR) || $real === $install) {
            return true;
        }
        $name = basename($real);
        return str_starts_with($name, '.') || in_array($name, ['node_modules', 'vendor', 'data'], true);
    }

    private function countHtmlFiles(string $dir): int
    {
        $count = 0;
        // Skip blocked folders (the studio itself, node_modules, vendor, data, dot folders)
        // instead of walking every file inside them. Stop after a few thousand entries:
        // the number is only a hint shown in setup.
        $filter = new RecursiveCallbackFilterIterator(
            new RecursiveDirectoryIterator($dir, FilesystemIterator::SKIP_DOTS),
            fn (SplFileInfo $file): bool => !$this->isBlocked($file->getPathname())
        );
        $iterator = new RecursiveIteratorIterator($filter, RecursiveIteratorIterator::SELF_FIRST);
        $iterator->setMaxDepth(8);
        $seen = 0;
        foreach ($iterator as $file) {
            if (++$seen > 20000) {
                break;
            }
            if ($file->isFile() && str_ends_with(strtolower($file->getFilename()), '.html')) {
                $count++;
            }
        }
        return $count;
    }
}
