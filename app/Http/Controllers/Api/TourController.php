<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;

use App\Models\Tour;
use App\Models\TourFile;
use App\Models\TourLink;
use App\Models\TourSnapshot;
use App\Models\Order;
use App\Models\Property;
use App\Models\MlsSyncLog;
use App\Models\OrderService;
use App\Models\Service;
use App\Models\Agent;
use App\Models\Vendor;
use App\Models\SubAccount;
use App\Models\OrderSlot;

use App\Models\GlobalTourSetting;
use App\Models\TourDailyStat;
use App\Models\TourVisitor;
use App\Models\TourDailyReferrer;
use App\Models\TourDailyMediaStat;

use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Services\ImageResizeService;
use App\Models\MatterportRenewal;
use App\Models\Invoice;
use App\Models\Notification;
use App\Models\Organization;
use App\Models\PrintRequest;
use App\Services\StripeResolverService;
use App\Services\EmailDispatchService;
use App\Services\SettingsService;
use Carbon\Carbon;
use Aws\S3\S3Client;
use App\Services\MediaSync\FtpSyncService;

class TourController extends Controller

{
    public function listMlsFiles(Request $request): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json(['success' => false, 'message' => 'Forbidden. Admin access required.'], 403);
            }

            $path = $request->query('path', '/');
            $disk = Storage::disk('mls_ftp');
            
            $files = $disk->files($path);
            $directories = $disk->directories($path);
            
            $data = [
                'current_path' => $path,
                'directories' => $directories,
                'files' => collect($files)->map(function($file) use ($disk) {
                    return [
                        'name' => $file,
                        'size' => $disk->size($file),
                        'last_modified' => date('Y-m-d H:i:s', $disk->lastModified($file))
                    ];
                })
            ];

            return response()->json(['success' => true, 'data' => $data]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function checkMlsFile(Request $request, string $fileId): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json(['success' => false, 'message' => 'Forbidden. Admin access required.'], 403);
            }

            $file = TourFile::findOrFail($fileId);
            $remoteName = basename($file->file_path);
            $disk = Storage::disk('mls_ftp');
            
            $exists = $disk->exists($remoteName);
            
            return response()->json([
                'success' => true,
                'file_id' => $fileId,
                'expected_remote_name' => $remoteName,
                'exists_on_mls' => $exists,
                'full_s3_path' => $file->file_path,
                'mls_metadata' => $exists ? [
                    'size' => $disk->size($remoteName),
                    'last_modified' => date('Y-m-d H:i:s', $disk->lastModified($remoteName))
                ] : null
            ]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function syncTourToMls(Request $request, string $tourId): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user) {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 401);
            }

            if ($user instanceof Vendor) {
                return response()->json(['success' => false, 'message' => 'Forbidden'], 403);
            }

            $validator = Validator::make($request->all(), [
                'file_ids' => 'sometimes|array',
                'file_ids.*' => 'integer',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid request parameters.',
                    'errors' => $validator->errors(),
                ], 422);
            }

            $query = Tour::with(['orders.property', 'orders.organization'])->visibleToUser($user);
            
            if (is_numeric($tourId)) {
                $tour = $query->find($tourId);
            } else {
                $tour = $query->where('uuid', $tourId)->first();
            }

            if (!$tour) {
                return response()->json(['success' => false, 'message' => "Tour not found for identifier: {$tourId}"], 404);
            }

            $ftpSync = app(FtpSyncService::class);
            
            $mlsNumber = $ftpSync->getMlsNumber($tour);
            if (!$mlsNumber) {
                return response()->json(['success' => false, 'message' => 'MLS Number missing for this property.'], 400);
            }

            if (!$ftpSync->isValidMlsFormat($mlsNumber)) {
                return response()->json([
                    'success' => false,
                    'message' => "Invalid FVREB MLS number format ({$mlsNumber}). Expected R or C followed by 7 digits.",
                ], 422);
            }

            if (!$ftpSync->isMlsNumberAllowed($mlsNumber)) {
                return response()->json([
                    'success' => false,
                    'message' => "MLS number {$mlsNumber} is not in the allowed MLS numbers list.",
                ], 403);
            }

            $property = $tour->orders?->property;
            if (!($user instanceof \App\Models\User) && $property) {
                $conflictingProperty = Property::where('id', '!=', $property->id)
                    ->where('agent_id', '!=', $property->agent_id)
                    ->where(function ($q) use ($mlsNumber) {
                        $q->whereRaw('UPPER(mls_number) = ?', [$mlsNumber])
                          ->orWhereRaw('UPPER(mls_property) = ?', [$mlsNumber]);
                    })
                    ->first();

                if ($conflictingProperty) {
                    return response()->json([
                        'success' => false,
                        'message' => "MLS number {$mlsNumber} is already associated with another agent's listing.",
                    ], 409);
                }
            }

            $selectedFileIds = $request->input('file_ids', []);
            $files = $tour->files()
                ->with(['service.category'])
                ->where('type', 'photo')
                ->where(function ($q) {
                    $q->whereNull('is_hidden')->orWhere('is_hidden', false);
                });
            
            if (!empty($selectedFileIds)) {
                $files->whereIn('id', $selectedFileIds);
            }
            
            $filesToSync = $files->get()
                ->filter(fn ($f) => $ftpSync->isEligiblePhoto($f))
                ->values();

            if (!($user instanceof \App\Models\User)) {
                $filesToSync = $filesToSync->filter(fn ($f) => $f->is_paid)->values();
            }

            if (!empty($selectedFileIds)) {
                $orderMap = array_flip(array_map('intval', $selectedFileIds));
                $filesToSync = $filesToSync
                    ->sortBy(fn ($f) => $orderMap[$f->id] ?? PHP_INT_MAX)
                    ->values();
            }

            if ($filesToSync->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No eligible photos found for MLS sync.',
                ], 422);
            }

            // 1. Sync Photos
            $syncResults = $ftpSync->syncFiles($filesToSync, $mlsNumber, $tour->orders?->organization?->uuid);

            // 2. Sync Virtual Tour .txt
            $vtResult = $ftpSync->syncVirtualTourDetailed($tour, $mlsNumber);
            $vtSuccess = $vtResult['ok'];

            $successCount = count($syncResults['success']);
            $failedCount = count($syncResults['failed']);
            if ($successCount === 0 && $failedCount > 0) {
                $logStatus = 'failed';
            } elseif ($failedCount > 0 || !$vtSuccess) {
                $logStatus = 'partial';
            } else {
                $logStatus = 'completed';
            }

            try {
                MlsSyncLog::create([
                    'organization_id' => $tour->orders?->organization_id,
                    'tour_id' => $tour->id,
                    'order_id' => $tour->orders?->id,
                    'property_id' => $property?->id,
                    'mls_number' => $mlsNumber,
                    'triggered_by_type' => get_class($user),
                    'triggered_by_id' => $user->id,
                    'ip_address' => $request->ip(),
                    'status' => $logStatus,
                    'requested_file_ids' => $filesToSync->pluck('id')->values()->all(),
                    'uploaded_files' => $syncResults['uploaded'],
                    'failed_files' => $syncResults['errors'],
                    'virtual_tour_synced' => $vtSuccess && !$vtResult['skipped'],
                    'virtual_tour_urls' => $vtResult['urls'],
                    'error_message' => $vtResult['error'],
                ]);
            } catch (\Throwable $logEx) {
                Log::warning('[FTP] Failed to write MlsSyncLog audit entry', [
                    'tour_id' => $tour->id,
                    'error' => $logEx->getMessage(),
                ]);
            }

            return response()->json([
                'success' => $successCount > 0 || ($failedCount === 0 && $vtSuccess),
                'mls_number' => $mlsNumber,
                'media_sync' => $syncResults,
                'virtual_tour_sync' => $vtSuccess,
                'virtual_tour_urls' => $vtResult['urls'],
            ], $successCount === 0 && $failedCount > 0 ? 422 : 200);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Unauthorized',
                ], 401);
            }

            $isAdminOrVendor = $user instanceof \App\Models\User || $user instanceof Vendor;
            $includeHidden = $isAdminOrVendor && $request->boolean('include_hidden');
            $publishedOnly = $request->boolean('published_only', false);

            $query = Tour::with([
                'files' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                },
                'files.service',
                'links' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                },
                'links.service',
                'snapshots' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                },
                'orders.services.vendor',
                'orders.property',
                'orders.agent.organization',
                'orders.organization.domains',
            ])->visibleToUser($user);

            if ($publishedOnly) {
                $query->where('is_publish', true);
            }

            $query->latest('id');

            $shouldPaginate = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');

            if ($shouldPaginate) {
                $perPage = max(1, min((int) $request->input('per_page', 15), 100));
                $paginated = $query->paginate($perPage);
                $paginated->getCollection()->transform(fn (Tour $tour) => $this->transformTourForViewer($tour, $isAdminOrVendor));

                return response()->json([
                    'success' => true,
                    'data' => $paginated->values(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                        'has_more' => $paginated->hasMorePages(),
                    ],
                    'message' => 'Tours fetched successfully',
                ]);
            }

            $tours = $query->get();
            $tours->transform(fn (Tour $tour) => $this->transformTourForViewer($tour, $isAdminOrVendor));

            return response()->json([
                'success' => true,
                'data' => $tours,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $tours->count(),
                    'total' => $tours->count(),
                    'has_more' => false,
                ],
                'message' => 'Tours fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function show(Request $request, $uuid): JsonResponse
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);

        try {
            $includeHidden = $request->boolean('include_hidden');

            $tour = Tour::where('uuid', $uuid)->first();

            if (!$tour) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Tour not found',
                ]);
            }

            if ($tour->order_id) {
                $this->consolidateToursForOrder($tour->order_id, $tour->id);
            }

            $tour->loadMissing([
                'files' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                    $query->with('service.category');
                },
                'links' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                    $query->with('service');
                },
                'snapshots' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                },
                'order.services'
            ]);

            // Organization isolation: verify tour belongs to current user's org (exempt super admins)
            $user = auth()->user();
            if ($user) {
                $userOrgId = $user->organization_id ?? null;
                if ($userOrgId !== null && $tour->order) {
                    $tourOrgId = $tour->order->organization_id ?? null;
                    if ($tourOrgId !== null && $tourOrgId !== $userOrgId) {
                        return response()->json([
                            'success' => false,
                            'data' => null,
                            'message' => 'Tour not found',
                        ], 404);
                    }
                }
            }

            if ($user instanceof Agent || $user instanceof SubAccount) {
                $canAccessTour = Tour::where('id', $tour->id)->visibleToUser($user)->exists();
                if (!$canAccessTour) {
                    return response()->json([
                        'success' => false,
                        'data' => null,
                        'message' => 'Unauthorized access to this tour.',
                    ], 403);
                }
            }

            $isAdminOrVendor = $user && ($user instanceof \App\Models\User || $user instanceof \App\Models\Vendor);
            $tour = $this->transformTourForViewer($tour, $isAdminOrVendor);

            return response()->json([
                'success' => true,
                'data' => $tour,
                'message' => 'Tour details fetched',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    public function store(Request $request): JsonResponse
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);
        $validator = Validator::make($request->all(), [
            'order_id' => 'required|exists:orders,uuid',
            'is_publish' => 'nullable|boolean',
            'files' => 'nullable|array',
            'files.*.type' => 'required_with:files|string',
            'files.*.subtype' => 'nullable|string',
            'files.*.name' => 'nullable|string',
            'files.*.file' => 'required_with:files|file',
            'files.*.group' => 'nullable|string',
            'files.*.service_id' => 'nullable|string', // Support BOTH uuid AND integer id
            'files.*.sort_order' => 'nullable|integer',
            'files.*.is_featured' => 'sometimes|nullable|boolean',
            'files.*.is_admin_approved' => 'nullable|boolean',
            'files.*.is_agent_approved' => 'nullable|boolean',
            'files.*.is_show' => 'nullable|boolean',
            'files.*.is_complimentary' => 'nullable|boolean',
            'files.*.is_hidden' => 'nullable|boolean',
            'links' => 'nullable|array',
            'links.*.type' => 'required_with:links|string',
            'links.*.service_id' => 'nullable',
            'links.*.link' => 'required_with:links|url',
            'links.*.expiry_date' => 'required_with:links|date',
            'links.*.is_admin_approved' => 'nullable|boolean',
            'links.*.is_agent_approved' => 'nullable|boolean',
            'links.*.is_hidden' => 'nullable|boolean',
            'snapshots' => 'nullable|array',
            'snapshots.*.name' => 'nullable|string',
            'snapshots.*.description' => 'nullable|string',
            'snapshots.*.file_name' => 'required_with:snapshots|string',
            'snapshots.*.file' => 'required_with:snapshots|string',
            'snapshots.*.x_axis' => ['nullable', 'regex:/^-?\d+(\.\d{1,6})?$/'],
            'snapshots.*.y_axis' => ['nullable', 'regex:/^-?\d+(\.\d{1,6})?$/'],
            'snapshots.*.is_admin_approved' => 'nullable|boolean',
            'snapshots.*.is_agent_approved' => 'nullable|boolean',
            'snapshots.*.is_hidden' => 'nullable|boolean',
            'slide_show.slide_delay' => 'nullable|integer',
            'slide_show.transitions' => 'nullable|string',
            'slide_show.background_audio' => 'nullable|string',
            'slide_show.auto_play' => 'nullable',
            'slide_show.auto_play_configured' => 'nullable|boolean',
            'slide_show.video_overlay' => 'nullable',
            'slide_show.realtor_branding' => 'nullable|boolean',
            'slide_show.hero_type' => 'nullable|in:slideshow,single_photo,video',
            'slide_show.hero_video_uuid' => 'nullable|string',
            'slide_show.pan_adjust' => 'nullable',

        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $data = $validator->validated();
            $order = Order::where('uuid', $data['order_id'])->first();

            // Consolidate or reuse existing tour for this order
            $tour = $this->consolidateToursForOrder($order->id);
            if ($tour) {
                if (isset($data['slide_show']) || $request->has('slide_show')) {
                    $existingSlideShow = is_array($tour->slide_show)
                        ? $tour->slide_show
                        : (is_string($tour->slide_show) ? (json_decode($tour->slide_show, true) ?? []) : []);
                    $newSlideShow = $data['slide_show'] ?? ($request->input('slide_show') ?? []);
                    if (is_array($newSlideShow)) {
                        $tour->slide_show = array_merge($existingSlideShow, $newSlideShow);
                    }
                }
                if (isset($data['is_publish'])) {
                    if ($data['is_publish'] && !(auth()->user() instanceof \App\Models\User)) {
                        $eligibility = $order->getTourPublishEligibility();
                        if (!$eligibility['can_publish']) {
                            $names = collect($eligibility['unpaid_required_services'])->pluck('name')->filter()->implode(', ');
                            return response()->json([
                                'success' => false,
                                'code' => 'REQUIRED_SERVICES_UNPAID',
                                'message' => 'Please pay for the required services before publishing: ' . $names . '.',
                                'unpaid_required_services' => $eligibility['unpaid_required_services'],
                            ], 422);
                        }
                    }
                    $tour->is_publish = $data['is_publish'];
                }
                $tour->save();
            } else {
                // Create tour
                $effectiveSlideShow = $data['slide_show'] ?? ($request->input('slide_show') ?? null);
                if (empty($effectiveSlideShow)) {
                    $agent = $order->agent ?? ($order->agent_id ? \App\Models\Agent::find($order->agent_id) : null);
                    $orgUuid = $order->organization?->uuid ?? $agent?->organization?->uuid;
                    $effectiveDefaults = app(\App\Services\SettingsService::class)->getEffectiveTourSettings($orgUuid, $agent?->uuid);
                    $effectiveSlideShow = [
                        'slide_delay' => 4000,
                        'transitions' => $effectiveDefaults['transition_effect'][0] ?? 'fade-in',
                        'background_audio' => !empty($effectiveDefaults['music_enabled'])
                            ? ((!empty($effectiveDefaults['default_audio_uuid'])) ? $effectiveDefaults['default_audio_uuid'] : ((!empty($effectiveDefaults['default_song'])) ? $effectiveDefaults['default_song'] : 'none'))
                            : 'none',
                        'auto_play' => $effectiveDefaults['autoplay_enabled'] ?? true,
                        'auto_play_configured' => false,
                        'video_overlay' => $effectiveDefaults['video_slideshow_enabled'] ?? true,
                        'realtor_branding' => true,
                        'hero_type' => $effectiveDefaults['hero_type'] ?? 'slideshow',
                    ];
                }

                $shouldPublish = (bool) ($data['is_publish'] ?? false);
                if ($shouldPublish && !(auth()->user() instanceof \App\Models\User)) {
                    $eligibility = $order->getTourPublishEligibility();
                    if (!$eligibility['can_publish']) {
                        $names = collect($eligibility['unpaid_required_services'])->pluck('name')->filter()->implode(', ');
                        return response()->json([
                            'success' => false,
                            'code' => 'REQUIRED_SERVICES_UNPAID',
                            'message' => 'Please pay for the required services before publishing: ' . $names . '.',
                            'unpaid_required_services' => $eligibility['unpaid_required_services'],
                        ], 422);
                    }
                }

                $tour = Tour::create([
                    'uuid' => Str::uuid()->toString(),
                    'order_id' => $order->id,
                    'slide_show' => $effectiveSlideShow,
                    'is_publish' => $shouldPublish,
                ]);
            }

            // $createdTourFiles = [];
            // Handle files
            if (!empty($data['files'])) {
                foreach ($data['files'] as $index => $fileData) {
                    $file = $fileData['file'];
                    $filePath = $file->store('tours/files', 'public');

                    $serviceId = null;
                    if (isset($fileData['service_id']) && !empty($fileData['service_id'])) {
                        $svcVal = $fileData['service_id'];
                        if (is_numeric($svcVal)) {
                            $serviceId = (int) $svcVal;
                        } elseif (Str::isUuid($svcVal)) {
                            $service = Service::where('uuid', $svcVal)->first();
                            if ($service) {
                                $serviceId = $service->id;
                            }
                        }
                    }

                    $tourFile = TourFile::create([
                        'uuid' => Str::uuid()->toString(),
                        'tour_id' => $tour->id,
                        'type' => $fileData['type'],
                        'name' => $fileData['name'] ?? $file->getClientOriginalName(),
                        'file_path' => $filePath,
                        'group' => $fileData['group'] ?? null,
                        'service_id' => $serviceId,
                        'is_show' => $fileData['is_show'] ?? false,
                        'is_featured' => $fileData['is_featured'] ?? false,
                        'sort_order' => $fileData['sort_order'] ?? $index,
                        'is_agent_approved' => $fileData['is_agent_approved'] ?? false,
                        'is_admin_approved' => $fileData['is_admin_approved'] ?? false,
                        'is_complimentary' => $fileData['is_complimentary'] ?? false,
                        'is_hidden' => $fileData['is_hidden'] ?? false,
                    ]);

                    if ($tourFile->type === 'pdf') {
                        try {
                            PrintRequestController::attachUploadedPdfToDesignAndPrintRequest($tour, $tourFile);
                        } catch (\Throwable $prEx) {
                            Log::warning('Failed attaching uploaded PDF to Design & Print PrintRequest: ' . $prEx->getMessage());
                        }
                    }
                    // $createdTourFiles[] = $tourFile;
                }
            }

            // Handle links
            $newlyApprovedLinksByService = [];
            if (!empty($data['links'])) {
                $currentUser = auth()->user();
                $isAdmin = $currentUser instanceof \App\Models\User;
                $isVendor = $currentUser instanceof \App\Models\Vendor;

                foreach ($data['links'] as $index => $linkData) {
                    $serviceId = null;
                    if (isset($linkData['service_id']) && !empty($linkData['service_id'])) {
                        $svcVal = $linkData['service_id'];
                        if (is_numeric($svcVal)) {
                            $serviceId = (int) $svcVal;
                        } elseif (Str::isUuid($svcVal)) {
                            $service = Service::where('uuid', $svcVal)->first();
                            $serviceId = $service ? $service->id : null;
                        }
                    }

                    if (!$serviceId && $tour) {
                        $order = $tour->order ?? $tour->orders;
                        if (!$order && !empty($tour->order_id)) {
                            $order = Order::find($tour->order_id);
                        }
                        if ($order) {
                            $serviceId = \App\Models\OrderService::where('order_id', $order->id)
                                ->whereHas('service', function ($q) {
                                    $q->where('name', 'like', '%matterport%')
                                      ->orWhere('name', 'like', '%3d tour%')
                                      ->orWhere('name', 'like', '%3d floor%')
                                      ->orWhere('name', 'like', '%virtual tour%');
                                })
                                ->value('service_id');
                        }
                    }

                    // Determine admin approval status
                    $linkIsAdminApproved = false;
                    if ($isAdmin) {
                        $linkIsAdminApproved = isset($linkData['is_admin_approved']) ? (bool) $linkData['is_admin_approved'] : true;
                    } elseif ($isVendor) {
                        $linkIsAdminApproved = !((bool) $currentUser->review_files);
                    } else {
                        $linkIsAdminApproved = isset($linkData['is_admin_approved']) ? (bool) $linkData['is_admin_approved'] : false;
                    }

                    TourLink::create([
                        'uuid' => Str::uuid()->toString(),
                        'tour_id' => $tour->id,
                        'type' => $linkData['type'],
                        'service_id' => $serviceId,
                        'link' => $linkData['link'],
                        'expiry_date' => $linkData['expiry_date'] ?? null,
                        'sort_order' => $index,
                        'is_agent_approved' => $linkData['is_agent_approved'] ?? false,
                        'is_admin_approved' => $linkIsAdminApproved,
                        'is_hidden' => $linkData['is_hidden'] ?? false,
                    ]);

                    if ($linkIsAdminApproved && !empty($linkData['link'])) {
                        $svcKey = $serviceId ? (string) $serviceId : 'matterport';
                        if (!isset($newlyApprovedLinksByService[$svcKey])) {
                            $newlyApprovedLinksByService[$svcKey] = [
                                'service_id' => $serviceId,
                                'count' => 0,
                            ];
                        }
                        $newlyApprovedLinksByService[$svcKey]['count']++;
                    }
                }
            }

            // Handle snapshots
            if (!empty($data['snapshots'])) {
                foreach ($data['snapshots'] as $index => $snapshotData) {
                    $file = $snapshotData['file'];
                    // $filePath = $file->store('tours/snapshots', 'public');

                    TourSnapshot::create([
                        'uuid' => Str::uuid()->toString(),
                        'tour_id' => $tour->id,
                        'name' => $snapshotData['name'] ?? null,
                        'description' => $snapshotData['description'] ?? null,
                        'file_name' => $snapshotData['file_name'],
                        'file_path' => $file,
                        'x_axis' => $snapshotData['x_axis'] ?? 0,
                        'y_axis' => $snapshotData['y_axis'] ?? 0,
                        'sort_order' => $index,
                        'is_agent_approved' => $snapshotData['is_agent_approved'] ?? false,
                        'is_admin_approved' => $snapshotData['is_admin_approved'] ?? false,
                        'is_hidden' => $snapshotData['is_hidden'] ?? false,
                    ]);
                }
            }

            DB::commit();

            // NOTE: Automatic email dispatch on file/link approval has been replaced by the
            // "Send to Client" / "Notify Agent" action (POST /orders/{uuid}/send-to-client).
            // Admin can review, sort, and approve files and choose when to deliver to the client.

            // Sync created tour files via FTP 
            // uncomment filed below to enable SFTP sync on tour creation
            // ALso uncomment the $createdTourFiles array population above
            //pass this into parameters of the store function , FtpSyncService $ftpSync and unconmment from uses at top of file

            // if (!empty($createdTourFiles)) {
            //     Log::info("Starting FTP sync for created tour files.");

            // foreach ($createdTourFiles as $tourFile) {
            //         try {
            //             Log::info("Syncing Tour File ID: {$tourFile->id}, Path: {$tourFile->file_path}");
            //             $ftpSync->syncFile($tourFile);
            //         } catch (\Throwable $e) {
            //             Log::error('FTP sync failed', [
            //                 'tour_file_id' => $tourFile->id,
            //                 'error' => $e->getMessage(),
            //             ]);
            //         }
            // }
            // }


            return response()->json([
                'success' => true,
                'data' => $tour->load(['files', 'files.service', 'links', 'links.service', 'snapshots']),
                'message' => 'Tour created successfully',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Tour creation failed in store(): ' . $e->getMessage(), [
                'exception' => $e->getTraceAsString(),
                'payload' => $request->except(['files'])
            ]);

            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }
    public function testFtpSync(Request $request, $fileId, \App\Services\MediaSync\FtpSyncService $ftpSync): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json(['success' => false, 'message' => 'Forbidden. Admin access required.'], 403);
            }

            $file = \App\Models\TourFile::with('tour.orders.property')->find($fileId);
            if (!$file) {
                return response()->json(['success' => false, 'message' => 'TourFile not found'], 404);
            }

            $rawMls = $request->query('mls_number');
            $mlsNumber = $rawMls !== null && trim((string) $rawMls) !== ''
                ? strtoupper(preg_replace('/[^A-Za-z0-9]/', '', (string) $rawMls))
                : ($file->tour ? $ftpSync->getMlsNumber($file->tour) : null);

            if (!$mlsNumber) {
                return response()->json([
                    'success' => false,
                    'message' => 'MLS number is required (pass ?mls_number=R2603430 or attach MLS number to property).',
                ], 400);
            }

            if (!$ftpSync->isMlsNumberAllowed($mlsNumber)) {
                return response()->json([
                    'success' => false,
                    'message' => "MLS number {$mlsNumber} is not in the allowed MLS numbers list.",
                ], 403);
            }

            $index = max(1, (int) $request->query('index', 1));

            Log::info("[FTP-DIAGNOSTIC] Syncing file: {$file->file_path} to SFTP as {$mlsNumber}-{$index}...");

            $result = $ftpSync->syncFile($file, $mlsNumber, $index);

            if ($result) {
                return response()->json([
                    'success' => true,
                    'message' => 'File synced successfully to FTP!',
                    'data' => [
                        'file_id' => $file->id,
                        'file_path' => $file->file_path,
                        'mls_number' => $mlsNumber,
                        'index' => $index,
                    ]
                ]);
            }

            return response()->json([
                'success' => false,
                'message' => 'File sync failed. Check laravel.log for details.'
            ], 500);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage()
            ], 500);
        }
    }


    public function update(Request $request, $uuid): JsonResponse
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);
        $validator = Validator::make($request->all(), [
            'order_id' => 'sometimes|exists:orders,uuid',
            'is_publish' => 'nullable|boolean',
            'files' => 'nullable|array',
            'files.*.uuid' => 'nullable|uuid',
            'files.*.type' => 'required_with:files|string',
            'files.*.subtype' => 'nullable|string',
            'files.*.name' => 'nullable|string',
            'files.*.file' => 'sometimes|file',
            'files.*.group' => 'nullable|string',
            'files.*.service_id' => 'nullable|string', // Support BOTH uuid AND integer id
            'files.*.sort_order' => 'nullable|integer',
            'files.*.is_featured' => 'sometimes|nullable|boolean',
            'files.*.is_show' => 'nullable|boolean',
            'files.*.is_admin_approved' => 'nullable|boolean',
            'files.*.is_agent_approved' => 'nullable|boolean',
            'files.*.is_complimentary' => 'nullable|boolean',
            'files.*.is_hidden' => 'nullable|boolean',
            'links' => 'nullable|array',
            'links.*.uuid' => 'nullable|uuid',
            'links.*.type' => 'required_with:links|string',
            'links.*.service_id' => 'nullable',
            'links.*.link' => 'required_with:links|url',
            'links.*.expiry_date' => 'required_with:links|date',
            'links.*.is_admin_approved' => 'nullable|boolean',
            'links.*.is_agent_approved' => 'nullable|boolean',
            'links.*.is_hidden' => 'nullable|boolean',
            'snapshots' => 'nullable|array',
            'snapshots.*.uuid' => 'nullable|uuid',
            'snapshots.*.name' => 'nullable|string',
            'snapshots.*.description' => 'nullable|string',
            'snapshots.*.file_name' => 'sometimes|string',
            'snapshots.*.file' => 'sometimes|string',
            'snapshots.*.x_axis' => ['nullable', 'regex:/^-?\d+(\.\d{1,6})?$/'],
            'snapshots.*.y_axis' => ['nullable', 'regex:/^-?\d+(\.\d{1,6})?$/'],
            'snapshots.*.is_admin_approved' => 'nullable|boolean',
            'snapshots.*.is_agent_approved' => 'nullable|boolean',
            'snapshots.*.is_hidden' => 'nullable|boolean',
            'slide_show.slide_delay' => 'nullable|integer',
            'slide_show.transitions' => 'nullable|string',
            'slide_show.background_audio' => 'nullable|string',
            'slide_show.auto_play' => 'nullable',
            'slide_show.auto_play_configured' => 'nullable|boolean',
            'slide_show.video_overlay' => 'nullable',
            'slide_show.realtor_branding' => 'nullable|boolean',
            'slide_show.hero_type' => 'nullable|in:slideshow,single_photo,video',
            'slide_show.hero_video_uuid' => 'nullable|string',
            'slide_show.pan_adjust' => 'nullable',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $validator->errors(),
            ], 422);
        }

        try {
            DB::beginTransaction();

            $tour = Tour::with(['files', 'links', 'snapshots'])
                ->where('uuid', $uuid)
                ->first();

            if (!$tour) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Tour not found',
                ], 404);
            }

            $data = $validator->validated();

            // Update order_id if provided
            if ($request->filled('order_id')) {
                $order = Order::where('uuid', $data['order_id'])->first();
                $tour->order_id = $order->id;
            }
            if ($request->filled('is_publish')) {
                $targetOrder = $request->filled('order_id') ? ($order ?? null) : $tour->orders;
                if ($data['is_publish'] && $targetOrder && !(auth()->user() instanceof \App\Models\User)) {
                    $eligibility = $targetOrder->getTourPublishEligibility();
                    if (!$eligibility['can_publish']) {
                        $names = collect($eligibility['unpaid_required_services'])->pluck('name')->filter()->implode(', ');
                        return response()->json([
                            'success' => false,
                            'code' => 'REQUIRED_SERVICES_UNPAID',
                            'message' => 'Please pay for the required services before publishing: ' . $names . '.',
                            'unpaid_required_services' => $eligibility['unpaid_required_services'],
                        ], 422);
                    }
                }
                $tour->is_publish = $data['is_publish'];
            }

            // Update slide_show if provided
            if (isset($data['slide_show']) || $request->has('slide_show')) {
                $existingSlideShow = is_array($tour->slide_show)
                    ? $tour->slide_show
                    : (is_string($tour->slide_show) ? (json_decode($tour->slide_show, true) ?? []) : []);
                $newSlideShow = $data['slide_show'] ?? ($request->input('slide_show') ?? []);
                if (is_array($newSlideShow)) {
                    $tour->slide_show = array_merge($existingSlideShow, $newSlideShow);
                }
            }

            $tour->save();
            // Track newly approved files to notify the agent
            $newlyApprovedFilesByService = [];
            $newlyAgentApprovedPdfFiles = [];
            $newlyAgentApprovedPaidPhotoIds = [];
            $currentUserForFiles = auth()->user();
            $isAgentUser = $currentUserForFiles instanceof \App\Models\Agent;
            $orderForTour = !empty($tour->order_id)
                ? Order::withoutGlobalScopes()->with(['services.service.category', 'services.option'])->find($tour->order_id)
                : null;
            $selectedCountByService = [];

            // Handle files
            if (isset($data['files'])) {
                foreach ($data['files'] as $index => $fileData) {
                    $fileData['sort_order'] = $fileData['sort_order'] ?? $index;
                    $fileData['is_featured'] = $fileData['is_featured'] ?? false;
                    $fileData['is_agent_approved'] = $fileData['is_agent_approved'] ?? false;
                    $fileData['is_admin_approved'] = $fileData['is_admin_approved'] ?? false;
                    $fileData['is_show'] = $fileData['is_show'] ?? false;
                    $fileData['is_complimentary'] = $fileData['is_complimentary'] ?? false;
                    $fileData['is_hidden'] = $fileData['is_hidden'] ?? false;

                    if (isset($fileData['service_id']) && !empty($fileData['service_id'])) {
                        $svcVal = $fileData['service_id'];
                        if (is_numeric($svcVal)) {
                            $fileData['service_id'] = (int) $svcVal;
                        } elseif (Str::isUuid($svcVal)) {
                            $service = Service::where('uuid', $svcVal)->first();
                            $fileData['service_id'] = $service ? $service->id : null;
                        } else {
                            $fileData['service_id'] = null;
                        }
                    }

                    if (!empty($fileData['uuid'])) {
                        $file = $tour->files()->where('uuid', $fileData['uuid'])->first();
                        if ($file) {
                            $wasAdminApproved = (bool) $file->is_admin_approved;
                            $wasAgentApproved = (bool) $file->is_agent_approved;
                            $requestedAgentApproved = (bool) $fileData['is_agent_approved'];

                            // Restrict agents from unselecting media after payment
                            if ($isAgentUser && $wasAgentApproved && !$requestedAgentApproved && $file->is_paid) {
                                DB::rollBack();
                                return response()->json([
                                    'success' => false,
                                    'data' => null,
                                    'message' => 'Selected media cannot be unselected after payment.',
                                ], 422);
                            }

                            // Enforce package quantity limit when an agent selects new media
                            if ($isAgentUser && !$wasAgentApproved && $requestedAgentApproved && !$file->is_complimentary && $file->type === 'photo') {
                                $targetServiceId = $file->service_id ?? ($fileData['service_id'] ?? null);
                                if ($targetServiceId && $orderForTour) {
                                    $orderService = $orderForTour->services->firstWhere('service_id', $targetServiceId);
                                    $packageQty = (int) ($orderService?->option?->quantity ?? 0);
                                    if ($packageQty > 0) {
                                        $svcCacheKey = (string) $targetServiceId;
                                        if (!isset($selectedCountByService[$svcCacheKey])) {
                                            $selectedCountByService[$svcCacheKey] = $tour->files()
                                                ->where('service_id', $targetServiceId)
                                                ->where('type', 'photo')
                                                ->where('is_hidden', false)
                                                ->where('is_complimentary', false)
                                                ->where('is_agent_approved', true)
                                                ->count();
                                        }
                                        if ($selectedCountByService[$svcCacheKey] >= $packageQty) {
                                            DB::rollBack();
                                            return response()->json([
                                                'success' => false,
                                                'data' => null,
                                                'message' => "You have already selected the maximum of {$packageQty} photos for this service.",
                                            ], 422);
                                        }
                                        $selectedCountByService[$svcCacheKey]++;
                                    }
                                }
                            }

                            if (isset($fileData['file'])) {
                                // Store new file
                                $filePath = $fileData['file']->store('tours/files', 'public');
                                $fileData['file_path'] = $filePath;
                            }

                            $file->update($fileData);

                            // If a photo transitions to agent-approved on a paid service (and order isn't released before payment),
                            // queue watermark removal for it.
                            if ($file->type === 'photo' && !$wasAgentApproved && $requestedAgentApproved && $file->is_paid) {
                                $orderReleased = $orderForTour && (bool) $orderForTour->release_media_before_payment;
                                if (!$orderReleased) {
                                    $newlyAgentApprovedPaidPhotoIds[] = $file->id;
                                }
                            }

                            // Detect if a PDF file transitioned to agent approved (Design & Print flow)
                            if ($file->type === 'pdf' && !$wasAgentApproved && !empty($fileData['is_agent_approved'])) {
                                $newlyAgentApprovedPdfFiles[] = $file;
                            }

                            // Detect if file transitioned to admin approved
                            $isAdminUser = auth()->user() instanceof \App\Models\User;
                            if ($isAdminUser && !$wasAdminApproved && !empty($fileData['is_admin_approved'])) {
                                $targetServiceId = $file->service_id ?? ($fileData['service_id'] ?? null);
                                $svcKey = $targetServiceId ? (string) $targetServiceId : 'default';
                                if (!isset($newlyApprovedFilesByService[$svcKey])) {
                                    $newlyApprovedFilesByService[$svcKey] = [
                                        'service_id' => $targetServiceId,
                                        'count' => 0,
                                    ];
                                }
                                $newlyApprovedFilesByService[$svcKey]['count']++;
                            }
                        }
                    } else {
                        if (isset($fileData['file'])) {
                            $filePath = $fileData['file']->store('tours/files', 'public');
                            $fileData['file_path'] = $filePath;
                        }

                        $tour->files()->create(array_merge($fileData, [
                            'uuid' => Str::uuid()->toString()
                        ]));
                    }
                }
            }

            // Handle links
            $newlyApprovedLinksByService = [];
            if (isset($data['links'])) {
                $currentUser = auth()->user();
                $isAdmin = $currentUser instanceof \App\Models\User;
                $isVendor = $currentUser instanceof \App\Models\Vendor;

                foreach ($data['links'] as $index => $linkData) {
                    $linkData = array_merge(['sort_order' => $index], $linkData);
                    $linkData['is_agent_approved'] = $linkData['is_agent_approved'] ?? false;
                    $linkData['is_hidden'] = $linkData['is_hidden'] ?? false;

                    $targetServiceId = null;
                    if (isset($linkData['service_id']) && !empty($linkData['service_id'])) {
                        $svcVal = $linkData['service_id'];
                        if (is_numeric($svcVal)) {
                            $targetServiceId = (int) $svcVal;
                        } elseif (Str::isUuid($svcVal)) {
                            $service = Service::where('uuid', $svcVal)->first();
                            $targetServiceId = $service ? $service->id : null;
                        }
                    }

                    if (!$targetServiceId && $tour) {
                        $order = $tour->order ?? $tour->orders;
                        if (!$order && !empty($tour->order_id)) {
                            $order = Order::find($tour->order_id);
                        }
                        if ($order) {
                            $targetServiceId = \App\Models\OrderService::where('order_id', $order->id)
                                ->whereHas('service', function ($q) {
                                    $q->where('name', 'like', '%matterport%')
                                      ->orWhere('name', 'like', '%3d tour%')
                                      ->orWhere('name', 'like', '%3d floor%')
                                      ->orWhere('name', 'like', '%virtual tour%');
                                })
                                ->value('service_id');
                        }
                    }

                    $linkData['service_id'] = $targetServiceId;

                    // Determine admin approval status
                    $linkIsAdminApproved = false;
                    if ($isAdmin) {
                        $linkIsAdminApproved = isset($linkData['is_admin_approved']) ? (bool) $linkData['is_admin_approved'] : true;
                    } elseif ($isVendor) {
                        $linkIsAdminApproved = !((bool) $currentUser->review_files);
                    } else {
                        $linkIsAdminApproved = isset($linkData['is_admin_approved']) ? (bool) $linkData['is_admin_approved'] : false;
                    }
                    $linkData['is_admin_approved'] = $linkIsAdminApproved;

                    $isNewlyApprovedLink = false;
                    if (!empty($linkData['uuid'])) {
                        $link = $tour->links()->where('uuid', $linkData['uuid'])->first();
                        if ($link) {
                            $wasAdminApproved = (bool) $link->is_admin_approved;
                            $link->update($linkData);
                            if (!$wasAdminApproved && $linkIsAdminApproved) {
                                $isNewlyApprovedLink = true;
                            }
                        }
                    } else {
                        $tour->links()->create(array_merge($linkData, [
                            'uuid' => Str::uuid()->toString()
                        ]));
                        if ($linkIsAdminApproved) {
                            $isNewlyApprovedLink = true;
                        }
                    }

                    if ($isNewlyApprovedLink && !empty($linkData['link'])) {
                        $svcKey = $targetServiceId ? (string) $targetServiceId : 'matterport';
                        if (!isset($newlyApprovedLinksByService[$svcKey])) {
                            $newlyApprovedLinksByService[$svcKey] = [
                                'service_id' => $targetServiceId,
                                'count' => 0,
                            ];
                        }
                        $newlyApprovedLinksByService[$svcKey]['count']++;
                    }
                }
            }

            // Handle snapshots
            if (isset($data['snapshots'])) {
                foreach ($data['snapshots'] as $index => $snapshotData) {
                    $snapshotData = array_merge(['sort_order' => $index], $snapshotData);
                    $snapshotData['is_agent_approved'] = $snapshotData['is_agent_approved'] ?? false;
                    $snapshotData['is_admin_approved'] = $snapshotData['is_admin_approved'] ?? false;
                    $snapshotData['is_hidden'] = $snapshotData['is_hidden'] ?? false;

                    if (!empty($snapshotData['uuid'])) {
                        $snapshot = $tour->snapshots()->where('uuid', $snapshotData['uuid'])->first();
                        if ($snapshot) {
                            if (isset($snapshotData['file'])) {
                                // // Store new file
                                // $filePath = $snapshotData['file']->store('tours/snapshots', 'public');
                                $snapshotData['file_path'] = $snapshotData['file'];
                                // $snapshotData['file_name'] = $snapshotData['file']->getClientOriginalName();
                            }

                            $snapshot->update($snapshotData);
                        }
                    } else {
                        if (isset($snapshotData['file'])) {
                            // $filePath = $snapshotData['file']->store('tours/snapshots', 'public');
                            $snapshotData['file_path'] = $snapshotData['file'];
                            // $snapshotData['file_name'] = $snapshotData['file']->getClientOriginalName();
                        }

                        $tour->snapshots()->create(array_merge($snapshotData, [
                            'uuid' => Str::uuid()->toString()
                        ]));
                    }
                }
            }

            DB::commit();

            // Reprocess newly agent-approved photos on paid services to remove watermarks
            if (!empty($newlyAgentApprovedPaidPhotoIds) && $orderForTour) {
                try {
                    \App\Services\MediaProcessingService::dispatchOrderReprocessing(
                        $orderForTour,
                        true,
                        array_values(array_unique($newlyAgentApprovedPaidPhotoIds))
                    );
                } catch (\Throwable $reprocEx) {
                    Log::warning('Failed dispatching watermark removal for newly selected paid photos: ' . $reprocEx->getMessage(), [
                        'tour_uuid' => $uuid,
                        'order_id' => $orderForTour->id,
                    ]);
                }
            }

            // Create/update PrintRequest when an agent approves a Design & Print PDF
            if (!empty($newlyAgentApprovedPdfFiles)) {
                try {
                    $tour->loadMissing(['orders.agent', 'orders.property', 'orders.services.service.category', 'orders.services.option']);
                    $order = $tour->orders ?? $tour->order;

                    if ($order && $order->agent && $order->property) {
                        foreach ($newlyAgentApprovedPdfFiles as $pdfFile) {
                            $orderService = $pdfFile->service_id
                                ? $order->services->firstWhere('service_id', $pdfFile->service_id)
                                : null;

                            $svcType = strtolower((string) ($orderService?->service?->type ?? ''));
                            $svcCat = strtolower((string) ($orderService?->service?->category?->name ?? ''));
                            if ($orderService && $svcType !== 'design_and_print' && $svcCat !== 'print') {
                                continue;
                            }

                            $copies = $orderService?->option?->quantity;
                            if (!$copies && !empty($orderService?->custom)) {
                                if (preg_match('/\d+/', (string) $orderService->custom, $m)) {
                                    $copies = (int) $m[0];
                                }
                            }
                            if (!$copies && !empty($orderService?->option?->title)) {
                                if (preg_match('/\d+/', (string) $orderService->option->title, $m)) {
                                    $copies = (int) $m[0];
                                }
                            }
                            $copies = max(1, (int) ($copies ?: 1));

                            $existingReq = null;
                            if ($orderService) {
                                $existingReq = PrintRequest::where('order_service_id', $orderService->id)
                                    ->whereNotIn('status', ['Completed', 'Cancelled'])
                                    ->latest()
                                    ->first();
                            }
                            if (!$existingReq) {
                                $existingReq = PrintRequest::where('tour_file_id', $pdfFile->uuid)
                                    ->whereNotIn('status', ['Completed', 'Cancelled'])
                                    ->latest()
                                    ->first();
                            }

                            if ($existingReq) {
                                $existingReq->update([
                                    'order_id' => $order->id,
                                    'order_service_id' => $orderService?->id ?? $existingReq->order_service_id,
                                    'tour_id' => $tour->uuid,
                                    'tour_file_id' => $pdfFile->uuid,
                                    'copies' => $copies,
                                    'option_id' => $orderService?->option?->uuid ?? $existingReq->option_id,
                                    'amount' => $orderService?->amount ?? $orderService?->option?->amount ?? $existingReq->amount,
                                    'is_read' => false,
                                    'read_at' => null,
                                ]);
                                PrintRequestController::notifyAdminNewPrintRequest($existingReq, null);
                            } else {
                                $printRequest = PrintRequest::create([
                                    'organization_id' => $order->organization_id,
                                    'order_id' => $order->id,
                                    'order_service_id' => $orderService?->id,
                                    'feature_sheet_id' => null,
                                    'tour_file_id' => $pdfFile->uuid,
                                    'agent_id' => $order->agent->uuid,
                                    'property_id' => $order->property->uuid,
                                    'tour_id' => $tour->uuid,
                                    'copies' => $copies,
                                    'option_id' => $orderService?->option?->uuid,
                                    'amount' => $orderService?->amount ?? $orderService?->option?->amount,
                                    'with_bleed' => false,
                                    'additional_info' => null,
                                    'status' => 'Pending',
                                    'is_read' => false,
                                    'read_at' => null,
                                ]);
                                PrintRequestController::notifyAdminNewPrintRequest($printRequest, null);
                            }
                        }
                    }
                } catch (\Throwable $prEx) {
                    Log::warning('Failed creating PrintRequest for agent-approved PDF: ' . $prEx->getMessage());
                }
            }

            // If media was approved by Admin, send notification & email to Agent when target quantity is reached
            if (!empty($newlyApprovedFilesByService)) {
                $tour->loadMissing(['orders.agent', 'orders.property']);
                $adminUser = auth()->user();
                // NOTE: Automatic email dispatch on file/link approval has been replaced by the
                // "Send to Client" action (POST /orders/{uuid}/send-to-client).
                // Admin can review, sort, and approve files and choose when to deliver to the client.
            }
            // Sync updated tour files via FTP
            // uncomment file below to enable SFTP sync on tour update
            // also uncomment the $updatedTourFiles array population above
            // pass this into parameters of the update function , FtpSyncService $ftpSync and unconmment from uses at top of file

            // if (isset($updatedTourFiles)) {
            //     foreach ($updatedTourFiles as $tourFile) {
            //         Log::info("Syncing Tour File ID: {$tourFile->id}, Path: {$tourFile->file_path}");
            //         try {
            //             $ftpSync->syncFile($tourFile);
            //         } catch (\Throwable $e) {
            //             Log::error('FTP sync failed', [
            //                 'tour_file_id' => $tourFile->id,
            //                 'error' => $e->getMessage(),
            //             ]);
            //         }
            //     }   
            // }

            return response()->json([
                'success' => true,
                'data' => $tour->fresh(['files', 'files.service', 'links', 'links.service', 'snapshots']),
                'message' => 'Tour updated successfully',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Tour update failed in update(): ' . $e->getMessage(), [
                'tour_uuid' => $uuid,
                'exception' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function publish(Request $request, $uuid): JsonResponse
    {
        try {
            $validator = Validator::make($request->all(), [
                'is_publish' => 'required|boolean',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'message' => $validator->errors()->first(),
                ], 422);
            }

            $data = $validator->validated();

            $tour = Tour::with('orders')->where('uuid', $uuid)->first();

            if (!$tour) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Tour not found',
                ], 404);
            }

            $user = auth()->user();

            // Authorization check
            if ($user instanceof \App\Models\User) {
                // Admin check: ensure organization isolation (except super admins)
                // Note: User model is typically for admins in this system
                if (!($user->is_super_admin ?? false) && $tour->orders && $tour->orders->organization_id !== $user->organization_id) {
                    return response()->json(['success' => false, 'message' => 'Unauthorized access to this tour.'], 403);
                }
            } else if ($user instanceof Agent) {
                // Agent check: must own the order
                if (!$tour->orders || $tour->orders->agent_id !== $user->id) {
                    return response()->json(['success' => false, 'message' => 'You do not have permission to publish this tour.'], 403);
                }
            } else if ($user instanceof SubAccount) {
                // SubAccount check: must belong to the agent who owns the order OR be assigned co-agent on the order
                $isParentAgent = $tour->orders && $tour->orders->agent_id === $user->agent_id;
                $isCoAgent = false;
                if ($tour->orders && !empty($tour->orders->co_agents)) {
                    $coAgents = is_string($tour->orders->co_agents) ? json_decode($tour->orders->co_agents, true) : $tour->orders->co_agents;
                    if (is_array($coAgents)) {
                        foreach ($coAgents as $co) {
                            if (is_array($co) && (($co['uuid'] ?? '') === $user->uuid || ($co['agent_uuid'] ?? '') === $user->uuid || ($co['email'] ?? '') === $user->primary_email)) {
                                $isCoAgent = true;
                                break;
                            }
                        }
                    }
                }
                if (!$isParentAgent && !$isCoAgent) {
                    return response()->json(['success' => false, 'message' => 'You do not have permission to publish this tour.'], 403);
                }
            } else {
                // Vendors or others are not allowed to publish
                return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
            }

            $nextPublishState = (bool) ($data['is_publish'] ?? false);

            // Enforce per-service payment check when publishing (admins can override; unpublishing is always allowed)
            if ($nextPublishState && !($user instanceof \App\Models\User)) {
                if (!$tour->orders) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unable to verify payment status for this tour.',
                    ], 422);
                }

                $eligibility = $tour->orders->getTourPublishEligibility();
                if (!$eligibility['can_publish']) {
                    $names = collect($eligibility['unpaid_required_services'])
                        ->pluck('name')
                        ->filter()
                        ->implode(', ');

                    return response()->json([
                        'success' => false,
                        'code' => 'REQUIRED_SERVICES_UNPAID',
                        'message' => 'Please pay for the required services before publishing: ' . $names . '.',
                        'unpaid_required_services' => $eligibility['unpaid_required_services'],
                    ], 422);
                }
            }

            $tour->is_publish = $nextPublishState;
            $tour->save();

            return response()->json([
                'success' => true,
                'data' => $tour,
                'message' => 'Tour ' . ($tour->is_publish ? 'published' : 'unpublished') . ' successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function publishedTours(Request $request, $slug = null): JsonResponse
    {
        try {
            // Retrieve slug from route path parameter or query parameter
            $slug = $slug ?: $request->query('slug');
            $orgId = null;

            if ($slug) {
                $org = \App\Models\Organization::where('slug', $slug)->first();
                if (!$org) {
                    return response()->json([
                        'success' => true,
                        'data' => [],
                        'pagination' => [
                            'current_page' => 1,
                            'last_page' => 1,
                            'per_page' => 0,
                            'total' => 0,
                            'has_more' => false,
                        ],
                        'message' => 'Organization not found',
                    ]);
                }
                $orgId = $org->id;
                // Dynamically bind to container to support child relationships' organization scoping
                app()->instance('current_organization_id', $orgId);
            } else {
                $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            }

            $query = Tour::with([
                'files' => function($query) {
                    $query->where('is_hidden', false);
                },
                'files.service',
                'links' => function($query) {
                    $query->where('is_hidden', false);
                },
                'links.service',
                'snapshots' => function($query) {
                    $query->where('is_hidden', false);
                },
                'orders.services.vendor',
                'orders.property',
                'orders.agent.organization',
                'orders.organization'
            ])
                ->where('is_publish', true);

            if ($orgId) {
                // Scoped to specific organization (Whitelabel domain or org slug)
                $query->whereHas('orders', function($query) use ($orgId) {
                    $query->where('organization_id', $orgId);
                });
            } else {
                // Platform domain / no org context:
                // Protect whitelabel clients by only returning public tours from non-whitelabel organizations
                $query->whereHas('orders', function ($orderQuery) {
                    $orderQuery->where(function ($q) {
                        $q->whereNull('organization_id')
                          ->orWhereHas('organization', function ($orgQuery) {
                              $orgQuery->where('is_whitelabel', false)
                                       ->orWhereNull('is_whitelabel');
                          });
                    });
                });
            }

            $query->latest('id');

            $transformTour = fn (Tour $tour) => $this->transformTourForViewer($tour, false);

            // Option to paginate via query parameters: ?page=... or ?per_page=... or ?paginate=true
            $shouldPaginate = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');

            if ($shouldPaginate) {
                $perPage = max(1, min((int) $request->input('per_page', 15), 100));
                $paginated = $query->paginate($perPage);

                $paginated->getCollection()->transform($transformTour);

                return response()->json([
                    'success' => true,
                    'data' => $paginated->values(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                        'has_more' => $paginated->hasMorePages(),
                    ],
                    'message' => 'Published tours fetched successfully',
                ]);
            }

            $tours = $query->get();
            $tours->transform($transformTour);

            return response()->json([
                'success' => true,
                'data' => $tours,
                'pagination' => [
                    'current_page' => 1,
                    'last_page' => 1,
                    'per_page' => $tours->count(),
                    'total' => $tours->count(),
                    'has_more' => false,
                ],
                'message' => 'Published tours fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    public function destroy($uuid): JsonResponse
    {
        try {
            $tour = Tour::with(['files', 'links', 'snapshots'])
                ->where('uuid', $uuid)
                ->first();

            if (!$tour) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Tour not found',
                ]);
            }

            $tour->delete();

            return response()->json([
                'success' => true,
                'data' => null,
                'message' => 'Tour deleted successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    public function destroyFile($uuid): JsonResponse
    {
        try {
            $file = TourFile::where('uuid', $uuid)->firstOrFail();
            $file->delete();

            return response()->json([
                'success' => true,
                'message' => 'Tour file deleted successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function destroySnapshot($uuid): JsonResponse
    {
        try {
            $snapshot = TourSnapshot::where('uuid', $uuid)->firstOrFail();
            $snapshot->delete();

            return response()->json([
                'success' => true,
                'message' => 'Tour snapshot deleted successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function destroyLink($uuid): JsonResponse
    {
        try {
            $link = TourLink::where('uuid', $uuid)->firstOrFail();
            $link->delete();

            return response()->json([
                'success' => true,
                'message' => 'Tour link deleted successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getByOrder(Request $request, $orderUuid)
    {
        @ini_set('max_execution_time', '300');
        @set_time_limit(300);

        try {
            $includeHidden = $request->boolean('include_hidden');
            $order = Order::with('services')->where('uuid', $orderUuid)->firstOrFail();

            $user = auth()->user();
            if ($user instanceof Agent || $user instanceof SubAccount) {
                $canAccessOrder = Order::where('id', $order->id)
                    ->where(function ($orderQuery) use ($user) {
                        Tour::applyOrderVisibilityForUser($orderQuery, $user);
                    })
                    ->exists();

                if (!$canAccessOrder) {
                    return response()->json([
                        'success' => false,
                        'data' => null,
                        'message' => 'Unauthorized access to this order tour.',
                    ], 403);
                }
            }

            // Auto-recover any files that have been stuck in is_processing for > 10 minutes
            \App\Services\MediaProcessingService::autoRecoverStuckFiles($order->id);

            // Consolidate any duplicate tours for this order
            $this->consolidateToursForOrder($order->id);
            
            $tours = Tour::with([
                'files' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                    $query->with('service.category');
                },
                'links' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                    $query->with('service');
                },
                'snapshots' => function ($query) use ($includeHidden) {
                    if (!$includeHidden) $query->where('is_hidden', false);
                }
            ])
                ->where('order_id', $order->id)
                ->get();

            $isAdminOrVendor = $user && ($user instanceof \App\Models\User || $user instanceof \App\Models\Vendor);
            $isAgentUser = $user instanceof Agent || $user instanceof SubAccount;
            $isPaidOrder = $order && ($order->payment_status === 'PAID' || (bool) $order->release_media_before_payment);
            $completedServiceIds = $order && $order->services
                ? $order->services->where('is_completed', true)->pluck('service_id')->filter()->map(fn($id) => (int) $id)->values()->toArray()
                : [];
            $hasAnyCompletedService = !empty($completedServiceIds);

            // Add downloadable URLs to files and snapshots
            $tours->transform(function ($tour) use ($isAdminOrVendor, $isAgentUser, $isPaidOrder, $order, $completedServiceIds, $hasAnyCompletedService) {
                if ($isAgentUser) {
                    $filteredFiles = $tour->files->filter(function ($file) use ($completedServiceIds) {
                        if (!empty($file->is_complimentary)) {
                            return true;
                        }
                        if (empty($file->is_admin_approved)) {
                            return false;
                        }
                        if ($file->service_id && !in_array((int) $file->service_id, $completedServiceIds, true)) {
                            return false;
                        }
                        return true;
                    })->values();
                    $tour->setRelation('files', $filteredFiles);

                    $filteredSnapshots = $tour->snapshots->filter(function ($snapshot) use ($hasAnyCompletedService) {
                        return !empty($snapshot->is_admin_approved) && $hasAnyCompletedService;
                    })->values();
                    $tour->setRelation('snapshots', $filteredSnapshots);
                }

                $tour->files->transform(function ($file) use ($isAdminOrVendor, $isPaidOrder) {
                    $isDesignAndPrint = $file->type === 'pdf' && $file->service && (
                        strtolower((string) ($file->service->type ?? '')) === 'design_and_print' ||
                        strtolower((string) ($file->service->category->name ?? '')) === 'print'
                    );
                    $isFloorPlan = ($file->type === 'pdf' && !$isDesignAndPrint) ||
                        ($file->service && (
                            stripos($file->service->name, 'floor plan') !== false ||
                            stripos($file->service->name, 'floorplan') !== false
                        ));
                    
                    $isPaid = ($file->service_id ? $file->is_paid : ($file->is_paid || $isPaidOrder)) || !empty($file->is_complimentary);

                    if (!$isAdminOrVendor && $isFloorPlan && !$isPaid) {
                        // Protect floor plan from unpaid agents
                        $file->file_path = null;
                        $file->variants = [];
                        $file->variant_urls = null;
                        $file->download_url = null;
                        $file->url = null;
                    } elseif (!$isAdminOrVendor && $isDesignAndPrint && !$isPaid) {
                        // Design & Print PDF: allow in-app view-only preview url, keep download_url null
                        $file->download_url = null;
                    } else {
                        // Generate download endpoint URL instead of direct file URL
                        $file->download_url = url("/api/tours/files/{$file->uuid}/download");
                    }

                    return $file;
                });

                $tour->snapshots->transform(function ($snapshot) {
                    // Generate download endpoint URL instead of direct file URL
                    $snapshot->download_url = url("/api/tours/snapshots/{$snapshot->uuid}/download");
                    return $snapshot;
                });

                $tour->links->transform(function ($link) use ($isAdminOrVendor, $isPaidOrder, $order) {
                    // If service_id is not set on the link, attempt to associate it with the order's 3D/Matterport service
                    if (!$link->service_id && $order) {
                        $orderService = \App\Models\OrderService::where('order_id', $order->id)
                            ->whereHas('service', function ($q) {
                                $q->where('name', 'like', '%matterport%')
                                  ->orWhere('name', 'like', '%3d tour%')
                                  ->orWhere('name', 'like', '%3d floor%')
                                  ->orWhere('name', 'like', '%virtual tour%');
                            })
                            ->first();
                        if ($orderService) {
                            $link->service_id = $orderService->service_id;
                            if (!$link->relationLoaded('service') || !$link->service) {
                                $link->setRelation('service', $orderService->service);
                            }
                        }
                    }

                    $isRevoked = false;
                    if ($link->service_id && $order) {
                        $orderService = \App\Models\OrderService::where('order_id', $order->id)
                            ->where('service_id', $link->service_id)
                            ->first();
                        if ($orderService && $orderService->media_access === false) {
                            $isRevoked = true;
                        }
                    }

                    $isPaid = !$isRevoked && ($isPaidOrder || (bool) $link->is_paid);

                    $link->has_link = !empty($link->link);

                    if (!$isAdminOrVendor && !$isPaid) {
                        // Protect link from unpaid or access-revoked agents
                        $link->link = null;
                    }

                    return $link;
                });

                if ($isAgentUser) {
                    $filteredLinks = $tour->links->filter(function ($link) use ($completedServiceIds) {
                        if (empty($link->is_admin_approved)) {
                            return false;
                        }
                        if ($link->service_id && !in_array((int) $link->service_id, $completedServiceIds, true)) {
                            return false;
                        }
                        return true;
                    })->values();
                    $tour->setRelation('links', $filteredLinks);
                }

                return $tour;
            });

            $totalPhotos = 0;
            $processingPhotos = 0;
            foreach ($tours as $tour) {
                if ($tour->files) {
                    foreach ($tour->files as $f) {
                        if ($f->type === 'photo') {
                            $totalPhotos++;
                            if (!empty($f->is_processing)) {
                                $processingPhotos++;
                            }
                        }
                    }
                }
            }
            $completedPhotos = $totalPhotos - $processingPhotos;
            $percent = $totalPhotos > 0 ? (int) round(($completedPhotos / $totalPhotos) * 100) : 100;

            return response()->json([
                'success' => true,
                'data' => $tours,
                'processing_summary' => [
                    'is_processing' => $processingPhotos > 0,
                    'total' => $totalPhotos,
                    'processing' => $processingPhotos,
                    'completed' => $completedPhotos,
                    'percent' => $percent,
                ],
                'message' => 'Tours fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Get image processing status for an order
     * GET /api/tours/order/{order_uuid}/processing-status
     */
    public function getProcessingStatus(Request $request, $orderUuid)
    {
        try {
            $order = Order::where('uuid', $orderUuid)->firstOrFail();

            // Auto-recover any files that have been stuck in is_processing for > 10 minutes
            \App\Services\MediaProcessingService::autoRecoverStuckFiles($order->id);

            $tourFiles = TourFile::where('type', 'photo')
                ->whereHas('tour', function ($q) use ($order) {
                    $q->where('order_id', $order->id);
                })
                ->get();

            $totalPhotos = $tourFiles->count();
            $processingPhotos = $tourFiles->where('is_processing', true)->count();
            $completedPhotos = $totalPhotos - $processingPhotos;
            $percent = $totalPhotos > 0 ? (int) round(($completedPhotos / $totalPhotos) * 100) : 100;

            $filesData = $tourFiles->map(function ($f) {
                return [
                    'uuid' => $f->uuid,
                    'service_id' => $f->service_id,
                    'is_processing' => (bool) $f->is_processing,
                    'has_variants' => !empty($f->variants),
                    'thumbnail_url' => $f->thumbnail_url,
                    'variant_urls' => $f->variant_urls,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => [
                    'is_processing' => $processingPhotos > 0,
                    'total' => $totalPhotos,
                    'processing' => $processingPhotos,
                    'completed' => $completedPhotos,
                    'percent' => $percent,
                    'files' => $filesData,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 404);
        }
    }

    /**
     * Trigger watermark removal reprocessing on demand
     * POST /api/tours/order/{order_uuid}/reprocess-watermarks
     */
    public function reprocessWatermarks(Request $request, $orderUuid)
    {
        try {
            $order = Order::where('uuid', $orderUuid)->firstOrFail();

            $count = TourFile::where('type', 'photo')
                ->whereHas('tour', function ($q) use ($order) {
                    $q->where('order_id', $order->id);
                })
                ->count();

            // Dispatch via MediaProcessingService (runs in background CLI if sync, or queues if worker is enabled)
            \App\Services\MediaProcessingService::dispatchOrderReprocessing($order, true);

            return response()->json([
                'success' => true,
                'message' => "Reprocessing queued for {$count} images",
                'data' => [
                    'queued_count' => $count,
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Download a tour file (photo/video) from S3
     * 
     * GET /api/tours/files/{uuid}/download
     * Supports optional ?size=small|large|mls query parameter for images
     */
    public function downloadFile(Request $request, $uuid)
    {
        try {
            $file = TourFile::where('uuid', $uuid)->firstOrFail();

            // Security check: if not paid or released, prevent downloading original high-res files
            // Admins (User model) can always download
            $user = auth()->user();
            $isAdmin = $user && ($user instanceof \App\Models\User);
            $order = $file->tour ? ($file->tour->order ?? $file->tour->orders) : null;
            $orderReleased = $order && (bool) $order->release_media_before_payment;

            $isPaidForAgent = (bool) $file->is_paid && ((bool) $file->is_agent_approved || (bool) $file->is_complimentary);
            $isReleasedAndSelected = $orderReleased && ((bool) $file->is_agent_approved || (bool) $file->is_complimentary);

            if (!$isAdmin && !$isPaidForAgent && !$isReleasedAndSelected && !$file->is_complimentary) {
                abort(403, 'Payment and media selection required to download this media.');
            }

            // Get size parameter (optional)
            $size = $request->query('size');
            $s3Key = $file->file_path;

            // If size is requested, use variant if available
            if ($size && $file->type === 'photo' && !empty($file->variants)) {
                // Map requested sizes to available variants if possible
                $variantMap = [
                    'small' => 'thumb',
                    'large' => 'landing',
                    'mls' => 'slider'
                ];

                $variantName = $variantMap[$size] ?? $size;

                if (isset($file->variants[$variantName])) {
                    $s3Key = $file->variants[$variantName];
                }
            }

            $bucket = config('filesystems.disks.s3.bucket');
            $fileName = str_replace(['"', "\r", "\n"], '', $file->name ?: basename($s3Key));

            // Generate presigned URL for download from S3
            try {
                $presignedUrl = Storage::disk('s3')->temporaryUrl(
                    $s3Key,
                    now()->addMinutes(60),
                    [
                        'ResponseContentDisposition' => 'attachment; filename="' . $fileName . '"',
                    ]
                );
            } catch (\Throwable $storageEx) {
                // Fallback to direct AWS SDK S3Client
                $s3Client = new \Aws\S3\S3Client([
                    'version' => 'latest',
                    'region' => config('filesystems.disks.s3.region'),
                    'credentials' => [
                        'key' => config('filesystems.disks.s3.key'),
                        'secret' => config('filesystems.disks.s3.secret'),
                    ],
                ]);

                $command = $s3Client->getCommand('GetObject', [
                    'Bucket' => $bucket,
                    'Key' => $s3Key,
                    'ResponseContentDisposition' => 'attachment; filename="' . $fileName . '"',
                ]);

                $presignedRequest = $s3Client->createPresignedRequest($command, '+1 hour');
                $presignedUrl = (string) $presignedRequest->getUri();
            }

            // Redirect to presigned URL
            return redirect($presignedUrl);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Download file error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            abort(404, 'File not found or cannot be downloaded: ' . $e->getMessage());
        }
    }

    /**
     * Download a tour snapshot from S3
     */
    public function downloadSnapshot($uuid)
    {
        try {
            $snapshot = TourSnapshot::where('uuid', $uuid)->firstOrFail();

            $bucket = config('filesystems.disks.s3.bucket');
            $s3Key = $snapshot->file_path;
            $fileName = str_replace(['"', "\r", "\n"], '', $snapshot->file_name ?: basename($s3Key));

            // Generate presigned URL for download from S3
            try {
                $presignedUrl = Storage::disk('s3')->temporaryUrl(
                    $s3Key,
                    now()->addMinutes(60),
                    [
                        'ResponseContentDisposition' => 'attachment; filename="' . $fileName . '"',
                    ]
                );
            } catch (\Throwable $storageEx) {
                // Fallback to direct AWS SDK S3Client
                $s3Client = new \Aws\S3\S3Client([
                    'version' => 'latest',
                    'region' => config('filesystems.disks.s3.region'),
                    'credentials' => [
                        'key' => config('filesystems.disks.s3.key'),
                        'secret' => config('filesystems.disks.s3.secret'),
                    ],
                ]);

                $command = $s3Client->getCommand('GetObject', [
                    'Bucket' => $bucket,
                    'Key' => $s3Key,
                    'ResponseContentDisposition' => 'attachment; filename="' . $fileName . '"',
                ]);

                $presignedRequest = $s3Client->createPresignedRequest($command, '+1 hour');
                $presignedUrl = (string) $presignedRequest->getUri();
            }

            // Redirect to presigned URL
            return redirect($presignedUrl);

        } catch (\Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $e) {
            throw $e;
        } catch (\Throwable $e) {
            Log::error('Download snapshot error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            abort(404, 'File not found or cannot be downloaded: ' . $e->getMessage());
        }
    }




    /**
     * Create or Update Global Tour & Media Settings
     */

    public function createGlobalSettings(Request $request)
    {
        try {
            // current_organization_id holds the integer PK; settings.org_id stores UUIDs
            $orgIntId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $orgId    = $orgIntId;
            $orgUuid  = null;
            if ($orgIntId) {
                $orgUuid = \App\Models\Organization::where('id', $orgIntId)->value('uuid');
            }

            // Check if this is a portal settings update request
            if ($request->has('portal_settings')) {
                $validated = $request->validate([
                    'portal_settings' => 'required|array',
                    'portal_settings.show_org_details_on_empty_schedule' => 'required|boolean',
                    'portal_settings.disable_next_day_booking' => 'required|boolean',
                    'portal_settings.booking_cutoff_time' => 'required|string|regex:/^\d{2}:\d{2}$/',
                    'portal_settings.allow_print_request' => 'required|boolean',
                    'portal_settings.allow_booking_through_lunch' => 'nullable|boolean',
                    'portal_settings.other_areas_free_allowance' => 'nullable|numeric|min:0',
                    'portal_settings.other_areas_rate_per_sq_ft' => 'nullable|numeric|min:0',
                    'portal_settings.other_areas_enable_allowance' => 'nullable|boolean',
                    'portal_settings.sub_areas_free_allowance' => 'nullable|numeric|min:0',
                    'portal_settings.sub_areas_rate_per_sq_ft' => 'nullable|numeric|min:0',
                    'portal_settings.sub_areas_enable_allowance' => 'nullable|boolean',
                    'portal_settings.finished_areas_free_allowance' => 'nullable|numeric|min:0',
                    'portal_settings.finished_areas_rate_per_sq_ft' => 'nullable|numeric|min:0',
                    'portal_settings.finished_areas_enable_allowance' => 'nullable|boolean',
                    'portal_settings.only_pay_travel_between_appointments' => 'nullable|boolean',
                    'portal_settings.cancellation_threshold_hours' => 'nullable|integer|min:0|max:720',
                    'portal_settings.cancellation_fee_percentage' => 'nullable|numeric|min:0|max:100',
                    'portal_settings.cancellation_fee_type' => 'nullable|in:percentage,amount',
                    'portal_settings.cancellation_fee_amount' => 'nullable|numeric|min:0',
                    'portal_settings.allow_cancel_after_threshold' => 'nullable|boolean',
                    'portal_settings.allow_reschedule_after_threshold' => 'nullable|boolean',
                    'portal_settings.reschedule_threshold_hours' => 'nullable|integer|min:0|max:720',
                    'portal_settings.reschedule_fee_type' => 'nullable|in:percentage,amount',
                    'portal_settings.reschedule_fee_percentage' => 'nullable|numeric|min:0|max:100',
                    'portal_settings.reschedule_fee_amount' => 'nullable|numeric|min:0',
                    'portal_settings.allow_vendors_edit_commute_settings' => 'nullable|boolean',
                    'portal_settings.default_commute_minutes' => 'nullable|integer|min:1',
                    'portal_settings.max_commute_minutes' => 'nullable|integer|min:1',
                    'portal_settings.restrict_booking_commute' => 'nullable|boolean',
                    'portal_settings.default_home_commute_minutes' => 'nullable|integer|min:1',
                    'portal_settings.max_home_commute_minutes' => 'nullable|integer|min:1',
                    'portal_settings.restrict_home_commute' => 'nullable|boolean',
                ]);

                $defaultCommute = $validated['portal_settings']['default_commute_minutes'] ?? null;
                $maxCommute = $validated['portal_settings']['max_commute_minutes'] ?? null;
                if ($defaultCommute !== null && $maxCommute !== null && (int) $defaultCommute > (int) $maxCommute) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Default booking-to-booking commute time cannot exceed maximum booking-to-booking commute time.',
                        'errors' => [
                            'portal_settings.default_commute_minutes' => ['Default booking-to-booking commute time cannot exceed maximum booking-to-booking commute time.'],
                        ],
                    ], 422);
                }

                $defaultHomeCommute = $validated['portal_settings']['default_home_commute_minutes'] ?? null;
                $maxHomeCommute = $validated['portal_settings']['max_home_commute_minutes'] ?? null;
                if ($defaultHomeCommute !== null && $maxHomeCommute !== null && (int) $defaultHomeCommute > (int) $maxHomeCommute) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Default home commute time cannot exceed maximum home commute time.',
                        'errors' => [
                            'portal_settings.default_home_commute_minutes' => ['Default home commute time cannot exceed maximum home commute time.'],
                        ],
                    ], 422);
                }

                $settingsService = app(\App\Services\SettingsService::class);
                $setting = $settingsService->set(
                    $orgUuid,   // UUID string (or null for global/super-admin)
                    'portal_settings',
                    $validated['portal_settings'],
                    auth()->user()->uuid
                );

                return response()->json([
                    'success' => true,
                    'message' => 'Portal settings updated successfully.',
                    'data' => [
                        'portal_settings' => $setting->value,
                    ],
                ]);
            }

            // ------------------------------
            // 1. VALIDATION RULES
            // ------------------------------
            $rules = [
                'tour_settings' => 'required|array|min:1',
                'tour_settings.*.area' => 'required|string|max:255',
                'tour_settings.*.type' => 'required|string|max:255',
                'tour_settings.*.charge' => 'required|numeric|min:0',
                'tour_settings.*.discount' => 'nullable|numeric|min:0',
                'tour_settings.*.is_percentage' => 'nullable|boolean',
                'tour_settings.*.status' => 'nullable|boolean',
                'tour_settings.*.sort_order' => 'nullable|integer',
            ];

            $messages = [
                'tour_settings.required' => 'Tour settings are required.',
                'tour_settings.*.area.required' => 'Area is required for each tour setting.',
                'tour_settings.*.type.required' => 'Type is required for each tour setting.',
                'tour_settings.*.charge.required' => 'Charge is required for each tour setting.',
                'tour_settings.*.charge.numeric' => 'Charge must be a number.',
                'tour_settings.*.discount.numeric' => 'Discount must be a number.',
                'tour_settings.*.is_percentage.boolean' => 'Is Percentage must be true or false.',
                'tour_settings.*.status.boolean' => 'Status must be true or false.',
            ];

            $validated = $request->validate($rules, $messages);

            // ------------------------------
            // 2. CREATE TOUR SETTINGS
            // ------------------------------
            $createdTourSettings = [];
            $maxSortQuery = GlobalTourSetting::query();
            if ($orgId === null) {
                $maxSortQuery->whereNull('organization_id');
            } else {
                $maxSortQuery->where('organization_id', $orgId);
            }
            $currentMax = (int) ($maxSortQuery->max('sort_order') ?? 0);

            foreach ($validated['tour_settings'] as $item) {
                $currentMax++;
                $sortOrder = (isset($item['sort_order']) && (int) $item['sort_order'] > 0) ? (int) $item['sort_order'] : $currentMax;
                $record = GlobalTourSetting::create([
                    'uuid' => (string) \Str::uuid(),
                    'area' => $item['area'],
                    'type' => $item['type'],
                    'charge' => $item['charge'],
                    'discount' => $item['discount'] ?? 0,
                    'is_percentage' => $item['is_percentage'] ?? false,
                    'status' => $item['status'] ?? true,
                    'sort_order' => $sortOrder,
                    'organization_id' => $orgId,
                ]);
                $createdTourSettings[] = $record;
            }

            // ------------------------------
            // 3. RESPONSE
            // ------------------------------
            return response()->json([
                'success' => true,
                'message' => 'Tour settings created successfully.',
                'data' => [
                    'tour_settings' => $createdTourSettings,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function updateGlobalSettings(Request $request, $uuid = null)
    {
        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;

            if ($request->has('tour_settings')) {
                // Bulk update logic
                $rules = [
                    'tour_settings' => 'required|array|min:1',
                    'tour_settings.*.uuid' => 'required|uuid',
                    'tour_settings.*.area' => 'required|string|max:255',
                    'tour_settings.*.type' => 'required|string|max:255',
                    'tour_settings.*.charge' => 'required|numeric|min:0',
                    'tour_settings.*.discount' => 'nullable|numeric|min:0',
                    'tour_settings.*.is_percentage' => 'nullable|boolean',
                    'tour_settings.*.status' => 'nullable|boolean',
                ];

                $validated = $request->validate($rules);

                $updatedTourSettings = [];
                foreach ($validated['tour_settings'] as $item) {
                    $query = GlobalTourSetting::where('uuid', $item['uuid']);
                    if ($orgId === null) {
                        $query->whereNull('organization_id');
                    } else {
                        $query->where('organization_id', $orgId);
                    }
                    $record = $query->first();
                    if (!$record) {
                        return response()->json([
                            'success' => false,
                            'message' => "Tour setting with UUID {$item['uuid']} not found.",
                        ], 404);
                    }

                    $record->update([
                        'area' => $item['area'],
                        'type' => $item['type'],
                        'charge' => $item['charge'],
                        'discount' => $item['discount'] ?? 0,
                        'is_percentage' => $item['is_percentage'] ?? false,
                        'status' => $item['status'] ?? true,
                    ]);

                    $updatedTourSettings[] = $record;
                }

                return response()->json([
                    'success' => true,
                    'message' => 'Tour settings updated successfully.',
                    'data' => [
                        'tour_settings' => $updatedTourSettings,
                    ],
                ]);
            }

            // Single-item update logic
            $itemUuid = $uuid ?: $request->input('uuid');
            if (!$itemUuid) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tour setting UUID is required.',
                ], 400);
            }

            $rules = [
                'area' => 'required|string|max:255',
                'type' => 'required|string|max:255',
                'charge' => 'required|numeric|min:0',
                'discount' => 'nullable|numeric|min:0',
                'is_percentage' => 'nullable|boolean',
                'status' => 'nullable|boolean',
            ];

            $validated = $request->validate($rules);

            $query = GlobalTourSetting::where('uuid', $itemUuid);
            if ($orgId === null) {
                $query->whereNull('organization_id');
            } else {
                $query->where('organization_id', $orgId);
            }
            $record = $query->first();
            if (!$record) {
                return response()->json([
                    'success' => false,
                    'message' => "Tour setting with UUID {$itemUuid} not found.",
                ], 404);
            }

            $record->update([
                'area' => $validated['area'],
                'type' => $validated['type'],
                'charge' => $validated['charge'],
                'discount' => $validated['discount'] ?? 0,
                'is_percentage' => $validated['is_percentage'] ?? false,
                'status' => $validated['status'] ?? true,
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Tour setting updated successfully.',
                'data' => [
                    'tour_settings' => [$record],
                    'tour_setting' => $record,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }


    public function deleteGlobalTourSetting($uuid)
    {
        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = GlobalTourSetting::where('uuid', $uuid);
            if ($orgId === null) {
                $query->whereNull('organization_id');
            } else {
                $query->where('organization_id', $orgId);
            }
            $deleted = $query->delete();

            return response()->json([
                'success' => (bool) $deleted,
                'message' => $deleted ? 'Tour setting deleted successfully.' : 'Tour setting not found.',
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getAllGlobalTourSettings()
    {
        try {
            $user = auth()->user();
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;

            $tourQuery = GlobalTourSetting::query()->orderBy('sort_order')->orderBy('id');
            if ($orgId === null) {
                $tourQuery->whereNull('organization_id');
            } else {
                $tourQuery->where('organization_id', $orgId);
            }

            if ($user instanceof Vendor) {
                // Redact sensitive pricing fields and only return operational fields for active settings
                $tourSettings = $tourQuery->where('status', true)
                    ->get(['uuid', 'area', 'type', 'status', 'sort_order']);
            } else {
                $tourSettings = $tourQuery->get();
            }

            if ($tourSettings->isEmpty() && $orgId) {
                // Clone global default settings for this organization
                $globalSettings = GlobalTourSetting::whereNull('organization_id')->orderBy('sort_order')->orderBy('id')->get();
                foreach ($globalSettings as $global) {
                    $newSetting = $global->replicate();
                    $newSetting->organization_id = $orgId;
                    $newSetting->uuid = (string) \Str::uuid();
                    $newSetting->save();
                }

                // Refetch
                $tourQuery = GlobalTourSetting::query()->where('organization_id', $orgId)->orderBy('sort_order')->orderBy('id');
                if ($user instanceof Vendor) {
                    $tourSettings = $tourQuery->where('status', true)
                        ->get(['uuid', 'area', 'type', 'status', 'sort_order']);
                } else {
                    $tourSettings = $tourQuery->get();
                }
            }

            // Retrieve portal settings (SettingsService uses UUID; GlobalTourSetting uses integer PK)
            $orgUuid = $orgId ? \App\Models\Organization::where('id', $orgId)->value('uuid') : null;
            $portalSettings = null;
            try {
                $portalSettings = app(\App\Services\SettingsService::class)->get($orgUuid, 'portal_settings');
            } catch (\Throwable $e) {
                // Fallback structure if not seeded
                $portalSettings = [
                    'show_org_details_on_empty_schedule' => false,
                    'disable_next_day_booking' => false,
                    'booking_cutoff_time' => '17:00',
                    'allow_print_request' => true,
                    'allow_booking_through_lunch' => false,
                    'cancellation_threshold_hours' => 24,
                    'cancellation_fee_percentage' => 25.00,
                    'allow_cancel_after_threshold' => true,
                ];
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'tour_settings' => $tourSettings,
                    'portal_settings' => $portalSettings,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getOneGlobalTourSetting($uuid)
    {
        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = GlobalTourSetting::where('uuid', $uuid);
            if ($orgId === null) {
                $query->whereNull('organization_id');
            } else {
                $query->where('organization_id', $orgId);
            }
            $tourSetting = $query->first();

            if (!$tourSetting) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tour setting not found.',
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'tour_setting' => $tourSetting,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }







    }

    public function updateStatusGlobalTourSetting(Request $request, $uuid)
    {
        try {
            $rules = [
                'status' => 'required|boolean',
            ];

            $validated = $request->validate($rules);

            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = GlobalTourSetting::where('uuid', $uuid);
            if ($orgId === null) {
                $query->whereNull('organization_id');
            } else {
                $query->where('organization_id', $orgId);
            }
            $record = $query->first();
            if (!$record) {
                return response()->json([
                    'success' => false,
                    'message' => "Tour setting with UUID {$uuid} not found.",
                ], 404);
            }

            $record->update([
                'status' => $validated['status'],
            ]);

            return response()->json([
                'success' => true,
                'message' => 'Global tour setting status updated successfully.',
                'data' => [
                    'tour_setting' => $record,
                ],
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getTourSettingsByVendor(Request $request): JsonResponse
    {
        $validated = $request->validate([
            'vendor_uuid' => 'required|uuid|exists:vendors,uuid',
        ]);

        Log::info('Fetching tour settings for vendor: ' . $validated['vendor_uuid']);
        try {
            $vendor = Vendor::where('uuid', $validated['vendor_uuid'])->firstOrFail();

            $orderIdsFromServices = OrderService::where('vendor_id', $vendor->uuid)
                ->pluck('order_id');

            $orderIdsFromSlots = OrderSlot::where('vendor_id', $vendor->id)
                ->pluck('order_id');

            $orderIds = $orderIdsFromServices->concat($orderIdsFromSlots)->unique()->filter()->values();

            $tourIds = Tour::whereIn('order_id', $orderIds)->pluck('id');

            $files = TourFile::whereIn('tour_id', $tourIds)
                ->where('type', 'photo')
                ->where('is_hidden', false)
                ->whereNotNull('file_path')
                ->latest()
                ->get();

            $tourSettings = [
                'media' => $files,
            ];

            return response()->json([
                'success' => true,
                'data' => $tourSettings,
                'message' => 'Tour settings fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 404);
        }
    }


    public function getMatterPortData(Request $request): JsonResponse
    {
        try {
            $user = auth()->user() ?: $request->user();
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $query = Tour::whereHas('links');

            if ($user instanceof Agent) {
                $query->whereHas('orders', function ($q) use ($user) {
                    $q->forAgent($user);
                });
            } elseif ($user instanceof SubAccount) {
                $user->loadMissing(['role']);
                $email = strtolower(trim((string) $user->primary_email));
                $uuid = (string) $user->uuid;
                $canViewAll = method_exists($user, 'canViewAllAgentOrders') && $user->canViewAllAgentOrders();

                $query->whereHas('orders', function ($q) use ($user, $email, $uuid, $canViewAll) {
                    $q->where(function ($sub) use ($user, $email, $uuid, $canViewAll) {
                        $sub->where('co_agents', 'like', '%' . $uuid . '%')
                            ->orWhere('co_agents', 'like', '%' . $email . '%');

                        if ($canViewAll && !empty($user->agent_id)) {
                            $sub->orWhere('agent_id', $user->agent_id);
                        }
                    });
                });
            } elseif ($user instanceof Vendor) {
                $query->whereHas('orders', function ($q) use ($user) {
                    $q->where(function ($sub) use ($user) {
                        $sub->whereHas('slots', function ($sq) use ($user) {
                            $sq->where('vendor_id', $user->id);
                        })->orWhereHas('services', function ($sq) use ($user) {
                            $sq->where('vendor_id', $user->uuid);
                        });
                    });
                });
            } else {
                if ($orgId && !($user?->is_super_admin ?? false)) {
                    $query->whereHas('orders', function ($q) use ($orgId) {
                        $q->where('organization_id', $orgId);
                    });
                }
            }

            // Status filtering (all, active, expiring_soon, expired, inactive)
            $status = $request->query('status', 'all');
            $daysThreshold = (int) $request->query('days_threshold', 30);
            $today = Carbon::today();
            $thresholdDate = Carbon::today()->addDays($daysThreshold);

            if ($status === 'expired') {
                $query->whereHas('links', function ($q) use ($today) {
                    $q->whereNotNull('expiry_date')->where('expiry_date', '<', $today);
                });
            } elseif ($status === 'expiring_soon') {
                $query->whereHas('links', function ($q) use ($today, $thresholdDate) {
                    $q->whereNotNull('expiry_date')
                      ->where('expiry_date', '>=', $today)
                      ->where('expiry_date', '<=', $thresholdDate);
                });
            } elseif ($status === 'active') {
                $query->whereHas('links', function ($q) use ($today) {
                    $q->where(function ($sub) use ($today) {
                        $sub->whereNull('expiry_date')->orWhere('expiry_date', '>=', $today);
                    });
                });
            }

            // Search filter
            $search = $request->query('search');
            if ($search) {
                $query->where(function ($q) use ($search) {
                    $q->whereHas('orders', function ($oq) use ($search) {
                        $oq->where('id', 'like', "%{$search}%")
                           ->orWhere('property_address', 'like', "%{$search}%")
                           ->orWhere('property_location', 'like', "%{$search}%")
                           ->orWhereHas('agent', function ($aq) use ($search) {
                               $aq->where('first_name', 'like', "%{$search}%")
                                  ->orWhere('last_name', 'like', "%{$search}%")
                                  ->orWhere('email', 'like', "%{$search}%");
                           })
                           ->orWhereHas('property', function ($pq) use ($search) {
                               $pq->where('address', 'like', "%{$search}%")
                                  ->orWhere('city', 'like', "%{$search}%");
                           });
                    });
                });
            }

            $tours = $query->with([
                'links', 
                'links.service', 
                'orders', 
                'orders.agent:id,uuid,first_name,last_name,email,primary_phone,agent_discount', 
                'orders.property:id,uuid,address,city,province,country',
                'orders.organization:id,name,uuid',
                'orders.services.service',
                'orders.services.option',
                'orders.areas',
                'renewals.agent:id,uuid,first_name,last_name',
                'renewals.invoice:id,uuid,invoice_number,status,total,subtotal,tax_amount,due_date'
            ])->orderBy('created_at', 'desc')->get();

            // Resolve organization-level or default renewal pricing settings
            $settingsService = app(SettingsService::class);
            $renewalPlans = [
                ['id' => '3_months', 'months' => 3, 'label' => '3 Months', 'price' => 35.00],
                ['id' => '6_months', 'months' => 6, 'label' => '6 Months', 'price' => 60.00],
                ['id' => '12_months', 'months' => 12, 'label' => '1 Year (12 Months)', 'price' => 100.00],
            ];

            try {
                $orgUuid = null;
                if ($orgId) {
                    $org = \App\Models\Organization::find($orgId);
                    $orgUuid = $org?->uuid;
                }
                $tourSettings = $settingsService->get($orgUuid, 'tour_settings');
                if (!empty($tourSettings['matterport_renewal_plans']) && is_array($tourSettings['matterport_renewal_plans'])) {
                    $renewalPlans = $tourSettings['matterport_renewal_plans'];
                }
            } catch (\Throwable $e) {}

            // Map computed status and days remaining to each tour
            $tours->transform(function ($tour) use ($today) {
                $primaryLink = $tour->links->first(function ($l) {
                    return in_array($l->type, ['branded', 'unbranded']) && !empty($l->link);
                }) ?: $tour->links->first();

                $expiryDate = $primaryLink && $primaryLink->expiry_date ? Carbon::parse($primaryLink->expiry_date) : null;
                $daysRemaining = $expiryDate ? (int) $today->diffInDays($expiryDate, false) : null;

                $computedStatus = 'ACTIVE';
                if ($expiryDate) {
                    if ($daysRemaining < 0) {
                        $computedStatus = 'EXPIRED';
                    } elseif ($daysRemaining <= 30) {
                        $computedStatus = 'EXPIRING_SOON';
                    }
                }

                $tour->computed_expiry_date = $expiryDate ? $expiryDate->toDateString() : null;
                $tour->days_remaining = $daysRemaining;
                $tour->hosting_status = $computedStatus;
                $tour->matterport_discount = $tour->orders
                    ? Invoice::resolveMatterportRenewalDiscount($tour->orders, $tour, 100.0)
                    : null;
                return $tour;
            });

            return response()->json([
                'success' => true,
                'data' => $tours,
                'meta' => [
                    'renewal_plans' => $renewalPlans,
                    'total' => $tours->count(),
                ],
                'message' => 'MatterPort data fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Renew Matterport Hosting for a Tour
     */
    public function renewMatterPort(Request $request, $uuid): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'duration_months' => 'nullable|integer|min:1|max:36',
            'duration_days' => 'nullable|integer|min:1|max:1095',
            'plan_id' => 'nullable|string',
            'amount' => 'nullable|numeric|min:0',
            'payment_method' => 'required|string|in:manual,stripe,card_on_file,invoice,cash,check',
            'notes' => 'nullable|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        try {
            // Find tour by uuid, order uuid, or tour link uuid
            $tour = Tour::where('uuid', $uuid)->first();
            if (!$tour) {
                $order = Order::where('uuid', $uuid)->first();
                if ($order) {
                    $tour = Tour::where('order_id', $order->id)->first();
                }
            }
            if (!$tour) {
                $link = TourLink::where('uuid', $uuid)->first();
                if ($link) {
                    $tour = $link->tour;
                }
            }

            if (!$tour) {
                return response()->json([
                    'success' => false,
                    'message' => 'Tour not found',
                ], 404);
            }

            $order = $tour->orders;
            $agent = $order ? $order->agent : null;
            $orgId = $order ? $order->organization_id : (app()->bound('current_organization_id') ? app('current_organization_id') : null);

            $user = auth()->user() ?: $request->user();
            if ($user instanceof Agent) {
                $isAllowed = $order && ($order->agent_id === $user->id || str_contains((string) json_encode($order->co_agents), (string) $user->uuid));
                if (!$isAllowed) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized: This tour does not belong to you.',
                    ], 403);
                }
            }

            if ($request->input('payment_method') === 'stripe') {
                $orgForStripe = $orgId ? Organization::find($orgId) : null;
                if (!StripeResolverService::isUsingOwnStripe($orgForStripe)) {
                    return (new \App\Exceptions\OrganizationStripeNotConfiguredException())->render($request);
                }
            } elseif ($user instanceof SubAccount) {
                $isAllowed = $order && (
                    str_contains((string) json_encode($order->co_agents), (string) $user->uuid) ||
                    str_contains((string) json_encode($order->co_agents), (string) $user->primary_email) ||
                    (method_exists($user, 'canViewAllAgentOrders') && $user->canViewAllAgentOrders() && !empty($user->agent_id) && $order->agent_id === $user->agent_id)
                );
                if (!$isAllowed) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unauthorized: You do not have access to renew this tour.',
                    ], 403);
                }
            }

            $durationDays = $request->input('duration_days');
            $durationMonths = $request->input('duration_months');
            if (!$durationDays && !$durationMonths) {
                $durationMonths = 6;
            }

            $amount = (float) $request->input('amount', 60.00);
            $paymentMethod = $request->input('payment_method', 'manual');
            $notes = $request->input('notes', '');

            // Calculate new expiry date
            $links = $tour->links()->whereIn('type', ['branded', 'unbranded'])->get();
            if ($links->isEmpty()) {
                $links = $tour->links;
            }

            $firstLink = $links->first();
            $currentExpiry = $firstLink && $firstLink->expiry_date ? Carbon::parse($firstLink->expiry_date) : null;
            
            // If active / future, add days onto current expiry; if expired, add days starting from today
            $baseDate = ($currentExpiry && $currentExpiry->isFuture()) ? $currentExpiry : Carbon::today();
            if ($durationDays) {
                $newExpiryDate = (clone $baseDate)->addDays((int) $durationDays);
                $durationMonths = (int) ceil($durationDays / 30);
                $periodLabel = "{$durationDays} Days";
            } else {
                $newExpiryDate = (clone $baseDate)->addMonths((int) $durationMonths);
                $periodLabel = "{$durationMonths} Months";
            }

            // Only mark as paid immediately if manual, cash, check, or card on file
            $isPaid = in_array($paymentMethod, ['manual', 'card_on_file', 'cash', 'check']);

            // Update all tour links and unhide them ONLY if already paid
            if ($isPaid) {
                foreach ($links as $l) {
                    $l->update([
                        'expiry_date' => $newExpiryDate,
                        'is_hidden' => false,
                    ]);
                }
            }

            // 1. Check for existing pending renewal or unpaid renewal invoice to update in place
            $existingRenewal = MatterportRenewal::where('tour_id', $tour->id)
                ->where('payment_status', '!=', 'PAID')
                ->latest()
                ->first();

            $existingInvoice = null;
            if ($existingRenewal && $existingRenewal->invoice_id) {
                $existingInvoice = Invoice::where('id', $existingRenewal->invoice_id)
                    ->where('status', '!=', 'paid')
                    ->first();
            }

            if (!$existingInvoice && $order) {
                $existingInvoice = Invoice::where('order_id', $order->id)
                    ->where('status', '!=', 'paid')
                    ->where('notes', 'like', '%3D Tour Hosting Renewal%')
                    ->latest()
                    ->first();
            }

            // Create or update Invoice record
            $invoice = null;
            if ($order && $agent) {
                $province = $agent->headquarter_province ?? $order->property->province ?? 'BC';
                $taxCalc = \App\Http\Controllers\Api\InvoiceController::calculateLineItemTax($province, $amount, true, false);

                $invoiceData = [
                    'organization_id' => $orgId,
                    'order_id' => $order->id,
                    'agent_id' => $agent->id,
                    'status' => $isPaid ? 'paid' : 'issued',
                    'subtotal' => $amount,
                    'tax_rate' => $amount > 0 ? round(($taxCalc['total_tax_amount'] / $amount) * 100, 2) : 5.0,
                    'tax_amount' => $taxCalc['total_tax_amount'],
                    'tax_details' => [
                        'GST' => ['rate' => 5.0, 'amount' => round($taxCalc['gst_amount'], 2)],
                    ],
                    'total' => $amount + $taxCalc['total_tax_amount'],
                    'paid_amount' => $isPaid ? ($amount + $taxCalc['total_tax_amount']) : 0,
                    'currency' => 'cad',
                    'due_date' => $newExpiryDate,
                    'paid_at' => $isPaid ? now() : null,
                    'notes' => "3D Tour Hosting Renewal ({$periodLabel})" . ($notes ? " - {$notes}" : ""),
                    'agent_type' => 'primary',
                ];

                if ($existingInvoice) {
                    $existingInvoice->update($invoiceData);
                    $invoice = $existingInvoice;

                    // Update existing base renewal line item
                    $item = $invoice->items()->where('is_extra', false)->first() ?? $invoice->items()->first();
                    $propertyAddress = $order->property_address ?? ($order->property ? $order->property->address : '');
                    if ($item) {
                        $item->update([
                            'description' => "3D Tour / Matterport Hosting Renewal ({$periodLabel}) for {$propertyAddress}",
                            'quantity' => 1,
                            'unit_price' => $amount,
                            'amount' => $amount,
                            'is_extra' => false,
                            'gst_enabled' => true,
                            'pst_enabled' => false,
                            'tax_amount' => $taxCalc['total_tax_amount'],
                            'gst_amount' => $taxCalc['gst_amount'],
                        ]);
                    } else {
                        $invoice->items()->create([
                            'description' => "3D Tour / Matterport Hosting Renewal ({$periodLabel}) for {$propertyAddress}",
                            'quantity' => 1,
                            'unit_price' => $amount,
                            'amount' => $amount,
                            'is_extra' => false,
                            'gst_enabled' => true,
                            'pst_enabled' => false,
                            'tax_amount' => $taxCalc['total_tax_amount'],
                            'gst_amount' => $taxCalc['gst_amount'],
                        ]);
                    }
                } else {
                    $invoiceData['issued_at'] = now();
                    $invoice = Invoice::create($invoiceData);

                    $propertyAddress = $order->property_address ?? ($order->property ? $order->property->address : '');
                    $invoice->items()->create([
                        'description' => "3D Tour / Matterport Hosting Renewal ({$periodLabel}) for {$propertyAddress}",
                        'quantity' => 1,
                        'unit_price' => $amount,
                        'amount' => $amount,
                        'is_extra' => false,
                        'gst_enabled' => true,
                        'pst_enabled' => false,
                        'tax_amount' => $taxCalc['total_tax_amount'],
                        'gst_amount' => $taxCalc['gst_amount'],
                    ]);
                }

                Invoice::syncMatterportRenewalDiscount($invoice, $order, $tour, $amount);
                $invoice->recalculateTotals();
                $invoice->refresh();

                if ($isPaid) {
                    $invoice->update([
                        'paid_amount' => $invoice->total,
                        'status' => 'paid',
                        'paid_at' => now(),
                    ]);
                }
            }

            // Create Stripe Checkout Session if payment_method is stripe
            $checkoutUrl = null;
            if ($paymentMethod === 'stripe' && $invoice && $order && $agent) {
                try {
                    $organization = $orgId ? Organization::find($orgId) : null;
                    $stripe = StripeResolverService::clientForOrganization($organization);

                    $agentDomain = app(\App\Services\EmailDispatchService::class)->resolvePortalBaseUrl('agent', $organization);

                    $returnUrl = $request->input('return_url');
                    if (!empty($returnUrl)) {
                        $connector = str_contains($returnUrl, '?') ? '&' : '?';
                        $successUrl = $returnUrl . "{$connector}renewed=success&session_id={CHECKOUT_SESSION_ID}";
                        $cancelUrl = $returnUrl . "{$connector}renewed=cancelled";
                    } else {
                        $successUrl = $agentDomain . "/dashboard/matterport?renewed=success&session_id={CHECKOUT_SESSION_ID}";
                        $cancelUrl = $agentDomain . "/dashboard/matterport?renewed=cancelled";
                    }

                    $metadata = [
                        'agent_uuid' => $agent->uuid,
                        'organization_id' => $organization ? (string) $organization->id : '',
                        'order_id' => (string) $order->id,
                        'invoice_uuid' => $invoice->uuid,
                        'invoice_number' => (string) ($invoice->invoice_number ?? ''),
                        'tax_amount' => (string) ($invoice->tax_amount ?? ''),
                        'amount' => (string) $invoice->total,
                        'currency' => 'cad',
                        'payment_type' => 'full',
                    ];

                    $checkoutPayload = [
                        'payment_method_types' => ['card'],
                        'line_items' => [[
                            'price_data' => [
                                'currency' => 'cad',
                                'product_data' => [
                                    'name' => "3D Tour / Matterport Hosting Renewal ({$periodLabel})",
                                ],
                                'unit_amount' => intval(round($invoice->total * 100)),
                            ],
                            'quantity' => 1,
                        ]],
                        'mode' => 'payment',
                        'success_url' => $successUrl,
                        'cancel_url' => $cancelUrl,
                        'invoice_creation' => ['enabled' => true],
                        'metadata' => $metadata,
                        'payment_intent_data' => [
                            'metadata' => $metadata,
                        ],
                    ];

                    $checkoutUrl = DB::transaction(function () use ($order, $invoice, $stripe, $checkoutPayload) {
                        $lockedOrder = Order::whereKey($order->id)->lockForUpdate()->first();
                        $currentInvoice = $invoice->fresh();
                        if (!$lockedOrder || $lockedOrder->order_status === 'Cancelled' || !$currentInvoice || $currentInvoice->isBlockedByCancellation()) {
                            return null;
                        }

                        return $stripe->checkout->sessions->create($checkoutPayload)->url;
                    });
                } catch (\Throwable $stripeErr) {
                    Log::error('Failed to create Stripe checkout session in renewMatterPort: ' . $stripeErr->getMessage());
                }
            }

            // Record or update renewal audit entry
            $user = auth()->user();
            if ($existingRenewal) {
                $existingRenewal->update([
                    'tour_link_id' => $firstLink ? $firstLink->id : $existingRenewal->tour_link_id,
                    'agent_id' => $agent ? $agent->id : $existingRenewal->agent_id,
                    'organization_id' => $orgId ?? $existingRenewal->organization_id,
                    'invoice_id' => $invoice ? $invoice->id : $existingRenewal->invoice_id,
                    'previous_expiry_date' => $currentExpiry ? $currentExpiry->toDateString() : $existingRenewal->previous_expiry_date,
                    'new_expiry_date' => $newExpiryDate->toDateString(),
                    'duration_months' => $durationMonths,
                    'amount' => $invoice ? (float) $invoice->subtotal : $amount,
                    'payment_status' => $isPaid ? 'PAID' : 'PENDING',
                    'payment_method' => $paymentMethod,
                    'notes' => $notes ?: $existingRenewal->notes,
                ]);
                $renewal = $existingRenewal;
            } else {
                $renewal = MatterportRenewal::create([
                    'tour_id' => $tour->id,
                    'tour_link_id' => $firstLink ? $firstLink->id : null,
                    'agent_id' => $agent ? $agent->id : null,
                    'organization_id' => $orgId,
                    'invoice_id' => $invoice ? $invoice->id : null,
                    'previous_expiry_date' => $currentExpiry ? $currentExpiry->toDateString() : null,
                    'new_expiry_date' => $newExpiryDate->toDateString(),
                    'duration_months' => $durationMonths,
                    'amount' => $invoice ? (float) $invoice->subtotal : $amount,
                    'payment_status' => $isPaid ? 'PAID' : 'PENDING',
                    'payment_method' => $paymentMethod,
                    'renewed_by_type' => $user ? ($user->role ? $user->role->name : 'admin') : 'admin',
                    'renewed_by_id' => $user ? $user->id : null,
                    'notes' => $notes,
                ]);
            }

            // Dispatch confirmation email if already paid
            if ($isPaid && !$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                try {
                    $propertyAddress = $order ? ($order->property_address ?? ($order->property ? $order->property->address : 'Property')) : 'Property';
                    $agentName = $agent ? trim($agent->first_name . ' ' . $agent->last_name) : 'Agent';
                    app(EmailDispatchService::class)->dispatch('matterport_renewed', $tour, [
                        'data' => [
                            'propertyAddress' => $propertyAddress,
                            'newExpiryDate' => $newExpiryDate->format('M d, Y'),
                            'durationMonths' => $durationMonths,
                            'amount' => $amount,
                            'agentName' => $agentName,
                        ],
                    ]);
                } catch (\Throwable $e) {
                    Log::warning('Failed to dispatch matterport_renewed email: ' . $e->getMessage());
                }
            }

            $successMsg = $isPaid 
                ? "Matterport hosting successfully renewed until {$newExpiryDate->format('M d, Y')}."
                : ($checkoutUrl ? "Redirecting to Stripe checkout..." : "Renewal invoice created successfully. Hosting will be renewed upon payment.");

            return response()->json([
                'success' => true,
                'message' => $successMsg,
                'data' => [
                    'new_expiry_date' => $isPaid ? $newExpiryDate->toDateString() : ($currentExpiry ? $currentExpiry->toDateString() : null),
                    'pending_expiry_date' => $newExpiryDate->toDateString(),
                    'is_paid' => $isPaid,
                    'duration_months' => $durationMonths,
                    'duration_days' => $durationDays,
                    'renewal' => $renewal,
                    'invoice' => $invoice,
                    'checkout_url' => $checkoutUrl,
                ],
                'checkout_url' => $checkoutUrl,
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to renew Matterport: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually trigger renewal reminder email
     */
    public function sendRenewalReminder(Request $request, $uuid): JsonResponse
    {
        try {
            $tour = Tour::where('uuid', $uuid)->first();
            if (!$tour) {
                $order = Order::where('uuid', $uuid)->first();
                if ($order) {
                    $tour = Tour::where('order_id', $order->id)->first();
                }
            }
            if (!$tour) {
                return response()->json(['success' => false, 'message' => 'Tour not found'], 404);
            }

            $user = auth()->user() ?: $request->user();
            if ($user instanceof Agent || $user instanceof SubAccount) {
                return response()->json(['success' => false, 'message' => 'Unauthorized action.'], 403);
            }

            $order = $tour->orders;
            $org = $order ? $order->organization : null;
            $agent = $order ? $order->agent : null;
            $primaryLink = $tour->links->first(function ($l) {
                return in_array($l->type, ['branded', 'unbranded']) && !empty($l->link);
            }) ?: $tour->links->first();
            $expiryDate = $primaryLink && $primaryLink->expiry_date ? Carbon::parse($primaryLink->expiry_date) : Carbon::today()->addDays(30);
            $daysRemaining = Carbon::today()->diffInDays($expiryDate, false);

            $propertyAddress = $order ? ($order->property_address ?? ($order->property ? $order->property->address : 'Property')) : 'Property';
            $agentName = $agent ? trim($agent->first_name . ' ' . $agent->last_name) : 'Agent';

            // Resolve Agent Portal Base URL (Whitelabel vs Default Agent Domain)
            $agentDomain = app(\App\Services\EmailDispatchService::class)->resolvePortalBaseUrl('agent', $org);
            $renewalUrl = $agentDomain . '/dashboard/matterport?tour=' . ($tour->uuid ?? '');

            $formattedExpiryDate = $expiryDate->format('M d, Y');
            $remainingDays = max(0, $daysRemaining);

            $isExpired = $daysRemaining < 0;
            $eventType = $isExpired ? 'matterport_expired' : 'matterport_expiry_reminder';

            // 1. Dispatch email notification to Agent (and Admin if configured)
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                app(EmailDispatchService::class)->dispatch($eventType, $tour, [
                    'data' => [
                        'propertyAddress' => $propertyAddress,
                        'property_address' => $propertyAddress,
                        'expiryDate' => $formattedExpiryDate,
                        'expiry_date' => $formattedExpiryDate,
                        'daysRemaining' => $remainingDays,
                        'days_remaining' => $remainingDays,
                        'agentName' => $agentName,
                        'agent_name' => $agentName,
                        'renewalUrl' => $renewalUrl,
                        'renewal_url' => $renewalUrl,
                    ],
                ]);
            }

            // 2. Create in-portal notification for the agent if linked
            if ($agent && $agent->uuid) {
                try {
                    $currentUser = auth()->user();
                    $creatorName = $currentUser ? trim($currentUser->first_name . ' ' . $currentUser->last_name) : 'Admin';
                    $notifDesc = $isExpired
                        ? "Notice: Matterport 3D Tour hosting for '{$propertyAddress}' expired on {$formattedExpiryDate}"
                        : "Reminder: Matterport 3D Tour hosting for '{$propertyAddress}' expires on {$formattedExpiryDate} ({$remainingDays} days remaining)";

                    Notification::create([
                        'uuid' => (string) Str::uuid(),
                        'organization_id' => $tour->organization_id ?? ($order ? $order->organization_id : null),
                        'source' => 'Tour',
                        'source_id' => $tour->uuid,
                        'type' => $eventType,
                        'description' => $notifDesc,
                        'diff_data' => [],
                        'meta_data' => [
                            'order_id' => $order?->id,
                            'order_uuid' => $order?->uuid,
                            'tour_uuid' => $tour->uuid,
                            'property_address' => $propertyAddress,
                            'expiry_date' => $formattedExpiryDate,
                            'days_remaining' => $remainingDays,
                            'renewal_url' => $renewalUrl,
                        ],
                        'agent_uuid' => $agent->uuid,
                        'vendor_uuids' => null,
                        'user_uuid' => null,
                        'role' => 'agent',
                        'created_by_name' => $creatorName ?: 'Admin',
                    ]);
                } catch (\Throwable $notifError) {
                    Log::warning("Failed to create in-portal notification for matterport reminder: " . $notifError->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Renewal reminder sent successfully.',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to send reminder: ' . $e->getMessage(),
            ], 500);
        }
    }


    /**
     * Record a stat for a tour
     */
    public function recordStat(Request $request, $uuid): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'type' => 'required|in:view,media_view',
            'visitor_id' => 'required|string',
            'referrer' => 'nullable|string',
            'media_uuid' => 'required_if:type,media_view|string',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors(),
            ], 422);
        }

        try {
            // Preview check based on referrer path or preview parameter
            $referrer = $request->input('referrer', '');
            $referrerPath = parse_url($referrer, PHP_URL_PATH) ?: '';
            $isPreview = $request->input('preview') === true || 
                         $request->input('preview') === 'true' ||
                         preg_match('/^\/(dashboard|agent|admin)\b/i', $referrerPath);

            if ($isPreview) {
                // Return success but skip writing to database for previews
                return response()->json(['success' => true]);
            }

            $tour = Tour::where('uuid', $uuid)->firstOrFail();
            $date = now()->toDateString();
            $data = $validator->validated();

            if ($data['type'] === 'view') {
                // Upsert daily stats
                TourDailyStat::upsert(
                    [
                        [
                            'tour_id' => $tour->id,
                            'date' => $date,
                            'views' => 1,
                        ]
                    ],
                    ['tour_id', 'date'],
                    [
                        'views' => DB::raw('"tour_daily_stats"."views" + 1'),
                        'updated_at' => now(),
                    ]
                );


                // Track unique visitor
                if (!TourVisitor::where('tour_id', $tour->id)->where('visitor_identifier', $data['visitor_id'])->exists()) {
                    TourVisitor::create([
                        'tour_id' => $tour->id,
                        'visitor_identifier' => $data['visitor_id']
                    ]);
                }

                // Track referrer
                if (!empty($data['referrer'])) {
                    $domain = parse_url($data['referrer'], PHP_URL_HOST);
                    if ($domain) {
                        TourDailyReferrer::upsert(
                            [
                                [
                                    'tour_id' => $tour->id,
                                    'date' => $date,
                                    'referrer_domain' => $domain,
                                    'count' => 1
                                ]
                            ],
                            ['tour_id', 'date', 'referrer_domain'],
                            [
                                'count' => DB::raw('"tour_daily_referrers"."count" + 1'),
                                'updated_at' => now(),
                            ]
                        );

                    }
                }
            } elseif ($data['type'] === 'media_view') {
                // Session-based unique tracking per visitor (expires in 2 hours)
                $cacheKey = "tour_media_view:{$tour->id}:{$data['visitor_id']}:{$data['media_uuid']}";
                if (!Cache::has($cacheKey)) {
                    Cache::put($cacheKey, true, now()->addHours(2));

                    TourDailyMediaStat::upsert(
                        [
                            [
                                'tour_id' => $tour->id,
                                'date' => $date,
                                'media_uuid' => $data['media_uuid'],
                                'views' => 1
                            ]
                        ],
                        ['tour_id', 'date', 'media_uuid'],
                        [
                            'views' => DB::raw('"tour_daily_media_stats"."views" + 1'),
                            'updated_at' => now(),
                        ]
                    );
                }
            }

            return response()->json(['success' => true]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Get analytics stats for a tour
     */
    public function getStats(Request $request, $uuid): JsonResponse
    {
        try {
            $tour = Tour::where('uuid', $uuid)->firstOrFail();

            // Build queries with optional date range
            $startDate = $request->input('start_date');
            $endDate = $request->input('end_date');

            $statsQuery = $tour->dailyStats();
            $mediaStatsQuery = $tour->dailyMediaStats();
            $referrersQuery = $tour->dailyReferrers();

            if ($startDate) {
                $statsQuery->where('date', '>=', $startDate);
                $mediaStatsQuery->where('date', '>=', $startDate);
                $referrersQuery->where('date', '>=', $startDate);
            }
            if ($endDate) {
                $statsQuery->where('date', '<=', $endDate);
                $mediaStatsQuery->where('date', '<=', $endDate);
                $referrersQuery->where('date', '<=', $endDate);
            }

            $totalViews = $statsQuery->sum('views');
            $totalVisitors = $tour->visitors()->count(); // Visitors are total unique, not usually filtered by date range for uniqueness check, but if date range is strictly for activity then we might need to join logs. For simplicity based on requirements, just total visitors.

            // If requirements imply visitors in that range, we'd need a date on visitors. Table has created_at.
            $visitorsQuery = $tour->visitors();
            if ($startDate) {
                $visitorsQuery->where('created_at', '>=', $startDate);
            }
            if ($endDate) {
                $visitorsQuery->where('created_at', '<=', $endDate);
            }
            $rangeVisitors = $visitorsQuery->count();

            $totalPhotoViews = $mediaStatsQuery->sum('views');
            $viewsPerVisitor = $rangeVisitors > 0 ? round($totalPhotoViews / $rangeVisitors, 2) : 0;

            // Traffic Chart Data
            $trafficData = $statsQuery->get(['date', 'views'])->map(fn($item) => [
                'date' => $item->date,
                'views' => $item->views
            ]);

            // Referrers Data
            $referrersData = $referrersQuery->select('referrer_domain', DB::raw('sum(count) as total'))
                ->groupBy('referrer_domain')
                ->orderByDesc('total')
                ->get();

            // Media Stats Data
            $mediaData = $mediaStatsQuery->select('media_uuid', DB::raw('sum(views) as total'))
                ->groupBy('media_uuid')
                ->orderByDesc('total')
                ->get();

            // Enrich media data with file info if possible
            // Assuming media_uuid maps to TourFile or TourSnapshot uuid
            $mediaUuids = $mediaData->pluck('media_uuid');
            $files = TourFile::whereIn('uuid', $mediaUuids)->get()->keyBy('uuid');

            $enrichedMediaData = $mediaData->map(function ($stat) use ($files) {
                $file = $files->get($stat->media_uuid);
                return [
                    'uuid' => $stat->media_uuid,
                    'media_uuid' => $stat->media_uuid,
                    'views' => intval($stat->total),
                    'url' => $file ? url("/api/tours/files/{$file->uuid}/download") : null,
                    'thumbnail_url' => $file ? $file->thumbnail_url : null,
                    'name' => $file ? $file->name : null,
                    'type' => $file ? $file->type : null,
                ];
            });

            return response()->json([
                'success' => true,
                'data' => [
                    'summary' => [
                        'total_views' => $totalViews,
                        'total_visitors' => $rangeVisitors, // Using range visitors for context
                        'total_photo_views' => $totalPhotoViews,
                        'views_per_visitor' => $viewsPerVisitor,
                    ],
                    'charts' => [
                        'traffic' => $trafficData,
                        'referrers' => $referrersData,
                    ],
                    'media' => [
                        'media_stats' => $enrichedMediaData
                    ]
                ]
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function bulkUpdateGlobalSettingsSort(Request $request): JsonResponse
    {
        $validator = \Illuminate\Support\Facades\Validator::make($request->all(), [
            'settings' => 'required|array',
            'settings.*.uuid' => 'required|string|exists:global_tour_settings,uuid',
            'settings.*.sort_order' => 'required|integer',
        ], [
            'settings.required' => 'The settings array is required.',
            'settings.array' => 'The settings must be an array.',
            'settings.*.uuid.required' => 'Each setting must provide a uuid.',
            'settings.*.uuid.exists' => 'One or more of the specified tour settings do not exist.',
            'settings.*.sort_order.required' => 'Each setting must provide a sort_order.',
            'settings.*.sort_order.integer' => 'The sort_order must be a valid integer.',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors()
            ], 422);
        }

        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;

            \Illuminate\Support\Facades\DB::transaction(function () use ($request, $orgId) {
                foreach ($request->settings as $item) {
                    $query = GlobalTourSetting::where('uuid', $item['uuid']);
                    if ($orgId === null) {
                        $query->whereNull('organization_id');
                    } else {
                        $query->where('organization_id', $orgId);
                    }
                    $query->update(['sort_order' => $item['sort_order']]);
                }
            });

            return response()->json([
                'success' => true,
                'message' => 'Tour settings sort order updated successfully.'
            ]);
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::error('Error updating tour settings sort order: ' . $e->getMessage());
            return response()->json([
                'success' => false,
                'message' => 'Failed to update tour settings sort order',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    /**
     * Consolidate duplicate tours for an order so that only one primary tour remains,
     * with all files, links, snapshots, and slideshow settings merged.
     */
    protected function consolidateToursForOrder(int $orderId, ?int $preferredTourId = null): ?Tour
    {
        $existingTours = Tour::where('order_id', $orderId)->orderBy('id', 'asc')->get();
        if ($existingTours->isEmpty()) {
            return null;
        }

        if ($existingTours->count() === 1) {
            return $existingTours->first();
        }

        // Multiple tours exist for this order. Find the primary tour.
        $primaryTour = null;
        if ($preferredTourId) {
            $primaryTour = $existingTours->firstWhere('id', $preferredTourId);
        }
        if (!$primaryTour) {
            // Prefer the tour with the most files, or the first one created
            $primaryTour = $existingTours->sortByDesc(function ($t) {
                return TourFile::where('tour_id', $t->id)->count();
            })->first() ?? $existingTours->first();
        }

        $secondaryTours = $existingTours->filter(function ($t) use ($primaryTour) {
            return $t->id !== $primaryTour->id;
        });

        foreach ($secondaryTours as $secTour) {
            // Re-parent files, links, snapshots
            TourFile::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]);
            TourLink::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]);
            TourSnapshot::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]);

            // Re-parent related stats/logs if any
            try { TourDailyStat::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]); } catch (\Throwable $e) {}
            try { TourVisitor::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]); } catch (\Throwable $e) {}
            try { TourDailyReferrer::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]); } catch (\Throwable $e) {}
            try { TourDailyMediaStat::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]); } catch (\Throwable $e) {}
            try { MatterportRenewal::where('tour_id', $secTour->id)->update(['tour_id' => $primaryTour->id]); } catch (\Throwable $e) {}

            // Merge slideshow configuration
            if (!empty($secTour->slide_show)) {
                $primarySlideShow = is_array($primaryTour->slide_show)
                    ? $primaryTour->slide_show
                    : (is_string($primaryTour->slide_show) ? (json_decode($primaryTour->slide_show, true) ?? []) : []);
                $secSlideShow = is_array($secTour->slide_show)
                    ? $secTour->slide_show
                    : (is_string($secTour->slide_show) ? (json_decode($secTour->slide_show, true) ?? []) : []);

                $filteredSec = array_filter($secSlideShow, function ($v) {
                    return $v !== null && $v !== '';
                });

                $primaryTour->slide_show = array_merge($primarySlideShow, $filteredSec);
            }

            if ($secTour->is_publish) {
                $primaryTour->is_publish = true;
            }

            $primaryTour->save();
            $secTour->delete();
        }

        return $primaryTour;
    }

    /**
     * Redact unpaid/revoked media for non-admin/vendor viewers and attach effective tour settings.
     */
    protected function transformTourForViewer(Tour $tour, bool $isAdminOrVendor = false): Tour
    {
        $order = $tour->relationLoaded('orders') ? $tour->orders : ($tour->order ?? $tour->orders);

        if (!$isAdminOrVendor) {
            $isPaidOrder = $order && ($order->payment_status === 'PAID' || (bool) $order->release_media_before_payment);
            if ($tour->links) {
                $tour->links->transform(function ($link) use ($isPaidOrder, $order) {
                    $isRevoked = false;
                    if ($link->service_id && $order) {
                        $orderService = \App\Models\OrderService::where('order_id', $order->id)
                            ->where('service_id', $link->service_id)
                            ->first();
                        if ($orderService && $orderService->media_access === false) {
                            $isRevoked = true;
                        }
                    }

                    $isPaid = !$isRevoked && ($isPaidOrder || (bool) $link->is_paid);
                    if (!$isPaid) {
                        $link->link = null;
                    }
                    return $link;
                });
            }
            if ($tour->files) {
                $tour->files->transform(function ($file) use ($isPaidOrder) {
                    $isDesignAndPrint = $file->service && (
                        strtolower((string) ($file->service->type ?? '')) === 'design_and_print' ||
                        strtolower((string) ($file->service->category->name ?? '')) === 'print'
                    );
                    $isFloorPlan = ($file->type === 'pdf' && !$isDesignAndPrint) ||
                        ($file->service && (
                            stripos($file->service->name, 'floor plan') !== false ||
                            stripos($file->service->name, 'floorplan') !== false
                        ));
                    $isPaid = ($file->service_id ? $file->is_paid : ($file->is_paid || $isPaidOrder)) || !empty($file->is_complimentary);
                    if (($isFloorPlan || ($isDesignAndPrint && auth()->user() === null)) && !$isPaid) {
                        $file->file_path = null;
                        $file->variants = [];
                        $file->variant_urls = null;
                        $file->download_url = null;
                        $file->url = null;
                    }
                    return $file;
                });
            }
        }

        $settingsService = app(\App\Services\SettingsService::class);
        $agentUuid = $order?->agent?->uuid;
        $orgUuid = $order?->organization?->uuid ?? $order?->agent?->organization?->uuid;
        $tour->effective_tour_appearance = $settingsService->getEffectiveTourAppearance($orgUuid, $agentUuid);
        $tour->effective_tour_settings = $settingsService->getEffectiveTourSettings($orgUuid, $agentUuid);

        return $tour;
    }
}

