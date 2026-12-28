<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Support\Facades\DB;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Stripe\Stripe;
use Stripe\StripeClient;
use App\Models\AgentPayment;
use App\Models\OrderService;
use App\Models\Agent;
use App\Models\Organization;
use App\Models\Service;
use Illuminate\Support\Str;
use App\Models\Order;
use Stripe\Invoice;
use Stripe\Webhook;
use App\Services\StripeResolverService;
class StripeAgentWebhookController extends Controller
{
     public function handleWebhook(Request $request, ?string $organizationUuid = null)
    {
        $payload = $request->getContent();
        $sigHeader = $request->header('Stripe-Signature');

        // BYO Stripe: resolve organization from route param first (dedicated per-org
        // webhook endpoint), then fall back to metadata in the event payload.
        $organization = null;
        if ($organizationUuid) {
            $organization = Organization::where('uuid', $organizationUuid)->first();
            if (!$organization) {
                Log::warning('BYO Stripe: webhook received for unknown organization UUID', [
                    'organization_uuid' => $organizationUuid,
                ]);
                return response('Organization not found', 404);
            }
        } else {
            try {
                $rawData = json_decode($payload, true);
                $meta = $rawData['data']['object']['metadata'] ?? [];

                if (!empty($meta['organization_id'])) {
                    $organization = Organization::find($meta['organization_id']);
                }

                if (!$organization && !empty($meta['order_id'])) {
                    $order = Order::withoutGlobalScopes()->find($meta['order_id']);
                    if ($order && $order->organization_id) {
                        $organization = Organization::find($order->organization_id);
                    }
                }

                if (!$organization && !empty($meta['agent_uuid'])) {
                    $agent = Agent::withoutGlobalScopes()->where('uuid', $meta['agent_uuid'])->first();
                    if ($agent && $agent->organization_id) {
                        $organization = Organization::find($agent->organization_id);
                    }
                }
            } catch (\Throwable $peekError) {
                // Non-fatal — fall back to platform key only when not a BYO org
                Log::warning('BYO Stripe: could not resolve org from webhook payload', [
                    'error' => $peekError->getMessage(),
                ]);
            }
        }

        if (!$organization || !StripeResolverService::isUsingOwnStripe($organization)) {
            Log::warning('BYO Stripe webhook rejected: organization Stripe integration is not configured', [
                'organization_uuid' => $organizationUuid,
                'organization_id' => $organization?->id,
            ]);
            return response('Organization Stripe integration is not configured', 400);
        }

        $secret = StripeResolverService::webhookSecretForOrganization($organization);

        if (empty($secret)) {
            Log::error('BYO Stripe: webhook secret not configured for organization', [
                'organization_id' => $organization->id,
                'organization_slug' => $organization->slug,
            ]);
            return response('Webhook secret not configured for organization', 400);
        }

        try {
            $stripe = StripeResolverService::clientForOrganization($organization);

            $event = Webhook::constructEvent(
                $payload,
                $sigHeader,
                $secret
            );

            Log::info(' Stripe event received', [
                'type' => $event->type,
                'organization_id' => $organization?->id,
                'created_at' => now(),
                'object_id' => $event->data->object->id ?? null,
            ]);
        } catch (\UnexpectedValueException $e) {
            return response('Invalid payload', 400);
        } catch (\Stripe\Exception\SignatureVerificationException $e) {
            return response('Invalid signature', 400);
        }

        //  We only handle checkout.session.completed
        if ($event->type === 'checkout.session.completed') {
            $payment_done = $this->handleCheckoutSessionCompleted($event->data->object, $stripe);
            if ($payment_done === false) {
                return response('Failed to process payment', 500);
            }
            else {
                
            }
        } else {
            Log::info('Unhandled Stripe event type: ' . $event->type);
        }

        return response('Webhook handled', 200);
    }

