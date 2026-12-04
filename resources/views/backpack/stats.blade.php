@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Http\Controllers\ApiLoggerController;
    use GDI\ApiLogger\Support\Dashboard;

    $periods     = ApiLoggerController::PERIODS;
    $t           = $stats['totals'];
    $num         = fn ($n) => $n === null ? '—' : number_format($n);
    $ms          = fn ($n) => $n === null ? '—' : number_format($n, 1) . ' ms';
    $pct         = fn ($n) => $n === null ? '—' : number_format($n, 1) . '%';
    $link        = fn (array $change) => route('apilogger.stats') . Dashboard::query(array_merge(['period' => $period, 'group' => $groupBy, 'direction' => $direction], $change));
    $maxCalls    = max(1, (int) collect($stats['groups'])->max('calls'));

    $title       = 'API statistics';
    $heading     = 'Statistics';
    $subheading  = 'Last ' . $periods[$period] . ' · by ' . ($groupBy === 'client' ? 'consumer' : 'service') . ($direction ? ' · ' . $direction : '');
    $breadcrumbs = Dashboard::breadcrumbs(['Statistics' => false]);
@endphp

@section('apilogger_content')

<div class="d-flex flex-wrap gap-2 mb-3">
    <div class="btn-group">
        @foreach($periods as $key => $label)
            <a href="{{ $link(['period' => $key]) }}" class="btn {{ $period === $key ? 'btn-primary' : 'btn-outline-secondary' }}">{{ $label }}</a>
        @endforeach
    </div>
    <div class="btn-group">
        <a href="{{ $link(['group' => 'service']) }}" class="btn {{ $groupBy === 'service' ? 'btn-primary' : 'btn-outline-secondary' }}">By service</a>
        <a href="{{ $link(['group' => 'client']) }}" class="btn {{ $groupBy === 'client' ? 'btn-primary' : 'btn-outline-secondary' }}">By consumer</a>
    </div>
    <div class="btn-group">
        <a href="{{ $link(['direction' => null]) }}" class="btn {{ !$direction ? 'btn-primary' : 'btn-outline-secondary' }}">Both</a>
        <a href="{{ $link(['direction' => 'inbound']) }}" class="btn {{ $direction === 'inbound' ? 'btn-primary' : 'btn-outline-secondary' }}">Inbound</a>
        <a href="{{ $link(['direction' => 'outbound']) }}" class="btn {{ $direction === 'outbound' ? 'btn-primary' : 'btn-outline-secondary' }}">Outbound</a>
    </div>
</div>

<div class="row row-cards g-3 mb-3">
    @foreach([
        ['Calls', $num($t['calls']), null],
        ['Errors', $num($t['errors']), $t['error_rate'] !== null ? $pct($t['error_rate']) . ' of calls' : null],
        ['Average', $ms($t['avg_ms']), null],
        ['95th percentile', $ms($t['p95_ms']), 'max ' . $ms($t['max_ms'])],
    ] as [$label, $value, $hint])
        <div class="col-6 col-lg-3">
            <div class="card"><div class="card-body">
                <div class="text-secondary small text-uppercase">{{ $label }}</div>
                <div class="h2 mb-0">{{ $value }}</div>
                @if($hint)<div class="text-secondary small">{{ $hint }}</div>@endif
            </div></div>
        </div>
    @endforeach
</div>

<div class="card">
    <div class="card-header"><h3 class="card-title mb-0">Top {{ $groupBy === 'client' ? 'consumers' : 'services' }}</h3></div>
    @if($stats['groups'] === [])
        <div class="card-body text-secondary">No calls in this period.</div>
    @else
        <div class="table-responsive">
            <table class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th>{{ $groupBy === 'client' ? 'Consumer (client)' : 'Service' }}</th>
                        <th class="text-end">Calls</th>
                        <th style="width:20%;"></th>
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
                            <td class="font-monospace small text-break">
                                @if($row['label'] !== null)
                                    <a href="{{ route('apilogger.index', array_filter([$groupBy => $row['label'], 'direction' => $direction])) }}">{{ $row['label'] }}</a>
                                @else
                                    <span class="text-secondary">(not set)</span>
                                @endif
                            </td>
                            <td class="text-end">{{ $num($row['calls']) }}</td>
                            <td><div class="progress progress-sm"><div class="progress-bar" style="width: {{ round($row['calls'] * 100 / $maxCalls) }}%"></div></div></td>
                            <td class="text-end">{{ $num($row['errors']) }}</td>
                            <td class="text-end {{ ($row['error_rate'] ?? 0) >= 5 ? 'text-danger' : '' }}">{{ $pct($row['error_rate']) }}</td>
                            <td class="text-end">{{ $ms($row['avg_ms']) }}</td>
                            <td class="text-end {{ Dashboard::durationClass($row['p95_ms']) }}">{{ $ms($row['p95_ms']) }}</td>
                            <td class="text-end text-secondary">{{ $ms($row['max_ms']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card-footer text-secondary small">Errors are responses with status 400 or above, and calls that got no response.</div>
</div>

@endsection
