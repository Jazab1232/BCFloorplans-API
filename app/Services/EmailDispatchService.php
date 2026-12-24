<?php

namespace App\Services;

use App\Models\Organization;
use App\Models\EmailTemplate;
use App\Models\NotificationPreference;
use App\Models\EmailLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Log;
use App\Services\SettingsService;

class EmailDispatchService
{
    /**
     * Dispatch an event email to the appropriate recipients with role-appropriate content.
     * 
     * @param string $eventType    e.g., 'order_created', 'slot_booked', 'booking_reminder'
     * @param mixed  $model        The primary model (Order, OrderSlot, etc.)
     * @param array  $options      Additional context (recipient overrides, custom data, etc.)
     */
    public function dispatch(string $eventType, $model, array $options = []): bool
    {
        Log::info("EmailDispatchService: Dispatching event '{$eventType}'");

        // Idempotency check for agent_payment_received to prevent duplicate emails across webhook/redirect
        if ($eventType === 'agent_payment_received' && $model instanceof \App\Models\AgentPayment) {
            $meta = is_array($model->meta) ? $model->meta : (json_decode($model->meta, true) ?? []);
            if (!empty($meta['email_dispatched_at'])) {
                Log::info("EmailDispatchService: Email already dispatched for payment ID {$model->id} at {$meta['email_dispatched_at']}, skipping.");
                return true;
            }
        }

        $org = $options['organization'] ?? $this->resolveOrganization($model);
        if (!$org && !empty($options['data']['organization_slug'])) {
            $org = Organization::where('slug', $options['data']['organization_slug'])->first();
        } elseif (!$org && !empty($options['data']['organization_id'])) {
            $org = is_numeric($options['data']['organization_id'])
                ? Organization::find($options['data']['organization_id'])
                : Organization::where('uuid', $options['data']['organization_id'])->first();
        }
        $recipients = $this->resolveRecipients($eventType, $model, $org, $options);

        Log::info("EmailDispatchService: Found " . count($recipients) . " potential recipients");

        $dispatchedCount = 0;
        foreach ($recipients as $recipient) {
            // Check notification preferences — skip if disabled (unless force / bypass_preferences is set)
            if (!$this->isEmailEnabled($org, $recipient, $eventType, $options)) {
                Log::info("EmailDispatchService: Skipping email to {$recipient['email']} (role: {$recipient['role']}) - preference disabled");
                continue;
            }

            // Normalize options data (supports both direct options and nested options['data'])
            $optionsData = (!empty($options['data']) && is_array($options['data'])) ? $options['data'] : [];
            $directData = is_array($options) ? array_diff_key($options, array_flip(['recipients', 'order', 'data'])) : [];
            $preSeededData = array_merge($directData, $optionsData);
            if (!empty($options['order'])) {
                $preSeededData['order'] = $options['order'];
            }

            // Build role-specific data (filter sensitive info by role)
            $data = $this->buildRoleData($eventType, $model, $recipient, $org, $preSeededData);

            // Merge pre-seeded options data so overrides take precedence
            $data = array_merge($data, array_filter($preSeededData, fn($v) => !is_null($v)));

            // Re-enforce role-based privacy guards AFTER merging pre-seeded data
            // so vendors can NEVER receive pricing, payment status, or invoice fields.
            $data = $this->applyRolePrivacyFilters($recipient['role'] ?? 'agent', $data);

            // For order_updated emails sent to vendors, filter sections to only changes relevant
            // to that specific vendor (their own services/slots, notes, or package changes).
            // Skip sending completely if nothing in the update affects this vendor.
            if ($eventType === 'order_updated' && ($recipient['role'] ?? '') === 'vendor' && !empty($data['changes_sections'])) {
                $filteredSections = $this->filterChangesSectionsForVendor(
                    $data['changes_sections'],
                    $data['order'] ?? $model,
                    $recipient['model'] ?? null
                );

                if (empty($filteredSections)) {
                    Log::info("EmailDispatchService: Skipping order_updated email to vendor {$recipient['email']} - no changes relevant to this vendor");
                    continue;
                }

                $data['changes_sections'] = $filteredSections;
                $filteredFlat = [];
                foreach ($filteredSections as $sec) {
                    foreach ($sec['items'] ?? [] as $it) {
                        if (!empty($it['text'])) {
                            $filteredFlat[] = $it['text'];
                        }
                    }
                }
                $data['changes_summary'] = $filteredFlat;
            }


            try {
                // Resolve template: org DB override → default Blade
                $mailable = $this->buildMailable($eventType, $org, $recipient, $data);

                // Set whitelabel-aware from address
                $mailable = $this->setFromAddress($mailable, $org);

                // Send & log
                if ($this->sendAndLog($mailable, $recipient, $org, $eventType)) {
                    $dispatchedCount++;
                }
            } catch (\Throwable $e) {
                Log::error("EmailDispatchService: Error building or sending email for {$recipient['email']}", [
                    'error' => $e->getMessage(),
                    'trace' => $e->getTraceAsString()
                ]);
            }
        }

        if ($eventType === 'agent_payment_received' && $model instanceof \App\Models\AgentPayment && $dispatchedCount > 0) {
            $meta = is_array($model->meta) ? $model->meta : (json_decode($model->meta, true) ?? []);
            $meta['email_dispatched_at'] = now()->toISOString();
            $model->update(['meta' => $meta]);
        }

        return $dispatchedCount > 0;
    }

    /**
     * Resolve the organization context for a given model or auth state.
     */
    public function resolveOrganization($model): ?Organization
    {
        if (!$model) {
            return null;
        }

        if ($model instanceof Organization) {
            return $model;
        }

        if ($model instanceof \App\Models\OrderSlot) {
            $order = $model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null);
            return $order ? $this->resolveOrganization($order) : null;
        }

