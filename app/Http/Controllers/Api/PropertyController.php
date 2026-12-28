<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Agent;
use App\Models\Property;
use App\Models\Company;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Validation\Rule;
use Illuminate\Validation\Rules\Enum;
use App\Enums\PropertyStatus;
use App\Enums\PropertyType;
use App\Enums\OccupancyType;
use App\Enums\MediaAccessType;

class PropertyController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        try {
            $user = $request->user();
            $properties = Property::select([
                'id', 'uuid', 'listing_price', 'bedrooms', 'bathrooms', 'square_footage', 
                'year_constructed', 'parking_spots', 'property_type', 'property_status', 
                'suite', 'address', 'city', 'province', 'postal_code', 'country', 
                'latitude', 'longitude', 'map_zoom', 'map_type', 'map_center_lat', 'map_center_lng',
                'status', 'tour_activated', 'created_at', 'agent_id', 'organization_id', 'co_agents'
            ])->with([
                'agent' => function($query) {
                    $query->select('id', 'uuid', 'first_name', 'last_name', 'company_name', 'email', 'status', 'primary_phone');
                },
                'orders' => function($query) use ($user) {
                    $this->limitOrdersForListingViewer($query, $user);
                    $query->select('id', 'uuid', 'property_id', 'agent_id', 'amount', 'paid_amount', 'payment_status', 'order_status', 'created_at', 'co_agents', 'release_media_before_payment')
                          ->orderBy('created_at', 'desc');
                },
                'orders.agent:id,uuid',
                'orders.invoices' => function($query) {
                    $query->select('id', 'order_id', 'status', 'total', 'paid_amount', 'refunded_amount');
                },
                'orders.tours' => function($query) {
                    $query->select('id', 'uuid', 'order_id', 'is_publish');
                },
                'orders.tours.files' => function($query) {
                    $query->select('id', 'uuid', 'tour_id', 'file_path', 'is_featured', 'type', 'variants', 'is_processing', 'service_id', 'created_at', 'is_admin_approved')
                          ->with('service:id,uuid');
                },
                'organization' => function($query) {
                    $query->select('id', 'uuid', 'name', 'slug', 'domain', 'is_whitelabel');
                },
                'organization.domains'
            ]);

            if ($user instanceof \App\Models\Agent) {
                $agent = Agent::where('uuid', $user->uuid)->firstOrFail();
                $properties->forAgent($agent);
            } else if ($user instanceof \App\Models\SubAccount) {
                $user->loadMissing(['role']);
                $email = strtolower(trim($user->primary_email));
                $uuid = (string)$user->uuid;
                $canViewAll = $user->canViewAllAgentOrders();

                $orderQuery = \App\Models\Order::query();
                if ($canViewAll && !empty($user->agent_id)) {
                    $orderQuery->where('agent_id', $user->agent_id)
                        ->orWhere('co_agents', 'like', '%' . $uuid . '%')
                        ->orWhere('co_agents', 'like', '%' . $email . '%');
                } else {
                    $orderQuery->where('co_agents', 'like', '%' . $uuid . '%')
                        ->orWhere('co_agents', 'like', '%' . $email . '%');
                }
                $orderPropertyIds = $orderQuery->pluck('property_id')->filter()->unique()->toArray();

                $properties->where(function ($q) use ($user, $email, $uuid, $canViewAll, $orderPropertyIds) {
                    $q->where('co_agents', 'like', '%' . $uuid . '%')
                      ->orWhere('co_agents', 'like', '%' . $email . '%');

                    if ($canViewAll && !empty($user->agent_id)) {
                        $q->orWhere('agent_id', $user->agent_id);
                    }

                    if (!empty($orderPropertyIds)) {
                        $q->orWhereIn('id', $orderPropertyIds);
                    }
                });
            } else if ($user instanceof \App\Models\Vendor) {
                $vendorId = $user->id;
                $properties->whereHas('orders.slots', function ($query) use ($vendorId) {
                    $query->where('vendor_id', $vendorId);
                });
            }

