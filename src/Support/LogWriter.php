<?php

namespace GDI\ApiLogger\Support;

use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Jobs\WriteApiLog;

/**
 * Saves a built log entry now, or on the queue when apilogger.queue.enabled is set.
 */
class LogWriter
{
    public static function write(array $data): void
    {
        if ($data === []) {
            return;
        }

        if (config('apilogger.queue.enabled', false)) {
            WriteApiLog::dispatch($data);
        } else {
            app(ApiLoggerInterface::class)->save($data);
        }
    }
}
