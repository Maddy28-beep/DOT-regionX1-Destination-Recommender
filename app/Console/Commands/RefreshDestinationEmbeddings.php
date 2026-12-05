<?php

namespace App\Console\Commands;

use App\Services\Embeddings\DestinationEmbeddingService;
use Illuminate\Console\Command;

/**
 * The nightly catch-up of the automatic vectors (see PendingDestinationEmbeddings): embeds every destination that has no
 * vector yet or whose text changed, and nothing else. It does not touch the shipped JSON file or the interest vectors; the
 * one-off rebuild with a backup is deploy/refresh-server-embeddings.php.
 */
class RefreshDestinationEmbeddings extends Command
{
    protected $signature = 'embeddings:refresh';

    protected $description = 'Embed destinations that have no vector yet or whose text changed (the nightly catch-up).';

    public function handle(DestinationEmbeddingService $service): int
    {
        if (! $service->isConfigured()) {
            $this->error('EMBEDDINGS_URL is not set.');

            return self::FAILURE;
        }

        try {
            $result = $service->build(false);
        } catch (\Throwable $e) {
            $this->error('Not refreshed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->info("Embedded {$result['embedded']}, unchanged {$result['unchanged']}, total {$result['total']}.");

        return self::SUCCESS;
    }
}
