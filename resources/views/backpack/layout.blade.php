{{--
    Backpack mode (config apilogger.ui = "backpack"): the dashboard pages render inside the host's Backpack
    admin panel, with its sidebar, top bar, theme (Tabler / CoreUI, Bootstrap 5) and Line Awesome icons.
    Pages set $title, $breadcrumbs, $heading and optionally $subheading, then fill these sections:
      apilogger_actions  buttons on the right of the page heading
      apilogger_content  the page body
--}}
@extends(backpack_view('blank'))

@php
    $onRules = request()->routeIs('apilogger.rules.*');
    $onStats = request()->routeIs('apilogger.stats');
@endphp

@section('header')
    <section class="header-operation container-fluid animated fadeIn d-flex flex-wrap gap-2 mb-2 align-items-baseline justify-content-between d-print-none" bp-section="page-header">
        <div class="d-flex flex-wrap align-items-baseline">
            <h1 class="mb-0" bp-section="page-heading">{{ $heading ?? 'API logs' }}</h1>
            @if(!empty($subheading))
                <p class="ms-2 mb-0 text-secondary" bp-section="page-subheading">{{ $subheading }}</p>
            @endif
        </div>
        <div class="d-flex flex-wrap gap-2 align-items-center">
            @yield('apilogger_actions')
        </div>
    </section>
@endsection

@section('content')
<div class="apilogger">
    <ul class="nav nav-tabs mb-3">
        <li class="nav-item">
            <a class="nav-link {{ $onRules || $onStats ? '' : 'active' }}" href="{{ route('apilogger.index') }}"><i class="la la-stream me-1"></i> Logs</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $onStats ? 'active' : '' }}" href="{{ route('apilogger.stats') }}"><i class="la la-chart-bar me-1"></i> Statistics</a>
        </li>
        <li class="nav-item">
            <a class="nav-link {{ $onRules ? 'active' : '' }}" href="{{ route('apilogger.rules.index') }}"><i class="la la-filter me-1"></i> Storage rules</a>
        </li>
        <li class="nav-item ms-auto d-flex align-items-center">
            @if(config('apilogger.audit.enabled'))
                <span class="badge text-bg-success me-1" title="Tamper-evident audit trail is on (apilogger:verify)"><i class="la la-shield-alt"></i> audit</span>
            @endif
            <span class="badge text-bg-secondary">{{ config('apilogger.driver', 'file') }} driver</span>
        </li>
    </ul>

    @if(session('success'))
        <div class="alert alert-success">{{ session('success') }}</div>
    @endif
    @if(session('error'))
        <div class="alert alert-danger">{{ session('error') }}</div>
    @endif

    @yield('apilogger_content')
</div>
@endsection

@push('after_styles')
<style>
    .apilogger .apilogger-code {
        margin: 0;
        max-height: 480px;
        overflow: auto;
        white-space: pre-wrap;
        word-break: break-all;
        font-size: 12px;
        border-radius: 0 0 var(--tblr-border-radius, .375rem) var(--tblr-border-radius, .375rem);
    }
    .apilogger .apilogger-url { max-width: 320px; overflow: hidden; text-overflow: ellipsis; white-space: nowrap; }
    .apilogger .apilogger-method { min-width: 56px; }
    .apilogger .table td, .apilogger .table th { vertical-align: middle; }
</style>
@endpush

@push('after_scripts')
<script>
    function apiloggerCopy(button, id) {
        var el = document.getElementById(id);
        if (!el || !navigator.clipboard) return;
        navigator.clipboard.writeText(el.textContent).then(function () {
            var label = button.innerHTML;
            button.innerHTML = '<i class="la la-check me-1"></i> Copied';
            setTimeout(function () { button.innerHTML = label; }, 1500);
        });
    }
</script>
@endpush
