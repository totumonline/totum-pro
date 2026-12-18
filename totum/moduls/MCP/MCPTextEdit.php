<?php

namespace totum\moduls\MCP;

use totum\common\errorException;

/**
 * A long text changed by parts: numbered lines, edits by a fragment (old → new) or by numbers of lines, the diff.
 * Works with strings only: what the text is (a text field, the JSON of a Data field, a setting of data_src) — MCPTools
 */
class MCPTextEdit
{
    public const MAX_LINES = 2000;
    /* LCS of the diff: changed blocks larger than this (lines × lines) are shown as a whole replacement */
    protected const MAX_LCS = 1000000;

    /**
     * Short hash of the text: numbers of lines are valid only for the text they were read from
     */
    public static function hash(string $text): string
    {
        return substr(md5($text), 0, 8);
    }

    /**
     * Lines «N→text» (the text of the line is exact: its tabs are after the arrow)
     */
    public static function numbered(string $text, ?int $from = null, ?int $to = null): string
    {
        $lines = explode("\n", static::toLf($text));
        $count = count($lines);
        $from = max(1, $from ?? 1);
        if ($from > $count) {
            throw new errorException('The text has ' . $count . ' line(s), there is no line ' . $from);
        }
        $to = min($count, max($from, $to ?? $count), $from + static::MAX_LINES - 1);
        $width = strlen((string)$to);
        $out = '';
        for ($i = $from; $i <= $to; $i++) {
            $out .= str_pad((string)$i, $width, ' ', STR_PAD_LEFT) . '→' . $lines[$i - 1] . "\n";
        }
        return $out . ($from > 1 || $to < $count ? '(lines ' . $from . '–' . $to . ' of ' . $count . ")\n" : '');
    }

    /**
     * @param array $edits [{old, new, all?}] one after another / [{lines: "5-7" | after: 5, new}] by the numbers of the read text
     * @param string|null $hash hash of the read text — required for numbers of lines
     */
    public static function apply(string $text, array $edits, ?string $hash): string
    {
        if (!$edits || !array_is_list($edits)) {
            throw new errorException('Parameter "edits" must be a non-empty list: {"old", "new"} — replace a fragment, {"lines": "5-7", "new"} / {"after": 5, "new"} — by numbers of lines');
        }
        $kinds = [];
        foreach ($edits as $i => $edit) {
            $edit = is_array($edit) ? $edit : [];
            if ($unknown = array_diff(array_keys($edit), ['old', 'new', 'all', 'lines', 'after'])) {
                throw new errorException('Edit #' . ($i + 1) . ': unknown keys ' . implode(', ', $unknown) . '. Keys: old, new, all / lines, new / after, new');
            }
            $kind = array_keys(array_intersect_key($edit, ['old' => 1, 'lines' => 1, 'after' => 1]));
            if (count($kind) !== 1) {
                throw new errorException('Edit #' . ($i + 1) . ' must have one of: old (a fragment), lines ("5" / "5-7"), after (a number of the line)');
            }
            if (isset($edit['new']) && !is_string($edit['new'])) {
                throw new errorException('Edit #' . ($i + 1) . ': new must be a text');
            }
            $kinds[$kind[0] === 'old' ? 'old' : 'lines'] = true;
        }
        if (count($kinds) > 1) {
            throw new errorException('Fragments (old) and numbers of lines (lines / after) are not mixed in one call');
        }
        if ($hash !== null && $hash !== '' && $hash !== static::hash($text)) {
            throw new errorException('The text was changed after you had read it (hash ' . $hash . ', now ' . static::hash($text)
                . '), nothing is saved: read it again — get_value with "lines": true');
        }

        $isCrLf = static::isCrLf($text);
        $text = static::toLf($text);
        if (isset($kinds['old'])) {
            $text = static::applyFragments($text, $edits);
        } else {
            if ($hash === null || $hash === '') {
                throw new errorException('Edits by numbers of lines need "hash" — the hash of the text they were read from (get_value with "lines": true)');
            }
            $text = static::applyLines($text, $edits);
        }
        return $isCrLf ? str_replace("\n", "\r\n", $text) : $text;
    }

