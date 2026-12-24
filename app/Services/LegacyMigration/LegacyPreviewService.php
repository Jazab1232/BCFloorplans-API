<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyOptionMapping;
use App\Models\LegacyMigration\LegacyServiceMapping;
use App\Models\Organization;
use App\Services\LegacyMigration\Migrators\AgentMigrator;
use App\Services\LegacyMigration\Migrators\BrandingMigrator;
use App\Services\LegacyMigration\Migrators\OrderMigrator;
use App\Services\LegacyMigration\Migrators\VendorMigrator;
use Illuminate\Support\Facades\DB;

class LegacyPreviewService
{
    public function __construct(
        protected LegacyConnectionService $legacy,
        protected AgentMigrator $agentMigrator,
        protected VendorMigrator $vendorMigrator,
        protected OrderMigrator $orderMigrator,
        protected BrandingMigrator $brandingMigrator,
        protected LegacyLedgerService $ledger
    ) {}

    /**
     * Generate side-by-side read-only Before -> After previews with ZERO DB writes.
     */
    public function preview(
        int $orgId,
        string $phase,
        int $limit = 10,
        ?string $search = null,
        ?string $launchDate = null,
        int $inFlightDays = 30,
        ?string $legacyApiBaseUrl = null
    ): array {
        $limit = max(1, min(50, $limit));
        $launchDate = $launchDate ?: now()->toDateString();

        return match ($phase) {
            'agents' => $this->previewAgents($orgId, $limit, $search),
            'vendors' => $this->previewVendors($orgId, $limit, $search),
            'orders' => $this->previewOrders($orgId, $limit, $search, $launchDate, $inFlightDays),
            'branding' => $this->previewBranding($orgId, $limit, $search, $legacyApiBaseUrl),
            default => [],
        };
    }

    protected function previewAgents(int $orgId, int $limit, ?string $search): array
    {
        $conn = $this->legacy->connection();
        $roleId = (int) (DB::table('roles')->whereRaw('LOWER(name) = ?', ['agent'])->value('id') ?? 0);

        $q = $conn->table('agents')->whereNull('deleted_at');
        if ($search) {
            $like = '%' . strtolower(trim($search)) . '%';
            $q->where(function ($sub) use ($like, $search) {
                $sub->whereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                if (is_numeric($search)) {
                    $sub->orWhere('id', (int) $search);
                }
            });
        }
        $rows = $q->orderByDesc('id')->limit($limit)->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->all();
        $users = $conn->table('users')->where('profile_type', 'like', '%Agent')->whereIn('profile_id', $ids)->get()->keyBy('profile_id');
        $brandings = $this->legacy->hasTable('tour_brandings')
            ? $conn->table('tour_brandings')->whereIn('agent_id', $ids)->whereNull('deleted_at')->orderByDesc('id')->get()->unique('agent_id')->keyBy('agent_id')
            : collect();

        $out = [];
        foreach ($rows as $a) {
            $u = $users->get($a->id);
            $b = $brandings->get($a->id);
            $t = $this->agentMigrator->transformAgent($a, $u, $b, $orgId, $roleId);
            $existingMap = $this->ledger->findMap($orgId, 'agent', (int) $a->id);
            $t['validations'][] = [
                'status' => 'ok',
                'label' => $existingMap ? "Already migrated (#{$existingMap->new_id})" : 'Not migrated yet',
            ];

            $out[] = [
                'legacy_id' => (int) $a->id,
                'selection_token' => (string) $a->id,
                'already_migrated' => (bool) $existingMap,
                'mapped_new_id' => $existingMap ? (int) $existingMap->new_id : null,
                'title' => trim(($a->first_name ?? '') . ' ' . ($a->last_name ?? '')),
                'subtitle' => $t['attributes']['email'] ?: 'No email',
                'legacy_raw' => [
                    'id' => $a->id,
                    'uuid' => $a->uuid ?? null,
                    'name' => trim(($a->first_name ?? '') . ' ' . ($a->last_name ?? '')),
                    'email' => $u->email ?? $a->email ?? null,
                    'auth_type' => $u->auth_type ?? 'EMAIL',
                    'password_present' => !empty($u->password),
                    'company_name' => $a->company_name ?? null,
                    'branding_company' => $b->company_name ?? null,
                    'mobile_number' => $a->mobile_number ?? null,
                    'phone_number' => $a->phone_number ?? null,
                    'status' => $a->status ?? null,
                ],
                'mapped_target' => $t['attributes'],
                'warnings' => $t['warnings'],
                'validations' => $t['validations'],
            ];
        }

        return $out;
    }

