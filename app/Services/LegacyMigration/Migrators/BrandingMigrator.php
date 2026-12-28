<?php

namespace App\Services\LegacyMigration\Migrators;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyLedgerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Throwable;

class BrandingMigrator
{
    protected LegacyConnectionService $legacy;
    protected LegacyLedgerService $ledger;

    public function __construct(LegacyConnectionService $legacy, LegacyLedgerService $ledger)
    {
        $this->legacy = $legacy;
        $this->ledger = $ledger;
    }

    public function isLegacyS3Configured(): bool
    {
        return !empty(config('filesystems.disks.legacy_s3.bucket'))
            && !empty(config('filesystems.disks.legacy_s3.key'));
    }

    public function getTargetMediaDisk(): string
    {
        return (string) config('legacy_migration.media_disk', 's3');
    }

    /**
     * Count legacy agents and vendors that have at least one avatar/logo/banner field populated.
     */
    public function countCandidates(int $orgId, string $scope = 'all'): array
    {
        $agentCount = 0;
        $vendorCount = 0;

        if ($scope !== 'vendors') {
            $agentIdsWithAvatar = $this->getAgentCandidateIds();
            $agentCount = count($agentIdsWithAvatar);
        }

        if ($scope !== 'agents') {
            $vendorIdsWithAvatar = $this->getVendorCandidateIds();
            $vendorCount = count($vendorIdsWithAvatar);
        }

        return [
            'agents' => $agentCount,
            'vendors' => $vendorCount,
            'total' => $agentCount + $vendorCount,
        ];
    }

    /**
     * Collect ordered legacy agent IDs having avatar_file, avatar_path, or tour_brandings image fields.
     */
    public function getAgentCandidateIds(): array
    {
        $conn = $this->legacy->connection();
        $ids = [];

        $hasAvatarFile = $this->legacy->hasColumn('agents', 'avatar_file');
        $hasAvatarPath = $this->legacy->hasColumn('agents', 'avatar_path');
        if ($hasAvatarFile || $hasAvatarPath) {
            $q = $conn->table('agents')->whereNull('deleted_at');
            $q->where(function ($sub) use ($hasAvatarFile, $hasAvatarPath) {
                if ($hasAvatarFile) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_file')->where('avatar_file', '!=', ''));
                }
                if ($hasAvatarPath) {
                    $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_path')->where('avatar_path', '!=', ''));
                }
            });
            $ids = array_merge($ids, $q->pluck('id')->map(fn ($id) => (int) $id)->all());
        }

