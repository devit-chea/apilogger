<?php

namespace GDI\ApiLogger\Support;

/**
 * Log entries of the request being handled, saved after the response has been sent (apilogger.after_response):
 * the middleware adds the inbound entry, the outbound listener the calls made while handling it, and
 * ApiLoggerMiddleware::terminate() writes them all. Under PHP-FPM the caller already has the response by then
 * (fastcgi_finish_request), so the database writes no longer add to the response time.
 * Bound as a scoped singleton, so it is per request / per queue job (Octane-safe).
 */
class PendingLogs
{
    /** @var array<int, array> */
    protected array $entries = [];

    public static function enabled(): bool
    {
        return (bool) config('apilogger.after_response', true);
    }

    /** @param bool $first put it before the entries already waiting (the inbound request before its calls) */
    public function add(array $data, bool $first = false): void
    {
        if ($data === []) {
            return;
        }

        $first ? array_unshift($this->entries, $data) : $this->entries[] = $data;
    }

    public function count(): int
    {
        return count($this->entries);
    }

    /** Saves every waiting entry; one failing entry does not stop the others. */
    public function flush(): void
    {
        $entries       = $this->entries;
        $this->entries = [];

        foreach ($entries as $data) {
            try {
                LogWriter::write($data);
            } catch (\Throwable $e) {
                // Never let logging break the application
                logger()->error('[ApiLogger] Failed to save a log entry: ' . $e->getMessage());
            }
        }
    }
}
