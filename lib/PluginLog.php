<?php

declare(strict_types=1);

/**
 * A plugin's lines in Settings → Activity (API 7, PluginApi::log()). Sneeze also writes one when a listener of the
 * plugin throws, so that is no longer silent.
 */
final class PluginLog
{
    public const LEVELS = ['info', 'warning', 'error'];

    /** @var array<string, true> lines already written in this request */
    private static array $seen = [];

    /** @param array<string, mixed> $context */
    public static function write(string $pluginId, string $level, string $message, array $context = []): void
    {
        $level = in_array($level, self::LEVELS, true) ? $level : 'info';
        $message = mb_substr(trim($message), 0, 500);
        if ($message === '') {
            return;
        }
        $key = $pluginId . '|' . $level . '|' . $message;
        if (isset(self::$seen[$key])) {
            return;
        }
        self::$seen[$key] = true;
        $details = ['label' => mb_substr($level . ': ' . $message, 0, 200), 'level' => $level];
        if ($context !== []) {
            $json = json_encode($context, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
            if (is_string($json) && strlen($json) <= 2000) {
                $details['context'] = $context;
            }
        }
        try {
            $user = Auth::user();
            Auth::audit($user ? (int) $user['id'] : 0, $pluginId . '.log', $message, $details);
        } catch (Throwable) {
            // Logging must never break the request it describes.
        }
    }

    /**
     * Deprecation notice (docs/PLUGIN-API-POLICY.md): once per plugin and request, it never changes the result.
     * Call it from a deprecated PluginApi method, naming the replacement.
     */
    public static function deprecated(string $pluginId, string $item, string $replacement): void
    {
        self::write($pluginId, 'warning', $item . ' is deprecated, use ' . $replacement, ['deprecated' => $item, 'use' => $replacement]);
    }

    public static function reset(): void
    {
        self::$seen = [];
    }
}
