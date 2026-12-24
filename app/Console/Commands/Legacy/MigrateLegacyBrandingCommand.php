<?php

namespace App\Console\Commands\Legacy;

use App\Models\Organization;
use App\Services\LegacyMigration\LegacyMigrationRunnerService;
use Illuminate\Console\Command;

class MigrateLegacyBrandingCommand extends Command
{
    protected $signature = 'legacy:migrate-branding {--org=bcf} {--scope=all : all, agents, or vendors} {--legacy-api-url= : Base URL of legacy API e.g. https://api.bcfloorplans.com} {--overwrite : Overwrite non-empty avatar/logo/banner} {--dry-run} {--batch-size=20} {--limit= : Optional max unmigrated records for a pilot round} {--only= : Optional comma-separated legacy IDs (e.g. agent:1,vendor:2) or emails}';
    protected $description = 'Phase 4 (Opt-In): Migrate legacy agent avatars, brokerage logos, banners, and vendor avatars to S3';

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
        $scope = (string) $this->option('scope');
        $apiUrl = (string) ($this->option('legacy-api-url') ?: env('LEGACY_API_BASE_URL', ''));

        $run = $runner->startRun($org->id, 'branding', $mode, [
            'branding_scope' => $scope,
            'legacy_api_base_url' => $apiUrl,
            'overwrite_existing' => (bool) $this->option('overwrite'),
            'batch_size' => (int) $this->option('batch-size'),
            'max_records' => $this->option('limit') ? (int) $this->option('limit') : null,
            'selection_filter' => (string) ($this->option('only') ?? ''),
        ]);

        $this->info("Started run {$run->uuid} (phase=branding, scope={$scope}, mode={$mode})");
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
