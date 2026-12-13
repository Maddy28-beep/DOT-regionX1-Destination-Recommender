<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Admin\Concerns\ModalForms;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Establishment\EstablishmentDashboardController;
use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\Package;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\SouvenirCenter;
use App\Models\TourOperator;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;
use Illuminate\Support\Str;
use Illuminate\View\View;
use App\Support\Toast;

class AdminListingController extends Controller
{
    use ModalForms;

    private const TYPES = [
        'destinations' => ['model' => Destination::class, 'label' => 'Destinations', 'singular' => 'Destination'],
        'accommodations' => ['model' => Accommodation::class, 'label' => 'Accommodations', 'singular' => 'Accommodation'],
        'restaurants' => ['model' => Restaurant::class, 'label' => 'Restaurants', 'singular' => 'Restaurant'],
        'packages' => ['model' => Package::class, 'label' => 'Packages', 'singular' => 'Package'],
        'souvenir-centers' => ['model' => SouvenirCenter::class, 'label' => 'Souvenir Centers', 'singular' => 'Souvenir Center'],
        'tour-operators' => ['model' => TourOperator::class, 'label' => 'Tour Operators', 'singular' => 'Tour Operator'],
    ];

    public function index(Request $request, string $type): View
    {
        $config = $this->config($type);
        $model = $config['model'];

        $status = $request->get('status', 'active');

        $query = $model::with('region')->withCount('reviews');

        if ($status === 'active') {
            $query->whereNull('archived_at');
        } elseif ($status === 'archived') {
            $query->whereNotNull('archived_at');
        }

        if ($request->filled('q')) {
            \App\Support\SearchTerm::contains($query, 'name', (string) $request->string('q'));
        }

        $listings = $query->orderBy('name')->paginate(12)->withQueryString();

        /*
         * Counted across the whole type, not just this page or the current
         * status/search filter -- so whether "Elysia Wellness Spa" (three
         * real, separately addressed branches; see ExitSurveyController's
         * labelDistinctly() for the same problem on the traveller-facing
         * picker) reads as ambiguous doesn't flicker as an admin pages
         * through the table or switches the Active/Archived/All tabs.
         */
        $nameCounts = $model::query()->pluck('name')->countBy();

        return view('admin.listings.index', [
            'type' => $type,
            'config' => $config,
            'types' => self::TYPES,
            'listings' => $listings,
            'status' => $status,
            'nameCounts' => $nameCounts,
        ]);
    }

    public function create(Request $request, string $type): View|Response
    {
        $config = $this->config($type);

        return $this->modalView($request, 'admin.listings.form', 'admin.listings._form', [
            'type' => $type,
            'config' => $config,
            'listing' => new $config['model'],
            'regions' => Region::orderBy('name')->get(),
            'tourOperators' => $type === 'packages' ? TourOperator::orderBy('name')->get() : collect(),
        ]);
    }