            // Filters & Search
            if ($request->filled('search')) {
                $rawSearch = trim((string) $request->input('search'));
                $terms = preg_split('/[\s,]+/', mb_strtolower($rawSearch), -1, PREG_SPLIT_NO_EMPTY);
                $driver = $properties->getConnection()->getDriverName();
                $idCastType = in_array($driver, ['mysql', 'mariadb'], true) ? 'CHAR' : 'TEXT';

                if (!empty($terms)) {
                    $properties->where(function ($outerQuery) use ($terms, $idCastType) {
                        foreach ($terms as $term) {
                            $escaped = addcslashes($term, '%_\\');
                            $pattern = "%{$escaped}%";
                            $orderIdTerm = ltrim($term, '#');
                            $orderIdPattern = $orderIdTerm !== '' ? '%' . addcslashes($orderIdTerm, '%_\\') . '%' : $pattern;

                            $outerQuery->where(function ($q) use ($pattern, $orderIdPattern, $idCastType) {
                                $q->whereRaw('LOWER(address) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(city) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(suite) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(province) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(postal_code) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(country) LIKE ?', [$pattern])
                                  ->orWhereRaw('LOWER(mls_number) LIKE ?', [$pattern])
                                  ->orWhereHas('orders', function ($oq) use ($pattern, $orderIdPattern, $idCastType) {
                                      $oq->whereRaw("LOWER(CAST(id AS {$idCastType})) LIKE ?", [$orderIdPattern])
                                         ->orWhereRaw("LOWER(CAST(uuid AS {$idCastType})) LIKE ?", [$pattern]);
                                  });
                            });
                        }
                    });
                }
            }

            if ($request->filled('status') && $request->input('status') !== 'all') {
                $status = $request->input('status');
                if ($status === 'Active') {
                    $properties->where(function ($query) {
                        $query->whereDoesntHave('orders')
                            ->orWhereHas('orders', fn ($orders) => $orders->where('order_status', '!=', 'Cancelled'));
                    });
                } else if ($status === 'Cancelled') {
                    $properties->whereHas('orders', function ($oq) {
                        $oq->where('order_status', 'Cancelled');
                    });
                } else if ($status === 'Approval Pending') {
                    $properties->whereHas('orders.tours.files', function ($fq) {
                        $fq->where(function ($sub) {
                            $sub->where('is_admin_approved', false)
                                ->orWhere('is_admin_approved', 0)
                                ->orWhere('is_admin_approved', '0');
                        });
                    });
                } else {
                    $properties->where('property_status', $status);
                }
            }

            if ($request->filled('tour_activated') && $request->input('tour_activated') !== 'all') {
                $tourVal = filter_var($request->input('tour_activated'), FILTER_VALIDATE_BOOLEAN);
                $properties->where('tour_activated', $tourVal);
            }

            if ($request->filled('agent') && $request->input('agent') !== 'all') {
                $agentParam = $request->input('agent');
                $properties->whereHas('agent', function ($aq) use ($agentParam) {
                    $aq->where('uuid', $agentParam);
                });
            }

            // Sorting
            $sortBy = $request->input('sort_by', 'newest');
            switch ($sortBy) {
                case 'oldest':
                    $properties->orderBy('created_at', 'asc');
                    break;
                case 'price_high':
                    $properties->orderBy('listing_price', 'desc');
                    break;
                case 'price_low':
                    $properties->orderBy('listing_price', 'asc');
                    break;
                case 'address_asc':
                    $properties->orderBy('address', 'asc');
                    break;
                case 'address_desc':
                    $properties->orderBy('address', 'desc');
                    break;
                case 'newest':
                default:
                    $properties->orderBy('created_at', 'desc');
                    break;
            }

            // Determine if request should be paginated
            $shouldPaginate = $request->has('page') || $request->has('per_page') || $request->boolean('paginate');

            if ($shouldPaginate) {
                $perPage = max(1, min((int) $request->input('per_page', 10), 100));
                $paginated = $properties->paginate($perPage);
                $propertyCollection = $paginated->getCollection();
            } else {
                $paginated = null;
                $propertyCollection = $properties->get();
            }

