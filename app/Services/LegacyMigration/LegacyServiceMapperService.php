<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyOptionMapping;
use App\Models\LegacyMigration\LegacyServiceMapping;
use App\Models\ProductOption;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use RuntimeException;

class LegacyServiceMapperService
{
    public const PSEUDO_VENDOR_BREAK = ['REST_BREAK'];
    public const PSEUDO_IGNORE = ['LUNCH_BREAK', 'DAY_BREAK', 'TRAVEL_TIME'];

    protected LegacyConnectionService $legacy;

    public function __construct(LegacyConnectionService $legacy)
    {
        $this->legacy = $legacy;
    }

    /**
     * Discover all legacy services and options, compute usage counts,
     * auto-classify pseudo-services, and fuzzy-match against the target org catalog.
     */
    public function discoverAndSync(int $orgId): array
    {
        $conn = $this->legacy->connection();
        $hasType = $this->legacy->hasColumn('services', 'type');
        $hasModel = $this->legacy->hasColumn('services', 'service_model');

        $legacyServices = $conn->table('services')->orderBy('id')->get();

        $vendorCounts = $this->legacy->hasTable('service_vendor')
            ? $conn->table('service_vendor')
                ->select('service_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('service_id')
                ->pluck('cnt', 'service_id')
                ->all()
            : [];

        $scheduleCounts = $this->legacy->hasTable('order_schedules')
            ? $conn->table('order_schedules')
                ->whereNull('deleted_at')
                ->select('service_id', DB::raw('COUNT(*) as cnt'))
                ->groupBy('service_id')
                ->pluck('cnt', 'service_id')
                ->all()
            : [];

        $newServices = $this->getTargetCatalog($orgId);

        $created = 0;
        $updated = 0;

        foreach ($legacyServices as $ls) {
            $type = $hasType ? (string) ($ls->type ?? '') : '';
            $model = $hasModel ? (string) ($ls->service_model ?? '') : '';
            $existing = LegacyServiceMapping::where('organization_id', $orgId)
                ->where('legacy_service_id', $ls->id)
                ->first();

            $vCount = (int) ($vendorCounts[$ls->id] ?? 0);
            $sCount = (int) ($scheduleCounts[$ls->id] ?? 0);

            if ($existing) {
                $existing->update([
                    'legacy_service_uuid' => $ls->uuid ?? $existing->legacy_service_uuid,
                    'legacy_service_name' => $ls->service_name ?? $existing->legacy_service_name,
                    'legacy_service_type' => $type ?: $existing->legacy_service_type,
                    'legacy_service_model' => $model ?: $existing->legacy_service_model,
                    'vendor_usage_count' => $vCount,
                    'schedule_usage_count' => $sCount,
                ]);
                $mapping = $existing;
                $updated++;
            } else {
                $action = 'map_to_service';
                $isVerified = false;
                $matchedServiceId = null;

                if (in_array(strtoupper($type), self::PSEUDO_VENDOR_BREAK, true)) {
                    $action = 'vendor_break';
                    $isVerified = true;
                } elseif (in_array(strtoupper($type), self::PSEUDO_IGNORE, true)) {
                    $action = 'ignore';
                    $isVerified = true;
                } else {
                    $bestMatch = $this->fuzzyMatchService($ls->service_name ?? '', $newServices);
                    $matchedServiceId = $bestMatch['id'] ?? null;
                }

                $mapping = LegacyServiceMapping::create([
                    'organization_id' => $orgId,
                    'legacy_service_id' => $ls->id,
                    'legacy_service_uuid' => $ls->uuid ?? null,
                    'legacy_service_name' => $ls->service_name ?? "Service #{$ls->id}",
                    'legacy_service_type' => $type ?: null,
                    'legacy_service_model' => $model ?: null,
                    'vendor_usage_count' => $vCount,
                    'schedule_usage_count' => $sCount,
                    'mapping_action' => $action,
                    'new_service_id' => $matchedServiceId,
                    'is_verified' => $isVerified,
                ]);
                $created++;
            }

            // Sync service options for this service
            if ($this->legacy->hasTable('service_options')) {
                $legacyOptions = $conn->table('service_options')
                    ->where('service_id', $ls->id)
                    ->whereNull('deleted_at')
                    ->orderBy('id')
                    ->get();

                $targetService = $mapping->new_service_id
                    ? $newServices->firstWhere('id', $mapping->new_service_id)
                    : null;

                foreach ($legacyOptions as $lo) {
                    $existingOpt = LegacyOptionMapping::where('organization_id', $orgId)
                        ->where('legacy_option_id', $lo->id)
                        ->first();

                    if ($existingOpt) {
                        $existingOpt->update([
                            'legacy_service_mapping_id' => $mapping->id,
                            'legacy_option_title' => $lo->title ?? $existingOpt->legacy_option_title,
                            'legacy_sqft_from' => isset($lo->square_feet_from) ? (int) $lo->square_feet_from : null,
                            'legacy_sqft_to' => isset($lo->square_feet_to) ? (int) $lo->square_feet_to : null,
                            'legacy_price' => isset($lo->price) ? (float) $lo->price : null,
                        ]);
                        continue;
                    }

                    $matchedOptId = null;
                    if ($targetService) {
                        $matchedOpt = $this->fuzzyMatchOption($lo, $targetService->productOptions ?? collect());
                        $matchedOptId = $matchedOpt?->id;
                    }

                    LegacyOptionMapping::create([
                        'organization_id' => $orgId,
                        'legacy_service_mapping_id' => $mapping->id,
                        'legacy_option_id' => $lo->id,
                        'legacy_option_uuid' => $lo->uuid ?? null,
                        'legacy_option_title' => $lo->title ?? "Option #{$lo->id}",
                        'legacy_sqft_from' => isset($lo->square_feet_from) ? (int) $lo->square_feet_from : null,
                        'legacy_sqft_to' => isset($lo->square_feet_to) ? (int) $lo->square_feet_to : null,
                        'legacy_price' => isset($lo->price) ? (float) $lo->price : null,
                        'new_product_option_id' => $matchedOptId,
                        'is_verified' => false,
                    ]);
                }
            }
        }

        return [
            'created' => $created,
            'updated' => $updated,
            'mappings' => $this->getMappingsWithCatalog($orgId),
        ];
    }

    /**
     * Return all mappings plus the target organization's available services & options.
     */
    public function getMappingsWithCatalog(int $orgId): array
    {
        $mappings = LegacyServiceMapping::with(['optionMappings', 'newService'])
            ->where('organization_id', $orgId)
            ->orderByRaw("CASE WHEN mapping_action = 'map_to_service' THEN 0 WHEN mapping_action = 'vendor_break' THEN 1 ELSE 2 END")
            ->orderByDesc('schedule_usage_count')
            ->orderBy('legacy_service_id')
            ->get();

        $catalog = $this->getTargetCatalog($orgId)->map(function ($svc) use ($orgId) {
            $orgOverride = DB::table('organization_services')
                ->where('organization_id', $orgId)
                ->where('service_id', $svc->id)
                ->first();

            return [
                'id' => $svc->id,
                'uuid' => $svc->uuid,
                'name' => $svc->name,
                'type' => $svc->type,
                'status' => (bool) $svc->status,
                'vendor_pay_type' => $orgOverride->vendor_pay_type ?? $svc->vendor_pay_type ?? 'flat',
                'vendor_price' => (float) ($orgOverride->vendor_price ?? $svc->vendor_price ?? 0),
                'vendor_sq_ft_rate' => $orgOverride->vendor_sq_ft_rate ?? $svc->vendor_sq_ft_rate,
                'vendor_min_price' => $orgOverride->vendor_min_price ?? $svc->vendor_min_price,
                'vendor_unit_rate' => $orgOverride->vendor_unit_rate ?? $svc->vendor_unit_rate,
                'vendor_hourly_rate' => $orgOverride->vendor_hourly_rate ?? $svc->vendor_hourly_rate,
                'product_options' => $svc->productOptions->map(fn ($o) => [
                    'id' => $o->id,
                    'uuid' => $o->uuid,
                    'title' => $o->title,
                    'amount' => (float) ($o->amount ?? 0),
                    'sq_ft_range' => $o->sq_ft_range,
                    'vendor_price' => (float) ($o->vendor_price ?? 0),
                ])->values()->all(),
            ];
        })->values()->all();

        return [
            'mappings' => $mappings->toArray(),
            'target_catalog' => $catalog,
            'summary' => [
                'total' => $mappings->count(),
                'verified' => $mappings->where('is_verified', true)->count(),
                'unverified_active' => $mappings->filter(fn ($m) => !$m->is_verified && ($m->vendor_usage_count > 0 || $m->schedule_usage_count > 0))->count(),
            ],
        ];
    }

    /**
     * Bulk save and verify service & option mappings from Admin UI.
     */
    public function saveMappings(int $orgId, array $items): array
    {
        DB::transaction(function () use ($orgId, $items) {
            foreach ($items as $item) {
                $mapping = LegacyServiceMapping::where('organization_id', $orgId)
                    ->where('id', $item['id'] ?? 0)
                    ->first();

                if (!$mapping) {
                    continue;
                }

                $action = in_array($item['mapping_action'] ?? '', ['map_to_service', 'vendor_break', 'ignore'], true)
                    ? $item['mapping_action']
                    : 'map_to_service';

                $newServiceId = $action === 'map_to_service' && !empty($item['new_service_id'])
                    ? (int) $item['new_service_id']
                    : null;

                $isVerified = (bool) ($item['is_verified'] ?? false);
                if ($isVerified && $action === 'map_to_service' && !$newServiceId) {
                    throw new RuntimeException("Cannot verify '{$mapping->legacy_service_name}' without selecting a target service (or changing action to Ignore / Vendor Break).");
                }

                $mapping->update([
                    'mapping_action' => $action,
                    'new_service_id' => $newServiceId,
                    'is_verified' => $isVerified,
                    'notes' => $item['notes'] ?? $mapping->notes,
                ]);

                if (!empty($item['option_mappings']) && is_array($item['option_mappings'])) {
                    foreach ($item['option_mappings'] as $optItem) {
                        $optMapping = LegacyOptionMapping::where('organization_id', $orgId)
                            ->where('legacy_service_mapping_id', $mapping->id)
                            ->where('id', $optItem['id'] ?? 0)
                            ->first();

                        if (!$optMapping) {
                            continue;
                        }

                        $optMapping->update([
                            'new_product_option_id' => !empty($optItem['new_product_option_id'])
                                ? (int) $optItem['new_product_option_id']
                                : null,
                            'is_verified' => (bool) ($optItem['is_verified'] ?? $isVerified),
                        ]);
                    }
                }
            }
        });

        return $this->getMappingsWithCatalog($orgId);
    }

    /**
     * Export portable JSON map using UUIDs + names so Staging -> Prod import works across different integer IDs.
     */
    public function exportJson(int $orgId): array
    {
        $mappings = LegacyServiceMapping::with(['optionMappings.newProductOption', 'newService'])
            ->where('organization_id', $orgId)
            ->orderBy('legacy_service_id')
            ->get();

        return [
            'version' => 1,
            'exported_at' => now()->toIso8601String(),
            'services' => $mappings->map(function (LegacyServiceMapping $m) {
                return [
                    'legacy_service_id' => $m->legacy_service_id,
                    'legacy_service_uuid' => $m->legacy_service_uuid,
                    'legacy_service_name' => $m->legacy_service_name,
                    'legacy_service_type' => $m->legacy_service_type,
                    'legacy_service_model' => $m->legacy_service_model,
                    'mapping_action' => $m->mapping_action,
                    'new_service_uuid' => $m->newService?->uuid,
                    'new_service_name' => $m->newService?->name,
                    'is_verified' => (bool) $m->is_verified,
                    'notes' => $m->notes,
                    'options' => $m->optionMappings->map(function (LegacyOptionMapping $o) {
                        return [
                            'legacy_option_id' => $o->legacy_option_id,
                            'legacy_option_uuid' => $o->legacy_option_uuid,
                            'legacy_option_title' => $o->legacy_option_title,
                            'legacy_sqft_from' => $o->legacy_sqft_from,
                            'legacy_sqft_to' => $o->legacy_sqft_to,
                            'legacy_price' => $o->legacy_price !== null ? (float) $o->legacy_price : null,
                            'new_product_option_uuid' => $o->newProductOption?->uuid,
                            'new_product_option_title' => $o->newProductOption?->title,
                            'is_verified' => (bool) $o->is_verified,
                        ];
                    })->values()->all(),
                ];
            })->values()->all(),
        ];
    }

    /**
     * Import a portable JSON map exported from staging into the current environment.
     */
    public function importJson(int $orgId, array $payload): array
    {
        $catalog = $this->getTargetCatalog($orgId);
        $imported = 0;

        DB::transaction(function () use ($orgId, $payload, $catalog, &$imported) {
            foreach (($payload['services'] ?? []) as $row) {
                $targetService = null;
                if (!empty($row['new_service_uuid'])) {
                    $targetService = $catalog->firstWhere('uuid', $row['new_service_uuid']);
                }
                if (!$targetService && !empty($row['new_service_name'])) {
                    $norm = $this->normalizeName($row['new_service_name']);
                    $targetService = $catalog->first(fn ($s) => $this->normalizeName($s->name) === $norm);
                }

                $action = $row['mapping_action'] ?? 'map_to_service';
                $mapping = LegacyServiceMapping::updateOrCreate(
                    [
                        'organization_id' => $orgId,
                        'legacy_service_id' => (int) $row['legacy_service_id'],
                    ],
                    [
                        'legacy_service_uuid' => $row['legacy_service_uuid'] ?? null,
                        'legacy_service_name' => $row['legacy_service_name'] ?? 'Unknown Service',
                        'legacy_service_type' => $row['legacy_service_type'] ?? null,
                        'legacy_service_model' => $row['legacy_service_model'] ?? null,
                        'mapping_action' => $action,
                        'new_service_id' => $action === 'map_to_service' ? $targetService?->id : null,
                        'is_verified' => (bool) ($row['is_verified'] ?? false) && ($action !== 'map_to_service' || $targetService !== null),
                        'notes' => $row['notes'] ?? null,
                    ]
                );

                foreach (($row['options'] ?? []) as $optRow) {
                    $targetOpt = null;
                    if ($targetService) {
                        if (!empty($optRow['new_product_option_uuid'])) {
                            $targetOpt = $targetService->productOptions->firstWhere('uuid', $optRow['new_product_option_uuid']);
                        }
                        if (!$targetOpt && !empty($optRow['new_product_option_title'])) {
                            $normOpt = $this->normalizeName($optRow['new_product_option_title']);
                            $targetOpt = $targetService->productOptions->first(fn ($o) => $this->normalizeName($o->title) === $normOpt);
                        }
                    }

                    LegacyOptionMapping::updateOrCreate(
                        [
                            'organization_id' => $orgId,
                            'legacy_option_id' => (int) $optRow['legacy_option_id'],
                        ],
                        [
                            'legacy_service_mapping_id' => $mapping->id,
                            'legacy_option_uuid' => $optRow['legacy_option_uuid'] ?? null,
                            'legacy_option_title' => $optRow['legacy_option_title'] ?? 'Option',
                            'legacy_sqft_from' => $optRow['legacy_sqft_from'] ?? null,
                            'legacy_sqft_to' => $optRow['legacy_sqft_to'] ?? null,
                            'legacy_price' => $optRow['legacy_price'] ?? null,
                            'new_product_option_id' => $targetOpt?->id,
                            'is_verified' => (bool) ($optRow['is_verified'] ?? false) && $targetOpt !== null,
                        ]
                    );
                }

                $imported++;
            }
        });

        return [
            'imported' => $imported,
            'data' => $this->getMappingsWithCatalog($orgId),
        ];
    }

    /**
     * Check which legacy service IDs are missing a verified mapping before running Vendors or Orders phase.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getUnverifiedMappings(int $orgId, array $legacyServiceIds): array
    {
        if (empty($legacyServiceIds)) {
            return [];
        }

        $mappings = LegacyServiceMapping::where('organization_id', $orgId)
            ->whereIn('legacy_service_id', array_unique($legacyServiceIds))
            ->get()
            ->keyBy('legacy_service_id');

        $issues = [];
        foreach (array_unique($legacyServiceIds) as $lsId) {
            $m = $mappings->get($lsId);
            if (!$m) {
                $issues[] = ['legacy_service_id' => $lsId, 'reason' => 'Not discovered yet — run Discover Services first.'];
                continue;
            }
            if (!$m->is_verified) {
                $issues[] = ['legacy_service_id' => $lsId, 'name' => $m->legacy_service_name, 'reason' => 'Mapping is not verified/locked.'];
                continue;
            }
            if ($m->mapping_action === 'map_to_service' && !$m->new_service_id) {
                $issues[] = ['legacy_service_id' => $lsId, 'name' => $m->legacy_service_name, 'reason' => 'Missing target new service ID.'];
            }
        }

        return $issues;
    }

    public function getTargetCatalog(int $orgId)
    {
        return Service::withoutGlobalScopes()
            ->with(['productOptions' => fn ($q) => $q->orderBy('sort_order')->orderBy('id')])
            ->where(function ($q) use ($orgId) {
                $q->where('organization_id', $orgId)->orWhereNull('organization_id');
            })
            ->orderBy('sort_order')
            ->orderBy('name')
            ->get();
    }

    protected function fuzzyMatchService(string $legacyName, $newServices): ?array
    {
        $needle = $this->normalizeName($legacyName);
        if ($needle === '') {
            return null;
        }

        $best = null;
        $bestScore = 0;

        foreach ($newServices as $svc) {
            $hay = $this->normalizeName((string) $svc->name);
            if ($hay === $needle) {
                return ['id' => $svc->id, 'score' => 100];
            }
            similar_text($needle, $hay, $pct);
            if (str_contains($hay, $needle) || str_contains($needle, $hay)) {
                $pct = max($pct, 80);
            }
            if ($pct > $bestScore && $pct >= 62) {
                $bestScore = $pct;
                $best = ['id' => $svc->id, 'score' => $pct];
            }
        }

        return $best;
    }

    protected function fuzzyMatchOption(object $legacyOption, $targetOptions): ?ProductOption
    {
        $title = $this->normalizeName((string) ($legacyOption->title ?? ''));
        if ($title === '' || $title === '-') {
            return null;
        }

        foreach ($targetOptions as $opt) {
            if ($this->normalizeName((string) $opt->title) === $title) {
                return $opt;
            }
        }

        $best = null;
        $bestScore = 0;
        foreach ($targetOptions as $opt) {
            similar_text($title, $this->normalizeName((string) $opt->title), $pct);
            if ($pct > $bestScore && $pct >= 65) {
                $bestScore = $pct;
                $best = $opt;
            }
        }

        return $best;
    }

    protected function normalizeName(string $name): string
    {
        $s = strtolower(trim($name));
        $s = preg_replace('/[^a-z0-9]+/', ' ', $s) ?? '';
        return trim($s);
    }
}
