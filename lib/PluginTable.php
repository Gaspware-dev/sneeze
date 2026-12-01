<?php

declare(strict_types=1);

/**
 * One table made with PluginApi::schema(), and the queries a plugin runs on it. where(), orderBy(), limit() and
 * offset() return a changed copy, so a query can be built up and reused:
 *
 *     $posts = $api->table('subscribers');
 *     $posts->insert(['email' => 'a@example.com', 'status' => 'pending']);
 *     $posts->where(['status' => 'confirmed'])->orderBy('created_at', 'desc')->limit(50)->get();
 *     $posts->where(['email' => 'a@example.com'])->update(['status' => 'confirmed']);
 *
 * where() takes column => value for equality, "column op" => value for = != < <= > >= like, null for IS NULL
 * and a list for IN. Values are always bound as parameters. Reads need site.read, writes site.write.
 */
final class PluginTable
{
    private const OPS = ['=', '!=', '<', '<=', '>', '>=', 'like'];
    private const MAX_LIMIT = 1000;

    /** @var array<string, array<string, mixed>> */
    private array $columns;

    /** @var list<array{string, string, mixed}> */
    private array $where = [];
    private ?string $orderBy = null;
    private string $direction = 'ASC';
    private ?int $limit = null;
    private int $offset = 0;

    /**
     * @param callable(string): void $require checks a capability or throws
     */
    public function __construct(private string $table, private $require)
    {
        $this->columns = PluginStore::columns($table);
        if (!isset($this->columns['id'])) {
            throw new PluginException('Table does not exist. Create it with schema() first.');
        }
    }

    /** @param array<string, mixed> $conditions */
    public function where(array $conditions): self
    {
        $copy = clone $this;
        foreach ($conditions as $key => $value) {
            $key = trim((string) $key);
            $op = '=';
            if (preg_match('/^([a-z][a-z0-9_]*)\s+(=|!=|<=|>=|<|>|like)$/i', $key, $m) === 1) {
                $key = $m[1];
                $op = strtolower($m[2]);
            }
            $this->assertColumn($key);
            if (is_array($value)) {
                if ($op !== '=' && $op !== '!=') {
                    throw new PluginException('A list can only be used with = or !=');
                }
                if ($value === []) {
                    $copy->where[] = ['0', '=', 1];
                    continue;
                }
            } elseif ($value === null && !in_array($op, ['=', '!='], true)) {
                throw new PluginException('null can only be used with = or !=');
            }
            $copy->where[] = [$key, $op, $value];
        }
        return $copy;
    }

    public function orderBy(string $column, string $direction = 'asc'): self
    {
        $this->assertColumn($column);
        $copy = clone $this;
        $copy->orderBy = $column;
        $copy->direction = strtolower($direction) === 'desc' ? 'DESC' : 'ASC';
        return $copy;
    }

    public function limit(int $limit): self
    {
        $copy = clone $this;
        $copy->limit = max(1, min(self::MAX_LIMIT, $limit));
        return $copy;
    }

    public function offset(int $offset): self
    {
        $copy = clone $this;
        $copy->offset = max(0, $offset);
        return $copy;
    }

    /** @return list<array<string, mixed>> */
    public function get(): array
    {
        ($this->require)('site.read');
        [$where, $params] = $this->compileWhere();
        $order = $this->orderBy !== null ? PluginStore::q($this->orderBy) . ' ' . $this->direction . ', id ' . $this->direction : 'id ASC';
        $sql = 'SELECT * FROM ' . PluginStore::q($this->table) . $where . ' ORDER BY ' . $order
            . ' LIMIT ' . ($this->limit ?? 100) . ($this->offset > 0 ? ' OFFSET ' . $this->offset : '');
        $stmt = Database::pdo()->prepare($sql);
        $stmt->execute($params);
        return array_map([$this, 'decode'], $stmt->fetchAll() ?: []);
    }

    /** @return array<string, mixed>|null */
    public function first(): ?array
    {
        return $this->limit(1)->get()[0] ?? null;
    }

    public function count(): int
    {
        ($this->require)('site.read');
        [$where, $params] = $this->compileWhere();
        $stmt = Database::pdo()->prepare('SELECT COUNT(*) FROM ' . PluginStore::q($this->table) . $where);
        $stmt->execute($params);
        return (int) $stmt->fetchColumn();
    }

