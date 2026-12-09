<?php

namespace App\Services\Recommendation\Suggestions;

use App\Models\Accommodation;
use App\Models\TouristPreference;
use App\Support\OfficialOnlyMode;
use Illuminate\Support\Carbon;
use Throwable;

/**
 * Arrival advice for an arrival before dawn: where to rest near the traveller's starting point (the pick-up location, usually
 * the airport) until the day begins.
 *
 * The list is the accredited hotels nearest to that starting point, so it works for any starting point and any hotel in the
 * catalogue. Two kinds of entry, never mixed up:
 *   - a hotel whose 24-hour front desk is recorded with a source (database/data/early-arrival-accommodation-evidence.json,
 *     checked within the last 180 days) is marked as such and listed first;
 *   - every other nearby hotel is listed with "reception hours not confirmed": nothing says it can receive a guest at that
 *     hour, so the traveller is told to confirm with the hotel first.
 *
 * Read-only: it never changes which stay the itinerary uses, its rows or its budget.
 */
class EarlyArrivalStaySuggestions
{
    /** How far from the starting point a hotel with a recorded 24-hour front desk may be. */
    private const CONFIRMED_MAX_KM = 25;

    /** How far an unconfirmed hotel may be: a short ride from the airport or the pick-up point. */
    private const NEARBY_MAX_KM = 15;

    private const CONFIRMED_LIMIT = 2;

    private const TOTAL_LIMIT = 3;

    private const EVIDENCE_MAX_DAYS = 180;

    /**
     * Samal is an island: a resort there can be a few kilometres from the airport in a straight line and still be a ferry
     * away, which does not run at the hour of an arrival before dawn (the planner adds the ferry for the same reason).
     * Its hotels are therefore left out unless the starting point is itself on the island (an approximate box around it).
     */
    private const FERRY_REGION = 'Island Garden City of Samal';

    private const SAMAL_BOX = ['lat' => [6.90, 7.20], 'lng' => [125.68, 125.90]];

    public function __construct(private readonly ?array $evidence = null) {}

    /**
     * @return array{arrival: string, arrival_date: ?string, previous_night: ?string, origin_known: bool, stays: \Illuminate\Support\Collection<int, array{stay: Accommodation, km: float, evidence: ?array}>}|null
     */
    public function forPreference(TouristPreference $preference, ?string $scheduledArrival = null): ?array
    {
        if (! preg_match('/^(\d{2}):(\d{2})(?::00)?$/', (string) ($scheduledArrival ?? $preference->arrival_time), $time)
            || (int) $time[1] >= 6 || (int) $time[2] > 59) {
            return null;
        }
        $date = $preference->start_date?->copy()->startOfDay();
        $origin = $preference->origin();
        $result = [
            'arrival' => Carbon::createFromTime((int) $time[1], (int) $time[2], 0, 'Asia/Manila')->format('g:i A'),
            'arrival_date' => $date?->format('D, j M Y'),
            'previous_night' => $date?->copy()->subDay()->format('D, j M Y'),
            'origin_known' => $origin !== null,
            'stays' => collect(),
        ];
        if ($origin === null || ! $this->coordinates($origin['lat'], $origin['lng'])) {
            $result['origin_known'] = false;

            return $result;
        }
        $facts = collect($this->facts())->filter(fn ($fact) => $this->usable($fact))->keyBy('slug');

        // Arrival before dawn generally needs the previous calendar night's reservation.
        // Exclude a hotel closed on that night even if it reopens on the arrival date.
        [$arrivalDate] = $preference->travelWindow();
        $pool = OfficialOnlyMode::apply(Accommodation::publiclyVisible())
            ->whereNotNull('latitude')->whereNotNull('longitude')
            // A place that sells only a day pass is not somewhere to sleep.
            ->where(fn ($q) => $q->whereNotNull('price_per_night')->orWhereNull('price_per_day'))
            ->availableDuring($arrivalDate->copy()->subDay(), $arrivalDate)->with('region')->get();

        $originOnSamal = $origin['lat'] >= self::SAMAL_BOX['lat'][0] && $origin['lat'] <= self::SAMAL_BOX['lat'][1]
            && $origin['lng'] >= self::SAMAL_BOX['lng'][0] && $origin['lng'] <= self::SAMAL_BOX['lng'][1];

        $entries = $pool->filter(fn ($stay) => $this->coordinates($stay->latitude, $stay->longitude))
            ->filter(fn ($stay) => $originOnSamal || $stay->region?->name !== self::FERRY_REGION)
            ->map(function ($stay) use ($facts, $origin) {
            $fact = $facts->get($stay->slug);
            // The recorded fact belongs to this hotel only while the name is still the one that was checked.
            $evidence = $fact !== null && $stay->name === $fact['name'] ? $fact : null;

            return ['stay' => $stay, 'km' => $this->km($origin['lat'], $origin['lng'], (float) $stay->latitude, (float) $stay->longitude), 'evidence' => $evidence];
        });

        $order = fn ($rows) => $rows->sortBy([['km', 'asc'], ['stay.id', 'asc']])->values();
        $confirmed = $order($entries->filter(fn ($e) => $e['evidence'] !== null && $e['km'] <= self::CONFIRMED_MAX_KM))->take(self::CONFIRMED_LIMIT);
        $nearby = $order($entries->filter(fn ($e) => $e['evidence'] === null && $e['km'] <= self::NEARBY_MAX_KM))
            ->take(self::TOTAL_LIMIT - $confirmed->count());

        $result['stays'] = $confirmed->concat($nearby)->values();

        return $result;
    }

