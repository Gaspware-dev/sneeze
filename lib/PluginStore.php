<?php

declare(strict_types=1);

/**
 * Tables a plugin owns, for records that are not pages: subscribers, webmentions, view counters, import maps.
 * Pages, their history, languages and redirects already live in core, and a handful of values fits in options();
 * this is for records you list, filter, count and update one at a time.
 *
 * A table is created by PluginApi::schema() and named plug_{plugin id}_{name} in the Sneeze database, so a plugin
 * cannot reach core tables or another plugin's. Every table has id (integer, assigned), created_at and updated_at
 * (UTC, kept by Sneeze). schema() only ever adds tables, columns and indexes, so running it on every boot is safe.
 * The tables are dropped when the plugin is uninstalled, not when it is disabled.
 */
final class PluginStore
{
    public const MAX_TABLES = 20;
    public const MAX_COLUMNS = 40;

    /** column type => SQLite type */
    private const TYPES = ['text' => 'TEXT', 'int' => 'INTEGER', 'real' => 'REAL', 'bool' => 'INTEGER', 'datetime' => 'TEXT', 'json' => 'TEXT'];

    private const RESERVED = ['id', 'created_at', 'updated_at'];

    public static function tableName(string $pluginId, string $name): string
    {
        self::assertName($name, 'Table name');
        return 'plug_' . str_replace('-', '_', $pluginId) . '_' . $name;
    }

    /**
     * Create the table or add what it is missing.
     *
     * @param array<string, string|array<string, mixed>> $columns column => "type [unique] [index] [default x]" or
     *        {type, unique?, index?, default?}. Types: text, int, real, bool, datetime (UTC "Y-m-d H:i:s"), json.
     * @param array{indexes?: list<list<string>>} $options indexes: extra indexes over several columns
     * @return array<string, array<string, mixed>> the columns as stored, with id, created_at and updated_at
     */
    public static function schema(string $pluginId, string $name, array $columns, array $options = []): array
    {
        $table = self::tableName($pluginId, $name);
        $pdo = Database::pdo();
        $specs = [];
        foreach ($columns as $column => $spec) {
            $column = (string) $column;
            self::assertName($column, 'Column name');
            if (in_array($column, self::RESERVED, true)) {
                throw new PluginException('Column ' . $column . ' is kept by Sneeze');
            }
            $specs[$column] = self::parseColumn($column, $spec);
        }
        if (count($specs) > self::MAX_COLUMNS) {
            throw new PluginException('A table can have at most ' . self::MAX_COLUMNS . ' columns');
        }

        $existing = self::existingTables($pluginId);
        if (!in_array($table, $existing, true) && count($existing) >= self::MAX_TABLES) {
            throw new PluginException('A plugin can have at most ' . self::MAX_TABLES . ' tables');
        }
        $pdo->exec('CREATE TABLE IF NOT EXISTS ' . self::q($table) . ' (id INTEGER PRIMARY KEY AUTOINCREMENT, created_at TEXT NOT NULL DEFAULT (datetime(\'now\')), updated_at TEXT NOT NULL DEFAULT (datetime(\'now\')))');
        $have = self::columns($table);
        foreach ($specs as $column => $spec) {
            if (isset($have[$column])) {
                if ($have[$column]['type'] !== $spec['type']) {
                    throw new PluginException('Column ' . $column . ' is already ' . $have[$column]['type'] . '; schema() only adds columns');
                }
                continue;
            }
            $sql = 'ALTER TABLE ' . self::q($table) . ' ADD COLUMN ' . self::q($column) . ' ' . self::TYPES[$spec['type']];
            if ($spec['default'] !== null) {
                $sql .= ' DEFAULT ' . self::literal($spec['default'], $spec['type']);
            }
            $pdo->exec($sql);
        }
        self::rememberTypes($table, $specs);
        $have = self::columns($table);
        foreach ($specs as $column => $spec) {
            if ($spec['unique'] || $spec['index']) {
                $pdo->exec('CREATE ' . ($spec['unique'] ? 'UNIQUE ' : '') . 'INDEX IF NOT EXISTS ' . self::q($table . '_' . $column . ($spec['unique'] ? '_u' : '_i'))
                    . ' ON ' . self::q($table) . ' (' . self::q($column) . ')');
            }
        }
        foreach ((array) ($options['indexes'] ?? []) as $n => $cols) {
            if (!is_array($cols) || $cols === [] || count($cols) > 4) {
                throw new PluginException('An index lists one to four columns');
            }
            foreach ($cols as $c) {
                if (!is_string($c) || !isset($have[$c])) {
                    throw new PluginException('Index column ' . (is_string($c) ? $c : '?') . ' is not in the table');
                }
            }
            $pdo->exec('CREATE INDEX IF NOT EXISTS ' . self::q($table . '_x_' . implode('_', $cols)) . ' ON ' . self::q($table)
                . ' (' . implode(', ', array_map([self::class, 'q'], $cols)) . ')');
        }
        return self::columns($table);
    }

    /** @return array<string, array<string, mixed>> column => {type, ...}, read from the database */
    public static function columns(string $table): array
    {
        $out = [];
        foreach (Database::pdo()->query('PRAGMA table_info(' . self::q($table) . ')')->fetchAll() as $row) {
            $name = (string) $row['name'];
            $declared = strtoupper((string) $row['type']);
            $out[$name] = ['name' => $name, 'type' => self::typeOfColumn($table, $name, $declared)];
        }
        return $out;
    }

