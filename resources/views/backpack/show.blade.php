@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $id       = $log['log_id'] ?? $log['id'] ?? '';
    $method   = strtoupper($log['method'] ?? 'GET');
    $status   = $log['status_code'] ?? null;
    $duration = $log['duration'] ?? null;

    $prettyPayload  = Dashboard::prettyJson($log['payload'] ?? null);
    $prettyResponse = Dashboard::prettyJson($log['response'] ?? null);

    $outbound    = ($log['direction'] ?? 'inbound') === 'outbound';
    $exchange    = array_filter([
        'Consumer (client)'        => $log['client'] ?? null,
        'Service'                  => $log['service'] ?? null,
        'Message ID (X-Road-Id)'   => $log['message_id'] ?? null,
        'Correlation ID'           => $log['correlation_id'] ?? null,
        'End user (X-Road-UserId)' => $log['exchange_user'] ?? null,
        'Represented party'        => $log['represented_party'] ?? null,
        'X-Road-Request-Hash'      => $log['xroad_request_hash'] ?? null,
    ]);
    $related     = $related ?? [];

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
        <span class="badge {{ $outbound ? 'text-bg-warning' : 'text-bg-info' }}"><i class="la {{ $outbound ? 'la-arrow-up' : 'la-arrow-down' }}"></i> {{ $outbound ? 'Outbound' : 'Inbound' }}</span>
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

@if($exchange)
<div class="card mb-3">
    <div class="card-header"><h3 class="card-title mb-0"><i class="la la-exchange-alt me-1"></i> Data exchange</h3></div>
    <div class="card-body">
        <div class="row g-3">
            @foreach($exchange as $label => $value)
                <div class="col-md-6">
                    <div class="text-secondary small text-uppercase">{{ $label }}</div>
                    <div class="font-monospace small text-break">
                        @if($label === 'Correlation ID')
                            <a href="{{ route('apilogger.index', ['q' => $value]) }}" title="All entries with this correlation id">{{ $value }}</a>
                        @else
                            {{ $value }}
                        @endif
                    </div>
                    @if(in_array($label, ['Consumer (client)', 'Service'], true) && ($parts = \GDI\ApiLogger\Support\Exchange::parts($value)))
                        <div class="mt-1">
                            @foreach($parts as $part => $partValue)
                                <span class="badge text-bg-light border fw-normal me-1"><span class="text-secondary">{{ $part }}</span> {{ $partValue }}</span>
                            @endforeach
                        </div>
                    @endif
                </div>
            @endforeach
        </div>
    </div>
</div>
@endif

@if($related)
<div class="card mb-3">
    <div class="card-header">
        <h3 class="card-title mb-0"><i class="la la-project-diagram me-1"></i> Same transaction <span class="text-secondary fw-normal">({{ count($related) }} other {{ count($related) === 1 ? 'entry' : 'entries' }} with this correlation id)</span></h3>
    </div>
    <div class="table-responsive">
        <table class="table table-hover table-vcenter card-table mb-0">
            <tbody>
                @foreach($related as $entry)
                    @php
                        $entryId  = $entry['log_id'] ?? $entry['id'] ?? null;
                        $entryOut = ($entry['direction'] ?? 'inbound') === 'outbound';
                    @endphp
                    <tr>
                        <td style="width:1%;"><i class="la {{ $entryOut ? 'la-arrow-up text-warning' : 'la-arrow-down text-info' }}"></i></td>
                        <td style="width:1%;"><span class="{{ Dashboard::methodBadge($entry['method'] ?? null) }} apilogger-method">{{ $entry['method'] ?? '?' }}</span></td>
                        <td style="width:1%;"><span class="{{ Dashboard::statusBadge($entry['status_code'] ?? null) }}">{{ $entry['status_code'] ?? '—' }}</span></td>
                        <td class="apilogger-url" title="{{ $entry['url'] ?? '' }}">
                            {{ $entry['url'] ?? '' }}
                            @if(($entry['parent_log_id'] ?? null) === $id)
                                <span class="badge text-bg-light border ms-1">called by this request</span>
                            @elseif($entryId === ($log['parent_log_id'] ?? null))
                                <span class="badge text-bg-light border ms-1">made this call</span>
                            @endif
                        </td>
                        <td class="text-nowrap {{ Dashboard::durationClass($entry['duration'] ?? null) }}">{{ isset($entry['duration']) ? $entry['duration'] . ' ms' : '—' }}</td>
                        <td class="text-secondary small text-nowrap">{{ $entry['logged_at'] ?? '' }}</td>
                        <td class="text-end">@if($entryId)<a href="{{ route('apilogger.show', $entryId) }}" class="btn btn-sm btn-link"><i class="la la-eye"></i> View</a>@endif</td>
                    </tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endif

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

@if(!empty($audit))
<div class="card mb-3">
    <div class="card-header d-flex justify-content-between align-items-center">
        <h3 class="card-title mb-0"><i class="la la-shield-alt me-1"></i> Audit trail</h3>
        @if($audit['status'] === 'valid')
            <span class="badge text-bg-success"><i class="la la-check"></i> Verified</span>
        @elseif($audit['status'] === 'invalid')
            <span class="badge text-bg-danger"><i class="la la-exclamation-triangle"></i> Tampered</span>
        @else
            <span class="badge text-bg-secondary">Not audited</span>
        @endif
    </div>
    <div class="card-body">
        @foreach($audit['problems'] as $problem)
            <div class="alert alert-danger py-2">{{ $problem }}</div>
        @endforeach
        @if($audit['status'] === 'unaudited')
            <p class="text-secondary mb-0">This entry was logged before the audit trail was turned on.</p>
        @else
            <div class="row g-3 small">
                @foreach(['request_hash' => 'Request body SHA-256 (as received)', 'response_hash' => 'Response body SHA-256 (as sent)', 'entry_hash' => 'Entry hash', 'previous_hash' => 'Previous entry hash'] as $field => $label)
                    <div class="col-md-6">
                        <div class="text-secondary text-uppercase">{{ $label }}</div>
                        <div class="font-monospace text-break">{{ $log[$field] ?? '—' }}</div>
                    </div>
                @endforeach
            </div>
        @endif
    </div>
</div>
@endif

@endsection
