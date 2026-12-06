<?php
/**
 * Upgrading to 2.5 from an older version: composer update before (or without) migrate, a 2.0-2.2 table
 * without the exchange columns, a published config without the `stats` block, migrating later, rolling back.
 * Logging, the dashboard and the commands must keep working at every step, and the figures must not change.
 */
$overrides = ['apilogger.driver' => 'db', 'apilogger.payload_rules' => [], 'apilogger.response_rules' => [],
    'apilogger.payload_keys' => [], 'apilogger.response_keys' => [], 'apilogger.rules.database' => false];
require __DIR__ . '/../bootstrap.php';

use GDI\ApiLogger\Drivers\DatabaseLogger;
use GDI\ApiLogger\Models\ApiLogger;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

$pkgMigrations = '/tmp/apilogger-test/pkg/database/migrations';

/** Fresh in-memory database with only the migrations whose file name is before $before. */
function schema_before(string $before): void
{
    global $pkgMigrations;
    $dir = '/tmp/apilogger-test/compat-migrations';
    @mkdir($dir);
    array_map('unlink', glob("{$dir}/*.php"));
    foreach (glob("{$pkgMigrations}/*.php") as $file) {
        if (basename($file) < $before) {
            copy($file, $dir . '/' . basename($file));
        }
    }
    DB::purge('sqlite');
    DB::reconnect('sqlite');
    DatabaseLogger::flushColumnCache();
    Artisan::call('migrate', ['--path' => $dir, '--realpath' => true, '--force' => true]);
    DatabaseLogger::flushColumnCache();
}

app('router')->middleware('apilogger')->get('/compat/{svc}', fn () => response()->json(['ok' => true]))->name('compat');
app('router')->getRoutes()->refreshNameLookups();
$logger = new DatabaseLogger();
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, $logger);
$shape = ['calls', 'errors', 'error_rate', 'avg_ms', 'p95_ms', 'max_ms'];

// --- 1. composer update to 2.5, migrate not run yet (2.4 schema)
schema_before('2026_12_06');
check('2.4 schema: no api_logger_stats table', !Schema::hasTable('api_logger_stats'));
foreach (['SVC-A', 'SVC-A', 'SVC-B'] as $svc) {
    send('GET', "/compat/{$svc}");
}
ApiLogger::query()->update(['service' => DB::raw("substr(url, length(url) - 4)")]); // service from the URL, whatever the header config
check('2.4 schema: requests still logged', ApiLogger::count() === 3, (string) ApiLogger::count());
$stats = $logger->stats(now()->subDay(), 'service');
check('2.4 schema: stats read from the log, same shape as 2.4', $stats['totals']['calls'] === 3 && array_keys($stats['totals']) === $shape
    && array_keys($stats['groups'][0]) === array_merge(['label'], $shape), json_encode($stats));
check('2.4 schema: stats page renders', send('GET', '/apilogger/stats')->getStatusCode() === 200);
check('2.4 schema: logs page renders', send('GET', '/apilogger')->getStatusCode() === 200);
$code = Artisan::call('apilogger:rollup');
check('2.4 schema: apilogger:rollup skips without failing (the hourly schedule stays green)', $code === 0 && str_contains(Artisan::output(), 'Skipped'), trim(Artisan::output()));
$failed = false;
foreach (app(Schedule::class)->events() as $event) {
    if (str_contains((string) $event->command, 'apilogger:rollup')) {
        $failed = Artisan::call('apilogger:rollup') !== 0;
    }
}
check('2.4 schema: scheduled rollup does not fail', !$failed);
$logger->clear();
check('2.4 schema: clear works', ApiLogger::count() === 0);
check('2.4 schema: prune works', $logger->prune(now()) === 0);

// --- 2. A 2.0-2.2 table: no direction / client / service columns
schema_before('2026_12_04');
check('2.2 schema: no exchange columns', !Schema::hasColumn('api_loggers', 'service'));
send('GET', '/compat/SVC-A');
check('2.2 schema: requests still logged', ApiLogger::count() === 1);
$s = $logger->stats(now()->subDay(), 'service');
check('2.2 schema: stats empty (no service column), no error', $s['totals']['calls'] === 0 && $s['groups'] === []);
check('2.2 schema: stats page renders', send('GET', '/apilogger/stats')->getStatusCode() === 200);
check('2.2 schema: rollup skips', Artisan::call('apilogger:rollup') === 0);

// --- 3. Migrate later: figures unchanged, then roll back
schema_before('2026_12_06');
$rows = [];
for ($i = 0; $i < 300; $i++) {
    $rows[] = ['log_id' => "log_c{$i}", 'method' => 'GET', 'url' => 'http://x', 'direction' => $i % 4 ? 'inbound' : 'outbound',
        'service' => 'S' . ($i % 3), 'client' => 'C' . ($i % 2), 'status_code' => $i % 9 ? 200 : 502, 'duration' => ($i * 13) % 900 + 1,
        'logged_at' => now()->subMinutes($i * 11)->toDateTimeString()];
}
ApiLogger::insert($rows);
$before = [$logger->stats(now()->subDays(7), 'service'), $logger->stats(now()->subDays(7), 'client', 'inbound')];
Artisan::call('migrate', ['--path' => $pkgMigrations, '--realpath' => true, '--force' => true]);
check('migrate: api_logger_stats created, nothing else touched', Schema::hasTable('api_logger_stats') && ApiLogger::count() === 300);
check('migrate, before any rollup: same figures', [$logger->stats(now()->subDays(7), 'service'), $logger->stats(now()->subDays(7), 'client', 'inbound')] === $before);
Artisan::call('apilogger:rollup');
$after = [$logger->stats(now()->subDays(7), 'service'), $logger->stats(now()->subDays(7), 'client', 'inbound')];
$sameish = json_encode($after) === json_encode($before)
    || collect([0, 1])->every(fn ($k) => collect($before[$k]['totals'])->every(fn ($v, $f) => $f === 'avg_ms' ? abs($v - $after[$k]['totals'][$f]) <= 0.1 : $v === $after[$k]['totals'][$f]));
