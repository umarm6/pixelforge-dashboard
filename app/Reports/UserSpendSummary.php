<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use App\Models\User;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * The summary cards on a user's History page. Days are UTC and a generation counts on the day it
 * COMPLETED, the same bucketing Pixelforge uses for /v1/usage. "Last 30 days" = today plus the 29 days before.
 */
class UserSpendSummary
{
    public function forUser(User $user, ?Carbon $now = null): array
    {
        $today = ($now ?? now())->copy()->utc()->startOfDay();
        $thirtyDaysStart = $today->copy()->subDays(29);

        $completed = fn (Carbon $since) => $user->generations()
            ->whereIn('status', [GenerationStatus::Succeeded, GenerationStatus::Failed])
            ->where('completed_at', '>=', $since);

        $chargedToday = (int) $completed($today)->sum('charge_nano');
        $chargedThirtyDays = (int) $completed($thirtyDaysStart)->sum('charge_nano');

        $counts = $completed($thirtyDaysStart)
            ->selectRaw('status, count(*) as total')
            ->groupBy('status')
            ->pluck('total', 'status');

        $tokens = $completed($thirtyDaysStart)
            ->where('status', GenerationStatus::Succeeded)
            ->selectRaw('coalesce(sum(input_text_tokens), 0) as input_text')
            ->selectRaw('coalesce(sum(input_image_tokens), 0) as input_image')
            ->selectRaw('coalesce(sum(output_tokens), 0) as output')
            ->selectRaw('coalesce(sum(reasoning_tokens), 0) as reasoning')
            ->toBase()
            ->first();
        $tokens = array_map('intval', (array) $tokens);

        $running = $user->generations()->whereIn('status', [GenerationStatus::Queued, GenerationStatus::Processing]);

        return [
            'charged_today' => Money::format($chargedToday),
            'charged_30_days' => Money::format($chargedThirtyDays),
            'succeeded_30_days' => (int) ($counts[GenerationStatus::Succeeded->value] ?? 0),
            'failed_30_days' => (int) ($counts[GenerationStatus::Failed->value] ?? 0),
            'tokens_30_days' => ['total' => array_sum($tokens)] + $tokens,
            'running' => (clone $running)->count(),
            'reserved' => Money::format((int) (clone $running)->sum('max_charge_nano')),
        ];
    }
}
