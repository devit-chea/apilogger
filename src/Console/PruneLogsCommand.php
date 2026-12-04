<?php

namespace GDI\ApiLogger\Console;

use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\AbstractLogger;
use Illuminate\Console\Command;

/**
 * Retention policy: delete entries older than N days. Scheduled daily when apilogger.retention.days is set.
 */
class PruneLogsCommand extends Command
{
    protected $signature = 'apilogger:prune
        {--days= : Keep this many days (default: config apilogger.retention.days)}
        {--pretend : Only say what would be deleted}';

    protected $description = 'Delete API log entries older than the retention period';

    public function handle(ApiLoggerInterface $logger): int
    {
        $days = $this->option('days') ?? config('apilogger.retention.days');
        if ($days === null || $days === '' || !is_numeric($days) || (int) $days < 1) {
            $this->error('Set --days or APILOGGER_RETENTION_DAYS (config apilogger.retention.days) to a number of days, 1 or more.');

            return self::FAILURE;
        }

        if (!$logger instanceof AbstractLogger) {
            $this->error('The configured driver does not support pruning.');

            return self::FAILURE;
        }

        $before = now()->subDays((int) $days)->startOfDay();

        if ($this->option('pretend')) {
            $this->info("Would delete entries logged before {$before->toDateTimeString()} ({$days} days kept).");

            return self::SUCCESS;
        }

        $deleted = $logger->prune($before);
        $this->info("Deleted {$deleted} entries logged before {$before->toDateTimeString()} ({$days} days kept).");

        return self::SUCCESS;
    }
}
