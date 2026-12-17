<?php

declare(strict_types=1);

/**
 * The visitor's address for rate limits and the activity log. REMOTE_ADDR is the only thing trusted, unless the
 * request comes from a proxy listed under trusted_proxies (IPs or CIDR ranges, for example a CDN or load
 * balancer), in which case the address it reports in X-Forwarded-For is used: the rightmost entry that is not
 * itself a trusted proxy. Without that setting a header can never change who the request is attributed to.
 */
final class ClientIp
{
    /** @return list<string> */
    public static function trusted(): array
    {
        $raw = Config::get(ConfigKeys::TRUSTED_PROXIES, []);
        $out = [];
        foreach (is_array($raw) ? $raw : [] as $entry) {
            $entry = trim((string) $entry);
            if (self::validEntry($entry)) {
                $out[] = $entry;
            }
        }
        return $out;
    }

    public static function validEntry(string $entry): bool
    {
        $parts = explode('/', $entry, 2);
        if (filter_var($parts[0], FILTER_VALIDATE_IP) === false) {
            return false;
        }
        if (isset($parts[1])) {
            $max = str_contains($parts[0], ':') ? 128 : 32;
            return ctype_digit($parts[1]) && (int) $parts[1] <= $max;
        }
        return true;
    }

    public static function get(): string
    {
        $remote = (string) ($_SERVER['REMOTE_ADDR'] ?? '');
        if ($remote === '') {
            return '0.0.0.0';
        }
        $trusted = self::trusted();
        $forwarded = (string) ($_SERVER['HTTP_X_FORWARDED_FOR'] ?? '');
        if ($trusted === [] || $forwarded === '' || !self::matches($remote, $trusted)) {
            return $remote;
        }
        $hops = array_reverse(array_map('trim', explode(',', $forwarded)));
        foreach ($hops as $hop) {
            if (filter_var($hop, FILTER_VALIDATE_IP) === false) {
                return $remote;
            }
            if (!self::matches($hop, $trusted)) {
                return $hop;
            }
        }
        return $remote;
    }

    /** @param list<string> $list */
    public static function matches(string $ip, array $list): bool
    {
        $bin = @inet_pton($ip);
        if ($bin === false) {
            return false;
        }
        foreach ($list as $entry) {
            [$net, $bits] = array_pad(explode('/', $entry, 2), 2, null);
            $netBin = @inet_pton((string) $net);
            if ($netBin === false || strlen($netBin) !== strlen($bin)) {
                continue;
            }
            $bits = $bits === null ? strlen($bin) * 8 : (int) $bits;
            $bytes = intdiv($bits, 8);
            if ($bytes > 0 && substr($bin, 0, $bytes) !== substr($netBin, 0, $bytes)) {
                continue;
            }
            $rest = $bits % 8;
            if ($rest === 0) {
                return true;
            }
            $mask = (0xFF << (8 - $rest)) & 0xFF;
            if ((ord($bin[$bytes]) & $mask) === (ord($netBin[$bytes]) & $mask)) {
                return true;
            }
        }
        return false;
    }
}
