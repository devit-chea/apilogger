<?php

namespace GDI\ApiLogger\Outbound;

use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\AbstractLogger;
use GDI\ApiLogger\Support\Exchange;
use GDI\ApiLogger\Support\ExchangeContext;
use GDI\ApiLogger\Support\LogWriter;
use GDI\ApiLogger\Support\PendingLogs;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Request;
use Illuminate\Http\Client\Response;

/**
 * Logs calls made with Laravel's HTTP client (config apilogger.outbound.enabled): gateway → upstream
 * provider, gateway → X-Road / CamDX security server. Each attempt (retries included) is one entry with
 * direction "outbound", linked to the inbound request being handled by parent_log_id and correlation_id.
 * Calls made outside a logged request (queue jobs, commands) get their own correlation id and are saved at once;
 * calls made inside one wait in PendingLogs until its response has been sent (apilogger.after_response).
 */
class HttpClientListener
{
    /** Start time per PSR request object, to time calls that fail before a response. */
    protected array $started = [];

    /** Set while saving, so a driver that itself uses the HTTP client cannot loop. */
    protected static bool $saving = false;

    public function sending(RequestSending $event): void
    {
        $this->started[$this->key($event->request)] = microtime(true);
    }

    public function received(ResponseReceived $event): void
    {
        $duration = $this->duration($event->request, $event->response);
        $this->log($event->request, $event->response, $duration, null);
    }

    public function failed(ConnectionFailed $event): void
    {
        $duration = $this->duration($event->request, null);
        $error    = isset($event->exception) ? $event->exception->getMessage() : 'Connection failed';
        $this->log($event->request, null, $duration, $error);
    }

    protected function log(Request $request, ?Response $response, ?float $duration, ?string $error): void
    {
        if (static::$saving) {
            return;
        }

        static::$saving = true;
        try {
            $logger = app(ApiLoggerInterface::class);
            if (!$logger instanceof AbstractLogger) {
                return;
            }

            $context = app(ExchangeContext::class);
            $data = $logger->buildOutboundLogData(
                $request,
                $response,
                $context->logId,
                $context->correlationId ?? Exchange::correlationFromHeaders($request->headers()) ?? Exchange::newCorrelationId(),
                $duration,
                $error,
            );

            if ($context->active() && PendingLogs::enabled()) {
                // Saved with the request that made the call, after its response has been sent.
                app(PendingLogs::class)->add($data);
            } else {
                LogWriter::write($data);
            }
        } catch (\Throwable $e) {
            // Never let logging break the call
            logger()->error('[ApiLogger] Failed to log outbound call: ' . $e->getMessage());
        } finally {
            static::$saving = false;
        }
    }

    protected function duration(Request $request, ?Response $response): ?float
    {
        $key = $this->key($request);
        $start = $this->started[$key] ?? null;
        unset($this->started[$key]);

        $total = $response?->handlerStats()['total_time'] ?? null;
        if (is_numeric($total) && $total > 0) {
            return (float) $total * 1000;
        }

        return $start !== null ? (microtime(true) - $start) * 1000 : null;
    }

    protected function key(Request $request): int
    {
        return spl_object_id($request->toPsrRequest());
    }
}
