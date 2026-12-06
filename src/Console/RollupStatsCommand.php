<?php

namespace GDI\ApiLogger\Console;

use Carbon\CarbonInterface;
use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\DatabaseLogger;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Schema;

/**
 * Fills the hourly statistics summary (api_logger_stats), so the Statistics page does not read every log entry
 * of the period. Scheduled hourly when apilogger.stats.rollup is on (database driver).
 */
class RollupStatsCommand extends Command
{
    protected $signature = 'apilogger:rollup
        {--rebuild : Compute every hour that still has log entries again}';

    protected $description = 'Summarise API log entries per hour for the statistics page';

    public function handle(ApiLoggerInterface $logger): int
    {
        if (!$logger instanceof DatabaseLogger) {
            $this->error('The hourly summary needs the database driver (APILOGGER_DRIVER=db).');

            return self::FAILURE;
        }
        if (!Schema::hasTable('api_logger_stats')) {
            // Not a failure: right after composer update the scheduled run must not fail every hour until
            // someone migrates. The Statistics page reads the log itself meanwhile.
            $this->warn('Skipped: the api_logger_stats table does not exist yet (run php artisan migrate).');

            return self::SUCCESS;
        }

        $verbose = $this->output->isVerbose();
        $hours   = $logger->rollup((bool) $this->option('rebuild'), $verbose
            ? fn (CarbonInterface $hour) => $this->line('  ' . $hour->format('Y-m-d H:00'))
            : null);

        $this->info("Summarised {$hours} hour(s).");

        return self::SUCCESS;
    }
}
