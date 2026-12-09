<?php

declare(strict_types=1);

class Response
{
    /** The command-line tool sets this so an error becomes an exception it can report, not JSON and exit. */
    public static bool $throw = false;

    public static function json(mixed $data, int $status = 200): never
    {
        if (self::$throw && $status >= 400) {
            throw new RuntimeException(is_array($data) && isset($data['error']) ? (string) $data['error'] : 'Request failed', $status);
        }
        http_response_code($status);
        header('Content-Type: application/json; charset=utf-8');
        echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        exit;
    }

    public static function error(string $message, int $status = 400, array $extra = []): never
    {
        self::json(array_merge(['error' => $message], $extra), $status);
    }

    public static function html(string $content, int $status = 200): never
    {
        http_response_code($status);
        header('Content-Type: text/html; charset=utf-8');
        echo $content;
        exit;
    }

    public static function file(string $path, string $mime, ?string $filename = null): void
    {
        if (!is_file($path)) {
            self::error('Not found', 404);
        }
        header('Content-Type: ' . $mime);
        header('X-Content-Type-Options: nosniff');
        header('Cache-Control: private, max-age=3600');
        if ($filename !== null && $filename !== '') {
            header('Content-Disposition: inline; filename="' . str_replace(['"', "\r", "\n"], '', $filename) . '"');
        }
        readfile($path);
        exit;
    }
}
