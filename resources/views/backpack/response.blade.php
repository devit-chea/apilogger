@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $id             = $log['log_id'] ?? $log['id'] ?? '';
    $prettyResponse = Dashboard::prettyJson($log['response'] ?? null);

    $title       = 'API log ' . $id . ' response';
    $heading     = 'Response only';
    $subheading  = 'Log ID: ' . ($id ?: '—');
    $breadcrumbs = Dashboard::breadcrumbs([$id => route('apilogger.show', $id), 'Response' => false]);
@endphp

@section('apilogger_actions')
    <a href="{{ route('apilogger.show', $id) }}" class="btn btn-outline-secondary"><i class="la la-arrow-left me-1"></i> Back to log details</a>
    @if($prettyResponse)
        <button type="button" class="btn btn-primary" onclick="apiloggerCopy(this, 'apilogger-response')"><i class="la la-copy me-1"></i> Copy</button>
    @endif
@endsection

@section('apilogger_content')

<div class="card">
    @if($prettyResponse)
        <pre class="apilogger-code" id="apilogger-response" style="max-height:none;">{{ $prettyResponse }}</pre>
    @elseif(config('apilogger.log_response'))
        <div class="card-body text-secondary">Empty response body.</div>
    @else
        <div class="card-body text-secondary">Response logging is disabled. Set <code>APILOGGER_LOG_RESPONSE=true</code> to enable it.</div>
    @endif
</div>

@endsection
