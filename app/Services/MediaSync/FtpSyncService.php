<?php

namespace App\Services\MediaSync;

use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Collection;
use App\Models\TourFile;
use App\Models\Tour;
use Illuminate\Support\Facades\Log;
use App\Services\ImageResizeService;
use App\Services\SettingsService;
use Throwable;
use Intervention\Image\Laravel\Facades\Image;

class FtpSyncService
{
    protected string $diskName = 'mls_ftp';
    protected int $mlsMaxWidth;
    protected int $mlsQuality;

    public function __construct(
        protected ImageResizeService $imageResizeService
    ) {
        $this->mlsMaxWidth = (int) env('MLS_SYNC_MAX_WIDTH', 2048);
        $this->mlsQuality = (int) env('MLS_SYNC_QUALITY', 90);
    }

    /**
     * Test FTP/SFTP connection.
     */
    public function testConnection(): bool
    {
        Log::info('[FTP] Testing connection');

        try {
            $disk = Storage::disk($this->diskName);

            $files = $disk->files('.');
            Log::info('[FTP] Connection OK', [
                'file_count' => count($files),
            ]);

            return true;
        } catch (Throwable $e) {
            Log::critical('[FTP] Connection FAILED', [
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Validate MLS number against configured FVREB/board format regex.
     */
    public function isValidMlsFormat(string $mlsNumber): bool
    {
        $regex = (string) config('filesystems.disks.mls_ftp.mls_regex', '/^[RC]\d{7}$/');
        return preg_match($regex, strtoupper(trim($mlsNumber))) === 1;
    }

    /**
     * Determine whether a TourFile is an eligible non-panoramic, non-floorplan photo for MLS sync.
     */
    public function isEligiblePhoto(TourFile $file): bool
    {
        if ($file->type !== 'photo' || (bool) $file->is_hidden) {
            return false;
        }

        $haystack = strtolower(implode(' ', array_filter([
            $file->subtype,
            $file->name,
            $file->file_path,
            $file->service?->name,
            $file->service?->category?->name,
        ])));

        foreach (['360', 'panorama', 'pano', 'floor_plan', 'floorplan', 'floor plan'] as $excluded) {
            if (str_contains($haystack, $excluded)) {
                return false;
            }
        }

        if (str_ends_with(strtolower((string) $file->file_path), '.pdf')) {
            return false;
        }

        return true;
    }

    /**
     * Sync a single file to FTP/SFTP with Paragon naming convention.
     */
    public function syncFile(TourFile $file, string $mlsNumber, int $index, ?string $orgUuid = null): bool
    {
        return $this->syncFileDetailed($file, $mlsNumber, $index, $orgUuid)['ok'];
    }

    /**
     * Sync a single photo to FTP/SFTP with full Paragon spec enforcement and metadata return.
     *
     * @return array{ok: bool, remote_path: ?string, bytes: ?int, width: ?int, height: ?int, reason: ?string}
     */
    public function syncFileDetailed(TourFile $file, string $mlsNumber, int $index, ?string $orgUuid = null): array
    {
        $cleanMls = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $mlsNumber));
        Log::info('[FTP] Sync started', [
            'tour_file_id' => $file->id,
            'mls_number' => $cleanMls,
            'index' => $index,
            'db_path' => $file->file_path,
        ]);

        if (!$this->isEligiblePhoto($file)) {
            $reason = 'File is not an eligible MLS photo (excluded type, panorama, or floor plan).';
            Log::warning('[FTP] Ineligible file skipped', ['tour_file_id' => $file->id, 'reason' => $reason]);
            return ['ok' => false, 'remote_path' => null, 'bytes' => null, 'width' => null, 'height' => null, 'reason' => $reason];
        }

        if ($cleanMls === '' || !$this->isValidMlsFormat($cleanMls)) {
            $reason = "Invalid MLS number format: {$mlsNumber}";
            Log::error('[FTP] Invalid MLS number format', ['tour_file_id' => $file->id, 'mls_number' => $mlsNumber]);
            return ['ok' => false, 'remote_path' => null, 'bytes' => null, 'width' => null, 'height' => null, 'reason' => $reason];
        }

        if (!Storage::disk('s3')->exists($file->file_path)) {
            $reason = 'Source S3 file not found.';
            Log::error('[FTP] S3 file NOT FOUND', ['path' => $file->file_path]);
            return ['ok' => false, 'remote_path' => null, 'bytes' => null, 'width' => null, 'height' => null, 'reason' => $reason];
        }

        try {
            $ftp = Storage::disk($this->diskName);
        } catch (Throwable $e) {
            Log::critical('[FTP] FTP disk resolution FAILED', ['error' => $e->getMessage()]);
            return ['ok' => false, 'remote_path' => null, 'bytes' => null, 'width' => null, 'height' => null, 'reason' => $e->getMessage()];
        }

        // Photos are always encoded as JPEG, so always use .jpg extension
        $remotePath = "{$cleanMls}-{$index}.jpg";

        $uploadStream = null;
        $tempOriginal = null;
        $tempResized = null;

        $minW = (int) config('filesystems.disks.mls_ftp.min_width', 640);
        $minH = (int) config('filesystems.disks.mls_ftp.min_height', 480);
        $maxW = (int) config('filesystems.disks.mls_ftp.max_width', 3072);
        $maxH = (int) config('filesystems.disks.mls_ftp.max_height', 2304);
        $maxBytes = (int) config('filesystems.disks.mls_ftp.max_file_bytes', 15 * 1024 * 1024);

        try {
            $tempOriginal = tempnam(sys_get_temp_dir(), 's3_orig_');
            $s3Stream = Storage::disk('s3')->readStream($file->file_path);
            if ($s3Stream === null) {
                throw new \RuntimeException('Unable to open S3 read stream.');
            }
            file_put_contents($tempOriginal, $s3Stream);
            if (is_resource($s3Stream)) {
                fclose($s3Stream);
            }

            $img = Image::read($tempOriginal);
            $origWidth = $img->width();
            $origHeight = $img->height();

            if ($origWidth < $minW || $origHeight < $minH) {
                $reason = "Image resolution {$origWidth}x{$origHeight} is below Paragon minimum {$minW}x{$minH}.";
                Log::warning('[FTP] Image rejected below min resolution', [
                    'tour_file_id' => $file->id,
                    'width' => $origWidth,
                    'height' => $origHeight,
                ]);
                return ['ok' => false, 'remote_path' => $remotePath, 'bytes' => null, 'width' => $origWidth, 'height' => $origHeight, 'reason' => $reason];
            }

            // Resolve org's MLS photo settings with safe fallback, clamped to FVREB Paragon limits
            $mlsConfig = ['width' => 2048, 'height' => 1536, 'crop_mode' => 'center_crop'];
            try {
                $effectiveOrgUuid = $orgUuid ?? $file->tour?->orders?->organization?->uuid;
                $mediaSettings = app(SettingsService::class)->get($effectiveOrgUuid, 'media_settings');
                if (isset($mediaSettings['photos']['mls']) && is_array($mediaSettings['photos']['mls'])) {
                    $mlsConfig = array_merge($mlsConfig, $mediaSettings['photos']['mls']);
                }
            } catch (Throwable $e) {
                Log::debug('[FTP] Falling back to default MLS photo settings', ['error' => $e->getMessage()]);
            }

            $targetW = max($minW, min($maxW, (int) ($mlsConfig['width'] ?: 2048)));
            $targetH = max($minH, min($maxH, (int) ($mlsConfig['height'] ?: 1536)));
            $cropMode = (string) ($mlsConfig['crop_mode'] ?? 'center_crop');

            $this->imageResizeService->resizeToTarget($img, $targetW, $targetH, $cropMode);

            // Post-resize FVREB compliance guard
            if ($img->width() > $maxW || $img->height() > $maxH) {
                $img->scaleDown(width: $maxW, height: $maxH);
            }

            $finalWidth = $img->width();
            $finalHeight = $img->height();

            if ($finalWidth < $minW || $finalHeight < $minH) {
                $reason = "Resized image {$finalWidth}x{$finalHeight} is below Paragon minimum {$minW}x{$minH}.";
                Log::warning('[FTP] Resized image rejected below min resolution', [
                    'tour_file_id' => $file->id,
                    'width' => $finalWidth,
                    'height' => $finalHeight,
                ]);
                return ['ok' => false, 'remote_path' => $remotePath, 'bytes' => null, 'width' => $finalWidth, 'height' => $finalHeight, 'reason' => $reason];
            }

            $tempResized = tempnam(sys_get_temp_dir(), 'mls_upload_');
            $qualities = array_values(array_unique([$this->mlsQuality, 85, 80, 75, 70, 65]));
            $encodedBytes = 0;

            foreach ($qualities as $quality) {
                $img->toJpeg((int) $quality)->save($tempResized);
                clearstatcache(true, $tempResized);
                $encodedBytes = (int) filesize($tempResized);
                if ($encodedBytes <= $maxBytes) {
                    break;
                }
            }

            if ($encodedBytes <= 0 || $encodedBytes > $maxBytes) {
                $reason = 'Encoded JPEG exceeds Paragon 15MB file size limit.';
                Log::warning('[FTP] Image rejected over max file size', [
                    'tour_file_id' => $file->id,
                    'bytes' => $encodedBytes,
                    'max_bytes' => $maxBytes,
                ]);
                return ['ok' => false, 'remote_path' => $remotePath, 'bytes' => $encodedBytes, 'width' => $finalWidth, 'height' => $finalHeight, 'reason' => $reason];
            }

            $uploadStream = fopen($tempResized, 'rb');
            if ($uploadStream === false) {
                throw new \RuntimeException('Unable to open encoded JPEG for upload.');
            }

            $ftp->put($remotePath, $uploadStream);

            Log::info('[FTP] Upload SUCCESS', [
                'remote_path' => $remotePath,
                'bytes' => $encodedBytes,
                'width' => $finalWidth,
                'height' => $finalHeight,
            ]);

            return [
                'ok' => true,
                'remote_path' => $remotePath,
                'bytes' => $encodedBytes,
                'width' => $finalWidth,
                'height' => $finalHeight,
                'reason' => null,
            ];
        } catch (Throwable $e) {
            Log::error('[FTP] Upload FAILED', [
                'remote_path' => $remotePath,
                'error' => $e->getMessage(),
            ]);
            return [
                'ok' => false,
                'remote_path' => $remotePath,
                'bytes' => null,
                'width' => null,
                'height' => null,
                'reason' => $e->getMessage(),
            ];
        } finally {
            if (is_resource($uploadStream)) {
                fclose($uploadStream);
            }
            if ($tempOriginal && file_exists($tempOriginal)) {
                @unlink($tempOriginal);
            }
            if ($tempResized && file_exists($tempResized)) {
                @unlink($tempResized);
            }
        }
    }

    /**
     * Check whether an MLS number is permitted by the configured allowlist (if set).
     */
    public function isMlsNumberAllowed(string $mlsNumber): bool
    {
        $allowed = config('filesystems.disks.mls_ftp.allowed_numbers', []);
        if (empty($allowed)) {
            return true;
        }

        return in_array(strtoupper(trim($mlsNumber)), $allowed, true);
    }

    /**
     * Sync Virtual Tour links as a .txt file.
     */
    public function syncVirtualTour(Tour $tour, string $mlsNumber): bool
    {
        return $this->syncVirtualTourDetailed($tour, $mlsNumber)['ok'];
    }

    /**
     * Sync Virtual Tour links as a .txt file with detailed outcome.
     *
     * @return array{ok: bool, skipped: bool, urls: string[], remote_path: ?string, error: ?string}
     */
    public function syncVirtualTourDetailed(Tour $tour, string $mlsNumber): array
    {
        Log::info('[FTP] Syncing Virtual Tour .txt', ['tour_id' => $tour->id, 'mls' => $mlsNumber]);

        try {
            $links = $tour->links()
                ->where('type', 'unbranded')
                ->where('is_admin_approved', true)
                ->where(function ($q) {
                    $q->whereNull('is_hidden')->orWhere('is_hidden', false);
                })
                ->where(function ($q) {
                    $q->whereNull('expiry_date')->orWhere('expiry_date', '>', now());
                })
                ->orderBy('sort_order', 'asc')
                ->get();

            $validUrls = $links
                ->pluck('link')
                ->map(fn ($url) => trim((string) $url))
                ->filter(fn ($url) => $url !== '' && filter_var($url, FILTER_VALIDATE_URL) !== false && preg_match('#^https?://#i', $url) === 1)
                ->values()
                ->all();

            if (empty($validUrls)) {
                Log::info('[FTP] No eligible unbranded virtual tour links found; skipping .txt upload', ['tour_id' => $tour->id]);
                return ['ok' => true, 'skipped' => true, 'urls' => [], 'remote_path' => null, 'error' => null];
            }

            $content = implode("\n", $validUrls);
            $remotePath = "{$mlsNumber}.txt";
            $ftp = Storage::disk($this->diskName);
            $ftp->put($remotePath, $content);

            Log::info('[FTP] Virtual Tour .txt Upload SUCCESS', ['remote_path' => $remotePath]);
            return ['ok' => true, 'skipped' => false, 'urls' => $validUrls, 'remote_path' => $remotePath, 'error' => null];
        } catch (Throwable $e) {
            Log::error('[FTP] Virtual Tour .txt Upload FAILED', ['error' => $e->getMessage()]);
            return ['ok' => false, 'skipped' => false, 'urls' => [], 'remote_path' => null, 'error' => $e->getMessage()];
        }
    }

    /**
     * Resolve MLS Number for a Tour.
     */
    public function getMlsNumber(Tour $tour): ?string
    {
        $mls = $tour->orders?->property?->mls_number ?: $tour->orders?->property?->mls_property;
        
        if (!$mls) {
            Log::warning('[FTP] MLS Number missing for tour', ['tour_id' => $tour->id]);
            return null;
        }

        // Clean name (Paragon/FTP standard: No spaces or special chars)
        $clean = preg_replace('/[^A-Za-z0-9]/', '', $mls);
        return !empty($clean) ? strtoupper($clean) : null;
    }

    /**
     * Sync multiple files with Paragon naming.
     */
    public function syncFiles(Collection $files, string $mlsNumber, ?string $orgUuid = null): array
    {
        Log::info('[FTP] Batch sync started', [
            'mls_number' => $mlsNumber,
            'count' => $files->count(),
            'org_uuid' => $orgUuid,
        ]);

        $results = [
            'success' => [],
            'failed' => [],
            'uploaded' => [],
            'errors' => [],
        ];

        $index = 1;
        foreach ($files as $file) {
            $outcome = $this->syncFileDetailed($file, $mlsNumber, $index, $orgUuid);
            if ($outcome['ok']) {
                $results['success'][] = $file->id;
                $results['uploaded'][] = [
                    'tour_file_id' => $file->id,
                    'remote_path' => $outcome['remote_path'],
                    'bytes' => $outcome['bytes'],
                    'width' => $outcome['width'],
                    'height' => $outcome['height'],
                ];
                $index++;
            } else {
                $results['failed'][] = $file->id;
                $results['errors'][] = [
                    'tour_file_id' => $file->id,
                    'reason' => $outcome['reason'] ?? 'Upload failed.',
                ];
            }
        }

        Log::info('[FTP] Batch sync completed', $results);

        return $results;
    }
}
