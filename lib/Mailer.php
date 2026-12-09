<?php

declare(strict_types=1);

/**
 * Plain transactional email for plugins (PluginApi::mail), sent with PHP's mail() like the form notification.
 * It is meant for a few messages a person needs (a comment to approve, a draft link, a sign-up confirmation),
 * not for newsletters: a plugin sends those through a mail provider with http(). The From address is always
 * noreply@ the site's host, so a plugin cannot pose as someone else. Each plugin may send MAX_PER_DAY a day.
 * Tests replace $transport.
 */
final class Mailer
{
    public const MAX_PER_DAY = 100;
    public const MAX_RECIPIENTS = 10;

    /** @var (callable(string, string, string, string): bool)|null fn(to, subject, body, headers) */
    public static $transport = null;

    /**
     * @param string|list<string> $to
     * @param array{reply_to?: string, from_name?: string} $opts
     */
    public static function send(string $pluginId, string|array $to, string $subject, string $html, string $text = '', array $opts = []): bool
    {
        $recipients = array_values(array_unique(array_map('trim', is_array($to) ? $to : [$to])));
        if ($recipients === [] || count($recipients) > self::MAX_RECIPIENTS) {
            throw new PluginException('mail() takes one to ' . self::MAX_RECIPIENTS . ' recipients');
        }
        foreach ($recipients as $address) {
            if (!self::validAddress($address)) {
                throw new PluginException('Not a valid email address: ' . $address);
            }
        }
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        if ($subject === '' || mb_strlen($subject) > 200) {
            throw new PluginException('The subject is required and at most 200 characters');
        }
        if (trim($html) === '' && trim($text) === '') {
            throw new PluginException('The message is empty');
        }
        if (strlen($html) + strlen($text) > 200000) {
            throw new PluginException('The message is too large');
        }
        $replyTo = trim((string) ($opts['reply_to'] ?? ''));
        if ($replyTo !== '' && !self::validAddress($replyTo)) {
            throw new PluginException('reply_to is not a valid email address');
        }
        $name = trim((string) preg_replace('/[\r\n"<>]+/', ' ', (string) ($opts['from_name'] ?? Config::get(ConfigKeys::SITE_TITLE, 'Sneeze'))));
        $sent = (float) (PluginUsage::totals($pluginId, 'day')['mail.sent'] ?? 0);
        if ($sent + count($recipients) > self::MAX_PER_DAY) {
            throw new PluginException('This plugin has reached its limit of ' . self::MAX_PER_DAY . ' emails a day');
        }

        $host = preg_replace('/[^a-z0-9.-]/i', '', (string) ($_SERVER['HTTP_HOST'] ?? parse_url(Config::sneezeOrigin(), PHP_URL_HOST) ?: 'localhost')) ?: 'localhost';
        $host = preg_replace('/:\d+$/', '', $host) ?: 'localhost';
        $headers = ['MIME-Version: 1.0', 'From: ' . self::encodeName($name) . ' <noreply@' . $host . '>'];
        if ($replyTo !== '') {
            $headers[] = 'Reply-To: ' . $replyTo;
        }
        if (trim($html) !== '' && trim($text) !== '') {
            $boundary = 'sneeze-' . bin2hex(random_bytes(8));
            $headers[] = 'Content-Type: multipart/alternative; boundary="' . $boundary . '"';
            $body = "--{$boundary}\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $text
                . "\r\n--{$boundary}\r\nContent-Type: text/html; charset=utf-8\r\nContent-Transfer-Encoding: 8bit\r\n\r\n" . $html
                . "\r\n--{$boundary}--\r\n";
        } elseif (trim($html) !== '') {
            $headers[] = 'Content-Type: text/html; charset=utf-8';
            $body = $html;
        } else {
            $headers[] = 'Content-Type: text/plain; charset=utf-8';
            $body = $text;
        }
        $encodedSubject = mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n");
        $ok = true;
        foreach ($recipients as $address) {
            $one = self::$transport !== null
                ? (bool) (self::$transport)($address, $subject, $body, implode("\r\n", $headers))
                : @mail($address, $encodedSubject, $body, implode("\r\n", $headers));
            $ok = $one && $ok;
            if ($one) {
                PluginUsage::record($pluginId, 'mail.sent', 1);
            }
        }
        return $ok;
    }

    /**
     * A message from Sneeze itself (a password reset link), plain text, one recipient. Not counted against
     * any plugin. Returns false when the mail system refused it.
     */
    public static function sendSystem(string $to, string $subject, string $text): bool
    {
        if (!self::validAddress($to)) {
            return false;
        }
        $name = trim((string) preg_replace('/[\r\n"<>]+/', ' ', (string) Config::get(ConfigKeys::SITE_TITLE, 'Sneeze')));
        $host = preg_replace('/[^a-z0-9.-]/i', '', (string) (parse_url((string) Config::get(ConfigKeys::ADMIN_ORIGIN, ''), PHP_URL_HOST) ?: ($_SERVER['HTTP_HOST'] ?? 'localhost'))) ?: 'localhost';
        $host = preg_replace('/:\d+$/', '', $host) ?: 'localhost';
        $headers = implode("\r\n", [
            'MIME-Version: 1.0',
            'From: ' . self::encodeName($name) . ' <noreply@' . $host . '>',
            'Content-Type: text/plain; charset=utf-8',
        ]);
        $subject = trim((string) preg_replace('/[\r\n]+/', ' ', $subject));
        return self::$transport !== null
            ? (bool) (self::$transport)($to, $subject, $text, $headers)
            : @mail($to, mb_encode_mimeheader($subject, 'UTF-8', 'B', "\r\n"), $text, $headers);
    }

    private static function validAddress(string $address): bool
    {
        return strlen($address) <= 254 && filter_var($address, FILTER_VALIDATE_EMAIL) !== false && !preg_match('/[\r\n,;<>]/', $address);
    }

    private static function encodeName(string $name): string
    {
        return $name === '' ? 'Sneeze' : (preg_match('/^[\x20-\x7e]+$/', $name) === 1 ? '"' . $name . '"' : mb_encode_mimeheader($name, 'UTF-8', 'B', "\r\n"));
    }
}
