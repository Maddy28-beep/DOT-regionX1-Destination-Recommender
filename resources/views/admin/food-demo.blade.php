@extends('layouts.admin')

@section('title', 'Food demonstration mode — DOT Admin')
@section('page-title', 'Food demonstration mode')
@section('page-sub', 'Show the food-restrictions feature with made-up dietary data, for your session only')

@section('content')
<div class="panel">
    <div class="panel-head">
        <div>
            <h2>Demonstration mode is {{ $on || $serverOn ? 'ON' : 'OFF' }}</h2>
            <p>
                When on, every restaurant is given made-up dietary answers (labelled "Demonstration data, not real") so the trip planner can show halal, vegan and
                vegetarian meals, allergy notes and the closest-alternative fallback. It is on for <strong>your signed-in session only</strong>: tourists, other
                administrators and background jobs never see it, and no restaurant record is changed.
            </p>
        </div>
    </div>

    @if (session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
    @if ($serverOn)<div class="alert" role="status">This server is running with FOOD_DEMO_MODE on (a local demonstration copy), so it is on for everyone here.</div>@endif

    <form method="POST" action="{{ route('admin.food-demo.toggle') }}" class="util-row">
        @csrf
        <input type="hidden" name="enable" value="{{ $on ? 0 : 1 }}">
        <button type="submit" class="btn {{ $on ? 'btn-outline' : 'btn-primary' }}">{{ $on ? 'Turn demonstration mode off' : 'Turn demonstration mode on' }}</button>
        @if ($on || $serverOn)<a class="btn btn-outline" href="{{ route('plan.edit') }}" target="_blank" rel="noopener">Open the trip planner</a>@endif
    </form>
    <p class="cell-muted" style="margin-top:10px;">Turn it off when you finish. It also ends when you sign out.</p>
</div>

<div class="panel">
    <div class="panel-head"><div><h2>What the demonstration dataset holds</h2>
        <p>{{ $summary['restaurants'] }} existing restaurants, {{ $summary['profiled'] }} with a demonstration profile ({{ $summary['restaurants'] > 0 ? round(100 * $summary['profiled'] / $summary['restaurants']) : 0 }}%);
        {{ $summary['unknown_fixtures'] }} are kept deliberately unknown to show the "not confirmed" fallback. Names, places, cuisines, prices and hours are untouched.</p></div></div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>Attribute</th><th>Supported</th><th>Not supported</th></tr></thead>
            <tbody>
                @foreach ($labels as $key => $label)
                    <tr><td>{{ $label }}</td><td>{{ $summary['supported'][$key] ?? 0 }}</td><td>{{ $summary['not_supported'][$key] ?? 0 }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>

<div class="panel">
    <div class="panel-head"><div><h2>Scenarios to reproduce</h2>
        <p>Enter exactly these answers in the trip planner (demonstration mode on). The outcome comes from the normal algorithm; nothing is forced.</p></div></div>
    <div class="table-scroll">
        <table class="data-table">
            <thead><tr><th>Scenario</th><th>Enter</th><th>Expect</th></tr></thead>
            <tbody>
                @foreach ($scenarios as $s)
                    <tr><td><strong>{{ $s['title'] }}</strong><br><span class="cell-muted">{{ $s['group'] }}</span></td><td>{{ $s['enter'] }}</td><td>{{ $s['expect'] }}</td></tr>
                @endforeach
            </tbody>
        </table>
    </div>
</div>
@endsection
