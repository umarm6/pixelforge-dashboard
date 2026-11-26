<?php

namespace App\Jobs;

use App\Actions\Generations\ApplyGenerationUpdate;
use App\Models\Generation;
use App\Models\WebhookEvent;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

/** Applies a stored, verified webhook event. Safe to run more than once for the same event. */
class ProcessWebhookEvent implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [5, 30, 60, 300];

    public function __construct(public readonly int $webhookEventId) {}

    public function handle(ApplyGenerationUpdate $apply): void
    {
        $event = WebhookEvent::findOrFail($this->webhookEventId);

        if ($event->processed_at !== null) {
            return;
        }

        $remote = $event->payload['data']['object'] ?? [];
        $generation = self::findGeneration($remote);

        if ($generation === null) {
            // Our row is always created before we call Pixelforge, so this is not one of ours.
            Log::warning('Webhook for an unknown generation', ['event' => $event->event_id, 'pixelforge_id' => $remote['id'] ?? null]);
        } else {
            $apply->fromRemote($generation, $remote);
        }

        $event->forceFill(['processed_at' => now()])->save();
    }

    /**
     * By Pixelforge id, or by our uuid in metadata: the webhook can arrive before the POST response
     * that tells us the Pixelforge id.
     */
    public static function findGeneration(array $remote): ?Generation
    {
        $pixelforgeId = $remote['id'] ?? null;
        $localId = $remote['metadata']['generation_id'] ?? null;

        if (is_string($pixelforgeId) && ($found = Generation::where('pixelforge_id', $pixelforgeId)->first())) {
            return $found;
        }

        return is_string($localId) && preg_match('/^[0-9a-f-]{36}$/i', $localId)
            ? Generation::where('uuid', $localId)->first()
            : null;
    }
}
