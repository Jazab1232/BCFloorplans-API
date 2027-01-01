<?php

namespace App\Http\Controllers\Api;

use App\Models\Order;
use App\Models\Invoice;
use App\Models\Agent;
use App\Models\Vendor;
use App\Models\Service;
use App\Models\Discount;
use App\Models\Property;
use App\Models\OrderSlot;
use App\Models\OrderTotal;
use App\Models\OrderService;
use App\Models\Notification; 
use App\Models\ProductOption;
use App\Models\Package;
use App\Models\FeatureSheet;
use App\Models\PrintRequest;
use App\Models\Tour;
use App\Models\TourFile;
use App\Models\TourLink;
use App\Services\NotificationService;
use App\Services\EmailDispatchService;
use Illuminate\Support\Str;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Arr;
use Carbon\Carbon;
use App\Jobs\SyncOrderCalendarEvents;
use App\Services\PackageDetectionService;
use App\Services\GoogleCalendarService;
use App\Mail\OrderCreated;
use App\Mail\OrderUpdated;

class OrderController extends Controller
{

    public function index(): JsonResponse
    {
        try {
            $user = auth()->user();
            // Check if user is a vendor
            if ($user instanceof \App\Models\Vendor) {
                // Get orders where the vendor is in the slots
                $orders = Order::with([
                    'agent', 
                    'property',
                    'package',
                    'areas', 
                    'slots' => function($query) use ($user) {
                        $query->where('vendor_id', $user->id)
                            ->with(['vendor.addresses']);
                    },
                    'services.service', 
                    'services.option', 
                    'services.vendorPayment',
                    'logs'
                ])->where(function($query) use ($user) {
                    $query->whereHas('slots', function($q) use ($user) {
                        $q->where('vendor_id', $user->id);
                    })->orWhereHas('services', function($q) use ($user) {
                        $q->where('vendor_id', $user->uuid);
                    });
                });
            } 
            // Check if user is an agent
            else if ($user instanceof \App\Models\Agent) {
                $agent = Agent::where('uuid', $user->uuid)->firstOrFail();

                $orders = Order::with([
                    'agent', 
                    'property',
                    'package',
                    'areas', 
                    'slots.vendor.addresses', 
                    'slots.vendor.company',
                    'services.service',
                    'services', 
                    'services.option', 
                    'logs'
                ])->forAgent($agent);
            } 
            // Check if user is a sub-account (co-agent or assistant)
            else if ($user instanceof \App\Models\SubAccount) {
                $user->loadMissing(['role']);
                $email = strtolower(trim($user->primary_email));
                $uuid = (string)$user->uuid;
                $canViewAll = $user->canViewAllAgentOrders();

                $orders = Order::with([
                    'agent', 
                    'property',
                    'package',
                    'areas', 
                    'slots.vendor.addresses', 
                    'slots.vendor.company',
                    'services.service',
                    'services', 
                    'services.option', 
                    'logs'
                ])->where(function($q) use ($user, $email, $uuid, $canViewAll) {
                    $q->where('co_agents', 'like', '%' . $uuid . '%')
                      ->orWhere('co_agents', 'like', '%' . $email . '%');

                    if ($canViewAll && !empty($user->agent_id)) {
                        $q->orWhere('agent_id', $user->agent_id);
                    }
                });
            } 
            // For other user types (admin, etc.)
            else {
                $orders = Order::with([
                    'organization',
                    'agent', 
                    'property',
                    'package',
                    'areas', 
                    'slots.vendor.organization',
                    'slots.vendor.workHours', 
                    'slots.vendor.company', 
                    'slots.vendor.addresses', 
                    'slots.vendor.additionalBreaks', 
                    'services.service', 
                    'services', 
                    'services.option', 
                    'services.vendorPayment',
                    'logs'
                ]);
            }

            $orders = $orders->get()->map(function($order) {
                return $this->filterOrderNotes($order);
            });

            return response()->json([
                'success' => true,
                'data' => $orders,
                'message' => 'Orders fetched successfully',
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    public function show($uuid): JsonResponse
    {
        try {
            $query = Order::with(['agent', 'property', 'package', 'areas', 'services.service', 'services.option', 'services.featureSheet.printRequests', 'slots.vendor.workHours', 'slots.vendor.company', 'slots.vendor.addresses', 'totals', 'logs', 'organization.domains'])->where('uuid', $uuid);
            $user = auth()->user();
            if ($user instanceof Agent) {
                $query->forAgent($user);
            } elseif ($user instanceof \App\Models\SubAccount) {
                $query->where(function ($orders) use ($user) {
                    $orders->where('co_agents', 'like', '%' . $user->uuid . '%');
                    if (filled($user->primary_email)) {
                        $orders->orWhere('co_agents', 'like', '%' . $user->primary_email . '%');
                    }
                    if ($user->canViewAllAgentOrders() && $user->agent_id) {
                        $orders->orWhere('agent_id', $user->agent_id);
                    }
                });
            }
            $order = $query->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Order not found',
                ]);
            }

            $settingsService = app(\App\Services\SettingsService::class);
            $agentUuid = $order->agent?->uuid;
            $orgUuid = $order->organization?->uuid ?? $order->agent?->organization?->uuid;
            $order->effective_tour_appearance = $settingsService->getEffectiveTourAppearance($orgUuid, $agentUuid);
            $order->effective_tour_settings = $settingsService->getEffectiveTourSettings($orgUuid, $agentUuid);

            return response()->json([
                'success' => true,
                'data' => $this->filterOrderNotes($order),
                'message' => 'Order details fetched',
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

        if ($request->has('lock_materials')) {
            $lockVal = $request->input('lock_materials');
            if ($lockVal === 'true' || $lockVal === '1') {
                $request->merge(['lock_materials' => true]);
            } elseif ($lockVal === 'false' || $lockVal === '0') {
                $request->merge(['lock_materials' => false]);
            }
        }
        if ($request->has('split_invoice')) {
            $splitVal = $request->input('split_invoice');
            if ($splitVal === 'true' || $splitVal === '1') {
                $request->merge(['split_invoice' => true]);
            } elseif ($splitVal === 'false' || $splitVal === '0') {
                $request->merge(['split_invoice' => false]);
            }
        }
        if ($request->has('release_media_before_payment')) {
            $releaseMedia = $request->input('release_media_before_payment');
            $request->merge([
                'release_media_before_payment' => filter_var($releaseMedia, FILTER_VALIDATE_BOOLEAN),
            ]);
        }

        if ($request->has('services') && is_array($request->services)) {
            $sanitizedServices = array_map(function ($svc) {
                if (isset($svc['vendor_id']) && ($svc['vendor_id'] === '' || $svc['vendor_id'] === 'all' || $svc['vendor_id'] === 'none')) {
                    $svc['vendor_id'] = null;
                }
                return $svc;
            }, $request->services);
            $request->merge(['services' => $sanitizedServices]);
        }
        if ($request->has('slots') && is_array($request->slots)) {
            $sanitizedSlots = array_map(function ($slot) {
                if (isset($slot['vendor_id']) && ($slot['vendor_id'] === '' || $slot['vendor_id'] === 'all' || $slot['vendor_id'] === 'none')) {
                    $slot['vendor_id'] = null;
                }
                return $slot;
            }, $request->slots);
            $request->merge(['slots' => $sanitizedSlots]);
        }

        $validator = Validator::make($request->all(), [
            'agent_id' => 'required|exists:agents,uuid',
            'property_id' => 'required_without:booking_property.address|nullable|exists:properties,uuid',
            'booking_property' => 'sometimes|array:address,suite,city,province,country,postal_code,listing_price,mls_number,bedrooms,bathrooms,description,square_footage,lot_size,year_constructed,parking_spots,property_type,property_status,heading,latitude,longitude',
            'booking_property.address' => 'required_without:property_id|nullable|string|max:255',
            'booking_property.suite' => 'nullable|string|max:50',
            'booking_property.city' => 'required_without:property_id|nullable|string|max:100',
            'booking_property.province' => 'required_without:property_id|nullable|string|max:50',
            'booking_property.country' => 'required_without:property_id|nullable|string|max:50',
            'booking_property.postal_code' => 'nullable|string|max:20',
            'booking_property.listing_price' => 'nullable|numeric|min:0',
            'booking_property.mls_number' => 'nullable|string|max:100',
            'booking_property.bedrooms' => 'nullable|numeric|min:0',
            'booking_property.bathrooms' => 'nullable|numeric|min:0',
            'booking_property.description' => 'nullable|string',
            'booking_property.square_footage' => 'nullable|integer|min:0',
            'booking_property.lot_size' => 'nullable|string|max:100',
            'booking_property.year_constructed' => 'nullable|integer|min:0',
            'booking_property.parking_spots' => 'nullable|integer|min:0',
            'booking_property.property_type' => 'nullable|string|max:100',
            'booking_property.property_status' => 'nullable|string|max:100',
            'booking_property.heading' => 'nullable|string|max:255',
            'booking_property.latitude' => 'nullable|numeric|between:-90,90',
            'booking_property.longitude' => 'nullable|numeric|between:-180,180',
            'amount' => 'required|numeric',
            'order_status' => 'in:Processing,In Progress,Cancelled,Pending,Completed,On Hold',
            'payment_status' => 'in:PAID,UNPAID,PARTIAL',
            'lock_materials' => 'nullable|boolean',
            'co_agents' => 'nullable|array',
            'co_agents.*.name' => 'required_with:co_agents|string|max:255',
            'co_agents.*.email' => 'required_with:co_agents|email',
            'co_agents.*.number' => 'nullable',
            'co_agents.*.percentage' => 'nullable|numeric',
            'co_agents.*.split' => 'nullable|numeric',
            'co_agents.*.agent_id' => 'nullable',
            'co_agents.*.agent_uuid' => 'nullable',
            'split_invoice' => 'nullable|boolean',
            'release_media_before_payment' => 'nullable|boolean',
            'notes' => 'nullable|array',
            'notes.*.name' => 'nullable|string',
            'notes.*.note' => 'nullable|string',
            'notes.*.date' => 'nullable|string',
            'notes.*.internal' => 'nullable',
            'notes.*.is_internal' => 'nullable',
            'services' => 'required|array',
            'services.*.service_id' => 'required',
            'services.*.option_id' => 'nullable|exists:product_options,uuid',
            'services.*.amount' => 'required|numeric',
            'services.*.custom' => 'nullable|string',
            'services.*.vendor_id' => 'nullable|exists:vendors,uuid',
            'services.*.feature_sheet_id' => 'nullable',
            'services.*.feature_sheet_uuid' => 'nullable|string',
            'discounts' => 'nullable|array',
            'discounts.*.discount_id' => 'required_with:discounts|exists:discounts,uuid',
            'discounts.*.type' => 'required_with:discounts|in:quantity,code,manual',
            'discounts.*.value' => 'required_with:discounts|numeric|min:0',
            'discounts.*.service_id' => 'nullable', // If discount applies to specific service
            'agent_discount' => 'nullable|array',
            'slots' => 'nullable|array',
            'slots.*.service_id' => 'required_with:slots',
            'slots.*.vendor_id' => 'required_with:slots|exists:vendors,uuid',
            'slots.*.show_all_vendors' => 'sometimes|boolean',
            'slots.*.schedule_override' => 'sometimes|boolean',
            'slots.*.recommend_time' => 'sometimes|boolean',
            'slots.*.travel' => 'nullable|string|max:255',
            'slots.*.start_time' => 'required_with:slots|string',
            'slots.*.end_time' => 'required_with:slots|string',
            'slots.*.est_time' => 'nullable',
            'slots.*.distance' => 'nullable',
            'slots.*.km_price' => 'nullable',
            'slots.*.custom_duration' => 'nullable|integer|min:1',
            'slots.*.buffer_minutes' => 'nullable|numeric|min:0',
            'slots.*.date' => 'required_with:slots',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $validator->errors(),
            ], 422);
        }

        $user = $request->user();
        $isAdmin = $user instanceof \App\Models\User;
        $agent = Agent::where('uuid', $request->agent_id)->first();
        if (!$agent || (!$isAdmin
            && !($user instanceof Agent && $user->id === $agent->id)
            && !($user instanceof \App\Models\SubAccount && $user->agent_id === $agent->id))) {
            return response()->json(['success' => false, 'message' => 'You cannot book for this agent.'], 403);
        }

        $propertyInput = $validator->validated()['booking_property'] ?? [];
        $propertyQuery = Property::withoutGlobalScope('organization')->where(function ($query) use ($agent) {
            $query->where('organization_id', $agent->organization_id);
            if ($agent->organization_id !== null) {
                $query->orWhere(function ($legacy) use ($agent) {
                    $legacy->whereNull('organization_id')->where(function ($owned) use ($agent) {
                        $owned->where('agent_id', $agent->id)
                            ->orWhereHas('orders', fn ($orders) => $orders->where('agent_id', $agent->id));
                    });
                });
            }
        });
        $property = $request->filled('property_id')
            ? (clone $propertyQuery)->where('uuid', $request->property_id)->first()
            : null;
        if ($request->filled('property_id') && !$property) {
            return response()->json(['success' => false, 'message' => 'Listing is unavailable for this booking.'], 422);
        }

        // Validate slots against vendor Google Calendar appointments
        if ($request->filled('slots') && is_array($request->slots)) {
            $calendarService = class_exists(\App\Services\GoogleCalendarService::class) ? app(\App\Services\GoogleCalendarService::class) : null;
            if ($calendarService) {
                foreach ($request->slots as $s) {
                    $slotVendor = Vendor::where('uuid', $s['vendor_id'])->first();
                    if (!$slotVendor || !$slotVendor->google_access_token || !$slotVendor->sync_google_calendar) {
                        continue;
                    }

                    $slotDate = $s['date'] ?? null;
                    $slotStart = $s['start_time'] ?? null;
                    $slotEnd = $s['end_time'] ?? null;
                    if (!$slotDate || !$slotStart || !$slotEnd) {
                        continue;
                    }

                    $province = $property?->province ?? $property?->state ?? $propertyInput['province'] ?? 'AB';
                    $propertyTz = GoogleCalendarService::resolveTimezoneFromProvince(
                        $province,
                        $slotVendor->workHours?->timezone ?? 'America/Vancouver'
                    );

                    $slotStartDt = GoogleCalendarService::parseWallClockInTimezone("{$slotDate} {$slotStart}", $propertyTz);
                    $slotEndDt = GoogleCalendarService::parseWallClockInTimezone("{$slotDate} {$slotEnd}", $propertyTz);

                    $cacheKey = "vendor_gcal_events_{$slotVendor->id}_{$slotDate}_{$slotDate}";
                    try {
                        $events = Cache::remember($cacheKey, 60, function () use ($calendarService, $slotVendor, $slotDate, $propertyTz) {
                            $startOfDay = GoogleCalendarService::parseWallClockInTimezone("{$slotDate} 00:00:00", $propertyTz);
                            $endOfDay = GoogleCalendarService::parseWallClockInTimezone("{$slotDate} 23:59:59", $propertyTz);
                            return $calendarService->getEvents(
                                $slotVendor,
                                $startOfDay,
                                $endOfDay,
                                ['include_cancelled' => false]
                            );
                        });

                        $internalVendorEventIds = OrderSlot::where('vendor_id', $slotVendor->id)
                            ->whereDate('date', $slotDate)
                            ->whereNotNull('google_event_id')
                            ->pluck('google_event_id')
                            ->all();

                        foreach ($events as $event) {
                            if (($event['status'] ?? '') === 'cancelled') continue;
                            if (!empty($event['id']) && in_array($event['id'], $internalVendorEventIds, true)) continue;
                            $summary = (string)($event['summary'] ?? '');
                            if (preg_match('/^Order\s*#\d+/i', $summary)) continue;

                            $evStart = Carbon::parse($event['start'])->setTimezone($propertyTz);
                            $evEnd = Carbon::parse($event['end'])->setTimezone($propertyTz);

                            if ($slotStartDt->lt($evEnd) && $slotEndDt->gt($evStart)) {
                                return response()->json([
                                    'success' => false,
                                    'data' => null,
                                    'message' => "The selected time ({$slotStart} - {$slotEnd}) conflicts with an external calendar appointment for {$slotVendor->first_name} {$slotVendor->last_name}.",
                                ], 422);
                            }
                        }
                    } catch (\Exception $e) {
                        Log::warning("Google Calendar validation check skipped due to error: " . $e->getMessage());
                    }
                }
            }
        }

        try {
            DB::beginTransaction();

            $data = $validator->validated();
            
            unset($data['booking_property']);
            if ($property) {
                $property = $propertyQuery->whereKey($property->id)->lockForUpdate()->firstOrFail();
            } else {
                // Serialize new-address matching for bookings within the organization.
                \App\Models\Organization::whereKey($agent->organization_id)->lockForUpdate()->first();
                $property = Property::findForBookingAddress($agent->organization_id, $propertyInput);
            }

            if ($property) {
                $property->fill(\Illuminate\Support\Arr::only($propertyInput, [
                    'listing_price', 'mls_number', 'bedrooms', 'bathrooms', 'description',
                ]));
                if ($property->isDirty()) {
                    $property->save();
                }
            } else {
                $property = Property::create($propertyInput + [
                    'organization_id' => $agent->organization_id,
                    'agent_id' => $agent->id,
                ]);
            }

            $data['agent_id'] = $agent->id;
            $data['property_id'] = $property->id;
            $data['property_address'] = $property->address;
            $data['property_location'] = $property->city . ', ' . $property->province;

            if ($request->filled('co_agents') && is_array($request->co_agents)) {
                $data['co_agents'] = app(\App\Services\CoAgentService::class)->processCoAgents(
                    $request->co_agents,
                    $agent,
                    $property->address ?? null
                );
                if ((int) $property->agent_id === (int) $agent->id) {
                    $existingPropertyCoAgents = $property->co_agents ?? [];
                    $propertyCoAgentEmails = array_unique(array_filter(array_merge(
                        is_array($existingPropertyCoAgents) ? $existingPropertyCoAgents : [],
                        array_column($data['co_agents'], 'email')
                    )));
                    $property->update(['co_agents' => array_values($propertyCoAgentEmails)]);
                }
            } else {
                $data['co_agents'] = $data['co_agents'] ?? null;
            }
            $incomingNotes = $data['notes'] ?? [];
            $user = auth()->user();
            $canManageInternalNotes = $user instanceof \App\Models\User || $user instanceof \App\Models\Vendor;
            if (!$canManageInternalNotes && !empty($incomingNotes)) {
                $incomingNotes = array_map(function ($note) {
                    unset($note['internal']);
                    unset($note['is_internal']);
                    return $note;
                }, array_filter($incomingNotes, function ($note) {
                    $isInternal = (isset($note['internal']) && ($note['internal'] === 'true' || $note['internal'] === true || $note['internal'] === '1' || $note['internal'] === 1)) 
                        || (isset($note['is_internal']) && ($note['is_internal'] === true || $note['is_internal'] === 'true'));
                    return !$isInternal;
                }));
            }
            $data['notes'] = array_values($incomingNotes);
            $data['split_invoice'] = $data['split_invoice'] ?? false;
            $data['lock_materials'] = $data['lock_materials'] ?? true;
            $data['release_media_before_payment'] = $data['release_media_before_payment'] ?? false;

            $meta = [];

            // Save raw discounts snapshot
            if ($request->has('discounts')) {
                $meta['discounts'] = $request->discounts;
            }

            // Save agent discount snapshot (object or array)
            if ($request->has('agent_discount') && !empty($request->agent_discount)) {
                $meta['agent_discount'] = $request->agent_discount;
            } elseif ($agent && !empty($agent->agent_discount)) {
                $meta['agent_discount'] = $agent->agent_discount;
            }

            // Save Floor Plan Areas snapshot
            if ($request->has('floorplan_areas') && !empty($request->floorplan_areas)) {
                $meta['floorplan_areas'] = is_array($request->floorplan_areas)
                    ? array_values(array_filter($request->floorplan_areas))
                    : [$request->floorplan_areas];
            }
            if ($request->has('floorplan_notes') && !empty($request->floorplan_notes)) {
                $meta['floorplan_notes'] = trim((string)$request->floorplan_notes);
            }

            // Note: Package info will be added after package detection
            if (!empty($meta)) {
                $data['meta'] = $meta;
            }
            // Create the order
            $data['organization_id'] = $agent->organization_id;
            $order = Order::create($data);

            // Create order services and calculate initial totals
            $orderServices = [];
            $serviceAmounts = [];
            $totalAmount = 0;

            foreach ($request->services as $service) {
                $serviceInput = $service['service_id'];
                $serviceModel = is_numeric($serviceInput)
                    ? Service::find((int) $serviceInput)
                    : (Str::isUuid($serviceInput) ? Service::where('uuid', $serviceInput)->first() : null);

                if (!$serviceModel) {
                    continue;
                }

                $optionModel = isset($service['option_id']) ? 
                    ProductOption::where('uuid', $service['option_id'])->first() : null;
                $matchedSlot = collect($request->slots ?? [])
                    ->firstWhere('service_id', $service['service_id']); 

                $serviceVendorUuid = null;
                if (!empty($matchedSlot['vendor_id'])) {
                    $serviceVendorUuid = Vendor::where('uuid', $matchedSlot['vendor_id'])->value('uuid');
                } elseif (!empty($service['vendor_id'])) {
                    $serviceVendorUuid = Str::isUuid($service['vendor_id'])
                        ? $service['vendor_id']
                        : Vendor::where('id', $service['vendor_id'])->value('uuid');
                }

                $featureSheetId = null;
                $featureSheetUuid = $service['feature_sheet_uuid'] ?? null;
                if (!empty($service['feature_sheet_id'])) {
                    $featureSheetId = is_numeric($service['feature_sheet_id'])
                        ? (int)$service['feature_sheet_id']
                        : FeatureSheet::where('uuid', $service['feature_sheet_id'])->value('id');
                } elseif ($featureSheetUuid) {
                    $featureSheetId = FeatureSheet::where('uuid', $featureSheetUuid)->value('id');
                }
                if (!$featureSheetUuid && $featureSheetId) {
                    $featureSheetUuid = FeatureSheet::where('id', $featureSheetId)->value('uuid');
                }

                $orderService = OrderService::create([
                    'order_id' => $order->id,
                    'service_id' => $serviceModel->id,
                    'option_id' => $optionModel?->id,
                    'feature_sheet_id' => $featureSheetId,
                    'feature_sheet_uuid' => $featureSheetUuid,
                    'amount' => $service['amount'],
                    'custom' => $service['custom'] ?? null,
                    'add_ons' => !empty($service['add_ons']) ? $service['add_ons'] : null,
                    'vendor_id' => $serviceVendorUuid,
                    'payment_status' => 'UNPAID',
                    'is_completed' => false,
                ]);

                $orderServices[$serviceModel->id] = $orderService;
                $serviceAmounts[$serviceModel->id] = $service['amount'];
                $totalAmount += $service['amount'];

                if (strtolower((string) ($serviceModel->type ?? '')) === 'design_and_print') {
                    try {
                        PrintRequestController::createOrSyncForDesignAndPrintService($order, $orderService, true);
                    } catch (\Throwable $prEx) {
                        Log::warning('Failed creating Design & Print PrintRequest on order store: ' . $prEx->getMessage());
                    }
                }
            }

            // Detect applicable packages
            Log::info('=== PACKAGE DETECTION STARTED ===', [
                'order_id' => $order->id,
                'total_amount' => $totalAmount,
                'service_ids' => array_keys($orderServices),
                'service_names' => collect($orderServices)->map(fn($os) => $os->service->name ?? 'Unknown')->values()->toArray(),
            ]);
            
            $packageDetectionService = app(PackageDetectionService::class);
            $serviceIds = array_keys($orderServices);
            $applicablePackages = $packageDetectionService->detectApplicablePackages($serviceIds, $order->organization_id);
            
            Log::info('Package detection results', [
                'applicable_packages_count' => count($applicablePackages),
                'applicable_packages' => $applicablePackages->map(fn($p) => [
                    'id' => $p->id,
                    'name' => $p->name,
                    'discount' => $p->discount,
                    'status' => $p->status ? 'active' : 'inactive',
                ])->toArray(),
            ]);
            
            $bestPackage = $packageDetectionService->getBestPackage($applicablePackages, $serviceAmounts);
            $packageDiscountAmount = 0;

            // Log package detection results and apply if found
            if ($bestPackage) {
                $packageEligibleAmount = $packageDetectionService->calculateEligiblePackageAmount($bestPackage, $serviceAmounts);
                $packageDiscountAmount = $packageDetectionService->calculatePackageDiscount($bestPackage, $packageEligibleAmount);
                
                Log::info('✅ PACKAGE APPLIED', [
                    'package_id' => $bestPackage->id,
                    'package_name' => $bestPackage->name,
                    'package_discount_percentage' => $bestPackage->discount,
                    'calculated_discount_amount' => $packageDiscountAmount,
                    'package_eligible_amount' => $packageEligibleAmount,
                    'original_total' => $totalAmount,
                    'package_status' => $bestPackage->status ? 'active' : 'inactive',
                ]);
                
                $packageDetectionService->logPackageDetection($serviceIds, $bestPackage);
                
                // Store package ID in order
                $order->update(['package_id' => $bestPackage->id]);
                
                // Also store package info in order meta for additional details (scoped strictly to package services)
                $matchedServiceIds = array_values(array_intersect($serviceIds, $bestPackage->services->pluck('id')->toArray()));
                $packageInfo = $packageDetectionService->getPackageInfo($bestPackage, $matchedServiceIds, $packageDiscountAmount);
                
                $currentMeta = $order->meta ?? [];
                $currentMeta['applied_package'] = $packageInfo;
                $order->update(['meta' => $currentMeta]);
            } else {
                Log::info('❌ NO PACKAGE APPLIED', [
                    'reason' => count($applicablePackages) > 0 ? 'No best package selected' : 'No applicable packages found',
                    'total_packages_checked' => \App\Models\Package::where('status', true)->count(),
                    'service_ids_provided' => $serviceIds,
                    'order_total' => $totalAmount,
                ]);
            }

            // Process discounts
            Log::info('=== DISCOUNT PROCESSING STARTED ===', [
                'has_package' => $bestPackage !== null,
                'manual_discounts_count' => count($data['discounts'] ?? []),
            ]);
            
            $discountDetails = [];
            
            // Check and resolve Agent Discount (if applicable)
            $agentDiscountInput = $request->input('agent_discount') ?? ($agent->agent_discount ?? null);
            $agentDiscount = $this->resolveAgentDiscount($agent, $agentDiscountInput, $totalAmount);

            $currentMeta = $order->meta ?? [];
            if ($bestPackage) {
                $currentMeta['applied_package'] = $packageInfo;
                $order->package_id = $bestPackage->id;
            }
            if ($agentDiscount) {
                $currentMeta['agent_discount'] = array_merge($agentDiscount['data'], [
                    'calculated_discount_amount' => $agentDiscount['discount_value']
                ]);
            }
            if (!empty($data['discounts'])) {
                $currentMeta['discounts'] = $data['discounts'];
            }
            $order->meta = $currentMeta;
            $order->save();

            // Run Per-Service Best Discount recalculation to generate OrderTotals and calculate final amount
            $priceResult = $this->recalculateTotals($order, $data['discounts'] ?? [], $serviceAmounts, $totalAmount);
            $finalAmount = $priceResult['final_amount'] ?? $totalAmount;

            // Validate Twilight slots constraint
            if (!empty($request->slots)) {
                $slotValidationError = $this->validateSlotTimeAndAvailability($request->slots, null, $isAdmin, $property);
                if ($slotValidationError) {
                    if (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                    return $slotValidationError;
                }

                $twilightError = $this->validateTwilightSlots(
                    $request->slots,
                    $property,
                    $request->input('latitude') ? (float)$request->input('latitude') : null,
                    $request->input('longitude') ? (float)$request->input('longitude') : null
                );
                if ($twilightError) {
                    if (DB::transactionLevel() > 0) {
                        DB::rollBack();
                    }
                    return $twilightError;
                }

                // Validate next_booking_slot_only constraint
                $slotsByVendorAndDate = [];
                foreach ($request->slots as $slot) {
                    $slotsByVendorAndDate[$slot['vendor_id']][$slot['date']][] = [
                        'start_time' => Carbon::parse($slot['start_time'])->format('H:i'),
                        'end_time' => Carbon::parse($slot['end_time'])->format('H:i'),
                        'buffer_minutes' => isset($slot['buffer_minutes']) && is_numeric($slot['buffer_minutes'])
                            ? (int)$slot['buffer_minutes']
                            : 0,
                    ];
                }

                foreach ($slotsByVendorAndDate as $vendorUuid => $dates) {
                    $slotVendor = Vendor::where('uuid', $vendorUuid)->first();
                    $vendorSettings = $slotVendor?->settings;

                    if ($vendorSettings && $vendorSettings->next_booking_slot_only) {
                        foreach ($dates as $date => $groupSlots) {
                            [$isValid, $nextAvailableTime] = $this->validateConsecutiveBooking($slotVendor, $date, $groupSlots);
                            
                            if (!$isValid) {
                                if (DB::transactionLevel() > 0) {
                                    DB::rollBack();
                                }
                                return response()->json([
                                    'success' => false,
                                    'message' => "Vendor {$slotVendor->first_name} requires consecutive booking. Next available slot starts at {$nextAvailableTime}.",
                                    'vendor_uuid' => $slotVendor->uuid,
                                    'next_available_time' => $nextAvailableTime
                                ], 422);
                            }
                        }
                    }
                }

                $defaultKmPrice = 0.50;
                $orgUuidForRate = $order->organization_id ? \App\Models\Organization::find($order->organization_id)?->uuid : null;
                if ($orgUuidForRate) {
                    $orgRateSetting = \App\Models\Setting::where('org_id', $orgUuidForRate)->where('key', 'default_travel_rate')->first();
                    if ($orgRateSetting && !is_null($orgRateSetting->value)) {
                        $val = $orgRateSetting->value;
                        $defaultKmPrice = is_array($val) ? (isset($val['rate']) ? (float)$val['rate'] : (isset($val[0]) ? (float)$val[0] : 0.50)) : (float)$val;
                    } else {
                        $globalRateSetting = \App\Models\Setting::whereNull('org_id')->where('key', 'default_travel_rate')->first();
                        if ($globalRateSetting && !is_null($globalRateSetting->value)) {
                            $val = $globalRateSetting->value;
                            $defaultKmPrice = is_array($val) ? (isset($val['rate']) ? (float)$val['rate'] : (isset($val[0]) ? (float)$val[0] : 0.50)) : (float)$val;
                        }
                    }
                }

                // Create order slots
                foreach ($request->slots as $slot) {
                    $slotService = Service::where('uuid', $slot['service_id'])->first();
                    $slotVendor = Vendor::with('settings')->where('uuid', $slot['vendor_id'])->first();

                    if (!$slotService || !$slotVendor) {
                        continue;
                    }

                    $hasOverride = ($isAdmin && !empty($slot['schedule_override']));
                    if (!$hasOverride && !empty($slot['date']) && !empty($slot['start_time']) && !empty($slot['end_time'])) {
                        // Serialize concurrent bookings for the same vendor inside the transaction
                        Vendor::where('id', $slotVendor->id)->lockForUpdate()->first();

                        $slotStartNorm = strlen($slot['start_time']) === 5 ? "{$slot['start_time']}:00" : $slot['start_time'];
                        $slotEndNorm = strlen($slot['end_time']) === 5 ? "{$slot['end_time']}:00" : $slot['end_time'];

                        $conflictingSlot = OrderSlot::where('vendor_id', $slotVendor->id)
                            ->whereDate('date', $slot['date'])
                            ->where('order_id', '!=', $order->id)
                            ->where(function ($q) {
                                $q->whereNull('status')
                                    ->orWhereNotIn('status', ['cancelled', 'Cancelled']);
                            })
                            ->whereHas('order', function ($q) {
                                $q->whereNull('order_status')
                                    ->orWhereNotIn('order_status', ['Cancelled', 'cancelled']);
                            })
                            ->where('start_time', '<', $slotEndNorm)
                            ->where('end_time', '>', $slotStartNorm)
                            ->first();

                        if ($conflictingSlot) {
                            if (DB::transactionLevel() > 0) {
                                DB::rollBack();
                            }
                            return response()->json([
                                'success' => false,
                                'message' => "Selected time slot ({$slotStartNorm} - {$slotEndNorm}) on {$slot['date']} is already booked for {$slotVendor->first_name} {$slotVendor->last_name}.",
                            ], 409);
                        }
                    }
                    
                    $address = '';
                    $location = '';
                    $vendorAddress = $slotVendor->addresses()->where('type', 'start_location')->first();
                    if ($vendorAddress && !empty(trim($vendorAddress->address_line_1))) {
                        $address = $vendorAddress->address_line_1;
                        $location = implode(', ', array_filter([
                            $vendorAddress->city,
                            $vendorAddress->province
                        ]));
                    }

                    $kmPrice = $slot['km_price'] ?? null;
                    if (is_null($kmPrice) || $kmPrice === '') {
                        $vendorSetting = $slotVendor->settings;
                        if ($vendorSetting && !is_null($vendorSetting->payment_per_km)) {
                            $kmPrice = (float)$vendorSetting->payment_per_km;
                        } else {
                            $kmPrice = $defaultKmPrice;
                        }
                    }

                    OrderSlot::create([
                        'order_id' => $order->id,
                        'service_id' => $slotService->id,
                        'vendor_id' => $slotVendor->id,
                        'show_all_vendors' => $slot['show_all_vendors'] ?? true,
                        'schedule_override' => ($isAdmin && !empty($slot['schedule_override'])),
                        'recommend_time' => $slot['recommend_time'] ?? true,
                        'travel' => $slot['travel'] ?? null,
                        'start_time' => $slot['start_time'],
                        'end_time' => $slot['end_time'],
                        'custom_duration' => isset($slot['custom_duration']) && is_numeric($slot['custom_duration']) ? (int)$slot['custom_duration'] : null,
                        'buffer_minutes' => isset($slot['buffer_minutes']) && is_numeric($slot['buffer_minutes']) ? (int)$slot['buffer_minutes'] : 0,
                        'est_time' => $slot['est_time'] ?? null,
                        'distance' => $slot['distance'] ?? null,
                        'km_price' => $kmPrice,
                        'date' => $slot['date'] ?? null,
                        'address' => $address,
                        'location' => $location,
                    ]);
                }
            }
            
            $user = auth()->user();

            // Collect all vendor UUIDs from slots
            $vendorUuids = collect($request->slots ?? [])
                    ->map(fn($slot) => $slot['vendor_id'] ?? null)
                    ->filter() // remove nulls just in case
                    ->unique()
                    ->values()
                    ->toArray();

            
            DB::commit();

            // Auto-generate invoices (Consolidated + Individual)
            try {
                Invoice::generateForOrder($order);
                Invoice::carryOverPendingCancellationFees($order);
            } catch (\Throwable $e) {
                Log::error('Failed to auto-generate invoices for order ' . $order->uuid . ': ' . $e->getMessage());
                // Non-blocking for the order creation response
            }

        // Send email notifications after response is sent (terminating lifecycle) to prevent request timeouts
        app()->terminating(function () use ($order) {
            @ini_set('max_execution_time', '300');
            @set_time_limit(300);
            try {
                $order->load(['agent', 'services.service', 'services.option', 'slots.service', 'slots.vendor']);

                // 1. Dispatch order created event (sent to admin, agent, co-agent)
                app(\App\Services\EmailDispatchService::class)->dispatch('order_created', $order);

                // 2. Dispatch slot booked event for each slot assigned to a vendor (vendor only)
                if ($order->slots && $order->slots->isNotEmpty()) {
                    foreach ($order->slots as $slot) {
                        if ($slot->vendor_id) {
                            app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot, [
                                'allowed_roles' => ['vendor'],
                            ]);
                        }
                    }
                }
            } catch (\Throwable $e) {
                // Log email errors but don't fail the order creation
                Log::error('Failed to send order creation emails via dispatch service', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        });

        // ✅ Google Calendar sync (only if slots exist)
        if (!empty($request->slots)) {
            try {
                SyncOrderCalendarEvents::dispatch($order->id);
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch SyncOrderCalendarEvents job', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => $this->filterOrderNotes($order->load(['services', 'slots', 'totals'])),
            'message' => 'Order created successfully',
        ], 201);
        } catch (\Throwable $e) {
            if (DB::transactionLevel() > 0) {
                DB::rollBack();
            }
            Log::error('Order creation failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);

            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    
    /**
     * Calculate discount value based on type
     */
    private function calculateDiscountValue(float $amount, float $value, string $type): float
    {
        return match($type) {
            'quantity' => $value, // Fixed amount discount
            'code' => $value,    // Fixed amount discount
            'manual' => $amount * ($value / 100), // Percentage discount
            'package' => $value, // Package discount is already calculated
            'agent' => $value,   // Agent discount is already calculated
            default => 0,
        };
    }

    /**
     * Resolve and validate agent discount eligibility for an order
     */
    private function resolveAgentDiscount(?Agent $agent, ?array $agentDiscountInput, float $subtotal): ?array
    {
        $discountData = $agentDiscountInput;
        if (empty($discountData) && $agent && !empty($agent->agent_discount)) {
            $discountData = $agent->agent_discount;
        }

        if (empty($discountData)) {
            return null;
        }

        // Must be active
        $isActive = filter_var($discountData['is_active'] ?? true, FILTER_VALIDATE_BOOLEAN);
        if (!$isActive) {
            return null;
        }

        // Check expiry date
        if (!empty($discountData['expiry_date'])) {
            $expiry = \Carbon\Carbon::parse($discountData['expiry_date'])->endOfDay();
            if ($expiry->isPast()) {
                return null;
            }
        }

        // Check minimum orders if specified
        if (!empty($discountData['minimum_orders']) && (int)$discountData['minimum_orders'] > 0) {
            $orderCount = $agent ? $agent->orders()->count() : 0;
            if ($orderCount < (int)$discountData['minimum_orders']) {
                return null;
            }
        }

        // Check minimum spend if specified
        if (!empty($discountData['minimum_spend']) && (float)$discountData['minimum_spend'] > 0) {
            if ($subtotal < (float)$discountData['minimum_spend']) {
                return null;
            }
        }

        $amount = (float)($discountData['amount'] ?? 0);
        if ($amount <= 0) {
            return null;
        }

        $isPercentage = filter_var($discountData['is_percentage'] ?? true, FILTER_VALIDATE_BOOLEAN);
        $discountValue = $isPercentage ? round($subtotal * ($amount / 100), 2) : min($subtotal, round($amount, 2));

        if ($discountValue <= 0) {
            return null;
        }

        return [
            'name' => $discountData['name'] ?? 'Agent Discount',
            'amount' => $amount,
            'is_percentage' => $isPercentage,
            'discount_value' => $discountValue,
            'data' => $discountData,
        ];
    }


  public function update(Request $request, $uuid)
{
    if ($request->has('lock_materials')) {
        $lockVal = $request->input('lock_materials');
        if ($lockVal === 'true' || $lockVal === '1') {
            $request->merge(['lock_materials' => true]);
        } elseif ($lockVal === 'false' || $lockVal === '0') {
            $request->merge(['lock_materials' => false]);
        }
    }
    if ($request->has('split_invoice')) {
        $splitVal = $request->input('split_invoice');
        if ($splitVal === 'true' || $splitVal === '1') {
            $request->merge(['split_invoice' => true]);
        } elseif ($splitVal === 'false' || $splitVal === '0') {
            $request->merge(['split_invoice' => false]);
        }
    }
    if ($request->has('release_media_before_payment')) {
        $releaseMedia = $request->input('release_media_before_payment');
        $request->merge([
            'release_media_before_payment' => filter_var($releaseMedia, FILTER_VALIDATE_BOOLEAN),
        ]);
    }
    foreach (['notify_agent', 'inform_agent', 'notify_vendor', 'inform_vendor', 'notify_admin', 'inform_admin'] as $notifyKey) {
        if ($request->has($notifyKey)) {
            $request->merge([
                $notifyKey => filter_var($request->input($notifyKey), FILTER_VALIDATE_BOOLEAN),
            ]);
        }
    }

    $validator = Validator::make($request->all(), [
        'agent_id' => 'sometimes|exists:agents,uuid',
        'property_id' => 'sometimes|exists:properties,uuid',
        'amount' => 'sometimes|numeric',
        'order_status' => 'sometimes|in:Processing,In Progress,Cancelled,Pending,Completed,On Hold',
        'accepted_reschedule_fee_cents' => 'sometimes|integer|min:0',
        'payment_status' => 'sometimes|in:PAID,UNPAID,PARTIAL',
        'lock_materials' => 'nullable|boolean',
        'co_agents' => 'nullable|array',
        'co_agents.*.name' => 'required_with:co_agents|string|max:255',
        'co_agents.*.email' => 'required_with:co_agents|email',
        'co_agents.*.number' => 'nullable',
        'co_agents.*.percentage' => 'nullable|numeric',
        'split_invoice' => 'nullable|boolean',
        'release_media_before_payment' => 'nullable|boolean',
        'notes' => 'nullable|array',
        'notes.*.name' => 'nullable|string',
        'notes.*.note' => 'nullable|string',
        'notes.*.date' => 'nullable|string',
        'notes.*.internal' => 'nullable',
        'notes.*.is_internal' => 'nullable',
        'services' => 'sometimes|array',
        'services.*.service_id' => 'required_with:services',
        'services.*.option_id' => 'nullable|exists:product_options,uuid',
        'services.*.amount' => 'required_with:services|numeric',
        'services.*.custom' => 'nullable|string',
        'services.*.vendor_id' => 'nullable|exists:vendors,uuid',
        'services.*.uuid' => 'nullable|uuid',
        'discounts' => 'nullable|array',
        'discounts.*.discount_id' => 'required_with:discounts|exists:discounts,uuid',
        'discounts.*.type' => 'required_with:discounts|in:quantity,code,manual',
        'discounts.*.value' => 'required_with:discounts|numeric|min:0',
        'discounts.*.service_id' => 'nullable',
        'agent_discount' => 'nullable|array',
        'slots' => 'sometimes|nullable|array',
        'slots.*.service_id' => 'required_with:slots',
        'slots.*.vendor_id' => 'required_with:slots|exists:vendors,uuid',
        'slots.*.start_time' => 'required_with:slots|string',
        'slots.*.end_time' => 'required_with:slots|string',
        'slots.*.custom_duration' => 'nullable|numeric|min:15',
        'slots.*.custom_end_time' => 'nullable|string',
        'slots.*.travel' => 'nullable|string|max:255',
        'slots.*.buffer_minutes' => 'nullable|numeric|min:0',
        'slots.*.est_time' => 'nullable',
        'slots.*.distance' => 'nullable',
        'slots.*.km_price' => 'nullable',
        'slots.*.date' => 'required_with:slots',
        'slots.*.uuid' => 'nullable|uuid',
        'areas' => 'sometimes|array',
        'areas.*.uuid' => 'nullable|uuid',
        'areas.*.type' => 'required_with:areas|string|max:20',
        'areas.*.footage' => 'nullable|integer|min:0',
        'areas.*.custom_title' => 'nullable|string|max:255',
        'is_add_service' => 'nullable|boolean',
        'update_invoice' => 'nullable|boolean',
        'notify_agent' => 'nullable|boolean',
        'inform_agent' => 'nullable|boolean',
        'notify_vendor' => 'nullable|boolean',
        'inform_vendor' => 'nullable|boolean',
        'notify_admin' => 'nullable|boolean',
        'inform_admin' => 'nullable|boolean',
    ]);

    if ($validator->fails()) {
        return response()->json([
            'success' => false,
            'data' => null,
            'message' => $validator->errors(),
        ], 422);
    }

    @set_time_limit(300);
    @ini_set('max_execution_time', '300');

    try {
        DB::beginTransaction();
        
        $order = Order::with(['services', 'slots.service', 'slots.vendor', 'totals', 'areas'])
            ->where('uuid', $uuid)
            ->lockForUpdate()
            ->first();

        if (!$order) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Order not found',
            ], 404);
        }

        $authUser = auth()->user();
        if (($authUser instanceof \App\Models\Agent && $authUser->id !== $order->agent_id) ||
            ($authUser instanceof \App\Models\SubAccount && $authUser->agent_id !== $order->agent_id)) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Unauthorized to modify this order',
            ], 403);
        }

        if (!($authUser instanceof \App\Models\User) && $request->filled('agent_id')
            && $request->input('agent_id') !== $order->agent?->uuid) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => 'Only admins can change the agent on an order.'], 403);
        }

        $wasCancelled = $order->order_status === 'Cancelled';
        $isAddingNewService = false;
        if ($request->filled('services') && is_array($request->services)) {
            $existingServiceUuids = $order->services->pluck('uuid')->filter()->all();
            foreach ($request->services as $incomingService) {
                if (!is_array($incomingService)) {
                    continue;
                }
                $incomingUuid = $incomingService['uuid'] ?? null;
                $incomingStatus = strtolower((string) ($incomingService['status'] ?? 'active'));
                if ($incomingStatus !== 'cancelled' && (empty($incomingUuid) || !in_array($incomingUuid, $existingServiceUuids, true))) {
                    $isAddingNewService = true;
                    break;
                }
            }
        }

        if ($request->input('order_status') === 'Cancelled') {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'Use Cancel Order to cancel an order.',
            ], 422);
        }

        if ($wasCancelled && !$isAddingNewService) {
            DB::rollBack();
            return response()->json([
                'success' => false,
                'message' => 'This order is cancelled and cannot be edited. Add a new service to reopen it.',
            ], 422);
        }

        $rescheduleFee = 0.0;
        $rescheduleFeeValue = 0.0;
        $rescheduleFeeType = 'percentage';
        $rescheduledServices = [];
        $rescheduleThresholdHours = 24;
        $isAdminUser = $authUser instanceof \App\Models\User;
        if (($authUser instanceof \App\Models\Agent || $authUser instanceof \App\Models\SubAccount) && $request->filled('services')) {
            $retainedServiceUuids = array_column($request->services, 'uuid');
            if ($order->services->contains(fn ($service) => $service->status !== 'cancelled'
                && !in_array($service->uuid, $retainedServiceUuids, true))) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Use Cancel Service to take a booked service off the order.',
                ], 422);
            }
        }

        if (($authUser instanceof \App\Models\Agent || $authUser instanceof \App\Models\SubAccount) && is_array($request->input('slots'))) {
            $scheduledServiceUuids = array_column($request->slots, 'service_id');
            if ($order->slots->contains(fn ($slot) => $slot->status !== 'cancelled' && $slot->service
                && !in_array($slot->service->uuid, $scheduledServiceUuids, true))) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Use Cancel Service to remove an existing appointment.',
                ], 422);
            }
        }

        if (is_array($request->input('slots')) && !($isAdminUser && $request->boolean('waive_reschedule_fee'))) {
            [$rescheduleFee, $rescheduleFeeValue, $rescheduleError, $rescheduledServices, $rescheduleThresholdHours, $rescheduleFeeType] = $this->quoteRescheduleFee($order, $request->slots, $isAdminUser);
            if ($rescheduleError !== null) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => $rescheduleError], 422);
            }
            $feeCents = (int) round($rescheduleFee * 100);
            if ($feeCents > 0 && (int) $request->input('accepted_reschedule_fee_cents', 0) !== $feeCents) {
                DB::rollBack();
                return response()->json([
                    'success' => false,
                    'message' => 'Confirm the late rescheduling fee before changing the appointment.',
                    'reschedule_fee_cents' => $feeCents,
                    'reschedule_fee_percentage' => $rescheduleFeeType === 'percentage' ? $rescheduleFeeValue : null,
                    'reschedule_fee_type' => $rescheduleFeeType,
                    'reschedule_fee_value' => $rescheduleFeeValue,
                    'reschedule_threshold_hours' => $rescheduleThresholdHours,
                    'rescheduled_services' => $rescheduledServices,
                ], 409);
            }
        }

        // Snapshot active invoice totals & per-service discounts BEFORE mutating order/services/discounts/areas/slots
        $oldInvoiceTotals = $this->getActiveInvoiceTotalsSnapshot($order);
        $oldNotesCount = $this->countNonInternalNotes($order->notes);
        $oldMeta = is_string($order->meta) ? (json_decode($order->meta, true) ?? []) : ($order->meta ?? []);
        $oldLineItemDiscounts = is_array($oldMeta['line_item_discounts'] ?? null) ? $oldMeta['line_item_discounts'] : [];

        // Track all changes for notifications
        $changes = [
            'services_added' => [],
            'services_removed' => [],
            'services_modified' => [],
            'slots_added' => [],
            'slots_removed' => [],
            'slots_modified' => [],
            'price_changed' => false,
            'old_amount' => $oldInvoiceTotals['total'],
            'new_amount' => null,
            'old_subtotal' => $oldInvoiceTotals['subtotal'],
            'new_subtotal' => null,
            'old_tax_amount' => $oldInvoiceTotals['tax_amount'],
            'new_tax_amount' => null,
            'uses_invoice_totals' => $oldInvoiceTotals['has_invoices'],
            'vendor_uuids' => [],
            'package_changed' => false,
            'old_package' => null,
            'new_package' => null,
            'notes_added_count' => 0,
        ];

        

        // Update basic order fields
        $orderData = $this->prepareOrderData($request, $order);
        $mediaSettingsChanged = false;
        if (!empty($orderData)) {
            $order->update($orderData);
            $mediaSettingsChanged = $order->wasChanged('release_media_before_payment') || $order->wasChanged('payment_status');
        }

        // Process services if provided
        if ($request->filled('services')) {
            $serviceResult = $this->processServices($order, $request->services);
            $changes = array_merge($changes, $serviceResult['changes']);
            $serviceAmounts = $serviceResult['amounts'];
            $totalAmount = $serviceResult['total'];
            
            // Get new service IDs and existing package info first
            $packageDetectionService = app(PackageDetectionService::class);
            $newServiceIds = array_keys($serviceResult['services']);
            $existingPackageInfo = $order->meta['applied_package'] ?? null;
            
            // Detect package changes after service modifications
            Log::info('=== PACKAGE RE-EVALUATION STARTED (ORDER UPDATE) ===', [
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'new_service_ids' => $newServiceIds,
                'new_total_amount' => $totalAmount,
                'existing_package' => $existingPackageInfo ? [
                    'package_id' => $existingPackageInfo['package_id'] ?? null,
                    'package_name' => $existingPackageInfo['package_name'] ?? null,
                    'discount_amount' => $existingPackageInfo['package_discount_amount'] ?? null,
                ] : null,
            ]);
            
            $packageEvaluation = $packageDetectionService->evaluatePackageForUpdate($newServiceIds, $existingPackageInfo, $order->organization_id, $serviceAmounts);
            
            Log::info('Package evaluation results', [
                'evaluation_result' => $packageEvaluation,
                'package_changed' => $packageEvaluation['changed'],
                'should_apply_package' => $packageEvaluation['should_apply'],
                'recommended_package' => $packageEvaluation['package'] ? [
                    'id' => $packageEvaluation['package']->id,
                    'name' => $packageEvaluation['package']->name,
                    'discount' => $packageEvaluation['package']->discount,
                ] : null,
            ]);
            
            if ($packageEvaluation['changed']) {
                $changes['package_changed'] = true;
                $changes['old_package'] = $existingPackageInfo['package_name'] ?? null;
                $changes['new_package'] = $packageEvaluation['package']?->name;
                
                Log::info('⚠️ PACKAGE CHANGE DETECTED', [
                    'old_package' => $changes['old_package'],
                    'new_package' => $changes['new_package'],
                    'change_reason' => $packageEvaluation['reason'] ?? 'Not specified',
                ]);
                
                // Update package in database and meta
                if ($packageEvaluation['should_apply']) {
                    $packageEligibleAmount = $packageDetectionService->calculateEligiblePackageAmount(
                        $packageEvaluation['package'],
                        $serviceAmounts
                    );
                    $packageDiscountAmount = $packageDetectionService->calculatePackageDiscount(
                        $packageEvaluation['package'],
                        $packageEligibleAmount
                    );
                    $matchedServiceIds = array_values(array_intersect(
                        $newServiceIds,
                        $packageEvaluation['package']->services->pluck('id')->toArray()
                    ));
                    $packageInfo = $packageDetectionService->getPackageInfo(
                        $packageEvaluation['package'],
                        $matchedServiceIds,
                        $packageDiscountAmount
                    );
                    
                    // Update package_id in order
                    $order->update(['package_id' => $packageEvaluation['package']->id]);
                    
                    $currentMeta = $order->meta ?? [];
                    $currentMeta['applied_package'] = $packageInfo;
                    $order->update(['meta' => $currentMeta]);
                    
                    Log::info('✅ NEW PACKAGE APPLIED (UPDATE)', [
                        'order_uuid' => $order->uuid,
                        'package_id' => $packageEvaluation['package']->id,
                        'package_name' => $packageEvaluation['package']->name,
                        'package_discount_percentage' => $packageEvaluation['package']->discount,
                        'calculated_discount_amount' => $packageDiscountAmount,
                        'package_eligible_amount' => $packageEligibleAmount,
                        'new_total' => $totalAmount,
                    ]);
                } else {
                    // Remove package from order
                    $order->update(['package_id' => null]);
                    
                    $currentMeta = $order->meta ?? [];
                    unset($currentMeta['applied_package']);
                    $order->update(['meta' => $currentMeta]);
                    
                    Log::info('❌ PACKAGE REMOVED (UPDATE)', [
                        'order_uuid' => $order->uuid,
                        'removed_package' => $changes['old_package'],
                        'removal_reason' => $packageEvaluation['reason'] ?? 'Services no longer match package requirements',
                    ]);
                }
            } else {
                Log::info('✅ PACKAGE UNCHANGED (UPDATE)', [
                    'order_uuid' => $order->uuid,
                    'current_package' => $existingPackageInfo['package_name'] ?? 'No package',
                    'services_still_match' => true,
                ]);
            }
        }

        // Process discounts and recalculate totals if needed
        if ($request->filled('discounts') || !empty($changes['services_added']) || !empty($changes['services_removed']) || !empty($changes['services_modified'])) {
            $priceResult = $this->recalculateTotals($order, $request->discounts ?? [], $serviceAmounts ?? [], $totalAmount ?? 0);
            $changes['new_amount'] = $priceResult['final_amount'];
            $changes['price_changed'] = ($changes['old_amount'] != $changes['new_amount']);
        }

        // Process slots if provided
        $deletedSlotIds = [];
        if ($request->has('slots') && is_array($request->input('slots'))) {
            if (!empty($request->slots)) {
                $isAdminUpdate = auth()->user() instanceof \App\Models\User;
                $slotValidationError = $this->validateSlotTimeAndAvailability($request->slots, $order->id, $isAdminUpdate, $order->property);
                if ($slotValidationError) {
                    DB::rollBack();
                    return $slotValidationError;
                }

                $twilightError = $this->validateTwilightSlots(
                    $request->slots,
                    $order->property,
                    $request->input('latitude') ? (float)$request->input('latitude') : null,
                    $request->input('longitude') ? (float)$request->input('longitude') : null
                );
                if ($twilightError) {
                    DB::rollBack();
                    return $twilightError;
                }

                // Validate next_booking_slot_only constraint for new or modified slots
                $slotsByVendorAndDate = [];
                foreach ($request->slots as $slot) {
                    $slotsByVendorAndDate[$slot['vendor_id']][$slot['date']][] = [
                        'start_time' => Carbon::parse($slot['start_time'])->format('H:i'),
                        'end_time' => Carbon::parse($slot['end_time'])->format('H:i'),
                        'buffer_minutes' => isset($slot['buffer_minutes']) && is_numeric($slot['buffer_minutes'])
                            ? (int)$slot['buffer_minutes']
                            : 0,
                    ];
                }

                $consecutiveVendors = Vendor::with(['settings', 'workHours'])
                    ->whereIn('uuid', array_keys($slotsByVendorAndDate))
                    ->get()
                    ->keyBy('uuid');

                foreach ($slotsByVendorAndDate as $vendorUuid => $dates) {
                    $slotVendor = $consecutiveVendors->get($vendorUuid) ?? Vendor::where('uuid', $vendorUuid)->first();
                    $vendorSettings = $slotVendor?->settings;

                    if ($vendorSettings && $vendorSettings->next_booking_slot_only) {
                        foreach ($dates as $date => $groupSlots) {
                            [$isValid, $nextAvailableTime] = $this->validateConsecutiveBooking($slotVendor, $date, $groupSlots, $order->id);
                            
                            if (!$isValid) {
                                DB::rollBack();
                                return response()->json([
                                    'success' => false,
                                    'message' => "Vendor {$slotVendor->first_name} requires consecutive booking. Next available slot starts at {$nextAvailableTime}.",
                                    'vendor_uuid' => $slotVendor->uuid,
                                    'next_available_time' => $nextAvailableTime
                                ], 422);
                            }
                        }
                    }
                }
            }

            $slotResult = $this->processSlots($order, $request->slots);
            $changes = array_merge($changes, $slotResult['changes']);
            $changes['vendor_uuids'] = array_merge($changes['vendor_uuids'], $slotResult['vendor_uuids']);

            // Track deleted slot IDs
            $deletedSlotIds = $slotResult['deleted_slot_ids'] ?? [];
        }

        $orderReactivated = false;
        // Create a new invoice for added services
        if (!empty($changes['services_added'])) {
            $newOrderServices = $order->services()->whereIn('uuid', array_column($changes['services_added'], 'uuid'))->get();
            if ($newOrderServices->isNotEmpty()) {
                if ($wasCancelled) {
                    $order->update([
                        'order_status' => 'Processing',
                        'cancelled_at' => null,
                        'cancelled_by_type' => null,
                        'cancelled_by_uuid' => null,
                        'cancellation_reason' => null,
                    ]);
                    $orderReactivated = true;
                    $changes['order_reactivated'] = true;
                    $changes['order_status'] = 'Processing';
                }
                Invoice::generateForNewServices($order, $newOrderServices);
            }
        }

        $updateInvoice = $request->has('update_invoice')
            ? filter_var($request->input('update_invoice'), FILTER_VALIDATE_BOOLEAN)
            : true;

        // Upgrade/Downgrade logic
        if ($updateInvoice && !empty($changes['services_modified'])) {
            foreach ($changes['services_modified'] as $modified) {
                    $orderService = $modified['order_service'];
                    $oldAmount = $modified['old_amount'];
                    $newAmount = $modified['new_amount'];
                    $difference = $newAmount - $oldAmount;

                    if ($difference == 0) continue;

                    // Find invoices containing this service
                    $invoices = Invoice::where('order_id', $order->id)
                        ->whereHas('items', function($query) use ($orderService) {
                            $query->where('order_service_id', $orderService->id);
                        })->get();

                    $anyPaid = $invoices->where('status', 'paid')->isNotEmpty();

                    if ($anyPaid) {
                        // If already paid, create ONE small invoice for the difference (if upgrade)
                        if ($difference > 0) {
                             $agent = $order->agent;
                             $province = $agent->headquarter_province ?? $order->property->province ?? 'ON';
                             $taxInfo = (new \App\Http\Controllers\Api\InvoiceController)->getCanadaTaxRate($province);

                             // Deduct coupon discount proportionally from the difference if order had a coupon
                             $existingDiscounts = OrderTotal::where('order_id', $order->id)
                                 ->whereNotNull('discount_id')
                                 ->with('discount')
                                 ->get();
                             $orderTotalBase = (float) $order->services->sum('amount');
                             $couponDiscount = 0.0;
                             if ($orderTotalBase > 0 && $existingDiscounts->isNotEmpty()) {
                                 foreach ($existingDiscounts as $ed) {
                                     $couponDiscount += abs((float)$ed->amount) * ($difference / $orderTotalBase);
                                 }
                                 $couponDiscount = round($couponDiscount, 2);
                             }

                             $subtotal = max(0, round($difference - $couponDiscount, 2));
                             $taxAmount = round($subtotal * ($taxInfo['rate'] / 100), 2);

                             $newInvoice = Invoice::create([
                                 'order_id' => $order->id,
                                 'agent_id' => $order->agent_id,
                                 'status' => 'issued',
                                 'subtotal' => $subtotal,
                                 'tax_rate' => $taxInfo['rate'],
                                 'tax_amount' => $taxAmount,
                                 'tax_details' => [$taxInfo['name'] => ['rate' => $taxInfo['rate'], 'amount' => $taxAmount]],
                                 'total' => $subtotal + $taxAmount,
                                 'paid_amount' => 0,
                                 'currency' => 'cad',
                                 'issued_at' => now(),
                                 'notes' => "Upgrade for " . $modified['service_name'] . " (Difference)",
                             ]);

                             $newInvoice->items()->create([
                                 'order_service_id' => $orderService->id,
                                 'description' => "Upgrade: " . $modified['service_name'] . " (from $" . $oldAmount . " to $" . $newAmount . ")" . ($couponDiscount > 0 ? " [Discount applied: -$" . number_format($couponDiscount, 2) . "]" : ""),
                                 'quantity' => 1,
                                 'unit_price' => $subtotal,
                                 'amount' => $subtotal
                             ]);
                        }
                    }

                    // Always update unpaid invoices if they exist
                    foreach ($invoices as $invoice) {
                        if ($invoice->status !== 'paid') {
                            $item = $invoice->items()
                                ->where('order_service_id', $orderService->id)
                                ->where('is_extra', false)
                                ->first();

                            if ($item) {
                                $item->update([
                                    'unit_price' => $newAmount,
                                    'amount' => $newAmount
                                ]);
                            }

                            // Clean up previous extra media items for this service, since the package was modified/upgraded
                            $invoice->items()
                                ->where('order_service_id', $orderService->id)
                                ->where('is_extra', true)
                                ->where(function($q) {
                                    $q->whereNull('meta')
                                      ->orWhereNotIn('meta->type', ['package_discount', 'agent_discount']);
                                })
                                ->where('description', 'not like', 'Package Discount%')
                                ->where('description', 'not like', 'Agent Discount%')
                                ->delete();

                            $invoice->recalculateTotals();
                        }
                    }
                }
            }

        // Process areas if provided
        if ($request->filled('areas')) {
            $this->processAreas($order, $request->areas, $updateInvoice);
        }

        // Always sync invoices to reflect any additions/removals/price changes if update_invoice is enabled
        if ($updateInvoice) {
            Invoice::syncOrderInvoices($order);
        }

        // Recompute order payment_status when services change (unless explicitly set in the request),
        // so replacing/adding an unpaid service does not leave a stale 'PAID' status on the order.
        if (
            !$request->filled('payment_status') &&
            (!empty($changes['services_added']) || !empty($changes['services_removed']) || !empty($changes['services_modified']))
        ) {
            $activeServices = $order->services()->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
            })->get();

            if ($activeServices->isNotEmpty() && ($orderReactivated || strtoupper((string) $order->payment_status) !== 'REFUNDED')) {
                $paidCount = $activeServices->filter(fn ($s) => strtoupper((string) $s->payment_status) === 'PAID')->count();
                $totalCount = $activeServices->count();

                $derivedPaymentStatus = match (true) {
                    $paidCount === 0 => 'UNPAID',
                    $paidCount >= $totalCount => 'PAID',
                    default => 'PARTIAL',
                };

                if ($order->payment_status !== $derivedPaymentStatus) {
                    $order->update(['payment_status' => $derivedPaymentStatus]);
                }
            }
        }

        if ($rescheduleFee > 0) {
            $changes['reschedule_fee'] = round((float) $rescheduleFee, 2);
            if (!empty($rescheduledServices)) {
                $this->applyRescheduleFeeToServiceInvoices(
                    $order,
                    $rescheduledServices,
                    $rescheduleFeeType,
                    $rescheduleFeeValue
                );
            } else {
                app(OrderCancellationController::class)->createLateFeeInvoice(
                    $order,
                    $rescheduleFee,
                    $rescheduleFeeValue,
                    null,
                    'Late Reschedule Fee',
                    $rescheduleFeeType
                );
            }
        }

        // Track non-internal notes additions (never expose internal notes to agents/vendors)
        $newNotesCount = $this->countNonInternalNotes($order->fresh()->notes);
        if ($newNotesCount > $oldNotesCount) {
            $changes['notes_added_count'] = $newNotesCount - $oldNotesCount;
        }

        // Re-snapshot invoice totals AFTER Invoice::syncOrderInvoices() and any late reschedule fees
        $newInvoiceTotals = $this->getActiveInvoiceTotalsSnapshot($order->fresh());
        if ($oldInvoiceTotals['has_invoices'] || $newInvoiceTotals['has_invoices']) {
            $changes['uses_invoice_totals'] = true;
            $changes['old_subtotal'] = round((float) $oldInvoiceTotals['subtotal'], 2);
            $changes['new_subtotal'] = round((float) $newInvoiceTotals['subtotal'], 2);
            $changes['old_tax_amount'] = round((float) $oldInvoiceTotals['tax_amount'], 2);
            $changes['new_tax_amount'] = round((float) $newInvoiceTotals['tax_amount'], 2);
            $changes['old_amount'] = round((float) $oldInvoiceTotals['total'], 2);
            $changes['new_amount'] = round((float) $newInvoiceTotals['total'], 2);
            $changes['price_changed'] = (
                abs($changes['old_amount'] - $changes['new_amount']) >= 0.01 ||
                abs($changes['old_subtotal'] - $changes['new_subtotal']) >= 0.01 ||
                abs($changes['old_tax_amount'] - $changes['new_tax_amount']) >= 0.01
            );
        } elseif ($changes['new_amount'] !== null) {
            $changes['old_amount'] = round((float) $changes['old_amount'], 2);
            $changes['new_amount'] = round((float) $changes['new_amount'], 2);
            $changes['price_changed'] = abs($changes['old_amount'] - $changes['new_amount']) >= 0.01;
        }

        // Create notification only if there are meaningful changes
        if ($this->hasSignificantChanges($changes)) {
            $this->createOrderNotification($order, $changes);
        }

        DB::commit();

        // Trigger background reprocessing of photos if release_media_before_payment or payment_status changed
        if (!empty($mediaSettingsChanged)) {
            try {
                \App\Services\MediaProcessingService::dispatchOrderReprocessing($order, true);
                Log::info('Triggered image reprocessing after order update', [
                    'order_id' => $order->id,
                    'release_media' => $order->release_media_before_payment,
                    'payment_status' => $order->payment_status,
                ]);
            } catch (\Throwable $e) {
                Log::error('Failed to trigger image reprocessing after order update', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        // Send email notifications after successful order update
        $hasExplicitNotificationFlags = $request->has('notify_agent') || $request->has('inform_agent') ||
            $request->has('notify_vendor') || $request->has('inform_vendor') ||
            $request->has('notify_admin') || $request->has('inform_admin');

        $allowedRoles = [];
        $shouldSendEmails = false;

        if ($hasExplicitNotificationFlags) {
            $notifyAgent = $request->has('notify_agent') ? filter_var($request->input('notify_agent'), FILTER_VALIDATE_BOOLEAN) : (
                $request->has('inform_agent') ? filter_var($request->input('inform_agent'), FILTER_VALIDATE_BOOLEAN) : false
            );
            $notifyVendor = $request->has('notify_vendor') ? filter_var($request->input('notify_vendor'), FILTER_VALIDATE_BOOLEAN) : (
                $request->has('inform_vendor') ? filter_var($request->input('inform_vendor'), FILTER_VALIDATE_BOOLEAN) : false
            );
            $notifyAdmin = $request->has('notify_admin') ? filter_var($request->input('notify_admin'), FILTER_VALIDATE_BOOLEAN) : (
                $request->has('inform_admin') ? filter_var($request->input('inform_admin'), FILTER_VALIDATE_BOOLEAN) : false
            );

            if ($notifyAgent) {
                $allowedRoles[] = 'agent';
            }
            if ($notifyVendor) {
                $allowedRoles[] = 'vendor';
            }
            if ($notifyAdmin) {
                $allowedRoles[] = 'admin';
            }

            $shouldSendEmails = !empty($allowedRoles);
        } else {
            // Do NOT automatically send emails on every order edit/save unless explicitly instructed.
            // Emails should only be sent when the admin or vendor explicitly requests notification.
            $shouldSendEmails = false;
            $allowedRoles = [];
        }

        // Do not email admin about an action they performed themselves unless explicitly requested via notify_admin
        $currentUser = auth()->user();
        if ($currentUser instanceof \App\Models\User && !$request->has('notify_admin') && !$request->has('inform_admin')) {
            $allowedRoles = array_values(array_filter($allowedRoles, fn($role) => $role !== 'admin'));
            $shouldSendEmails = !empty($allowedRoles);
        }

        if ($shouldSendEmails && !empty($allowedRoles) && !$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
            try {
                $order->load(['agent', 'services.service', 'services.option', 'slots.service', 'slots.vendor']);

                $emailPayload = $this->buildOrderUpdateEmailPayload($changes, $order, $oldLineItemDiscounts);

                app(\App\Services\EmailDispatchService::class)->dispatch('order_updated', $order, [
                    'allowed_roles' => $allowedRoles,
                    'data' => [
                        'changes_summary' => $emailPayload['changes_summary'],
                        'changes_sections' => $emailPayload['changes_sections'],
                        'email_changes' => $emailPayload['email_changes'],
                        'invoice_totals' => $newInvoiceTotals,
                    ]
                ]);
            } catch (\Exception $e) {
                // Log email errors but don't fail the order update
                Log::error('Failed to send order update emails via dispatch service', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString(),
                ]);
            }
        }

        // ✅ Google Calendar sync
        try {
            SyncOrderCalendarEvents::dispatch($order->id, $deletedSlotIds);
        } catch (\Throwable $e) {
            Log::error('Failed to dispatch SyncOrderCalendarEvents job', [
                'order_id' => $order->id,
                'deleted_slots' => $deletedSlotIds,
                'error' => $e->getMessage(),
            ]);
        }

        Log::info('Order updated successfully', [
            'order_uuid' => $uuid,
            'changes' => $changes,
        ]);

        return response()->json([
            'success' => true,
            'data' => $this->filterOrderNotes($order->fresh(['agent', 'property', 'package', 'services.service', 'services.option', 'slots', 'totals', 'areas', 'invoices.items'])),
            'message' => 'Order updated successfully',
            'changes' => $changes, // Return changes for frontend reference
        ]);

    } catch (\Throwable $e) {
        DB::rollBack();
        
        Log::error('Order update failed', [
            'order_uuid' => $uuid,
            'error' => $e->getMessage(),
            'trace' => $e->getTraceAsString(),
        ]);
        
        return response()->json([
            'success' => false,
            'data' => null,
            'message' => 'Error: ' . $e->getMessage(),
        ], 500);
    }
}

