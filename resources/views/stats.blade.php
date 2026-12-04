@extends('apilogger::layouts.app')

@php
    use GDI\ApiLogger\Http\Controllers\ApiLoggerController;
    use GDI\ApiLogger\Support\Dashboard;

    $periods  = ApiLoggerController::PERIODS;
    $t        = $stats['totals'];
    $num      = fn ($n) => $n === null ? '—' : number_format($n);
    $ms       = fn ($n) => $n === null ? '—' : number_format($n, 1) . ' ms';
    $pct      = fn ($n) => $n === null ? '—' : number_format($n, 1) . '%';
    $link     = fn (array $change) => route('apilogger.stats') . Dashboard::query(array_merge(['period' => $period, 'group' => $groupBy, 'direction' => $direction], $change));
    $maxCalls = max(1, (int) collect($stats['groups'])->max('calls'));
@endphp

@section('content')

<div class="mb-6">
    <h1 style="font-size:20px;font-weight:700;">Statistics</h1>
    <p class="text-muted" style="font-size:13px;margin-top:2px;">Last {{ $periods[$period] }} · by {{ $groupBy === 'client' ? 'consumer' : 'service' }}{{ $direction ? ' · ' . $direction : '' }}</p>
</div>

<div class="flex gap-3 mb-6" style="flex-wrap:wrap;">
    <div class="seg">
        @foreach($periods as $key => $label)
            <a href="{{ $link(['period' => $key]) }}" class="{{ $period === $key ? 'on' : '' }}">{{ $label }}</a>
        @endforeach
    </div>
    <div class="seg">
        <a href="{{ $link(['group' => 'service']) }}" class="{{ $groupBy === 'service' ? 'on' : '' }}">By service</a>
        <a href="{{ $link(['group' => 'client']) }}" class="{{ $groupBy === 'client' ? 'on' : '' }}">By consumer</a>
    </div>
    <div class="seg">
        <a href="{{ $link(['direction' => null]) }}" class="{{ !$direction ? 'on' : '' }}">Both</a>
        <a href="{{ $link(['direction' => 'inbound']) }}" class="{{ $direction === 'inbound' ? 'on' : '' }}">Inbound</a>
        <a href="{{ $link(['direction' => 'outbound']) }}" class="{{ $direction === 'outbound' ? 'on' : '' }}">Outbound</a>
    </div>
</div>

<div class="stat-grid mb-6">
    @foreach([
        ['Calls', $num($t['calls']), null],
        ['Errors', $num($t['errors']), $t['error_rate'] !== null ? $pct($t['error_rate']) . ' of calls' : null],
        ['Average', $ms($t['avg_ms']), null],
        ['95th percentile', $ms($t['p95_ms']), 'max ' . $ms($t['max_ms'])],
    ] as [$label, $value, $hint])
        <div class="card"><div class="card-body">
            <div class="text-muted" style="font-size:11px;text-transform:uppercase;letter-spacing:.06em;">{{ $label }}</div>
            <div class="stat-value">{{ $value }}</div>
            @if($hint)<div class="text-muted" style="font-size:12px;">{{ $hint }}</div>@endif
        </div></div>
    @endforeach
</div>

<div class="card">
    <div class="card-header"><h2>Top {{ $groupBy === 'client' ? 'consumers' : 'services' }}</h2></div>
    @if($stats['groups'] === [])
        <div class="card-body text-muted">No calls in this period.</div>
    @else
        <div class="table-wrap">
            <table>
                <thead>
                    <tr>
                        <th>{{ $groupBy === 'client' ? 'Consumer (client)' : 'Service' }}</th>
                        <th style="text-align:right;">Calls</th>
                        <th style="width:18%;"></th>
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
                            <td class="mono" style="word-break:break-all;">
                                @if($row['label'] !== null)
                                    <a href="{{ route('apilogger.index', array_filter([$groupBy => $row['label'], 'direction' => $direction])) }}" style="color:var(--text);">{{ $row['label'] }}</a>
                                @else
                                    <span class="text-muted">(not set)</span>
                                @endif
                            </td>
                            <td style="text-align:right;">{{ $num($row['calls']) }}</td>
                            <td><div class="bar"><span style="width: {{ round($row['calls'] * 100 / $maxCalls) }}%"></span></div></td>
                            <td style="text-align:right;">{{ $num($row['errors']) }}</td>
                            <td style="text-align:right;{{ ($row['error_rate'] ?? 0) >= 5 ? 'color:var(--red);' : '' }}">{{ $pct($row['error_rate']) }}</td>
                            <td style="text-align:right;">{{ $ms($row['avg_ms']) }}</td>
                            <td style="text-align:right;">{{ $ms($row['p95_ms']) }}</td>
                            <td style="text-align:right;" class="text-muted">{{ $ms($row['max_ms']) }}</td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <div class="card-body text-muted" style="font-size:12px;border-top:1px solid var(--border);">Errors are responses with status 400 or above, and calls that got no response.</div>
</div>

@endsection
