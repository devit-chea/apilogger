@extends('apilogger::layouts.app')

@php
    use GDI\ApiLogger\Http\Controllers\ApiLoggerController;
    use GDI\ApiLogger\Support\Dashboard;

    $periods    = ApiLoggerController::PERIODS;
    $t          = $stats['totals'];
    $num        = fn ($n) => $n === null ? '—' : number_format($n);
    $ms         = fn ($n) => $n === null ? '—' : number_format($n, 1) . ' ms';
    $pct        = fn ($n) => $n === null ? '—' : number_format($n, 1) . '%';
    // Same thresholds and colours as the Duration column of the logs list.
    $durClass   = fn ($n) => $n === null ? 'text-muted' : ($n < 200 ? 'duration-fast' : ($n < 1000 ? 'duration-medium' : 'duration-slow'));
    $rateClass  = fn ($n) => $n === null ? 'text-muted' : ($n >= 5 ? 'text-red' : ($n > 0 ? 'text-yellow' : 'text-green'));
    $link       = fn (array $change) => route('apilogger.stats') . Dashboard::query(array_merge(['period' => $period, 'group' => $groupBy, 'direction' => $direction], $change));
    $maxCalls   = max(1, (int) collect($stats['groups'])->max('calls'));
    $groupLabel = $groupBy === 'client' ? 'Consumer' : 'Service';
    $directions = ['' => 'Both', 'inbound' => 'Inbound', 'outbound' => 'Outbound'];

    // Every card has a value and one line under it, so they line up.
    $cards = [
        ['Calls', $num($t['calls']), '', ($direction ? ucfirst($direction) : 'Inbound and outbound') . ', last ' . $periods[$period]],
        ['Errors', $num($t['errors']), $t['errors'] ? 'text-red' : '', $t['error_rate'] !== null ? $pct($t['error_rate']) . ' of calls' : 'No calls'],
        ['Average', $ms($t['avg_ms']), $durClass($t['avg_ms']), 'Per call'],
        ['95th percentile', $ms($t['p95_ms']), $durClass($t['p95_ms']), 'Max ' . $ms($t['max_ms'])],
    ];
@endphp

@section('content')

<div class="mb-6">
    <h1 style="font-size:20px;font-weight:700;">Statistics</h1>
    <p class="text-muted" style="font-size:13px;margin-top:2px;">Last {{ $periods[$period] }} · by {{ strtolower($groupLabel) }}{{ $direction ? ' · ' . $direction : '' }}</p>
</div>

{{-- Filters: same card and labels as the logs filters --}}
<div class="card mb-6">
    <div class="card-body">
        <div class="filters" style="gap:20px;">
            <div>
                <label>Period</label>
                <div class="seg">
                    @foreach($periods as $key => $label)
                        <a href="{{ $link(['period' => $key]) }}" class="{{ $period === $key ? 'on' : '' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
            <div>
                <label>Group by</label>
                <div class="seg">
                    <a href="{{ $link(['group' => 'service']) }}" class="{{ $groupBy === 'service' ? 'on' : '' }}">Service</a>
                    <a href="{{ $link(['group' => 'client']) }}" class="{{ $groupBy === 'client' ? 'on' : '' }}">Consumer</a>
                </div>
            </div>
            <div>
                <label>Direction</label>
                <div class="seg">
                    @foreach($directions as $key => $label)
                        <a href="{{ $link(['direction' => $key ?: null]) }}" class="{{ ($direction ?? '') === $key ? 'on' : '' }}">{{ $label }}</a>
                    @endforeach
                </div>
            </div>
        </div>
    </div>
</div>

<div class="stat-grid mb-6">
    @foreach($cards as [$label, $value, $valueClass, $hint])
        <div class="card"><div class="card-body">
            <div class="stat-label">{{ $label }}</div>
            <div class="stat-value {{ $valueClass }}">{{ $value }}</div>
            <div class="text-muted" style="font-size:12px;">{{ $hint }}</div>
        </div></div>
    @endforeach
</div>

<div class="card">
    <div class="card-header"><h2>Top {{ $groupBy === 'client' ? 'consumers' : 'services' }}</h2></div>
    @if($stats['groups'] === [])
        <div class="card-body text-muted" style="text-align:center;padding:40px;">No calls in this period.</div>
    @else
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>{{ $groupLabel }}</th>
                        <th style="text-align:right;">Calls</th>
                        <th style="width:22%;"></th>
                        <th style="text-align:right;">Errors</th>
                        <th style="text-align:right;">Error rate</th>
                        <th style="text-align:right;">Average</th>
                        <th style="text-align:right;">p95</th>
                        <th style="text-align:right;">Max</th>
                    </tr>
                </thead>
                <tbody>
                    @foreach($stats['groups'] as $row)
                        <tr>
                            <td style="word-break:break-all;">
                                @if($row['label'] !== null)
                                    <a href="{{ route('apilogger.index', array_filter([$groupBy => $row['label'], 'direction' => $direction])) }}" class="mono" style="color:var(--text);text-decoration:none;" title="Show these logs">{{ $row['label'] }}</a>
                                @else
                                    <span class="not-set" title="No {{ strtolower($groupLabel) }} recorded for these calls">Not set</span>
                                @endif
                            </td>
                            <td style="text-align:right;">{{ $num($row['calls']) }}</td>
                            <td><div class="bar"><span style="width: {{ round($row['calls'] * 100 / $maxCalls) }}%"></span></div></td>
                            <td style="text-align:right;" class="{{ $row['errors'] ? 'text-red' : '' }}">{{ $num($row['errors']) }}</td>
                            <td style="text-align:right;" class="{{ $rateClass($row['error_rate']) }}">{{ $pct($row['error_rate']) }}</td>
                            <td style="text-align:right;white-space:nowrap;" class="{{ $durClass($row['avg_ms']) }}">{{ $ms($row['avg_ms']) }}</td>
                            <td style="text-align:right;white-space:nowrap;" class="{{ $durClass($row['p95_ms']) }}">{{ $ms($row['p95_ms']) }}</td>
                            <td style="text-align:right;white-space:nowrap;" class="{{ $durClass($row['max_ms']) }}">{{ $ms($row['max_ms']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card-body text-muted" style="font-size:12px;border-top:1px solid var(--border);">
        Errors are responses with status 400 or above, and calls that got no response.
        Durations: <span class="duration-fast">under 200 ms</span> · <span class="duration-medium">under 1 s</span> · <span class="duration-slow">1 s or more</span>, as in the logs list. The 95th percentile is estimated from duration ranges.
    </div>
</div>

@endsection
