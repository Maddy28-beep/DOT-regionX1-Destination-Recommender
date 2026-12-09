<?php

declare(strict_types=1);
if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = $argv[1] ?? '/var/www/exploredvo';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Services\Embeddings\DestinationEmbeddingService;

$url = rtrim((string) config('services.embeddings.url'), '/');
if (! in_array($url, ['http://localhost:11434', 'http://127.0.0.1:11434'], true)) {
    throw new RuntimeException('Expected a loopback-only embedding endpoint.');
}
$service = app(DestinationEmbeddingService::class);
if ($service->model() !== 'nomic-embed-text') {
    throw new RuntimeException('Unexpected embedding model.');
}
$started = microtime(true);
$documents = $service->embed([
    'A beach with island hopping, snorkeling and swimming by the sea.',
    'A museum of historical artifacts and cultural heritage.',
]);
$query = $service->embed(['Beach swimming and snorkeling.'], DestinationEmbeddingService::QUERY_PREFIX)[0];
foreach ([...$documents, $query] as $vector) {
    if (DestinationEmbeddingService::vectorProblem($vector, 768) !== null) {
        throw new RuntimeException('Invalid vector returned by server model.');
    }
    $norm = sqrt(array_sum(array_map(fn ($x) => $x * $x, $vector)));
    if (abs($norm - 1) > 0.001) {
        throw new RuntimeException('Vector is not normalized.');
    }
}
$scores = array_map(fn ($vector) => array_sum(array_map(fn ($x, $y) => $x * $y, $query, $vector)), $documents);
if ($scores[0] <= $scores[1]) {
    throw new RuntimeException('Beach query did not rank the beach above the museum.');
}
$diagnostics = app(App\Services\Embeddings\EmbeddingDiagnostics::class);
$report = $diagnostics->run();
$candidates = App\Models\Destination::with('tags')->orderBy('id')->get()
    ->filter(fn ($destination) => $diagnostics->isPlannable($destination));
$fit = app(App\Services\Embeddings\InterestEmbeddingService::class)->fitFor(['Beach & Island'], $candidates);
if ($fit === null || $fit->count() !== $candidates->count()) {
    throw new RuntimeException('Stored-vector interest matching is unavailable.');
}
$stops = $candidates->filter(fn ($d) => $d->latitude !== null && $d->longitude !== null)->take(4)->values();
if ($stops->count() !== 4) {
    throw new RuntimeException('Not enough located destinations for theme grouping check.');
}
$grouper = app(App\Services\Recommendation\Itinerary\ThemeDayGrouper::class);
$grouped = $grouper->group(
    $stops->map(fn ($d) => ['row' => ['destination' => $d], 'distance_km' => null])->all(),
    [1 => ['morning', 'afternoon'], 2 => ['morning', 'afternoon']],
    ['lat' => (float) $stops[0]->latitude, 'lng' => (float) $stops[0]->longitude],
);
$expectedIds = $stops->pluck('id')->sort()->values()->all();
$actualIds = collect($grouped['sequence'] ?? [])->map(fn ($entry) => $entry['row']['destination']->id)->sort()->values()->all();
if ($grouped === null || $grouper->skipReason() !== null || $actualIds !== $expectedIds ||
    count($grouped['days']) !== 2 ||
    $grouped['summary']['mean_similarity_after'] < $grouped['summary']['mean_similarity_before']) {
    throw new RuntimeException('Stored-vector theme grouping check failed.');
}
echo json_encode([
    'endpoint' => $url, 'model' => $service->model(), 'dimensions' => 768,
    'vectors_valid' => true, 'semantic_order_correct' => true,
    'beach_similarity' => round($scores[0], 4), 'museum_similarity' => round($scores[1], 4),
    'elapsed_seconds' => round(microtime(true) - $started, 2),
    'stored_interest_matching' => true, 'stored_theme_grouping' => true,
    'embedding_rows' => $report['embedding_rows'], 'plannable' => $report['plannable'],
    'healthy' => $report['healthy'],
    'problem_counts' => array_map('count', $report['problems']),
], JSON_THROW_ON_ERROR).PHP_EOL;