/**
 * Prepare basic order data from request
 */
private function prepareOrderData(Request $request, $order = null): array
{
    $data = [];

    if ($request->filled('agent_id')) {
        $data['agent_id'] = Agent::where('uuid', $request->agent_id)->value('id');
    }
    $meta = ($order && is_array($order->meta)) ? $order->meta : [];

            // Save raw discounts snapshot
    if ($request->has('discounts')) {
        $meta['discounts'] = $request->discounts;
    }
            // Save agent discount snapshot (object or array)
    if ($request->has('agent_discount')) {
        $meta['agent_discount'] = $request->agent_discount;
    }

    if ($request->has('floorplan_areas')) {
        $meta['floorplan_areas'] = is_array($request->floorplan_areas)
            ? array_values(array_filter($request->floorplan_areas))
            : [$request->floorplan_areas];
    }
    if ($request->has('floorplan_notes')) {
        $meta['floorplan_notes'] = trim((string)$request->floorplan_notes);
    }

    if (!empty($meta)) {
         $data['meta'] = $meta;
    }

    if ($request->filled('property_id')) {
        $property = Property::where('uuid', $request->property_id)->firstOrFail();
        $data['property_id'] = $property->id;
        $data['property_address'] = $property->address;
        $data['property_location'] = $property->city . ', ' . $property->province;
    }

    foreach (['order_status', 'payment_status'] as $field) {
        if ($request->filled($field)) {
            $data[$field] = $request->$field;
        }
    }

    if ($request->has('co_agents') && is_array($request->co_agents)) {
        $orderAgent = $order->agent ?? Agent::find($data['agent_id'] ?? $order->agent_id);
        $orderPropertyAddress = $order->property_address ?? $order->property?->address;
        $data['co_agents'] = app(\App\Services\CoAgentService::class)->processCoAgents(
            $request->co_agents,
            $orderAgent,
            $orderPropertyAddress
        );
        if ($order->property) {
            $existingPropertyCoAgents = $order->property->co_agents ?? [];
            $propertyCoAgentEmails = array_unique(array_filter(array_merge(
                is_array($existingPropertyCoAgents) ? $existingPropertyCoAgents : [],
                array_column($data['co_agents'], 'email')
            )));
            $order->property->update(['co_agents' => array_values($propertyCoAgentEmails)]);
        }
    }

    if ($request->has('notes')) {
        $incomingNotes = $request->notes ?? [];
        $existingNotes = $order ? ($order->notes ?? []) : [];

        $user = auth()->user();
        $canManageInternalNotes = $user instanceof \App\Models\User || $user instanceof \App\Models\Vendor;

        if (!$canManageInternalNotes) {
            // Preserve existing internal notes from the database
            $internalNotes = array_filter($existingNotes, function ($note) {
                return (isset($note['internal']) && ($note['internal'] === 'true' || $note['internal'] === true || $note['internal'] === '1' || $note['internal'] === 1)) 
                    || (isset($note['is_internal']) && ($note['is_internal'] === true || $note['is_internal'] === 'true'));
            });

            // Strip any internal flag from incoming notes to prevent non-admins/non-vendors from adding/spoofing internal notes
            $nonInternalIncomingNotes = array_map(function ($note) {
                unset($note['internal']);
                unset($note['is_internal']);
                return $note;
            }, array_filter($incomingNotes, function ($note) {
                $isInternal = (isset($note['internal']) && ($note['internal'] === 'true' || $note['internal'] === true || $note['internal'] === '1' || $note['internal'] === 1)) 
                    || (isset($note['is_internal']) && ($note['is_internal'] === true || $note['is_internal'] === 'true'));
                return !$isInternal;
            }));

            $data['notes'] = array_merge(array_values($internalNotes), array_values($nonInternalIncomingNotes));
        } else {
            // Admins and Vendors can submit notes directly (including internal notes)
            $data['notes'] = $incomingNotes;
        }
    }

    if ($request->has('split_invoice')) {
        $data['split_invoice'] = $request->split_invoice;
    }

    if ($request->has('lock_materials')) {
        $data['lock_materials'] = $request->lock_materials;
    }

    if ($request->has('release_media_before_payment')) {
        $data['release_media_before_payment'] = $request->boolean('release_media_before_payment');
    }

    return $data;
}


