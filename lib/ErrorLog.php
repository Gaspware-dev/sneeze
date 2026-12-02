<?php

declare(strict_types=1);

/**
 * A small error log in data/logs/error.log, for the studio's System screen, plus a readable error page.
 *
 * Every uncaught error is written with a short reference. The person sees "something went wrong, reference
 * a1b2c3" instead of a blank page, and an admin finds the same reference with the details in Settings →
 * Updates & system. The file is trimmed to its newest part when it grows past 512 KB. data/ is not served.
 */
final class ErrorLog
{
    private const MAX_BYTES = 524288;
    private const KEEP_BYTES = 262144;

    public static function path(): string
    {
        return Config::dataDir() . '/logs/error.log';
    }

    /** Write an entry; returns its reference. Never throws. */
    public static function log(string $message, ?Throwable $e = null): string
    {
        $ref = bin2hex(random_bytes(3));
        try {
            $line = '[' . gmdate('Y-m-d H:i:s') . ' UTC] ' . $ref . ' ' . $message;
            if ($e !== null) {
                $line .= ' | ' . get_class($e) . ': ' . $e->getMessage() . ' in ' . basename($e->getFile()) . ':' . $e->getLine();
            }
            $uri = (string) ($_SERVER['REQUEST_URI'] ?? '');
            if ($uri !== '') {
                // The query string can hold tokens; keep the path only.
                $line .= ' | ' . ($_SERVER['REQUEST_METHOD'] ?? 'GET') . ' ' . strtok($uri, '?');
            }
            $path = self::path();
            clearstatcache(true, $path);
            if (!is_dir(dirname($path))) {
                @mkdir(dirname($path), 0750, true);
            }
            if (is_file($path) && filesize($path) > self::MAX_BYTES) {
                $tail = (string) file_get_contents($path, false, null, filesize($path) - self::KEEP_BYTES);
                $cut = strpos($tail, "\n");
                @file_put_contents($path, $cut === false ? '' : substr($tail, $cut + 1), LOCK_EX);
            }
            @file_put_contents($path, str_replace(["\r", "\n"], ' ', $line) . "\n", FILE_APPEND | LOCK_EX);
        } catch (Throwable) {
            // Logging must never make an error worse.
        }
        error_log('Sneeze [' . $ref . '] ' . $message . ($e ? ': ' . $e->getMessage() : ''));
        return $ref;
    }

    /** @return list<string> the newest lines, newest first */
    public static function recent(int $limit = 50): array
    {
        $path = self::path();
        clearstatcache(true, $path);
        if (!is_file($path)) {
            return [];
        }
        clearstatcache(true, $path);
        $size = (int) filesize($path);
        $tail = (string) file_get_contents($path, false, null, max(0, $size - 65536));
        $lines = array_values(array_filter(explode("\n", $tail), static fn (string $l): bool => $l !== ''));
        return array_slice(array_reverse($lines), 0, $limit);
    }

    public static function clear(): void
    {
        if (is_file(self::path())) {
            @unlink(self::path());
        }
    }

    /**
     * Pages (not the API) that fail show this instead of a blank screen, and fatal errors are logged.
     */
    public static function install(): void
    {
        set_exception_handler(static function (Throwable $e): void {
            $ref = self::log('Uncaught', $e);
            if (headers_sent()) {
                return;
            }
            http_response_code(500);
            header('Content-Type: text/html; charset=utf-8');
            echo self::page($ref);
        });
        register_shutdown_function(static function (): void {
            $err = error_get_last();
            if ($err !== null && in_array($err['type'], [E_ERROR, E_PARSE, E_CORE_ERROR, E_COMPILE_ERROR], true)) {
                self::log('Fatal: ' . $err['message'] . ' in ' . basename($err['file']) . ':' . $err['line']);
            }
        });
    }

    public static function page(string $ref): string
    {
        return '<!DOCTYPE html><html lang="en"><head><meta charset="UTF-8"><meta name="viewport" content="width=device-width, initial-scale=1">'
            . '<meta name="robots" content="noindex"><title>Something went wrong</title>'
            . '<style>body{font-family:system-ui,sans-serif;max-width:560px;margin:3rem auto;padding:0 1rem;line-height:1.5}'
            . 'code{background:#f0f0f0;padding:.1rem .4rem;border-radius:4px}@media(prefers-color-scheme:dark){body{background:#16181c;color:#e8e8e8}code{background:#2a2d33}}</style></head>'
            . '<body><h1>Something went wrong</h1><p>Sneeze hit an error and stopped. Your content is safe.</p>'
            . '<p>Reference: <code>' . htmlspecialchars($ref) . '</code></p>'
            . '<p>If you can sign in, Settings → Updates &amp; system shows the details for this reference. Otherwise open '
            . '<code>data/logs/error.log</code> on the server and look for it.</p>'
            . '<p><a href="javascript:location.reload()">Try again</a></p></body></html>';
    }
}
