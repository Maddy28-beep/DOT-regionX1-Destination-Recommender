<?php

namespace App\Support;

use App\Services\Embeddings\DestinationEmbeddingService;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Keeps the vector of a destination up to date by itself, so that nobody has to run a command after DOT adds or edits a
 * destination.
 *
 * Whatever saves a destination (or one of its category or amenity tags) only notes its id here. Once the response has been
 * sent, or when a console command ends, every noted destination is embedded in one go with the server's own Nomic model.
 * That is after the visitor or administrator already has the page, so nobody waits for the model, and a destination saved
 * five times in one request is embedded once.
 *
 * It never gets in the way: when the model is not running, or answers badly, the failure is logged and the save stands.
 * The nightly `embeddings:refresh` then catches whatever was missed. Only text that changed is embedded again (the service
 * compares a hash of what the model reads).
 *
 * It is on by default only in production (EMBEDDINGS_AUTO overrides), because a computer without Ollama, and every test,
 * would otherwise try to reach the model each time a destination is saved.
 */
class PendingDestinationEmbeddings
{
    /** @var array<int, true> */
    private array $ids = [];

    private bool $scheduled = false;

    public function enabled(): bool
    {
        return (bool) config('services.embeddings.auto');
    }

    public function add(?int $destinationId): void
    {
        if ($destinationId === null || ! $this->enabled()) {
            return;
        }

        $this->ids[$destinationId] = true;

        if (! $this->scheduled) {
            $this->scheduled = true;
            app()->terminating(fn () => $this->flush());
        }
    }

    /** @return array{embedded: int, unchanged: int}|null  null when there was nothing to do or the model could not be reached */
    public function flush(): ?array
    {
        $ids = array_keys($this->ids);
        $this->ids = [];
        $this->scheduled = false;

        if ($ids === [] || ! $this->enabled()) {
            return null;
        }

        try {
            $service = app(DestinationEmbeddingService::class);
            if (! $service->isConfigured()) {
                return null;
            }
            @set_time_limit(120);

            return $service->refreshFor($ids);
        } catch (Throwable $e) {
            Log::warning('Destination embedding was not refreshed; the nightly refresh will retry: '.$e->getMessage(), ['destination_ids' => $ids]);

            return null;
        }
    }
}
