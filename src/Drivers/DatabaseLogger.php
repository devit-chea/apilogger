<?php

namespace GDI\ApiLogger\Drivers;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use GDI\ApiLogger\Audit\HashChain;
use GDI\ApiLogger\Models\ApiLogger;
use GDI\ApiLogger\Models\ApiLoggerResponse;
use GDI\ApiLogger\Support\StatsAggregate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class DatabaseLogger extends AbstractLogger
{
    /** Columns of api_loggers, cached per process (see existingColumns()). */
    protected static ?array $columnCache = null;

    /** {@inheritdoc} */
    public function save(array $data): void
    {
        $columns = $this->onlyExistingColumns($this->columns($data));
        $blobs   = $this->blobColumns($data);

        DB::transaction(function () use ($columns, $blobs) {
            if (HashChain::enabled() && $this->hasColumn('entry_hash')) {
                $head = $this->lockChainHead();
                $columns['previous_hash'] = $head?->last_hash;
                $columns['entry_hash']    = HashChain::entryHash($columns, $blobs['payload'] ?? null, $blobs['response'] ?? null, $head?->last_hash);
            }

            $apiLogger = (new ApiLogger)->forceFill($columns);
            $apiLogger->save();

            ApiLoggerResponse::create(['api_logger_id' => $apiLogger->id] + $blobs);

            if (isset($columns['entry_hash'])) {
                DB::table('api_logger_chain')->where('id', 1)->update([
                    'last_log_id' => $columns['log_id'],
                    'last_hash'   => $columns['entry_hash'],
                    'entries'     => DB::raw('entries + 1'),
                    'updated_at'  => now(),
                ]);
            }
        });
    }

    /**
     * The api_loggers row for a log entry. Override to store extra columns of your own:
     *   protected function columns(array $data): array { return parent::columns($data) + ['tenant_id' => ...]; }
     */
    protected function columns(array $data): array
    {
        return [
            'log_id'             => $data['id'],
            'direction'          => $data['direction'] ?? 'inbound',
            'parent_log_id'      => $data['parent_log_id'] ?? null,
            'correlation_id'     => $data['correlation_id'] ?? null,
            'message_id'         => $data['message_id'] ?? null,
            'client'             => $data['client'] ?? null,
            'service'            => $data['service'] ?? null,
            'exchange_user'      => $data['exchange_user'] ?? null,
            'represented_party'  => $data['represented_party'] ?? null,
            'xroad_request_hash' => $data['xroad_request_hash'] ?? null,
            'request_hash'       => $data['request_hash'] ?? null,
            'response_hash'      => $data['response_hash'] ?? null,
            'method'             => $data['method'],
            'url'                => $data['url'],
            'ip'                 => $data['ip'] ?? null,
            'status_code'        => $data['status_code'] ?? null,
            'duration'           => $data['duration'] ?? null,
            'controller'         => $data['controller'] ?? null,
            'action'             => $data['action'] ?? null,
            'models'             => $data['models'] ?? null,
            'user_id'            => $data['user_id'] ?? null,
            'logged_at'          => $data['logged_at'],
        ];
    }

    /** The api_logger_responses row (large bodies). */
    protected function blobColumns(array $data): array
    {
        return [
            'response'         => $data['response'] ?? null,
            'response_headers' => $data['response_headers'] ?? null,
            'payload'          => $data['payload'] ?? null,
            'payload_raw'      => $data['payload_raw'] ?? null,
            'headers'          => $data['headers'] ?? null,
        ];
    }

    /** {@inheritdoc} */
    public function all(int $perPage = 20, array $filters = []): LengthAwarePaginator
    {
        return $this->filtered($filters)->orderByDesc('logged_at')->orderByDesc('id')->paginate($perPage);
    }

    /** {@inheritdoc} */
    public function find(mixed $id): ?array
    {
        $log = ApiLogger::where('log_id', $id)->with('response')->first();

        if (!$log) {
            return null;
        }

        $data = $log->toArray();
        $data['logged_at'] = $log->getRawOriginal('logged_at');

        // The bodies live in api_logger_responses. Tables upgraded from 1.x may still have body columns of the same
        // names on api_loggers: read the relation explicitly (a `response` column would hide it), and fall back to
        // those columns for entries logged before the upgrade, which have no api_logger_responses row.
        $body  = $log->getRelationValue('response');
        $own   = $log->getAttributes();
        foreach (['response', 'response_headers', 'payload', 'payload_raw', 'headers'] as $field) {
            $data[$field] = $body ? $body->{$field} : ($own[$field] ?? null);
        }

        return $data;
    }

    /** {@inheritdoc} */
    public function clear(): void
    {
        // TRUNCATE does not cascade, and MySQL refuses to truncate a table another table references.
        Schema::disableForeignKeyConstraints();
        try {
            ApiLoggerResponse::truncate();
            ApiLogger::truncate();
        } finally {
            Schema::enableForeignKeyConstraints();
        }

        if (Schema::hasTable('api_logger_chain')) {
            DB::table('api_logger_chain')->delete();
        }
        if ($this->statsTableExists()) {
            DB::table('api_logger_stats')->delete();
        }
    }

    public function byCorrelation(string $correlationId, int $limit = 50): array
    {
        if (!$this->hasColumn('correlation_id')) {
            return [];
        }

        return ApiLogger::where('correlation_id', $correlationId)
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->map(fn (ApiLogger $log) => ['logged_at' => $log->getRawOriginal('logged_at')] + $log->toArray())
            ->all();
    }

    public function export(array $filters = []): iterable
    {
        foreach ($this->filtered($filters)->orderByDesc('id')->cursor() as $log) {
            yield ['logged_at' => $log->getRawOriginal('logged_at')] + $log->getAttributes();
        }
    }

    public function prune(CarbonInterface $before): int
    {
        $deleted = 0;
        do {
            $ids = ApiLogger::where('logged_at', '<', $before)->orderBy('id')->limit(1000)->pluck('id')->all();
            if ($ids === []) {
                break;
            }
            DB::transaction(function () use ($ids) {
                ApiLoggerResponse::whereIn('api_logger_id', $ids)->delete();
                ApiLogger::whereIn('id', $ids)->delete();
            });
            $deleted += count($ids);
        } while (count($ids) === 1000);

        return $deleted;
    }

    /**
     * Statistics since $since. Full hours already in the hourly summary (api_logger_stats, apilogger:rollup) are
     * read from it; only the rest (the part of the first hour, and the hours not summarised yet) is read from
     * api_loggers. Without the summary everything is read from api_loggers, with the same result.
     */
    public function stats(CarbonInterface $since, string $groupBy = 'service', ?string $direction = null, int $limit = 15): array
    {
        $groupBy = in_array($groupBy, ['client', 'service', 'method', 'status_code'], true) ? $groupBy : 'service';
        if (!$this->hasColumn($groupBy)) {
            return ['totals' => self::emptyStats(), 'groups' => []];
        }
        $direction = $direction && $this->hasColumn('direction') ? $direction : null;

        $since  = Carbon::parse($since);
        $groups = [];
        $summarisedUntil = in_array($groupBy, ['client', 'service'], true) ? $this->summarisedUntil() : null;
        $firstFullHour   = $since->copy()->startOfHour()->lt($since) ? $since->copy()->startOfHour()->addHour() : $since->copy();

        if ($summarisedUntil && $summarisedUntil->gt($firstFullHour)) {
            $this->addRows($groups, $this->rawStats($groupBy, $direction, $since, $firstFullHour));
            $this->addRows($groups, DB::table('api_logger_stats')
                ->selectRaw('label, ' . StatsAggregate::summedSelect())
                ->where('dimension', $groupBy)
                ->where('hour', '>=', $firstFullHour)
                ->where('hour', '<', $summarisedUntil)
                ->when($direction, fn ($q) => $q->where('direction', $direction))
                ->groupBy('label')
                ->get());
            $this->addRows($groups, $this->rawStats($groupBy, $direction, $summarisedUntil, null));
        } else {
            $this->addRows($groups, $this->rawStats($groupBy, $direction, $since, null));
        }

        $totals = null;
        foreach ($groups as $group) {
            $totals = StatsAggregate::add($totals, $group['sums']);
        }
        uasort($groups, fn ($a, $b) => $b['sums']['calls'] <=> $a['sums']['calls']);

        return [
            'totals' => StatsAggregate::summary($totals),
            'groups' => array_values(array_map(
                fn ($g) => ['label' => $g['label']] + StatsAggregate::summary($g['sums']),
                array_slice($groups, 0, $limit)
            )),
        ];
    }

    /**
     * Exact 95th percentile of duration, by offset into the sorted durations (2.4 and earlier).
     *
     * @deprecated 2.5 stats() estimates it from duration ranges (StatsAggregate); kept for drivers that extend this class.
     */
    protected function percentile(callable $base, ?callable $scope): ?float
    {
        $query = $base()->whereNotNull('duration');
        if ($scope) {
            $scope($query);
        }
        $n = (clone $query)->count();
        if ($n === 0) {
            return null;
        }
        $value = $query->orderBy('duration')->offset((int) floor(0.95 * ($n - 1)))->limit(1)->value('duration');

        return $value !== null ? round((float) $value, 1) : null;
    }

    /** api_loggers rows logged in [$from, $to), aggregated per $groupBy value. */
    protected function rawStats(string $groupBy, ?string $direction, CarbonInterface $from, ?CarbonInterface $to): iterable
    {
        if ($to && $to->lte($from)) {
            return [];
        }

        return ApiLogger::query()
            ->selectRaw("{$groupBy} AS label, " . StatsAggregate::rawSelect())
            ->where('logged_at', '>=', $from)
            ->when($to, fn ($q) => $q->where('logged_at', '<', $to))
            ->when($direction, fn ($q) => $q->where('direction', $direction))
            ->groupBy($groupBy)
            ->toBase()
            ->get();
    }

    /** Adds aggregated rows (label + counters) to $groups, keyed by label. */
    protected function addRows(array &$groups, iterable $rows): void
    {
        foreach ($rows as $row) {
            $label = $row->label === null ? null : (string) $row->label;
            $key   = $label ?? "\0";
            $groups[$key] = [
                'label' => $label,
                'sums'  => StatsAggregate::add($groups[$key]['sums'] ?? null, StatsAggregate::fromRow($row)),
            ];
        }
    }

    /** End of the last summarised hour, or null when there is no summary to read (or it is turned off). */
    protected function summarisedUntil(): ?CarbonInterface
    {
        if (!config('apilogger.stats.rollup', true) || !$this->statsTableExists()) {
            return null;
        }
        $last = DB::table('api_logger_stats')->max('hour');

        return $last ? Carbon::parse($last)->addHour() : null;
    }

    protected function statsTableExists(): bool
    {
        try {
            return Schema::hasTable('api_logger_stats');
        } catch (\Throwable) {
            return false;
        }
    }

    /**
     * Fill the hourly summary (api_logger_stats) up to the start of the current hour. Each run computes the last
     * summarised hour again (entries saved late, e.g. by a busy queue, are counted), then every later hour that
     * has entries. With $rebuild every hour that still has entries is computed again. Summary rows older than
     * stats.keep_days are deleted. Returns the number of hours computed.
     */
    public function rollup(bool $rebuild = false, ?callable $progress = null): int
    {
        if (!$this->statsTableExists()) {
            return 0;
        }
        foreach (['direction', 'client', 'service'] as $column) {
            if (!$this->hasColumn($column)) {
                return 0;
            }
        }

        $until = now()->startOfHour();
        $last  = $rebuild ? null : DB::table('api_logger_stats')->max('hour');
        $first = $last ?? ApiLogger::where('logged_at', '<', $until)->min('logged_at');
        $hours = 0;

        if ($first !== null) {
            $hour = Carbon::parse($first)->startOfHour();
            if ($rebuild) {
                DB::table('api_logger_stats')->where('hour', '>=', $hour)->delete();
            }

            while ($hour->lt($until)) {
                $this->rollupHour($hour);
                $hours++;
                if ($progress) {
                    $progress($hour);
                }

                // Jump over hours without entries
                $next     = $hour->copy()->addHour();
                $nextLog  = ApiLogger::where('logged_at', '>=', $next)->where('logged_at', '<', $until)->min('logged_at');
                if ($nextLog === null) {
                    break;
                }
                $hour = Carbon::parse($nextLog)->startOfHour();
            }
        }

        $keep = config('apilogger.stats.keep_days', 400);
        if (is_numeric($keep) && (int) $keep > 0) {
            DB::table('api_logger_stats')->where('hour', '<', now()->subDays((int) $keep)->startOfDay())->delete();
        }

        return $hours;
    }

    /** Replace the summary rows of one hour. */
    protected function rollupHour(CarbonInterface $hour): void
    {
        $from = $hour->copy();
        $to   = $hour->copy()->addHour();
        $rows = [];

        foreach (['service', 'client'] as $dimension) {
            $result = ApiLogger::query()
                ->selectRaw("direction, {$dimension} AS label, " . StatsAggregate::rawSelect())
                ->where('logged_at', '>=', $from)
                ->where('logged_at', '<', $to)
                ->groupBy('direction', $dimension)
                ->toBase()
                ->get();
            foreach ($result as $row) {
                $rows[] = ['hour' => $from->toDateTimeString(), 'direction' => (string) ($row->direction ?? 'inbound'),
                    'dimension' => $dimension, 'label' => $row->label] + StatsAggregate::fromRow($row);
            }
        }

        DB::transaction(function () use ($from, $rows) {
            DB::table('api_logger_stats')->where('hour', $from->toDateTimeString())->delete();
            foreach (array_chunk($rows, 200) as $chunk) {
                DB::table('api_logger_stats')->insert($chunk);
            }
        });
    }

    // -------------------------------------------------------------------------
    // Audit chain
    // -------------------------------------------------------------------------

    /**
     * Check the whole chain, oldest first. Rows logged before auditing was enabled (no entry_hash) are skipped;
     * the first audited row still present is the start (older ones may have been pruned).
     *
     * @return array{checked: int, skipped: int, problems: array<int, string>, head: string}
     */
    public function verifyChain(?callable $progress = null, int $maxProblems = 50): array
    {
        $checked  = 0;
        $skipped  = 0;
        $problems = [];
        $previous = false; // false = no audited row seen yet
        $lastLogId = null;

        ApiLogger::query()->with('response')->chunkById(500, function ($rows) use (&$checked, &$skipped, &$problems, &$previous, &$lastLogId, $progress, $maxProblems) {
            foreach ($rows as $log) {
                if ($log->entry_hash === null) {
                    $skipped++;
                    continue;
                }
                $checked++;
                foreach ($this->entryProblems($log, $previous === false ? null : $previous, $previous === false) as $problem) {
                    if (count($problems) < $maxProblems) {
                        $problems[] = $problem;
                    }
                }
                $previous  = $log->entry_hash;
                $lastLogId = $log->log_id;
            }
            if ($progress) {
                $progress($checked + $skipped);
            }
        });

        $head = 'no chain head recorded';
        if (Schema::hasTable('api_logger_chain') && ($row = DB::table('api_logger_chain')->where('id', 1)->first())) {
            if ($row->last_hash === null || $row->last_hash === ($previous === false ? null : $previous)) {
                $head = 'matches the newest entry';
            } else {
                $head = "does not match: the head is {$row->last_log_id}, the newest audited entry is " . ($lastLogId ?? 'none');
                $problems[] = "Chain head {$row->last_log_id} is missing or changed: entries were deleted from the end, or the newest entry was edited.";
            }
        }

        return ['checked' => $checked, 'skipped' => $skipped, 'problems' => $problems, 'head' => $head];
    }

    /**
     * Audit status of one entry (log detail page): 'valid', 'invalid' (with reasons), or 'unaudited'.
     *
     * @return array{status: string, problems: array<int, string>}
     */
    public function verifyEntry(string $logId): array
    {
        if (!$this->hasColumn('entry_hash')) {
            return ['status' => 'unaudited', 'problems' => []];
        }
        $log = ApiLogger::where('log_id', $logId)->with('response')->first();
        if (!$log || $log->entry_hash === null) {
            return ['status' => 'unaudited', 'problems' => []];
        }

        $before = ApiLogger::where('id', '<', $log->id)->whereNotNull('entry_hash')->orderByDesc('id')->value('entry_hash');
        $problems = $this->entryProblems($log, $before, $before === null);

        return ['status' => $problems === [] ? 'valid' : 'invalid', 'problems' => $problems];
    }

    /** @return array<int, string> */
    protected function entryProblems(ApiLogger $log, ?string $expectedPrevious, bool $isFirst): array
    {
        $problems = [];
        $row = $log->getAttributes();
        $row['logged_at'] = $log->getRawOriginal('logged_at');

        $body = $log->getRelationValue('response'); // not $log->response: a 1.x `response` column would hide the relation
        $hash = HashChain::entryHash($row, $body?->payload, $body?->response, $log->previous_hash);
        if (!hash_equals((string) $log->entry_hash, $hash)) {
            $problems[] = "{$log->log_id}: content changed since it was logged (entry hash mismatch).";
        }
        // The first audited row links to whatever came before it (earlier rows may have been pruned).
        if (!$isFirst && $log->previous_hash !== $expectedPrevious) {
            $problems[] = "{$log->log_id}: does not link to the entry before it (an entry was deleted or inserted).";
        }

        return $problems;
    }

    protected function lockChainHead(): ?object
    {
        $head = DB::table('api_logger_chain')->where('id', 1)->lockForUpdate()->first();
        if ($head === null) {
            DB::table('api_logger_chain')->insertOrIgnore(['id' => 1, 'entries' => 0, 'updated_at' => now()]);
            $head = DB::table('api_logger_chain')->where('id', 1)->lockForUpdate()->first();
        }

        return $head;
    }

    // -------------------------------------------------------------------------

    /**
     * Dashboard filters: method, status_code, url, direction, client, service, q (log, correlation or
     * message id), from, to (dates).
     */
    protected function filtered(array $filters): Builder
    {
        $query = ApiLogger::query();

        if (!empty($filters['method'])) {
            $query->method($filters['method']);
        }
        if (!empty($filters['status_code'])) {
            $query->status((int) $filters['status_code']);
        }
        if (!empty($filters['url'])) {
            $query->url($filters['url']);
        }
        if (!empty($filters['direction']) && $this->hasColumn('direction')) {
            $query->where('direction', $filters['direction']);
        }
        if (!empty($filters['client']) && $this->hasColumn('client')) {
            $query->where('client', 'like', $this->escapeLike($filters['client']) . '%');
        }
        if (!empty($filters['service']) && $this->hasColumn('service')) {
            $query->where('service', 'like', '%' . $this->escapeLike($filters['service']) . '%');
        }
        if (!empty($filters['q'])) {
            $q = trim($filters['q']);
            $query->where(function ($sub) use ($q) {
                $sub->where('log_id', $q);
                foreach (['correlation_id', 'message_id', 'parent_log_id'] as $column) {
                    if ($this->hasColumn($column)) {
                        $sub->orWhere($column, $q);
                    }
                }
            });
        }
        if (!empty($filters['from']) && ($from = $this->date($filters['from']))) {
            $query->where('logged_at', '>=', $from->startOfDay());
        }
        if (!empty($filters['to']) && ($to = $this->date($filters['to']))) {
            $query->where('logged_at', '<=', $to->endOfDay());
        }

        return $query;
    }

    protected function date(string $value): ?Carbon
    {
        try {
            return Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }

    protected function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    /**
     * Drop columns the table does not have yet, so logging keeps working when the package is updated
     * before its migrations have run.
     */
    protected function onlyExistingColumns(array $columns): array
    {
        $existing = $this->existingColumns();

        return $existing === [] ? $columns : array_intersect_key($columns, array_flip($existing));
    }

    protected function hasColumn(string $column): bool
    {
        $existing = $this->existingColumns();

        return $existing === [] || in_array($column, $existing, true);
    }

    /** Column names of api_loggers ([] when they cannot be read). Cached for 10 minutes. */
    protected function existingColumns(): array
    {
        if (static::$columnCache !== null) {
            return static::$columnCache;
        }

        try {
            $columns = Cache::remember('apilogger.columns', 600, fn () => Schema::getColumnListing((new ApiLogger)->getTable()));
        } catch (\Throwable) {
            $columns = [];
        }

        return static::$columnCache = array_values((array) $columns);
    }

    /** Forget the cached column list (after migrating). */
    public static function flushColumnCache(): void
    {
        static::$columnCache = null;
        try {
            Cache::forget('apilogger.columns');
        } catch (\Throwable) {
        }
    }
}
