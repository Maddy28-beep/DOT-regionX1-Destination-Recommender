<?php

namespace App\Http\Controllers;

use App\Support\BudgetRanges;
use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\Event;
use App\Models\Package;
use App\Models\PostcardSlide;
use App\Models\Region;
use App\Models\Restaurant;
use App\Models\SouvenirCenter;
use App\Models\TourOperator;
use Illuminate\View\View;

class HomeController extends Controller
{
    /** Reviews the visible destinations must have in total before the landing page shows an average rating. */
    public const MIN_REVIEWS_FOR_RATING_STAT = 10;

    /**
     * Footage for the hero, when any has been supplied.
     *
     * Drop a file at public/video/hero.mp4 (optionally hero.webm alongside it)
     * and the landing page starts using it. Nothing is committed to the
     * repository: video belongs in storage or a CDN, not in git, and the
     * illustrated hero remains the fallback so the page is complete without it.
     *
     * hero-poster.jpg is the clip's own first frame, used as the hero's
     * background rather than as a <video poster>. The video cannot paint until
     * it has decoded, and whatever sits behind it in the meantime is visible
     * on every load -- a colour there reads as the page showing something
     * else first. The first frame reads as the video simply not having
     * started yet, because that is exactly what it is.
     *
     * It must be genuine Davao Region footage that DOT or the project owns.
     * Stock coastline standing in for the region on a government tourism site
     * is the same misrepresentation as a stock photo on a named listing.
     *
     * @return array{mp4: string, webm: ?string, poster: ?string}|null
     */
    private function heroVideo(): ?array
    {
        $dir = rtrim((string) config('hero.video_directory'), '/\\');

        if (! file_exists($dir.'/hero.mp4')) {
            return null;
        }

        return [
            'mp4' => asset('video/hero.mp4'),
            'webm' => file_exists($dir.'/hero.webm') ? asset('video/hero.webm') : null,
            'poster' => file_exists($dir.'/hero-poster.jpg') ? asset('video/hero-poster.jpg') : null,
        ];
    }


    /**
     * Provincial capitals, used only for a region whose own listings carry no
     * coordinates. Mirrors ContentBasedRecommendationService::REGION_FALLBACK_CENTRE
     * -- duplicated rather than shared because the recommender's copy exists to
     * keep a distance gate honest, while this one only has to put a pin roughly
     * in the right province. Tying the two together would couple a presentation
     * detail to a scoring decision.
     */
    private const REGION_FALLBACK_CENTRE = [
        'Davao del Norte' => ['lat' => 7.4471, 'lng' => 125.8095],   // Tagum City
        'Davao de Oro' => ['lat' => 7.6022, 'lng' => 125.9688],       // Nabunturan
        'Davao Occidental' => ['lat' => 6.4144, 'lng' => 125.6109],   // Malita
    ];

    /**
     * Markers for the About-the-Region map: one per region, with what is
     * actually accredited there.
     *
     * The centre is averaged from that region's own mapped destinations where
     * any exist, and falls back to the provincial capital otherwise. Only 8 of
     * 25 destinations carry coordinates today, so three regions are still on the
     * fallback -- flagged as approximate rather than presented as exact, and
     * each region that gains a mapped destination stops needing it.
     *
     * Counts cover every listing type, not destinations alone: Davao de Oro and
     * Davao Occidental hold no destinations at all, and a pin reading "0" would
     * misrepresent a province that has 25 and 1 accredited establishments
     * respectively. For the same reason a type is linked only when it has
     * something to show -- an empty filtered index is a dead end.
     *
     * @param  \Illuminate\Support\Collection<int, Region>  $regions
     * @return array<int, array<string, mixed>>
     */
    private function regionMap($regions): array
    {
        $types = [
            ['label' => 'Destinations', 'model' => Destination::class, 'route' => 'destinations.index'],
            ['label' => 'Accommodations', 'model' => Accommodation::class, 'route' => 'accommodations.index'],
            ['label' => 'Restaurants', 'model' => Restaurant::class, 'route' => 'restaurants.index'],
            ['label' => 'Packages', 'model' => Package::class, 'route' => 'packages.index'],
            ['label' => 'Souvenir Centers', 'model' => SouvenirCenter::class, 'route' => 'souvenir-centers.index'],
            ['label' => 'Tour Operators', 'model' => TourOperator::class, 'route' => 'tour-operators.index'],
        ];

        return $regions->map(function (Region $region) use ($types) {
            $mapped = Destination::where('region_id', $region->id)
                ->whereNotNull('latitude')->whereNotNull('longitude')
                ->get(['latitude', 'longitude']);

            if ($mapped->isNotEmpty()) {
                $lat = (float) $mapped->avg('latitude');
                $lng = (float) $mapped->avg('longitude');
                $approximate = false;
            } elseif ($fallback = self::REGION_FALLBACK_CENTRE[$region->name] ?? null) {
                $lat = $fallback['lat'];
                $lng = $fallback['lng'];
                $approximate = true;
            } else {
                return null;   // nowhere to put a pin; drop it rather than guess
            }

            $links = [];
            $total = 0;
            foreach ($types as $type) {
                $count = $type['model']::publiclyVisible()->where('region_id', $region->id)->count();
                $total += $count;
                if ($count > 0) {
                    $links[] = [
                        'label' => $type['label'],
                        'count' => $count,
                        'url' => route($type['route'], ['region_id' => $region->id]),
                    ];
                }
            }

            return [
                'name' => $region->name,
                'lat' => $lat,
                'lng' => $lng,
                'approximate' => $approximate,
                'total' => $total,
                'links' => $links,
            ];
        })->filter()->values()->all();
    }

