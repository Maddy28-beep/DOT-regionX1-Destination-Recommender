<?php

namespace App\Support;

use App\Models\Destination;
use App\Models\TouristHealthProfile;
use App\Models\TouristPreference;

/**
 * What the optional Health & access answers mean for a plan. One place, so the ranking, the schedule and the
 * itinerary's "Planned around" card can never disagree.
 *
 * Only answers given with consent count (the consent box on the trip form): without it the health profile is not
 * stored at all (TripPlannerController::saveHealthProfile). The free-text "access" note (accessibility_notes) is not
 * health data and needs no consent; on its own it asks for step-free access, as it always has.
 *
 * Each condition asks for the amenities that help with it. A place that has one of them fits; one that has none fits
 * a little (we do not know it cannot accommodate you, only that nothing is recorded). For the conditions where
 * exertion is a risk, a strenuous place (a hike, a zipline, a peak, surfing) does not fit at all, unless the
 * traveller picked Hiking & Trekking themselves.
 */
final class HealthNeeds
{
    /** Amenity tags (Destination tags, kind "amenity") that help with each condition. */
    public const HELPFUL_AMENITIES = [
        'mobility' => ['Accessibility Ramp', 'Elevator', 'Accessible restroom'],
        'senior' => ['Accessibility Ramp', 'Elevator', 'Accessible restroom', 'First aid on site'],
        'cardiac' => ['First aid on site'],
        'respiratory' => ['First aid on site'],
        'pregnancy' => ['First aid on site', 'Restroom', 'Accessible restroom'],
        'vision' => ['Guided Tours', 'Information desk'],
        'hearing' => ['Guided Tours', 'Information desk'],
        'child' => ['Playgrounds', 'Restroom', 'First aid on site'],
    ];

    /** Conditions for which hard physical activity is a risk: strenuous places are kept out of the way. */
    public const AVOID_STRENUOUS = ['mobility', 'senior', 'cardiac', 'respiratory', 'pregnancy'];

    /** Conditions for which the days are lighter: less time on the road each day (ItineraryScheduleBuilder). */
    public const GENTLER_PACE = ['mobility', 'senior', 'cardiac', 'respiratory', 'pregnancy'];

    /** Share of the usual daily driving time a gentler pace allows. */
    public const GENTLER_DRIVE_SHARE = 0.75;

    /** How well a place fits a need when nothing helpful is recorded for it (the score it always had). */
    public const UNRECORDED_FIT = 0.3;

    /** Short names for the "Planned around" card. */
    public const SHORT_NAMES = [
        'mobility' => 'limited mobility', 'senior' => 'a senior traveller', 'cardiac' => 'a heart condition',
        'respiratory' => 'a respiratory condition', 'pregnancy' => 'pregnancy', 'vision' => 'vision needs',
        'hearing' => 'hearing needs', 'child' => 'young children',
    ];

    /** Conditions for which a place reached or enjoyed by small boat (island hopping, snorkelling, an offshore islet) is hard. */
    public const AVOID_BOAT = ['mobility', 'senior'];

    /** Longest single drive (minutes, the slow estimate) between two stops for a gentler pace. */
    public const GENTLER_MAX_LEG_MINUTES = 60;

    private const BOAT_WORDS = ['island hopping', 'snorkel', 'diving', 'dive site', 'kayak', 'boat tour'];
    private const ISLET_WORDS = ['island', 'islet', 'sandbar'];
    /** Samal is reached by a large roll-on ferry, not a small boat; its places are boat trips only when their names say so. */
    private const FERRY_REGIONS = ['Island Garden City of Samal'];

    private const STRENUOUS_TYPES = ['Adventure & Hiking'];
    private const STRENUOUS_WORDS = ['hiking', 'trek', 'zipline', 'highest peak', 'surfing', 'climb'];
    private const STRENUOUS_AMENITIES = ['Adventure Facilities'];
    /** A sports venue is not strenuous by its type (golf and swimming are fine), so these are read from its name. */
    private const STRENUOUS_NAMES = ['horseback', 'paintball', 'adventure park', 'kayak', 'trampoline', 'boulder', 'zipline', 'canyoneering'];

    /**
     * The consented conditions of a plan (keys of TripPlannerController::HEALTH_CONDITIONS).
     *
     * @return list<string>
     */
    public static function conditions(?TouristHealthProfile $profile): array
    {
        if (! $profile || ! $profile->consent) {
            return [];
        }

        return $profile->conditions->pluck('condition')->filter(fn ($c) => isset(self::HELPFUL_AMENITIES[$c]))->unique()->values()->all();
    }

    /** Whether the plan states any need at all: a consented condition or note, or the access note. */
    public static function stated(TouristPreference $preference, ?TouristHealthProfile $profile): bool
    {
        $consentedText = $profile && $profile->consent && filled($profile->other_text)
            && !app(\App\Services\Recommendation\FoodRestrictionNormalizer::class)->looksDietary($profile->other_text);

        return self::conditions($profile) !== [] || $consentedText
            || filled(app(\App\Services\Recommendation\FoodRestrictionContext::class)->accessText($preference->accessibility_notes));
    }

