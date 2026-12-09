<?php

declare(strict_types=1);

class TemplateRepository
{
    private static ?Db $db = null;

    /** Use another Db (tests); null goes back to the shared one. */
    public static function useDb(?Db $db): void
    {
        self::$db = $db;
    }

    private static function db(): Db
    {
        return self::$db ?? Database::db();
    }

    public static function all(): array
    {
        return self::db()->all('SELECT * FROM templates ORDER BY name');
    }

    public static function get(int $id): array
    {
        $row = self::db()->one('SELECT * FROM templates WHERE id = ?', [$id]);
        if ($row === null) {
            Response::error('Template not found', 404);
        }
        return $row;
    }

    public static function save(array $body): array
    {
        $name = trim((string) ($body['name'] ?? ''));
        $slug = self::slug((string) ($body['slug'] ?? $name));
        if ($name === '' || $slug === '') {
            Response::error('name required');
        }

        if (!empty($body['id'])) {
            $id = (int) $body['id'];
            self::db()->run(
                'UPDATE templates SET name = ?, slug = ?, html = ?, css = ?, js = ?, updated_at = datetime(\'now\') WHERE id = ?',
                [$name, $slug, (string) ($body['html'] ?? ''), (string) ($body['css'] ?? ''), (string) ($body['js'] ?? ''), $id]
            );
            return self::get($id);
        }

        try {
            $newId = self::db()->insert(
                'INSERT INTO templates (name, slug, html, css, js) VALUES (?, ?, ?, ?, ?)',
                [$name, $slug, (string) ($body['html'] ?? ''), (string) ($body['css'] ?? ''), (string) ($body['js'] ?? '')]
            );
        } catch (PDOException $e) {
            Response::error('Template slug already exists', 409);
        }
        return self::get($newId);
    }

    /** Copy a template under "(copy)" with a free slug. */
    public static function duplicate(int $id): array
    {
        $source = self::get($id);
        return self::save([
            'name' => $source['name'] . ' (copy)',
            'slug' => self::uniqueSlug('templates', $source['slug'] . '-copy'),
            'html' => $source['html'],
            'css' => $source['css'],
            'js' => $source['js'],
        ]);
    }

    public static function delete(int $id): void
    {
        if ((int) self::db()->value('SELECT COUNT(*) FROM pages WHERE template_id = ?', [$id]) > 0) {
            Response::error('Template is used by pages');
        }
        self::db()->run('DELETE FROM templates WHERE id = ?', [$id]);
    }

    public static function slug(string $value): string
    {
        $value = strtolower(trim($value));
        $value = preg_replace('/[^a-z0-9]+/', '-', $value) ?? '';
        return trim($value, '-');
    }

    /**
     * The first free slug in a table: $base, then $base-2, $base-3, ...
     */
    public static function uniqueSlug(string $table, string $base): string
    {
        if (!in_array($table, ['pages', 'templates', 'block_types'], true)) {
            throw new InvalidArgumentException('Unknown slug table');
        }
        $candidate = $base;
        for ($n = 2; ; $n++) {
            if (self::db()->value("SELECT 1 FROM $table WHERE slug = ?", [$candidate]) === null) {
                return $candidate;
            }
            $candidate = $base . '-' . $n;
        }
    }
}
