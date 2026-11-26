<?php

namespace App\Console\Commands;

use App\Reports\SpendReport;
use App\Services\Pixelforge\PixelforgeClient;
use App\Support\Money;
use Illuminate\Console\Command;

/**
 * Compares our recorded provider cost per UTC day with Pixelforge's GET /v1/usage (the source of truth).
 * Exits non-zero on any mismatch, so it can run in CI/cron and alert.
 */
class VerifyUsage extends Command
{
    protected $signature = 'pixelforge:verify-usage
        {--start= : UTC start date YYYY-MM-DD (default: 30 days ago)}
        {--end= : UTC end date YYYY-MM-DD (default: today)}';

    protected $description = 'Check that our provider costs match Pixelforge /v1/usage exactly';

    public function handle(PixelforgeClient $client, SpendReport $report): int
    {
        $end = $this->option('end') ?? now()->utc()->toDateString();
        $start = $this->option('start') ?? now()->utc()->subDays(29)->toDateString();

        $usage = $client->usage($start, $end);
        $ours = $report->daily($start, $end)->keyBy('date');

        $rows = [];
        $mismatches = 0;

        foreach ($usage['data'] as $day) {
            $theirCost = Money::nanoFromDollars($day['cost_usd']);
            $ourCost = $ours[$day['date']]->provider_cost_nano ?? 0;
            $ourCount = $ours[$day['date']]->generations ?? 0;
            $matches = $theirCost === $ourCost && (int) $day['generations'] === $ourCount;

            if (! $matches) {
                $mismatches++;
            }

            if ($day['generations'] > 0 || $ourCount > 0) {
                $rows[] = [
                    $day['date'],
                    $day['generations'].' / '.$ourCount,
                    $day['cost_usd'],
                    Money::toDollarString($ourCost),
                    $matches ? 'OK' : 'MISMATCH '.Money::toDollarString($ourCost - $theirCost),
                ];
            }
        }

        $this->table(['UTC day', 'Generations (pixelforge / ours)', 'Pixelforge cost_usd', 'Our provider cost', 'Result'], $rows);

        $theirTotal = Money::nanoFromDollars($usage['total']['cost_usd']);
        $ourTotal = $ours->sum('provider_cost_nano');
        $this->line("Total: Pixelforge {$usage['total']['cost_usd']}, ours ".Money::toDollarString($ourTotal));

        if ($mismatches > 0 || $theirTotal !== $ourTotal) {
            $this->error("{$mismatches} day(s) do not match /v1/usage.");

            return self::FAILURE;
        }

        $this->info('All days match /v1/usage exactly.');

        return self::SUCCESS;
    }
}
