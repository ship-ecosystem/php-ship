<?php

declare(strict_types=1);

namespace Ship\Docker;

/** Reads dotenv assignments without expanding variable references. */
final class EnvFile
{
    private const ASSIGNMENT = '/^\h*(?:export\h+)?([A-Za-z_][A-Za-z0-9_.-]*)\h*=\h*(.*)$/D';

    /**
     * Sort ordinary dotenv assignments without changing how their references resolve.
     * @param ?\Closure(string): string $section Names in the order sections should appear.
     */
    public static function organize(string $path, ?\Closure $section = null): void
    {
        $contents = (string) file_get_contents($path);
        $newline = str_contains($contents, "\r\n") ? "\r\n" : "\n";
        $bom = str_starts_with($contents, "\xEF\xBB\xBF") ? "\xEF\xBB\xBF" : '';
        $lines = explode($newline, substr($contents, strlen($bom)));
        $records = [];
        $values = [];
        $pending = [];
        $preamble = [];

        foreach ($lines as $line) {
            if (trim($line) === '' || str_starts_with(ltrim($line), '#')) {
                $pending[] = $line;
                continue;
            }
            if (preg_match(self::ASSIGNMENT, $line, $match) !== 1) {
                return;
            }
            [, $key, $value] = $match;
            // Reordering duplicate assignments or multiline values can change their meaning.
            if (isset($records[$key]) || str_ends_with(rtrim($value), '\\')
                || (self::isQuoted($value) && self::closingQuote($value) === false)) {
                return;
            }
            if ($records === []) {
                foreach ($pending as $index => $comment) {
                    if (trim($comment) === '') {
                        $preamble = array_slice($pending, 0, $index + 1);
                    }
                }
                $pending = array_slice($pending, count($preamble));
            }
            if ($section !== null) {
                while ($pending !== [] && trim($pending[0]) === '') {
                    array_shift($pending);
                }
            }
            $records[$key] = [...$pending, $line];
            $values[$key] = $value;
            $pending = [];
        }

        $positions = array_flip(array_keys($records));
        $before = [];
        foreach ($values as $key => $value) {
            preg_match_all('/\$\{?([A-Za-z_][A-Za-z0-9_]*)/', $value, $references);
            foreach ($references[1] as $reference) {
                if (!isset($positions[$reference]) || $reference === $key) {
                    continue;
                }
                [$first, $last] = $positions[$reference] < $positions[$key] ? [$reference, $key] : [$key, $reference];
                $before[$last][$first] = true;
            }
        }

        $groups = array_map($section ?? static fn (string $key): string => '', array_combine(array_keys($records), array_keys($records)));
        uksort($records, static fn (string $a, string $b): int => [$groups[$a], $a] <=> [$groups[$b], $b]);
        $ordered = $preamble;
        $lastGroup = null;
        $emit = static function (string $key) use (&$emit, &$records, &$ordered, &$lastGroup, $before, $groups): void {
            if (!isset($records[$key])) {
                return;
            }
            foreach (array_keys($before[$key] ?? []) as $dependency) {
                $emit($dependency);
            }
            if ($lastGroup !== null && $lastGroup !== $groups[$key]) {
                $ordered[] = '';
            }
            $lastGroup = $groups[$key];
            array_push($ordered, ...$records[$key]);
            unset($records[$key]);
        };
        foreach (array_keys($records) as $key) {
            $emit($key);
        }

        $updated = $bom . implode($newline, [...$ordered, ...$pending]);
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
     * @return iterable<array{string, string, int, ?int}>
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

            if (preg_match(self::ASSIGNMENT, rtrim($line), $match) !== 1) {
                continue;
            }

            [, $key, $value] = $match;
            $start = $index;
            $end = $index;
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
                    $value = substr($quoted, 1, $closing - 1);
                    if ($quoted[0] === '"') {
                        $value = (string) preg_replace('/\\\\(["\\\\])/', '$1', $value);
                    }
                }
                $end = $closing === false ? null : $index;
            } else {
                $hashPos = strpos($value, ' #');

                if ($hashPos !== false) {
                    $value = rtrim(substr($value, 0, $hashPos));
                }
            }

            yield [$key, $value, $start, $end];
        }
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
