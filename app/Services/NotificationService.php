<?php

namespace App\Services;

use App\Models\Notification;
use App\Models\Vendor;
use App\Models\Agent;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Illuminate\Support\Facades\Log;

class NotificationService
{
    /**
     * Main entry point for model change notifications
     */
    public static function notifyModelChange($model, string $action, array $diff = [])
    {
        Log::info("=== NOTIFICATION SERVICE TRIGGERED ===", [
            'model' => class_basename($model),
            'action' => $action,
            'model_id' => $model->id ?? null,
            'model_uuid' => $model->uuid ?? null,
            'has_diff' => !empty($diff),
            'diff_keys' => array_keys($diff),
        ]);

        // For updates, skip if no changes
        if ($action === 'update' && empty($diff)) {
            Log::info("No changes detected for update, skipping notifications");
            return;
        }

        // Route to appropriate handler
        switch ($action) {
            case 'create':
                if ($model instanceof \App\Models\Order) {
                    self::handleOrderCreation($model);
                }
                break;
                
            case 'update':
                self::handleOrderUpdate($model, $diff);
                break;
                
            case 'delete':
                self::handleOrderDeletion($model);
                break;
                
            default:
                Log::warning("Unknown action type: {$action}");
        }
    }

    /**
     * Handle order creation notifications
     */
    protected static function handleOrderCreation($model)
    {
        Log::info("Handling ORDER CREATION", ['order_id' => $model->id]);

        $notifications = [];

        // Notify agent
        $model->loadMissing(['services.service', 'services.option', 'slots.vendor', 'slots.service']);
        $servicesSnapshot = self::buildServicesSnapshot($model);
        $orderSummary = self::buildOrderCreationSummary($model, $servicesSnapshot);

        $propertyId = $model->property_id ?? null;
        $propertyUuid = $model->property?->uuid ?? null;
        $propertyAddress = $model->property_address ?? null;
        $propertyLocation = $model->property_location ?? null;
        $agentUuid = $model->agent?->uuid ?? null;
        $agentName = $model->agent ? trim("{$model->agent->first_name} {$model->agent->last_name}") : null;
        $agentEmail = $model->agent?->email ?? null;
        $agentPhone = $model->agent?->primary_phone ?? $model->agent?->secondary_phone ?? null;
        $agentCompany = $model->agent?->company_name ?? null;

        if ($model->agent) {
            $notifications[] = [
                'uuid' => Str::uuid(),
                'source' => class_basename($model),
                'source_id' => $model->uuid,
                'type' => 'order_created',
                'description' => "Order #{$model->id} created — {$orderSummary}",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $model->id,
                    'order_uuid' => $model->uuid,
                    'amount' => $model->amount,
                    'summary' => $orderSummary,
                    'services_snapshot' => $servicesSnapshot,
                    'property_id' => $propertyId,
                    'property_uuid' => $propertyUuid,
                    'property_address' => $propertyAddress,
                    'property_location' => $propertyLocation,
                ],
                'agent_uuid' => $model->agent->uuid,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => self::getCreatorName(),
            ];
        }

        // Notify admins
        $notifications[] = [
            'uuid' => Str::uuid(),
            'source' => class_basename($model),
            'source_id' => $model->uuid,
            'type' => 'admin_order_created',
            'description' => "Order #{$model->id} created by " . self::getCreatorName() . " — {$orderSummary}",
            'diff_data' => [],
            'meta_data' => [
                'order_id' => $model->id,
                'order_uuid' => $model->uuid,
                'amount' => $model->amount,
                'summary' => $orderSummary,
                'services_snapshot' => $servicesSnapshot,
                'property_id' => $propertyId,
                'property_uuid' => $propertyUuid,
                'property_address' => $propertyAddress,
                'property_location' => $propertyLocation,
                'agent_uuid' => $agentUuid,
                'agent_name' => $agentName,
                'agent_email' => $agentEmail,
                'agent_phone' => $agentPhone,
                'agent_company' => $agentCompany,
                'created_by' => self::getCreatorEmail(),
            ],
            'agent_uuid' => $agentUuid,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => self::getCreatorName(),
        ];

        // Notify vendors specifically for assigned service slots
        if ($model->slots && $model->slots->count() > 0) {
            $model->slots->loadMissing(['vendor', 'service']);
            foreach ($model->slots as $slot) {
                $vendorUuid = $slot->vendor->uuid ?? null;
                if (!$vendorUuid && !empty($slot->vendor_id)) {
                    $vendorUuid = \App\Models\Vendor::where('id', $slot->vendor_id)->value('uuid')
                        ?: (is_string($slot->vendor_id) ? $slot->vendor_id : null);
                }

                if ($vendorUuid) {
                    $serviceName = $slot->service->name ?? 'Service';
                    $dateStr = $slot->date ? $slot->date : '';
                    $timeStr = $slot->start_time ? " at {$slot->start_time}" : '';
                    $description = "Appointment scheduled for {$serviceName}";
                    if ($dateStr) {
                        $description .= " on {$dateStr}{$timeStr}";
                    }

                    $notifications[] = [
                        'uuid' => (string) Str::uuid(),
                        'source' => 'OrderSlot',
                        'source_id' => $slot->uuid ?? $model->uuid,
                        'type' => 'slot_booked',
                        'description' => $description,
                        'diff_data' => [],
                        'meta_data' => [
                            'order_id' => $model->id,
                            'order_uuid' => $model->uuid,
                            'slot_uuid' => $slot->uuid ?? null,
                            'service_name' => $serviceName,
                            'date' => $slot->date ?? null,
                            'start_time' => $slot->start_time ?? null,
                            'end_time' => $slot->end_time ?? null,
                            'property_id' => $propertyId,
                            'property_uuid' => $propertyUuid,
                            'property_address' => $propertyAddress,
                            'property_location' => $propertyLocation,
                            'agent_uuid' => $agentUuid,
                            'agent_name' => $agentName,
                            'agent_email' => $agentEmail,
                            'agent_phone' => $agentPhone,
                            'agent_company' => $agentCompany,
                            'amount' => $model->amount ?? null,
                        ],
                        'agent_uuid' => $agentUuid,
                        'vendor_uuids' => [$vendorUuid],
                        'user_uuid' => null,
                        'role' => 'vendor',
                        'created_by_name' => self::getCreatorName(),
                    ];
                }
            }
        } elseif ($model->services && $model->services->count() > 0) {
            // Fallback for services assigned to vendors if slots are not populated separately
            $model->services->loadMissing(['vendor', 'service']);
            foreach ($model->services as $service) {
                $vendorUuid = $service->vendor->uuid ?? null;
                if (!$vendorUuid && !empty($service->vendor_id)) {
                    $vendorUuid = is_string($service->vendor_id)
                        ? $service->vendor_id
                        : \App\Models\Vendor::where('id', $service->vendor_id)->value('uuid');
                }

                if ($vendorUuid) {
                    $serviceName = $service->service->name ?? 'Service';
                    $notifications[] = [
                        'uuid' => (string) Str::uuid(),
                        'source' => 'OrderService',
                        'source_id' => $service->uuid ?? $model->uuid,
                        'type' => 'slot_booked',
                        'description' => "Appointment scheduled for {$serviceName}",
                        'diff_data' => [],
                        'meta_data' => [
                            'order_id' => $model->id,
                            'order_uuid' => $model->uuid,
                            'service_name' => $serviceName,
                            'property_id' => $propertyId,
                            'property_uuid' => $propertyUuid,
                            'property_address' => $propertyAddress,
                            'property_location' => $propertyLocation,
                            'agent_uuid' => $agentUuid,
                            'agent_name' => $agentName,
                            'agent_email' => $agentEmail,
                            'agent_phone' => $agentPhone,
                            'agent_company' => $agentCompany,
                            'amount' => $model->amount ?? null,
                        ],
                        'agent_uuid' => $agentUuid,
                        'vendor_uuids' => [$vendorUuid],
                        'user_uuid' => null,
                        'role' => 'vendor',
                        'created_by_name' => self::getCreatorName(),
                    ];
                }
            }
        }

