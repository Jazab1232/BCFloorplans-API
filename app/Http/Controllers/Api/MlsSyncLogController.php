<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\MlsSyncLog;
use App\Models\SubAccount;
use App\Models\Tour;
use App\Models\User;
use App\Models\Vendor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Throwable;

class MlsSyncLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user || !($user instanceof User)) {
                return response()->json(['success' => false, 'message' => 'Forbidden. Admin access required.'], 403);
            }

            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            if ($orgId === null) {
                $orgId = $user->organization_id;
            }

            if (!$orgId) {
                return response()->json([
                    'success' => true,
                    'data' => [],
                ]);
            }

            $limit = max(1, min(500, (int) $request->query('limit', 100)));

            $query = MlsSyncLog::with(['property'])
                ->where('organization_id', $orgId)
                ->orderBy('created_at', 'desc');

            $status = trim((string) $request->query('status', ''));
            if ($status !== '' && strtolower($status) !== 'all') {
                $query->where('status', $status);
            }

            $mlsSearch = strtoupper(trim((string) $request->query('mls_number', '')));
            if ($mlsSearch !== '') {
                $query->whereRaw('UPPER(mls_number) LIKE ?', ['%' . $mlsSearch . '%']);
            }

            $logs = $query->limit($limit)->get();
            $actorNames = $this->resolveActorNames($logs);

            $data = $logs->map(fn (MlsSyncLog $log) => $this->formatLog($log, $actorNames, true))->values();

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch MLS sync logs.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    public function show(Request $request, string $uuid): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user || !($user instanceof User)) {
                return response()->json(['success' => false, 'message' => 'Forbidden. Admin access required.'], 403);
            }

            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            if ($orgId === null) {
                $orgId = $user->organization_id;
            }

            $query = MlsSyncLog::with(['property'])->where('uuid', $uuid);
            if ($orgId) {
                $query->where('organization_id', $orgId);
            }

            $log = $query->firstOrFail();
            $actorNames = $this->resolveActorNames(collect([$log]));

            return response()->json([
                'success' => true,
                'data' => $this->formatLog($log, $actorNames, true),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch MLS sync log.',
                'error' => $e->getMessage(),
            ], 404);
        }
    }

    public function forTour(Request $request, string $tourId): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            if ($user instanceof Vendor) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }

            $query = Tour::visibleToUser($user);
            $tour = is_numeric($tourId)
                ? $query->find($tourId)
                : $query->where('uuid', $tourId)->first();

            if (!$tour) {
                return response()->json(['success' => false, 'message' => 'Tour not found'], 404);
            }

            $logs = MlsSyncLog::where('tour_id', $tour->id)
                ->orderBy('created_at', 'desc')
                ->limit(10)
                ->get();

            $isAdmin = $user instanceof User;
            $actorNames = $isAdmin ? $this->resolveActorNames($logs) : [];

            $data = $logs->map(fn (MlsSyncLog $log) => $this->formatLog($log, $actorNames, $isAdmin))->values();

            return response()->json([
                'success' => true,
                'data' => $data,
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to fetch tour MLS sync logs.',
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Batch-resolve actor display names by class and ID to avoid N+1 queries.
     *
     * @return array<string, string>
     */
    private function resolveActorNames(Collection $logs): array
    {
        $groupedIds = [
            User::class => [],
            Agent::class => [],
            SubAccount::class => [],
        ];

        foreach ($logs as $log) {
            if (isset($groupedIds[$log->triggered_by_type]) && $log->triggered_by_id) {
                $groupedIds[$log->triggered_by_type][] = (int) $log->triggered_by_id;
            }
        }

        $names = [];
        foreach ($groupedIds as $modelClass => $ids) {
            $uniqueIds = array_values(array_unique($ids));
            if (empty($uniqueIds)) {
                continue;
            }

            $models = $modelClass::whereIn('id', $uniqueIds)->get(['id', 'first_name', 'last_name']);
            foreach ($models as $model) {
                $fullName = trim(($model->first_name ?? '') . ' ' . ($model->last_name ?? ''));
                $names[$modelClass . ':' . $model->id] = $fullName !== '' ? $fullName : ('#' . $model->id);
            }
        }

        return $names;
    }

    private function formatLog(MlsSyncLog $log, array $actorNames, bool $includeAdminFields): array
    {
        $uploadedFiles = is_array($log->uploaded_files) ? $log->uploaded_files : [];
        $failedFiles = is_array($log->failed_files) ? $log->failed_files : [];

        if (!$includeAdminFields) {
            return [
                'uuid' => $log->uuid,
                'mls_number' => $log->mls_number,
                'status' => $log->status,
                'uploaded_count' => count($uploadedFiles),
                'failed_count' => count($failedFiles),
                'virtual_tour_synced' => (bool) $log->virtual_tour_synced,
                'uploaded_files' => array_values(array_map(fn ($item) => [
                    'remote_path' => $item['remote_path'] ?? null,
                ], $uploadedFiles)),
                'created_at' => $log->created_at?->toIso8601String(),
            ];
        }

        $roleLabel = match ($log->triggered_by_type) {
            User::class => 'Admin',
            Agent::class => 'Agent',
            SubAccount::class => 'SubAccount',
            default => class_basename((string) $log->triggered_by_type),
        };

        $actorKey = $log->triggered_by_type . ':' . $log->triggered_by_id;
        $propertyAddress = $log->property
            ? trim(implode(', ', array_filter([$log->property->address, $log->property->city])))
            : null;

        return [
            'uuid' => $log->uuid,
            'mls_number' => $log->mls_number,
            'tour_id' => $log->tour_id,
            'order_id' => $log->order_id,
            'property_id' => $log->property_id,
            'property_address' => $propertyAddress ?: null,
            'triggered_by_type' => $roleLabel,
            'triggered_by_name' => $actorNames[$actorKey] ?? ($roleLabel . ' #' . $log->triggered_by_id),
            'triggered_by_id' => $log->triggered_by_id,
            'ip_address' => $log->ip_address,
            'status' => $log->status,
            'uploaded_count' => count($uploadedFiles),
            'failed_count' => count($failedFiles),
            'uploaded_files' => $uploadedFiles,
            'failed_files' => $failedFiles,
            'virtual_tour_synced' => (bool) $log->virtual_tour_synced,
            'virtual_tour_urls' => is_array($log->virtual_tour_urls) ? $log->virtual_tour_urls : [],
            'error_message' => $log->error_message,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
