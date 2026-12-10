<div class="home-discovery-stats">
    <div class="stats">
        <div class="stats-strip">
            <div class="stat-item">
                <span class="stat-icon"><x-icon name="map-pin" /></span>
                <div class="stat-num" data-count-up>{{ $stats['destinations'] }}</div>
                <div class="stat-label">Destinations</div>
            </div>
            <div class="stat-item">
                <span class="stat-icon"><x-icon name="map" /></span>
                <div class="stat-num" data-count-up>{{ $stats['regions'] }}</div>
                <div class="stat-label" title="Davao City and five provinces; Samal is grouped with Davao del Norte.">Areas covered</div>
            </div>
            <div class="stat-item">
                <span class="stat-icon"><x-icon name="utensils" /></span>
                <div class="stat-num" data-count-up>{{ $stats['restaurants'] }}</div>
                <div class="stat-label">Restaurants</div>
            </div>
            <div class="stat-item">
                <span class="stat-icon"><x-icon name="building" /></span>
                <div class="stat-num" data-count-up>{{ $stats['accommodations'] }}</div>
                <div class="stat-label">Accommodations</div>
            </div>
            {{-- Only show a rating when the catalogue has real ratings. --}}
            @if ($stats['avg_rating'])
                <div class="stat-item stat-item--rating">
                    <div class="stat-num" data-count-up>{{ number_format($stats['avg_rating'], 1) }}</div>
                    <div class="stat-label">Traveler Rating</div>
                </div>
            @endif
        </div>
        @if ($stats['demo_mode'] && ($stats['destinations_demo'] > 0 || $stats['restaurants_demo'] > 0))
            {{-- Counted live, never typed in: the totals above include the simulated records while demonstration mode is on. --}}
            <p class="stats-demo-note" role="note" style="margin:8px auto 0;max-width:760px;text-align:center;font-size:.8rem;line-height:1.4;color:#5c3d00;background:#fff4d6;border:1px solid #e6c36a;border-radius:8px;padding:6px 10px;">
                Demonstration mode: these totals include {{ number_format($stats['destinations_demo']) }} simulated destinations and
                {{ number_format($stats['restaurants_demo']) }} simulated restaurants made for academic demonstration and testing
                ({{ number_format($stats['destinations'] - $stats['destinations_demo']) }} destinations and
                {{ number_format($stats['restaurants'] - $stats['restaurants_demo']) }} restaurants are real records).
            </p>
        @endif
    </div>
</div>
