<?php

declare(strict_types=1);

/**
 * Theme packs: brand tokens, header/footer, shared CSS/JS, templates and
 * custom block types as one JSON file that can be imported into another site.
 * Pages, media and users are never part of a pack.
 */
class ThemePack
{
    public const FORMAT = 'sneeze-theme';
    public const VERSION = 1;
    public const PARTS = ['tokens', 'chrome', 'stylesheets', 'scripts', 'templates', 'block_types'];
    public const MODES = ['skip', 'overwrite', 'rename'];

    /** @param list<string>|null $parts */
    public static function export(?array $parts = null, string $name = ''): array
    {
        $parts = self::parts($parts);
        $pack = [
            'format' => self::FORMAT,
            'version' => self::VERSION,
            'name' => $name !== '' ? $name : (string) Config::get(ConfigKeys::SITE_NAME, 'Sneeze theme'),
            'sneeze' => Version::current(),
            'exported_at' => gmdate('c'),
        ];
        if (in_array('tokens', $parts, true)) {
            $pack['tokens'] = DesignRepository::tokens();
        }
        if (in_array('chrome', $parts, true)) {
            $chrome = DesignRepository::chrome();
            $pack['chrome'] = [
                'header_html' => $chrome['header_html'],
                'footer_html' => $chrome['footer_html'],
                'layout' => $chrome['layout'],
            ];
        }
        if (in_array('stylesheets', $parts, true)) {
            $pack['stylesheets'] = array_map(static fn (array $r): array => [
                'name' => $r['name'], 'css' => $r['css'],
                'sort_order' => (int) $r['sort_order'], 'enabled' => (int) $r['enabled'],
            ], DesignRepository::stylesheets());
        }
        if (in_array('scripts', $parts, true)) {
            $pack['scripts'] = array_map(static fn (array $r): array => [
                'name' => $r['name'], 'js' => $r['js'], 'placement' => $r['placement'],
                'sort_order' => (int) $r['sort_order'], 'enabled' => (int) $r['enabled'],
            ], DesignRepository::scripts());
        }
        if (in_array('templates', $parts, true)) {
            $pack['templates'] = array_map(static fn (array $r): array => [
                'name' => $r['name'], 'slug' => $r['slug'],
                'html' => $r['html'], 'css' => $r['css'], 'js' => $r['js'],
            ], TemplateRepository::all());
        }
        if (in_array('block_types', $parts, true)) {
            $pack['block_types'] = [];
            foreach (BlockTypeRepository::all() as $t) {
                if (!empty($t['is_system'])) {
                    continue; // ships with Sneeze
                }
                $pack['block_types'][] = [
                    'name' => $t['name'], 'slug' => $t['slug'], 'category' => $t['category'],
                    'icon' => $t['icon'], 'schema' => $t['schema'],
                    'html' => $t['html'], 'css' => $t['css'], 'js' => $t['js'],
                ];
            }
        }
        return $pack;
    }

    /**
     * Check a decoded pack. Throws InvalidArgumentException with a user-facing message.
     */
    public static function validate(mixed $pack): array
    {
        if (!is_array($pack) || ($pack['format'] ?? '') !== self::FORMAT) {
            throw new InvalidArgumentException('This is not a Sneeze theme file');
        }
        if ((int) ($pack['version'] ?? 0) !== self::VERSION) {
            throw new InvalidArgumentException('Unsupported theme file version');
        }
        foreach (['stylesheets', 'scripts', 'templates', 'block_types'] as $key) {
            if (isset($pack[$key])) {
                if (!is_array($pack[$key]) || !array_is_list($pack[$key])) {
                    throw new InvalidArgumentException("Theme file: {$key} must be a list");
                }
                foreach ($pack[$key] as $row) {
                    if (!is_array($row) || trim((string) ($row['name'] ?? '')) === '') {
                        throw new InvalidArgumentException("Theme file: every entry in {$key} needs a name");
                    }
                }
            }
        }
        foreach (['tokens', 'chrome'] as $key) {
            if (isset($pack[$key]) && !is_array($pack[$key])) {
                throw new InvalidArgumentException("Theme file: {$key} must be an object");
            }
        }
        return $pack;
    }

