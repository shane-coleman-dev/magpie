<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Run;
use App\Services\RunOrchestratorService;
use App\Support\PipelineLock;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('magpie:run {--trigger=schedule : schedule|catchup|manual}')]
#[Description('Run one full pipeline sweep: intake, filters, enrichment, scoring (spec section 8 "Run behavior")')]
class RunMagpie extends Command
{
    public function handle(RunOrchestratorService $orchestrator): int
    {
        $trigger = $this->option('trigger');

        if (! in_array($trigger, Run::TRIGGERS, true)) {
            $this->error('Unknown trigger "'.$trigger.'" — expected one of: '.implode(', ', Run::TRIGGERS));

            return self::FAILURE;
        }

        $lock = PipelineLock::acquire((int) config('magpie.run.lock_seconds'));

        if ($lock === null) {
            $this->warn('Another run is already in progress — skipping.');

            return self::SUCCESS;
        }

        try {
            $run = $orchestrator->run($trigger);
        } finally {
            $lock->release();
        }

        $this->info("Run #{$run->id} finished with status: {$run->status}");

        return $run->status === 'failed' ? self::FAILURE : self::SUCCESS;
    }
}
