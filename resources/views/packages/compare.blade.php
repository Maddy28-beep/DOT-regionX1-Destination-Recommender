@extends('layouts.app')

@section('title', 'Compare Tour Packages — ExploreDVO')

@push('styles')
    <link rel="stylesheet" href="{{ asset('css/package-trip.css') }}?v={{ filemtime(public_path('css/package-trip.css')) }}">
@endpush

@section('content')
<div class="container pkg-compare">
    <nav class="breadcrumb"><a href="{{ route('home') }}">Home</a> / <a href="{{ route('packages.index') }}">Tour Packages</a> / Compare</nav>
    <h1>Compare packages</h1>
    <p class="pkg-compare__lead">Side by side, so you can see what is different.</p>

    <div class="pkg-compare__scroll" tabindex="0" role="region" aria-label="Package comparison">
        <table style="--count: {{ $packages->count() }}">
            <thead>
                <tr>
                    <td></td>
                    @foreach ($packages as $package)
                        @php $cover = $package->coverPhoto(); @endphp
                        <th scope="col">
                            @if ($cover)<img src="{{ $cover->cardUrl() }}" alt="" loading="lazy">@endif
                            <a href="{{ route('packages.show', $package) }}">{{ $package->name }}</a>
                        </th>
                    @endforeach
                </tr>
            </thead>
            <tbody>
                @foreach ($rows as $label => $values)
                    <tr>
                        <th scope="row">{{ $label }}</th>
                        @foreach ($values as $value)
                            <td>
                                @if (is_array($value))
                                    @if ($value === [])<span class="pkg-compare__none">Not listed</span>@else<ul>@foreach ($value as $line)<li>{{ $line }}</li>@endforeach</ul>@endif
                                @else
                                    {{ filled($value) ? $value : 'Not listed' }}
                                @endif
                            </td>
                        @endforeach
                    </tr>
                @endforeach
                <tr>
                    <td></td>
                    @foreach ($packages as $package)
                        <td><a href="{{ route('packages.show', $package) }}" class="btn btn-primary">See this package</a></td>
                    @endforeach
                </tr>
            </tbody>
        </table>
    </div>
    <p><a href="{{ route('packages.index') }}">&larr; Choose other packages</a></p>
</div>
@endsection
