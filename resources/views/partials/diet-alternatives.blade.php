{{--
    Restaurants near a meal that NO restaurant could be confirmed for: listed apart from the plan, never as matches, each with what is and
    is not known about the traveller's restrictions. Expects $item (an itinerary item with diet_alternatives).
--}}
@php $alternatives = (array) ($item->diet_alternatives ?? []); @endphp
@if ($alternatives !== [])
    <details class="diet-alternatives" style="margin:8px 0 0; padding:10px 12px; border-radius:10px; background:#fff7e6; border:1px solid #f0c36d;">
        <summary style="cursor:pointer; font-weight:600;">Nearby restaurants, not confirmed for your restrictions ({{ count($alternatives) }})</summary>
        <p style="margin:8px 0; color:#7a4b00;"><strong>Warning:</strong> these are not confirmed matches. Their ability to accommodate your food restrictions has not been confirmed, and we cannot guarantee allergy safety. Contact the establishment directly before you go.</p>
        <ul style="list-style:none; padding:0; margin:0;">
            @foreach ($alternatives as $alternative)
                <li style="margin:8px 0; padding-top:8px; border-top:1px solid #f0d9a8;">
                    @if (! empty($alternative['slug']))
                        <a href="{{ route('restaurants.show', $alternative['slug']) }}"><strong>{{ $alternative['name'] }}</strong></a>
                    @else
                        <strong>{{ $alternative['name'] }}</strong>
                    @endif
                    <span style="color:#555;">{{ ($alternative['km'] ?? 0) > 0 ? '· about '.$alternative['km'].' km away' : '' }}</span>
                    <div style="margin-top:4px; display:flex; flex-wrap:wrap; gap:6px;">
                        @foreach ($alternative['items'] as $dietary)
                            @php
                                $supported = $dietary['state'] === 'supported';
                                $word = $supported
                                    ? 'supported ('.($dietary['basis'] === 'declared' ? 'declared by the restaurant, not verified' : ($dietary['basis'] === 'demonstration' ? (\App\Support\DemoPresentation::hidesLabels() ? 'please confirm with the restaurant' : 'demonstration data, not real') : 'verified')).')'
                                    : 'not confirmed';
                            @endphp
                            <span class="diet-chip" style="padding:2px 9px; border-radius:99px; font-size:.82rem; border:1px solid {{ $supported ? '#9cc79c' : '#c9c9c9' }}; background:{{ $supported ? '#eef6ee' : '#f3f3f3' }};">
                                {{ $dietary['label'] }}: {{ $word }}
                            </span>
                        @endforeach
                    </div>
                </li>
            @endforeach
        </ul>
    </details>
@endif
