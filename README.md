# API Logger

A self-maintained Laravel package for logging, inspecting, and debugging API requests.
Supports both **file** and **database** drivers, a built-in dashboard, and is fully extensible with custom drivers.

---

## Features

- Logs: HTTP method, URL, status code, duration (ms), request payload, response body, controller, action method, Eloquent models retrieved, IP, and authenticated user
- Two storage drivers out of the box: **file** and **db**
- Pluggable custom driver interface
- Dashboard UI at `/apilogger` with filtering, pagination, and detail view
- Hidden fields (passwords, tokens, etc.) automatically masked
- **Response filtering** - Remove sensitive keys from logged responses
- **Route filtering** - Exclude or include specific routes from logging
- **Performance optimized** - Database driver splits large data into separate table
- Artisan command to clear logs
- Zero external JS/CSS dependencies — dashboard is self-contained
- **Data exchange platforms** (X-Road, CamDX and similar): consumer, service, message id and correlation id per call, searchable on the dashboard
- **Outbound call logging**: calls made with Laravel's `Http::` client, linked to the request that made them
- **Tamper-evident audit trail**: hashes of the original bodies and a hash chain checked by `apilogger:verify`
- **Retention, export and statistics**: `apilogger:prune`, CSV/JSON export, calls / error rate / p95 latency per service or consumer
- Optional **Laravel Backpack** look for the dashboard

---

## Installation

### 1. Place the package in your project

For an internal package, add it to your project's `packages/` directory and register it in `composer.json`:

```json
"repositories": [
    {
        "type": "path",
        "url": "./packages/apilogger"
    }
],
"require": {
    "gdi/apilogger": "*"
}
```

Then run:

```bash
composer require gdi/apilogger
```

### 2. Publish the config

```bash
php artisan vendor:publish --tag=apilogger-config
```

This creates `config/apilogger.php`.

### 3. (Optional) Publish views

Only needed if you want to customise the dashboard UI:

```bash
php artisan vendor:publish --tag=apilogger-views
```

### 4. (DB driver only) Run the migration

```bash
php artisan vendor:publish --tag=apilogger-migrations
php artisan migrate
```

---

## Configuration

`config/apilogger.php`:

### Storage Settings

| Key | Default | Description |
|---|---|---|
| `driver` | `file` | Storage driver: `file`, `db`, or a custom class name |
| `log_file` | `logs/apilogger.log` | File path (relative to `storage/`) for the file driver |
| `max_entries` | `1000` | Max entries kept by file driver (0 = unlimited) |

### Queue Settings