    public function store(Request $request, string $type): RedirectResponse|JsonResponse
    {
        $config = $this->config($type);
        $data = $request->validate($this->rules($type), self::LINK_MESSAGES);
        $data = $this->withNormalisedStatus($this->withoutBlankRole($data));
        $data = \Illuminate\Support\Arr::except($this->withEncodedResortSettings($type, $data), ['room_types', 'inclusions']);

        $data['slug'] = \App\Support\ListingSlug::for($config['model'], $data['name']);

        foreach (['is_accredited', 'featured'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }

        $listing = $config['model']::create($data);
        $this->syncAmenities($request, $type, $listing);

        if ($type === 'packages' && $request->filled('inclusions')) {
            $this->syncInclusions($listing, $request->input('inclusions'));
        }

        if ($type === 'accommodations' && $request->filled('room_types')) {
            $this->syncRoomTypes($listing, $request->input('room_types'));
        }

        return $this->modalSaved($request, route('admin.listings.index', $type), Toast::success("{$config['singular']} created", "\"{$listing->name}\" has been added to the catalog.".$this->hoursNote($type, $listing)));
    }

    public function edit(Request $request, string $type, int $id): View|Response
    {
        $config = $this->config($type);
        $listing = $config['model']::with('region')->findOrFail($id);

        if ($type === 'packages') {
            $listing->load('inclusions');
        }

        if ($type === 'accommodations') {
            $listing->load('roomTypes');
        }

        return $this->modalView($request, 'admin.listings.form', 'admin.listings._form', [
            'type' => $type,
            'config' => $config,
            'listing' => $listing,
            'regions' => Region::orderBy('name')->get(),
            'tourOperators' => $type === 'packages' ? TourOperator::orderBy('name')->get() : collect(),
        ]);
    }

    public function update(Request $request, string $type, int $id): RedirectResponse|JsonResponse
    {
        $config = $this->config($type);
        $listing = $config['model']::findOrFail($id);

        $data = $request->validate($this->rules($type, $listing->id), self::LINK_MESSAGES);
        $data = $this->withNormalisedStatus($this->withoutBlankRole($data));
        $data = \Illuminate\Support\Arr::except($this->withEncodedResortSettings($type, $data), ['room_types', 'inclusions']);

        foreach (['is_accredited', 'featured'] as $flag) {
            if (array_key_exists($flag, $data)) {
                $data[$flag] = $request->boolean($flag);
            }
        }

        $listing->update($data);
        $this->syncAmenities($request, $type, $listing);
        $this->syncDietary($request, $type, $listing);

        if ($type === 'packages') {
            $this->syncInclusions($listing, (string) $request->input('inclusions'));
        }

        if ($type === 'accommodations') {
            $this->syncRoomTypes($listing, (string) $request->input('room_types'));
        }

        return $this->modalSaved($request, route('admin.listings.index', $type), Toast::success("{$config['singular']} updated", "Your changes to \"{$listing->name}\" have been saved.".$this->hoursNote($type, $listing)));
    }

    /** Verified dietary information of a restaurant, when the form carried it. Proof is required; the action is audited like every admin action. */
    private function syncDietary(Request $request, string $type, $listing): void
    {
        if ($type !== 'restaurants' || ! $request->boolean('dietary_form')) {
            return;
        }

        \App\Support\DietaryInformation::applyVerification($listing, \App\Support\DietaryInformation::validated($request, true, \App\Support\DietaryInformation::editable($listing)));
    }

    /** The ticked amenities (or, for a package, who it suits and what is on the trip), when the form carried them. */
    private function syncAmenities(Request $request, string $type, $listing): void
    {
        $kind = \App\Services\Admin\DataCompleteness::TYPES[$type]['kind'] ?? null;

        if (! $request->boolean('amenities_form') || ! $kind || ! \App\Support\Amenities::hasList($kind)) {
            return;
        }

        $request->validate([($kind === 'package' ? 'features' : 'amenities') => ['nullable', 'array']]);
        app(\App\Services\Amenities\AmenityStore::class)->sync($kind, $listing, (array) $request->input($kind === 'package' ? 'features' : 'amenities', []));
    }

    public function archive(string $type, int $id): RedirectResponse
    {
        $config = $this->config($type);
        $listing = $config['model']::findOrFail($id);
        $listing->archive();

        return back()->with(Toast::success("{$config['singular']} archived", "\"{$listing->name}\" is now hidden from the public catalog."));
    }

    public function unarchive(string $type, int $id): RedirectResponse
    {
        $config = $this->config($type);
        $listing = $config['model']::findOrFail($id);
        $listing->unarchive();

        return back()->with(Toast::success("{$config['singular']} restored", "\"{$listing->name}\" is publicly visible again."));
    }

    /**
     * Archive or restore many listings at once.
     *
     * These tables run to hundreds of rows; acting on them one at a time was
     * the only option before. Ids are validated against the requested type, so
     * a posted id from another listing type can't be archived through here.
     */
    public function bulk(Request $request, string $type): RedirectResponse
    {
        $config = $this->config($type);

        $data = $request->validate([
            'ids' => ['required', 'array'],
            'ids.*' => ['integer'],
            'action' => ['required', 'in:archive,unarchive'],
        ]);

        $listings = $config['model']::whereIn('id', $data['ids'])->get();

        foreach ($listings as $listing) {
            $data['action'] === 'archive' ? $listing->archive() : $listing->unarchive();
        }

        $verb = $data['action'] === 'archive' ? 'archived' : 'restored';
        $n = $listings->count();

        return back()->with(Toast::success('Bulk action complete', "{$n} ".Str::plural(strtolower($config['singular']), $n)." {$verb}."));
    }

    /**
     * The trip planner limits a visit by a destination's hours only when it can read them. Say so when it cannot,
     * so a typo like "8am to 5" is noticed now instead of silently putting no limit on the visit.
     */
    private function hoursNote(string $type, $listing): string
    {
        if ($type !== 'destinations' || blank($listing->hours)) {
            return '';
        }

        $readable = \App\Support\OpeningHours::windows($listing->hours) !== null
            || \App\Support\OpeningHours::windowsOn($listing->hours, now('Asia/Manila')) !== null;

        return $readable ? '' : ' Note: the trip planner cannot read these hours, so it will not limit visits by them. Use a form like "8:00 AM–5:00 PM" or "Mon–Sat 8:00 AM–5:00 PM".';
    }

    private function config(string $type): array
    {
        abort_unless(isset(self::TYPES[$type]), 404);

        return self::TYPES[$type];
    }

    private function syncInclusions(Package $package, string $inclusions): void
    {
        $package->inclusions()->delete();

        collect(explode("\n", $inclusions))
            ->map(fn ($line) => trim($line))
            ->filter()
            ->each(fn ($item) => $package->inclusions()->create(['item' => $item]));
    }

    /**
     * Parses one room type per line in "Name | Price Min | Price Max" format
     * (either price may be left blank, e.g. "Deluxe Suite | 3500 | 5000" or
     * "Standard Room |  | "), mirroring syncInclusions()'s one-per-line pattern.
     */
    private function syncRoomTypes(Accommodation $accommodation, string $roomTypes): void
    {
        $accommodation->roomTypes()->delete();

        collect(explode("\n", $roomTypes))
            ->map(fn ($line) => trim($line))
            ->filter()
            ->each(function ($line) use ($accommodation) {
                $parts = array_map('trim', explode('|', $line));
                $name = $parts[0] ?? '';

                if ($name === '') {
                    return;
                }

                $accommodation->roomTypes()->create([
                    'name' => $name,
                    'price_min' => isset($parts[1]) && is_numeric($parts[1]) ? $parts[1] : null,
                    'price_max' => isset($parts[2]) && is_numeric($parts[2]) ? $parts[2] : null,
                ]);
            });
    }

    /** A blank role means "leave it as it is" (the column is never null). */
    private function withoutBlankRole(array $data): array
    {
        if (array_key_exists('itinerary_role', $data) && blank($data['itinerary_role'])) {
            unset($data['itinerary_role']);
        }

        return $data;
    }

    /** Operating status is only tracked for the listing types an itinerary can contain. */
    private const STATUS_TYPES = ['destinations', 'accommodations', 'restaurants', 'souvenir-centers', 'souvenir_centers'];

    /** The four optional links shown as "Find them online". Empty clears the link. */
    private const LINK_RULES = [
        'website_url' => ['nullable', 'url:http,https', 'max:255'],
        'facebook_url' => ['nullable', 'url:http,https', 'max:255'],
        'instagram_url' => ['nullable', 'url:http,https', 'max:255'],
        'tiktok_url' => ['nullable', 'url:http,https', 'max:255'],
    ];

    private const LINK_MESSAGES = [
        'latitude.between' => 'That latitude is outside the Davao Region. Check the sign and that latitude and longitude are not swapped.',
        'longitude.between' => 'That longitude is outside the Davao Region. Check the sign and that latitude and longitude are not swapped.',
        'website_url.url' => 'Enter the full website address, starting with http:// or https://.',
        'facebook_url.url' => 'Enter the full Facebook address, starting with http:// or https://.',
        'instagram_url.url' => 'Enter the full Instagram address, starting with http:// or https://.',
        'tiktok_url.url' => 'Enter the full TikTok address, starting with http:// or https://.',
    ];

    private function rules(string $type, ?int $ignoreId = null): array
    {
        $rules = array_merge($this->baseRules($type, $ignoreId), self::LINK_RULES);

        return in_array($type, self::STATUS_TYPES, true)
            ? array_merge($rules, [
                'operating_status' => ['nullable', Rule::in(array_keys(Destination::OPERATING_STATUSES))],
                'closure_reason' => ['nullable', 'string', 'max:255'],
                'reopens_on' => ['nullable', 'date'],
            ])
            : $rules;
    }

    /** A place that is open (or closed for good) carries no reopening date or temporary-closure reason. */
    private function withNormalisedStatus(array $data): array
    {
        if (! array_key_exists('operating_status', $data)) {
            return $data;
        }

        $status = $data['operating_status'] ?: Destination::STATUS_OPEN;
        $data['operating_status'] = $status;

        if ($status === Destination::STATUS_OPEN) {
            $data['closure_reason'] = null;
            $data['reopens_on'] = null;
        } elseif ($status === Destination::STATUS_CLOSED) {
            $data['reopens_on'] = null;
        }

        return $data;
    }

    /**
     * An accommodation's resort settings arrive as checkboxes (an array, or nothing at all when every box is
     * cleared) and are stored as one delimited string. Absent means "none ticked", so an edit can clear them.
     */
    private function withEncodedResortSettings(string $type, array $data): array
    {
        if ($type === 'accommodations') {
            // Explicitly clearing the checkboxes is a manual decision, not an invitation to reseed defaults.
            $data['resort_settings'] = Accommodation::encodeResortSettings($data['resort_settings'] ?? []) ?? '';
        }

        return $data;
    }

    /** A rule for a box with one item per line: $problem names what is wrong with a line, or returns null. */
    private function eachLine(\Closure $problem): \Closure
    {
        return function ($attribute, $value, $fail) use ($problem) {
            foreach (array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $value)))) as $i => $line) {
                if ($what = $problem($line)) {
                    $fail('Line '.($i + 1).': '.$what);

                    return;
                }
            }
        };
    }

    private function baseRules(string $type, ?int $ignoreId = null): array
    {
        $common = [
            'name' => ['bail', 'required', 'string', 'max:150', fn ($attribute, $value, $fail) => Str::slug((string) $value) === '' ? $fail('The name needs at least one letter or number.') : null],
            'location' => ['nullable', 'string', 'max:255'],
            'region_id' => ['bail', 'nullable', 'integer', 'between:1,32767', 'exists:regions,id'],
            'description' => ['nullable', 'string', 'max:1000'],
            'is_accredited' => ['nullable', 'boolean'],
        ];

        // These columns are never empty: needed on a new listing, and never blanked on one that exists.
        $placed = [...($ignoreId === null ? [] : ['sometimes']), 'required', 'string', 'max:255'];

        return match ($type) {
            'destinations' => array_merge($common, [
                'location' => $placed,
                'itinerary_role' => ['nullable', Rule::in(array_keys(Destination::ITINERARY_ROLES))],
                'type' => ['nullable', 'string', 'max:80'],
                'price_tier' => ['nullable', 'string', 'max:20'],
                'entry_fee_min' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'entry_fee_max' => array_merge(['nullable', 'numeric', 'min:0', 'max:1000000'], request()->filled('entry_fee_min') ? ['gte:entry_fee_min'] : []),
                'distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
                'visit_duration' => ['nullable', 'string', 'max:50'],
                'best_time' => ['nullable', 'string', 'max:80'],
                'hours' => ['nullable', 'string', 'max:100'],
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
                'featured' => ['nullable', 'boolean'],
            ]),
            'accommodations' => array_merge($common, [
                'location' => $placed,
                'type' => ['nullable', 'string', 'max:80'],
                'dot_classification' => ['nullable', 'string', 'max:50'],
                'resort_settings' => ['nullable', 'array'],
                'resort_settings.*' => [Rule::in(Accommodation::RESORT_SETTINGS)],
                'price_tier' => ['nullable', 'string', 'max:20'],
                'price_per_night' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'price_per_day' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'check_in' => ['nullable', 'date_format:H:i'],
                'check_out' => ['nullable', 'date_format:H:i'],
                'distance_km' => ['nullable', 'numeric', 'min:0', 'max:9999'],
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
                'featured' => ['nullable', 'boolean'],
                'room_types' => ['bail', 'nullable', 'string', 'max:5000', $this->eachLine(function (string $line) {
                    $parts = array_map('trim', explode('|', $line));
                    foreach ([1, 2] as $i) {
                        if (filled($parts[$i] ?? null) && (! is_numeric($parts[$i]) || $parts[$i] < 0 || $parts[$i] > 1000000)) {
                            return 'a price must be a plain number, for example "Deluxe Suite | 3500 | 5000".';
                        }
                    }

                    return $parts[0] === '' ? 'the room needs a name.' : (mb_strlen($parts[0]) > 100 ? 'keep the room name to 100 characters.' : null);
                })],
            ]),
            'restaurants' => array_merge($common, [
                'location' => ['required', 'string', 'max:255'],
                'cuisine_type' => ['nullable', 'string', 'max:80'],
                'price_tier' => ['nullable', 'string', 'max:20'],
                'opening_hours' => ['nullable', 'string', 'max:100'],
                // A restaurant may list two numbers; its column holds 80 characters.
                'contact_number' => ['nullable', 'string', 'max:80'],
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
            ]),
            'packages' => array_merge($common, [
                'duration_label' => ['nullable', 'string', 'max:50'],
                'duration_days' => ['nullable', 'integer', 'min:1', 'max:60'],
                'price_per_pax' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
                'price_tier' => ['nullable', 'string', 'max:20'],
                'type' => ['nullable', 'string', 'max:80'],
                'provider_name' => ['nullable', 'string', 'max:150'],
                'tour_operator_id' => ['bail', 'nullable', 'integer', 'exists:tour_operators,id'],
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
                'featured' => ['nullable', 'boolean'],
                'difficulty' => ['nullable', Rule::in(array_keys(\App\Support\Amenities::DIFFICULTY))],
                'accessibility_note' => ['nullable', 'string', 'max:300'],
                'inclusions' => ['bail', 'nullable', 'string', 'max:5000', $this->eachLine(fn (string $line) => mb_strlen($line) > 150 ? 'keep it to 150 characters.' : null)],
            ]),
            'souvenir-centers' => array_merge($common, [
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
            ]),
            'tour-operators' => array_merge($common, [
                'specialization' => ['nullable', 'string', 'max:80'],
                'price_tier' => ['nullable', 'string', 'max:20'],
                'contact_number' => ['nullable', 'string', 'max:20'],
                'latitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lat'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lat'][1]],
                'longitude' => ['nullable', 'numeric', 'between:'.EstablishmentDashboardController::REGION_BOUNDS['lng'][0].','.EstablishmentDashboardController::REGION_BOUNDS['lng'][1]],
            ]),
            default => $common,
        };
    }
}
