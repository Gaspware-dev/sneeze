<?php

declare(strict_types=1);

/** FTP, with optional TLS (explicit FTPS or implicit FTPS). */
final class FtpDeployTarget extends CurlDeployTarget
{
    public static function describe(): array
    {
        return [
            'type' => 'ftp',
            'label' => 'FTP / FTPS',
            'summary' => 'Uploads changed files to a folder on an FTP server and deletes removed ones. Use TLS when the server offers it.',
            'incremental' => true,
            'fields' => [
                ['key' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true, 'help' => 'For example ftp.example.com'],
                ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 21],
                ['key' => 'security', 'label' => 'Encryption', 'type' => 'select', 'default' => 'explicit', 'options' => [
                    ['value' => 'explicit', 'label' => 'FTPS, explicit TLS (recommended)'],
                    ['value' => 'implicit', 'label' => 'FTPS, implicit TLS (usually port 990)'],
                    ['value' => 'none', 'label' => 'None (plain FTP, password sent in the clear)'],
                ]],
                ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
                ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'required' => true],
                ['key' => 'remote_path', 'label' => 'Remote folder', 'type' => 'text', 'default' => '/public_html', 'help' => 'Where the site goes. Starting with / is an absolute path, otherwise it is relative to the login folder.'],
            ],
        ];
    }

    protected function scheme(): string
    {
        return ($this->c['security'] ?? 'explicit') === 'implicit' ? 'ftps' : 'ftp';
    }

    protected function defaultPort(): int
    {
        return $this->scheme() === 'ftps' ? 990 : 21;
    }

    protected function curlOptions(): array
    {
        $opts = ['CURLOPT_FTP_RESPONSE_TIMEOUT' => 60];
        if (($this->c['security'] ?? 'explicit') === 'explicit') {
            $opts['CURLOPT_USE_SSL'] = defined('CURLUSESSL_ALL') ? CURLUSESSL_ALL : 3;
        }
        return $opts;
    }

    protected function deleteCommand(string $remoteFile): string
    {
        return 'DELE ' . $remoteFile;
    }
}
