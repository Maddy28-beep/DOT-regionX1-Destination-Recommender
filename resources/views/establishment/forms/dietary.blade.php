{{-- Dietary information of a restaurant. Expects $establishment, $listing, $current, $staged, $description. Declared here, reviewed by DOT before it is shown. --}}
<form method="POST" action="{{ route('establishment.listing.update') }}">
    @csrf
    @method('PUT')
    <input type="hidden" name="section" value="dietary">

    @include('partials.dietary-fields', ['mode' => 'declare', 'current' => $current, 'staged' => $staged, 'description' => $description])

    <div class="util-row">
        <a href="{{ route('establishment.listing.edit') }}" class="btn btn-ghost" data-modal-close>Cancel</a>
        <button type="submit" class="btn btn-primary">Save dietary information</button>
    </div>
</form>
