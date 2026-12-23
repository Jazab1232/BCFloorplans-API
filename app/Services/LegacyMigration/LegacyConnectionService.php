<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyServiceMapping;
use App\Models\Organization;
use Carbon\Carbon;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

class LegacyConnectionService
{
    public const DEFAULT_CONNECTION = 'legacy_mysql';

    protected string $connectionName;

    public function __construct(?string $connectionName = null)
    {
        $this->connectionName = $connectionName ?: config('legacy_migration.connection', self::DEFAULT_CONNECTION);
    }

    public function getConnectionName(): string
    {
        return $this->connectionName;
    }

    public function connection(): ConnectionInterface
    {
        return DB::connection($this->connectionName);
    }

    public function hasTable(string $table): bool
    {
        try {
            return Schema::connection($this->connectionName)->hasTable($table);
        } catch (Throwable) {
            return false;
        }
    }

    public function hasColumn(string $table, string $column): bool
    {
        try {
            return $this->hasTable($table) && Schema::connection($this->connectionName)->hasColumn($table, $column);
        } catch (Throwable) {
            return false;
        }
    }

    /**
     * Comprehensive preflight diagnostics for both legacy source DB and target PostgreSQL DB.
     */
    public function checkPreflight(int $orgId, string $launchDate, int $inFlightDays = 30, bool $isSuperAdmin = false): array
    {
        $connConfig = config("database.connections.{$this->connectionName}", []);
        $driver = $connConfig['driver'] ?? 'mysql';
        $host = (string) ($connConfig['host'] ?? '');
        $database = (string) ($connConfig['database'] ?? '');
        $sslCa = env('LEGACY_DB_SSL_CA');

        $warnings = [];
        $errors = [];

        $pdoMysqlLoaded = $driver !== 'mysql' || extension_loaded('pdo_mysql');
        if (!$pdoMysqlLoaded) {
            $errors[] = 'PHP extension pdo_mysql is not installed on this server. Install php-mysql on the EC2 instance.';
        }

        $sslCaOk = true;
        if (!empty($sslCa) && !file_exists($sslCa)) {
            $sslCaOk = false;
            $errors[] = "Configured LEGACY_DB_SSL_CA file was not found: {$sslCa}";
        }

        if ($host !== '' && (str_contains(strtolower($host), 'bcfloor-prod') || str_contains(strtolower($host), 'prod-v8'))) {
            $warnings[] = 'Source host appears to be the live production RDS (bcfloor-prod). Strongly recommended to use a cloned MySQL RDS in ca-central-1 for dry-runs and preview.';
        }

        // Test Target DB
        $targetStart = microtime(true);
        $targetConnected = false;
        $targetError = null;
        $targetDriver = DB::connection()->getDriverName();
        $targetDatabase = DB::connection()->getDatabaseName();
        try {
            DB::select('SELECT 1');
            $targetConnected = true;
        } catch (Throwable $e) {
            $targetError = $e->getMessage();
            $errors[] = 'Target database connection failed: ' . $targetError;
        }
        $targetLatencyMs = round((microtime(true) - $targetStart) * 1000, 1);

        // Test Legacy DB
        $legacyStart = microtime(true);
        $legacyConnected = false;
        $legacyError = null;
        $counts = null;
        $detectedTables = [];
        $missingRequiredTables = [];

        $requiredTables = ['users', 'agents', 'vendors', 'services', 'orders', 'order_schedules'];

        if ($pdoMysqlLoaded && $sslCaOk && ($driver === 'sqlite' || ($database !== '' && $host !== ''))) {
            try {
                $this->connection()->select('SELECT 1');
                $legacyConnected = true;

                foreach (['users', 'agents', 'vendors', 'vendor_availbilty', 'vendor_schedules', 'services', 'service_options', 'service_vendor', 'orders', 'order_schedules', 'tour_brandings', 'tour_co_agent_project_acceptances', 'tour_projects', 'tour_invoices', 'tour_invoice_receipts', 'tour_matterport_hostings', 'tour_setting_links', 'matterport_renewals'] as $tbl) {
                    if ($this->hasTable($tbl)) {
                        $detectedTables[] = $tbl;
                    }
                }

                foreach ($requiredTables as $req) {
                    if (!in_array($req, $detectedTables, true)) {
                        $missingRequiredTables[] = $req;
                    }
                }

                if (!empty($missingRequiredTables)) {
                    $errors[] = 'Legacy database is missing required tables: ' . implode(', ', $missingRequiredTables);
                } else {
                    $counts = $this->gatherLegacyCounts($launchDate, $inFlightDays);
                }
            } catch (Throwable $e) {
                $legacyError = $e->getMessage();
                $errors[] = 'Legacy database connection failed: ' . $legacyError;
            }
        } elseif ($database === '' && $driver !== 'sqlite') {
            $errors[] = 'LEGACY_DB_DATABASE is not configured in bcf-api/.env yet.';
        }

        $legacyLatencyMs = round((microtime(true) - $legacyStart) * 1000, 1);

        // Target org & mapping readiness
        $organization = Organization::find($orgId);
        $totalMappings = LegacyServiceMapping::where('organization_id', $orgId)->count();
        $verifiedMappings = LegacyServiceMapping::where('organization_id', $orgId)->where('is_verified', true)->count();
        $unverifiedActiveMappings = LegacyServiceMapping::where('organization_id', $orgId)
            ->where('is_verified', false)
            ->where(function ($q) {
                $q->where('vendor_usage_count', '>', 0)
                  ->orWhere('schedule_usage_count', '>', 0);
            })
            ->count();

        // Current target DB migrated counts
        $targetCounts = $targetConnected ? [
            'agents' => DB::table('agents')->where('organization_id', $orgId)->count(),
            'migrated_agents' => DB::table('agents')->where('organization_id', $orgId)->where('is_legacy_migrated', true)->count(),
            'vendors' => DB::table('vendors')->where('organization_id', $orgId)->count(),
            'migrated_vendors' => DB::table('vendors')->where('organization_id', $orgId)->where('is_legacy_migrated', true)->count(),
            'orders' => DB::table('orders')->where('organization_id', $orgId)->count(),
            'properties' => DB::table('properties')->where('organization_id', $orgId)->count(),
            'vendor_breaks' => DB::table('vendor_breaks')
                ->whereIn('vendor_id', DB::table('vendors')->where('organization_id', $orgId)->pluck('id'))
                ->count(),
            'services_available' => DB::table('services')
                ->where(function ($q) use ($orgId) {
                    $q->where('organization_id', $orgId)->orWhereNull('organization_id');
                })
                ->count(),
        ] : null;

        $availableOrganizations = ($isSuperAdmin && $targetConnected)
            ? Organization::orderBy('name')->get(['id', 'uuid', 'name', 'slug'])->toArray()
            : ($organization ? [[
                'id' => $organization->id,
                'uuid' => $organization->uuid,
                'name' => $organization->name,
                'slug' => $organization->slug,
            ]] : []);

        return [
            'ready' => $legacyConnected && $targetConnected && empty($errors),
            'organization' => $organization ? [
                'id' => $organization->id,
                'uuid' => $organization->uuid,
                'name' => $organization->name,
                'slug' => $organization->slug,
            ] : null,
            'available_organizations' => $availableOrganizations,
            'source' => [
                'connection' => $this->connectionName,
                'driver' => $driver,
                'host' => $host,
                'port' => $connConfig['port'] ?? 3306,
                'database' => $database,
                'ssl_ca_configured' => !empty($sslCa),
                'ssl_ca_exists' => $sslCaOk,
                'pdo_mysql_loaded' => $pdoMysqlLoaded,
                'connected' => $legacyConnected,
                'latency_ms' => $legacyLatencyMs,
                'error' => $legacyError,
                'detected_tables' => $detectedTables,
                'missing_required_tables' => $missingRequiredTables,
            ],
            'target' => [
                'driver' => $targetDriver,
                'database' => $targetDatabase,
                'connected' => $targetConnected,
                'latency_ms' => $targetLatencyMs,
                'error' => $targetError,
                'counts' => $targetCounts,
            ],
            'legacy_counts' => $counts,
            'service_mapping_readiness' => [
                'total_discovered' => $totalMappings,
                'verified' => $verifiedMappings,
                'unverified_active' => $unverifiedActiveMappings,
                'ready' => $totalMappings > 0 && $unverifiedActiveMappings === 0,
            ],
            'branding_source' => [
                'legacy_api_base_url' => (string) env('LEGACY_API_BASE_URL', ''),
                'legacy_s3_configured' => !empty(config('filesystems.disks.legacy_s3.bucket')) && !empty(config('filesystems.disks.legacy_s3.key')),
                'target_media_disk' => (string) config('legacy_migration.media_disk', 's3'),
            ],
            'cutoff' => [
                'launch_date' => $launchDate,
                'in_flight_days' => $inFlightDays,
                'in_flight_since' => Carbon::parse($launchDate)->subDays($inFlightDays)->toDateString(),
            ],
            'warnings' => $warnings,
            'errors' => $errors,
        ];
    }

