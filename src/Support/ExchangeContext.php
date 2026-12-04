<?php

namespace GDI\ApiLogger\Support;

/**
 * The inbound request being logged right now: its log id and correlation id. The middleware fills it before
 * the request runs, so outbound calls made while handling it (Laravel HTTP client) are linked to it.
 * Bound as a scoped singleton, so it is reset between requests and queue jobs (Octane-safe).
 */
class ExchangeContext
{
    public ?string $logId = null;

    public ?string $correlationId = null;

    public function begin(string $logId, string $correlationId): void
    {
        $this->logId         = $logId;
        $this->correlationId = $correlationId;
    }

    public function end(): void
    {
        $this->logId         = null;
        $this->correlationId = null;
    }

    public function active(): bool
    {
        return $this->logId !== null;
    }
}
