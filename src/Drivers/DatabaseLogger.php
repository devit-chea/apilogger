<?php

namespace GDI\ApiLogger\Drivers;

use Carbon\Carbon;
use Carbon\CarbonInterface;
use GDI\ApiLogger\Audit\HashChain;
use GDI\ApiLogger\Models\ApiLogger;
use GDI\ApiLogger\Models\ApiLoggerResponse;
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

        if ($log->response) {
            $data['response'] = $log->response->response;
            $data['response_headers'] = $log->response->response_headers;
            $data['payload'] = $log->response->payload;
            $data['payload_raw'] = $log->response->payload_raw;
            $data['headers'] = $log->response->headers;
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

    public function stats(CarbonInterface $since, string $groupBy = 'service', ?string $direction = null, int $limit = 15): array
    {
        $groupBy = in_array($groupBy, ['client', 'service', 'method', 'status_code'], true) ? $groupBy : 'service';
        if (!$this->hasColumn($groupBy)) {
            return ['totals' => self::emptyStats(), 'groups' => []];
        }

        $base = fn () => ApiLogger::query()
            ->where('logged_at', '>=', $since)
            ->when($direction && $this->hasColumn('direction'), fn ($q) => $q->where('direction', $direction));

        $errorSql = 'SUM(CASE WHEN status_code IS NULL OR status_code = 0 OR status_code >= 400 THEN 1 ELSE 0 END)';
        $select   = "COUNT(*) AS calls, {$errorSql} AS errors, AVG(duration) AS avg_ms, MAX(duration) AS max_ms";

        $totals = $base()->selectRaw($select)->toBase()->first();
        $groups = $base()->selectRaw("{$groupBy} AS label, {$select}")
            ->groupBy($groupBy)
            ->orderByDesc('calls')
            ->limit($limit)
            ->toBase()
            ->get();

        $format = function ($row, ?callable $scope) use ($base) {
            $calls  = (int) ($row->calls ?? 0);
            $errors = (int) ($row->errors ?? 0);

            return [
                'calls'      => $calls,
                'errors'     => $errors,
                'error_rate' => $calls ? round($errors * 100 / $calls, 1) : null,
                'avg_ms'     => $row->avg_ms !== null ? round((float) $row->avg_ms, 1) : null,
                'p95_ms'     => $calls ? $this->percentile($base, $scope) : null,
                'max_ms'     => $row->max_ms !== null ? round((float) $row->max_ms, 1) : null,
            ];
        };

        return [
            'totals' => $format($totals, null),
            'groups' => $groups->map(fn ($row) => ['label' => $row->label] + $format(
                $row,
                fn ($q) => $row->label === null ? $q->whereNull($groupBy) : $q->where($groupBy, $row->label)
            ))->all(),
        ];
    }

    /** 95th percentile of duration, by offset into the sorted durations. */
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

        $hash = HashChain::entryHash($row, $log->response?->payload, $log->response?->response, $log->previous_hash);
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
