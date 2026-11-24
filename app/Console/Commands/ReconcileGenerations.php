<?php

namespace App\Console\Commands;

use App\Pixelforge\GenerationReconciler;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('pixelforge:reconcile')]
#[Description('Recover generations whose webhooks never arrived')]
class ReconcileGenerations extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(GenerationReconciler $reconciler): int
    {
        $result = $reconciler->run();

        $this->info(sprintf(
            'Updated %d generation(s), recovered %d orphan(s), made %d request(s).',
            $result['updated'], $result['orphans_recovered'], $result['requests'],
        ));

        if ($result['stopped'] !== null) {
            $this->warn("Stopped early: {$result['stopped']}. The next run continues from here.");
        }

        return self::SUCCESS;
    }
}
