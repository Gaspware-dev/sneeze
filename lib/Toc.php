<?php

declare(strict_types=1);

/**
 * "On this page" lists. The block is a placeholder; when a page is compiled the headings in its <main> are
 * collected, given ids where they have none, and written into the list as plain links. Everything is in the
 * published HTML, so it works without scripts (a small script only highlights the section in view).
 */
final class Toc
{
    public static function apply(string $html, bool $preview = false): string
    {
        if (!str_contains($html, 'data-sz-toc=')) {
            return $html;
        }
        if (preg_match_all('~<nav class="sz-toc[^"]*"[^>]*data-sz-toc="(\d+)"[^>]*>.*?</nav>~s', $html, $navs, PREG_OFFSET_CAPTURE) === 0) {
            return $html;
        }
        // The area headings are taken from: <main> when the page has one, else the whole document.
        $start = 0;
        $end = strlen($html);
        if (preg_match('~<main\b[^>]*>~i', $html, $m, PREG_OFFSET_CAPTURE) === 1) {
            $start = $m[0][1];
            $close = strripos($html, '</main>');
            $end = $close !== false ? $close : $end;
        }
        $skip = [];
        foreach ($navs[0] as [$text, $at]) {
            $skip[] = [$at, $at + strlen($text)];
        }
        // Ids already in the page, so a made-up id never collides.
        preg_match_all('~\sid="([^"]+)"~', $html, $ids);
        $used = array_fill_keys($ids[1], true);

        $headings = [];
        preg_match_all('~<h([2-4])\b([^>]*)>(.*?)</h\1>~is', $html, $found, PREG_OFFSET_CAPTURE | PREG_SET_ORDER);
        foreach ($found as $h) {
            $pos = $h[0][1];
            if ($pos < $start || $pos > $end || self::inside($pos, $skip)) {
                continue;
            }
            $label = trim(preg_replace('/\s+/', ' ', html_entity_decode(strip_tags($h[3][0]), ENT_QUOTES | ENT_HTML5, 'UTF-8')) ?? '');
            if ($label === '') {
                continue;
            }
            $id = preg_match('~\sid="([^"]+)"~', $h[2][0], $im) === 1 ? $im[1] : '';
            $headings[] = ['level' => (int) $h[1][0], 'label' => $label, 'id' => $id, 'pos' => $pos, 'attrs_at' => $h[2][1], 'attrs' => $h[2][0]];
        }
        // Give headings without an id one (in order, so the first "Intro" keeps the plain id).
        $inserts = [];
        foreach ($headings as $i => $h) {
            if ($h['id'] === '') {
                $base = self::slug($h['label']);
                $id = $base;
                for ($n = 2; isset($used[$id]); $n++) {
                    $id = $base . '-' . $n;
                }
                $used[$id] = true;
                $headings[$i]['id'] = $id;
                $inserts[] = [$h['attrs_at'], ' id="' . $id . '"'];
            }
        }
        // Write the lists first (they sit before or after headings), then the new ids, from the end backwards.
        $edits = $inserts;
        foreach ($navs[0] as $k => [$text, $at]) {
            $levels = (string) $navs[1][$k][0];
            $items = array_values(array_filter($headings, static fn(array $h): bool => str_contains($levels, (string) $h['level'])));
            $edits[] = [$at, $text, self::render($text, $items, $preview)];
        }
        usort($edits, static fn(array $a, array $b): int => $b[0] <=> $a[0]);
        foreach ($edits as $edit) {
            $html = count($edit) === 2
                ? substr($html, 0, $edit[0]) . $edit[1] . substr($html, $edit[0])
                : substr($html, 0, $edit[0]) . $edit[2] . substr($html, $edit[0] + strlen($edit[1]));
        }
        return $html;
    }

    /** @param list<array{level: int, label: string, id: string}> $items */
    private static function render(string $nav, array $items, bool $preview): string
    {
        if ($items === []) {
            // Nothing to list: leave the block out of the published page, but keep it selectable in the Studio.
            return $preview ? $nav : '';
        }
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
        $list = '<ol class="sz-toc__list">';
        foreach ($items as $item) {
            $list .= '<li class="sz-toc__l' . $item['level'] . '"><a href="#' . $e($item['id']) . '">' . $e($item['label']) . '</a></li>';
        }
        $list .= '</ol>';
        return (string) preg_replace('~<ol class="sz-toc__list">\s*</ol>~', str_replace(['\\', '$'], ['\\\\', '\\$'], $list), $nav, 1);
    }

    /** @param list<array{0: int, 1: int}> $ranges */
    private static function inside(int $pos, array $ranges): bool
    {
        foreach ($ranges as [$a, $b]) {
            if ($pos >= $a && $pos < $b) {
                return true;
            }
        }
        return false;
    }

    private static function slug(string $text): string
    {
        $t = function_exists('mb_strtolower') ? mb_strtolower($text) : strtolower($text);
        $t = strtr($t, ['æ' => 'ae', 'ø' => 'o', 'å' => 'a', 'ä' => 'a', 'ö' => 'o', 'ü' => 'u', 'ß' => 'ss', 'é' => 'e', 'è' => 'e']);
        $t = trim(preg_replace('/[^a-z0-9]+/', '-', $t) ?? '', '-');
        return $t !== '' ? substr($t, 0, 60) : 'section';
    }
}
