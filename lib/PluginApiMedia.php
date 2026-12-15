<?php

declare(strict_types=1);

/**
 * PluginApi facade: Media. PluginApi keeps the public methods and delegates here; capability
 * checks go through PluginApiContext. Plugins never construct this class.
 */
final class PluginApiMedia extends PluginApiPart
{
    /**
     * Images that have no alt text, newest first, for a plugin that writes alt text.
     *
     * @return list<array<string, mixed>>
     */
    public function mediaWithoutAlt(int $limit = 50, int $offset = 0): array
    {
        $this->requireCapability('site.read');
        $out = [];
        $skip = max(0, $offset);
        $limit = max(1, min(500, $limit));
        foreach ((new MediaStore())->list(['type' => 'image']) as $item) {
            if (trim((string) ($item['alt'] ?? '')) !== '') {
                continue;
            }
            if ($skip > 0) {
                $skip--;
                continue;
            }
            $out[] = $item;
            if (count($out) >= $limit) {
                break;
            }
        }
        return $out;
    }

    /**
     * @param array<string, mixed> $filter
     * @return list<array<string, mixed>>
     */
    public function media(array $filter = []): array
    {
        $this->requireCapability('site.read');
        return (new MediaStore())->list($filter);
    }

    /** @return array<string, mixed> */
    public function mediaItem(int $id): array
    {
        $this->requireCapability('site.read');
        $store = new MediaStore();
        if ($store->list(['ids' => [$id]]) === []) {
            throw new PluginException('Media not found');
        }
        return $this->failAsException(static fn (): array => $store->get($id));
    }

    /**
     * API 9. Absolute path of a library item's current original file, published or not. Read-only by contract.
     */
    public function mediaFile(int $id): string
    {
        $this->requireCapability('site.read');
        $this->requireApi(9, 'mediaFile');
        $path = MediaStore::originalFile($id);
        if ($path === null) {
            throw new PluginException('Media not found');
        }
        $real = realpath($path);
        if ($real === false || !is_file($real) || !is_readable($real)) {
            throw new PluginException('Media file is missing');
        }
        PluginDownload::allowMediaFile($real);
        return $real;
    }

    /** @return list<array<string, mixed>> */
    public function mediaFolders(): array
    {
        $this->requireCapability('site.read');
        return MediaStore::folders();
    }

    /** @return list<array{tag: string, count: int}> */
    public function mediaTags(): array
    {
        $this->requireCapability('site.read');
        return MediaStore::tags();
    }

