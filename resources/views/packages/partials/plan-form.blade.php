{{-- The date and the number of people, with the total as they are chosen, then the trip itself. $package --}}
@php
    $tomorrow = now('Asia/Manila')->addDay()->toDateString();
    $people = (int) old('people', $package->groupMin());
@endphp
<form method="POST" action="{{ route('packages.plan-with', $package) }}" class="pkg-plan" id="plan-package" data-package-plan data-price="{{ (float) $package->price_per_pax }}">
    @csrf
    <div class="pkg-plan__field">
        <label for="pkg-date">When do you want to go?</label>
        <input type="date" id="pkg-date" name="start_date" required min="{{ $tomorrow }}" max="{{ now('Asia/Manila')->addYear()->toDateString() }}" value="{{ old('start_date') }}" @error('start_date') aria-invalid="true" aria-describedby="pkg-date-error" @enderror>
        @error('start_date')<p class="pkg-plan__error" id="pkg-date-error">{{ $message }}</p>@enderror
    </div>
    <div class="pkg-plan__field">
        <label for="pkg-people">How many people?</label>
        <div class="pkg-plan__stepper">
            <button type="button" data-step="-1" aria-label="One person fewer" hidden><x-icon name="minus" aria-hidden="true" /></button>
            <input type="number" id="pkg-people" name="people" required inputmode="numeric" min="{{ $package->groupMin() }}" max="{{ $package->groupMax() }}" value="{{ $people }}" aria-describedby="pkg-people-hint">
            <button type="button" data-step="1" aria-label="One person more" hidden><x-icon name="plus" aria-hidden="true" /></button>
        </div>
        <p class="pkg-plan__hint" id="pkg-people-hint">{{ $package->groupMin() }} to {{ $package->groupMax() }} people</p>
        @error('people')<p class="pkg-plan__error">{{ $message }}</p>@enderror
    </div>
    @if ($package->price_per_pax)
        <p class="pkg-plan__total" role="status">
            <span>Total <small data-package-sum>&#8369;{{ number_format($package->price_per_pax) }} &times; {{ $people }}</small></span>
            <strong data-package-total>&#8369;{{ number_format($package->price_per_pax * $people) }}</strong>
        </p>
    @endif
    <button type="submit" class="visit-card__go"><x-icon name="compass" /> Plan with this Package</button>
    <p class="visit-card__hint">This makes your day-by-day plan. It is not a booking and nothing is paid here.</p>
</form>