/**
 * Process services with proper change detection
 */
private function processServices($order, array $incomingServices): array
{
    $changes = [
        'services_added' => [],
        'services_removed' => [],
        'services_modified' => [],
    ];

    $serviceAmounts = [];
    $totalAmount = 0;
    $orderServices = [];

    // Index existing services by UUID
    $existingServices = $order->services->keyBy('uuid');
    $processedUuids = [];

    // Pre-load services, options, and feature sheets to minimize queries
    $incomingServiceUuids = array_filter(array_column($incomingServices, 'service_id'));
    $serviceModels = !empty($incomingServiceUuids)
        ? Service::whereIn('uuid', $incomingServiceUuids)->get()->keyBy('uuid')
        : collect();

    $incomingOptionUuids = array_filter(array_column($incomingServices, 'option_id'));
    $optionModels = !empty($incomingOptionUuids)
        ? ProductOption::whereIn('uuid', $incomingOptionUuids)->get()->keyBy('uuid')
        : collect();

    $incomingSheetUuids = array_filter(array_column($incomingServices, 'feature_sheet_uuid'));
    $sheetModels = !empty($incomingSheetUuids)
        ? FeatureSheet::whereIn('uuid', $incomingSheetUuids)->get()->keyBy('uuid')
        : collect();

    foreach ($incomingServices as $incoming) {
        $serviceModel = $serviceModels->get($incoming['service_id'])
            ?? Service::where('uuid', $incoming['service_id'])->firstOrFail();
        
        $optionId = null;
        if (!empty($incoming['option_id'])) {
            $optionId = $optionModels->get($incoming['option_id'])?->id
                ?? ProductOption::where('uuid', $incoming['option_id'])->value('id');
        }

        $featureSheetId = null;
        $featureSheetUuid = $incoming['feature_sheet_uuid'] ?? null;
        if (!empty($incoming['feature_sheet_id'])) {
            $featureSheetId = is_numeric($incoming['feature_sheet_id'])
                ? (int)$incoming['feature_sheet_id']
                : FeatureSheet::where('uuid', $incoming['feature_sheet_id'])->value('id');
        } elseif ($featureSheetUuid) {
            $featureSheetId = $sheetModels->get($featureSheetUuid)?->id
                ?? FeatureSheet::where('uuid', $featureSheetUuid)->value('id');
        }
        if (!$featureSheetUuid && $featureSheetId) {
            $featureSheetUuid = FeatureSheet::where('id', $featureSheetId)->value('uuid');
        }

        $payload = [
            'service_id' => $serviceModel->id,
            'option_id' => $optionId,
            'feature_sheet_id' => $featureSheetId,
            'feature_sheet_uuid' => $featureSheetUuid,
            'amount' => $incoming['amount'],
            'custom' => $incoming['custom'] ?? null,
            'add_ons' => !empty($incoming['add_ons']) ? $incoming['add_ons'] : null,
        ];

        if (array_key_exists('vendor_id', $incoming)) {
            $incomingVendorUuid = null;
            if (!empty($incoming['vendor_id'])) {
                $incomingVendorUuid = Str::isUuid($incoming['vendor_id'])
                    ? $incoming['vendor_id']
                    : Vendor::where('id', $incoming['vendor_id'])->value('uuid');
            }
            $payload['vendor_id'] = $incomingVendorUuid;
        }

        // EXISTING SERVICE - Update only if changed
        if (!empty($incoming['uuid']) && $existingServices->has($incoming['uuid'])) {
            $existing = $existingServices[$incoming['uuid']];
            if ($existing->status === 'cancelled') {
                continue;
            }
            $processedUuids[] = $incoming['uuid'];

            // Compare only the fields that matter
            $hasChanged = (
                (float)$existing->amount != (float)$payload['amount'] ||
                $existing->option_id != $payload['option_id'] ||
                $existing->feature_sheet_uuid != $payload['feature_sheet_uuid'] ||
                $existing->custom != $payload['custom'] ||
                $existing->add_ons != $payload['add_ons'] ||
                (array_key_exists('vendor_id', $payload) && $existing->vendor_id != $payload['vendor_id'])
            );

            if ($hasChanged) {
                $oldServiceVendorUuid = $existing->vendor_id;
                $newServiceVendorUuid = $payload['vendor_id'] ?? null;
                $vendorHasChanged = array_key_exists('vendor_id', $payload) && ($oldServiceVendorUuid != $newServiceVendorUuid);

                $oldOptionTitle = null;
                if ($existing->option_id) {
                    $oldOptionModel = $existing->relationLoaded('option') && $existing->option
                        ? $existing->option
                        : ProductOption::find($existing->option_id);
                    $oldOptionTitle = $oldOptionModel?->title ?? null;
                }
                $newOptionTitle = null;
                if (!empty($payload['option_id'])) {
                    $newOptionModel = $optionModels->get($incoming['option_id'] ?? '') ?? ProductOption::find($payload['option_id']);
                    $newOptionTitle = $newOptionModel?->title ?? null;
                }

                $changes['services_modified'][] = [
                    'order_service' => $existing,
                    'order_service_id' => $existing->id,
                    'service_id' => $serviceModel->id,
                    'vendor_id' => array_key_exists('vendor_id', $payload) ? $payload['vendor_id'] : $existing->vendor_id,
                    'old_vendor_id' => $oldServiceVendorUuid,
                    'service_name' => $serviceModel->name,
                    'old_option_title' => $oldOptionTitle,
                    'new_option_title' => $newOptionTitle,
                    'old_amount' => $existing->amount,
                    'new_amount' => $payload['amount'],
                ];
                $existing->update($payload);

                // If vendor on service was changed, notify previous vendor of unassignment
                if ($vendorHasChanged && !empty($oldServiceVendorUuid)) {
                    try {
                        $oldVendor = Str::isUuid($oldServiceVendorUuid)
                            ? Vendor::withoutGlobalScopes()->where('uuid', $oldServiceVendorUuid)->first()
                            : Vendor::withoutGlobalScopes()->find($oldServiceVendorUuid);

                        if ($oldVendor && !empty($oldVendor->email)) {
                            $slotForOld = OrderSlot::withoutGlobalScopes()
                                ->where('order_id', $order->id)
                                ->where('service_id', $serviceModel->id)
                                ->first();

                            $dummySlot = $slotForOld ?: new OrderSlot([
                                'order_id' => $order->id,
                                'service_id' => $serviceModel->id,
                                'vendor_id' => $oldVendor->id,
                                'date' => now()->toDateString(),
                                'start_time' => 'N/A',
                                'end_time' => 'N/A',
                            ]);
                            $dummySlot->setRelation('order', $order);
                            $dummySlot->setRelation('service', $serviceModel);
                            $dummySlot->setRelation('vendor', $oldVendor);

                            app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $dummySlot, [
                                'recipients' => [[
                                    'email' => $oldVendor->email,
                                    'name' => trim($oldVendor->first_name . ' ' . $oldVendor->last_name),
                                    'role' => 'vendor',
                                    'model' => $oldVendor,
                                ]],
                                'data' => [
                                    'cancellation_reason' => "Service reassigned on order #{$order->id}",
                                ]
                            ]);
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Failed to dispatch slot_cancelled to old vendor on service update: " . $e->getMessage());
                    }
                }

                // Sync with associated PrintRequest if this is a feature sheet service
                $targetSheetUuid = $payload['feature_sheet_uuid'] ?? $existing->feature_sheet_uuid;
                if ($targetSheetUuid) {
                    $printReq = PrintRequest::where('feature_sheet_id', $targetSheetUuid)
                        ->where('status', '!=', 'Cancelled')
                        ->latest()
                        ->first();
                    if ($printReq) {
                        $optModel = $payload['option_id'] ? ($optionModels->get($incoming['option_id'] ?? '') ?? ProductOption::find($payload['option_id'])) : null;
                        $copies = $optModel?->quantity;
                        if (!$copies && $optModel?->title) {
                            preg_match('/\d+/', $optModel->title, $m);
                            $copies = !empty($m[0]) ? (int)$m[0] : null;
                        }
                        $printReqUpdate = ['amount' => $payload['amount']];
                        if ($copies) {
                            $printReqUpdate['copies'] = $copies;
                        }
                        if ($optModel) {
                            $printReqUpdate['option_id'] = $optModel->uuid;
                        }
                        $printReq->update($printReqUpdate);
                    }
                }

                // Sync with associated PrintRequest if this is a Design & Print service
                if (strtolower((string) ($serviceModel->type ?? '')) === 'design_and_print') {
                    try {
                        PrintRequestController::createOrSyncForDesignAndPrintService($order, $existing, false);
                    } catch (\Throwable $prEx) {
                        Log::warning('Failed syncing Design & Print PrintRequest on order update: ' . $prEx->getMessage());
                    }
                }
            }

            $orderServices[$serviceModel->id] = $existing;
        }
        // NEW SERVICE
        else {
            $created = $order->services()->create(
                array_merge($payload, ['uuid' => (string) Str::uuid()])
            );

            $orderServices[$serviceModel->id] = $created;
            $changes['services_added'][] = [
                'uuid' => $created->uuid,
                'service_id' => $serviceModel->id,
                'vendor_id' => $payload['vendor_id'] ?? null,
                'service_name' => $serviceModel->name,
                'amount' => $payload['amount'],
            ];

            if (strtolower((string) ($serviceModel->type ?? '')) === 'design_and_print') {
                try {
                    PrintRequestController::createOrSyncForDesignAndPrintService($order, $created, true);
                } catch (\Throwable $prEx) {
                    Log::warning('Failed creating Design & Print PrintRequest on order update: ' . $prEx->getMessage());
                }
            }
        }

        $serviceAmounts[$serviceModel->id] = $incoming['amount'];
        $totalAmount += $incoming['amount'];
    }

    // REMOVED SERVICES - Delete services not in incoming request
    foreach ($existingServices as $existing) {
        if ($existing->status !== 'cancelled' && !in_array($existing->uuid, $processedUuids)) {
            $serviceName = Service::find($existing->service_id)->name ?? 'Unknown Service';
            $changes['services_removed'][] = [
                'service_id' => $existing->service_id,
                'vendor_id' => $existing->vendor_id,
                'service_name' => $serviceName,
                'amount' => $existing->amount,
            ];

            // Notify assigned vendor that this service was removed from the order
            try {
                $vendor = null;
                if (!empty($existing->vendor_id)) {
                    $vendor = Str::isUuid($existing->vendor_id)
                        ? Vendor::withoutGlobalScopes()->where('uuid', $existing->vendor_id)->first()
                        : Vendor::withoutGlobalScopes()->find($existing->vendor_id);
                }

                $existingSlot = OrderSlot::withoutGlobalScopes()
                    ->where('order_id', $order->id)
                    ->where('service_id', $existing->service_id)
                    ->first();

                if (!$vendor && $existingSlot && $existingSlot->vendor_id) {
                    $vendor = Vendor::withoutGlobalScopes()->find($existingSlot->vendor_id);
                }

                if ($vendor && !empty($vendor->email)) {
                    $dummySlot = $existingSlot ?: new OrderSlot([
                        'order_id' => $order->id,
                        'service_id' => $existing->service_id,
                        'vendor_id' => $vendor->id,
                        'date' => now()->toDateString(),
                        'start_time' => 'N/A',
                        'end_time' => 'N/A',
                    ]);
                    $dummySlot->setRelation('order', $order);
                    $dummySlot->setRelation('service', $existing->service ?: Service::find($existing->service_id));
                    $dummySlot->setRelation('vendor', $vendor);

                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $dummySlot, [
                        'recipients' => [[
                            'email' => $vendor->email,
                            'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                            'role' => 'vendor',
                            'model' => $vendor,
                        ]],
                        'data' => [
                            'cancellation_reason' => "Service '{$serviceName}' removed from order #{$order->id}",
                        ]
                    ]);
                }
            } catch (\Throwable $e) {
                Log::warning("Failed to dispatch cancellation email to vendor for removed service: " . $e->getMessage());
            }

            try {
                PrintRequestController::handleDesignAndPrintServiceRemoved($existing);
            } catch (\Throwable $prEx) {
                Log::warning('Failed handling Design & Print PrintRequest on service removal in order update: ' . $prEx->getMessage());
            }

            $existing->delete();
        }
    }

    return [
        'changes' => $changes,
        'amounts' => $serviceAmounts,
        'total' => $totalAmount,
        'services' => $orderServices,
    ];
}




/**
 * Process slots with proper change detection
 */
// private function processSlots($order, array $incomingSlots): array
// {
//     $changes = [
//         'slots_added' => [],
//         'slots_removed' => [],
//         'slots_modified' => [],
//     ];
//     $vendorUuids = [];

//     // Index existing slots by UUID
//     $existingSlots = $order->slots->keyBy('uuid');
//     $processedUuids = [];

//     foreach ($incomingSlots as $incoming) {
//         $serviceId = Service::where('uuid', $incoming['service_id'])->value('id');
//         $vendorUuid = $incoming['vendor_id'];
//         $vendorId = Vendor::where('uuid', $vendorUuid)->value('id');

//         if (!$serviceId || !$vendorId) {
//             continue;
//         }

//         $vendorUuids[] = $vendorUuid;

//         $vendorAddress = Vendor::find($vendorId)
//             ?->addresses()
//             ->where('type', 'start_location')
//             ->first();

//         $payload = [
//             'service_id' => $serviceId,
//             'vendor_id' => $vendorId,
//             'start_time' => $incoming['start_time'],
//             'end_time' => $incoming['end_time'],
//             'date' => $incoming['date'],
//             'address' => $vendorAddress->address_line_1 ?? '',
//             'location' => implode(', ', array_filter([
//                 $vendorAddress->city ?? null,
//                 $vendorAddress->province ?? null,
//             ])),
//             'travel' => $incoming['travel'] ?? null,
//             'est_time' => $incoming['est_time'] ?? null,
//             'distance' => $incoming['distance'] ?? null,
//             'km_price' => $incoming['km_price'] ?? null,
//         ];

//         // EXISTING SLOT - Update only if changed
//         if (!empty($incoming['uuid']) && $existingSlots->has($incoming['uuid'])) {
//             $existing = $existingSlots[$incoming['uuid']];
//             $processedUuids[] = $incoming['uuid'];

