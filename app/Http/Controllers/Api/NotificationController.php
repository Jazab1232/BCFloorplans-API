<?php

namespace App\Http\Controllers\Api;

use App\Models\Order;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use App\Models\Agent;
use App\Models\Vendor;
use App\Models\User;
use App\Models\Organization;
use App\Services\SettingsService;
use Illuminate\Http\JsonResponse;
use Carbon\Carbon;
use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use App\Models\Notification as NotificationModel;

class NotificationController extends Controller
{
    public function store(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'source' => 'required|string|max:255', // e.g. order
            'source_id' => 'required|string|max:255', // e.g. order UUID
            'type' => 'required|string|max:255', // e.g. order_created, order_cancelled
            'description' => 'required|string',

            // UUID references
            'agent_uuid' => 'nullable|string|max:255',
            'vendor_uuids' => 'nullable|array',
            'vendor_uuids.*' => 'string|max:255',
            'user_uuid' => 'nullable|string|max:255',

            'role' => 'required|in:admin,vendor,agent',
            'created_by_name' => 'required|string|max:255',
            'meta_data' => 'nullable|array',
            'diff_data' => 'nullable|array',
        ]);

        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'message' => $validator->errors(),
            ], 422);
        }

        $data = $validator->validated();
        $data['uuid'] = (string) Str::uuid();

        if (isset($data['vendor_uuids'])) {
            $data['vendor_uuids'] = json_encode($data['vendor_uuids']);
        }

        // Auto-assign organization_id and enrich meta_data if source is order
        if (strtolower($data['source']) === 'order' && !empty($data['source_id'])) {
            $order = Order::withoutGlobalScopes()->where('uuid', $data['source_id'])->first();
            if ($order) {
                if (empty($data['organization_id'])) {
                    $data['organization_id'] = $order->organization_id;
                }
                if (empty($data['meta_data'])) {
                    $data['meta_data'] = [
                        'order_id' => $order->id,
                        'order_uuid' => $order->uuid,
                        'property_address' => $order->property_address,
                        'property_location' => $order->property_location,
                    ];
                }
            }
        }

        $notification = NotificationModel::create($data);

        return response()->json([
            'success' => true,
            'data' => $notification,
            'message' => 'Notification created successfully',
        ]);
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $user = Auth::user();

            if (!$user) {
                return response()->json([
                    'success' => false,
                    'data' => null,
                    'message' => 'User not authenticated',
                ], 401);
            }

            $query = $this->visibleNotificationsQuery($user);

            // Date window: default to last 1 month unless client explicitly requests a range or all
            $startDate = null;
            $endDate = null;

            // Accept explicit start/end, a relative month count (e.g., months=3), or all=true
            $request->validate([
                'start_date' => 'sometimes|date',
                'end_date' => 'sometimes|date',
                'months' => 'sometimes',
                'all' => 'sometimes',
            ]);

            $isAll = $request->boolean('all')
                || $request->input('all') === 'true'
                || $request->input('all') === '1'
                || $request->input('all') === 'all'
                || $request->input('months') === 'all';

            if (!$isAll) {
                if ($request->filled('start_date') || $request->filled('end_date')) {
                    $startDate = $request->filled('start_date')
                        ? Carbon::parse($request->input('start_date'))->startOfDay()
                        : null;
                    $endDate = $request->filled('end_date')
                        ? Carbon::parse($request->input('end_date'))->endOfDay()
                        : Carbon::now();
                } elseif ($request->filled('months') && is_numeric($request->input('months'))) {
                    $months = (int) $request->input('months');
                    $startDate = Carbon::now()->subMonths($months)->startOfDay();
                    $endDate = Carbon::now();
                } else {
                    // Default: restrict to last 1 month
                    $startDate = Carbon::now()->subMonth()->startOfDay();
                    $endDate = Carbon::now();
                }

                if ($startDate && $endDate) {
                    $query->whereBetween('created_at', [$startDate, $endDate]);
                } elseif ($startDate) {
                    $query->where('created_at', '>=', $startDate);
                } elseif ($endDate) {
                    $query->where('created_at', '<=', $endDate);
                }
            }

            // Get counts before fetching (using cloned query)
            $totalCount = (clone $query)->count();
            $unreadCount = (clone $query)->where('is_read', false)->count();

            // Get ALL notifications for the period (no pagination - frontend handles it)
            $notifications = $query
                ->orderByDesc('created_at')
                ->get();

            $notifications = $this->enrichNotifications($notifications);

            return response()->json([
                'success' => true,
                'data' => $notifications,
                'counts' => [
                    'total' => $totalCount,
                    'unread' => $unreadCount,
                    'read' => $totalCount - $unreadCount,
                ],
                'date_range' => [
                    'start' => $startDate ? $startDate->toDateTimeString() : null,
                    'end' => $endDate ? $endDate->toDateTimeString() : null,
                    'months' => $isAll ? 'all' : (int) $request->input('months', 1),
                    'all' => $isAll,
                ],
                'message' => 'Notifications fetched successfully',
            ]);

        } catch (ValidationException $e) {
            return response()->json([
                'success' => false,
                'data' => null,
                'message' => $e->validator->errors()->first(),
            ], 422);
        } catch (\Throwable $e) {
            Log::error('Notification index failed', [
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'data' => null,
                'message' => 'Internal server error',
            ], 500);
        }
    }


    public function markAsRead($uuid)
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated',
            ], 401);
        }

        $notification = $this->visibleNotificationsQuery($user)
            ->where('uuid', $uuid)
            ->first();

        if (!$notification) {
            return response()->json([
                'success' => false,
                'message' => 'Notification not found',
            ], 404);
        }

        $notification->update(['is_read' => true]);
        $this->enrichNotifications(collect([$notification]));

        return response()->json([
            'success' => true,
            'data' => $notification,
            'message' => 'Notification marked as read',
        ]);
    }

    public function markAllAsRead(): JsonResponse
    {
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'success' => false,
                'message' => 'User not authenticated',
            ], 401);
        }

        $updatedCount = $this->visibleNotificationsQuery($user)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json([
            'success' => true,
            'updated_count' => $updatedCount,
            'message' => 'All notifications marked as read',
        ]);
    }

    /**
     * Enrich notifications with their complete related order, agent, and property data
     */
    private function enrichNotifications($notifications)
    {
        if ($notifications->isEmpty()) {
            return $notifications;
        }

        $orderUuids = [];
        $orderIds = [];
        $slotUuids = [];
        $serviceUuids = [];

        foreach ($notifications as $notification) {
            $meta = $notification->meta_data ?? [];
            if (!empty($meta['order_uuid'])) {
                $orderUuids[] = $meta['order_uuid'];
            }
            if (!empty($meta['order_id'])) {
                $orderIds[] = $meta['order_id'];
            }
            if (!empty($notification->source_id)) {
                $src = strtolower($notification->source ?? '');
                if ($src === 'order') {
                    $orderUuids[] = $notification->source_id;
                } elseif ($src === 'orderslot' && empty($meta['order_uuid']) && empty($meta['order_id'])) {
                    $slotUuids[] = $notification->source_id;
                } elseif ($src === 'orderservice' && empty($meta['order_uuid']) && empty($meta['order_id'])) {
                    $serviceUuids[] = $notification->source_id;
                }
            }
        }

        if (!empty($slotUuids)) {
            $slotOrderIds = \App\Models\OrderSlot::whereIn('uuid', $slotUuids)->pluck('order_id')->all();
            $orderIds = array_merge($orderIds, $slotOrderIds);
        }

        if (!empty($serviceUuids)) {
            $serviceOrderIds = \App\Models\OrderService::whereIn('uuid', $serviceUuids)->pluck('order_id')->all();
            $orderIds = array_merge($orderIds, $serviceOrderIds);
        }

        $orderUuids = array_unique(array_filter($orderUuids));
        $orderIds = array_unique(array_filter($orderIds));

        $orders = collect();
        if (!empty($orderUuids) || !empty($orderIds)) {
            $orders = Order::withoutGlobalScopes()
                ->with([
                    'agent:id,uuid,first_name,last_name,email,primary_phone,secondary_phone,company_name',
                    'property:id,uuid,address,city,province,postal_code',
                    'services.service:id,uuid,name',
                    'services.option:id,title',
                    'slots.vendor:id,first_name,last_name',
                ])
                ->where(function ($q) use ($orderUuids, $orderIds) {
                    if (!empty($orderUuids)) {
                        $q->whereIn('uuid', $orderUuids);
                    }
                    if (!empty($orderIds)) {
                        $q->orWhereIn('id', $orderIds);
                    }
                })
                ->get();
        }

        $ordersByUuid = $orders->keyBy('uuid');
        $ordersById = $orders->keyBy('id');

        foreach ($notifications as $notification) {
            $meta = $notification->meta_data ?? [];
            $order = null;

            if (!empty($meta['order_uuid']) && isset($ordersByUuid[$meta['order_uuid']])) {
                $order = $ordersByUuid[$meta['order_uuid']];
            } elseif (!empty($meta['order_id']) && isset($ordersById[$meta['order_id']])) {
                $order = $ordersById[$meta['order_id']];
            } elseif (!empty($notification->source_id) && isset($ordersByUuid[$notification->source_id])) {
                $order = $ordersByUuid[$notification->source_id];
            }

            if ($order) {
                $notification->setRelation('order', $order);

                $metaUpdated = false;
                if (empty($meta['order_id'])) {
                    $meta['order_id'] = $order->id;
                    $metaUpdated = true;
                }
                if (empty($meta['order_uuid'])) {
                    $meta['order_uuid'] = $order->uuid;
                    $metaUpdated = true;
                }
                if (empty($meta['property_address']) && !empty($order->property_address)) {
                    $meta['property_address'] = $order->property_address;
                    $metaUpdated = true;
                }
                if (empty($meta['property_location']) && !empty($order->property_location)) {
                    $meta['property_location'] = $order->property_location;
                    $metaUpdated = true;
                }
                if (empty($meta['property_id']) && !empty($order->property_id)) {
                    $meta['property_id'] = $order->property_id;
                    $metaUpdated = true;
                }
                if (empty($meta['property_uuid']) && !empty($order->property?->uuid)) {
                    $meta['property_uuid'] = $order->property->uuid;
                    $metaUpdated = true;
                }
                if (empty($meta['agent_uuid']) && !empty($order->agent?->uuid)) {
                    $meta['agent_uuid'] = $order->agent->uuid;
                    $metaUpdated = true;
                }
                if (empty($meta['agent_name']) && $order->agent) {
                    $meta['agent_name'] = trim("{$order->agent->first_name} {$order->agent->last_name}");
                    $metaUpdated = true;
                }
                if (empty($meta['agent_email']) && !empty($order->agent?->email)) {
                    $meta['agent_email'] = $order->agent->email;
                    $metaUpdated = true;
                }
                if (empty($meta['agent_phone']) && (!empty($order->agent?->primary_phone) || !empty($order->agent?->secondary_phone))) {
                    $meta['agent_phone'] = $order->agent->primary_phone ?? $order->agent->secondary_phone;
                    $metaUpdated = true;
                }
                if (empty($meta['agent_company']) && !empty($order->agent?->company_name)) {
                    $meta['agent_company'] = $order->agent->company_name;
                    $metaUpdated = true;
                }
                if (empty($meta['amount']) && isset($order->amount)) {
                    $meta['amount'] = $order->amount;
                    $metaUpdated = true;
                }

                if ($metaUpdated) {
                    $notification->meta_data = $meta;
                }

                if (empty($notification->agent_uuid) && !empty($order->agent?->uuid)) {
                    $notification->agent_uuid = $order->agent->uuid;
                }
            }
        }

        return $notifications;
    }

    private function visibleNotificationsQuery($user)
    {
        $query = NotificationModel::query();

        if ($user instanceof Vendor) {
            return $query->where(function ($q) use ($user) {
                $q->where('vendor_uuids', 'ILIKE', "%{$user->uuid}%")
                    ->orWhere('user_uuid', $user->uuid);
            });
        }

        if ($user instanceof Agent) {
            return $query->visibleToAgent($user);
        }

        return $query->where(function ($q) use ($user) {
            $q->where('role', 'admin')
                ->orWhere('user_uuid', $user->uuid);
        });
    }