    protected function previewVendors(int $orgId, int $limit, ?string $search): array
    {
        $conn = $this->legacy->connection();
        $orgName = (string) (Organization::where('id', $orgId)->value('name') ?: 'BC Floor Plans');
        $serviceMappings = LegacyServiceMapping::where('organization_id', $orgId)->get()->keyBy('legacy_service_id');

        $q = $conn->table('vendors')->whereNull('deleted_at');
        if ($this->legacy->hasColumn('vendors', 'is_default')) {
            $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
        }
        if ($search) {
            $like = '%' . strtolower(trim($search)) . '%';
            $q->where(function ($sub) use ($like, $search) {
                $sub->whereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                if (is_numeric($search)) {
                    $sub->orWhere('id', (int) $search);
                }
            });
        }
        $rows = $q->orderBy('id')->limit($limit)->get();
        if ($rows->isEmpty()) {
            return [];
        }

        $ids = $rows->pluck('id')->all();
        $users = $conn->table('users')->where('profile_type', 'like', '%Vendor')->whereIn('profile_id', $ids)->get()->keyBy('profile_id');
        $avails = $this->legacy->hasTable('vendor_availbilty')
            ? $conn->table('vendor_availbilty')->whereIn('vendor_id', $ids)->whereNull('deleted_at')->get()->groupBy('vendor_id')
            : collect();
        $svcLinks = $this->legacy->hasTable('service_vendor')
            ? $conn->table('service_vendor')->whereIn('vendor_id', $ids)->get()->groupBy('vendor_id')
            : collect();

        $out = [];
        foreach ($rows as $v) {
            $u = $users->get($v->id);
            $av = $avails->get($v->id, collect());
            $lsIds = $svcLinks->get($v->id, collect())->pluck('service_id')->map(fn ($id) => (int) $id)->all();
            $t = $this->vendorMigrator->transformVendor($v, $u, $av, $lsIds, $orgId, $orgName, $serviceMappings);
            $existingMap = $this->ledger->findMap($orgId, 'vendor', (int) $v->id);
            $t['validations'][] = [
                'status' => 'ok',
                'label' => $existingMap ? "Already migrated (#{$existingMap->new_id})" : 'Not migrated yet',
            ];

            $out[] = [
                'legacy_id' => (int) $v->id,
                'selection_token' => (string) $v->id,
                'already_migrated' => (bool) $existingMap,
                'mapped_new_id' => $existingMap ? (int) $existingMap->new_id : null,
                'title' => trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? '')),
                'subtitle' => $t['vendor']['email'] ?: 'No email',
                'legacy_raw' => [
                    'id' => $v->id,
                    'uuid' => $v->uuid ?? null,
                    'email' => $u->email ?? $v->email ?? null,
                    'enable_service_area' => $v->enable_service_area ?? null,
                    'override_service_area' => $v->override_service_area ?? null,
                    'availability_rows' => $av->count(),
                    'legacy_service_ids' => $lsIds,
                    'status' => $v->status ?? null,
                ],
                'mapped_target' => [
                    'vendor' => $t['vendor'],
                    'address' => $t['address'],
                    'settings' => $t['settings'],
                    'work_hours' => $t['work_hours'],
                    'mapped_service_ids' => $t['mapped_service_ids'],
                ],
                'warnings' => $t['warnings'],
                'validations' => $t['validations'],
            ];
        }

        return $out;
    }

    protected function previewOrders(int $orgId, int $limit, ?string $search, string $launchDate, int $inFlightDays): array
    {
        $conn = $this->legacy->connection();
        $orderIds = $this->orderMigrator->getInScopeOrderIds($launchDate, $inFlightDays, true);
        if (empty($orderIds)) {
            return [];
        }

        $q = $conn->table('orders')->whereIn('id', $orderIds);
        if ($search) {
            $like = '%' . strtolower(trim($search)) . '%';
            $q->where(function ($sub) use ($like, $search) {
                $sub->whereRaw('LOWER(property_address) LIKE ?', [$like]);
                if (is_numeric($search)) {
                    $sub->orWhere('id', (int) $search);
                }
            });
        }
        $orders = $q->orderByDesc('id')->limit($limit)->get();
        if ($orders->isEmpty()) {
            return [];
        }

        $sliceIds = $orders->pluck('id')->all();
        $schedulesByOrder = $conn->table('order_schedules')->whereIn('order_id', $sliceIds)->whereNull('deleted_at')->get()->groupBy('order_id');
        $projectsByOrder = $this->legacy->hasTable('tour_projects')
            ? $conn->table('tour_projects')->whereIn('order_id', $sliceIds)->whereNull('deleted_at')->get()->keyBy('order_id')
            : collect();
        $defaultVendorIds = $this->legacy->hasColumn('vendors', 'is_default')
            ? $conn->table('vendors')->where('is_default', 1)->pluck('id')->map(fn ($id) => (int) $id)->all()
            : [];

        $svcMaps = LegacyServiceMapping::where('organization_id', $orgId)->get()->keyBy('legacy_service_id');
        $optMaps = LegacyOptionMapping::where('organization_id', $orgId)->get()->keyBy('legacy_option_id');

        $allScheduleIds = $schedulesByOrder->flatten(1)->pluck('id')->map(fn ($id) => (int) $id)->all();
        $commentsBySchedule = $this->orderMigrator->fetchScheduleCommentsForOrders($allScheduleIds);

        $out = [];
        foreach ($orders as $o) {
            $scheds = $schedulesByOrder->get($o->id, collect());
            $proj = $projectsByOrder->get($o->id);
            $paymentSummary = $this->orderMigrator->fetchPaymentSummary($proj?->id);
            $tourLinks = $this->orderMigrator->fetchThirdPartyTourLinks($proj?->id, $scheds);
            $coAgent = $this->orderMigrator->resolveProjectCoAgent($proj, $orgId);
            $orderComments = [];
            foreach ($scheds as $sched) {
                if (!empty($commentsBySchedule[(int) $sched->id])) {
                    $orderComments = array_merge($orderComments, $commentsBySchedule[(int) $sched->id]);
                }
            }

            $t = $this->orderMigrator->transformOrder(
                $o,
                $scheds,
                $proj,
                $paymentSummary,
                $tourLinks,
                $orgId,
                $launchDate,
                $svcMaps,
                $optMaps,
                $defaultVendorIds,
                [
                    'co_agent' => $coAgent,
                    'schedule_comments' => $orderComments,
                ]
            );

            $existingMap = $this->ledger->findMap($orgId, 'order', (int) $o->id);
            $t['validations'][] = [
                'status' => 'ok',
                'label' => $existingMap ? "Already migrated (#{$existingMap->new_id})" : 'Not migrated yet',
            ];

            $out[] = [
                'legacy_id' => (int) $o->id,
                'selection_token' => (string) $o->id,
                'already_migrated' => (bool) $existingMap,
                'mapped_new_id' => $existingMap ? (int) $existingMap->new_id : null,
                'title' => "Order #{$o->id}",
                'subtitle' => (string) ($o->property_address ?? 'No address'),
                'legacy_raw' => [
                    'id' => $o->id,
                    'uuid' => $o->uuid ?? null,
                    'agent_id' => $o->agent_id ?? null,
                    'property_address' => $o->property_address ?? null,
                    'area_in_sqft' => $o->area_in_sqft ?? null,
                    'net_amount' => $o->net_amount ?? $o->total_amount ?? null,
                    'schedule_count' => $scheds->count(),
                    'project_status' => $proj->project_status ?? null,
                    'tour_status' => $proj->tour_status ?? null,
                ],
                'mapped_target' => [
                    'property' => $t['property'],
                    'order' => $t['order'],
                    'services_and_slots' => $t['services'],
                    'tour' => $t['tour'],
                ],
                'warnings' => $t['warnings'],
                'validations' => $t['validations'],
            ];
        }

        return $out;
    }

    protected function previewBranding(int $orgId, int $limit, ?string $search, ?string $legacyApiBaseUrl = null): array
    {
        $conn = $this->legacy->connection();
        $out = [];
        $hasSource = $this->brandingMigrator->isLegacyS3Configured()
            || trim((string) ($legacyApiBaseUrl ?: env('LEGACY_API_BASE_URL', ''))) !== '';

        // 1. Agent branding candidates
        $agentIds = $this->brandingMigrator->getAgentCandidateIds();
        if (!empty($agentIds)) {
            $aq = $conn->table('agents')->whereIn('id', $agentIds)->whereNull('deleted_at');
            if ($search) {
                $like = '%' . strtolower(trim($search)) . '%';
                $aq->where(function ($sub) use ($like, $search) {
                    $sub->whereRaw('LOWER(email) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                        ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                    if (is_numeric($search)) {
                        $sub->orWhere('id', (int) $search);
                    }
                });
            }
            $agents = $aq->orderBy('id')->limit($limit)->get();
            if ($agents->isNotEmpty()) {
                $aIds = $agents->pluck('id')->all();
                $users = $conn->table('users')->where('profile_type', 'like', '%Agent')->whereIn('profile_id', $aIds)->get()->keyBy('profile_id');
                $brandings = $this->legacy->hasTable('tour_brandings')
                    ? $conn->table('tour_brandings')->whereIn('agent_id', $aIds)->whereNull('deleted_at')->orderByDesc('id')->get()->unique('agent_id')->keyBy('agent_id')
                    : collect();

                foreach ($agents as $a) {
                    $u = $users->get($a->id);
                    $b = $brandings->get($a->id);
                    $assets = $this->brandingMigrator->inspectAgentAssets($a, $b, $legacyApiBaseUrl);
                    $resolved = $this->brandingMigrator->resolveTargetAgent($orgId, $a, $u);
                    $target = $resolved['row'];

                    $warnings = [];
                    $validations = [];
                    if ($target) {
                        $validations[] = ['status' => 'ok', 'label' => "Linked via {$resolved['matched_by']}: #{$a->id} → #{$target->id}"];
                    } else {
                        $warnings[] = 'Not migrated yet — run Phase 1 (Agents) first.';
                        $validations[] = ['status' => 'warning', 'label' => 'Not migrated yet (run Phase 1 first)'];
                    }
                    if ($hasSource) {
                        $validations[] = ['status' => 'ok', 'label' => count($assets) . ' asset(s) source ready'];
                    } else {
                        $warnings[] = 'Configure Legacy API Base URL or LEGACY_AWS_BUCKET before execute.';
                        $validations[] = ['status' => 'warning', 'label' => 'Configure Legacy API URL or Legacy S3'];
                    }

                    $targetPaths = [];
                    foreach ($assets as $field => $asset) {
                        $alreadySet = $target && !empty($target->{$field});
                        $targetPaths[$field] = [
                            'target_path' => $target ? "agents/{$target->uuid}/<uuid>.ext" : 'agents/<new_uuid>/<uuid>.ext',
                            'status' => $alreadySet ? 'already_populated_will_skip' : 'will_upload',
                            'source_url' => $asset['http_url'],
                            'source_s3_key' => $asset['s3_key'],
                        ];
                    }

                    $existingBrandingMap = $this->ledger->findMap($orgId, 'agent_branding', (int) $a->id);
                    $validations[] = [
                        'status' => 'ok',
                        'label' => $existingBrandingMap ? 'Branding already migrated' : 'Branding not migrated yet',
                    ];

                    $out[] = [
                        'legacy_id' => (int) $a->id,
                        'selection_token' => "agent:{$a->id}",
                        'already_migrated' => (bool) $existingBrandingMap,
                        'mapped_new_id' => $target ? (int) $target->id : null,
                        'title' => 'Agent: ' . trim(($a->first_name ?? '') . ' ' . ($a->last_name ?? '')),
                        'subtitle' => (string) ($u->email ?? $a->email ?? 'No email'),
                        'legacy_raw' => [
                            'entity_type' => 'agent',
                            'legacy_id' => (int) $a->id,
                            'legacy_uuid' => $a->uuid ?? null,
                            'avatar_file' => $a->avatar_file ?? null,
                            'avatar_path' => $a->avatar_path ?? null,
                            'contact_image_name' => $b->contact_image_name ?? null,
                            'company_logo_name' => $b->company_logo_name ?? null,
                            'custom_image_name' => $b->custom_image_name ?? null,
                        ],
                        'mapped_target' => [
                            'new_id' => $target?->id,
                            'new_uuid' => $target?->uuid,
                            'matched_by' => $resolved['matched_by'],
                            'disk' => $this->brandingMigrator->getTargetMediaDisk(),
                            'assets' => $targetPaths,
                        ],
                        'warnings' => $warnings,
                        'validations' => $validations,
                    ];
                }
            }
        }

        // 2. Vendor avatar candidates (fill remaining slots up to $limit)
        $remaining = $limit - count($out);
        if ($remaining > 0) {
            $vendorIds = $this->brandingMigrator->getVendorCandidateIds();
            if (!empty($vendorIds)) {
                $vq = $conn->table('vendors')->whereIn('id', $vendorIds)->whereNull('deleted_at');
                if ($search) {
                    $like = '%' . strtolower(trim($search)) . '%';
                    $vq->where(function ($sub) use ($like, $search) {
                        $sub->whereRaw('LOWER(email) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(first_name) LIKE ?', [$like])
                            ->orWhereRaw('LOWER(last_name) LIKE ?', [$like]);
                        if (is_numeric($search)) {
                            $sub->orWhere('id', (int) $search);
                        }
                    });
                }
                $vendors = $vq->orderBy('id')->limit($remaining)->get();
                if ($vendors->isNotEmpty()) {
                    $vIds = $vendors->pluck('id')->all();
                    $vUsers = $conn->table('users')->where('profile_type', 'like', '%Vendor')->whereIn('profile_id', $vIds)->get()->keyBy('profile_id');

                    foreach ($vendors as $v) {
                        $u = $vUsers->get($v->id);
                        $assets = $this->brandingMigrator->inspectVendorAssets($v, $legacyApiBaseUrl);
                        $resolved = $this->brandingMigrator->resolveTargetVendor($orgId, $v, $u);
                        $target = $resolved['row'];

                        $warnings = [];
                        $validations = [];
                        if ($target) {
                            $validations[] = ['status' => 'ok', 'label' => "Linked via {$resolved['matched_by']}: #{$v->id} → #{$target->id}"];
                        } else {
                            $warnings[] = 'Not migrated yet — run Phase 2 (Vendors) first.';
                            $validations[] = ['status' => 'warning', 'label' => 'Not migrated yet (run Phase 2 first)'];
                        }
                        if ($hasSource) {
                            $validations[] = ['status' => 'ok', 'label' => count($assets) . ' asset(s) source ready'];
                        } else {
                            $warnings[] = 'Configure Legacy API Base URL or LEGACY_AWS_BUCKET before execute.';
                            $validations[] = ['status' => 'warning', 'label' => 'Configure Legacy API URL or Legacy S3'];
                        }

                        $targetPaths = [];
                        foreach ($assets as $field => $asset) {
                            $alreadySet = $target && !empty($target->{$field});
                            $targetPaths[$field] = [
                                'target_path' => $target ? "vendors/{$target->uuid}/<uuid>.ext" : 'vendors/<new_uuid>/<uuid>.ext',
                                'status' => $alreadySet ? 'already_populated_will_skip' : 'will_upload',
                                'source_url' => $asset['http_url'],
                                'source_s3_key' => $asset['s3_key'],
                            ];
                        }

                        $existingBrandingMap = $this->ledger->findMap($orgId, 'vendor_branding', (int) $v->id);
                        $validations[] = [
                            'status' => 'ok',
                            'label' => $existingBrandingMap ? 'Avatar already migrated' : 'Avatar not migrated yet',
                        ];

                        $out[] = [
                            'legacy_id' => (int) $v->id,
                            'selection_token' => "vendor:{$v->id}",
                            'already_migrated' => (bool) $existingBrandingMap,
                            'mapped_new_id' => $target ? (int) $target->id : null,
                            'title' => 'Vendor: ' . trim(($v->first_name ?? '') . ' ' . ($v->last_name ?? '')),
                            'subtitle' => (string) ($u->email ?? $v->email ?? 'No email'),
                            'legacy_raw' => [
                                'entity_type' => 'vendor',
                                'legacy_id' => (int) $v->id,
                                'legacy_uuid' => $v->uuid ?? null,
                                'avatar_file' => $v->avatar_file ?? null,
                                'avatar_path' => $v->avatar_path ?? null,
                            ],
                            'mapped_target' => [
                                'new_id' => $target?->id,
                                'new_uuid' => $target?->uuid,
                                'matched_by' => $resolved['matched_by'],
                                'disk' => $this->brandingMigrator->getTargetMediaDisk(),
                                'assets' => $targetPaths,
                            ],
                            'warnings' => $warnings,
                            'validations' => $validations,
                        ];
                    }
                }
            }
        }

        return $out;
    }
}
