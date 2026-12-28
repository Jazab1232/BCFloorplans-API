<?php

namespace App\Services\LegacyMigration\Migrators;

use App\Models\Invoice;
use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\LegacyMigration\LegacyOptionMapping;
use App\Models\LegacyMigration\LegacyServiceMapping;
use App\Models\Order;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyLedgerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class OrderMigrator
{
    protected LegacyConnectionService $legacy;
    protected LegacyLedgerService $ledger;

    public function __construct(LegacyConnectionService $legacy, LegacyLedgerService $ledger)
    {
        $this->legacy = $legacy;
        $this->ledger = $ledger;
    }

    /**
     * Collect ordered list of in-scope legacy order IDs.
     */
    public function getInScopeOrderIds(string $launchDate, int $inFlightDays = 30, bool $includeActiveMatterport = true): array
    {
        $conn = $this->legacy->connection();
        $launch = Carbon::parse($launchDate)->startOfDay();
        $windowStart = $inFlightDays > 0 ? $launch->copy()->subDays($inFlightDays) : $launch->copy();

        $pseudoIds = $this->legacy->hasColumn('services', 'type')
            ? $conn->table('services')->whereIn('type', ['REST_BREAK', 'LUNCH_BREAK', 'DAY_BREAK', 'TRAVEL_TIME'])->pluck('id')->all()
            : [];

        $hasOrderIsDefault = $this->legacy->hasColumn('orders', 'is_default');

        $q = $conn->table('order_schedules')
            ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
            ->whereNull('order_schedules.deleted_at')
            ->where('order_schedules.start', '>=', $windowStart->toDateTimeString());
        if ($hasOrderIsDefault) {
            $q->where(fn ($sub) => $sub->where('orders.is_default', 0)->orWhereNull('orders.is_default'));
        }
        if (!empty($pseudoIds)) {
            $q->whereNotIn('order_schedules.service_id', $pseudoIds);
        }

        $ids = $q->distinct()->pluck('order_schedules.order_id')->map(fn ($id) => (int) $id)->all();

        // Include orders with active/upcoming Matterport hosting renewals
        if ($includeActiveMatterport && $this->legacy->hasTable('tour_projects')) {
            if ($this->legacy->hasColumn('order_schedules', 'matterport_renewal_date')) {
                $mpIds = $conn->table('order_schedules')
                    ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
                    ->whereNull('order_schedules.deleted_at')
                    ->whereNotNull('order_schedules.matterport_renewal_date')
                    ->where('order_schedules.matterport_renewal_date', '>=', $launch->copy()->subDays(30)->toDateString())
                    ->when($hasOrderIsDefault, fn ($sub) => $sub->where(fn ($w) => $w->where('orders.is_default', 0)->orWhereNull('orders.is_default')))
                    ->distinct()
                    ->pluck('order_schedules.order_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $ids = array_merge($ids, $mpIds);
            }

            if ($this->legacy->hasTable('matterport_renewals') && $this->legacy->hasColumn('matterport_renewals', 'order_schedule_id')) {
                $renIds = $conn->table('matterport_renewals')
                    ->join('order_schedules', 'order_schedules.id', '=', 'matterport_renewals.order_schedule_id')
                    ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
                    ->whereNull('order_schedules.deleted_at')
                    ->when($hasOrderIsDefault, fn ($sub) => $sub->where(fn ($w) => $w->where('orders.is_default', 0)->orWhereNull('orders.is_default')))
                    ->distinct()
                    ->pluck('order_schedules.order_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
                $ids = array_merge($ids, $renIds);
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        return $ids;
    }

    public function getReferencedLegacyServiceIds(string $launchDate, int $inFlightDays = 30, bool $includeActiveMatterport = true, ?array $onlyOrderIds = null): array
    {
        $orderIds = $onlyOrderIds ?? $this->getInScopeOrderIds($launchDate, $inFlightDays, $includeActiveMatterport);
        if (empty($orderIds)) {
            return [];
        }
        return $this->legacy->connection()
            ->table('order_schedules')
            ->whereIn('order_id', $orderIds)
            ->whereNull('deleted_at')
            ->distinct()
            ->pluck('service_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Analyze missing agent, vendor, and service-mapping dependencies for a set of legacy orders.
     */
    public function analyzeOrderDependencies(int $orgId, array $orderIds): array
    {
        $orderIds = array_values(array_unique(array_filter(array_map('intval', $orderIds))));
        if (empty($orderIds)) {
            return [
                'missing_agents' => [],
                'missing_vendors' => [],
                'matched_existing_agents' => [],
                'matched_existing_vendors' => [],
                'unmapped_services' => [],
            ];
        }

        $conn = $this->legacy->connection();
        $orders = $conn->table('orders')->whereIn('id', $orderIds)->get(['id', 'agent_id']);

        // 1. Collect primary agent IDs and co-agent IDs (via tour_projects.co_agent_id)
        $agentIds = [];
        foreach ($orders as $o) {
            if (!empty($o->agent_id)) {
                $agentIds[(int) $o->agent_id] = true;
            }
        }

        if ($this->legacy->hasTable('tour_projects') && $this->legacy->hasColumn('tour_projects', 'co_agent_id')) {
            $rawCoAgentIds = $conn->table('tour_projects')
                ->whereIn('order_id', $orderIds)
                ->whereNull('deleted_at')
                ->whereNotNull('co_agent_id')
                ->pluck('co_agent_id')
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            if (!empty($rawCoAgentIds)) {
                $coMap = $this->resolveLegacyUserIdsToAgentIds($rawCoAgentIds);
                foreach ($coMap as $resolvedAgentId) {
                    if ($resolvedAgentId > 0) {
                        $agentIds[$resolvedAgentId] = true;
                    }
                }
            }
        }

        $allAgentIds = array_keys($agentIds);
        $migratedAgentIds = !empty($allAgentIds)
            ? DB::table('legacy_migration_maps')
                ->where('organization_id', $orgId)
                ->where('entity_type', 'agent')
                ->whereIn('legacy_id', $allAgentIds)
                ->pluck('legacy_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];
        $missingAgentIds = array_values(array_diff($allAgentIds, $migratedAgentIds));
        sort($missingAgentIds);

        $agentLookup = $this->loadLegacyPersonLookup('agents', 'Agent', $missingAgentIds);
        $matchedAgentsByEmail = $this->findExistingTargetPeopleByEmail($orgId, 'agents', $agentLookup);
        $missingAgents = [];
        $matchedExistingAgents = [];
        foreach ($missingAgentIds as $aid) {
            $info = $agentLookup[$aid] ?? ['legacy_id' => $aid, 'name' => "Agent #{$aid}", 'email' => null];
            if (isset($matchedAgentsByEmail[$aid])) {
                $existing = $matchedAgentsByEmail[$aid];
                $matchedExistingAgents[] = [
                    'legacy_id' => $aid,
                    'legacy_name' => $info['name'],
                    'target_id' => $existing['id'],
                    'target_name' => $existing['name'],
                    'email' => $existing['email'],
                ];
            } else {
                $missingAgents[] = $info;
            }
        }

        // 2. Schedules, service mappings, and non-default vendor dependencies
        $schedules = $conn->table('order_schedules')
            ->whereIn('order_id', $orderIds)
            ->whereNull('deleted_at')
            ->get(['id', 'order_id', 'service_id', 'vendor_id']);

        $serviceMappings = LegacyServiceMapping::where('organization_id', $orgId)
            ->get()
            ->keyBy('legacy_service_id');

        $pseudoServiceIds = [];
        $distinctServiceIds = [];
        foreach ($schedules as $s) {
            $sid = (int) $s->service_id;
            if ($sid <= 0) {
                continue;
            }
            $distinctServiceIds[$sid] = true;
            $m = $serviceMappings->get($sid);
            if ($m && in_array($m->mapping_action, ['vendor_break', 'ignore'], true)) {
                $pseudoServiceIds[$sid] = true;
            }
        }

        $serviceNameLookup = $this->loadLegacyServiceNames(array_keys($distinctServiceIds));
        $unmappedServices = [];
        foreach (array_keys($distinctServiceIds) as $sid) {
            $m = $serviceMappings->get($sid);
            $reason = null;
            if (!$m) {
                $reason = 'No mapping configured';
            } elseif (!$m->is_verified) {
                $reason = 'Mapping not verified';
            } elseif ($m->mapping_action === 'map_to_service' && empty($m->new_service_id)) {
                $reason = 'No target service selected';
            }
            if ($reason !== null) {
                $unmappedServices[] = [
                    'legacy_service_id' => $sid,
                    'name' => $serviceNameLookup[$sid] ?? "Service #{$sid}",
                    'reason' => $reason,
                ];
            }
        }
        usort($unmappedServices, fn ($a, $b) => $a['legacy_service_id'] <=> $b['legacy_service_id']);

        // Default placeholder vendors are excluded
        $defaultVendorIds = $this->legacy->hasColumn('vendors', 'is_default')
            ? $conn->table('vendors')->where('is_default', 1)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];
        $defaultVendorSet = array_flip($defaultVendorIds);

        $vendorIds = [];
        foreach ($schedules as $s) {
            $sid = (int) $s->service_id;
            $vid = (int) ($s->vendor_id ?? 0);
            if ($vid <= 0 || isset($pseudoServiceIds[$sid]) || isset($defaultVendorSet[$vid])) {
                continue;
            }
            $vendorIds[$vid] = true;
        }

        $allVendorIds = array_keys($vendorIds);
        $migratedVendorIds = !empty($allVendorIds)
            ? DB::table('legacy_migration_maps')
                ->where('organization_id', $orgId)
                ->where('entity_type', 'vendor')
                ->whereIn('legacy_id', $allVendorIds)
                ->pluck('legacy_id')
                ->map(fn ($id) => (int) $id)
                ->all()
            : [];
        $missingVendorIds = array_values(array_diff($allVendorIds, $migratedVendorIds));
        sort($missingVendorIds);

        $vendorLookup = $this->loadLegacyPersonLookup('vendors', 'Vendor', $missingVendorIds);
        $matchedVendorsByEmail = $this->findExistingTargetPeopleByEmail($orgId, 'vendors', $vendorLookup);
        $missingVendors = [];
        $matchedExistingVendors = [];
        $trulyMissingVendorEmails = [];
        foreach ($missingVendorIds as $vid) {
            $info = $vendorLookup[$vid] ?? ['legacy_id' => $vid, 'name' => "Vendor #{$vid}", 'email' => null];
            if (isset($matchedVendorsByEmail[$vid])) {
                $existing = $matchedVendorsByEmail[$vid];
                $matchedExistingVendors[] = [
                    'legacy_id' => $vid,
                    'legacy_name' => $info['name'],
                    'target_id' => $existing['id'],
                    'target_name' => $existing['name'],
                    'email' => $existing['email'],
                ];
            } else {
                $missingVendors[] = $info;
                if (!empty($info['email'])) {
                    $trulyMissingVendorEmails[] = strtolower(trim((string) $info['email']));
                }
            }
        }

        // Annotate truly missing vendors if their email already exists under another portal role (agent/admin)
        if (!empty($trulyMissingVendorEmails)) {
            $otherRoles = $this->findOtherRoleEmails($orgId, $trulyMissingVendorEmails);
            foreach ($missingVendors as &$mv) {
                $em = strtolower(trim((string) ($mv['email'] ?? '')));
                if ($em !== '' && !empty($otherRoles[$em])) {
                    $mv['other_roles'] = $otherRoles[$em];
                }
            }
            unset($mv);
        }

        return [
            'missing_agents' => $missingAgents,
            'missing_vendors' => $missingVendors,
            'matched_existing_agents' => $matchedExistingAgents,
            'matched_existing_vendors' => $matchedExistingVendors,
            'unmapped_services' => $unmappedServices,
        ];
    }

    /**
     * Match unmapped legacy agents/vendors against existing target accounts by LOWER(email)
     * so manually created accounts are linked non-destructively without overwriting profiles.
     */
    protected function findExistingTargetPeopleByEmail(int $orgId, string $table, array $legacyPersonLookup): array
    {
        if (empty($legacyPersonLookup)) {
            return [];
        }

        $emails = [];
        foreach ($legacyPersonLookup as $info) {
            $email = strtolower(trim((string) ($info['email'] ?? '')));
            if ($email !== '') {
                $emails[$email] = true;
            }
        }
        if (empty($emails)) {
            return [];
        }

        $rows = DB::table($table)
            ->where('organization_id', $orgId)
            ->whereIn(DB::raw('LOWER(email)'), array_keys($emails))
            ->get(['id', 'uuid', 'first_name', 'last_name', 'email']);

        $byEmail = [];
        foreach ($rows as $row) {
            $em = strtolower(trim((string) ($row->email ?? '')));
            if ($em === '' || isset($byEmail[$em])) {
                continue;
            }
            $name = trim(((string) ($row->first_name ?? '')) . ' ' . ((string) ($row->last_name ?? '')));
            $byEmail[$em] = [
                'id' => (int) $row->id,
                'uuid' => (string) ($row->uuid ?? ''),
                'name' => $name !== '' ? $name : $em,
                'email' => $em,
            ];
        }

        $matched = [];
        foreach ($legacyPersonLookup as $legacyId => $info) {
            $email = strtolower(trim((string) ($info['email'] ?? '')));
            if ($email !== '' && isset($byEmail[$email])) {
                $matched[(int) $legacyId] = $byEmail[$email];
            }
        }

        return $matched;
    }

    /**
     * Check whether emails exist in target agents/users tables (for cross-role informational warnings).
     */
    protected function findOtherRoleEmails(int $orgId, array $emails): array
    {
        $emails = array_values(array_unique(array_filter(array_map(fn ($e) => strtolower(trim((string) $e)), $emails))));
        if (empty($emails)) {
            return [];
        }

        $result = [];
        $agentEmails = DB::table('agents')
            ->where('organization_id', $orgId)
            ->whereIn(DB::raw('LOWER(email)'), $emails)
            ->pluck('email')
            ->all();
        foreach ($agentEmails as $em) {
            $k = strtolower(trim((string) $em));
            $result[$k][] = 'agent';
        }

        $adminEmails = DB::table('users')
            ->whereIn(DB::raw('LOWER(email)'), $emails)
            ->where(fn ($q) => $q->where('organization_id', $orgId)->orWhereNull('organization_id'))
            ->pluck('email')
            ->all();
        foreach ($adminEmails as $em) {
            $k = strtolower(trim((string) $em));
            $result[$k][] = 'admin';
        }

        return $result;
    }

    /**
     * Resolve a single legacy agent/vendor to an existing target record by email,
     * recording a non-destructive legacy_migration_maps link without overwriting profile fields.
     */
    protected function tryAutoLinkPersonByEmail(
        LegacyMigrationRun $run,
        int $orgId,
        string $entityType,
        string $table,
        string $profileKeyword,
        int $legacyId
    ): ?object {
        if ($legacyId <= 0) {
            return null;
        }

        $lookup = $this->loadLegacyPersonLookup($table, $profileKeyword, [$legacyId]);
        $info = $lookup[$legacyId] ?? null;
        $email = strtolower(trim((string) ($info['email'] ?? '')));
        if ($email === '') {
            return null;
        }

        $existing = DB::table($table)
            ->where('organization_id', $orgId)
            ->whereRaw('LOWER(email) = ?', [$email])
            ->first(['id', 'uuid', 'first_name', 'last_name', 'email']);

        if (!$existing) {
            return null;
        }

        $legacyUuid = null;
        if ($this->legacy->hasTable($table) && $this->legacy->hasColumn($table, 'uuid')) {
            $legacyUuid = $this->legacy->connection()->table($table)->where('id', $legacyId)->value('uuid');
        }

        $hash = LegacyLedgerService::hashPayload(['auto_linked_by_email', $entityType, $email, (int) $existing->id]);
        $this->ledger->recordMap(
            $run,
            $orgId,
            $entityType,
            $legacyId,
            $legacyUuid ? (string) $legacyUuid : null,
            (int) $existing->id,
            (string) $existing->uuid,
            $hash
        );

        $targetName = trim(((string) ($existing->first_name ?? '')) . ' ' . ((string) ($existing->last_name ?? ''))) ?: $email;
        $this->ledger->log(
            $run,
            'info',
            "Linked legacy {$entityType} #{$legacyId} to existing {$entityType} #{$existing->id} ({$targetName} <{$email}>) by email without overwriting profile.",
            $entityType,
            $legacyId,
            $legacyUuid ? (string) $legacyUuid : null,
            (int) $existing->id
        );

        return (object) [
            'new_id' => (int) $existing->id,
            'new_uuid' => (string) $existing->uuid,
        ];
    }

    /**
     * Resolve legacy tour_projects.co_agent_id (users.id or direct agents.id) to legacy agents.id.
     */
    protected function resolveLegacyUserIdsToAgentIds(array $rawIds): array
    {
        $rawIds = array_values(array_unique(array_filter(array_map('intval', $rawIds))));
        if (empty($rawIds)) {
            return [];
        }

        $conn = $this->legacy->connection();
        $resolved = [];
        $users = $conn->table('users')
            ->whereIn('id', $rawIds)
            ->get(['id', 'profile_type', 'profile_id'])
            ->keyBy('id');

        $fallbackIds = [];
        foreach ($rawIds as $rid) {
            $u = $users->get($rid);
            if ($u && !empty($u->profile_id)) {
                $profileType = (string) ($u->profile_type ?? '');
                if ($profileType === '' || str_contains($profileType, 'Agent')) {
                    $resolved[$rid] = (int) $u->profile_id;
                    continue;
                }
            }
            $fallbackIds[] = $rid;
        }

        if (!empty($fallbackIds) && $this->legacy->hasTable('agents')) {
            $directAgents = $conn->table('agents')
                ->whereIn('id', $fallbackIds)
                ->pluck('id')
                ->map(fn ($id) => (int) $id)
                ->all();
            foreach ($directAgents as $aid) {
                $resolved[$aid] = $aid;
            }
        }

        return $resolved;
    }

    /**
     * Batch-load legacy agent or vendor display info (id, name, email) for diagnostics.
     */
    protected function loadLegacyPersonLookup(string $table, string $profileKeyword, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));
        if (empty($ids) || !$this->legacy->hasTable($table)) {
            return [];
        }

        $conn = $this->legacy->connection();
        $select = ['id'];
        foreach (['first_name', 'last_name', 'email'] as $col) {
            if ($this->legacy->hasColumn($table, $col)) {
                $select[] = $col;
            }
        }
        $rows = $conn->table($table)->whereIn('id', $ids)->get($select);

        $userEmails = [];
        if ($this->legacy->hasTable('users') && $this->legacy->hasColumn('users', 'profile_id')) {
            $uq = $conn->table('users')
                ->whereIn('profile_id', $ids)
                ->where('profile_type', 'like', "%{$profileKeyword}%");
            if ($this->legacy->hasColumn('users', 'deleted_at')) {
                $uq->whereNull('deleted_at');
            }
            $userEmails = $uq->pluck('email', 'profile_id')->all();
        }

        $lookup = [];
        foreach ($rows as $row) {
            $id = (int) $row->id;
            $name = trim(((string) ($row->first_name ?? '')) . ' ' . ((string) ($row->last_name ?? '')));
            $email = trim((string) (($userEmails[$id] ?? '') ?: ($row->email ?? '')));
            $lookup[$id] = [
                'legacy_id' => $id,
                'name' => $name !== '' ? $name : "{$profileKeyword} #{$id}",
                'email' => $email !== '' ? strtolower($email) : null,
            ];
        }

        return $lookup;
    }

    protected function loadLegacyServiceNames(array $serviceIds): array
    {
        $serviceIds = array_values(array_unique(array_filter(array_map('intval', $serviceIds))));
        if (empty($serviceIds) || !$this->legacy->hasTable('services')) {
            return [];
        }
        $nameCol = $this->legacy->hasColumn('services', 'service_name') ? 'service_name' : 'name';
        return $this->legacy->connection()
            ->table('services')
            ->whereIn('id', $serviceIds)
            ->pluck($nameCol, 'id')
            ->map(fn ($n) => (string) $n)
            ->all();
    }

    protected function loadLegacyOptionInfo(array $optionIds): array
    {
        $optionIds = array_values(array_unique(array_filter(array_map('intval', $optionIds))));
        if (empty($optionIds) || !$this->legacy->hasTable('service_options')) {
            return [];
        }
        $select = ['id', 'service_id'];
        if ($this->legacy->hasColumn('service_options', 'title')) {
            $select[] = 'title';
        }
        if ($this->legacy->hasColumn('service_options', 'price')) {
            $select[] = 'price';
        }
        $rows = $this->legacy->connection()
            ->table('service_options')
            ->whereIn('id', $optionIds)
            ->get($select);

        $map = [];
        foreach ($rows as $row) {
            $map[(int) $row->id] = [
                'title' => trim((string) ($row->title ?? "Option #{$row->id}")),
                'price' => isset($row->price) ? (float) $row->price : null,
            ];
        }
        return $map;
    }

    /**
     * Pure transformation function shared by Preview UI and real execution.
     */
    public function transformOrder(
        object $legacyOrder,
        $schedules,
        ?object $project,
        array $paymentSummary,
        array $tourLinks,
        int $orgId,
        string $launchDate,
        $serviceMappings,
        $optionMappings,
        array $defaultVendorIds,
        array $extraContext = []
    ): array {
        $warnings = [];
        $validations = [];
        $launch = Carbon::parse($launchDate)->startOfDay();

        // Parse address/city/province
        $city = 'Vancouver';
        $province = trim((string) ($legacyOrder->property_state ?? '')) ?: 'BC';
        if (!empty($legacyOrder->address_map_details)) {
            $mapJson = is_string($legacyOrder->address_map_details)
                ? json_decode($legacyOrder->address_map_details, true)
                : (array) $legacyOrder->address_map_details;
            if (is_array($mapJson)) {
                $city = $mapJson['city'] ?? $mapJson['locality'] ?? $city;
                $province = $mapJson['province'] ?? $mapJson['state'] ?? $province;
            }
        }

        $sqft = (int) ($legacyOrder->actual_area_in_sqft ?? 0)
            ?: (int) ($project->tour_sqft ?? 0)
            ?: (int) ($legacyOrder->area_in_sqft ?? 0);

        $propertyAttrs = [
            'organization_id' => $orgId,
            'address' => trim((string) ($legacyOrder->property_address_1 ?: $legacyOrder->property_address ?: 'Unknown Address')),
            'suite' => !empty($legacyOrder->apartment_number) ? trim((string) $legacyOrder->apartment_number) : null,
            'city' => (string) $city,
            'province' => (string) $province,
            'postal_code' => !empty($legacyOrder->property_post_code) ? trim((string) $legacyOrder->property_post_code) : null,
            'country' => 'Canada',
            'square_footage' => $sqft > 0 ? $sqft : null,
            'latitude' => isset($legacyOrder->latitude) && is_numeric($legacyOrder->latitude) ? (float) $legacyOrder->latitude : null,
            'longitude' => isset($legacyOrder->longitude) && is_numeric($legacyOrder->longitude) ? (float) $legacyOrder->longitude : null,
            'tour_activated' => (bool) ($project && in_array(strtoupper((string) ($project->tour_status ?? '')), ['ACTIVE', 'LIVE', 'PHOTOS_READY'], true)),
            'status' => true,
        ];

        $coAgent = $extraContext['co_agent'] ?? null;
        if (is_array($coAgent) && !empty($coAgent['email'])) {
            $propertyAttrs['co_agents'] = [strtolower(trim((string) $coAgent['email']))];
        }

        // Build notes JSON
        $notes = [];
        if (!empty($legacyOrder->notes)) {
            $notes[] = [
                'name' => 'Legacy Order Notes',
                'note' => trim((string) $legacyOrder->notes),
                'date' => (string) ($legacyOrder->created_at ?? now()->toDateString()),
                'internal' => false,
            ];
        }
        if (!empty($legacyOrder->site_contact_name) || !empty($legacyOrder->site_contact_phone)) {
            $notes[] = [
                'name' => 'Site Contact',
                'note' => trim(($legacyOrder->site_contact_name ?? '') . ' ' . ($legacyOrder->site_contact_phone ?? '')),
                'date' => (string) ($legacyOrder->created_at ?? now()->toDateString()),
                'internal' => false,
            ];
        }
        foreach (($extraContext['schedule_comments'] ?? []) as $comment) {
            $commentNote = trim((string) ($comment['note'] ?? ''));
            if ($commentNote === '') {
                continue;
            }
            $notes[] = [
                'name' => !empty($comment['author']) ? trim((string) $comment['author']) : 'Legacy Schedule Comment',
                'note' => $commentNote,
                'date' => (string) ($comment['date'] ?? ($legacyOrder->created_at ?? now()->toDateString())),
                'internal' => false,
            ];
        }

        $legacyServiceNames = $extraContext['service_names'] ?? [];
        $legacyOptionInfo = $extraContext['option_info'] ?? [];

        // Map schedules -> order_services & order_slots
        $mappedServices = [];
        $hasFutureSlot = false;
        $googleRefIds = [];

        foreach ($schedules as $s) {
            $m = $serviceMappings->get((int) $s->service_id);
            if (!$m || $m->mapping_action !== 'map_to_service' || !$m->new_service_id) {
                continue;
            }
            $optMap = !empty($s->service_option_id) ? $optionMappings->get((int) $s->service_option_id) : null;
            $newOptionId = $optMap?->new_product_option_id ? (int) $optMap->new_product_option_id : null;
            $scheduleAmount = round((float) ($s->price ?? 0) + (float) ($s->setup_fee ?? 0), 2);

            if (!empty($s->service_option_id) && $newOptionId === null) {
                $svcName = $legacyServiceNames[(int) $s->service_id] ?? ($m->legacy_service_name ?? "Service #{$s->service_id}");
                $optMeta = $legacyOptionInfo[(int) $s->service_option_id] ?? null;
                $optTitle = $optMeta['title'] ?? ($optMap?->legacy_option_title ?? "Option #{$s->service_option_id}");
                $formattedAmt = number_format($scheduleAmount, 2, '.', '');
                $notes[] = [
                    'name' => 'Legacy Pricing Option',
                    'note' => "{$svcName}: {$optTitle} (\${$formattedAmt})",
                    'date' => (string) ($legacyOrder->created_at ?? now()->toDateString()),
                    'internal' => false,
                ];
            }

            $start = Carbon::parse($s->start);
            $end = Carbon::parse($s->end);
            if ($start->gte($launch)) {
                $hasFutureSlot = true;
            }
            if (!empty($s->google_ref_id)) {
                $googleRefIds[] = (string) $s->google_ref_id;
            }

            $isPlaceholderVendor = in_array((int) $s->vendor_id, $defaultVendorIds, true) || empty($s->vendor_id);
            $mappedServices[] = [
                'legacy_schedule_id' => (int) $s->id,
                'legacy_schedule_uuid' => $s->uuid ?? null,
                'legacy_vendor_id' => $isPlaceholderVendor ? null : (int) $s->vendor_id,
                'new_service_id' => (int) $m->new_service_id,
                'new_option_id' => $newOptionId,
                'amount' => $scheduleAmount,
                'date' => $start->toDateString(),
                'start_time' => $start->format('H:i:s'),
                'end_time' => $end->format('H:i:s'),
                'duration' => max(15, (int) $start->diffInMinutes($end)),
                'travel' => (string) ($s->travel_time_minutes ?? 0),
                'distance' => (string) ($s->travel_distance ?? 0),
                'is_completed' => (bool) $end->lt($launch),
                'matterport_renewal_date' => $s->matterport_renewal_date ?? null,
            ];
        }

        $totalAmount = round((float) ($legacyOrder->net_amount ?? $legacyOrder->total_amount ?? 0), 2);
        $paidAmount = round((float) ($paymentSummary['paid_amount'] ?? 0), 2);
        $paymentStatus = $paymentSummary['status'] ?? 'UNPAID';
        if ($paidAmount <= 0) {
            $paymentStatus = 'UNPAID';
        } elseif ($totalAmount > 0 && $paidAmount >= ($totalAmount - 0.01)) {
            $paymentStatus = 'PAID';
        } else {
            $paymentStatus = 'PARTIAL';
        }

        $orderStatus = $hasFutureSlot
            ? 'Processing'
            : (($project && strtoupper((string) ($project->project_status ?? '')) === 'COMPLETED') ? 'Completed' : 'In Progress');

        $orderUuid = !empty($legacyOrder->uuid) && Str::isUuid((string) $legacyOrder->uuid)
            ? (string) $legacyOrder->uuid
            : (string) Str::uuid();

        $orderAttrs = [
            'uuid' => $orderUuid,
            'organization_id' => $orgId,
            'amount' => $totalAmount,
            'paid_amount' => $paidAmount,
            'payment_status' => $paymentStatus,
            'order_status' => $orderStatus,
            'property_address' => trim((string) ($legacyOrder->property_address ?: $propertyAttrs['address'])),
            'lock_materials' => (bool) ($paymentStatus !== 'PAID'),
            'release_media_before_payment' => false,
            'notes' => !empty($notes) ? $notes : null,
            'co_agents' => is_array($coAgent) ? [$coAgent] : null,
            'split_invoice' => (bool) ($project && !empty($project->co_agent_id) && (float) ($project->co_agent_invoice_percentage ?? 0) > 0),
            'meta' => [
                'legacy' => [
                    'order_id' => (int) $legacyOrder->id,
                    'project_id' => $project ? (int) $project->id : null,
                    'project_uuid' => $project->uuid ?? null,
                    'invoice_numbers' => $paymentSummary['invoice_numbers'] ?? [],
                    'google_ref_ids' => array_values(array_unique($googleRefIds)),
                ],
            ],
        ];

        $hasMatterportRenewal = collect($mappedServices)->contains(fn ($s) => !empty($s['matterport_renewal_date']));
        $shouldBuildTour = $project !== null || !empty($tourLinks) || $hasMatterportRenewal;

        $validations[] = ['status' => 'ok', 'label' => count($mappedServices) . ' service/slot(s) mapped'];
        $validations[] = ['status' => 'ok', 'label' => "Payment: {$paymentStatus} (\${$paidAmount})"];
        $validations[] = ['status' => 'ok', 'label' => "Order status: {$orderStatus}"];
        if (is_array($coAgent)) {
            $validations[] = ['status' => 'ok', 'label' => 'Co-agent linked: ' . ($coAgent['email'] ?: $coAgent['name'])];
        }
        if (!empty($tourLinks)) {
            $validations[] = ['status' => 'ok', 'label' => count($tourLinks) . ' third-party tour link(s)'];
        }
        if ($hasMatterportRenewal) {
            $validations[] = ['status' => 'ok', 'label' => 'Active Matterport renewal date detected'];
        }
        if ($hasFutureSlot) {
            $validations[] = ['status' => 'ok', 'label' => 'Contains future job(s)'];
        }

        return [
            'property' => $propertyAttrs,
            'order' => $orderAttrs,
            'services' => $mappedServices,
            'tour' => $shouldBuildTour ? [
                'uuid' => ($project && !empty($project->uuid) && Str::isUuid((string) $project->uuid))
                    ? (string) $project->uuid
                    : (string) Str::uuid(),
                'is_publish' => $project
                    ? (bool) in_array(strtoupper((string) ($project->tour_status ?? '')), ['ACTIVE', 'LIVE'], true)
                    : !empty($tourLinks),
                'areas' => array_values(array_filter([
                    $sqft > 0 ? ['type' => 'main', 'footage' => $sqft, 'custom_title' => 'Main'] : null,
                    ($project && ((int) ($project->tour_additional_1_sqft ?? 0)) > 0) ? ['type' => 'additional', 'footage' => (int) $project->tour_additional_1_sqft, 'custom_title' => 'Additional 1'] : null,
                    ($project && ((int) ($project->tour_additional_2_sqft ?? 0)) > 0) ? ['type' => 'additional', 'footage' => (int) $project->tour_additional_2_sqft, 'custom_title' => 'Additional 2'] : null,
                ])),
            ] : null,
            'tour_links' => $tourLinks,
            'warnings' => $warnings,
            'validations' => $validations,
        ];
    }

    /**
     * Process one chunk of in-scope legacy orders.
     */
    public function processChunk(
        LegacyMigrationRun $run,
        int $offset,
        int $limit,
        string $launchDate,
        int $inFlightDays = 30,
        bool $includeActiveMatterport = true,
        ?array $onlyIds = null
    ): array {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $conn = $this->legacy->connection();

        $allOrderIds = $onlyIds ?? $this->getInScopeOrderIds($launchDate, $inFlightDays, $includeActiveMatterport);
        $sliceIds = array_slice($allOrderIds, $offset, $limit);
        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];

        if (empty($sliceIds)) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $orders = $conn->table('orders')->whereIn('id', $sliceIds)->orderBy('id')->get();
        $schedulesByOrder = $conn->table('order_schedules')
            ->whereIn('order_id', $sliceIds)
            ->whereNull('deleted_at')
            ->orderBy('start')
            ->get()
            ->groupBy('order_id');

        $projectsByOrder = $this->legacy->hasTable('tour_projects')
            ? $conn->table('tour_projects')
                ->whereIn('order_id', $sliceIds)
                ->whereNull('deleted_at')
                ->get()
                ->keyBy('order_id')
            : collect();

        $defaultVendorIds = $this->legacy->hasColumn('vendors', 'is_default')
            ? $conn->table('vendors')->where('is_default', 1)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $serviceMappings = LegacyServiceMapping::where('organization_id', $orgId)->get()->keyBy('legacy_service_id');
        $optionMappings = LegacyOptionMapping::where('organization_id', $orgId)->get()->keyBy('legacy_option_id');
        $fallbackUserId = $run->initiated_by_user_id
            ?? DB::table('users')->where('organization_id', $orgId)->value('id')
            ?? DB::table('users')->value('id');

        $allSchedules = $schedulesByOrder->flatten(1);
        $allScheduleIds = $allSchedules->pluck('id')->map(fn ($id) => (int) $id)->all();
        $commentsBySchedule = $this->fetchScheduleCommentsForOrders($allScheduleIds);

        $chunkServiceIds = $allSchedules->pluck('service_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $chunkOptionIds = $allSchedules->pluck('service_option_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
        $serviceNameLookup = $this->loadLegacyServiceNames($chunkServiceIds);
        $optionInfoLookup = $this->loadLegacyOptionInfo($chunkOptionIds);

        // Pre-load chunk lookups for fast per-order dry-run diagnostics
        $defaultVendorSet = array_flip($defaultVendorIds);
        $dryAgentLookup = [];
        $dryVendorLookup = [];
        $dryMigratedAgents = [];
        $dryMigratedVendors = [];
        $dryExistingAgentsByEmail = [];
        $dryExistingVendorsByEmail = [];
        $dryCoAgentByOrder = [];

        if ($isDryRun) {
            $chunkAgentIds = $orders->pluck('agent_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
            $rawCoIds = $projectsByOrder->pluck('co_agent_id')->map(fn ($id) => (int) $id)->filter()->unique()->values()->all();
            $coResolved = $this->resolveLegacyUserIdsToAgentIds($rawCoIds);
            foreach ($projectsByOrder as $oid => $proj) {
                if (!empty($proj->co_agent_id) && isset($coResolved[(int) $proj->co_agent_id])) {
                    $dryCoAgentByOrder[(int) $oid] = $coResolved[(int) $proj->co_agent_id];
                    $chunkAgentIds[] = $coResolved[(int) $proj->co_agent_id];
                }
            }
            $chunkAgentIds = array_values(array_unique(array_filter($chunkAgentIds)));
            $dryAgentLookup = $this->loadLegacyPersonLookup('agents', 'Agent', $chunkAgentIds);
            $dryMigratedAgents = !empty($chunkAgentIds)
                ? array_flip(DB::table('legacy_migration_maps')
                    ->where('organization_id', $orgId)
                    ->where('entity_type', 'agent')
                    ->whereIn('legacy_id', $chunkAgentIds)
                    ->pluck('legacy_id')
                    ->map(fn ($id) => (int) $id)
                    ->all())
                : [];
            $unmappedChunkAgentLookup = array_filter(
                $dryAgentLookup,
                fn ($id) => !isset($dryMigratedAgents[$id]),
                ARRAY_FILTER_USE_KEY
            );
            $dryExistingAgentsByEmail = $this->findExistingTargetPeopleByEmail($orgId, 'agents', $unmappedChunkAgentLookup);

            $chunkVendorIds = [];
            foreach ($allSchedules as $s) {
                $sid = (int) $s->service_id;
                $m = $serviceMappings->get($sid);
                if ($m && in_array($m->mapping_action, ['vendor_break', 'ignore'], true)) {
                    continue;
                }
                $vid = (int) ($s->vendor_id ?? 0);
                if ($vid > 0 && !isset($defaultVendorSet[$vid])) {
                    $chunkVendorIds[$vid] = true;
                }
            }
            $chunkVendorIds = array_keys($chunkVendorIds);
            $dryVendorLookup = $this->loadLegacyPersonLookup('vendors', 'Vendor', $chunkVendorIds);
            $dryMigratedVendors = !empty($chunkVendorIds)
                ? array_flip(DB::table('legacy_migration_maps')
                    ->where('organization_id', $orgId)
                    ->where('entity_type', 'vendor')
                    ->whereIn('legacy_id', $chunkVendorIds)
                    ->pluck('legacy_id')
                    ->map(fn ($id) => (int) $id)
                    ->all())
                : [];
            $unmappedChunkVendorLookup = array_filter(
                $dryVendorLookup,
                fn ($id) => !isset($dryMigratedVendors[$id]),
                ARRAY_FILTER_USE_KEY
            );
            $dryExistingVendorsByEmail = $this->findExistingTargetPeopleByEmail($orgId, 'vendors', $unmappedChunkVendorLookup);
        }

        foreach ($orders as $legacyOrder) {
            $stats['processed']++;
            $schedules = $schedulesByOrder->get($legacyOrder->id, collect());
            $project = $projectsByOrder->get($legacyOrder->id);
            $paymentSummary = $this->fetchPaymentSummary($project?->id);
            $tourLinks = $this->fetchThirdPartyTourLinks($project?->id, $schedules);
            $coAgent = $this->resolveProjectCoAgent($project, $orgId);
            $orderComments = [];
            foreach ($schedules as $sched) {
                if (!empty($commentsBySchedule[(int) $sched->id])) {
                    $orderComments = array_merge($orderComments, $commentsBySchedule[(int) $sched->id]);
                }
            }
            $extraContext = [
                'co_agent' => $coAgent,
                'schedule_comments' => $orderComments,
                'service_names' => $serviceNameLookup,
                'option_info' => $optionInfoLookup,
            ];

            try {
                $existingMap = $this->ledger->findMap($orgId, 'order', (int) $legacyOrder->id);

                if ($isDryRun) {
                    $address = trim((string) ($legacyOrder->property_address ?: $legacyOrder->property_address_1 ?: 'Unknown Address'));
                    $amount = round((float) ($legacyOrder->net_amount ?? $legacyOrder->total_amount ?? 0), 2);
                    $issues = [];
                    $matchedExisting = [];

                    // Primary agent check (Blocker = Error unless auto-linked by email)
                    $missingAgent = null;
                    $primaryAgentId = (int) ($legacyOrder->agent_id ?? 0);
                    if ($primaryAgentId <= 0 || !isset($dryMigratedAgents[$primaryAgentId])) {
                        if (isset($dryExistingAgentsByEmail[$primaryAgentId])) {
                            $ex = $dryExistingAgentsByEmail[$primaryAgentId];
                            $matchedExisting["agent:{$primaryAgentId}"] = "Agent #{$primaryAgentId} → Existing Agent #{$ex['id']} ({$ex['name']} <{$ex['email']}>)";
                        } else {
                            $missingAgent = $dryAgentLookup[$primaryAgentId] ?? [
                                'legacy_id' => $primaryAgentId,
                                'name' => $primaryAgentId > 0 ? "Agent #{$primaryAgentId}" : 'Missing Agent ID',
                                'email' => null,
                            ];
                            $emailTxt = $missingAgent['email'] ? " <{$missingAgent['email']}>" : '';
                            $issues[] = "Missing Agent #{$missingAgent['legacy_id']} ({$missingAgent['name']}{$emailTxt})";
                        }
                    }

                    // Co-agent check (Non-blocking = Warning unless auto-linked by email)
                    $missingCoAgent = null;
                    $coAgentLegacyId = $dryCoAgentByOrder[(int) $legacyOrder->id] ?? null;
                    if ($coAgentLegacyId && !isset($dryMigratedAgents[$coAgentLegacyId])) {
                        if (isset($dryExistingAgentsByEmail[$coAgentLegacyId])) {
                            $ex = $dryExistingAgentsByEmail[$coAgentLegacyId];
                            $matchedExisting["co_agent:{$coAgentLegacyId}"] = "Co-Agent #{$coAgentLegacyId} → Existing Agent #{$ex['id']} ({$ex['name']} <{$ex['email']}>)";
                        } else {
                            $missingCoAgent = $dryAgentLookup[$coAgentLegacyId] ?? [
                                'legacy_id' => $coAgentLegacyId,
                                'name' => "Agent #{$coAgentLegacyId}",
                                'email' => null,
                            ];
                            $emailTxt = $missingCoAgent['email'] ? " <{$missingCoAgent['email']}>" : '';
                            $issues[] = "Missing Co-Agent #{$missingCoAgent['legacy_id']} ({$missingCoAgent['name']}{$emailTxt})";
                        }
                    }

                    // Schedule checks: unmapped services (Error), missing vendors (Warning), unmapped options (Warning)
                    $unmappedServicesMap = [];
                    $missingVendorsMap = [];
                    $unmappedOptions = [];
                    $nonPseudoCount = 0;

                    foreach ($schedules as $s) {
                        $sid = (int) $s->service_id;
                        $m = $serviceMappings->get($sid);
                        if ($m && in_array($m->mapping_action, ['vendor_break', 'ignore'], true)) {
                            continue;
                        }
                        $nonPseudoCount++;
                        $svcName = $serviceNameLookup[$sid] ?? ($m?->legacy_service_name ?? "Service #{$sid}");

                        if (!$m || !$m->is_verified || ($m->mapping_action === 'map_to_service' && empty($m->new_service_id))) {
                            if (!isset($unmappedServicesMap[$sid])) {
                                $reason = !$m ? 'unmapped' : (!$m->is_verified ? 'unverified' : 'no target service');
                                $unmappedServicesMap[$sid] = [
                                    'legacy_service_id' => $sid,
                                    'name' => $svcName,
                                    'reason' => $reason,
                                ];
                                $issues[] = "Unmapped Service #{$sid} ({$svcName} — {$reason})";
                            }
                        } else {
                            // Mapped service — check pricing option mapping
                            if (!empty($s->service_option_id)) {
                                $optId = (int) $s->service_option_id;
                                $optMap = $optionMappings->get($optId);
                                if (!$optMap || empty($optMap->new_product_option_id)) {
                                    $optMeta = $optionInfoLookup[$optId] ?? null;
                                    $optTitle = $optMeta['title'] ?? ($optMap?->legacy_option_title ?? "Option #{$optId}");
                                    $optAmt = round((float) ($s->price ?? 0) + (float) ($s->setup_fee ?? 0), 2);
                                    $unmappedOptions[] = [
                                        'legacy_service_id' => $sid,
                                        'service_name' => $svcName,
                                        'legacy_option_id' => $optId,
                                        'option_title' => $optTitle,
                                        'amount' => $optAmt,
                                    ];
                                    $issues[] = "Unmapped Pricing Option: {$svcName} — {$optTitle} (\$" . number_format($optAmt, 2, '.', '') . ')';
                                }
                            }
                        }

                        $vid = (int) ($s->vendor_id ?? 0);
                        if ($vid > 0 && !isset($defaultVendorSet[$vid]) && !isset($dryMigratedVendors[$vid])) {
                            if (isset($dryExistingVendorsByEmail[$vid])) {
                                $ex = $dryExistingVendorsByEmail[$vid];
                                $matchedExisting["vendor:{$vid}"] = "Vendor #{$vid} → Existing Vendor #{$ex['id']} ({$ex['name']} <{$ex['email']}>)";
                            } elseif (!isset($missingVendorsMap[$vid])) {
                                $vInfo = $dryVendorLookup[$vid] ?? [
                                    'legacy_id' => $vid,
                                    'name' => "Vendor #{$vid}",
                                    'email' => null,
                                ];
                                $missingVendorsMap[$vid] = $vInfo;
                                $emailTxt = $vInfo['email'] ? " <{$vInfo['email']}>" : '';
                                $issues[] = "Missing Vendor #{$vid} ({$vInfo['name']}{$emailTxt})";
                            }
                        }
                    }

                    $unmappedServices = array_values($unmappedServicesMap);
                    $missingVendors = array_values($missingVendorsMap);

                    if ($missingAgent !== null || !empty($unmappedServices)) {
                        $diagStatus = 'error';
                        $level = 'error';
                        $stats['errors']++;
                    } elseif (!empty($missingVendors) || $missingCoAgent !== null || !empty($unmappedOptions)) {
                        $diagStatus = 'warning';
                        $level = 'warning';
                        $stats['warnings']++;
                        $existingMap ? $stats['updated']++ : $stats['created']++;
                    } else {
                        $diagStatus = 'ready';
                        $level = 'info';
                        $existingMap ? $stats['updated']++ : $stats['created']++;
                    }

                    $summaryMsg = empty($issues)
                        ? "Order #{$legacyOrder->id} ({$address}) — Ready to migrate" . ($existingMap ? ' (update)' : '')
                        : "Order #{$legacyOrder->id} ({$address}) — " . implode('; ', $issues);

                    $this->ledger->log(
                        $run,
                        $level,
                        $summaryMsg,
                        'order_dry_run',
                        (int) $legacyOrder->id,
                        $legacyOrder->uuid ?? null,
                        $existingMap ? (int) $existingMap->new_id : null,
                        [
                            'order_id' => (int) $legacyOrder->id,
                            'property_address' => $address,
                            'amount' => $amount,
                            'schedule_count' => $nonPseudoCount,
                            'already_migrated' => (bool) $existingMap,
                            'status' => $diagStatus,
                            'missing_agent' => $missingAgent,
                            'missing_co_agent' => $missingCoAgent,
                            'missing_vendors' => $missingVendors,
                            'unmapped_services' => $unmappedServices,
                            'unmapped_options' => $unmappedOptions,
                            'matched_existing' => array_values($matchedExisting),
                            'issues' => $issues,
                        ]
                    );
                    continue;
                }

                $t = $this->transformOrder(
                    $legacyOrder,
                    $schedules,
                    $project,
                    $paymentSummary,
                    $tourLinks,
                    $orgId,
                    $launchDate,
                    $serviceMappings,
                    $optionMappings,
                    $defaultVendorIds,
                    $extraContext
                );

                if (empty($t['services']) && empty($t['tour_links'])) {
                    $stats['skipped']++;
                    continue;
                }

                $payloadHash = LegacyLedgerService::hashPayload([$legacyOrder, $schedules->toArray(), $paymentSummary, $tourLinks, $extraContext]);
                if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                $agentMap = $this->ledger->findMap($orgId, 'agent', (int) $legacyOrder->agent_id);
                if (!$agentMap) {
                    $agentMap = $this->tryAutoLinkPersonByEmail($run, $orgId, 'agent', 'agents', 'Agent', (int) $legacyOrder->agent_id);
                }
                if (!$agentMap) {
                    $stats['errors']++;
                    $this->ledger->log($run, 'error', "Order #{$legacyOrder->id} skipped: legacy agent #{$legacyOrder->agent_id} not migrated yet. Run Phase 1 (Agents) first.", 'order', (int) $legacyOrder->id, $legacyOrder->uuid ?? null);
                    continue;
                }

                DB::transaction(function () use ($run, $orgId, $legacyOrder, $agentMap, $t, $payloadHash, $existingMap, $project, $fallbackUserId, &$stats) {
                    $now = now();
                    $newAgentId = (int) $agentMap->new_id;

                    // 1. Property create/dedupe
                    $propAttrs = $t['property'];
                    $existingProp = DB::table('properties')
                        ->where('organization_id', $orgId)
                        ->where('agent_id', $newAgentId)
                        ->whereRaw('LOWER(address) = ?', [strtolower($propAttrs['address'])])
                        ->where(function ($q) use ($propAttrs) {
                            if ($propAttrs['suite'] === null) {
                                $q->whereNull('suite');
                            } else {
                                $q->whereRaw('LOWER(suite) = ?', [strtolower($propAttrs['suite'])]);
                            }
                        })
                        ->first();

                    if ($existingProp) {
                        $propertyId = (int) $existingProp->id;
                    } else {
                        $propInsert = array_merge($propAttrs, [
                            'uuid' => (string) Str::uuid(),
                            'agent_id' => $newAgentId,
                            'created_at' => $legacyOrder->created_at ?? $now,
                            'updated_at' => $now,
                        ]);
                        if (LegacyLedgerService::targetHasColumn('properties', 'user_id') && $fallbackUserId) {
                            $propInsert['user_id'] = (int) $fallbackUserId;
                        }
                        $propertyId = $this->ledger->insertRow($run, 'properties', $propInsert, 'property', (int) $legacyOrder->id);
                    }

                    // 2. Order create/update
                    $orderAttrs = $t['order'];
                    $orderAttrs['agent_id'] = $newAgentId;
                    $orderAttrs['property_id'] = $propertyId;

                    if ($existingMap) {
                        $orderId = (int) $existingMap->new_id;
                        $upd = [
                            'amount' => $orderAttrs['amount'],
                            'paid_amount' => $orderAttrs['paid_amount'],
                            'payment_status' => $orderAttrs['payment_status'],
                            'order_status' => $orderAttrs['order_status'],
                            'notes' => $orderAttrs['notes'],
                            'co_agents' => $orderAttrs['co_agents'] ?? null,
                            'split_invoice' => $orderAttrs['split_invoice'],
                            'meta' => $orderAttrs['meta'],
                            'updated_at' => $now,
                        ];
                        $this->ledger->updateRow($run, 'orders', $orderId, $upd, 'order', (int) $legacyOrder->id);
                        $this->ledger->recordMap($run, $orgId, 'order', (int) $legacyOrder->id, $legacyOrder->uuid ?? null, $orderId, (string) $existingMap->new_uuid, $payloadHash);
                        $stats['updated']++;
                    } else {
                        if (DB::table('orders')->where('uuid', $orderAttrs['uuid'])->exists()) {
                            $orderAttrs['uuid'] = (string) Str::uuid();
                        }
                        $orderAttrs['created_at'] = $legacyOrder->created_at ?? $now;
                        $orderAttrs['updated_at'] = $now;
                        $orderId = $this->ledger->insertRow($run, 'orders', $orderAttrs, 'order', (int) $legacyOrder->id);
                        $this->ledger->recordMap($run, $orgId, 'order', (int) $legacyOrder->id, $legacyOrder->uuid ?? null, $orderId, $orderAttrs['uuid'], $payloadHash);
                        $stats['created']++;
                    }

                    // 3. Order Areas
                    if (!empty($t['tour']['areas']) && !DB::table('order_areas')->where('order_id', $orderId)->exists()) {
                        foreach ($t['tour']['areas'] as $area) {
                            $this->ledger->insertRow($run, 'order_areas', [
                                'uuid' => (string) Str::uuid(),
                                'order_id' => $orderId,
                                'type' => $area['type'],
                                'footage' => (int) $area['footage'],
                                'custom_title' => $area['custom_title'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ], 'order_area', (int) $legacyOrder->id);
                        }
                    }

                    // 4. Order Services (vendor_id = UUID!) & Order Slots (vendor_id = INT!)
                    foreach ($t['services'] as $svcItem) {
                        $vendorMap = null;
                        if ($svcItem['legacy_vendor_id']) {
                            $lvId = (int) $svcItem['legacy_vendor_id'];
                            $vendorMap = $this->ledger->findMap($orgId, 'vendor', $lvId);
                            if (!$vendorMap) {
                                $vendorMap = $this->tryAutoLinkPersonByEmail($run, $orgId, 'vendor', 'vendors', 'Vendor', $lvId);
                            }
                        }

                        $vendorUuid = $vendorMap ? (string) $vendorMap->new_uuid : null; // UUID for order_services
                        $vendorIntId = $vendorMap ? (int) $vendorMap->new_id : null;    // Integer ID for order_slots

                        $schedMap = $this->ledger->findMap($orgId, 'order_schedule', (int) $svcItem['legacy_schedule_id']);
                        if ($schedMap) {
                            $osUpdate = [
                                'vendor_id' => $vendorUuid,
                                'service_id' => $svcItem['new_service_id'],
                                'option_id' => $svcItem['new_option_id'],
                                'amount' => $svcItem['amount'],
                                'payment_status' => $orderAttrs['payment_status'] === 'PAID' ? 'PAID' : 'UNPAID',
                                'is_completed' => (bool) $svcItem['is_completed'],
                                'status' => $orderAttrs['order_status'],
                                'updated_at' => $now,
                            ];
                            $this->ledger->updateRow($run, 'order_services', (int) $schedMap->new_id, $osUpdate, 'order_service', (int) $svcItem['legacy_schedule_id']);
                        } else {
                            $osUuid = (string) Str::uuid();
                            $osId = $this->ledger->insertRow($run, 'order_services', [
                                'uuid' => $osUuid,
                                'order_id' => $orderId,
                                'service_id' => $svcItem['new_service_id'],
                                'option_id' => $svcItem['new_option_id'],
                                'amount' => $svcItem['amount'],
                                'payment_status' => $orderAttrs['payment_status'] === 'PAID' ? 'PAID' : 'UNPAID',
                                'vendor_id' => $vendorUuid,
                                'is_completed' => (bool) $svcItem['is_completed'],
                                'status' => $orderAttrs['order_status'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ], 'order_service', (int) $svcItem['legacy_schedule_id']);

                            $this->ledger->recordMap($run, $orgId, 'order_schedule', (int) $svcItem['legacy_schedule_id'], $svcItem['legacy_schedule_uuid'], $osId, $osUuid, $payloadHash);
                        }

                        // order_slots.vendor_id is non-nullable FK to vendors.id
                        if ($vendorIntId !== null) {
                            $slotMap = $this->ledger->findMap($orgId, 'order_slot', (int) $svcItem['legacy_schedule_id']);
                            $slotData = [
                                'order_id' => $orderId,
                                'service_id' => $svcItem['new_service_id'],
                                'vendor_id' => $vendorIntId,
                                'show_all_vendors' => true,
                                'schedule_override' => false,
                                'recommend_time' => false,
                                'date' => $svcItem['date'],
                                'start_time' => $svcItem['start_time'],
                                'end_time' => $svcItem['end_time'],
                                'est_time' => (string) $svcItem['duration'],
                                'travel' => (string) $svcItem['travel'],
                                'distance' => (string) $svcItem['distance'],
                                'address' => Str::limit($orderAttrs['property_address'], 250, ''),
                                'status' => 'booked',
                                'updated_at' => $now,
                            ];

                            if ($slotMap) {
                                $this->ledger->updateRow($run, 'order_slots', (int) $slotMap->new_id, $slotData, 'order_slot', (int) $svcItem['legacy_schedule_id']);
                            } else {
                                $slotUuid = (string) Str::uuid();
                                $slotData['uuid'] = $slotUuid;
                                $slotData['created_at'] = $now;
                                $slotId = $this->ledger->insertRow($run, 'order_slots', $slotData, 'order_slot', (int) $svcItem['legacy_schedule_id']);
                                $this->ledger->recordMap($run, $orgId, 'order_slot', (int) $svcItem['legacy_schedule_id'], $svcItem['legacy_schedule_uuid'], $slotId, $slotUuid, $payloadHash);
                            }
                        } else {
                            $stats['warnings']++;
                            $this->ledger->log($run, 'warning', "Order #{$legacyOrder->id} schedule #{$svcItem['legacy_schedule_id']} has no assigned vendor; order_service created unassigned, order_slot skipped.", 'order_slot', (int) $svcItem['legacy_schedule_id']);
                        }
                    }

                    // 5. Tour & Third-Party Links (ZERO media file copying)
                    if ($t['tour']) {
                        $existingTour = DB::table('tours')->where('order_id', $orderId)->first();
                        if ($existingTour) {
                            $tourId = (int) $existingTour->id;
                        } else {
                            $tourUuid = $t['tour']['uuid'];
                            if (DB::table('tours')->where('uuid', $tourUuid)->exists()) {
                                $tourUuid = (string) Str::uuid();
                            }
                            $tourId = $this->ledger->insertRow($run, 'tours', [
                                'uuid' => $tourUuid,
                                'order_id' => $orderId,
                                'is_publish' => (bool) $t['tour']['is_publish'],
                                'created_at' => $now,
                                'updated_at' => $now,
                            ], 'tour', $project ? (int) $project->id : (int) $legacyOrder->id);
                        }

                        $firstMpLinkId = null;
                        foreach ($t['tour_links'] as $idx => $lnk) {
                            $existsLink = DB::table('tour_links')
                                ->where('tour_id', $tourId)
                                ->where('link', $lnk['link'])
                                ->first();

                            if ($existsLink) {
                                $linkId = (int) $existsLink->id;
                            } else {
                                $linkId = $this->ledger->insertRow($run, 'tour_links', [
                                    'uuid' => (string) Str::uuid(),
                                    'tour_id' => $tourId,
                                    'type' => $lnk['type'],
                                    'link' => $lnk['link'],
                                    'expiry_date' => $lnk['expiry_date'] ?? null,
                                    'sort_order' => $idx,
                                    'is_admin_approved' => true,
                                    'is_agent_approved' => true,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ], 'tour_link', (int) $legacyOrder->id);
                            }

                            if ($firstMpLinkId === null && str_contains(strtolower($lnk['type']), 'matterport')) {
                                $firstMpLinkId = $linkId;
                            }
                        }

                        // Migrate active Matterport renewal dates
                        foreach ($t['services'] as $svcItem) {
                            if (!empty($svcItem['matterport_renewal_date'])) {
                                $existsRen = DB::table('matterport_renewals')
                                    ->where('tour_id', $tourId)
                                    ->where('new_expiry_date', $svcItem['matterport_renewal_date'])
                                    ->exists();
                                if (!$existsRen) {
                                    $this->ledger->insertRow($run, 'matterport_renewals', [
                                        'uuid' => (string) Str::uuid(),
                                        'tour_id' => $tourId,
                                        'tour_link_id' => $firstMpLinkId,
                                        'agent_id' => $newAgentId,
                                        'organization_id' => $orgId,
                                        'new_expiry_date' => Carbon::parse($svcItem['matterport_renewal_date'])->toDateString(),
                                        'duration_months' => 6,
                                        'amount' => 0.00,
                                        'payment_status' => 'PAID',
                                        'renewed_by_type' => 'system',
                                        'notes' => "Migrated from legacy order #{$legacyOrder->id}",
                                        'created_at' => $now,
                                        'updated_at' => $now,
                                    ], 'matterport_renewal', (int) $svcItem['legacy_schedule_id']);
                                }
                            }
                        }
                    }

                    // 6. Generate Consolidated & Per-Service Invoices (zero emails / Stripe / QuickBooks calls)
                    if (!empty($t['services'])) {
                        $this->generateAndTrackOrderInvoices($run, $orgId, $orderId, (int) $legacyOrder->id, $orderAttrs, $now);
                    }
                });
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log($run, 'error', "Failed migrating order #{$legacyOrder->id}: " . $e->getMessage(), 'order', (int) $legacyOrder->id, $legacyOrder->uuid ?? null);
            }
        }

        return [
            'done' => ($offset + count($sliceIds)) >= count($allOrderIds),
            'stats' => $stats,
            'next_offset' => $offset + count($sliceIds),
        ];
    }

    /**
     * Generate the platform's standard Consolidated + Per-Service invoices (and co-agent splits if configured)
     * for a newly migrated order, carry over legacy payment status, skip QuickBooks sync on already-paid
     * legacy invoices, and register every created invoice & invoice_item in the rollback ledger.
     */
    protected function generateAndTrackOrderInvoices(
        LegacyMigrationRun $run,
        int $orgId,
        int $orderId,
        int $legacyOrderId,
        array $orderAttrs,
        $now
    ): void {
        if (!LegacyLedgerService::targetHasTable('invoices') || !LegacyLedgerService::targetHasTable('invoice_items')) {
            return;
        }

        // Idempotent guard: never duplicate invoices on re-runs or order updates
        if (DB::table('invoices')->where('order_id', $orderId)->exists()) {
            return;
        }

        $orderModel = Order::withoutGlobalScopes()
            ->with(['services.service', 'services.option', 'agent', 'property', 'areas'])
            ->find($orderId);

        if (!$orderModel || $orderModel->services->isEmpty()) {
            return;
        }

        $hadPrevOrg = app()->bound('current_organization_id');
        $prevOrgId = $hadPrevOrg ? app('current_organization_id') : null;
        app()->instance('current_organization_id', $orgId);

        try {
            Invoice::generateForOrder($orderModel);
        } finally {
            if ($hadPrevOrg) {
                app()->instance('current_organization_id', $prevOrgId);
            } else {
                app()->forgetInstance('current_organization_id');
            }
        }

        $createdInvoices = DB::table('invoices')
            ->where('order_id', $orderId)
            ->orderBy('id')
            ->get();

        if ($createdInvoices->isEmpty()) {
            return;
        }

        $paymentStatus = strtoupper((string) ($orderAttrs['payment_status'] ?? 'UNPAID'));
        $orderPaidAmount = (float) ($orderAttrs['paid_amount'] ?? 0);
        $orderTotalAmount = (float) ($orderAttrs['amount'] ?? 0);
        $hasQbSkipCol = LegacyLedgerService::targetHasColumn('invoices', 'quickbooks_sync_skipped_at');

        // Register parent invoices FIRST so LIFO rollback deletes child invoice_items before invoices
        $invoiceIds = [];
        foreach ($createdInvoices as $inv) {
            $invoiceIds[] = (int) $inv->id;
            $invTotal = (float) ($inv->total ?? 0);

            if ($paymentStatus === 'PAID') {
                $paidUpdate = [
                    'status' => 'paid',
                    'paid_amount' => $invTotal,
                    'paid_at' => $now,
                    'updated_at' => $now,
                ];
                if ($hasQbSkipCol) {
                    $paidUpdate['quickbooks_sync_skipped_at'] = $now;
                }
                DB::table('invoices')->where('id', $inv->id)->update($paidUpdate);
            } elseif ($paymentStatus === 'PARTIAL' && $orderPaidAmount > 0 && $orderTotalAmount > 0 && $invTotal > 0) {
                $ratio = min(1.0, $orderPaidAmount / $orderTotalAmount);
                DB::table('invoices')->where('id', $inv->id)->update([
                    'status' => 'partially_paid',
                    'paid_amount' => round($invTotal * $ratio, 2),
                    'updated_at' => $now,
                ]);
            }

            $this->ledger->recordExternalInsert(
                $run,
                'invoices',
                (int) $inv->id,
                isset($inv->uuid) ? (string) $inv->uuid : null,
                'invoice',
                $legacyOrderId
            );
        }

        // Register child invoice_items AFTER parent invoices for strict LIFO deletion on rollback
        $createdItems = DB::table('invoice_items')
            ->whereIn('invoice_id', $invoiceIds)
            ->orderBy('id')
            ->get();

        foreach ($createdItems as $item) {
            $this->ledger->recordExternalInsert(
                $run,
                'invoice_items',
                (int) $item->id,
                isset($item->uuid) ? (string) $item->uuid : null,
                'invoice_item',
                $legacyOrderId
            );
        }
    }

    public function resolveProjectCoAgent(?object $project, int $orgId): ?array
    {
        if (!$project || empty($project->co_agent_id)) {
            return null;
        }

        $conn = $this->legacy->connection();
        $coUser = $conn->table('users')->where('id', (int) $project->co_agent_id)->first();
        $legacyAgentId = null;
        if ($coUser && !empty($coUser->profile_id)) {
            $profileType = (string) ($coUser->profile_type ?? '');
            if ($profileType === '' || str_contains($profileType, 'Agent')) {
                $legacyAgentId = (int) $coUser->profile_id;
            }
        }

        $legacyAgent = $legacyAgentId
            ? $conn->table('agents')->where('id', $legacyAgentId)->first()
            : null;

        $map = $legacyAgentId ? $this->ledger->findMap($orgId, 'agent', $legacyAgentId) : null;
        $targetAgent = $map
            ? DB::table('agents')->where('id', $map->new_id)->first(['id', 'uuid', 'email', 'first_name', 'last_name'])
            : null;

        $resolvedEmail = strtolower(trim((string) (
            $targetAgent->email
            ?? $coUser->email
            ?? $legacyAgent->email
            ?? ''
        )));

        $resolvedName = '';
        if ($targetAgent) {
            $resolvedName = trim(($targetAgent->first_name ?? '') . ' ' . ($targetAgent->last_name ?? ''));
        }
        if ($resolvedName === '' && $legacyAgent) {
            $resolvedName = trim(($legacyAgent->first_name ?? '') . ' ' . ($legacyAgent->last_name ?? ''));
        }
        if ($resolvedName === '' && $coUser && !empty($coUser->name)) {
            $resolvedName = trim((string) $coUser->name);
        }
        if ($resolvedName === '') {
            $resolvedName = $resolvedEmail;
        }

        if ($resolvedEmail === '' && !$targetAgent) {
            return null;
        }

        return [
            'name' => $resolvedName,
            'email' => $resolvedEmail,
            'percentage' => round((float) ($project->co_agent_invoice_percentage ?? 0), 2),
            'agent_id' => $targetAgent ? (int) $targetAgent->id : null,
            'agent_uuid' => $targetAgent ? (string) $targetAgent->uuid : null,
        ];
    }

    public function fetchScheduleCommentsForOrders(array $scheduleIds): array
    {
        if (empty($scheduleIds) || !$this->legacy->hasTable('order_schedule_comments')) {
            return [];
        }

        $conn = $this->legacy->connection();
        $hasUserName = $this->legacy->hasColumn('users', 'name');
        $q = $conn->table('order_schedule_comments')
            ->leftJoin('users', 'users.id', '=', 'order_schedule_comments.user_id')
            ->whereIn('order_schedule_comments.order_schedule_id', $scheduleIds);

        if ($this->legacy->hasColumn('order_schedule_comments', 'deleted_at')) {
            $q->whereNull('order_schedule_comments.deleted_at');
        }

        $select = [
            'order_schedule_comments.order_schedule_id',
            'order_schedule_comments.note',
            'order_schedule_comments.created_at',
            'users.email as author_email',
        ];
        if ($hasUserName) {
            $select[] = 'users.name as author_name';
        }

        $rows = $q->orderBy('order_schedule_comments.id')->get($select);
        $grouped = [];
        foreach ($rows as $row) {
            $sid = (int) $row->order_schedule_id;
            $author = trim((string) (($hasUserName ? ($row->author_name ?? '') : '') ?: ($row->author_email ?? '')));
            $grouped[$sid][] = [
                'author' => $author,
                'note' => (string) ($row->note ?? ''),
                'date' => (string) ($row->created_at ?? ''),
            ];
        }

        return $grouped;
    }

    public function fetchPaymentSummary(?int $projectId): array
    {
        if (!$projectId || !$this->legacy->hasTable('tour_invoices')) {
            return ['paid_amount' => 0.0, 'status' => 'UNPAID', 'invoice_numbers' => []];
        }
        $conn = $this->legacy->connection();
        $invoices = $conn->table('tour_invoices')
            ->where('tour_project_id', $projectId)
            ->whereNull('deleted_at')
            ->get();

        if ($invoices->isEmpty()) {
            return ['paid_amount' => 0.0, 'status' => 'UNPAID', 'invoice_numbers' => []];
        }

        $invIds = $invoices->pluck('id')->all();
        $receiptsSum = 0.0;
        if ($this->legacy->hasTable('tour_invoice_receipts')) {
            $receiptsSum = (float) $conn->table('tour_invoice_receipts')
                ->whereIn('tour_invoice_id', $invIds)
                ->whereNull('deleted_at')
                ->sum('amount');
        }
        $refundsSum = 0.0;
        if ($this->legacy->hasTable('tour_payment_refunds')) {
            $refundsSum = (float) $conn->table('tour_payment_refunds')
                ->whereIn('tour_invoice_id', $invIds)
                ->sum('refund_amount');
        }

        $netPaid = max(0.0, round($receiptsSum - $refundsSum, 2));

        return [
            'paid_amount' => $netPaid,
            'status' => $netPaid > 0 ? 'PARTIAL' : 'UNPAID',
            'invoice_numbers' => $invoices->pluck('invoice_number')->filter()->values()->all(),
        ];
    }

    public function fetchThirdPartyTourLinks(?int $projectId, $schedules): array
    {
        if (!$projectId) {
            return [];
        }
        $conn = $this->legacy->connection();
        $links = [];
        $expiryDate = null;
        foreach ($schedules as $s) {
            if (!empty($s->matterport_renewal_date)) {
                $expiryDate = Carbon::parse($s->matterport_renewal_date)->toDateString();
                break;
            }
        }

        if ($this->legacy->hasTable('tour_matterport_hostings') && $this->legacy->hasTable('tour_project_services')) {
            $tpsIds = $conn->table('tour_project_services')
                ->where('project_id', $projectId)
                ->pluck('id')
                ->all();
            if (!empty($tpsIds)) {
                $hostings = $conn->table('tour_matterport_hostings')
                    ->whereIn('tour_project_service_id', $tpsIds)
                    ->get();
                foreach ($hostings as $h) {
                    if (!empty($h->matterport_branded_url)) {
                        $links[] = ['type' => 'matterport_branded', 'link' => trim((string) $h->matterport_branded_url), 'expiry_date' => $expiryDate];
                    }
                    if (!empty($h->matterport_unbranded_url)) {
                        $links[] = ['type' => 'matterport_unbranded', 'link' => trim((string) $h->matterport_unbranded_url), 'expiry_date' => $expiryDate];
                    }
                }
            }
        }

        if ($this->legacy->hasTable('tour_setting_links')) {
            $tsl = $conn->table('tour_setting_links')
                ->where('project_id', $projectId)
                ->whereNull('deleted_at')
                ->first();
            if ($tsl) {
                foreach ([
                    'branded_tour' => 'branded_tour',
                    'unbranded_tour' => 'unbranded_tour',
                    'branded_pocket_web_site' => 'branded_website',
                    'unbranded_pocket_web_site' => 'unbranded_website',
                    'gallery' => 'gallery',
                ] as $col => $type) {
                    if (!empty($tsl->{$col})) {
                        $links[] = ['type' => $type, 'link' => trim((string) $tsl->{$col}), 'expiry_date' => null];
                    }
                }
            }
        }

        return $links;
    }
}