| Key | Default | Description |
|---|---|---|
| `queue.enabled` | `false` | Enable async logging via queue |
| `queue.connection` | `default` | Queue connection to use |
| `queue.queue` | `default` | Queue name to push jobs to |
| `after_response` | `true` | Save entries after the response has been sent (the middleware's `terminate` step), so logging adds no time to the response. Outbound calls made during the request are saved with it. Env `APILOGGER_AFTER_RESPONSE` |

You can also set these via `.env`:

```env
APILOGGER_DRIVER=db
APILOGGER_QUEUE_ENABLED=true
APILOGGER_QUEUE_CONNECTION=database
APILOGGER_QUEUE_NAME=logs
```

### Data Capture Settings

| Key | Default | Description |
|---|---|---|
| `log_response` | `true` | Whether to capture response body |
| `log_request_headers` | `false` | Whether to capture request headers |
| `log_response_headers` | `false` | Whether to capture response headers |
| `detect_models` | `true` | Fill the `models` column from Laravel's query log (keeps every query of the request in memory; turn off for busy APIs). Env `APILOGGER_DETECT_MODELS` |

### Data Truncation Settings

| Key | Default | Description |
|---|---|---|
| `max_response_length` | `5000` | Max characters per response (0 = unlimited) |
| `max_url_length` | `500` | Max characters per URL (0 = unlimited) |
| `max_payload_length` | `5000` | Max characters per payload (0 = unlimited) |

### Security Settings

| Key | Default | Description |
|---|---|---|
| `hidden_fields` | `[password, password_confirmation, secret, token, api_key, credit_card]` | Request fields replaced with `***` |
| `exclude_payload_keys` | `[]` | Additional payload keys to mask |
| `exclude_response_keys` | `[]` | Response keys to remove (supports nested: `data.user.password`) |
| `exclude_response_patterns` | `[]` | Response patterns with wildcards (e.g., `data.*.password`) |

### Route Filtering

| Key | Default | Description |
|---|---|---|
| `exclude_routes` | `[]` | Routes to skip logging (string or regex) |
| `include_routes` | `[]` | Only log these routes (empty = log all) |

### Dashboard Settings

| Key | Default | Description |
|---|---|---|
| `route.prefix` | `apilogger` | Dashboard URL prefix |
| `route.middleware` | `['web']` | Middleware applied to dashboard routes |
| `per_page` | `20` | Entries per page on the dashboard |
| `exchange.enabled` | `true` | Record data-exchange headers (X-Road by default). Env: `APILOGGER_EXCHANGE` |
| `exchange.headers` | X-Road headers | Header names per field (`client`, `service`, `message_id`, `exchange_user`, `represented_party`, `xroad_request_hash`); first present wins |
| `exchange.correlation_headers` | `X-Correlation-Id`, `X-Request-Id`, `X-Road-Id`, `traceparent` | Where the correlation id is read from; a new UUID otherwise |
| `exchange.response_header` | `X-Correlation-Id` | Response header that returns the correlation id (null: none). Env: `APILOGGER_CORRELATION_HEADER` |
| `exchange.xroad_rest_prefix` | `r1` | Path prefix of X-Road REST calls, to read the service id from outbound URLs |
| `outbound.enabled` | `false` | Log `Http::` calls. Env: `APILOGGER_OUTBOUND` |
| `outbound.forward_correlation` | `false` | Send the correlation id header with every outbound call. Env: `APILOGGER_FORWARD_CORRELATION` |
| `outbound.exclude_hosts` | `[]` | Hosts not logged (`*` wildcard) |
| `outbound.masked_headers` | `authorization`, `cookie`, `x-api-key` | Stored as `***` when `log_request_headers` is on |
| `audit.enabled` | `false` | Hash chain + body hashes (database driver). Env: `APILOGGER_AUDIT` |
| `retention.days` | `null` | Days kept by `apilogger:prune` (null: keep everything). Env: `APILOGGER_RETENTION_DAYS` |
| `retention.schedule` | `true` | Run `apilogger:prune` daily when `days` is set. Env: `APILOGGER_PRUNE_SCHEDULE` |
| `retention.at` | `02:30` | Time of the daily prune |
| `stats.rollup` | `true` | Read full hours from the hourly summary (`api_logger_stats`, database driver). Env: `APILOGGER_STATS_ROLLUP` |
| `stats.schedule` | `true` | Run `apilogger:rollup` hourly. Env: `APILOGGER_STATS_SCHEDULE` |
| `stats.minute` | `5` | Minute past the hour of the scheduled rollup |
| `stats.keep_days` | `400` | Days of hourly summary kept (null: forever). Env: `APILOGGER_STATS_KEEP_DAYS` |
| `ui` | `standalone` | `standalone` (own styling) or `backpack` (inside the Laravel Backpack admin panel). Env: `APILOGGER_UI` |

You can also set these via `.env`:

```env
APILOGGER_DRIVER=db
APILOGGER_LOG_RESPONSE=true
APILOGGER_UI=backpack
```

### Laravel Backpack

With [Backpack](https://backpackforlaravel.com) v6 installed, set `APILOGGER_UI=backpack` and the dashboard pages (logs, log detail, response, storage rules) render inside the admin panel: its layout, theme (Tabler or CoreUI), sidebar, breadcrumbs and Line Awesome icons. If Backpack is missing, the standalone pages are used.

Put the dashboard behind Backpack's login, and optionally under its URL prefix:

```php
'route' => [
    'prefix'     => 'admin/apilogger',
    'middleware' => ['web', 'admin'],   // 'admin' = config('backpack.base.middleware_key')
],
'ui' => env('APILOGGER_UI', 'backpack'),
```

Then add it to the sidebar in `resources/views/vendor/backpack/ui/inc/menu_items.blade.php`:

```blade
<x-backpack::menu-item title="API logs" icon="la la-stream" :link="route('apilogger.index')" />
```

---

## Usage

### Add middleware to routes

Apply the `apilogger` middleware to any route or route group you want to log:

```php
// Single route
Route::middleware('apilogger')->post('/api/orders', [OrderController::class, 'store']);

// Route group
Route::middleware(['auth:sanctum', 'apilogger'])->group(function () {
    Route::apiResource('products', ProductController::class);
});
```

### Dashboard

Visit `http://yourdomain.com/apilogger` to view the log dashboard.

You can filter by transaction / correlation id, direction, HTTP method, status code, URL, consumer, service and date range, export the result, and open Statistics.

### Artisan commands

| Command | |
|---|---|
| `apilogger:clear` | Delete all entries |
| `apilogger:prune [--days=N] [--pretend]` | Delete entries older than the retention period |
| `apilogger:rollup [--rebuild]` | Summarise finished hours for the statistics page (scheduled hourly) |
| `apilogger:verify` | Check the audit hash chain |
| `apilogger:import-rules` | Copy storage rules from the config file into the database |

### Clear logs via Artisan

```bash
php artisan apilogger:clear
```

### Using Queues for Async Logging

For high-traffic applications, you can enable async logging to avoid blocking API responses:

```php
// config/apilogger.php
'queue' => [
    'enabled' => true,
    'connection' => 'database',  // redis, sqs, etc.
    'queue' => 'logs',
],
```

Or via `.env`:

```env
APILOGGER_QUEUE_ENABLED=true
APILOGGER_QUEUE_CONNECTION=database
APILOGGER_QUEUE_NAME=logs
```

Make sure your queue worker is running:

```bash
php artisan queue:work --queue=logs
```

---

## Advanced Configuration

### Storing Only the Important Response Data

To save database space, keep only the keys you need from a JSON response. Dot notation is supported, and `*` matches every key at one level (`data.*.id` keeps the `id` of every item):

```php
// Applies to every logged route. Empty array = store the whole body.
'response_keys' => [
    'response',
    'uuid',
    'message',
    'code',
],
```

Override it per route. The key is a route name or a path pattern (`*` wildcard), and the first match wins:

```php
'response_rules' => [
    'endpoint.getDataByCode' => ['response', 'uuid', 'message', 'code', 'data.status'],
    'api/v3/user*'           => false,   // store no response body
    'api/v3/debug/*'         => ['*'],   // store the whole body
],
```

Order of processing: keep `response_keys` / rule keys → remove `exclude_response_keys` and `exclude_response_patterns` → cut to `max_response_length`. Non-JSON bodies (e.g. HTML error pages) are stored unchanged, then cut. Bodies are stored with unescaped Unicode, so Khmer text takes about half the space of `\uXXXX` escapes.

### Storing Only the Important Payload Data

The request payload has the same options, `payload_keys` and `payload_rules`, with the same format:

```php
'payload_keys' => [],   // empty = store the whole payload

'payload_rules' => [
    'endpoint.getDataByCode' => ['site_id', 'id_number'],
    'api/v3/password'        => false,   // store no payload
],
```

Order of processing: keep `payload_keys` / rule keys → mask `hidden_fields` and `exclude_payload_keys` with `***` → cut to `max_payload_length`.

### Managing Rules in the Dashboard

Payload and response rules can also be stored in the database and managed at `/apilogger/rules` (protected by the dashboard's `route.middleware`).

```env
APILOGGER_DB_RULES=true
APILOGGER_RULES_CACHE_TTL=300   # seconds, 0 = no cache
```

```bash
php artisan migrate                    # creates api_logger_rules
php artisan apilogger:import-rules     # optional: copy the config rules into the table
```

The **Import from config** button on the Rules page does the same as the command. Rules with the same type and pattern are skipped, so it is safe to run twice. Global `*_keys` lists are imported as a `*` rule with priority 1000.

Each rule has a type (payload or response), a route name or path pattern, an action (keep these keys / store everything / store nothing), a priority (lower runs first) and an enabled switch. Matching order: enabled database rules by priority → `*_rules` from config → `*_keys` from config. Rules are cached; saving or deleting a rule clears the cache, and each process re-reads it within 10 seconds.

### Filtering Response Data

Remove sensitive keys from logged responses:

```php
'exclude_response_keys' => [
    'data.password',
    'data.token',
    'data.secret',
    'user.card_number',  // Nested keys supported
],
```

Use wildcard patterns for arrays:

```php
'exclude_response_patterns' => [
    'data.users[*].password',  // Removes password from all users
    'data.items[*].secret',
],
```

### Excluding Routes

Skip logging for health checks or status endpoints:

```php
'exclude_routes' => [
    'health',
    'api/status',
    'webhook/test',  // Exact match or regex
],
```

Only log specific routes:

```php
'include_routes' => [
    'api/',
    'admin/',
],
```

### Masking Nested Payload Fields

Mask sensitive data in nested request payloads:

```php
'hidden_fields' => [
    'password',
    'token',
],

'exclude_payload_keys' => [
    'user.password',
    'card.cvv',
],
```

---

## Data Exchange Platforms (X-Road, CamDX)

Built for gateways that exchange data between organisations through [X-Road](https://x-road.global) based platforms such as CamDX (Cambodia), and through direct REST integrations.

### What is recorded

| Column | Inbound request (received) | Outbound call (sent with `Http::`) |
|---|---|---|
| `direction` | `inbound` | `outbound` |
| `client` | `X-Road-Client` header, e.g. `CAMBODIA/COM/CAMDX-000123/BANK-APP` | its `X-Road-Client` request header |
| `service` | `X-Road-Service` header | from the X-Road REST URL `/r1/{INSTANCE/CLASS/MEMBER/SUBSYSTEM/SERVICE}/...` |
| `message_id` | `X-Road-Id` header | `X-Road-Id` response header |
| `exchange_user`, `represented_party` | `X-Road-UserId`, `X-Road-Represented-Party` | same headers |
| `xroad_request_hash` | — | `X-Road-Request-Hash` response header |
| `correlation_id` | from `X-Correlation-Id`, `X-Request-Id`, `X-Road-Id` or W3C `traceparent`; a new UUID otherwise | the correlation id of the request being handled |
| `parent_log_id` | — | log id of the request being handled |

The correlation id is returned to the caller in `X-Correlation-Id`, so a partner can quote it in a support request; searching for it on the dashboard shows the request and every call it made ("Same transaction" on the detail page). Other platforms: list their header names in `exchange.headers`. To fill the fields another way (e.g. from the authenticated partner), override `exchangeData(Request $request)` in a driver that extends `DatabaseLogger`.

### Outbound calls

```env
APILOGGER_OUTBOUND=true
APILOGGER_FORWARD_CORRELATION=true   # optional: send X-Correlation-Id upstream
```

Every call made with Laravel's HTTP client is stored (each retry attempt separately), with the same masking, storage rules and length limits as inbound requests. Storage rules match `<host>/<path>` for outbound calls, e.g. `10.0.0.5/r1/CAMBODIA/*`. Calls that get no response are stored without a status code, with the error message as the response. Calls made outside a logged request (queue jobs, commands) get their own correlation id.

### Tamper-evident audit trail

```env
APILOGGER_AUDIT=true
```

Each entry stores the SHA-256 of the request body as received and of the response body as sent (before masking or truncation, so a member can prove which message was exchanged), and an `entry_hash` that covers the entry's fields, its stored bodies and the previous entry's hash. Check it at any time:

```bash
php artisan apilogger:verify   # exit code 1 when an entry was edited, inserted or deleted
```

The log detail page shows Verified or Tampered. While the audit trail is on, logs cannot be cleared from the dashboard; use the retention policy instead (pruning the oldest entries keeps the rest verifiable). Writes are serialised on one lock row (`api_logger_chain`). Database driver only.

### Retention, export and statistics

```env
APILOGGER_RETENTION_DAYS=365
```

```bash
php artisan apilogger:prune             # uses retention.days; scheduled daily at retention.at
php artisan apilogger:prune --days=90 --pretend
```

The scheduled prune needs Laravel's scheduler running (`php artisan schedule:run` every minute).

- **Export**: the list page exports the entries matching its filters as CSV (UTF-8 with BOM, spreadsheet formulas neutralised) or JSON lines, without bodies: `/apilogger/export?format=csv&client=...`
- **Statistics**: `/apilogger/stats` shows calls, errors, error rate, average, 95th percentile and maximum duration over 24 hours to 90 days, per service or per consumer, inbound, outbound or both. Full hours are read from the hourly summary that `apilogger:rollup` fills (`api_logger_stats`, database driver, scheduled hourly), so the page stays fast however many entries there are; hours not summarised yet are read from the log itself. The summary is kept after the entries are pruned (`stats.keep_days`). The 95th percentile is estimated from duration ranges (5 ms … 30 s), so it can differ slightly from the exact value.

### Upgrading to 2.5

Run `php artisan migrate` (creates `api_logger_stats`), then `php artisan apilogger:rollup` once to summarise the existing entries (it can take a while on a large table; later runs only do the new hours). Keep Laravel's scheduler running for the hourly run. Until then, the Statistics page reads the log itself, as before.

### Upgrading to 2.3

Run `php artisan migrate`: it adds the new columns to `api_loggers` and creates `api_logger_chain`. Until it has run, logging continues without the new fields. A driver that overrode `save()` to add its own columns should override `columns(array $data)` instead:

```php
protected function columns(array $data): array
{
    return parent::columns($data) + ['tenant_id' => $data['tenant_id'] ?? null];
}
```

---

## Database Driver Optimization

The database driver uses a two-table schema for better performance:

- **`api_loggers`** - Indexable fields (method, URL, status_code, user_id, logged_at)
- **`api_logger_responses`** - Large data (response, payload, headers)

This separation allows:
- Faster queries on the main table
- Lazy loading of response data only when needed
- Efficient indexing on frequently filtered fields

---

## Securing the Dashboard

In `config/apilogger.php`, add authentication middleware:

```php
'route' => [
    'prefix'     => 'apilogger',
    'middleware' => ['web', 'auth'],   // or ['web', 'auth', 'can:view-logs']
],
```

---

## Custom Driver

You can implement your own storage backend (e.g. Redis, MongoDB, S3):

### Step 1 — Create your driver class

```php
<?php

namespace App\ApiLogger;

use GDI\ApiLogger\Drivers\AbstractLogger;

class RedisLogger extends AbstractLogger
{
    public function save(array $data): void
    {
        // push $data to Redis
    }

    public function all(int $perPage = 20, array $filters = []): mixed
    {
        // return paginated results
    }

    public function find(mixed $id): ?array
    {
        // return a single entry or null
    }

    public function clear(): void
    {
        // delete all entries
    }
}
```

Your class:
- **Must** implement `GDI\ApiLogger\Contracts\ApiLoggerInterface`
- **May** extend `GDI\ApiLogger\Drivers\AbstractLogger` to inherit `buildLogData()` and filtering helpers

### Step 2 — Register your driver

In `config/apilogger.php`:

```php
'driver' => \App\ApiLogger\RedisLogger::class,
```

---

## File Structure

```
packages/apilogger/
├── composer.json
├── config/
│   └── apilogger.php
├── database/
│   └── migrations/
│       ├── 2026_01_01_000000_create_api_loggers_table.php
│       ├── 2026_01_02_000000_create_api_logger_responses_table.php
│       ├── 2026_11_23_000000_create_api_logger_rules_table.php
│       └── 2026_12_04_000000_add_exchange_fields_to_api_loggers_table.php
├── resources/
│   └── views/
│       ├── backpack/          # same pages for the Backpack admin panel (ui = backpack)
│       ├── layouts/
│       │   └── app.blade.php
│       ├── rules/
│       ├── index.blade.php
│       ├── response.blade.php
│       └── show.blade.php
├── routes/
│   └── web.php
└── src/
    ├── Console/
    │   ├── ClearLogsCommand.php
    │   ├── ImportRulesCommand.php
    │   ├── PruneLogsCommand.php
    │   └── VerifyAuditCommand.php
    ├── Contracts/
    │   └── ApiLoggerInterface.php
    ├── Drivers/
    │   ├── AbstractLogger.php
    │   ├── DatabaseLogger.php
    │   └── FileLogger.php
    ├── Exceptions/
    │   └── InvalidApiLogDriverException.php
    ├── Http/
    │   ├── Controllers/
    │   │   └── ApiLoggerController.php
    │   └── Middleware/
    │       └── ApiLoggerMiddleware.php
    ├── Jobs/
    │   └── WriteApiLog.php
    ├── Models/
    │   ├── ApiLogger.php
    │   └── ApiLoggerResponse.php
    ├── Audit/
    │   └── HashChain.php      # audit trail hashes
    ├── Outbound/
    │   └── HttpClientListener.php
    ├── Providers/
    │   └── ApiLoggerServiceProvider.php
    └── Support/
        ├── Dashboard.php      # picks standalone or Backpack views
        ├── Exchange.php       # X-Road / correlation headers
        ├── ExchangeContext.php
        └── LogWriter.php
```

---

## License

MIT
