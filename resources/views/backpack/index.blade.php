@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $title       = 'API logs';
    $heading     = 'API logs';
    $subheading  = number_format($logs->total()) . ' entries';
    $breadcrumbs = Dashboard::breadcrumbs();
@endphp

@section('apilogger_actions')
    <form method="POST" action="{{ route('apilogger.clear') }}" class="m-0" onsubmit="return confirm('Clear ALL logs permanently?')">
        @csrf
        <button type="submit" class="btn btn-outline-danger"><i class="la la-trash me-1"></i> Clear logs</button>
    </form>
@endsection

@section('apilogger_content')

{{-- Filters --}}
<form method="GET" action="{{ route('apilogger.index') }}" class="card mb-3">
    <div class="card-body">
        <div class="row g-3 align-items-end">
            <div class="col-6 col-md-2">
                <label class="form-label" for="apilogger-method">Method</label>
                <select name="method" id="apilogger-method" class="form-select">
                    <option value="">All methods</option>
                    @foreach(['GET', 'POST', 'PUT', 'PATCH', 'DELETE'] as $m)
                        <option value="{{ $m }}" @selected(($filters['method'] ?? '') === $m)>{{ $m }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-6 col-md-2">
                <label class="form-label" for="apilogger-status">Status code</label>
                <select name="status_code" id="apilogger-status" class="form-select">
                    <option value="">All statuses</option>
                    @foreach([200, 201, 204, 400, 401, 403, 404, 422, 500, 503] as $s)
                        <option value="{{ $s }}" @selected(($filters['status_code'] ?? '') == $s)>{{ $s }}</option>
                    @endforeach
                </select>
            </div>
            <div class="col-12 col-md">
                <label class="form-label" for="apilogger-url">URL contains</label>
                <input type="text" name="url" id="apilogger-url" class="form-control" value="{{ $filters['url'] ?? '' }}" placeholder="/api/...">
            </div>
            <div class="col-12 col-md-auto d-flex gap-2">
                <button type="submit" class="btn btn-primary"><i class="la la-filter me-1"></i> Filter</button>
                <a href="{{ route('apilogger.index') }}" class="btn btn-outline-secondary">Reset</a>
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
                        <th>Method</th>
                        <th>Status</th>
                        <th>URL</th>
                        <th>Duration</th>
                        <th>Controller</th>
                        <th>Models</th>
                        <th>User</th>
                        <th>Time</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($logs as $log)
                        @php
                            $entry = is_array($log) ? $log : $log->toArray();
                            $id    = $entry['log_id'] ?? $entry['id'] ?? null;
                        @endphp
                        <tr>
                            <td><span class="{{ Dashboard::methodBadge($entry['method'] ?? null) }} apilogger-method">{{ $entry['method'] ?? '?' }}</span></td>
                            <td><span class="{{ Dashboard::statusBadge($entry['status_code'] ?? null) }}">{{ $entry['status_code'] ?? '—' }}</span></td>
                            <td class="apilogger-url" title="{{ $entry['url'] ?? '' }}">{{ $entry['url'] ?? '' }}</td>
                            <td class="text-nowrap {{ Dashboard::durationClass($entry['duration'] ?? null) }}">{{ isset($entry['duration']) ? $entry['duration'] . ' ms' : '—' }}</td>
                            <td class="text-secondary small">{{ $entry['controller'] ?? '—' }}{{ isset($entry['action']) ? '@' . $entry['action'] : '' }}</td>
                            <td class="text-secondary small">{{ $entry['models'] ?? '—' }}</td>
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
