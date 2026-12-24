<?php

namespace App\Console\Commands\Legacy;

use App\Models\Organization;
use App\Services\LegacyMigration\LegacyMigrationRunnerService;
use Illuminate\Console\Command;

class MigrateLegacyOrdersCommand extends Command
{
    protected $signature = 'legacy:migrate-orders {--org=bcf} {--launch-date=} {--in-flight-days=30} {--no-matterport} {--dry-run} {--batch-size=50} {--limit= : Optional max unmigrated records for a pilot round} {--only= : Optional comma-separated legacy IDs or emails}';
    protected $description = 'Phase 3: Migrate future & in-flight legacy orders, slots, tour links, and Matterport renewals';

    public function handle(LegacyMigrationRunnerService $runner): int
    {
        $org = Organization::where('slug', $this->option('org'))
            ->orWhere('uuid', $this->option('org'))
            ->orWhere('id', is_numeric($this->option('org')) ? (int) $this->option('org') : 0)
            ->first() ?? Organization::first();

        if (!$org) {
            $this->error('Target organization not found.');
            return self::FAILURE;
        }

        $mode = $this->option('dry-run') ? 'dry_run' : 'execute';
        $run = $runner->startRun($org->id, 'orders', $mode, [
            'launch_date' => $this->option('launch-date') ?: now()->toDateString(),
            'in_flight_days' => (int) $this->option('in-flight-days'),
            'include_active_matterport' => !$this->option('no-matterport'),
            'batch_size' => (int) $this->option('batch-size'),
            'max_records' => $this->option('limit') ? (int) $this->option('limit') : null,
            'selection_filter' => (string) ($this->option('only') ?? ''),
        ]);

        $this->info("Started run {$run->uuid} (phase=orders, mode={$mode})");
        $run = $runner->runToCompletion($run);

        $this->table(['Status', 'Processed', 'Created', 'Updated', 'Skipped', 'Warnings', 'Errors'], [[
            $run->status,
            $run->processed_records,
            $run->created_count,
            $run->updated_count,
            $run->skipped_count,
            $run->warning_count,
            $run->error_count,
        ]]);

        return $run->status === 'completed' ? self::SUCCESS : self::FAILURE;
    }
}
