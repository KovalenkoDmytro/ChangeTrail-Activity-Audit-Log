<?php

declare(strict_types=1);

if (! defined('ABSPATH')) {
    exit;
}

/**
 * Compact unified diff for long field values, built in PHP with no external service.
 *
 * Long values (more than LONG_THRESHOLD bytes, or multi-line) are not stored in full. At log time only the
 * changed hunks with a few lines of context are kept, in a small unified-diff text:
 *
 *     #kac-diff 1 +12 -45 split
 *     @@ -3,7 +3,8 @@
 *      unchanged line
 *     -removed line
 *     +added line
 *     \ 120 more changed lines not stored
 *
 * The first line holds the format version, the total added/removed line counts (even when the body was cut)
 * and "split" when very long lines (minified CSS/HTML/JSON) were broken at ; { } , and tags. Line numbers
 * then count those split lines.
 */
final class Kovalenko_Admin_Change_Audit_Diff
{
    public const MARKER = '#kac-diff';

    /** Values longer than this (bytes) or containing a line break are stored as a diff. */
    public const LONG_THRESHOLD = 256;

    /** Each side is cut to this size before diffing, which bounds time and memory. */
    public const MAX_INPUT_BYTES = 524288;

    /** Longer lines are split at syntax boundaries, then hard-wrapped. */
    private const MAX_LINE_CHARS = 200;

    /** The stored diff body is cut at about this size. */
    public const MAX_DIFF_BYTES = 12288;

    /** Myers search stops after this many edits; the rest is shown as one replaced block. */
    private const MAX_EDITS = 400;

    /** Word highlighting inside a changed line pair gives up after this many token edits. */
    private const MAX_WORD_EDITS = 60;

    private const CONTEXT = 3;

    public static function is_long(string $before, string $after): bool
    {
        return strlen($before) > self::LONG_THRESHOLD
            || strlen($after) > self::LONG_THRESHOLD
            || str_contains($before, "\n")
            || str_contains($after, "\n");
    }

    public static function is_diff(string $value): bool
    {
        return str_starts_with($value, self::MARKER . ' ');
    }

    /**
     * Unified diff text of two values, or an empty string when they are equal.
     */
    public static function unified(string $before, string $after): string
    {
        $before = self::prepare_input($before);
        $after = self::prepare_input($after);
        if ($before === $after) {
            return '';
        }

        $split = false;
        $old = self::split_lines($before, $split);
        $new = self::split_lines($after, $split);
        $ops = self::line_ops($old, $new);

        $added = 0;
        $removed = 0;
        foreach ($ops as [$type]) {
            if ($type === '+') {
                ++$added;
            } elseif ($type === '-') {
                ++$removed;
            }
        }
        if ($added === 0 && $removed === 0) {
            return '';
        }

        $body = self::build_hunks($ops);

        return self::MARKER . ' 1 +' . $added . ' -' . $removed . ($split ? ' split' : '') . "\n" . $body;
    }

    private static function prepare_input(string $value): string
    {
        $value = rtrim(str_replace(["\r\n", "\r"], "\n", $value), "\n");
        if (strlen($value) > self::MAX_INPUT_BYTES) {
            $value = function_exists('mb_strcut') ? mb_strcut($value, 0, self::MAX_INPUT_BYTES, 'UTF-8') : substr($value, 0, self::MAX_INPUT_BYTES);
        }

        return wp_check_invalid_utf8($value, true);
    }

    /**
     * Lines of a value. Lines longer than MAX_LINE_CHARS (minified CSS, HTML, JSON) are split after ; { } ,
     * and > and before <, then hard-wrapped, so a one-line stylesheet still diffs rule by rule.
     *
     * @return list<string>
     */
    private static function split_lines(string $value, bool &$split): array
    {
        if ($value === '') {
            return [];
        }

        $lines = [];
        foreach (explode("\n", $value) as $line) {
            if (self::length($line) <= self::MAX_LINE_CHARS) {
                $lines[] = $line;
                continue;
            }

            $split = true;
            $pieces = preg_split('/(?<=[;{},>])|(?=<)/u', $line, -1, PREG_SPLIT_NO_EMPTY);
            if (! is_array($pieces)) {
                $pieces = [$line];
            }
            foreach ($pieces as $piece) {
                while (self::length($piece) > self::MAX_LINE_CHARS) {
                    $lines[] = self::substr($piece, 0, self::MAX_LINE_CHARS);
                    $piece = self::substr($piece, self::MAX_LINE_CHARS);
                }
                if ($piece !== '') {
                    $lines[] = $piece;
                }
            }
        }

        return $lines;
    }