//      public function sendEmail(Request $request): JsonResponse
// {
//     try {
//         Log::info('Send email request received', ['request' => $request->all()]);

//         $data = $request->validate([
//             'to' => 'required|email',
//             'subject' => 'required|string|max:255',
//             'template' => 'required|string',
//             'data' => 'nullable|array',
//         ]);

//         NotificationFacade::route('mail', $data['to'])
//             ->notify(new SystemNotification(
//                 subject: $data['subject'],
//                 view: $data['template'],
//                 data: $data['data'] ?? []
//             ));

//         return response()->json([
//             'status' => true,
//             'message' => 'Email sent successfully'
//         ]);

//     } catch (\Throwable $e) {
//         Log::error('Email send failed', ['error' => $e->getMessage()]);

//         return response()->json([
//             'status' => false,
//             'message' => 'Failed to send email',
//             'error' => $e->getMessage()
//         ], 500);
//     }
// }

    public function sendEmail(Request $request): JsonResponse
    {
        $data = $request->validate([
            'to' => 'required|string|max:255',
            'subject' => 'required|string|max:255',
            'html' => 'required|string',
            'order_uuid' => 'nullable|string|max:255',
            'source_id' => 'nullable|string|max:255',
        ]);

        $toInput = strtolower(trim($data['to']));
        $isAdminTarget = in_array($toInput, ['admin', 'admins', 'all_admins', 'info@bcfplatform.com'])
            || !filter_var($data['to'], FILTER_VALIDATE_EMAIL);

        $order = null;
        $orderUuid = $request->input('order_uuid') ?: $request->input('source_id');
        if ($orderUuid) {
            $order = Order::withoutGlobalScopes()->where('uuid', $orderUuid)->first();
        }

        $orgId = $order?->organization_id;
        if (!$orgId) {
            $orgId = Auth::user()?->organization_id;
        }
        if (!$orgId && app()->bound('current_organization_id')) {
            $orgId = app('current_organization_id');
        }

        $organization = null;
        if ($orgId) {
            $organization = is_numeric($orgId)
                ? Organization::find($orgId)
                : Organization::where('uuid', $orgId)->first();
        }

        if ($isAdminTarget) {
            // Fallback: extract Order ID from subject or HTML if not provided directly
            if (!$order) {
                if (preg_match('/Order\s*#?([0-9]+)/i', $data['subject'] . ' ' . $data['html'], $matches)) {
                    $order = Order::withoutGlobalScopes()->where('id', (int) $matches[1])->first();
                }
            }

            if ($order && !$organization) {
                $orgId = $order->organization_id;
                $organization = $order->organization;
            }

            // 2. Resolve all active admins for this organization
            $adminEmails = [];
            if ($orgId) {
                $adminUsers = User::withoutGlobalScopes()
                    ->where('organization_id', $orgId)
                    ->where(function ($q) {
                        $q->where('account_closed', false)
                          ->orWhereNull('account_closed');
                    })
                    ->where(function ($q) {
                        $q->where('notification_email', true)
                          ->orWhereNull('notification_email');
                    })
                    ->get();

                foreach ($adminUsers as $adminUser) {
                    if (!empty($adminUser->email) && filter_var($adminUser->email, FILTER_VALIDATE_EMAIL)) {
                        $adminEmails[] = strtolower(trim($adminUser->email));
                    }
                    if (!empty($adminUser->secondary_email) && filter_var($adminUser->secondary_email, FILTER_VALIDATE_EMAIL)) {
                        $adminEmails[] = strtolower(trim($adminUser->secondary_email));
                    }
                }

                // Check portal_settings notification_email and organization contact_email
                if ($organization) {
                    try {
                        $settingsService = app(SettingsService::class);
                        $portalSettings = $settingsService->get($organization->uuid, 'portal_settings');
                        $portalNotificationEmail = $portalSettings['notification_email'] ?? null;
                        if (!empty($portalNotificationEmail) && filter_var($portalNotificationEmail, FILTER_VALIDATE_EMAIL)) {
                            $adminEmails[] = strtolower(trim($portalNotificationEmail));
                        }
                    } catch (\Throwable $e) {}

                    if (!empty($organization->contact_email) && filter_var($organization->contact_email, FILTER_VALIDATE_EMAIL)) {
                        $adminEmails[] = strtolower(trim($organization->contact_email));
                    }
                }
            }

            $adminEmails = array_values(array_unique($adminEmails));

            // Fallback if no admin emails were resolved
            if (empty($adminEmails)) {
                $fallback = $organization?->from_email ?: config('mail.from.address', 'noreply@tojuco.com');
                if ($fallback && filter_var($fallback, FILTER_VALIDATE_EMAIL)) {
                    $adminEmails = [$fallback];
                }
            }

            $sentCount = 0;
            foreach ($adminEmails as $email) {
                try {
                    $mailable = new \App\Mail\DynamicMailable(
                        $data['html'],
                        $data['subject'],
                        $organization,
                        'admin'
                    );
                    if (app(\App\Services\EmailDispatchService::class)->sendDirectMailable(
                        $mailable,
                        $email,
                        'admin',
                        $organization,
                        'admin_approval_required'
                    )) {
                        $sentCount++;
                    }
                } catch (\Throwable $mailEx) {
                    Log::error("Failed to send approval email to admin {$email}: " . $mailEx->getMessage());
                }
            }

            return response()->json([
                'status' => true,
                'message' => "Email sent successfully to {$sentCount} administrator(s)",
                'recipients_count' => $sentCount,
            ]);
        }

        $mailable = new \App\Mail\DynamicMailable(
            $data['html'],
            $data['subject'],
            $organization,
            'custom'
        );
        $sent = app(\App\Services\EmailDispatchService::class)->sendDirectMailable(
            $mailable,
            $data['to'],
            'custom',
            $organization,
            'custom_notification'
        );

        if (!$sent) {
            return response()->json([
                'status' => false,
                'message' => 'Email could not be sent',
            ], 500);
        }

        return response()->json([
            'status' => true,
            'message' => 'Email sent successfully'
        ]);
    }


}
