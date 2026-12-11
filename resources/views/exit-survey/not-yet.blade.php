@extends('layouts.app')

@section('title', 'Exit Survey — ExploreDVO')

{{--
    Shown instead of the exit survey while the trip planned in this browser has not reached its last day
    (App\Support\ExitSurveyWindow). The survey records real visits for DOT, so it waits for the trip.
--}}
@section('content')
<div class="section-tight">
    <div class="container" style="max-width:640px;">
        <div class="survey-not-yet" role="status" data-survey-not-yet>
            <img src="{{ asset('images/davo-survey-v2.webp') }}" alt="" width="112" height="135" loading="lazy">
            <h1>Your trip has not ended yet</h1>
            <p>The exit survey asks where you actually went, so it opens on the last day of your trip.</p>
            @if ($opensOn)
                <p class="survey-not-yet__date">
                    <span>Come back from</span>
                    <strong>{{ \App\Support\ExitSurveyWindow::label($opensOn) }}</strong>
                </p>
            @endif
            <div class="survey-not-yet__actions">
                <a href="{{ route('plan.itinerary') }}" class="btn btn-primary">Back to my itinerary</a>
                <a href="{{ route('destinations.index') }}" class="btn btn-outline">Browse destinations</a>
            </div>
        </div>
    </div>
</div>
<style>
    .survey-not-yet { display: grid; justify-items: center; gap: 10px; margin: 24px 0 40px; padding: 28px 24px; border: 1px solid var(--border); border-radius: 18px; background: #fff; text-align: center; }
    .survey-not-yet img { width: 112px; height: auto; }
    .survey-not-yet h1 { margin: 4px 0 0; font-size: 1.45rem; color: var(--primary-dark); }
    .survey-not-yet p { margin: 0; max-width: 46ch; color: var(--muted); line-height: 1.55; }
    .survey-not-yet__date { display: grid; gap: 2px; margin-top: 6px !important; padding: 12px 18px; border-radius: 12px; background: #edf6f0; color: var(--primary-dark) !important; }
    .survey-not-yet__date strong { font-size: 1.05rem; }
    .survey-not-yet__actions { display: flex; flex-wrap: wrap; justify-content: center; gap: 10px; margin-top: 8px; }
    .survey-not-yet__actions .btn { min-height: 44px; }
    @media (max-width: 480px) { .survey-not-yet__actions .btn { flex: 1 1 100%; } }
</style>
@endsection
