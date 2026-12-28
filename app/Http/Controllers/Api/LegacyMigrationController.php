<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LegacyMigration\LegacyMigrationLog;
use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\Organization;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyMigrationRunnerService;
use App\Services\LegacyMigration\LegacyPreviewService;
use App\Services\LegacyMigration\LegacyRollbackService;
use App\Services\LegacyMigration\LegacyServiceMapperService;
use App\Services\LegacyMigration\LegacyVerificationService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class LegacyMigrationController extends Controller
{
    public function __construct(
        protected LegacyConnectionService $connection,
        protected LegacyServiceMapperService $mapper,
        protected LegacyPreviewService $preview,
        protected LegacyMigrationRunnerService $runner,
        protected LegacyRollbackService $rollback,
        protected LegacyVerificationService $verifier
    ) {}

    public function preflight(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $launchDate = (string) $request->query('launch_date', now()->toDateString());
        $inFlightDays = max(0, (int) $request->query('in_flight_days', 30));

        $isSuperAdmin = $request->user()?->organization_id === null;

        return response()->json([
            'success' => true,
            'data' => $this->connection->checkPreflight($orgId, $launchDate, $inFlightDays, $isSuperAdmin),
        ]);
    }

    public function mappings(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        return response()->json([
            'success' => true,
            'data' => $this->mapper->getMappingsWithCatalog($orgId),
        ]);
    }

    public function discoverMappings(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        try {
            $result = $this->mapper->discoverAndSync($orgId);
            return response()->json([
                'success' => true,
                'message' => "Discovered {$result['created']} new and refreshed {$result['updated']} legacy service mapping(s).",
                'data' => $result['mappings'],
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function saveMappings(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'mappings' => 'required|array',
        ]);

        try {
            $data = $this->mapper->saveMappings($orgId, $validated['mappings']);
            return response()->json([
                'success' => true,
                'message' => 'Service & option mappings saved.',
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function exportMappings(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        return response()->json($this->mapper->exportJson($orgId))
            ->header('Content-Disposition', 'attachment; filename="legacy_service_map.json"');
    }

    public function importMappings(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $payload = $request->validate([
            'services' => 'required|array',
        ]);

        try {
            $result = $this->mapper->importJson($orgId, $payload);
            return response()->json([
                'success' => true,
                'message' => "Imported {$result['imported']} legacy service mapping(s).",
                'data' => $result['data'],
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'phase' => 'required|in:agents,vendors,orders,branding',
            'limit' => 'nullable|integer|min:1|max:50',
            'search' => 'nullable|string|max:120',
            'launch_date' => 'nullable|date',
            'in_flight_days' => 'nullable|integer|min:0|max:365',
            'legacy_api_base_url' => 'nullable|url|max:255',
        ]);

        try {
            $items = $this->preview->preview(
                $orgId,
                $validated['phase'],
                (int) ($validated['limit'] ?? 10),
                $validated['search'] ?? null,
                $validated['launch_date'] ?? now()->toDateString(),
                (int) ($validated['in_flight_days'] ?? 30),
                $validated['legacy_api_base_url'] ?? null
            );
            return response()->json(['success' => true, 'data' => $items]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function listRuns(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $runs = LegacyMigrationRun::with(['initiatedBy:id,first_name,last_name,email', 'rolledBackBy:id,first_name,last_name,email'])
            ->where('organization_id', $orgId)
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        return response()->json(['success' => true, 'data' => $runs]);
    }

    public function startRun(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'phase' => 'required|in:agents,vendors,orders,branding',
            'mode' => 'required|in:dry_run,execute',
            'launch_date' => 'nullable|date',
            'in_flight_days' => 'nullable|integer|min:0|max:365',
            'include_active_matterport' => 'nullable|boolean',
            'batch_size' => 'nullable|integer|min:10|max:200',
            'branding_scope' => 'nullable|in:all,agents,vendors',
            'legacy_api_base_url' => 'nullable|url|max:255',
            'overwrite_existing' => 'nullable|boolean',
            'max_records' => 'nullable|integer|min:1|max:5000',
            'selection_filter' => 'nullable|string|max:2000',
            'auto_migrate_dependencies' => 'nullable|boolean',
        ]);

        try {
            $run = $this->runner->startRun(
                $orgId,
                $validated['phase'],
                $validated['mode'],
                [
                    'launch_date' => $validated['launch_date'] ?? now()->toDateString(),
                    'in_flight_days' => $validated['in_flight_days'] ?? 30,
                    'include_active_matterport' => $validated['include_active_matterport'] ?? true,
                    'batch_size' => $validated['batch_size'] ?? 50,
                    'branding_scope' => $validated['branding_scope'] ?? 'all',
                    'legacy_api_base_url' => $validated['legacy_api_base_url'] ?? '',
                    'overwrite_existing' => $validated['overwrite_existing'] ?? false,
                    'max_records' => $validated['max_records'] ?? null,
                    'selection_filter' => $validated['selection_filter'] ?? '',
                    'auto_migrate_dependencies' => (bool) ($validated['auto_migrate_dependencies'] ?? false),
                ],
                $request->user()?->id
            );

            return response()->json(['success' => true, 'data' => $run], 201);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function showRun(Request $request, string $uuid): JsonResponse
    {
        $run = LegacyMigrationRun::with(['initiatedBy:id,first_name,last_name,email', 'rolledBackBy:id,first_name,last_name,email'])
            ->where('uuid', $uuid)
            ->first();

        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        return response()->json(['success' => true, 'data' => $run]);
    }

    public function processChunk(Request $request, string $uuid): JsonResponse
    {
        $run = LegacyMigrationRun::where('uuid', $uuid)->first();
        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        $updated = $this->runner->processNextChunk($run);
        return response()->json(['success' => true, 'data' => $updated]);
    }

    public function cancelRun(Request $request, string $uuid): JsonResponse
    {
        $run = LegacyMigrationRun::where('uuid', $uuid)->first();
        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        if (!in_array($run->status, ['completed', 'rolled_back', 'failed'], true)) {
            $run->update(['status' => 'cancelled', 'finished_at' => now()]);
        }

        return response()->json(['success' => true, 'data' => $run->fresh()]);
    }

    public function rollbackPreview(Request $request, string $uuid): JsonResponse
    {
        $run = LegacyMigrationRun::where('uuid', $uuid)->first();
        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        return response()->json(['success' => true, 'data' => $this->rollback->previewRollback($run)]);
    }

    public function executeRollback(Request $request, string $uuid): JsonResponse
    {
        $run = LegacyMigrationRun::where('uuid', $uuid)->first();
        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        $cascade = (bool) $request->input('cascade', false);

        try {
            $result = $this->rollback->rollbackRun($run, $request->user()?->id, $cascade);
            return response()->json(['success' => true, 'data' => $result]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function logs(Request $request, string $uuid): JsonResponse|StreamedResponse
    {
        $run = LegacyMigrationRun::where('uuid', $uuid)->first();
        if (!$run) {
            return response()->json(['success' => false, 'message' => 'Migration run not found.'], 404);
        }
        if ($resp = $this->checkRunAccess($request, $run)) {
            return $resp;
        }

        $query = LegacyMigrationLog::where('run_id', $run->id);

        if ($request->query('sort') === 'severity') {
            $query->orderByRaw("CASE WHEN level = 'error' THEN 0 WHEN level = 'warning' THEN 1 ELSE 2 END ASC")
                ->orderBy('legacy_id', 'asc')
                ->orderBy('id', 'asc');
        } else {
            $query->orderByDesc('id');
        }

        if ($level = $request->query('level')) {
            if (in_array($level, ['info', 'warning', 'error'], true)) {
                $query->where('level', $level);
            }
        }
        if ($entity = $request->query('entity_type')) {
            $query->where('entity_type', $entity);
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%' . strtolower($search) . '%';
            $query->where(function ($sub) use ($like, $search) {
                $sub->whereRaw('LOWER(message) LIKE ?', [$like]);
                if (is_numeric($search)) {
                    $sub->orWhere('legacy_id', (int) $search);
                }
            });
        }

        $format = strtolower((string) $request->query('format', ''));
        if ($format === 'json') {
            $rows = $query->limit(5000)->get();
            return response()->json(['run_uuid' => $run->uuid, 'logs' => $rows])
                ->header('Content-Disposition', "attachment; filename=\"migration_logs_{$run->phase}_{$run->id}.json\"");
        }
        if ($format === 'csv') {
            $rows = $query->limit(5000)->get();
            return response()->streamDownload(function () use ($rows) {
                $out = fopen('php://output', 'w');
                fputcsv($out, ['id', 'level', 'entity_type', 'legacy_id', 'new_id', 'message', 'context_json', 'created_at']);
                foreach ($rows as $r) {
                    fputcsv($out, [
                        $r->id,
                        $r->level,
                        $r->entity_type,
                        $r->legacy_id,
                        $r->new_id,
                        $r->message,
                        $r->context_json ? json_encode($r->context_json) : '',
                        $r->created_at?->toIso8601String(),
                    ]);
                }
                fclose($out);
            }, "migration_logs_{$run->phase}_{$run->id}.csv", ['Content-Type' => 'text/csv']);
        }

        $perPage = max(10, min(200, (int) $request->query('per_page', 50)));
        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
        ]);
    }

    public function verify(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $launchDate = (string) $request->input('launch_date', now()->toDateString());
        $inFlightDays = max(0, (int) $request->input('in_flight_days', 30));

        try {
            $report = $this->verifier->verify($orgId, $launchDate, $inFlightDays);
            return response()->json(['success' => true, 'data' => $report]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    protected function resolveAuthorizedOrgId(Request $request): int|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $requested = $request->input('organization_id') ?? $request->query('organization_id');
        $isSuperAdmin = $user->organization_id === null;

        if ($requested) {
            $org = is_numeric($requested)
                ? Organization::find((int) $requested)
                : Organization::where('uuid', $requested)->orWhere('slug', $requested)->first();

            if (!$org) {
                return response()->json(['success' => false, 'message' => 'Target organization not found.'], 404);
            }
            if (!$isSuperAdmin && (int) $user->organization_id !== (int) $org->id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized for this organization.'], 403);
            }
            return (int) $org->id;
        }

        if ($user->organization_id) {
            return (int) $user->organization_id;
        }

        if (app()->bound('current_organization_id') && app('current_organization_id')) {
            return (int) app('current_organization_id');
        }

        $defaultOrg = Organization::where('slug', 'bcf')
            ->orWhere('slug', 'bcfloorplans')
            ->orWhere('name', 'like', '%BC Floor%')
            ->first() ?? Organization::first();

        if (!$defaultOrg) {
            return response()->json(['success' => false, 'message' => 'No target organization exists.'], 404);
        }

        return (int) $defaultOrg->id;
    }

    protected function checkRunAccess(Request $request, LegacyMigrationRun $run): ?JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }
        if ($user->organization_id !== null && (int) $user->organization_id !== (int) $run->organization_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for this migration run.'], 403);
        }
        return null;
    }
}
