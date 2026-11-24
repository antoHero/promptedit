<?php

namespace App\Console\Commands;

use App\Pixelforge\Money;
use App\Pixelforge\UsageAudit;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use RuntimeException;

#[Signature('pixelforge:audit
        {date? : The UTC day to audit, YYYY-MM-DD (default: today)}
        {--max-pages=20 : Most pages of 100 generations to scan (each page is one API request)}')]
#[Description('List the generations Pixelforge billed on a day that we have no correct record of')]
class AuditPixelforgeUsage extends Command
{
    /**
     * Execute the console command.
     */
    private const HINTS = [
        UsageAudit::MISSING_LOCALLY => 'no local row: created outside this app (curl, dashboard) or the local database was wiped. Not recoverable.',
        UsageAudit::NOT_RECORDED => 'we have a row but it is not finished and charged. Run `php artisan pixelforge:reconcile`.',
        UsageAudit::COST_DIFFERS => 'recorded at a different cost than its usage and rates give. This is a bug.',
    ];

    public function handle(UsageAudit $audit): int
    {
        $day = $this->argument('date')
            ? Carbon::createFromFormat('Y-m-d', (string) $this->argument('date'), 'UTC')
            : Carbon::now('UTC');

        if ($day === false) {
            $this->error('The date must look like 2026-11-23.');

            return self::INVALID;
        }

        try {
            $result = $audit->audit($day, max(1, (int) $this->option('max-pages')));
        } catch (RuntimeException $exception) {
            $this->error($exception->getMessage());

            return self::FAILURE;
        }

        $this->line(sprintf(
            'Pixelforge billed %d generation(s) on %s, worth %s USD by our own calculation.',
            $result['billed'], $day->toDateString(), Money::formatNano($result['expected_total_nano']),
        ));

        if (! $result['scan_complete']) {
            $this->warn('The scan stopped at --max-pages before reaching the start of that day. The list may be incomplete.');
        }

        if ($result['findings'] === []) {
            $this->info('Every billed generation is recorded correctly.');

            return self::SUCCESS;
        }

        $this->table(
            ['Pixelforge id', 'Finding', 'Local status', 'Created (UTC)', 'Expected cost', 'Our cost', 'Prompt'],
            collect($result['findings'])->map(fn (array $finding) => [
                $finding['provider_id'],
                $finding['type'],
                $finding['local_status'] ?? '(no row)',
                $finding['created_at'],
                Money::formatNano($finding['expected_cost_nano']),
                $finding['local_cost_nano'] === null ? '-' : Money::formatNano($finding['local_cost_nano']),
                $finding['prompt'],
            ])->all(),
        );

        foreach (collect($result['findings'])->pluck('type')->unique() as $type) {
            $this->line("<comment>{$type}</comment>: ".self::HINTS[$type]);
        }

        return self::FAILURE;
    }
}
