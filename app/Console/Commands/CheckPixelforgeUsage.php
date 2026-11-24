<?php

namespace App\Console\Commands;

use App\Pixelforge\Money;
use App\Pixelforge\UsageReconciliation;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;

#[Signature('pixelforge:usage-check
        {--from= : First UTC day, YYYY-MM-DD}
        {--to= : Last UTC day, YYYY-MM-DD (default: today)}
        {--days=30 : How many days back from --to when --from is omitted (at most 92)}')]
#[Description('Compare our recorded provider costs with Pixelforge’s GET /v1/usage report')]
class CheckPixelforgeUsage extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(UsageReconciliation $reconciliation): int
    {
        $to = $this->option('to') ? Carbon::createFromFormat('Y-m-d', (string) $this->option('to'), 'UTC') : Carbon::now('UTC');
        $from = $this->option('from')
            ? Carbon::createFromFormat('Y-m-d', (string) $this->option('from'), 'UTC')
            : $to->copy()->subDays(max(1, (int) $this->option('days')) - 1);

        if ($from === false || $to === false) {
            $this->error('Dates must look like 2026-11-23.');

            return self::INVALID;
        }

        if ($from->copy()->startOfDay()->diffInDays($to->copy()->startOfDay()) + 1 > 92) {
            $this->error('Pixelforge reports at most 92 days at a time.');

            return self::INVALID;
        }

        try {
            $result = $reconciliation->compare($from, $to);
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->table(
            ['Day (UTC)', 'Ours (USD)', 'Pixelforge (USD)', 'Difference', 'Tokens', 'Status'],
            collect($result['rows'])->map(fn (array $row) => [
                $row['date'],
                Money::formatNano($row['our_cost_nano']),
                Money::formatNano($row['their_cost_nano']),
                Money::formatNano($row['difference_nano']),
                $row['tokens_match'] ? 'match' : 'DIFFER',
                $row['match'] ? 'ok' : 'MISMATCH',
            ])->all(),
        );

        if ($result['matches']) {
            $this->info('All days match Pixelforge’s usage report.');

            return self::SUCCESS;
        }

        $this->error('Some days do not match. A generation may be missing, stuck, or recorded at the wrong cost.');

        return self::FAILURE;
    }
}
