<?php

// Regression checks against the catalogue; all synthetic DB records are rolled back.
declare(strict_types=1);
$root = $argv[1] ?? '/var/www/exploredvo';
$loader = require $root.'/vendor/autoload.php';
if (isset($argv[2])) {
    $stage = rtrim($argv[2], '/');
    $loader->addClassMap([
        App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder::class => $stage.'/ItineraryScheduleBuilder.php',
        App\Services\Recommendation\Itinerary\ItineraryGenerationService::class => $stage.'/ItineraryGenerationService.php',
        App\Support\OmissionReason::class => $stage.'/OmissionReason.php',
    ]);
}
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\Accommodation;
use App\Models\Destination;
use App\Models\Itinerary;
use App\Models\TouristPreference;
use App\Services\Recommendation\Itinerary\ItineraryScheduleBuilder;
use Illuminate\Support\Facades\DB;

$checks = 0;
$assert = function (bool $condition, string $message) use (&$checks): void {
    if (! $condition) {
        throw new RuntimeException($message);
    }
    $checks++;
};
$stay = Accommodation::where('name', 'Rogen Inn')->firstOrFail();
$market = Destination::where('name', 'like', 'Tagum City Night Market%')->firstOrFail();
$origin = ['lat' => (float) $stay->latitude, 'lng' => (float) $stay->longitude, 'label' => 'Synthetic QA origin'];
DB::beginTransaction();
$failure = null;
try {
    config(['cache.default' => 'array']);
    // Exercise the complete recommender before inserting any artificial catalogue rows.
    foreach (['near', 'moderate', 'far'] as $range) {
        $p = TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Family', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any',
            'distance_pref' => $range, 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'place_of_origin' => 'Synthetic QA', 'start_date' => '2026-12-02', 'arrival_time' => '08:00',
            'origin_lat' => $origin['lat'], 'origin_lng' => $origin['lng'], 'origin_label' => 'Synthetic QA origin',
        ]);
        foreach (['Cultural Heritage', 'Nature & Adventure'] as $interest) {
            App\Models\PreferenceActivity::create(['preference_id' => $p->id, 'activity' => $interest]);
        }
        $generated = app(App\Services\Recommendation\Itinerary\ItineraryGenerationService::class)->generate($p->load('activities', 'amenities'));
        $items = $generated->items()->get();
        $assert($items->where('kind', 'activity')->isNotEmpty(), 'Full '.$range.' plan has no feasible alternatives');
        $assert(! $items->contains(fn ($r) => $r->kind === 'overnight' && str_contains($r->title, 'Late') && $r->starts_at > '20:00:00'), 'Full '.$range.' plan has late overnight return');
        $assert(! $items->contains(fn ($r) => $r->kind === 'meal' && $r->accommodation_id !== null), 'Full '.$range.' plan assumes hotel meals');
    }
    $fixture = function (string $name, string $hours, float $lat, float $lng) use ($market): Destination {
        $d = $market->replicate();
        $d->name = 'QA '.$name;
        $d->slug = 'qa-practical-'.bin2hex(random_bytes(8));
        $d->latitude = $lat;
        $d->longitude = $lng;
        $d->hours = $hours;
        $d->save();
        return $d;
    };
    $plan = function (array $stops, string $range = 'moderate', string $arrival = '08:00', ?array $capacities = null) use ($stay, $origin): array {
        $p = TouristPreference::create([
            'travel_days' => 3, 'travel_type' => 'Family', 'budget' => 'Mid-range', 'accommodation_pref' => 'Any',
            'distance_pref' => $range, 'travel_purpose' => 'Leisure', 'visitor_type' => 'First-time Visitor',
            'place_of_origin' => 'Synthetic QA', 'start_date' => '2026-12-02', 'arrival_time' => $arrival,
        ]);
        $i = Itinerary::create(['preference_id' => $p->id, 'total_days' => 3, 'generated_at' => now()]);
        $b = app(ItineraryScheduleBuilder::class);
        $sequence = array_map(fn ($d) => ['row' => ['destination' => $d->load('region', 'tags'), 'drs' => 4.0], 'distance_km' => null], $stops);
        $b->build($i, $sequence, $p, $capacities ?? [1 => [], 2 => ['afternoon'], 3 => []], $origin, ['listing' => $stay, 'rule' => null]);
        return [$i->items()->orderBy('day_number')->orderBy('sort_order')->get(), $b->recordedAttempts($sequence, ['listing' => $stay, 'rule' => null], $capacities ?? [1 => [], 2 => ['afternoon'], 3 => []])];
    };
    [$rows, $notes] = $plan([$market], 'near');
    $assert($rows->where('day_number', 2)->where('kind', 'activity')->isEmpty(), 'Near first stop bypassed drive limit');
    $assert(collect($notes[$market->id] ?? [])->contains(fn ($n) => $n['cause'] === 'drive_budget_reached'), 'Missing driving explanation');
    [$rows, $notes] = $plan([$market]);
    $assert($rows->where('day_number', 2)->where('kind', 'activity')->isEmpty(), '9:45 PM market return was accepted');
    $assert(collect($notes[$market->id] ?? [])->contains(fn ($n) => $n['cause'] === 'would_reach_stay_after_2000'), 'Missing late-return explanation');
    $explanation = App\Support\OmissionReason::sentence(['attempts' => $notes[$market->id] ?? []]);
    $assert(str_contains($explanation, 'accommodation after 20:00'), 'Late-return explanation names the wrong endpoint');
    [$rows] = $plan([$market], 'moderate', '08:00', [1 => [], 2 => [], 3 => ['afternoon']]);
    $assert(! $rows->where('day_number', 3)->contains(fn ($r) => $r->kind === 'activity' && $r->destination_id === $market->id), 'Final moderate day bypassed return-home limit');

    $local = $fixture('local evening attraction', '4:00 PM-11:00 PM', $origin['lat'] + 0.005, $origin['lng']);
    [$rows] = $plan([$local]);
    $day = $rows->where('day_number', 2);
    $activity = $day->firstWhere('kind', 'activity');
    $assert($activity !== null && $activity->starts_at === '16:00:00', 'Feasible local evening activity was lost');
    $lunch = $day->first(fn ($r) => $r->kind === 'meal' && str_starts_with($r->title, 'Lunch'));
    $assert($lunch !== null && $lunch->starts_at >= '11:30:00' && $lunch->starts_at <= '13:00:00', 'Delayed departure lost lunch');
    $assert($day->where('kind', 'free')->isNotEmpty(), 'Delayed morning has no free-time explanation');
    $assert($day->firstWhere('kind', 'overnight')->starts_at <= '20:00:00', 'Local outing returns too late');
    $assert(! $day->contains(fn ($r) => $r->kind === 'meal' && $r->accommodation_id !== null), 'Accommodation was assumed to serve meals');
    $assert($day->where('kind', 'meal')->every(fn ($r) => $r->ends_at !== null), 'Meals have no duration');

    $morning = $fixture('morning attraction', '8:00 AM-5:00 PM', $origin['lat'] + 0.006, $origin['lng']);
    $late2 = $fixture('late second', '4:00 PM-11:00 PM', $origin['lat'] + 0.007, $origin['lng']);
    $late3 = $fixture('late third', '4:00 PM-11:00 PM', $origin['lat'] + 0.008, $origin['lng']);
    [$rows] = $plan([$local, $late2, $late3, $morning]);
    $first = $rows->where('day_number', 2)->firstWhere('kind', 'activity');
    $assert($first?->destination_id === $morning->id && $first->starts_at < '12:00:00', 'Lookahead hid feasible morning stop');

    $remote = $fixture('over-ceiling attraction', '8:00 AM-6:00 PM', $origin['lat'] + 1, $origin['lng']);
    [$rows] = $plan([$remote], 'far');
    $assert($rows->where('day_number', 2)->where('kind', 'activity')->isEmpty(), 'Over-ceiling fallback was retained');
    [$rows] = $plan([], 'moderate', '23:00');
    $assert($rows->where('day_number', 1)->contains(fn ($r) => $r->kind === 'overnight' && str_contains($r->title, 'Late')), 'Late flight transfer was incorrectly rejected');
    echo json_encode(['passed' => $checks, 'synthetic_records' => 'rolled back on exit']).PHP_EOL;
} catch (Throwable $error) {
    $failure = $error;
} finally {
    DB::rollBack();
}
if ($failure !== null) {
    fwrite(STDERR, $failure->getMessage().PHP_EOL);
    exit(1);
}
