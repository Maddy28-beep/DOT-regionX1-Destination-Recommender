@extends('layouts.admin')

@section('title', 'Help requests — DOT Admin')
@section('page-title', 'Help requests')
@section('page-sub', 'Messages from people who cannot sign in to the portal')

@section('content')
<div class="panel">
    <div class="panel-head">
        <div>
            <h2>{{ $show === 'open' ? $openCount.' open' : 'Resolved' }} {{ \Illuminate\Support\Str::plural('request', $show === 'open' ? $openCount : $requests->total()) }}</h2>
            <p>Reply to the sender by email, then mark the request resolved.</p>
        </div>
    </div>

    <nav class="adm-tabs" aria-label="Request status">
        <a href="{{ route('admin.support-requests') }}" class="{{ $show === 'open' ? 'is-active' : '' }}">Open</a>
        <a href="{{ route('admin.support-requests', ['show' => 'resolved']) }}" class="{{ $show === 'resolved' ? 'is-active' : '' }}">Resolved</a>
    </nav>

    @if (session('status'))<div class="alert alert-success" role="status">{{ session('status') }}</div>@endif

    <div class="table-scroll">
    <table class="data-table">
        <thead><tr><th>Received</th><th>From</th><th>About</th><th>Message</th><th></th></tr></thead>
        <tbody>
            @forelse ($requests as $r)
                <tr>
                    <td>{{ $r->created_at?->timezone('Asia/Manila')->format('M j, Y g:i A') }}</td>
                    <td>
                        <strong>{{ $r->name }}</strong><br>
                        <a href="mailto:{{ $r->email }}?subject={{ rawurlencode('Re: ExploreDVO sign-in help') }}">{{ $r->email }}</a>
                        @if ($r->business_name)<br><span class="cell-muted">{{ $r->business_name }}</span>@endif
                    </td>
                    <td>{{ $r->topicLabel() }}</td>
                    <td style="max-width:360px; white-space:pre-line;">{{ $r->message }}</td>
                    <td>
                        @if ($r->status === 'open')
                            <form method="POST" action="{{ route('admin.support-requests.resolve', $r) }}">@csrf<button class="btn btn-outline" type="submit">Mark resolved</button></form>
                        @else
                            <span class="cell-muted">Resolved {{ $r->resolved_at?->timezone('Asia/Manila')->format('M j') }}</span>
                        @endif
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="cell-muted">{{ $show === 'open' ? 'No open requests.' : 'Nothing resolved yet.' }}</td></tr>
            @endforelse
        </tbody>
    </table>
    </div>
    <div class="panel-body">{{ $requests->links() }}</div>
</div>
@endsection
