@extends('layouts.admin')

@section('title', 'Accreditation Monitoring — DOT Admin')
@section('page-title', 'Accreditation Monitoring')
@section('page-sub', 'Track active, expiring, and expired DOT accreditation records')

@section('content')

@if ($graceUntil ?? null)
    <x-banner tone="warn">
        Test period: until {{ \Illuminate\Support\Carbon::parse($graceUntil)->format('M j, Y') }} the nightly check does not mark any record Expired or Expiring Soon.
        The expiry dates below are the real ones and have not been changed.
    </x-banner>
@endif

<div class="stat-cards">
    <a class="stat-card stat-card--link" href="{{ route('admin.accreditation', ['status' => 'Active']) }}">
        <div class="stat-card-val">{{ $counts['active'] }}</div>
        <div class="stat-card-label">Active</div>
    </a>
    <a class="stat-card stat-card--link" href="{{ route('admin.accreditation', ['status' => 'Expiring Soon']) }}">
        <div class="stat-card-val">{{ $counts['expiring'] }}</div>
        <div class="stat-card-label">Expiring Within 30 Days</div>
    </a>
    <a class="stat-card stat-card--link" href="{{ route('admin.accreditation', ['status' => 'Expired']) }}">
        <div class="stat-card-val">{{ $counts['expired'] }}</div>
        <div class="stat-card-label">Expired</div>
    </a>
</div>

<div class="panel">
    <div class="panel-head">
        <div>
            <h2>{{ $records->total() }} Accreditation Record{{ $records->total() === 1 ? '' : 's' }}</h2>
        </div>
    </div>

    {{-- Filters sit inside the panel, directly above the rows they filter,
         rather than floating above the card. --}}
    <div class="panel-body" style="padding-bottom:0;">
        <div class="chip-row">
            @foreach (['all' => 'All', 'Active' => 'Active', 'Expiring Soon' => 'Expiring Soon', 'Expired' => 'Expired'] as $value => $label)
                <a href="{{ route('admin.accreditation', ['status' => $value]) }}" class="chip {{ $status === $value ? 'active' : '' }}">{{ $label }}</a>
            @endforeach
        </div>
    </div>

    <div data-bulk>
        <div class="bulk-bar">
            <span class="bulk-bar__count" data-bulk-count>0 selected</span>
            <form method="POST" action="{{ route('admin.accreditation.bulk-renew') }}">
                @csrf
                <label for="bulk_expiration" class="sr-only">New expiry date</label>
                <input type="date" id="bulk_expiration" name="expiration_date"
                       min="{{ now()->addDay()->toDateString() }}"
                       value="{{ now()->addYear()->toDateString() }}" required>
                <button type="submit" class="btn btn-primary btn-2xs"><x-icon name="rotate" />Renew selected</button>
            </form>
        </div>

        <div class="table-scroll">
        <table class="data-table">
            <thead>
                <tr>
                    <th class="col-check"><input type="checkbox" data-bulk-all aria-label="Select all rows"></th>
                    <th>Accreditation #</th><th>Establishment</th><th class="cell-type">Type</th><th>Issued</th><th>Expires</th><th>Verified By</th><th>Status</th><th>Renew</th>
                </tr>
            </thead>
            <tbody>
                @forelse ($records as $r)
                    <tr>
                        <td class="col-check">
                            <input type="checkbox" data-bulk-row value="{{ $r->id }}" aria-label="Select {{ $r->accreditation_number }}">
                        </td>
                        <td>{{ $r->accreditation_number }}</td>
                        <td>
                            {{ $r->listing?->name ?? 'Listing removed' }}
                            @if ($r->is_placeholder)
                                <x-sample-tag label="Sample data" title="This accreditation number is a placeholder, not an official DOT number." />
                            @endif
                        </td>
                        <td class="cell-muted cell-type">{{ ucfirst(str_replace('_', ' ', $r->listing_kind)) }}</td>
                        <td class="cell-muted cell-date">{{ $r->issue_date?->format('M d, Y') }}</td>
                        <td class="cell-muted cell-date">{{ $r->expiration_date?->format('M d, Y') }}</td>
                        <td class="cell-muted">{{ $r->verifiedBy?->full_name ?? '—' }}</td>
                        <td>
                            @if ($r->status === 'Active')
                                <span class="status-pill status-active">Active</span>
                            @elseif ($r->status === 'Expiring Soon')
                                <span class="status-pill status-expiring">Expiring Soon</span>
                            @else
                                <span class="status-pill status-expired">Expired</span>
                            @endif
                        </td>
                        <td>
                            {{-- Active records need no action, so they get plain text instead
                                 of a date picker and button. Only Expiring Soon and Expired
                                 rows carry the controls, which also drops a lot of repeated
                                 form chrome out of the table. --}}
                            @if ($r->status === 'Active')
                                <span class="cell-muted">Not due yet</span>
                            @else
                                <form method="POST" action="{{ route('admin.accreditation.renew', $r) }}" style="display:flex; gap:6px; align-items:center;">
                                    @csrf
                                    <input type="date" name="expiration_date" aria-label="New expiry date for {{ $r->listing?->name ?? 'this record' }}" min="{{ now()->addDay()->toDateString() }}" value="{{ now()->addYear()->toDateString() }}" style="width:140px; padding:4px 6px; font-size:.8rem;" required>
                                    <button type="submit" class="adm-icon-btn" title="Renew {{ $r->listing?->name ?? 'this accreditation' }}" aria-label="Renew {{ $r->listing?->name ?? 'this accreditation' }}"><x-icon name="rotate" /></button>
                                </form>
                            @endif
                        </td>
                    </tr>
                @empty
                    <tr><td colspan="9" class="cell-muted">No accreditation records in this category.</td></tr>
                @endforelse
            </tbody>
        </table>
        </div>
    </div>
</div>

<x-admin-pagination :paginator="$records" />

@endsection
