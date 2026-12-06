# Upgrading gdi/apilogger

How to move an app from one version of `gdi/apilogger` to a newer one. Find the version you have, then follow every section from there up to the version you want, in order: an upgrade from 2.2 to 2.5 needs the 2.3, 2.4 and 2.5 sections.

Every 2.x version supports PHP 8.1+ and Laravel 10, 11 and 12, and keeps working with the config, views and code you wrote for an older 2.x version. Where behaviour changes, the section says so.

- [Which version do I have?](#which-version-do-i-have)
- [Steps for every upgrade](#steps-for-every-upgrade)
- [2.4 → 2.5](#24--25-statistics-summary)
- [2.3 → 2.4](#23--24-request-path-cost)
- [2.2 → 2.3](#22--23-data-exchange-audit-retention-export-statistics)
- [2.1 → 2.2](#21--22-backpack-look)
- [2.0 → 2.1](#20--21-storage-rules)
- [1.x → 2.0](#1x--20)
- [Going back to an older version](#going-back-to-an-older-version)

## Which version do I have?

```bash
composer show gdi/apilogger | grep versions
```

| Version | Released | What it added | Needs `migrate` |
|---|---|---|---|
| 2.5.2 | 2026-12-06 | Fix: detail page of tables upgraded from 1.x | no |
| 2.5.1 | 2026-12-06 | Fixes for upgrading to 2.5 | no |
| 2.5.0 | 2026-12-06 | Hourly statistics summary, fast Statistics page | yes (`api_logger_stats`) |
| 2.4.2 | 2026-12-05 | Consistent Statistics page | no |
| 2.4.1 | 2026-12-05 | Fix: row order when saving after the response | no |
| 2.4.0 | 2026-12-05 | Save logs after the response, optional query log, indexes | yes (indexes) |
| 2.3.0 | 2026-12-04 | X-Road / CamDX metadata, outbound calls, audit trail, retention, export, statistics | yes (columns, `api_logger_chain`) |
| 2.2.0 | 2026-12-02 | Dashboard inside Laravel Backpack | no |
| 2.1.0 | 2026-12-02 | Storage rules (which payload/response keys are kept), response page | yes (`api_logger_rules`) |
| 2.0.0 | 2026-04-28 | Bodies in their own table, queue, truncation, route filters | yes |

Skip 2.4.0 and 2.5.0: go straight to 2.4.1+ and 2.5.1+, which fix problems found in those releases. Coming from 1.x, use 2.5.2 or later.

## Steps for every upgrade

1. **Choose the version.** `"gdi/apilogger": "^2.0"` lets `composer update` install the newest 2.x, including versions that need a migration. To stay on one minor version until you are ready, pin it: `"~2.4.0"`.

   ```bash
   composer require gdi/apilogger:^2.5
   ```

2. **Run the migrations** (database driver). The package loads its own migrations, so `migrate` finds them:

   ```bash
   php artisan migrate
   ```

   Every migration of the package checks what exists before changing it, so running it twice, or on a database that already has some of the changes, is safe. With the file driver (`APILOGGER_DRIVER=file`) there is nothing to migrate.

3. **Compare your published config.** If you ran `vendor:publish --tag=apilogger-config`, your `config/apilogger.php` keeps working: the package fills in every top-level key you don't have. Copy a new block into your file only when you want to change its default. `vendor:publish` does not overwrite an existing file; to see what is new, publish to compare:

   ```bash
   php artisan vendor:publish --tag=apilogger-config --force   # after backing up your own file
   ```

4. **Check your published views.** If you published `apilogger-views` (`resources/views/vendor/apilogger`), Laravel uses your copies instead of the package's, so new features of the dashboard do not appear in pages you copied. Pages you did not copy come from the package. Either delete your copies, or publish them again and re-apply your changes:

   ```bash
   php artisan vendor:publish --tag=apilogger-views --force
   ```

5. **Clear caches and restart workers**, so the new code is used everywhere:

   ```bash
   php artisan config:clear && php artisan view:clear
   php artisan queue:restart        # when APILOGGER_QUEUE_ENABLED=true
   php artisan octane:reload        # when you run Octane
   ```

6. **Keep the scheduler running** (from 2.3 on, `apilogger:prune` and from 2.5 `apilogger:rollup` are scheduled). On the server:

   ```cron
   * * * * * cd /path-to-your-app && php artisan schedule:run >> /dev/null 2>&1
   ```

7. **Check**: open `/apilogger`, call one of your logged routes, and see it in the list. From 2.3 on, open `/apilogger/stats` too.

---

## 2.4 → 2.5 (statistics summary)

The Statistics page read every log entry of the period on every visit (15 s for 7 days on 2 million entries). From 2.5 it reads an hourly summary instead (about 30 ms). Use **2.5.1** or later.

**Steps**

```bash
composer require gdi/apilogger:^2.5
php artisan migrate                 # creates api_logger_stats
php artisan apilogger:rollup        # once: summarises the entries you already have
```

The first `apilogger:rollup` reads the whole log once (about 40 s for 2 million entries); run it when the database is quiet. After that the scheduler runs it every hour at :05, and each run only does the new hours (milliseconds).

**What changes**

- **New table** `api_logger_stats`: one row per hour, direction, and service or consumer. It is small next to `api_loggers` and is kept for `stats.keep_days` (400 days), also after `apilogger:prune` has deleted the entries themselves. Clearing the logs from the dashboard clears it too.
- **New command** `apilogger:rollup [--rebuild]`, scheduled hourly for the database driver. `--rebuild` computes every hour that still has entries again (hours already pruned keep their summary).
- **The 95th percentile is now an estimate**, from 17 duration ranges between 5 ms and 30 s. With many calls it is within a few milliseconds of the exact value. With very few calls it can show the top of a range (2 calls of 0.1 ms and 37 ms can show 5 ms). Calls, errors, error rate, average and maximum stay exact. The page footer says so.
- **New config block** `stats` (optional, defaults shown):

  ```php
  'stats' => [
      'rollup'    => env('APILOGGER_STATS_ROLLUP', true),    // read full hours from the summary
      'schedule'  => env('APILOGGER_STATS_SCHEDULE', true),  // run apilogger:rollup hourly
      'minute'    => 5,
      'keep_days' => env('APILOGGER_STATS_KEEP_DAYS', 400),  // null: keep forever
  ],
  ```

**If you don't run `migrate` or the scheduler yet**: nothing breaks. The Statistics page reads the log itself, as in 2.4 (in one query instead of up to 34), and the scheduled `apilogger:rollup` prints "Skipped" instead of failing. Hours not summarised yet are always read from the log, so the page never misses an entry.

**Custom drivers**: a driver that extends `DatabaseLogger` keeps working. `percentile()` is still there but deprecated; `stats()` no longer calls it.

## 2.3 → 2.4 (request-path cost)

Logging costs the caller less: entries are saved after the response has been sent, and the query log becomes optional. Use **2.4.1** or later (2.4.0 saved a request before its outbound calls, which changed the row order).

**Steps**

```bash
composer require gdi/apilogger:^2.4.1
php artisan migrate                 # replaces three indexes on api_loggers
```

The migration adds the indexes `(direction, logged_at)`, `(client, logged_at)` and `(service, logged_at)` and drops the single-column `direction`, `client` and `service` indexes they replace. On a large table building an index takes a while (MySQL 8 keeps the table writable meanwhile); run it when traffic is low.

**What changes**

- **Entries are saved after the response** (`after_response`, default `true`). The middleware collects the request and its outbound calls and its `terminate()` saves them once the response has been sent; under PHP-FPM the caller no longer waits for the database writes.
  - Laravel's own HTTP tests (`$this->get()`, `$this->postJson()`) call `terminate()`, so assertions on the log keep working.
  - A test that calls the middleware's `handle()` directly and expects a row right after: set `APILOGGER_AFTER_RESPONSE=false` in `phpunit.xml`, or call `terminate()` as the kernel does.
  - To keep the old behaviour everywhere: `APILOGGER_AFTER_RESPONSE=false`.
- **The query log is optional** (`detect_models`, default `true`, as before). The `models` column is guessed from the queries of the request; `APILOGGER_DETECT_MODELS=false` turns that off and saves the memory of the query log. The middleware now switches off a query log it turned on itself, after the entry is built. If your app relied on `DB::getQueryLog()` still being filled after a logged request, enable the query log yourself: the package then leaves it alone.
- **New config keys** (optional): `after_response` (`APILOGGER_AFTER_RESPONSE`) and `detect_models` (`APILOGGER_DETECT_MODELS`).

## 2.2 → 2.3 (data exchange, audit, retention, export, statistics)

**Steps**

```bash
composer require gdi/apilogger:^2.3
php artisan migrate                 # new columns on api_loggers, creates api_logger_chain
```

The migration adds nullable columns (direction, correlation and message ids, consumer, service, hashes) and their indexes to `api_loggers`. Existing rows get `direction = inbound`. On a large table run it when traffic is low. Until it has run, logging continues without the new fields.

**What changes**

- **A response header**: every logged response gets `X-Correlation-Id` (the caller's id if it sent one, otherwise a new UUID). To turn it off: `APILOGGER_CORRELATION_HEADER=null`, or `'exchange' => ['response_header' => null]`.
- **X-Road / CamDX headers are read** (`exchange.enabled`, default `true`): consumer, service, message id and so on are stored from the `X-Road-*` headers. Map other header names in `exchange.headers`.
- **Opt-in features**, off by default: outbound `Http::` call logging (`APILOGGER_OUTBOUND=true`), the tamper-evident audit trail (`APILOGGER_AUDIT=true`; while it is on, logs cannot be cleared from the dashboard), retention (`APILOGGER_RETENTION_DAYS=365`, pruned daily by the scheduler).
- **New pages and commands**: `/apilogger/stats`, CSV/JSON export on the list page, `apilogger:prune`, `apilogger:verify`.
- **New config blocks** `exchange`, `outbound`, `audit` and `retention` (optional; defaults apply).
- **Custom drivers that override `save()` to add their own columns** should override `columns()` instead, so the audit trail and the new fields keep working:

  ```php
  protected function columns(array $data): array
  {
      return parent::columns($data) + ['tenant_id' => $data['tenant_id'] ?? null];
  }
  ```

- **Published views**: the list and detail pages gained filters and exchange fields. Publish them again (step 4 above) to see them.

## 2.1 → 2.2 (Backpack look)

```bash
composer require gdi/apilogger:^2.2
```

Nothing to migrate and nothing changes until you choose it: `APILOGGER_UI=backpack` shows the dashboard inside your Laravel Backpack admin panel; the default `standalone` keeps the package's own pages. Set the dashboard middleware to your admin guard, for example `'route' => ['middleware' => ['web', 'admin']]`. See "Laravel Backpack" in the README.

## 2.0 → 2.1 (storage rules)

```bash
composer require gdi/apilogger:^2.1
php artisan migrate                 # creates api_logger_rules
```

**What changes**

- **Nothing is stored differently until you configure it.** The new keys `payload_keys`, `payload_rules`, `response_keys` and `response_rules` are empty by default, which keeps the whole payload and response as before.
- **Rules in the dashboard** (optional): `APILOGGER_DB_RULES=true` reads rules from the `api_logger_rules` table and adds a Storage rules page. `php artisan apilogger:import-rules` copies the rules of your config file into the table.
- **New pages**: the response-only page and the rules pages, under the dashboard prefix.

## 1.x → 2.0

The `v1.0.0` branch was never tagged; apps that used it installed `dev-v1.0.0`.

**Steps**

1. Require the tagged version: `composer require gdi/apilogger:^2.5.2` (remove `dev-v1.0.0` from `composer.json`). Use 2.5.2 or later: earlier 2.x versions crash on the log detail page of a table that still has the 1.x body columns.
2. **Rename the middleware alias** in your routes: `apiloggers` → `apilogger`. The class is now `GDI\ApiLogger\Http\Middleware\ApiLoggerMiddleware` (was `ApiLoggersMiddleware`).
3. Run `php artisan migrate`. The 1.x and 2.x migrations that create `api_loggers` have the same name, so yours counts as done and your table is kept. The others run: `api_logger_responses` (where 2.x keeps the bodies), then the 2.1 to 2.5 changes.

   The 1.x migration fails on MySQL (`after()` inside `create`), so on some servers it never ran. Then `migrate` simply creates `api_loggers` with the 2.x layout. If you created the table by hand instead, `migrate` stops with "table already exists": record the migration as done, then run `migrate` again:

   ```sql
   INSERT INTO migrations (migration, batch) VALUES ('2026_01_01_000000_create_api_loggers_table', 1);
   ```
4. **Old bodies** (payload, response, headers) stay in their 1.x columns on `api_loggers`. 2.x writes new bodies to `api_logger_responses` and, from 2.5.2, shows the old ones from the 1.x columns, so nothing is lost. To move them to `api_logger_responses` as well, for example before dropping those columns, copy them once:

   ```sql
   INSERT INTO api_logger_responses (api_logger_id, payload, payload_raw, response, response_headers, headers)
   SELECT l.id, l.payload, l.payload_raw, l.response, l.response_headers, l.headers
   FROM api_loggers l
   WHERE NOT EXISTS (SELECT 1 FROM api_logger_responses r WHERE r.api_logger_id = l.id);
   ```

   Leave out any column your `api_loggers` table doesn't have. Running it twice copies nothing twice. Drop the old columns only after the copy, and only if you no longer want them: 2.x does not need them.
5. **New config keys** (optional): `queue`, `max_url_length`, `max_payload_length`, `log_request_headers`, `log_response_headers`, `exclude_response_keys`, `exclude_response_patterns`, `exclude_payload_keys`, `exclude_routes`, `include_routes`.

---

## Going back to an older version

`composer require gdi/apilogger:<version>` installs an older version. The tables and columns that newer versions added can stay: older code ignores them.

- **Back to 2.4 from 2.5**: `api_logger_stats` is simply no longer used. Remove `apilogger:rollup` from any schedule you added yourself (the package's own schedule goes with it).
- **Leave the migrations in place** when you go back: that is the safe choice. `migrate:rollback --step=N` undoes the *last* migrations of your app, which may include your own migrations that ran after the package's. Run `php artisan migrate:status` first if you do want to roll back, and only roll back as far as the package's migrations. Rolling back the 2.3 migration deletes the exchange columns and their data.
- **Not reversible**: entries deleted by `apilogger:prune`, and the hourly summary after `stats.keep_days`.

If something in these steps does not match what you see, open an issue at https://github.com/devit-chea/apilogger/issues with your old and new version.
