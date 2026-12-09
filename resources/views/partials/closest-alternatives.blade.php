{{--
    Shown in place of the empty state when the visitor's filters match nothing but the closest alternatives exist.
    $closest  from App\Support\ClosestAlternatives::find(): items (listings), dropped (filter groups given up), ignored_everything.
    The notice names what was set aside, so a visitor never mistakes these for matches of what they asked for.
--}}
<div class="closest-alternatives" id="closest-alternatives">
    <div class="itin-notice closest-alternatives__notice" role="note" style="margin:0 0 16px; padding:12px 16px; border-radius:12px; background:#fff7e6; border:1px solid #f0c36d;">
        <strong>Nothing matches everything you chose.</strong>
        @if ($closest['ignored_everything'])
            Nothing matched your search, so these are the top-rated available places instead &mdash; they do not match what you typed.
        @else
            These are the closest available. They do not match your {{ collect($closest['dropped'])->implode(', ') }}.
        @endif
        <a href="{{ url()->current() }}">Clear all filters</a>
    </div>
    <div class="card-grid">
        @foreach ($closest['items'] as $closestItem)
            @include('partials.listing-poster-card', ['listing' => $closestItem])
        @endforeach
    </div>
</div>
