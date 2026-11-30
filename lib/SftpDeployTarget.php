<?php

declare(strict_types=1);

/** SFTP (SSH file transfer) with a password or a private key. Needs curl built with libssh2. */
final class SftpDeployTarget extends CurlDeployTarget
{
    public static function describe(): array
    {
        return [
            'type' => 'sftp',
            'label' => 'SFTP',
            'summary' => 'Uploads changed files over SSH and deletes removed ones. Sign in with a password or a private key.',
            'incremental' => true,
            'fields' => [
                ['key' => 'host', 'label' => 'Host', 'type' => 'text', 'required' => true, 'help' => 'For example example.com'],
                ['key' => 'port', 'label' => 'Port', 'type' => 'number', 'default' => 22],
                ['key' => 'username', 'label' => 'User name', 'type' => 'text', 'required' => true],
                ['key' => 'password', 'label' => 'Password', 'type' => 'secret', 'help' => 'Leave empty when you use a private key. With a key that has a passphrase, enter the passphrase here.'],
                ['key' => 'private_key', 'label' => 'Private key', 'type' => 'textarea', 'secret' => true, 'help' => 'Optional. Paste the whole key, including the BEGIN and END lines.'],
                ['key' => 'host_key_md5', 'label' => 'Host key fingerprint (MD5)', 'type' => 'text', 'help' => 'Optional. 32 hex characters. When set, Sneeze refuses a server whose key does not match.'],
                ['key' => 'remote_path', 'label' => 'Remote folder', 'type' => 'text', 'default' => 'www', 'help' => 'Where the site goes. Starting with / is an absolute path, otherwise it is relative to the home folder.'],
            ],
        ];
    }

    protected function scheme(): string
    {
        return 'sftp';
    }

    protected function defaultPort(): int
    {
        return 22;
    }

    protected function curlOptions(): array
    {
        $hasKey = trim((string) ($this->c['private_key'] ?? '')) !== '';
        $opts = [];
        if ($hasKey) {
            $opts['CURLOPT_SSH_AUTH_TYPES'] = defined('CURLSSH_AUTH_PUBLICKEY') ? CURLSSH_AUTH_PUBLICKEY : 1;
            $opts['CURLOPT_SSH_PRIVATE_KEYFILE'] = $this->keyFile();
        } else {
            $opts['CURLOPT_SSH_AUTH_TYPES'] = defined('CURLSSH_AUTH_PASSWORD') ? CURLSSH_AUTH_PASSWORD : 2;
        }
        $fingerprint = strtolower(preg_replace('/[^0-9a-fA-F]/', '', (string) ($this->c['host_key_md5'] ?? '')) ?? '');
        if (strlen($fingerprint) === 32) {
            $opts['CURLOPT_SSH_HOST_PUBLIC_KEY_MD5'] = $fingerprint;
        }
        return $opts;
    }

    protected function deleteCommand(string $remoteFile): string
    {
        return 'rm ' . $remoteFile;
    }
}
