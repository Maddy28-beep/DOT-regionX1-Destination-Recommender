<?php

// Run with CLI PHP on the production host; only catalogue embedding tables are written.
declare(strict_types=1);

if (PHP_SAPI !== 'cli') {
    exit(1);
}
$root = $argv[1] ?? '/var/www/exploredvo';
require $root.'/vendor/autoload.php';
$app = require $root.'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

use App\Models\DestinationEmbedding;
use App\Models\InterestEmbedding;
use App\Services\Embeddings\DestinationEmbeddingService;
use App\Services\Embeddings\InterestEmbeddingService;
use Illuminate\Support\Facades\DB;

umask(0077);
$lock = fopen('/run/lock/exploredvo-embedding-refresh.lock', 'c');
if (! $lock || ! flock($lock, LOCK_EX | LOCK_NB)) {
    throw new RuntimeException('An embedding refresh is already running.');
}
$backup = '/var/backups/exploredvo/nomic-'.gmdate('Ymd\THis\Z');
if (! mkdir($backup, 0700, true)) {
    throw new RuntimeException('Cannot create backup.');
}
$snapshot = [
    'destination_embeddings' => DestinationEmbedding::orderBy('id')->get()->toArray(),
    'interest_embeddings' => InterestEmbedding::orderBy('id')->get()->toArray(),
];
if (file_put_contents($backup.'/rows.json', json_encode($snapshot, JSON_THROW_ON_ERROR)) === false) {
    throw new RuntimeException('Cannot back up embedding rows.');
}
$export = $root.'/'.DestinationEmbeddingService::EXPORT_PATH;
if (is_file($export) && ! copy($export, $backup.'/destination-embeddings.json')) {
    throw new RuntimeException('Cannot back up export.');
}
echo 'Backup: '.$backup.PHP_EOL;
$service = app(DestinationEmbeddingService::class);
$interests = app(InterestEmbeddingService::class);
$result = DB::transaction(function () use ($service, $interests) {
    $destinations = $service->build();
    $interestResult = $interests->build();
    foreach ([DestinationEmbedding::all(), InterestEmbedding::all()] as $rows) {
        foreach ($rows as $row) {
            if ($row->model !== $service->model() || $row->dimensions !== 768 ||
                DestinationEmbeddingService::vectorProblem($row->vector, 768) !== null) {
                throw new RuntimeException('Invalid embedding; transaction will roll back.');
            }
        }
    }
    return ['destinations' => $destinations, 'interests' => $interestResult];
});
// Atomic file replacement after successful DB commit; the previous file remains in backup.
$temporary = $export.'.nomic-refresh.tmp';
$service->export($temporary);
if (! chown($temporary, 'www-data') || ! chgrp($temporary, 'www-data') ||
    ! chmod($temporary, 0644) || ! rename($temporary, $export)) {
    throw new RuntimeException('DB refresh succeeded, but export replacement failed. Re-export before deployment.');
}
echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
