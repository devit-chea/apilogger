<?php
/**
 * Tamper-evident audit chain (apilogger:verify), retention (apilogger:prune), CSV/JSON export and statistics,
 * for the database driver, plus export/stats/prune/filters on the file driver.
 */
$overrides = [
    'apilogger.driver'          => 'db',
    'apilogger.payload_rules'   => [],
    'apilogger.response_rules'  => [],
    'apilogger.payload_keys'    => [],
    'apilogger.response_keys'   => [],
    'apilogger.rules.database'  => false,
    'apilogger.hidden_fields'   => ['password'],
    'apilogger.audit.enabled'   => true,
];
require __DIR__ . '/../bootstrap.php';

use GDI\ApiLogger\Drivers\DatabaseLogger;
use GDI\ApiLogger\Drivers\FileLogger;
use GDI\ApiLogger\Models\ApiLogger;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

migrate_package();
$logger = new DatabaseLogger();
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, $logger);

app('router')->middleware('apilogger')->post('/audit-check/{n}', fn ($n) => response()->json(['response' => true, 'n' => (int) $n, 'name' => 'សុខ']))
    ->name('audit.check');
app('router')->getRoutes()->refreshNameLookups();

function post_json(string $uri, string $body, array $headers = []): void
{
    global $kernel;
    $server = ['CONTENT_TYPE' => 'application/json'];
    foreach ($headers as $name => $value) {
        $server['HTTP_' . strtoupper(str_replace('-', '_', $name))] = $value;
    }
    $request  = Request::create($uri, 'POST', [], [], [], $server, $body);
    $response = $kernel->handle($request);
    $kernel->terminate($request, $response);
}

function verify(): array
{
    $code = Artisan::call('apilogger:verify');

    return [$code, Artisan::output()];
}

$bodies = [];
foreach ([1, 2, 3, 4, 5] as $n) {
    $bodies[$n] = json_encode(['n' => $n, 'password' => 'secret' . $n]);
    post_json("/audit-check/{$n}", $bodies[$n], ['X-Road-Client' => $n % 2 ? 'CAMBODIA/GOV/M1/A' : 'CAMBODIA/COM/M2/B']);
}
$rows = ApiLogger::with('response')->orderBy('id')->get();
check('5 audited entries', $rows->count() === 5 && $rows->every(fn ($r) => $r->entry_hash !== null), (string) $rows->count());
check('request_hash = SHA-256 of the body as received (before masking)', $rows[0]->request_hash === hash('sha256', $bodies[1]) && str_contains($rows[0]->response->payload, '***'));
check('response_hash = SHA-256 of the body as sent', $rows[0]->response_hash === hash('sha256', json_encode(['response' => true, 'n' => 1, 'name' => 'សុខ'])));
check('entries are chained', $rows[1]->previous_hash === $rows[0]->entry_hash && $rows[0]->previous_hash === null);
check('chain head = newest entry', DB::table('api_logger_chain')->value('last_hash') === $rows[4]->entry_hash);

[$code, $out] = verify();
check('verify: intact chain passes', $code === 0 && str_contains($out, 'intact'), trim($out));
check('detail page shows Verified', str_contains((string) send('GET', '/apilogger/' . $rows[2]->log_id)->getContent(), 'Verified'));

// Edit a stored field
DB::table('api_loggers')->where('id', $rows[2]->id)->update(['status_code' => 500]);
[$code, $out] = verify();
check('verify: edited status code is caught', $code === 1 && str_contains($out, $rows[2]->log_id . ': content changed'), trim($out));
check('detail page shows Tampered', str_contains((string) send('GET', '/apilogger/' . $rows[2]->log_id)->getContent(), 'Tampered'));
DB::table('api_loggers')->where('id', $rows[2]->id)->update(['status_code' => 200]);

// Edit a stored body
DB::table('api_logger_responses')->where('api_logger_id', $rows[1]->id)->update(['response' => '{"response":false}']);
[$code, $out] = verify();
check('verify: edited response body is caught', $code === 1 && str_contains($out, $rows[1]->log_id), trim($out));
DB::table('api_logger_responses')->where('api_logger_id', $rows[1]->id)->update(['response' => $rows[1]->response->response]);
[$code] = verify();
check('verify: restored data passes again', $code === 0);

// Delete a row in the middle
DB::table('api_logger_responses')->where('api_logger_id', $rows[2]->id)->delete();
DB::table('api_loggers')->where('id', $rows[2]->id)->delete();
[$code, $out] = verify();
check('verify: deleted middle entry is caught', $code === 1 && str_contains($out, $rows[3]->log_id . ': does not link'), trim($out));

// Delete the newest row
DB::table('api_logger_responses')->where('api_logger_id', $rows[4]->id)->delete();
DB::table('api_loggers')->where('id', $rows[4]->id)->delete();
[$code, $out] = verify();
check('verify: deleted newest entry is caught by the chain head', $code === 1 && str_contains($out, 'Chain head'), trim($out));

// Dashboard clear is refused while auditing
$r = send('POST', '/apilogger/clear');
check('dashboard clear refused while audit is on', ApiLogger::count() === 3 && $r->getStatusCode() === 302);

