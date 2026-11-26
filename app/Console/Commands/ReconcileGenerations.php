<?php

namespace App\Console\Commands;

use App\Actions\Generations\ApplyGenerationUpdate;
use App\Enums\GenerationStatus;
use App\Jobs\StoreGenerationImage;
use App\Jobs\SubmitGenerationToPixelforge;
use App\Models\Generation;
use App\Services\Pixelforge\PixelforgeClient;
use Illuminate\Console\Command;
use Throwable;

/**
 * Safety net for missed webhooks (delivery is not guaranteed). Runs every minute.
 * Uses the same ApplyGenerationUpdate action as the webhook, so the result is identical
 * whichever path sees the final status first.
 */
class ReconcileGenerations extends Command
{
    protected $signature = 'pixelforge:reconcile {--limit=20 : Max generations to poll per run (rate limit is 60 req/min)}';

    protected $description = 'Poll Pixelforge for generations stuck in queued/processing and apply their real status';

    /** A generation is "stuck" when we have heard nothing about it for this long. */
    public const STALE_AFTER_SECONDS = 60;

    public function handle(PixelforgeClient $client, ApplyGenerationUpdate $apply): int
    {
        $stale = Generation::query()
            ->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing])
            ->whereNotNull('pixelforge_id')
            ->where('updated_at', '<', now()->subSeconds(self::STALE_AFTER_SECONDS))
            ->orderBy('updated_at')
            ->limit((int) $this->option('limit'))
            ->get();

        foreach ($stale as $generation) {
            try {
                $changed = $apply->fromRemote($generation, $client->getGeneration($generation->pixelforge_id));
                $generation->touch(); // don't poll it again for another minute
                $this->line("{$generation->uuid}: ".($changed ? "now {$generation->status->value}" : 'unchanged'));
            } catch (Throwable $e) {
                report($e);
                $this->error("{$generation->uuid}: {$e->getMessage()}");
            }
        }

        $this->resubmitLostSubmissions();
        $this->retryMissingImages();

        return self::SUCCESS;
    }

    /** A queued row with no Pixelforge id whose submit job vanished (e.g. worker crash). Re-sending is safe: same idempotency key. */
    private function resubmitLostSubmissions(): void
    {
        Generation::query()
            ->where('status', GenerationStatus::Queued)
            ->whereNull('pixelforge_id')
            ->where('updated_at', '<', now()->subMinutes(5))
            ->where('created_at', '>', now()->subMinutes(SubmitGenerationToPixelforge::RETRY_WINDOW_MINUTES))
            ->each(function (Generation $generation) {
                $generation->touch();
                SubmitGenerationToPixelforge::dispatch($generation);
            });

        // Past the retry window and still never accepted: give up, free.
        Generation::query()
            ->where('status', GenerationStatus::Queued)
            ->whereNull('pixelforge_id')
            ->where('created_at', '<=', now()->subMinutes(SubmitGenerationToPixelforge::RETRY_WINDOW_MINUTES + 5))
            ->each(fn (Generation $generation) => app(ApplyGenerationUpdate::class)->failBeforeAcceptance(
                $generation, 'submission_failed', 'We could not submit this generation to Pixelforge.',
            ));
    }

    private function retryMissingImages(): void
    {
        Generation::query()
            ->where('status', GenerationStatus::Succeeded)
            ->whereNull('image_path')
            ->whereNotNull('image_url')
            ->where('image_url_expires_at', '>', now())
            ->where('updated_at', '<', now()->subMinutes(10))
            ->limit(20)
            ->each(function (Generation $generation) {
                $generation->touch();
                StoreGenerationImage::dispatch($generation);
            });
    }
}