        if ($this->legacy->hasTable('tour_brandings')) {
            $hasContact = $this->legacy->hasColumn('tour_brandings', 'contact_image_name');
            $hasLogo = $this->legacy->hasColumn('tour_brandings', 'company_logo_name');
            $hasCustom = $this->legacy->hasColumn('tour_brandings', 'custom_image_name');
            if ($hasContact || $hasLogo || $hasCustom) {
                $bq = $conn->table('tour_brandings')->whereNull('deleted_at');
                $bq->where(function ($sub) use ($hasContact, $hasLogo, $hasCustom) {
                    if ($hasContact) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('contact_image_name')->where('contact_image_name', '!=', ''));
                    }
                    if ($hasLogo) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('company_logo_name')->where('company_logo_name', '!=', ''));
                    }
                    if ($hasCustom) {
                        $sub->orWhere(fn ($w) => $w->whereNotNull('custom_image_name')->where('custom_image_name', '!=', ''));
                    }
                });
                $ids = array_merge($ids, $bq->pluck('agent_id')->map(fn ($id) => (int) $id)->all());
            }
        }

        $ids = array_values(array_unique(array_filter($ids)));
        sort($ids);
        return $ids;
    }

    /**
     * Collect ordered non-default legacy vendor IDs having avatar_file or avatar_path.
     */
    public function getVendorCandidateIds(): array
    {
        $conn = $this->legacy->connection();
        $hasAvatarFile = $this->legacy->hasColumn('vendors', 'avatar_file');
        $hasAvatarPath = $this->legacy->hasColumn('vendors', 'avatar_path');
        if (!$hasAvatarFile && !$hasAvatarPath) {
            return [];
        }

        $q = $conn->table('vendors')->whereNull('deleted_at');
        if ($this->legacy->hasColumn('vendors', 'is_default')) {
            $q->where(fn ($sub) => $sub->where('is_default', 0)->orWhereNull('is_default'));
        }
        $q->where(function ($sub) use ($hasAvatarFile, $hasAvatarPath) {
            if ($hasAvatarFile) {
                $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_file')->where('avatar_file', '!=', ''));
            }
            if ($hasAvatarPath) {
                $sub->orWhere(fn ($w) => $w->whereNotNull('avatar_path')->where('avatar_path', '!=', ''));
            }
        });

        $ids = $q->orderBy('id')->pluck('id')->map(fn ($id) => (int) $id)->all();
        return array_values(array_unique(array_filter($ids)));
    }

    /**
     * Resolve migrated target agent via 3-tier lookup:
     * 1) legacy_migration_maps (org + 'agent' + legacy_id)
     * 2) agents.legacy_id
     * 3) email fallback (for pre-existing manually created accounts)
     */
    public function resolveTargetAgent(int $orgId, object $legacyAgent, ?object $legacyUser = null): array
    {
        $map = $this->ledger->findMap($orgId, 'agent', (int) $legacyAgent->id);
        if ($map) {
            $row = DB::table('agents')
                ->where('id', (int) $map->new_id)
                ->where('organization_id', $orgId)
                ->first();
            if ($row) {
                return ['row' => $row, 'matched_by' => 'legacy_migration_maps'];
            }
        }

        $byLegacyId = DB::table('agents')
            ->where('organization_id', $orgId)
            ->where('legacy_id', (int) $legacyAgent->id)
            ->first();
        if ($byLegacyId) {
            return ['row' => $byLegacyId, 'matched_by' => 'agents.legacy_id'];
        }

        $email = strtolower(trim((string) ($legacyUser->email ?? $legacyAgent->email ?? '')));
        if ($email !== '') {
            $byEmail = DB::table('agents')
                ->where('organization_id', $orgId)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
            if ($byEmail) {
                return ['row' => $byEmail, 'matched_by' => 'email_fallback'];
            }
        }

        return ['row' => null, 'matched_by' => null];
    }

    /**
     * Resolve migrated target vendor via 3-tier lookup:
     * 1) legacy_migration_maps (org + 'vendor' + legacy_id)
     * 2) vendors.legacy_id
     * 3) email fallback
     */
    public function resolveTargetVendor(int $orgId, object $legacyVendor, ?object $legacyUser = null): array
    {
        $map = $this->ledger->findMap($orgId, 'vendor', (int) $legacyVendor->id);
        if ($map) {
            $row = DB::table('vendors')
                ->where('id', (int) $map->new_id)
                ->where('organization_id', $orgId)
                ->first();
            if ($row) {
                return ['row' => $row, 'matched_by' => 'legacy_migration_maps'];
            }
        }

        $byLegacyId = DB::table('vendors')
            ->where('organization_id', $orgId)
            ->where('legacy_id', (int) $legacyVendor->id)
            ->first();
        if ($byLegacyId) {
            return ['row' => $byLegacyId, 'matched_by' => 'vendors.legacy_id'];
        }

        $email = strtolower(trim((string) ($legacyUser->email ?? $legacyVendor->email ?? '')));
        if ($email !== '') {
            $byEmail = DB::table('vendors')
                ->where('organization_id', $orgId)
                ->whereRaw('LOWER(email) = ?', [$email])
                ->first();
            if ($byEmail) {
                return ['row' => $byEmail, 'matched_by' => 'email_fallback'];
            }
        }

        return ['row' => null, 'matched_by' => null];
    }

    /**
     * Pure read-only discovery of image assets for one legacy agent.
     */
    public function inspectAgentAssets(
        object $legacyAgent,
        ?object $branding,
        ?string $legacyApiBaseUrl = null
    ): array {
        $baseUrl = preg_replace('#/api/?$#i', '', rtrim((string) ($legacyApiBaseUrl ?: env('LEGACY_API_BASE_URL', '')), '/'));
        $assets = [];

        // avatar (legacy agent avatar, falling back to tour_brandings.contact_image_name)
        $avatarFile = trim((string) ($legacyAgent->avatar_file ?? ''));
        $avatarPath = trim((string) ($legacyAgent->avatar_path ?? ''));
        if ($avatarFile !== '' || $avatarPath !== '') {
            $httpUrl = null;
            if ($avatarPath !== '' && preg_match('#^https?://#i', $avatarPath)) {
                $httpUrl = $avatarPath;
            } elseif ($baseUrl !== '' && !empty($legacyAgent->uuid)) {
                $httpUrl = "{$baseUrl}/api/agent/{$legacyAgent->uuid}/avatar";
            }
            $sourceName = $avatarFile !== ''
                ? $avatarFile
                : (basename((string) (parse_url($avatarPath, PHP_URL_PATH) ?: '')) ?: 'avatar.jpg');

            $assets['avatar'] = [
                's3_key' => $avatarFile !== '' ? 'agent_avatars/' . ltrim($avatarFile, '/') : null,
                'http_url' => $httpUrl,
                'source_name' => $sourceName,
                'origin' => 'agents.avatar',
            ];
        } elseif ($branding && !empty($branding->contact_image_name)) {
            $name = trim((string) $branding->contact_image_name);
            $assets['avatar'] = [
                's3_key' => 'tour/branding_images/' . ltrim($name, '/'),
                'http_url' => $baseUrl !== '' ? "{$baseUrl}/api/tour/branding/" . rawurlencode($name) . '/branding-image' : null,
                'source_name' => $name,
                'origin' => 'tour_brandings.contact_image_name',
            ];
        }

        // company_logo
        if ($branding && !empty($branding->company_logo_name)) {
            $name = trim((string) $branding->company_logo_name);
            $assets['company_logo'] = [
                's3_key' => 'tour/branding_images/' . ltrim($name, '/'),
                'http_url' => $baseUrl !== '' ? "{$baseUrl}/api/tour/branding/" . rawurlencode($name) . '/branding-image' : null,
                'source_name' => $name,
                'origin' => 'tour_brandings.company_logo_name',
            ];
        }

        // company_banner
        if ($branding && !empty($branding->custom_image_name)) {
            $name = trim((string) $branding->custom_image_name);
            $assets['company_banner'] = [
                's3_key' => 'tour/branding_images/' . ltrim($name, '/'),
                'http_url' => $baseUrl !== '' ? "{$baseUrl}/api/tour/branding/" . rawurlencode($name) . '/branding-image' : null,
                'source_name' => $name,
                'origin' => 'tour_brandings.custom_image_name',
            ];
        }

        return $assets;
    }

    /**
     * Pure read-only discovery of image assets for one legacy vendor.
     */
    public function inspectVendorAssets(object $legacyVendor, ?string $legacyApiBaseUrl = null): array
    {
        $baseUrl = preg_replace('#/api/?$#i', '', rtrim((string) ($legacyApiBaseUrl ?: env('LEGACY_API_BASE_URL', '')), '/'));
        $assets = [];

        $avatarFile = trim((string) ($legacyVendor->avatar_file ?? ''));
        $avatarPath = trim((string) ($legacyVendor->avatar_path ?? ''));
        if ($avatarFile !== '' || $avatarPath !== '') {
            $httpUrl = null;
            if ($avatarPath !== '' && preg_match('#^https?://#i', $avatarPath)) {
                $httpUrl = $avatarPath;
            } elseif ($baseUrl !== '' && !empty($legacyVendor->uuid)) {
                $httpUrl = "{$baseUrl}/api/vendor/{$legacyVendor->uuid}/avatar";
            }
            $assets['avatar'] = [
                's3_key' => $avatarFile !== '' ? 'vendor_avatars/' . ltrim($avatarFile, '/') : null,
                'http_url' => $httpUrl,
                'source_name' => $avatarFile !== '' ? $avatarFile : 'avatar.jpg',
                'origin' => 'vendors.avatar',
            ];
        }

        return $assets;
    }

    /**
     * Stage 1: Process one chunk of legacy agent avatars/logos/banners.
     */
    public function processAgentsChunk(
        LegacyMigrationRun $run,
        int $offset,
        int $limit,
        string $legacyApiBaseUrl = '',
        bool $overwrite = false,
        ?array $onlyIds = null
    ): array {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $conn = $this->legacy->connection();
        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];

        $allIds = $onlyIds ?? $this->getAgentCandidateIds();
        $sliceIds = array_slice($allIds, $offset, $limit);
        if (empty($sliceIds)) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $agents = $conn->table('agents')->whereIn('id', $sliceIds)->whereNull('deleted_at')->orderBy('id')->get();
        $usersByAgentId = $conn->table('users')
            ->where('profile_type', 'like', '%Agent')
            ->whereIn('profile_id', $sliceIds)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('profile_id');
        $brandingsByAgentId = $this->legacy->hasTable('tour_brandings')
            ? $conn->table('tour_brandings')
                ->whereIn('agent_id', $sliceIds)
                ->whereNull('deleted_at')
                ->orderByDesc('id')
                ->get()
                ->unique('agent_id')
                ->keyBy('agent_id')
            : collect();

        foreach ($agents as $legacyAgent) {
            $stats['processed']++;
            $legacyUser = $usersByAgentId->get($legacyAgent->id);
            $branding = $brandingsByAgentId->get($legacyAgent->id);

            try {
                $assets = $this->inspectAgentAssets($legacyAgent, $branding, $legacyApiBaseUrl);
                if (empty($assets)) {
                    $stats['skipped']++;
                    continue;
                }

                $resolved = $this->resolveTargetAgent($orgId, $legacyAgent, $legacyUser);
                $target = $resolved['row'];
                if (!$target) {
                    $stats['skipped']++;
                    continue;
                }

                $toProcess = [];
                foreach ($assets as $field => $asset) {
                    if (!$overwrite && !empty($target->{$field})) {
                        continue;
                    }
                    $toProcess[$field] = $asset;
                }

                if (empty($toProcess)) {
                    $stats['skipped']++;
                    continue;
                }

                $payloadHash = LegacyLedgerService::hashPayload([$toProcess, $overwrite]);
                $existingMap = $this->ledger->findMap($orgId, 'agent_branding', (int) $legacyAgent->id);
                if (!$overwrite && $existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $stats['updated']++;
                    continue;
                }

                $updates = [];
                $uploadedPaths = [];
                $targetDisk = $this->getTargetMediaDisk();

                foreach ($toProcess as $field => $asset) {
                    $fetched = $this->fetchAssetBytes($asset);
                    if (!$fetched['ok']) {
                        $stats['warnings']++;
                        $this->ledger->log(
                            $run,
                            'warning',
                            "Agent #{$legacyAgent->id} ({$field}): {$fetched['error']}",
                            'agent_branding',
                            (int) $legacyAgent->id,
                            $legacyAgent->uuid ?? null,
                            (int) $target->id,
                            ['source' => $asset]
                        );
                        continue;
                    }

                    $upload = $this->uploadToTarget(
                        $run,
                        $targetDisk,
                        'agents',
                        (string) $target->uuid,
                        $fetched['bytes'],
                        $fetched['mime'],
                        (string) $asset['source_name'],
                        'agent_branding',
                        (int) $legacyAgent->id,
                        (int) $target->id
                    );

                    $updates[$field] = $upload['filename'];
                    $uploadedPaths[$field] = $upload['path'];
                }

                if (empty($updates)) {
                    $stats['skipped']++;
                    continue;
                }

                DB::transaction(function () use ($run, $orgId, $legacyAgent, $target, $updates, $payloadHash) {
                    $updates['updated_at'] = now();
                    $this->ledger->updateRow($run, 'agents', (int) $target->id, $updates, 'agent_branding', (int) $legacyAgent->id);
                    $this->ledger->recordMap(
                        $run,
                        $orgId,
                        'agent_branding',
                        (int) $legacyAgent->id,
                        $legacyAgent->uuid ?? null,
                        (int) $target->id,
                        (string) $target->uuid,
                        $payloadHash
                    );
                });

                $stats['updated']++;
                $this->ledger->log(
                    $run,
                    'info',
                    "Migrated branding for agent #{$legacyAgent->id} → #{$target->id} (" . implode(', ', array_keys($uploadedPaths)) . ").",
                    'agent_branding',
                    (int) $legacyAgent->id,
                    $legacyAgent->uuid ?? null,
                    (int) $target->id,
                    ['matched_by' => $resolved['matched_by'], 'paths' => $uploadedPaths]
                );
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log(
                    $run,
                    'error',
                    "Failed migrating branding for agent #{$legacyAgent->id}: " . $e->getMessage(),
                    'agent_branding',
                    (int) $legacyAgent->id,
                    $legacyAgent->uuid ?? null
                );
            }
        }

        return [
            'done' => ($offset + count($sliceIds)) >= count($allIds),
            'stats' => $stats,
            'next_offset' => $offset + count($sliceIds),
        ];
    }

    /**
     * Stage 2: Process one chunk of legacy vendor avatars.
     */
    public function processVendorsChunk(
        LegacyMigrationRun $run,
        int $offset,
        int $limit,
        string $legacyApiBaseUrl = '',
        bool $overwrite = false,
        ?array $onlyIds = null
    ): array {
        $orgId = (int) $run->organization_id;
        $isDryRun = $run->mode !== 'execute';
        $conn = $this->legacy->connection();
        $stats = ['processed' => 0, 'created' => 0, 'updated' => 0, 'skipped' => 0, 'warnings' => 0, 'errors' => 0];

        $allIds = $onlyIds ?? $this->getVendorCandidateIds();
        $sliceIds = array_slice($allIds, $offset, $limit);
        if (empty($sliceIds)) {
            return ['done' => true, 'stats' => $stats, 'next_offset' => $offset];
        }

        $vendors = $conn->table('vendors')->whereIn('id', $sliceIds)->whereNull('deleted_at')->orderBy('id')->get();
        $usersByVendorId = $conn->table('users')
            ->where('profile_type', 'like', '%Vendor')
            ->whereIn('profile_id', $sliceIds)
            ->whereNull('deleted_at')
            ->get()
            ->keyBy('profile_id');

        foreach ($vendors as $legacyVendor) {
            $stats['processed']++;
            $legacyUser = $usersByVendorId->get($legacyVendor->id);

            try {
                $assets = $this->inspectVendorAssets($legacyVendor, $legacyApiBaseUrl);
                if (empty($assets)) {
                    $stats['skipped']++;
                    continue;
                }

                $resolved = $this->resolveTargetVendor($orgId, $legacyVendor, $legacyUser);
                $target = $resolved['row'];
                if (!$target) {
                    $stats['skipped']++;
                    continue;
                }

                $toProcess = [];
                foreach ($assets as $field => $asset) {
                    if (!$overwrite && !empty($target->{$field})) {
                        continue;
                    }
                    $toProcess[$field] = $asset;
                }

                if (empty($toProcess)) {
                    $stats['skipped']++;
                    continue;
                }

                $payloadHash = LegacyLedgerService::hashPayload([$toProcess, $overwrite]);
                $existingMap = $this->ledger->findMap($orgId, 'vendor_branding', (int) $legacyVendor->id);
                if (!$overwrite && $existingMap && $existingMap->payload_hash === $payloadHash) {
                    $stats['skipped']++;
                    continue;
                }

                if ($isDryRun) {
                    $stats['updated']++;
                    continue;
                }

                $updates = [];
                $uploadedPaths = [];
                $targetDisk = $this->getTargetMediaDisk();

                foreach ($toProcess as $field => $asset) {
                    $fetched = $this->fetchAssetBytes($asset);
                    if (!$fetched['ok']) {
                        $stats['warnings']++;
                        $this->ledger->log(
                            $run,
                            'warning',
                            "Vendor #{$legacyVendor->id} ({$field}): {$fetched['error']}",
                            'vendor_branding',
                            (int) $legacyVendor->id,
                            $legacyVendor->uuid ?? null,
                            (int) $target->id,
                            ['source' => $asset]
                        );
                        continue;
                    }

                    $upload = $this->uploadToTarget(
                        $run,
                        $targetDisk,
                        'vendors',
                        (string) $target->uuid,
                        $fetched['bytes'],
                        $fetched['mime'],
                        (string) $asset['source_name'],
                        'vendor_branding',
                        (int) $legacyVendor->id,
                        (int) $target->id
                    );

                    $updates[$field] = $upload['filename'];
                    $uploadedPaths[$field] = $upload['path'];
                }

                if (empty($updates)) {
                    $stats['skipped']++;
                    continue;
                }

                DB::transaction(function () use ($run, $orgId, $legacyVendor, $target, $updates, $payloadHash) {
                    $updates['updated_at'] = now();
                    $this->ledger->updateRow($run, 'vendors', (int) $target->id, $updates, 'vendor_branding', (int) $legacyVendor->id);
                    $this->ledger->recordMap(
                        $run,
                        $orgId,
                        'vendor_branding',
                        (int) $legacyVendor->id,
                        $legacyVendor->uuid ?? null,
                        (int) $target->id,
                        (string) $target->uuid,
                        $payloadHash
                    );
                });

                $stats['updated']++;
                $this->ledger->log(
                    $run,
                    'info',
                    "Migrated avatar for vendor #{$legacyVendor->id} → #{$target->id}.",
                    'vendor_branding',
                    (int) $legacyVendor->id,
                    $legacyVendor->uuid ?? null,
                    (int) $target->id,
                    ['matched_by' => $resolved['matched_by'], 'paths' => $uploadedPaths]
                );
            } catch (Throwable $e) {
                $stats['errors']++;
                $this->ledger->log(
                    $run,
                    'error',
                    "Failed migrating avatar for vendor #{$legacyVendor->id}: " . $e->getMessage(),
                    'vendor_branding',
                    (int) $legacyVendor->id,
                    $legacyVendor->uuid ?? null
                );
            }
        }

        return [
            'done' => ($offset + count($sliceIds)) >= count($allIds),
            'stats' => $stats,
            'next_offset' => $offset + count($sliceIds),
        ];
    }

    protected function fetchAssetBytes(array $asset): array
    {
        // 1. Prefer direct legacy S3 read if configured
        if ($this->isLegacyS3Configured() && !empty($asset['s3_key'])) {
            $s3Key = (string) $asset['s3_key'];
            try {
                if (Storage::disk('legacy_s3')->exists($s3Key)) {
                    $bytes = Storage::disk('legacy_s3')->get($s3Key);
                    if (is_string($bytes) && $bytes !== '') {
                        $mime = null;
                        try {
                            $mime = Storage::disk('legacy_s3')->mimeType($s3Key) ?: null;
                        } catch (Throwable) {
                            $mime = null;
                        }
                        if ($this->looksLikeHtml($bytes)) {
                            return ['ok' => false, 'error' => "Legacy S3 object '{$s3Key}' appears to be HTML, skipped."];
                        }
                        return ['ok' => true, 'bytes' => $bytes, 'mime' => $mime];
                    }
                }
            } catch (Throwable $e) {
                // Fall through to HTTP URL if available
            }
        }

        // 2. HTTP fetch from legacy API base URL
        if (!empty($asset['http_url'])) {
            $url = (string) $asset['http_url'];
            try {
                $resp = Http::timeout(15)
                    ->withHeaders(['Accept' => 'image/*,*/*'])
                    ->get($url);

                if (!$resp->successful()) {
                    return ['ok' => false, 'error' => "HTTP {$resp->status()} fetching {$url}"];
                }

                $bytes = $resp->body();
                if ($bytes === '') {
                    return ['ok' => false, 'error' => "Empty response body from {$url}"];
                }

                $contentType = strtolower(trim(explode(';', (string) $resp->header('Content-Type'))[0]));
                if (str_contains($contentType, 'text/html') || $this->looksLikeHtml($bytes)) {
                    return ['ok' => false, 'error' => "Rejected HTML error response from {$url}"];
                }

                return ['ok' => true, 'bytes' => $bytes, 'mime' => $contentType !== '' ? $contentType : null];
            } catch (Throwable $e) {
                return ['ok' => false, 'error' => "HTTP error fetching {$url}: {$e->getMessage()}"];
            }
        }

        return ['ok' => false, 'error' => 'Neither legacy_s3 bucket nor legacy API base URL is configured for this asset.'];
    }

    protected function uploadToTarget(
        LegacyMigrationRun $run,
        string $disk,
        string $folder,
        string $targetUuid,
        string $bytes,
        ?string $mime,
        string $sourceName,
        string $entityType,
        int $legacyId,
        int $targetId
    ): array {
        $ext = $this->resolveExtension($mime, $sourceName);
        $resolvedMime = $this->resolveMimeType($mime, $ext);
        $filename = Str::uuid() . '.' . $ext;
        $path = "{$folder}/{$targetUuid}/{$filename}";

        Storage::disk($disk)->put($path, $bytes, [
            'visibility' => 'public',
            'ContentType' => $resolvedMime,
        ]);

        $this->ledger->recordStorageUpload($run, $disk, $path, $entityType, $legacyId, $targetId, $targetUuid);

        return ['filename' => $filename, 'path' => $path];
    }

    protected function looksLikeHtml(string $bytes): bool
    {
        $head = ltrim(substr($bytes, 0, 128));
        return stripos($head, '<!doctype') === 0 || stripos($head, '<html') === 0;
    }

    protected function resolveExtension(?string $mime, string $sourceName): string
    {
        $map = [
            'image/jpeg' => 'jpg',
            'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/svg+xml' => 'svg',
        ];
        if ($mime && isset($map[strtolower($mime)])) {
            return $map[strtolower($mime)];
        }
        $ext = strtolower(pathinfo($sourceName, PATHINFO_EXTENSION));
        if (in_array($ext, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'svg'], true)) {
            return $ext === 'jpeg' ? 'jpg' : $ext;
        }
        return 'jpg';
    }

    protected function resolveMimeType(?string $mime, string $ext): string
    {
        if ($mime && str_starts_with(strtolower($mime), 'image/')) {
            return strtolower($mime);
        }
        return match ($ext) {
            'png' => 'image/png',
            'webp' => 'image/webp',
            'gif' => 'image/gif',
            'svg' => 'image/svg+xml',
            default => 'image/jpeg',
        };
    }
}
