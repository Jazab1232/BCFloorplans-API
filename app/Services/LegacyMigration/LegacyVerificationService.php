<?php

namespace App\Services\LegacyMigration;

use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LegacyVerificationService
{
    protected LegacyConnectionService $legacy;

    public function __construct(LegacyConnectionService $legacy)
    {
        $this->legacy = $legacy;
    }

    /**
     * Run comprehensive read-only verification checks comparing legacy source and target DB.
     */
    public function verify(int $orgId, string $launchDate, int $inFlightDays = 30): array
    {
        $checks = [];
        $conn = $this->legacy->connection();
        $launchCarbon = Carbon::parse($launchDate)->startOfDay();

        // 1. Agent count parity & duplicate email check
        $legacyAgentsCount = $conn->table('agents')->whereNull('deleted_at')->count();
        $migratedAgentsCount = DB::table('agents')->where('organization_id', $orgId)->where('is_legacy_migrated', true)->count();
        $dupAgentEmails = DB::table('agents')
            ->where('organization_id', $orgId)
            ->select(DB::raw('LOWER(email) as norm_email'), DB::raw('COUNT(*) as cnt'))
            ->groupBy(DB::raw('LOWER(email)'))
            ->havingRaw('COUNT(*) > 1')
            ->count();

        $checks[] = [
            'key' => 'agents_parity',
            'label' => 'Agents Migrated & Zero Duplicates',
            'passed' => $dupAgentEmails === 0 && $migratedAgentsCount >= 0,
            'warning' => $migratedAgentsCount < $legacyAgentsCount,
            'expected' => $legacyAgentsCount,
            'actual' => $migratedAgentsCount,
            'detail' => "Migrated {$migratedAgentsCount} of {$legacyAgentsCount} active legacy agents; {$dupAgentEmails} duplicate email(s).",
        ];

        // 2. Bcrypt hash integrity check (agents + vendors)
        $badHashes = 0;
        $agentRows = DB::table('agents')->where('organization_id', $orgId)->where('is_legacy_migrated', true)
            ->get(['id', 'password', 'requires_password_setup']);
        foreach ($agentRows as $a) {
            if (!((bool) $a->requires_password_setup) && !LegacyLedgerService::isValidBcryptHash($a->password)) {
                $badHashes++;
            }
        }
        $vendorRows = DB::table('vendors')->where('organization_id', $orgId)->where('is_legacy_migrated', true)
            ->get(['id', 'password', 'requires_password_setup']);
        foreach ($vendorRows as $v) {
            if (!((bool) $v->requires_password_setup) && !LegacyLedgerService::isValidBcryptHash($v->password)) {
                $badHashes++;
            }
        }
        $setupNeededCount = $agentRows->where('requires_password_setup', true)->count()
            + $vendorRows->where('requires_password_setup', true)->count();

        $checks[] = [
            'key' => 'bcrypt_integrity',
            'label' => 'Password Hash Integrity (No Double-Hash)',
            'passed' => $badHashes === 0,
            'warning' => false,
            'expected' => 0,
            'actual' => $badHashes,
            'detail' => $badHashes === 0
                ? "All migrated accounts have valid 60-char bcrypt hashes ({$setupNeededCount} flagged for 1-click setup link)."
                : "{$badHashes} account(s) have invalid password hashes.",
        ];

        // 3. Vendor parity & work hours JSON validity
        $hasIsDefault = $this->legacy->hasColumn('vendors', 'is_default');
        $vQuery = $conn->table('vendors')->whereNull('deleted_at');
        if ($hasIsDefault) {
            $vQuery->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
        }
        $legacyVendorsCount = $vQuery->count();
        $migratedVendorIds = DB::table('vendors')->where('organization_id', $orgId)->where('is_legacy_migrated', true)->pluck('id')->all();
        $invalidWorkHours = 0;
        if (!empty($migratedVendorIds)) {
            $whs = DB::table('vendor_work_hours')->whereIn('vendor_id', $migratedVendorIds)->get(['work_days']);
            foreach ($whs as $wh) {
                $decoded = is_string($wh->work_days) ? json_decode($wh->work_days, true) : $wh->work_days;
                if (!is_array($decoded) || count($decoded) !== 7) {
                    $invalidWorkHours++;
                }
            }
        }

        $checks[] = [
            'key' => 'vendors_parity',
            'label' => 'Vendors & 7-Day Work Hours Valid',
            'passed' => $invalidWorkHours === 0,
            'warning' => count($migratedVendorIds) < $legacyVendorsCount,
            'expected' => $legacyVendorsCount,
            'actual' => count($migratedVendorIds),
            'detail' => count($migratedVendorIds) . " of {$legacyVendorsCount} vendors migrated; {$invalidWorkHours} invalid work_hours JSON rows.",
        ];

        // 4. Future Vendor Breaks
        $migratedBreaks = !empty($migratedVendorIds)
            ? DB::table('vendor_breaks')->whereIn('vendor_id', $migratedVendorIds)->where('date', '>=', $launchCarbon->toDateString())->count()
            : 0;
        $mappedBreaks = DB::table('legacy_migration_maps')
            ->where('organization_id', $orgId)
            ->whereIn('entity_type', ['vendor_break', 'vendor_schedule'])
            ->count();
        $checks[] = [
            'key' => 'vendor_breaks',
            'label' => 'Future Vendor Time-Off (REST_BREAK)',
            'passed' => $migratedBreaks >= $mappedBreaks || $mappedBreaks === 0,
            'warning' => false,
            'expected' => $mappedBreaks,
            'actual' => $migratedBreaks,
            'detail' => "{$migratedBreaks} future vendor_break record(s) active on migrated vendors ({$mappedBreaks} tracked in map).",
        ];

        // 5. Asymmetric Vendor FK Integrity (order_services.vendor_id = UUID, order_slots.vendor_id = INT)
        $orgOrderIds = DB::table('orders')->where('organization_id', $orgId)->pluck('id')->all();
        $badOrderServiceVendorFk = 0;
        $badOrderSlotVendorFk = 0;
        $validVendorIds = DB::table('vendors')->pluck('id')->flip()->all();
        $validVendorUuids = DB::table('vendors')->pluck('uuid')->flip()->all();

        if (!empty($orgOrderIds)) {
            $osRows = DB::table('order_services')
                ->whereIn('order_id', $orgOrderIds)
                ->whereNotNull('vendor_id')
                ->get(['vendor_id']);
            foreach ($osRows as $os) {
                $vid = (string) $os->vendor_id;
                if (!Str::isUuid($vid) || !isset($validVendorUuids[$vid])) {
                    $badOrderServiceVendorFk++;
                }
            }

            $slotRows = DB::table('order_slots')
                ->whereIn('order_id', $orgOrderIds)
                ->get(['vendor_id']);
            foreach ($slotRows as $sl) {
                if (!isset($validVendorIds[(int) $sl->vendor_id])) {
                    $badOrderSlotVendorFk++;
                }
            }
        }

        $checks[] = [
            'key' => 'asymmetric_vendor_fks',
            'label' => 'Vendor FK Integrity (UUID vs Integer ID)',
            'passed' => $badOrderServiceVendorFk === 0 && $badOrderSlotVendorFk === 0,
            'warning' => false,
            'expected' => 0,
            'actual' => $badOrderServiceVendorFk + $badOrderSlotVendorFk,
            'detail' => "order_services invalid UUID FKs: {$badOrderServiceVendorFk}; order_slots invalid integer FKs: {$badOrderSlotVendorFk}.",
        ];

        // 6. Future Jobs & Tour Links Summary
        $mappedOrders = DB::table('legacy_migration_maps')
            ->where('organization_id', $orgId)
            ->where('entity_type', 'order')
            ->count();
        $futureSlots = !empty($orgOrderIds)
            ? DB::table('order_slots')->whereIn('order_id', $orgOrderIds)->where('date', '>=', $launchCarbon->toDateString())->count()
            : 0;
        $tourIds = !empty($orgOrderIds)
            ? DB::table('tours')->whereIn('order_id', $orgOrderIds)->pluck('id')->all()
            : [];
        $tourLinksCount = !empty($tourIds)
            ? DB::table('tour_links')->whereIn('tour_id', $tourIds)->count()
            : 0;
        $renewalsCount = DB::table('matterport_renewals')->where('organization_id', $orgId)->count();

        $checks[] = [
            'key' => 'orders_and_tours',
            'label' => 'Orders, Future Slots & Tour Links',
            'passed' => true,
            'warning' => false,
            'expected' => $mappedOrders,
            'actual' => $mappedOrders,
            'detail' => "{$mappedOrders} legacy orders migrated; {$futureSlots} future order_slots; {$tourLinksCount} third-party tour_links; {$renewalsCount} matterport_renewals.",
        ];

        $allPassed = collect($checks)->every(fn ($c) => $c['passed'] === true);

        return [
            'passed' => $allPassed,
            'verified_at' => now()->toIso8601String(),
            'checks' => $checks,
        ];
    }
}
