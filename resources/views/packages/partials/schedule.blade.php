{{--
    A package's days, with the timed stops when there are any (PackageTimeline) and the provider's own title and text when there are not.

    $package, $timeline: day_number => rows
--}}
@use('App\Services\Packages\PackageTimeline')
<div class="side-card pkg-schedule" id="schedule">
    <h3 class="mt-0">Day-by-Day Itinerary</h3>
    @foreach ($package->itineraryDays as $day)
        @php $rows = $timeline[$day->day_number] ?? []; @endphp
        <section class="pkg-day">
            <h4 class="pkg-day__title"><span>Day {{ $day->day_number }}</span> {{ $day->title }}</h4>
            @if ($day->description)<p class="pkg-day__text">{{ $day->description }}</p>@endif
            @if ($rows !== [])
                <ol class="pkg-stops">
                    @foreach ($rows as $row)
                        @if ($row['kind'] === 'travel')
                            <li class="pkg-stop pkg-stop--travel"><span class="pkg-stop__time"></span><p><x-icon name="route" aria-hidden="true" /> About {{ $row['travel_min_minutes'] === $row['travel_max_minutes'] ? $row['travel_max_minutes'] : $row['travel_min_minutes'].'–'.$row['travel_max_minutes'] }} min &middot; {{ rtrim(rtrim(number_format($row['distance_km'], 1), '0'), '.') }} km</p></li>
                        @else
                            @php
                                $stop = $row['stop'];
                                $place = $row['kind'] === 'baseline' ? null : $stop->place();
                                $photo = $place?->coverPhoto();
                                $photo = $photo && ! $photo->isIllustration() ? $photo : null;
                                $icon = ['baseline' => 'map-pin', 'departure' => 'map-pin', 'meal' => 'utensils', 'overnight' => 'moon'][$row['kind']] ?? 'compass';
                            @endphp
                            <li class="pkg-stop pkg-stop--{{ $row['kind'] }}">
                                <span class="pkg-stop__time"><strong>{{ PackageTimeline::clock($row['starts_at']) }}</strong>@if ($row['ends_at'] && $row['kind'] !== 'baseline')<small>to {{ PackageTimeline::clock($row['ends_at']) }}</small>@endif</span>
                                <div class="pkg-stop__body">
                                    @if ($photo)
                                        <img src="{{ $photo->cardUrl() }}" alt="" width="72" height="72" loading="lazy" decoding="async">
                                    @else
                                        <span class="pkg-stop__icon"><x-icon :name="$icon" aria-hidden="true" /></span>
                                    @endif
                                    <div>
                                        <strong class="pkg-stop__name">{{ $row['title'] }}</strong>
                                        @if ($place)<a href="{{ $stop->placeUrl() }}">{{ $place->displayName() }}</a>@endif
                                        @if ($row['note'])<small>{{ $row['note'] }}</small>@endif
                                    </div>
                                </div>
                            </li>
                        @endif
                    @endforeach
                </ol>
            @endif
        </section>
    @endforeach
    @if ($package->hasTimedStops())
        <p class="pkg-schedule__note"><x-icon name="info" aria-hidden="true" /> Times are estimates. The places are stops along the way; they are not the ones selling this package.</p>
    @endif
</div>
