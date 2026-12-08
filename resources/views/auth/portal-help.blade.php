@extends('layouts.app')

@section('title', 'Sign-in help — ExploreDVO')

@push('styles')
    <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:wght@600;700&family=Inter:wght@400;500;600;700&display=swap" media="print" onload="this.media='all'">
    <noscript><link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Fraunces:wght@600;700&family=Inter:wght@400;500;600;700&display=swap"></noscript>
    <link rel="stylesheet" href="{{ asset('css/portal-login.css') }}?v={{ filemtime(public_path('css/portal-login.css')) }}">
@endpush

@section('content')
<div class="portal-signin portal-signin--login portal-signin--help">
    <div class="portal-signin__card">
        <section class="portal-signin__main" aria-labelledby="portal-help-title">
            <a class="portal-help__back" href="{{ route('portal.login') }}">&larr; Back to sign in</a>

            @if (session('help_sent'))
                <div class="portal-help__done" role="status">
                    <x-icon name="check" aria-hidden="true" />
                    <h1 id="portal-help-title">Message sent</h1>
                    <p>A DOT Region XI administrator will read it and reply to the email you gave. Replies are sent by email, so please check your inbox.</p>
                    <a class="portal-signin__alt-link" href="{{ route('portal.login') }}">Back to sign in</a>
                </div>
            @else
                <h1 id="portal-help-title">Contact the system administrator</h1>
                <p class="portal-signin__subtitle">Tell us what went wrong. A DOT Region XI administrator replies by email.</p>

                @if ($errors->any())
                    <div class="alert alert-error" role="alert">
                        @foreach ($errors->all() as $error)
                            <div>{{ $error }}</div>
                        @endforeach
                    </div>
                @endif

                <form method="POST" action="{{ route('portal.help.store') }}" data-busy-submit data-busy-label="Sending…">
                    @csrf
                    <div class="field">
                        <label for="help-topic">What do you need help with?</label>
                        <select id="help-topic" name="topic" required>
                            @foreach (\App\Models\SupportRequest::TOPICS as $key => $label)
                                <option value="{{ $key }}" @selected(old('topic', $topic) === $key)>{{ $label }}</option>
                            @endforeach
                        </select>
                    </div>
                    <div class="field">
                        <label for="help-name">Your name</label>
                        <div class="portal-signin__input"><input type="text" id="help-name" name="name" value="{{ old('name') }}" maxlength="120" autocomplete="name" required style="padding-left:14px"></div>
                    </div>
                    <div class="field">
                        <label for="help-email">Email we should reply to</label>
                        <div class="portal-signin__input"><input type="email" id="help-email" name="email" value="{{ old('email') }}" maxlength="190" autocomplete="email" required style="padding-left:14px"></div>
                    </div>
                    <div class="field">
                        <label for="help-business">Business name <span class="field-optional-hint">Optional, for partners</span></label>
                        <div class="portal-signin__input"><input type="text" id="help-business" name="business_name" value="{{ old('business_name') }}" maxlength="150" style="padding-left:14px"></div>
                    </div>
                    <div class="field">
                        <label for="help-message">What happened?</label>
                        <textarea id="help-message" name="message" rows="5" minlength="10" maxlength="2000" required>{{ old('message') }}</textarea>
                        <small class="portal-signin__hint">Never write your password here. We will never ask for it.</small>
                    </div>
                    {{-- Hidden from people; a bot that fills every field fills this one too. --}}
                    <div aria-hidden="true" style="position:absolute;left:-9999px;"><label>Website <input type="text" name="website" tabindex="-1" autocomplete="off"></label></div>

                    <button type="submit" class="portal-signin__submit" data-busy-label="Sending…">Send message</button>
                </form>
            @endif
        </section>
    </div>
</div>
@endsection