        self::createNotifications($notifications);
    }

    /**
     * Handle order update notifications
     */
    protected static function handleOrderUpdate($model, array $diff)
    {
        Log::info("Handling ORDER UPDATE", [
            'order_id' => $model->id,
            'diff_keys' => array_keys($diff),
        ]);

        // Analyze changes
        $analysis = self::analyzeChanges($model, $diff);
        
        if (empty($analysis['changes_summary'])) {
            Log::info("No significant changes to notify about");
            return;
        }

        Log::info("Change analysis complete", [
            'changes_count' => count($analysis['changes_summary']),
            'services_added' => count($analysis['services']['added']),
            'services_removed' => count($analysis['services']['removed']),
            'slots_added' => count($analysis['slots']['added']),
            'affected_vendors' => array_keys($analysis['vendors']),
        ]);

        $notifications = [];

        // Agent notification
        if ($model->agent) {
            $notifications[] = self::buildAgentNotification($model, $analysis, $diff);
        }

        // Vendor notifications (one per vendor)
        $vendorNotifications = self::buildVendorNotifications($model, $analysis, $diff);
        $notifications = array_merge($notifications, $vendorNotifications);

        // Admin notification
        $notifications[] = self::buildAdminNotification($model, $analysis, $diff);

        self::createNotifications(array_filter($notifications));
    }

    /**
     * Handle order deletion notifications
     */
    protected static function handleOrderDeletion($model)
    {
        Log::info("Handling ORDER DELETION", ['order_id' => $model->id]);

        $notifications = [];

        // Notify agent
        if ($model->agent) {
            $notifications[] = [
                'uuid' => Str::uuid(),
                'source' => class_basename($model),
                'source_id' => $model->uuid,
                'type' => 'order_deleted',
                'description' => "Your order #{$model->id} has been deleted",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $model->id,
                    'order_uuid' => $model->uuid,
                ],
                'agent_uuid' => $model->agent->uuid,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => self::getCreatorName(),
            ];
        }

        // Notify admins
        $notifications[] = [
            'uuid' => Str::uuid(),
            'source' => class_basename($model),
            'source_id' => $model->uuid,
            'type' => 'admin_order_deleted',
            'description' => "Order #{$model->id} deleted by " . self::getCreatorName(),
            'diff_data' => [],
            'meta_data' => [
                'order_id' => $model->id,
                'order_uuid' => $model->uuid,
                'deleted_by' => self::getCreatorEmail(),
            ],
            'agent_uuid' => null,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => self::getCreatorName(),
        ];

        self::createNotifications($notifications);
    }

    /**
     * Analyze changes from diff and return structured summary
     */
    protected static function analyzeChanges($model, array $diff): array
    {
        $analysis = [
            'services' => [
                'added' => [],
                'removed' => [],
                'modified' => [],
            ],
            'slots' => [
                'added' => [],
                'removed' => [],
                'modified' => [],
            ],
            'vendors' => [], // Group changes by vendor
            'amount' => null,
            'status' => null,
            'payment_status' => null,
            'changes_summary' => [],
        ];

        // Analyze SERVICES
        if (isset($diff['services']) && is_array($diff['services'])) {
            foreach ($diff['services'] as $uuid => $change) {
                $before = $change['before'] ?? null;
                $after = $change['after'] ?? null;

                if ($before === null && $after !== null) {
                    // Service ADDED
                    $serviceName = self::getServiceName($after);
                    $vendorUuid = self::getVendorUuid($after);
                    
                    $analysis['services']['added'][] = [
                        'uuid' => $uuid,
                        'name' => $serviceName,
                        'amount' => $after['amount'] ?? 0,
                        'vendor_uuid' => $vendorUuid,
                        'data' => $after,
                    ];

                    if ($vendorUuid) {
                        $analysis['vendors'][$vendorUuid]['services_added'][] = $serviceName;
                    }
                    
                } elseif ($before !== null && $after === null) {
                    // Service REMOVED
                    $serviceName = self::getServiceName($before);
                    $vendorUuid = self::getVendorUuid($before);
                    
                    $analysis['services']['removed'][] = [
                        'uuid' => $uuid,
                        'name' => $serviceName,
                        'amount' => $before['amount'] ?? 0,
                        'vendor_uuid' => $vendorUuid,
                        'data' => $before,
                    ];

                    if ($vendorUuid) {
                        $analysis['vendors'][$vendorUuid]['services_removed'][] = $serviceName;
                    }
                    
                } elseif (isset($change['changed_fields'])) {
                    // Service MODIFIED
                    $serviceName = self::getServiceName($after);
                    $oldVendor = self::getVendorUuid($before);
                    $newVendor = self::getVendorUuid($after);
                    
                    $analysis['services']['modified'][] = [
                        'uuid' => $uuid,
                        'name' => $serviceName,
                        'changed_fields' => $change['changed_fields'],
                        'before' => $before,
                        'after' => $after,
                    ];

                    // Vendor reassignment
                    if ($oldVendor !== $newVendor) {
                        if ($oldVendor) {
                            $analysis['vendors'][$oldVendor]['services_removed'][] = $serviceName;
                        }
                        if ($newVendor) {
                            $analysis['vendors'][$newVendor]['services_added'][] = $serviceName;
                        }
                    }
                }
            }
        }

        // Analyze SLOTS
        if (isset($diff['slots']) && is_array($diff['slots'])) {
            foreach ($diff['slots'] as $uuid => $change) {
                $before = $change['before'] ?? null;
                $after = $change['after'] ?? null;

                if ($before === null && $after !== null) {
                    // Slot ADDED
                    $vendorId = $after['vendor_id'] ?? null;
                    $vendor = self::getVendorById($vendorId);
                    
                    $analysis['slots']['added'][] = $after;

                    if ($vendor) {
                        $analysis['vendors'][$vendor->uuid]['slots_added'][] = $after;
                    }
                    
                } elseif ($before !== null && $after === null) {
                    // Slot REMOVED
                    $vendorId = $before['vendor_id'] ?? null;
                    $vendor = self::getVendorById($vendorId);
                    
                    $analysis['slots']['removed'][] = $before;

                    if ($vendor) {
                        $analysis['vendors'][$vendor->uuid]['slots_removed'][] = $before;
                    }
                    
                } elseif (isset($change['changed_fields'])) {
                    // Slot MODIFIED
                    $analysis['slots']['modified'][] = [
                        'uuid' => $uuid,
                        'changed_fields' => $change['changed_fields'],
                        'before' => $before,
                        'after' => $after,
                    ];
                }
            }
        }

        // Analyze AMOUNT
        if (isset($diff['amount'])) {
            $oldAmount = floatval($diff['amount']['before'] ?? 0);
            $newAmount = floatval($diff['amount']['after'] ?? 0);
            $difference = $newAmount - $oldAmount;
            
            if (abs($difference) >= 0.01) {
                $analysis['amount'] = [
                    'old' => $oldAmount,
                    'new' => $newAmount,
                    'difference' => $difference,
                    'type' => $difference > 0 ? 'increased' : 'decreased',
                ];
            }
        }

        // Analyze STATUS
        if (isset($diff['order_status'])) {
            $analysis['status'] = [
                'old' => $diff['order_status']['before'] ?? null,
                'new' => $diff['order_status']['after'] ?? null,
            ];
        }

        // Analyze PAYMENT STATUS
        if (isset($diff['payment_status'])) {
            $analysis['payment_status'] = [
                'old' => $diff['payment_status']['before'] ?? null,
                'new' => $diff['payment_status']['after'] ?? null,
            ];
        }

        // Build human-readable changes summary & structured change_items
        $summary = [];
        $changeItems = [];

        foreach ($analysis['services']['added'] as $svc) {
            $opt = $svc['data']['option']['title'] ?? null;
            $label = $svc['name'] . ($opt ? " ({$opt})" : '');
            $amt = isset($svc['amount']) ? '$' . number_format((float) $svc['amount'], 2) : null;
            $summary[] = "Added {$label}";
            $changeItems[] = [
                'action' => 'added',
                'category' => 'service',
                'label' => $label,
                'detail' => $amt,
                'vendor_uuid' => $svc['vendor_uuid'] ?? null,
            ];
        }
        foreach ($analysis['services']['removed'] as $svc) {
            $opt = $svc['data']['option']['title'] ?? null;
            $label = $svc['name'] . ($opt ? " ({$opt})" : '');
            $amt = isset($svc['amount']) ? '$' . number_format((float) $svc['amount'], 2) : null;
            $summary[] = "Removed {$label}";
            $changeItems[] = [
                'action' => 'removed',
                'category' => 'service',
                'label' => $label,
                'detail' => $amt,
                'vendor_uuid' => $svc['vendor_uuid'] ?? null,
            ];
        }
        foreach ($analysis['services']['modified'] as $svc) {
            $beforeOpt = $svc['before']['option']['title'] ?? null;
            $afterOpt = $svc['after']['option']['title'] ?? null;
            $beforeAmt = isset($svc['before']['amount']) ? '$' . number_format((float) $svc['before']['amount'], 2) : null;
            $afterAmt = isset($svc['after']['amount']) ? '$' . number_format((float) $svc['after']['amount'], 2) : null;
            $beforeText = trim(($beforeOpt ? $beforeOpt . ' ' : '') . ($beforeAmt ?? ''));
            $afterText = trim(($afterOpt ? $afterOpt . ' ' : '') . ($afterAmt ?? ''));
            $summary[] = "Updated {$svc['name']}";
            $changeItems[] = [
                'action' => 'modified',
                'category' => 'service',
                'label' => $svc['name'],
                'before' => $beforeText ?: null,
                'after' => $afterText ?: null,
                'vendor_uuid' => self::getVendorUuid($svc['after'] ?? []) ?? self::getVendorUuid($svc['before'] ?? []),
            ];
        }
        foreach ($analysis['slots']['added'] as $slot) {
            $slotDesc = self::formatSlotChangeLabel($slot);
            $vendor = self::getVendorById($slot['vendor_id'] ?? null);
            $summary[] = "Slot added: {$slotDesc['label']}";
            $changeItems[] = [
                'action' => 'added',
                'category' => 'slot',
                'label' => $slotDesc['label'],
                'detail' => $slotDesc['detail'],
                'vendor_uuid' => $vendor?->uuid,
            ];
        }
        foreach ($analysis['slots']['removed'] as $slot) {
            $slotDesc = self::formatSlotChangeLabel($slot);
            $vendor = self::getVendorById($slot['vendor_id'] ?? null);
            $summary[] = "Slot removed: {$slotDesc['label']}";
            $changeItems[] = [
                'action' => 'removed',
                'category' => 'slot',
                'label' => $slotDesc['label'],
                'detail' => $slotDesc['detail'],
                'vendor_uuid' => $vendor?->uuid,
            ];
        }
        foreach ($analysis['slots']['modified'] as $slotChange) {
            $beforeDesc = self::formatSlotChangeLabel($slotChange['before'] ?? []);
            $afterDesc = self::formatSlotChangeLabel($slotChange['after'] ?? []);
            $vendor = self::getVendorById($slotChange['after']['vendor_id'] ?? $slotChange['before']['vendor_id'] ?? null);
            $summary[] = "Slot rescheduled: {$afterDesc['label']}";
            $changeItems[] = [
                'action' => 'modified',
                'category' => 'slot',
                'label' => $afterDesc['label'],
                'before' => $beforeDesc['detail'],
                'after' => $afterDesc['detail'],
                'vendor_uuid' => $vendor?->uuid,
            ];
        }
        if ($analysis['amount']) {
            $amt = $analysis['amount'];
            $oldStr = '$' . number_format($amt['old'], 2);
            $newStr = '$' . number_format($amt['new'], 2);
            $summary[] = "Total {$oldStr} → {$newStr}";
            $changeItems[] = [
                'action' => 'modified',
                'category' => 'amount',
                'label' => 'Order Total',
                'before' => $oldStr,
                'after' => $newStr,
            ];
        }
        if ($analysis['status']) {
            $summary[] = "Status: {$analysis['status']['new']}";
            $changeItems[] = [
                'action' => 'modified',
                'category' => 'status',
                'label' => 'Order Status',
                'before' => $analysis['status']['old'] ?? 'N/A',
                'after' => $analysis['status']['new'] ?? 'N/A',
            ];
        }
        if ($analysis['payment_status']) {
            $summary[] = "Payment: {$analysis['payment_status']['new']}";
            $changeItems[] = [
                'action' => 'modified',
                'category' => 'payment_status',
                'label' => 'Payment Status',
                'before' => $analysis['payment_status']['old'] ?? 'N/A',
                'after' => $analysis['payment_status']['new'] ?? 'N/A',
            ];
        }

        $isPriceOnlyChange = empty($analysis['services']['added'])
            && empty($analysis['services']['removed'])
            && empty($analysis['slots']['added'])
            && empty($analysis['slots']['removed'])
            && empty($analysis['slots']['modified'])
            && empty($analysis['status'])
            && empty($analysis['payment_status'])
            && (!empty($analysis['amount']) || !empty($analysis['services']['modified']))
            && collect($analysis['services']['modified'])->every(
                fn ($m) => ($m['changed_fields'] ?? []) === ['amount']
            );

        $analysis['changes_summary'] = $summary;
        $analysis['change_items'] = $changeItems;
        $analysis['is_price_only_change'] = $isPriceOnlyChange;
        $analysis['price_change_reason'] = $diff['price_change_reason'] ?? null;

        return $analysis;
    }

    /**
     * Build agent notification
     */
    protected static function buildAgentNotification($model, array $analysis, array $diff): array
    {
        $description = "Your order #{$model->id} was updated: " 
            . implode(', ', $analysis['changes_summary']);

        $details = [
            'services_added' => count($analysis['services']['added']),
            'services_removed' => count($analysis['services']['removed']),
            'slots_added' => count($analysis['slots']['added']),
            'slots_removed' => count($analysis['slots']['removed']),
        ];

        if ($analysis['amount']) {
            $details['amount_change'] = $analysis['amount'];
        }

        $isPriceOnly = !empty($analysis['is_price_only_change']);
        $plainSummary = self::buildPlainUpdateSummary($analysis, self::getCreatorName());

        return [
            'uuid' => Str::uuid(),
            'source' => class_basename($model),
            'source_id' => $model->uuid,
            'type' => $isPriceOnly ? 'price_changed' : 'order_updated',
            'description' => $plainSummary,
            'diff_data' => $diff,
            'meta_data' => [
                'order_id' => $model->id,
                'order_uuid' => $model->uuid,
                'property_id' => $model->property_id ?? null,
                'property_uuid' => $model->property?->uuid ?? null,
                'property_address' => $model->property_address ?? null,
                'property_location' => $model->property_location ?? null,
                'summary' => $plainSummary,
                'changes_summary' => $analysis['changes_summary'],
                'change_items' => $analysis['change_items'] ?? [],
                'details' => $details,
            ],
            'agent_uuid' => $model->agent->uuid,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'agent',
            'created_by_name' => self::getCreatorName(),
        ];
    }

    /**
     * Build vendor notifications (one per vendor)
     */
    protected static function buildVendorNotifications($model, array $analysis, array $diff): array
    {
        $notifications = [];

        foreach ($analysis['vendors'] as $vendorUuid => $vendorChanges) {
            $changeParts = [];
            $details = [];

            // Services
            if (!empty($vendorChanges['services_added'])) {
                $count = count($vendorChanges['services_added']);
                $changeParts[] = "{$count} service(s) assigned to you";
                $details['services_added'] = $vendorChanges['services_added'];
            }
            if (!empty($vendorChanges['services_removed'])) {
                $count = count($vendorChanges['services_removed']);
                $changeParts[] = "{$count} service(s) removed";
                $details['services_removed'] = $vendorChanges['services_removed'];
            }

            // Slots
            if (!empty($vendorChanges['slots_added'])) {
                $count = count($vendorChanges['slots_added']);
                $dates = array_unique(array_column($vendorChanges['slots_added'], 'date'));
                $changeParts[] = "{$count} slot(s) booked on " . implode(', ', $dates);
                $details['slots_added'] = $vendorChanges['slots_added'];
            }
            if (!empty($vendorChanges['slots_removed'])) {
                $count = count($vendorChanges['slots_removed']);
                $changeParts[] = "{$count} slot(s) cancelled";
                $details['slots_removed'] = $vendorChanges['slots_removed'];
            }

            if (empty($changeParts)) {
                continue;
            }

            $description = "Order #{$model->id} updated: " . implode(', ', $changeParts);

            $agentUuid = $model->agent?->uuid ?? null;
            $agentName = $model->agent ? trim("{$model->agent->first_name} {$model->agent->last_name}") : null;
            $agentEmail = $model->agent?->email ?? null;
            $agentPhone = $model->agent?->primary_phone ?? $model->agent?->secondary_phone ?? null;
            $agentCompany = $model->agent?->company_name ?? null;

            $vendorChangeItems = array_values(array_filter(
                $analysis['change_items'] ?? [],
                fn ($item) => ($item['vendor_uuid'] ?? null) === $vendorUuid
            ));

            $notifications[] = [
                'uuid' => Str::uuid(),
                'source' => class_basename($model),
                'source_id' => $model->uuid,
                'type' => 'order_updated_vendor',
                'description' => $description,
                'diff_data' => $diff,
                'meta_data' => [
                    'order_id' => $model->id,
                    'order_uuid' => $model->uuid,
                    'changes_summary' => $changeParts,
                    'change_items' => $vendorChangeItems,
                    'details' => $details,
                    'property_id' => $model->property_id ?? null,
                    'property_uuid' => $model->property?->uuid ?? null,
                    'property_address' => $model->property_address ?? null,
                    'property_location' => $model->property_location ?? null,
                    'agent_uuid' => $agentUuid,
                    'agent_name' => $agentName,
                    'agent_email' => $agentEmail,
                    'agent_phone' => $agentPhone,
                    'agent_company' => $agentCompany,
                    'amount' => $model->amount ?? null,
                ],
                'agent_uuid' => $agentUuid,
                'vendor_uuids' => [$vendorUuid],
                'user_uuid' => null,
                'role' => 'vendor',
                'created_by_name' => self::getCreatorName(),
            ];
        }

        return $notifications;
    }

    /**
     * Build admin notification
     */
    protected static function buildAdminNotification($model, array $analysis, array $diff): array
    {
        $description = "Order #{$model->id} updated by " . self::getCreatorEmail() 
            . ": " . implode(', ', $analysis['changes_summary']);

        $details = [
            'services_added' => count($analysis['services']['added']),
            'services_removed' => count($analysis['services']['removed']),
            'services_modified' => count($analysis['services']['modified']),
            'slots_added' => count($analysis['slots']['added']),
            'slots_removed' => count($analysis['slots']['removed']),
        ];

        if ($analysis['amount']) {
            $details['amount_change'] = $analysis['amount'];
        }
        if ($analysis['status']) {
            $details['status_change'] = $analysis['status'];
        }

        $agentUuid = $model->agent?->uuid ?? null;
        $agentName = $model->agent ? trim("{$model->agent->first_name} {$model->agent->last_name}") : null;
        $agentEmail = $model->agent?->email ?? null;
        $agentPhone = $model->agent?->primary_phone ?? $model->agent?->secondary_phone ?? null;
        $agentCompany = $model->agent?->company_name ?? null;

        $isPriceOnly = !empty($analysis['is_price_only_change']);
        $plainSummary = self::buildPlainUpdateSummary($analysis, self::getCreatorName());

        return [
            'uuid' => Str::uuid(),
            'source' => class_basename($model),
            'source_id' => $model->uuid,
            'type' => $isPriceOnly ? 'admin_price_changed' : 'admin_order_updated',
            'description' => $plainSummary,
            'diff_data' => $diff,
            'meta_data' => [
                'order_id' => $model->id,
                'order_uuid' => $model->uuid,
                'property_id' => $model->property_id ?? null,
                'property_uuid' => $model->property?->uuid ?? null,
                'property_address' => $model->property_address ?? null,
                'property_location' => $model->property_location ?? null,
                'agent_uuid' => $agentUuid,
                'agent_name' => $agentName,
                'agent_email' => $agentEmail,
                'agent_phone' => $agentPhone,
                'agent_company' => $agentCompany,
                'summary' => $plainSummary,
                'changes_summary' => $analysis['changes_summary'],
                'change_items' => $analysis['change_items'] ?? [],
                'details' => $details,
                'updated_by' => self::getCreatorEmail(),
            ],
            'agent_uuid' => $agentUuid,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => self::getCreatorName(),
        ];
    }

    /**
     * Build a clear, plain-English summary explaining what changed and why.
     */
    protected static function buildPlainUpdateSummary(array $analysis, string $actorName): string
    {
        $items = $analysis['change_items'] ?? [];
        $reason = $analysis['price_change_reason'] ?? null;

        if (!empty($analysis['is_price_only_change'])) {
            $serviceParts = [];
            $totalPart = null;

            foreach ($items as $item) {
                if (($item['category'] ?? '') === 'service' && !empty($item['before']) && !empty($item['after'])) {
                    $serviceParts[] = "{$item['label']} from {$item['before']} to {$item['after']}";
                } elseif (($item['category'] ?? '') === 'amount' && !empty($item['before']) && !empty($item['after'])) {
                    $totalPart = "Order total {$item['before']} to {$item['after']}";
                }
            }

            $prefix = $reason ?: "{$actorName} updated the order price";
            $details = implode(', ', array_filter([...$serviceParts, $totalPart]));
            return $details ? "{$prefix}: {$details}" : $prefix;
        }

        $phrases = [];
        foreach ($items as $item) {
            $cat = $item['category'] ?? '';
            $action = $item['action'] ?? 'modified';
            $label = $item['label'] ?? 'Item';
            if ($cat === 'amount' && !empty($item['before']) && !empty($item['after'])) {
                $phrases[] = "order total changed from {$item['before']} to {$item['after']}";
            } elseif (!empty($item['before']) && !empty($item['after'])) {
                $phrases[] = "{$label} changed from {$item['before']} to {$item['after']}";
            } elseif ($action === 'added') {
                $phrases[] = "added {$label}";
            } elseif ($action === 'removed') {
                $phrases[] = "removed {$label}";
            } else {
                $phrases[] = "updated {$label}";
            }
        }

        if (empty($phrases)) {
            return "{$actorName} updated the order";
        }

        return "{$actorName} " . implode(', ', $phrases);
    }

    /**
     * Snapshot booked services & slots for order creation notifications
     */
    protected static function buildServicesSnapshot($model): array
    {
        $snapshot = [];
        $slotsByServiceId = collect($model->slots ?? [])->groupBy('service_id');

        foreach ($model->services ?? [] as $orderService) {
            $serviceName = $orderService->service->name ?? 'Service';
            $optionTitle = $orderService->option->title ?? null;
            $serviceSlots = [];

            foreach ($slotsByServiceId->get($orderService->service_id, collect()) as $slot) {
                $vendorName = $slot->vendor
                    ? trim("{$slot->vendor->first_name} {$slot->vendor->last_name}")
                    : null;
                $serviceSlots[] = [
                    'date' => $slot->date ?? null,
                    'start_time' => $slot->start_time ?? null,
                    'end_time' => $slot->end_time ?? null,
                    'vendor_name' => $vendorName,
                ];
            }

            $snapshot[] = [
                'service_id' => $orderService->service_id,
                'service_name' => $serviceName,
                'option_title' => $optionTitle,
                'amount' => (float) ($orderService->amount ?? 0),
                'slots' => $serviceSlots,
            ];
        }

        return $snapshot;
    }

    /**
     * Build concise 1-line summary for order creation
     */
    protected static function buildOrderCreationSummary($model, array $servicesSnapshot): string
    {
        $count = count($servicesSnapshot);
        $amountStr = '$' . number_format((float) ($model->amount ?? 0), 2);
        $parts = ["{$count} service" . ($count === 1 ? '' : 's') . " ({$amountStr})"];

        foreach ($servicesSnapshot as $svc) {
            if (!empty($svc['slots'][0]['date'])) {
                $first = $svc['slots'][0];
                $slotText = $first['date'];
                if (!empty($first['vendor_name'])) {
                    $slotText .= " ({$first['vendor_name']})";
                }
                $parts[] = "Next: {$slotText}";
                break;
            }
        }

        return implode(' · ', $parts);
    }

    /**
     * Format a slot array into a concise label & detail string
     */
    protected static function formatSlotChangeLabel(array $slot): array
    {
        $serviceName = $slot['service']['name'] ?? null;
        if (!$serviceName && !empty($slot['service_id'])) {
            $serviceName = \App\Models\Service::where('id', $slot['service_id'])->value('name');
        }
        $serviceName = $serviceName ?: 'Service';

        $vendor = self::getVendorById($slot['vendor_id'] ?? null);
        $vendorName = $vendor ? trim("{$vendor->first_name} {$vendor->last_name}") : null;

        $date = $slot['date'] ?? '';
        $time = '';
        if (!empty($slot['start_time'])) {
            $time = $slot['start_time'] . (!empty($slot['end_time']) ? " - {$slot['end_time']}" : '');
        }
        $detail = trim(implode(' ', array_filter([$date, $time, $vendorName ? "· {$vendorName}" : null])));

        return [
            'label' => $vendorName ? "{$serviceName} ({$vendorName})" : $serviceName,
            'detail' => $detail ?: 'Unscheduled',
        ];
    }

    /**
     * Helper: Get service name from service data
     */
    protected static function getServiceName(array $serviceData): string
    {
        return $serviceData['service']['name']
            ?? $serviceData['service_name']
            ?? $serviceData['option']['title']
            ?? 'Unknown Service';
    }

    /**
     * Helper: Get vendor UUID from service data
     */
    protected static function getVendorUuid(array $serviceData): ?string
    {
        return $serviceData['vendor']['uuid'] 
            ?? $serviceData['vendor_uuid'] 
            ?? null;
    }

    /**
     * Helper: Get vendor by ID
     */
    protected static function getVendorById($vendorId): ?Vendor
    {
        if (!$vendorId) return null;
        
        return is_numeric($vendorId) 
            ? Vendor::find($vendorId) 
            : Vendor::where('uuid', $vendorId)->first();
    }

    /**
     * Helper: Get creator name
     */
    protected static function getCreatorName(): string
    {
        $user = Auth::user();
        if (!$user) return 'System';
        
        return isset($user->first_name) && isset($user->last_name)
            ? "{$user->first_name} {$user->last_name}"
            : ($user->name ?? 'System');
    }

    /**
     * Helper: Get creator email
     */
    protected static function getCreatorEmail(): string
    {
        return Auth::user()->email ?? 'System';
    }

    /**
     * Helper: Get all admin users UUIDs
     * Uses roles many-to-many to find admins
     */
    protected static function getAllAdminUuids(): array
    {
        try {
            return \App\Models\User::whereHas('roles', function ($query) {
                    $query->where('roles.name', 'admin');
                })
                ->whereNull('deleted_at')
                ->pluck('uuid')
                ->toArray();
        } catch (\Exception $e) {
            Log::error('Failed to retrieve admin UUIDs', ['error' => $e->getMessage()]);
            return [];
        }
    }

    /**
     * Dispatch payment notifications (vendor payouts, agent payments)
     */
    public static function notifyPaymentEvent(string $eventType, $model, array $diff = [], array $options = []): void
    {
        Log::info("=== PAYMENT NOTIFICATION TRIGGERED ===", [
            'event_type' => $eventType,
            'model' => class_basename($model),
            'model_id' => $model->id ?? null,
            'recipient_type' => $options['recipient_type'] ?? 'admin',
        ]);

        $notifications = [];

        switch ($eventType) {
            case 'vendor_payment_success':
                $notifications = self::handleVendorPaymentSuccess($model, $diff, $options);
                break;

            case 'agent_payment_success':
                $notifications = self::handleAgentPaymentSuccess($model, $diff, $options);
                break;

            default:
                Log::warning("Unknown payment event type: {$eventType}");
                return;
        }

        self::createNotifications($notifications);
    }

    /**
     * Build notifications for a successful vendor payout
     */
    protected static function handleVendorPaymentSuccess($vendor, array $diff, array $options): array
    {
        Log::info("Handling VENDOR PAYMENT SUCCESS", [
            'vendor_id' => $vendor->id ?? null,
            'vendor_uuid' => $vendor->uuid ?? null,
            'vendor_payment_uuid' => $options['vendor_payment_uuid'] ?? null,
        ]);

        $notifications = [];
        $paymentDetails = $diff['payment_details']['after'] ?? [];
        $metadata = $diff['metadata'] ?? [];
        
        // Extract creator information from options
        $creatorName = $options['creator_name'] ?? 'System';
        $creatorEmail = $options['creator_email'] ?? null;

        if ($options['recipient_type'] ?? null === 'vendor') {
            $notifications[] = [
                'uuid' => Str::uuid(),
                'source' => 'VendorPayment',
                'source_id' => $options['vendor_payment_uuid'] ?? $vendor->uuid ?? null,
                'type' => 'vendor_payment_received',
                'description' => "Payment of \${$paymentDetails['amount']} {$paymentDetails['currency']} processed successfully",
                'diff_data' => $diff,
                'meta_data' => [
                    'vendor_id' => $vendor->id ?? null,
                    'vendor_uuid' => $vendor->uuid ?? null,
                    'vendor_payment_id' => $options['vendor_payment_id'] ?? null,
                    'vendor_payment_uuid' => $options['vendor_payment_uuid'] ?? null,
                    'vendor_name' => $vendor->name ?? $vendor->company_name ?? 'Vendor',
                    'amount' => $paymentDetails['amount'] ?? null,
                    'currency' => $paymentDetails['currency'] ?? null,
                    'transfer_id' => $paymentDetails['transfer_id'] ?? null,
                    'payment_type' => $paymentDetails['payment_type'] ?? null,
                    'service_count' => $paymentDetails['service_count'] ?? null,
                    'timestamp' => $paymentDetails['timestamp'] ?? null,
                    'order_id' => $options['order_id'] ?? null,
                    'order_uuid' => $options['order_uuid'] ?? null,
                    'property_address' => $options['property_address'] ?? null,
                    'services' => $options['service_details'] ?? [],
                    'created_by_name' => $creatorName,
                    'created_by_email' => $creatorEmail,
                ],
                'agent_uuid' => null,
                'vendor_uuids' => isset($vendor->uuid) ? [$vendor->uuid] : null,
                'user_uuid' => null,
                'role' => 'vendor',
                'created_by_name' => $creatorName,
            ];
        }

        $notifications[] = [
            'uuid' => Str::uuid(),
            'source' => 'VendorPayment',
            'source_id' => $options['vendor_payment_uuid'] ?? $vendor->uuid ?? null,
            'type' => 'vendor_payout',
            'description' => "Vendor payment transferred to " . ($paymentDetails['vendor_name'] ?? 'vendor') . ": \${$paymentDetails['amount']} {$paymentDetails['currency']}",
            'diff_data' => $diff,
            'meta_data' => [
                'vendor_id' => $vendor->id ?? null,
                'vendor_uuid' => $vendor->uuid ?? null,
                'vendor_payment_id' => $options['vendor_payment_id'] ?? null,
                'vendor_payment_uuid' => $options['vendor_payment_uuid'] ?? null,
                'vendor_name' => $paymentDetails['vendor_name'] ?? null,
                'amount' => $paymentDetails['amount'] ?? null,
                'currency' => $paymentDetails['currency'] ?? null,
                'transfer_id' => $paymentDetails['transfer_id'] ?? null,
                'payment_type' => $paymentDetails['payment_type'] ?? null,
                'service_count' => $paymentDetails['service_count'] ?? null,
                'is_bulk' => $metadata['is_bulk'] ?? null,
                'timestamp' => $paymentDetails['timestamp'] ?? null,
                'order_id' => $options['order_id'] ?? null,
                'order_uuid' => $options['order_uuid'] ?? null,
                'property_address' => $options['property_address'] ?? null,
                'services' => $options['service_details'] ?? [],
                'broadcast_to_all_admins' => true,
                'created_by_name' => $creatorName,
                'created_by_email' => $creatorEmail,
            ],
            'agent_uuid' => null,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => $creatorName,
        ];

        Log::info('Vendor payment notifications prepared', [
            'total' => count($notifications),
            'recipient_type' => $options['recipient_type'] ?? null,
            'includes_vendor' => ($options['recipient_type'] ?? null) === 'vendor',
            'includes_admin' => true,
            'vendor_uuid' => $vendor->uuid ?? null,
            'transfer_id' => $metadata['stripe_transfer_id'] ?? null,
            'amount' => $paymentDetails['amount'] ?? null,
            'currency' => $paymentDetails['currency'] ?? null,
        ]);

        return $notifications;
    }

    /**
     * Build notifications for a successful agent payment
     */
    protected static function handleAgentPaymentSuccess($order, array $diff, array $options): array
    {
        Log::info("Handling AGENT PAYMENT SUCCESS", [
            'order_id' => $order->id ?? null,
            'order_uuid' => $order->uuid ?? null,
            'agent_uuid' => $options['agent_uuid'] ?? null,
            'agent_payment_uuid' => $options['agent_payment_uuid'] ?? null,
        ]);

        $notifications = [];
        $paymentDetails = $diff['payment_details']['after'] ?? [];
        $metadata = $diff['metadata'] ?? [];
        
        // Extract creator information from options
        $creatorName = $options['creator_name'] ?? 'System';
        $creatorEmail = $options['creator_email'] ?? null;
        $paidByAdmin = !empty($options['paid_by_admin']);

        // Determine clear scope label (e.g. Service Name, Invoice #, or Full Order)
        $scopeLabel = $options['payment_scope'] ?? $paymentDetails['payment_scope'] ?? null;
        if (!$scopeLabel) {
            $serviceName = $options['service_name'] ?? null;
            if (!$serviceName && !empty($options['service_details']) && count($options['service_details']) === 1) {
                $serviceName = $options['service_details'][0]['service_name'] ?? null;
            }

            if ($serviceName) {
                $scopeLabel = "Service: {$serviceName}";
            } elseif (($paymentDetails['payment_type'] ?? '') === 'Partial (Service)' || !empty($options['is_partial'])) {
                $scopeLabel = "Partial Service Payment";
            } else {
                $scopeLabel = "Full Order";
            }
        }

        if (!empty($options['invoice_number'])) {
            $scopeLabel .= " (Inv #{$options['invoice_number']})";
        }

        $paymentSummary = $options['payment_summary'] ?? null;
        $currency = $paymentDetails['currency'] ?? 'CAD';
        $paidAmountStr = '$' . number_format((float) ($paymentDetails['amount'] ?? 0), 2) . " {$currency}";
        $payerName = $paymentDetails['agent_name'] ?? 'Agent';

        $balanceText = '';
        if (is_array($paymentSummary)) {
            $rem = (float) ($paymentSummary['remaining_balance'] ?? 0);
            $balanceText = $rem <= 0.009
                ? ' — Paid in Full'
                : ' — $' . number_format($rem, 2) . " {$currency} left to be paid";
        }

        $cleanScope = preg_replace('/^Service:\s*/i', '', $scopeLabel);

        if (!empty($options['agent_uuid'])) {
            $agentDescription = $paidByAdmin
                ? "{$creatorName} recorded {$paidAmountStr} payment for {$cleanScope} (Order #{$order->id}){$balanceText}"
                : "You paid {$paidAmountStr} for {$cleanScope} (Order #{$order->id}){$balanceText}";

            $notifications[] = [
                'uuid' => Str::uuid(),
                'source' => 'AgentPayment',
                'source_id' => $options['agent_payment_uuid'] ?? $order->uuid ?? null,
                'type' => 'agent_payment_confirmed',
                'description' => $agentDescription,
                'diff_data' => $diff,
                'meta_data' => [
                    'order_id' => $order->id ?? null,
                    'order_uuid' => $paymentDetails['order_uuid'] ?? null,
                    'agent_payment_id' => $options['agent_payment_id'] ?? null,
                    'agent_payment_uuid' => $options['agent_payment_uuid'] ?? null,
                    'agent_uuid' => $options['agent_uuid'] ?? null,
                    'agent_email' => $options['agent_email'] ?? null,
                    'amount' => $paymentDetails['amount'] ?? null,
                    'currency' => $paymentDetails['currency'] ?? null,
                    'payment_type' => $paymentDetails['payment_type'] ?? null,
                    'payment_scope' => $scopeLabel,
                    'payment_method' => $paymentDetails['payment_method'] ?? null,
                    'payment_summary' => $paymentSummary,
                    'summary' => $agentDescription,
                    'receipt_url' => $paymentDetails['receipt_url'] ?? null,
                    'timestamp' => $paymentDetails['timestamp'] ?? null,
                    'property_address' => $options['property_address'] ?? null,
                    'services' => $options['service_details'] ?? [],
                    'invoice_id' => $options['invoice_id'] ?? null,
                    'invoice_uuid' => $options['invoice_uuid'] ?? null,
                    'invoice_number' => $options['invoice_number'] ?? null,
                    'service_name' => $options['service_name'] ?? null,
                    'is_partial' => $options['is_partial'] ?? false,
                    'paid_by_admin' => $paidByAdmin,
                    'created_by_name' => $creatorName,
                    'created_by_email' => $creatorEmail,
                ],
                'agent_uuid' => $options['agent_uuid'],
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => $creatorName,
            ];
        }

        $adminDescription = $paidByAdmin
            ? "{$payerName} paid {$paidAmountStr} for {$cleanScope} (recorded by {$creatorName}){$balanceText}"
            : "{$payerName} paid {$paidAmountStr} for {$cleanScope}{$balanceText}";

        $notifications[] = [
            'uuid' => Str::uuid(),
            'source' => 'AgentPayment',
            'source_id' => $options['agent_payment_uuid'] ?? $order->uuid ?? null,
            'type' => 'agent_payment',
            'description' => $adminDescription,
            'diff_data' => $diff,
            'meta_data' => [
                'order_id' => $order->id ?? null,
                'order_uuid' => $paymentDetails['order_uuid'] ?? null,
                'agent_payment_id' => $options['agent_payment_id'] ?? null,
                'agent_payment_uuid' => $options['agent_payment_uuid'] ?? null,
                'agent_uuid' => $options['agent_uuid'] ?? null,
                'agent_name' => $paymentDetails['agent_name'] ?? null,
                'agent_email' => $options['agent_email'] ?? null,
                'amount' => $paymentDetails['amount'] ?? null,
                'currency' => $paymentDetails['currency'] ?? null,
                'payment_type' => $paymentDetails['payment_type'] ?? null,
                'payment_scope' => $scopeLabel,
                'payment_method' => $paymentDetails['payment_method'] ?? null,
                'payment_summary' => $paymentSummary,
                'summary' => $adminDescription,
                'is_quickbooks_synced' => $metadata['is_quickbooks_synced'] ?? null,
                'quickbooks_invoice_id' => $metadata['quickbooks_invoice_id'] ?? null,
                'timestamp' => $paymentDetails['timestamp'] ?? null,
                'property_address' => $options['property_address'] ?? null,
                'services' => $options['service_details'] ?? [],
                'invoice_id' => $options['invoice_id'] ?? null,
                'invoice_uuid' => $options['invoice_uuid'] ?? null,
                'invoice_number' => $options['invoice_number'] ?? null,
                'service_name' => $options['service_name'] ?? null,
                'is_partial' => $options['is_partial'] ?? false,
                'paid_by_admin' => $paidByAdmin,
                'broadcast_to_all_admins' => true,
                'created_by_name' => $creatorName,
                'created_by_email' => $creatorEmail,
            ],
            'agent_uuid' => null,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => $creatorName,
        ];

        Log::info('Agent payment notifications prepared', [
            'total' => count($notifications),
            'includes_agent' => !empty($options['agent_uuid']),
            'includes_admin' => true,
            'agent_uuid' => $options['agent_uuid'] ?? null,
            'order_uuid' => $paymentDetails['order_uuid'] ?? null,
            'session_id' => $metadata['stripe_session_id'] ?? null,
            'amount' => $paymentDetails['amount'] ?? null,
            'currency' => $paymentDetails['currency'] ?? null,
        ]);

        return $notifications;
    }

    /**
     * Notify about single service cancellation (in-portal)
     */
    public static function notifyServiceCancellation($order, $orderService, $vendor = null, ?string $reason = null)
    {
        $serviceName = $orderService->service->name ?? 'Service';
        $notifications = [];

        // 1. Agent
        if ($order->agent) {
            $notifications[] = [
                'uuid' => (string) Str::uuid(),
                'source' => 'Order',
                'source_id' => $order->uuid,
                'type' => 'service_cancelled',
                'description' => "Service '{$serviceName}' was cancelled on order #{$order->id}",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $order->id,
                    'order_uuid' => $order->uuid,
                    'service_name' => $serviceName,
                    'reason' => $reason,
                    'property_address' => $order->property_address ?? null,
                ],
                'agent_uuid' => $order->agent->uuid,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => self::getCreatorName(),
            ];
        }

        // 2. Admin
        $notifications[] = [
            'uuid' => (string) Str::uuid(),
            'source' => 'Order',
            'source_id' => $order->uuid,
            'type' => 'admin_service_cancelled',
            'description' => "Service '{$serviceName}' cancelled on order #{$order->id}",
            'diff_data' => [],
            'meta_data' => [
                'order_id' => $order->id,
                'order_uuid' => $order->uuid,
                'service_name' => $serviceName,
                'reason' => $reason,
                'property_address' => $order->property_address ?? null,
            ],
            'agent_uuid' => null,
            'vendor_uuids' => null,
            'user_uuid' => null,
            'role' => 'admin',
            'created_by_name' => self::getCreatorName(),
        ];

        // 3. Affected Vendor (if assigned)
        $vendorUuid = $vendor->uuid ?? null;
        if (!$vendorUuid && !empty($orderService->vendor_id)) {
            $vendorUuid = is_string($orderService->vendor_id)
                ? $orderService->vendor_id
                : \App\Models\Vendor::where('id', $orderService->vendor_id)->value('uuid');
        }

        if ($vendorUuid) {
            $agentUuid = $order->agent?->uuid ?? null;
            $agentName = $order->agent ? trim("{$order->agent->first_name} {$order->agent->last_name}") : null;
            $agentEmail = $order->agent?->email ?? null;
            $agentPhone = $order->agent?->primary_phone ?? $order->agent?->secondary_phone ?? null;
            $agentCompany = $order->agent?->company_name ?? null;

            $notifications[] = [
                'uuid' => (string) Str::uuid(),
                'source' => 'OrderService',
                'source_id' => $orderService->uuid ?? $order->uuid,
                'type' => 'slot_cancelled',
                'description' => "Appointment for '{$serviceName}' on order #{$order->id} has been cancelled",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $order->id,
                    'order_uuid' => $order->uuid,
                    'service_name' => $serviceName,
                    'reason' => $reason,
                    'property_id' => $order->property_id ?? null,
                    'property_uuid' => $order->property?->uuid ?? null,
                    'property_address' => $order->property_address ?? null,
                    'property_location' => $order->property_location ?? null,
                    'agent_uuid' => $agentUuid,
                    'agent_name' => $agentName,
                    'agent_email' => $agentEmail,
                    'agent_phone' => $agentPhone,
                    'agent_company' => $agentCompany,
                    'amount' => $order->amount ?? null,
                ],
                'agent_uuid' => $agentUuid,
                'vendor_uuids' => [$vendorUuid],
                'user_uuid' => null,
                'role' => 'vendor',
                'created_by_name' => self::getCreatorName(),
            ];
        }

        self::createNotifications($notifications);
    }

    /**
     * Notify when an order service is marked as completed
     */
    public static function notifyServiceCompleted($orderService, $actor = null)
    {
        if (!$orderService) return;

        $order = $orderService->relationLoaded('order') ? $orderService->order : $orderService->order()->first();
        if (!$order) return;

        $service = $orderService->relationLoaded('service') ? $orderService->service : $orderService->service()->first();
        $serviceName = $service?->name ?? 'Service';
        $serviceUuid = $service?->uuid ?? null;
        $orderServiceUuid = $orderService->uuid;
        $propertyUuid = $order->property?->uuid ?? null;

        $creatorName = $actor 
            ? (trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->name ?? self::getCreatorName()))
            : self::getCreatorName();

        $notifications = [];

        // 1. Notify Agent
        if ($order->agent) {
            $link = "/dashboard/file-manager/{$order->uuid}";
            $query = [];
            if ($serviceUuid) $query['serviceId'] = $serviceUuid;
            if ($propertyUuid) $query['listingId'] = $propertyUuid;
            if (!empty($query)) $link .= '?' . http_build_query($query);

            $notifications[] = [
                'uuid' => (string) Str::uuid(),
                'organization_id' => $order->organization_id,
                'source' => 'OrderService',
                'source_id' => $orderService->uuid ?? $order->uuid,
                'type' => 'service_completed',
                'description' => "Service '{$serviceName}' has been marked as completed for {$order->property_address} (Order #{$order->id})",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $order->id,
                    'order_uuid' => $order->uuid,
                    'service_id' => $serviceUuid,
                    'serviceId' => $serviceUuid,
                    'orderservice_uuid' => $orderServiceUuid,
                    'service_name' => $serviceName,
                    'property_id' => $order->property_id ?? null,
                    'property_uuid' => $propertyUuid,
                    'property_address' => $order->property_address ?? null,
                    'property_location' => $order->property_location ?? null,
                    'completed_by' => $creatorName,
                    'link' => $link,
                ],
                'agent_uuid' => $order->agent->uuid,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => $creatorName,
            ];
        }

        // 2. Notify Admin if completed by vendor
        if ($actor instanceof \App\Models\Vendor) {
            $notifications[] = [
                'uuid' => (string) Str::uuid(),
                'organization_id' => $order->organization_id,
                'source' => 'OrderService',
                'source_id' => $orderService->uuid ?? $order->uuid,
                'type' => 'admin_service_completed',
                'description' => "Vendor {$creatorName} marked service '{$serviceName}' as completed for Order #{$order->id}",
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $order->id,
                    'order_uuid' => $order->uuid,
                    'service_id' => $serviceUuid,
                    'serviceId' => $serviceUuid,
                    'orderservice_uuid' => $orderServiceUuid,
                    'service_name' => $serviceName,
                    'property_address' => $order->property_address ?? null,
                    'completed_by' => $creatorName,
                ],
                'agent_uuid' => null,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'admin',
                'created_by_name' => $creatorName,
            ];
        }

        self::createNotifications($notifications);
    }

    /**
     * Determine the target media quantity for a given service in a tour's order.
     * Floor plans and Matterport link services with no quantity default to at least 1.
     */
    /**
     * Resolve the target quantity and corresponding OrderService for a given service on a tour.
     * Returns [int $targetQuantity, ?OrderService $orderService].
     * If the option has no quantity (e.g. Floor Plans, Video, 3D Tour), returns 0.
     */
    public static function getTargetQuantityAndOrderService($tour, $service): array
    {
        if (!$tour) {
            return [0, null];
        }

        $order = $tour->relationLoaded('orders') ? $tour->orders : ($tour->relationLoaded('order') ? $tour->order : ($tour->orders()->first() ?: $tour->order()->first()));
        if (!$order && !empty($tour->order_id)) {
            $order = \App\Models\Order::withoutGlobalScopes()->find($tour->order_id);
        }

        if (!$order) {
            return [0, null];
        }

        $serviceId = null;
        if ($service instanceof \App\Models\Service) {
            $serviceId = $service->id;
        } elseif (is_numeric($service)) {
            $serviceId = (int) $service;
        } elseif (is_string($service) && !empty($service) && !in_array($service, ['default', 'matterport'])) {
            $serviceId = \App\Models\Service::where('uuid', $service)->value('id');
        }

        $serviceModel = ($service instanceof \App\Models\Service)
            ? $service
            : ($serviceId ? \App\Models\Service::with('category')->find($serviceId) : null);

        // 1. Direct match on service_id
        $orderService = null;
        if ($serviceId) {
            $orderService = \App\Models\OrderService::where('order_id', $order->id)
                ->where('service_id', $serviceId)
                ->with(['option', 'service.category'])
                ->first();
        }

        // 2. Category match fallback (e.g. upload has Service 19, order has Service 20, both in HDR Photos category)
        if (!$orderService && $serviceModel && $serviceModel->category_id) {
            $orderService = \App\Models\OrderService::where('order_id', $order->id)
                ->whereHas('service', function ($q) use ($serviceModel) {
                    $q->where('category_id', $serviceModel->category_id);
                })
                ->with(['option', 'service.category'])
                ->first();
        }

        // 3. Name match fallback for photo services
        if (!$orderService && $serviceModel && preg_match('/photo|still|image/i', $serviceModel->name ?? '')) {
            $orderService = \App\Models\OrderService::where('order_id', $order->id)
                ->whereHas('service', function ($q) {
                    $q->where('name', 'like', '%photo%')
                      ->orWhere('name', 'like', '%still%')
                      ->orWhere('name', 'like', '%hdr%');
                })
                ->with(['option', 'service.category'])
                ->first();
        }

        // 4. Fallback for Matterport / 3D tours
        if (!$orderService && (!$serviceId || ($serviceModel && preg_match('/matterport|3d\s*(tour|floor)|virtual\s*tour/i', $serviceModel->name ?? '')))) {
            $orderService = \App\Models\OrderService::where('order_id', $order->id)
                ->whereHas('service', function ($q) {
                    $q->where('name', 'like', '%matterport%')
                      ->orWhere('name', 'like', '%3d tour%')
                      ->orWhere('name', 'like', '%3d floor%')
                      ->orWhere('name', 'like', '%virtual tour%');
                })
                ->with(['option', 'service.category'])
                ->first();
        }

        if ($orderService) {
            // Check ProductOption quantity field
            if ($orderService->option && isset($orderService->option->quantity) && (int) $orderService->option->quantity > 0) {
                return [(int) $orderService->option->quantity, $orderService];
            }

            // Fallback: Parse quantity from ProductOption title (e.g. "40 Photos", "25 HDR Stills")
            if ($orderService->option && !empty($orderService->option->title)) {
                if (preg_match('/\b(\d+)\s*(?:photo|still|image|picture|file|link|cop)/i', $orderService->option->title, $matches)) {
                    return [(int) $matches[1], $orderService];
                }
            }

            // Fallback: Check if custom field has quantity
            if (!empty($orderService->custom)) {
                if (is_numeric($orderService->custom) && (int) $orderService->custom > 0) {
                    return [(int) $orderService->custom, $orderService];
                }
                if (is_string($orderService->custom) && preg_match('/\b(\d+)\s*(?:photo|still|image|picture|file|link|cop)/i', $orderService->custom, $matches)) {
                    return [(int) $matches[1], $orderService];
                }
            }
        }

        // Services or options with no quantity specified default to 0
        return [0, $orderService];
    }

    public static function getTargetQuantityForService($tour, $service): int
    {
        list($quantity) = self::getTargetQuantityAndOrderService($tour, $service);
        return $quantity;
    }

    /**
     * Check if the approved media count has reached the service's target quantity in this operation.
     * Supports both files (photos, floor plans, videos) and links (Matterport 3D tours).
     *
     * @param mixed $tour
     * @param mixed $service
     * @param int $newlyApprovedCount
     * @param string $mediaType 'file' or 'link'
     * @return array [bool $shouldNotify, int $targetQuantity, int $currentApprovedCount]
     */
    public static function checkMediaQuantityThreshold($tour, $service, int $newlyApprovedCount, string $mediaType = 'file'): array
    {
        if (!$tour || $newlyApprovedCount <= 0) {
            return [false, 0, 0];
        }

        $serviceId = null;
        if ($service instanceof \App\Models\Service) {
            $serviceId = $service->id;
        } elseif (is_numeric($service)) {
            $serviceId = (int) $service;
        } elseif (is_string($service) && !empty($service) && !in_array($service, ['default', 'matterport'])) {
            $serviceId = \App\Models\Service::where('uuid', $service)->value('id');
        }

        list($targetQuantity, $matchedOrderService) = self::getTargetQuantityAndOrderService($tour, $service ?: $serviceId);

        // Collect all related service IDs (both upload service_id and matched order service_id)
        $serviceIds = array_unique(array_filter([$serviceId, $matchedOrderService?->service_id]));

        if ($mediaType === 'link') {
            $query = \App\Models\TourLink::where('tour_id', $tour->id)->where('is_admin_approved', true);
            if (!empty($serviceIds)) {
                $query->whereIn('service_id', $serviceIds);
            }
            $currentApprovedCount = $query->count();
        } else {
            $query = \App\Models\TourFile::where('tour_id', $tour->id)->where('is_admin_approved', true);
            if (!empty($serviceIds)) {
                $query->whereIn('service_id', $serviceIds);
            }
            $currentApprovedCount = $query->count();
        }

        $previousApprovedCount = max(0, $currentApprovedCount - $newlyApprovedCount);

        // For services/options with no quantity set (targetQuantity == 0, e.g. Floor Plans, Virtual Tours, Video):
        // Send email when media is uploaded
        if ($targetQuantity <= 0) {
            $shouldNotify = $newlyApprovedCount > 0;
        } else {
            // For services with a specific quantity set (e.g. 40 photos):
            // Only send email when the approved media count reaches or crosses the target quantity
            $shouldNotify = ($previousApprovedCount < $targetQuantity) && ($currentApprovedCount >= $targetQuantity);
        }

        return [$shouldNotify, $targetQuantity, $currentApprovedCount];
    }

    /**
     * Notify when media for a service is uploaded or approved and ready
     */
    public static function notifyMediaReady($tour, $service, $actor = null, int $fileCount = 1, string $actionType = 'uploaded')
    {
        if (!$tour) return;

        $order = $tour->relationLoaded('orders') ? $tour->orders : ($tour->relationLoaded('order') ? $tour->order : ($tour->orders()->first() ?: $tour->order()->first()));
        if (!$order && !empty($tour->order_id)) {
            $order = \App\Models\Order::withoutGlobalScopes()->find($tour->order_id);
        }
        if (!$order) return;
        $order->loadMissing(['agent', 'property']);
        if (!$order->agent) return;

        $serviceName = $service ? $service->name : 'Media';
        $serviceUuid = $service?->uuid ?? null;
        $propertyUuid = $order->property?->uuid ?? null;

        $creatorName = $actor 
            ? (trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->name ?? self::getCreatorName()))
            : self::getCreatorName();

        $link = "/dashboard/file-manager/{$order->uuid}";
        $query = [];
        if ($serviceUuid) $query['serviceId'] = $serviceUuid;
        if ($propertyUuid) $query['listingId'] = $propertyUuid;
        if (!empty($query)) $link .= '?' . http_build_query($query);

        $isApproved = ($actionType === 'approved');
        $desc = $isApproved
            ? "Media for '{$serviceName}' has been approved and is ready to view for {$order->property_address} (Order #{$order->id})"
            : "New media uploaded for '{$serviceName}' at {$order->property_address} (Order #{$order->id})";

        $notifications = [
            [
                'uuid' => (string) Str::uuid(),
                'organization_id' => $order->organization_id,
                'source' => 'Tour',
                'source_id' => $tour->uuid,
                'type' => 'media_uploaded',
                'description' => $desc,
                'diff_data' => [],
                'meta_data' => [
                    'order_id' => $order->id,
                    'order_uuid' => $order->uuid,
                    'tour_uuid' => $tour->uuid,
                    'service_id' => $serviceUuid,
                    'serviceId' => $serviceUuid,
                    'service_name' => $serviceName,
                    'property_id' => $order->property_id ?? null,
                    'property_uuid' => $propertyUuid,
                    'property_address' => $order->property_address ?? null,
                    'property_location' => $order->property_location ?? null,
                    'media_count' => $fileCount,
                    'action_type' => $actionType,
                    'uploaded_by' => $creatorName,
                    'link' => $link,
                ],
                'agent_uuid' => $order->agent->uuid,
                'vendor_uuids' => null,
                'user_uuid' => null,
                'role' => 'agent',
                'created_by_name' => $creatorName,
            ]
        ];

        self::createNotifications($notifications);
    }

    /**
     * Create notifications in database
     */
    protected static function createNotifications(array $notifications)
    {
        if (empty($notifications)) {
            Log::info("No notifications to create");
            return;
        }

        Log::info("Creating notifications", ['count' => count($notifications)]);

        foreach ($notifications as $notification) {
            try {
                Notification::create($notification);
                Log::info("Notification created", [
                    'type' => $notification['type'],
                    'role' => $notification['role'],
                ]);
            } catch (\Exception $e) {
                Log::error("Failed to create notification", [
                    'error' => $e->getMessage(),
                    'notification' => $notification,
                ]);
            }
        }
    }
}