    public static function avoidsStrenuous(array $conditions, TouristPreference $preference): bool
    {
        return array_intersect($conditions, self::AVOID_STRENUOUS) !== [] && ! self::pickedHiking($preference);
    }

    public static function gentlerPace(array $conditions): bool
    {
        return array_intersect($conditions, self::GENTLER_PACE) !== [];
    }

    /**
     * Whether a place is hard for these conditions: strenuous (when exertion is a risk), or a small-boat trip for limited mobility
     * or a senior traveller, since getting into and out of a banca is hard with a wheelchair or walker.
     */
    public static function isHardFor(Destination $destination, array $conditions, TouristPreference $preference): bool
    {
        if (self::avoidsStrenuous($conditions, $preference) && self::isStrenuous($destination)) {
            return true;
        }

        return array_intersect($conditions, self::AVOID_BOAT) !== [] && self::needsSmallBoat($destination);
    }

    /** Island hopping, snorkelling or diving, or an offshore island, islet or sandbar outside Samal: by its name or category tags. */
    public static function needsSmallBoat(Destination $destination): bool
    {
        $name = strtolower((string) $destination->name);
        $tags = $destination->tags->where('kind', 'category')->map(fn ($t) => strtolower((string) $t->value))->implode(' ');
        if (collect(self::BOAT_WORDS)->contains(fn ($w) => str_contains($name, $w) || str_contains($tags, $w))) {
            return true;
        }
        if (in_array($destination->region?->name, self::FERRY_REGIONS, true)) {
            return false;
        }

        return collect(self::ISLET_WORDS)->contains(fn ($w) => preg_match('/\b'.$w.'\b/', $name) === 1);
    }

    /** A hike, a climb, a zipline, surfing: by its type, its category tags or an adventure-facilities amenity. */
    public static function isStrenuous(Destination $destination): bool
    {
        if (in_array($destination->type, self::STRENUOUS_TYPES, true)) {
            return true;
        }
        $name = strtolower((string) $destination->name);
        if (collect(self::STRENUOUS_NAMES)->contains(fn ($w) => str_contains($name, $w))) {
            return true;
        }
        foreach ($destination->tags as $tag) {
            $value = strtolower((string) $tag->value);
            if ($tag->kind === 'amenity' && in_array($tag->value, self::STRENUOUS_AMENITIES, true)) {
                return true;
            }
            if ($tag->kind === 'category' && collect(self::STRENUOUS_WORDS)->contains(fn ($w) => str_contains($value, $w))) {
                return true;
            }
        }

        return false;
    }

    /**
     * The health & accessibility similarity of one place, 0 to 1 (a category of the Preference Match).
     * No need stated: 1. Only a note (no condition): the place fits when it has step-free access. With conditions:
     * the average over them of 1 (something helpful is recorded), 0.3 (nothing recorded) or 0 (strenuous, for a
     * condition where exertion is a risk).
     */
    public static function similarity(Destination $destination, TouristPreference $preference, ?TouristHealthProfile $profile): float
    {
        if (! self::stated($preference, $profile)) {
            return 1.0;
        }
        $amenities = $destination->tags->where('kind', 'amenity')->pluck('value')->all();
        $conditions = self::conditions($profile);

        if ($conditions === []) {
            return array_intersect($amenities, self::HELPFUL_AMENITIES['mobility']) !== [] ? 1.0 : self::UNRECORDED_FIT;
        }

        $strenuous = self::avoidsStrenuous($conditions, $preference) && self::isStrenuous($destination);
        $boat = self::needsSmallBoat($destination);
        $scores = array_map(function (string $condition) use ($amenities, $strenuous, $boat) {
            if (($strenuous && in_array($condition, self::AVOID_STRENUOUS, true)) || ($boat && in_array($condition, self::AVOID_BOAT, true))) {
                return 0.0;
            }

            return array_intersect($amenities, self::HELPFUL_AMENITIES[$condition]) !== [] ? 1.0 : self::UNRECORDED_FIT;
        }, $conditions);

        return array_sum($scores) / count($scores);
    }

    /** "limited mobility and young children" for the itinerary, or null when nothing was stated with consent. */
    public static function summary(?TouristHealthProfile $profile): ?string
    {
        $names = array_map(fn ($c) => self::SHORT_NAMES[$c], self::conditions($profile));
        if ($names === []) {
            return $profile && $profile->consent && filled($profile->other_text) ? 'your health and access needs' : null;
        }
        $last = array_pop($names);

        return $names === [] ? $last : implode(', ', $names).' and '.$last;
    }

    private static function pickedHiking(TouristPreference $preference): bool
    {
        return $preference->activities->pluck('activity')->contains('Hiking & Trekking');
    }
}
