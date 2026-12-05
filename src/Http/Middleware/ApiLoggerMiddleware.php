<?php

namespace GDI\ApiLogger\Http\Middleware;

use Closure;
use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Support\Exchange;
use GDI\ApiLogger\Support\ExchangeContext;
use GDI\ApiLogger\Support\LogWriter;
use GDI\ApiLogger\Support\PendingLogs;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ApiLoggerMiddleware
{
    public function __construct(protected ApiLoggerInterface $logger) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Model names are guessed from the query log (apilogger.detect_models). A query log we turned on
        // ourselves is switched off and emptied once the entry is built, so it doesn't keep growing.
        $ownQueryLog = false;
        if (config('apilogger.detect_models', true)) {
            try {
                if (!DB::logging()) {
                    DB::enableQueryLog();
                    $ownQueryLog = true;
                }
            } catch (\Throwable) {}
        }

        $startTime = microtime(true);

        // The log id and correlation id are known before the request runs, so outbound calls made while
        // handling it are linked to it (ExchangeContext), and the caller gets the correlation id back.
        $context = null;
        try {
            $correlationId = Exchange::correlationFromHeaders($request->headers->all()) ?? Exchange::newCorrelationId();
            $logId         = uniqid('log_', true);
            $request->attributes->set('apilogger.log_id', $logId);
            $request->attributes->set('apilogger.correlation_id', $correlationId);
            $context = app(ExchangeContext::class);
            $context->begin($logId, $correlationId);
        } catch (\Throwable $e) {
            logger()->error('[ApiLogger] Failed to start the exchange context: ' . $e->getMessage());
        }

        try {
            /** @var Response $response */
            $response = $next($request);

            try {
                $header = config('apilogger.exchange.response_header', 'X-Correlation-Id');
                if ($header && isset($correlationId) && !$response->headers->has($header)) {
                    $response->headers->set($header, $correlationId);
                }

                $data = $this->logger->buildLogData($request, $response, $startTime);

                // Skip logging if route is excluded
                if (!empty($data)) {
                    if (PendingLogs::enabled()) {
                        // Saved in terminate(), after the response has been sent.
                        app(PendingLogs::class)->add($data, first: true);
                    } else {
                        LogWriter::write($data);
                    }
                }
            } catch (\Throwable $e) {
                // Never let logging break the application
                logger()->error('[ApiLogger] Failed to log request: ' . $e->getMessage());
            }

            return $response;
        } finally {
            $context?->end();
            if ($ownQueryLog) {
                try {
                    DB::disableQueryLog();
                    DB::flushQueryLog();
                } catch (\Throwable) {}
            }
        }
    }

    /** Called by the HTTP kernel after the response has been sent: save what handle() and the outbound listener collected. */
    public function terminate(Request $request, Response $response): void
    {
        try {
            app(PendingLogs::class)->flush();
        } catch (\Throwable $e) {
            logger()->error('[ApiLogger] Failed to save logs after the response: ' . $e->getMessage());
        }
    }
}