    protected static function applyFragments(string $text, array $edits): string
    {
        foreach ($edits as $i => $edit) {
            $label = 'Edit #' . ($i + 1) . ': ';
            if (!is_string($edit['old']) || $edit['old'] === '') {
                throw new errorException($label . 'old must be a not empty text (to add lines — {"after": N, "new"})');
            }
            if (!key_exists('new', $edit)) {
                throw new errorException($label . 'set new (null or "" — delete the fragment)');
            }
            $old = str_replace("\r\n", "\n", $edit['old']);
            $new = str_replace("\r\n", "\n", (string)$edit['new']);
            $positions = [];
            for ($pos = 0; ($pos = strpos($text, $old, $pos)) !== false; $pos += strlen($old)) {
                $positions[] = $pos;
            }
            if (!$positions) {
                throw new errorException($label . 'the fragment is not found, nothing is saved' . static::similar($text, $old));
            }
            if (count($positions) > 1 && empty($edit['all'])) {
                throw new errorException($label . 'the fragment is found ' . count($positions) . ' times (lines '
                    . implode(', ', array_map(fn($p) => substr_count($text, "\n", 0, $p) + 1, $positions))
                    . '), nothing is saved: add the neighbouring lines to old or set "all": true');
            }
            $text = str_replace($old, $new, $text);
        }
        return $text;
    }

    /**
     * The same lines with other spaces: the usual mistake is tabs / spaces of the indents
     */
    protected static function similar(string $text, string $old): string
    {
        $squash = fn(string $line) => preg_replace('/\s+/u', '', $line) ?? $line;
        $lines = explode("\n", $text);
        $search = array_map($squash, explode("\n", trim($old, "\n")));
        $squashed = array_map($squash, $lines);
        $count = count($search);
        if (implode('', $search) === '') {
            return '';
        }
        for ($i = 0; $i + $count <= count($lines); $i++) {
            if (array_slice($squashed, $i, $count) === $search) {
                return '. Lines ' . ($i + 1) . '–' . ($i + $count) . " differ from it only by spaces / tabs:\n"
                    . implode("\n", array_map(fn($l) => json_encode($l, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), array_slice($lines, $i, $count)));
            }
        }
        return ' (the text may be changed: read it again)';
    }

    protected static function applyLines(string $text, array $edits): string
    {
        $lines = explode("\n", $text);
        $count = count($lines);
        $changes = [];
        foreach ($edits as $i => $edit) {
            $label = 'Edit #' . ($i + 1) . ': ';
            $new = isset($edit['new']) ? explode("\n", str_replace("\r\n", "\n", $edit['new'])) : [];
            if (key_exists('after', $edit)) {
                if (!is_numeric($edit['after']) || (int)$edit['after'] < 0 || (int)$edit['after'] > $count) {
                    throw new errorException($label . 'after is a number of the line, 0–' . $count . ' (0 — before the first line)');
                }
                if (!$new) {
                    throw new errorException($label . 'set new — the lines to add');
                }
                [$from, $to] = [(int)$edit['after'] + 1, (int)$edit['after']];
            } else {
                if (!preg_match('/^\s*(\d+)\s*(?:[-–]\s*(\d+)\s*)?$/u', (string)(is_scalar($edit['lines']) ? $edit['lines'] : ''), $m)) {
                    throw new errorException($label . 'lines is "5" or "5-7"');
                }
                [$from, $to] = [(int)$m[1], (int)($m[2] ?? $m[1])];
                if ($from < 1 || $to < $from || $to > $count) {
                    throw new errorException($label . 'there are no lines ' . $edit['lines'] . ': the text has ' . $count . ' line(s)');
                }
            }
            $changes[] = [$from, $to, $new, $i + 1];
        }
        /* from the end: the numbers of the lines above do not move; at one place — in the order of the call */
        usort($changes, fn($a, $b) => [$b[0], $b[1], $b[3]] <=> [$a[0], $a[1], $a[3]]);
        $next = null;
        foreach ($changes as [$from, $to, $new, $number]) {
            if ($next !== null && $to >= $next[0]) {
                throw new errorException('Edits #' . $number . ' and #' . $next[1] . ' change the same lines, nothing is saved: join them');
            }
            array_splice($lines, $from - 1, $to - $from + 1, $new);
            $next = [$from, $number];
        }
        return implode("\n", $lines);
    }

