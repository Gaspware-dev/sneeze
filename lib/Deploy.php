<?php

declare(strict_types=1);

/**
 * Deploy targets: the registry of target types (built in or added by plugins) and the saved
 * targets. Non-secret settings live in deploy_targets.config_json, secret settings are
 * encrypted by DeploySecrets and never leave the server: the studio only learns whether one is set.
 */
final class Deploy
{
    public const BUILTIN = [
        'ftp' => FtpDeployTarget::class,
        'sftp' => SftpDeployTarget::class,
        's3' => S3DeployTarget::class,
        'netlify' => NetlifyDeployTarget::class,
        'github' => GitHubDeployTarget::class,
    ];

    /** Target types that can receive scheduled backups. */
    public const BACKUP_TYPES = ['s3', 'sftp'];

    /** @var array<string, array{class: class-string<DeployTarget>, plugin: string}> */
    private static array $plugin = [];

    /** Add a target type from a plugin. Called by PluginApi::deployTarget(). */
    public static function registerType(string $pluginId, string $class): void
    {
        if (!class_exists($class) || !is_subclass_of($class, DeployTarget::class)) {
            throw new PluginException($class . ' must implement DeployTarget');
        }
        $type = (string) $class::describe()['type'];
        if (preg_match('/^[a-z][a-z0-9_-]{0,31}$/', $type) !== 1) {
            throw new PluginException('Deploy target type must be lowercase letters, digits, - or _');
        }
        if (isset(self::BUILTIN[$type]) || isset(self::$plugin[$type])) {
            throw new PluginException('Deploy target type ' . $type . ' is already taken');
        }
        self::$plugin[$type] = ['class' => $class, 'plugin' => $pluginId];
    }

    public static function forgetPlugin(string $pluginId): void
    {
        foreach (self::$plugin as $type => $entry) {
            if ($entry['plugin'] === $pluginId) {
                unset(self::$plugin[$type]);
            }
        }
    }

    /** Forget every plugin target type (Plugins::reboot() and reset() boot the plugins again). */
    public static function resetPlugins(): void
    {
        self::$plugin = [];
    }

    /** @return array<string, class-string<DeployTarget>> */
    public static function types(): array
    {
        $types = self::BUILTIN;
        foreach (self::$plugin as $type => $entry) {
            $types[$type] = $entry['class'];
        }
        return $types;
    }

    /** @return list<array{type: string, class: string, owner: string}> built-in and plugin target types */
    public static function registry(): array
    {
        $out = [];
        foreach (self::BUILTIN as $type => $class) {
            $out[] = ['type' => $type, 'class' => $class, 'owner' => 'core'];
        }
        foreach (self::$plugin as $type => $entry) {
            $out[] = ['type' => $type, 'class' => $entry['class'], 'owner' => $entry['plugin']];
        }
        return $out;
    }

    /** @return list<array<string, mixed>> */
    public static function typeCatalog(): array
    {
        $out = [];
        foreach (self::types() as $class) {
            $describe = $class::describe();
            foreach ($describe['fields'] as &$field) {
                if (($field['type'] ?? '') === 'secret') {
                    $field['secret'] = true;
                }
            }
            unset($field);
            $out[] = $describe;
        }
        return $out;
    }