    /** @return array<string, mixed>|null */
    public function mediaByPath(string $path): ?array
    {
        $this->requireCapability('site.read');
        return (new MediaStore())->byPath($path);
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function renderImage(array $spec): string
    {
        $this->requireCapability('site.read');
        foreach ($spec['layers'] ?? [] as $i => $layer) {
            if (is_array($layer) && isset($layer['text']) && is_string($layer['font'] ?? null)) {
                $spec['layers'][$i]['font_path'] = $this->api->path($layer['font']);
                unset($spec['layers'][$i]['font']);
            }
        }
        return ImageComposer::render($spec);
    }

    /**
     * @param array<string, mixed> $options
     * @return array<string, mixed>
     */
    public function rendition(int $id, array $options): ?array
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling() && ($options['create'] ?? true) !== false) {
            throw new PluginException('rendition() cannot be called from a compile hook; pass create: false to look up an existing rendition');
        }
        $stmt = Database::pdo()->prepare('SELECT * FROM media WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new PluginException('Media not found');
        }
        return MediaRenditions::make($row, $options);
    }

    /**
     * @param list<int> $ids
     */
    public function setMediaReferences(string $ref, array $ids, string $label = ''): void
    {
        $this->requireCapability('site.write');
        MediaStore::setReferences($this->pluginId, $ref, array_map('intval', $ids), $label);
    }

    /** @return list<array<string, mixed>> */
    public function mediaUsage(int $id): array
    {
        $this->requireCapability('site.read');
        return MediaStore::usage($id);
    }

    /** @return array<string, mixed> */
    public function importMedia(string $relativePath, array $options = []): array
    {
        $this->requireCapability('site.write');
        $abs = $this->api->path($relativePath);
        if (!is_file($abs)) {
            throw new PluginException('File not found');
        }
        return $this->ingestFile($abs, basename($abs), $options);
    }

    /**
     * Store raw file bytes in the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaBytes(string $filename, string $contents, array $options = []): array
    {
        $this->requireCapability('site.write');
        if ($contents === '') {
            throw new PluginException('File is empty');
        }
        if (strlen($contents) > MediaStore::absoluteMaxBytes()) {
            throw new PluginException('File too large');
        }
        $filename = basename(str_replace('\\', '/', $filename));
        if ($filename === '' || $filename === '.' || $filename === '..') {
            throw new PluginException('Filename is invalid');
        }
        $tmp = tempnam(sys_get_temp_dir(), 'sneeze-media-');
        if ($tmp === false) {
            throw new PluginException('Could not store media');
        }
        try {
            if (file_put_contents($tmp, $contents) === false) {
                throw new PluginException('Could not store media');
            }
            return $this->ingestFile($tmp, $filename, $options);
        } finally {
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * Download an http or https URL into the media library.
     *
     * @return array<string, mixed>
     */
    public function importMediaFromUrl(string $url, ?string $filename = null, array $options = []): array
    {
        $this->requireCapability('site.write');
        $filename = $this->mediaNameFromUrl($url, $filename);
        $tmp = tempnam(sys_get_temp_dir(), 'sneeze-media-');
        if ($tmp === false) {
            throw new PluginException('Could not store media');
        }
        $in = null;
        $out = null;
        try {
            $context = stream_context_create([
                'http' => [
                    'method' => 'GET',
                    'timeout' => 15,
                    'follow_location' => 1,
                    'max_redirects' => 3,
                    'header' => "User-Agent: Sneeze\r\n",
                ],
            ]);
            $in = @fopen($url, 'rb', false, $context);
            if ($in === false) {
                throw new PluginException('Could not fetch media');
            }
            $meta = stream_get_meta_data($in);
            $final = (string) ($meta['uri'] ?? $url);
            $finalScheme = strtolower((string) (parse_url($final, PHP_URL_SCHEME) ?: ''));
            if (!in_array($finalScheme, ['http', 'https'], true)) {
                throw new PluginException('Media URL must be http or https');
            }
            $out = fopen($tmp, 'wb');
            if ($out === false) {
                throw new PluginException('Could not store media');
            }
            $size = 0;
            $max = MediaStore::absoluteMaxBytes();
            while (!feof($in)) {
                $chunk = fread($in, 8192);
                if ($chunk === false) {
                    break;
                }
                $size += strlen($chunk);
                if ($size > $max) {
                    throw new PluginException('File too large');
                }
                fwrite($out, $chunk);
            }
            fclose($out);
            $out = null;
            fclose($in);
            $in = null;
            if ($size < 1) {
                throw new PluginException('File is empty');
            }
            return $this->ingestFile($tmp, $filename, $options);
        } finally {
            if (is_resource($in)) {
                fclose($in);
            }
            if (is_resource($out)) {
                fclose($out);
            }
            if (is_file($tmp)) {
                @unlink($tmp);
            }
        }
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMedia(int $id, array $data): array
    {
        $this->requireCapability('site.write');
        return (new MediaStore())->update($id, $data);
    }

    /**
     * @param list<int> $ids
     * @param array<string, mixed> $data
     * @return list<array<string, mixed>>
     */
    public function updateMediaMany(array $ids, array $data): array
    {
        $this->requireCapability('site.write');
        return (new MediaStore())->updateMany($ids, $data);
    }

    /** @return array<string, mixed> */
    public function replaceMedia(int $id, string $relativePath): array
    {
        $this->requireCapability('site.write');
        $abs = $this->api->path($relativePath);
        if (!is_file($abs)) {
            throw new PluginException('File not found');
        }
        $user = Auth::user();
        return (new MediaStore())->replaceFromPath($id, $abs, $user ? (int) $user['id'] : 0);
    }

    public function deleteMedia(int $id, bool $force = false): void
    {
        $this->requireCapability('site.write');
        (new MediaStore())->delete($id, $force);
    }

    /** @return array<string, mixed> */
    public function createMediaFolder(string $name, ?int $parentId = null): array
    {
        $this->requireCapability('site.write');
        return MediaStore::createFolder($name, $parentId);
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function updateMediaFolder(int $id, array $data): array
    {
        $this->requireCapability('site.write');
        return MediaStore::updateFolder($id, $data);
    }

    public function deleteMediaFolder(int $id): void
    {
        $this->requireCapability('site.write');
        MediaStore::deleteFolder($id);
    }

    private function ingestFile(string $path, string $filename, array $options = []): array
    {
        $user = Auth::user();
        $meta = array_intersect_key($options, array_flip(['folder_id', 'tags', 'title', 'alt', 'caption', 'dedupe']));
        $item = $this->failAsException(static fn (): ?array => (new MediaStore())->ingest($path, $filename, $user ? (int) $user['id'] : 0, true, $meta));
        if ($item === null) {
            throw new PluginException('Could not import media');
        }
        return $item;
    }

    private function mediaNameFromUrl(string $url, ?string $filename): string
    {
        if (preg_match('/[\r\n\0]/', $url)) {
            throw new PluginException('Media URL must be http or https');
        }
        $parts = parse_url($url);
        if (!is_array($parts)) {
            throw new PluginException('Media URL must be http or https');
        }
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        if (!in_array($scheme, ['http', 'https'], true) || empty($parts['host'])) {
            throw new PluginException('Media URL must be http or https');
        }
        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new PluginException('Media URL must be http or https');
        }
        $name = $filename ?? '';
        $name = basename(str_replace('\\', '/', $name));
        if ($name === '' || $name === '.' || $name === '..') {
            $pathName = basename((string) ($parts['path'] ?? ''));
            $name = ($pathName !== '' && $pathName !== '.' && $pathName !== '..') ? $pathName : 'download';
        }
        return $name;
    }

    /**
     * @param array<string, mixed> $spec
     */
    public function responsiveImage(int $mediaId, array $spec = []): string
    {
        $this->requireCapability('site.write');
        if (Compiler::isCompiling() && ($spec['create'] ?? true) !== false) {
            throw new PluginException('responsiveImage() cannot be called from a compile hook; pass create: false to use only existing renditions');
        }
        return ResponsiveImage::html($mediaId, $spec);
    }
}
