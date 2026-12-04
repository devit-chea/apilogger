<?php

namespace GDI\ApiLogger\Console;

use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\DatabaseLogger;
use Illuminate\Console\Command;

/**
 * Checks the audit hash chain (apilogger.audit.enabled, database driver): every entry's hash, every link to
 * the entry before it, and the chain head. Exits with 1 when something was changed or deleted.
 */
class VerifyAuditCommand extends Command
{
    protected $signature = 'apilogger:verify';

    protected $description = 'Verify the tamper-evident audit chain of the API logs';

    public function handle(ApiLoggerInterface $logger): int
    {
        if (!$logger instanceof DatabaseLogger) {
            $this->error('The audit chain needs the database driver (APILOGGER_DRIVER=db).');

            return self::FAILURE;
        }

        $this->info('Verifying the audit chain...');
        $result = $logger->verifyChain(function (int $seen) {
            if ($seen % 10000 === 0) {
                $this->line("  {$seen} entries read");
            }
        });

        $this->line("Audited entries checked: {$result['checked']}");
        if ($result['skipped'] > 0) {
            $this->line("Entries without a hash (logged before auditing was on): {$result['skipped']}");
        }
        $this->line("Chain head: {$result['head']}");

        if ($result['problems'] === []) {
            $this->info($result['checked'] > 0 ? 'OK: the audit chain is intact.' : 'No audited entries yet.');

            return self::SUCCESS;
        }

        $this->error(count($result['problems']) . ' problem(s) found:');
        foreach ($result['problems'] as $problem) {
            $this->line('  - ' . $problem);
        }

        return self::FAILURE;
    }
}
