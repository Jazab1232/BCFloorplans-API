<?php

namespace App\Services\LegacyMigration\Migrators;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\LegacyMigration\LegacyServiceMapping;
use App\Models\Organization;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyLedgerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class VendorMigrator
{
    protected LegacyConnectionService $legacy;
    protected LegacyLedgerService $ledger;

    public function __construct(LegacyConnectionService $legacy, LegacyLedgerService $ledger)
    {
        $this->legacy = $legacy;
        $this->ledger = $ledger;
    }

    public function countTotal(): int
    {
        $q = $this->legacy->connection()->table('vendors')->whereNull('deleted_at');
        if ($this->legacy->hasColumn('vendors', 'is_default')) {
            $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
        }
        return $q->count();
    }

    public function countFutureBreaks(string $launchDate, ?array $onlyVendorIds = null): int
    {
        if ($onlyVendorIds !== null && empty($onlyVendorIds)) {
            return 0;
        }
        $conn = $this->legacy->connection();
        $launch = Carbon::parse($launchDate)->startOfDay();
        $count = 0;

        if ($this->legacy->hasColumn('services', 'type')) {
            $restIds = $conn->table('services')->where('type', 'REST_BREAK')->pluck('id')->all();
            if (!empty($restIds)) {
                $bq = $conn->table('order_schedules')
                    ->whereNull('deleted_at')
                    ->whereIn('service_id', $restIds)
                    ->where('end', '>=', $launch->toDateTimeString());
                if ($onlyVendorIds !== null) {
                    $bq->whereIn('vendor_id', $onlyVendorIds);
                }
                $count += $bq->count();
            }
        }

        if ($this->legacy->hasTable('vendor_schedules')) {
            $vsq = $conn->table('vendor_schedules')
                ->whereNull('deleted_at')
                ->where('date', '>=', $launch->toDateString());
            if ($onlyVendorIds !== null) {
                $vsq->whereIn('vendor_id', $onlyVendorIds);
            }
            $count += $vsq->count();
        }

        return $count;
    }

    /**
     * Collect legacy service IDs assigned to non-default vendors for pre-flight verification.
     */
    public function getReferencedLegacyServiceIds(?array $onlyVendorIds = null): array
    {
        if (!$this->legacy->hasTable('service_vendor')) {
            return [];
        }
        if ($onlyVendorIds !== null && empty($onlyVendorIds)) {
            return [];
        }
        $conn = $this->legacy->connection();
        $vendorIdsQ = $conn->table('vendors')->whereNull('deleted_at');
        if ($this->legacy->hasColumn('vendors', 'is_default')) {
            $vendorIdsQ->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
        }
        if ($onlyVendorIds !== null) {
            $vendorIdsQ->whereIn('id', $onlyVendorIds);
        }
        $vendorIds = $vendorIdsQ->pluck('id')->all();
        if (empty($vendorIds)) {
            return [];
        }
        return $conn->table('service_vendor')
            ->whereIn('vendor_id', $vendorIds)
            ->distinct()
            ->pluck('service_id')
            ->map(fn ($id) => (int) $id)
            ->all();
    }

    /**
     * Pure transformation function shared by both Preview UI and real execution.
     */
    public function transformVendor(
        object $v,
        ?object $legacyUser,
        $availabilityRows,
        array $legacyServiceIds,
        int $orgId,
        string $orgName,
        $serviceMappingsByLegacyId
    ): array {
        $warnings = [];
        $validations = [];

        $email = strtolower(trim((string) ($legacyUser->email ?? $v->email ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $validations[] = ['status' => 'error', 'label' => 'Missing or invalid email'];
        } else {
            $validations[] = ['status' => 'ok', 'label' => 'Valid email'];
        }

        $authType = strtoupper((string) ($legacyUser->auth_type ?? 'EMAIL'));
        $rawHash = $legacyUser->password ?? null;
        $hasValidBcrypt = $authType !== 'PHONE' && LegacyLedgerService::isValidBcryptHash($rawHash);
        if ($hasValidBcrypt) {
            $validations[] = ['status' => 'ok', 'label' => 'Bcrypt password preserved'];
        } else {
            $warnings[] = 'Missing/non-bcrypt password — flagged for 1-click setup link.';
            $validations[] = ['status' => 'warning', 'label' => 'Password setup link required'];
        }

        $uuid = !empty($v->uuid) && Str::isUuid((string) $v->uuid) ? (string) $v->uuid : (string) Str::uuid();
        $primaryPhone = trim((string) ($v->mobile_number ?? ''));
        if ($primaryPhone === '') {
            $primaryPhone = trim((string) ($v->phone_number ?? ''));
        }
        if ($primaryPhone === '') {
            $primaryPhone = '000-000-0000';
            $warnings[] = 'Legacy phone missing; defaulted to 000-000-0000.';
        }

        $secondaryPhone = trim((string) ($v->phone_number ?? ''));
        if ($secondaryPhone === $primaryPhone) {
            $secondaryPhone = '';
        }

        $sendTo = strtoupper((string) ($v->send_email_notifications_to ?? 'PRIMARY'));
        $syncEmail = match ($sendTo) {
            'SECONDARY' => 'secondary',
            'PRIMARY_AND_SECONDARY' => 'both',
            default => 'primary',
        };

        // Service area polygon JSON [{lat, lng}, ...]
        $coordinates = null;
        if (!empty($v->service_area_cordinates)) {
            $decoded = is_string($v->service_area_cordinates)
                ? json_decode($v->service_area_cordinates, true)
                : $v->service_area_cordinates;
            if (is_array($decoded) && count($decoded) >= 3) {
                $coordinates = array_values(array_map(fn ($pt) => [
                    'lat' => (float) ($pt['lat'] ?? $pt['latitude'] ?? 0),
                    'lng' => (float) ($pt['lng'] ?? $pt['longitude'] ?? 0),
                ], $decoded));
                $validations[] = ['status' => 'ok', 'label' => 'Service polygon: ' . count($coordinates) . ' pts'];
            } else {
                $warnings[] = 'Malformed service_area_cordinates ignored.';
            }
        }

        $vendorActive = strtoupper((string) ($v->status ?? 'ACTIVE')) === 'ACTIVE';
        $userActive = !$legacyUser || strtoupper((string) ($legacyUser->status ?? 'ACTIVE')) === 'ACTIVE';
        $isActive = (bool) ($vendorActive && $userActive);

        $vendorAttrs = [
            'uuid' => $uuid,
            'organization_id' => $orgId,
            'first_name' => trim((string) ($v->first_name ?? '')) ?: 'Vendor',
            'last_name' => trim((string) ($v->last_name ?? '')),
            'email' => $email,
            'secondary_email' => !empty($v->secondary_email) ? strtolower(trim((string) $v->secondary_email)) : null,
            'notification_email' => true,
            'email_type' => $syncEmail,
            'primary_phone' => $primaryPhone,
            'secondary_phone' => $secondaryPhone !== '' ? $secondaryPhone : null,
            'name_on_booking' => true,
            'review_files' => false,
            'sync_google_calendar' => false, // Legacy used central admin calendar; vendor connects OAuth on Day 1
            'sync_google' => false,
            'sync_email' => $syncEmail,
            'status' => $isActive,
            'coordinates' => $coordinates,
            'is_legacy_migrated' => true,
            'requires_password_setup' => !$hasValidBcrypt,
            'legacy_id' => (int) $v->id,
        ];

        // Parse address_details JSON for city/province
        $city = 'Vancouver';
        $province = trim((string) ($v->state ?? '')) ?: 'BC';
        if (!empty($v->address_details)) {
            $addrJson = is_string($v->address_details) ? json_decode($v->address_details, true) : (array) $v->address_details;
            if (is_array($addrJson)) {
                $city = $addrJson['city'] ?? $addrJson['locality'] ?? $city;
                $province = $addrJson['province'] ?? $addrJson['state'] ?? $province;
            }
        }
        $line2Parts = array_filter([trim((string) ($v->apartment_number ?? '')), trim((string) ($v->address_line_2 ?? ''))]);

        $addressAttrs = [
            'uuid' => (string) Str::uuid(),
            'type' => 'start_location',
            'address_line_1' => trim((string) ($v->address_line_1 ?? '')) ?: 'Not Provided',
            'address_line_2' => !empty($line2Parts) ? implode(', ', $line2Parts) : null,
            'city' => (string) $city,
            'province' => (string) $province,
            'country' => 'Canada',
        ];

        $enableServiceArea = (bool) ($v->enable_service_area ?? false);
        // NOTE boolean inversion: legacy override_service_area=1 means allow outside area; new force_service_area=true enforces area
        $forceServiceArea = isset($v->enforce_service_area)
            ? (bool) $v->enforce_service_area
            : !((bool) ($v->override_service_area ?? false));

        $settingsAttrs = [
            'uuid' => (string) Str::uuid(),
            'payment_per_km' => 0.68,
            'enable_service_area' => $enableServiceArea,
            'force_service_area' => $forceServiceArea,
            'is_kilometers' => true,
        ];

        // Build 7-day work_days JSON array expected by VendorController
        $dayMap = [
            'MONDAY' => 'mon',
            'TUESDAY' => 'tue',
            'WEDNESDAY' => 'wed',
            'THURSDAY' => 'thu',
            'FRIDAY' => 'fri',
            'SATURDAY' => 'sat',
            'SUNDAY' => 'sun',
        ];
        $availByDay = [];
        foreach ($availabilityRows as $ar) {
            $availByDay[strtoupper((string) ($ar->day ?? ''))] = $ar;
        }

        $workDays = [];
        $defaultStart = $this->formatTimeHi($v->start_time ?? '08:00');
        $defaultEnd = $this->formatTimeHi($v->end_time ?? '18:00');

        foreach ($dayMap as $legacyDay => $shortDay) {
            $avail = $availByDay[$legacyDay] ?? null;
            $legacyFlagCol = strtolower($legacyDay);
            $hasFlag = property_exists($v, $legacyFlagCol);
            $isOff = $avail ? false : ($hasFlag ? !((bool) $v->{$legacyFlagCol}) : false);

            $startTime = $avail ? $this->formatTimeHi($avail->start_time ?? $defaultStart) : $defaultStart;
            $endTime = $avail ? $this->formatTimeHi($avail->end_time ?? $defaultEnd) : $defaultEnd;
            if ($endTime <= $startTime) {
                $startTime = '08:00';
                $endTime = '18:00';
            }

            $workDays[] = [
                'day' => $shortDay,
                'start_time' => $startTime,
                'end_time' => $endTime,
                'is_off' => (bool) $isOff,
                'is_twilight' => $avail ? (bool) ($avail->override_end_time_for_twilight ?? false) : false,
            ];
        }

        $workHoursAttrs = [
            'uuid' => (string) Str::uuid(),
            'start_time' => $defaultStart,
            'end_time' => $defaultEnd,
            'work_days' => $workDays,
            'repeat_weekly' => '1',
            'commute_minutes' => 30,
            'timezone' => 'America/Vancouver',
        ];

        $validations[] = ['status' => 'ok', 'label' => '7-day work hours normalized'];

        // Map vendor services via verified LegacyServiceMapping
        $mappedServiceIds = [];
        $unmappedServiceCount = 0;
        foreach ($legacyServiceIds as $lsId) {
            $m = $serviceMappingsByLegacyId->get($lsId);
            if (!$m) {
                $unmappedServiceCount++;
                continue;
            }
            if ($m->mapping_action === 'map_to_service' && $m->new_service_id) {
                $mappedServiceIds[(int) $m->new_service_id] = true;
            }
        }
        $mappedNewServiceIds = array_keys($mappedServiceIds);

        if ($unmappedServiceCount > 0) {
            $warnings[] = "{$unmappedServiceCount} legacy service link(s) had no mapping and were skipped.";
            $validations[] = ['status' => 'warning', 'label' => "{$unmappedServiceCount} unmapped service(s)"];
        } else {
            $validations[] = ['status' => 'ok', 'label' => count($mappedNewServiceIds) . ' service(s) mapped'];
        }

        return [
            'vendor' => $vendorAttrs,
            'company' => ['uuid' => (string) Str::uuid(), 'company_name' => $orgName],
            'address' => $addressAttrs,
            'settings' => $settingsAttrs,
            'work_hours' => $workHoursAttrs,
            'mapped_service_ids' => $mappedNewServiceIds,
            'raw_password_hash' => $hasValidBcrypt ? (string) $rawHash : null,
            'has_valid_bcrypt' => $hasValidBcrypt,
            'warnings' => $warnings,
            'validations' => $validations,
        ];
    }

    /**
     * Process one chunk of legacy vendors.
     */
    public function processChunk(LegacyMigrationRun $run, int $offset, int $limit, ?array $onlyIds = null): array
    {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $orgName = (string) (Organization::where('id', $orgId)->value('name') ?: 'BC Floor Plans');
        $conn = $this->legacy->connection();

        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];
        $sliceIds = null;

        if ($onlyIds !== null) {
            $sliceIds = array_slice($onlyIds, $offset, $limit);
            if (empty($sliceIds)) {
                return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
            }
            $vq = $conn->table('vendors')->whereNull('deleted_at')->whereIn('id', $sliceIds);
            if ($this->legacy->hasColumn('vendors', 'is_default')) {
                $vq->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
            }
            $rows = $vq->orderBy('id')->get();
        } else {
            $vq = $conn->table('vendors')->whereNull('deleted_at');
            if ($this->legacy->hasColumn('vendors', 'is_default')) {
                $vq->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
            }
            $rows = $vq->orderBy('id')->offset($offset)->limit($limit)->get();
        }

        if ($rows->isEmpty()) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $vendorIds = $rows->pluck('id')->all();
        $usersByVendorId = $conn->table('users')
            ->where('profile_type', 'like', '%Vendor')
            ->whereIn('profile_id', $vendorIds)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('profile_id');

        $availByVendor = $this->legacy->hasTable('vendor_availbilty')
            ? $conn->table('vendor_availbilty')
                ->whereIn('vendor_id', $vendorIds)
                ->whereNull('deleted_at')
                ->get()
                ->groupBy('vendor_id')
            : collect();

        $serviceLinksByVendor = $this->legacy->hasTable('service_vendor')
            ? $conn->table('service_vendor')
                ->whereIn('vendor_id', $vendorIds)
                ->get()
                ->groupBy('vendor_id')
            : collect();

        $serviceMappings = LegacyServiceMapping::where('organization_id', $orgId)->get()->keyBy('legacy_service_id');

        foreach ($rows as $v) {
            $stats['processed']++;
            $legacyUser = $usersByVendorId->get($v->id);
            $availRows = $availByVendor->get($v->id, collect());
            $legacyServiceIds = $serviceLinksByVendor->get($v->id, collect())->pluck('service_id')->map(fn ($id) => (int) $id)->all();

            try {
                $t = $this->transformVendor($v, $legacyUser, $availRows, $legacyServiceIds, $orgId, $orgName, $serviceMappings);
                $vAttrs = $t['vendor'];
                $warnings = $t['warnings'];

                if ($vAttrs['email'] === '' || !filter_var($vAttrs['email'], FILTER_VALIDATE_EMAIL)) {
                    $stats['skipped']++;
                    $stats['warnings']++;
                    $this->ledger->log($run, 'warning', "Skipped vendor #{$v->id}: missing or invalid email.", 'vendor', (int) $v->id, $v->uuid ?? null);
                    continue;
                }

                $payloadHash = LegacyLedgerService::hashPayload([$v, $legacyUser?->email, $availRows->toArray(), $legacyServiceIds]);
                $existingMap = $this->ledger->findMap($orgId, 'vendor', (int) $v->id);

                if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $existingByEmail = DB::table('vendors')->whereRaw('LOWER(email) = ?', [$vAttrs['email']])->first();
                    if (!$existingMap && $existingByEmail && !$existingByEmail->is_legacy_migrated) {
                        $stats['skipped']++;
                        $this->ledger->log($run, 'info', "[DRY RUN] Vendor #{$v->id} ({$vAttrs['email']}): matches manually-created vendor #{$existingByEmail->id}; will link without overwriting profile.", 'vendor', (int) $v->id, $v->uuid ?? null, (int) $existingByEmail->id);
                    } elseif ($existingMap || $existingByEmail) {
                        $stats['updated']++;
                    } else {
                        $stats['created']++;
                    }
                    $stats['warnings'] += count($warnings);
                    continue;
                }

                DB::transaction(function () use ($run, $orgId, $v, $t, $vAttrs, $warnings, $payloadHash, $existingMap, &$stats) {
                    $now = now();
                    $target = $existingMap ? DB::table('vendors')->where('id', $existingMap->new_id)->first() : null;
                    if (!$target) {
                        $target = DB::table('vendors')->whereRaw('LOWER(email) = ?', [$vAttrs['email']])->first();
                    }

                    if ($target && !$existingMap && !$target->is_legacy_migrated) {
                        // Preserve manually-created vendor profiles (name, work hours, settings, payouts, password) untouched
                        if ($target->legacy_id === null) {
                            $this->ledger->updateRow($run, 'vendors', (int) $target->id, ['legacy_id' => (int) $v->id], 'vendor', (int) $v->id);
                        }
                        $this->ledger->recordMap($run, $orgId, 'vendor', (int) $v->id, $v->uuid ?? null, (int) $target->id, (string) $target->uuid, $payloadHash);
                        $this->ledger->log(
                            $run,
                            'info',
                            "Linked legacy vendor #{$v->id} to existing manually-created vendor #{$target->id} ({$vAttrs['email']}) without overwriting profile.",
                            'vendor',
                            (int) $v->id,
                            $v->uuid ?? null,
                            (int) $target->id
                        );
                        $stats['skipped']++;
                        return;
                    }

                    if ($target) {
                        $newVendorId = (int) $target->id;
                        $updateData = [
                            'first_name' => $vAttrs['first_name'],
                            'last_name' => $vAttrs['last_name'],
                            'secondary_email' => $vAttrs['secondary_email'],
                            'primary_phone' => $vAttrs['primary_phone'],
                            'secondary_phone' => $vAttrs['secondary_phone'],
                            'sync_email' => $vAttrs['sync_email'],
                            'email_type' => $vAttrs['email_type'],
                            'status' => $vAttrs['status'],
                            'coordinates' => $vAttrs['coordinates'],
                            'is_legacy_migrated' => true,
                            'legacy_id' => (int) $v->id,
                            'updated_at' => $now,
                        ];
                        if (!$target->is_legacy_migrated && $t['has_valid_bcrypt']) {
                            $updateData['password'] = $t['raw_password_hash'];
                            $updateData['requires_password_setup'] = false;
                        }
                        $this->ledger->updateRow($run, 'vendors', $newVendorId, $updateData, 'vendor', (int) $v->id);
                        $this->ledger->recordMap($run, $orgId, 'vendor', (int) $v->id, $v->uuid ?? null, $newVendorId, (string) $target->uuid, $payloadHash);
                        $stats['updated']++;
                    } else {
                        if (DB::table('vendors')->where('uuid', $vAttrs['uuid'])->exists()) {
                            $vAttrs['uuid'] = (string) Str::uuid();
                        }
                        $vAttrs['password'] = $t['has_valid_bcrypt']
                            ? $t['raw_password_hash']
                            : Hash::make(Str::random(40));
                        $vAttrs['created_at'] = $v->created_at ?? $now;
                        $vAttrs['updated_at'] = $now;

                        $newVendorId = $this->ledger->insertRow($run, 'vendors', $vAttrs, 'vendor', (int) $v->id);
                        $this->ledger->recordMap($run, $orgId, 'vendor', (int) $v->id, $v->uuid ?? null, $newVendorId, $vAttrs['uuid'], $payloadHash);
                        $stats['created']++;
                    }

                    // Upsert related records through ledger
                    $existingCompany = DB::table('vendor_companies')->where('vendor_id', $newVendorId)->first();
                    if (!$existingCompany) {
                        $this->ledger->insertRow($run, 'vendor_companies', array_merge($t['company'], [
                            'vendor_id' => $newVendorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]), 'vendor_company', (int) $v->id);
                    }

                    $existingAddr = DB::table('vendor_addresses')->where('vendor_id', $newVendorId)->where('type', 'start_location')->first();
                    if ($existingAddr) {
                        $addrUpdate = $t['address'];
                        unset($addrUpdate['uuid']);
                        $addrUpdate['updated_at'] = $now;
                        $this->ledger->updateRow($run, 'vendor_addresses', (int) $existingAddr->id, $addrUpdate, 'vendor_address', (int) $v->id);
                    } else {
                        $this->ledger->insertRow($run, 'vendor_addresses', array_merge($t['address'], [
                            'vendor_id' => $newVendorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]), 'vendor_address', (int) $v->id);
                    }

                    $existingSettings = DB::table('vendor_settings')->where('vendor_id', $newVendorId)->first();
                    if ($existingSettings) {
                        $sUpd = $t['settings'];
                        unset($sUpd['uuid']);
                        $sUpd['updated_at'] = $now;
                        $this->ledger->updateRow($run, 'vendor_settings', (int) $existingSettings->id, $sUpd, 'vendor_setting', (int) $v->id);
                    } else {
                        $this->ledger->insertRow($run, 'vendor_settings', array_merge($t['settings'], [
                            'vendor_id' => $newVendorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]), 'vendor_setting', (int) $v->id);
                    }

                    $existingWh = DB::table('vendor_work_hours')->where('vendor_id', $newVendorId)->first();
                    if ($existingWh) {
                        $whUpd = $t['work_hours'];
                        unset($whUpd['uuid']);
                        $whUpd['updated_at'] = $now;
                        $this->ledger->updateRow($run, 'vendor_work_hours', (int) $existingWh->id, $whUpd, 'vendor_work_hour', (int) $v->id);
                    } else {
                        $this->ledger->insertRow($run, 'vendor_work_hours', array_merge($t['work_hours'], [
                            'vendor_id' => $newVendorId,
                            'created_at' => $now,
                            'updated_at' => $now,
                        ]), 'vendor_work_hour', (int) $v->id);
                    }

                    // Initialize vendor_services & vendor_service_options using NEW system default payouts
                    foreach ($t['mapped_service_ids'] as $newServiceId) {
                        $svc = DB::table('services')->where('id', $newServiceId)->first();
                        if (!$svc) {
                            continue;
                        }
                        $orgOverride = DB::table('organization_services')
                            ->where('organization_id', $orgId)
                            ->where('service_id', $newServiceId)
                            ->first();

                        $existingVs = DB::table('vendor_services')
                            ->where('vendor_id', $newVendorId)
                            ->where('service_id', $newServiceId)
                            ->first();

                        if (!$existingVs) {
                            $vsId = $this->ledger->insertRow($run, 'vendor_services', [
                                'uuid' => (string) Str::uuid(),
                                'vendor_id' => $newVendorId,
                                'service_id' => $newServiceId,
                                'status' => true,
                                'pay_type' => $orgOverride->vendor_pay_type ?? $svc->vendor_pay_type ?? 'flat',
                                'vendor_price' => (float) ($orgOverride->vendor_price ?? $svc->vendor_price ?? 0),
                                'sq_ft_rate' => $orgOverride->vendor_sq_ft_rate ?? $svc->vendor_sq_ft_rate ?? null,
                                'min_price' => $orgOverride->vendor_min_price ?? $svc->vendor_min_price ?? null,
                                'unit_rate' => $orgOverride->vendor_unit_rate ?? $svc->vendor_unit_rate ?? null,
                                'hourly_rate' => $orgOverride->vendor_hourly_rate ?? $svc->vendor_hourly_rate ?? null,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ], 'vendor_service', (int) $v->id);

                            $options = DB::table('product_options')->where('service_id', $newServiceId)->get();
                            foreach ($options as $opt) {
                                $this->ledger->insertRow($run, 'vendor_service_options', [
                                    'uuid' => (string) Str::uuid(),
                                    'vendor_service_id' => $vsId,
                                    'option_id' => $opt->id,
                                    'vendor_price' => (float) ($opt->vendor_price ?? 0),
                                    'pay_type' => $opt->vendor_pay_type ?? 'flat',
                                    'sq_ft_rate' => $opt->vendor_sq_ft_rate ?? null,
                                    'min_price' => $opt->vendor_min_price ?? null,
                                    'unit_rate' => $opt->vendor_unit_rate ?? null,
                                    'hourly_rate' => $opt->vendor_hourly_rate ?? null,
                                    'is_active' => true,
                                    'created_at' => $now,
                                    'updated_at' => $now,
                                ], 'vendor_service_option', (int) $v->id);
                            }
                        }
                    }

                    $stats['warnings'] += count($warnings);
                    foreach ($warnings as $w) {
                        $this->ledger->log($run, 'warning', "Vendor #{$v->id} ({$vAttrs['email']}): {$w}", 'vendor', (int) $v->id, $v->uuid ?? null, $newVendorId);
                    }
                });
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log($run, 'error', "Failed migrating vendor #{$v->id}: " . $e->getMessage(), 'vendor', (int) $v->id, $v->uuid ?? null);
            }
        }

        $isDone = $onlyIds !== null
            ? ($offset + count($sliceIds)) >= count($onlyIds)
            : $rows->count() < $limit;
        $nextOffset = $onlyIds !== null
            ? $offset + count($sliceIds)
            : $offset + $rows->count();

        return [
            'done' => $isDone,
            'stats' => $stats,
            'next_offset' => $nextOffset,
        ];
    }

    /**
     * Stage 2 of Vendors Phase: migrate future REST_BREAK order_schedules and vendor_schedules into vendor_breaks.
     */
    public function processFutureBreaks(LegacyMigrationRun $run, string $launchDate, ?array $onlyVendorIds = null): array
    {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $conn = $this->legacy->connection();
        $launch = Carbon::parse($launchDate)->startOfDay();
        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];

        if ($onlyVendorIds !== null && empty($onlyVendorIds)) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => 0];
        }

        // 1. Legacy REST_BREAK rows stored inside order_schedules
        $restBreakIds = $this->legacy->hasColumn('services', 'type')
            ? $conn->table('services')->where('type', 'REST_BREAK')->pluck('id')->all()
            : [];

        if (!empty($restBreakIds)) {
            $breaksQ = $conn->table('order_schedules')
                ->leftJoin('orders', 'orders.id', '=', 'order_schedules.order_id')
                ->whereNull('order_schedules.deleted_at')
                ->whereIn('order_schedules.service_id', $restBreakIds)
                ->where('order_schedules.end', '>=', $launch->toDateTimeString())
                ->select([
                    'order_schedules.*',
                    'orders.property_address as order_address',
                ])
                ->orderBy('order_schedules.id');
            if ($onlyVendorIds !== null) {
                $breaksQ->whereIn('order_schedules.vendor_id', $onlyVendorIds);
            }
            $breaks = $breaksQ->get();

            foreach ($breaks as $b) {
                $stats['processed']++;
                try {
                    $vendorMap = $this->ledger->findMap($orgId, 'vendor', (int) $b->vendor_id);
                    if (!$vendorMap) {
                        $stats['skipped']++;
                        $stats['warnings']++;
                        $this->ledger->log($run, 'warning', "Skipped REST_BREAK #{$b->id}: vendor #{$b->vendor_id} not migrated.", 'vendor_break', (int) $b->id);
                        continue;
                    }

                    $start = Carbon::parse($b->start);
                    $end = Carbon::parse($b->end);
                    $title = trim((string) ($b->book_off_time_topic ?? '')) ?: 'Time Off';
                    $address = trim((string) ($b->order_address ?? '')) ?: 'Vancouver, BC';
                    $payloadHash = LegacyLedgerService::hashPayload([$b->start, $b->end, $title, $b->vendor_id]);
                    $existingMap = $this->ledger->findMap($orgId, 'vendor_break', (int) $b->id);

                    if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                        $stats['skipped']++;
                        continue;
                    }
                    if ($isDryRun) {
                        $existingMap ? $stats['updated']++ : $stats['created']++;
                        continue;
                    }

                    DB::transaction(function () use ($run, $orgId, $b, $vendorMap, $start, $end, $title, $address, $payloadHash, $existingMap, &$stats) {
                        $now = now();
                        $breakData = [
                            'vendor_id' => (int) $vendorMap->new_id,
                            'title' => Str::limit($title, 250, ''),
                            'date' => $start->toDateString(),
                            'start_date' => $start->toDateString(),
                            'end_date' => $end->toDateString(),
                            'start_time' => $start->format('H:i:s'),
                            'end_time' => $end->format('H:i:s'),
                            'address' => Str::limit($address, 490, ''),
                            'updated_at' => $now,
                        ];

                        if ($existingMap) {
                            $this->ledger->updateRow($run, 'vendor_breaks', (int) $existingMap->new_id, $breakData, 'vendor_break', (int) $b->id);
                            $this->ledger->recordMap($run, $orgId, 'vendor_break', (int) $b->id, $b->uuid ?? null, (int) $existingMap->new_id, (string) $existingMap->new_uuid, $payloadHash);
                            $stats['updated']++;
                        } else {
                            $uuid = !empty($b->uuid) && Str::isUuid((string) $b->uuid) ? (string) $b->uuid : (string) Str::uuid();
                            if (DB::table('vendor_breaks')->where('uuid', $uuid)->exists()) {
                                $uuid = (string) Str::uuid();
                            }
                            $breakData['uuid'] = $uuid;
                            $breakData['created_at'] = $now;
                            $newId = $this->ledger->insertRow($run, 'vendor_breaks', $breakData, 'vendor_break', (int) $b->id);
                            $this->ledger->recordMap($run, $orgId, 'vendor_break', (int) $b->id, $b->uuid ?? null, $newId, $uuid, $payloadHash);
                            $stats['created']++;
                        }
                    });
                } catch (Throwable $e) {
                    $stats['errors']++;
                    $this->ledger->log($run, 'error', "Failed migrating REST_BREAK #{$b->id}: " . $e->getMessage(), 'vendor_break', (int) $b->id);
                }
            }
        }

        // 2. Legacy vendor_schedules (whole-day or partial days off)
        if ($this->legacy->hasTable('vendor_schedules')) {
            $vsQ = $conn->table('vendor_schedules')
                ->whereNull('deleted_at')
                ->where('date', '>=', $launch->toDateString())
                ->orderBy('id');
            if ($onlyVendorIds !== null) {
                $vsQ->whereIn('vendor_id', $onlyVendorIds);
            }
            $vsRows = $vsQ->get();

            foreach ($vsRows as $vs) {
                $stats['processed']++;
                try {
                    $vendorMap = $this->ledger->findMap($orgId, 'vendor', (int) $vs->vendor_id);
                    if (!$vendorMap) {
                        $stats['skipped']++;
                        continue;
                    }

                    $isWhole = (bool) ($vs->is_whole_day ?? false);
                    $startTime = $isWhole ? '00:00:00' : $this->formatTimeHis($vs->from_time ?? '00:00:00');
                    $endTime = $isWhole ? '23:59:00' : $this->formatTimeHis($vs->to_time ?? '23:59:00');
                    $payloadHash = LegacyLedgerService::hashPayload([$vs->date, $startTime, $endTime, $vs->vendor_id]);
                    $existingMap = $this->ledger->findMap($orgId, 'vendor_schedule', (int) $vs->id);

                    if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                        $stats['skipped']++;
                        continue;
                    }
                    if ($isDryRun) {
                        $existingMap ? $stats['updated']++ : $stats['created']++;
                        continue;
                    }

                    DB::transaction(function () use ($run, $orgId, $vs, $vendorMap, $startTime, $endTime, $isWhole, $payloadHash, $existingMap, &$stats) {
                        $now = now();
                        $data = [
                            'vendor_id' => (int) $vendorMap->new_id,
                            'title' => $isWhole ? 'Day Off (Migrated)' : 'Time Off (Migrated)',
                            'date' => (string) $vs->date,
                            'start_date' => (string) $vs->date,
                            'end_date' => (string) $vs->date,
                            'start_time' => $startTime,
                            'end_time' => $endTime,
                            'address' => 'Vancouver, BC',
                            'updated_at' => $now,
                        ];

                        if ($existingMap) {
                            $this->ledger->updateRow($run, 'vendor_breaks', (int) $existingMap->new_id, $data, 'vendor_schedule', (int) $vs->id);
                            $this->ledger->recordMap($run, $orgId, 'vendor_schedule', (int) $vs->id, $vs->uuid ?? null, (int) $existingMap->new_id, (string) $existingMap->new_uuid, $payloadHash);
                            $stats['updated']++;
                        } else {
                            $uuid = (string) Str::uuid();
                            $data['uuid'] = $uuid;
                            $data['created_at'] = $now;
                            $newId = $this->ledger->insertRow($run, 'vendor_breaks', $data, 'vendor_schedule', (int) $vs->id);
                            $this->ledger->recordMap($run, $orgId, 'vendor_schedule', (int) $vs->id, $vs->uuid ?? null, $newId, $uuid, $payloadHash);
                            $stats['created']++;
                        }
                    });
                } catch (Throwable $e) {
                    $stats['errors']++;
                    $this->ledger->log($run, 'error', "Failed migrating vendor_schedule #{$vs->id}: " . $e->getMessage(), 'vendor_schedule', (int) $vs->id);
                }
            }
        }

        return ['done' => true, 'stats' => $stats, 'next_offset' => 0];
    }

    protected function formatTimeHi(?string $raw): string
    {
        if (empty($raw)) {
            return '08:00';
        }
        try {
            return Carbon::parse($raw)->format('H:i');
        } catch (Throwable) {
            return '08:00';
        }
    }

    protected function formatTimeHis(?string $raw): string
    {
        if (empty($raw)) {
            return '00:00:00';
        }
        try {
            return Carbon::parse($raw)->format('H:i:s');
        } catch (Throwable) {
            return '00:00:00';
        }
    }
}
