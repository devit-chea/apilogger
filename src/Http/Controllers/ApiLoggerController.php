<?php

namespace GDI\ApiLogger\Http\Controllers;

use GDI\ApiLogger\Audit\HashChain;
use GDI\ApiLogger\Contracts\ApiLoggerInterface;
use GDI\ApiLogger\Drivers\AbstractLogger;
use GDI\ApiLogger\Drivers\DatabaseLogger;
use GDI\ApiLogger\Support\Dashboard;
use Illuminate\Http\Request;
use Illuminate\Routing\Controller;
use Symfony\Component\HttpFoundation\StreamedResponse;

class ApiLoggerController extends Controller
{
    /** Query parameters the list, export and stats pages filter on. */
    public const FILTERS = ['method', 'status_code', 'url', 'direction', 'client', 'service', 'q', 'from', 'to'];

    public const PERIODS = ['24h' => '24 hours', '7d' => '7 days', '30d' => '30 days', '90d' => '90 days'];

    public function __construct(protected ApiLoggerInterface $logger) {}

    /**
     * Display the log dashboard with filtering and pagination.
     */
    public function index(Request $request)
    {
        $perPage = (int) config('apilogger.per_page', 20);

        $filters = $this->filters($request);

        $logs = $this->logger->all($perPage, $filters);

        return Dashboard::view('index', compact('logs', 'filters'));
    }

    /**
     * Show a single log entry's detail, the calls that share its correlation id, and its audit status.
     */
    public function show(string $id)
    {
        $log = $this->logger->find($id);

        if (!$log) {
            abort(404, 'Log entry not found.');
        }

        $related = [];
        if (!empty($log['correlation_id']) && $this->logger instanceof AbstractLogger) {
            $self    = $log['log_id'] ?? $log['id'] ?? null;
            $related = array_values(array_filter(
                $this->logger->byCorrelation($log['correlation_id']),
                fn ($entry) => ($entry['log_id'] ?? $entry['id'] ?? null) !== $self
            ));
        }

        $audit = null;
        if ($this->logger instanceof DatabaseLogger && (HashChain::enabled() || !empty($log['entry_hash']))) {
            $audit = $this->logger->verifyEntry($log['log_id'] ?? $id);
        }

        return Dashboard::view('show', compact('log', 'related', 'audit'));
    }

    /**
     * Show only the response body for a log entry.
     */
    public function response(string $id)
    {
        $log = $this->logger->find($id);

        if (!$log) {
            abort(404, 'Log entry not found.');
        }

        return Dashboard::view('response', compact('log'));
    }

    /**
     * Download the entries matching the list filters (metadata only, no bodies) as CSV or JSON lines.
     */
    public function export(Request $request): StreamedResponse
    {
        $filters = $this->filters($request);
        $format  = $request->query('format') === 'json' ? 'json' : 'csv';
        $rows    = $this->logger instanceof AbstractLogger ? $this->logger->export($filters) : [];
        $name    = 'api-logs-' . now()->format('Ymd-His') . '.' . ($format === 'json' ? 'jsonl' : 'csv');

        return response()->streamDownload(function () use ($rows, $format) {
            $out    = fopen('php://output', 'w');
            $header = null;
            foreach ($rows as $row) {
                if ($format === 'json') {
                    fwrite($out, json_encode($row, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . "\n");
                    continue;
                }
                if ($header === null) {
                    $header = array_keys($row);
                    fwrite($out, "\xEF\xBB\xBF"); // UTF-8 BOM, so spreadsheet apps read Khmer text correctly
                    fputcsv($out, $header);
                }
                fputcsv($out, array_map(fn ($key) => $this->csvValue($row[$key] ?? null), $header));
            }
            fclose($out);
        }, $name, [
            'Content-Type' => $format === 'json' ? 'application/x-ndjson' : 'text/csv; charset=UTF-8',
        ]);
    }

    /**
     * Calls, error rate and latency per service or consumer over a period.
     */
    public function stats(Request $request)
    {
        $period    = array_key_exists($request->query('period'), self::PERIODS) ? $request->query('period') : '7d';
        $groupBy   = $request->query('group') === 'client' ? 'client' : 'service';
        $direction = in_array($request->query('direction'), ['inbound', 'outbound'], true) ? $request->query('direction') : null;

        $since = match ($period) {
            '24h'   => now()->subDay(),
            '30d'   => now()->subDays(30),
            '90d'   => now()->subDays(90),
            default => now()->subDays(7),
        };

        $stats = $this->logger instanceof AbstractLogger
            ? $this->logger->stats($since, $groupBy, $direction)
            : ['totals' => AbstractLogger::emptyStats(), 'groups' => []];

        return Dashboard::view('stats', compact('stats', 'period', 'groupBy', 'direction', 'since'));
    }

    /**
     * Clear all logs (POST for CSRF safety).
     */
    public function clear(Request $request)
    {
        if (HashChain::enabled()) {
            return redirect()
                ->route('apilogger.index')
                ->with('error', 'The audit trail is on (APILOGGER_AUDIT), so logs cannot be cleared from the dashboard. Use the retention policy (apilogger:prune) instead.');
        }

        $this->logger->clear();

        return redirect()
            ->route('apilogger.index')
            ->with('success', 'All API logs have been cleared.');
    }

    protected function filters(Request $request): array
    {
        return array_filter(
            array_map(fn ($v) => is_string($v) ? trim($v) : $v, $request->only(self::FILTERS)),
            fn ($v) => $v !== null && $v !== '' && !is_array($v)
        );
    }

    protected function csvValue(mixed $value): string
    {
        $value = is_scalar($value) || $value === null ? (string) $value : json_encode($value);

        // Spreadsheet formula injection: a cell starting with = + - @ would be run as a formula.
        return preg_match('/^[=+\-@\t\r]/', $value) ? "'" . $value : $value;
    }
}