    /** @return array<string, mixed>|null */
    public function find(int $id): ?array
    {
        return $this->where(['id' => $id])->first();
    }

    /**
     * Add a row. Returns its id.
     *
     * @param array<string, mixed> $data
     */
    public function insert(array $data): int
    {
        ($this->require)('site.write');
        $values = $this->encode($data);
        $pdo = Database::pdo();
        if ($values === []) {
            $pdo->exec('INSERT INTO ' . PluginStore::q($this->table) . ' DEFAULT VALUES');
        } else {
            $pdo->prepare(
                'INSERT INTO ' . PluginStore::q($this->table) . ' (' . implode(', ', array_map([PluginStore::class, 'q'], array_keys($values))) . ') VALUES ('
                . implode(', ', array_fill(0, count($values), '?')) . ')'
            )->execute(array_values($values));
        }
        return (int) $pdo->lastInsertId();
    }

    /**
     * Add several rows in one transaction. Returns their ids.
     *
     * @param list<array<string, mixed>> $rows
     * @return list<int>
     */
    public function insertMany(array $rows): array
    {
        return PluginStore::transaction(function () use ($rows): array {
            $ids = [];
            foreach ($rows as $row) {
                $ids[] = $this->insert($row);
            }
            return $ids;
        });
    }

    /**
     * Change the rows the query selects. Needs a where(); use updateAll() to change every row. Returns how many.
     *
     * @param array<string, mixed> $data
     */
    public function update(array $data): int
    {
        if ($this->where === []) {
            throw new PluginException('update() needs where(). Use updateAll() to change every row.');
        }
        return $this->run($data);
    }

    /** @param array<string, mixed> $data */
    public function updateAll(array $data): int
    {
        return $this->run($data);
    }

    /**
     * Add to a number column in one step, so two requests cannot overwrite each other's count. Needs a where().
     */
    public function increment(string $column, int|float $by = 1): int
    {
        ($this->require)('site.write');
        if ($this->where === []) {
            throw new PluginException('increment() needs where()');
        }
        $this->assertColumn($column);
        if (!in_array($this->columns[$column]['type'], ['int', 'real'], true) || $column === 'id') {
            throw new PluginException('Column ' . $column . ' is not a number');
        }
        [$where, $params] = $this->compileWhere();
        $stmt = Database::pdo()->prepare(
            'UPDATE ' . PluginStore::q($this->table) . ' SET ' . PluginStore::q($column) . ' = COALESCE(' . PluginStore::q($column) . ', 0) + ?, updated_at = datetime(\'now\')' . $where
        );
        $stmt->execute(array_merge([$by], $params));
        return $stmt->rowCount();
    }

    /**
     * Insert, or change the row that already has the same value in a unique column. Returns the row id.
     *
     * @param array<string, mixed> $data has to contain $key
     */
    public function upsert(array $data, string $key): int
    {
        ($this->require)('site.write');
        $this->assertColumn($key);
        if (!array_key_exists($key, $data) || $data[$key] === null) {
            throw new PluginException('upsert() needs a value for ' . $key);
        }
        return PluginStore::transaction(function () use ($data, $key): int {
            $existing = (new self($this->table, $this->require))->where([$key => $data[$key]])->first();
            if ($existing === null) {
                return $this->insert($data);
            }
            (new self($this->table, $this->require))->where(['id' => $existing['id']])->update($data);
            return (int) $existing['id'];
        });
    }

    /** Delete the rows the query selects. Needs a where(); use truncate() to empty the table. Returns how many. */
    public function delete(): int
    {
        ($this->require)('site.write');
        if ($this->where === []) {
            throw new PluginException('delete() needs where(). Use truncate() to empty the table.');
        }
        [$where, $params] = $this->compileWhere();
        $stmt = Database::pdo()->prepare('DELETE FROM ' . PluginStore::q($this->table) . $where);
        $stmt->execute($params);
        return $stmt->rowCount();
    }

    public function truncate(): int
    {
        ($this->require)('site.write');
        return (int) Database::pdo()->exec('DELETE FROM ' . PluginStore::q($this->table));
    }

