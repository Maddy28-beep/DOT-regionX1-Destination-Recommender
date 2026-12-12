{{-- Closest available cards when no exact matches exist. The duplicate notice is intentionally omitted. --}}
<div class="closest-alternatives" id="closest-alternatives">
    <div class="card-grid">
        @foreach ($closest['items'] as $closestItem)
            @include('partials.listing-poster-card', ['listing' => $closestItem])
        @endforeach
    </div>
</div>
