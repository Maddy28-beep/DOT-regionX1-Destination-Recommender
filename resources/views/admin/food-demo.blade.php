@extends('layouts.admin')

@section('title', 'Food demonstration mode — DOT Admin')
@section('page-title', 'Food demonstration mode')
@section('page-sub', 'Show the food-restrictions feature with made-up dietary data: for your session, or for anyone you give a temporary link')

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
    <div class="panel-head"><div><h2>Shareable demonstration link</h2>
        <p>Give a panel a temporary link. Anyone who opens it, on any phone, laptop or browser, can use the trip planner with the demonstration dietary data, without an account.
        The link gives <strong>no administrator rights</strong>, never changes a restaurant record, and stops working when it expires or when you revoke it. Ordinary visitors are not affected.</p></div></div>

    <form method="POST" action="{{ route('admin.food-demo.links.store') }}" class="util-row" style="align-items:flex-end;gap:12px;flex-wrap:wrap;">
        @csrf
        <label style="display:grid;gap:4px;">Access expiration
            <select name="minutes" class="form-control">
                @foreach ($durations as $minutes => $text)<option value="{{ $minutes }}" @selected($minutes === $defaultMinutes)>{{ $text }}</option>@endforeach
            </select>
        </label>
        <label style="display:grid;gap:4px;">Label (optional)
            <input type="text" name="label" maxlength="80" class="form-control" placeholder="e.g. Capstone panel">
        </label>
        <button type="submit" class="btn btn-primary">Generate Demo Link</button>
    </form>
    @error('minutes')<div class="alert" role="alert">{{ $message }}</div>@enderror

    @if ($links->isEmpty())
        <p class="cell-muted" style="margin-top:12px;">No demonstration links yet.</p>
    @else
        <div class="table-scroll" style="margin-top:12px;">
            <table class="data-table">
                <thead><tr><th>Status</th><th>Link</th><th>Expires</th><th>Used</th><th></th></tr></thead>
                <tbody>
                @foreach ($links as $link)
                    @php($url = $link->isActive() ? $link->url() : null)
                    <tr @if ($newLinkId === $link->id) style="background:#fff9e5;" @endif>
                        <td><strong>{{ $link->status() === 'active' ? 'Active' : ($link->status() === 'revoked' ? 'Revoked' : 'Expired') }}</strong>@if ($link->label)<br><span class="cell-muted">{{ $link->label }}</span>@endif</td>
                        <td style="min-width:260px;">
                            @if ($url)
                                <input type="text" readonly value="{{ $url }}" id="demo-link-{{ $link->id }}" class="form-control" style="width:100%;font-size:.8rem;" onfocus="this.select()">
                                <button type="button" class="btn btn-outline" style="margin-top:6px;" onclick="var i=document.getElementById('demo-link-{{ $link->id }}');i.select();(navigator.clipboard?navigator.clipboard.writeText(i.value):Promise.reject()).catch(function(){document.execCommand('copy')});this.textContent='Copied';">Copy Demo Link</button>
                                @if (! empty($qr[$link->id]))<details style="margin-top:6px;"><summary class="cell-muted">Show QR code</summary><img src="{{ $qr[$link->id] }}" alt="QR code of the demonstration link" width="180" height="180"></details>@endif
                            @else
                                <span class="cell-muted">No longer usable</span>
                            @endif
                        </td>
                        <td>{{ $link->expires_at->timezone(config('app.timezone'))->format('M j, Y g:i A') }}</td>
                        <td>{{ $link->uses }} {{ \Illuminate\Support\Str::plural('visit', $link->uses) }}@if ($link->last_used_at)<br><span class="cell-muted">last {{ $link->last_used_at->diffForHumans() }}</span>@endif</td>
                        <td>
                            @if ($link->isActive())
                                <form method="POST" action="{{ route('admin.food-demo.links.revoke', $link) }}" onsubmit="return confirm('Revoke this link? Everyone using it loses demonstration mode.');">@csrf<button type="submit" class="btn btn-outline">Revoke Demo Access</button></form>
                            @endif
                        </td>
                    </tr>
                @endforeach
                </tbody>
            </table>
        </div>
    @endif
    <p class="cell-muted" style="margin-top:10px;">Tip: create the link just before the defense, with an expiration that covers it, and revoke it afterwards.</p>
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