    private static function length(string $value): int
    {
        return function_exists('mb_strlen') ? mb_strlen($value, 'UTF-8') : strlen($value);
    }

    private static function substr(string $value, int $start, ?int $length = null): string
    {
        return function_exists('mb_substr') ? mb_substr($value, $start, $length, 'UTF-8') : substr($value, $start, $length);
    }

    /**
     * Edit script between two line lists: [type, text] with type ' ', '-' or '+'.
     *
     * @param list<string> $old
     * @param list<string> $new
     *
     * @return list<array{0: string, 1: string}>
     */
    private static function line_ops(array $old, array $new): array
    {
        return self::ops($old, $new, self::MAX_EDITS);
    }

    /**
     * Myers O(ND) diff after trimming the common prefix and suffix. When more than $max_edits edits are
     * needed, the differing middle is returned as one removed block followed by one added block.
     *
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<array{0: string, 1: string}>|null Null only when $strict and the limit was hit.
     */
    private static function ops(array $a, array $b, int $max_edits, bool $strict = false): ?array
    {
        $n = count($a);
        $m = count($b);

        $prefix = 0;
        while ($prefix < $n && $prefix < $m && $a[$prefix] === $b[$prefix]) {
            ++$prefix;
        }
        $suffix = 0;
        while ($suffix < $n - $prefix && $suffix < $m - $prefix && $a[$n - 1 - $suffix] === $b[$m - 1 - $suffix]) {
            ++$suffix;
        }

        $head = [];
        for ($i = 0; $i < $prefix; $i++) {
            $head[] = [' ', $a[$i]];
        }
        $tail = [];
        for ($i = $n - $suffix; $i < $n; $i++) {
            $tail[] = [' ', $a[$i]];
        }

        $a_mid = array_slice($a, $prefix, $n - $prefix - $suffix);
        $b_mid = array_slice($b, $prefix, $m - $prefix - $suffix);

        $middle = self::myers($a_mid, $b_mid, $max_edits);
        if ($middle === null) {
            if ($strict) {
                return null;
            }
            $middle = [];
            foreach ($a_mid as $line) {
                $middle[] = ['-', $line];
            }
            foreach ($b_mid as $line) {
                $middle[] = ['+', $line];
            }
        }

        return array_merge($head, $middle, $tail);
    }

    /**
     * @param list<string> $a
     * @param list<string> $b
     *
     * @return list<array{0: string, 1: string}>|null
     */
    private static function myers(array $a, array $b, int $max_edits): ?array
    {
        $n = count($a);
        $m = count($b);
        if ($n === 0 && $m === 0) {
            return [];
        }
        if ($n === 0 || $m === 0) {
            $ops = [];
            foreach ($a as $line) {
                $ops[] = ['-', $line];
            }
            foreach ($b as $line) {
                $ops[] = ['+', $line];
            }

            return $ops;
        }

        // Compare integers instead of strings.
        $ids = [];
        $ai = [];
        foreach ($a as $line) {
            $ai[] = $ids[$line] ??= count($ids);
        }
        $bi = [];
        foreach ($b as $line) {
            $bi[] = $ids[$line] ??= count($ids);
        }

        $limit = min($n + $m, $max_edits);
        $v = [1 => 0];
        $trace = [];
        $found = false;
        for ($d = 0; $d <= $limit; $d++) {
            $trace[] = $v;
            for ($k = -$d; $k <= $d; $k += 2) {
                if ($k === -$d || ($k !== $d && ($v[$k - 1] ?? -1) < ($v[$k + 1] ?? -1))) {
                    $x = $v[$k + 1] ?? 0;
                } else {
                    $x = ($v[$k - 1] ?? 0) + 1;
                }
                $y = $x - $k;
                while ($x < $n && $y < $m && $ai[$x] === $bi[$y]) {
                    ++$x;
                    ++$y;
                }
                $v[$k] = $x;
                if ($x >= $n && $y >= $m) {
                    $found = true;
                    break 2;
                }
            }
        }

        if (! $found) {
            return null;
        }

        $ops = [];
        $x = $n;
        $y = $m;
        for ($d = count($trace) - 1; $d >= 0; $d--) {
            $v = $trace[$d];
            $k = $x - $y;
            if ($k === -$d || ($k !== $d && ($v[$k - 1] ?? -1) < ($v[$k + 1] ?? -1))) {
                $prev_k = $k + 1;
            } else {
                $prev_k = $k - 1;
            }
            $prev_x = $v[$prev_k] ?? 0;
            $prev_y = $prev_x - $prev_k;

            while ($x > $prev_x && $y > $prev_y) {
                $ops[] = [' ', $a[$x - 1]];
                --$x;
                --$y;
            }
            if ($d > 0) {
                if ($x === $prev_x) {
                    $ops[] = ['+', $b[$y - 1]];
                } else {
                    $ops[] = ['-', $a[$x - 1]];
                }
            }
            $x = $prev_x;
            $y = $prev_y;
        }

        return array_reverse($ops);
    }