    /** @return list<array<string, mixed>> targets as the studio sees them: no secret values */
    public static function all(string $purpose = 'site'): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM deploy_targets WHERE purpose = ? ORDER BY id');
        $stmt->execute([$purpose]);
        return array_map([self::class, 'present'], $stmt->fetchAll());
    }

    /** @return array<string, mixed> */
    public static function get(int $id): array
    {
        return self::present(self::row($id));
    }

    /**
     * Create (id null) or update a target. A secret left blank keeps its stored value.
     *
     * @param array<string, mixed> $body type, name, enabled, auto, config
     * @return array<string, mixed>
     */
    public static function save(array $body, ?int $id): array
    {
        $existing = $id !== null ? self::row($id) : null;
        $type = $existing !== null ? (string) $existing['type'] : (string) ($body['type'] ?? '');
        $class = self::class($type);
        $name = trim((string) preg_replace('/\s+/u', ' ', (string) ($body['name'] ?? '')));
        if ($name === '') {
            $name = (string) $class::describe()['label'];
        }
        if (mb_strlen($name) > 80) {
            throw new InvalidArgumentException('Name can be at most 80 characters');
        }
        $stored = $existing !== null ? self::config($existing) : [];
        $input = is_array($body['config'] ?? null) ? $body['config'] : [];
        $plain = [];
        $secret = [];
        foreach ($class::describe()['fields'] as $field) {
            $key = (string) $field['key'];
            $isSecret = !empty($field['secret']) || ($field['type'] ?? '') === 'secret';
            $value = array_key_exists($key, $input) ? $input[$key] : null;
            if ($isSecret) {
                $text = is_scalar($value) ? (string) $value : '';
                if ($text === '' && isset($stored[$key])) {
                    $text = (string) $stored[$key];
                }
                if ($text === '' && !empty($field['required'])) {
                    throw new InvalidArgumentException($field['label'] . ' is required');
                }
                if ($text !== '') {
                    $secret[$key] = $text;
                }
                continue;
            }
            $plain[$key] = self::coerce($field, $value);
        }
        $purpose = $existing !== null ? (string) $existing['purpose'] : (($body['purpose'] ?? '') === 'backup' ? 'backup' : 'site');
        if ($purpose === 'backup' && !in_array($type, self::BACKUP_TYPES, true)) {
            throw new InvalidArgumentException('Backups can be sent to S3 or SFTP');
        }
        $enabled = !array_key_exists('enabled', $body) || !empty($body['enabled']) ? 1 : 0;
        $auto = !empty($body['auto']) ? 1 : 0;
        $pdo = Database::pdo();
        $sealed = DeploySecrets::seal($secret);
        $json = Json::encode($plain);
        if ($id === null) {
            $pdo->prepare('INSERT INTO deploy_targets (type, name, enabled, auto, config_json, secrets_enc, purpose) VALUES (?, ?, ?, ?, ?, ?, ?)')
                ->execute([$type, $name, $enabled, $auto, $json, $sealed, $purpose]);
            $id = (int) $pdo->lastInsertId();
        } else {
            $pdo->prepare('UPDATE deploy_targets SET name = ?, enabled = ?, auto = ?, config_json = ?, secrets_enc = ? WHERE id = ?')
                ->execute([$name, $enabled, $auto, $json, $sealed, $id]);
            // A different folder or bucket needs a full upload, so forget what the old settings had.
            if (self::destinationChanged($class, $stored, $plain)) {
                $pdo->prepare('DELETE FROM deploy_files WHERE target_id = ?')->execute([$id]);
            }
        }
        return self::get($id);
    }

    public static function remove(int $id): void
    {
        self::row($id);
        $pdo = Database::pdo();
        $pdo->prepare('DELETE FROM deploy_files WHERE target_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM deploy_targets WHERE id = ?')->execute([$id]);
        $schedule = BackupSchedule::settings();
        if ($schedule['target_id'] === $id) {
            Config::set(ConfigKeys::BACKUP_SCHEDULE, ['frequency' => $schedule['frequency'], 'keep' => $schedule['keep'], 'target_id' => null]);
            Config::save();
        }
    }

    /**
     * Build a target. $override replaces saved values (used by the test button before saving);
     * a blank secret in it falls back to the saved one.
     *
     * @param array<string, mixed>|null $override
     */
    public static function instance(?int $id, ?array $override = null, ?string $type = null): DeployTarget
    {
        $row = $id !== null ? self::row($id) : null;
        $type = $row !== null ? (string) $row['type'] : (string) $type;
        $class = self::class($type);
        $config = $row !== null ? self::config($row) : [];
        $secretKeys = [];
        foreach ($class::describe()['fields'] as $field) {
            if (!empty($field['secret']) || ($field['type'] ?? '') === 'secret') {
                $secretKeys[$field['key']] = true;
            }
        }
        foreach ($override ?? [] as $key => $value) {
            if (isset($secretKeys[$key]) && ($value === '' || $value === null)) {
                continue;
            }
            $config[$key] = $value;
        }
        foreach ($class::describe()['fields'] as $field) {
            if (!array_key_exists($field['key'], $config) && array_key_exists('default', $field)) {
                $config[$field['key']] = $field['default'];
            }
        }
        return new $class($config);
    }

    /**
     * Saved settings with secrets decrypted. Only server code may call this.
     *
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function config(array $row): array
    {
        $plain = json_decode((string) ($row['config_json'] ?? ''), true);
        return (is_array($plain) ? $plain : []) + DeploySecrets::open((string) ($row['secrets_enc'] ?? ''));
    }

    /**
     * Strip secret values from a message before it is logged or shown.
     *
     * @param array<string, mixed> $row
     */
    public static function redact(string $message, array $row): string
    {
        foreach (DeploySecrets::open((string) ($row['secrets_enc'] ?? '')) as $secret) {
            if (strlen($secret) >= 4) {
                $message = str_replace([$secret, rawurlencode($secret)], '***', $message);
            }
        }
        return $message;
    }

    /** @return array<string, mixed> */
    public static function row(int $id): array
    {
        $stmt = Database::pdo()->prepare('SELECT * FROM deploy_targets WHERE id = ?');
        $stmt->execute([$id]);
        $row = $stmt->fetch();
        if (!$row) {
            throw new InvalidArgumentException('Deploy target not found');
        }
        return $row;
    }

    /** @return class-string<DeployTarget> */
    public static function class(string $type): string
    {
        $types = self::types();
        if (!isset($types[$type])) {
            throw new InvalidArgumentException('Unknown deploy target type: ' . $type);
        }
        return $types[$type];
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function present(array $row): array
    {
        $type = (string) $row['type'];
        $known = isset(self::types()[$type]);
        $config = [];
        $secretsSet = [];
        if ($known) {
            $all = self::config($row);
            foreach (self::class($type)::describe()['fields'] as $field) {
                $key = (string) $field['key'];
                if (!empty($field['secret']) || ($field['type'] ?? '') === 'secret') {
                    $secretsSet[$key] = isset($all[$key]) && $all[$key] !== '';
                } elseif (array_key_exists($key, $all)) {
                    $config[$key] = $all[$key];
                }
            }
        }
        $files = Database::pdo()->prepare('SELECT COUNT(*) FROM deploy_files WHERE target_id = ?');
        $files->execute([(int) $row['id']]);
        return [
            'id' => (int) $row['id'],
            'type' => $type,
            'type_available' => $known,
            'name' => (string) $row['name'],
            'enabled' => (bool) $row['enabled'],
            'auto' => (bool) $row['auto'],
            'purpose' => (string) $row['purpose'],
            'config' => $config,
            'secrets_set' => $secretsSet,
            'files_deployed' => (int) $files->fetchColumn(),
            'last_run' => Deployer::lastRun((int) $row['id']),
        ];
    }

    /** @param array<string, mixed> $field */
    private static function coerce(array $field, mixed $value): mixed
    {
        $label = (string) $field['label'];
        $type = (string) ($field['type'] ?? 'text');
        if ($type === 'checkbox') {
            return $value === null ? (bool) ($field['default'] ?? false) : filter_var($value, FILTER_VALIDATE_BOOLEAN);
        }
        if ($value === null || $value === '') {
            if (!empty($field['required']) && !array_key_exists('default', $field)) {
                throw new InvalidArgumentException($label . ' is required');
            }
            return $field['default'] ?? ($type === 'number' ? null : '');
        }
        if (!is_scalar($value)) {
            throw new InvalidArgumentException($label . ' must be text');
        }
        if ($type === 'number') {
            if (!is_numeric($value)) {
                throw new InvalidArgumentException($label . ' must be a number');
            }
            return (int) $value;
        }
        $text = trim((string) $value);
        if (mb_strlen($text) > 2000) {
            throw new InvalidArgumentException($label . ' is too long');
        }
        if ($type === 'select') {
            $allowed = array_map(
                static fn ($o): string => is_array($o) ? (string) $o['value'] : (string) $o,
                (array) ($field['options'] ?? [])
            );
            if (!in_array($text, $allowed, true)) {
                throw new InvalidArgumentException($label . ' has an unknown option');
            }
        }
        if (!empty($field['required']) && $text === '') {
            throw new InvalidArgumentException($label . ' is required');
        }
        return $text;
    }

    /**
     * True when the saved destination (anything but credentials) changed.
     *
     * @param array<string, mixed> $before
     * @param array<string, mixed> $after
     */
    private static function destinationChanged(string $class, array $before, array $after): bool
    {
        foreach ($class::describe()['fields'] as $field) {
            $key = (string) $field['key'];
            if (!empty($field['secret']) || in_array($field['type'] ?? '', ['secret', 'checkbox'], true) || in_array($key, ['username', 'cache_control', 'message'], true)) {
                continue;
            }
            if (($before[$key] ?? null) !== ($after[$key] ?? null)) {
                return true;
            }
        }
        return false;
    }
}
