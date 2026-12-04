@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $title       = 'API logs';
    $heading     = 'API logs';
    $subheading  = number_format($logs->total()) . ' entries';
    $breadcrumbs = Dashboard::breadcrumbs();
    $advanced    = collect(['direction', 'client', 'service', 'q', 'from', 'to'])->contains(fn ($k) => !empty($filters[$k]));
@endphp

@section('apilogger_actions')
    <div class="btn-group">
        <a href="{{ route('apilogger.export') . Dashboard::query($filters, ['format' => 'csv']) }}" class="btn btn-outline-secondary"><i class="la la-file-csv me-1"></i> Export CSV</a>
        <a href="{{ route('apilogger.export') . Dashboard::query($filters, ['format' => 'json']) }}" class="btn btn-outline-secondary" title="JSON lines, one entry per line">JSON</a>
    </div>
    @unless(config('apilogger.audit.enabled'))
        <form method="POST" action="{{ route('apilogger.clear') }}" class="m-0" onsubmit="return confirm('Clear ALL logs permanently?')">
            @csrf
            <button type="submit" class="btn btn-outline-danger"><i class="la la-trash me-1"></i> Clear logs</button>
        </form>
    @endunless
@endsection

@section('apilogger_content')

{{-- Filters --}}
<form method="GET" action="{{ route('apilogger.index') }}" class="card mb-3">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-12 col-md-3">
                <label class="form-label" for="apilogger-q">Transaction / correlation ID</label>
                <input type="text" name="q" id="apilogger-q" class="form-control font-monospace" value="{{ $filters['q'] ?? '' }}" placeholder="log, correlation or X-Road message id">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="apilogger-direction">Direction</label>
                <select name="direction" id="apilogger-direction" class="form-select">
                    <option value="">Both</option>
                    <option value="inbound" @selected(($filters['direction'] ?? '') === 'inbound')>Inbound (received)</option>
                    <option value="outbound" @selected(($filters['direction'] ?? '') === 'outbound')>Outbound (sent)</option>
                </select>
            </div>
            <div class="col-6 col-md-1">
                <label class="form-label" for="apilogger-method">Method</label>
                <select name="method" id="apilogger-method" class="form-select">
                    <option value="">All</option>
                    @foreach(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m)
                        <option value="{{ $m }}" @selected(($filters['method'] ?? '') === $m)>{{ $m }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-1">
                <label class="form-label" for="apilogger-status">Status</label>
                <select name="status_code" id="apilogger-status" class="form-select">
                    <option value="">All</option>
                    @foreach([200, 201, 204, 400, 401, 403, 404, 422, 429, 500, 502, 503, 504] as $s)
                        <option value="{{ $s }}" @selected(($filters['status_code'] ?? '') == $s)>{{ $s }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md">
                <label class="form-label" for="apilogger-url">URL contains</label>
                <input type="text" name="url" id="apilogger-url" class="form-control" value="{{ $filters['url'] ?? '' }}" placeholder="/api/...">
            </div>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary"><i class="la la-filter me-1"></i> Filter</button>
                <a href="{{ route('apilogger.index') }}" class="btn btn-outline-secondary">Reset</a>
                <button type="button" class="btn btn-link" data-bs-toggle="collapse" data-bs-target="#apilogger-more" aria-expanded="{{ $advanced ? 'true' : 'false' }}">More</button>
            </div>
        </div>
        <div class="row g-3 mt-0 collapse {{ $advanced ? 'show' : '' }}" id="apilogger-more">
            <div class="col-12 col-md-4">
                <label class="form-label" for="apilogger-client">Consumer (client) starts with</label>
                <input type="text" name="client" id="apilogger-client" class="form-control font-monospace" value="{{ $filters['client'] ?? '' }}" placeholder="CAMBODIA/GOV/CAMDX-000007">
            </div>
            <div class="col-12 col-md-4">
                <label class="form-label" for="apilogger-service">Service contains</label>
                <input type="text" name="service" id="apilogger-service" class="form-control font-monospace" value="{{ $filters['service'] ?? '' }}" placeholder="TRANSACTION-PORTAL/statistics">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="apilogger-from">From</label>
                <input type="date" name="from" id="apilogger-from" class="form-control" value="{{ $filters['from'] ?? '' }}">
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="apilogger-to">To</label>
                <input type="date" name="to" id="apilogger-to" class="form-control" value="{{ $filters['to'] ?? '' }}">
            </div>
        </div>
    </div>
</form>

{{-- Table --}}
<div class="card">
    @if($logs->isEmpty())
        <div class="card-body text-center text-secondary py-5">
            <i class="la la-inbox" style="font-size:48px;"></i>
            <p class="mt-2 mb-0">No log entries found.</p>
        </div>
    @else
        <div class="table-responsive">
            <table class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th></th>
                        <th>Method</th>
                        <th>Status</th>
                        <th>URL</th>
                        <th>Consumer → service</th>
                        <th>Duration</th>
                        <th>User</th>
                        <th>Time</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($logs as $log)
                        @php
                            $entry    = is_array($log) ? $log : ['logged_at' => $log->getRawOriginal('logged_at')] + $log->toArray();
                            $id       = $entry['log_id'] ?? $entry['id'] ?? null;
                            $outbound = ($entry['direction'] ?? 'inbound') === 'outbound';
                            $client   = $entry['client'] ?? null;
                            $service  = $entry['service'] ?? null;
                        @endphp
                        <tr>
                            <td title="{{ $outbound ? 'Outbound: sent by this app' : 'Inbound: received by this app' }}">
                                <i class="la {{ $outbound ? 'la-arrow-up text-warning' : 'la-arrow-down text-info' }}"></i>
                            </td>
                            <td><span class="{{ Dashboard::methodBadge($entry['method'] ?? null) }} apilogger-method">{{ $entry['method'] ?? '?' }}</span></td>
                            <td><span class="{{ Dashboard::statusBadge($entry['status_code'] ?? null) }}">{{ $entry['status_code'] ?? '—' }}</span></td>
                            <td class="apilogger-url" title="{{ $entry['url'] ?? '' }}">{{ $entry['url'] ?? '' }}</td>
                            <td class="small text-nowrap">
                                @if($client || $service)
                                    <span class="font-monospace" title="{{ $client }}">{{ Dashboard::shortId($client) ?? '—' }}</span>
                                    <span class="text-secondary">→</span>
                                    <span class="font-monospace" title="{{ $service }}">{{ Dashboard::shortId($service) ?? '—' }}</span>
                                @else
                                    <span class="text-secondary">{{ $entry['controller'] ?? '—' }}{{ isset($entry['action']) ? '@' . $entry['action'] : '' }}</span>
                                @endif
                            </td>
                            <td class="text-nowrap {{ Dashboard::durationClass($entry['duration'] ?? null) }}">{{ isset($entry['duration']) ? $entry['duration'] . ' ms' : '—' }}</td>
                            <td class="text-secondary">{{ $entry['user_id'] ?? '—' }}</td>
                            <td class="text-secondary small text-nowrap">{{ $entry['logged_at'] ?? '' }}</td>
                            <td class="text-end text-nowrap">
                                @if($id)
                                    <a href="{{ route('apilogger.show', $id) }}" class="btn btn-sm btn-link"><i class="la la-eye"></i> View</a>
                                    <a href="{{ route('apilogger.response', $id) }}" class="btn btn-sm btn-link"><i class="la la-reply"></i> Response</a>
                                @endif
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>

        @if($logs->hasPages())
            <div class="card-footer d-flex justify-content-end">
                {{ $logs->appends($filters)->links('pagination::bootstrap-5') }}
            </div>
        @endif
    @endif
</div>

@endsection
