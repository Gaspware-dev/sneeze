<?php

declare(strict_types=1);

/**
 * What a plugin route returns to send a file download (API 9, PluginApi::download() and downloadFile()).
 * Plugins::dispatch() sends it; the plugin never writes headers itself.
 */
final class PluginDownload
{
    /** Largest download built in memory with download(). */
    public const MAX_BYTES = 32 * 1024 * 1024;

    /** Largest file downloadFile() sends. Files are sent in 64 KB chunks, never loaded whole. */
    public const MAX_FILE_BYTES = 512 * 1024 * 1024;

    /** @var array<string, true> temp files made by PluginApi::tempFile(), by real path */
    private static array $temp = [];

    /** @var array<string, true> library originals handed out by PluginApi::mediaFile() in this request, by real path */
    private static array $media = [];

    private function __construct(
        public readonly ?string $bytes,
        public readonly ?string $path,
        public readonly string $filename,
        public readonly string $contentType,
        public readonly bool $deleteAfter,
    ) {
    }

    public static function bytes(string $bytes, string $filename, string $contentType): self
    {
        if (strlen($bytes) > self::MAX_BYTES) {
            throw new PluginException('download() holds up to ' . (self::MAX_BYTES >> 20) . ' MB in memory; write a larger file with tempFile() and use downloadFile()');
        }
        return new self($bytes, null, self::cleanFilename($filename), self::cleanType($contentType), false);
    }

    /**
     * @param string $directory the plugin folder (files inside it may be sent)
     */
    public static function file(string $path, string $directory, string $filename, string $contentType): self
    {
        $real = realpath($path);
        if ($real === false || !is_file($real)) {
            throw new PluginException('downloadFile() needs an existing file');
        }
        $isTemp = isset(self::$temp[$real]);
        $isMedia = isset(self::$media[$real]);
        $root = realpath($directory);
        $inPlugin = $root !== false && str_starts_with($real, $root . DIRECTORY_SEPARATOR);
        if (!$isTemp && !$isMedia && !$inPlugin) {
            throw new PluginException('downloadFile() only sends files in the plugin folder, made with tempFile() or returned by mediaFile()');
        }
        if (filesize($real) > self::MAX_FILE_BYTES) {
            throw new PluginException('downloadFile() sends files up to ' . (self::MAX_FILE_BYTES >> 20) . ' MB');
        }
        // A library original is never deleted, even if the same path were also registered as a temp file.
        return new self(null, $real, self::cleanFilename($filename), self::cleanType($contentType), $isTemp && !$isMedia);
    }

    /** Let downloadFile() send a library original returned by PluginApi::mediaFile() in this request. It is never deleted. */
    public static function allowMediaFile(string $realPath): void
    {
        self::$media[$realPath] = true;
    }

    /** A new empty temp file this plugin may write to and send with downloadFile(); deleted after it is sent. */
    public static function tempFile(string $pluginId): string
    {
        $path = tempnam(sys_get_temp_dir(), 'sneeze-dl-' . $pluginId . '-');
        if ($path === false) {
            throw new PluginException('Could not create a temp file');
        }
        $real = realpath($path);
        $real = $real === false ? $path : $real;
        self::$temp[$real] = true;
        return $real;
    }

    /** Send the download and end the request. */
    public function send(): never
    {
        while (ob_get_level() > 0) {
            ob_end_clean();
        }
        http_response_code(200);
        foreach ($this->headers() as $line) {
            header($line);
        }
        if ($this->bytes !== null) {
            echo $this->bytes;
            exit;
        }
        set_time_limit(0);
        $in = fopen((string) $this->path, 'rb');
        if ($in !== false) {
            while (!feof($in)) {
                echo fread($in, 65536);
                flush();
            }
            fclose($in);
        }
        if ($this->deleteAfter) {
            @unlink((string) $this->path);
        }
        exit;
    }

    /**
     * The response headers, as "Name: value" lines.
     *
     * @return list<string>
     */
    public function headers(): array
    {
        return [
            'Content-Type: ' . $this->contentType,
            'Content-Disposition: ' . $this->disposition(),
            'X-Content-Type-Options: nosniff',
            'Cache-Control: private, no-store',
            'Content-Length: ' . ($this->bytes !== null ? strlen($this->bytes) : (int) filesize((string) $this->path)),
        ];
    }

    /** The Content-Disposition value: an ASCII fallback plus the UTF-8 name (RFC 6266). */
    public function disposition(): string
    {
        $ascii = preg_replace('/[^A-Za-z0-9._-]+/', '_', $this->filename);
        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($this->filename);
    }

    private static function cleanFilename(string $filename): string
    {
        $name = basename(str_replace('\\', '/', $filename));
        $name = trim((string) preg_replace('/[\x00-\x1f\x7f"]+/', '', $name), ". \t");
        if ($name === '') {
            throw new PluginException('download() needs a file name');
        }
        return mb_substr($name, 0, 200);
    }

    private static function cleanType(string $type): string
    {
        $type = trim($type);
        if (!preg_match('#^[a-z0-9][a-z0-9!\#$&^_.+-]*/[a-z0-9][a-z0-9!\#$&^_.+-]*(;\s*charset=[a-z0-9_-]+)?$#i', $type)) {
            throw new PluginException('download() needs a content type such as application/zip');
        }
        return $type;
    }
}