    /** Which parts a pack contains, for the import dialog. */
    public static function contents(array $pack): array
    {
        $out = [];
        foreach (self::PARTS as $part) {
            if (isset($pack[$part])) {
                $out[$part] = in_array($part, ['tokens', 'chrome'], true) ? 1 : count($pack[$part]);
            }
        }
        return $out;
    }

    /**
     * Import a pack. With $apply false nothing is written and the plan is returned.
     * Conflicts (same slug for templates/block types, same name for CSS/JS):
     * skip keeps the site's copy, overwrite replaces it, rename adds the
     * imported one under a free slug/name. Tokens and header/footer replace.
     *
     * @param list<string>|null $parts
     * @return array{applied: bool, plan: list<array{part: string, name: string, action: string}>}
     */
    public static function import(array $pack, ?array $parts = null, string $mode = 'skip', bool $apply = true): array
    {
        $pack = self::validate($pack);
        if (!in_array($mode, self::MODES, true)) {
            throw new InvalidArgumentException('Unknown conflict mode');
        }
        $parts = array_values(array_filter(self::parts($parts), static fn (string $p): bool => isset($pack[$p])));
        $pdo = Database::pdo();
        $plan = [];

        if ($apply) {
            $pdo->beginTransaction();
        }
        try {
            foreach ($parts as $part) {
                if ($part === 'tokens') {
                    $plan[] = ['part' => 'tokens', 'name' => 'Brand tokens', 'action' => 'replace'];
                    if ($apply) {
                        DesignRepository::saveTokens($pack['tokens']);
                    }
                } elseif ($part === 'chrome') {
                    $plan[] = ['part' => 'chrome', 'name' => 'Header & footer', 'action' => 'replace'];
                    if ($apply) {
                        $c = $pack['chrome'];
                        $save = [];
                        foreach (['header_html', 'footer_html'] as $k) {
                            if (isset($c[$k])) {
                                $save[$k] = (string) $c[$k];
                            }
                        }
                        if (isset($c['layout']) && is_array($c['layout'])) {
                            $save['layout'] = $c['layout'];
                        }
                        DesignRepository::saveChrome($save);
                    }
                } else {
                    foreach ($pack[$part] as $row) {
                        $plan[] = self::importRow($part, $row, $mode, $apply);
                    }
                }
            }
            if ($apply) {
                $pdo->commit();
            }
        } catch (Throwable $e) {
            if ($apply && $pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
        return ['applied' => $apply, 'plan' => $plan];
    }

    private static function importRow(string $part, array $row, string $mode, bool $apply): array
    {
        $pdo = Database::pdo();
        $name = trim((string) $row['name']);
        $byName = $part === 'stylesheets' || $part === 'scripts';
        $table = $part;
        $key = $byName ? 'name' : 'slug';
        $value = $byName ? $name : TemplateRepository::slug((string) ($row['slug'] ?? $name));
        if ($value === '') {
            throw new InvalidArgumentException("Theme file: {$part} entry \"{$name}\" has no usable slug");
        }

        $find = $pdo->prepare("SELECT id" . ($part === 'block_types' ? ', is_system' : '') . " FROM {$table} WHERE {$key} = ? ORDER BY id LIMIT 1");
        $find->execute([$value]);
        $existing = $find->fetch();
        $find->closeCursor();

        $action = 'add';
        $id = null;
        if ($existing) {
            if ($mode === 'skip' || !empty($existing['is_system'])) {
                return ['part' => $part, 'name' => $name, 'action' => 'skip'];
            }
            if ($mode === 'overwrite') {
                $action = 'overwrite';
                $id = (int) $existing['id'];
            } else {
                $action = 'rename';
                if ($byName) {
                    $value = self::uniqueName($table, $value);
                    $name = $value;
                } else {
                    $value = TemplateRepository::uniqueSlug($table, $value . '-imported');
                }
            }
        }
        if (!$apply) {
            return ['part' => $part, 'name' => $name, 'action' => $action];
        }

        $s = static fn (string $k): string => (string) ($row[$k] ?? '');
        $n = static fn (string $k, int $d): int => (int) ($row[$k] ?? $d);
        if ($part === 'stylesheets') {
            $vals = [$name, $s('css'), $n('sort_order', 0), empty($row['enabled']) && isset($row['enabled']) ? 0 : 1];
            $id !== null
                ? $pdo->prepare("UPDATE stylesheets SET name = ?, css = ?, sort_order = ?, enabled = ?, updated_at = datetime('now') WHERE id = ?")->execute([...$vals, $id])
                : $pdo->prepare('INSERT INTO stylesheets (name, css, sort_order, enabled) VALUES (?, ?, ?, ?)')->execute($vals);
        } elseif ($part === 'scripts') {
            $vals = [$name, $s('js'), ($row['placement'] ?? '') === 'head' ? 'head' : 'footer', $n('sort_order', 0), empty($row['enabled']) && isset($row['enabled']) ? 0 : 1];
            $id !== null
                ? $pdo->prepare("UPDATE scripts SET name = ?, js = ?, placement = ?, sort_order = ?, enabled = ?, updated_at = datetime('now') WHERE id = ?")->execute([...$vals, $id])
                : $pdo->prepare('INSERT INTO scripts (name, js, placement, sort_order, enabled) VALUES (?, ?, ?, ?, ?)')->execute($vals);
        } elseif ($part === 'templates') {
            $vals = [$name, $value, $s('html'), $s('css'), $s('js')];
            $id !== null
                ? $pdo->prepare("UPDATE templates SET name = ?, slug = ?, html = ?, css = ?, js = ?, updated_at = datetime('now') WHERE id = ?")->execute([...$vals, $id])
                : $pdo->prepare('INSERT INTO templates (name, slug, html, css, js) VALUES (?, ?, ?, ?, ?)')->execute($vals);
        } else {
            $schema = is_array($row['schema'] ?? null) ? $row['schema'] : [];
            $vals = [
                $name, $value, trim($s('category')) ?: 'content', trim($s('icon')) ?: '■',
                Json::encode($schema), $s('html'), $s('css'), $s('js'),
            ];
            $id !== null
                ? $pdo->prepare("UPDATE block_types SET name = ?, slug = ?, category = ?, icon = ?, schema_json = ?, html = ?, css = ?, js = ?, updated_at = datetime('now') WHERE id = ?")->execute([...$vals, $id])
                : $pdo->prepare('INSERT INTO block_types (name, slug, category, icon, schema_json, html, css, js, is_system) VALUES (?, ?, ?, ?, ?, ?, ?, ?, 0)')->execute($vals);
        }
        return ['part' => $part, 'name' => $name, 'action' => $action];
    }

    private static function uniqueName(string $table, string $base): string
    {
        $stmt = Database::pdo()->prepare("SELECT 1 FROM {$table} WHERE name = ?");
        $candidate = $base . ' (imported)';
        for ($n = 2; ; $n++) {
            $stmt->execute([$candidate]);
            $taken = $stmt->fetchColumn() !== false;
            $stmt->closeCursor();
            if (!$taken) {
                return $candidate;
            }
            $candidate = $base . ' (imported ' . $n . ')';
        }
    }

    /** @param list<string>|null $parts */
    private static function parts(?array $parts): array
    {
        if ($parts === null) {
            return self::PARTS;
        }
        return array_values(array_intersect(self::PARTS, array_map('strval', $parts)));
    }
}
