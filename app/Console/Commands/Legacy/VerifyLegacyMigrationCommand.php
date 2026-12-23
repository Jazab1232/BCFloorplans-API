<?php

namespace App\Console\Commands\Legacy;

use App\Models\Organization;
use App\Services\LegacyMigration\LegacyVerificationService;
use Illuminate\Console\Command;

class VerifyLegacyMigrationCommand extends Command
{
    protected $signature = 'legacy:verify {--org=bcf} {--launch-date=} {--in-flight-days=30}';
    protected $description = 'Verify legacy migration count parity, bcrypt integrity, FK symmetry, and future schedules';

    public function handle(LegacyVerificationService $verifier): int
    {
        $org = Organization::where('slug', $this->option('org'))
            ->orWhere('uuid', $this->option('org'))
            ->orWhere('id', is_numeric($this->option('org')) ? (int) $this->option('org') : 0)
            ->first() ?? Organization::first();

        if (!$org) {
            $this->error('Target organization not found.');
            return self::FAILURE;
        }

        $report = $verifier->verify(
            $org->id,
            $this->option('launch-date') ?: now()->toDateString(),
            (int) $this->option('in-flight-days')
        );

        $rows = array_map(fn ($c) => [
            $c['passed'] ? ($c['warning'] ? 'WARN' : 'PASS') : 'FAIL',
            $c['label'],
            $c['expected'],
            $c['actual'],
            $c['detail'],
        ], $report['checks']);

        $this->table(['Result', 'Check', 'Expected', 'Actual', 'Detail'], $rows);

        return $report['passed'] ? self::SUCCESS : self::FAILURE;
    }
}