    private function km(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $a = sin(deg2rad($lat2 - $lat1) / 2) ** 2 + cos(deg2rad($lat1)) * cos(deg2rad($lat2)) * sin(deg2rad($lng2 - $lng1) / 2) ** 2;

        return 6371 * 2 * asin(sqrt(max(0, min(1, $a))));
    }

    private function coordinates(mixed $lat, mixed $lng): bool
    {
        return $lat !== null && $lng !== null && is_numeric($lat) && is_numeric($lng)
            && is_finite((float) $lat) && is_finite((float) $lng) && abs((float) $lat) <= 90 && abs((float) $lng) <= 180;
    }

    private function facts(): array
    {
        if ($this->evidence !== null) {
            return $this->evidence;
        }
        $path = database_path('data/early-arrival-accommodation-evidence.json');
        if (! is_file($path)) {
            return [];
        }
        $data = json_decode(file_get_contents($path), true);

        return is_array($data) ? $data : [];
    }

    private function usable(mixed $fact): bool
    {
        if (! is_array($fact) || ($fact['reception'] ?? null) !== '24_hour_front_desk'
            || empty($fact['name']) || empty($fact['slug']) || empty($fact['sources'])
            || ! $this->sourceUrl($fact['contact_url'] ?? '')) {
            return false;
        }
        try {
            $checked = Carbon::createFromFormat('!Y-m-d', $fact['checked_on'] ?? '', 'Asia/Manila');
            $today = now('Asia/Manila')->startOfDay();
            if ($checked->format('Y-m-d') !== ($fact['checked_on'] ?? '') || $checked->gt($today)
                || $checked->lt($today->copy()->subDays(self::EVIDENCE_MAX_DAYS))) {
                return false;
            }
        } catch (Throwable) {
            return false;
        }
        foreach ($fact['sources'] as $source) {
            if (! is_array($source) || empty($source['label']) || ! $this->sourceUrl($source['url'] ?? '')) {
                return false;
            }
        }

        return true;
    }

    private function sourceUrl(string $url): bool
    {
        return filter_var($url, FILTER_VALIDATE_URL) && parse_url($url, PHP_URL_SCHEME) === 'https';
    }
}
