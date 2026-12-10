<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <meta name="csrf-token" content="{{ csrf_token() }}">
    <title>@yield('title', 'ExploreDVO')</title>
    @include('partials.share-meta')
    @include('partials.head-assets')
    <link rel="stylesheet" href="{{ \App\Support\StyleAsset::url('css/brand-accents.css') }}">
    @stack('styles')
</head>
<body>
    @if (config('food_restrictions.demo_mode'))
        <div class="food-demo-banner" role="status" style="background:#fff4d6;color:#5c3d00;border-bottom:1px solid #e6c36a;padding:6px 12px;font:600 .8rem/1.4 Poppins,sans-serif;text-align:center;">Demonstration mode: dietary information is made-up sample data, not real. <a href="{{ route('admin.food-demo') }}">Turn off</a></div>
    @endif
    <a class="skip-link" href="#main-content">Skip to main content</a>
    @include('partials.header')
    @include('partials.survey-invite-banner')

    <main id="main-content" tabindex="-1">
        @yield('content')
    </main>

    @include('partials.footer')
    @include('partials.chatbot-widget')

    <script src="{{ asset('js/app.js') }}?v={{ filemtime(public_path('js/app.js')) }}" defer></script>
    @unless (request()->routeIs('exit-survey.recap'))
        @include('partials.flash-toast')
    @endunless
</body>
</html>
