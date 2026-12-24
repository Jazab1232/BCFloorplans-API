<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyMigrationRun;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

class LegacyRollbackService
{
    protected LegacyLedgerService $ledger;

    public function __construct(LegacyLedgerService $ledger)
    {
        $this->ledger = $ledger;
    }

    /**
     * Preview exact per-table impact of rolling back a migration run,
     * including any later dependent runs that must be rolled back first (LIFO).
     */
    public function previewRollback(LegacyMigrationRun $run): array
    {
        if ($run->mode !== 'execute') {
            return [
                'can_rollback' => false,
                'reason' => 'Dry-run executions make zero database writes and do not require rollback.',
                'tables' => [],
                'total_items' => 0,
                'dependent_runs' => [],
            ];
        }

        if ($run->status === 'rolled_back') {
            return [
                'can_rollback' => false,
                'reason' => 'This run has already been rolled back.',
                'tables' => [],
                'total_items' => 0,
                'dependent_runs' => [],
            ];
        }

        $items = DB::table('legacy_migration_run_items')
            ->where('run_id', $run->id)
            ->whereNull('rolled_back_at')
            ->select('table_name', 'action', DB::raw('COUNT(*) as cnt'))
            ->groupBy('table_name', 'action')
            ->get();

        $tables = [];
        $totalItems = 0;
        foreach ($items as $row) {
            $t = $row->table_name;
            if (!isset($tables[$t])) {
                $tables[$t] = ['table_name' => $t, 'to_delete' => 0, 'to_restore' => 0];
            }
            if ($row->action === 'inserted') {
                $tables[$t]['to_delete'] += (int) $row->cnt;
            } else {
                $tables[$t]['to_restore'] += (int) $row->cnt;
            }
            $totalItems += (int) $row->cnt;
        }

        $dependents = $this->findDependentRuns($run);

        return [
            'can_rollback' => true,
            'tables' => array_values($tables),
            'total_items' => $totalItems,
            'dependent_runs' => $dependents,
            'requires_cascade' => count($dependents) > 0,
        ];
    }

    /**
     * Execute an atomic, reverse-order zero-residual rollback for a migration run.
     * Replays every recorded mutation in strict DESC order (children deleted before parents,
     * pre-update snapshots restored verbatim) and verifies 0 inserted rows remain.
     */
    public function rollbackRun(
        LegacyMigrationRun $run,
        ?int $userId = null,
        bool $cascadeDependents = false
    ): array {
        if ($run->mode !== 'execute') {
            return [
                'success' => true,
                'message' => 'Dry-run had no database writes.',
                'residuals' => 0,
                'deleted_count' => 0,
                'restored_count' => 0,
                'cascaded_runs' => [],
            ];
        }

        if ($run->status === 'rolled_back') {
            return [
                'success' => true,
                'message' => 'Run was already rolled back.',
                'residuals' => 0,
                'deleted_count' => 0,
                'restored_count' => 0,
                'cascaded_runs' => [],
            ];
        }

        $dependents = $this->findDependentRuns($run);
        if (!empty($dependents) && !$cascadeDependents) {
            throw new RuntimeException(
                'Cannot roll back this run because later migration run(s) depend on it: ' .
                implode(', ', array_map(fn ($d) => "#{$d['id']} ({$d['phase']})", $dependents)) .
                '. Enable cascade rollback to revert them in reverse order first.'
            );
        }

        $cascadedUuids = [];
        if ($cascadeDependents && !empty($dependents)) {
            // Roll back newest dependent runs first (strict LIFO)
            foreach ($dependents as $dep) {
                $depRun = LegacyMigrationRun::find($dep['id']);
                if ($depRun && $depRun->status !== 'rolled_back') {
                    $this->rollbackSingleRun($depRun, $userId);
                    $cascadedUuids[] = $depRun->uuid;
                }
            }
        }

        $result = $this->rollbackSingleRun($run, $userId);
        $result['cascaded_runs'] = $cascadedUuids;

        return $result;
    }

