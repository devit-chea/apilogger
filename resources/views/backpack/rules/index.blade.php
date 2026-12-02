@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $actionLabels = ['keep' => 'Keep keys', 'all' => 'Store everything', 'none' => 'Store nothing'];
    $configValue = function ($keys) {
        if ($keys === false) return 'Store nothing';
        if ($keys === null || $keys === [] || $keys === ['*']) return 'Store everything';
        return implode(', ', (array) $keys);
    };

    $title       = 'API log storage rules';
    $heading     = 'Storage rules';
    $subheading  = 'Which payload and response keys are stored for each route. The first matching rule wins.';
    $breadcrumbs = Dashboard::breadcrumbs(['Storage rules' => false]);
@endphp

@section('apilogger_actions')
    @if($databaseEnabled)
        <form method="POST" action="{{ route('apilogger.rules.import') }}" class="m-0"
              onsubmit="return confirm('Copy the rules from config/apilogger.php into the database? Existing rules with the same pattern are kept.')">
            @csrf
            <button type="submit" class="btn btn-outline-secondary"><i class="la la-file-import me-1"></i> Import from config</button>
        </form>
        <a href="{{ route('apilogger.rules.create') }}" class="btn btn-primary"><i class="la la-plus me-1"></i> Add rule</a>
    @endif
@endsection

@section('apilogger_content')

@unless($databaseEnabled)
    <div class="alert alert-warning">
        Database rules are turned off, so this page is read-only. Set <code>APILOGGER_DB_RULES=true</code>
        (config <code>apilogger.rules.database</code>) and run the migrations to manage rules here.
    </div>
@endunless

@foreach(['response' => 'Response body', 'payload' => 'Request payload'] as $type => $label)
    <div class="card mb-3">
        <div class="card-header d-flex justify-content-between align-items-center">
            <h3 class="card-title mb-0">{{ $label }} rules</h3>
            @if($databaseEnabled)
                <a href="{{ route('apilogger.rules.create', ['type' => $type]) }}" class="btn btn-sm btn-outline-primary"><i class="la la-plus"></i> Add {{ $type }} rule</a>
            @endif
        </div>
        <div class="table-responsive">
            <table class="table table-hover table-vcenter card-table mb-0">
                <thead>
                    <tr>
                        <th>Priority</th>
                        <th>Route name / path</th>
                        <th>Action</th>
                        <th>Keys kept</th>
                        <th>Status</th>
                        <th>Note</th>
                        <th></th>
                    </tr>
                </thead>
                <tbody>
                    @foreach(($rules[$type] ?? collect()) as $rule)
                        <tr class="{{ $rule->enabled ? '' : 'opacity-50' }}">
                            <td class="text-secondary">{{ $rule->priority }}</td>
                            <td><code>{{ $rule->pattern }}</code></td>
                            <td>{{ $actionLabels[$rule->action] ?? $rule->action }}</td>
                            <td class="apilogger-url" title="{{ implode(', ', $rule->keys ?? []) }}">
                                {{ $rule->action === 'keep' ? implode(', ', $rule->keys ?? []) : '—' }}
                            </td>
                            <td>
                                <span class="badge {{ $rule->enabled ? 'text-bg-success' : 'text-bg-secondary' }}">{{ $rule->enabled ? 'Enabled' : 'Disabled' }}</span>
                            </td>
                            <td class="text-secondary apilogger-url">{{ $rule->note }}</td>
                            <td class="text-end text-nowrap">
                                @if($databaseEnabled)
                                    <a href="{{ route('apilogger.rules.edit', $rule) }}" class="btn btn-sm btn-link"><i class="la la-edit"></i> Edit</a>
                                    <form method="POST" action="{{ route('apilogger.rules.destroy', $rule) }}" class="d-inline m-0"
                                          onsubmit="return confirm('Delete this rule?')">
                                        @csrf
                                        @method('DELETE')
                                        <button type="submit" class="btn btn-sm btn-link text-danger"><i class="la la-trash"></i> Delete</button>
                                    </form>
                                @endif
                            </td>
                        </tr>
                    @endforeach

                    @foreach($configRules[$type] as $pattern => $keys)
                        <tr>
                            <td class="text-secondary">config</td>
                            <td><code>{{ $pattern }}</code></td>
                            <td colspan="2" class="apilogger-url">{{ $configValue($keys) }}</td>
                            <td><span class="badge text-bg-light border">Config file</span></td>
                            <td class="text-secondary">Edit in config/apilogger.php</td>
                            <td></td>
                        </tr>
                    @endforeach

                    <tr>
                        <td class="text-secondary">default</td>
                        <td><code>all other routes</code></td>
                        <td colspan="2" class="apilogger-url">{{ $configValue($globalKeys[$type] === [] ? null : $globalKeys[$type]) }}</td>
                        <td><span class="badge text-bg-light border">Config file</span></td>
                        <td class="text-secondary">{{ $type }}_keys in config/apilogger.php</td>
                        <td></td>
                    </tr>
                </tbody>
            </table>
        </div>
    </div>
@endforeach

<div class="card">
    <div class="card-body text-secondary small">
        <p><strong class="text-body">How matching works.</strong>
            Database rules are checked by priority (lowest first), then rules from the config file, then the default.
            A pattern matches the route name (e.g. <code>endpoint.getDataByCode</code>) or the path (e.g. <code>api/v3/user*</code>); <code>*</code> is a wildcard.
            Use pattern <code>*</code> with a high priority number (e.g. 1000) as a default for all routes.</p>
        <p class="mb-0"><strong class="text-body">Keys</strong> use dot notation: <code>data.status</code>, and <code>data.*.id</code> keeps the id of every item.
            Hidden fields stay masked and excluded response keys are still removed. Changes apply to new log entries within a few seconds.</p>
    </div>
</div>

@endsection