// --- Retention: a fresh audited chain, the oldest entries pruned, the rest still verifies
$logger->clear();
check('clear() also resets the chain', ApiLogger::count() === 0 && DB::table('api_logger_chain')->count() === 0);
foreach ([1, 2, 3, 4] as $n) {
    post_json("/audit-check/{$n}", json_encode(['n' => $n]));
}
// Backdating would change the hashed logged_at, so it is done before hashing: rebuild the chain with old dates.
$logger->clear();
foreach ([40, 35, 5, 1] as $i => $daysAgo) {
    $logger->save([
        'id' => "log_ret{$i}", 'method' => 'GET', 'url' => "http://localhost/r{$i}", 'ip' => null, 'status_code' => $i === 3 ? 500 : 200,
        'duration' => [10, 400, 20, 30][$i], 'payload' => null, 'response' => '{"ok":1}', 'controller' => null, 'action' => null,
        'models' => '', 'user_id' => null, 'logged_at' => now()->subDays($daysAgo)->toDateTimeString(),
        'direction' => 'inbound', 'client' => $i % 2 ? 'CAMBODIA/COM/M2/B' : 'CAMBODIA/GOV/M1/A', 'service' => 'CAMBODIA/GOV/M9/S/svc',
        'correlation_id' => "c{$i}",
    ]);
}
$code = Artisan::call('apilogger:prune', ['--days' => 30]);
check('prune --days=30 deletes the 2 old entries', $code === 0 && ApiLogger::count() === 2 && str_contains(Artisan::output(), 'Deleted 2'), trim(Artisan::output()));
[$code, $out] = verify();
check('verify: a pruned chain still passes (starts at the oldest kept entry)', $code === 0, trim($out));
$code = Artisan::call('apilogger:prune');
check('prune without days and no config fails clearly', $code === 1 && str_contains(Artisan::output(), 'APILOGGER_RETENTION_DAYS'));
config(['apilogger.retention.days' => 3]);
Artisan::call('apilogger:prune', ['--pretend' => true]);
check('prune --pretend deletes nothing', ApiLogger::count() === 2 && str_contains(Artisan::output(), 'Would delete'));

// --- Export
$logger->save([
    'id' => 'log_formula', 'method' => 'GET', 'url' => '=HYPERLINK("http://evil")', 'ip' => null, 'status_code' => 200, 'duration' => 1,
    'payload' => null, 'response' => null, 'controller' => null, 'action' => null, 'models' => '', 'user_id' => null,
    'logged_at' => now()->toDateTimeString(), 'client' => 'CAMBODIA/GOV/M1/A', 'service' => 'ខ្មែរ/service',
]);
$r = send('GET', '/apilogger/export?format=csv');
ob_start();
$r->sendContent();
$csv = ob_get_clean();
$lines = array_values(array_filter(explode("\n", trim($csv))));
check('export csv: header + 3 rows, UTF-8 BOM', str_starts_with($csv, "\xEF\xBB\xBF") && count($lines) === 4 && str_contains($lines[0], 'log_id'), count($lines) . ' lines');
check('export csv: Khmer kept, formula neutralised', str_contains($csv, 'ខ្មែរ/service') && str_contains($csv, "'=HYPERLINK"));
check('export csv: no bodies', !str_contains($csv, '{"ok":1}'));
$r = send('GET', '/apilogger/export?format=json&client=CAMBODIA/COM');
ob_start();
$r->sendContent();
$json = array_values(array_filter(explode("\n", trim(ob_get_clean()))));
check('export json lines with filters', count($json) === 1 && json_decode($json[0], true)['client'] === 'CAMBODIA/COM/M2/B', count($json) . ' lines');

// --- Stats
$stats = $logger->stats(now()->subDays(7), 'client');
$byClient = collect($stats['groups'])->keyBy('label');
check('stats totals', $stats['totals']['calls'] === 3 && $stats['totals']['errors'] === 1, json_encode($stats['totals']));
check('stats per consumer', ($byClient['CAMBODIA/GOV/M1/A']['calls'] ?? 0) === 2 && ($byClient['CAMBODIA/COM/M2/B']['error_rate'] ?? null) == 100.0, json_encode($stats['groups']));
check('stats p95 and max', $stats['totals']['p95_ms'] !== null && $stats['totals']['max_ms'] == 30.0, json_encode($stats['totals']));
$page = (string) send('GET', '/apilogger/stats?period=7d&group=client')->getContent();
check('stats page renders', str_contains($page, 'CAMBODIA/GOV/M1/A') && str_contains($page, 'Top consumers'));

// --- File driver: same features in memory
$path = 'logs/apilogger-check-' . getmypid() . '.json';
config(['apilogger.log_file' => $path, 'apilogger.max_entries' => 100]);
$file = new FileLogger();
$file->clear();
foreach ([['A', 'inbound', 10, 200, 40], ['B', 'outbound', 2, 503, 300], ['A', 'inbound', 1, 200, 50]] as $i => [$member, $dir, $daysAgo, $status, $ms]) {
    $file->save(['id' => "f{$i}", 'method' => 'GET', 'url' => "http://x/{$i}", 'status_code' => $status, 'duration' => $ms,
        'direction' => $dir, 'client' => "CAMBODIA/GOV/{$member}/S", 'correlation_id' => 'same', 'payload' => '{"p":1}',
        'logged_at' => now()->subDays($daysAgo)->toDateTimeString()]);
}
check('file: direction filter', $file->all(20, ['direction' => 'outbound'])->total() === 1);
check('file: client prefix + q filter', $file->all(20, ['client' => 'CAMBODIA/GOV/A', 'q' => 'f2'])->total() === 1);
check('file: byCorrelation', count($file->byCorrelation('same')) === 3);
check('file: export without bodies', !array_key_exists('payload', iterator_to_array($file->export([]), false)[0]));
$fs = $file->stats(now()->subDays(7), 'client');
check('file: stats', $fs['totals']['calls'] === 2 && $fs['totals']['errors'] === 1, json_encode($fs['totals']));
check('file: prune', $file->prune(now()->subDays(5)) === 1 && $file->all()->total() === 2);
$file->clear();
@unlink(storage_path($path));

finish();
