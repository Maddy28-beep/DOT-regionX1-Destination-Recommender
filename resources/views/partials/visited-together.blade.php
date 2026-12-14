{{-- Places the Apriori rules pair with this one. Shown on opening the page, with no filter to apply; hidden when no rule exists. --}}
@php $visitedTogether = \App\Support\VisitedTogether::for($place); @endphp
@if ($visitedTogether->isNotEmpty())
    <div class="section-tight detail-related visited-together">
        <div class="section-head">
            <div>
                <h2 class="detail-related__title">Frequently visited together</h2>
                <p class="visited-together__intro">Places that often appear in the same trips as {{ \App\Support\SampleData::displayName($place->name) }}.</p>
            </div>
        </div>
        <div class="{{ $grid ?? 'card-grid' }}">
            @foreach ($visitedTogether as $rule)
                <div class="visited-together__item">
                    @include('partials.listing-poster-card', ['listing' => $rule['listing']])
                    <p class="visited-together__why">{{ round($rule['confidence'] * 100) }}% of the trips to this place also included it ({{ $rule['co_count'] }} trips)</p>
                </div>
            @endforeach
        </div>
        @unless (\App\Support\DemoPresentation::hidesLabels())
            <p class="visited-together__intro">Based on exit surveys and trip records, which may include simulated demonstration trips.</p>
        @endunless
    </div>
@endif
