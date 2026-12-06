@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Http\Controllers\ApiLoggerController;
    use GDI\ApiLogger\Support\Dashboard;

    $periods     = ApiLoggerController::PERIODS;
    $t           = $stats['totals'];
    $num         = fn ($n) => $n === null ? '—' : number_format($n);
    $ms          = fn ($n) => $n === null ? '—' : number_format($n, 1) . ' ms';
    $pct         = fn ($n) => $n === null ? '—' : number_format($n, 1) . '%';
    $rateClass   = fn ($n) => $n === null ? 'text-secondary' : ($n >= 5 ? 'text-danger' : ($n > 0 ? 'text-warning' : 'text-success'));
    $link        = fn (array $change) => route('apilogger.stats') . Dashboard::query(array_merge(['period' => $period, 'group' => $groupBy, 'direction' => $direction], $change));
    $maxCalls    = max(1, (int) collect($stats['groups'])->max('calls'));
    $groupLabel  = $groupBy === 'client' ? 'Consumer' : 'Service';
    $directions  = ['' => 'Both', 'inbound' => 'Inbound', 'outbound' => 'Outbound'];

    $title       = 'API statistics';
    $heading     = 'Statistics';
    $subheading  = 'Last ' . $periods[$period] . ' · by ' . strtolower($groupLabel) . ($direction ? ' · ' . $direction : '');
    $breadcrumbs = Dashboard::breadcrumbs(['Statistics' => false]);

    // Every card has a value and one line under it, so they line up.
    $cards = [
        ['Calls', $num($t['calls']), '', ($direction ? ucfirst($direction) : 'Inbound and outbound') . ', last ' . $periods[$period]],
        ['Errors', $num($t['errors']), $t['errors'] ? 'text-danger' : '', $t['error_rate'] !== null ? $pct($t['error_rate']) . ' of calls' : 'No calls'],
        ['Average', $ms($t['avg_ms']), Dashboard::durationClass($t['avg_ms']), 'Per call'],
        ['95th percentile', $ms($t['p95_ms']), Dashboard::durationClass($t['p95_ms']), 'Max ' . $ms($t['max_ms'])],
    ];
@endphp

@section('apilogger_content')

{{-- Filters: same card and labels as the Logs filters --}}
<div class="card mb-3">
    <div class="card-body">
        <div class="row g-3">
            <div class="col-12 col-lg-auto">
                <div class="form-label">Period</div>
                <div class="btn-group w-100" role="group" aria-label="Period">
                    @foreach($periods as $key => $label)
                        <a href="{{ $link(['period' => $key]) }}" class="btn {{ $period === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
            <div class="col-12 col-md-auto">
                <div class="form-label">Group by</div>
                <div class="btn-group w-100" role="group" aria-label="Group by">
                    <a href="{{ $link(['group' => 'service']) }}" class="btn {{ $groupBy === 'service' ? 'btn-primary' : 'btn-outline-secondary' }}">Service</a>
                    <a href="{{ $link(['group' => 'client']) }}" class="btn {{ $groupBy === 'client' ? 'btn-primary' : 'btn-outline-secondary' }}">Consumer</a>
                </div>
            </div>
            <div class="col-12 col-md-auto">
                <div class="form-label">Direction</div>
                <div class="btn-group w-100" role="group" aria-label="Direction">
                    @foreach($directions as $key => $label)
                        <a href="{{ $link(['direction' => $key ?: null]) }}" class="btn {{ ($direction ?? '') === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>

<div class="row row-cards g-3 mb-3">
    @foreach($cards as [$label, $value, $valueClass, $hint])
        <div class="col-6 col-lg-3">
            <div class="card h-100">
                <div class="card-body">
                    <div class="subheader">{{ $label }}</div>
                    <div class="h1 mb-1 {{ $valueClass }}">{{ $value }}</div>
                    <div class="text-secondary small">{{ $hint }}</div>
                </div>
            </div>
        </div>
    @endforeach
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title mb-0">Top {{ $groupBy === 'client' ? 'consumers' : 'services' }}</h3></div>
    @if($stats['groups'] === [])
        <div class="card-body text-center text-secondary py-5">No calls in this period.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th>{{ $groupLabel }}</th>
                        <th class="text-end">Calls</th>
                        <th class="w-25"><span class="visually-hidden">Share of calls</span></th>
                        <th class="text-end">Errors</th>
                        <th class="text-end">Error rate</th>
                        <th class="text-end">Average</th>
                        <th class="text-end">p95</th>
                        <th class="text-end">Max</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($stats['groups'] as $row)
                        <tr>
                            <td class="text-break">
                                @if($row['label'] !== null)
                                    <a href="{{ route('apilogger.index', array_filter([$groupBy => $row['label'], 'direction' => $direction])) }}" class="font-monospace" title="Show these logs">{{ $row['label'] }}</a>
                                @else
                                    <span class="text-secondary fst-italic" title="No {{ strtolower($groupLabel) }} recorded for these calls">Not set</span>
                                @endif
                            </td>
                            <td class="text-end">{{ $num($row['calls']) }}</td>
                            <td><div class="progress progress-sm"><div class="progress-bar" style="width: {{ round($row['calls'] * 100 / $maxCalls) }}%"></div></div></td>
                            <td class="text-end {{ $row['errors'] ? 'text-danger' : '' }}">{{ $num($row['errors']) }}</td>
                            <td class="text-end {{ $rateClass($row['error_rate']) }}">{{ $pct($row['error_rate']) }}</td>
                            <td class="text-end text-nowrap {{ Dashboard::durationClass($row['avg_ms']) }}">{{ $ms($row['avg_ms']) }}</td>
                            <td class="text-end text-nowrap {{ Dashboard::durationClass($row['p95_ms']) }}">{{ $ms($row['p95_ms']) }}</td>
                            <td class="text-end text-nowrap {{ Dashboard::durationClass($row['max_ms']) }}">{{ $ms($row['max_ms']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card-footer text-secondary small">
        Errors are responses with status 400 or above, and calls that got no response.
        Durations: <span class="text-success">under 200 ms</span> · <span class="text-warning">under 1 s</span> · <span class="text-danger">1 s or more</span>, as in the logs list. The 95th percentile is estimated from duration ranges.
    </div>
</div>

@endsection
