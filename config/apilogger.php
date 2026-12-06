<?php

return [

    /*
    |--------------------------------------------------------------------------
    | API Logger Driver
    |--------------------------------------------------------------------------
    | Supported: "file", "db"
    | You may also supply a fully qualified class name of your own driver
    | that implements \GDI\ApiLogger\Contracts\ApiLoggerInterface
    |
    */
    'driver' => env('APILOGGER_DRIVER', 'file'),

    /*
    |--------------------------------------------------------------------------
    | Queue Configuration
    |--------------------------------------------------------------------------
    | Enable async logging via Laravel queues to avoid blocking requests.
    |
    */
    'queue' => [
        'enabled' => env('APILOGGER_QUEUE_ENABLED', false),
        'connection' => env('APILOGGER_QUEUE_CONNECTION', 'default'),
        'queue' => env('APILOGGER_QUEUE_NAME', 'default'),
    ],

    /*
    |--------------------------------------------------------------------------
    | Write After the Response
    |--------------------------------------------------------------------------
    | Save the request's entry, and the outbound calls it made, after the response
    | has been sent (the middleware's terminate step), so logging adds no time to
    | the response. Set false to save before the response is returned.
    |
    */
    'after_response' => env('APILOGGER_AFTER_RESPONSE', true),

    /*
    |--------------------------------------------------------------------------
    | Detect Models
    |--------------------------------------------------------------------------
    | Fill the "models" column by turning on Laravel's query log during the request
    | and reading table names from it. It keeps every query of the request in memory:
    | turn it off for busy or query-heavy APIs.
    |
    */
    'detect_models' => env('APILOGGER_DETECT_MODELS', true),

    /*
    |--------------------------------------------------------------------------
    | Log File Path
    |--------------------------------------------------------------------------
    | Used when driver is set to "file". Path is relative to storage_path().
    |
    */
    'log_file' => 'logs/apilogger.log',

    /*
    |--------------------------------------------------------------------------
    | Max Log Entries (file driver)
    |--------------------------------------------------------------------------
    | Maximum number of log entries kept in the file. Older entries are
    | pruned automatically. Set to 0 for unlimited.
    |
    */
    'max_entries' => 1000,

    /*
    |--------------------------------------------------------------------------
    | Hidden Fields
    |--------------------------------------------------------------------------
    | These request payload fields will be replaced with "***" in the logs.
    |
    */
    'hidden_fields' => [
        'password',
        'password_confirmation',
        'secret',
        'token',
        'api_key',
        'credit_card',
    ],

    /*
    |--------------------------------------------------------------------------
    | Log Response Body
    |--------------------------------------------------------------------------
    | Whether to capture and store the response body.
    | Disable for high-traffic routes to save storage.
    |
    */
    'log_response' => env('APILOGGER_LOG_RESPONSE', true),

    /*
    |--------------------------------------------------------------------------
    | Max Response Body Length
    |--------------------------------------------------------------------------
    | Truncate response body stored in logs to this many characters.
    | Set to 0 for no limit.
    |
    */
    'max_response_length' => 5000,

    /*
    |--------------------------------------------------------------------------
    | Max URL Length
    |--------------------------------------------------------------------------
    | Truncate URL stored in logs to this many characters.
    | Set to 0 for no limit.
    |
    */
    'max_url_length' => 500,

    /*
    |--------------------------------------------------------------------------
    | Max Payload Length
    |--------------------------------------------------------------------------
    | Truncate request payload stored in logs to this many characters.
    | Set to 0 for no limit.
    |
    */
    'max_payload_length' => 5000,

    /*
    |--------------------------------------------------------------------------
    | Log Request Headers
    |--------------------------------------------------------------------------
    | Whether to capture and store request headers.
    |
    */
    'log_request_headers' => false,

    /*
    |--------------------------------------------------------------------------
    | Log Response Headers
    |--------------------------------------------------------------------------
    | Whether to capture and store response headers.
    |
    */
    'log_response_headers' => false,

    /*
    |--------------------------------------------------------------------------
    | Dashboard Route Configuration
    |--------------------------------------------------------------------------
    | Configure the prefix and middleware for the dashboard routes.
    |
    */
    'route' => [
        'prefix'     => 'apilogger',
        'middleware' => ['web'], // Add 'auth' or other middleware as needed
    ],

    /*
    |--------------------------------------------------------------------------
    | Dashboard Look
    |--------------------------------------------------------------------------
    | 'standalone' — self-contained pages with their own styling (default).
    | 'backpack'   — pages inside the Laravel Backpack (v6) admin panel, using its
    |                layout, theme and sidebar. Falls back to 'standalone' when
    |                Backpack is not installed. Put the dashboard behind Backpack's
    |                login, e.g. route.middleware = ['web', 'admin'].
    |
    */
    'ui' => env('APILOGGER_UI', 'standalone'),

    /*
    |--------------------------------------------------------------------------
    | Per-Page Results on Dashboard
    |--------------------------------------------------------------------------
    */
    'per_page' => 20,

    /*
    |--------------------------------------------------------------------------
    | Response Field Filtering
    |--------------------------------------------------------------------------
    | Keys to remove from response body before logging.
    | Supports nested dot notation: 'data.user.password'
    |
    */
    'exclude_response_keys' => [
        // 'data.password',
        // 'data.token',
        // 'data.secret',
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Keys to Keep (allowlist)
    |--------------------------------------------------------------------------
    | Store only these keys of a JSON response body, to save database space.
    | Dot notation, with "*" for every key at one level: 'data.*.id'.
    | Empty array = store the whole body. Applied before exclude_response_keys
    | and before max_response_length. Non-JSON bodies are stored unchanged.
    |
    */
    'response_keys' => [
        // 'response',
        // 'uuid',
        // 'message',
        // 'code',
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Route Response Rules
    |--------------------------------------------------------------------------
    | Override response_keys for specific routes. The key is a route name or a
    | path pattern ("*" wildcard); the first match wins. The value is:
    |   - an array of keys to keep
    |   - ['*'] or [] to store the whole body
    |   - false to store no body at all
    |
    */
    'response_rules' => [
        // 'endpoint.getDataByCode' => ['response', 'uuid', 'message', 'code', 'data.status'],
        // 'api/v3/user*'           => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload Keys to Keep (allowlist)
    |--------------------------------------------------------------------------
    | Same as response_keys, for the request payload. Empty array = store the
    | whole payload. Applied before hidden_fields masking and before
    | max_payload_length.
    |
    */
    'payload_keys' => [
        // 'site_id',
        // 'filter.*.name',
    ],

    /*
    |--------------------------------------------------------------------------
    | Per-Route Payload Rules
    |--------------------------------------------------------------------------
    | Same format as response_rules: route name or path pattern => array of
    | keys, ['*'] / [] for the whole payload, or false for no payload.
    |
    */
    'payload_rules' => [
        // 'endpoint.getDataByCode' => ['site_id', 'id_number'],
        // 'api/v3/password'        => false,
    ],

    /*
    |--------------------------------------------------------------------------
    | Rules Managed in the Dashboard
    |--------------------------------------------------------------------------
    | When enabled, payload/response rules can be managed at /{prefix}/rules and
    | are stored in the api_logger_rules table (run the migrations first).
    | Database rules are matched before the *_rules above; *_keys remain the
    | fallback. Rules are cached for cache_ttl seconds (0 = no cache) and the
    | cache is cleared whenever a rule is saved or deleted.
    |
    */
    'rules' => [
        'database'  => env('APILOGGER_DB_RULES', false),
        'cache_ttl' => (int) env('APILOGGER_RULES_CACHE_TTL', 300),
    ],

    /*
    |--------------------------------------------------------------------------
    | Response Key Paths to Exclude (JSON Path)
    |--------------------------------------------------------------------------
    | More powerful exclusion using JSON path patterns.
    | Example: 'data.users[*].password' removes password from all users
    |
    */
    'exclude_response_patterns' => [
        // 'data.*.password',
        // 'data.*.token',
    ],

    /*
    |--------------------------------------------------------------------------
    | Routes to Exclude from Logging
    |--------------------------------------------------------------------------
    | Routes that should not be logged (regex or simple string match).
    |
    */
    'exclude_routes' => [
        // 'health',
        // 'api/status',
    ],

    /*
    |--------------------------------------------------------------------------
    | Only Log Specific Routes
    |--------------------------------------------------------------------------
    | If non-empty, only routes matching these patterns will be logged.
    | Empty means log all routes (except excluded ones above).
    |
    */
    'include_routes' => [
        // 'api/',
        // 'admin/',
    ],

    /*
    |--------------------------------------------------------------------------
    | Payload Exclusions
    |--------------------------------------------------------------------------
    | Additional payload keys to exclude beyond hidden_fields.
    |
    */
    'exclude_payload_keys' => [
        // 'token',
        // 'refresh_token',
    ],

    /*
    |--------------------------------------------------------------------------
    | Data Exchange Metadata (X-Road / CamDX and similar platforms)
    |--------------------------------------------------------------------------
    | Read from request headers into indexed columns: the consumer (client), the
    | service, the platform's message id, the end user and the represented party.
    | List several header names per field to support other platforms; the first
    | present wins. Every logged request also gets a correlation id: taken from
    | the first correlation header present (a W3C traceparent gives its trace id),
    | otherwise a new UUID, and returned to the caller in response_header (null
    | to not add it). Outbound calls made while handling the request share it.
    |
    */
    'exchange' => [
        'enabled' => env('APILOGGER_EXCHANGE', true),
        'headers' => [
            'client'             => ['X-Road-Client'],
            'service'            => ['X-Road-Service'],
            'message_id'         => ['X-Road-Id'],
            'exchange_user'      => ['X-Road-UserId'],
            'represented_party'  => ['X-Road-Represented-Party'],
            'xroad_request_hash' => ['X-Road-Request-Hash'],
        ],
        'correlation_headers' => ['X-Correlation-Id', 'X-Request-Id', 'X-Road-Id', 'traceparent'],
        'response_header'     => env('APILOGGER_CORRELATION_HEADER', 'X-Correlation-Id'),
        // Path prefix of X-Road REST calls through a security server: /r1/{service id}/...
        'xroad_rest_prefix'   => 'r1',
    ],

    /*
    |--------------------------------------------------------------------------
    | Outbound Calls (Laravel HTTP client)
    |--------------------------------------------------------------------------
    | Log every call made with Http:: (to upstream providers, to an X-Road
    | security server...) as an entry with direction "outbound", linked to the
    | request being handled. Bodies use the same masking, rules and limits as
    | inbound requests; storage rules match "<host>/<path>". forward_correlation
    | adds the correlation id header (exchange.response_header) to every call.
    |
    */
    'outbound' => [
        'enabled'             => env('APILOGGER_OUTBOUND', false),
        'forward_correlation' => env('APILOGGER_FORWARD_CORRELATION', false),
        'exclude_hosts'       => [
            // '*.amazonaws.com',
        ],
        // Request headers stored as "***" when log_request_headers is on
        'masked_headers'      => ['authorization', 'cookie', 'x-api-key'],
    ],

    /*
    |--------------------------------------------------------------------------
    | Tamper-Evident Audit Trail (database driver)
    |--------------------------------------------------------------------------
    | Stores SHA-256 hashes of the original request and response bodies, and
    | chains every entry to the one before it. `php artisan apilogger:verify`
    | reports entries that were edited, inserted or deleted. Writes are
    | serialised on one lock row, so enable it where proof matters more than
    | the last bit of write throughput. Clearing logs from the dashboard is
    | disabled while it is on.
    |
    */
    'audit' => [
        'enabled' => env('APILOGGER_AUDIT', false),
    ],

    /*
    |--------------------------------------------------------------------------
    | Retention
    |--------------------------------------------------------------------------
    | `php artisan apilogger:prune` deletes entries older than `days`. When days
    | is set (and schedule is true) it runs daily at `at` through Laravel's
    | scheduler. null keeps everything.
    |
    */
    'retention' => [
        'days'     => env('APILOGGER_RETENTION_DAYS'),
        'schedule' => env('APILOGGER_PRUNE_SCHEDULE', true),
        'at'       => '02:30',
    ],

    /*
    |--------------------------------------------------------------------------
    | Statistics Summary (database driver)
    |--------------------------------------------------------------------------
    | `php artisan apilogger:rollup` adds up every finished hour into the
    | api_logger_stats table, so the Statistics page reads a few hundred
    | summary rows instead of every log entry of the period. It runs hourly at
    | `minute` through Laravel's scheduler (when schedule is true); entries not
    | summarised yet are read from api_loggers, so the page is always complete.
    | The summary outlives apilogger:prune and is kept for keep_days (null:
    | forever). The 95th percentile is estimated from duration ranges.
    |
    */
    'stats' => [
        'rollup'    => env('APILOGGER_STATS_ROLLUP', true),
        'schedule'  => env('APILOGGER_STATS_SCHEDULE', true),
        'minute'    => 5,
        'keep_days' => env('APILOGGER_STATS_KEEP_DAYS', 400),
    ],

];
