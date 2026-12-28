<?php

namespace App\Services\LegacyMigration\Migrators;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;
use Throwable;

class AgentMigrator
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
        return $this->legacy->connection()
            ->table('agents')
            ->whereNull('deleted_at')
            ->count();
    }

    public function countCoAgentLinks(?array $onlyAgentIds = null): int
    {
        if (!$this->legacy->hasTable('tour_co_agent_project_acceptances')) {
            return 0;
        }
        $conn = $this->legacy->connection();
        $q = $conn->table('tour_co_agent_project_acceptances')
            ->where('is_accept_request_all_project', 1);

        if ($onlyAgentIds !== null) {
            if (empty($onlyAgentIds)) {
                return 0;
            }
            $userIds = $conn->table('users')
                ->where('profile_type', 'like', '%Agent')
                ->whereIn('profile_id', $onlyAgentIds)
                ->pluck('id')
                ->all();
            if (empty($userIds)) {
                return 0;
            }
            $q->where(function ($sub) use ($userIds) {
                $sub->whereIn('agent_id', $userIds)->orWhereIn('co_agent_id', $userIds);
            });
        }

        return $q->count();
    }

    /**
     * Pure transformation function shared by both Preview UI and real execution.
     */
    public function transformAgent(
        object $legacyAgent,
        ?object $legacyUser,
        ?object $branding,
        int $orgId,
        int $agentRoleId
    ): array {
        $warnings = [];
        $validations = [];

        $email = strtolower(trim((string) ($legacyUser->email ?? $legacyAgent->email ?? '')));
        if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
            $validations[] = ['status' => 'error', 'label' => 'Missing or invalid email'];
        } else {
            $validations[] = ['status' => 'ok', 'label' => 'Valid email'];
        }

        $authType = strtoupper((string) ($legacyUser->auth_type ?? 'EMAIL'));
        $rawHash = $legacyUser->password ?? null;
        $hasValidBcrypt = $authType !== 'PHONE' && LegacyLedgerService::isValidBcryptHash($rawHash);
        $requiresPasswordSetup = !$hasValidBcrypt;

        if ($hasValidBcrypt) {
            $validations[] = ['status' => 'ok', 'label' => 'Bcrypt password preserved (Day-1 login ready)'];
        } else {
            $reason = $authType === 'PHONE' ? 'Mobile OTP-only account' : 'Missing/non-bcrypt password';
            $warnings[] = "{$reason} — flagged for 1-click setup link.";
            $validations[] = ['status' => 'warning', 'label' => "{$reason} (1-click setup link)"];
        }

        $uuid = !empty($legacyAgent->uuid) && Str::isUuid((string) $legacyAgent->uuid)
            ? (string) $legacyAgent->uuid
            : (string) Str::uuid();

        $ccEmail = trim((string) ($legacyAgent->cc_email ?? ''));
        $secondaryEmail = trim((string) ($legacyAgent->secondary_email ?? ''));
        $emailCc = $ccEmail !== '' ? $ccEmail : ($secondaryEmail !== '' ? $secondaryEmail : null);

        $primaryPhone = trim((string) ($legacyAgent->mobile_number ?? ''));
        if ($primaryPhone === '') {
            $primaryPhone = trim((string) ($legacyAgent->phone_number ?? ''));
        }
        $secondaryPhone = trim((string) ($legacyAgent->phone_number ?? ''));
        if ($secondaryPhone === $primaryPhone) {
            $secondaryPhone = '';
        }

        $companyName = trim((string) ($branding->company_name ?? $legacyAgent->company_name ?? ''));
        $website = trim((string) ($branding->website ?? $legacyAgent->website ?? ''));

        $addressParts = array_filter([
            trim((string) ($legacyAgent->apartment_number ?? '')),
            trim((string) ($legacyAgent->address_line_1 ?? '')),
            trim((string) ($legacyAgent->address_line_2 ?? '')),
            trim((string) ($legacyAgent->state ?? '')),
            trim((string) ($legacyAgent->postal_code ?? '')),
        ], fn ($p) => $p !== '');

        $certifications = null;
        if (!empty($legacyAgent->designations_and_certifications)) {
            $rawCert = trim((string) $legacyAgent->designations_and_certifications);
            $decoded = json_decode($rawCert, true);
            $certifications = is_array($decoded) ? $decoded : [$rawCert];
        }

        $agentActive = strtoupper((string) ($legacyAgent->status ?? 'ACTIVE')) === 'ACTIVE';
        $userActive = !$legacyUser || strtoupper((string) ($legacyUser->status ?? 'ACTIVE')) === 'ACTIVE';
        $isActive = (bool) ($agentActive && $userActive);

        $attributes = [
            'uuid' => $uuid,
            'organization_id' => $orgId,
            'role_id' => $agentRoleId,
            'first_name' => trim((string) ($legacyAgent->first_name ?? '')) ?: 'Agent',
            'last_name' => trim((string) ($legacyAgent->last_name ?? '')),
            'email' => $email,
            'email_cc' => $emailCc,
            'primary_phone' => $primaryPhone !== '' ? $primaryPhone : null,
            'secondary_phone' => $secondaryPhone !== '' ? $secondaryPhone : null,
            'company_name' => $companyName !== '' ? $companyName : null,
            'website' => $website !== '' ? $website : null,
            'license_number' => !empty($legacyAgent->license_number) ? trim((string) $legacyAgent->license_number) : null,
            'certifications' => $certifications,
            'headquarter_address' => !empty($addressParts) ? implode(', ', $addressParts) : null,
            'notes' => !empty($legacyAgent->agent_note) ? trim((string) $legacyAgent->agent_note) : null,
            'requires_payment' => false,
            'status' => $isActive,
            'payment_status' => 'GOOD',
            'sync_google_calendar' => false,
            'notification_email' => true,
            'is_legacy_migrated' => true,
            'requires_password_setup' => $requiresPasswordSetup,
            'legacy_id' => (int) $legacyAgent->id,
        ];

        $validations[] = ['status' => 'ok', 'label' => 'UUID preserved: ' . substr($uuid, 0, 8) . '…'];
        $validations[] = ['status' => 'ok', 'label' => $isActive ? 'Status: Active' : 'Status: Inactive'];

        return [
            'attributes' => $attributes,
            'raw_password_hash' => $hasValidBcrypt ? (string) $rawHash : null,
            'has_valid_bcrypt' => $hasValidBcrypt,
            'warnings' => $warnings,
            'validations' => $validations,
        ];
    }

    /**
     * Process one chunk of legacy agents.
     */
    public function processChunk(LegacyMigrationRun $run, int $offset, int $limit, ?array $onlyIds = null): array
    {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $agentRoleId = $this->resolveAgentRoleId();
        $conn = $this->legacy->connection();

        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];
        $sliceIds = null;

        if ($onlyIds !== null) {
            $sliceIds = array_slice($onlyIds, $offset, $limit);
            if (empty($sliceIds)) {
                return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
            }
            $rows = $conn->table('agents')
                ->whereNull('deleted_at')
                ->whereIn('id', $sliceIds)
                ->orderBy('id')
                ->get();
        } else {
            $rows = $conn->table('agents')
                ->whereNull('deleted_at')
                ->orderBy('id')
                ->offset($offset)
                ->limit($limit)
                ->get();
        }

        if ($rows->isEmpty()) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $agentIds = $rows->pluck('id')->all();
        $usersByAgentId = $conn->table('users')
            ->where('profile_type', 'like', '%Agent')
            ->whereIn('profile_id', $agentIds)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('profile_id');

        $brandingsByAgentId = $this->legacy->hasTable('tour_brandings')
            ? $conn->table('tour_brandings')
                ->whereIn('agent_id', $agentIds)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->get()
                ->unique('agent_id')
                ->keyBy('agent_id')
            : collect();

        foreach ($rows as $legacyAgent) {
            $stats['processed']++;
            $legacyUser = $usersByAgentId->get($legacyAgent->id);
            $branding = $brandingsByAgentId->get($legacyAgent->id);

            try {
                $transformed = $this->transformAgent($legacyAgent, $legacyUser, $branding, $orgId, $agentRoleId);
                $attrs = $transformed['attributes'];
                $warnings = $transformed['warnings'];

                if ($attrs['email'] === '' || !filter_var($attrs['email'], FILTER_VALIDATE_EMAIL)) {
                    $stats['skipped']++;
                    $stats['warnings']++;
                    $this->ledger->log($run, 'warning', "Skipped agent #{$legacyAgent->id}: missing or invalid email.", 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null);
                    continue;
                }

                $payloadHash = LegacyLedgerService::hashPayload([$legacyAgent, $legacyUser?->email, $legacyUser?->status, $branding?->company_name]);
                $existingMap = $this->ledger->findMap($orgId, 'agent', (int) $legacyAgent->id);

                if ($existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $existingByEmail = DB::table('agents')->whereRaw('LOWER(email) = ?', [$attrs['email']])->first();
                    if (!$existingMap && $existingByEmail && !$existingByEmail->is_legacy_migrated) {
                        $stats['skipped']++;
                        $this->ledger->log($run, 'info', "[DRY RUN] Agent #{$legacyAgent->id} ({$attrs['email']}): matches manually-created agent #{$existingByEmail->id}; will link without overwriting profile.", 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null, (int) $existingByEmail->id);
                    } elseif ($existingMap || $existingByEmail) {
                        $stats['updated']++;
                    } else {
                        $stats['created']++;
                    }
                    $stats['warnings'] += count($warnings);
                    foreach ($warnings as $w) {
                        $this->ledger->log($run, 'warning', "[DRY RUN] Agent #{$legacyAgent->id} ({$attrs['email']}): {$w}", 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null);
                    }
                    continue;
                }

                DB::transaction(function () use ($run, $orgId, $legacyAgent, $transformed, $attrs, $warnings, $payloadHash, $existingMap, &$stats) {
                    $now = now();
                    $target = null;
                    if ($existingMap) {
                        $target = DB::table('agents')->where('id', $existingMap->new_id)->first();
                    }
                    if (!$target) {
                        $target = DB::table('agents')->whereRaw('LOWER(email) = ?', [$attrs['email']])->first();
                    }

                    if ($target && !$existingMap && !$target->is_legacy_migrated) {
                        // Preserve manually-created agent profiles untouched; link by legacy_id + map only
                        if ($target->legacy_id === null) {
                            $this->ledger->updateRow($run, 'agents', (int) $target->id, ['legacy_id' => (int) $legacyAgent->id], 'agent', (int) $legacyAgent->id);
                        }
                        $this->ledger->recordMap($run, $orgId, 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null, (int) $target->id, (string) $target->uuid, $payloadHash);
                        $this->ledger->log(
                            $run,
                            'info',
                            "Linked legacy agent #{$legacyAgent->id} to existing manually-created agent #{$target->id} ({$attrs['email']}) without overwriting profile.",
                            'agent',
                            (int) $legacyAgent->id,
                            $legacyAgent->uuid ?? null,
                            (int) $target->id
                        );
                        $stats['skipped']++;
                        return;
                    }

                    if ($target) {
                        $updateData = [
                            'first_name' => $attrs['first_name'],
                            'last_name' => $attrs['last_name'],
                            'email_cc' => $attrs['email_cc'],
                            'primary_phone' => $attrs['primary_phone'],
                            'secondary_phone' => $attrs['secondary_phone'],
                            'company_name' => $attrs['company_name'],
                            'website' => $attrs['website'],
                            'license_number' => $attrs['license_number'],
                            'certifications' => $attrs['certifications'],
                            'headquarter_address' => $attrs['headquarter_address'],
                            'notes' => $attrs['notes'],
                            'status' => $attrs['status'],
                            'is_legacy_migrated' => true,
                            'legacy_id' => (int) $legacyAgent->id,
                            'updated_at' => $now,
                        ];
                        if (!$target->is_legacy_migrated && $transformed['has_valid_bcrypt']) {
                            $updateData['password'] = $transformed['raw_password_hash'];
                            $updateData['requires_password_setup'] = false;
                        }
                        $this->ledger->updateRow($run, 'agents', (int) $target->id, $updateData, 'agent', (int) $legacyAgent->id);
                        $this->ledger->recordMap($run, $orgId, 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null, (int) $target->id, (string) $target->uuid, $payloadHash);
                        $stats['updated']++;
                        $newId = (int) $target->id;
                    } else {
                        // Avoid UUID collision with an unrelated existing agent
                        $uuidTaken = DB::table('agents')->where('uuid', $attrs['uuid'])->exists();
                        if ($uuidTaken) {
                            $attrs['uuid'] = (string) Str::uuid();
                            $warnings[] = 'Legacy UUID collided with an existing agent; generated fresh UUID.';
                        }
                        $attrs['password'] = $transformed['has_valid_bcrypt']
                            ? $transformed['raw_password_hash']
                            : Hash::make(Str::random(40));
                        $attrs['created_at'] = $legacyAgent->created_at ?? $now;
                        $attrs['updated_at'] = $now;

                        $newId = $this->ledger->insertRow($run, 'agents', $attrs, 'agent', (int) $legacyAgent->id);
                        $this->ledger->recordMap($run, $orgId, 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null, $newId, $attrs['uuid'], $payloadHash);
                        $stats['created']++;
                    }

                    $stats['warnings'] += count($warnings);
                    foreach ($warnings as $w) {
                        $this->ledger->log($run, 'warning', "Agent #{$legacyAgent->id} ({$attrs['email']}): {$w}", 'agent', (int) $legacyAgent->id, $legacyAgent->uuid ?? null, $newId);
                    }
                });
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log(
                    $run,
                    'error',
                    "Failed migrating agent #{$legacyAgent->id}: " . $e->getMessage(),
                    'agent',
                    (int) $legacyAgent->id,
                    $legacyAgent->uuid ?? null,
                    null,
                    ['email' => $legacyUser->email ?? $legacyAgent->email ?? null]
                );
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
     * Pass 2: Bidirectionally link accepted co-agent partnerships.
     */
    public function processCoAgentLinks(LegacyMigrationRun $run, int $offset, int $limit, ?array $onlyAgentIds = null): array
    {
        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];
        if (!$this->legacy->hasTable('tour_co_agent_project_acceptances')) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $conn = $this->legacy->connection();

        $q = $conn->table('tour_co_agent_project_acceptances')
            ->where('is_accept_request_all_project', 1)
            ->orderBy('id');

        if ($onlyAgentIds !== null) {
            if (empty($onlyAgentIds)) {
                return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
            }
            $userIds = $conn->table('users')
                ->where('profile_type', 'like', '%Agent')
                ->whereIn('profile_id', $onlyAgentIds)
                ->pluck('id')
                ->all();
            if (empty($userIds)) {
                return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
            }
            $q->where(function ($sub) use ($userIds) {
                $sub->whereIn('agent_id', $userIds)->orWhereIn('co_agent_id', $userIds);
            });
        }

        $rows = $q->offset($offset)->limit($limit)->get();

        if ($rows->isEmpty()) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        // Legacy table stores users.id for agent_id/co_agent_id
        $legacyUsers = $conn->table('users')
            ->where('profile_type', 'like', '%Agent')
            ->pluck('profile_id', 'id')
            ->all();

        foreach ($rows as $row) {
            $stats['processed']++;
            try {
                $legacyAgentIdA = (int) ($legacyUsers[$row->agent_id] ?? $row->agent_id);
                $legacyAgentIdB = (int) ($legacyUsers[$row->co_agent_id] ?? $row->co_agent_id);

                $mapA = $this->ledger->findMap($orgId, 'agent', $legacyAgentIdA);
                $mapB = $this->ledger->findMap($orgId, 'agent', $legacyAgentIdB);
                if (!$mapA || !$mapB || $mapA->new_id === $mapB->new_id) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $stats['updated']++;
                    continue;
                }

                DB::transaction(function () use ($run, $mapA, $mapB, &$stats) {
                    $agentA = DB::table('agents')->where('id', $mapA->new_id)->first();
                    $agentB = DB::table('agents')->where('id', $mapB->new_id)->first();
                    if (!$agentA || !$agentB) {
                        $stats['skipped']++;
                        return;
                    }

                    $listA = is_string($agentA->linked_agent_uuids) ? (json_decode($agentA->linked_agent_uuids, true) ?? []) : [];
                    $listB = is_string($agentB->linked_agent_uuids) ? (json_decode($agentB->linked_agent_uuids, true) ?? []) : [];
                    $changed = false;

                    if (!in_array($agentB->uuid, $listA, true)) {
                        $listA[] = $agentB->uuid;
                        $this->ledger->updateRow($run, 'agents', (int) $agentA->id, [
                            'linked_agent_uuids' => array_values(array_unique($listA)),
                            'updated_at' => now(),
                        ], 'co_agent_link', (int) $mapA->legacy_id);
                        $changed = true;
                    }
                    if (!in_array($agentA->uuid, $listB, true)) {
                        $listB[] = $agentA->uuid;
                        $this->ledger->updateRow($run, 'agents', (int) $agentB->id, [
                            'linked_agent_uuids' => array_values(array_unique($listB)),
                            'updated_at' => now(),
                        ], 'co_agent_link', (int) $mapB->legacy_id);
                        $changed = true;
                    }

                    if ($changed) {
                        $stats['updated']++;
                    } else {
                        $stats['skipped']++;
                    }
                });
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log($run, 'error', "Failed linking co-agent acceptance #{$row->id}: " . $e->getMessage(), 'co_agent_link', (int) $row->id);
            }
        }

        return [
            'done' => $rows->count() < $limit,
            'stats' => $stats,
            'next_offset' => $offset + $rows->count(),
        ];
    }

    protected function resolveAgentRoleId(): int
    {
        $role = DB::table('roles')->whereRaw('LOWER(name) = ?', ['agent'])->first();
        if ($role) {
            return (int) $role->id;
        }
        return (int) DB::table('roles')->insertGetId([
            'name' => 'agent',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
    }
}