    /**
     * Unified diff of lines; '' — no changes
     */
    public static function diff(string $old, string $new, int $context = 2): string
    {
        $a = explode("\n", static::toLf($old));
        $b = explode("\n", static::toLf($new));
        $ops = static::diffOps($a, $b);

        $show = [];
        foreach ($ops as $i => [$op]) {
            if ($op !== ' ') {
                for ($j = max(0, $i - $context); $j <= min(count($ops) - 1, $i + $context); $j++) {
                    $show[$j] = true;
                }
            }
        }
        $out = '';
        $oldLine = $newLine = 1;
        $isOpen = false;
        foreach ($ops as $i => [$op, $line]) {
            if (isset($show[$i])) {
                if (!$isOpen) {
                    $out .= '@@ line ' . $oldLine . ' → ' . $newLine . " @@\n";
                }
                $out .= $op . $line . "\n";
            }
            $isOpen = isset($show[$i]);
            $oldLine += $op !== '+' ? 1 : 0;
            $newLine += $op !== '-' ? 1 : 0;
        }
        return $out;
    }

    /**
     * @return array [[' ' | '-' | '+', line]]
     */
    protected static function diffOps(array $a, array $b): array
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
        $same = fn($l) => [' ', $l];
        $del = fn($l) => ['-', $l];
        $add = fn($l) => ['+', $l];
        $midA = array_slice($a, $start, $endA - $start);
        $midB = array_slice($b, $start, $endB - $start);
        $n = count($midA);
        $m = count($midB);

        if (!$n || !$m || $n * $m > static::MAX_LCS) {
            $mid = [...array_map($del, $midA), ...array_map($add, $midB)];
        } else {
            $rows = [$n => new \SplFixedArray($m + 1)];
            for ($j = 0; $j <= $m; $j++) {
                $rows[$n][$j] = 0;
            }
            for ($i = $n - 1; $i >= 0; $i--) {
                $row = new \SplFixedArray($m + 1);
                $row[$m] = 0;
                for ($j = $m - 1; $j >= 0; $j--) {
                    $row[$j] = $midA[$i] === $midB[$j] ? $rows[$i + 1][$j + 1] + 1 : max($rows[$i + 1][$j], $row[$j + 1]);
                }
                $rows[$i] = $row;
            }
            $mid = [];
            $i = $j = 0;
            while ($i < $n && $j < $m) {
                if ($midA[$i] === $midB[$j]) {
                    $mid[] = $same($midA[$i++]);
                    $j++;
                } elseif ($rows[$i + 1][$j] >= $rows[$i][$j + 1]) {
                    $mid[] = $del($midA[$i++]);
                } else {
                    $mid[] = $add($midB[$j++]);
                }
            }
            $mid = [...$mid, ...array_map($del, array_slice($midA, $i)), ...array_map($add, array_slice($midB, $j))];
        }
        return [...array_map($same, array_slice($a, 0, $start)), ...$mid, ...array_map($same, array_slice($a, $endA))];
    }

    /**
     * Texts of web may have \r\n: the agent works with \n, the kind of the line ends of the text is kept
     */
    protected static function isCrLf(string $text): bool
    {
        return ($count = substr_count($text, "\r\n")) > 0 && $count === substr_count($text, "\n");
    }

    protected static function toLf(string $text): string
    {
        return static::isCrLf($text) ? str_replace("\r\n", "\n", $text) : $text;
    }
}