            $propertyCollection->each(function ($property) {
                if (!$property->orders) {
                    return;
                }

                foreach ($property->orders as $order) {
                    // 1. Calculate media approval status
                    $unapprovedCount = 0;
                    $firstServiceUuid = null;

                    if ($order->tours) {
                        foreach ($order->tours as $tour) {
                            if ($tour->files) {
                                foreach ($tour->files as $file) {
                                    if ($file->is_admin_approved === false || $file->is_admin_approved === 0 || $file->is_admin_approved === '0') {
                                        $unapprovedCount++;
                                        if (!$firstServiceUuid && $file->service && !empty($file->service->uuid)) {
                                            $firstServiceUuid = (string) $file->service->uuid;
                                        }
                                    }
                                }
                            }
                        }
                    }

                    $order->has_pending_approval = $unapprovedCount > 0;
                    $order->media_approval_required = $unapprovedCount > 0;
                    $order->has_unapproved_media = $unapprovedCount > 0;
                    $order->unapproved_files_count = $unapprovedCount;
                    $order->pending_approval_service_uuid = $firstServiceUuid;

                    // 2. Calculate accurate payment status (PAID, PARTIALLY_PAID, REFUNDED, CANCELLED, UNPAID)
                    $isCancelled = strtoupper(trim((string)$order->order_status)) === 'CANCELLED';
                    if ($isCancelled) {
                        $order->payment_status = 'CANCELLED';
                        continue;
                    }

                    $invoices = $order->invoices ? $order->invoices->whereNotIn('status', ['void']) : collect();

                    if ($invoices->isNotEmpty()) {
                        $refundedInvoices = collect();
                        $paidInvoices = collect();
                        $partialInvoices = collect();
                        $unpaidInvoices = collect();

                        foreach ($invoices as $inv) {
                            $invTotal = (float) ($inv->total ?? 0);
                            $invPaid = (float) ($inv->paid_amount ?? 0);
                            $invRefunded = (float) ($inv->refunded_amount ?? 0);
                            $netPaid = max(0.0, $invPaid - $invRefunded);
                            $invStatus = strtolower(trim((string)$inv->status));

                            if ($invStatus === 'refunded' || ($invRefunded > 0 && $netPaid <= 0)) {
                                $refundedInvoices->push($inv);
                            } elseif ($invStatus === 'partially_refunded' || $invStatus === 'partially_paid' || ($netPaid > 0 && $netPaid < $invTotal)) {
                                $partialInvoices->push($inv);
                            } elseif ($invStatus === 'paid' || ($invTotal > 0 && $netPaid >= $invTotal)) {
                                $paidInvoices->push($inv);
                            } else {
                                $unpaidInvoices->push($inv);
                            }
                        }

                        if ($refundedInvoices->count() === $invoices->count()) {
                            // All invoices are refunded -> Full Refunded
                            $order->payment_status = 'REFUNDED';
                        } elseif ($partialInvoices->isNotEmpty()) {
                            // Any invoice is partially paid/partially refunded -> Partially Paid
                            $order->payment_status = 'PARTIALLY_PAID';
                        } elseif ($paidInvoices->isNotEmpty() && $unpaidInvoices->isNotEmpty()) {
                            // Some are paid and some are unpaid (with or without refunded invoices) -> Partially Paid
                            $order->payment_status = 'PARTIALLY_PAID';
                        } elseif ($paidInvoices->isNotEmpty() && $unpaidInvoices->isEmpty()) {
                            // Non-refunded invoices are all paid (e.g. 1 refunded, others paid) -> Paid
                            $order->payment_status = 'PAID';
                        } elseif ($unpaidInvoices->isNotEmpty() && $paidInvoices->isEmpty()) {
                            // Non-refunded invoices are all unpaid -> Unpaid
                            $order->payment_status = 'UNPAID';
                        } else {
                            $order->payment_status = 'UNPAID';
                        }
                    } else {
                        $paid = (float) ($order->paid_amount ?? 0);
                        $total = (float) ($order->amount ?? 0);
                        $rawStatus = strtoupper(trim((string) $order->payment_status));

                        if ($rawStatus === 'REFUNDED') {
                            $order->payment_status = 'REFUNDED';
                        } elseif ($rawStatus === 'PAID' || ($total > 0 && $paid >= $total)) {
                            $order->payment_status = 'PAID';
                        } elseif ($paid > 0 || in_array($rawStatus, ['PARTIAL', 'PARTIALLY_PAID'])) {
                            $order->payment_status = 'PARTIALLY_PAID';
                        } else {
                            $order->payment_status = 'UNPAID';
                        }
                    }
                }
            });

