<?php

namespace App\Services\LegacyMigration\Migrators;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\LegacyMigration\LegacyOptionMapping;
use App\Models\LegacyMigration\LegacyServiceMapping;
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
                'new_option_id' => $optMap?->new_product_option_id ? (int) $optMap->new_product_option_id : null,
                'amount' => round((float) ($s->price ?? 0) + (float) ($s->setup_fee ?? 0), 2),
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

        $allScheduleIds = $schedulesByOrder->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $commentsBySchedule = $this->fetchScheduleCommentsForOrders($allScheduleIds);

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
            ];

            try {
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
                $existingMap = $this->ledger->findMap($orgId, 'order', (int) $legacyOrder->id);
                if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $existingMap ? $stats['updated']++ : $stats['created']++;
                    continue;
                }

                $agentMap = $this->ledger->findMap($orgId, 'agent', (int) $legacyOrder->agent_id);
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
                        $vendorMap = $svcItem['legacy_vendor_id']
                            ? $this->ledger->findMap($orgId, 'vendor', (int) $svcItem['legacy_vendor_id'])
                            : null;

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
