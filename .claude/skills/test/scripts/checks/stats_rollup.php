<?php
/**
 * Hourly statistics summary (api_logger_stats, apilogger:rollup): the page gives the same figures with and
 * without it, late entries, prune / rebuild, keep_days, the 95th percentile estimate, command and schedule.
 */
$overrides = [
    'apilogger.driver'      => 'db',
    'apilogger.stats.rollup' => true,
];
require __DIR__ . '/../bootstrap.php';

use Carbon\Carbon;
use GDI\ApiLogger\Drivers\DatabaseLogger;
use GDI\ApiLogger\Models\ApiLogger;
use GDI\ApiLogger\Support\StatsAggregate;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;

migrate_package();
$logger = new DatabaseLogger();
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, $logger);
Carbon::setTestNow(Carbon::parse('2026-12-06 10:30:00'));

/** Entries every 7 minutes over ~70 hours: 4 services, 3 consumers + none, 10% errors, a few without duration. */
$rows = [];
for ($i = 0; $i < 600; $i++) {
    $rows[] = [
        'log_id' => "log_r{$i}", 'method' => 'GET', 'url' => "http://x/{$i}",
        'direction'   => $i % 3 === 0 ? 'outbound' : 'inbound',
        'service'     => 'SVC' . ($i % 4),
        'client'      => $i % 5 === 0 ? null : 'ORG' . ($i % 3),
        'status_code' => $i % 10 === 0 ? 500 : ($i % 97 === 0 ? null : 200),
        'duration'    => $i % 50 === 0 ? null : (($i * 37) % 2500) + 0.5,
        'logged_at'   => now()->subMinutes($i * 7)->toDateTimeString(),
    ];
}
foreach (array_chunk($rows, 100) as $chunk) {
    ApiLogger::insert($chunk);
}

$cases = [];
foreach (['90min' => now()->subMinutes(90), '24h' => now()->subDay(), '7d' => now()->subDays(7)] as $p => $since) {
    foreach (['service', 'client'] as $group) {
        foreach ([null, 'inbound'] as $dir) {
            $cases["{$p}/{$group}/" . ($dir ?? 'both')] = [$since, $group, $dir];
        }
    }
}
$run = function () use ($logger, $cases) {
    $out = [];
    foreach ($cases as $name => [$since, $group, $dir]) {
        $r = $logger->stats($since, $group, $dir, 100);
        $out[$name] = ['totals' => $r['totals'], 'groups' => collect($r['groups'])->keyBy(fn ($g) => $g['label'] ?? '(none)')->sortKeys()->all()];
    }

    return $out;
};
$same = function (array $a, array $b): array {
    $diff = [];
    foreach ($a as $name => $x) {
        $pairs = [['totals', $x['totals'], $b[$name]['totals']]];
        if (array_keys($x['groups']) !== array_keys($b[$name]['groups'])) {
            $diff[] = "{$name}: groups " . implode(',', array_keys($x['groups'])) . ' vs ' . implode(',', array_keys($b[$name]['groups']));
            continue;
        }
        foreach ($x['groups'] as $label => $g) {
            $pairs[] = [$label, $g, $b[$name]['groups'][$label]];
        }
        foreach ($pairs as [$what, $p, $q]) {
            foreach ($p as $k => $v) {
                $w = $q[$k];
                $ok = ($k === 'avg_ms' && $v !== null && $w !== null) ? abs($v - $w) <= 0.1 : $v === $w;
                if (!$ok) {
                    $diff[] = "{$name} {$what}.{$k}: " . json_encode($v) . ' vs ' . json_encode($w);
                }
            }
        }
    }

    return $diff;
};

// --- 1. Without a summary: read from the log, figures match plain SQL
$raw = $run();
$exact = DB::table('api_loggers')->where('logged_at', '>=', now()->subDay())
    ->selectRaw('COUNT(*) c, SUM(CASE WHEN status_code IS NULL OR status_code >= 400 THEN 1 ELSE 0 END) e, MAX(duration) m')->first();
check('no summary: totals match the log', $raw['24h/service/both']['totals']['calls'] === (int) $exact->c
    && $raw['24h/service/both']['totals']['errors'] === (int) $exact->e && $raw['24h/service/both']['totals']['max_ms'] == round($exact->m, 1),
    json_encode($raw['24h/service/both']['totals']));
check('no summary: null consumer is its own group', isset($raw['24h/client/both']['groups']['(none)']));

// p95 estimate: in the same duration range as the exact value
$durations = DB::table('api_loggers')->where('logged_at', '>=', now()->subDay())->whereNotNull('duration')->orderBy('duration')->pluck('duration')->all();
$exactP95  = (float) $durations[(int) floor(0.95 * (count($durations) - 1))];
$bucketOf  = function (float $ms) { foreach (StatsAggregate::BOUNDS as $i => $b) { if ($ms <= $b) { return $i; } } return count(StatsAggregate::BOUNDS); };
$estimate  = $raw['24h/service/both']['totals']['p95_ms'];
check('p95 estimate is in the same duration range as the exact value', $bucketOf($estimate) === $bucketOf($exactP95) && $estimate <= $raw['24h/service/both']['totals']['max_ms'],
    "estimate {$estimate}, exact {$exactP95}");
