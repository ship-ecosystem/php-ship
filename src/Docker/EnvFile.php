<?php

declare(strict_types=1);

namespace Ship\Docker;

/** Reads dotenv assignments without expanding variable references. */
final class EnvFile
{
    private const ASSIGNMENT = '/^(\h*(?:export\h+)?([A-Za-z_][A-Za-z0-9_.-]*)\h*=\h*)(.*)$/D';

    /**
     * @param array<string, string> $defaults
     * @param array<string, string> $managed
     */
    public static function update(string $path, array $defaults, array $managed = []): void
    {
        $lines = is_file($path) ? file($path) : [];
        if ($lines === false) {
            return;
        }
        $contents = implode('', $lines);
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $bom = str_starts_with($contents, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $present = [];
        foreach (self::assignments($lines) as [$key, $value, $start, $end, $prefix, $suffix]) {
            if ($end === null) {
                return;
            }
            $present[$key] = true;
            if (!isset($managed[$key]) || $managed[$key] === $value) {
                continue;
            }
            $ending = substr($lines[$end], strlen(rtrim($lines[$end], "\r\n")));
            $lines[$start] = ($start === 0 ? $bom : '') . $prefix . self::quote($managed[$key]) . $suffix . $ending;
            for ($index = $start + 1; $index <= $end; $index++) {
                unset($lines[$index]);
            }
        }

        $updated = implode('', $lines);
        foreach (array_diff_key($managed + $defaults, $present) as $key => $value) {
            if ($updated !== '' && $updated !== $bom && !str_ends_with($updated, "\n")) {
                $updated .= $newline;
            }
            $updated .= $key . '=' . self::quote($value) . $newline;
        }
        if ($updated !== $contents || !is_file($path)) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * Remove comments and sort dotenv assignments without changing how their references resolve.
     * @param ?\Closure(string): string $section Names in the order sections should appear.
     * @param array<string, string> $managed Settings whose references are supplied by Ship.
     */
    public static function organize(string $path, ?\Closure $section = null, array $managed = []): void
    {
        $contents = (string) file_get_contents($path);
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $bom = str_starts_with($contents, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $lines = explode($newline, substr($contents, strlen($bom)));
        $assignments = [];
        foreach (self::assignments($lines) as $assignment) {
            $assignments[$assignment[2]] = $assignment;
        }
        $records = $keys = $values = $positions = [];
        $uncommented = $lines;
        $sortable = true;

        for ($index = 0, $count = count($lines); $index < $count; $index++) {
            $line = $lines[$index];
            if (str_starts_with(ltrim($line), '#')) {
                unset($uncommented[$index]);
                continue;
            }
            if (trim($line) === '') {
                continue;
            }
            if (!isset($assignments[$index])) {
                $sortable = false;
                continue;
            }
            [$key, $value, , $end, , $suffix] = $assignments[$index];
            // Past this point lines may be part of an incomplete value or shell continuation.
            if ($end === null || str_ends_with(rtrim($lines[$end]), '\\')) {
                $sortable = false;
                break;
            }
            $record = array_slice($lines, $index, $end - $index + 1);
            if (str_starts_with(ltrim($suffix), '#')) {
                $uncommented[$end] = rtrim(substr($lines[$end], 0, -strlen($suffix)), " \t");
                $record[count($record) - 1] = $uncommented[$end];
            }
            $records[$index] = $record;
            $keys[$index] = $key;
            $values[$index] = $value;
            $positions[$key][] = $index;
            $index = $end;
        }

        $before = [];
        foreach ($values as $index => $value) {
            $key = $keys[$index];
            preg_match_all('/\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $value, $references);
            // Preserve the original order of existing references and duplicate definitions.
            foreach ([$key, ...$references[1]] as $reference) {
                foreach ($positions[$reference] ?? [] as $position) {
                    if ($position === $index) {
                        continue;
                    }
                    if ($reference !== $key && ($managed[$key] ?? null) === $value) {
                        $before[$index][$position] = true;
                        continue;
                    }
                    [$first, $last] = $position < $index ? [$position, $index] : [$index, $position];
                    $before[$last][$first] = true;
                }
            }
        }

        $groups = array_map($section ?? static fn (string $key): string => '', $keys);
        uksort($records, static fn (int $a, int $b): int => [$groups[$a], $keys[$a], $a] <=> [$groups[$b], $keys[$b], $b]);
        $ordered = [];
        $lastGroup = null;
        $visiting = [];
        $cycle = false;
        $emit = static function (int $key) use (&$emit, &$records, &$ordered, &$lastGroup, &$visiting, &$cycle, $before, $groups): void {
            if (!isset($records[$key])) {
                return;
            }
            if (isset($visiting[$key])) {
                $cycle = true;

                return;
            }
            $visiting[$key] = true;
            foreach (array_keys($before[$key] ?? []) as $dependency) {
                $emit($dependency);
            }
            if ($lastGroup !== null && $lastGroup !== $groups[$key]) {
                $ordered[] = '';
            }
            $lastGroup = $groups[$key];
            array_push($ordered, ...$records[$key]);
            unset($records[$key], $visiting[$key]);
        };
        foreach (array_keys($records) as $key) {
            $emit($key);
        }

        if ($ordered !== [] && str_ends_with($contents, "\n")) {
            $ordered[] = '';
        }
        $updated = $bom . implode($newline, $sortable && !$cycle ? $ordered : $uncommented);
        if ($updated !== $contents) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * @return array<string, string>
     */
    public static function parse(string $path): array
    {
        if (!is_file($path)) {
            return [];
        }

        $values = [];
        $lines = file($path);
        foreach (self::assignments($lines === false ? [] : $lines) as [$key, $value]) {
            $values[$key] = $value;
        }

        return $values;
    }

    /** @param \Closure(string, string): bool $remove */
    public static function removeWhere(string $path, \Closure $remove): void
    {
        if (!is_file($path) || ($lines = file($path)) === false) {
            return;
        }
        $previous = implode('', $lines);
        foreach (self::assignments($lines) as [$key, $value, $start, $end]) {
            if ($end !== null && $remove($key, $value)) {
                for ($index = $start; $index <= $end; $index++) {
                    unset($lines[$index]);
                }
            }
        }

        $bom = !isset($lines[0]) && str_starts_with($previous, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $updated = $bom . implode('', $lines);
        if ($updated !== $previous) {
            file_put_contents($path, $updated);
        }
    }

    /**
     * @param list<string> $lines
     * @return iterable<array{string, string, int, ?int, string, string}>
     */
    private static function assignments(array $lines): iterable
    {
        $count = count($lines);

        for ($index = 0; $index < $count; $index++) {
            $line = $lines[$index];
            // Strip a UTF-8 BOM, which would otherwise become part of the first key.
            if ($index === 0) {
                $line = preg_replace('/^\xEF\xBB\xBF/', '', $line) ?? $line;
            }

            if (preg_match(self::ASSIGNMENT, rtrim($line, "\r\n"), $match) !== 1) {
                continue;
            }

            [, $prefix, $key, $value] = $match;
            $start = $index;
            $end = $index;
            $suffix = '';
            // A trailing ` # comment` is stripped from an unquoted value. For a quoted value,
            // the closing quote ends the value and anything after it is dropped.
            if (self::isQuoted($value)) {
                $quoted = $value;
                $closing = self::closingQuote($quoted);
                while ($closing === false && $index + 1 < $count) {
                    $quoted .= "\n" . rtrim($lines[++$index], "\r\n");
                    $closing = self::closingQuote($quoted);
                }
                if ($closing !== false) {
                    $suffix = substr($quoted, $closing + 1);
                    $value = substr($quoted, 1, $closing - 1);
                    if ($quoted[0] === '"') {
                        $value = (string) preg_replace('/\\\\(["\\\\])/', '$1', $value);
                    }
                }
                $end = $closing === false ? null : $index;
            } else {
                if (preg_match('/\h+#/', $value, $comment, PREG_OFFSET_CAPTURE) === 1) {
                    $offset = $comment[0][1];
                    $suffix = substr($value, $offset);
                    $value = substr($value, 0, $offset);
                } elseif (str_starts_with($value, '#') && preg_match('/\h$/D', $prefix) === 1) {
                    $suffix = ' ' . $value;
                    $value = '';
                }
                $value = rtrim($value);
            }

            yield [$key, $value, $start, $end, $prefix, $suffix];
        }
    }

    private static function quote(string $value): string
    {
        return preg_match('/[\s#"\'$\\\\]/', $value) === 1
            ? '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"'
            : $value;
    }

    private static function isQuoted(string $value): bool
    {
        return str_starts_with($value, '"') || str_starts_with($value, "'");
    }

    private static function closingQuote(string $value): int|false
    {
        if ($value[0] === "'") {
            return strpos($value, "'", 1);
        }

        $length = strlen($value);
        for ($index = 1; $index < $length; $index++) {
            if ($value[$index] === '\\') {
                $index++;
            } elseif ($value[$index] === '"') {
                return $index;
            }
        }

        return false;
    }
}