    /**
     * Groups an edit script into hunks with CONTEXT lines around each change, cut at MAX_DIFF_BYTES.
     *
     * @param list<array{0: string, 1: string}> $ops
     */
    private static function build_hunks(array $ops): string
    {
        $count = count($ops);
        $changes = [];
        foreach ($ops as $index => [$type]) {
            if ($type !== ' ') {
                $changes[] = $index;
            }
        }

        // Ranges [start, end] of op indexes to print.
        $ranges = [];
        foreach ($changes as $index) {
            $start = max(0, $index - self::CONTEXT);
            $end = min($count - 1, $index + self::CONTEXT);
            $last = count($ranges) - 1;
            if ($last >= 0 && $start <= $ranges[$last][1] + 1) {
                $ranges[$last][1] = max($ranges[$last][1], $end);
            } else {
                $ranges[] = [$start, $end];
            }
        }

        // Line numbers before each op.
        $old_no = [];
        $new_no = [];
        $o = 1;
        $nn = 1;
        foreach ($ops as $index => [$type]) {
            $old_no[$index] = $o;
            $new_no[$index] = $nn;
            if ($type !== '+') {
                ++$o;
            }
            if ($type !== '-') {
                ++$nn;
            }
        }

        $out = '';
        $not_stored = 0;
        foreach ($ranges as [$start, $end]) {
            $old_len = 0;
            $new_len = 0;
            $lines = '';
            for ($i = $start; $i <= $end; $i++) {
                [$type, $text] = $ops[$i];
                if ($type !== '+') {
                    ++$old_len;
                }
                if ($type !== '-') {
                    ++$new_len;
                }
                $lines .= $type . str_replace("\n", ' ', $text) . "\n";
            }

            $header = sprintf(
                '@@ -%d,%d +%d,%d @@',
                $old_len > 0 ? $old_no[$start] : $old_no[$start] - 1,
                $old_len,
                $new_len > 0 ? $new_no[$start] : $new_no[$start] - 1,
                $new_len
            ) . "\n";

            if ($not_stored > 0 || strlen($out) + strlen($header) + strlen($lines) > self::MAX_DIFF_BYTES) {
                $kept_changes = 0;
                if ($out === '') {
                    // Always keep the start of the first hunk.
                    $kept = '';
                    foreach (explode("\n", rtrim($lines, "\n")) as $line) {
                        if (strlen($kept) + strlen($line) > self::MAX_DIFF_BYTES) {
                            break;
                        }
                        $kept .= $line . "\n";
                        if ($line !== '' && $line[0] !== ' ') {
                            ++$kept_changes;
                        }
                    }
                    $out = $header . $kept;
                }
                for ($i = $start; $i <= $end; $i++) {
                    if ($ops[$i][0] !== ' ') {
                        ++$not_stored;
                    }
                }
                $not_stored -= $kept_changes;
                continue;
            }

            $out .= $header . $lines;
        }

        if ($not_stored > 0) {
            $out .= '\\ ' . $not_stored . "\n";
        }

        return $out;
    }

