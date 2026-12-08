{{-- The town (pin) and, when the listing has one, its rating, on an itinerary card. Parts with no data are left out. --}}
@if (filled($placeTown) || $placeRating)
    <p class="tl-card__meta tl-card__stay-facts">
        @if (filled($placeTown))<x-icon name="map-pin" /> {{ $placeTown }}@endif
        @if (filled($placeTown) && $placeRating) &middot; @endif
        @if ($placeRating)<span class="tl-card__rating"><x-icon name="star" /> {{ $placeRating }}@if ($placeReviews > 0) ({{ number_format($placeReviews) }} {{ \Illuminate\Support\Str::plural('review', $placeReviews) }})@endif</span>@endif
    </p>
@endif
