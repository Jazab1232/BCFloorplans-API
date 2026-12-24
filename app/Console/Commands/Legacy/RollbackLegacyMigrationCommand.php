<?php

namespace App\Console\Commands\Legacy;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Services\LegacyMigration\LegacyRollbackService;
use Illuminate\Console\Command;

class RollbackLegacyMigrationCommand extends Command
{
    protected $signature = 'legacy:rollback {run_uuid : UUID of the migration run to roll back} {--cascade : Roll back dependent later runs first in reverse order}';
    protected $description = 'Atomically roll back a legacy migration run and verify zero residual records remain';

    public function handle(LegacyRollbackService $rollback): int
    {
        $run = LegacyMigrationRun::where('uuid', $this->argument('run_uuid'))->first();
        if (!$run) {
            $this->error('Migration run not found.');
            return self::FAILURE;
        }

        $res = $rollback->rollbackRun($run, null, (bool) $this->option('cascade'));
        $this->info($res['message']);

        if (!empty($res['per_table'])) {
            $rows = [];
            foreach ($res['per_table'] as $tbl => $stats) {
                $rows[] = [$tbl, $stats['deleted'], $stats['restored']];
            }
            $this->table(['Table', 'Deleted', 'Restored'], $rows);
        }

        return self::SUCCESS;
    }
}
