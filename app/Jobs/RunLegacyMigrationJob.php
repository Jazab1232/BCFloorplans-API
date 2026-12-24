<?php

namespace App\Jobs;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Services\LegacyMigration\LegacyMigrationRunnerService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RunLegacyMigrationJob implements ShouldQueue
{
    use Dispatchable, InteractsWithQueue, Queueable, SerializesModels;

    public int $timeout = 3600;
    public int $tries = 1;

    public function __construct(public int $runId)
    {
    }

    public function handle(LegacyMigrationRunnerService $runner): void
    {
        $run = LegacyMigrationRun::find($this->runId);
        if (!$run) {
            return;
        }
        $runner->runToCompletion($run);
    }
}
