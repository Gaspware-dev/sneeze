<?php

declare(strict_types=1);

/**
 * Tags, categories or any other grouping a plugin attaches to pages (API 7, PluginApi::taxonomy()).
 *
 * Terms and the page assignments live in two tables the plugin owns (plug_{plugin}_tax_{id} and ..._tax_{id}_pages),
 * so they are backed up with data/ and dropped on uninstall. Templates read a page's terms as {{page.terms.<id>}}.
 */
class PluginTaxonomy
{
    private PluginTable $terms;

    private PluginTable $map;

    public function __construct(private PluginApi $api, private string $id)
    {
        $api->schema('tax_' . $id, [
            'slug' => 'text unique',
            'name' => 'text',
            'parent' => 'text',
            'data' => 'json',
        ]);
        $api->schema('tax_' . $id . '_pages', [
            'page_id' => 'int index',
            'term' => 'text index',
        ], ['indexes' => [['page_id', 'term']]]);
        $this->terms = $api->table('tax_' . $id);
        $this->map = $api->table('tax_' . $id . '_pages');
    }

    public static function validId(string $id): bool
    {
        return preg_match('/^[a-z][a-z0-9_]{0,20}$/', $id) === 1;
    }

    public static function slugify(string $name): string
    {
        $slug = strtolower(trim((string) preg_replace('/[^A-Za-z0-9]+/', '-', (string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $name)), '-'));
        return substr($slug, 0, 60);
    }

    public function id(): string
    {
        return $this->id;
    }

    /**
     * Add a term, or update the name, parent and data of the one with that slug.
     *
     * @param array<string, mixed> $data
     * @return array<string, mixed>
     */
    public function addTerm(string $name, ?string $slug = null, ?string $parent = null, array $data = []): array
    {
        $name = trim($name);
        $slug = self::slugify($slug ?? $name);
        if ($name === '' || $slug === '') {
            throw new PluginException('A term needs a name');
        }
        $this->terms->upsert(['slug' => $slug, 'name' => mb_substr($name, 0, 120), 'parent' => $parent !== null ? self::slugify($parent) : '', 'data' => $data], 'slug');
        return $this->term($slug) ?? [];
    }

    /** @return array<string, mixed>|null */
    public function term(string $slug): ?array
    {
        $row = $this->terms->where(['slug' => self::slugify($slug)])->first();
        return $row === null ? null : $this->format($row);
    }

    /** @return list<array<string, mixed>> every term with how many pages use it, by name */
    public function terms(): array
    {
        $counts = [];
        foreach ($this->map->get() as $row) {
            $counts[(string) $row['term']] = ($counts[(string) $row['term']] ?? 0) + 1;
        }
        $out = [];
        foreach ($this->terms->orderBy('name')->get() as $row) {
            $term = $this->format($row);
            $term['count'] = $counts[$term['slug']] ?? 0;
            $out[] = $term;
        }
        return $out;
    }

    /** Remove a term and its page assignments. */
    public function removeTerm(string $slug): void
    {
        $slug = self::slugify($slug);
        $this->map->where(['term' => $slug])->delete();
        $this->terms->where(['slug' => $slug])->delete();
    }

    /**
     * Replace the terms of a page. Unknown slugs are created from their text.
     *
     * @param list<string> $terms slugs or names
     * @return list<string> the slugs now assigned
     */
    public function assign(int $pageId, array $terms): array
    {
        $slugs = [];
        foreach ($terms as $term) {
            $slug = self::slugify((string) $term);
            if ($slug === '') {
                continue;
            }
            if ($this->terms->where(['slug' => $slug])->first() === null) {
                $this->addTerm((string) $term, $slug);
            }
            $slugs[$slug] = $slug;
        }
        $this->map->where(['page_id' => $pageId])->delete();
        foreach ($slugs as $slug) {
            $this->map->insert(['page_id' => $pageId, 'term' => $slug]);
        }
        return array_values($slugs);
    }

    /** @return list<array<string, mixed>> */
    public function termsFor(int $pageId): array
    {
        $slugs = array_column($this->map->where(['page_id' => $pageId])->get(), 'term');
        if ($slugs === []) {
            return [];
        }
        return array_map([$this, 'format'], $this->terms->where(['slug' => $slugs])->orderBy('name')->get());
    }

    /** @return list<int> ids of the pages that have the term */
    public function pagesFor(string $slug): array
    {
        return array_map('intval', array_column($this->map->where(['term' => self::slugify($slug)])->get(), 'page_id'));
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private function format(array $row): array
    {
        return [
            'slug' => (string) $row['slug'],
            'name' => (string) $row['name'],
            'parent' => (string) ($row['parent'] ?? ''),
            'data' => is_array($row['data'] ?? null) ? $row['data'] : [],
        ];
    }
}