//             // Check if meaningful fields changed
//             $hasChanged = (
//                 $existing->start_time != $payload['start_time'] ||
//                 $existing->end_time != $payload['end_time'] ||
//                 $existing->date != $payload['date'] ||
//                 $existing->vendor_id != $payload['vendor_id']
//             );

//             if ($hasChanged) {
//                 $existing->update($payload);
//                 $serviceName = Service::find($serviceId)->name ?? 'Unknown';
//                 $vendorName = Vendor::find($vendorId)->name ?? 'Unknown';
                
//                 $changes['slots_modified'][] = [
//                     'service_name' => $serviceName,
//                     'vendor_name' => $vendorName,
//                     'date' => $payload['date'],
//                     'time' => $payload['start_time'] . ' - ' . $payload['end_time'],
//                 ];
//             }
//         }
//         // NEW SLOT
//         else {
//             $order->slots()->create(
//                 array_merge($payload, ['uuid' => (string) Str::uuid()])
//             );

//             $serviceName = Service::find($serviceId)->name ?? 'Unknown';
//             $vendorName = Vendor::find($vendorId)->name ?? 'Unknown';
            
//             $changes['slots_added'][] = [
//                 'service_name' => $serviceName,
//                 'vendor_name' => $vendorName,
//                 'date' => $payload['date'],
//                 'time' => $payload['start_time'] . ' - ' . $payload['end_time'],
//             ];
//         }
//     }

//     // REMOVED SLOTS
//     foreach ($existingSlots as $existing) {
//         if (!in_array($existing->uuid, $processedUuids)) {
//             $serviceName = Service::find($existing->service_id)->name ?? 'Unknown';
//             $vendorName = Vendor::find($existing->vendor_id)->name ?? 'Unknown';
            
//             $changes['slots_removed'][] = [
//                 'service_name' => $serviceName,
//                 'vendor_name' => $vendorName,
//                 'date' => $existing->date,
//                 'time' => $existing->start_time . ' - ' . $existing->end_time,
//             ];
            
//             $existing->delete();
//         }
//     }

//     return [
//         'changes' => $changes,
//         'vendor_uuids' => array_unique($vendorUuids),
//     ];
// }
private function quoteRescheduleFee(Order $order, array $incomingSlots, bool $isAdmin = false): array
{
    try {
        $settings = app(\App\Services\SettingsService::class)->get($order->organization?->uuid, 'portal_settings');
    } catch (\App\Exceptions\SettingNotFoundException) {
        $settings = [];
    }
    $feeConfig = OrderCancellationController::resolveFeeConfig($settings, 'reschedule');
    $feeType = $feeConfig['type'];
    $feeValue = $feeConfig['value'];
    $hours = $feeConfig['threshold_hours'];
    $allowAfterThreshold = $feeConfig['allow_after_threshold'];
    $chargedServiceIds = [];
    $slotChangesByServiceId = [];

    foreach ($order->slots as $slot) {
        if ($slot->status === 'cancelled' || !$slot->service) {
            continue;
        }

        $matchingSlots = collect($incomingSlots)->where('service_id', $slot->service->uuid);
        $sameSlot = $matchingSlots->firstWhere('uuid', $slot->uuid);
        if ($sameSlot) {
            $matchingSlots = collect([$sameSlot]);
        }
        if ($matchingSlots->isEmpty() || $matchingSlots->contains(fn ($incoming) =>
            Carbon::parse($incoming['date'])->toDateString() === Carbon::parse($slot->date)->toDateString()
            && Carbon::parse($incoming['start_time'])->format('H:i') === Carbon::parse($slot->start_time)->format('H:i')
        )) {
            continue;
        }

        $province = $order->property?->state ?? $order->property?->province ?? 'BC';
        $timezone = \App\Services\GoogleCalendarService::resolveTimezoneFromProvince(
            $province, $slot->vendor?->timezone ?? $slot->vendor?->workHours?->timezone ?? 'America/Vancouver'
        );
        $start = Carbon::parse(Carbon::parse($slot->date)->toDateString() . ' ' . $slot->start_time, $timezone);
        $now = Carbon::now($timezone);
        if (!$isAdmin && ($now->gte($start) || $order->services->contains(
            fn ($service) => $service->service_id === $slot->service_id && $service->is_completed
        ))) {
            return [0.0, $feeValue, 'Past or completed appointments require an administrator to reschedule.', [], $hours, $feeType];
        }

        if ($now->gte($start->copy()->subHours($hours))) {
            if (!$isAdmin && !$allowAfterThreshold) {
                return [0.0, $feeValue, 'Rescheduling is no longer available within the reschedule window.', [], $hours, $feeType];
            }
            $chargedServiceIds[] = $slot->service_id;
            $nextSlot = $matchingSlots->first();
            $slotChangesByServiceId[$slot->service_id] ??= [
                'service_name' => $slot->service->name ?? 'Service',
                'old_date' => Carbon::parse($slot->date)->toDateString(),
                'old_start_time' => Carbon::parse($slot->start_time)->format('g:i A'),
                'new_date' => $nextSlot ? Carbon::parse($nextSlot['date'])->toDateString() : null,
                'new_start_time' => $nextSlot ? Carbon::parse($nextSlot['start_time'])->format('g:i A') : null,
            ];
        }
    }

    $chargedServices = $order->services
        ->whereIn('service_id', array_unique($chargedServiceIds))
        ->filter(fn ($service) => $service->status !== 'cancelled' && !$service->is_completed);

    $totalFee = 0.0;
    $rescheduledServices = $chargedServices->map(function ($service) use ($feeType, $feeValue, $slotChangesByServiceId, &$totalFee) {
        $change = $slotChangesByServiceId[$service->service_id] ?? [];
        $amount = (float) $service->amount;
        $serviceFee = OrderCancellationController::calculatePolicyFee($amount, $feeType, $feeValue);
        $totalFee += $serviceFee;
        return [
            'service_uuid' => $service->uuid,
            'service_name' => $service->custom ?: ($change['service_name'] ?? 'Service'),
            'service_amount' => round($amount, 2),
            'fee_cents' => (int) round($serviceFee * 100),
            'fee_type' => $feeType,
            'fee_value' => $feeValue,
            'old_date' => $change['old_date'] ?? null,
            'old_start_time' => $change['old_start_time'] ?? null,
            'new_date' => $change['new_date'] ?? null,
            'new_start_time' => $change['new_start_time'] ?? null,
        ];
    })->values()->all();

    return [round($totalFee, 2), $feeValue, null, $rescheduledServices, $hours, $feeType];
}

/**
 * Attach late reschedule fees directly to each service's unpaid invoice (no new invoice created).
 * Only falls back to creating a standalone fee invoice if that service's invoice is already paid.
 */
private function applyRescheduleFeeToServiceInvoices(Order $order, array $rescheduledServices, string $feeType, float $feeValue): void
{
    $orderServicesByUuid = $order->services()->with('service')->get()->keyBy('uuid');
    $fallbackServices = [];

    foreach ($rescheduledServices as $detail) {
        $orderService = $orderServicesByUuid->get($detail['service_uuid'] ?? null);
        $itemAmount = round(((int) ($detail['fee_cents'] ?? 0)) / 100, 2);
        if (!$orderService || $itemAmount <= 0) {
            continue;
        }

        $serviceName = $detail['service_name'] ?? $orderService->service?->name ?? 'Service';
        $feeDetailLabel = $feeType === 'amount'
            ? '$' . number_format($feeValue, 2) . ' flat fee'
            : "{$feeValue}% of service subtotal";
        $scheduleNote = (!empty($detail['old_date']) && !empty($detail['new_date']))
            ? " [{$detail['old_date']} {$detail['old_start_time']} -> {$detail['new_date']} {$detail['new_start_time']}]"
            : '';
        $description = "Late Reschedule Fee - {$serviceName} ({$feeDetailLabel}){$scheduleNote}";

        $serviceInvoice = Invoice::where('order_id', $order->id)
            ->whereIn('status', ['draft', 'issued'])
            ->where('notes', 'like', 'Service Invoice:%')
            ->where(function ($q) {
                $q->where('agent_type', 'primary')->orWhereNull('agent_type');
            })
            ->whereHas('items', function ($q) use ($orderService) {
                $q->where('order_service_id', $orderService->id)->where('is_extra', false);
            })
            ->first();

        if ($serviceInvoice) {
            $serviceInvoice->items()->create([
                'order_service_id' => $orderService->id,
                'description' => $description,
                'quantity' => 1,
                'unit_price' => $itemAmount,
                'amount' => $itemAmount,
                'is_extra' => true,
                'gst_enabled' => true,
                'pst_enabled' => false,
                'meta' => [
                    'type' => 'late_reschedule_fee',
                    'fee_type' => $feeType,
                    'fee_value' => $feeValue,
                    'rescheduled_at' => now()->toIso8601String(),
                    'old_date' => $detail['old_date'] ?? null,
                    'old_start_time' => $detail['old_start_time'] ?? null,
                    'new_date' => $detail['new_date'] ?? null,
                    'new_start_time' => $detail['new_start_time'] ?? null,
                ],
            ]);
            $serviceInvoice->recalculateTotals();
            Invoice::syncOrderInvoices($order);
        } else {
            // Check if there is an active unpaid consolidated invoice (e.g. single-service order without separate service invoice)
            $mainInvoice = Invoice::where('order_id', $order->id)
                ->whereIn('status', ['draft', 'issued'])
                ->where(function ($q) {
                    $q->where('agent_type', 'primary')->orWhereNull('agent_type');
                })
                ->where(function ($q) {
                    $q->where('notes', 'like', 'Consolidated%')
                      ->orWhere('notes', 'like', 'Add-on Service Invoice%');
                })
                ->orderBy('id', 'asc')
                ->first();

            if ($mainInvoice) {
                $mainInvoice->items()->create([
                    'order_service_id' => $orderService->id,
                    'description' => $description,
                    'quantity' => 1,
                    'unit_price' => $itemAmount,
                    'amount' => $itemAmount,
                    'is_extra' => true,
                    'gst_enabled' => true,
                    'pst_enabled' => false,
                    'meta' => [
                        'type' => 'late_reschedule_fee',
                        'fee_type' => $feeType,
                        'fee_value' => $feeValue,
                        'rescheduled_at' => now()->toIso8601String(),
                        'old_date' => $detail['old_date'] ?? null,
                        'old_start_time' => $detail['old_start_time'] ?? null,
                        'new_date' => $detail['new_date'] ?? null,
                        'new_start_time' => $detail['new_start_time'] ?? null,
                    ],
                ]);
                $mainInvoice->recalculateTotals();
            } else {
                // Service invoice already paid — fall back to standalone fee invoice
                $fallbackServices[] = $detail;
            }
        }
    }

    if (!empty($fallbackServices)) {
        app(OrderCancellationController::class)->createLateRescheduleFeeInvoice(
            $order, $fallbackServices, $feeValue
        );
    }
}

private function processSlots($order, array $incomingSlots): array
{
    $changes = [
        'slots_added' => [],
        'slots_removed' => [],
        'slots_modified' => [],
    ];
    $vendorUuids = [];
    $deletedSlotIds = []; // ✅ ADD THIS

    // Index existing slots by UUID
    $existingSlots = $order->slots->keyBy('uuid');
    $processedUuids = [];
    $isAdmin = auth()->user() instanceof \App\Models\User;
    $existingServiceOverride = [];
    foreach ($order->slots as $es) {
        if ($es->schedule_override) {
            $existingServiceOverride[$es->service_id] = true;
        }
    }

    // Pre-load slot services, vendors, and travel rate to minimize queries
    $incomingServiceUuids = array_filter(array_column($incomingSlots, 'service_id'));
    $slotServices = !empty($incomingServiceUuids)
        ? Service::whereIn('uuid', $incomingServiceUuids)->get()->keyBy('uuid')
        : collect();

    $incomingVendorUuids = array_filter(array_column($incomingSlots, 'vendor_id'));
    $slotVendors = !empty($incomingVendorUuids)
        ? Vendor::with([
            'addresses' => fn($q) => $q->where('type', 'start_location'),
            'settings'
        ])->whereIn('uuid', $incomingVendorUuids)->get()->keyBy('uuid')
        : collect();

    $defaultKmPrice = 0.50;
    $orgId = $order->organization_id;
    $orgUuid = $orgId ? \App\Models\Organization::find($orgId)?->uuid : null;
    if ($orgUuid) {
        $orgSetting = \App\Models\Setting::where('org_id', $orgUuid)->where('key', 'default_travel_rate')->first();
        if ($orgSetting && !is_null($orgSetting->value)) {
            $val = $orgSetting->value;
            $defaultKmPrice = is_array($val) ? (isset($val['rate']) ? (float)$val['rate'] : (isset($val[0]) ? (float)$val[0] : 0.50)) : (float)$val;
        } else {
            $globalSetting = \App\Models\Setting::whereNull('org_id')->where('key', 'default_travel_rate')->first();
            if ($globalSetting && !is_null($globalSetting->value)) {
                $val = $globalSetting->value;
                $defaultKmPrice = is_array($val) ? (isset($val['rate']) ? (float)$val['rate'] : (isset($val[0]) ? (float)$val[0] : 0.50)) : (float)$val;
            }
        }
    }

    foreach ($incomingSlots as $incoming) {
        $slotService = !empty($incoming['service_id']) ? $slotServices->get($incoming['service_id']) : null;
        $serviceId = $slotService?->id ?? (!empty($incoming['service_id']) ? Service::where('uuid', $incoming['service_id'])->value('id') : null);
        $vendorUuid = $incoming['vendor_id'] ?? null;
        $slotVendor = $vendorUuid ? $slotVendors->get($vendorUuid) : null;
        $vendorId = $slotVendor?->id ?? ($vendorUuid ? Vendor::where('uuid', $vendorUuid)->value('id') : null);

        if (!$serviceId || !$vendorId) {
            continue;
        }

        $vendorUuids[] = $vendorUuid;

        $vendorAddress = $slotVendor?->addresses?->firstWhere('type', 'start_location')
            ?? $slotVendor?->addresses?->first();

        $kmPrice = $incoming['km_price'] ?? null;
        if (is_null($kmPrice) || $kmPrice === '') {
            $vendorSetting = $slotVendor?->settings;
            if ($vendorSetting && !is_null($vendorSetting->payment_per_km)) {
                $kmPrice = (float)$vendorSetting->payment_per_km;
            } else {
                $kmPrice = $defaultKmPrice;
            }
        }

        $customDuration = isset($incoming['custom_duration']) && is_numeric($incoming['custom_duration']) ? (int)$incoming['custom_duration'] : null;
        $customEndTime = $incoming['custom_end_time'] ?? null;
        $bufferMinutes = isset($incoming['buffer_minutes']) && is_numeric($incoming['buffer_minutes']) ? (int)$incoming['buffer_minutes'] : 0;

        $endTime = $incoming['end_time'];
        if ($customEndTime) {
            $endTime = $customEndTime;
        } elseif ($customDuration && !empty($incoming['start_time'])) {
            try {
                $endTime = Carbon::parse($incoming['start_time'])->addMinutes($customDuration)->format('H:i');
            } catch (\Throwable $e) {
                $endTime = $incoming['end_time'];
            }
        }

        $payload = [
            'service_id' => $serviceId,
            'vendor_id' => $vendorId,
            'start_time' => $incoming['start_time'],
            'end_time' => $endTime,
            'custom_duration' => $customDuration,
            'custom_end_time' => $customEndTime,
            'buffer_minutes' => $bufferMinutes,
            'date' => $incoming['date'],
            'address' => $vendorAddress->address_line_1 ?? '',
            'location' => implode(', ', array_filter([
                $vendorAddress->city ?? null,
                $vendorAddress->province ?? null,
            ])),
            'travel' => $incoming['travel'] ?? null,
            'est_time' => $incoming['est_time'] ?? null,
            'distance' => $incoming['distance'] ?? null,
            'km_price' => $kmPrice,
        ];

        // EXISTING SLOT - Update only if changed
        if (!empty($incoming['uuid']) && $existingSlots->has($incoming['uuid'])) {
            $existing = $existingSlots[$incoming['uuid']];
            if ($existing->status === 'cancelled') {
                continue;
            }
            $processedUuids[] = $incoming['uuid'];

            $payload['schedule_override'] = $isAdmin
                ? !empty($incoming['schedule_override'])
                : (bool) $existing->schedule_override;

            // Check if meaningful fields changed
            $hasChanged = (
                $existing->start_time != $payload['start_time'] ||
                $existing->end_time != $payload['end_time'] ||
                $existing->date != $payload['date'] ||
                $existing->vendor_id != $payload['vendor_id'] ||
                $existing->custom_duration != $payload['custom_duration'] ||
                $existing->custom_end_time != $payload['custom_end_time'] ||
                $existing->buffer_minutes != $payload['buffer_minutes'] ||
                (bool) $existing->schedule_override !== (bool) $payload['schedule_override']
            );

            if ($hasChanged) {
                $oldDate = $existing->date;
                $oldStartTime = $existing->start_time;
                $oldEndTime = $existing->end_time;
                $oldVendorId = $existing->vendor_id;

                $oldVendorName = null;
                if ($oldVendorId) {
                    $oldVendorModel = Vendor::withoutGlobalScopes()->find($oldVendorId);
                    $oldVendorName = $oldVendorModel ? trim($oldVendorModel->first_name . ' ' . $oldVendorModel->last_name) : null;
                }

                $existing->update($payload);
                $serviceName = $slotService?->name ?? (Service::find($serviceId)->name ?? 'Unknown');
                $vendorName = $slotVendor ? trim($slotVendor->first_name . ' ' . $slotVendor->last_name) : (Vendor::find($vendorId)->name ?? 'Unknown');
                
                $changes['slots_modified'][] = [
                    'service_id' => $serviceId,
                    'vendor_id' => $vendorId,
                    'old_vendor_id' => $oldVendorId,
                    'service_name' => $serviceName,
                    'vendor_name' => $vendorName,
                    'old_vendor_name' => $oldVendorName,
                    'date' => $payload['date'],
                    'time' => $payload['start_time'] . ' - ' . $payload['end_time'],
                    'old_date' => $oldDate,
                    'old_time' => $oldStartTime . ($oldEndTime ? ' - ' . $oldEndTime : ''),
                ];

                // Notify vendors on slot change (skip if email dispatch is suppressed)
                if (!request()->boolean('suppress_email') && !request()->boolean('skip_email')) {
                    try {
                        $existing->load(['service', 'order.property']);
                        if ($oldVendorId && $oldVendorId != $payload['vendor_id']) {
                            $oldVendor = \App\Models\Vendor::withoutGlobalScopes()->find($oldVendorId);
                            if ($oldVendor && $oldVendor->email) {
                                $cancelledSlot = clone $existing;
                                $cancelledSlot->date = $oldDate;
                                $cancelledSlot->start_time = $oldStartTime;
                                $cancelledSlot->end_time = $oldEndTime;
                                $cancelledSlot->vendor_id = $oldVendorId;
                                $cancelledSlot->setRelation('vendor', $oldVendor);

                                app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $cancelledSlot, [
                                    'recipients' => [[
                                        'email' => $oldVendor->email,
                                        'name' => trim($oldVendor->first_name . ' ' . $oldVendor->last_name),
                                        'role' => 'vendor',
                                        'model' => $oldVendor
                                    ]]
                                ]);
                            }
                            if (!empty($payload['vendor_id'])) {
                                $newVendor = \App\Models\Vendor::withoutGlobalScopes()->find($payload['vendor_id']);
                                if ($newVendor && $newVendor->email) {
                                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $existing, [
                                        'recipients' => [[
                                            'email' => $newVendor->email,
                                            'name' => trim($newVendor->first_name . ' ' . $newVendor->last_name),
                                            'role' => 'vendor',
                                            'model' => $newVendor
                                        ]]
                                    ]);
                                }
                            }
                        } elseif ($oldVendorId && ($oldDate != $payload['date'] || $oldStartTime != $payload['start_time'] || $oldEndTime != $payload['end_time'])) {
                            // Reset previously dispatched reminders so new reminders trigger for the updated appointment time
                            DB::table('booking_reminders')->where('order_slot_id', $existing->id)->delete();

                            app(\App\Services\EmailDispatchService::class)->dispatch('slot_rescheduled', $existing, [
                                'data' => [
                                    'old_date' => $oldDate,
                                    'old_time' => $oldStartTime . ($oldEndTime ? ' - ' . $oldEndTime : ''),
                                ]
                            ]);
                        }
                    } catch (\Throwable $e) {
                        Log::warning("Failed to dispatch vendor email on slot update: " . $e->getMessage());
                    }
                }
            }
        }
        // NEW SLOT
        else {
            $payload['schedule_override'] = $isAdmin
                ? !empty($incoming['schedule_override'])
                : !empty($existingServiceOverride[$serviceId]);

            $newSlot = $order->slots()->create(
                array_merge($payload, ['uuid' => (string) Str::uuid()])
            );

            $serviceName = $slotService?->name ?? (Service::find($serviceId)->name ?? 'Unknown');
            $vendorName = $slotVendor ? trim($slotVendor->first_name . ' ' . $slotVendor->last_name) : (Vendor::find($vendorId)->name ?? 'Unknown');
            
            $changes['slots_added'][] = [
                'service_id' => $serviceId,
                'vendor_id' => $vendorId,
                'service_name' => $serviceName,
                'vendor_name' => $vendorName,
                'date' => $payload['date'],
                'time' => $payload['start_time'] . ' - ' . $payload['end_time'],
            ];

            // Notify newly assigned vendor
            if (!empty($payload['vendor_id']) && !request()->boolean('suppress_email') && !request()->boolean('skip_email')) {
                try {
                    $newSlot->load(['service', 'order.property', 'vendor']);
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $newSlot, [
                        'allowed_roles' => ['vendor'],
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for new slot: " . $e->getMessage());
                }
            }
        }
    }

    // REMOVED SLOTS
    foreach ($existingSlots as $existing) {
        if ($existing->status !== 'cancelled' && !in_array($existing->uuid, $processedUuids)) {
            $serviceName = $existing->service?->name ?? (Service::find($existing->service_id)->name ?? 'Unknown');
            $vendorName = $existing->vendor ? trim($existing->vendor->first_name . ' ' . $existing->vendor->last_name) : (Vendor::find($existing->vendor_id)->name ?? 'Unknown');
            
            $changes['slots_removed'][] = [
                'service_id' => $existing->service_id,
                'vendor_id' => $existing->vendor_id,
                'service_name' => $serviceName,
                'vendor_name' => $vendorName,
                'date' => $existing->date,
                'time' => $existing->start_time . ' - ' . $existing->end_time,
            ];
            
            // ✅ CAPTURE SLOT ID & CLEANUP CALENDAR BEFORE DELETION
            $existing->loadMissing(['vendor', 'order.agent']);
            if (class_exists(\App\Services\GoogleCalendarService::class)) {
                $calendarService = app(\App\Services\GoogleCalendarService::class);
                if ($existing->google_event_id && $existing->vendor && $existing->vendor->google_access_token) {
                    try {
                        $calendarService->deleteEvent($existing->vendor, $existing->google_event_id);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to delete vendor calendar event on slot removal: ' . $e->getMessage());
                    }
                }
                if ($existing->agent_google_event_id && $order->agent && $order->agent->google_access_token) {
                    try {
                        $calendarService->deleteEvent($order->agent, $existing->agent_google_event_id);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to delete agent calendar event on slot removal: ' . $e->getMessage());
                    }
                }
            }
            $deletedSlotIds[] = [
                'vendor' => $existing->vendor_id,
                'google_event_id' => $existing->google_event_id,
                'agent' => $order->agent_id,
                'agent_google_event_id' => $existing->agent_google_event_id,
            ];
            
            // Dispatch slot_cancelled to vendor prior to deletion
            if ($existing->vendor_id && !request()->boolean('suppress_email') && !request()->boolean('skip_email')) {
                try {
                    $removedVendor = \App\Models\Vendor::withoutGlobalScopes()->find($existing->vendor_id);
                    if ($removedVendor && $removedVendor->email) {
                        $existing->load(['service', 'order.property']);
                        app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $existing, [
                            'recipients' => [[
                                'email' => $removedVendor->email,
                                'name' => trim($removedVendor->first_name . ' ' . $removedVendor->last_name),
                                'role' => 'vendor',
                                'model' => $removedVendor
                            ]]
                        ]);
                    }
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_cancelled email for removed slot: " . $e->getMessage());
                }
            }

            $existing->delete();
        }
    }

    return [
        'changes' => $changes,
        'vendor_uuids' => array_unique($vendorUuids),
        'deleted_slot_ids' => $deletedSlotIds, // ✅ ADD THIS
    ];
}


/**
 * Recalculate order totals
 */
private function recalculateTotals($order, array $discounts, array $serviceAmounts, float $totalAmount): array
{
    Log::info("=== RECALCULATE TOTALS STARTED ===", [
        'order_uuid' => $order->uuid,
        'total_amount' => $totalAmount,
        'discounts_count' => count($discounts)
    ]);

    $order->totals()->delete();

    $discountAmount = 0;
    $packageDiscountAmount = 0;
    $orderTotals = [];

    // Check for package discount in meta
    $packageInfo = $order->meta['applied_package'] ?? null;
    
    Log::info("📦 PACKAGE DISCOUNT PROCESSING", [
        'order_uuid' => $order->uuid,
        'has_package_in_meta' => !is_null($packageInfo),
        'package_info' => $packageInfo
    ]);
    
    if ($packageInfo) {
        $packageDetectionService = app(PackageDetectionService::class);
        $package = Package::find($packageInfo['package_id']);
        
        if ($package && $package->status) {
            $packageEligibleAmount = $packageDetectionService->calculateEligiblePackageAmount($package, $serviceAmounts);
            $packageDiscountAmount = $packageDetectionService->calculatePackageDiscount($package, $packageEligibleAmount);
            
            Log::info("✅ PACKAGE DISCOUNT APPLIED (RECALCULATE)", [
                'order_uuid' => $order->uuid,
                'package_id' => $package->id,
                'package_name' => $package->name,
                'discount_amount' => $packageDiscountAmount,
                'eligible_amount' => $packageEligibleAmount,
                'total_before_discount' => $totalAmount
            ]);
            
            // Keep package_discount_amount and matched_service_ids updated in order meta
            $currentMeta = $order->meta ?? [];
            if (isset($currentMeta['applied_package'])) {
                $currentMeta['applied_package']['package_discount_amount'] = $packageDiscountAmount;
                $currentMeta['applied_package']['matched_service_ids'] = array_values(array_intersect(
                    array_keys($serviceAmounts),
                    $package->services->pluck('id')->toArray()
                ));
                $order->meta = $currentMeta;
                $order->save();
            }
        }
    }

    // Check Agent Discount eligibility
    $agentDiscountInput = $order->meta['agent_discount'] ?? null;
    $agent = $order->agent ?? Agent::find($order->agent_id);
    $agentDiscount = $this->resolveAgentDiscount($agent, $agentDiscountInput, $totalAmount);

    $currentMeta = $order->meta ?? [];
    if ($agentDiscount) {
        $currentMeta['agent_discount'] = array_merge($agentDiscount['data'], [
            'calculated_discount_amount' => $agentDiscount['discount_value']
        ]);
    }
    if (!empty($discounts)) {
        $currentMeta['discounts'] = $discounts;
    }
    $order->meta = $currentMeta;
    $order->save();

    // Per-Service Best Discount Engine: evaluate each service individually
    $order->loadMissing(['services.service', 'services.option']);
    $totalPkgVal = 0.0;
    $totalAgentVal = 0.0;
    $totalCodeVal = 0.0;
    $lineItemDiscounts = [];

    foreach ($order->services as $os) {
        $winner = \App\Models\Invoice::resolveServiceWinningDiscount($order, $os, 1.0);
        if (!$winner) {
            $lineItemDiscounts[$os->id] = ['winner' => 'none', 'amount' => 0.0];
            continue;
        }

        $amt = abs((float)($winner['amount'] ?? 0));
        $type = $winner['type'] ?? '';

        if ($type === 'package_discount') {
            $totalPkgVal += $amt;
            $lineItemDiscounts[$os->id] = ['winner' => 'package', 'amount' => $amt, 'description' => $winner['description'] ?? ''];
        } elseif ($type === 'agent_discount') {
            $totalAgentVal += $amt;
            $lineItemDiscounts[$os->id] = ['winner' => 'agent', 'amount' => $amt, 'description' => $winner['description'] ?? ''];
        } elseif ($type === 'code_discount') {
            $totalCodeVal += $amt;
            $lineItemDiscounts[$os->id] = ['winner' => 'code', 'amount' => $amt, 'description' => $winner['description'] ?? ''];
        }
    }

    if ($totalPkgVal > 0) {
        $orderTotals[] = [
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'discount_id' => null,
            'amount' => -round($totalPkgVal, 2),
            'discount_type' => 'package',
            'discount_value' => round($totalPkgVal, 2),
            'sort_order' => 0,
            'order_service_id' => null,
        ];
    }

    if ($totalAgentVal > 0) {
        $orderTotals[] = [
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'discount_id' => null,
            'amount' => -round($totalAgentVal, 2),
            'discount_type' => 'agent',
            'discount_value' => round($totalAgentVal, 2),
            'sort_order' => 1,
            'order_service_id' => null,
        ];
    }

    if ($totalCodeVal > 0) {
        $orderTotals[] = [
            'uuid' => (string) Str::uuid(),
            'order_id' => $order->id,
            'discount_id' => null,
            'amount' => -round($totalCodeVal, 2),
            'discount_type' => 'code',
            'discount_value' => round($totalCodeVal, 2),
            'sort_order' => 2,
            'order_service_id' => null,
        ];
    }

    $discountAmount = round($totalPkgVal + $totalAgentVal + $totalCodeVal, 2);
    $currentMeta['line_item_discounts'] = $lineItemDiscounts;
    $order->meta = $currentMeta;
    $order->save();

    Log::info("Per-Service Best Discount Selection (RECALCULATE)", [
        'order_uuid' => $order->uuid,
        'pkg_discount' => $totalPkgVal,
        'agent_discount' => $totalAgentVal,
        'code_discount' => $totalCodeVal,
        'total_discount' => $discountAmount,
    ]);

    $finalAmount = $totalAmount - $discountAmount;

    Log::info("📊 RECALCULATE TOTALS SUMMARY", [
        'order_uuid' => $order->uuid,
        'total_amount' => $totalAmount,
        'total_discount' => $discountAmount,
        'final_amount' => $finalAmount,
        'order_totals_count' => count($orderTotals)
    ]);

    $orderTotals[] = [
        'uuid' => (string) Str::uuid(),
        'order_id' => $order->id,
        'amount' => $finalAmount,
        'sort_order' => 3,
        'discount_id' => null,
        'discount_type' => null,
        'discount_value' => null,
        'order_service_id' => null,
    ];

    if (!empty($orderTotals)) {
        OrderTotal::insert($orderTotals);
        Log::info("✅ ORDER TOTALS INSERTED", [
            'order_uuid' => $order->uuid,
            'totals_count' => count($orderTotals)
        ]);
    }

    $order->update(['amount' => $finalAmount]);

    Log::info("=== RECALCULATE TOTALS COMPLETED ===", [
        'order_uuid' => $order->uuid,
        'final_amount' => $finalAmount
    ]);

    return ['final_amount' => $finalAmount];
}