    protected function rollbackSingleRun(LegacyMigrationRun $run, ?int $userId = null): array
    {
        $run->update(['status' => 'rolling_back']);

        $deletedCount = 0;
        $restoredCount = 0;
        $perTable = [];
        $insertedRefs = [];
        $storageRefs = [];

        DB::transaction(function () use ($run, $userId, &$deletedCount, &$restoredCount, &$perTable, &$insertedRefs, &$storageRefs) {
            $items = DB::table('legacy_migration_run_items')
                ->where('run_id', $run->id)
                ->whereNull('rolled_back_at')
                ->orderByDesc('id')
                ->get();

            $now = now();

            foreach ($items as $item) {
                $table = $item->table_name;
                if ($table === LegacyLedgerService::STORAGE_OBJECT_TABLE) {
                    $meta = is_string($item->before_snapshot)
                        ? json_decode($item->before_snapshot, true)
                        : (array) $item->before_snapshot;
                    if (!isset($perTable[$table])) {
                        $perTable[$table] = ['deleted' => 0, 'restored' => 0];
                    }
                    if (is_array($meta) && !empty($meta['disk']) && !empty($meta['path'])) {
                        $disk = (string) $meta['disk'];
                        $path = (string) $meta['path'];
                        if (Storage::disk($disk)->exists($path)) {
                            Storage::disk($disk)->delete($path);
                        }
                        $deletedCount++;
                        $perTable[$table]['deleted']++;
                        $storageRefs[] = ['storage_disk' => $disk, 'storage_path' => $path];
                    }
                    DB::table('legacy_migration_run_items')
                        ->where('id', $item->id)
                        ->update(['rolled_back_at' => $now]);
                    continue;
                }

                if (!Schema::hasTable($table)) {
                    continue;
                }

                if (!isset($perTable[$table])) {
                    $perTable[$table] = ['deleted' => 0, 'restored' => 0];
                }

                if ($item->action === 'inserted') {
                    $deleted = DB::table($table)->where('id', $item->record_id)->delete();
                    $deletedCount += $deleted;
                    $perTable[$table]['deleted'] += $deleted;
                    $insertedRefs[] = ['table' => $table, 'id' => (int) $item->record_id];
                } elseif ($item->action === 'updated' && $item->before_snapshot !== null) {
                    $snapshot = is_string($item->before_snapshot)
                        ? json_decode($item->before_snapshot, true)
                        : (array) $item->before_snapshot;

                    if (is_array($snapshot)) {
                        unset($snapshot['id']);
                        $exists = DB::table($table)->where('id', $item->record_id)->exists();
                        if ($exists) {
                            $restorable = $this->prepareSnapshotForRestore($snapshot);
                            DB::table($table)->where('id', $item->record_id)->update($restorable);
                            $restoredCount++;
                            $perTable[$table]['restored']++;
                        }
                    }
                }

                DB::table('legacy_migration_run_items')
                    ->where('id', $item->id)
                    ->update(['rolled_back_at' => $now]);
            }

            // Clean up legacy_migration_maps created by this run and clear payload_hash for updated maps so re-runs work cleanly
            DB::table('legacy_migration_maps')->where('first_run_id', $run->id)->delete();
            DB::table('legacy_migration_maps')
                ->where('last_run_id', $run->id)
                ->update(['payload_hash' => null]);

            // Post-rollback zero-residual verification inside transaction
            $residuals = 0;
            $residualDetails = [];
            foreach ($insertedRefs as $ref) {
                $stillExists = DB::table($ref['table'])->where('id', $ref['id'])->exists();
                if ($stillExists) {
                    $residuals++;
                    $residualDetails[] = $ref;
                }
            }
            foreach ($storageRefs as $sRef) {
                if (Storage::disk($sRef['storage_disk'])->exists($sRef['storage_path'])) {
                    $residuals++;
                    $residualDetails[] = $sRef;
                }
            }

            if ($residuals > 0) {
                throw new RuntimeException(
                    "Rollback verification failed: {$residuals} residual record(s) still exist: " . json_encode($residualDetails)
                );
            }

            $summary = $run->summary_json ?? [];
            $summary['rollback'] = [
                'rolled_back_at' => $now->toIso8601String(),
                'rolled_back_by_user_id' => $userId,
                'deleted_count' => $deletedCount,
                'restored_count' => $restoredCount,
                'residuals_verified' => 0,
                'per_table' => $perTable,
            ];

            $run->update([
                'status' => 'rolled_back',
                'rolled_back_at' => $now,
                'rolled_back_by_user_id' => $userId,
                'summary_json' => $summary,
            ]);
        });

        $this->ledger->log(
            $run,
            'info',
            "Rollback completed cleanly: {$deletedCount} inserted row(s) deleted, {$restoredCount} updated row(s) restored, 0 residuals verified.",
            'rollback',
            null,
            null,
            null,
            $perTable
        );

        return [
            'success' => true,
            'run_uuid' => $run->uuid,
            'deleted_count' => $deletedCount,
            'restored_count' => $restoredCount,
            'residuals' => 0,
            'per_table' => $perTable,
            'message' => "Rollback verified: {$deletedCount} deleted, {$restoredCount} restored, 0 residuals remaining.",
        ];
    }

    /**
     * Find later non-rolled-back execute runs for the same org that depend on this run.
     */
    protected function findDependentRuns(LegacyMigrationRun $run): array
    {
        $laterRuns = LegacyMigrationRun::where('organization_id', $run->organization_id)
            ->where('mode', 'execute')
            ->where('id', '>', $run->id)
            ->whereNotIn('status', ['rolled_back', 'queued'])
            ->orderByDesc('id')
            ->get();

        $dependents = [];
        foreach ($laterRuns as $later) {
            $hasActiveItems = DB::table('legacy_migration_run_items')
                ->where('run_id', $later->id)
                ->whereNull('rolled_back_at')
                ->exists();

            if (!$hasActiveItems) {
                continue;
            }

            // Orders and branding depend on agents and vendors; same-phase later delta runs also overlap
            $isDependent = $later->phase === $run->phase
                || ($run->phase === 'agents' && in_array($later->phase, ['orders', 'branding'], true))
                || ($run->phase === 'vendors' && in_array($later->phase, ['orders', 'branding'], true));

            if ($isDependent) {
                $dependents[] = [
                    'id' => $later->id,
                    'uuid' => $later->uuid,
                    'phase' => $later->phase,
                    'status' => $later->status,
                    'created_at' => $later->created_at?->toIso8601String(),
                    'created_count' => $later->created_count,
                    'updated_count' => $later->updated_count,
                ];
            }
        }

        return $dependents;
    }

    protected function prepareSnapshotForRestore(array $snapshot): array
    {
        $out = [];
        foreach ($snapshot as $col => $val) {
            if (is_array($val) || is_object($val)) {
                $out[$col] = json_encode($val);
            } else {
                $out[$col] = $val;
            }
        }
        return $out;
    }
}
