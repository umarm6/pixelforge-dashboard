<?php

namespace App\Reports;

use App\Enums\GenerationStatus;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Credit spend, provider cost and profit from succeeded generations, bucketed by the UTC day
 * Pixelforge says the generation COMPLETED (the same bucketing as GET /v1/usage).
 * All sums are integer nanodollars (Postgres SUM over BIGINT is exact NUMERIC).
 */
class SpendReport
{
    /** @return Collection<int, object{date: string, generations: int, charge_nano: int, provider_cost_nano: int, profit_nano: int}> */
    public function daily(string $startDate, string $endDate): Collection
    {
        return DB::table('generations')
            ->selectRaw("to_char(completed_at, 'YYYY-MM-DD') as date")
            ->selectRaw('count(*) as generations')
            ->selectRaw('coalesce(sum(charge_nano), 0) as charge_nano')
            ->selectRaw('coalesce(sum(provider_cost_nano), 0) as provider_cost_nano')
            ->where('status', GenerationStatus::Succeeded->value)
            ->where('completed_at', '>=', $startDate.' 00:00:00')
            ->where('completed_at', '<', now()->parse($endDate)->addDay()->toDateString().' 00:00:00')
            ->groupBy('date')
            ->orderByDesc('date')
            ->get()
            ->map(fn ($row) => self::withProfit($row));
    }

    /** @return Collection<int, object{user_id: int, name: string, email: string, generations: int, charge_nano: int, provider_cost_nano: int, profit_nano: int}> */
    public function perUser(string $startDate, string $endDate): Collection
    {
        return DB::table('generations')
            ->join('users', 'users.id', '=', 'generations.user_id')
            ->select('users.id as user_id', 'users.name', 'users.email')
            ->selectRaw('count(*) as generations')
            ->selectRaw('coalesce(sum(charge_nano), 0) as charge_nano')
            ->selectRaw('coalesce(sum(provider_cost_nano), 0) as provider_cost_nano')
            ->where('status', GenerationStatus::Succeeded->value)
            ->where('completed_at', '>=', $startDate.' 00:00:00')
            ->where('completed_at', '<', now()->parse($endDate)->addDay()->toDateString().' 00:00:00')
            ->groupBy('users.id', 'users.name', 'users.email')
            ->orderByDesc('charge_nano')
            ->get()
            ->map(fn ($row) => self::withProfit($row));
    }

    private static function withProfit(object $row): object
    {
        $row->generations = (int) $row->generations;
        $row->charge_nano = (int) $row->charge_nano;
        $row->provider_cost_nano = (int) $row->provider_cost_nano;
        $row->profit_nano = $row->charge_nano - $row->provider_cost_nano;

        return $row;
    }
}