    /**
     * Parsed diff: totals, split flag and hunks.
     *
     * @return array{added: int, removed: int, split: bool, truncated: int, hunks: list<array{header: string, lines: list<array{type: string, text: string, old: int, new: int}>}>}
     */
    public static function parse(string $diff): array
    {
        $result = ['added' => 0, 'removed' => 0, 'split' => false, 'truncated' => 0, 'hunks' => []];
        $lines = explode("\n", rtrim($diff, "\n"));
        $first = array_shift($lines);
        if (preg_match('/^#kac-diff \d+ \+(\d+) -(\d+)( split)?/', (string) $first, $m) === 1) {
            $result['added'] = (int) $m[1];
            $result['removed'] = (int) $m[2];
            $result['split'] = ! empty($m[3]);
        }

        $hunk = null;
        $old = 0;
        $new = 0;
        foreach ($lines as $line) {
            if (preg_match('/^@@ -(\d+),(\d+) \+(\d+),(\d+) @@/', $line, $m) === 1) {
                if ($hunk !== null) {
                    $result['hunks'][] = $hunk;
                }
                $hunk = ['header' => $m[0], 'lines' => []];
                $old = (int) $m[1] - ((int) $m[2] > 0 ? 0 : -1);
                $new = (int) $m[3] - ((int) $m[4] > 0 ? 0 : -1);
                continue;
            }
            if (str_starts_with($line, '\\ ')) {
                $result['truncated'] = (int) substr($line, 2);
                continue;
            }
            if ($hunk === null || $line === '') {
                continue;
            }
            $type = $line[0];
            if (! in_array($type, [' ', '-', '+'], true)) {
                continue;
            }
            $hunk['lines'][] = [
                'type' => $type,
                'text' => substr($line, 1),
                'old' => $type !== '+' ? $old : 0,
                'new' => $type !== '-' ? $new : 0,
            ];
            if ($type !== '+') {
                ++$old;
            }
            if ($type !== '-') {
                ++$new;
            }
        }
        if ($hunk !== null) {
            $result['hunks'][] = $hunk;
        }

        return $result;
    }

    /**
     * Plain-text form for CSV export and personal data export: the hunks without the header line.
     */
    public static function to_text(string $diff): string
    {
        $parsed = self::parse($diff);
        $text = sprintf('+%d -%d', $parsed['added'], $parsed['removed']) . "\n";
        foreach ($parsed['hunks'] as $hunk) {
            $text .= $hunk['header'] . "\n";
            foreach ($hunk['lines'] as $line) {
                $text .= $line['type'] . $line['text'] . "\n";
            }
        }
        if ($parsed['truncated'] > 0) {
            /* translators: %d: number of lines */
            $text .= sprintf(__('… %d more changed lines not stored', 'kovalenko-admin-change-audit'), $parsed['truncated']) . "\n";
        }

        return rtrim($text, "\n");
    }

    /**
     * GitHub-style unified view: gutter line numbers, red removals, green additions, word highlights.
     */
    public static function render(string $label, string $diff): string
    {
        $parsed = self::parse($diff);

        $summary = sprintf(
            /* translators: 1: number of changed places, 2: added lines, 3: removed lines */
            _n('%1$s change · +%2$s −%3$s lines', '%1$s changes · +%2$s −%3$s lines', count($parsed['hunks']), 'kovalenko-admin-change-audit'),
            number_format_i18n(count($parsed['hunks'])),
            number_format_i18n($parsed['added']),
            number_format_i18n($parsed['removed'])
        );

        $html = '<div class="kac-udiff-wrap"><div class="kac-udiff-title"><strong>' . esc_html($label) . '</strong> '
            . '<span class="kac-udiff-stats"><span class="kac-add">+' . esc_html(number_format_i18n($parsed['added'])) . '</span> '
            . '<span class="kac-del">−' . esc_html(number_format_i18n($parsed['removed'])) . '</span></span> '
            . '<span class="description">' . esc_html($summary) . '</span></div>';

        $html .= '<table class="kac-udiff" role="presentation"><tbody>';
        foreach ($parsed['hunks'] as $hunk) {
            $html .= '<tr class="kac-udiff-hunk"><td class="kac-ln" aria-hidden="true">…</td><td class="kac-ln" aria-hidden="true">…</td><td class="kac-code">' . esc_html($hunk['header']) . '</td></tr>';

            $lines = $hunk['lines'];
            $count = count($lines);
            for ($i = 0; $i < $count; $i++) {
                if ($lines[$i]['type'] !== '-') {
                    $html .= self::render_line($lines[$i], esc_html($lines[$i]['text']));
                    continue;
                }

                // A run of removed lines followed by added lines: pair them up for word highlights.
                $removed = [];
                while ($i < $count && $lines[$i]['type'] === '-') {
                    $removed[] = $lines[$i++];
                }
                $added = [];
                while ($i < $count && $lines[$i]['type'] === '+') {
                    $added[] = $lines[$i++];
                }
                --$i;

                $removed_html = array_map(static fn (array $line): string => esc_html($line['text']), $removed);
                $added_html = array_map(static fn (array $line): string => esc_html($line['text']), $added);
                $pairs = min(count($removed), count($added));
                for ($p = 0; $p < $pairs; $p++) {
                    $words = self::word_highlight($removed[$p]['text'], $added[$p]['text']);
                    if ($words !== null) {
                        [$removed_html[$p], $added_html[$p]] = $words;
                    }
                }
                foreach ($removed as $index => $line) {
                    $html .= self::render_line($line, $removed_html[$index]);
                }
                foreach ($added as $index => $line) {
                    $html .= self::render_line($line, $added_html[$index]);
                }
            }
        }
        $html .= '</tbody></table>';

        $notes = [];
        if ($parsed['truncated'] > 0) {
            $notes[] = sprintf(
                /* translators: %s: number of lines */
                _n('%s more changed line was not stored to keep the log small.', '%s more changed lines were not stored to keep the log small.', $parsed['truncated'], 'kovalenko-admin-change-audit'),
                number_format_i18n($parsed['truncated'])
            );
        }
        if ($parsed['split']) {
            $notes[] = __('Very long lines were split at ; { } , and tags, so line numbers count those pieces.', 'kovalenko-admin-change-audit');
        }
        if ($notes !== []) {
            $html .= '<p class="description kac-udiff-note">' . esc_html(implode(' ', $notes)) . '</p>';
        }

        return $html . '</div>';
    }