check('p95 of one call is that call', StatsAggregate::summary(StatsAggregate::fromRow(['calls' => 1, 'duration_count' => 1, 'duration_sum' => 42, 'duration_max' => 42, 'b3' => 1]))['p95_ms'] == 42.0);

// --- 2. Rollup: same figures from the summary
$hours = $logger->rollup();
$summaryRows = DB::table('api_logger_stats')->count();
check('rollup: finished hours summarised, the current one not', $hours > 60 && DB::table('api_logger_stats')->max('hour') === now()->startOfHour()->subHour()->toDateTimeString(),
    "{$hours} hours, last " . DB::table('api_logger_stats')->max('hour'));
$diff = $same($raw, $run());
check('rollup: every period / group / direction gives the same figures as the log', $diff === [], implode('; ', array_slice($diff, 0, 5)));

DB::enableQueryLog();
$logger->stats(now()->subDays(7), 'service');
$queries = count(DB::getQueryLog());
DB::disableQueryLog();
DB::flushQueryLog();
check('rollup: a page needs a handful of queries', $queries <= 5, "{$queries} queries");

$logger->rollup();
check('rollup: running it again changes nothing', DB::table('api_logger_stats')->count() === $summaryRows && $same($raw, $run()) === []);

// --- 3. An entry saved late in the last summarised hour is counted by the next run
ApiLogger::insert(['log_id' => 'log_late', 'method' => 'GET', 'url' => 'http://x/late', 'direction' => 'inbound', 'service' => 'SVC9',
    'status_code' => 200, 'duration' => 12, 'logged_at' => now()->startOfHour()->subMinutes(30)->toDateTimeString()]);
$before = $logger->stats(now()->subDay(), 'service')['totals']['calls'];
$logger->rollup();
$after  = $logger->stats(now()->subDay(), 'service')['totals']['calls'];
check('late entry: counted after the next rollup', $after === $before + 1 && $after === $raw['24h/service/both']['totals']['calls'] + 1, "{$before} -> {$after}");

// New hour: the entries of the current hour come from the log
Carbon::setTestNow(now()->addHour());
ApiLogger::insert(['log_id' => 'log_new', 'method' => 'GET', 'url' => 'http://x/new', 'direction' => 'inbound', 'service' => 'SVC9',
    'status_code' => 503, 'duration' => 40, 'logged_at' => now()->toDateTimeString()]);
$week = $logger->stats(now()->subDays(7), 'service');
check('not summarised yet: still counted', $week['totals']['calls'] === 602 && collect($week['groups'])->firstWhere('label', 'SVC9')['errors'] === 1);
$logger->rollup();
check('rollup again: same figures', $logger->stats(now()->subDays(7), 'service')['totals'] === $week['totals']);

// --- 4. Prune keeps the statistics; --rebuild does not lose the pruned hours
$weekBefore = $logger->stats(now()->subDays(7), 'client')['totals'];
$logger->prune(now()->subHours(30)->startOfHour());
check('prune: statistics kept', $logger->stats(now()->subDays(7), 'client')['totals'] === $weekBefore);
Artisan::call('apilogger:rollup', ['--rebuild' => true]);
check('rollup --rebuild after prune: older hours kept, figures unchanged', str_contains(Artisan::output(), 'Summarised')
    && $logger->stats(now()->subDays(7), 'client')['totals'] === $weekBefore, json_encode($logger->stats(now()->subDays(7), 'client')['totals']));

// --- 5. keep_days
DB::table('api_logger_stats')->insert(['hour' => now()->subDays(500)->startOfHour()->toDateTimeString(), 'direction' => 'inbound', 'dimension' => 'service', 'label' => 'OLD', 'calls' => 1]);
config(['apilogger.stats.keep_days' => 400]);
$logger->rollup();
check('keep_days: older summary rows deleted', !DB::table('api_logger_stats')->where('label', 'OLD')->exists());

// --- 6. Turned off: read from the log only
config(['apilogger.stats.rollup' => false]);
DB::enableQueryLog();
$off = $logger->stats(now()->subDays(7), 'client')['totals'];
$touched = collect(DB::getQueryLog())->contains(fn ($q) => str_contains($q['query'], 'api_logger_stats'));
DB::disableQueryLog();
check('stats.rollup=false: the summary is not read', !$touched && $off['calls'] < $weekBefore['calls'], json_encode($off));
config(['apilogger.stats.rollup' => true]);

// --- 7. Command, schedule, clear, page
$events = collect(app(Schedule::class)->events())->map(fn ($e) => $e->command)->implode(' | ');
check('schedule: apilogger:rollup hourly', str_contains($events, 'apilogger:rollup'), $events);
$page = (string) send('GET', '/apilogger/stats?period=7d&group=service')->getContent();
check('stats page renders from the summary', str_contains($page, 'SVC9') && str_contains($page, 'estimated from duration ranges'));
$logger->clear();
check('clear: summary emptied too', DB::table('api_logger_stats')->count() === 0);

config(['apilogger.driver' => 'file']);
app()->forgetInstance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class);
app()->instance(\GDI\ApiLogger\Contracts\ApiLoggerInterface::class, new \GDI\ApiLogger\Drivers\FileLogger());
check('command: file driver refused clearly', Artisan::call('apilogger:rollup') === 1 && str_contains(Artisan::output(), 'database driver'));

Carbon::setTestNow();
finish();
