<?php

namespace App\Services\LegacyMigration;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Services\LegacyMigration\Migrators\AgentMigrator;
use App\Services\LegacyMigration\Migrators\BrandingMigrator;
use App\Services\LegacyMigration\Migrators\OrderMigrator;
use App\Services\LegacyMigration\Migrators\VendorMigrator;
use RuntimeException;
use Throwable;

class LegacyMigrationRunnerService
{
    public function __construct(
        protected LegacyConnectionService $legacy,
        protected LegacyServiceMapperService $mapper,
        protected LegacyLedgerService $ledger,
        protected AgentMigrator $agentMigrator,
        protected VendorMigrator $vendorMigrator,
        protected OrderMigrator $orderMigrator,
        protected BrandingMigrator $brandingMigrator,
        protected LegacySelectionFilter $selectionFilter
    ) {}

    /**
     * Initialize a new migration run after checking phase prerequisites.
     */
    public function startRun(int $orgId, string $phase, string $mode, array $config, ?int $userId = null): LegacyMigrationRun
    {
        if (!in_array($phase, ['agents', 'vendors', 'orders', 'branding'], true)) {
            throw new RuntimeException("Invalid migration phase: {$phase}");
        }
        if (!in_array($mode, ['dry_run', 'execute'], true)) {
            throw new RuntimeException("Invalid migration mode: {$mode}");
        }

        $launchDate = (string) ($config['launch_date'] ?? now()->toDateString());
        $inFlightDays = max(0, (int) ($config['in_flight_days'] ?? 30));
        $includeMatterport = (bool) ($config['include_active_matterport'] ?? true);
        $batchSize = max(10, min(200, (int) ($config['batch_size'] ?? 50)));
        $brandingScope = in_array(($config['branding_scope'] ?? 'all'), ['all', 'agents', 'vendors'], true)
            ? (string) ($config['branding_scope'] ?? 'all')
            : 'all';
        $legacyApiBaseUrl = preg_replace('#/api/?$#i', '', rtrim((string) ($config['legacy_api_base_url'] ?? env('LEGACY_API_BASE_URL', '')), '/'));
        $overwriteExisting = (bool) ($config['overwrite_existing'] ?? false);
        $maxRecords = isset($config['max_records']) && (int) $config['max_records'] > 0
            ? min(5000, (int) $config['max_records'])
            : null;
        $rawSelection = trim((string) ($config['selection_filter'] ?? ''));
        $autoMigrateDeps = $phase === 'orders' && (bool) ($config['auto_migrate_dependencies'] ?? false);

        if ($phase === 'branding') {
            $batchSize = min($batchSize, 25);
            if ($mode === 'execute' && $legacyApiBaseUrl === '' && !$this->brandingMigrator->isLegacyS3Configured()) {
                throw new RuntimeException(
                    'Phase 4 (Branding & Avatars) requires either Legacy API Base URL (e.g. https://api.bcfloorplans.com) or LEGACY_AWS_BUCKET in .env so files can be fetched.'
                );
            }
        }

        // Resolve optional pilot limit / explicit ID or email selection
        $selectionContext = [];
        if ($phase === 'orders') {
            $selectionContext['in_scope_order_ids'] = $this->orderMigrator->getInScopeOrderIds($launchDate, $inFlightDays, $includeMatterport);
        } elseif ($phase === 'branding') {
            $selectionContext['branding_scope'] = $brandingScope;
            $selectionContext['agent_candidate_ids'] = $this->brandingMigrator->getAgentCandidateIds();
            $selectionContext['vendor_candidate_ids'] = $this->brandingMigrator->getVendorCandidateIds();
        }
        $selected = $this->selectionFilter->resolveIdsForPhase(
            $orgId,
            $phase,
            $maxRecords,
            $rawSelection !== '' ? $rawSelection : null,
            $selectionContext
        );

        $orderDependencies = null;
        $autoAgentIds = [];
        $autoVendorIds = [];

        // Pre-flight check: require verified service mappings for Vendors and Orders (skip blocking during dry_run so full diagnostics print!)
        if ($phase === 'vendors') {
            $reqIds = $this->vendorMigrator->getReferencedLegacyServiceIds($selected['vendors'] ?? null);
            $issues = $this->mapper->getUnverifiedMappings($orgId, $reqIds);
            if (!empty($issues) && $mode === 'execute') {
                throw new RuntimeException(
                    'Cannot start Vendors migration — unverified legacy service mapping(s): ' .
                    implode(', ', array_map(fn ($i) => ($i['name'] ?? "#{$i['legacy_service_id']}") . " ({$i['reason']})", array_slice($issues, 0, 5)))
                );
            }
        } elseif ($phase === 'orders') {
            $targetOrderIds = $selected !== null
                ? ($selected['orders'] ?? [])
                : ($selectionContext['in_scope_order_ids'] ?? []);
            $orderDependencies = $this->orderMigrator->analyzeOrderDependencies($orgId, $targetOrderIds);

            if ($mode === 'execute') {
                $reqIds = $this->orderMigrator->getReferencedLegacyServiceIds($launchDate, $inFlightDays, $includeMatterport, $targetOrderIds);
                if ($autoMigrateDeps) {
                    $autoAgentIds = array_values(array_map('intval', array_column($orderDependencies['missing_agents'] ?? [], 'legacy_id')));
                    $autoVendorIds = array_values(array_map('intval', array_column($orderDependencies['missing_vendors'] ?? [], 'legacy_id')));
                    if (!empty($autoVendorIds)) {
                        $vendorReqIds = $this->vendorMigrator->getReferencedLegacyServiceIds($autoVendorIds);
                        $reqIds = array_values(array_unique(array_merge($reqIds, $vendorReqIds)));
                    }
                }
                $issues = $this->mapper->getUnverifiedMappings($orgId, $reqIds);
                if (!empty($issues)) {
                    throw new RuntimeException(
                        'Cannot start Orders migration — unverified legacy service mapping(s): ' .
                        implode(', ', array_map(fn ($i) => ($i['name'] ?? "#{$i['legacy_service_id']}") . " ({$i['reason']})", array_slice($issues, 0, 5)))
                    );
                }
            }
        }

        $totalRecords = $selected !== null
            ? match ($phase) {
                'agents' => count($selected['agents'] ?? []) + $this->agentMigrator->countCoAgentLinks($selected['agents'] ?? []),
                'vendors' => count($selected['vendors'] ?? []) + $this->vendorMigrator->countFutureBreaks($launchDate, $selected['vendors'] ?? []),
                'orders' => count($autoAgentIds) + count($autoVendorIds) + count($selected['orders'] ?? []),
                'branding' => count($selected['agents'] ?? []) + count($selected['vendors'] ?? []),
            }
            : match ($phase) {
                'agents' => $this->agentMigrator->countTotal() + $this->agentMigrator->countCoAgentLinks(),
                'vendors' => $this->vendorMigrator->countTotal() + $this->vendorMigrator->countFutureBreaks($launchDate),
                'orders' => count($autoAgentIds) + count($autoVendorIds) + count($selectionContext['in_scope_order_ids'] ?? $this->orderMigrator->getInScopeOrderIds($launchDate, $inFlightDays, $includeMatterport)),
                'branding' => $this->brandingMigrator->countCandidates($orgId, $brandingScope)['total'],
            };

        if ($phase === 'branding') {
            $initialStage = $brandingScope === 'vendors' ? 'branding_vendors' : 'branding_agents';
        } elseif ($phase === 'orders' && $mode === 'execute' && $autoMigrateDeps) {
            $initialStage = !empty($autoAgentIds)
                ? 'auto_agents'
                : (!empty($autoVendorIds) ? 'auto_vendors' : 'records');
        } else {
            $initialStage = 'records';
        }

        $summaryJson = $orderDependencies !== null ? ['dependencies' => $orderDependencies] : null;

        $run = LegacyMigrationRun::create([
            'organization_id' => $orgId,
            'initiated_by_user_id' => $userId,
            'phase' => $phase,
            'mode' => $mode,
            'status' => 'running',
            'config_json' => [
                'launch_date' => $launchDate,
                'in_flight_days' => $inFlightDays,
                'include_active_matterport' => $includeMatterport,
                'batch_size' => $batchSize,
                'branding_scope' => $brandingScope,
                'legacy_api_base_url' => $legacyApiBaseUrl,
                'overwrite_existing' => $overwriteExisting,
                'max_records' => $maxRecords,
                'selection_filter' => $rawSelection,
                'has_selection' => $selected !== null,
                'selected_ids' => $selected,
                'auto_migrate_dependencies' => $autoMigrateDeps,
                'auto_agent_ids' => $autoAgentIds,
                'auto_vendor_ids' => $autoVendorIds,
            ],
            'summary_json' => $summaryJson,
            'cursor_offset' => 0,
            'current_stage' => $initialStage,
            'total_records' => $totalRecords,
            'processed_records' => 0,
            'started_at' => now(),
        ]);

        $scopeNote = $selected !== null
            ? " [SELECTIVE/PILOT: matched {$totalRecords} item(s)" . ($maxRecords ? ", limit={$maxRecords}" : '') . ($rawSelection !== '' ? ", filter='{$rawSelection}'" : '') . ']'
            : '';
        $depNote = '';
        if ($phase === 'orders' && $orderDependencies !== null && $mode === 'execute' && $autoMigrateDeps && (!empty($autoAgentIds) || !empty($autoVendorIds))) {
            $depNote = ' [AUTO-MIGRATE DEPS: ' . count($autoAgentIds) . ' agent(s), ' . count($autoVendorIds) . ' vendor(s) queued before orders]';
        }

        $this->ledger->log(
            $run,
            'info',
            "Started {$mode} run for phase '{$phase}' (total estimated items: {$totalRecords}, batch_size: {$batchSize}).{$scopeNote}{$depNote}",
            $phase
        );

        return $run;
    }