/**
 * Process areas
 */
private function processAreas($order, array $incomingAreas, bool $updateInvoice = true): void
{
    $existingAreas = $order->areas->keyBy('uuid');
    $processedUuids = [];

    foreach ($incomingAreas as $area) {
        $data = [
            'type' => $area['type'],
            'footage' => $area['footage'] ?? 0,
            'custom_title' => $area['custom_title'] ?? null,
        ];

        if (!empty($area['uuid']) && $existingAreas->has($area['uuid'])) {
            $existingAreas[$area['uuid']]->update($data);
            $processedUuids[] = $area['uuid'];
        } else {
            $order->areas()->create(array_merge($data, ['uuid' => (string) Str::uuid()]));
        }
    }

    // Remove areas not in incoming request
    foreach ($existingAreas as $existing) {
        if (!in_array($existing->uuid, $processedUuids)) {
            $existing->delete();
        }
    }

    // Recalculate billable square footage, service prices, and sync master/partial invoices if update_invoice is enabled
    if ($updateInvoice) {
        app(\App\Services\AreaPricingService::class)->recalculateOrderForAreaUpdate($order);
    }

    // Automatically sync total square footage to the linked property
    if ($order->property_id) {
        $property = \App\Models\Property::find($order->property_id);
        if ($property) {
            $totalFootage = $order->areas()
                ->where(function ($q) {
                    $q->whereIn('type', ['Finished', 'Subtotal'])
                      ->orWhereNotIn('type', ['Other', 'Garage', 'Patio', 'Balcony', 'Deck', 'Unfinished']);
                })
                ->sum('footage');
            if ($totalFootage > 0) {
                $property->update(['square_footage' => (int) $totalFootage]);
            }
        }
    }
}

/**
 * Check if there are significant changes worth notifying
 */
private function hasSignificantChanges(array $changes): bool
{
    return !empty($changes['services_added']) ||
           !empty($changes['services_removed']) ||
           !empty($changes['services_modified']) ||
           !empty($changes['slots_added']) ||
           !empty($changes['slots_removed']) ||
           !empty($changes['slots_modified']) ||
           $changes['price_changed'] ||
           !empty($changes['package_changed']) ||
           !empty($changes['notes_added_count']) ||
           !empty($changes['reschedule_fee']) ||
           !empty($changes['cancellation_fee']);
}

/**
 * Snapshot active billable invoice totals (subtotal, tax_amount, total) without
 * double-counting consolidated invoices alongside child service invoices.
 */
private function getActiveInvoiceTotalsSnapshot(Order $order): array
{
    $invoices = Invoice::where('order_id', $order->id)
        ->whereNotIn('status', ['void', 'refunded'])
        ->where(function ($q) {
            $q->whereNull('refunded_amount')->orWhere('refunded_amount', '=', 0);
        })
        ->with('items')
        ->get();

    if ($invoices->isEmpty()) {
        $fallback = round((float) $order->amount, 2);
        return [
            'has_invoices' => false,
            'subtotal' => $fallback,
            'tax_amount' => 0.0,
            'total' => $fallback,
        ];
    }

    $consolidated = collect();
    $serviceInvoices = collect();
    $otherInvoices = collect();

    foreach ($invoices as $inv) {
        $notes = (string) ($inv->notes ?? '');
        $isConsolidated = str_starts_with($notes, 'Consolidated');
        $isServiceInv = !$isConsolidated && (
            str_contains($notes, 'Service Invoice:') ||
            ($inv->items->where('is_extra', false)->pluck('order_service_id')->filter()->unique()->count() === 1
                && !str_starts_with($notes, 'Add-on Service Invoice')
                && !str_contains($notes, '(Difference)')
                && !stripos($notes, 'Cancellation Fee')
                && !stripos($notes, 'Reschedule Fee'))
        );

        if ($isConsolidated) {
            $consolidated->push($inv);
        } elseif ($isServiceInv) {
            $serviceInvoices->push($inv);
        } else {
            $otherInvoices->push($inv);
        }
    }

    // Use consolidated invoices when present so child service invoices are never double-counted;
    // otherwise sum service invoices. Always include standalone other invoices (add-ons, upgrades, fees).
    $billable = ($consolidated->isNotEmpty() ? $consolidated : $serviceInvoices)->merge($otherInvoices);

    return [
        'has_invoices' => true,
        'subtotal' => round((float) $billable->sum('subtotal'), 2),
        'tax_amount' => round((float) $billable->sum('tax_amount'), 2),
        'total' => round((float) $billable->sum('total'), 2),
    ];
}

/**
 * Count non-internal notes on an order without ever exposing internal note text.
 */
private function countNonInternalNotes($notes): int
{
    if (is_string($notes)) {
        $notes = json_decode($notes, true);
    }
    if (!is_array($notes)) {
        return 0;
    }

    return count(array_filter($notes, function ($note) {
        if (!is_array($note)) {
            return false;
        }
        $isInternal = (isset($note['internal']) && ($note['internal'] === 'true' || $note['internal'] === true || $note['internal'] === '1' || $note['internal'] === 1))
            || (isset($note['is_internal']) && ($note['is_internal'] === true || $note['is_internal'] === 'true' || $note['is_internal'] === 1 || $note['is_internal'] === '1'));
        return !$isInternal;
    }));
}

/**
 * Format a date/time pair into a clean human-readable schedule phrase (e.g. "Dec 25, 2026 at 2:00 PM – 3:00 PM").
 */
private function formatSlotScheduleLabel(?string $date, ?string $time): string
{
    $dateLabel = '';
    if (!empty($date)) {
        try {
            $dateLabel = Carbon::parse($date)->format('M j, Y');
        } catch (\Throwable $e) {
            $dateLabel = $date;
        }
    }

    $timeLabel = '';
    if (!empty($time)) {
        $parts = array_map('trim', explode('-', $time, 2));
        $formattedParts = [];
        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }
            try {
                $formattedParts[] = Carbon::parse($part)->format('g:i A');
            } catch (\Throwable $e) {
                $formattedParts[] = $part;
            }
        }
        $timeLabel = implode(' – ', $formattedParts);
    }

    return trim($dateLabel . ($dateLabel && $timeLabel ? ' at ' : '') . $timeLabel);
}

/**
 * Build organized, human-readable email payload (sections, flat summary, and template placeholders).
 */
private function buildOrderUpdateEmailPayload(array $changes, Order $order, array $oldLineItemDiscounts = []): array
{
    $sections = [];
    $flatSummary = [];

    $actorUser = auth()->user();
    if ($actorUser instanceof \App\Models\User) {
        $actor = 'Admin';
    } elseif ($actorUser instanceof \App\Models\Vendor) {
        $actor = trim(($actorUser->first_name ?? '') . ' ' . ($actorUser->last_name ?? '')) ?: 'Vendor';
    } elseif ($actorUser instanceof \App\Models\Agent) {
        $actor = trim(($actorUser->first_name ?? '') . ' ' . ($actorUser->last_name ?? '')) ?: 'Agent';
    } else {
        $actor = 'Admin';
    }

    // 1. Services
    $serviceItems = [];
    $servicesAddedNames = [];
    foreach ($changes['services_added'] ?? [] as $svc) {
        $name = $svc['service_name'] ?? 'Service';
        $servicesAddedNames[] = $name;
        $amountStr = isset($svc['amount']) ? ' ($' . number_format((float) $svc['amount'], 2) . ')' : '';
        $text = "{$actor} has added {$name}{$amountStr} to the order.";
        $serviceItems[] = [
            'badge' => 'Added',
            'label' => $name,
            'detail' => $amountStr ? trim($amountStr, ' ()') : null,
            'text' => $text,
            'service_id' => $svc['service_id'] ?? null,
            'vendor_ids' => array_values(array_filter([$svc['vendor_id'] ?? null])),
        ];
        $flatSummary[] = $text;
    }

    $servicesRemovedNames = [];
    foreach ($changes['services_removed'] ?? [] as $svc) {
        $name = $svc['service_name'] ?? 'Service';
        $servicesRemovedNames[] = $name;
        $text = "{$actor} has removed {$name} from the order.";
        $serviceItems[] = [
            'badge' => 'Removed',
            'label' => $name,
            'text' => $text,
            'service_id' => $svc['service_id'] ?? null,
            'vendor_ids' => array_values(array_filter([$svc['vendor_id'] ?? null])),
        ];
        $flatSummary[] = $text;
    }

    $currentMeta = is_string($order->meta) ? (json_decode($order->meta, true) ?? []) : ($order->meta ?? []);
    $newLineItemDiscounts = is_array($currentMeta['line_item_discounts'] ?? null) ? $currentMeta['line_item_discounts'] : [];

    $servicesModifiedStrings = [];
    foreach ($changes['services_modified'] ?? [] as $svc) {
        $name = $svc['service_name'] ?? 'Service';
        $osId = $svc['order_service_id'] ?? ($svc['order_service']->id ?? null);
        $oldOpt = trim((string) ($svc['old_option_title'] ?? ''));
        $newOpt = trim((string) ($svc['new_option_title'] ?? ''));
        $optionChanged = $oldOpt !== '' && $newOpt !== '' && strcasecmp($oldOpt, $newOpt) !== 0;

        $oldAmt = isset($svc['old_amount']) ? (float) $svc['old_amount'] : null;
        $newAmt = isset($svc['new_amount']) ? (float) $svc['new_amount'] : null;
        $oldDisc = ($osId && isset($oldLineItemDiscounts[$osId]['amount'])) ? (float) $oldLineItemDiscounts[$osId]['amount'] : 0.0;
        $newDisc = ($osId && isset($newLineItemDiscounts[$osId]['amount'])) ? (float) $newLineItemDiscounts[$osId]['amount'] : 0.0;
        $hasDiscount = ($oldDisc > 0.009 || $newDisc > 0.009);

        $oldEffective = $oldAmt !== null ? max(0.0, round($oldAmt - $oldDisc, 2)) : null;
        $newEffective = $newAmt !== null ? max(0.0, round($newAmt - $newDisc, 2)) : null;
        $priceChangedForSvc = $oldEffective !== null && $newEffective !== null && abs($oldEffective - $newEffective) >= 0.01;

        if ($optionChanged && $priceChangedForSvc) {
            $oldFmt = '$' . number_format($oldEffective, 2);
            $newFmt = '$' . number_format($newEffective, 2);
            $discNote = $hasDiscount ? ' after discount' : '';
            $text = "{$actor} has updated {$name} from {$oldOpt} to {$newOpt} ({$oldFmt} to {$newFmt}{$discNote}).";
        } elseif ($optionChanged) {
            $text = "{$actor} has updated {$name} from {$oldOpt} to {$newOpt}.";
        } elseif ($priceChangedForSvc) {
            $oldFmt = '$' . number_format($oldEffective, 2);
            $newFmt = '$' . number_format($newEffective, 2);
            $discNote = $hasDiscount ? ' after discount' : '';
            $text = "{$actor} has updated {$name} from {$oldFmt} to {$newFmt}{$discNote}.";
        } else {
            $text = "{$actor} has updated {$name}.";
        }

        $servicesModifiedStrings[] = $text;
        $serviceItems[] = [
            'badge' => 'Updated',
            'label' => $name,
            'text' => $text,
            'service_id' => $svc['service_id'] ?? null,
            'vendor_ids' => array_values(array_unique(array_filter([$svc['vendor_id'] ?? null, $svc['old_vendor_id'] ?? null]))),
        ];
        $flatSummary[] = $text;
    }

    if (!empty($serviceItems)) {
        $sections[] = ['title' => 'Services', 'key' => 'services', 'items' => $serviceItems];
    }

    // 2. Schedule / Slots
    // Pair removed + added slots for the same service as a single reschedule
    // (some frontend edits replace a slot without passing the previous slot's UUID).
    $rawAddedSlots = array_values($changes['slots_added'] ?? []);
    $rawRemovedSlots = array_values($changes['slots_removed'] ?? []);
    $modifiedSlots = array_values($changes['slots_modified'] ?? []);

    $matchedAddedIndexes = [];
    $remainingRemovedSlots = [];

    foreach ($rawRemovedSlots as $remSlot) {
        $remService = strtolower(trim((string) ($remSlot['service_name'] ?? '')));
        $matchIdx = null;
        if ($remService !== '') {
            foreach ($rawAddedSlots as $idx => $addSlot) {
                if (isset($matchedAddedIndexes[$idx])) {
                    continue;
                }
                $addService = strtolower(trim((string) ($addSlot['service_name'] ?? '')));
                if ($addService === $remService) {
                    $matchIdx = $idx;
                    break;
                }
            }
        }

        if ($matchIdx !== null) {
            $addSlot = $rawAddedSlots[$matchIdx];
            $matchedAddedIndexes[$matchIdx] = true;
            $modifiedSlots[] = [
                'service_id' => $addSlot['service_id'] ?? ($remSlot['service_id'] ?? null),
                'vendor_id' => $addSlot['vendor_id'] ?? null,
                'old_vendor_id' => $remSlot['vendor_id'] ?? null,
                'service_name' => $addSlot['service_name'] ?? ($remSlot['service_name'] ?? 'Service'),
                'vendor_name' => $addSlot['vendor_name'] ?? '',
                'old_vendor_name' => $remSlot['vendor_name'] ?? '',
                'date' => $addSlot['date'] ?? null,
                'time' => $addSlot['time'] ?? null,
                'old_date' => $remSlot['date'] ?? null,
                'old_time' => $remSlot['time'] ?? null,
            ];
        } else {
            $remainingRemovedSlots[] = $remSlot;
        }
    }

    $remainingAddedSlots = [];
    foreach ($rawAddedSlots as $idx => $addSlot) {
        if (!isset($matchedAddedIndexes[$idx])) {
            $remainingAddedSlots[] = $addSlot;
        }
    }

    $scheduleItems = [];
    $slotsAddedStrings = [];
    foreach ($remainingAddedSlots as $slot) {
        $svcName = $slot['service_name'] ?? 'Service';
        $when = $this->formatSlotScheduleLabel($slot['date'] ?? null, $slot['time'] ?? null);
        $text = $when
            ? "{$actor} has scheduled an appointment for {$svcName} on {$when}."
            : "{$actor} has scheduled an appointment for {$svcName}.";
        $slotsAddedStrings[] = $text;
        $scheduleItems[] = [
            'badge' => 'Scheduled',
            'label' => $svcName,
            'text' => $text,
            'service_id' => $slot['service_id'] ?? null,
            'vendor_ids' => array_values(array_filter([$slot['vendor_id'] ?? null])),
        ];
        $flatSummary[] = $text;
    }

    $slotsModifiedStrings = [];
    foreach ($modifiedSlots as $slot) {
        $svcName = $slot['service_name'] ?? 'Service';
        $oldWhen = $this->formatSlotScheduleLabel($slot['old_date'] ?? null, $slot['old_time'] ?? null);
        $newWhen = $this->formatSlotScheduleLabel($slot['date'] ?? null, $slot['time'] ?? null);
        $oldVendor = trim((string) ($slot['old_vendor_name'] ?? ''));
        $newVendor = trim((string) ($slot['vendor_name'] ?? ''));
        $vendorChanged = $oldVendor !== '' && $newVendor !== '' && $oldVendor !== $newVendor;
        $timeChanged = $oldWhen !== '' && $newWhen !== '' && $oldWhen !== $newWhen;

        if ($timeChanged) {
            $text = "{$actor} has rescheduled the appointment for {$svcName} from {$oldWhen} to {$newWhen}.";
            if ($vendorChanged) {
                $text .= " The assigned vendor was also changed from {$oldVendor} to {$newVendor}.";
            }
            $slotsModifiedStrings[] = $text;
            $scheduleItems[] = [
                'badge' => 'Rescheduled',
                'label' => $svcName,
                'text' => $text,
                'service_id' => $slot['service_id'] ?? null,
                'vendor_ids' => array_values(array_unique(array_filter([$slot['vendor_id'] ?? null, $slot['old_vendor_id'] ?? null]))),
            ];
            $flatSummary[] = $text;
        } elseif ($vendorChanged) {
            $text = "{$actor} has reassigned {$svcName} from {$oldVendor} to {$newVendor}.";
            $slotsModifiedStrings[] = $text;
            $scheduleItems[] = [
                'badge' => 'Reassigned',
                'label' => $svcName,
                'text' => $text,
                'service_id' => $slot['service_id'] ?? null,
                'vendor_ids' => array_values(array_unique(array_filter([$slot['vendor_id'] ?? null, $slot['old_vendor_id'] ?? null]))),
            ];
            $flatSummary[] = $text;
        } else {
            $text = $newWhen
                ? "{$actor} has updated the appointment for {$svcName} ({$newWhen})."
                : "{$actor} has updated the appointment for {$svcName}.";
            $slotsModifiedStrings[] = $text;
            $scheduleItems[] = [
                'badge' => 'Updated',
                'label' => $svcName,
                'text' => $text,
                'service_id' => $slot['service_id'] ?? null,
                'vendor_ids' => array_values(array_unique(array_filter([$slot['vendor_id'] ?? null, $slot['old_vendor_id'] ?? null]))),
            ];
            $flatSummary[] = $text;
        }
    }

    $slotsRemovedStrings = [];
    foreach ($remainingRemovedSlots as $slot) {
        $svcName = $slot['service_name'] ?? 'Service';
        $when = $this->formatSlotScheduleLabel($slot['date'] ?? null, $slot['time'] ?? null);
        $text = $when
            ? "{$actor} has cancelled the appointment for {$svcName} scheduled for {$when}."
            : "{$actor} has cancelled the appointment for {$svcName}.";
        $slotsRemovedStrings[] = $text;
        $scheduleItems[] = [
            'badge' => 'Cancelled',
            'label' => $svcName,
            'text' => $text,
            'service_id' => $slot['service_id'] ?? null,
            'vendor_ids' => array_values(array_filter([$slot['vendor_id'] ?? null])),
        ];
        $flatSummary[] = $text;
    }

    if (!empty($scheduleItems)) {
        $sections[] = ['title' => 'Schedule', 'key' => 'schedule', 'items' => $scheduleItems];
    }

    // 3. Package
    $packageChangeText = '';
    if (!empty($changes['package_changed'])) {
        $oldPkg = $changes['old_package'] ?? null;
        $newPkg = $changes['new_package'] ?? null;
        if ($newPkg && !$oldPkg) {
            $packageChangeText = "{$actor} has applied the {$newPkg} package.";
            $pkgItem = ['badge' => 'Applied', 'label' => $newPkg, 'text' => $packageChangeText];
        } elseif (!$newPkg && $oldPkg) {
            $packageChangeText = "{$actor} has removed the {$oldPkg} package.";
            $pkgItem = ['badge' => 'Removed', 'label' => $oldPkg, 'text' => $packageChangeText];
        } else {
            $packageChangeText = "{$actor} has changed the package from {$oldPkg} to {$newPkg}.";
            $pkgItem = ['badge' => 'Changed', 'label' => 'Package', 'text' => $packageChangeText];
        }
        $sections[] = ['title' => 'Package', 'key' => 'package', 'items' => [$pkgItem]];
        $flatSummary[] = $packageChangeText;
    }

    // 4. Late Fees (reschedule / cancellation)
    $feeItems = [];
    if (!empty($changes['reschedule_fee']) && (float) $changes['reschedule_fee'] > 0) {
        $feeFmt = '$' . number_format((float) $changes['reschedule_fee'], 2);
        $feeText = "A late reschedule fee of {$feeFmt} has been applied due to the late reschedule.";
        $feeItems[] = [
            'badge' => 'Late Fee',
            'label' => 'Late Reschedule Fee',
            'text' => $feeText,
        ];
        $flatSummary[] = $feeText;
    }
    if (!empty($changes['cancellation_fee']) && (float) $changes['cancellation_fee'] > 0) {
        $feeFmt = '$' . number_format((float) $changes['cancellation_fee'], 2);
        $feeText = "A late cancellation fee of {$feeFmt} has been applied due to the late cancellation.";
        $feeItems[] = [
            'badge' => 'Late Fee',
            'label' => 'Late Cancellation Fee',
            'text' => $feeText,
        ];
        $flatSummary[] = $feeText;
    }
    if (!empty($feeItems)) {
        $sections[] = ['title' => 'Fees', 'key' => 'fees', 'items' => $feeItems];
    }

    // 5. Pricing (invoice-based; single clean total bullet + small total tax note in brackets if applicable)
    $priceChanged = !empty($changes['price_changed']);
    $oldAmount = round((float) ($changes['old_amount'] ?? 0), 2);
    $newAmount = round((float) ($changes['new_amount'] ?? $order->amount), 2);
    $oldSub = round((float) ($changes['old_subtotal'] ?? $oldAmount), 2);
    $newSub = round((float) ($changes['new_subtotal'] ?? $newAmount), 2);
    $oldTax = round((float) ($changes['old_tax_amount'] ?? 0), 2);
    $newTax = round((float) ($changes['new_tax_amount'] ?? 0), 2);
    $usesInvoice = !empty($changes['uses_invoice_totals']);

    if ($priceChanged) {
        $totalText = 'Order total has changed from $' . number_format($oldAmount, 2) . ' to $' . number_format($newAmount, 2) . '.';
        $taxNote = ($usesInvoice && $newTax > 0) ? 'incl. $' . number_format($newTax, 2) . ' tax' : null;
        $pricingItems = [[
            'badge' => 'Total',
            'label' => 'Order Total',
            'text' => $totalText,
            'tax_note' => $taxNote,
        ]];
        $flatSummary[] = $totalText . ($taxNote ? " ({$taxNote})" : '');
        $sections[] = ['title' => 'Pricing', 'key' => 'pricing', 'items' => $pricingItems];
    }

    // 5. Notes (non-internal count only)
    $notesUpdatedText = '';
    if (!empty($changes['notes_added_count'])) {
        $count = (int) $changes['notes_added_count'];
        $notesUpdatedText = $count === 1
            ? "{$actor} has added a new note to the order."
            : "{$actor} has added {$count} new notes to the order.";
        $sections[] = [
            'title' => 'Notes',
            'key' => 'notes',
            'items' => [['badge' => 'Added', 'label' => $notesUpdatedText, 'text' => $notesUpdatedText]],
        ];
        $flatSummary[] = $notesUpdatedText;
    }

    if (empty($flatSummary)) {
        $flatSummary[] = "{$actor} has updated the order details.";
    }

    return [
        'changes_summary' => $flatSummary,
        'changes_sections' => $sections,
        'email_changes' => [
            'services_added' => $servicesAddedNames,
            'services_removed' => $servicesRemovedNames,
            'services_modified' => $servicesModifiedStrings,
            'slots_added' => $slotsAddedStrings,
            'slots_modified' => $slotsModifiedStrings,
            'slots_removed' => $slotsRemovedStrings,
            'package_change' => $packageChangeText,
            'notes_updated' => $notesUpdatedText,
            'price_changed' => $priceChanged,
            'old_amount' => $oldAmount,
            'new_amount' => $newAmount,
            'old_subtotal' => $oldSub,
            'new_subtotal' => $newSub,
            'old_tax_amount' => $oldTax,
            'new_tax_amount' => $newTax,
            'uses_invoice_totals' => $usesInvoice,
        ],
    ];
}

/**
 * Create notifications for order update
 * Converts manual change tracking into NotificationService-compatible format
 */