            if ($shouldPaginate && $paginated) {
                return response()->json([
                    'status' => true,
                    'message' => 'Properties retrieved successfully',
                    'data' => $paginated->items(),
                    'pagination' => [
                        'current_page' => $paginated->currentPage(),
                        'last_page' => $paginated->lastPage(),
                        'per_page' => $paginated->perPage(),
                        'total' => $paginated->total(),
                        'from' => $paginated->firstItem(),
                        'to' => $paginated->lastItem(),
                        'has_more' => $paginated->hasMorePages(),
                    ]
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Properties retrieved successfully',
                'data' => $propertyCollection
            ]);
        } catch (\Exception $e) {
            Log::error('Error retrieving properties: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve properties',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        try {
            $nullableFields = [
                'listing_price', 'mls_number', 'bedrooms', 'bathrooms', 'square_footage', 
                'lot_size', 'year_constructed', 'parking_spots', 'property_type', 
                'property_status', 'heading', 'description', 'suite', 'postal_code',
                'latitude', 'longitude', 'map_zoom', 'map_type', 'map_center_lat', 'map_center_lng'
            ];
            foreach ($nullableFields as $field) {
                if ($request->has($field) && $request->input($field) === '') {
                    $request->merge([$field => null]);
                }
            }

            $validator = Validator::make($request->all(), [
                'listing_price' => 'nullable|numeric|min:0',
                'mls_number' => 'nullable|string|max:50|unique:properties',
                'agent_id' => 'required|exists:agents,uuid',
                'bedrooms' => 'nullable|integer|min:0|max:20',
                'bathrooms' => 'nullable|numeric|min:0|max:20',
                'square_footage' => 'nullable|integer|min:0',
                'lot_size' => 'nullable|string|max:100',
                'year_constructed' => 'nullable|integer|min:1800|max:' . date('Y'),
                'parking_spots' => 'nullable|integer|min:0|max:50',
                'property_type' => ['nullable', new Enum(PropertyType::class)],
                'property_status' => ['nullable', new Enum(PropertyStatus::class)],
                'heading' => 'nullable|string|max:255',
                'description' => 'nullable|string',
                'suite' => 'nullable|string|max:100',
                'address' => 'required|string|max:255',
                'city' => 'required|string|max:100',
                'province' => 'required|string|max:50',
                'postal_code' => 'nullable|string|max:20',
                'country' => 'required|string|max:50',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'map_zoom' => 'nullable|integer|between:1,21',
                'map_type' => 'nullable|string|in:roadmap,satellite,hybrid,terrain',
                'map_center_lat' => 'nullable|numeric|between:-90,90',
                'map_center_lng' => 'nullable|numeric|between:-180,180',
                'tour_activated' => 'sometimes|boolean',
                'publish_date' => 'nullable|date|after_or_equal:today',
                'property_website' => 'nullable|url|max:255',
                'mls_property' => 'nullable|url|max:255',
                'occupancy' => ['sometimes', new Enum(OccupancyType::class)],
                'media_creator_access' => ['nullable', new Enum(MediaAccessType::class)],
                'instructions' => 'nullable|string|max:500',
                'animals_on_property' => 'sometimes|boolean',
                'co_agents' => 'nullable|array',
                'co_agents.*' => 'email|max:255',
                'send_statistics_email' => 'sometimes|boolean',
                'statistics_email_frequency' => 'nullable|string|max:50',
                'statistics_email_recipients' => 'nullable|array',
                'statistics_email_recipients.*' => 'email|max:255',
            ], [
                'mls_number.required' => 'MLS number is mandatory.',
                'mls_number.unique' => 'This MLS number is already in use. Please provide a unique MLS number.',
                'agent_id.required' => 'Agent is mandatory.',
                'agent_id.exists' => 'The selected agent does not exist.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = $validator->validated();
            $data['tour_activated'] = $request->get('tour_activated', false);
            $data['animals_on_property'] = $request->get('animals_on_property', false);
            $agent = Agent::where('uuid', $data['agent_id'])->firstOrFail();
            $data['agent_id'] = $agent->id;
            $data['organization_id'] = $agent->organization_id;

            // Enforce business rule: One property per unique address + suite + city combination within the organization
            $existingProperty = $this->findDuplicateProperty(
                $agent->organization_id,
                $data['address'] ?? null,
                $data['suite'] ?? null,
                $data['city'] ?? null
            );

            if ($existingProperty) {
                $existingProperty->update($data);
                $property = $existingProperty->fresh();
            } else {
                $property = Property::create($data);
            }

            return response()->json([
                'status' => true,
                'message' => $existingProperty ? 'Property already exists and was updated successfully' : 'Property created successfully',
                'data' => $property
            ], $existingProperty ? 200 : 201);
        } catch (\Exception $e) {
            Log::error('Error creating property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to create property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function show($uuid): JsonResponse
    {
        try {
            $user = auth()->user();
            $query = Property::with([
                'agent',
                'orders' => fn ($orders) => $this->limitOrdersForListingViewer($orders, $user),
                'orders.agent:id,uuid',
                'orders.services.service',
                'orders.services.option',
                'orders.tours.files',
            ])->where('uuid', $uuid);
            if ($user instanceof Agent) {
                $query->forAgent($user);
            }
            $property = $query->firstOrFail();
            return response()->json([
                'status' => true,
                'message' => 'Property retrieved successfully',
                'data' => $property
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Property not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error retrieving property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to retrieve property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    private function limitOrdersForListingViewer($orders, $user): void
    {
        if ($user instanceof Agent) {
            $orders->forAgent($user);
        } elseif ($user instanceof \App\Models\SubAccount) {
            $orders->where(function ($query) use ($user) {
                $query->where('co_agents', 'like', '%' . $user->uuid . '%');
                if (filled($user->primary_email)) {
                    $query->orWhere('co_agents', 'like', '%' . $user->primary_email . '%');
                }
                if ($user->canViewAllAgentOrders() && $user->agent_id) {
                    $query->orWhere('agent_id', $user->agent_id);
                }
            });
        }
    }

    public function update(Request $request, $uuid): JsonResponse
    {
        try {
            $property = Property::where('uuid', $uuid)->firstOrFail();

            $user = auth()->user();
            if ($user instanceof \App\Models\Vendor) {
                $vendorId = $user->id;
                $hasSlot = $property->orders()->whereHas('slots', function ($query) use ($vendorId) {
                    $query->where('vendor_id', $vendorId);
                })->exists();

                if (!$hasSlot) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized: You are not assigned to this property.'
                    ], 403);
                }
            }

            $nullableFields = [
                'listing_price', 'mls_number', 'bedrooms', 'bathrooms', 'square_footage', 
                'lot_size', 'year_constructed', 'parking_spots', 'property_type', 
                'property_status', 'heading', 'description', 'suite', 'postal_code',
                'latitude', 'longitude', 'map_zoom', 'map_type', 'map_center_lat', 'map_center_lng'
            ];
            foreach ($nullableFields as $field) {
                if ($request->has($field) && $request->input($field) === '') {
                    $request->merge([$field => null]);
                }
            }

            $validator = Validator::make($request->all(), [
                'listing_price' => 'nullable|numeric|min:0',
                'mls_number' => [
                    'nullable',
                    'string',
                    'max:50',
                    Rule::unique('properties')->ignore($property->id)
                ],
                'agent_id' => 'sometimes|required|exists:agents,uuid',
                'bedrooms' => 'nullable|integer|min:0|max:20',
                'bathrooms' => 'nullable|numeric|min:0|max:20',
                'square_footage' => 'nullable|integer|min:0',
                'lot_size' => 'nullable|string|max:100',
                'year_constructed' => 'nullable|integer|min:1800|max:' . date('Y'),
                'parking_spots' => 'nullable|integer|min:0|max:50',
                'property_type' => ['nullable', new Enum(PropertyType::class)],
                'property_status' => ['nullable', new Enum(PropertyStatus::class)],
                'heading' => 'nullable|string|max:255',
                'description' => 'nullable|string',
                'suite' => 'nullable|string|max:100',
                'address' => 'sometimes|required|string|max:255',
                'city' => 'sometimes|required|string|max:100',
                'province' => 'sometimes|required|string|max:50',
                'postal_code' => 'nullable|string|max:20',
                'country' => 'sometimes|required|string|max:50',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'map_zoom' => 'nullable|integer|between:1,21',
                'map_type' => 'nullable|string|in:roadmap,satellite,hybrid,terrain',
                'map_center_lat' => 'nullable|numeric|between:-90,90',
                'map_center_lng' => 'nullable|numeric|between:-180,180',
                'tour_activated' => 'sometimes|boolean',
                'publish_date' => 'nullable|date|after_or_equal:today',
                'property_website' => 'nullable|url|max:255',
                'mls_property' => 'nullable|url|max:255',
                'occupancy' => ['sometimes', new Enum(OccupancyType::class)],
                'media_creator_access' => ['nullable', new Enum(MediaAccessType::class)],
                'instructions' => 'nullable|string|max:500',
                'animals_on_property' => 'sometimes|boolean',
                'co_agents' => 'nullable|array',
                'co_agents.*' => 'email|max:255',
                'send_statistics_email' => 'sometimes|boolean',
                'statistics_email_frequency' => 'nullable|string|max:50',
                'statistics_email_recipients' => 'nullable|array',
                'statistics_email_recipients.*' => 'email|max:255',
            ], [
                'mls_number.required' => 'MLS number is mandatory.',
                'mls_number.unique' => 'This MLS number is already in use. Please provide a unique MLS number.',
                'agent_id.required' => 'Agent is mandatory.',
                'agent_id.exists' => 'The selected agent does not exist.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = $validator->validated();
            if (isset($data['agent_id'])) {
                $agent = Agent::where('uuid', $data['agent_id'])->firstOrFail();
                $data['agent_id'] = $agent->id;
            }

            if ($duplicateResponse = $this->checkDuplicateOnUpdate($property, $data)) {
                return $duplicateResponse;
            }

            $property->update($data);

            if (array_key_exists('address', $data) || array_key_exists('city', $data) || array_key_exists('province', $data)) {
                $locationParts = array_filter([$property->city, $property->province], fn ($v) => filled($v));
                $property->orders()->update([
                    'property_address' => $property->address,
                    'property_location' => implode(', ', $locationParts),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Property updated successfully',
                'data' => $property
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'property not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error updating property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function updateStatus(Request $request, $uuid): JsonResponse
    {
        try {
            $data = $request->validate([
                'status' => 'required|boolean',
            ]);

            $property = Property::where('uuid', $uuid)->firstOrFail();
            $property->status = $data['status'];
            $property->save();

            return response()->json([
                'status' => true,
                'message' => 'Property status updated successfully',
                'data' => $property
            ]);
        } catch (ValidationException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Validation error',
                'errors' => $e->errors()
            ], 422);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Property not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error updating user status: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Property status update failed',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function destroy($uuid): JsonResponse
    {
        try {
            $property = Property::where('uuid', $uuid)->firstOrFail();
            $property->delete();

            return response()->json([
                'status' => true,
                'message' => 'Property deleted successfully'
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'Property not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error deleting property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to delete property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function orderStoreProperty(Request $request): JsonResponse
    {
        try {
            $nullableFields = [
                'listing_price', 'mls_number', 'bedrooms', 'bathrooms', 'square_footage', 
                'lot_size', 'year_constructed', 'parking_spots', 'property_type', 
                'property_status', 'heading', 'description', 'suite', 'postal_code',
                'latitude', 'longitude', 'map_zoom', 'map_type', 'map_center_lat', 'map_center_lng'
            ];
            foreach ($nullableFields as $field) {
                if ($request->has($field) && $request->input($field) === '') {
                    $request->merge([$field => null]);
                }
            }

            $validator = Validator::make($request->all(), [
                'listing_price' => 'nullable|numeric|min:0',
                'mls_number' => 'nullable|string|max:50|unique:properties',
                'agent_id' => 'nullable|exists:agents,uuid',
                'bedrooms' => 'nullable|integer|min:0|max:20',
                'bathrooms' => 'nullable|numeric|min:0|max:20',
                'square_footage' => 'nullable|integer|min:0',
                'lot_size' => 'nullable|string|max:100',
                'year_constructed' => 'nullable|integer|min:1800|max:' . date('Y'),
                'parking_spots' => 'nullable|integer|min:0|max:50',
                'property_type' => ['nullable', new Enum(PropertyType::class)],
                'property_status' => ['nullable', new Enum(PropertyStatus::class)],
                'heading' => 'nullable|string|max:255',
                'description' => 'nullable|string',
                'suite' => 'nullable|string|max:100',
                'address' => 'required|string|max:255',
                'city' => 'required|string|max:100',
                'province' => 'required|string|max:50',
                'postal_code' => 'nullable|string|max:20',
                'country' => 'sometimes|string|max:50',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'map_zoom' => 'nullable|integer|between:1,21',
                'map_type' => 'nullable|string|in:roadmap,satellite,hybrid,terrain',
                'map_center_lat' => 'nullable|numeric|between:-90,90',
                'map_center_lng' => 'nullable|numeric|between:-180,180',
                'tour_activated' => 'sometimes|boolean',
                'publish_date' => 'nullable|date|after_or_equal:today',
                'property_website' => 'nullable|url|max:255',
                'mls_property' => 'nullable|url|max:255',
                'occupancy' => ['sometimes', new Enum(OccupancyType::class)],
                'media_creator_access' => ['nullable', new Enum(MediaAccessType::class)],
                'instructions' => 'nullable|string|max:500',
                'animals_on_property' => 'sometimes|boolean',
                'co_agents' => 'nullable|array',
                'co_agents.*' => 'email|max:255',
                'send_statistics_email' => 'sometimes|boolean',
                'statistics_email_frequency' => 'nullable|string|max:50',
                'statistics_email_recipients' => 'nullable|array',
                'statistics_email_recipients.*' => 'email|max:255',
            ], [
                'mls_number.unique' => 'This MLS number is already in use. Please provide a unique MLS number.',
                'agent_id.exists' => 'The selected agent does not exist.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = $validator->validated();
            $data['tour_activated'] = $request->get('tour_activated', false);
            $data['animals_on_property'] = $request->get('animals_on_property', false);
            $organizationId = app()->bound('current_organization_id')
                ? app('current_organization_id')
                : (auth()->user()?->organization_id ?? null);

            if (!empty($data['agent_id']) && $data['agent_id'] != "") {
                $agent = Agent::where('uuid', $data['agent_id'])->firstOrFail();
                $data['agent_id'] = $agent->id;
                if ($agent->organization_id) {
                    $data['organization_id'] = $agent->organization_id;
                    $organizationId = $agent->organization_id;
                }
            }

            $existingProperty = $this->findDuplicateProperty(
                $organizationId,
                $data['address'] ?? null,
                $data['suite'] ?? null,
                $data['city'] ?? null
            );

            if ($existingProperty) {
                $existingProperty->update($data);
                $property = $existingProperty->fresh();
            } else {
                $property = Property::create($data);
            }

            return response()->json([
                'status' => true,
                'message' => $existingProperty ? 'Property already exists and was updated successfully' : 'property created successfully',
                'data' => $property
            ], $existingProperty ? 200 : 201);
        } catch (\Exception $e) {
            Log::error('Error creating property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to create property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    public function orderUpdateProperty(Request $request, $uuid): JsonResponse
    {
        try {
            $user = $request->user();
            $query = Property::where('uuid', $uuid);
            if ($user instanceof Agent) {
                $query->forAgent($user);
            }
            $property = $query->firstOrFail();

            if ($user instanceof \App\Models\Vendor) {
                $vendorId = $user->id;
                $hasSlot = $property->orders()->whereHas('slots', function ($query) use ($vendorId) {
                    $query->where('vendor_id', $vendorId);
                })->exists();

                if (!$hasSlot) {
                    return response()->json([
                        'status' => false,
                        'message' => 'Unauthorized: You are not assigned to this property.'
                    ], 403);
                }
            }

            $nullableFields = [
                'listing_price', 'mls_number', 'bedrooms', 'bathrooms', 'square_footage', 
                'lot_size', 'year_constructed', 'parking_spots', 'property_type', 
                'property_status', 'heading', 'description', 'suite', 'postal_code',
                'latitude', 'longitude', 'map_zoom', 'map_type', 'map_center_lat', 'map_center_lng'
            ];
            foreach ($nullableFields as $field) {
                if ($request->has($field) && $request->input($field) === '') {
                    $request->merge([$field => null]);
                }
            }

            $validator = Validator::make($request->all(), [
                'listing_price' => 'nullable|numeric|min:0',
                'mls_number' => [
                    'nullable',
                    'string',
                    'max:50',
                    Rule::unique('properties')->ignore($property->id)
                ],
                'agent_id' => 'nullable|exists:agents,uuid',
                'bedrooms' => 'nullable|integer|min:0|max:20',
                'bathrooms' => 'nullable|numeric|min:0|max:20',
                'square_footage' => 'nullable|integer|min:0',
                'lot_size' => 'nullable|string|max:100',
                'year_constructed' => 'nullable|integer|min:1800|max:' . date('Y'),
                'parking_spots' => 'nullable|integer|min:0|max:50',
                'property_type' => ['nullable', new Enum(PropertyType::class)],
                'property_status' => ['nullable', new Enum(PropertyStatus::class)],
                'heading' => 'nullable|string|max:255',
                'description' => 'nullable|string',
                'suite' => 'nullable|string|max:100',
                'address' => 'sometimes|required|string|max:255',
                'city' => 'sometimes|required|string|max:100',
                'province' => 'sometimes|required|string|max:50',
                'postal_code' => 'nullable|string|max:20',
                'country' => 'sometimes|string|max:50',
                'latitude' => 'nullable|numeric|between:-90,90',
                'longitude' => 'nullable|numeric|between:-180,180',
                'map_zoom' => 'nullable|integer|between:1,21',
                'map_type' => 'nullable|string|in:roadmap,satellite,hybrid,terrain',
                'map_center_lat' => 'nullable|numeric|between:-90,90',
                'map_center_lng' => 'nullable|numeric|between:-180,180',
                'tour_activated' => 'sometimes|boolean',
                'publish_date' => 'nullable|date|after_or_equal:today',
                'property_website' => 'nullable|url|max:255',
                'mls_property' => 'nullable|url|max:255',
                'occupancy' => ['sometimes', new Enum(OccupancyType::class)],
                'media_creator_access' => ['nullable', new Enum(MediaAccessType::class)],
                'instructions' => 'nullable|string|max:500',
                'animals_on_property' => 'sometimes|boolean',
                'co_agents' => 'nullable|array',
                'co_agents.*' => 'email|max:255',
                'send_statistics_email' => 'sometimes|boolean',
                'statistics_email_frequency' => 'nullable|string|max:50',
                'statistics_email_recipients' => 'nullable|array',
                'statistics_email_recipients.*' => 'email|max:255',
            ], [
                'mls_number.unique' => 'This MLS number is already in use. Please provide a unique MLS number.',
                'agent_id.exists' => 'The selected agent does not exist.',
            ]);

            if ($validator->fails()) {
                return response()->json([
                    'status' => false,
                    'message' => 'Validation error',
                    'errors' => $validator->errors()
                ], 422);
            }

            $data = $validator->validated();
            unset($data['agent_id']);

            if ($duplicateResponse = $this->checkDuplicateOnUpdate($property, $data)) {
                return $duplicateResponse;
            }

            $property->update($data);

            if (array_key_exists('address', $data) || array_key_exists('city', $data) || array_key_exists('province', $data)) {
                $locationParts = array_filter([$property->city, $property->province], fn ($v) => filled($v));
                $property->orders()->update([
                    'property_address' => $property->address,
                    'property_location' => implode(', ', $locationParts),
                ]);
            }

            return response()->json([
                'status' => true,
                'message' => 'Property updated successfully',
                'data' => $property
            ]);
        } catch (ModelNotFoundException $e) {
            return response()->json([
                'status' => false,
                'message' => 'property not found'
            ], 404);
        } catch (\Exception $e) {
            Log::error('Error updating property: ' . $e->getMessage());
            return response()->json([
                'status' => false,
                'message' => 'Failed to update property',
                'error' => config('app.env') === 'production' ? null : $e->getMessage()
            ], 500);
        }
    }

    private function normalizeAddressValue(?string $value): ?string
    {
        if ($value === null) {
            return null;
        }
        $normalized = preg_replace('/\s+/', ' ', trim($value));
        return ($normalized === '' || $normalized === null) ? null : strtolower($normalized);
    }

    private function findDuplicateProperty(
        ?int $organizationId,
        ?string $address,
        ?string $suite,
        ?string $city,
        ?int $excludePropertyId = null
    ): ?Property {
        $addressNorm = $this->normalizeAddressValue($address);
        if ($addressNorm === null) {
            return null;
        }

        $suiteNorm = $this->normalizeAddressValue($suite);
        $cityNorm = $this->normalizeAddressValue($city);

        $query = Property::query();

        if ($organizationId !== null) {
            $query->where('organization_id', $organizationId);
        } else {
            $query->whereNull('organization_id');
        }

        if ($excludePropertyId !== null) {
            $query->where('id', '!=', $excludePropertyId);
        }

        $query->whereRaw('LOWER(TRIM(address)) = ?', [$addressNorm]);

        if ($suiteNorm !== null) {
            $query->whereRaw('LOWER(TRIM(suite)) = ?', [$suiteNorm]);
        } else {
            $query->where(function ($q) {
                $q->whereNull('suite')->orWhereRaw("TRIM(suite) = ''");
            });
        }

        if ($cityNorm !== null) {
            $query->whereRaw('LOWER(TRIM(city)) = ?', [$cityNorm]);
        }

        return $query->first();
    }

    private function checkDuplicateOnUpdate(Property $property, array $data): ?JsonResponse
    {
        if (
            !array_key_exists('address', $data) &&
            !array_key_exists('suite', $data) &&
            !array_key_exists('city', $data)
        ) {
            return null;
        }

        $address = array_key_exists('address', $data) ? $data['address'] : $property->address;
        $suite = array_key_exists('suite', $data) ? $data['suite'] : $property->suite;
        $city = array_key_exists('city', $data) ? $data['city'] : $property->city;

        $duplicate = $this->findDuplicateProperty(
            $property->organization_id,
            $address,
            $suite,
            $city,
            $property->id
        );

        if (!$duplicate) {
            return null;
        }

        return response()->json([
            'status' => false,
            'message' => 'A property with this address already exists.',
            'errors' => [
                'address' => ['A property with this address already exists.'],
            ],
        ], 422);
    }
}
