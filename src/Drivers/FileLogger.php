<?php

namespace GDI\ApiLogger\Drivers;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Pagination\LengthAwarePaginator;

class FileLogger extends AbstractLogger
{
    protected string $path;
    protected int $maxEntries;

    public function __construct()
    {
        $this->path       = storage_path(config('apilogger.log_file', 'logs/apilogger.log'));
        $this->maxEntries = (int) config('apilogger.max_entries', 1000);
    }

    /** {@inheritdoc} */
    public function save(array $data): void
    {
        $entries   = $this->readAll();
        $entries[] = $data;

        // Prune oldest entries if limit exceeded
        if ($this->maxEntries > 0 && count($entries) > $this->maxEntries) {
            $entries = array_slice($entries, -$this->maxEntries);
        }

        $this->write($entries);
    }

    /** {@inheritdoc} */
    public function all(int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        $entries = $this->filtered($filters);

        $total   = count($entries);
        $page    = LengthAwarePaginator::resolveCurrentPage();
        $items   = array_slice($entries, ($page - 1) * $perPage, $perPage);

        return new LengthAwarePaginator($items, $total, $perPage, $page, [
            'path' => LengthAwarePaginator::resolveCurrentPath(),
        ]);
    }

    /** {@inheritdoc} */
    public function find(mixed $id): ?array
    {
        foreach ($this->readAll() as $entry) {
            if (($entry['id'] ?? null) === $id) {
                return $entry;
            }
        }
        return null;
    }

    /** {@inheritdoc} */
    public function clear(): void
    {
        $this->write([]);
    }

    public function byCorrelation(string $correlationId, int $limit = 50): array
    {
        $matches = array_filter($this->readAll(), fn ($e) => ($e['correlation_id'] ?? null) === $correlationId);

        return array_slice(array_values($matches), 0, $limit);
    }

    public function export(array $filters = []): iterable
    {
        foreach ($this->filtered($filters) as $entry) {
            unset($entry['payload'], $entry['response'], $entry['payload_raw'], $entry['headers'], $entry['response_headers']);
            yield $entry;
        }
    }

    public function prune(CarbonInterface $before): int
    {
        $entries = $this->readAll();
        $kept    = array_values(array_filter($entries, fn ($e) => !isset($e['logged_at']) || Carbon::parse($e['logged_at'])->gte($before)));
        $this->write($kept);

        return count($entries) - count($kept);
    }

    public function stats(CarbonInterface $since, string $groupBy = 'service', ?string $direction = null, int $limit = 15): array
    {
        $entries = array_filter($this->readAll(), fn ($e) => isset($e['logged_at'])
            && Carbon::parse($e['logged_at'])->gte($since)
            && ($direction === null || ($e['direction'] ?? 'inbound') === $direction));

        $groups = [];
        foreach ($entries as $e) {
            $label = $e[$groupBy] ?? null;
            $key   = $label === null ? "\0" : (string) $label;
            $groups[$key]['label'] = $label;
            $groups[$key]['statuses'][]  = $e['status_code'] ?? null;
            $groups[$key]['durations'][] = $e['duration'] ?? null;
        }
        $groups = array_map(fn ($g) => ['label' => $g['label']] + self::summarise($g['statuses'], $g['durations']), $groups);
        usort($groups, fn ($a, $b) => $b['calls'] <=> $a['calls']);

        return [
            'totals' => self::summarise(array_column($entries, 'status_code'), array_map(fn ($e) => $e['duration'] ?? null, $entries)),
            'groups' => array_slice($groups, 0, $limit),
        ];
    }

    // -------------------------------------------------------------------------

    /** Entries matching the dashboard filters, newest first. */
    protected function filtered(array $filters): array
    {
        $entries = array_reverse($this->readAll());
        $has = fn ($key) => isset($filters[$key]) && $filters[$key] !== '' && $filters[$key] !== null;

        if ($has('method')) {
            $entries = array_filter($entries, fn ($e) => strtoupper($e['method'] ?? '') === strtoupper($filters['method']));
        }
        if ($has('status_code')) {
            $entries = array_filter($entries, fn ($e) => (string) ($e['status_code'] ?? '') === (string) $filters['status_code']);
        }
        if ($has('url')) {
            $entries = array_filter($entries, fn ($e) => str_contains($e['url'] ?? '', $filters['url']));
        }
        if ($has('direction')) {
            $entries = array_filter($entries, fn ($e) => ($e['direction'] ?? 'inbound') === $filters['direction']);
        }
        if ($has('client')) {
            $entries = array_filter($entries, fn ($e) => str_starts_with((string) ($e['client'] ?? ''), $filters['client']));
        }
        if ($has('service')) {
            $entries = array_filter($entries, fn ($e) => str_contains((string) ($e['service'] ?? ''), $filters['service']));
        }
        if ($has('q')) {
            $q = trim($filters['q']);
            $entries = array_filter($entries, fn ($e) => in_array($q, [$e['id'] ?? null, $e['correlation_id'] ?? null, $e['message_id'] ?? null, $e['parent_log_id'] ?? null], true));
        }
        foreach (['from' => 'startOfDay', 'to' => 'endOfDay'] as $key => $edge) {
            if ($has($key)) {
                try {
                    $limit = Carbon::parse($filters[$key])->{$edge}();
                } catch (\Throwable) {
                    continue;
                }
                $entries = array_filter($entries, fn ($e) => isset($e['logged_at'])
                    && ($key === 'from' ? Carbon::parse($e['logged_at'])->gte($limit) : Carbon::parse($e['logged_at'])->lte($limit)));
            }
        }

        return array_values($entries);
    }

    protected function readAll(): array
    {
        if (!file_exists($this->path)) {
            return [];
        }
        $contents = file_get_contents($this->path);
        if (empty($contents)) {
            return [];
        }
        $data = json_decode($contents, true);
        return is_array($data) ? $data : [];
    }

    protected function write(array $entries): void
    {
        $dir = dirname($this->path);
        if (!is_dir($dir)) {
            mkdir($dir, 0755, true);
        }
        file_put_contents($this->path, json_encode($entries, JSON_PRETTY_PRINT));
    }
}
