<?php

namespace App\Http\Controllers;

use App\Models\Generation;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/**
 * Serves a generation's image to its owner only, from whichever disk it was stored on (local, S3,
 * Laravel Cloud bucket; public or private). Falls back to Pixelforge's signed URL while it is still valid.
 */
class GenerationImageController extends Controller
{
    public function __invoke(Request $request, Generation $generation): Response
    {
        abort_unless($generation->user_id === $request->user()->id, 404);

        $disk = Storage::disk(config('services.pixelforge.images_disk'));

        if ($generation->image_path !== null && $disk->exists($generation->image_path)) {
            return $disk->response($generation->image_path, null, [
                'Content-Type' => 'image/png',
                'Cache-Control' => 'private, max-age=86400',
            ]);
        }

        if ($generation->image_url !== null && ! $generation->image_url_expires_at?->isPast()) {
            return redirect()->away($generation->image_url);
        }

        abort(404);
    }
}