private function createOrderNotification($order, array $changes)
{
    // Build diff in the format NotificationService expects
    $diff = [];

    // Convert services changes to diff format
    if (!empty($changes['services_added']) || !empty($changes['services_removed']) || !empty($changes['services_modified'])) {
        $diff['services'] = [];
        
        // Services added
        foreach ($changes['services_added'] as $added) {
            $diff['services']['added_' . uniqid()] = [
                'before' => null,
                'after' => [
                    'service_name' => $added['service_name'],
                    'amount' => $added['amount'],
                ],
            ];
        }
        
        // Services removed
        foreach ($changes['services_removed'] as $removed) {
            $diff['services']['removed_' . uniqid()] = [
                'before' => [
                    'service_name' => $removed['service_name'],
                    'amount' => $removed['amount'],
                ],
                'after' => null,
            ];
        }
        
        // Services modified
        foreach ($changes['services_modified'] as $modified) {
            $diff['services']['modified_' . uniqid()] = [
                'before' => [
                    'service_name' => $modified['service_name'],
                    'amount' => $modified['old_amount'],
                ],
                'after' => [
                    'service_name' => $modified['service_name'],
                    'amount' => $modified['new_amount'],
                ],
                'changed_fields' => ['amount'],
            ];
        }
    }

    // Convert slots changes to diff format
    if (!empty($changes['slots_added']) || !empty($changes['slots_removed']) || !empty($changes['slots_modified'])) {
        $diff['slots'] = [];
        
        // Slots added
        foreach ($changes['slots_added'] as $added) {
            $diff['slots']['added_' . uniqid()] = [
                'before' => null,
                'after' => [
                    'service_name' => $added['service_name'],
                    'vendor_name' => $added['vendor_name'],
                    'date' => $added['date'],
                    'time' => $added['time'],
                ],
            ];
        }
        
        // Slots removed
        foreach ($changes['slots_removed'] as $removed) {
            $diff['slots']['removed_' . uniqid()] = [
                'before' => [
                    'service_name' => $removed['service_name'],
                    'vendor_name' => $removed['vendor_name'],
                    'date' => $removed['date'],
                    'time' => $removed['time'],
                ],
                'after' => null,
            ];
        }
        
        // Slots modified
        foreach ($changes['slots_modified'] as $modified) {
            $diff['slots']['modified_' . uniqid()] = [
                'before' => $modified,
                'after' => $modified,
                'changed_fields' => ['time'],
            ];
        }
    }

    // Add amount change if price changed
    if (!empty($changes['price_changed']) && $changes['price_changed'] === true) {
        $diff['amount'] = [
            'before' => $changes['old_amount'],
            'after' => $changes['new_amount'],
        ];
    }

    // Add package change if package was added/removed/changed
    if (!empty($changes['package_changed'])) {
        $diff['package'] = [
            'before' => $changes['old_package'],
            'after' => $changes['new_package'],
        ];
        
        // Add context about package change
        if ($changes['new_package'] && !$changes['old_package']) {
            $diff['package']['change_type'] = 'package_applied';
            $diff['package']['message'] = "Package '{$changes['new_package']}' has been automatically applied to this order";
        } elseif (!$changes['new_package'] && $changes['old_package']) {
            $diff['package']['change_type'] = 'package_removed';
            $diff['package']['message'] = "Package '{$changes['old_package']}' has been removed - services no longer match package requirements";
        } else {
            $diff['package']['change_type'] = 'package_changed';
            $diff['package']['message'] = "Package changed from '{$changes['old_package']}' to '{$changes['new_package']}'";
        }
    }

    // Call NotificationService with the constructed diff
    try {
        \App\Services\NotificationService::notifyModelChange(
            $order->fresh(['services', 'slots', 'agent', 'property']),
            'update',
            $diff
        );
        
        Log::info('Order update notification sent', [
            'order_uuid' => $order->uuid,
            'changes' => array_keys($diff),
        ]);
    } catch (\Exception $e) {
        Log::error('Failed to send order update notification', [
            'order_uuid' => $order->uuid,
            'error' => $e->getMessage(),
        ]);
    }
}



    public function destroy($uuid): JsonResponse
    {
        try {
            $user = auth()->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Unauthorized: Only administrators can delete orders.',
                ], 403);
            }

            $order = Order::with(['slots.vendor', 'agent'])->where('uuid', $uuid)->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Order not found',
                ], 404);
            }

            if (class_exists(\App\Services\GoogleCalendarService::class)) {
                $calendarService = app(\App\Services\GoogleCalendarService::class);
                foreach ($order->slots as $slot) {
                    if ($slot->google_event_id && $slot->vendor && $slot->vendor->google_access_token) {
                        try {
                            $calendarService->deleteEvent($slot->vendor, $slot->google_event_id);
                        } catch (\Throwable $e) {
                            Log::warning('Failed to delete vendor Google Calendar event on order destroy: ' . $e->getMessage());
                        }
                    }
                    if ($slot->agent_google_event_id && $order->agent && $order->agent->google_access_token) {
                        try {
                            $calendarService->deleteEvent($order->agent, $slot->agent_google_event_id);
                        } catch (\Throwable $e) {
                            Log::warning('Failed to delete agent Google Calendar event on order destroy: ' . $e->getMessage());
                        }
                    }
                }
                if ($order->agent_google_event_id && $order->agent && $order->agent->google_access_token) {
                    try {
                        $calendarService->deleteEvent($order->agent, $order->agent_google_event_id);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to delete order-level agent Google Calendar event on order destroy: ' . $e->getMessage());
                    }
                }
            }

            $order->delete();

            return response()->json([
                'success' => true,
                'data' => null,
                'message' => 'Order deleted successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ]);
        }
    }

    /**
     * Remove an unpaid service from an order directly (Admin only).
     * Synchronizes calendar events, packages, order amounts, and deletes/syncs invoices.
     */
    public function removeService(Request $request, string $uuid, string $service_uuid): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !($user instanceof \App\Models\User)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin access required.'
            ], 403);
        }

        try {
            DB::beginTransaction();

            $order = Order::with(['services.service', 'services.option', 'slots', 'property', 'agent', 'areas'])
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            $orderService = OrderService::where('order_id', $order->id)
                ->where('uuid', $service_uuid)
                ->first();

            if (!$orderService) {
                return response()->json([
                    'success' => false,
                    'message' => 'Service not found in this order.'
                ], 404);
            }

            if (strtoupper($orderService->payment_status ?? '') === 'PAID') {
                return response()->json([
                    'success' => false,
                    'message' => 'Paid services cannot be removed directly. Please refund the service first or use Cancel Service.'
                ], 422);
            }

            $serviceId = $orderService->service_id;
            $orderServiceId = $orderService->id;
            $serviceName = $orderService->service->name ?? $orderService->custom ?? 'Service';
            $serviceModel = $orderService->service;

            // 1. Delete associated calendar slot if exists
            $deletedSlotInfo = null;
            $slot = OrderSlot::where('order_id', $order->id)->where('service_id', $serviceId)->with(['vendor', 'order.agent'])->first();
            $vendor = $slot?->vendor;
            if ($slot) {
                if (class_exists(\App\Services\GoogleCalendarService::class)) {
                    $calendarService = app(\App\Services\GoogleCalendarService::class);
                    if ($slot->google_event_id && $slot->vendor && $slot->vendor->google_access_token) {
                        try {
                            $calendarService->deleteEvent($slot->vendor, $slot->google_event_id);
                        } catch (\Throwable $e) {
                            Log::warning('Failed to delete vendor calendar event on removeService: ' . $e->getMessage());
                        }
                    }
                    if ($slot->agent_google_event_id && $order->agent && $order->agent->google_access_token) {
                        try {
                            $calendarService->deleteEvent($order->agent, $slot->agent_google_event_id);
                        } catch (\Throwable $e) {
                            Log::warning('Failed to delete agent calendar event on removeService: ' . $e->getMessage());
                        }
                    }
                }
                $deletedSlotInfo = [
                    'vendor' => $slot->vendor_id,
                    'google_event_id' => $slot->google_event_id,
                    'agent' => $order->agent_id,
                    'agent_google_event_id' => $slot->agent_google_event_id,
                ];
                $slot->delete();
            }

            // 2. Find and delete individual service invoice if exists
            $serviceInvoice = Invoice::where('order_id', $order->id)
                ->whereHas('items', function ($q) use ($orderServiceId) {
                    $q->where('order_service_id', $orderServiceId);
                })
                ->where(function ($q) {
                    $q->where('notes', 'like', 'Service Invoice:%')
                      ->orWhere('notes', 'like', '%Invoice (%');
                })
                ->first();

            if ($serviceInvoice) {
                if ($serviceInvoice->status === 'paid' || (float)$serviceInvoice->paid_amount > 0) {
                    DB::rollBack();
                    return response()->json([
                        'success' => false,
                        'message' => 'This service has an associated paid invoice. Please refund the invoice first.'
                    ], 422);
                }

                if ($serviceInvoice->quickbooks_invoice_id) {
                    try {
                        app(\App\Services\QuickBooksService::class)->voidInvoice($serviceInvoice->quickbooks_invoice_id);
                    } catch (\Throwable $e) {
                        Log::warning('Failed to void service invoice in QuickBooks: ' . $e->getMessage());
                    }
                }

                $serviceInvoice->items()->delete();
                $serviceInvoice->delete();
            }

            // 3. Clean up any associated Design & Print PrintRequest and delete the OrderService record
            try {
                PrintRequestController::handleDesignAndPrintServiceRemoved($orderService);
            } catch (\Throwable $prEx) {
                Log::warning('Failed handling Design & Print PrintRequest on removeService: ' . $prEx->getMessage());
            }

            $orderService->delete();

            // 4. Re-evaluate Package Discounts with remaining services
            $remainingServices = OrderService::where('order_id', $order->id)->get();
            $remainingServiceIds = $remainingServices->pluck('service_id')->toArray();
            $totalRemainingBase = (float)$remainingServices->sum('amount');
            $existingPackageInfo = $order->meta['applied_package'] ?? null;

            $serviceAmounts = [];
            foreach ($remainingServices as $rs) {
                $serviceAmounts[$rs->service_id] = (float)$rs->amount;
            }

            $packageDetectionService = app(PackageDetectionService::class);
            $packageEvaluation = $packageDetectionService->evaluatePackageForUpdate(
                $remainingServiceIds,
                $existingPackageInfo,
                $order->organization_id,
                $serviceAmounts
            );

            $currentMeta = $order->meta ?? [];
            if ($packageEvaluation['should_apply'] && $packageEvaluation['package']) {
                $packageEligibleAmount = $packageDetectionService->calculateEligiblePackageAmount(
                    $packageEvaluation['package'],
                    $serviceAmounts
                );
                $packageDiscountAmount = $packageDetectionService->calculatePackageDiscount(
                    $packageEvaluation['package'],
                    $packageEligibleAmount
                );
                $matchedServiceIds = array_values(array_intersect(
                    $remainingServiceIds,
                    $packageEvaluation['package']->services->pluck('id')->toArray()
                ));
                $packageInfo = $packageDetectionService->getPackageInfo(
                    $packageEvaluation['package'],
                    $matchedServiceIds,
                    $packageDiscountAmount
                );
                $order->package_id = $packageEvaluation['package']->id;
                $currentMeta['applied_package'] = $packageInfo;
            } else {
                $order->package_id = null;
                unset($currentMeta['applied_package']);
            }

            $order->meta = $currentMeta;
            $order->save();

            // 5. Recalculate totals and amounts using existing recalculateTotals logic

            $existingDiscounts = OrderTotal::where('order_id', $order->id)
                ->whereNotNull('discount_id')
                ->with('discount')
                ->get()
                ->map(function ($ot) {
                    return [
                        'discount_id' => $ot->discount?->uuid,
                        'value' => (float)$ot->discount_value,
                        'type' => $ot->discount_type,
                    ];
                })
                ->filter(fn($d) => !empty($d['discount_id']))
                ->values()
                ->toArray();

            $this->recalculateTotals($order, $existingDiscounts, $serviceAmounts, $totalRemainingBase);

            // 6. Synchronize consolidated invoices (removes deleted service item and recalculates totals)
            Invoice::syncOrderInvoices($order);

            // 7. Sync order payment status
            Invoice::syncOrderStatus($order);

            DB::commit();

            // 8. Dispatch Google Calendar event deletion
            if ($deletedSlotInfo) {
                try {
                    \App\Jobs\SyncOrderCalendarEvents::dispatch($order->id, [$deletedSlotInfo]);
                } catch (\Throwable $e) {
                    Log::warning('Failed to dispatch SyncOrderCalendarEvents on removeService: ' . $e->getMessage());
                }
            }

            // 9. Dispatch service cancellation/removal notification email
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                try {
                    $notificationSlot = $slot ?: new OrderSlot([
                        'order_id' => $order->id,
                        'service_id' => $serviceId,
                        'date' => now()->toDateString(),
                        'start_time' => 'N/A',
                        'end_time' => 'N/A',
                    ]);
                    $notificationSlot->setRelation('order', $order);
                    $order->loadMissing(['agent', 'property', 'organization']);
                    if ($serviceModel) {
                        $notificationSlot->setRelation('service', $serviceModel);
                    }
                    if ($vendor) {
                        $notificationSlot->setRelation('vendor', $vendor);
                    }

                    $recipients = [];
                    // Admin
                    $adminEmail = $order->organization ? $order->organization->contact_email : null;
                    if (!$adminEmail) {
                        $adminEmail = config('mail.from.address', 'support@bcfpsoftware.com');
                    }
                    $recipients[] = [
                        'email' => $adminEmail,
                        'name' => 'Admin',
                        'role' => 'admin',
                    ];

                    // Agent
                    if ($order->agent && $order->agent->email) {
                        $recipients[] = [
                            'email' => $order->agent->email,
                            'name' => trim($order->agent->first_name . ' ' . $order->agent->last_name),
                            'role' => 'agent',
                            'model' => $order->agent,
                        ];
                    }

                    // Vendor (if assigned)
                    if ($vendor && !empty($vendor->email)) {
                        $recipients[] = [
                            'email' => $vendor->email,
                            'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                            'role' => 'vendor',
                            'model' => $vendor,
                        ];
                    }

                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $notificationSlot, [
                        'recipients' => $recipients,
                        'data' => [
                            'cancellation_reason' => "Service '{$serviceName}' removed from order #{$order->id}",
                            'service_name' => $serviceName,
                        ]
                    ]);
                } catch (\Throwable $notifErr) {
                    Log::warning('Failed to dispatch service cancellation notification on removeService: ' . $notifErr->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Service '{$serviceName}' removed successfully.",
                'data' => [
                    'order_uuid' => $order->uuid,
                    'new_amount' => $order->fresh()->amount,
                    'remaining_services' => $remainingServices->count()
                ]
            ]);

        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Service Removal Error: ' . $e->getMessage(), [
                'order_uuid' => $uuid,
                'service_uuid' => $service_uuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while removing the service: ' . $e->getMessage()
            ], 500);
        }
    }

    public function previewRemoveService(Request $request, string $uuid, string $service_uuid): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !($user instanceof \App\Models\User)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin access required.'
            ], 403);
        }

        try {
            $order = Order::with(['services.service', 'services.option', 'property', 'agent', 'areas'])
                ->where('uuid', $uuid)
                ->first();

            if (!$order) {
                return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
            }

            $orderService = OrderService::with('service')
                ->where('order_id', $order->id)
                ->where('uuid', $service_uuid)
                ->first();

            if (!$orderService) {
                return response()->json(['success' => false, 'message' => 'Service not found in this order.'], 404);
            }

            $serviceName = $orderService->service->name ?? $orderService->custom ?? 'Service';
            $basePrice = (float)$orderService->amount;

            $slot = OrderSlot::where('order_id', $order->id)->where('service_id', $orderService->service_id)->with('vendor')->first();
            $vendor = $slot?->vendor;
            $vendorPayload = $vendor ? [
                'uuid' => $vendor->uuid,
                'name' => trim(($vendor->first_name ?? '') . ' ' . ($vendor->last_name ?? '')),
                'email' => $vendor->email,
            ] : null;
            $agentPayload = $order->agent ? [
                'name' => trim(($order->agent->first_name ?? '') . ' ' . ($order->agent->last_name ?? '')),
                'email' => $order->agent->email,
            ] : null;

            // Check if there are individual service invoice(s)
            $serviceInvoices = Invoice::where('order_id', $order->id)
                ->whereHas('items', function ($q) use ($orderService) {
                    $q->where('order_service_id', $orderService->id);
                })
                ->where(function ($q) {
                    $q->where('notes', 'like', 'Service Invoice:%')
                      ->orWhere('notes', 'like', '%Invoice (%');
                })
                ->get();

            if ($serviceInvoices->isNotEmpty()) {
                $subtotal = (float)$serviceInvoices->sum('subtotal');
                $taxAmount = (float)$serviceInvoices->sum('tax_amount');
                $finalTotal = (float)$serviceInvoices->sum('total');
                $discountAmount = max(0.0, round($basePrice - $subtotal, 2));
                $taxRate = (float)($serviceInvoices->first()->tax_rate ?? 5.0);

                return response()->json([
                    'success' => true,
                    'data' => [
                        'service_name' => $serviceName,
                        'base_price' => $basePrice,
                        'discount_amount' => $discountAmount,
                        'tax_rate' => $taxRate,
                        'tax_amount' => round($taxAmount, 2),
                        'final_total' => round($finalTotal, 2),
                        'invoice_type' => 'individual',
                        'invoice_number' => $serviceInvoices->map(fn($i) => '#' . ($i->invoice_number ?? $i->id))->implode(', '),
                        'slot_uuid' => $slot?->uuid,
                        'vendor' => $vendorPayload,
                        'agent' => $agentPayload,
                    ]
                ]);
            }

            // Consolidated invoice preview
            $activeInvoice = Invoice::where('order_id', $order->id)
                ->where('status', '!=', 'paid')
                ->where('status', '!=', 'void')
                ->where('status', '!=', 'refunded')
                ->first();

            $taxRate = 5.0; // default 5% GST in BC
            if ($activeInvoice && $activeInvoice->tax_rate) {
                $taxRate = (float)$activeInvoice->tax_rate;
            }

            // Check package discount impact
            $remainingServices = OrderService::where('order_id', $order->id)->where('id', '!=', $orderService->id)->get();
            $remainingServiceIds = $remainingServices->pluck('service_id')->toArray();
            $totalRemainingBase = (float)$remainingServices->sum('amount');
            $existingPackageInfo = $order->meta['applied_package'] ?? null;

            $remainingServiceAmounts = [];
            foreach ($remainingServices as $rs) {
                $remainingServiceAmounts[$rs->service_id] = (float)$rs->amount;
            }

            $packageDetectionService = app(PackageDetectionService::class);
            $packageEvaluation = $packageDetectionService->evaluatePackageForUpdate(
                $remainingServiceIds,
                $existingPackageInfo,
                $order->organization_id,
                $remainingServiceAmounts
            );

            $oldDiscount = 0.0;
            if ($existingPackageInfo && (isset($existingPackageInfo['package_discount_amount']) || isset($existingPackageInfo['discount_amount']))) {
                $oldDiscount = (float)($existingPackageInfo['package_discount_amount'] ?? $existingPackageInfo['discount_amount']);
            }

            $newDiscount = 0.0;
            if ($packageEvaluation['should_apply'] && $packageEvaluation['package']) {
                $eligibleAmount = $packageDetectionService->calculateEligiblePackageAmount(
                    $packageEvaluation['package'],
                    $remainingServiceAmounts
                );
                $newDiscount = (float)$packageDetectionService->calculatePackageDiscount(
                    $packageEvaluation['package'],
                    $eligibleAmount
                );
            }

            $existingDiscounts = OrderTotal::where('order_id', $order->id)
                ->whereNotNull('discount_id')
                ->get();
            $couponDiscountPortion = 0.0;
            $orderTotalBase = (float)$order->services->sum('amount');
            if ($orderTotalBase > 0) {
                foreach ($existingDiscounts as $ed) {
                    $couponDiscountPortion += abs((float)$ed->amount) * ($basePrice / $orderTotalBase);
                }
            }

            $packageDiscountPortion = max(0.0, $oldDiscount - $newDiscount);
            $totalDiscountOnService = round($packageDiscountPortion + $couponDiscountPortion, 2);

            $taxableAmount = max(0.0, $basePrice - $totalDiscountOnService);
            $taxAmount = round($taxableAmount * ($taxRate / 100), 2);
            $finalTotal = round($taxableAmount + $taxAmount, 2);

            return response()->json([
                'success' => true,
                'data' => [
                    'service_name' => $serviceName,
                    'base_price' => $basePrice,
                    'discount_amount' => $totalDiscountOnService,
                    'tax_rate' => $taxRate,
                    'tax_amount' => $taxAmount,
                    'final_total' => $finalTotal,
                    'invoice_type' => 'consolidated',
                    'invoice_number' => $activeInvoice ? ('#' . ($activeInvoice->invoice_number ?? $activeInvoice->id)) : null,
                    'slot_uuid' => $slot?->uuid,
                    'vendor' => $vendorPayload,
                    'agent' => $agentPayload,
                ]
            ]);

        } catch (\Throwable $e) {
            Log::error('Service Removal Preview Error: ' . $e->getMessage(), [
                'order_uuid' => $uuid,
                'service_uuid' => $service_uuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while generating service removal preview: ' . $e->getMessage()
            ], 500);
        }
    }

    public function IsOrderServiceCompleted(Request $request): JsonResponse
    {
        $validator = Validator::make($request->all(), [
            'order_uuid' => 'required|exists:orders,uuid',
            'orderservice_uuid' => 'required|exists:order_services,uuid',
            'is_completed' => 'required|boolean',
            'skip_email' => 'nullable|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $validator->errors(),
            ], 422);
        }

        $order = Order::where('uuid', $request->order_uuid)->first();
        $orderService = OrderService::where('uuid', $request->orderservice_uuid)
                                    ->where('order_id', $order->id)
                                    ->first();

        if (!$orderService) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Order service not found for this order',
            ], 404);
        }

        $wasCompleted = (bool) $orderService->is_completed;
        $isNowCompleted = (bool) $request->is_completed;
        $orderService->update([
            'is_completed' => $isNowCompleted,
            'completed_at' => $isNowCompleted ? ($orderService->completed_at ?? now()) : null,
        ]);

        // If newly marked as completed, trigger in-app notification and email to agent
        if (!$wasCompleted && (bool) $request->is_completed) {
            try {
                $orderService->loadMissing(['order.agent', 'order.property', 'service']);
                $actor = auth()->user();

                // 1. In-app notification
                \App\Services\NotificationService::notifyServiceCompleted($orderService, $actor);

                // 2. Email dispatch via EmailDispatchService
                // Only send service_completed email if explicitly requested (e.g. notify_agent = true)
                // This prevents automatic emails when admins or vendors toggle completion status
                $shouldSendEmail = (filter_var($request->input('notify_agent', false), FILTER_VALIDATE_BOOLEAN) ||
                                   filter_var($request->input('inform_agent', false), FILTER_VALIDATE_BOOLEAN))
                                   && !filter_var($request->input('skip_email', false), FILTER_VALIDATE_BOOLEAN)
                                   && !filter_var($request->input('suppress_email', false), FILTER_VALIDATE_BOOLEAN);

                if ($shouldSendEmail && $order) {
                    $tourIds = $order->tours()->pluck('id');
                    if ($tourIds->isNotEmpty()) {
                        $hasMedia = \App\Models\TourFile::whereIn('tour_id', $tourIds)
                            ->where('service_id', $orderService->service_id)
                            ->exists()
                            || \App\Models\TourLink::whereIn('tour_id', $tourIds)
                            ->where(function ($q) use ($orderService) {
                                $q->where('service_id', $orderService->service_id);
                                $serviceName = strtolower($orderService->service?->name ?? '');
                                if (str_contains($serviceName, 'matterport') || str_contains($serviceName, '3d')) {
                                    $q->orWhereNull('service_id');
                                }
                            })
                            ->exists();

                        if ($hasMedia) {
                            $shouldSendEmail = false;
                        }
                    }
                }

                if ($shouldSendEmail) {
                    app(\App\Services\EmailDispatchService::class)->dispatch('service_completed', $orderService, [
                        'order' => $order,
                        'service' => $orderService->service,
                        'completed_by' => $actor ? (trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->name ?? 'Team')) : 'Team',
                    ]);
                }
            } catch (\Throwable $notifErr) {
                Log::error("Failed sending service completion notification: " . $notifErr->getMessage(), [
                    'exception' => $notifErr,
                    'order_service_uuid' => $orderService->uuid,
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'is_completed' => $orderService->is_completed,
            ],
            'message' => 'Service marked as completed: ' . ($orderService->is_completed ? 'true' : 'false'),
        ]);
    }

    public function updateOrderServiceMediaAccess(Request $request): JsonResponse
    {
        $user = auth()->user();
        if (!($user instanceof \App\Models\User) && !($user instanceof \App\Models\Vendor)) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Unauthorized',
            ], 403);
        }

        $validator = Validator::make($request->all(), [
            'order_uuid' => 'required|exists:orders,uuid',
            'orderservice_uuid' => 'required|exists:order_services,uuid',
            'media_access' => 'required|boolean',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $validator->errors(),
            ], 422);
        }

        $order = Order::where('uuid', $request->order_uuid)->first();
        $orderService = OrderService::where('uuid', $request->orderservice_uuid)
                                    ->where('order_id', $order->id)
                                    ->first();

        if (!$orderService) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Order service not found for this order',
            ], 404);
        }

        $mediaAccessChanged = $orderService->media_access !== (bool)$request->media_access;
        $orderService->update(['media_access' => $request->media_access]);

        if ($mediaAccessChanged) {
            try {
                $targetFileIds = \App\Models\TourFile::where('service_id', $orderService->service_id)
                    ->whereHas('tour', function($q) use ($order) {
                        $q->where('order_id', $order->id);
                    })
                    ->where('type', 'photo')
                    ->pluck('id')
                    ->toArray();

                if (!empty($targetFileIds)) {
                    \App\Services\MediaProcessingService::dispatchOrderReprocessing($order, true, $targetFileIds);
                    Log::info('Triggered image reprocessing after service media access change', [
                        'order_id' => $order->id,
                        'service_id' => $orderService->service_id,
                        'media_access' => $orderService->media_access,
                        'photo_count' => count($targetFileIds),
                    ]);
                }
            } catch (\Throwable $e) {
                Log::error('Failed to trigger image reprocessing after service media access change', [
                    'order_id' => $order->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return response()->json([
            'success' => true,
            'data' => [
                'orderservice_uuid' => $orderService->uuid,
                'media_access' => $orderService->media_access,
            ],
            'message' => 'Media access updated successfully: ' . ($orderService->media_access ? 'unlocked' : 'locked'),
        ]);
    }

    /**
     * Send uploaded media to client (Agent)
     * Triggers the media_uploaded email and in-app notification,
     * marks the service(s) as completed, and records delivery history.
     *
     * Accessible by Admin and Vendor (if vendor does not require admin approval).
     */
    public function sendMediaToClient(Request $request, $uuid = null): JsonResponse
    {
        $orderUuid = $uuid ?? $request->input('order_uuid') ?? $request->input('uuid');

        $validator = Validator::make(array_merge($request->all(), ['order_uuid' => $orderUuid]), [
            'order_uuid' => 'required|exists:orders,uuid',
            'service_uuid' => 'nullable|string',
            'service_id' => 'nullable',
            'custom_message' => 'nullable|string|max:2000',
            'recipient_emails' => 'nullable|array',
            'recipient_emails.*' => 'email',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => 'Validation error',
                'errors' => $validator->errors(),
            ], 422);
        }

        $user = auth()->user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthenticated',
            ], 401);
        }

        // If authenticated user is an Agent, they cannot send to client
        if ($user instanceof \App\Models\Agent) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Clients cannot trigger media delivery.',
            ], 403);
        }

        // Find Order with needed relations
        $order = Order::withoutGlobalScopes()
            ->where('uuid', $orderUuid)
            ->with(['agent', 'property', 'organization', 'services.service', 'services.option'])
            ->first();

        if (!$order) {
            return response()->json([
                'success' => false,
                'message' => 'Order not found',
            ], 404);
        }

        // If user is a Vendor:
        // 1. Verify vendor is assigned to this order or one of its services
        // 2. Verify vendor does not require review (if review_files == true, vendor must submit for admin approval)
        if ($user instanceof \App\Models\Vendor) {
            $isAssigned = ($order->vendor_id && $order->vendor_id == $user->id)
                || $order->slots()->where('vendor_id', $user->id)->exists()
                || (!empty($user->uuid) && $order->services()->where('vendor_id', $user->uuid)->exists());

            if (!$isAssigned) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized: You are not assigned to this order.',
                ], 403);
            }

            if (!empty($user->review_files)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Your uploaded media requires Admin Approval before sending to the client. Please submit your files for admin review.',
                ], 403);
            }
        }

        // Find Tour
        $tour = $order->tours()->first() 
            ?? Tour::where('order_id', $order->id)->first()
            ?? Tour::where('uuid', $order->uuid)->first();

        if (!$tour) {
            return response()->json([
                'success' => false,
                'message' => 'No tour record found for this order. Please upload media first.',
            ], 422);
        }

        // Resolve Service if specified
        $serviceUuid = $request->input('service_uuid');
        $serviceIdInput = $request->input('service_id');
        $targetService = null;
        $targetOrderService = null;

        if (!empty($serviceUuid)) {
            $targetService = Service::where('uuid', $serviceUuid)->first();
        } elseif (!empty($serviceIdInput)) {
            $targetService = is_numeric($serviceIdInput) 
                ? Service::find((int) $serviceIdInput)
                : Service::where('uuid', $serviceIdInput)->first();
        }

        if ($targetService) {
            $targetOrderService = OrderService::where('order_id', $order->id)
                ->where('service_id', $targetService->id)
                ->first();
        }

        // Count approved files and links
        $filesQuery = TourFile::where('tour_id', $tour->id)
            ->where('is_admin_approved', true)
            ->where('is_hidden', false);

        $linksQuery = TourLink::where('tour_id', $tour->id)
            ->where('is_admin_approved', true);

        if ($targetService) {
            $filesQuery->where('service_id', $targetService->id);
            $linksQuery->where('service_id', $targetService->id);
        }

        $approvedFilesCount = $filesQuery->count();
        $approvedLinksCount = $linksQuery->count();
        $totalApprovedCount = $approvedFilesCount + $approvedLinksCount;

        if ($totalApprovedCount === 0) {
            return response()->json([
                'success' => false,
                'message' => 'No approved media files or links found to send. Please make sure files are uploaded and approved before sending to the client.',
            ], 422);
        }

        // Auto-select (is_agent_approved = true) admin-approved photos when count <= package quantity.
        // If count > package quantity, leave them for the agent to select manually.
        try {
            $orderServicesToCheck = $targetOrderService
                ? collect([$targetOrderService])
                : $order->services;

            $autoReprocessPhotoIds = [];
            foreach ($orderServicesToCheck as $os) {
                $svc = $os->service;
                if (!$svc) {
                    continue;
                }
                $sName = strtolower((string) ($svc->name ?? ''));
                $cName = strtolower((string) ($svc->category?->name ?? ''));
                $optTitle = strtolower((string) ($os->option?->title ?? ''));

                $isQuote = str_contains($sName, 'quote') || str_contains($optTitle, 'free quote') || str_contains($sName, 'free');
                $isFloorPlan = str_contains($sName, 'floor') || str_contains($cName, 'floor');
                $isPrintFlyer = !$isQuote && (str_contains($cName, 'print') || str_contains($sName, 'flyer') || str_contains($sName, 'feature sheet') || str_contains($sName, 'print'));

                if ($isQuote || $isFloorPlan) {
                    continue;
                }

                $packageQty = $isPrintFlyer ? 1 : (int) ($os->option?->quantity ?? 0);
                if ($packageQty <= 0) {
                    continue;
                }

                $approvedPhotos = TourFile::where('tour_id', $tour->id)
                    ->where('service_id', $os->service_id)
                    ->where('type', 'photo')
                    ->where('is_admin_approved', true)
                    ->where('is_hidden', false)
                    ->get();

                if ($approvedPhotos->isNotEmpty() && $approvedPhotos->count() <= $packageQty) {
                    $toApprove = $approvedPhotos->filter(fn ($f) => !$f->is_agent_approved);
                    if ($toApprove->isNotEmpty()) {
                        $toApproveIds = $toApprove->pluck('id')->all();
                        TourFile::whereIn('id', $toApproveIds)->update(['is_agent_approved' => true]);

                        if (!$order->release_media_before_payment) {
                            foreach ($toApprove as $photoFile) {
                                if ($photoFile->is_paid) {
                                    $autoReprocessPhotoIds[] = $photoFile->id;
                                }
                            }
                        }
                    }
                }
            }

            if (!empty($autoReprocessPhotoIds)) {
                \App\Services\MediaProcessingService::dispatchOrderReprocessing(
                    $order,
                    true,
                    array_values(array_unique($autoReprocessPhotoIds))
                );
            }
        } catch (\Throwable $autoApproveErr) {
            Log::warning('Failed auto agent-approving photos on sendMediaToClient: ' . $autoApproveErr->getMessage(), [
                'order_id' => $order->id,
            ]);
        }

        // Mark corresponding OrderService(s) as completed
        if ($targetOrderService) {
            $targetOrderService->update([
                'is_completed' => true,
                'completed_at' => $targetOrderService->completed_at ?? now(),
            ]);
        } else {
            // If sending all media, mark all order services that have approved media as completed
            $servicesWithMedia = TourFile::where('tour_id', $tour->id)
                ->where('is_admin_approved', true)
                ->whereNotNull('service_id')
                ->pluck('service_id')
                ->unique();

            if ($servicesWithMedia->isNotEmpty()) {
                OrderService::where('order_id', $order->id)
                    ->whereIn('service_id', $servicesWithMedia)
                    ->where(function ($q) {
                        $q->where('is_completed', false)->orWhereNull('completed_at');
                    })
                    ->update([
                        'is_completed' => true,
                        'completed_at' => now(),
                    ]);
            }
        }

        // Determine sender name
        $senderName = trim(($user->first_name ?? '') . ' ' . ($user->last_name ?? ''));
        if (empty($senderName)) {
            $senderName = $user->name ?? ($user instanceof \App\Models\Vendor ? 'Vendor' : 'Admin');
        }

        $serviceName = $targetService ? $targetService->name : 'Media Package';
        $customMessage = $request->input('custom_message');

        // 1. In-App Notification to Agent
        try {
            NotificationService::notifyMediaReady(
                $tour,
                $targetService,
                $user,
                $totalApprovedCount,
                'approved'
            );
        } catch (\Throwable $notifErr) {
            Log::error("Failed creating in-app notification on sendMediaToClient: " . $notifErr->getMessage(), [
                'order_id' => $order->id,
                'error' => $notifErr,
            ]);
        }

        // 2. If sent by Vendor, notify Admin
        if ($user instanceof \App\Models\Vendor) {
            try {
                Notification::create([
                    'uuid' => (string) Str::uuid(),
                    'organization_id' => $order->organization_id,
                    'source' => 'Order',
                    'source_id' => $order->uuid,
                    'type' => 'vendor_media_delivered',
                    'description' => "Vendor {$senderName} sent {$serviceName} ({$totalApprovedCount} items) to client for Order #{$order->id} ({$order->property_address})",
                    'role' => 'admin',
                    'created_by_name' => $senderName,
                    'meta_data' => [
                        'order_id' => $order->id,
                        'order_uuid' => $order->uuid,
                        'service_id' => $targetService?->uuid,
                        'service_name' => $serviceName,
                        'media_count' => $totalApprovedCount,
                        'sent_by' => $senderName,
                    ],
                ]);
            } catch (\Throwable $adminNotifErr) {
                Log::error("Failed notifying admin of vendor media delivery: " . $adminNotifErr->getMessage());
            }
        }

        // 3. Email Dispatch via EmailDispatchService
        $emailDispatched = false;
        try {
            $orderOrg = $order->organization ?: app(EmailDispatchService::class)->resolveOrganization($order);
            if ($orderOrg && !$orderOrg->relationLoaded('domains')) {
                $orderOrg->load('domains');
            }

            $dispatchOptions = [
                'order' => $order,
                'organization' => $orderOrg,
                'service' => $targetService,
                'service_name' => $serviceName,
                'media_count' => $totalApprovedCount,
                'uploaded_by' => $senderName,
                'is_approved' => true,
                'custom_message' => $customMessage,
                'force' => true,
            ];

            // If custom recipient emails specified, pass them
            if ($request->has('recipient_emails') && is_array($request->input('recipient_emails'))) {
                $recipients = [];
                foreach ($request->input('recipient_emails') as $email) {
                    if (filter_var($email, FILTER_VALIDATE_EMAIL)) {
                        $recipients[] = [
                            'email' => $email,
                            'name' => $order->agent ? trim(($order->agent->first_name ?? '') . ' ' . ($order->agent->last_name ?? '')) : 'Valued Customer',
                            'role' => 'agent',
                            'model' => $order->agent,
                        ];
                    }
                }
                if (!empty($recipients)) {
                    $dispatchOptions['recipients'] = $recipients;
                }
            } else {
                // Ensure Agent is explicitly included as the primary recipient
                if ($order->agent && !empty($order->agent->email)) {
                    $dispatchOptions['recipients'] = [
                        [
                            'email' => $order->agent->email,
                            'name' => trim(($order->agent->first_name ?? '') . ' ' . ($order->agent->last_name ?? '')) ?: 'Valued Customer',
                            'role' => 'agent',
                            'model' => $order->agent,
                        ]
                    ];
                }
            }

            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                Log::info("sendMediaToClient: Dispatching media_uploaded email for Order #{$order->id} (uuid: {$order->uuid}) to agent: " . ($order->agent?->email ?? 'none'));

                $emailDispatched = app(EmailDispatchService::class)->dispatch(
                    'media_uploaded',
                    $tour,
                    $dispatchOptions
                );

                Log::info("sendMediaToClient: EmailDispatchService returned " . ($emailDispatched ? 'SUCCESS' : 'FAILED/SKIPPED'));
            } else {
                Log::info("sendMediaToClient: Email dispatch suppressed by request flag for Order #{$order->id}");
            }
        } catch (\Throwable $emailErr) {
            Log::error("Failed dispatching media_uploaded email on sendMediaToClient: " . $emailErr->getMessage(), [
                'order_id' => $order->id,
                'error' => $emailErr,
            ]);
        }

        // 4. Update order meta with delivery history
        $meta = is_array($order->meta) ? $order->meta : (json_decode($order->meta, true) ?? []);
        $history = $meta['media_delivery_history'] ?? [];
        $deliveryRecord = [
            'sent_at' => now()->toIsoString(),
            'sent_by_name' => $senderName,
            'sent_by_role' => ($user instanceof \App\Models\Vendor) ? 'vendor' : 'admin',
            'sent_by_id' => $user->id ?? $user->uuid ?? null,
            'service_id' => $targetService?->id,
            'service_name' => $serviceName,
            'media_count' => $totalApprovedCount,
            'email_dispatched' => $emailDispatched,
            'custom_message' => $customMessage,
        ];
        $history[] = $deliveryRecord;
        $meta['media_delivery_history'] = $history;
        $meta['last_media_sent_to_client'] = $deliveryRecord;
        $order->update(['meta' => $meta]);

        $responseMessage = $emailDispatched
            ? "Media for '{$serviceName}' successfully sent to the client."
            : "Media marked as delivered, but email notification could not be dispatched (agent email missing or service unreachable).";

        return response()->json([
            'success' => true,
            'message' => $responseMessage,
            'data' => [
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'service_name' => $serviceName,
                'media_count' => $totalApprovedCount,
                'email_dispatched' => $emailDispatched,
                'delivery' => $deliveryRecord,
            ],
        ]);
    }


    // public function getOrderTourData($uuid): JsonResponse
    // {
    //     try {
    //         $order = Order::where('uuid', $uuid)->with('property','tours.files','tours.files.service.category','tours.snapshots','agent:id,uuid,first_name,last_name,email,primary_phone,company_name,avatar,company_logo,company_banner,website')->first();

    //         if (!$order) {
    //             return response()->json([
    //                 'success' => false,
    //                 'data' => null,
    //                 'message' => 'Order not found',
    //             ], 404);
    //         }

            

    //         return response()->json([
    //             'success' => true,
    //             'data' => $order,
    //             'message' => 'Tour data retrieved successfully',
    //         ]);
    //     } catch (\Throwable $e) {
    //         return response()->json([
    //             'success' => false,
    //             'data' => null,
    //             'message' => 'Error: ' . $e->getMessage(),
    //         ], 500);
    //     }
    // }
    public function getOrderTourData($uuid): JsonResponse
    {
        try {
            $order = Order::where('uuid', $uuid)
                ->with([
                    'property',
                    'tours',
                    'agent:id,uuid,organization_id,first_name,last_name,email,primary_phone,company_name,avatar,company_logo,company_banner,website',
                    'agent.organization',
                    'organization'
                ])
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Order not found',
                ], 404);
            }

            //  Block if any tour is not published
            $hasUnpublishedTour = $order->tours->contains(function ($tour) {
                return !$tour->is_publish;
            });

            if ($hasUnpublishedTour) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'Tour is not published by its owner or agent yet.',
                ], 403);
            }

            // Load heavy relations ONLY after publish check
            $order->load([
                'tours.files' => function($query) {
                    $query->where('is_hidden', false);
                },
                'tours.files.service.category',
                'tours.snapshots' => function($query) {
                    $query->where('is_hidden', false);
                },
                'tours.links' => function($query) {
                    $query->where('is_hidden', false);
                },
            ]);

            $authUser = auth('api')->user() ?: auth('vendor-api')->user();
            $isAdminOrVendor = $authUser instanceof \App\Models\User || $authUser instanceof \App\Models\Vendor;

            $isPaidOrder = $order->payment_status === 'PAID' || (bool) $order->release_media_before_payment;
            if (!$isPaidOrder) {
                $mainInvoices = Invoice::where('order_id', $order->id)
                    ->whereNotIn('status', ['void', 'cancelled', 'canceled'])
                    ->with('items')
                    ->get()
                    ->filter(function (Invoice $invoice) {
                        $notes = strtolower((string) $invoice->notes);
                        $invoiceType = strtolower((string) $invoice->invoice_type);

                        if (
                            $invoiceType === 'renewal' ||
                            str_contains($notes, 'hosting renewal') ||
                            str_contains($notes, 'matterport renewal') ||
                            str_contains($notes, 'tour hosting renewal')
                        ) {
                            return false;
                        }

                        if (
                            $invoice->is_main ||
                            in_array($invoiceType, ['main', 'consolidated'], true) ||
                            str_contains($notes, 'consolidated') ||
                            str_contains($notes, 'main invoice') ||
                            str_contains($notes, 'add-on service invoice') ||
                            str_contains($notes, 'order invoice')
                        ) {
                            return true;
                        }

                        if (str_contains($notes, 'service invoice')) {
                            return false;
                        }

                        $items = $invoice->items;
                        $distinctServiceIds = $items
                            ->where('is_extra', false)
                            ->pluck('order_service_id')
                            ->filter()
                            ->unique();

                        return $distinctServiceIds->count() > 1 ||
                            ($items->count() > 1 && !str_contains($notes, 'invoice ('));
                    });

                $isPaidOrder = $mainInvoices->isNotEmpty() &&
                    $mainInvoices->every(function (Invoice $invoice) {
                        $status = strtolower((string) $invoice->status);
                        if (in_array($status, ['void', 'cancelled', 'canceled', 'refunded'], true)) {
                            return false;
                        }

                        $total = (float) $invoice->total;
                        $netPaid = (float) $invoice->paid_amount - (float) $invoice->refunded_amount;

                        if ((float) $invoice->refunded_amount > 0) {
                            return $total > 0 && $netPaid >= $total - 0.01;
                        }

                        return in_array($status, ['paid', 'succeeded'], true) ||
                            ($total > 0 && $netPaid >= $total - 0.01);
                    });
            }
            $order->setAttribute('public_media_access_allowed', $isPaidOrder);

            foreach ($order->tours as $tour) {
                if ($tour->links) {
                    $tour->links->transform(function ($link) use ($isAdminOrVendor, $isPaidOrder, $order) {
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
                        if (!$isAdminOrVendor && !$isPaid) {
                            $link->link = null;
                        }
                        return $link;
                    });
                }
                if ($tour->files) {
                    $tour->files->transform(function ($file) use ($isPaidOrder) {
                        $isFloorPlan = $file->type === 'pdf' || 
                            ($file->service && (
                                stripos($file->service->name, 'floor plan') !== false ||
                                stripos($file->service->name, 'floorplan') !== false
                            ));
                        $isPaid = ($file->service_id ? $file->is_paid : ($file->is_paid || $isPaidOrder)) || !empty($file->is_complimentary);
                        if ($isFloorPlan && !$isPaid) {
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
            $agentUuid = $order->agent?->uuid;
            $orgUuid = $order->organization?->uuid ?? $order->agent?->organization?->uuid;

            $effectiveAppearance = $settingsService->getEffectiveTourAppearance($orgUuid, $agentUuid);
            $effectiveSettings = $settingsService->getEffectiveTourSettings($orgUuid, $agentUuid);

            $order->effective_tour_appearance = $effectiveAppearance;
            $order->effective_tour_settings = $effectiveSettings;

            if ($order->tours) {
                foreach ($order->tours as $tour) {
                    $tour->effective_tour_appearance = $effectiveAppearance;
                    $tour->effective_tour_settings = $effectiveSettings;
                }
            }

            return response()->json([
                'success' => true,
                'data' => $order,
                'message' => 'Tour data retrieved successfully',
            ]);

        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Something went wrong while fetching tour data',
            ], 500);
        }
    }


    public function getAllOrderSlots(): JsonResponse
    {
        try {
            $today = Carbon::today()->toDateString();
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;

            $slots = OrderSlot::with([ 'service', 'vendor'])
                ->whereDate('date', '>=', $today)
                ->when($orgId, function ($q) use ($orgId) {
                    $q->whereHas('order', fn ($oq) => $oq->where('organization_id', $orgId));
                })
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->orderBy('date', 'asc')
                ->get();
            $orgDetails = null;

            if ($slots->isEmpty() && $orgId) {
                $org = \App\Models\Organization::find($orgId);
                if ($org) {
                    $portalSettings = null;
                    try {
                        $portalSettings = app(\App\Services\SettingsService::class)->get($org->uuid, 'portal_settings');
                    } catch (\Throwable $e) {
                        // fallback
                    }

                    if ($portalSettings && ($portalSettings['show_org_details_on_empty_schedule'] ?? false)) {
                        $orgDetails = [
                            'name' => $org->name,
                            'contact_email' => $org->contact_email,
                            'contact_phone' => $org->contact_phone,
                            'address_line_1' => $org->address_line_1,
                            'city' => $org->city,
                            'province' => $org->province,
                        ];
                    }
                }
            }

            return response()->json([
                'success' => true,
                'data' => $slots,
                'org_details' => $orgDetails,
                'message' => 'All order slots retrieved successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function getTwilightWindow(Request $request): JsonResponse
    {
        try {
            $date = $request->query('date', now()->toDateString());
            $propertyId = $request->query('property_id');
            $address = $request->query('address');
            $lat = $request->query('latitude') ? (float)$request->query('latitude') : null;
            $lng = $request->query('longitude') ? (float)$request->query('longitude') : null;

            $timezone = $request->query('timezone');
            if (empty($timezone) || !in_array($timezone, timezone_identifiers_list(), true)) {
                $timezone = 'America/Vancouver';
            }

            if ($propertyId) {
                $property = Property::where('uuid', $propertyId)->first();
                if ($property) {
                    if ($lat === null) {
                        $lat = $property->latitude ?? $property->map_center_lat ?? null;
                    }
                    if ($lng === null) {
                        $lng = $property->longitude ?? $property->map_center_lng ?? null;
                    }
                    if (empty($request->query('timezone')) && !empty($property->province)) {
                        $timezone = match (strtoupper(trim($property->province))) {
                            'AB', 'ALBERTA' => 'America/Edmonton',
                            'ON', 'ONTARIO', 'QC', 'QUEBEC' => 'America/Toronto',
                            default => 'America/Vancouver',
                        };
                    }
                }
            } elseif (empty($request->query('timezone')) && !empty($address)) {
                $upperAddr = strtoupper($address);
                if (preg_match('/,\s*(AB|ALBERTA)\b/', $upperAddr)) {
                    $timezone = 'America/Edmonton';
                } elseif (preg_match('/,\s*(ON|ONTARIO|QC|QUEBEC)\b/', $upperAddr)) {
                    $timezone = 'America/Toronto';
                }
            }

            $twilightService = app(\App\Services\TwilightCalculatorService::class);
            $window = $twilightService->calculateSunsetWindow($date, $lat, $lng, $timezone);

            return response()->json([
                'success' => true,
                'data' => $window,
                'message' => 'Twilight window retrieved successfully',
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Error: ' . $e->getMessage(),
            ], 500);
        }
    }

    private function resolveFallbackCoordinates($property = null, ?string $address = null): array
    {
        $city = strtoupper(trim((string)($property?->city ?? '')));
        $province = strtoupper(trim((string)($property?->province ?? '')));
        $addrUpper = strtoupper((string)$address);

        if (str_contains($city, 'CALGARY') || str_contains($addrUpper, 'CALGARY')) {
            return [51.0447, -114.0719];
        }
        if (str_contains($city, 'EDMONTON') || str_contains($addrUpper, 'EDMONTON') || in_array($province, ['AB', 'ALBERTA'], true) || preg_match('/,\s*(AB|ALBERTA)\b/', $addrUpper)) {
            return [53.5461, -113.4938];
        }
        if (str_contains($city, 'MONTREAL') || str_contains($addrUpper, 'MONTREAL') || in_array($province, ['QC', 'QUEBEC'], true)) {
            return [45.5017, -73.5673];
        }
        if (str_contains($city, 'TORONTO') || str_contains($addrUpper, 'TORONTO') || in_array($province, ['ON', 'ONTARIO'], true) || preg_match('/,\s*(ON|ONTARIO)\b/', $addrUpper)) {
            return [43.6532, -79.3832];
        }
        return [null, null];
    }

    private function validateTwilightSlots(?array $slots = [], $property = null, ?float $reqLat = null, ?float $reqLng = null): ?JsonResponse
    {
        if (empty($slots)) {
            return null;
        }

        $twilightService = app(\App\Services\TwilightCalculatorService::class);
        $timezone = 'America/Vancouver';
        $lat = $reqLat;
        $lng = $reqLng;

        if ($property) {
            if ($lat === null) {
                $lat = $property->latitude ?? $property->map_center_lat ?? null;
            }
            if ($lng === null) {
                $lng = $property->longitude ?? $property->map_center_lng ?? null;
            }
            if (!empty($property->province)) {
                $timezone = match (strtoupper(trim($property->province))) {
                    'AB', 'ALBERTA' => 'America/Edmonton',
                    'ON', 'ONTARIO', 'QC', 'QUEBEC' => 'America/Toronto',
                    default => 'America/Vancouver',
                };
            }
        }

        if ($lat === null || $lng === null) {
            [$fallbackLat, $fallbackLng] = $this->resolveFallbackCoordinates($property);
            $lat = $lat ?? $fallbackLat;
            $lng = $lng ?? $fallbackLng;
        }

        $serviceIds = array_filter(array_column($slots, 'service_id'));
        $validServiceUuids = array_filter($serviceIds, fn($id) => \Illuminate\Support\Str::isUuid((string)$id));
        $numericServiceIds = array_filter($serviceIds, fn($id) => is_numeric($id));
        $services = (!empty($validServiceUuids) || !empty($numericServiceIds))
            ? Service::where(function($q) use ($validServiceUuids, $numericServiceIds) {
                if (!empty($validServiceUuids)) {
                    $q->whereIn('uuid', $validServiceUuids);
                }
                if (!empty($numericServiceIds)) {
                    $q->orWhereIn('id', $numericServiceIds);
                }
            })->get()->keyBy(function($s) { return (string)($s->uuid ?: $s->id); })
            : collect();

        $vendorIds = array_filter(array_column($slots, 'vendor_id'));
        $validVendorUuids = array_filter($vendorIds, fn($id) => \Illuminate\Support\Str::isUuid((string)$id));
        $numericVendorIds = array_filter($vendorIds, fn($id) => is_numeric($id));
        $vendors = (!empty($validVendorUuids) || !empty($numericVendorIds))
            ? Vendor::where(function($q) use ($validVendorUuids, $numericVendorIds) {
                if (!empty($validVendorUuids)) {
                    $q->whereIn('uuid', $validVendorUuids);
                }
                if (!empty($numericVendorIds)) {
                    $q->orWhereIn('id', $numericVendorIds);
                }
            })->get()->keyBy(function($v) { return (string)($v->uuid ?: $v->id); })
            : collect();

        $twilightGroups = [];
        foreach ($slots as $slot) {
            if (empty($slot['service_id'])) continue;
            $serviceModel = $services->get($slot['service_id']) ?? Service::where('uuid', $slot['service_id'])->first();
            if (!$serviceModel || !$twilightService->isTwilightService($serviceModel)) {
                continue;
            }

            $date = $slot['date'];
            $groupKey = $slot['service_id'] . '|' . $date;
            $startCarbon = Carbon::parse($slot['start_time']);
            $endCarbon = !empty($slot['end_time'])
                ? Carbon::parse($slot['end_time'])
                : $startCarbon->copy()->addMinutes(15);
            $startMins = $startCarbon->hour * 60 + $startCarbon->minute;
            $endMins = $endCarbon->hour * 60 + $endCarbon->minute;
            if ($endMins <= $startMins) {
                $endMins += 24 * 60;
            }

            if (!isset($twilightGroups[$groupKey])) {
                $twilightGroups[$groupKey] = [
                    'date' => $date,
                    'start_mins' => $startMins,
                    'end_mins' => $endMins,
                    'vendor_ids' => [],
                ];
            } else {
                $twilightGroups[$groupKey]['start_mins'] = min($twilightGroups[$groupKey]['start_mins'], $startMins);
                $twilightGroups[$groupKey]['end_mins'] = max($twilightGroups[$groupKey]['end_mins'], $endMins);
            }

            if (!empty($slot['vendor_id'])) {
                $twilightGroups[$groupKey]['vendor_ids'][$slot['vendor_id']] = true;
            }
        }

        foreach ($twilightGroups as $group) {
            $date = $group['date'];
            $window = $twilightService->calculateSunsetWindow($date, $lat, $lng, $timezone);
            $durationMins = max(15, $group['end_mins'] - $group['start_mins']);
            $prepMins = max(0, $durationMins - 60);
            $shootStartMins = $group['start_mins'] + $prepMins;
            $midMins = (int) round(($shootStartMins + $group['end_mins']) / 2);
            $midTime = sprintf('%02d:%02d', intdiv($midMins, 60) % 24, $midMins % 60);

            if (!$twilightService->isSlotInTwilightWindow($midTime, $window)) {
                return response()->json([
                    'success' => false,
                    'message' => "Twilight shoots must be scheduled strictly within the sunset window ({$window['formatted_window']}).",
                ], 422);
            }

            foreach (array_keys($group['vendor_ids']) as $vendorId) {
                $slotVendor = $vendors->get($vendorId) ?? Vendor::where('uuid', $vendorId)->first();
                if ($slotVendor && !$twilightService->isVendorAvailableForTwilight($slotVendor, $date, $window)) {
                    return response()->json([
                        'success' => false,
                        'message' => "Vendor {$slotVendor->first_name} {$slotVendor->last_name} is not scheduled to work during evening twilight on this date.",
                    ], 422);
                }
            }
        }

        return null;
    }

    /**
     * Get the next available start time for a vendor on a specific date
     * based on their work hours and existing order slots.
     */
    private function getNextAvailableStartTime(Vendor $vendor, $date, $excludeSlotUuid = null): ?string
    {
        $dayOfWeek = strtolower(Carbon::parse($date)->format('D'));
        $workHours = $vendor->workHours;
        
        if (!$workHours || !$workHours->work_days) {
            return null;
        }

        // Find work day config
        $dayConfig = collect($workHours->work_days)->firstWhere('day', $dayOfWeek);
        if (!$dayConfig || ($dayConfig['is_off'] ?? false)) {
            return null;
        }

        $startTime = $dayConfig['start_time'] ?? '09:00';

        // Check existing slots
        $query = OrderSlot::where('vendor_id', $vendor->id)
            ->whereDate('date', $date)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
            });
            
        if ($excludeSlotUuid) {
            $query->where('uuid', '!=', $excludeSlotUuid);
        }

        $lastSlot = $query->orderBy('end_time', 'desc')->first();

        if ($lastSlot) {
            return Carbon::parse($lastSlot->end_time)->format('H:i');
        }

        return Carbon::parse($startTime)->format('H:i');
    }

    /**
     * Validate slot time ordering, intra-request overlaps, DB overlaps, work hours, and vendor breaks.
     */
    private function validateSlotTimeAndAvailability(array $slots, ?int $excludeOrderId = null, bool $isAdmin = false, $property = null): ?JsonResponse
    {
        $propertyTz = 'America/Vancouver';
        if ($property && !empty($property->province)) {
            $propertyTz = GoogleCalendarService::resolveTimezoneFromProvince($property->province, 'America/Vancouver');
        } elseif ($property && !empty($property->state)) {
            $propertyTz = GoogleCalendarService::resolveTimezoneFromProvince($property->state, 'America/Vancouver');
        }

        $twilightService = app(\App\Services\TwilightCalculatorService::class);
        $serviceIds = array_filter(array_column($slots, 'service_id'));
        $validUuids = array_filter($serviceIds, fn($id) => \Illuminate\Support\Str::isUuid((string)$id));
        $numericIds = array_filter($serviceIds, fn($id) => is_numeric($id));
        $services = (!empty($validUuids) || !empty($numericIds))
            ? Service::where(function($q) use ($validUuids, $numericIds) {
                if (!empty($validUuids)) {
                    $q->whereIn('uuid', $validUuids);
                }
                if (!empty($numericIds)) {
                    $q->orWhereIn('id', $numericIds);
                }
            })->get()->keyBy(function($s) { return (string)($s->uuid ?: $s->id); })
            : collect();

        $normalizedByVendorDate = [];
        $existingOrderSlots = (!$isAdmin && $excludeOrderId)
            ? OrderSlot::with('vendor')->where('order_id', $excludeOrderId)->get()->keyBy('uuid')
            : collect();

        foreach ($slots as $slot) {
            $date = $slot['date'] ?? null;
            $startRaw = $slot['start_time'] ?? null;
            $endRaw = $slot['end_time'] ?? null;
            $vendorUuid = $slot['vendor_id'] ?? null;

            if (!$date || !$startRaw || !$endRaw || !$vendorUuid) {
                continue;
            }

            try {
                $startDt = Carbon::parse($startRaw);
                $endDt = Carbon::parse($endRaw);
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invalid slot time format.',
                ], 422);
            }

            if ($endDt->lte($startDt)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Slot end time must be after start time.',
                ], 422);
            }

            $slotOverride = $isAdmin && !empty($slot['schedule_override']);
            if (!$isAdmin && !empty($slot['uuid'])) {
                $existingSlot = $existingOrderSlots->get($slot['uuid']);
                if (
                    $existingSlot &&
                    $existingSlot->schedule_override &&
                    $existingSlot->date === $date &&
                    Carbon::parse($existingSlot->start_time)->format('H:i:s') === $startDt->format('H:i:s') &&
                    Carbon::parse($existingSlot->end_time)->format('H:i:s') === $endDt->format('H:i:s') &&
                    ($existingSlot->vendor?->uuid === $vendorUuid || (string)$existingSlot->vendor_id === (string)$vendorUuid)
                ) {
                    $slotOverride = true;
                }
            }

            $normalizedByVendorDate[$vendorUuid][$date][] = [
                'start' => $startDt,
                'end' => $endDt,
                'uuid' => $slot['uuid'] ?? null,
                'service_id' => $slot['service_id'] ?? null,
                'override' => $slotOverride,
            ];
        }

        // Intra-request overlap check
        foreach ($normalizedByVendorDate as $vendorUuid => $dates) {
            foreach ($dates as $date => $daySlots) {
                $count = count($daySlots);
                for ($i = 0; $i < $count; $i++) {
                    for ($j = $i + 1; $j < $count; $j++) {
                        if ($daySlots[$i]['start']->lt($daySlots[$j]['end']) && $daySlots[$i]['end']->gt($daySlots[$j]['start'])) {
                            return response()->json([
                                'success' => false,
                                'message' => 'Overlapping slots detected for the same vendor within this request.',
                            ], 422);
                        }
                    }
                }
            }
        }

        // DB overlap, work hours, and break checks
        foreach ($normalizedByVendorDate as $vendorUuid => $dates) {
            $vendor = \Illuminate\Support\Str::isUuid((string)$vendorUuid)
                ? Vendor::with('workHours')->where('uuid', $vendorUuid)->first()
                : Vendor::with('workHours')->find($vendorUuid);
            if (!$vendor) {
                continue;
            }

            $vendorTz = $vendor->workHours?->timezone ?: 'America/Vancouver';

            foreach ($dates as $date => $daySlots) {
                $breaks = \App\Models\VendorBreak::where('vendor_id', $vendor->id)
                    ->where(function ($q) use ($date) {
                        $q->whereDate('date', $date)
                          ->orWhere(function ($q2) use ($date) {
                              $q2->whereNotNull('start_date')
                                 ->whereNotNull('end_date')
                                 ->whereDate('start_date', '<=', $date)
                                 ->whereDate('end_date', '>=', $date);
                          });
                    })
                    ->get();

                foreach ($daySlots as $item) {
                    $startStr = $item['start']->format('H:i:s');
                    $endStr = $item['end']->format('H:i:s');

                    $overlapQuery = OrderSlot::where('vendor_id', $vendor->id)
                        ->whereDate('date', $date)
                        ->where(function ($q) {
                            $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                        })
                        ->whereHas('order', function ($q) {
                            $q->where('order_status', '!=', 'Cancelled');
                        })
                        ->where('start_time', '<', $endStr)
                        ->where('end_time', '>', $startStr)
                        ->lockForUpdate();

                    if ($excludeOrderId) {
                        $overlapQuery->where('order_id', '!=', $excludeOrderId);
                    }
                    if (!empty($item['uuid'])) {
                        $overlapQuery->where('uuid', '!=', $item['uuid']);
                    }

                    if ($overlapQuery->exists()) {
                        return response()->json([
                            'success' => false,
                            'message' => "Vendor {$vendor->first_name} {$vendor->last_name} already has a booking overlapping {$startStr} - {$endStr} on {$date}.",
                        ], 422);
                    }

                    if (!$item['override']) {
                        // Check if this is a twilight service
                        $svcModel = !empty($item['service_id'])
                            ? ($services->get((string)$item['service_id'])
                                ?? (\Illuminate\Support\Str::isUuid((string)$item['service_id']) ? Service::where('uuid', $item['service_id'])->first() : Service::find($item['service_id'])))
                            : null;
                        $isTwilight = $svcModel && $twilightService->isTwilightService($svcModel);

                        // If slot belongs to Twilight, vendor twilight availability is validated in validateTwilightSlots
                        if (!$isTwilight) {
                            // Convert slot time to vendor timezone for work hours & break checking
                            $slotStartInVendor = Carbon::createFromFormat('Y-m-d H:i:s', "{$date} {$startStr}", $propertyTz)->setTimezone($vendorTz);
                            $slotEndInVendor = Carbon::createFromFormat('Y-m-d H:i:s', "{$date} {$endStr}", $propertyTz)->setTimezone($vendorTz);
                            $vendorDayOfWeek = strtolower($slotStartInVendor->format('D'));

                            $vendorDayConfig = ($vendor->workHours && $vendor->workHours->work_days)
                                ? collect($vendor->workHours->work_days)->firstWhere('day', $vendorDayOfWeek)
                                : null;

                            if ($vendorDayConfig) {
                                if (!empty($vendorDayConfig['is_off'])) {
                                    return response()->json([
                                        'success' => false,
                                        'message' => "Vendor {$vendor->first_name} is off on {$vendorDayOfWeek}.",
                                    ], 422);
                                }
                                $workStart = !empty($vendorDayConfig['start_time']) ? Carbon::parse($vendorDayConfig['start_time'])->format('H:i') : null;
                                $workEnd = !empty($vendorDayConfig['end_time']) ? Carbon::parse($vendorDayConfig['end_time'])->format('H:i') : null;

                                $slotStartFormatted = $slotStartInVendor->format('H:i');
                                $slotEndFormatted = $slotEndInVendor->format('H:i');

                                if ($workStart && $slotStartFormatted < $workStart) {
                                    return response()->json([
                                        'success' => false,
                                        'message' => "Slot starts before vendor work hours ({$workStart}).",
                                    ], 422);
                                }
                                if ($workEnd && $slotEndFormatted > $workEnd) {
                                    return response()->json([
                                        'success' => false,
                                        'message' => "Slot ends after vendor work hours ({$workEnd}).",
                                    ], 422);
                                }
                            }

                            $vendorStartStr = $slotStartInVendor->format('H:i:s');
                            $vendorEndStr = $slotEndInVendor->format('H:i:s');
                            foreach ($breaks as $brk) {
                                if (!$brk->start_time || !$brk->end_time) {
                                    continue;
                                }
                                $brkStart = Carbon::parse($brk->start_time)->format('H:i:s');
                                $brkEnd = Carbon::parse($brk->end_time)->format('H:i:s');
                                if ($vendorStartStr < $brkEnd && $vendorEndStr > $brkStart) {
                                    return response()->json([
                                        'success' => false,
                                        'message' => "Selected time overlaps a vendor break ({$brkStart} - {$brkEnd}).",
                                    ], 422);
                                }
                            }
                        }
                    }
                }
            }
        }

        return null;
    }

    /**
     * Validate consecutive booking for a vendor on a specific date
     * Returns [true, null] if valid, or [false, nextAvailableTime] if invalid.
     */
    private function validateConsecutiveBooking(Vendor $vendor, $date, array $requestSlots, $excludeOrderUuid = null): array
    {
        $dayOfWeek = strtolower(Carbon::parse($date)->format('D'));
        $workHours = $vendor->workHours;
        
        if (!$workHours || !$workHours->work_days) {
            return [true, null];
        }

        $dayConfig = collect($workHours->work_days)->firstWhere('day', $dayOfWeek);
        if (!$dayConfig || ($dayConfig['is_off'] ?? false)) {
            return [true, null];
        }

        $workStartTime = Carbon::parse($dayConfig['start_time'] ?? '09:00')->format('H:i');

        // Get existing slots from DB
        $dbSlotsQuery = OrderSlot::where('vendor_id', $vendor->id)
            ->whereDate('date', $date)
            ->where(function ($q) {
                $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
            })
            ->whereHas('order', function ($q) {
                $q->where('order_status', '!=', 'Cancelled');
            });
            
        if ($excludeOrderUuid) {
            if (is_numeric($excludeOrderUuid)) {
                $dbSlotsQuery->where('order_id', '!=', (int)$excludeOrderUuid);
            } else {
                $dbSlotsQuery->whereHas('order', function($q) use ($excludeOrderUuid) {
                    $q->where('uuid', '!=', $excludeOrderUuid);
                });
            }
        }

        $dbSlots = $dbSlotsQuery->get()->map(fn($s) => [
            'start_time' => Carbon::parse($s->start_time)->format('H:i'),
            'end_time' => Carbon::parse($s->end_time)->format('H:i'),
            'buffer_minutes' => (int)($s->buffer_minutes ?? 0),
        ])->toArray();

        // Combine with request slots
        $allSlots = array_merge($dbSlots, $requestSlots);
        
        if (empty($allSlots)) {
            return [true, null];
        }

        // Sort by start time
        usort($allSlots, function($a, $b) {
            return strcmp($a['start_time'], $b['start_time']);
        });

        // If the day was empty, the first slot in the request MUST start at work start time
        if (empty($dbSlots)) {
            if ($allSlots[0]['start_time'] !== $workStartTime) {
                return [false, $workStartTime];
            }
        }

        // Check for gaps (allowing required travel buffer between distinct appointments)
        for ($i = 0; $i < count($allSlots) - 1; $i++) {
            $prevEnd = Carbon::createFromFormat('H:i', $allSlots[$i]['end_time']);
            $nextStart = Carbon::createFromFormat('H:i', $allSlots[$i + 1]['start_time']);
            $gapMinutes = $prevEnd->diffInMinutes($nextStart, false);
            $requiredBuffer = max(0, (int)($allSlots[$i + 1]['buffer_minutes'] ?? 0));

            if ($gapMinutes !== $requiredBuffer) {
                return [false, $prevEnd->copy()->addMinutes($requiredBuffer)->format('H:i')];
            }
        }

        return [true, null];
    }

    /**
     * Filter internal notes out of the order object if the user is not an admin.
     */
    private function filterOrderNotes($order)
    {
        if ($order) {
            $order->notes = $order->filtered_notes;

            $user = auth()->user();
            $isAdmin = $user && ($user instanceof \App\Models\User);
            $isVendor = $user && ($user instanceof \App\Models\Vendor);
            $isPaidOrder = $order->payment_status === 'PAID' || (bool) $order->release_media_before_payment;

            // Protect square footage measurements for unpaid agents when materials are locked
            // Vendors who measure and work on the order, as well as Admins, should always see the areas
            if (!$isAdmin && !$isVendor && !$isPaidOrder && $order->lock_materials) {
                $hasAnyPaidFloorPlan = false;
                $hasAnyUnpaidFloorPlan = false;
                $isAnyFloorPlanCompleted = false;

                if ($order->relationLoaded('services')) {
                    foreach ($order->services as $os) {
                        $sName = $os->service ? strtolower($os->service->name) : '';
                        $cName = ($os->service && $os->service->category) ? strtolower($os->service->category->name) : '';
                        if (
                            str_contains($sName, 'floor plan') ||
                            str_contains($sName, 'floorplan') ||
                            str_contains($cName, 'floor plan') ||
                            str_contains($cName, 'floorplan')
                        ) {
                            if ($os->payment_status === 'PAID') {
                                $hasAnyPaidFloorPlan = true;
                            } else {
                                $hasAnyUnpaidFloorPlan = true;
                            }
                            if ((bool) $os->is_completed) {
                                $isAnyFloorPlanCompleted = true;
                            }
                        }
                    }
                }

                if (!$hasAnyPaidFloorPlan && ($hasAnyUnpaidFloorPlan || !$order->relationLoaded('services'))) {
                    $existingAreas = $order->relationLoaded('areas') ? $order->areas : $order->areas()->get();
                    if ($existingAreas->isNotEmpty() && $isAnyFloorPlanCompleted) {
                        $totalSqft = $existingAreas
                            ->whereIn('type', ['Finished', 'Subtotal'])
                            ->sum('footage');
                        if ($totalSqft <= 0) {
                            $totalSqft = $existingAreas->sum('footage');
                        }
                        $order->setAttribute('areas_restricted', true);
                        $order->setAttribute('total_square_footage', (int) $totalSqft);
                    }
                    $order->setRelation('areas', collect([]));
                }
            }
        }
        return $order;
    }

    /**
     * Reassign a single booking slot to a target vendor.
     */
    public function reassignSlot(Request $request, $slotUuid): JsonResponse
    {
        try {
            $user = auth()->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized: Only administrators can reassign slots.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'vendor_id' => 'required',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $slot = is_numeric($slotUuid)
                ? OrderSlot::where('id', $slotUuid)->firstOrFail()
                : OrderSlot::where('uuid', $slotUuid)->firstOrFail();

            $oldVendor = $slot->vendor ?: ($slot->vendor_id ? Vendor::withoutGlobalScopes()->find($slot->vendor_id) : null);
            $oldEventId = $slot->google_event_id;

            $isSuppressed = $request->boolean('suppress_email') || $request->boolean('skip_email');
            $notifyOldVendor = $request->has('notify_old_vendor') ? $request->boolean('notify_old_vendor') : !$isSuppressed;
            $notifyNewVendor = $request->has('notify_new_vendor') ? $request->boolean('notify_new_vendor') : !$isSuppressed;
            $notifyAgent     = $request->has('notify_agent') ? $request->boolean('notify_agent') : !$isSuppressed;

            // Notify old vendor of cancellation/unassignment
            if ($notifyOldVendor && $oldVendor && $oldVendor->email) {
                try {
                    $slot->loadMissing(['service', 'order.property', 'order.agent']);
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $slot, [
                        'recipients' => [[
                            'email' => $oldVendor->email,
                            'name' => trim($oldVendor->first_name . ' ' . $oldVendor->last_name),
                            'role' => 'vendor',
                            'model' => $oldVendor
                        ]],
                        'force' => true,
                        'bypass_preferences' => true,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_cancelled email for old vendor during reassign: " . $e->getMessage());
                }
            }

            if ($oldVendor && $oldEventId && $oldVendor->google_access_token && class_exists(\App\Services\GoogleCalendarService::class)) {
                try {
                    $calendarService = app(\App\Services\GoogleCalendarService::class);
                    $calendarService->deleteEvent($oldVendor, $oldEventId);
                    $slot->google_event_id = null;
                } catch (\Throwable $e) {
                    Log::warning("Failed to delete google calendar event for old vendor during reassign: " . $e->getMessage());
                }
            }

            $newVendor = is_numeric($request->vendor_id)
                ? Vendor::withoutGlobalScopes()->where('id', $request->vendor_id)->firstOrFail()
                : Vendor::withoutGlobalScopes()->where('uuid', $request->vendor_id)->firstOrFail();

            $newStart = $request->filled('start_time') ? $request->start_time : $slot->start_time;
            $newEnd = $slot->end_time;
            if ($request->filled('end_time')) {
                $newEnd = $request->end_time;
            } elseif ($request->has('custom_duration') && is_numeric($request->custom_duration) && $newStart) {
                try {
                    $newEnd = Carbon::parse($newStart)->addMinutes((int)$request->custom_duration)->format('H:i:s');
                } catch (\Throwable $e) {
                    // keep existing end_time
                }
            } elseif ($slot->custom_duration && $newStart) {
                try {
                    $newEnd = Carbon::parse($newStart)->addMinutes($slot->custom_duration)->format('H:i:s');
                } catch (\Throwable $e) {
                    // keep existing end_time
                }
            }

            $newStartNorm = Carbon::parse($newStart)->format('H:i:s');
            $newEndNorm = Carbon::parse($newEnd)->format('H:i:s');
            $hasConflict = OrderSlot::where('vendor_id', $newVendor->id)
                ->where('id', '!=', $slot->id)
                ->whereDate('date', $slot->date)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->whereHas('order', function ($q) {
                    $q->where('order_status', '!=', 'Cancelled');
                })
                ->where('start_time', '<', $newEndNorm)
                ->where('end_time', '>', $newStartNorm)
                ->exists();

            if ($hasConflict) {
                return response()->json([
                    'success' => false,
                    'message' => "Vendor {$newVendor->first_name} {$newVendor->last_name} has a conflicting booking during {$newStartNorm} - {$newEndNorm}."
                ], 422);
            }

            $slot->vendor_id = $newVendor->id;

            if ($request->has('custom_duration')) {
                $slot->custom_duration = is_numeric($request->custom_duration) ? (int)$request->custom_duration : null;
            }
            if ($request->has('custom_end_time')) {
                $slot->custom_end_time = $request->custom_end_time;
            }
            if ($request->has('buffer_minutes')) {
                $slot->buffer_minutes = is_numeric($request->buffer_minutes) ? (int)$request->buffer_minutes : 0;
            }
            if ($request->filled('start_time')) {
                $slot->start_time = $request->start_time;
            }
            if ($request->filled('end_time')) {
                $slot->end_time = $request->end_time;
            } elseif ($slot->custom_duration && $slot->start_time) {
                try {
                    $slot->end_time = Carbon::parse($slot->start_time)->addMinutes($slot->custom_duration)->format('H:i:s');
                } catch (\Throwable $e) {
                    // keep existing end_time
                }
            }

            $slot->save();

            // Also synchronize corresponding OrderService vendor_id
            if ($slot->service_id && $slot->order_id) {
                OrderService::where('order_id', $slot->order_id)
                    ->where('service_id', $slot->service_id)
                    ->update(['vendor_id' => $newVendor->uuid]);
            }

            // Notify new vendor of booking assignment
            if ($notifyNewVendor && $newVendor && $newVendor->email) {
                try {
                    $slot->loadMissing(['service', 'order.property', 'order.agent']);
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot, [
                        'recipients' => [[
                            'email' => $newVendor->email,
                            'name' => trim($newVendor->first_name . ' ' . $newVendor->last_name),
                            'role' => 'vendor',
                            'model' => $newVendor
                        ]],
                        'force' => true,
                        'bypass_preferences' => true,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for new vendor during reassign: " . $e->getMessage());
                }
            }

            // Notify agent that their appointment slot has updated with new vendor
            $agent = $slot->order?->agent ?: ($slot->order?->agent_id ? \App\Models\Agent::withoutGlobalScopes()->find($slot->order->agent_id) : null);
            if ($notifyAgent && $agent && $agent->email) {
                try {
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot, [
                        'recipients' => [[
                            'email' => $agent->email,
                            'name' => trim($agent->first_name . ' ' . $agent->last_name),
                            'role' => 'agent',
                            'model' => $agent
                        ]],
                        'force' => true,
                        'bypass_preferences' => true,
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for agent during reassign: " . $e->getMessage());
                }
            }

            if (class_exists(SyncOrderCalendarEvents::class) && ($slot->order_id || $slot->order)) {
                try {
                    $targetOrderId = $slot->order_id ?? $slot->order?->id;
                    if ($targetOrderId) {
                        dispatch(new SyncOrderCalendarEvents((int)$targetOrderId));
                    }
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch calendar sync on slot reassign: " . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Slot reassigned successfully',
                'data' => $slot->fresh(['vendor', 'service', 'order'])
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to reassign slot: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Swap vendors between two booking slots.
     */
    public function swapSlots(Request $request): JsonResponse
    {
        try {
            $user = auth()->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized: Only administrators can swap slots.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'slot1_uuid' => 'required',
                'slot2_uuid' => 'required',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            $slot1 = null;
            $slot2 = null;

            $s1 = is_numeric($request->slot1_uuid)
                ? OrderSlot::where('id', $request->slot1_uuid)->firstOrFail()
                : OrderSlot::where('uuid', $request->slot1_uuid)->firstOrFail();

            $s2 = is_numeric($request->slot2_uuid)
                ? OrderSlot::where('id', $request->slot2_uuid)->firstOrFail()
                : OrderSlot::where('uuid', $request->slot2_uuid)->firstOrFail();

            $vendor1 = $s1->vendor ?: ($s1->vendor_id ? Vendor::withoutGlobalScopes()->find($s1->vendor_id) : null);
            $vendor2 = $s2->vendor ?: ($s2->vendor_id ? Vendor::withoutGlobalScopes()->find($s2->vendor_id) : null);
            if (!$vendor1 || !$vendor2) {
                return response()->json([
                    'success' => false,
                    'message' => 'Both slots must have assigned vendors to swap.'
                ], 422);
            }

            // Check conflicts for vendor2 taking s1 and vendor1 taking s2
            $s1Start = Carbon::parse($s1->start_time)->format('H:i:s');
            $s1End = Carbon::parse($s1->end_time)->format('H:i:s');
            $s2Start = Carbon::parse($s2->start_time)->format('H:i:s');
            $s2End = Carbon::parse($s2->end_time)->format('H:i:s');

            $v2Conflict = OrderSlot::where('vendor_id', $vendor2->id)
                ->whereNotIn('id', [$s1->id, $s2->id])
                ->whereDate('date', $s1->date)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->whereHas('order', function ($q) {
                    $q->where('order_status', '!=', 'Cancelled');
                })
                ->where('start_time', '<', $s1End)
                ->where('end_time', '>', $s1Start)
                ->exists();

            $v1Conflict = OrderSlot::where('vendor_id', $vendor1->id)
                ->whereNotIn('id', [$s1->id, $s2->id])
                ->whereDate('date', $s2->date)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->whereHas('order', function ($q) {
                    $q->where('order_status', '!=', 'Cancelled');
                })
                ->where('start_time', '<', $s2End)
                ->where('end_time', '>', $s2Start)
                ->exists();

            if ($v2Conflict || $v1Conflict) {
                return response()->json([
                    'success' => false,
                    'message' => 'Cannot swap slots: one of the vendors has a conflicting booking.'
                ], 422);
            }
            $event1Id = $s1->google_event_id;
            $event2Id = $s2->google_event_id;

            // Notify both vendors of cancellation/unassignment from previous slots
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $vendor1 && $vendor1->email) {
                try {
                    $s1->loadMissing(['service', 'order.property']);
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $s1, [
                        'recipients' => [[
                            'email' => $vendor1->email,
                            'name' => trim($vendor1->first_name . ' ' . $vendor1->last_name),
                            'role' => 'vendor',
                            'model' => $vendor1
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_cancelled email for slot 1 vendor during swap: " . $e->getMessage());
                }
            }

            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $vendor2 && $vendor2->email) {
                try {
                    $s2->loadMissing(['service', 'order.property']);
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $s2, [
                        'recipients' => [[
                            'email' => $vendor2->email,
                            'name' => trim($vendor2->first_name . ' ' . $vendor2->last_name),
                            'role' => 'vendor',
                            'model' => $vendor2
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_cancelled email for slot 2 vendor during swap: " . $e->getMessage());
                }
            }

            if (class_exists(\App\Services\GoogleCalendarService::class)) {
                $calendarService = app(\App\Services\GoogleCalendarService::class);

                if ($vendor1 && $event1Id && $vendor1->google_access_token) {
                    try {
                        $calendarService->deleteEvent($vendor1, $event1Id);
                        $s1->google_event_id = null;
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete google calendar event for slot 1 vendor: " . $e->getMessage());
                    }
                }

                if ($vendor2 && $event2Id && $vendor2->google_access_token) {
                    try {
                        $calendarService->deleteEvent($vendor2, $event2Id);
                        $s2->google_event_id = null;
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete google calendar event for slot 2 vendor: " . $e->getMessage());
                    }
                }
            }

            DB::transaction(function () use (&$slot1, &$slot2, $s1, $s2, $vendor1, $vendor2) {
                $slot1 = $s1;
                $slot2 = $s2;

                $slot1->vendor_id = $vendor2->id;
                $slot2->vendor_id = $vendor1->id;

                $slot1->save();
                $slot2->save();

                if ($slot1->order_id && $slot1->service_id) {
                    OrderService::where('order_id', $slot1->order_id)
                        ->where('service_id', $slot1->service_id)
                        ->update(['vendor_id' => $vendor2->uuid]);
                }
                if ($slot2->order_id && $slot2->service_id) {
                    OrderService::where('order_id', $slot2->order_id)
                        ->where('service_id', $slot2->service_id)
                        ->update(['vendor_id' => $vendor1->uuid]);
                }
            });

            // Notify both vendors of their new bookings
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $vendor2 && $vendor2->email) {
                try {
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot1, [
                        'recipients' => [[
                            'email' => $vendor2->email,
                            'name' => trim($vendor2->first_name . ' ' . $vendor2->last_name),
                            'role' => 'vendor',
                            'model' => $vendor2
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for new slot 1 vendor during swap: " . $e->getMessage());
                }
            }

            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $vendor1 && $vendor1->email) {
                try {
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot2, [
                        'recipients' => [[
                            'email' => $vendor1->email,
                            'name' => trim($vendor1->first_name . ' ' . $vendor1->last_name),
                            'role' => 'vendor',
                            'model' => $vendor1
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for new slot 2 vendor during swap: " . $e->getMessage());
                }
            }

            // Notify agent that their slots have updated with the swapped vendors
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $slot1->order && $slot1->order->agent && $slot1->order->agent->email) {
                try {
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot1, [
                        'recipients' => [[
                            'email' => $slot1->order->agent->email,
                            'name' => trim($slot1->order->agent->first_name . ' ' . $slot1->order->agent->last_name),
                            'role' => 'agent',
                            'model' => $slot1->order->agent
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for agent on slot 1 during swap: " . $e->getMessage());
                }
            }

            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email') && $slot2->order && $slot2->order->agent && $slot2->order->agent->email) {
                try {
                    app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot2, [
                        'recipients' => [[
                            'email' => $slot2->order->agent->email,
                            'name' => trim($slot2->order->agent->first_name . ' ' . $slot2->order->agent->last_name),
                            'role' => 'agent',
                            'model' => $slot2->order->agent
                        ]]
                    ]);
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch slot_booked email for agent on slot 2 during swap: " . $e->getMessage());
                }
            }

            if (class_exists(SyncOrderCalendarEvents::class)) {
                try {
                    $order1Id = $slot1->order_id ?? $slot1->order?->id;
                    $order2Id = $slot2->order_id ?? $slot2->order?->id;
                    if ($order1Id) dispatch(new SyncOrderCalendarEvents((int)$order1Id));
                    if ($order2Id && $order2Id !== $order1Id) dispatch(new SyncOrderCalendarEvents((int)$order2Id));
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch calendar sync on slot swap: " . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Slots swapped successfully',
                'data' => [
                    'slot1' => $slot1->fresh(['vendor', 'service', 'order']),
                    'slot2' => $slot2->fresh(['vendor', 'service', 'order']),
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to swap slots: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Update order slot date, start time, end time, and assigned vendor.
     */
    public function updateSlotTime(Request $request): JsonResponse
    {
        try {
            $user = auth()->user();
            if (!$user || !($user instanceof \App\Models\User)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized: Only administrators can update slot times.'
                ], 403);
            }

            $validator = Validator::make($request->all(), [
                'order_uuid' => 'required|string|exists:orders,uuid',
                'order_service_id' => 'required|string',
                'service_uuid' => 'required|string|exists:services,uuid',
                'slot_uuid' => 'required|string|exists:order_slots,uuid',
                'vendor_uuid' => 'required|string|exists:vendors,uuid',
                'date' => 'required|date_format:Y-m-d',
                'start_time' => 'required|date_format:H:i:s',
                'end_time' => 'required|date_format:H:i:s',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'success' => false,
                    'errors' => $validator->errors()
                ], 422);
            }

            // Retrieve order (automatically scoped to current organization via BelongsToOrganization trait)
            $order = Order::where('uuid', $request->order_uuid)->firstOrFail();

            // Retrieve slot and verify it belongs to this order
            $slotQuery = OrderSlot::where('order_id', $order->id);
            if (is_numeric($request->slot_uuid)) {
                $slotQuery->where('id', $request->slot_uuid);
            } else {
                $slotQuery->where('uuid', $request->slot_uuid);
            }
            $slot = $slotQuery->firstOrFail();

            // Retrieve OrderService and verify it belongs to this order
            $orderServiceQuery = OrderService::where('order_id', $order->id);
            if (is_numeric($request->order_service_id)) {
                $orderServiceQuery->where('id', $request->order_service_id);
            } else {
                $orderServiceQuery->where('uuid', $request->order_service_id);
            }
            $orderService = $orderServiceQuery->firstOrFail();

            // Retrieve Service
            $serviceQuery = Service::query();
            if (is_numeric($request->service_uuid)) {
                $serviceQuery->where('id', $request->service_uuid);
            } else {
                $serviceQuery->where('uuid', $request->service_uuid);
            }
            $service = $serviceQuery->firstOrFail();

            // Retrieve Vendor
            $vendorQuery = Vendor::query();
            if (is_numeric($request->vendor_uuid)) {
                $vendorQuery->where('id', $request->vendor_uuid);
            } else {
                $vendorQuery->where('uuid', $request->vendor_uuid);
            }
            $vendor = $vendorQuery->firstOrFail();

            // Check that the OrderService matches the Service specified
            if ($orderService->service_id !== $service->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'The order service does not match the service specified.'
                ], 400);
            }

            // Check reschedule fee policy for calendar slot updates (unless waived by admin)
            $rescheduleFee = 0.0;
            $rescheduleFeeValue = 0.0;
            $rescheduleFeeType = 'percentage';
            $rescheduledServices = [];
            if (!$request->boolean('waive_reschedule_fee')) {
                $order->loadMissing(['slots.service', 'slots.vendor.workHours', 'services.service', 'property', 'organization']);
                $incomingSlots = [[
                    'uuid' => $slot->uuid,
                    'service_id' => $service->uuid,
                    'date' => $request->date,
                    'start_time' => $request->start_time,
                ]];
                [$rescheduleFee, $rescheduleFeeValue, $rescheduleError, $rescheduledServices, $rescheduleThresholdHours, $rescheduleFeeType] = $this->quoteRescheduleFee($order, $incomingSlots, true);
                if ($rescheduleError !== null) {
                    return response()->json(['success' => false, 'message' => $rescheduleError], 422);
                }
                $feeCents = (int) round($rescheduleFee * 100);
                if ($feeCents > 0 && (int) $request->input('accepted_reschedule_fee_cents', 0) !== $feeCents) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Confirm the late rescheduling fee before changing the appointment.',
                        'reschedule_fee_cents' => $feeCents,
                        'reschedule_fee_percentage' => $rescheduleFeeType === 'percentage' ? $rescheduleFeeValue : null,
                        'reschedule_fee_type' => $rescheduleFeeType,
                        'reschedule_fee_value' => $rescheduleFeeValue,
                        'reschedule_threshold_hours' => $rescheduleThresholdHours,
                        'rescheduled_services' => $rescheduledServices,
                    ], 409);
                }
            }

            // Capture previous slot details prior to updating
            $oldVendorId = $slot->vendor_id;
            $oldDate = $slot->date;
            $oldStartTime = $slot->start_time;
            $oldEndTime = $slot->end_time;
            $oldVendor = $slot->vendor;

            if ($oldVendorId && $oldVendorId != $vendor->id && $slot->google_event_id && $oldVendor && $oldVendor->google_access_token && class_exists(\App\Services\GoogleCalendarService::class)) {
                try {
                    $calendarService = app(\App\Services\GoogleCalendarService::class);
                    $calendarService->deleteEvent($oldVendor, $slot->google_event_id);
                    $slot->google_event_id = null;
                } catch (\Throwable $e) {
                    Log::warning("Failed to delete old vendor Google Calendar event on updateSlotTime: " . $e->getMessage());
                }
            }

            // Update the Slot
            $slot->vendor_id = $vendor->id;
            $slot->service_id = $service->id;
            $slot->date = $request->date;
            $slot->start_time = $request->start_time;
            $slot->end_time = $request->end_time;
            $slot->save();

            // Update the OrderService
            $orderService->vendor_id = $vendor->uuid;
            $orderService->service_id = $service->id;
            $orderService->save();

            // Apply late reschedule fee to the service's invoice if applicable
            if ($rescheduleFee > 0 && !empty($rescheduledServices)) {
                $this->applyRescheduleFeeToServiceInvoices(
                    $order,
                    $rescheduledServices,
                    $rescheduleFeeType,
                    $rescheduleFeeValue
                );
            }

            // Email notifications for vendor on slot change
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                try {
                    $slot->load(['service', 'order.property', 'vendor']);
                    if ($oldVendorId && $oldVendorId != $vendor->id) {
                        // Reassigned to a different vendor: cancel old vendor, book new vendor
                        if ($oldVendor && $oldVendor->email) {
                            $cancelledSlot = clone $slot;
                            $cancelledSlot->date = $oldDate;
                            $cancelledSlot->start_time = $oldStartTime;
                            $cancelledSlot->end_time = $oldEndTime;
                            $cancelledSlot->vendor_id = $oldVendorId;
                            $cancelledSlot->setRelation('vendor', $oldVendor);

                            app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $cancelledSlot, [
                                'recipients' => [[
                                    'email' => $oldVendor->email,
                                    'name' => trim($oldVendor->first_name . ' ' . $oldVendor->last_name),
                                    'role' => 'vendor',
                                    'model' => $oldVendor
                                ]]
                            ]);
                        }
                        if ($vendor && $vendor->email) {
                            app(\App\Services\EmailDispatchService::class)->dispatch('slot_booked', $slot, [
                                'recipients' => [[
                                    'email' => $vendor->email,
                                    'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                                    'role' => 'vendor',
                                    'model' => $vendor
                                ]]
                            ]);
                        }
                    } elseif ($oldVendorId && ($oldDate != $request->date || $oldStartTime != $request->start_time || $oldEndTime != $request->end_time)) {
                        // Reset previously dispatched reminders so new reminders trigger for the updated appointment time
                        DB::table('booking_reminders')->where('order_slot_id', $slot->id)->delete();

                        // Rescheduled date/time with the same vendor
                        app(\App\Services\EmailDispatchService::class)->dispatch('slot_rescheduled', $slot, [
                            'data' => [
                                'old_date' => $oldDate,
                                'old_time' => $oldStartTime . ($oldEndTime ? ' - ' . $oldEndTime : ''),
                            ]
                        ]);
                    }
                } catch (\Throwable $emailError) {
                    Log::warning("Failed to dispatch vendor email notification in updateSlotTime: " . $emailError->getMessage());
                }
            }

            // Trigger calendar sync
            if (class_exists(SyncOrderCalendarEvents::class)) {
                try {
                    dispatch(new SyncOrderCalendarEvents($order->id));
                } catch (\Throwable $e) {
                    Log::warning("Failed to dispatch calendar sync on updateSlotTime: " . $e->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Order slot and service updated successfully',
                'data' => [
                    'slot' => $slot->fresh(['vendor', 'service', 'order']),
                    'order_service' => $orderService->fresh(['vendor', 'service', 'order'])
                ]
            ]);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Resource not found or access denied.'
            ], 404);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to update slot time: ' . $e->getMessage()
            ], 500);
        }
    }
}