    /**
     * Process the next chunk of records for a running migration.
     * Safe to call repeatedly from UI polling loop OR inside RunLegacyMigrationJob / CLI.
     */
    public function processNextChunk(LegacyMigrationRun $run): LegacyMigrationRun
    {
        $run->refresh();

        if (in_array($run->status, ['completed', 'cancelled', 'rolled_back', 'failed'], true)) {
            return $run;
        }

        if ($run->status === 'paused') {
            $run->update(['status' => 'running']);
        }

        $cfg = $run->config_json ?? [];
        $batchSize = max(10, min(200, (int) ($cfg['batch_size'] ?? 50)));
        $launchDate = (string) ($cfg['launch_date'] ?? now()->toDateString());
        $inFlightDays = max(0, (int) ($cfg['in_flight_days'] ?? 30));
        $includeMatterport = (bool) ($cfg['include_active_matterport'] ?? true);
        $brandingScope = (string) ($cfg['branding_scope'] ?? 'all');
        $legacyApiBaseUrl = (string) ($cfg['legacy_api_base_url'] ?? env('LEGACY_API_BASE_URL', ''));
        $overwriteExisting = (bool) ($cfg['overwrite_existing'] ?? false);
        $hasSelection = (bool) ($cfg['has_selection'] ?? false);
        $selectedIds = $hasSelection ? ($cfg['selected_ids'] ?? []) : null;
        $autoAgentIds = array_values(array_map('intval', $cfg['auto_agent_ids'] ?? []));
        $autoVendorIds = array_values(array_map('intval', $cfg['auto_vendor_ids'] ?? []));

        try {
            $result = match ($run->phase) {
                'agents' => $run->current_stage === 'co_agents'
                    ? $this->agentMigrator->processCoAgentLinks($run, $run->cursor_offset, $batchSize, $hasSelection ? ($selectedIds['agents'] ?? []) : null)
                    : $this->agentMigrator->processChunk($run, $run->cursor_offset, $batchSize, $hasSelection ? ($selectedIds['agents'] ?? []) : null),
                'vendors' => $run->current_stage === 'vendor_breaks'
                    ? $this->vendorMigrator->processFutureBreaks($run, $launchDate, $hasSelection ? ($selectedIds['vendors'] ?? []) : null)
                    : $this->vendorMigrator->processChunk($run, $run->cursor_offset, $batchSize, $hasSelection ? ($selectedIds['vendors'] ?? []) : null),
                'orders' => match ($run->current_stage) {
                    'auto_agents' => $this->agentMigrator->processChunk($run, $run->cursor_offset, $batchSize, $autoAgentIds),
                    'auto_vendors' => $this->vendorMigrator->processChunk($run, $run->cursor_offset, $batchSize, $autoVendorIds),
                    default => $this->orderMigrator->processChunk($run, $run->cursor_offset, $batchSize, $launchDate, $inFlightDays, $includeMatterport, $hasSelection ? ($selectedIds['orders'] ?? []) : null),
                },
                'branding' => $run->current_stage === 'branding_vendors'
                    ? $this->brandingMigrator->processVendorsChunk($run, $run->cursor_offset, $batchSize, $legacyApiBaseUrl, $overwriteExisting, $hasSelection ? ($selectedIds['vendors'] ?? []) : null)
                    : $this->brandingMigrator->processAgentsChunk($run, $run->cursor_offset, $batchSize, $legacyApiBaseUrl, $overwriteExisting, $hasSelection ? ($selectedIds['agents'] ?? []) : null),
            };

            $s = $result['stats'];
            $run->processed_records += $s['processed'];
            $run->created_count += $s['created'];
            $run->updated_count += $s['updated'];
            $run->skipped_count += $s['skipped'];
            $run->warning_count += $s['warnings'];
            $run->error_count += $s['errors'];

            if ($result['done']) {
                // Transition to stage 2 if applicable
                if ($run->phase === 'agents' && $run->current_stage === 'records') {
                    $run->current_stage = 'co_agents';
                    $run->cursor_offset = 0;
                    $this->ledger->log($run, 'info', 'Agent records complete. Starting Pass 2: bidirectional co-agent partnerships.', 'co_agent_link');
                } elseif ($run->phase === 'vendors' && $run->current_stage === 'records') {
                    $run->current_stage = 'vendor_breaks';
                    $run->cursor_offset = 0;
                    $this->ledger->log($run, 'info', 'Vendor records complete. Starting Pass 2: future REST_BREAK / time-off schedules.', 'vendor_break');
                } elseif ($run->phase === 'orders' && $run->current_stage === 'auto_agents') {
                    $run->current_stage = !empty($autoVendorIds) ? 'auto_vendors' : 'records';
                    $run->cursor_offset = 0;
                    $this->ledger->log(
                        $run,
                        'info',
                        !empty($autoVendorIds)
                            ? 'Auto-migrated missing agents complete. Starting auto-migration of missing vendors.'
                            : 'Auto-migrated missing agents complete. Starting orders migration.',
                        $run->current_stage === 'auto_vendors' ? 'vendor' : 'order'
                    );
                } elseif ($run->phase === 'orders' && $run->current_stage === 'auto_vendors') {
                    $run->current_stage = 'records';
                    $run->cursor_offset = 0;
                    $this->ledger->log($run, 'info', 'Auto-migrated missing vendors complete. Starting orders migration.', 'order');
                } elseif ($run->phase === 'branding' && $run->current_stage === 'branding_agents' && $brandingScope === 'all') {
                    $run->current_stage = 'branding_vendors';
                    $run->cursor_offset = 0;
                    $this->ledger->log($run, 'info', 'Agent branding/avatars complete. Starting Stage 2: vendor avatars.', 'vendor_branding');
                } else {
                    $run->current_stage = 'done';
                    $run->status = 'completed';
                    $run->finished_at = now();
                    if ($run->processed_records > $run->total_records) {
                        $run->total_records = $run->processed_records;
                    }
                    $this->ledger->log(
                        $run,
                        $run->error_count > 0 ? 'warning' : 'info',
                        "Migration run completed: {$run->created_count} created, {$run->updated_count} updated, {$run->skipped_count} skipped, {$run->warning_count} warnings, {$run->error_count} errors.",
                        $run->phase
                    );
                }
            } else {
                $run->cursor_offset = $result['next_offset'];
            }

            $run->save();
        } catch (Throwable $e) {
            $run->status = 'failed';
            $run->finished_at = now();
            $run->error_count += 1;
            $run->save();

            $this->ledger->log($run, 'error', 'Fatal chunk error: ' . $e->getMessage(), $run->phase, null, null, null, [
                'exception' => get_class($e),
            ]);
        }

        return $run->fresh();
    }

    /**
     * Run all remaining chunks synchronously (used by CLI commands and queued job).
     */
    public function runToCompletion(LegacyMigrationRun $run): LegacyMigrationRun
    {
        $maxIterations = 10000;
        $i = 0;
        while ($i < $maxIterations) {
            $run = $this->processNextChunk($run);
            if (in_array($run->status, ['completed', 'failed', 'cancelled', 'rolled_back'], true)) {
                break;
            }
            $i++;
        }
        return $run;
    }
}
