<?php

namespace App\Http\Controllers;

use App\Reports\SpendReport;
use App\Support\Money;
use Illuminate\Http\Request;
use Inertia\Inertia;
use Inertia\Response;

class AdminReportController extends Controller
{
    public function __invoke(Request $request, SpendReport $report): Response
    {
        $validated = $request->validate([
            'start' => ['nullable', 'date_format:Y-m-d'],
            'end' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:start'],
        ]);

        $end = $validated['end'] ?? now()->utc()->toDateString();
        $start = $validated['start'] ?? now()->utc()->subDays(29)->toDateString();

        $format = fn (object $row) => [
            ...(array) $row,
            'charge' => Money::format($row->charge_nano),
            'provider_cost' => Money::format($row->provider_cost_nano),
            'profit' => Money::format($row->profit_nano),
            'provider_cost_usd' => Money::toDollarString($row->provider_cost_nano),
        ];

        $daily = $report->daily($start, $end);

        return Inertia::render('Admin/Report', [
            'start' => $start,
            'end' => $end,
            'daily' => $daily->map($format)->values(),
            'perUser' => $report->perUser($start, $end)->map($format)->values(),
            'totals' => [
                'generations' => $daily->sum('generations'),
                'charge' => Money::format($daily->sum('charge_nano')),
                'provider_cost' => Money::format($daily->sum('provider_cost_nano')),
                'profit' => Money::format($daily->sum('profit_nano')),
            ],
        ]);
    }
}
