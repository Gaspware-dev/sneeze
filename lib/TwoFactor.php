<?php

declare(strict_types=1);

/**
 * TOTP two-factor login (RFC 6238: SHA-1, 6 digits, 30 second steps, one step of clock drift either
 * way) and one-time recovery codes. Secrets are encrypted at rest with DeploySecrets. Pure PHP.
 */
final class TwoFactor
{
    public const RECOVERY_COUNT = 10;
    private const STEP = 30;
    private const DIGITS = 6;
    private const ALPHABET = 'ABCDEFGHIJKLMNOPQRSTUVWXYZ234567';

    public static function newSecret(): string
    {
        return self::base32Encode(random_bytes(20));
    }

    public static function code(string $secret, int $step): string
    {
        $key = self::base32Decode($secret);
        $hash = hash_hmac('sha1', pack('J', $step), $key, true);
        $offset = ord($hash[19]) & 0x0F;
        $bin = ((ord($hash[$offset]) & 0x7F) << 24)
            | (ord($hash[$offset + 1]) << 16)
            | (ord($hash[$offset + 2]) << 8)
            | ord($hash[$offset + 3]);
        return str_pad((string) ($bin % (10 ** self::DIGITS)), self::DIGITS, '0', STR_PAD_LEFT);
    }

    /**
     * The matching time step for a code, or null. Callers store the step and refuse any step at or
     * below it, so a code works once.
     */
    public static function matchStep(string $secret, string $code, ?int $now = null): ?int
    {
        $code = preg_replace('/\s+/', '', $code) ?? '';
        if (preg_match('/^\d{6}$/', $code) !== 1) {
            return null;
        }
        $current = intdiv($now ?? time(), self::STEP);
        for ($step = $current - 1; $step <= $current + 1; $step++) {
            if (hash_equals(self::code($secret, $step), $code)) {
                return $step;
            }
        }
        return null;
    }

    public static function uri(string $secret, string $account, string $issuer): string
    {
        $issuer = trim($issuer) !== '' ? trim($issuer) : 'Sneeze';
        return 'otpauth://totp/' . rawurlencode($issuer . ':' . $account)
            . '?secret=' . $secret . '&issuer=' . rawurlencode($issuer)
            . '&algorithm=SHA1&digits=' . self::DIGITS . '&period=' . self::STEP;
    }

    public static function seal(string $secret): string
    {
        return DeploySecrets::seal(['totp' => $secret]);
    }

    public static function open(?string $sealed): string
    {
        return $sealed === null || $sealed === '' ? '' : (DeploySecrets::open($sealed)['totp'] ?? '');
    }

    /** @return list<string> */
    public static function generateRecoveryCodes(): array
    {
        $codes = [];
        for ($i = 0; $i < self::RECOVERY_COUNT; $i++) {
            $raw = '';
            for ($j = 0; $j < 10; $j++) {
                $raw .= self::ALPHABET[random_int(0, 31)];
            }
            $codes[] = strtolower(substr($raw, 0, 5) . '-' . substr($raw, 5));
        }
        return $codes;
    }

    public static function hashRecoveryCode(string $code): string
    {
        return hash('sha256', self::normalizeRecoveryCode($code));
    }

    public static function normalizeRecoveryCode(string $code): string
    {
        return strtolower(preg_replace('/[\s-]+/', '', $code) ?? '');
    }

    public static function looksLikeRecoveryCode(string $code): bool
    {
        return preg_match('/^[a-z2-7]{10}$/', self::normalizeRecoveryCode($code)) === 1;
    }

    public static function base32Encode(string $bytes): string
    {
        $bits = '';
        foreach (str_split($bytes) as $c) {
            $bits .= str_pad(decbin(ord($c)), 8, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 5) as $chunk) {
            $out .= self::ALPHABET[bindec(str_pad($chunk, 5, '0'))];
        }
        return $out;
    }

    public static function base32Decode(string $text): string
    {
        $bits = '';
        foreach (str_split(strtoupper(rtrim($text, '='))) as $c) {
            $pos = strpos(self::ALPHABET, $c);
            if ($pos === false) {
                continue;
            }
            $bits .= str_pad(decbin($pos), 5, '0', STR_PAD_LEFT);
        }
        $out = '';
        foreach (str_split($bits, 8) as $byte) {
            if (strlen($byte) === 8) {
                $out .= chr(bindec($byte));
            }
        }
        return $out;
    }
}