    /** @param array<string, mixed> $data */
    private function run(array $data): int
    {
        ($this->require)('site.write');
        $values = $this->encode($data);
        if ($values === []) {
            return 0;
        }
        [$where, $params] = $this->compileWhere();
        $set = implode(', ', array_map(static fn (string $c): string => PluginStore::q($c) . ' = ?', array_keys($values)));
        $stmt = Database::pdo()->prepare('UPDATE ' . PluginStore::q($this->table) . ' SET ' . $set . ", updated_at = datetime('now')" . $where);
        $stmt->execute(array_merge(array_values($values), $params));
        return $stmt->rowCount();
    }

    /** @return array{string, list<mixed>} */
    private function compileWhere(): array
    {
        if ($this->where === []) {
            return ['', []];
        }
        $parts = [];
        $params = [];
        foreach ($this->where as [$column, $op, $value]) {
            if ($column === '0') {
                $parts[] = '0';
                continue;
            }
            $type = $this->columns[$column]['type'];
            $quoted = PluginStore::q($column);
            if (is_array($value)) {
                $bound = array_map(fn ($v) => $this->bind($type, $v), array_values($value));
                $parts[] = $quoted . ($op === '!=' ? ' NOT IN (' : ' IN (') . implode(', ', array_fill(0, count($bound), '?')) . ')';
                array_push($params, ...$bound);
            } elseif ($value === null) {
                $parts[] = $quoted . ($op === '!=' ? ' IS NOT NULL' : ' IS NULL');
            } else {
                $parts[] = $quoted . ' ' . ($op === 'like' ? 'LIKE' : $op) . ' ?';
                $params[] = $this->bind($type, $value);
            }
        }
        return [' WHERE ' . implode(' AND ', $parts), $params];
    }

    /**
     * @param array<string, mixed> $data
     * @return array<string, mixed> column => bound value
     */
    private function encode(array $data): array
    {
        $out = [];
        foreach ($data as $column => $value) {
            $column = (string) $column;
            if (in_array($column, ['id', 'created_at', 'updated_at'], true)) {
                throw new PluginException('Column ' . $column . ' is kept by Sneeze');
            }
            $this->assertColumn($column);
            $out[$column] = $value === null ? null : $this->bind($this->columns[$column]['type'], $value);
        }
        return $out;
    }

    private function bind(string $type, mixed $value): mixed
    {
        switch ($type) {
            case 'int':
                if (!is_numeric($value) && !is_bool($value)) {
                    throw new PluginException('Expected a number');
                }
                return (int) $value;
            case 'real':
                if (!is_numeric($value)) {
                    throw new PluginException('Expected a number');
                }
                return (float) $value;
            case 'bool':
                return $value ? 1 : 0;
            case 'json':
                $json = json_encode($value, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
                if ($json === false || strlen($json) > 1_000_000) {
                    throw new PluginException('json value cannot be stored');
                }
                return $json;
            case 'datetime':
                if ($value instanceof DateTimeInterface) {
                    return gmdate('Y-m-d H:i:s', $value->getTimestamp());
                }
                if (is_int($value)) {
                    return gmdate('Y-m-d H:i:s', $value);
                }
                $time = strtotime((string) $value . (preg_match('/(Z|[+-]\d\d:?\d\d)$/', (string) $value) === 1 ? '' : ' UTC'));
                if ($time === false) {
                    throw new PluginException('Not a date: ' . (string) $value);
                }
                return gmdate('Y-m-d H:i:s', $time);
            default:
                if (is_array($value) || is_object($value)) {
                    throw new PluginException('A text column takes text; use a json column for structures');
                }
                return (string) $value;
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function decode(array $row): array
    {
        foreach ($row as $column => $value) {
            $type = $this->columns[$column]['type'] ?? 'text';
            if ($value === null) {
                continue;
            }
            $row[$column] = match ($type) {
                'int' => (int) $value,
                'real' => (float) $value,
                'bool' => (bool) $value,
                'json' => json_decode((string) $value, true),
                default => (string) $value,
            };
        }
        return $row;
    }

    private function assertColumn(string $column): void
    {
        if (!isset($this->columns[$column])) {
            throw new PluginException('Unknown column ' . $column);
        }
    }
}