check('after the first rollup: same figures', $sameish, json_encode($after[0]['totals']) . ' vs ' . json_encode($before[0]['totals']));

// A published 2.4 config has no `stats` block: defaults apply
$config = config('apilogger');
unset($config['stats']);
config(['apilogger' => $config]);
check('config without stats block: summary used, same figures', $logger->stats(now()->subDays(7), 'service')['totals'] === $after[0]['totals']);

$migration = require "{$pkgMigrations}/2026_12_06_000000_create_api_logger_stats_table.php";
$migration->down();
check('rollback: table dropped, stats read from the log again', !Schema::hasTable('api_logger_stats')
    && $logger->stats(now()->subDays(7), 'service')['totals'] === $before[0]['totals']);
$migration->up();
$migration->up();
check('migration: running up twice is harmless', Schema::hasTable('api_logger_stats'));

// --- 4. A table from 1.x: bodies still in api_loggers columns (payload, response, ...), same migration name as 2.x
DB::purge('sqlite');
DB::reconnect('sqlite');
DatabaseLogger::flushColumnCache();
Schema::create('migrations', function ($t) { $t->increments('id'); $t->string('migration'); $t->integer('batch'); });
DB::table('migrations')->insert(['migration' => '2026_01_01_000000_create_api_loggers_table', 'batch' => 1]);
Schema::create('api_loggers', function ($t) {
    $t->id(); $t->string('log_id')->unique(); $t->string('method', 10); $t->text('url'); $t->string('ip', 45)->nullable();
    $t->unsignedSmallInteger('status_code')->nullable()->index(); $t->float('duration')->nullable();
    $t->longText('payload')->nullable(); $t->longText('payload_raw')->nullable(); $t->longText('response')->nullable();
    $t->longText('response_headers')->nullable(); $t->text('headers')->nullable();
    $t->string('controller')->nullable(); $t->string('action')->nullable(); $t->string('models')->nullable();
    $t->unsignedBigInteger('user_id')->nullable()->index(); $t->timestamp('logged_at')->useCurrent(); $t->index('method'); $t->index('logged_at');
});
DB::table('api_loggers')->insert(['log_id' => 'log_v1', 'method' => 'GET', 'url' => 'http://x/v1', 'status_code' => 200,
    'payload' => '{"old":"payload"}', 'response' => '{"old":"response"}', 'logged_at' => now()->subDay()->toDateTimeString()]);
Artisan::call('migrate', ['--path' => $pkgMigrations, '--realpath' => true, '--force' => true]);
DatabaseLogger::flushColumnCache();
check('1.x table: the 2.x migrations run on it', Schema::hasTable('api_logger_responses') && Schema::hasColumn('api_loggers', 'service') && Schema::hasTable('api_logger_stats'));
app('router')->middleware('apilogger')->post('/compat-post', fn () => response()->json(['new' => 'response']))->name('compat.post');
app('router')->getRoutes()->refreshNameLookups();
send('POST', '/compat-post', ['new' => 'payload']);
$new = ApiLogger::where('url', 'like', '%compat-post%')->latest('id')->first();
$old = $logger->find('log_v1');
$fresh = $new ? $logger->find($new->log_id) : null;
check('1.x table: old entry shows its bodies from the old columns', str_contains((string) $old['payload'], 'old') && str_contains((string) $old['response'], '"old":"response"'), json_encode($old['response'] ?? null));
check('1.x table: new entry shows its bodies from api_logger_responses', $fresh && str_contains((string) $fresh['payload'], 'new') && str_contains((string) $fresh['response'], 'new'), json_encode($fresh['response'] ?? null));
check('1.x table: detail pages render', send('GET', '/apilogger/log_v1')->getStatusCode() === 200 && $new && send('GET', '/apilogger/' . $new->log_id)->getStatusCode() === 200);
DB::statement("INSERT INTO api_logger_responses (api_logger_id, payload, payload_raw, response, response_headers, headers)
    SELECT l.id, l.payload, l.payload_raw, l.response, l.response_headers, l.headers FROM api_loggers l
    WHERE NOT EXISTS (SELECT 1 FROM api_logger_responses r WHERE r.api_logger_id = l.id)"); // the UPGRADE.md copy
check('1.x table: UPGRADE.md copy moves the old bodies', DB::table('api_logger_responses')->where('payload', '{"old":"payload"}')->exists()
    && str_contains((string) $logger->find('log_v1')['response'], '"old":"response"'));

// --- 5. Driver subclasses from 2.4 that call the old percentile() still work
$sub = new class extends DatabaseLogger {
    public function oldP95(): ?float { return $this->percentile(fn () => ApiLogger::query(), null); }
};
check('subclass: deprecated percentile() still there', $sub->oldP95() !== null);

finish();
