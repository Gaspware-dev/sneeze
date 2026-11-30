<?php

declare(strict_types=1);

/**
 * Line diff for comparing two published versions: HTML is split into one tag or text run per
 * line, then an LCS diff marks lines as kept, removed or added.
 */
class TextDiff
{
    /** Above this many cells the middle section is shown as one replacement instead of an LCS table. */
    private const MAX_CELLS = 4_000_000;

    /** @return list<string> */
    public static function htmlLines(string $html): array
    {
        $parts = preg_split('/(?=<)|(?<=>)/', $html) ?: [];
        $lines = [];
        foreach ($parts as $part) {
            $part = trim(preg_replace('/\s+/', ' ', $part) ?? '');
            if ($part !== '') {
                $lines[] = $part;
            }
        }
        return $lines;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: string, 1: string}> ops of ['=', line], ['-', line] or ['+', line]
     */
    public static function diff(array $a, array $b): array
    {
        $start = 0;
        $endA = count($a);
        $endB = count($b);
        while ($start < $endA && $start < $endB && $a[$start] === $b[$start]) {
            $start++;
        }
        while ($endA > $start && $endB > $start && $a[$endA - 1] === $b[$endB - 1]) {
            $endA--;
            $endB--;
        }
        $ops = [];
        for ($i = 0; $i < $start; $i++) {
            $ops[] = ['=', $a[$i]];
        }
        $midA = array_slice($a, $start, $endA - $start);
        $midB = array_slice($b, $start, $endB - $start);
        foreach (self::middle($midA, $midB) as $op) {
            $ops[] = $op;
        }
        for ($i = $endA; $i < count($a); $i++) {
            $ops[] = ['=', $a[$i]];
        }
        return $ops;
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     * @return list<array{0: string, 1: string}>
     */
    private static function middle(array $a, array $b): array
    {
        $n = count($a);
        $m = count($b);
        $ops = [];
        if ($n === 0 || $m === 0 || $n * $m > self::MAX_CELLS) {
            foreach ($a as $line) {
                $ops[] = ['-', $line];
            }
            foreach ($b as $line) {
                $ops[] = ['+', $line];
            }
            return $ops;
        }
        // lcs[i][j] = LCS length of a[i..] and b[j..]
        $lcs = array_fill(0, $n + 1, array_fill(0, $m + 1, 0));
        for ($i = $n - 1; $i >= 0; $i--) {
            for ($j = $m - 1; $j >= 0; $j--) {
                $lcs[$i][$j] = $a[$i] === $b[$j]
                    ? $lcs[$i + 1][$j + 1] + 1
                    : max($lcs[$i + 1][$j], $lcs[$i][$j + 1]);
            }
        }
        $i = $j = 0;
        while ($i < $n && $j < $m) {
            if ($a[$i] === $b[$j]) {
                $ops[] = ['=', $a[$i]];
                $i++;
                $j++;
            } elseif ($lcs[$i + 1][$j] >= $lcs[$i][$j + 1]) {
                $ops[] = ['-', $a[$i++]];
            } else {
                $ops[] = ['+', $b[$j++]];
            }
        }
        while ($i < $n) {
            $ops[] = ['-', $a[$i++]];
        }
        while ($j < $m) {
            $ops[] = ['+', $b[$j++]];
        }
        return $ops;
    }

    /**
     * Group ops into hunks with $context unchanged lines around each change.
     *
     * @param list<array{0: string, 1: string}> $ops
     * @return array{added: int, removed: int, hunks: list<list<array{t: string, s: string}>>}
     */
    public static function hunks(array $ops, int $context = 2): array
    {
        $added = $removed = 0;
        $changed = [];
        foreach ($ops as $i => [$type]) {
            if ($type === '+') {
                $added++;
            } elseif ($type === '-') {
                $removed++;
            }
            if ($type !== '=') {
                $changed[] = $i;
            }
        }
        $hunks = [];
        $current = null;
        $last = -1;
        foreach ($changed as $i) {
            $from = max(0, $i - $context);
            if ($current !== null && $from <= $last + 1) {
                $from = $last + 1;
            } else {
                if ($current !== null) {
                    $hunks[] = $current;
                }
                $current = [];
            }
            $to = min(count($ops) - 1, $i + $context);
            for ($k = max($from, $last + 1); $k <= $to; $k++) {
                $current[] = ['t' => $ops[$k][0], 's' => $ops[$k][1]];
            }
            $last = $to;
        }
        if ($current !== null) {
            $hunks[] = $current;
        }
        return ['added' => $added, 'removed' => $removed, 'hunks' => $hunks];
    }
}
