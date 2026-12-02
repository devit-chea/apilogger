@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $id       = $log['log_id'] ?? $log['id'] ?? '';
    $method   = strtoupper($log['method'] ?? 'GET');
    $status   = $log['status_code'] ?? null;
    $duration = $log['duration'] ?? null;

    $prettyPayload  = Dashboard::prettyJson($log['payload'] ?? null);
    $prettyResponse = Dashboard::prettyJson($log['response'] ?? null);

    $title       = 'API log ' . $id;
    $heading     = 'Log entry';
    $subheading  = $log['logged_at'] ?? null;
    $breadcrumbs = Dashboard::breadcrumbs([$id => false]);
@endphp

@section('apilogger_actions')
    <a href="{{ route('apilogger.index') }}" class="btn btn-outline-secondary"><i class="la la-arrow-left me-1"></i> Back to logs</a>
    <a href="{{ route('apilogger.response', $id) }}" class="btn btn-primary"><i class="la la-reply me-1"></i> Response only</a>
@endsection

@section('apilogger_content')

<div class="card mb-3">
    <div class="card-header d-flex flex-wrap gap-2 align-items-center">
        <span class="{{ Dashboard::methodBadge($method) }} apilogger-method">{{ $method }}</span>
        <span class="{{ Dashboard::statusBadge($status) }}">{{ $status ?? '—' }}</span>
        <span class="fw-bold text-break">{{ $log['url'] ?? '' }}</span>
    </div>
    <div class="card-body">
        <div class="row g-3">
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">Log ID</div>
                <div class="font-monospace small">{{ $id ?: '—' }}</div>
            </div>
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">IP address</div>
                <div>{{ $log['ip'] ?? '—' }}</div>
            </div>
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">Duration</div>
                <div class="{{ Dashboard::durationClass($duration) }}">{{ $duration !== null ? $duration . ' ms' : '—' }}</div>
            </div>
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">User ID</div>
                <div>{{ $log['user_id'] ?? 'Guest' }}</div>
            </div>
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">Controller</div>
                <div class="font-monospace small text-break">{{ $log['controller'] ?? '—' }}</div>
            </div>
            <div class="col-md-6">
                <div class="text-secondary small text-uppercase">Action</div>
                <div class="font-monospace small">{{ $log['action'] ?? '—' }}</div>
            </div>
            <div class="col-12">
                <div class="text-secondary small text-uppercase">Models retrieved</div>
                <div>
                    @forelse(array_filter(array_map('trim', explode(',', (string) ($log['models'] ?? '')))) as $model)
                        <span class="badge text-bg-light border font-monospace me-1">{{ $model }}</span>
                    @empty
                        <span class="text-secondary">—</span>
                    @endforelse
                </div>
            </div>
        </div>
    </div>
</div>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title mb-0">Request payload</h3>
        @if($prettyPayload)
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="apiloggerCopy(this, 'apilogger-payload')"><i class="la la-copy me-1"></i> Copy</button>
        @endif
    </div>
    @if($prettyPayload)
        <pre class="apilogger-code" id="apilogger-payload">{{ $prettyPayload }}</pre>
    @else
        <div class="card-body text-secondary">No request payload.</div>
    @endif
</div>

<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title mb-0">Response body</h3>
        @if($prettyResponse)
            <button type="button" class="btn btn-sm btn-outline-secondary" onclick="apiloggerCopy(this, 'apilogger-response')"><i class="la la-copy me-1"></i> Copy</button>
        @endif
    </div>
    @if($prettyResponse)
        <pre class="apilogger-code" id="apilogger-response">{{ $prettyResponse }}</pre>
    @elseif(config('apilogger.log_response'))
        <div class="card-body text-secondary">Empty response body.</div>
    @else
        <div class="card-body text-secondary">Response logging is disabled. Set <code>APILOGGER_LOG_RESPONSE=true</code> to enable it.</div>
    @endif
</div>

@endsection
