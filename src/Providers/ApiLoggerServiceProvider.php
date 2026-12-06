<?php

namespace GDI\ApiLogger\Providers;

use GDI\ApiLogger\Console\ClearLogsCommand;
use GDI\ApiLogger\Console\ImportRulesCommand;
use GDI\ApiLogger\Console\PruneLogsCommand;
use GDI\ApiLogger\Console\RollupStatsCommand;
use GDI\ApiLogger\Console\VerifyAuditCommand;
use GDI\ApiLogger\Outbound\HttpClientListener;
use GDI\ApiLogger\Support\ExchangeContext;
use GDI\ApiLogger\Support\PendingLogs;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Events\MigrationsEnded;
use Illuminate\Http\Client\Events\ConnectionFailed;
use Illuminate\Http\Client\Events\RequestSending;
use Illuminate\Http\Client\Events\ResponseReceived;
use Illuminate\Http\Client\Factory as HttpFactory;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\ServiceProvider;
use GDI\ApiLogger\Rules\RuleRepository;
use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\DatabaseLogger;
use GDI\ApiLogger\Drivers\FileLogger;
use GDI\ApiLogger\Exceptions\InvalidApiLogDriverException;
use GDI\ApiLogger\Http\Middleware\ApiLoggerMiddleware;

class ApiLoggerServiceProvider extends ServiceProvider
{
    public function register(): void
    {
        // Merge default config
        $this->mergeConfigFrom(__DIR__ . '/../../config/apilogger.php', 'apilogger');

        // Bind the driver to the interface
        $this->app->singleton(ApiLoggerInterface::class, function ($app) {
            $driver = config('apilogger.driver', 'file');

            return match (true) {
                $driver === 'db'       => new DatabaseLogger(),
                $driver === 'file'     => new FileLogger(),
                class_exists($driver)  => new $driver(),
                default                => throw new InvalidApiLogDriverException("ApiLogger: unsupported driver [{$driver}]")
            };
        });

        // Payload/response storage rules (config + optional database table)
        $this->app->singleton(RuleRepository::class);

        // The inbound request being logged (reset per request / job)
        $this->app->scoped(ExchangeContext::class);
        $this->app->scoped(PendingLogs::class);
        $this->app->singleton(HttpClientListener::class);

        // Register middleware alias
        $this->app['router']->aliasMiddleware('apilogger', ApiLoggerMiddleware::class);
    }

    public function boot(): void
    {
        // Views
        $this->loadViewsFrom(__DIR__ . '/../../resources/views', 'apilogger');

        // Migrations
        $this->loadMigrationsFrom(__DIR__ . '/../../database/migrations');

        // Routes
        $this->loadRoutesFrom(__DIR__ . '/../../routes/web.php');

        $this->bootOutbound();

        // New columns are used as soon as the migration has run
        Event::listen(MigrationsEnded::class, fn () => DatabaseLogger::flushColumnCache());

        // Retention: prune daily when apilogger.retention.days is set
        if (config('apilogger.retention.days') && config('apilogger.retention.schedule', true)) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('apilogger:prune')->dailyAt((string) config('apilogger.retention.at', '02:30'))
                    ->withoutOverlapping()->onOneServer();
            });
        }

        // Statistics: summarise the finished hours, hourly, for the database driver
        $driver = config('apilogger.driver');
        if (config('apilogger.stats.rollup', true) && config('apilogger.stats.schedule', true)
            && ($driver === 'db' || (is_string($driver) && is_a($driver, DatabaseLogger::class, true)))) {
            $this->callAfterResolving(Schedule::class, function (Schedule $schedule) {
                $schedule->command('apilogger:rollup')->hourlyAt((int) config('apilogger.stats.minute', 5))
                    ->withoutOverlapping()->onOneServer();
            });
        }

        // Publishables
        if ($this->app->runningInConsole()) {
            // Config
            $this->publishes([
                __DIR__ . '/../../config/apilogger.php' => config_path('apilogger.php'),
            ], 'apilogger-config');

            // Views
            $this->publishes([
                __DIR__ . '/../../resources/views' => resource_path('views/vendor/apilogger'),
            ], 'apilogger-views');

            // Migrations
            $this->publishes([
                __DIR__ . '/../../database/migrations' => database_path('migrations'),
            ], 'apilogger-migrations');

            // Register artisan command
            $this->commands([ClearLogsCommand::class, ImportRulesCommand::class, PruneLogsCommand::class, RollupStatsCommand::class, VerifyAuditCommand::class]);
        }
    }

    /**
     * Outbound call logging (Laravel HTTP client events), and optionally sending the correlation id
     * of the request being handled with every outbound call.
     */
    protected function bootOutbound(): void
    {
        if (!config('apilogger.outbound.enabled', false)) {
            return;
        }

        Event::listen(RequestSending::class, [HttpClientListener::class, 'sending']);
        Event::listen(ResponseReceived::class, [HttpClientListener::class, 'received']);
        Event::listen(ConnectionFailed::class, [HttpClientListener::class, 'failed']);

        $header = config('apilogger.exchange.response_header', 'X-Correlation-Id');
        if ($header && config('apilogger.outbound.forward_correlation', false)) {
            $this->callAfterResolving(HttpFactory::class, function (HttpFactory $http) use ($header) {
                if (!method_exists($http, 'globalRequestMiddleware')) {
                    return; // Laravel < 10.14
                }
                $http->globalRequestMiddleware(function ($request) use ($header) {
                    $context = app(ExchangeContext::class);

                    return ($context->correlationId && !$request->hasHeader($header))
                        ? $request->withHeader($header, $context->correlationId)
                        : $request;
                });
            });
        }
    }
}
