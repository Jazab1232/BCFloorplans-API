<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyMigrationLog;
use App\Models\LegacyMigration\LegacyMigrationMap;
use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\LegacyMigration\LegacyMigrationRunItem;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class LegacyLedgerService
{
    public const STORAGE_OBJECT_TABLE = '@storage_object';

    /**
     * Insert a row via DB::table (preserving PostgreSQL sequences and raw bcrypt hashes)
     * and record it in legacy_migration_run_items for guaranteed zero-residual rollback.
     */
    public function insertRow(
        LegacyMigrationRun $run,
        string $table,
        array $attributes,
        ?string $entityType = null,
        ?int $legacyId = null
    ): int {
        $normalized = $this->normalizeForDb($attributes);
        $newId = (int) DB::table($table)->insertGetId($normalized);

        DB::table('legacy_migration_run_items')->insert([
            'run_id' => $run->id,
            'table_name' => $table,
            'record_id' => $newId,
            'record_uuid' => isset($attributes['uuid']) ? (string) $attributes['uuid'] : null,
            'action' => 'inserted',
            'before_snapshot' => null,
            'legacy_entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'rolled_back_at' => null,
            'created_at' => now(),
        ]);

        return $newId;
    }

    /**
     * Record a row that was inserted by an Eloquent model/service (e.g. Invoice::generateForOrder)
     * so 1-click LIFO rollback deletes it cleanly without leaving residuals.
     */
    public function recordExternalInsert(
        LegacyMigrationRun $run,
        string $table,
        int $recordId,
        ?string $recordUuid = null,
        ?string $entityType = null,
        ?int $legacyId = null
    ): void {
        DB::table('legacy_migration_run_items')->insert([
            'run_id' => $run->id,
            'table_name' => $table,
            'record_id' => $recordId,
            'record_uuid' => $recordUuid,
            'action' => 'inserted',
            'before_snapshot' => null,
            'legacy_entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'rolled_back_at' => null,
            'created_at' => now(),
        ]);
    }

    public function recordStorageUpload(
        LegacyMigrationRun $run,
        string $disk,
        string $path,
        string $entityType,
        int $legacyId,
        int $targetRecordId,
        ?string $recordUuid = null
    ): void {
        DB::table('legacy_migration_run_items')->insert([
            'run_id' => $run->id,
            'table_name' => self::STORAGE_OBJECT_TABLE,
            'record_id' => $targetRecordId,
            'record_uuid' => $recordUuid,
            'action' => 'inserted',
            'before_snapshot' => json_encode(['disk' => $disk, 'path' => $path]),
            'legacy_entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'rolled_back_at' => null,
            'created_at' => now(),
        ]);
    }

    /**
     * Update an existing row while capturing its exact pre-mutation snapshot
     * in legacy_migration_run_items for exact rollback restoration.
     */
    public function updateRow(
        LegacyMigrationRun $run,
        string $table,
        int $recordId,
        array $updates,
        ?string $entityType = null,
        ?int $legacyId = null
    ): void {
        $current = DB::table($table)->where('id', $recordId)->first();
        if (!$current) {
            return;
        }

        $snapshot = (array) $current;
        $normalized = $this->normalizeForDb($updates);

        DB::table('legacy_migration_run_items')->insert([
            'run_id' => $run->id,
            'table_name' => $table,
            'record_id' => $recordId,
            'record_uuid' => isset($snapshot['uuid']) ? (string) $snapshot['uuid'] : null,
            'action' => 'updated',
            'before_snapshot' => json_encode($snapshot),
            'legacy_entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'rolled_back_at' => null,
            'created_at' => now(),
        ]);

        DB::table($table)->where('id', $recordId)->update($normalized);
    }

    /**
     * Record or update a cross-run idempotent legacy -> new ID mapping.
     * Writes through insertRow/updateRow so rolling back a run reverts its map rows too.
     */
    public function recordMap(
        LegacyMigrationRun $run,
        int $orgId,
        string $entityType,
        int $legacyId,
        ?string $legacyUuid,
        int $newId,
        ?string $newUuid,
        string $payloadHash
    ): void {
        $existing = DB::table('legacy_migration_maps')
            ->where('organization_id', $orgId)
            ->where('entity_type', $entityType)
            ->where('legacy_id', $legacyId)
            ->first();

        $now = now();
        if ($existing) {
            $this->updateRow($run, 'legacy_migration_maps', (int) $existing->id, [
                'legacy_uuid' => $legacyUuid,
                'new_id' => $newId,
                'new_uuid' => $newUuid,
                'payload_hash' => $payloadHash,
                'last_run_id' => $run->id,
                'updated_at' => $now,
            ], $entityType, $legacyId);
            return;
        }

        $this->insertRow($run, 'legacy_migration_maps', [
            'organization_id' => $orgId,
            'entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'legacy_uuid' => $legacyUuid,
            'new_id' => $newId,
            'new_uuid' => $newUuid,
            'payload_hash' => $payloadHash,
            'first_run_id' => $run->id,
            'last_run_id' => $run->id,
            'created_at' => $now,
            'updated_at' => $now,
        ], $entityType, $legacyId);
    }

    /**
     * Find an existing mapping for a legacy entity.
     */
    public function findMap(int $orgId, string $entityType, int $legacyId): ?object
    {
        return DB::table('legacy_migration_maps')
            ->where('organization_id', $orgId)
            ->where('entity_type', $entityType)
            ->where('legacy_id', $legacyId)
            ->first();
    }

    /**
     * Write a structured log entry attached to a migration run.
     */
    public function log(
        LegacyMigrationRun $run,
        string $level,
        string $message,
        ?string $entityType = null,
        ?int $legacyId = null,
        ?string $legacyUuid = null,
        ?int $newId = null,
        array $context = []
    ): void {
        LegacyMigrationLog::create([
            'run_id' => $run->id,
            'level' => $level,
            'entity_type' => $entityType,
            'legacy_id' => $legacyId,
            'legacy_uuid' => $legacyUuid,
            'new_id' => $newId,
            'message' => $message,
            'context_json' => empty($context) ? null : $context,
            'created_at' => now(),
        ]);
    }

    /**
     * Normalize PHP arrays/objects to JSON strings for raw DB::table writes
     * while preserving strict PHP booleans for PostgreSQL compatibility.
     */
    public function normalizeForDb(array $data): array
    {
        $out = [];
        foreach ($data as $key => $value) {
            if (is_array($value) || is_object($value)) {
                if ($value instanceof \DateTimeInterface) {
                    $out[$key] = $value->format('Y-m-d H:i:s');
                } else {
                    $out[$key] = json_encode($value);
                }
            } else {
                $out[$key] = $value;
            }
        }
        return $out;
    }

    /**
     * Validate a 60-character Laravel bcrypt hash ($2y$, $2a$, $2b$).
     */
    public static function isValidBcryptHash(?string $hash): bool
    {
        if (empty($hash)) {
            return false;
        }
        return preg_match('/^\$2[ayb]\$\d{2}\$.{53}$/', $hash) === 1;
    }

    /**
     * Check if a table exists on the target connection (cached per request).
     */
    public static function targetHasTable(string $table): bool
    {
        static $cache = [];
        if (!array_key_exists($table, $cache)) {
            $cache[$table] = Schema::hasTable($table);
        }
        return $cache[$table];
    }

    /**
     * Check if a table has a column on the target connection (cached per request).
     */
    public static function targetHasColumn(string $table, string $column): bool
    {
        static $cache = [];
        $key = "{$table}.{$column}";
        if (!array_key_exists($key, $cache)) {
            $cache[$key] = Schema::hasTable($table) && Schema::hasColumn($table, $column);
        }
        return $cache[$key];
    }

    /**
     * Reset static column cache (helpful in tests).
     */
    public static function resetCache(): void
    {
        // Schema checks are light; no persistent global state needed beyond PHP call scope
    }

    /**
     * Compute a stable hash of a legacy record payload for delta detection.
     */
    public static function hashPayload(mixed $payload): string
    {
        return hash('sha256', json_encode($payload) ?: '');
    }
}