    /**
     * @param array{type: string, text: string, old: int, new: int} $line
     */
    private static function render_line(array $line, string $code_html): string
    {
        $class = ['-' => 'kac-udiff-del', '+' => 'kac-udiff-add', ' ' => 'kac-udiff-ctx'][$line['type']] ?? 'kac-udiff-ctx';
        $sign = ['-' => '−', '+' => '+', ' ' => ' '][$line['type']] ?? ' ';
        $sr = ['-' => __('Removed:', 'kovalenko-admin-change-audit'), '+' => __('Added:', 'kovalenko-admin-change-audit'), ' ' => ''][$line['type']] ?? '';

        return '<tr class="' . esc_attr($class) . '">'
            . '<td class="kac-ln">' . ($line['old'] > 0 ? esc_html((string) $line['old']) : '') . '</td>'
            . '<td class="kac-ln">' . ($line['new'] > 0 ? esc_html((string) $line['new']) : '') . '</td>'
            . '<td class="kac-code"><span class="kac-sign" aria-hidden="true">' . esc_html($sign) . '</span>'
            . ($sr !== '' ? '<span class="screen-reader-text">' . esc_html($sr) . ' </span>' : '')
            . $code_html . '</td></tr>';
    }

    /**
     * Escaped HTML of a removed/added line pair with the changed words wrapped in del/ins, or null when the
     * lines are too different for highlights to help.
     *
     * @return array{0: string, 1: string}|null
     */
    private static function word_highlight(string $old, string $new): ?array
    {
        $flags = PREG_SPLIT_DELIM_CAPTURE | PREG_SPLIT_NO_EMPTY;
        $a = preg_split('/(\s+|[^\p{L}\p{N}_\-]+)/u', $old, -1, $flags);
        $b = preg_split('/(\s+|[^\p{L}\p{N}_\-]+)/u', $new, -1, $flags);
        if (! is_array($a) || ! is_array($b) || $a === [] || $b === []) {
            return null;
        }

        $ops = self::ops($a, $b, self::MAX_WORD_EDITS, true);
        if ($ops === null) {
            return null;
        }

        $same = 0;
        foreach ($ops as [$type, $text]) {
            if ($type === ' ') {
                $same += strlen($text);
            }
        }
        $total = strlen($old) + strlen($new);
        // Mostly rewritten lines read better without confetti highlights.
        if ($total === 0 || 2 * $same / $total < 0.4) {
            return null;
        }

        $left = '';
        $right = '';
        foreach ($ops as [$type, $text]) {
            if ($type === ' ') {
                $left .= esc_html($text);
                $right .= esc_html($text);
            } elseif ($type === '-') {
                $left .= '<del>' . esc_html($text) . '</del>';
            } else {
                $right .= '<ins>' . esc_html($text) . '</ins>';
            }
        }

        return [str_replace('</del><del>', '', $left), str_replace('</ins><ins>', '', $right)];
    }
}
