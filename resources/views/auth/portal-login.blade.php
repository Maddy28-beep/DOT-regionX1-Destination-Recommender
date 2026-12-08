@extends('layouts.app')

@section('title', 'Partner Portal Sign In — ExploreDVO')

@push('styles')
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:wght@600;700&family=Inter:wght@400;500;600;700&display=swap"></noscript>
    <link rel="stylesheet" href="{{ asset('css/portal-login.css') }}?v={{ filemtime(public_path('css/portal-login.css')) }}">
@endpush

@section('content')
<div class="portal-signin portal-signin--login">
    <div class="portal-signin__card" data-portal-signin>
        <aside class="portal-poster portal-poster--photo" aria-label="ExploreDVO partner network">
            <img class="portal-poster__art" src="{{ asset('images/postcards/mountain-peak-enhanced.webp') }}" alt="" width="1254" height="1254" decoding="async">
            <div class="portal-poster__intro">
                <a class="portal-poster__brand" href="{{ route('home') }}">
                    <x-brand-mark class="brand-icon" /> Explore<span>DVO</span>
                </a>
                <span class="portal-poster__badge">DOT Region XI · Davao</span>
                <p class="portal-poster__headline">Your gateway to Davao’s tourism network.</p>
                <p class="portal-poster__copy">Manage listings and accreditation, and help travelers discover the Davao Region.</p>
                @include('partials.tourism-logos')
            </div>
            <div class="portal-poster__network">
                <span class="portal-poster__compass" aria-hidden="true">
                    <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.5"><path d="m16 8-2.5 5.5L8 16l2.5-5.5L16 8Z"/><path d="M12 2v3m0 14v3M2 12h3m14 0h3"/></svg>
                </span>
                <div>
                    <strong>EST. PARTNER NETWORK</strong>
                    <span>Accredited stays, tours &amp; operators</span>
                </div>
            </div>
        </aside>

        <section class="portal-signin__main" aria-labelledby="portal-signin-title">
            <span class="portal-signin__welcome">welcome back</span>
            <h1 id="portal-signin-title">Sign in</h1>
            <p class="portal-signin__subtitle">For DOT Region XI staff and accredited partners.</p>

            <div id="portal-signin-panel">
                @if ($errors->any())
                    <div class="alert alert-error" role="alert">
                        @foreach ($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                <form method="POST" action="{{ route('portal.login') }}" data-busy-submit data-busy-label="Signing you in…">
                    @csrf

                    <div class="field">
                        <label for="identifier">Email address</label>
                        <div class="portal-signin__input">
                            <svg viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true"><rect x="3" y="5" width="18" height="14" rx="2"/><path d="m3 7 9 6 9-6"/></svg>
                            <input type="email" id="identifier" name="identifier" value="{{ old('identifier') }}" placeholder="you@company.com" autocomplete="username" required>
                        </div>
                    </div>

                    <div class="field">
                        <label for="password">Password</label>
                        <div class="portal-signin__input password-field">
                            <x-icon name="lock" aria-hidden="true" />
                            <input type="password" id="password" name="password" required autocomplete="current-password">
                            @include('partials.password-toggle', ['target' => 'password'])
                        </div>
                    </div>

                    <div class="portal-signin__row">
                        <label class="portal-signin__remember"><input type="checkbox" name="remember" value="1" @checked(old('remember'))> Keep me signed in</label>
                        <a href="{{ route('portal.help', ['topic' => 'password']) }}">Forgot password?</a>
                    </div>

                    <button type="submit" class="portal-signin__submit" data-busy-label="Signing in…">Sign in</button>
                </form>

                <div class="portal-signin__alt">
                    <span>New partner?</span>
                    <a class="portal-signin__alt-link" href="{{ route('portal.establishment.register') }}">Request a partner account</a>
                </div>
                <p class="portal-signin__help portal-signin__help--small">
                    Trouble signing in? <a href="{{ route('portal.help') }}">Contact the system administrator</a>
                </p>
            </div>
        </section>
    </div>
</div>
@endsection
