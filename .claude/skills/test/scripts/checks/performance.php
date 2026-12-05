<?php
/**
 * Request-path cost: entries saved after the response (after_response), the query log only when
 * detect_models is on (and switched off again), and the period indexes migration.
 */
$overrides = [
    'apilogger.driver'          => 'db',
    'apilogger.payload_rules'   => [],
    'apilogger.response_rules'  => [],
    'apilogger.payload_keys'    => [],
    'apilogger.response_keys'   => [],
    'apilogger.rules.database'  => false,
    'apilogger.outbound.enabled' => true,
    'apilogger.after_response'  => true,
    'apilogger.detect_models'   => true,
];
require __DIR__ . '/../bootstrap.php';

use GDI\ApiLogger\Models\ApiLogger;
use GDI\ApiLogger\Support\PendingLogs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;

migrate_package();
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, new \GDI\ApiLogger\Drivers\DatabaseLogger());

Http::fake(['up.test/*' => Http::response(['ok' => true], 200)]);
app('router')->middleware('apilogger')->post('/perf-check/{n}', function () {
    DB::table('api_logger_rules')->count(); // one query to detect a model from
    Http::get('http://up.test/a');
    Http::get('http://up.test/b');

    return response()->json(['response' => true]);
})->name('perf.check');
app('router')->getRoutes()->refreshNameLookups();

/** Runs the request through the kernel; terminate() only when asked. */
function perf_request(string $uri, bool $terminate = true): array
{
    global $kernel;
    $request  = Request::create($uri, 'POST', [], [], [], ['CONTENT_TYPE' => 'application/json'], '{"a":1}');
    $response = $kernel->handle($request);
    $savedBeforeTerminate = ApiLogger::count();
    if ($terminate) {
        $kernel->terminate($request, $response);
    }

    return [$response, $savedBeforeTerminate, $request];
}

// --- 1. after_response: nothing is written while the response is built
[$response, $before, $request] = perf_request('/perf-check/1', terminate: false);
check('after_response: response sent, nothing saved yet', $response->getStatusCode() === 200 && $before === 0, "saved={$before}");
check('after_response: request + 2 calls waiting', app(PendingLogs::class)->count() === 3, (string) app(PendingLogs::class)->count());
$kernel->terminate($request, $response); // the kernel finds the middleware through the request's route
$rows = ApiLogger::orderBy('id')->get();
check('after_response: all saved on terminate', $rows->count() === 3 && app(PendingLogs::class)->count() === 0, (string) $rows->count());
check('after_response: same row order as saving at once (calls, then the request), calls linked to it',
    $rows[0]->direction === 'outbound' && $rows[1]->direction === 'outbound' && $rows[2]->direction === 'inbound'
    && $rows[0]->parent_log_id === $rows[2]->log_id && $rows[1]->parent_log_id === $rows[2]->log_id, $rows->pluck('direction')->implode(','));

// A failing save does not lose the others or reach the caller
app(PendingLogs::class)->add(['id' => 'bad', 'method' => str_repeat('x', 5000), 'url' => null]); // url NOT NULL
app(PendingLogs::class)->add(['id' => 'log_ok', 'method' => 'GET', 'url' => 'http://x/ok', 'logged_at' => now()->toDateTimeString(), 'models' => '']);
$threw = false;
try {
    app(PendingLogs::class)->flush();
} catch (\Throwable) {
    $threw = true;
}
check('flush: a failing entry is skipped, the next one saved', !$threw && ApiLogger::where('log_id', 'log_ok')->exists());

// Outside a request: an outbound call is saved at once
$count = ApiLogger::count();
Http::get('http://up.test/lone');
check('outbound outside a request: saved at once', ApiLogger::count() === $count + 1 && app(PendingLogs::class)->count() === 0);

// after_response off: saved inside handle()
config(['apilogger.after_response' => false]);
$count = ApiLogger::count();
[, $before] = perf_request('/perf-check/2', terminate: false);
check('after_response=false: saved before the response is returned', $before === $count + 3, ($before - $count) . ' saved');
config(['apilogger.after_response' => true]);

// --- 2. detect_models
$inbound = ApiLogger::where('direction', 'inbound')->latest('id')->first();
check('detect_models on: models filled', str_contains((string) $inbound->models, 'ApiLoggerRule'), (string) $inbound->models);
check('detect_models on: our query log is switched off and emptied', !DB::logging() && DB::getQueryLog() === []);

DB::enableQueryLog();
DB::table('api_logger_rules')->count();
perf_request('/perf-check/3');
check("detect_models on: a host's own query log is left on and kept", DB::logging() && count(DB::getQueryLog()) > 1);
DB::disableQueryLog();
DB::flushQueryLog();

config(['apilogger.detect_models' => false]);
perf_request('/perf-check/4');
$inbound = ApiLogger::where('direction', 'inbound')->latest('id')->first();
check('detect_models off: no query log, models empty', !DB::logging() && DB::getQueryLog() === [] && (string) $inbound->models === '', (string) $inbound->models);

// --- 3. Indexes
$indexes = collect(Schema::getIndexes('api_loggers'))->pluck('name')->map(fn ($n) => strtolower($n));
check('indexes: (direction, logged_at), (client, logged_at), (service, logged_at)',
    $indexes->contains('api_loggers_direction_logged_at_index') && $indexes->contains('api_loggers_client_logged_at_index')
    && $indexes->contains('api_loggers_service_logged_at_index'), $indexes->implode(', '));
check('indexes: single direction/client/service indexes replaced', !$indexes->contains('api_loggers_direction_index')
    && !$indexes->contains('api_loggers_client_index') && !$indexes->contains('api_loggers_service_index'));

$migration = require '/tmp/apilogger-test/pkg/database/migrations/2026_12_05_000000_add_period_indexes_to_api_loggers_table.php';
$migration->up();
check('indexes migration: running it twice is harmless', count(Schema::getIndexes('api_loggers')) === $indexes->count());
$migration->down();
$down = collect(Schema::getIndexes('api_loggers'))->pluck('name')->map(fn ($n) => strtolower($n));
check('indexes migration: down restores the single indexes', $down->contains('api_loggers_client_index') && !$down->contains('api_loggers_client_logged_at_index'));
$migration->up();

$plan = collect(DB::select("EXPLAIN QUERY PLAN SELECT COUNT(*) FROM api_loggers WHERE service = 'x' AND logged_at >= '2026-01-01'"))->pluck('detail')->implode(' ');
check('indexes: a per-service period query uses (service, logged_at)', str_contains($plan, 'api_loggers_service_logged_at_index'), $plan);

finish();
