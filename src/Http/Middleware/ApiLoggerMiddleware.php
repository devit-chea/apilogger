<?php

namespace GDI\ApiLogger\Http\Middleware;

use Closure;
use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Support\Exchange;
use GDI\ApiLogger\Support\ExchangeContext;
use GDI\ApiLogger\Support\LogWriter;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpFoundation\Response;

class ApiLoggerMiddleware
{
    public function __construct(protected ApiLoggerInterface $logger) {}

    public function handle(Request $request, Closure $next): Response
    {
        // Enable DB query log so we can extract touched models
        try {
            DB::enableQueryLog();
        } catch (\Throwable) {}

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
                    LogWriter::write($data);
                }
            } catch (\Throwable $e) {
                // Never let logging break the application
                logger()->error('[ApiLogger] Failed to log request: ' . $e->getMessage());
            }

            return $response;
        } finally {
            $context?->end();
        }
    }
}