    protected function handleCheckoutSessionCompleted($session, ?StripeClient $stripe = null)
    {
        try {
            $metadata = (object) ($session->metadata ?? []);
            $paidAmount = isset($session->amount_total) ? $session->amount_total / 100 : 0;
            Log::info(' Handling checkout.session.completed', ['session_id' => $session->id, 'metadata' => $metadata]);

            //  Resolve agent
            $agent = isset($metadata->agent_uuid)
                ? Agent::withoutGlobalScopes()->where('uuid', $metadata->agent_uuid)->first()
                : null;

            if (!$agent) {
                Log::warning('Agent not found for session: ' . ($metadata->agent_uuid ?? 'N/A'));
                return;
            }

            //  Resolve optional service_id
            $serviceId = null;

            $service = isset($metadata->service_id)
                ? OrderService::withoutGlobalScopes()->where('uuid', $metadata->service_id)->first()
                : null;
           
            $invoiceRecord = isset($metadata->invoice_uuid)
                ? \App\Models\Invoice::withoutGlobalScopes()->where('uuid', $metadata->invoice_uuid)->first()
                : null;
           
            //  Check if already exists (idempotent)
            $payment = AgentPayment::where('stripe_session_id', $session->id)
                ->orWhere('stripe_payment_intent_id', $session->payment_intent)
                ->first();

            if (!$payment) {
                $payment = AgentPayment::create([
                    'uuid' => (string) Str::uuid(),
                    'agent_id' => $agent->id,
                    'order_service_id' => $service ? $service->id : null,
                    'invoice_id' => $invoiceRecord ? $invoiceRecord->id : null,
                    'order_id' => $metadata->order_id ?? null,
                    'amount' => $paidAmount ?? 0,
                    'currency' => strtolower($metadata->currency ?? 'usd'),
                    'session_created_at' => $session->created ? date('Y-m-d H:i:s', $session->created) : null,
                    'status' => $session->payment_status ==="paid" ? 'succeeded' : 'processing',
                    'payment_method' => $session->payment_method_types[0] ?? 'card',
                    'payment_type' => in_array(($metadata->payment_type ?? 'full'), ['service', 'ready_services'], true) ? 'partial' : 'full',
                    'stripe_session_id' => $session->id,
                    'stripe_payment_intent_id' => $session->payment_intent,
                    'stripe_customer_id' => $session->customer,
                    'meta' => [
                        'metadata' => $metadata,
                        'source' => 'checkout_session',
                    ],
                ]);

                Log::info(' Payment created from checkout.session.completed', [
                    'session_id' => $session->id,
                    'payment_id' => $payment->id,
                ]);
            }

            // Fetch invoice info if available
            $invoiceUrl = null;
            $invoicePdf = null;

            if (!empty($session->invoice)) {
                try {
                    if (!$stripe) {
                        $orgId = $metadata->organization_id ?? $agent->organization_id ?? null;
                        $org = $orgId ? Organization::find($orgId) : null;
                        $stripe = StripeResolverService::clientForOrganization($org);
                    }
                    $invoice = $stripe->invoices->retrieve($session->invoice);
                    $invoiceUrl = $invoice->hosted_invoice_url ?? null;
                    $invoicePdf = $invoice->invoice_pdf ?? null;
                } catch (\Exception $e) {
                    Log::error('Error retrieving invoice for session ' . $session->id . ': ' . $e->getMessage());
                }
            }

            // Update payment record with invoice links
            $meta = is_array($payment->meta)
                ? $payment->meta
                : (json_decode($payment->meta, true) ?? []);

            $meta = array_merge($meta, [
                'invoice_id' => $session->invoice ?? null,
                'invoice_url' => $invoiceUrl,
                'invoice_pdf' => $invoicePdf,
            ]);

            $payment->update([
                'status' => 'succeeded',
                'paid_at' => $payment->paid_at ?? now(),
                'meta' => $meta,
                'stripe_receipt_url' => $invoiceUrl ?? $payment->stripe_receipt_url,
            ]);

            // Sync with our internal Invoice record if present
            if ($invoiceRecord && !$invoiceRecord->isBlockedByCancellation() && $session->payment_status === "paid") {
                // Check if this payment was already processed (idempotency)
                // If the payment record already existed and was paid, we might have already updated the invoice
                $alreadyPaid = $payment->wasRecentlyCreated === false && $payment->status === 'succeeded' && $payment->paid_at !== null;
                
                if (!$alreadyPaid) {
                    $newPaid = (float)$invoiceRecord->paid_amount + $paidAmount;
                    $isFullyPaid = $newPaid >= (float)$invoiceRecord->total;
                    
                    $invoiceRecord->update([
                        'paid_amount' => $newPaid,
                        'status' => $isFullyPaid ? 'paid' : 'partially_paid',
                        'paid_at' => $isFullyPaid ? now() : $invoiceRecord->paid_at,
                    ]);

                    if ($isFullyPaid) {
                        \App\Models\Invoice::syncLinkedCancellationFeesOnPayment($invoiceRecord->fresh());
                    }
                }

                // Dispatch QuickBooks Sync
                \App\Jobs\SyncInvoiceToQuickBooks::dispatch($invoiceRecord->id);

                // Cascading sync: If one invoice is paid, others might be covered
                if ($invoiceRecord->order) {
                    \App\Models\Invoice::syncOrderStatus($invoiceRecord->order);
                }

                // Activate Matterport renewal if this invoice is for renewal
                \App\Http\Controllers\Api\InvoiceController::activateMatterportRenewalForInvoice($invoiceRecord, 'stripe');
            }

            //  Update related order and order services after successful payment

            if (!empty($metadata->order_id)) {
                $this->updateOrderAfterPayment(
                    $metadata->order_id,
                    $paidAmount ?? 0,
                    $metadata->payment_type ?? 'full',
                    $metadata->service_id ?? null,
                    $payment  // Pass payment record to extract creator info
                );
            }

            Log::info(' Checkout session finalized successfully', [
                'session_id' => $session->id,
                'invoice_url' => $invoiceUrl,
                'creator_name' => $metadata->creator_name ?? 'System',
            ]);
            return true;

        } catch (\Throwable $e) {
            Log::error(' Error in handleCheckoutSessionCompleted: ' . $e->getMessage(), [
                'session_id' => $session->id ?? null,
            ]);
            return false;
        }
    }

//  Update Order and OrderService tables after successful payment.
     public static function updateOrderAfterPayment($orderId, $amount, $paymentType, $serviceUuid = null, $payment = null)
    {
            try {
                Log::info(' updateOrderAfterPayment called', [
                    'order_id' => $orderId,
                    'amount' => $amount,
                    'payment_type' => $paymentType,
                    'service_uuid' => $serviceUuid,
                    'has_payment_object' => $payment ? true : false,
                ]);

                $reprocessOrder = null;
                $targetReprocessFileIds = null;

                $invoice = $payment?->invoice;
                if ($invoice?->isBlockedByCancellation()) {
                    Log::warning('Payment completed on a cancelled invoice and requires reconciliation', [
                        'invoice_id' => $invoice->id,
                        'payment_id' => $payment->id,
                    ]);
                    return;
                }
                if ($invoice?->isAppointmentFee()) {
                    return;
                }

                DB::transaction(function () use (&$reprocessOrder, &$targetReprocessFileIds, $orderId, $amount, $paymentType, $serviceUuid, $payment) {
                    $order = Order::where('id', intval($orderId))
                        ->first();

                    
                    if (!$order) {
                        Log::warning(' Order not found when updating after payment', ['order_id' => $orderId]);
                        return;
                    }

                    // Activate any pending Matterport renewals attached to paid invoices for this order
                    try {
                        $orderInvoices = \App\Models\Invoice::withoutGlobalScopes()->where('order_id', $order->id)->where('status', 'paid')->get();
                        foreach ($orderInvoices as $ordInv) {
                            \App\Http\Controllers\Api\InvoiceController::activateMatterportRenewalForInvoice($ordInv, 'stripe');
                        }
                    } catch (\Throwable $renErr) {
                        Log::warning('Failed to complete Matterport renewal in updateOrderAfterPayment: ' . $renErr->getMessage());
                    }

                    $isSplitOrder = (bool) $order->split_invoice && !empty($order->co_agents);
                    $allOrderServicesPaid = fn () => !$order->services()
                        ->where('payment_status', '!=', 'PAID')
                        ->exists();

                    if ($order->paid_amount >= $order->amount && (!$isSplitOrder || $allOrderServicesPaid())) {
                        Log::warning("Order {$order->id} already fully paid. Skipping amount update.");
                        if($order->payment_status !== 'PAID'){
                            $order->update(['payment_status' => 'PAID']);
                            Log::info(' Order payment status updated to PAID', ['order_id' => $order->id]);
                        }
                        \App\Models\Invoice::syncOrderInvoices($order);
                        \App\Models\Invoice::syncOrderStatus($order);
                        return;
                    }


                    $previousPaidAmount = (float) $order->paid_amount;
                    $newPaidAmount = $previousPaidAmount + (float) $amount;
                    
                    // Cap paid_amount at order total
                    if ($newPaidAmount > (float)$order->amount) {
                        $newPaidAmount = (float)$order->amount;
                    }

                    $order->update(['paid_amount' => $newPaidAmount]);
                    $order->refresh();

                    Log::info(' Order paid_amount updated', [
                        'order_id' => $order->id,
                        'previous_paid_amount' => $previousPaidAmount,
                        'added_amount' => $amount,
                        'new_paid_amount' => $newPaidAmount,
                        'order_total' => $order->amount,
                    ]);

                    // Check if order is now fully paid
                    $isOrderFullyPaid = $newPaidAmount >= (float)$order->amount
                        && (!$isSplitOrder || $allOrderServicesPaid());

                    if ($isOrderFullyPaid && $order->payment_status !== 'PAID') {
                        $order->update(['payment_status' => 'PAID']);
                        Log::info(' Order payment status updated to PAID', ['order_id' => $order->id]);
                    } elseif (!$isOrderFullyPaid && $newPaidAmount > 0 && $order->payment_status !== 'PARTIAL') {
                        $order->update(['payment_status' => 'PARTIAL']);
                        Log::info(' Order payment status updated to PARTIAL', ['order_id' => $order->id]);
                    }

                    // Handle Batch Payment for Ready Services (e.g. 3 of 5 completed services on the main invoice)
                    $paymentMetaArray = $payment
                        ? (is_array($payment->meta) ? $payment->meta : (json_decode($payment->meta, true) ?? []))
                        : [];
                    $batchServiceIdsMeta = $paymentMetaArray['metadata']['service_ids'] ?? '';
                    $batchOrderServiceIds = array_values(array_unique(array_filter(
                        array_map('intval', explode(',', (string) $batchServiceIdsMeta)),
                        fn ($id) => $id > 0
                    )));

                    if (!empty($batchOrderServiceIds)) {
                        $batchOrderServices = OrderService::where('order_id', $order->id)
                            ->whereIn('id', $batchOrderServiceIds)
                            ->get();
                        $payingAgentId = $invoice?->agent_id ?? $payment?->agent_id;

                        // Mark this paying agent's individual service invoices for the paid batch as 'paid'
                        // so both normal and split orders keep individual service invoices in sync.
                        $individualServiceInvoices = \App\Models\Invoice::withoutGlobalScopes()
                            ->where('order_id', $order->id)
                            ->whereNotIn('status', ['paid', 'void', 'refunded'])
                            ->when($payingAgentId, fn ($q) => $q->where('agent_id', $payingAgentId))
                            ->where(function ($q) {
                                $q->whereNull('notes')
                                  ->orWhere(function ($nq) {
                                      $nq->where('notes', 'not ilike', 'consolidated%')
                                         ->where('notes', 'not ilike', 'add-on service invoice%')
                                         ->where('notes', 'not ilike', '%main invoice%')
                                         ->where('notes', 'not ilike', 'upgrade for%');
                                  });
                            })
                            ->whereHas('items', function ($q) use ($batchOrderServiceIds) {
                                $q->whereIn('order_service_id', $batchOrderServiceIds)
                                  ->where('is_extra', false);
                            })
                            ->with('items')
                            ->get()
                            ->filter(function ($inv) use ($batchOrderServiceIds) {
                                if ($inv->isAppointmentFee()) {
                                    return false;
                                }
                                $distinctSvcIds = $inv->items
                                    ->where('is_extra', false)
                                    ->pluck('order_service_id')
                                    ->filter()
                                    ->map(fn ($id) => (int) $id)
                                    ->unique()
                                    ->values()
                                    ->all();
                                // Only auto-mark paid if ALL base services on this invoice are covered by this batch
                                return !empty($distinctSvcIds) && empty(array_diff($distinctSvcIds, $batchOrderServiceIds));
                            });

                        foreach ($individualServiceInvoices as $svcInv) {
                            $svcInv->update([
                                'paid_amount' => (float) $svcInv->total,
                                'status' => 'paid',
                                'paid_at' => $svcInv->paid_at ?? now(),
                            ]);
                        }

                        foreach ($batchOrderServices as $batchOs) {
                            $hasAnyInvoice = \App\Models\Invoice::withoutGlobalScopes()
                                ->where('order_id', $order->id)
                                ->whereNotIn('status', ['void', 'refunded'])
                                ->whereHas('items', fn ($q) => $q->where('order_service_id', $batchOs->id)->where('is_extra', false))
                                ->exists();

                            if ($hasAnyInvoice) {
                                \App\Models\Invoice::syncOrderServicePaymentStatus($order, $batchOs);
                            } elseif (!$isSplitOrder) {
                                $batchOs->update(['payment_status' => 'PAID']);
                            }
                        }

                        Log::info(' Reconciled batch ready_services payment', [
                            'order_id' => $order->id,
                            'order_service_ids' => $batchOrderServiceIds,
                            'marked_service_invoices' => $individualServiceInvoices->pluck('id')->all(),
                        ]);
                    }
                    // Handle Service/Partial Payment
                    elseif (($paymentType === 'service' || $paymentType === 'partial') && $serviceUuid) {
                        $query = OrderService::query();
                        if (is_numeric($serviceUuid)) {
                            $query->where('id', intval($serviceUuid));
                        } else {
                            $query->where('uuid', $serviceUuid);
                        }

                        $orderService = $query->where('order_id', $order->id)->first();
                        if ($orderService) {
                            \App\Models\Invoice::syncOrderServicePaymentStatus($order, $orderService);
                        }

                        Log::info(' Reconciled order service status against all agent invoices', [
                            'order_id' => $order->id,
                            'service_identifier' => $serviceUuid,
                            'payment_status' => $orderService?->fresh()->payment_status,
                        ]);
                    } 
                    // Handle Full Payment - only if actually fully paid or if specifically intended as full
                    elseif ($paymentType === 'full' && $isOrderFullyPaid) {
                        OrderService::where('order_id', $order->id)
                            ->update(['payment_status' => 'PAID']);
                        
                        Log::info(' All order services marked as PAID for full payment', [
                            'order_id' => $order->id,
                        ]);
                    }

                    // Always sync related invoices to reflect new paid_amount and status
                    \App\Models\Invoice::syncOrderInvoices($order);
                    \App\Models\Invoice::syncOrderStatus($order);

                    // Check if any feature sheets associated with this order are ready for printing
                    try {
                        $featureSheets = \App\Models\FeatureSheet::where('order_id', $order->uuid)->get();
                        foreach ($featureSheets as $fs) {
                            \App\Http\Controllers\Api\PrintRequestController::checkAndNotifyPrintReady($fs);
                        }
                    } catch (\Throwable $e) {
                        Log::warning('Failed to check print readiness after payment: ' . $e->getMessage());
                    }

                    // Identify photos that need to be reprocessed without watermarks now that payment is made
                    try {
                        $paidServiceIds = [];
                        if (!empty($batchOrderServiceIds)) {
                            $batchSvcIds = OrderService::where('order_id', $order->id)
                                ->whereIn('id', $batchOrderServiceIds)
                                ->pluck('service_id')
                                ->filter()
                                ->all();
                            $paidServiceIds = array_merge($paidServiceIds, $batchSvcIds);
                        }
                        if (($paymentType === 'service' || $paymentType === 'partial') && $serviceUuid) {
                            if (is_numeric($serviceUuid)) {
                                $os = OrderService::find(intval($serviceUuid));
                                $paidServiceIds[] = $os ? $os->service_id : intval($serviceUuid);
                            } else {
                                $svcId = OrderService::where('uuid', $serviceUuid)->value('service_id');
                                if ($svcId) {
                                    $paidServiceIds[] = $svcId;
                                }
                            }
                        }

                        $tourFilesQuery = \App\Models\TourFile::where('type', 'photo')
                            ->where('is_admin_approved', true)
                            ->where('is_hidden', false)
                            ->where(function ($q) {
                                $q->where('is_agent_approved', true)
                                  ->orWhere('is_complimentary', true);
                            })
                            ->whereHas('tour', function ($q) use ($order) {
                                $q->where('order_id', $order->id);
                            });

                        // If the entire order is not fully paid, only reprocess files for paid order services
                        if ($order->payment_status !== 'PAID') {
                            $orderPaidServices = $order->services()
                                ->where('payment_status', 'PAID')
                                ->pluck('service_id')
                                ->toArray();

                            $allPaidServiceIds = array_unique(array_filter(array_merge($paidServiceIds, $orderPaidServices)));

                            if (!empty($allPaidServiceIds)) {
                                $tourFilesQuery->whereIn('service_id', $allPaidServiceIds);
                            } else {
                                $tourFilesQuery->whereRaw('1 = 0');
                            }
                        }

                        $targetFileIds = $tourFilesQuery->pluck('id')->toArray();
                        if (!empty($targetFileIds)) {
                            $reprocessOrder = $order;
                            $targetReprocessFileIds = $targetFileIds;
                            // Mark immediately so UI sees is_processing as soon as transaction commits
                            \App\Models\TourFile::whereIn('id', $targetFileIds)->update(['is_processing' => true]);
                            Log::info('Marked photos as is_processing for post-payment reprocessing', [
                                'order_id' => $order->id,
                                'count' => count($targetFileIds),
                            ]);
                        }
                    } catch (\Throwable $e) {
                        Log::error('Failed to prepare photos for post-payment reprocessing', [
                            'order_id' => $order->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                    
                    // Activate any pending Matterport renewals attached to paid invoices for this order
                    try {
                        $orderInvoices = \App\Models\Invoice::where('order_id', $order->id)->where('status', 'paid')->get();
                        foreach ($orderInvoices as $ordInv) {
                            \App\Http\Controllers\Api\InvoiceController::activateMatterportRenewalForInvoice($ordInv, 'stripe');
                        }
                    } catch (\Throwable $renErr) {
                        Log::warning('Failed to complete Matterport renewal on webhook payment: ' . $renErr->getMessage());
                    }


                    // If payment object is provided from webhook, create notification with creator context
                    if ($payment) {
                        self::createWebhookPaymentNotification($payment, $order);
                    }
                });

                // Dispatch background image reprocessing after transaction commit
                if ($reprocessOrder && !empty($targetReprocessFileIds)) {
                    try {
                        \App\Services\MediaProcessingService::dispatchOrderReprocessing($reprocessOrder, true, $targetReprocessFileIds);
                        Log::info('Dispatched post-payment unwatermarked image reprocessing', [
                            'order_id' => $reprocessOrder->id,
                            'photo_count' => count($targetReprocessFileIds),
                        ]);
                    } catch (\Throwable $e) {
                        Log::error('Failed to dispatch post-payment image reprocessing', [
                            'order_id' => $reprocessOrder->id,
                            'error' => $e->getMessage(),
                        ]);
                    }
                }
            } catch (\Throwable $e) {
                Log::error(' Error updating order after payment: ' . $e->getMessage(), [
                    'order_id' => $orderId,
                    'trace' => $e->getTraceAsString(),
                ]);
            }
    }

    /**
     * Create payment notification from webhook or payment completion with creator context
     */
    public static function createWebhookPaymentNotification($payment, $order): void
    {
        try {
            $agent = Agent::find($payment->agent_id);
            if (!$agent) {
                Log::warning('Agent not found for webhook payment notification', ['payment_id' => $payment->id]);
                return;
            }

            // Extract creator information from payment metadata
            $paymentMeta = is_array($payment->meta) ? $payment->meta : (json_decode($payment->meta, true) ?? []);
            $sessionMetadata = $paymentMeta['metadata'] ?? [];
            
            $creatorUuid = $sessionMetadata['creator_uuid'] ?? $paymentMeta['creator_uuid'] ?? null;
            $creatorName = $sessionMetadata['creator_name'] ?? $paymentMeta['creator_name'] ?? 'System';
            $creatorEmail = $sessionMetadata['creator_email'] ?? $paymentMeta['creator_email'] ?? null;

            $agentName = trim($agent->first_name . ' ' . $agent->last_name);
            $orderNumber = $order->uuid ?? 'Unknown Order';
            
            // Load order with relations
            $order->load(['property', 'services.service']);
            $property = $order->property;
            
            // Build property address
            $propertyAddress = null;
            if ($property) {
                $addressParts = array_filter([
                    $property->suite,
                    $property->address,
                    $property->city,
                    $property->province,
                    $property->postal_code,
                    $property->country,
                ]);
                $propertyAddress = implode(', ', $addressParts);
            } elseif (!empty($order->property_address)) {
                $propertyAddress = $order->property_address;
            }
            
            // Build service details
            $serviceDetails = [];
            $serviceCount = 0;
            $serviceName = null;
            $isPartial = false;

            // Check for attached invoice
            $invoiceRecord = null;
            if ($payment->invoice_id) {
                $invoiceRecord = \App\Models\Invoice::with('items.orderService.service')->find($payment->invoice_id);
            }
            
            if ($payment->order_service_id) {
                $orderService = \App\Models\OrderService::with('service')
                    ->find($payment->order_service_id);
                if ($orderService) {
                    $serviceName = $orderService->service->name ?? 'Unknown Service';
                    $serviceDetails[] = [
                        'uuid' => $orderService->uuid,
                        'service_id' => $orderService->service_id,
                        'service_name' => $serviceName,
                        'amount' => number_format($orderService->amount, 2),
                    ];
                    $serviceCount = 1;
                    $isPartial = true;
                }
            } elseif ($invoiceRecord && $invoiceRecord->items->isNotEmpty()) {
                foreach ($invoiceRecord->items as $item) {
                    $sName = $item->orderService?->service?->name ?? $item->description;
                    if ($sName) {
                        $serviceDetails[] = [
                            'uuid' => $item->orderService?->uuid ?? $item->uuid,
                            'service_id' => $item->orderService?->service_id ?? null,
                            'service_name' => $sName,
                            'amount' => number_format($item->amount, 2),
                        ];
                    }
                }
                $serviceCount = count($serviceDetails);
                $orderServiceCount = $order->services ? $order->services->count() : 0;
                if ($orderServiceCount > 0 && $invoiceRecord->items->count() < $orderServiceCount) {
                    $isPartial = true;
                }
                if ($serviceCount === 1) {
                    $serviceName = $serviceDetails[0]['service_name'];
                }
            } else {
                foreach ($order->services as $orderService) {
                    $serviceDetails[] = [
                        'uuid' => $orderService->uuid,
                        'service_id' => $orderService->service_id,
                        'service_name' => $orderService->service->name ?? 'Unknown Service',
                        'amount' => number_format($orderService->amount, 2),
                    ];
                }
                $serviceCount = $order->services->count();
            }
            
            if ($payment->payment_type === 'partial' || $payment->payment_type === 'service') {
                $isPartial = true;
            }

            $paymentTypeText = $isPartial ? 'Partial (Service)' : 'Full Order';

            // Determine scope label
            if ($isPartial) {
                if ($serviceName) {
                    $paymentScope = "Service: {$serviceName}";
                } elseif (!empty($serviceDetails)) {
                    $paymentScope = "Services: " . implode(', ', array_column($serviceDetails, 'service_name'));
                } else {
                    $paymentScope = "Partial Service Payment";
                }
            } else {
                $paymentScope = "Full Order";
            }

            $invoiceNumber = $invoiceRecord ? ($invoiceRecord->invoice_number ?? ('INV-' . $invoiceRecord->id)) : ($payment->invoice_id ? ('INV-' . $payment->invoice_id) : null);

            // Compute tax-inclusive order financial summary from the order's active invoice(s)
            $nonVoidInvoices = \App\Models\Invoice::where('order_id', $order->id)
                ->whereNotIn('status', ['void', 'refunded'])
                ->get();

            $consolidatedInvoices = $nonVoidInvoices->filter(function ($inv) {
                return !str_starts_with($inv->notes ?? '', 'Service Invoice:');
            });

            $orderSubtotal = round((float) ($order->amount ?? 0), 2);
            $orderTax = 0.0;
            $orderTotal = 0.0;

            if ($consolidatedInvoices->isNotEmpty()) {
                $orderTotal = round((float) $consolidatedInvoices->sum('total'), 2);
                $orderTax = round((float) $consolidatedInvoices->sum('tax_amount'), 2);
                $invSub = round((float) $consolidatedInvoices->sum('subtotal'), 2);
                if ($invSub > 0) {
                    $orderSubtotal = $invSub;
                }
            } elseif ($nonVoidInvoices->isNotEmpty()) {
                $orderTotal = round((float) $nonVoidInvoices->sum('total'), 2);
                $orderTax = round((float) $nonVoidInvoices->sum('tax_amount'), 2);
                $invSub = round((float) $nonVoidInvoices->sum('subtotal'), 2);
                if ($invSub > 0) {
                    $orderSubtotal = $invSub;
                }
            } elseif ($invoiceRecord) {
                $orderTotal = round((float) ($invoiceRecord->total ?? 0), 2);
                $orderTax = round((float) ($invoiceRecord->tax_amount ?? 0), 2);
            }

            if ($orderTotal <= 0) {
                $orderTotal = $orderSubtotal > 0
                    ? $orderSubtotal
                    : round((float) ($order->services ? $order->services->sum('amount') : 0), 2);
            }

            $paidNow = round((float) ($payment->amount ?? 0), 2);
            $totalPaidToDate = round((float) \App\Models\AgentPayment::where('order_id', $order->id)
                ->where('status', 'succeeded')
                ->sum('amount'), 2);
            if ($totalPaidToDate < $paidNow) {
                $totalPaidToDate = $paidNow;
            }
            $remainingBalance = max(0, round($orderTotal - $totalPaidToDate, 2));
            $paymentSummary = [
                'subtotal' => $orderSubtotal,
                'tax_amount' => $orderTax,
                'order_total' => $orderTotal,
                'paid_this_transaction' => $paidNow,
                'total_paid_to_date' => $totalPaidToDate,
                'remaining_balance' => $remainingBalance,
                'payment_status_label' => $remainingBalance <= 0.009 ? 'Paid in Full' : 'Partial Payment',
                'currency' => strtoupper($payment->currency ?? 'CAD'),
            ];

            // Annotate each service with whether it was paid in this transaction, previously paid, or unpaid
            $paidNowOrderServiceIds = [];
            if ($payment->order_service_id) {
                $paidNowOrderServiceIds[] = (int) $payment->order_service_id;
            } elseif ($invoiceRecord && $invoiceRecord->items->isNotEmpty()) {
                foreach ($invoiceRecord->items as $item) {
                    if ($item->order_service_id) {
                        $paidNowOrderServiceIds[] = (int) $item->order_service_id;
                    }
                }
            }
            $isFullOrderPayment = !$isPartial && empty($paidNowOrderServiceIds);

            $previouslyPaidServiceIds = \App\Models\AgentPayment::where('order_id', $order->id)
                ->where('status', 'succeeded')
                ->where('id', '!=', $payment->id)
                ->whereNotNull('order_service_id')
                ->pluck('order_service_id')
                ->map(fn ($id) => (int) $id)
                ->all();

            $annotatedServices = [];
            if ($order->services && $order->services->isNotEmpty()) {
                $order->services->loadMissing('option');
                foreach ($order->services as $os) {
                    $sName = $os->service->name ?? 'Service';
                    $amt = (float) ($os->amount ?? 0);
                    $isDiscount = $amt < 0 || stripos($sName, 'coupon') !== false || stripos($sName, 'discount') !== false;
                    $paidNowFlag = $isFullOrderPayment || in_array((int) $os->id, $paidNowOrderServiceIds, true);
                    $prevPaidFlag = !$paidNowFlag && ($remainingBalance <= 0.009 || in_array((int) $os->id, $previouslyPaidServiceIds, true) || ($os->payment_status ?? '') === 'PAID');

                    $servicePayStatus = $isDiscount
                        ? 'discount'
                        : ($paidNowFlag ? 'paid_now' : ($prevPaidFlag ? 'previously_paid' : 'unpaid'));

                    $annotatedServices[] = [
                        'uuid' => $os->uuid,
                        'service_id' => $os->service_id,
                        'service_name' => $sName,
                        'option_title' => $os->option->title ?? null,
                        'amount' => number_format($amt, 2, '.', ''),
                        'is_paid_in_this_payment' => $paidNowFlag && !$isDiscount,
                        'service_payment_status' => $servicePayStatus,
                        'is_discount' => $isDiscount,
                    ];
                }
            } else {
                foreach ($serviceDetails as $sd) {
                    $amt = (float) ($sd['amount'] ?? 0);
                    $sName = $sd['service_name'] ?? 'Service';
                    $isDiscount = $amt < 0 || stripos($sName, 'coupon') !== false || stripos($sName, 'discount') !== false;
                    $annotatedServices[] = array_merge($sd, [
                        'is_paid_in_this_payment' => !$isDiscount,
                        'service_payment_status' => $isDiscount ? 'discount' : 'paid_now',
                        'is_discount' => $isDiscount,
                    ]);
                }
            }
            $serviceDetails = $annotatedServices;

            $paidByAdmin = !empty($paymentMeta['paid_by_admin']);
            if (!$paidByAdmin && !empty($creatorName) && $creatorName !== 'System') {
                if (strtolower(trim($creatorName)) !== strtolower(trim($agentName))) {
                    $paidByAdmin = true;
                }
            }

            // Create structured diff for notification
            $diff = [
                'payment_details' => [
                    'before' => null,
                    'after' => [
                        'agent_name' => $agentName,
                        'order_uuid' => $orderNumber,
                        'amount' => number_format($payment->amount, 2),
                        'currency' => strtoupper($payment->currency),
                        'payment_type' => $paymentTypeText,
                        'payment_scope' => $paymentScope,
                        'payment_method' => ucfirst($payment->payment_method),
                        'service_count' => $serviceCount,
                        'status' => 'Payment Received',
                        'timestamp' => $payment->paid_at ? $payment->paid_at->format('Y-m-d H:i:s') : now()->format('Y-m-d H:i:s'),
                        'receipt_url' => $payment->stripe_receipt_url,
                    ],
                ],
                'metadata' => [
                    'agent_uuid' => $agent->uuid,
                    'agent_email' => $agent->email,
                    'agent_payment_id' => $payment->id,
                    'agent_payment_uuid' => $payment->uuid,
                    'order_id' => $order->id,
                    'order_uuid' => $orderNumber,
                    'order_service_id' => $payment->order_service_id,
                    'stripe_payment_intent_id' => $payment->stripe_payment_intent_id,
                    'stripe_session_id' => $payment->stripe_session_id,
                    'payment_id' => $payment->id,
                    'is_quickbooks_synced' => !empty($payment->quickbooks_invoice_id),
                    'quickbooks_invoice_id' => $payment->quickbooks_invoice_id,
                    'invoice_id' => $invoiceRecord?->id ?? $payment->invoice_id,
                    'invoice_uuid' => $invoiceRecord?->uuid,
                    'invoice_number' => $invoiceNumber,
                    'services' => $serviceDetails,
                    'payment_scope' => $paymentScope,
                    'service_name' => $serviceName,
                    'is_partial' => $isPartial,
                    'paid_by_admin' => $paidByAdmin,
                    'creator_uuid' => $creatorUuid,
                    'creator_name' => $creatorName,
                    'creator_email' => $creatorEmail,
                ],
            ];

            // 1. Notify via NotificationService (with idempotency guard to prevent duplicates)
            if (empty($paymentMeta['notification_sent_at'])) {
                \App\Services\NotificationService::notifyPaymentEvent(
                    'agent_payment_success',
                    $order,
                    $diff,
                    [
                        'recipient_type' => 'admin',
                        'agent_uuid' => $agent->uuid,
                        'agent_name' => $agentName,
                        'agent_email' => $agent->email,
                        'payment_type' => 'agent_to_admin',
                        'agent_payment_id' => $payment->id,
                        'agent_payment_uuid' => $payment->uuid,
                        'property_address' => $propertyAddress,
                        'service_details' => $serviceDetails,
                        'payment_summary' => $paymentSummary,
                        'payment_scope' => $paymentScope,
                        'service_name' => $serviceName,
                        'invoice_id' => $invoiceRecord?->id ?? $payment->invoice_id,
                        'invoice_uuid' => $invoiceRecord?->uuid,
                        'invoice_number' => $invoiceNumber,
                        'is_partial' => $isPartial,
                        'paid_by_admin' => $paidByAdmin,
                        'creator_uuid' => $creatorUuid,
                        'creator_name' => $creatorName,
                        'creator_email' => $creatorEmail,
                    ]
                );

                $paymentMeta['notification_sent_at'] = now()->toISOString();
                $payment->update(['meta' => $paymentMeta]);

                Log::info('Agent payment in-portal notification created successfully', [
                    'agent_uuid' => $agent->uuid,
                    'order_uuid' => $orderNumber,
                    'payment_id' => $payment->id,
                    'creator_name' => $creatorName,
                    'scope' => $paymentScope,
                ]);
            } else {
                Log::info('In-portal notification already sent for payment, skipping duplicate', [
                    'payment_id' => $payment->id,
                ]);
            }

            // 2. Dispatch email notification to both agent and admins via EmailDispatchService
            try {
                app(\App\Services\EmailDispatchService::class)->dispatch('agent_payment_received', $payment);
            } catch (\Throwable $emailError) {
                Log::error('Failed to dispatch agent_payment_received email', [
                    'payment_id' => $payment->id,
                    'error' => $emailError->getMessage(),
                ]);
            }

        } catch (\Exception $e) {
            Log::error('Failed to create webhook payment notification', [
                'payment_id' => $payment->id,
                'error' => $e->getMessage(),
            ]);
        }
    }

    }


