@extends('layouts.admin')

@section('title', 'Global demonstration mode — DOT Admin')
@section('page-title', 'Global demonstration mode')
@section('page-sub', 'Show the expanded demonstration catalogue and dietary data to every visitor on every device, for the thesis defense')

@section('content')
<div class="panel">
    <div class="panel-head">
        <div>
            <h2>Global demonstration mode is
                <span class="badge" data-demo-status="{{ $on ? 'on' : 'off' }}" style="padding:2px 10px;border-radius:999px;color:#fff;background:{{ $on ? '#b45309' : '#4b5563' }};">{{ $on ? 'ON' : 'OFF' }}</span>
            </h2>
            <p>
                When <strong>on</strong>, every visitor on every phone, laptop and browser who opens the website sees the expanded catalogue: the real
                records plus the simulated demonstration destinations and restaurants, and the simulated dietary information, with the
                demonstration banner on every page. No link, sign-in or account is needed. Search engines still get only the real records.
            </p>
            <p>
                When <strong>off</strong>, everyone is back to the real records on their next page. Simulated records and plans made in demonstration
                mode are hidden, not deleted, and are never counted as real recommendations.
            </p>
            @if ($changedAt)<p class="cell-muted">Last changed {{ \Illuminate\Support\Carbon::parse($changedAt)->timezone(config('app.timezone'))->format('M j, Y g:i A') }} (recorded in the audit log).</p>@endif
        </div>
    </div>

    @if (session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif
    @if ($serverOn)<div class="alert" role="status">This server is running with FOOD_DEMO_MODE on (a local demonstration copy), so it is on for everyone here whatever this switch says.</div>@endif

    <div class="table-scroll" style="margin:10px 0;">
        <table class="data-table">
            <thead><tr><th>Visible to visitors</th><th>When OFF (real only)</th><th>When ON (real + simulated)</th></tr></thead>
            <tbody>
                <tr><td>Destinations</td><td>{{ number_format($counts['destinations']['real']) }}</td><td>{{ number_format($counts['destinations']['real'] + $counts['destinations']['demo']) }}</td></tr>
                <tr><td>Restaurants</td><td>{{ number_format($counts['restaurants']['real']) }}</td><td>{{ number_format($counts['restaurants']['real'] + $counts['restaurants']['demo']) }}</td></tr>
            </tbody>
        </table>
    </div>

    <form method="POST" action="{{ route('admin.food-demo.toggle') }}" class="util-row adm-demo-actions"
          onsubmit="return confirm('{{ $on ? 'Turn demonstration mode OFF for everyone?' : 'Turn demonstration mode ON for every visitor on every device?' }}');">
        @csrf
        <input type="hidden" name="enable" value="{{ $on ? 0 : 1 }}">
        <button type="submit" class="btn {{ $on ? 'btn-outline' : 'btn-primary' }}">{{ $on ? 'Turn OFF for everyone' : 'Turn ON for everyone' }}</button>
        @if ($on || $serverOn)<a class="btn btn-outline" href="{{ route('home') }}" target="_blank" rel="noopener">Open the website</a>@endif
    </form>
    <p class="cell-muted" style="margin-top:10px;">Turn it off after the defense. The setting is kept on the server, so it stays as you left it across sign-outs, restarts and deploys.</p>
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