    /**
     * SQLite keeps one storage type per column, so bool, datetime and json are told apart by the note schema()
     * leaves in plugin_store_columns.
     */
    private static function typeOfColumn(string $table, string $column, string $declared): string
    {
        if (in_array($column, self::RESERVED, true)) {
            return $column === 'id' ? 'int' : 'datetime';
        }
        $stmt = Database::pdo()->prepare('SELECT type FROM plugin_store_columns WHERE table_name = ? AND column_name = ?');
        $stmt->execute([$table, $column]);
        $type = $stmt->fetchColumn();
        if (is_string($type)) {
            return $type;
        }
        return match ($declared) {
            'INTEGER' => 'int',
            'REAL' => 'real',
            default => 'text',
        };
    }

    public static function ensureTable(PDO $pdo): void
    {
        $pdo->exec(<<<'SQL'
CREATE TABLE IF NOT EXISTS plugin_store_columns (
    table_name TEXT NOT NULL,
    column_name TEXT NOT NULL,
    type TEXT NOT NULL,
    PRIMARY KEY (table_name, column_name)
)
SQL);
    }

    /** @return list<string> */
    public static function existingTables(string $pluginId): array
    {
        $prefix = 'plug_' . str_replace('-', '_', $pluginId) . '_';
        $stmt = Database::pdo()->prepare("SELECT name FROM sqlite_master WHERE type = 'table' AND substr(name, 1, ?) = ? ORDER BY name");
        $stmt->execute([strlen($prefix), $prefix]);
        return array_values(array_filter(
            array_map('strval', $stmt->fetchAll(PDO::FETCH_COLUMN)),
            static fn (string $t): bool => preg_match('/^[a-z0-9_]+$/', substr($t, strlen($prefix))) === 1
        ));
    }

    public static function drop(string $pluginId, string $name): void
    {
        $table = self::tableName($pluginId, $name);
        $pdo = Database::pdo();
        $pdo->exec('DROP TABLE IF EXISTS ' . self::q($table));
        $pdo->prepare('DELETE FROM plugin_store_columns WHERE table_name = ?')->execute([$table]);
    }

    /** Drop every table of a plugin. Called on uninstall. */
    public static function dropAll(string $pluginId): void
    {
        $pdo = Database::pdo();
        foreach (self::existingTables($pluginId) as $table) {
            $pdo->exec('DROP TABLE IF EXISTS ' . self::q($table));
            $pdo->prepare('DELETE FROM plugin_store_columns WHERE table_name = ?')->execute([$table]);
        }
    }

    /** Run a function in a transaction. Nested calls join the outer one. */
    public static function transaction(callable $fn): mixed
    {
        $pdo = Database::pdo();
        if ($pdo->inTransaction()) {
            return $fn();
        }
        $pdo->beginTransaction();
        try {
            $result = $fn();
            $pdo->commit();
            return $result;
        } catch (Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /**
     * @param string|array<string, mixed> $spec
     * @return array{type: string, unique: bool, index: bool, default: mixed}
     */
    private static function parseColumn(string $column, string|array $spec): array
    {
        $out = ['type' => '', 'unique' => false, 'index' => false, 'default' => null];
        if (is_array($spec)) {
            $out['type'] = (string) ($spec['type'] ?? '');
            $out['unique'] = !empty($spec['unique']);
            $out['index'] = !empty($spec['index']);
            $out['default'] = $spec['default'] ?? null;
        } else {
            $words = preg_split('/\s+/', trim($spec)) ?: [];
            $out['type'] = strtolower((string) array_shift($words));
            while ($words !== []) {
                $word = strtolower((string) array_shift($words));
                if ($word === 'unique') {
                    $out['unique'] = true;
                } elseif ($word === 'index') {
                    $out['index'] = true;
                } elseif ($word === 'default' && $words !== []) {
                    $out['default'] = array_shift($words);
                } else {
                    throw new PluginException('Column ' . $column . ': unknown word "' . $word . '"');
                }
            }
        }
        if (!isset(self::TYPES[$out['type']])) {
            throw new PluginException('Column ' . $column . ' type must be one of ' . implode(', ', array_keys(self::TYPES)));
        }
        if ($out['default'] !== null && $out['type'] === 'json') {
            throw new PluginException('A json column has no default');
        }
        return $out;
    }

    private static function literal(mixed $value, string $type): string
    {
        return match ($type) {
            'int', 'bool' => (string) (is_bool($value) ? (int) $value : (int) $value),
            'real' => (string) (float) $value,
            default => "'" . str_replace("'", "''", (string) $value) . "'",
        };
    }

    public static function q(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    private static function assertName(string $name, string $what): void
    {
        if (preg_match('/^[a-z][a-z0-9_]{0,40}$/', $name) !== 1) {
            throw new PluginException($what . ' is lowercase letters, digits and _, starting with a letter');
        }
    }

    /** Remember the logical type of columns SQLite cannot tell apart (bool, datetime, json). */
    public static function rememberTypes(string $table, array $specs): void
    {
        $stmt = Database::pdo()->prepare('INSERT OR REPLACE INTO plugin_store_columns (table_name, column_name, type) VALUES (?, ?, ?)');
        foreach ($specs as $column => $spec) {
            $stmt->execute([$table, $column, $spec['type']]);
        }
    }
}
