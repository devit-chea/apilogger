# CLAUDE.md

This file provides guidance to Claude Code (claude.ai/code) when working with code in this repository.

## What this is

`gdi/apilogger` is a Laravel package (not an application) that logs API requests/responses and serves a Blade dashboard to browse them. Namespace `GDI\ApiLogger\` → `src/`. Supports PHP ^8.1 and Laravel 10/11/12 (`illuminate/*` only; there is no `laravel/framework` dependency).

There is no PHPUnit suite, linter, or build step, and this repo's `vendor/` doesn't include the Laravel framework. Checks run inside a host app's container instead (core-api-v3's `core_api` by default). They test the working tree, uncommitted changes included, and don't touch the host's database or files:

```bash
.claude/skills/test/scripts/run.sh          # all checks
.claude/skills/test/scripts/run.sh rules    # check files whose name contains "rules"
```

Releases: `.claude/skills/release/scripts/release.sh <patch|minor|major|X.Y.Z>` does a dry run (checks, tests, plan). Add `--push` to bump `composer.json` `"version"`, commit, tag and push. `.github/workflows/release.yml` then creates the GitHub Release and updates Packagist. Host apps install the package from Packagist. Release 2.x versions from the `2.x` branch. The old `v1.0.0` branch shares its name with a tag, so push with full refs (`refs/heads/…`, `refs/tags/…`). See `.claude/skills/release/SKILL.md`.

See `.claude/skills/test/SKILL.md` for how it works and how to add a check under `.claude/skills/test/scripts/checks/`. The dashboard lives at `/apilogger`.

## Architecture

**Request flow:** `ApiLoggerMiddleware` (alias `apilogger`) turns on `DB::enableQueryLog()` when `detect_models` is on (and switches a log it turned on off again afterwards), picks the log id and correlation id before the request runs (request attributes `apilogger.log_id` / `apilogger.correlation_id`, and the scoped `Support\ExchangeContext`), runs the request, adds the `X-Correlation-Id` response header, then calls `$logger->buildLogData()`. With `after_response` (default) the entry goes into the scoped `Support\PendingLogs`, together with the outbound calls made during the request, and the middleware's `terminate()` saves them after the response has been sent; the kernel finds that `terminate()` through the request's route, so it only runs for a real routed request. `Support\LogWriter` then calls `save()` directly, or dispatches `Jobs\WriteApiLog` when `apilogger.queue.enabled` is set. Any logging exception is caught and sent to `logger()->error()`. Logging must never break the host request.

**Data exchange (X-Road / CamDX):** `Support\Exchange` reads the consumer (`client`), `service`, `message_id` etc. from the headers in `apilogger.exchange.headers` and the correlation id from `exchange.correlation_headers`. `AbstractLogger::exchangeData()` is the override point. When `outbound.enabled` is on, `Outbound\HttpClientListener` (Laravel HTTP client events) builds entries with `AbstractLogger::buildOutboundLogData()` (`direction` = `outbound`, `parent_log_id` = the request being handled); outbound storage rules match `<host>/<path>`.

**Audit, retention, export, stats:** `Audit\HashChain` (`audit.enabled`, database driver): `DatabaseLogger::save()` locks the single `api_logger_chain` row and chains `entry_hash`; `apilogger:verify` / `verifyEntry()` recompute it, so any field added to `HashChain::FIELDS` changes every hash (old entries stop verifying). Statistics (db driver) add up `Support\StatsAggregate` counters (calls, errors, duration count/sum/max, 17 duration ranges for an estimated p95): full hours come from the hourly summary `api_logger_stats`, which `apilogger:rollup` (`DatabaseLogger::rollup()`, scheduled hourly) fills; the rest of the period is aggregated from `api_loggers` in one query, so the page gives the same figures with or without the summary. The summary survives `prune`; `clear()` empties it. `byCorrelation`, `export`, `prune` and `stats` are not on the interface: `AbstractLogger` has empty defaults, the db and file drivers implement them.

**Driver abstraction:** `ApiLoggerServiceProvider::register()` binds `Contracts\ApiLoggerInterface` as a singleton based on `config('apilogger.driver')`:
- `'file'` → `Drivers\FileLogger`. Stores all entries as one pretty-printed JSON array in `storage/<log_file>`. Every save reads and rewrites the whole file. The array is pruned to `max_entries`, and pagination happens in memory.
- `'db'` → `Drivers\DatabaseLogger`. Uses two tables: `api_loggers` (indexed metadata, model `ApiLogger`) and `api_logger_responses` (large blobs, model `ApiLoggerResponse`, FK cascade). `find()` merges the response row back into one flat array. Hosts add their own columns by overriding `columns(array $data)` (core-api-v3's `GatewayDatabaseLogger` does), not `save()`. Columns the table doesn't have yet are dropped (`onlyExistingColumns`, cached 10 min, flushed on `MigrationsEnded`), so updating before migrating doesn't break logging.
- Any other FQCN is instantiated directly (custom drivers). Anything unrecognized throws `InvalidApiLogDriverException`.

The interface has four methods: `save`, `all` (returns a paginator; the views expect `LengthAwarePaginator`), `find`, and `clear`. The middleware calls `buildLogData()`, which is **not** on the interface. It comes from `Drivers\AbstractLogger`, so in practice every driver must extend `AbstractLogger`.

**`AbstractLogger::buildLogData()`** holds all capture and sanitization logic. It runs route include/exclude checks (an empty array return means "skip"), masks hidden or payload fields (dot notation), truncates payload/response/URL, removes response keys and wildcard patterns, parses controller@action, and guesses model names from `FROM <table>` in the query log. The log entry's public ID is the `id` key (`uniqid('log_')`). The DB driver stores it as `log_id`, and the dashboard routes look it up by that key, not by the auto-increment PK.

**Storage rules:** `AbstractLogger::keysFor()` decides which payload/response keys are stored. It asks `Rules\RuleRepository` (singleton) for rules in match order: enabled `api_logger_rules` rows (`Models\ApiLoggerRule`, only when `apilogger.rules.database` is on, cached under `apilogger.rules` and flushed by model events), then `{type}_rules` from config, then the `{type}_keys` fallback. Rule lookup must never throw, and `extractModels()` runs before it so the rules query isn't logged as a model.

**Dashboard:** `routes/web.php` reads `route.prefix` and `route.middleware` from config and registers the named routes `apilogger.index`, `apilogger.export`, `apilogger.stats`, `apilogger.show`, `apilogger.response` and `apilogger.clear` (POST, refused while the audit trail is on). The fixed paths (`export`, `stats`, `rules/*`) must stay registered before `/{id}`, or they are taken as a log id. `ApiLoggerController` resolves the same interface binding, so the dashboard reads from whichever driver is configured. Views are namespaced `apilogger::` and are self-contained, with no external CSS or JS (`layouts/app.blade.php`). With `ui = backpack` (and Backpack installed) `Support\Dashboard::view()` renders `resources/views/backpack/*` instead, inside the host's Backpack layout; a page change usually needs both versions.

**Service provider:** it auto-loads views, migrations and routes. Under console it registers the publish tags `apilogger-config`, `apilogger-views` and `apilogger-migrations`, plus the commands `apilogger:clear`, `apilogger:import-rules`, `apilogger:prune`, `apilogger:rollup` and `apilogger:verify`. It also registers the outbound HTTP listener (only when `outbound.enabled`) schedules `apilogger:prune` daily when `retention.days` is set, and `apilogger:rollup` hourly for the database driver (`stats.rollup` / `stats.schedule`).

## Gotchas in current code

- Tables upgraded from 1.x can still have `payload`/`response`/`headers` columns on `api_loggers`; a `response` column hides the `response` relation, so read it with `getRelationValue('response')`, never `$log->response`. `UPGRADE.md` holds the per-version upgrade steps: add a section when a release needs `migrate`, config or behaviour changes.

- `composer.json` declares a facade alias `GDI\ApiLogger\Facades\ApiLogger`, but no `src/Facades` directory exists.
- Blade views must not declare global functions in `@php` (a second render in the same process, e.g. tests, Octane or queue workers, is a fatal "Cannot redeclare"); use closures.
- Route include/exclude entries are used both as substrings and as raw regex bodies (`'/' . $route . '/'`), so `/` or other regex metacharacters in a config value can cause `preg_match` warnings.
- When you add a new config key, add it to `config/apilogger.php` and to the README configuration tables. Env overrides use the `APILOGGER_` prefix.