        if ($model instanceof \App\Models\OrderService) {
            $order = $model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null);
            return $order ? $this->resolveOrganization($order) : null;
        }

        if ($model instanceof \App\Models\Tour) {
            $order = $model->orders ?: ($model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null));
            return $order ? $this->resolveOrganization($order) : null;
        }

        if ($model instanceof \App\Models\TourLink) {
            return $model->tour ? $this->resolveOrganization($model->tour) : null;
        }

        if ($model instanceof \App\Models\TourFile) {
            return $model->tour ? $this->resolveOrganization($model->tour) : null;
        }

        if ($model instanceof \App\Models\OrderService) {
            return $model->order ? $this->resolveOrganization($model->order) : null;
        }

        if ($model instanceof \App\Models\AgentPayment) {
            if ($model->order) {
                $org = $this->resolveOrganization($model->order);
                if ($org)
                    return $org;
            }
            if ($model->invoice) {
                $org = $this->resolveOrganization($model->invoice);
                if ($org)
                    return $org;
            }
            if ($model->agent) {
                $org = $this->resolveOrganization($model->agent);
                if ($org)
                    return $org;
            }
        }

        if ($model instanceof \App\Models\Invoice) {
            if ($model->organization) {
                return $model->organization;
            }
            if ($model->order) {
                $org = $this->resolveOrganization($model->order);
                if ($org)
                    return $org;
            }
            if ($model->agent) {
                $org = $this->resolveOrganization($model->agent);
                if ($org)
                    return $org;
            }
        }

        if ($model instanceof \App\Models\VendorPayment) {
            if ($model->order) {
                $org = $this->resolveOrganization($model->order);
                if ($org) return $org;
            }
            if ($model->orderService && $model->orderService->order) {
                $org = $this->resolveOrganization($model->orderService->order);
                if ($org) return $org;
            }
            if ($model->vendor) {
                $org = $this->resolveOrganization($model->vendor);
                if ($org) return $org;
            }
        }

        if ($model instanceof \Illuminate\Database\Eloquent\Model) {
            if (method_exists($model, 'organization')) {
                $org = $model->organization;
                if ($org) {
                    return $org;
                }
            }

            if (isset($model->organization_id)) {
                // organization_id can be foreignId int on some tables, uuid string on others
                // Let's resolve safely
                $orgId = $model->organization_id;
                if (is_numeric($orgId)) {
                    return Organization::find($orgId);
                }
                return Organization::where('uuid', $orgId)->first();
            }
        }

        // Fallback to active organization context
        if (app()->bound('current_organization_id')) {
            $currentOrgId = app('current_organization_id');
            if (is_numeric($currentOrgId)) {
                return Organization::find($currentOrgId);
            }
            return Organization::where('uuid', $currentOrgId)->first();
        }

        // Fallback to auth user
        $user = auth()->user();
        if ($user && isset($user->organization_id)) {
            $userOrgId = $user->organization_id;
            if (is_numeric($userOrgId)) {
                return Organization::find($userOrgId);
            }
            return Organization::where('uuid', $userOrgId)->first();
        }

        return null;
    }

    /**
     * Determine list of recipients for the event type.
     */
    protected function resolveRecipients(string $eventType, $model, ?Organization $org, array $options = []): array
    {
        if (!empty($options['recipients'])) {
            return $options['recipients'];
        }

        $eventConfig = config("email-events.{$eventType}");
        if (!$eventConfig) {
            return [];
        }

        $allowedRoles = $options['allowed_roles'] ?? ($eventConfig['recipients'] ?? []);
        $recipients = [];

        $order = null;
        $slot = null;
        $payment = null;
        if (!empty($options['order'])) {
            $order = $options['order'];
        } elseif ($model instanceof \App\Models\Order) {
            $order = $model;
        }

        if ($model instanceof \App\Models\OrderSlot) {
            $slot = $model;
            if (!$order) {
                $order = $model->order;
            }
        } elseif ($model instanceof \App\Models\Tour) {
            if (!$order) {
                $order = $model->orders ?: ($model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null));
            }
        } elseif ($model instanceof \App\Models\TourLink) {
            if (!$order) {
                $tour = $model->tour;
                $order = $tour ? ($tour->orders ?: ($tour->order ?: ($tour->order_id ? \App\Models\Order::withoutGlobalScopes()->find($tour->order_id) : null))) : null;
            }
        } elseif ($model instanceof \App\Models\TourFile) {
            if (!$order) {
                $tour = $model->tour;
                $order = $tour ? ($tour->orders ?: ($tour->order ?: ($tour->order_id ? \App\Models\Order::withoutGlobalScopes()->find($tour->order_id) : null))) : null;
            }
        } elseif ($model instanceof \App\Models\OrderService) {
            if (!$order) {
                $order = $model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null);
            }
        } elseif ($model instanceof \App\Models\AgentPayment) {
            $payment = $model;
            if (!$order) {
                $order = $model->order ?: ($model->invoice ? $model->invoice->order : null);
            }
        } elseif ($model instanceof \App\Models\Invoice) {
            if (!$order) {
                $order = $model->order;
            }
        }



        // 1. Resolve Admin (users of this specific organization + org contact email)
        if (in_array('admin', $allowedRoles)) {
            $adminEmailsAdded = [];

            if ($org) {
                // Fetch active users belonging strictly to this organization (excluding platform super admins)
                $users = \App\Models\User::withoutGlobalScopes()
                    ->where('organization_id', $org->id)
                    ->where(function ($q) {
                        $q->where('account_closed', false)
                            ->orWhereNull('account_closed');
                    })
                    ->get();

                if ($users->isNotEmpty()) {
                    foreach ($users as $u) {
                        if ($u->email && !in_array(strtolower($u->email), $adminEmailsAdded)) {
                            $adminEmailsAdded[] = strtolower($u->email);
                            $recipients[] = [
                                'email' => $u->email,
                                'name' => trim($u->first_name . ' ' . $u->last_name),
                                'role' => 'admin',
                                'model' => $u,
                            ];
                        }
                    }
                }

                // Also include Organization portal_settings notification_email or contact_email if configured
                $adminEmail = null;
                try {
                    $settingsService = app(SettingsService::class);
                    $portalSettings = $settingsService->get($org->uuid, 'portal_settings');
                    $adminEmail = $portalSettings['notification_email'] ?? null;
                } catch (\Throwable $e) {
                }

                if (!$adminEmail) {
                    $adminEmail = $org->contact_email;
                }

                if ($adminEmail && !in_array(strtolower($adminEmail), $adminEmailsAdded)) {
                    $adminEmailsAdded[] = strtolower($adminEmail);
                    $recipients[] = [
                        'email' => $adminEmail,
                        'name' => 'Admin',
                        'role' => 'admin',
                    ];
                }
            }

            if (empty($recipients)) {
                $fallback = config('mail.from.address', 'support@bcfpsoftware.com');
                $recipients[] = [
                    'email' => $fallback,
                    'name' => 'Admin',
                    'role' => 'admin',
                ];
            }
        }

        // 2. Resolve Agent
        if (in_array('agent', $allowedRoles)) {
            $agent = null;
            if ($payment && $payment->agent) {
                $agent = $payment->agent;
            } elseif ($order && $order->agent) {
                $agent = $order->agent;
            } elseif ($order && !empty($order->agent_id)) {
                $agent = \App\Models\Agent::withoutGlobalScopes()->find($order->agent_id);
            } elseif ($model instanceof \App\Models\Agent) {
                $agent = $model;
            }


            if ($agent && !empty($agent->email)) {
                $recipients[] = [
                    'email' => $agent->email,
                    'name' => trim($agent->first_name . ' ' . $agent->last_name),
                    'role' => 'agent',
                    'model' => $agent,
                ];
            }

            // If payment was made by a co-agent (split invoice), also notify paying agent
            if ($payment && $payment->paidByAgent && $payment->paid_by_agent_id !== $payment->agent_id) {
                $payer = $payment->paidByAgent;
                if ($payer && !empty($payer->email) && strtolower($payer->email) !== strtolower($agent?->email ?? '')) {
                    $recipients[] = [
                        'email' => $payer->email,
                        'name' => trim($payer->first_name . ' ' . $payer->last_name),
                        'role' => 'agent',
                        'model' => $payer,
                    ];
                }
            }
        }

        // 3. Resolve Vendor
        if (in_array('vendor', $allowedRoles)) {
            $specificVendor = null;
            if (!empty($options['vendor_uuid'])) {
                $specificVendor = \App\Models\Vendor::withoutGlobalScopes()->where('uuid', $options['vendor_uuid'])->first();
            } elseif (!empty($options['vendor_id'])) {
                $specificVendor = is_numeric($options['vendor_id'])
                    ? \App\Models\Vendor::withoutGlobalScopes()->find($options['vendor_id'])
                    : \App\Models\Vendor::withoutGlobalScopes()->where('uuid', $options['vendor_id'])->first();
            }

            if ($specificVendor) {
                $vendorEmails = $this->getVendorEmails($specificVendor);
                foreach ($vendorEmails as $vEmail) {
                    $recipients[] = [
                        'email' => $vEmail,
                        'name' => trim($specificVendor->first_name . ' ' . $specificVendor->last_name),
                        'role' => 'vendor',
                        'model' => $specificVendor,
                    ];
                }
            } elseif ($slot && $slot->vendor_id) {
                // Fetch the vendor directly, bypassing global organization scopes (in case vendor has null or different org ID)
                $vendor = \App\Models\Vendor::withoutGlobalScopes()->find($slot->vendor_id);
                if ($vendor) {
                    $vendorEmails = $this->getVendorEmails($vendor);
                    foreach ($vendorEmails as $vEmail) {
                        $recipients[] = [
                            'email' => $vEmail,
                            'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                            'role' => 'vendor',
                            'model' => $vendor,
                        ];
                    }
                }
            } elseif ($order) {
                // Fetch all unique vendors in this order, bypassing global scopes
                $vendorIds = $order->slots->pluck('vendor_id')->filter()->unique();
                if ($vendorIds->isNotEmpty()) {
                    $vendors = \App\Models\Vendor::withoutGlobalScopes()->whereIn('id', $vendorIds)->get();
                    foreach ($vendors as $vendor) {
                        $vendorEmails = $this->getVendorEmails($vendor);
                        foreach ($vendorEmails as $vEmail) {
                            $recipients[] = [
                                'email' => $vEmail,
                                'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                                'role' => 'vendor',
                                'model' => $vendor,
                            ];
                        }
                    }
                }
            }
        }

        // Generic fallback — supports User, Agent, Vendor, SubAccount (password reset etc.)
        if (empty($recipients)) {
            if ($model instanceof \App\Models\User) {
                $role = 'admin';
                $recipients[] = [
                    'email' => $model->email,
                    'name' => trim(($model->first_name ?? $model->name ?? '') . ' ' . ($model->last_name ?? '')),
                    'role' => $role,
                    'model' => $model,
                ];
            } elseif ($model instanceof \App\Models\Agent) {
                $recipients[] = [
                    'email' => $model->email,
                    'name' => trim($model->first_name . ' ' . $model->last_name),
                    'role' => 'agent',
                    'model' => $model,
                ];
            } elseif ($model instanceof \App\Models\SubAccount) {
                $email = $model->primary_email ?? $model->secondary_email;
                if ($email) {
                    $recipients[] = [
                        'email' => $email,
                        'name' => trim($model->first_name . ' ' . $model->last_name),
                        'role' => 'agent',
                        'model' => $model,
                    ];
                }
            } elseif ($model instanceof \App\Models\Vendor) {
                $vendorEmails = $this->getVendorEmails($model);
                foreach ($vendorEmails as $vEmail) {
                    $recipients[] = [
                        'email' => $vEmail,
                        'name' => trim($model->first_name . ' ' . $model->last_name),
                        'role' => 'vendor',
                        'model' => $model,
                    ];
                    break; // Only first email for resets
                }
            }
        }

        return $recipients;
    }

    /**
     * Determine destination email address(es) for a Vendor based on their preferences.
     */
    protected function getVendorEmails(\App\Models\Vendor $vendor): array
    {
        $emailType = $vendor->email_type ?: $vendor->sync_email ?: 'primary';
        $emails = [];

        if (in_array($emailType, ['primary', 'both']) && !empty($vendor->email)) {
            $emails[] = trim($vendor->email);
        }

        if (in_array($emailType, ['secondary', 'both']) && !empty($vendor->secondary_email)) {
            $emails[] = trim($vendor->secondary_email);
        }

        // Fallback if selected email type is missing but the other exists
        if (empty($emails)) {
            if (!empty($vendor->email)) {
                $emails[] = trim($vendor->email);
            } elseif (!empty($vendor->secondary_email)) {
                $emails[] = trim($vendor->secondary_email);
            }
        }

        return array_unique(array_filter($emails));
    }

    /**
     * Check if the notification email is enabled for this event and role.
     */
    protected function isEmailEnabled(?Organization $org, array $recipient, string $eventType, array $options = []): bool
    {
        // Explicit force or manual dispatch bypasses preferences (e.g. manual Send To Client action)
        if (!empty($options['force']) || !empty($options['bypass_preferences'])) {
            return true;
        }

        $eventConfig = config("email-events.{$eventType}");
        if (!$eventConfig) {
            return false;
        }

        if (!empty($eventConfig['always_send'])) {
            return true;
        }

        $role = $recipient['role'];
        $orgId = $org ? $org->id : null;

        // Direct model toggle check (e.g. notification_email flag on Vendor or SubAccount)
        if (isset($recipient['model']) && isset($recipient['model']->notification_email)) {
            if (!(bool) $recipient['model']->notification_email) {
                return false;
            }
        }

        // Find user override if model exists and has ID
        $userId = null;
        if (isset($recipient['model']) && $recipient['model'] instanceof Model) {
            // Check if model belongs to users table
            $userId = ($recipient['model']->getTable() === 'users') ? $recipient['model']->id : null;
        }

        if ($userId) {
            $pref = NotificationPreference::withoutGlobalScopes()
                ->where('user_id', $userId)
                ->where('event_type', $eventType)
                ->first();
            if ($pref) {
                return (bool) $pref->email_enabled;
            }
        }

        if ($orgId) {
            $pref = NotificationPreference::withoutGlobalScopes()
                ->where('organization_id', $orgId)
                ->where('role', $role)
                ->where('event_type', $eventType)
                ->whereNull('user_id')
                ->first();
            if ($pref) {
                return (bool) $pref->email_enabled;
            }
        }

        return (bool) ($eventConfig['defaults'][$role] ?? true);
    }

    /**
     * Build role-specific data array.
     *
     * @param array $preSeededData Optional raw data from dispatch options, pre-seeded so event-specific
     *                             builders (e.g. password_reset URL builder) can read token/user_type.
     */
    protected function buildRoleData(string $eventType, $model, array $recipient, ?Organization $org, array $preSeededData = []): array
    {
        $role = $recipient['role'];
        $data = array_merge($preSeededData, [
            'event_type' => $eventType,
            'recipient_role' => $role,
            'recipient_name' => $recipient['name'] ?? 'User',
            'organization' => $org,
        ]);

        $order = null;
        $slot = null;
        $payment = null;
        $invoice = null;
        $orderService = null;

        if ($model instanceof \App\Models\Order) {
            $order = $model;
        } elseif ($model instanceof \App\Models\OrderSlot) {
            $slot = $model;
            $order = $model->order;
        } elseif ($model instanceof \App\Models\Tour) {
            $order = $preSeededData['order'] ?? ($model->orders ?: ($model->order ?: ($model->order_id ? \App\Models\Order::withoutGlobalScopes()->find($model->order_id) : null)));
            $data['tour'] = $model;
        } elseif ($model instanceof \App\Models\TourLink) {
            $tour = $model->tour;
            $order = $preSeededData['order'] ?? ($tour ? ($tour->orders ?: ($tour->order ?: ($tour->order_id ? \App\Models\Order::withoutGlobalScopes()->find($tour->order_id) : null))) : null);
            $data['tour'] = $tour;
            $data['tour_link'] = $model;
        } elseif ($model instanceof \App\Models\TourFile) {
            $tour = $model->tour;
            $order = $preSeededData['order'] ?? ($tour ? ($tour->orders ?: ($tour->order ?: ($tour->order_id ? \App\Models\Order::withoutGlobalScopes()->find($tour->order_id) : null))) : null);
            $data['tour'] = $tour;
            $data['tour_file'] = $model;

        } elseif ($model instanceof \App\Models\OrderService) {
            $orderService = $model;
            $order = $model->order;
            $data['order_service'] = $model;
            if ($model->service) {
                $data['service'] = $model->service;
                $data['service_name'] = $model->service->name;
            }
        } elseif ($model instanceof \App\Models\AgentPayment) {
            $payment = $model;
            if (!$payment->relationLoaded('order') && $payment->order_id) {
                $payment->load('order.property', 'order.services.service', 'order.agent');
            }
            if (!$payment->relationLoaded('invoice') && $payment->invoice_id) {
                $payment->load('invoice.items.orderService.service');
            }
            if (!$payment->relationLoaded('orderService') && $payment->order_service_id) {
                $payment->load('orderService.service');
            }

            $order = $payment->order ?: ($payment->invoice ? $payment->invoice->order : null);
            $invoice = $payment->invoice;
            $orderService = $payment->orderService;
        } elseif ($model instanceof \App\Models\Invoice) {
            $invoice = $model;
            $order = $model->order;
        }

        if ($payment) {
            $data['payment'] = $payment;
            $data['amount'] = '$' . number_format((float) $payment->amount, 2);
            $data['currency'] = strtoupper($payment->currency ?? 'USD');
            $data['payment_method'] = ucfirst($payment->payment_method ?? 'Card');
            $data['payment_type'] = $payment->payment_type;
            $data['payment_mode'] = $payment->payment_mode;
            $data['receipt_url'] = $payment->stripe_receipt_url;

            $paidServicesList = [];
            $serviceName = null;
            $isPartial = false;

            if ($orderService && $orderService->service) {
                $serviceName = $orderService->service->name;
                $paidServicesList[] = $serviceName;
                $isPartial = true;
            } elseif ($invoice && $invoice->items && $invoice->items->isNotEmpty()) {
                foreach ($invoice->items as $item) {
                    $sName = $item->orderService?->service?->name ?? $item->description;
                    if ($sName) {
                        $paidServicesList[] = $sName;
                    }
                }
                $orderServiceCount = ($order && $order->services) ? $order->services->count() : 0;
                if ($orderServiceCount > 0 && $invoice->items->count() < $orderServiceCount) {
                    $isPartial = true;
                }
            }

            if ($payment->payment_type === 'partial' || $payment->payment_type === 'service') {
                $isPartial = true;
            }

            if (empty($serviceName) && count($paidServicesList) === 1) {
                $serviceName = $paidServicesList[0];
            }

            if ($isPartial) {
                if ($serviceName) {
                    $scopeDesc = "Partial Invoice - Service: {$serviceName}";
                } elseif (!empty($paidServicesList)) {
                    $scopeDesc = "Partial Invoice - Services: " . implode(', ', $paidServicesList);
                } else {
                    $scopeDesc = "Partial Order Invoice";
                }
            } else {
                $scopeDesc = "Full Order Invoice";
            }

            $data['is_partial'] = $isPartial;
            $data['service_name'] = $serviceName;
            $data['paid_services'] = $paidServicesList;
            $data['payment_scope_description'] = $scopeDesc;

            if ($invoice) {
                $data['invoice'] = $invoice;
                $data['invoice_id'] = $invoice->id;
                $data['invoice_number'] = $invoice->invoice_number ?? ('INV-' . $invoice->id);
                $data['invoice_total'] = '$' . number_format((float) $invoice->total, 2);
                $data['invoice_paid_amount'] = '$' . number_format((float) $invoice->paid_amount, 2);
                $rem = max(0, (float) $invoice->total - (float) $invoice->paid_amount);
                $data['invoice_remaining_balance'] = '$' . number_format($rem, 2);
                $data['is_invoice_fully_paid'] = ($rem <= 0);
            }

            // Creator & admin payment info
            $paymentMeta = is_array($payment->meta) ? $payment->meta : json_decode($payment->meta, true) ?? [];
            $sessionMeta = $paymentMeta['metadata'] ?? [];
            $creatorName = $paymentMeta['creator_name'] ?? $sessionMeta['creator_name'] ?? null;
            $creatorEmail = $paymentMeta['creator_email'] ?? $sessionMeta['creator_email'] ?? null;

            $agent = $payment->agent ?: ($order ? $order->agent : null);
            $agentName = $agent ? trim($agent->first_name . ' ' . $agent->last_name) : 'Agent';

            $paidByAdmin = !empty($paymentMeta['paid_by_admin']);
            if (!$paidByAdmin && !empty($creatorName) && $creatorName !== 'System') {
                if (strtolower(trim($creatorName)) !== strtolower(trim($agentName))) {
                    $paidByAdmin = true;
                }
            }

            $data['paid_by_admin'] = $paidByAdmin;
            $data['creator_name'] = $creatorName ?: ($paidByAdmin ? 'Administrator' : null);
            $data['creator_email'] = $creatorEmail;
            $data['payer_name'] = $creatorName ?: $agentName;
            $data['agent_name'] = $agentName;
            $data['agent_email'] = $agent ? $agent->email : '';
        }

        if ($order) {
            $data['order'] = $order;
            $data['order_id'] = $order->id;
            $data['property_address'] = $order->property_address;
            $data['property_location'] = $order->property_location;
            $data['agent_name'] = $order->agent ? trim($order->agent->first_name . ' ' . $order->agent->last_name) : 'Agent';
            $data['agent_email'] = $order->agent ? $order->agent->email : '';
            $data['agent_phone'] = $order->agent ? $order->agent->primary_phone : '';

            // PRICING FILTER: Hide prices from vendors
            if ($role !== 'vendor') {
                $data['amount'] = '$' . number_format($order->amount, 2);
                $data['payment_status'] = $order->payment_status;
                $data['services'] = $order->services;
            } else {
                $data['amount'] = null;
                $data['payment_status'] = null;

                // Only show vendor's assigned services
                $vendorModel = $recipient['model'] ?? null;
                if ($vendorModel) {
                    $data['services'] = $order->services()->whereHas('service.orderSlots', function ($q) use ($vendorModel) {
                        $q->where('vendor_id', $vendorModel->id);
                    })->get();
                } else {
                    $data['services'] = collect();
                }
            }

            $data['slots'] = $order->slots;
            $data['notes'] = $order->notes;
            $data['show_internal_notes'] = ($role === 'admin');

            $order->loadMissing(['slots.service', 'slots.vendor', 'services.service', 'services.option']);

            $orderMeta = is_string($order->meta) ? json_decode($order->meta, true) : ($order->meta ?? []);
            $fpAreas = $orderMeta['floorplan_areas'] ?? [];
            $fpNotes = $orderMeta['floorplan_notes'] ?? '';

            $data['floorplan_areas'] = is_array($fpAreas) ? implode(', ', $fpAreas) : (string) $fpAreas;
            $data['floorplan_notes'] = (string) $fpNotes;

            $fpSectionHtml = '';
            if (!empty($fpAreas) || !empty($fpNotes)) {
                $fpSectionHtml .= '<div style="background-color: #EFF6FF; padding: 18px; border-radius: 8px; border: 1px solid #BFDBFE; margin-bottom: 20px;">';
                $fpSectionHtml .= '<h3 style="font-size: 15px; margin: 0 0 10px; color: #1E40AF; border-bottom: 1px solid #DBEAFE; padding-bottom: 8px;">📐 Floor Plan - Other Areas to Measure</h3>';
                if (!empty($fpAreas)) {
                    $areasStr = is_array($fpAreas) ? implode(', ', $fpAreas) : $fpAreas;
                    $fpSectionHtml .= '<p style="margin: 0 0 6px; font-size: 14px; color: #1E3A8A;"><strong>Requested Areas:</strong> ' . htmlspecialchars($areasStr) . '</p>';
                }
                if (!empty($fpNotes)) {
                    $fpSectionHtml .= '<p style="margin: 0; font-size: 14px; color: #1E3A8A;"><strong>Special Instructions:</strong> ' . htmlspecialchars($fpNotes) . '</p>';
                }
                $fpSectionHtml .= '</div>';
            }
            $data['floorplan_section'] = $fpSectionHtml;

            $appointmentsHtml = '';
            if ($order->slots && $order->slots->isNotEmpty()) {
                $slotList = $order->slots->values();
                $slotCount = $slotList->count();
                foreach ($slotList as $idx => $s) {
                    $sService = $s->service ? htmlspecialchars($s->service->name) : 'Service';
                    $sDate = $s->date ? \Carbon\Carbon::parse($s->date)->format('F j, Y') : 'TBD';
                    $sTime = htmlspecialchars(($s->start_time ?? '') . ($s->end_time ? ' - ' . $s->end_time : ''));
                    $sVendor = $s->vendor ? htmlspecialchars(trim(($s->vendor->first_name ?? '') . ' ' . ($s->vendor->last_name ?? ''))) : 'Unassigned';
                    $isLast = ($idx === $slotCount - 1);
                    $borderStyle = $isLast ? '' : ' border-bottom: 1px solid #E5E7EB;';

                    $appointmentsHtml .= '<div style="padding: 10px 0;' . $borderStyle . ' font-size: 14px;">';
                    $appointmentsHtml .= '<p style="margin: 0 0 4px; font-weight: bold; color: #111827;">' . $sService . '</p>';
                    $appointmentsHtml .= '<p style="margin: 0 0 2px; color: #4B5563;">Date: ' . $sDate . '</p>';
                    $appointmentsHtml .= '<p style="margin: 0 0 2px; color: #4B5563;">Time: ' . $sTime . '</p>';
                    if ($role !== 'vendor') {
                        $appointmentsHtml .= '<p style="margin: 0; color: #4B5563;">Vendor: ' . $sVendor . '</p>';
                    }
                    $appointmentsHtml .= '</div>';
                }

                if (!$slot) {
                    $firstSlot = $order->slots->first();
                    if ($firstSlot) {
                        if (empty($data['date']) && $firstSlot->date) {
                            $data['date'] = \Carbon\Carbon::parse($firstSlot->date)->format('F j, Y');
                        }
                        if (empty($data['start_time']) && $firstSlot->start_time) {
                            $data['start_time'] = $firstSlot->start_time . ($firstSlot->end_time ? ' - ' . $firstSlot->end_time : '');
                            $data['end_time'] = $firstSlot->end_time;
                        }
                        if (empty($data['service_name']) && $firstSlot->service) {
                            $data['service_name'] = $firstSlot->service->name;
                        }
                        if (empty($data['vendor_name']) && $firstSlot->vendor) {
                            $data['vendor_name'] = trim(($firstSlot->vendor->first_name ?? '') . ' ' . ($firstSlot->vendor->last_name ?? ''));
                        }
                    }
                }
            }
            $data['scheduled_appointments'] = $appointmentsHtml;
        }

        if ($slot) {
            $data['slot'] = $slot;
            $data['date'] = \Carbon\Carbon::parse($slot->date)->format('F j, Y');
            $data['start_time'] = $slot->start_time;
            $data['end_time'] = $slot->end_time;
            $data['service_name'] = $slot->service ? $slot->service->name : 'Service';

            // Resolve vendor for this slot / recipient
            $slotVendor = null;
            if (!empty($recipient['model']) && $recipient['model'] instanceof \App\Models\Vendor && ($role === 'vendor' || $eventType === 'slot_cancelled')) {
                $slotVendor = $recipient['model'];
            } elseif (!empty($preSeededData['vendor_uuid'])) {
                $slotVendor = \App\Models\Vendor::withoutGlobalScopes()->where('uuid', $preSeededData['vendor_uuid'])->first();
            } else {
                $slotVendor = $slot->vendor;
            }

            if ($slotVendor) {
                $data['vendor_name'] = trim($slotVendor->first_name . ' ' . $slotVendor->last_name);
                $data['vendor_phone'] = $slotVendor->primary_phone ?? $slotVendor->phone ?? '';
                $data['vendor_email'] = $slotVendor->email ?? '';
                if ($role === 'vendor' || $eventType === 'slot_cancelled') {
                    $slot->setRelation('vendor', $slotVendor);
                }
            }
        }

        if ($eventType === 'order_cancelled' && $order) {
            $data['cancellation_reason'] = $order->cancellation_reason;
            if ($role !== 'vendor') {
                $data['cancellation_fee'] = '$' . number_format($order->cancellation_fee ?? 0, 2);
            } else {
                $data['cancellation_fee'] = null;
            }
        }

        // ── Service & Service URL Deep Link Resolution ────────────────────────
        $serviceObj = $data['service'] ?? ($orderService?->service ?? ($preSeededData['service'] ?? null));
        if (is_numeric($serviceObj)) {
            $serviceObj = \App\Models\Service::find((int) $serviceObj);
        } elseif (is_string($serviceObj) && \Illuminate\Support\Str::isUuid($serviceObj)) {
            $serviceObj = \App\Models\Service::where('uuid', $serviceObj)->first();
        }

        if ($serviceObj) {
            $data['service'] = $serviceObj;
            if (empty($data['service_name'])) {
                $data['service_name'] = $serviceObj->name;
            }
        }

        // Filter out floorplan measurement areas if this notification is NOT for a floorplan service
        $isFloorplanRelevant = false;
        $targetService = $slot?->service ?? ($serviceObj ?? null);

        if ($targetService) {
            // Service/Slot-specific event (e.g. slot_booked, slot_rescheduled)
            $sName = strtolower($targetService->name ?? '');
            $cName = strtolower($targetService->category?->name ?? '');
            $isFloorplanRelevant = str_contains($sName, 'floor') || str_contains($cName, 'floor');
        } elseif ($role === 'vendor' && $order) {
            // Vendor recipient: only show if this vendor is assigned to a floorplan slot
            $vendorModel = $recipient['model'] ?? null;
            $vendorEmail = $recipient['email'] ?? null;
            $isFloorplanRelevant = $order->slots->contains(function ($s) use ($vendorModel, $vendorEmail) {
                $matchVendor = ($vendorModel && $s->vendor_id == $vendorModel->id) ||
                               ($vendorEmail && $s->vendor && $s->vendor->email === $vendorEmail);
                if (!$matchVendor) return false;
                $sName = strtolower($s->service?->name ?? '');
                $cName = strtolower($s->service?->category?->name ?? '');
                return str_contains($sName, 'floor') || str_contains($cName, 'floor');
            });
        } elseif ($order) {
            // Order-level event for Admin / Agent: only show if the order includes a floorplan service
            $isFloorplanRelevant = $order->services->contains(function ($s) {
                $sName = strtolower($s->service?->name ?? '');
                $cName = strtolower($s->service?->category?->name ?? '');
                return str_contains($sName, 'floor') || str_contains($cName, 'floor');
            }) || $order->slots->contains(function ($s) {
                $sName = strtolower($s->service?->name ?? '');
                $cName = strtolower($s->service?->category?->name ?? '');
                return str_contains($sName, 'floor') || str_contains($cName, 'floor');
            });
        }

        if (!$isFloorplanRelevant) {
            $data['floorplan_areas'] = '';
            $data['floorplan_notes'] = '';
            $data['floorplan_section'] = '';
        }

        if ($order) {
            $agent = $order->agent ?: ($order->agent_id ? \App\Models\Agent::withoutGlobalScopes()->find($order->agent_id) : null);
            if ($agent && empty($data['agent_name'])) {
                $data['agent_name'] = trim(($agent->first_name ?? '') . ' ' . ($agent->last_name ?? ''));
            }
            if (empty($data['property_address'])) {
                $data['property_address'] = $order->property_address ?? 'Property';
            }
            if (empty($data['order_id'])) {
                $data['order_id'] = $order->id;
            }
            if (empty($data['order_uuid'])) {
                $data['order_uuid'] = $order->uuid;
            }
        }

        if ($order && empty($data['service_url'])) {
            $propUuid = $order->property?->uuid;
            if (!$propUuid && !empty($order->property_id)) {
                $propUuid = \App\Models\Property::withoutGlobalScopes()->where('id', $order->property_id)->value('uuid');
            }
            $svcUuid = $serviceObj?->uuid;

            $baseUrl = $this->resolvePortalBaseUrl($role, $org);

            $query = [];
            if ($svcUuid) $query['serviceId'] = $svcUuid;
            if ($propUuid) $query['listingId'] = $propUuid;
            $queryString = !empty($query) ? '?' . http_build_query($query) : '';

            $data['service_url'] = "{$baseUrl}/dashboard/file-manager/{$order->uuid}{$queryString}";
        }


        // ── Password Reset ─────────────────────────────────────────────────────
        if (
            $eventType === 'password_reset' &&
            (!$model
                || $model instanceof \App\Models\User
                || $model instanceof \App\Models\Agent
                || $model instanceof \App\Models\SubAccount
                || $model instanceof \App\Models\Vendor)
        ) {
            $token = $data['token'] ?? null;
            $email = $recipient['email'] ?? '';
            $userType = $data['user_type'] ?? $role;

            // 1. Check for local request origin (preserves localhost:port during local testing)
            $origin = $data['origin'] ?? request()?->header('Origin') ?? request()?->header('Referer');
            $isLocalOrigin = false;
            $baseUrl = null;

            if ($origin) {
                $parsedOrigin = parse_url($origin);
                $originHost = strtolower($parsedOrigin['host'] ?? '');
                if ($originHost === 'localhost' || $originHost === '127.0.0.1' || str_ends_with($originHost, '.localhost')) {
                    $isLocalOrigin = true;
                    $originPort = !empty($parsedOrigin['port']) ? ':' . $parsedOrigin['port'] : '';
                    $originScheme = !empty($parsedOrigin['scheme']) ? $parsedOrigin['scheme'] : 'http';
                    $baseUrl = "{$originScheme}://{$originHost}{$originPort}";
                }
            }

            // 2. If request was sent directly from a custom whitelabel domain (neither localhost nor platform tojuco.com)
            if (!$isLocalOrigin && !empty($originHost) && !str_contains($originHost, 'tojuco.com')) {
                $originPort = !empty($parsedOrigin['port']) ? ':' . $parsedOrigin['port'] : '';
                $originScheme = !empty($parsedOrigin['scheme']) ? $parsedOrigin['scheme'] : 'https';
                $baseUrl = "{$originScheme}://{$originHost}{$originPort}";
            }

            // 3. Fallback to unified portal base URL resolution (whitelabel org domains or non-whitelabel .env)
            if (!$baseUrl) {
                $baseUrl = $this->resolvePortalBaseUrl($userType, $org, $originHost);
            }

            if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
                $baseUrl = (str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1')) ? 'http://' . $baseUrl : 'https://' . $baseUrl;
            }

            $baseUrl = rtrim($baseUrl, '/');

            // 2. Resolve organization slug for agent path
            $orgSlug = $org?->slug ?? $data['organization_slug'] ?? null;
            if (!$orgSlug && $model && isset($model->organization_id)) {
                $orgModel = Organization::find($model->organization_id);
                $orgSlug = $orgModel?->slug;
                if (!$org && $orgModel) {
                    $org = $orgModel;
                }
            }

            // Path varies by role and presence of organization slug
            if ($userType === 'agent') {
                $resetPath = !empty($orgSlug) ? "/{$orgSlug}/new-password" : '/agent/new-password';
            } elseif ($userType === 'vendor') {
                $resetPath = '/vendor/new-password';
            } else {
                $resetPath = '/new-password';
            }

            $resetUrl = $baseUrl . $resetPath
                . '?token=' . urlencode($token ?? '')
                . '&email=' . urlencode($email)
                . '&role=' . urlencode($userType);

            $data['url'] = $resetUrl;
            $data['reset_link'] = $resetUrl;
            $data['token'] = $token;
            $data['user_type'] = $userType;
            $data['organization_name'] = $org?->name ?: 'Tojuco';
        }
        // ── End Password Reset ─────────────────────────────────────────────────

        return $data;
    }

    /**
     * Build the mailable instance, checking for DB template override first.
     */
    protected function buildMailable(string $eventType, ?Organization $org, array $recipient, array $data)
    {
        $eventConfig = config("email-events.{$eventType}");
        if (!$eventConfig) {
            throw new \Exception("Event type not registered: {$eventType}");
        }

        $role = $recipient['role'] ?? 'agent';

        // 0. Runtime content override (e.g. from sendPreview)
        $overrideHtml = null;
        if (!empty($data['content_overrides']) && is_array($data['content_overrides'])) {
            $overrideHtml = $data['content_overrides'][$role] ?? null;
        }
        if (!$overrideHtml && !empty($data['content_override'])) {
            $overrideHtml = $data['content_override'];
        }

        if ($overrideHtml) {
            $placeholders = $this->buildPlaceholders($eventType, $org, $recipient, $data);
            $parsedContent = EmailTemplate::replacePlaceholders($overrideHtml, $placeholders);

            $subject = null;
            if (!empty($data['subject_overrides']) && is_array($data['subject_overrides'])) {
                $subject = $data['subject_overrides'][$role] ?? null;
            }
            if (!$subject && !empty($data['subject_override'])) {
                $subject = $data['subject_override'];
            }
            if (!$subject) {
                $subject = $eventConfig['label'] ?? 'Notification';
            }
            $subject = EmailTemplate::replacePlaceholders($subject, $placeholders);

            $dynAttachments = $this->resolveDynamicAttachments($eventType, $data);
            return new \App\Mail\DynamicMailable($parsedContent, $subject, $org, $role, $dynAttachments);
        }

        // 1. Check for DB override template (Tenant-specific first, fallback to Global; Role-specific first, fallback to all-roles)
        $templateQuery = EmailTemplate::withoutGlobalScopes()
            ->where(function ($q) use ($org) {
                if ($org) {
                    $q->where('organization_id', $org->id)->orWhereNull('organization_id');
                } else {
                    $q->whereNull('organization_id');
                }
            })
            ->where(function ($q) use ($eventType) {
                $q->where('event_type', $eventType)
                    ->orWhere('type', $eventType);
            })
            ->where('is_active', true);

        // First try to match role in recipient_type JSON array
        $template = (clone $templateQuery)
            ->where(function ($q) use ($role) {
                $q->whereJsonContains('recipient_type', $role)
                  ->orWhereJsonContains('recipient_type', strtolower($role));
            })
            ->orderByRaw('organization_id IS NULL ASC')
            ->first();

        // Fallback to template without explicit role (legacy or all roles)
        if (!$template) {
            $template = (clone $templateQuery)
                ->whereNull('recipient_type')
                ->orderByRaw('organization_id IS NULL ASC')
                ->first();
        }

        if ($template) {
            $placeholders = $this->buildPlaceholders($eventType, $org, $recipient, $data);
            $rawContent = (string) $template->content;

            // Legacy order_created DB templates often contain the single-slot placeholders
            // ({{service_name}}, {{schedule_date}}, {{schedule_time}}, {{vendor_name}}) under
            // "Scheduled Appointments" instead of {{scheduled_appointments}}, which only shows
            // the first service. Auto-upgrade that block at send time when multiple slots exist.
            if (
                $eventType === 'order_created'
                && !empty($placeholders['scheduled_appointments'])
                && !str_contains($rawContent, 'scheduled_appointments')
                && str_contains($rawContent, 'service_name')
            ) {
                $rawContent = preg_replace(
                    '/(<h[1-6][^>]*>\s*(?:<[^>]+>\s*)*Scheduled Appointments(?:\s*<\/[^>]+>)*\s*<\/h[1-6]>\s*)(?:<div\b[^>]*>.*?\{\{\s*service_name\s*\}\}.*?<\/div>|(?:<p\b[^>]*>.*?<\/p>\s*){1,5})/si',
                    '$1{{scheduled_appointments}}' . "\n",
                    $rawContent,
                    1
                ) ?? $rawContent;
            }

            $parsedContent = EmailTemplate::replacePlaceholders($rawContent, $placeholders);

            // Also parse placeholders inside the template title (subject line)
            $subject = EmailTemplate::replacePlaceholders((string) $template->title, $placeholders);

            $dynAttachments = $this->resolveDynamicAttachments($eventType, $data);

            return new \App\Mail\DynamicMailable($parsedContent, $subject, $org, $role, $dynAttachments);
        }

        // 2. Fall back to Blade Mailable
        $mailableClass = $eventConfig['mailable_class'] ?? null;
        if (!$mailableClass || !class_exists($mailableClass)) {
            throw new \Exception("Mailable class not found for event: {$eventType}");
        }

        $mailable = null;
        switch ($mailableClass) {
            case \App\Mail\OrderCreated::class:
                $mailable = new $mailableClass($data['order'], $data['recipient_name'], $recipient['role'], $data['show_internal_notes'] ?? false);
                break;

            case \App\Mail\OrderUpdated::class:
                $changes = $data['changes_summary'] ?? [];
                $sections = $data['changes_sections'] ?? [];
                $invoiceTotals = $data['invoice_totals'] ?? [];
                $mailable = new $mailableClass(
                    $data['order'],
                    $data['recipient_name'],
                    $recipient['role'],
                    $changes,
                    $data['show_internal_notes'] ?? false,
                    is_array($sections) ? $sections : [],
                    is_array($invoiceTotals) ? $invoiceTotals : []
                );
                break;

            case \App\Mail\OrderCancelled::class:
                $fee = isset($data['cancellation_fee']) ? (float) $data['cancellation_fee'] : (isset($data['order']->cancellation_fee) ? (float) $data['order']->cancellation_fee : null);
                $reason = $data['cancellation_reason'] ?? $data['order']->cancellation_reason ?? null;
                $mailable = new $mailableClass(
                    $data['order'],
                    $data['recipient_name'],
                    $recipient['role'],
                    $fee,
                    $reason,
                    $recipient['role'] === 'admin'
                );
                break;

            case \App\Mail\BookingReminder::class:
                $mailable = new $mailableClass($data['slot'], $recipient['role']);
                break;

            case \App\Mail\AgentPaymentReceived::class:
                $payment = $data['payment'] ?? null;
                $order = $data['order'] ?? null;
                $orderService = $data['order_service'] ?? null;
                $recipientRole = $recipient['role'] ?? 'agent';
                $recipientName = $recipient['name'] ?? $data['recipient_name'] ?? 'Customer';
                $mailable = new $mailableClass($payment, $order, $orderService, $recipientName, $recipientRole, $data);
                break;

            case \App\Mail\VendorPaymentProcessed::class:
                $mailable = new $mailableClass($data['payment'] ?? $data['services'], $data['services'], $data['recipient_name']);
                break;

            case \App\Mail\SlotBooked::class:
                $mailable = new $mailableClass($data['slot'], $data['recipient_name'], $recipient['role']);
                break;

            case \App\Mail\SlotCancelled::class:
                $mailable = new $mailableClass(
                    $data['slot'],
                    $data['recipient_name'],
                    $recipient['role'],
                    $data['cancellation_fee'] ?? ($data['cancellation_fee_raw'] ?? null),
                    $data['cancellation_reason'] ?? null
                );
                break;

            case \App\Mail\SlotRescheduled::class:
                $mailable = new $mailableClass(
                    $data['slot'],
                    $data['recipient_name'],
                    $recipient['role'],
                    $data['old_date'] ?? null,
                    $data['old_time'] ?? null
                );
                break;

            case \App\Mail\InvoiceCreated::class:
                $mailable = new $mailableClass($data['invoice'], $data['recipient_name'], $recipient['role']);
                break;

            case \App\Mail\MatterportExpiryReminder::class:
            case \App\Mail\MatterportExpired::class:
            case \App\Mail\MatterportRenewed::class:
                $recipientName = $recipient['name'] ?? $data['recipient_name'] ?? 'Valued Customer';
                $mailable = new $mailableClass(
                    $data['tour'] ?? null,
                    $recipientName,
                    $recipient['role'] ?? 'agent',
                    $data
                );
                break;

            case \App\Mail\ServiceCompleted::class:
                $orderService = $data['order_service'] ?? ($model instanceof \App\Models\OrderService ? $model : null);
                $mailable = new $mailableClass(
                    $orderService,
                    $data['recipient_name'] ?? ($recipient['name'] ?? 'Valued Customer'),
                    $recipient['role'] ?? 'agent',
                    $data
                );
                break;

            case \App\Mail\MediaUploaded::class:
                $tour = $data['tour'] ?? ($model instanceof \App\Models\Tour ? $model : null);
                $mailable = new $mailableClass(
                    $tour,
                    $data['recipient_name'] ?? ($recipient['name'] ?? 'Valued Customer'),
                    $recipient['role'] ?? 'agent',
                    $data
                );
                break;


            case \App\Mail\PasswordReset::class:
                $mailable = new $mailableClass(
                    $data['url'] ?? '',
                    $data['recipient_name'] ?? 'User',
                    $data['user_type'] ?? $recipient['role'] ?? 'admin',
                    $org
                );
                break;

            default:
                // Handle new/missing mailables dynamically if they accept data array
                $mailable = new $mailableClass($data);
                break;
        }

        if ($mailable) {
            $mailable->with([
                'organization' => $org,
                'recipientRole' => $recipient['role'],
                'recipientName' => $recipient['name'],
            ]);
        }

        return $mailable;
    }

    /**
     * Set dynamic "From" address based on org whitelabel status.
     *
     * Non-Whitelabel:
     *   From: "{Org Name} via Tojuco Solutions" <noreply@tojuco.com>
     *
     * Whitelabel:
     *   From: "{org->from_name}" <{org->from_email}>
     *   (Requires: org domain verified in Resend dashboard)
     */
    protected function setFromAddress($mailable, ?Organization $org)
    {
        $defaultFromEmail = config('services.resend.from_address', 'noreply@tojuco.com');
        $defaultFromName = config('services.resend.from_name', 'Tojuco Solutions');

        // ── Non-Whitelabel (or no org context) ────────────────────────────────
        if (!$org || !$org->is_whitelabel) {
            $orgName = $org?->name ?? $defaultFromName;
            $fromName = $org ? "{$orgName} (via {$defaultFromName})" : $defaultFromName;

            Log::info("EmailDispatchService: setFromAddress — non-whitelabel, sending from '{$defaultFromEmail}' as '{$fromName}'");
            return $mailable->from($defaultFromEmail, $fromName);
        }

        // ── Whitelabel — use org's own from_email & from_name ─────────────────
        $fromEmail = $org->from_email;
        $fromName = $org->from_name ?: $org->name;

        if (!$fromEmail) {
            // Whitelabel org has no from_email configured — fallback to verified default
            $fromName = ($org->name ?? $defaultFromName) . " (via {$defaultFromName})";
            Log::warning("EmailDispatchService: Whitelabel org [{$org->id}] '{$org->name}' has no from_email set. Falling back to '{$defaultFromEmail}'.");
            return $mailable->from($defaultFromEmail, $fromName);
        }

        Log::info("EmailDispatchService: setFromAddress — whitelabel org [{$org->id}], sending from '{$fromEmail}' as '{$fromName}'");
        return $mailable->from($fromEmail, $fromName);
    }

    /**
     * Send arbitrary mailable directly through EmailDispatchService (whitelabel & Resend aware).
     */
    public function sendDirectMailable($mailable, string $toEmail, string $recipientRole = 'agent', ?Organization $org = null, string $eventType = 'custom'): bool
    {
        $mailable = $this->setFromAddress($mailable, $org);
        return $this->sendAndLog($mailable, [
            'email' => $toEmail,
            'role' => $recipientRole,
            'name' => $mailable->recipientName ?? ($mailable->coAgent->first_name ?? 'Agent')
        ], $org, $eventType);
    }

    /**
     * Send email and write audit log.
     */
    protected function sendAndLog($mailable, array $recipient, ?Organization $org, string $eventType): bool
    {
        $toEmail = $recipient['email'];
        $fromEmail = $mailable->from[0]['address'] ?? config('services.resend.from_address', 'noreply@tojuco.com');
        $fromName = $mailable->from[0]['name'] ?? config('services.resend.from_name', 'Tojuco Solutions');
        $subject = $mailable->envelope()->subject ?? 'Notification';

        $log = null;
        try {
            // Bypass global scopes so EmailLog can be created from any context (CLI, queued jobs, etc.)
            $log = EmailLog::withoutGlobalScopes()->create([
                'organization_id' => $org ? $org->id : null,
                'event_type' => $eventType,
                'recipient_role' => $recipient['role'],
                'to_email' => $toEmail,
                'from_email' => "{$fromName} <{$fromEmail}>",
                'subject' => $subject,
                'status' => 'queued',
            ]);

            $resendApiKey = config('services.resend.key') ?: env('RESEND_API_KEY');
            $mailer = config('mail.default');
            $resendId = null;

            if ($mailer === 'resend' || (!empty($resendApiKey) && $mailer !== 'smtp' && $mailer !== 'log')) {
                // Direct Resend REST API dispatch — render Blade HTML directly without invoking MailManager
                $html = '';
                if (method_exists($mailable, 'content')) {
                    $content = $mailable->content();
                    if ($content && !empty($content->view)) {
                        $viewData = array_merge(get_object_vars($mailable), (array) ($content->with ?? []));
                        $html = view($content->view, $viewData)->render();
                    }
                }
                if (empty($html)) {
                    $html = method_exists($mailable, 'render') ? $mailable->render() : '';
                }

                // Sanitize and minify HTML to prevent email clipping in Gmail/Outlook
                $html = app(\App\Services\EmailTemplateSanitizerService::class)->sanitize($html);

                // Resolve attachments from mailable (if any)
                $resendAttachments = [];
                if (method_exists($mailable, 'attachments')) {
                    try {
                        $mailAttachments = $mailable->attachments();
                        if (is_array($mailAttachments)) {
                            foreach ($mailAttachments as $att) {
                                if ($att instanceof \Illuminate\Mail\Attachment) {
                                    $filename = $att->as ?? 'attachment.pdf';
                                    $contentBase64 = null;
                                    $att->attachWith(
                                        function ($path, $attachment) use (&$contentBase64, &$filename) {
                                            if (file_exists($path)) {
                                                $contentBase64 = base64_encode(file_get_contents($path));
                                                $filename = $attachment->as ?: basename($path);
                                            }
                                        },
                                        function ($data, $attachment) use (&$contentBase64, &$filename) {
                                            $raw = is_callable($data) ? $data() : $data;
                                            if ($raw) {
                                                $contentBase64 = base64_encode($raw);
                                            }
                                        }
                                    );
                                    if ($contentBase64 && $filename) {
                                        $resendAttachments[] = [
                                            'filename' => $filename,
                                            'content'  => $contentBase64,
                                        ];
                                    }
                                } elseif (is_array($att) && isset($att['content'], $att['filename'])) {
                                    $resendAttachments[] = [
                                        'filename' => $att['filename'],
                                        'content'  => base64_encode($att['content']),
                                    ];
                                }
                            }
                        }
                    } catch (\Throwable $attErr) {
                        Log::warning("EmailDispatchService: Failed resolving attachments for Resend: " . $attErr->getMessage());
                    }
                }

                if (!empty($mailable->rawAttachments) && is_array($mailable->rawAttachments)) {
                    foreach ($mailable->rawAttachments as $rawAtt) {
                        if (!empty($rawAtt['data']) && !empty($rawAtt['name'])) {
                            $resendAttachments[] = [
                                'filename' => $rawAtt['name'],
                                'content'  => base64_encode(is_callable($rawAtt['data']) ? $rawAtt['data']() : $rawAtt['data']),
                            ];
                        }
                    }
                }

                $payload = [
                    'from' => "{$fromName} <{$fromEmail}>",
                    'to' => [$toEmail],
                    'subject' => $subject,
                    'html' => $html,
                ];

                if (!empty($resendAttachments)) {
                    $payload['attachments'] = $resendAttachments;
                }

                $response = \Illuminate\Support\Facades\Http::withToken($resendApiKey)
                    ->timeout(25)
                    ->post('https://api.resend.com/emails', $payload);

                if (!$response->successful()) {
                    throw new \Exception("Resend API error (" . $response->status() . "): " . $response->body());
                }

                $resendData = $response->json();
                $resendId = $resendData['id'] ?? null;
            } else {
                $sentMail = Mail::to($toEmail)->send($mailable);

                try {
                    if ($sentMail && method_exists($sentMail, 'getSymfonySentMessage')) {
                        $symfonyMessage = $sentMail->getSymfonySentMessage();
                        if ($symfonyMessage && method_exists($symfonyMessage, 'getHeaders')) {
                            $headers = $symfonyMessage->getHeaders();
                            if ($headers && $headers->has('X-Resend-Message-ID')) {
                                $header = $headers->get('X-Resend-Message-ID');
                                if ($header) {
                                    if (method_exists($header, 'getBodyAsString')) {
                                        $resendId = $header->getBodyAsString();
                                    } elseif (method_exists($header, 'getValue')) {
                                        $resendId = $header->getValue();
                                    } elseif (method_exists($header, 'getFieldBody')) {
                                        $resendId = $header->getFieldBody();
                                    } else {
                                        $resendId = (string) $header;
                                        if (str_contains($resendId, ':')) {
                                            $parts = explode(':', $resendId, 2);
                                            $resendId = trim($parts[1]);
                                        }
                                    }
                                }
                            }
                        }
                    }
                } catch (\Throwable $headerException) {
                    Log::warning("EmailDispatchService: Failed to parse Resend Message ID header: " . $headerException->getMessage());
                }
            }

            $log->update([
                'status' => 'sent',
                'resend_email_id' => $resendId,
            ]);

            Log::info("EmailDispatchService: Email successfully sent and logged", [
                'event' => $eventType,
                'to' => $toEmail,
                'log_id' => $log->id,
            ]);
            return true;
        } catch (\Throwable $e) {
            Log::error("EmailDispatchService: Failed sending email", [
                'event' => $eventType,
                'to' => $toEmail,
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString()
            ]);

            if ($log) {
                $log->update([
                    'status' => 'failed',
                    'error_message' => $e->getMessage(),
                ]);
            }
            return false;
        }
    }

    /**
     * Resolve the portal base URL based on recipient role and whitelabel context.
     *
     * @param string $role 'agent', 'admin', 'vendor', etc.
     * @param Organization|null $org
     * @param string|null $originHost
     * @return string Normalized base URL without trailing slash
     */
    public function resolvePortalBaseUrl(string $role, ?Organization $org, ?string $originHost = null): string
    {
        $baseUrl = null;

        // 1. Whitelabel Organization: match portal_type to recipient role from organization data
        if ($org && !empty($org->is_whitelabel)) {
            try {
                $portalType = match ($role) {
                    'admin', 'user' => 'admin',
                    'vendor' => 'vendor',
                    default => 'agent',
                };

                $domainRecord = $org->relationLoaded('domains')
                    ? $org->domains->firstWhere('portal_type', $portalType)
                    : $org->domains()->where('portal_type', $portalType)->first();

                if ($domainRecord && !empty($domainRecord->domain)) {
                    $baseUrl = $domainRecord->domain;
                } elseif (!empty($org->domain)) {
                    $baseUrl = $org->domain;
                }
            } catch (\Throwable $e) {
                if (!empty($org->domain)) {
                    $baseUrl = $org->domain;
                }
            }
        }

        // 2. Non-Whitelabel: environment-driven domain resolution from .env
        if (!$baseUrl) {
            $isDevEnv = (
                str_contains($originHost ?? '', 'dev.tojuco.com') ||
                in_array(config('app.env'), ['develop', 'dev', 'development', 'staging', 'local']) ||
                str_contains(config('app.admin_app', ''), 'dev.tojuco.com')
            );

            $configuredDomain = match ($role) {
                'agent' => config('app.agent_url')
                    ?: env('DEFAULT_AGENT_DOMAIN', env('AGENT_APP_URL', env('AGENT_URL', env('NEXT_PUBLIC_DEFAULT_AGENT_DOMAIN')))),
                'vendor' => config('app.vendor_url')
                    ?: env('DEFAULT_VENDOR_DOMAIN', env('VENDOR_APP_URL', env('VENDOR_URL', env('NEXT_PUBLIC_DEFAULT_VENDOR_DOMAIN')))),
                default => config('app.admin_app')
                    ?: (config('app.frontend_url') ?: env('ADMIN_APP', env('DEFAULT_ADMIN_DOMAIN', env('FRONTEND_URL')))),
            };

            if (!empty($configuredDomain)) {
                $baseUrl = $configuredDomain;
            } elseif ($isDevEnv) {
                $baseUrl = match ($role) {
                    'agent' => config('app.dev_agent_domain') ?: env('DEFAULT_AGENT_DOMAIN', 'my.dev.tojuco.com'),
                    'vendor' => config('app.dev_vendor_domain') ?: env('DEFAULT_VENDOR_DOMAIN', 'team.dev.tojuco.com'),
                    default => config('app.dev_admin_domain') ?: env('DEFAULT_ADMIN_DOMAIN', 'admin.dev.tojuco.com'),
                };
            } else {
                $baseUrl = match ($role) {
                    'agent' => config('app.prod_agent_domain') ?: env('DEFAULT_AGENT_DOMAIN', env('DEFAULT_BOOKINGS_DOMAIN', 'my.tojuco.com')),
                    'vendor' => config('app.prod_vendor_domain') ?: env('DEFAULT_VENDOR_DOMAIN', env('DEFAULT_VENDORS_DOMAIN', 'vendors.tojuco.com')),
                    default => config('app.prod_admin_domain') ?: env('DEFAULT_TEAMS_DOMAIN', 'teams.tojuco.com'),
                };
            }
        }

        if (!empty($baseUrl)) {
            if (!str_starts_with($baseUrl, 'http://') && !str_starts_with($baseUrl, 'https://')) {
                $isLocal = str_contains($baseUrl, 'localhost') || str_contains($baseUrl, '127.0.0.1');
                $baseUrl = ($isLocal ? 'http://' : 'https://') . $baseUrl;
            }
            $baseUrl = rtrim($baseUrl, '/');
        }

        return $baseUrl ?: '';
    }

    /**
     * Re-enforce role-based privacy rules so sensitive pricing/payment data
     * never leaks to vendors (even when passed via pre-seeded dispatch options).
     */
    protected function applyRolePrivacyFilters(string $role, array $data): array
    {
        if ($role !== 'vendor') {
            return $data;
        }

        $data['amount'] = null;
        $data['payment_status'] = null;
        $data['cancellation_fee'] = null;
        $data['price_change'] = null;
        $data['invoice_id'] = null;
        $data['invoice_number'] = null;
        $data['invoice_total'] = null;
        $data['invoice_paid_amount'] = null;
        $data['invoice_remaining_balance'] = null;
        $data['billing_url'] = null;
        $data['invoice_totals'] = null;

        if (!empty($data['changes_sections']) && is_array($data['changes_sections'])) {
            $filteredSections = [];
            foreach ($data['changes_sections'] as $section) {
                $key = $section['key'] ?? '';
                if ($key === 'pricing' || $key === 'fees') {
                    continue;
                }
                if ($key === 'services' && !empty($section['items']) && is_array($section['items'])) {
                    $section['items'] = array_map(function ($item) {
                        $label = $item['label'] ?? 'Service';
                        $badge = $item['badge'] ?? 'Updated';
                        $rawText = (string) ($item['text'] ?? '');
                        $cleanText = preg_replace('/\s+from\s+\$[0-9,.]+\s+to\s+\$[0-9,.]+(?:\s+after\s+discount)?/i', '', $rawText);
                        $cleanText = preg_replace('/\s*\(\$[0-9,.]+(?:\s*(?:→|to)\s*\$[0-9,.]+)?(?:\s+after\s+discount)?\)/i', '', (string) $cleanText);
                        $cleanText = trim((string) $cleanText);
                        return [
                            'badge' => $badge,
                            'label' => $label,
                            'text' => $cleanText !== '' ? $cleanText : "{$badge}: {$label}",
                        ];
                    }, $section['items']);
                }
                $filteredSections[] = $section;
            }
            $data['changes_sections'] = $filteredSections;
        }

        if (!empty($data['email_changes']) && is_array($data['email_changes'])) {
            $data['email_changes']['price_changed'] = false;
            $data['email_changes']['old_amount'] = null;
            $data['email_changes']['new_amount'] = null;
            $data['email_changes']['old_subtotal'] = null;
            $data['email_changes']['new_subtotal'] = null;
            $data['email_changes']['old_tax_amount'] = null;
            $data['email_changes']['new_tax_amount'] = null;
            if (!empty($data['email_changes']['services_modified']) && is_array($data['email_changes']['services_modified'])) {
                $data['email_changes']['services_modified'] = array_map(
                    fn ($s) => trim(preg_replace('/\s*\([^)]*\$[^)]*\)/', '', (string) $s)),
                    $data['email_changes']['services_modified']
                );
            }
        }

        if (!empty($data['changes_summary'])) {
            if (is_array($data['changes_summary'])) {
                $filtered = array_values(array_map(
                    fn ($item) => trim(preg_replace('/\s*\(\$[0-9,.]+(?:\s*→\s*\$[0-9,.]+)?\)/', '', (string) $item)),
                    array_filter(
                        $data['changes_summary'],
                        fn ($item) => !$this->isPriceChangeLine((string) $item)
                    )
                ));
                $data['changes_summary'] = $filtered;
            } elseif (is_string($data['changes_summary'])) {
                $parts = array_map('trim', explode(',', $data['changes_summary']));
                $filtered = array_values(array_filter(
                    $parts,
                    fn ($item) => $item !== '' && !$this->isPriceChangeLine($item)
                ));
                $data['changes_summary'] = implode(', ', $filtered);
            }
        }

        return $data;
    }

    /**
     * Filter order_updated change sections so a vendor only sees updates relevant to them
     * (their own assigned services/slots, order notes, or package changes).
     * Excludes admin-only services (like Tabloid Sheet / Print) and other vendors' services/slots.
     */
    protected function filterChangesSectionsForVendor(array $sections, $order, $vendor): array
    {
        if (!$vendor || !($vendor instanceof \App\Models\Vendor)) {
            return $sections;
        }

        $vendorId = (string) $vendor->id;
        $vendorUuid = (string) ($vendor->uuid ?? '');

        $vendorServiceIds = [];
        if ($order instanceof \App\Models\Order) {
            if ($order->relationLoaded('slots') || $order->slots) {
                foreach ($order->slots as $s) {
                    if ((string) $s->vendor_id === $vendorId && $s->service_id) {
                        $vendorServiceIds[(string) $s->service_id] = true;
                    }
                }
            }
            if ($order->relationLoaded('services') || $order->services) {
                foreach ($order->services as $os) {
                    $osVendor = (string) ($os->vendor_id ?? '');
                    if ($osVendor !== '' && ($osVendor === $vendorId || ($vendorUuid !== '' && $osVendor === $vendorUuid))) {
                        $vendorServiceIds[(string) $os->service_id] = true;
                    }
                }
            }
        }

        $result = [];
        foreach ($sections as $section) {
            $key = $section['key'] ?? '';

            // Always keep notes and package changes for vendors assigned to the order
            if (in_array($key, ['notes', 'package'], true)) {
                $result[] = $section;
                continue;
            }

            // Pricing and fees are never shown to vendors
            if (in_array($key, ['pricing', 'fees'], true)) {
                continue;
            }

            // For services and schedule, keep only items tied to this vendor
            if (in_array($key, ['services', 'schedule'], true)) {
                $keptItems = [];
                foreach ($section['items'] ?? [] as $item) {
                    $itemVendorIds = array_map('strval', array_filter($item['vendor_ids'] ?? []));
                    $itemServiceId = isset($item['service_id']) ? (string) $item['service_id'] : '';

                    $matchesVendor = !empty($itemVendorIds) && (
                        in_array($vendorId, $itemVendorIds, true) ||
                        ($vendorUuid !== '' && in_array($vendorUuid, $itemVendorIds, true))
                    );

                    // If item explicitly has NO vendor assigned (e.g. admin-only Tabloid Sheet / Print service),
                    // only include it if this vendor is assigned to that same service_id on the order.
                    $matchesService = empty($itemVendorIds) && $itemServiceId !== '' && isset($vendorServiceIds[$itemServiceId]);

                    if ($matchesVendor || $matchesService) {
                        $keptItems[] = $item;
                    }
                }

                if (!empty($keptItems)) {
                    $section['items'] = $keptItems;
                    $result[] = $section;
                }
                continue;
            }

            $result[] = $section;
        }

        return $result;
    }

    /**
     * Detect price/payment summary lines that must not be shown to vendors.
     */
    protected function isPriceChangeLine(string $line): bool
    {
        return (bool) preg_match(
            '/\b(price changed|order total|total \(incl\. tax\)|total changed|total \$|subtotal|tax \(gst\/pst\)|late reschedule fee|late cancellation fee|payment status|amount changed|refund|invoice)\b/i',
            $line
        );
    }

    /**
     * Build standard placeholders map for template interpolation.
     */
    public function buildPlaceholders(string $eventType, ?Organization $org, array $recipient, array $data): array
    {
        $role = $recipient['role'] ?? 'agent';
        $isVendor = ($role === 'vendor');
        $order = $data['order'] ?? null;

        $data = $this->applyRolePrivacyFilters($role, $data);

        $changesSummary = '';
        if (!empty($data['changes_sections']) && is_array($data['changes_sections'])) {
            $sectionBlocks = [];
            foreach ($data['changes_sections'] as $sectionIndex => $section) {
                $title = htmlspecialchars((string) ($section['title'] ?? ''), ENT_QUOTES, 'UTF-8');
                $items = array_filter($section['items'] ?? [], fn ($i) => !empty($i['text']));
                if (empty($items)) {
                    continue;
                }
                $topMargin = $sectionIndex === 0 ? '0' : '10px';
                $block = '<div style="margin-top: ' . $topMargin . ';">';
                if ($title !== '') {
                    $block .= '<div style="font-size: 12px; font-weight: bold; text-transform: uppercase; letter-spacing: 0.04em; color: #92400E; margin-bottom: 4px;">' . $title . '</div>';
                }
                $block .= '<ul style="margin: 0; padding-left: 18px; color: #78350F; line-height: 1.55;">';
                foreach ($items as $item) {
                    $text = htmlspecialchars((string) ($item['text'] ?? ''), ENT_QUOTES, 'UTF-8');
                    $taxNote = !empty($item['tax_note']) && !$isVendor
                        ? ' <span style="font-size: 12px; color: #92400E;">(' . htmlspecialchars((string) $item['tax_note'], ENT_QUOTES, 'UTF-8') . ')</span>'
                        : '';
                    $block .= '<li style="margin-bottom: 4px;">' . $text . $taxNote . '</li>';
                }
                $block .= '</ul></div>';
                $sectionBlocks[] = $block;
            }
            $changesSummary = implode('', $sectionBlocks);
        } elseif (!empty($data['changes_summary'])) {
            if (is_array($data['changes_summary'])) {
                $lis = array_map(
                    fn ($v) => '<li style="margin-bottom: 4px;">' . htmlspecialchars((string) $v, ENT_QUOTES, 'UTF-8') . '</li>',
                    array_values($data['changes_summary'])
                );
                $changesSummary = '<ul style="margin: 0; padding-left: 18px; color: #78350F; line-height: 1.55;">' . implode('', $lis) . '</ul>';
            } else {
                $changesSummary = (string) $data['changes_summary'];
            }
        }

        // Structured order update fields (if provided)
        $emailChanges = is_array($data['email_changes'] ?? null) ? $data['email_changes'] : [];
        $servicesAdded = !empty($emailChanges['services_added']) ? implode(', ', (array) $emailChanges['services_added']) : ($data['services_added'] ?? '');
        $servicesRemoved = !empty($emailChanges['services_removed']) ? implode(', ', (array) $emailChanges['services_removed']) : ($data['services_removed'] ?? '');
        $servicesModified = !empty($emailChanges['services_modified']) ? implode(', ', (array) $emailChanges['services_modified']) : ($data['services_modified'] ?? '');
        $slotsAdded = !empty($emailChanges['slots_added']) ? implode(', ', (array) $emailChanges['slots_added']) : ($data['slots_added'] ?? '');
        $slotsModified = !empty($emailChanges['slots_modified']) ? implode(', ', (array) $emailChanges['slots_modified']) : ($data['slots_modified'] ?? '');
        $slotsRemoved = !empty($emailChanges['slots_removed']) ? implode(', ', (array) $emailChanges['slots_removed']) : ($data['slots_removed'] ?? '');
        $packageChange = !empty($emailChanges['package_change']) ? (string) $emailChanges['package_change'] : ($data['package_change'] ?? '');
        $notesUpdated = !empty($emailChanges['notes_updated']) ? (string) $emailChanges['notes_updated'] : ($data['notes_updated'] ?? '');
        $priceChange = '';
        if (!$isVendor) {
            if (!empty($emailChanges['price_changed'])) {
                $label = !empty($emailChanges['uses_invoice_totals']) ? 'Order total (incl. tax)' : 'Price';
                $priceChange = $label . ' changed from $'
                    . number_format((float) ($emailChanges['old_amount'] ?? 0), 2)
                    . ' to $'
                    . number_format((float) ($emailChanges['new_amount'] ?? 0), 2);
            } elseif (!empty($data['price_change'])) {
                $priceChange = (string) $data['price_change'];
            }
        }

        $companyName = $org?->name ?: config('app.name', 'Tojuco Solutions');
        $companyEmail = $org?->contact_email ?: config('services.resend.from_address', 'support@tojuco.com');
        $companyPhone = $org?->contact_phone ?: '604-788-7783';

        $portalBaseUrl = $this->resolvePortalBaseUrl($role, $org);
        $actionUrl = $data['service_url']
            ?? ($isVendor ? ($portalBaseUrl ? "{$portalBaseUrl}/dashboard/calendar" : '') : ($portalBaseUrl ? "{$portalBaseUrl}/dashboard" : ''));
        $billingUrl = (!$isVendor && $portalBaseUrl) ? "{$portalBaseUrl}/dashboard/billing" : '';

        $orderSummary = $data['order_summary'] ?? '';
        if ($orderSummary === '' && $order) {
            $summaryParts = [];
            if (!empty($order->id)) {
                $summaryParts[] = "Order #{$order->id}";
            }
            if (!empty($order->property_address)) {
                $summaryParts[] = $order->property_address;
            }
            if (!empty($order->order_status)) {
                $summaryParts[] = "Status: {$order->order_status}";
            }
            if (!$isVendor && isset($order->amount)) {
                $summaryParts[] = 'Total: $' . number_format((float) $order->amount, 2);
            }
            $orderSummary = implode(' | ', $summaryParts);
        }

        $paymentScope = $data['payment_scope_description'] ?? ($data['payment_for'] ?? ($data['payment_scope'] ?? 'Full Order Invoice'));
        $paymentDate = !empty($data['payment']?->paid_at) 
            ? \Carbon\Carbon::parse($data['payment']->paid_at)->format('F j, Y g:i A') 
            : ($data['payment_date'] ?? date('F j, Y g:i A'));

        return [
            // Order & Property details
            'order_id'          => $data['order_id'] ?? '',
            'order_status'      => $data['order_status'] ?? ($order?->order_status ?? ''),
            'payment_status'    => $isVendor ? '' : ($data['payment_status'] ?? ($order?->payment_status ?? '')),
            'order_summary'     => $orderSummary,
            'property_address'  => $data['property_address'] ?? $data['propertyAddress'] ?? '',
            'listing_address'   => $data['property_address'] ?? $data['propertyAddress'] ?? '',
            'property_location' => $data['property_location'] ?? $data['propertyLocation'] ?? '',
            'listing_location'  => $data['property_location'] ?? $data['propertyLocation'] ?? '',
            'agent_name'        => $data['agent_name'] ?? $data['agentName'] ?? '',
            'agent_email'       => $data['agent_email'] ?? '',
            'agent_phone'       => $data['agent_phone'] ?? '',
            'amount'            => $isVendor ? '' : (
                !empty($data['invoice_totals']['has_invoices'])
                    ? '$' . number_format((float) $data['invoice_totals']['total'], 2)
                    : ($data['amount'] ?? '')
            ),
            'service_name'      => $data['service_name'] ?? '',
            'service_url'       => $data['service_url'] ?? '',
            'action_url'        => $actionUrl,
            'portal_url'        => $portalBaseUrl,
            'billing_url'       => $billingUrl,
            'custom_message'    => $data['custom_message'] ?? '',
            'changes_summary'   => $changesSummary,
            'services_added'    => $servicesAdded,
            'services_removed'  => $servicesRemoved,
            'services_modified' => $servicesModified,
            'slots_added'       => $slotsAdded,
            'slots_modified'    => $slotsModified,
            'slots_removed'     => $slotsRemoved,
            'package_change'    => $packageChange,
            'notes_updated'     => $notesUpdated,
            'price_change'      => $priceChange,
            // Password reset
            'name'              => $data['recipient_name'] ?? '',
            'reset_link'        => $data['reset_link'] ?? $data['url'] ?? '',
            'url'               => $data['url'] ?? $data['reset_link'] ?? '',
            'organization_name' => $data['organization_name'] ?? ($org?->name ?? ''),
            'email'             => $recipient['email'] ?? '',

            // Dates & times
            'date'              => $data['date'] ?? '',
            'schedule_date'     => $data['date'] ?? '',
            'appointment_date'  => $data['date'] ?? '',
            'new_date'          => $data['new_date'] ?? ($data['date'] ?? ''),
            'start_time'        => $data['start_time'] ?? '',
            'schedule_time'     => $data['start_time'] ?? '',
            'appointment_time'  => $data['start_time'] ?? '',
            'new_time'          => $data['new_time'] ?? ($data['start_time'] ?? ''),
            'end_time'          => $data['end_time'] ?? '',
            'old_date'          => $data['old_date'] ?? '',
            'old_time'          => $data['old_time'] ?? '',

            // Recipient & Vendor & Company
            'recipient_name'    => $data['recipient_name'] ?? $data['recipientName'] ?? '',
            'user_name'         => $data['recipient_name'] ?? $data['recipientName'] ?? '',
            'vendor_name'       => $data['vendor_name'] ?? '',
            'vendor_number'     => $data['vendor_phone'] ?? $data['vendor_number'] ?? '',
            'vendor_phone'      => $data['vendor_phone'] ?? $data['vendor_number'] ?? '',
            'vendor_email'      => $data['vendor_email'] ?? '',
            'company_name'      => $companyName,
            'company_email'     => $companyEmail,
            'company_phone'     => $companyPhone,

            // Invoices & Payments
            'payment_for'       => $paymentScope,
            'payment_scope'     => $paymentScope,
            'payment_date'      => $paymentDate,
            'invoice_number'    => $data['invoice_number'] ?? '',
            'invoice_id'        => $data['invoice_id'] ?? '',
            'receipt_url'       => $data['receipt_url'] ?? '',
            'payment_method'    => $data['payment_method'] ?? 'Credit Card',
            'payment_id'        => $data['payment_id'] ?? ($data['payment']?->id ?? ''),
            'transfer_id'       => $data['transfer_id'] ?? ($data['vendor_payment']?->transfer_id ?? ''),
            'payer_name'        => $data['payer_name'] ?? '',

            // Cancellation
            'cancellation_reason' => $data['cancellation_reason'] ?? '',
            'cancellation_fee'    => $data['cancellation_fee'] ?? '',

            // Matterport / 3D Tours
            'expiry_date'       => $data['expiry_date'] ?? $data['expiryDate'] ?? '',
            'days_remaining'    => (string) ($data['days_remaining'] ?? $data['daysRemaining'] ?? ''),
            'renewal_url'       => $data['renewal_url'] ?? $data['renewalUrl'] ?? '',
            'new_expiry_date'   => $data['new_expiry_date'] ?? $data['newExpiryDate'] ?? '',
            'duration_months'   => (string) ($data['duration_months'] ?? $data['durationMonths'] ?? ''),

            // Completion & Uploads
            'completed_by'      => $data['completed_by'] ?? ($data['vendor_name'] ?? ''),
            'media_count'       => (string) ($data['media_count'] ?? ''),
            'uploaded_by'       => $data['uploaded_by'] ?? 'Team',

            // Floor Plan Areas & Scheduled Appointments
            'floorplan_areas'        => $data['floorplan_areas'] ?? '',
            'floorplan_notes'        => $data['floorplan_notes'] ?? '',
            'floorplan_section'      => $data['floorplan_section'] ?? '',
            'scheduled_appointments' => $data['scheduled_appointments'] ?? '',
        ];
    }

    /**
     * Resolve dynamic invoice attachment for DynamicMailable.
     */
    protected function resolveDynamicAttachments(string $eventType, array $data): array
    {
        $dynAttachments = [];
        if ($eventType === 'agent_payment_received' || !empty($data['invoice']) || !empty($data['invoice_id']) || !empty($data['invoice_uuid'])) {
            try {
                $invoice = null;
                if (!empty($data['invoice']) && $data['invoice'] instanceof \App\Models\Invoice) {
                    $invoice = $data['invoice'];
                } elseif (!empty($data['invoice_id'])) {
                    $invoice = \App\Models\Invoice::find($data['invoice_id']);
                } elseif (!empty($data['invoice_uuid'])) {
                    $invoice = \App\Models\Invoice::where('uuid', $data['invoice_uuid'])->first();
                } elseif (!empty($data['payment']) && $data['payment'] instanceof \App\Models\AgentPayment) {
                    $invoice = $data['payment']->invoice ?: ($data['payment']->invoice_id ? \App\Models\Invoice::find($data['payment']->invoice_id) : null);
                }
                if (!$invoice && !empty($data['order']) && $data['order'] instanceof \App\Models\Order) {
                    $invoice = $data['order']->invoices()->latest('id')->first();
                }

                if ($invoice) {
                    /** @var \App\Services\InvoicePdfService $pdfService */
                    $pdfService = app(\App\Services\InvoicePdfService::class);
                    $pdfBytes = $pdfService->getPdfBytes($invoice);
                    $fileName = $pdfService->getFileName($invoice);

                    $dynAttachments[] = \Illuminate\Mail\Mailables\Attachment::fromData(fn () => $pdfBytes, $fileName)
                        ->withMime('application/pdf');
                }
            } catch (\Throwable $e) {
                \Illuminate\Support\Facades\Log::warning("Failed attaching invoice PDF to DynamicMailable: " . $e->getMessage());
            }
        }
        return $dynAttachments;
    }
}
