@extends('apilogger::backpack.layout')

@php
    use GDI\ApiLogger\Support\Dashboard;

    $editing  = $rule->exists;
    $keysText = old('keys_text', implode("\n", $rule->keys ?? []));
    $action   = old('action', $rule->action);

    $title       = $editing ? 'Edit storage rule' : 'Add storage rule';
    $heading     = $title;
    $breadcrumbs = Dashboard::breadcrumbs([
        'Storage rules' => route('apilogger.rules.index'),
        ($editing ? 'Edit' : 'Add') => false,
    ]);
@endphp

@section('apilogger_actions')
    <a href="{{ route('apilogger.rules.index') }}" class="btn btn-outline-secondary"><i class="la la-arrow-left me-1"></i> Back to rules</a>
@endsection

@section('apilogger_content')

@if($errors->any())
    <div class="alert alert-danger">
        @foreach($errors->all() as $error)
            <div>{{ $error }}</div>
        @endforeach
    </div>
@endif

<form method="POST" action="{{ $editing ? route('apilogger.rules.update', $rule) : route('apilogger.rules.store') }}" class="card" style="max-width:760px;">
    @csrf
    @if($editing) @method('PUT') @endif

    <div class="card-body">
        <div class="mb-3">
            <label class="form-label" for="type">Applies to</label>
            <select name="type" id="type" class="form-select">
                <option value="response" @selected(old('type', $rule->type) === 'response')>Response body</option>
                <option value="payload"  @selected(old('type', $rule->type) === 'payload')>Request payload</option>
            </select>
        </div>

        <div class="mb-3">
            <label class="form-label" for="pattern">Route name or path</label>
            <input type="text" name="pattern" id="pattern" class="form-control @error('pattern') is-invalid @enderror"
                   value="{{ old('pattern', $rule->pattern) }}" required maxlength="255" placeholder="endpoint.getDataByCode  or  api/v3/user*">
            <div class="form-text">Matches the route name or the request path. <code>*</code> is a wildcard; <code>*</code> alone matches every route.</div>
        </div>

        <div class="mb-3">
            <label class="form-label">What to store</label>
            <div>
                @foreach(['keep' => 'Keep only these keys', 'all' => 'Store everything', 'none' => 'Store nothing'] as $value => $label)
                    <div class="form-check form-check-inline">
                        <input class="form-check-input" type="radio" name="action" id="action-{{ $value }}" value="{{ $value }}" @checked($action === $value)>
                        <label class="form-check-label" for="action-{{ $value }}">{{ $label }}</label>
                    </div>
                @endforeach
            </div>
        </div>

        <div class="mb-3" id="keys-field">
            <label class="form-label" for="keys_text">Keys to keep</label>
            <textarea name="keys_text" id="keys_text" rows="6" class="form-control font-monospace @error('keys') is-invalid @enderror @error('keys.*') is-invalid @enderror"
                      placeholder="response&#10;uuid&#10;message&#10;data.status&#10;data.*.id">{{ $keysText }}</textarea>
            <div class="form-text">One key per line, dot notation. <code>data.*.id</code> keeps the id of every item in <code>data</code>.</div>
        </div>

        <div class="row g-3 mb-3">
            <div class="col-md-6">
                <label class="form-label" for="priority">Priority</label>
                <input type="number" name="priority" id="priority" class="form-control @error('priority') is-invalid @enderror"
                       value="{{ old('priority', $rule->priority) }}" min="0" max="100000" required>
                <div class="form-text">Lower runs first. Use 1000 for a catch-all <code>*</code> rule.</div>
            </div>
            <div class="col-md-6 d-flex align-items-center">
                <div class="form-check form-switch mt-md-3">
                    <input class="form-check-input" type="checkbox" name="enabled" id="enabled" value="1" @checked(old('enabled', $rule->enabled))>
                    <label class="form-check-label" for="enabled">Enabled</label>
                </div>
            </div>
        </div>

        <div class="mb-0">
            <label class="form-label" for="note">Note</label>
            <input type="text" name="note" id="note" class="form-control" value="{{ old('note', $rule->note) }}" maxlength="255" placeholder="Why this rule exists">
        </div>
    </div>

    <div class="card-footer d-flex gap-2">
        <button type="submit" class="btn btn-primary"><i class="la la-save me-1"></i> {{ $editing ? 'Save changes' : 'Create rule' }}</button>
        <a href="{{ route('apilogger.rules.index') }}" class="btn btn-outline-secondary">Cancel</a>
    </div>
</form>

@endsection

@push('after_scripts')
<script>
    (function () {
        var field = document.getElementById('keys-field');
        function sync() {
            var checked = document.querySelector('input[name=action]:checked');
            field.style.display = (!checked || checked.value === 'keep') ? '' : 'none';
        }
        document.querySelectorAll('input[name=action]').forEach(function (el) { el.addEventListener('change', sync); });
        sync();
    })();
</script>
@endpush
