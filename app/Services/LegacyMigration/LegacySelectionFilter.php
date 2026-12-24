<?php

namespace App\Services\LegacyMigration;

use Illuminate\Support\Facades\DB;

class LegacySelectionFilter
{
    public function __construct(protected LegacyConnectionService $legacy) {}

    /**
     * Parse a freeform comma/space/newline separated selection string into IDs, typed IDs, and emails.
     */
    public static function parse(?string $rawFilter): array
    {
        $raw = trim((string) $rawFilter);
        if ($raw === '') {
            return [
                'ids' => [],
                'agent_ids' => [],
                'vendor_ids' => [],
                'emails' => [],
                'is_empty' => true,
            ];
        }

        $tokens = preg_split('/[\s,;]+/', $raw, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $ids = [];
        $agentIds = [];
        $vendorIds = [];
        $emails = [];

        foreach ($tokens as $tok) {
            $t = trim($tok);
            if ($t === '') {
                continue;
            }
            if (preg_match('/^agent:(\d+)$/i', $t, $m)) {
                $agentIds[] = (int) $m[1];
            } elseif (preg_match('/^vendor:(\d+)$/i', $t, $m)) {
                $vendorIds[] = (int) $m[1];
            } elseif (preg_match('/^#?(\d+)$/', $t, $m)) {
                $ids[] = (int) $m[1];
            } elseif (str_contains($t, '@')) {
                $emails[] = strtolower($t);
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));
        $agentIds = array_values(array_unique(array_filter($agentIds)));
        $vendorIds = array_values(array_unique(array_filter($vendorIds)));
        $emails = array_values(array_unique($emails));

        return [
            'ids' => $ids,
            'agent_ids' => $agentIds,
            'vendor_ids' => $vendorIds,
            'emails' => $emails,
            'is_empty' => empty($ids) && empty($agentIds) && empty($vendorIds) && empty($emails),
        ];
    }

    /**
     * Resolve exact legacy IDs to process for a phase when a pilot limit or explicit filter is set.
     * Returns null when neither filter nor limit is active (full phase run).
     */
    public function resolveIdsForPhase(
        int $orgId,
        string $phase,
        ?int $maxRecords,
        ?string $rawFilter,
        array $context = []
    ): ?array {
        $limit = ($maxRecords !== null && $maxRecords > 0) ? $maxRecords : null;
        $parsed = self::parse($rawFilter);

        if ($parsed['is_empty'] && $limit === null) {
            return null;
        }

        return match ($phase) {
            'agents' => ['agents' => $this->resolveAgents($orgId, $parsed, $limit)],
            'vendors' => ['vendors' => $this->resolveVendors($orgId, $parsed, $limit)],
            'orders' => ['orders' => $this->resolveOrders($orgId, $parsed, $limit, $context['in_scope_order_ids'] ?? [])],
            'branding' => $this->resolveBranding(
                $orgId,
                $parsed,
                $limit,
                (string) ($context['branding_scope'] ?? 'all'),
                $context['agent_candidate_ids'] ?? [],
                $context['vendor_candidate_ids'] ?? []
            ),
            default => null,
        };
    }

    protected function resolveAgents(int $orgId, array $parsed, ?int $limit): array
    {
        $conn = $this->legacy->connection();

        if (!$parsed['is_empty']) {
            $idList = array_values(array_unique(array_merge($parsed['ids'], $parsed['agent_ids'])));
            $emailIds = $this->lookupProfileIdsByEmails('Agent', 'agents', $parsed['emails']);
            $targetIds = array_values(array_unique(array_merge($idList, $emailIds)));
            if (empty($targetIds)) {
                return [];
            }

            $q = $conn->table('agents')
                ->whereNull('deleted_at')
                ->whereIn('id', $targetIds)
                ->orderBy('id');
            $matched = $q->pluck('id')->map(fn ($id) => (int) $id)->all();
            return $limit !== null ? array_slice($matched, 0, $limit) : $matched;
        }

        // Pilot "Next N unmigrated" mode
        $alreadyMapped = $this->getMappedLegacyIds($orgId, 'agent');
        $q = $conn->table('agents')->whereNull('deleted_at')->orderBy('id');
        if (!empty($alreadyMapped)) {
            $q->whereNotIn('id', $alreadyMapped);
        }
        return $q->limit($limit)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    protected function resolveVendors(int $orgId, array $parsed, ?int $limit): array
    {
        $conn = $this->legacy->connection();
        $hasIsDefault = $this->legacy->hasColumn('vendors', 'is_default');

        if (!$parsed['is_empty']) {
            $idList = array_values(array_unique(array_merge($parsed['ids'], $parsed['vendor_ids'])));
            $emailIds = $this->lookupProfileIdsByEmails('Vendor', 'vendors', $parsed['emails']);
            $targetIds = array_values(array_unique(array_merge($idList, $emailIds)));
            if (empty($targetIds)) {
                return [];
            }

            $q = $conn->table('vendors')
                ->whereNull('deleted_at')
                ->whereIn('id', $targetIds)
                ->orderBy('id');
            if ($hasIsDefault) {
                $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
            }
            $matched = $q->pluck('id')->map(fn ($id) => (int) $id)->all();
            return $limit !== null ? array_slice($matched, 0, $limit) : $matched;
        }

        // Pilot "Next N unmigrated" mode
        $alreadyMapped = $this->getMappedLegacyIds($orgId, 'vendor');
        $q = $conn->table('vendors')->whereNull('deleted_at')->orderBy('id');
        if ($hasIsDefault) {
            $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
        }
        if (!empty($alreadyMapped)) {
            $q->whereNotIn('id', $alreadyMapped);
        }
        return $q->limit($limit)->pluck('id')->map(fn ($id) => (int) $id)->all();
    }

    protected function resolveOrders(int $orgId, array $parsed, ?int $limit, array $inScopeOrderIds): array
    {
        $conn = $this->legacy->connection();
        $hasIsDefault = $this->legacy->hasColumn('orders', 'is_default');

        if (!$parsed['is_empty']) {
            $matched = [];

            if (!empty($parsed['ids'])) {
                $q = $conn->table('orders')->whereIn('id', $parsed['ids'])->orderBy('id');
                if ($hasIsDefault) {
                    $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
                }
                $matched = array_merge($matched, $q->pluck('id')->map(fn ($id) => (int) $id)->all());
            }

            if (!empty($parsed['emails']) && !empty($inScopeOrderIds)) {
                $agentIds = $this->lookupProfileIdsByEmails('Agent', 'agents', $parsed['emails']);
                if (!empty($agentIds)) {
                    $q = $conn->table('orders')
                        ->whereIn('id', $inScopeOrderIds)
                        ->whereIn('agent_id', $agentIds)
                        ->orderBy('id');
                    $matched = array_merge($matched, $q->pluck('id')->map(fn ($id) => (int) $id)->all());
                }
            }

            $matched = array_values(array_unique($matched));
            sort($matched);
            return $limit !== null ? array_slice($matched, 0, $limit) : $matched;
        }

        // Pilot "Next N unmigrated" mode
        $alreadyMapped = $this->getMappedLegacyIds($orgId, 'order');
        $remaining = array_values(array_diff($inScopeOrderIds, $alreadyMapped));
        sort($remaining);
        return array_slice($remaining, 0, $limit);
    }

    protected function resolveBranding(
        int $orgId,
        array $parsed,
        ?int $limit,
        string $scope,
        array $agentCandidates,
        array $vendorCandidates
    ): array {
        $matchedAgents = [];
        $matchedVendors = [];

        if (!$parsed['is_empty']) {
            $onlyTypedVendors = empty($parsed['ids']) && empty($parsed['agent_ids']) && empty($parsed['emails']) && !empty($parsed['vendor_ids']);
            $onlyTypedAgents = empty($parsed['ids']) && empty($parsed['vendor_ids']) && empty($parsed['emails']) && !empty($parsed['agent_ids']);

            if ($scope !== 'vendors' && !$onlyTypedVendors && !empty($agentCandidates)) {
                $aIdFilter = array_values(array_unique(array_merge($parsed['ids'], $parsed['agent_ids'])));
                $aEmailIds = $this->lookupProfileIdsByEmails('Agent', 'agents', $parsed['emails']);
                $wanted = array_values(array_unique(array_merge($aIdFilter, $aEmailIds)));
                $matchedAgents = array_values(array_intersect($agentCandidates, $wanted));
            }

            if ($scope !== 'agents' && !$onlyTypedAgents && !empty($vendorCandidates)) {
                $vIdFilter = array_values(array_unique(array_merge($parsed['ids'], $parsed['vendor_ids'])));
                $vEmailIds = $this->lookupProfileIdsByEmails('Vendor', 'vendors', $parsed['emails']);
                $wanted = array_values(array_unique(array_merge($vIdFilter, $vEmailIds)));
                $matchedVendors = array_values(array_intersect($vendorCandidates, $wanted));
            }

            if ($limit !== null) {
                $matchedAgents = array_slice($matchedAgents, 0, $limit);
                $leftover = max(0, $limit - count($matchedAgents));
                $matchedVendors = array_slice($matchedVendors, 0, $leftover);
            }

            return ['agents' => $matchedAgents, 'vendors' => $matchedVendors];
        }

        // Pilot "Next N unmigrated" mode — prioritize records whose agent/vendor is already migrated
        if ($scope !== 'vendors' && !empty($agentCandidates)) {
            $doneA = $this->getMappedLegacyIds($orgId, 'agent_branding');
            $migratedA = $this->getMappedLegacyIds($orgId, 'agent');
            $pendingA = array_values(array_diff($agentCandidates, $doneA));
            $readyA = array_values(array_intersect($pendingA, $migratedA));
            $notReadyA = array_values(array_diff($pendingA, $readyA));
            $matchedAgents = array_slice(array_merge($readyA, $notReadyA), 0, $limit);
        }

        if ($scope !== 'agents' && !empty($vendorCandidates)) {
            $leftover = max(0, $limit - count($matchedAgents));
            if ($leftover > 0) {
                $doneV = $this->getMappedLegacyIds($orgId, 'vendor_branding');
                $migratedV = $this->getMappedLegacyIds($orgId, 'vendor');
                $pendingV = array_values(array_diff($vendorCandidates, $doneV));
                $readyV = array_values(array_intersect($pendingV, $migratedV));
                $notReadyV = array_values(array_diff($pendingV, $readyV));
                $matchedVendors = array_slice(array_merge($readyV, $notReadyV), 0, $leftover);
            }
        }

        return ['agents' => $matchedAgents, 'vendors' => $matchedVendors];
    }

    protected function lookupProfileIdsByEmails(string $profileSuffix, string $profileTable, array $emails): array
    {
        if (empty($emails)) {
            return [];
        }
        $conn = $this->legacy->connection();
        $placeholders = implode(',', array_fill(0, count($emails), '?'));

        $fromProfile = $conn->table($profileTable)
            ->whereNull('deleted_at')
            ->whereRaw("LOWER(email) IN ({$placeholders})", $emails)
            ->pluck('id')
            ->map(fn ($id) => (int) $id)
            ->all();

        $fromUsers = $conn->table('users')
            ->where('profile_type', 'like', "%{$profileSuffix}")
            ->whereNull('deleted_at')
            ->whereRaw("LOWER(email) IN ({$placeholders})", $emails)
            ->pluck('profile_id')
            ->filter()
            ->map(fn ($id) => (int) $id)
            ->all();

        return array_values(array_unique(array_merge($fromProfile, $fromUsers)));
    }

    protected function getMappedLegacyIds(int $orgId, string $entityType): array
    {
        return DB::table('legacy_migration_maps')
            ->where('organization_id', $orgId)
            ->where('entity_type', $entityType)
            ->pluck('legacy_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }
}
