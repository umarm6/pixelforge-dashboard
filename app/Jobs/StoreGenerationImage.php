<?php

namespace App\Jobs;

use App\Models\Generation;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/** Copies the finished PNG to our own storage, because Pixelforge's signed URL expires after 24 hours. */
class StoreGenerationImage implements ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    /** @var list<int> */
    public array $backoff = [10, 30, 60, 300];

    public function __construct(public readonly Generation $generation) {}

    public function handle(): void
    {
        $generation = $this->generation->fresh();

        if ($generation->image_path !== null || $generation->image_url === null) {
            return;
        }

        if ($generation->image_url_expires_at?->isPast()) {
            return; // too late, the history page will show "image expired"
        }

        $png = Http::timeout(30)->get($generation->image_url)->throw()->body();

        $path = "generations/{$generation->uuid}.png";
        Storage::disk(config('services.pixelforge.images_disk'))->put($path, $png);

        $generation->forceFill(['image_path' => $path])->save();
    }
}
