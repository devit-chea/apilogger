<?php

namespace GDI\ApiLogger\Support;

/**
 * Statistics that can be added up: calls, errors, the count / sum / maximum of durations, and the number of calls
 * per duration range (buckets b0..b16). The hourly summary table (api_logger_stats) stores exactly these, so a
 * period is the sum of its hours, and the 95th percentile is estimated from the ranges.
 */
class StatsAggregate
{
    /** Upper bounds (ms) of the duration ranges b0..b15; b16 is everything above the last one. */
    public const BOUNDS = [5, 10, 25, 50, 100, 200, 300, 500, 750, 1000, 1500, 2000, 3000, 5000, 10000, 30000];

    /** Column names of the counters, in order. */
    public static function counters(): array
    {
        return array_merge(['calls', 'errors', 'duration_count', 'duration_sum'], self::buckets());
    }

    /** @return string[] b0 .. b16 */
    public static function buckets(): array
    {
        return array_map(fn ($i) => "b{$i}", range(0, count(self::BOUNDS)));
    }

    /** SELECT list that aggregates raw api_loggers rows into the counters (portable SQL). */
    public static function rawSelect(): string
    {
        $parts = [
            'COUNT(*) AS calls',
            'SUM(CASE WHEN status_code IS NULL OR status_code = 0 OR status_code >= 400 THEN 1 ELSE 0 END) AS errors',
            'COUNT(duration) AS duration_count',
            'SUM(duration) AS duration_sum',
            'MAX(duration) AS duration_max',
        ];
        $lower = null;
        foreach (self::BOUNDS as $i => $upper) {
            $range   = $lower === null ? "duration <= {$upper}" : "duration > {$lower} AND duration <= {$upper}";
            $parts[] = "SUM(CASE WHEN {$range} THEN 1 ELSE 0 END) AS b{$i}";
            $lower   = $upper;
        }
        $parts[] = 'SUM(CASE WHEN duration > ' . $lower . ' THEN 1 ELSE 0 END) AS b' . count(self::BOUNDS);

        return implode(', ', $parts);
    }

    /** SELECT list that adds up rows of the summary table. */
    public static function summedSelect(): string
    {
        $parts = array_map(fn ($c) => "SUM({$c}) AS {$c}", self::counters());
        $parts[] = 'MAX(duration_max) AS duration_max';

        return implode(', ', $parts);
    }

    /** One result row as plain numbers. */
    public static function fromRow(object|array $row): array
    {
        $row = (array) $row;
        $out = [];
        foreach (self::counters() as $c) {
            $out[$c] = $c === 'duration_sum' ? (float) ($row[$c] ?? 0) : (int) ($row[$c] ?? 0);
        }
        $out['duration_max'] = isset($row['duration_max']) ? (float) $row['duration_max'] : null;

        return $out;
    }

    public static function add(?array $a, array $b): array
    {
        if ($a === null) {
            return $b;
        }
        foreach (self::counters() as $c) {
            $a[$c] += $b[$c];
        }
        $a['duration_max'] = $a['duration_max'] === null ? $b['duration_max'] : ($b['duration_max'] === null ? $a['duration_max'] : max($a['duration_max'], $b['duration_max']));

        return $a;
    }

    /** The figures the Statistics page shows. */
    public static function summary(?array $a): array
    {
        $calls = $a['calls'] ?? 0;
        if (!$calls) {
            return ['calls' => 0, 'errors' => 0, 'error_rate' => null, 'avg_ms' => null, 'p95_ms' => null, 'max_ms' => null];
        }
        $n = $a['duration_count'];

        return [
            'calls'      => $calls,
            'errors'     => $a['errors'],
            'error_rate' => round($a['errors'] * 100 / $calls, 1),
            'avg_ms'     => $n ? round($a['duration_sum'] / $n, 1) : null,
            'p95_ms'     => $n ? self::percentile($a, 0.95) : null,
            'max_ms'     => $a['duration_max'] !== null ? round($a['duration_max'], 1) : null,
        ];
    }

    /**
     * Percentile estimated from the duration ranges: the range holding the wanted rank, interpolated linearly
     * inside it, and never above the real maximum.
     */
    public static function percentile(array $a, float $p): ?float
    {
        $n = $a['duration_count'];
        if (!$n) {
            return null;
        }
        $rank  = (int) floor($p * ($n - 1)) + 1; // same rank as the exact percentile (sorted, 0-based floor(p*(n-1)))
        $max   = (float) $a['duration_max'];
        $seen  = 0;
        $lower = 0.0;
        foreach (self::buckets() as $i => $bucket) {
            $count = $a[$bucket];
            $upper = min(self::BOUNDS[$i] ?? $max, $max);
            if ($count > 0 && $seen + $count >= $rank) {
                $lower = min($lower, $upper);

                return round($lower + ($upper - $lower) * ($rank - $seen) / $count, 1);
            }
            $seen += $count;
            $lower = (float) (self::BOUNDS[$i] ?? $lower);
        }

        return round($max, 1);
    }
}