    protected function gatherLegacyCounts(string $launchDate, int $inFlightDays): array
    {
        $conn = $this->connection();
        $launchCarbon = Carbon::parse($launchDate)->startOfDay();
        $inFlightSince = $launchCarbon->copy()->subDays(max(0, $inFlightDays));

        // Agents
        $agentsTotal = $conn->table('agents')->whereNull('deleted_at')->count();
        $agentsActive = $conn->table('agents')->whereNull('deleted_at')->where('status', 'ACTIVE')->count();
        $agentUsers = $conn->table('users')
            ->where('profile_type', 'like', '%Agent')
            ->whereNull('deleted_at')
            ->get(['password', 'auth_type']);

        $agentsValidBcrypt = 0;
        $agentsOtpOrMissing = 0;
        foreach ($agentUsers as $u) {
            if (($u->auth_type ?? 'EMAIL') === 'PHONE' || !LegacyLedgerService::isValidBcryptHash($u->password ?? null)) {
                $agentsOtpOrMissing++;
            } else {
                $agentsValidBcrypt++;
            }
        }
        $agentsWithoutUser = max(0, $agentsTotal - $agentUsers->count());
        $agentsOtpOrMissing += $agentsWithoutUser;

        // Co-agent acceptances
        $coAgentLinks = $this->hasTable('tour_co_agent_project_acceptances')
            ? $conn->table('tour_co_agent_project_acceptances')->where('is_accept_request_all_project', 1)->count()
            : 0;

        // Vendors (excluding is_default = 1 placeholder)
        $hasIsDefault = $this->hasColumn('vendors', 'is_default');
        $vendorBase = $conn->table('vendors')->whereNull('deleted_at');
        if ($hasIsDefault) {
            $vendorBase->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
        }
        $vendorsTotal = (clone $vendorBase)->count();
        $vendorsActive = (clone $vendorBase)->where('status', 'ACTIVE')->count();

        $serviceVendorCount = $this->hasTable('service_vendor')
            ? $conn->table('service_vendor')->count()
            : 0;

        // Services
        $servicesTotal = $conn->table('services')->whereNull('deleted_at')->count();
        $optionsTotal = $this->hasTable('service_options')
            ? $conn->table('service_options')->whereNull('deleted_at')->count()
            : 0;

        // Rest breaks / future vendor time-off
        $restBreakServiceIds = $this->hasColumn('services', 'type')
            ? $conn->table('services')->where('type', 'REST_BREAK')->pluck('id')->all()
            : [];
        $futureBreakSchedules = 0;
        if (!empty($restBreakServiceIds)) {
            $futureBreakSchedules = $conn->table('order_schedules')
                ->whereNull('deleted_at')
                ->whereIn('service_id', $restBreakServiceIds)
                ->where('end', '>=', $launchCarbon->toDateTimeString())
                ->count();
        }
        $futureVendorSchedules = $this->hasTable('vendor_schedules')
            ? $conn->table('vendor_schedules')
                ->whereNull('deleted_at')
                ->where('date', '>=', $launchCarbon->toDateString())
                ->count()
            : 0;

        // Excluded pseudo service IDs
        $pseudoServiceIds = $this->hasColumn('services', 'type')
            ? $conn->table('services')
                ->whereIn('type', ['REST_BREAK', 'LUNCH_BREAK', 'DAY_BREAK', 'TRAVEL_TIME'])
                ->pluck('id')
                ->all()
            : [];

        $orderHasIsDefault = $this->hasColumn('orders', 'is_default');

        $futureOrdersQuery = $conn->table('order_schedules')
            ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
            ->whereNull('order_schedules.deleted_at')
            ->where('order_schedules.start', '>=', $launchCarbon->toDateTimeString());
        if ($orderHasIsDefault) {
            $futureOrdersQuery->where(fn ($q) => $q->where('orders.is_default', 0)->orWhereNull('orders.is_default'));
        }
        if (!empty($pseudoServiceIds)) {
            $futureOrdersQuery->whereNotIn('order_schedules.service_id', $pseudoServiceIds);
        }
        $futureJobsCount = (clone $futureOrdersQuery)->count();
        $futureOrdersCount = (clone $futureOrdersQuery)->distinct()->count('order_schedules.order_id');

        $inFlightOrdersCount = 0;
        if ($inFlightDays > 0) {
            $inFlightQuery = $conn->table('order_schedules')
                ->join('orders', 'orders.id', '=', 'order_schedules.order_id')
                ->whereNull('order_schedules.deleted_at')
                ->where('order_schedules.start', '>=', $inFlightSince->toDateTimeString())
                ->where('order_schedules.start', '<', $launchCarbon->toDateTimeString());
            if ($orderHasIsDefault) {
                $inFlightQuery->where(fn ($q) => $q->where('orders.is_default', 0)->orWhereNull('orders.is_default'));
            }
            if (!empty($pseudoServiceIds)) {
                $inFlightQuery->whereNotIn('order_schedules.service_id', $pseudoServiceIds);
            }
            $inFlightOrdersCount = $inFlightQuery->distinct()->count('order_schedules.order_id');
        }

        $matterportRenewalsActive = $this->hasTable('matterport_renewals')
            ? $conn->table('matterport_renewals')->count()
            : 0;
        $matterportHostings = $this->hasTable('tour_matterport_hostings')
            ? $conn->table('tour_matterport_hostings')->count()
            : 0;

        // Branding & avatars (Phase 4 opt-in)
        $agentsWithAvatar = 0;
        if ($this->hasColumn('agents', 'avatar_file') || $this->hasColumn('agents', 'avatar_path')) {
            $aq = $conn->table('agents')->whereNull('deleted_at');
            $hasAf = $this->hasColumn('agents', 'avatar_file');
            $hasAp = $this->hasColumn('agents', 'avatar_path');
            $aq->where(function ($sub) use ($hasAf, $hasAp) {
                if ($hasAf) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_file')->where('avatar_file', '!=', ''));
                }
                if ($hasAp) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_path')->where('avatar_path', '!=', ''));
                }
            });
            $agentsWithAvatar = $aq->count();
        }

        $agentsWithBranding = 0;
        if ($this->hasTable('tour_brandings')) {
            $hasC = $this->hasColumn('tour_brandings', 'contact_image_name');
            $hasL = $this->hasColumn('tour_brandings', 'company_logo_name');
            $hasU = $this->hasColumn('tour_brandings', 'custom_image_name');
            if ($hasC || $hasL || $hasU) {
                $bq = $conn->table('tour_brandings')->whereNull('deleted_at');
                $bq->where(function ($sub) use ($hasC, $hasL, $hasU) {
                    if ($hasC) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('contact_image_name')->where('contact_image_name', '!=', ''));
                    }
                    if ($hasL) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('company_logo_name')->where('company_logo_name', '!=', ''));
                    }
                    if ($hasU) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('custom_image_name')->where('custom_image_name', '!=', ''));
                    }
                });
                $agentsWithBranding = $bq->count();
            }
        }

        $vendorsWithAvatar = 0;
        if ($this->hasColumn('vendors', 'avatar_file') || $this->hasColumn('vendors', 'avatar_path')) {
            $vq = $conn->table('vendors')->whereNull('deleted_at');
            if ($hasIsDefault) {
                $vq->where(fn ($q) => $q->where('is_default', 0)->orWhereNull('is_default'));
            }
            $hasVf = $this->hasColumn('vendors', 'avatar_file');
            $hasVp = $this->hasColumn('vendors', 'avatar_path');
            $vq->where(function ($sub) use ($hasVf, $hasVp) {
                if ($hasVf) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_file')->where('avatar_file', '!=', ''));
                }
                if ($hasVp) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_path')->where('avatar_path', '!=', ''));
                }
            });
            $vendorsWithAvatar = $vq->count();
        }

        return [
            'agents_total' => $agentsTotal,
            'agents_active' => $agentsActive,
            'agents_valid_bcrypt' => $agentsValidBcrypt,
            'agents_password_setup_needed' => $agentsOtpOrMissing,
            'co_agent_links' => $coAgentLinks,
            'vendors_total' => $vendorsTotal,
            'vendors_active' => $vendorsActive,
            'service_vendor_links' => $serviceVendorCount,
            'services_total' => $servicesTotal,
            'options_total' => $optionsTotal,
            'future_vendor_breaks' => $futureBreakSchedules + $futureVendorSchedules,
            'future_jobs' => $futureJobsCount,
            'future_orders' => $futureOrdersCount,
            'in_flight_orders' => $inFlightOrdersCount,
            'matterport_renewals' => $matterportRenewalsActive,
            'matterport_hostings' => $matterportHostings,
            'agents_with_avatar' => $agentsWithAvatar,
            'agents_with_branding' => $agentsWithBranding,
            'vendors_with_avatar' => $vendorsWithAvatar,
        ];
    }
}
