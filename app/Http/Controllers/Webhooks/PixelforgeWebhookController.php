<?php

namespace App\Http\Controllers\Webhooks;

use App\Http\Controllers\Controller;
use App\Jobs\ProcessWebhookEvent;
use App\Models\WebhookEvent;
use App\Services\Pixelforge\WebhookSignature;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;

/**
 * Receives Pixelforge webhooks. Fast path only: verify, store once, queue, answer 2xx.
 * Registered outside the "web" middleware group (no CSRF, no session).
 */
class PixelforgeWebhookController extends Controller
{
    public function __invoke(Request $request): Response
    {
        $rawBody = $request->getContent();

        $valid = WebhookSignature::isValid(
            $request->header('Pixelforge-Signature'),
            $rawBody,
            config('services.pixelforge.webhook_secret'),
            now()->getTimestamp(),
            (int) config('services.pixelforge.webhook_tolerance_seconds'),
        );

        if (! $valid) {
            return response('Invalid signature', 400);
        }

        $event = json_decode($rawBody, true);

        if (! is_array($event) || ! is_string($event['id'] ?? null) || ! is_string($event['type'] ?? null)) {
            return response('Malformed event', 400);
        }

        if ($event['type'] === 'ping') {
            return response()->noContent();
        }

        // Insert + enqueue atomically (the database queue lives in the same Postgres).
        // ON CONFLICT DO NOTHING on the unique event_id: a duplicate delivery inserts 0 rows and is not queued again.
        DB::transaction(function () use ($event) {
            $inserted = WebhookEvent::query()->insertOrIgnore([
                'event_id' => $event['id'],
                'type' => $event['type'],
                'pixelforge_generation_id' => $event['data']['object']['id'] ?? null,
                'payload' => json_encode($event),
                'received_at' => now(),
            ]);

            if ($inserted === 1) {
                $id = WebhookEvent::where('event_id', $event['id'])->value('id');
                ProcessWebhookEvent::dispatch($id);
            }
        });

        return response()->noContent();
    }
}