    public function index(): View
    {
        /*
         * Weighted rather than raw: ordering on `rating` alone read the 17
         * accredited listings imported without reviews as nought-star places
         * and pinned them below all eight hand-written ones, so no genuinely
         * DOT-accredited establishment could ever reach the landing page. See
         * RanksByRating.
         */
        $destinations = Destination::publiclyVisible()->with('region', 'tags', 'photos')
            ->orderByDesc('featured')
            ->orderByWeightedRating()
            ->take(8)
            ->get();

        $packages = Package::publiclyVisible()->with(['region', 'photos', 'tourOperator', ...Package::WITH_STOPS])
            ->orderByDesc('featured')
            ->orderByWeightedRating()
            ->take(3)
            ->get();

        $sample = app(\App\Support\SampleData::class);
        // Match the catalogues visitors can actually browse; their sample badges remain unchanged.
        $countable = fn ($model) => $model::publiclyVisible()->get(['id', 'name', 'region_id']);
        // Destinations and restaurants also carry is_demonstration: in demonstration mode the counts include the simulated records
        // (the global scope lets them through) and the page says how many of them are simulated.
        $countedDestinations = Destination::publiclyVisible()->get(['id', 'name', 'region_id', 'is_demonstration']);
        $countedRestaurants = Restaurant::publiclyVisible()->get(['id', 'name', 'region_id', 'is_demonstration']);
        $countedAccommodations = $countable(Accommodation::class);
        $coveredRegionIds = $countedDestinations->pluck('region_id')->merge($countedAccommodations->pluck('region_id'))
            ->merge($countedRestaurants->pluck('region_id'));
        foreach ([Package::class, SouvenirCenter::class, TourOperator::class] as $model) {
            $coveredRegionIds = $coveredRegionIds->merge($countable($model)->pluck('region_id'));
        }

        // Samal remains a separate search option, but belongs to Davao del Norte for coverage.
        $coverageAreas = ['Davao City', 'Davao del Norte', 'Davao del Sur', 'Davao de Oro', 'Davao Oriental', 'Davao Occidental'];
        $coveredAreas = Region::whereIn('id', $coveredRegionIds->filter()->unique())->pluck('name')
            ->map(fn ($name) => $name === 'Island Garden City of Samal' ? 'Davao del Norte' : $name)
            ->filter(fn ($name) => in_array($name, $coverageAreas, true))->unique();
        $isSample = fn ($listing) => $sample->isSample($listing) || preg_match('/\[sample\]|^sample\b/i', $listing->name);
        $stats = [
            'destinations' => $countedDestinations->count(),
            'destinations_sample' => $countedDestinations->filter($isSample)->count(),
            'destinations_demo' => $countedDestinations->where('is_demonstration', true)->count(),
            'restaurants' => $countedRestaurants->count(),
            'restaurants_demo' => $countedRestaurants->where('is_demonstration', true)->count(),
            'demo_mode' => (bool) config('food_restrictions.demo_mode'),
            'regions' => $coveredAreas->count(),
            'accommodations' => $countedAccommodations->count(),
            'accommodations_sample' => $countedAccommodations->filter($isSample)->count(),
            /*
             * Averaged over destinations that actually carry reviews. Most of
             * the accreditation import landed with rating 0 and no reviews, so
             * averaging the whole catalogue counted "nobody has rated this
             * yet" as a zero-star verdict and advertised the region at 1.5 out
             * of 5 on the landing page -- eight genuinely well-rated places
             * (~4.5) dragged under by seventeen unrated ones.
             */
            // And only once there are enough reviews behind it: one 5-star review made the landing page boast
            // "5.0 Traveler Rating". Below the threshold the stat stands down, like the other "nothing real to
            // show" cases above.
            'avg_rating' => (int) Destination::publiclyVisible()->sum('review_count') >= self::MIN_REVIEWS_FOR_RATING_STAT
                ? round((float) Destination::publiclyVisible()->where('review_count', '>', 0)->avg('rating'), 1)
                : null,
        ];

        // Drives the About-the-Region pills, so each one links through to that
        // area's listings instead of being decorative text.
        $regions = Region::orderBy('name')->get();

        $heroVideo = $this->heroVideo();

        // Reused rather than retyped, so the hero search's Interest options
        // and the Plan Your Trip survey's activity checklist can't drift
        // apart the way two independently-maintained copies of the same
        // list eventually do.
        $interestOptions = ExitSurveyController::ACTIVITIES;

        // What the hero search's Dining tab can narrow by: a cuisine some restaurant on the site actually has, so
        // a choice never leads to an empty page.
        $cuisineTypes = Restaurant::publiclyVisible()->whereNotNull('cuisine_type')->distinct()->orderBy('cuisine_type')->pluck('cuisine_type');

        // The Budget dropdown of each tab: only the peso ranges that still hold a listing (BudgetRanges).
        $budgetOptions = $this->budgetOptions();
        $budgetBasis = ['destinations' => 'entry fee', 'accommodations' => 'per night', 'restaurants' => 'price level', 'packages' => 'total price'];
        $mealOptions = collect(\App\Support\MealTimes::MEALS)->map(fn ($meal) => $meal[0])->all();
        $stayModes = \App\Http\Controllers\SearchController::STAY_MODES;

        $upcomingEvents = Event::published()->upcoming()->chronological()->take(3)->get();

        $postcardSlides = PostcardSlide::active()->ordered()->get();

        // "Deals in Davao Region": the live promo of each visible stay, newest first. Left out of the page when there are none.
        $dealStays = \App\Models\Accommodation::publiclyVisible()
            ->with('photos')
            ->whereIn('id', \App\Models\Promotion::listingIdsWithDeal('accommodation'))
            ->get(['id', 'slug', 'name', 'location'])->keyBy('id');
        $deals = \App\Models\Promotion::active()->where('listing_kind', 'accommodation')->whereIn('listing_id', $dealStays->keys())
            ->latest('id')->get()->unique('listing_id')->take(6)
            ->each(fn ($promotion) => $promotion->setRelation('stay', $dealStays[$promotion->listing_id]))->values();

        return view('welcome', compact('destinations', 'packages', 'stats', 'regions', 'heroVideo', 'interestOptions', 'cuisineTypes', 'budgetOptions', 'budgetBasis', 'mealOptions', 'stayModes', 'upcomingEvents', 'postcardSlides', 'deals'))
            ->with('regionMap', $this->regionMap($regions));
    }
    /**
     * The Budget dropdown's choices for each tab that has one. A peso range is offered only while some visible
     * listing falls in it (and Custom budget always), so a choice never leads to an empty page.
     *
     * @return array<string, array<string, string>>
     */
    private function budgetOptions(): array
    {
        $options = [];

        foreach ([
            'destinations' => fn () => Destination::publiclyVisible()->whereNotNull('entry_fee_max'),
            'accommodations' => fn () => Accommodation::publiclyVisible()->whereNotNull('price_per_night'),
            'packages' => fn () => Package::publiclyVisible()->whereNotNull('price_per_pax'),
        ] as $purpose => $base) {
            $config = BudgetRanges::for($purpose);
            $options[$purpose] = ['' => 'Flexible'];

            foreach ($config['brackets'] as [$key, $label, $min, $max]) {
                $query = $base();
                match ($purpose) {
                    'destinations' => $query
                        ->when($max !== null, fn ($q) => $q->where('entry_fee_min', '<=', $max))
                        ->when($min !== null, fn ($q) => $q->where('entry_fee_max', '>=', $min)),
                    default => $query
                        ->when($min !== null, fn ($q) => $q->where($purpose === 'packages' ? 'price_per_pax' : 'price_per_night', '>=', $min))
                        ->when($max !== null, fn ($q) => $q->where($purpose === 'packages' ? 'price_per_pax' : 'price_per_night', '<=', $max)),
                };
                if ($query->exists()) {
                    $options[$purpose][$key] = $label;
                }
            }
            $options[$purpose][BudgetRanges::CUSTOM] = 'Custom budget';
        }

        // Dining records a price level, not an amount: offer the levels some restaurant carries.
        $levels = Restaurant::publiclyVisible()->whereNotNull('price_tier')->distinct()->pluck('price_tier')->all();
        $options['restaurants'] = ['' => 'Flexible'];
        foreach (BudgetRanges::DINING_LEVELS as $value => $label) {
            if (in_array($value, $levels, true)) {
                $options['restaurants']['level:'.$value] = $label;
            }
        }

        return $options;
    }
}
