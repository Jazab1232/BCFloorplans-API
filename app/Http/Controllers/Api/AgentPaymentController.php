<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Stripe\StripeClient;
use Stripe\Invoice;
use Illuminate\Support\Str;
use Exception;
use Illuminate\Support\Facades\Log;
use App\Models\AgentPayment;
use App\Models\Agent;
use App\Models\Order;
use App\Models\OrderService;
use App\Models\Organization;
use App\Models\Service;
use Illuminate\Support\Facades\DB;
use App\Http\Controllers\Api\StripeAgentWebhookController;
use App\Exceptions\OrganizationStripeNotConfiguredException;
use App\Services\StripeResolverService;
class AgentPaymentController extends Controller
{
    public function createCheckoutSession(Request $request)
    {   
        $request->validate([
            'agent_uuid' => 'required|string',
            'amount' => 'required|numeric|min:0.5',
            'currency' => 'required|string',
            'order_id' => 'required|exists:orders,id',
            'description' => 'nullable|string',
            'service_id' => 'nullable|exists:order_services,uuid',
            'service_uuids' => 'nullable|array',
            'service_uuids.*' => 'string|exists:order_services,uuid',
            'invoice_uuid' => 'nullable|exists:invoices,uuid',
            'payment_type' => 'nullable|string|in:full,service,ready_services',
            'payment_mode' => 'nullable|string|in:on_behalf,self', // Split invoice: on_behalf = co-agent money, self = agent money
            'payer_uuid' => 'nullable|string', // The agent or admin actually making the payment
            'url' => 'nullable|string'
        ]);

        return DB::transaction(fn () => $this->createCheckoutForLockedOrder($request));
    }

    private function createCheckoutForLockedOrder(Request $request)
    {
        $order = Order::with('services')->lockForUpdate()->find($request->order_id);
        if (!$order) {
            return response()->json(['success' => false, 'message' => 'This order cannot be paid.'], 422);
        }

        $amount = number_format((float)$request->amount, 2, '.', '');
        $currency = $request->currency ?? 'usd';
        $serviceId = $request->service_id;
        $requestedServiceUuids = array_values(array_unique(array_filter($request->input('service_uuids', []))));
        $invoiceUuid = $request->invoice_uuid;
        $paymentType = $request->payment_type ?? 'full';
        $paymentMode = $request->payment_mode; // null for non-split, 'on_behalf' or 'self' for split
        $payerUuid = $request->payer_uuid; // Who is actually paying
        $url = $request->url;
        $batchOrderServiceIds = [];
        $remainingBalance = null;

        // If an invoice is associated, ensure we never charge more than the remaining unpaid balance
        if ($invoiceUuid) {
            $invoiceRecord = \App\Models\Invoice::withoutGlobalScopes()
                ->with('items.orderService')
                ->where('uuid', $invoiceUuid)->first();
            if (!$invoiceRecord || (int) $invoiceRecord->order_id !== (int) $request->order_id || $invoiceRecord->isBlockedByCancellation()) {
                return response()->json(['success' => false, 'message' => 'This invoice cannot be paid.'], 422);
            }
            if ($invoiceRecord) {
                $invTotal = (float)$invoiceRecord->total;
                $invPaid = (float)$invoiceRecord->paid_amount;
                $invRefunded = (float)($invoiceRecord->refunded_amount ?? 0);
                $netPaid = max(0, $invPaid - $invRefunded);

                // Deduct any sibling service invoices that were refunded so refunded services are not re-charged
                $refundedServiceIds = $invoiceRecord->items()
                    ->whereHas('orderService', fn($q) => $q->where('payment_status', 'REFUNDED'))
                    ->pluck('order_service_id')
                    ->filter()
                    ->unique()
                    ->toArray();

                $refundedSiblingAmount = 0.0;
                if (!empty($refundedServiceIds) && $invRefunded <= 0) {
                    $refundedSiblingAmount = (float) \App\Models\Invoice::withoutGlobalScopes()
                        ->where('order_id', $invoiceRecord->order_id)
                        ->where('id', '!=', $invoiceRecord->id)
                        ->where('status', 'refunded')
                        ->whereHas('items', fn($q) => $q->whereIn('order_service_id', $refundedServiceIds))
                        ->sum('refunded_amount');
                }

                $effectiveInvTotal = max(0, round($invTotal - $refundedSiblingAmount, 2));
                $remainingBalance = max(0, round($effectiveInvTotal - $netPaid, 2));

                if (in_array(strtolower($invoiceRecord->status), ['paid', 'refunded', 'partially_refunded', 'partial_refunded']) || ($invTotal > 0 && $remainingBalance <= 0)) {
                    return response()->json([
                        'success' => false,
                        'message' => 'This invoice cannot be paid.',
                    ], 400);
                }

                // If paying the full invoice or if requested amount exceeds remaining balance, cap to remaining balance
                if ($paymentType === 'full' || (float)$amount > $remainingBalance) {
                    $amount = number_format($remainingBalance, 2, '.', '');
                }
            }
        }

        // BYO Stripe: resolve the organization from the order so we use the correct Stripe account
        if (!$invoiceUuid && $order->order_status === 'Cancelled') {
            return response()->json(['success' => false, 'message' => 'This order cannot be paid.'], 422);
        }
        if ($serviceId && (!$invoiceUuid || !$invoiceRecord->isAppointmentFee())) {
            $service = $order->services->firstWhere('uuid', $serviceId);
            if (!$service || in_array(strtolower((string) $service->status), ['cancelled', 'canceled'], true)) {
                return response()->json(['success' => false, 'message' => 'This service cannot be paid.'], 422);
            }
        }
        $authenticatedUser = auth()->user();

        // Enforce media readiness and agent media selection before allowing Agent payment
        $isAgentPayer = $authenticatedUser instanceof \App\Models\Agent
            || $authenticatedUser instanceof \App\Models\SubAccount
            || $paymentMode === 'self';

        // Enforce pending Late Cancellation Fee gate:
        // Agents cannot pay other invoices until all unpaid Late Cancellation Fee invoices are paid
        // (or unless paying a consolidated invoice that already contains those linked fee line items).
        if ($isAgentPayer && $order->agent_id && (!isset($invoiceRecord) || !$invoiceRecord->isAppointmentFee())) {
            $pendingFeeInvoices = \App\Models\Invoice::withoutGlobalScopes()
                ->with(['items.orderService.service', 'order', 'agent'])
                ->where('agent_id', $order->agent_id)
                ->where('notes', 'like', 'Late Cancellation Fee%')
                ->whereIn('status', ['issued', 'partially_paid'])
                ->whereColumn('paid_amount', '<', 'total')
                ->get();

            if ($pendingFeeInvoices->isNotEmpty()) {
                $coveredFeeIds = [];
                if (isset($invoiceRecord) && $invoiceRecord) {
                    $coveredFeeIds = $invoiceRecord->items
                        ->filter(fn ($it) => is_array($it->meta) && !empty($it->meta['linked_fee_invoice_id']))
                        ->map(fn ($it) => (int) $it->meta['linked_fee_invoice_id'])
                        ->all();
                }

                $uncoveredFees = $pendingFeeInvoices->reject(
                    fn ($feeInv) => in_array((int) $feeInv->id, $coveredFeeIds, true)
                );

                if ($uncoveredFees->isNotEmpty()) {
                    return response()->json([
                        'success' => false,
                        'code' => 'PENDING_CANCELLATION_FEE',
                        'message' => 'Please pay your pending cancellation fee before paying other invoices.',
                        'pending_fee_invoices' => $uncoveredFees->map(function ($feeInv) {
                            $firstItem = $feeInv->items->first();
                            $serviceName = $firstItem?->orderService?->custom
                                ?: $firstItem?->orderService?->service?->name
                                ?: null;
                            if (!$serviceName && !empty($firstItem?->description)) {
                                if (preg_match('/Late Cancellation Fee\s*-\s*([^(]+)/i', $firstItem->description, $m)) {
                                    $serviceName = trim($m[1]);
                                }
                            }
                            $cancelledAt = $feeInv->order?->cancelled_at
                                ?? $feeInv->issued_at
                                ?? $feeInv->created_at;

                            return [
                                'uuid' => $feeInv->uuid,
                                'invoice_number' => $feeInv->invoice_number,
                                'order_id' => $feeInv->order_id,
                                'order_uuid' => $feeInv->order?->uuid,
                                'agent_uuid' => $feeInv->agent?->uuid,
                                'service_name' => $serviceName,
                                'description' => $firstItem?->description,
                                'cancelled_at' => $cancelledAt?->toIso8601String(),
                                'currency' => strtolower($feeInv->currency ?: 'cad'),
                                'total' => (float) $feeInv->total,
                                'paid_amount' => (float) $feeInv->paid_amount,
                                'remaining' => round(max(0.0, (float) $feeInv->total - (float) $feeInv->paid_amount), 2),
                            ];
                        })->values()->all(),
                    ], 422);
                }
            }
        }

        if ($isAgentPayer && (!$invoiceUuid || !$invoiceRecord->isAppointmentFee())) {
            $tour = $order->tours()->first() ?? \App\Models\Tour::where('order_id', $order->id)->first();
            $invoiceOrderServiceIds = isset($invoiceRecord) && $invoiceRecord
                ? $invoiceRecord->items()->pluck('order_service_id')->filter()->unique()->values()->toArray()
                : [];

            if ($paymentType === 'service' && $serviceId) {
                $targetOrderServices = $order->services->where('uuid', $serviceId);
            } elseif ($paymentType === 'ready_services') {
                $candidateServices = !empty($invoiceOrderServiceIds)
                    ? $order->services->whereIn('id', $invoiceOrderServiceIds)
                    : $order->services;

                if (!empty($requestedServiceUuids)) {
                    $candidateServices = $candidateServices->whereIn('uuid', $requestedServiceUuids);
                }

                $isSplitInvoice = isset($invoiceRecord) && $invoiceRecord && (
                    (bool) $order->split_invoice
                    || !empty($invoiceRecord->split_details['splits'])
                    || in_array($invoiceRecord->agent_type, ['co-agent', 'co_agent'], true)
                );

                $alreadyPaidIdsForAgent = [];
                if ($isSplitInvoice && isset($invoiceRecord) && $invoiceRecord->agent_id) {
                    $alreadyPaidIdsForAgent = \App\Models\InvoiceItem::where('is_extra', false)
                        ->whereNotNull('order_service_id')
                        ->whereHas('invoice', function ($q) use ($invoiceRecord) {
                            $q->where('order_id', $invoiceRecord->order_id)
                                ->where('agent_id', $invoiceRecord->agent_id)
                                ->where('status', 'paid');
                        })
                        ->pluck('order_service_id')
                        ->map(fn ($id) => (int) $id)
                        ->all();
                }

                $targetOrderServices = $candidateServices->filter(function ($os) use ($isSplitInvoice, $alreadyPaidIdsForAgent) {
                    $status = strtolower((string) ($os->status ?? ''));
                    if (in_array($status, ['cancelled', 'canceled'], true)) {
                        return false;
                    }
                    $payStatus = strtoupper((string) ($os->payment_status ?? ''));
                    if ($payStatus === 'REFUNDED') {
                        return false;
                    }
                    if ($isSplitInvoice) {
                        return !in_array((int) $os->id, $alreadyPaidIdsForAgent, true);
                    }
                    return $payStatus !== 'PAID';
                });

                if ($targetOrderServices->isEmpty()) {
                    return response()->json([
                        'success' => false,
                        'message' => 'No ready unpaid services are available to pay right now.',
                        'code' => 'NO_READY_SERVICES',
                    ], 422);
                }
            } elseif (!empty($invoiceOrderServiceIds)) {
                $targetOrderServices = $order->services->whereIn('id', $invoiceOrderServiceIds);
            } else {
                $targetOrderServices = $order->services->filter(function ($os) {
                    $payStatus = strtoupper((string) ($os->payment_status ?? ''));
                    $status = strtolower((string) ($os->status ?? ''));
                    return !in_array($payStatus, ['PAID', 'REFUNDED'], true)
                        && !in_array($status, ['cancelled', 'canceled'], true);
                });
            }

            $order->loadMissing('services.service');
            foreach ($targetOrderServices as $os) {
                // Sheet / print services (flyer, tabloid, design_and_print) can be paid before media is uploaded or a sheet is created
                $svcType = strtolower((string) ($os->service?->type ?? ''));
                if (in_array($svcType, ['flyer', 'tabloid', 'design_and_print'], true)) {
                    continue;
                }

                $serviceFilesExist = $tour
                    ? \App\Models\TourFile::where('tour_id', $tour->id)
                        ->where('service_id', $os->service_id)
                        ->where('is_hidden', false)
                        ->exists()
                    : false;

                if ($serviceFilesExist) {
                    if (!$os->is_completed) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Media for this service is not ready yet. Please wait until it is sent to you.',
                            'code' => 'SERVICE_NOT_READY',
                            'service_uuid' => $os->uuid,
                        ], 422);
                    }

                    $hasSelectedMedia = \App\Models\TourFile::where('tour_id', $tour->id)
                        ->where('service_id', $os->service_id)
                        ->where('is_hidden', false)
                        ->where('is_admin_approved', true)
                        ->where(function ($q) {
                            $q->where('is_agent_approved', true)
                              ->orWhere('is_complimentary', true);
                        })
                        ->exists();

                    if (!$hasSelectedMedia) {
                        return response()->json([
                            'success' => false,
                            'message' => 'Please select your media before proceeding to payment.',
                            'code' => 'MEDIA_NOT_SELECTED',
                            'service_uuid' => $os->uuid,
                        ], 422);
                    }
                }
            }
        }

        // Batch payment for ready/completed services against the main invoice:
        // compute the exact server-side total (items + taxes + any per-service discounts)
        // and store compact numeric order_service IDs in Stripe metadata.
        $checkoutDescription = $request->description ?? 'Agent Payment';
        if ($paymentType === 'ready_services') {
            if (!isset($invoiceRecord) || !$invoiceRecord) {
                return response()->json([
                    'success' => false,
                    'message' => 'An invoice is required to pay ready services together.',
                    'code' => 'INVOICE_REQUIRED',
                ], 422);
            }

            $invoiceOrderServiceIds = $invoiceRecord->items
                ->pluck('order_service_id')
                ->filter()
                ->map(fn ($id) => (int) $id)
                ->unique()
                ->values()
                ->all();

            $isSplitBatchInvoice = (bool) $order->split_invoice
                || !empty($invoiceRecord->split_details['splits'])
                || in_array($invoiceRecord->agent_type, ['co-agent', 'co_agent'], true);

            $alreadyPaidIdsForBatchAgent = [];
            if ($isSplitBatchInvoice && $invoiceRecord->agent_id) {
                $alreadyPaidIdsForBatchAgent = \App\Models\InvoiceItem::where('is_extra', false)
                    ->whereNotNull('order_service_id')
                    ->whereHas('invoice', function ($q) use ($invoiceRecord) {
                        $q->where('order_id', $invoiceRecord->order_id)
                            ->where('agent_id', $invoiceRecord->agent_id)
                            ->where('status', 'paid');
                    })
                    ->pluck('order_service_id')
                    ->map(fn ($id) => (int) $id)
                    ->all();
            }

            $unpaidInvoiceServices = $order->services
                ->when(!empty($invoiceOrderServiceIds), fn ($c) => $c->whereIn('id', $invoiceOrderServiceIds))
                ->filter(function ($os) use ($isSplitBatchInvoice, $alreadyPaidIdsForBatchAgent) {
                    $status = strtolower((string) ($os->status ?? ''));
                    if (in_array($status, ['cancelled', 'canceled'], true)) {
                        return false;
                    }
                    $payStatus = strtoupper((string) ($os->payment_status ?? ''));
                    if ($payStatus === 'REFUNDED') {
                        return false;
                    }
                    if ($isSplitBatchInvoice) {
                        return !in_array((int) $os->id, $alreadyPaidIdsForBatchAgent, true);
                    }
                    return $payStatus !== 'PAID';
                });

            $batchOrderServices = !empty($requestedServiceUuids)
                ? $unpaidInvoiceServices->whereIn('uuid', $requestedServiceUuids)
                : $unpaidInvoiceServices;

            if ($batchOrderServices->isEmpty()) {
                return response()->json([
                    'success' => false,
                    'message' => 'No ready unpaid services are available to pay right now.',
                    'code' => 'NO_READY_SERVICES',
                ], 422);
            }

            $batchOrderServiceIds = $batchOrderServices->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $allUnpaidServiceIds = $unpaidInvoiceServices->pluck('id')->map(fn ($id) => (int) $id)->values()->all();
            $coversAllRemaining = empty(array_diff($allUnpaidServiceIds, $batchOrderServiceIds));

            if ($coversAllRemaining && $remainingBalance !== null) {
                $batchTotal = (float) $remainingBalance;
            } else {
                // First, prefer the paying agent's individual service invoices for these services.
                // Each individual service invoice already includes that service's winning discount
                // (coupon, package, or agent discount) and exact GST/PST/HST taxes so the batch
                // payment always matches the sum of individual invoices to the penny.
                $individualInvoices = \App\Models\Invoice::withoutGlobalScopes()
                    ->where('order_id', $order->id)
                    ->where('id', '!=', $invoiceRecord->id)
                    ->whereNotIn('status', ['void', 'refunded', 'paid'])
                    ->when($invoiceRecord->agent_id, fn ($q) => $q->where('agent_id', $invoiceRecord->agent_id))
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
                        return count($distinctSvcIds) === 1 && in_array($distinctSvcIds[0], $batchOrderServiceIds, true);
                    });

                $coveredByIndividual = $individualInvoices
                    ->flatMap(fn ($inv) => $inv->items->where('is_extra', false)->pluck('order_service_id'))
                    ->filter()
                    ->map(fn ($id) => (int) $id)
                    ->unique()
                    ->values()
                    ->all();

                if (!empty($batchOrderServiceIds) && empty(array_diff($batchOrderServiceIds, $coveredByIndividual))) {
                    $batchTotal = round($individualInvoices->sum(function ($inv) {
                        $invTotal = (float) $inv->total;
                        $invPaid = (float) $inv->paid_amount;
                        $invRefunded = (float) ($inv->refunded_amount ?? 0);
                        $netPaid = max(0.0, $invPaid - $invRefunded);
                        return max(0.0, round($invTotal - $netPaid, 2));
                    }), 2);
                } else {
                    // Fallback: calculate from main invoice line items and proportionally allocate
                    // any global discount lines (where order_service_id is null and amount < 0).
                    $province = $order->property?->province ?? $invoiceRecord->agent?->headquarter_province ?? 'BC';
                    $batchSubtotal = 0.0;
                    $batchTax = 0.0;
                    $totalPositiveServiceSubtotal = 0.0;
                    $totalGlobalDiscount = 0.0;

                    foreach ($invoiceRecord->items as $item) {
                        $itemAmount = (float) $item->amount;
                        if ($itemAmount > 0 && $item->order_service_id) {
                            $totalPositiveServiceSubtotal += $itemAmount;
                        } elseif ($itemAmount < 0 && !$item->order_service_id) {
                            $totalGlobalDiscount += $itemAmount; // negative
                        }

                        if (!$item->order_service_id || !in_array((int) $item->order_service_id, $batchOrderServiceIds, true)) {
                            continue;
                        }
                        $batchSubtotal += $itemAmount;

                        $itemTax = (float) ($item->tax_amount ?? 0);
                        if ($itemTax == 0.0 && $itemAmount != 0.0) {
                            $taxCalc = \App\Http\Controllers\Api\InvoiceController::calculateLineItemTax(
                                $province,
                                $itemAmount,
                                $item->gst_enabled ?? true,
                                $item->pst_enabled ?? false
                            );
                            $itemTax = (float) $taxCalc['total_tax_amount'];
                        }
                        $batchTax += $itemTax;
                    }

                    if ($totalPositiveServiceSubtotal > 0 && $totalGlobalDiscount < 0 && $batchSubtotal > 0) {
                        $discountRatio = $batchSubtotal / $totalPositiveServiceSubtotal;
                        $allocatedDiscount = round($totalGlobalDiscount * $discountRatio, 2);
                        $taxScale = ($batchSubtotal + $allocatedDiscount) / $batchSubtotal;
                        $batchSubtotal = round($batchSubtotal + $allocatedDiscount, 2);
                        $batchTax = round($batchTax * $taxScale, 2);
                    }

                    $batchTotal = round($batchSubtotal + $batchTax, 2);
                }

                if ($remainingBalance !== null && $batchTotal > (float) $remainingBalance) {
                    $batchTotal = (float) $remainingBalance;
                }
            }

            if ($batchTotal < 0.5) {
                return response()->json([
                    'success' => false,
                    'message' => 'Calculated payment amount for the selected ready services is below the minimum charge.',
                    'code' => 'INVALID_BATCH_AMOUNT',
                ], 422);
            }

            $amount = number_format($batchTotal, 2, '.', '');
            if (!$request->filled('description')) {
                $count = count($batchOrderServiceIds);
                $invNum = $invoiceRecord->invoice_number ?: $invoiceRecord->id;
                $checkoutDescription = "Payment for {$count} ready service" . ($count === 1 ? '' : 's') . " (Invoice #{$invNum})";
            }
        }

        $organization = $order ? Organization::find($order->organization_id) : null;
        if (!StripeResolverService::isUsingOwnStripe($organization)) {
            return (new OrganizationStripeNotConfiguredException())->render($request);
        }
        $stripe = StripeResolverService::clientForOrganization($organization);
        
        try {
            $creatorUuid = $authenticatedUser ? $authenticatedUser->uuid : null;
            $creatorName = $authenticatedUser 
                ? trim($authenticatedUser->first_name . ' ' . $authenticatedUser->last_name) 
                : 'System';
            $creatorEmail = $authenticatedUser ? $authenticatedUser->email : null;

            $metadata = [
                'agent_uuid' => $request->agent_uuid,
                'organization_id' => $organization ? (string) $organization->id : '',
                'order_id' => $request->order_id ?? '',
                'invoice_uuid' => $invoiceUuid,
                'amount' => $amount,
                'currency' => $currency,
                'payment_type' => $paymentType,
                'payment_mode' => $paymentMode ?? '',
                'payer_uuid' => $payerUuid ?? $creatorUuid ?? '',
                'creator_uuid' => $creatorUuid,
                'creator_name' => $creatorName,
                'creator_email' => $creatorEmail,
            ];

            if (isset($invoiceRecord) && $invoiceRecord) {
                $metadata['invoice_number'] = (string) ($invoiceRecord->invoice_number ?? '');
                $metadata['subtotal'] = (string) ($invoiceRecord->subtotal ?? '');
                $metadata['tax_amount'] = (string) ($invoiceRecord->tax_amount ?? '');
            }

            if ($paymentType === 'service' && $serviceId) {
                $metadata['service_id'] = $serviceId;
            } elseif ($paymentType === 'ready_services' && !empty($batchOrderServiceIds)) {
                $metadata['service_ids'] = implode(',', $batchOrderServiceIds);
            }


            $baseUrl = env('FRONTEND_URL', 'http://localhost:3000');
            
            // If $url is already absolute (starts with http), use it as is.
            // Otherwise, treat it as relative and prepend the base URL.
            if (!empty($url) && (preg_match('~^https?://~i', $url))) {
                $fullUrl = $url;
            } else {
                $path = !empty($url) ? '/' . ltrim($url, '/') : '/dashboard/thank-you';
                $fullUrl = rtrim($baseUrl, '/') . $path;
            }

            // Recalculate connector based on the final fullUrl
            $connector = str_contains($fullUrl, '?') ? '&' : '?';
            $successUrl = $fullUrl . "{$connector}session_id={CHECKOUT_SESSION_ID}";
            $cancelUrl = $fullUrl;

            $session = $stripe->checkout->sessions->create([
                'payment_method_types' => ['card'],
                'line_items' => [[
                    'price_data' => [
                        'currency' => $currency,
                        'product_data' => [
                            'name' => $checkoutDescription,
                        ],
                        'unit_amount' => intval(round((float)$amount * 100)),
                    ],
                    'quantity' => 1,
                ]],
                'mode' => 'payment',
                'success_url' => $successUrl,
                'cancel_url' => $cancelUrl,
                'invoice_creation' => ['enabled' => true ],
                'metadata' => $metadata, // Updated metadata with new variables
                'payment_intent_data' => [
                'metadata' => $metadata],
            ]);

          
            return response()->json([
                'success' => true,
                'url' => $session->url,
            ]);

        } catch (Exception $e) {
            Log::error('Stripe Checkout create error: ' . $e->getMessage());

            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    // public function getSessionDetails(Request $request)
    //     {
    //         $id = $request->query('session_id');

    //         if (!$id) {
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Missing Stripe session ID.',
    //             ], 400);
    //         }

    //         try {
    //             Log::info("Stripe Session ID (from query): " . $id);

    //             $stripe = new StripeClient(config('services.stripe.secret'));
    //             $session = $stripe->checkout->sessions->retrieve($id);
    //             Log::info("Stripe Session Data: " . json_encode($session));

    //             $paymentIntent = $session->payment_intent
    //                 ? $stripe->paymentIntents->retrieve($session->payment_intent)
    //                 : null;

    //             $metadata = $session->metadata ?? [];
    //             $status = $session->payment_status ?? 'pending';
    //             $amount = ($session->amount_total ?? 0) / 100;
    //             $currency = strtolower($session->currency ?? 'usd');
    //             $agentUuid = $metadata['agent_uuid'] ?? null;
    //             $orderId = $metadata['order_id'] ?? null;
    //             $serviceId = $metadata['service_id'] ?? null;
    //             $paymentType = $metadata['payment_type'] ?? 'full';

    //             // Resolve references
    //             $agentId = $agentUuid ? Agent::where('uuid', $agentUuid)->value('id') : null;
    //             $orderServiceId = $serviceId ? OrderService::where('uuid', $serviceId)->value('id') : null;
    //             $resolvedOrderId = is_numeric($orderId)
    //                 ? (int) $orderId
    //                 : Order::where('uuid', $orderId)->value('id');

    //             //  Check if this session already marked as paid before
    //             $existingPayment = AgentPayment::where('stripe_session_id', $session->id)
    //                 ->whereNotNull('paid_at')
    //                 ->first();

    //             if ($existingPayment) {
    //                 Log::info('Payment already processed for session: ' . $session->id);
    //                 return response()->json([
    //                     'success' => true,
    //                     'message' => 'Payment already processed.',
    //                     'data' => [
    //                         'payment_id' => $existingPayment->id,
    //                         'status' => $existingPayment->status,
    //                         'amount' => $existingPayment->amount,
    //                         'currency' => $existingPayment->currency,
    //                         'agent_id' => $existingPayment->agent_id,
    //                         'order_id' => $existingPayment->order_id,
    //                     ],
    //                 ]);
    //             }

    //             // Create or update payment record
    //             $payment = AgentPayment::updateOrCreate(
    //                 ['stripe_session_id' => $session->id],
    //                 [
    //                     'uuid' => (string) Str::uuid(),
    //                     'agent_id' => $agentId,
    //                     'order_service_id' => $orderServiceId,
    //                     'order_id' => $resolvedOrderId,
    //                     'amount' => $amount,
    //                     'currency' => $currency,
    //                     'session_created_at' => $session->created
    //                         ? date('Y-m-d H:i:s', $session->created)
    //                         : now(),
    //                     'status' => $session->payment_status === 'paid' ? 'succeeded' : 'processing',
    //                     'payment_method' => $session->payment_method_types[0] ?? 'card',
    //                     'payment_type' => in_array(($metadata['payment_type'] ?? 'full'), ['service', 'ready_services'], true) ? 'partial' : 'full',
    //                     'stripe_payment_intent_id' => $session->payment_intent,
    //                     'stripe_customer_id' => $session->customer,
    //                     'meta' => [
    //                         'metadata' => $metadata,
    //                         'source' => 'checkout_session',
    //                     ],
    //                 ]
    //             );

    //             // Retrieve invoice if payment is paid
    //             if ($session->payment_status === 'paid') {
    //                 try {
    //                     $invoiceUrl = null;
    //                     if (!empty($session->invoice)) {
    //                         $invoice = $stripe->invoices->retrieve($session->invoice);
    //                         $invoiceUrl = $invoice->hosted_invoice_url ?? null;
    //                         $paymentTime = $invoice->status_transitions->paid_at ?? null;

    //                         $payment->paid_at = $paymentTime
    //                             ? date('Y-m-d H:i:s', $paymentTime)
    //                             : now();
    //                         $payment->stripe_receipt_url = $invoiceUrl ?? $payment->stripe_receipt_url;
    //                         $payment->save();
    //                     } else {
    //                         $payment->paid_at = now();
    //                         $payment->save();
    //                     }

    //                     //  Update order after confirming this session wasn’t processed before
    //                     StripeAgentWebhookController::updateOrderAfterPayment(
    //                         $payment->order_id,
    //                         $payment->amount,
    //                         $payment->payment_type,
    //                         $payment->order_service_id
    //                     );

    //                     Log::info('Order updated successfully for paid session: ' . $session->id);
    //                 } catch (\Exception $e) {
    //                     Log::error('Error updating order for session ' . $session->id . ': ' . $e->getMessage());
    //                 }
    //             }

    //             return response()->json([
    //                 'success' => true,
    //                 'message' => 'Payment record created/updated successfully.',
    //                 'data' => [
    //                     'payment_id' => $payment->id,
    //                     'status' => $payment->status,
    //                     'amount' => $payment->amount,
    //                     'currency' => $payment->currency,
    //                     'agent_id' => $payment->agent_id,
    //                     'order_id' => $payment->order_id,
    //                 ],
    //             ]);
    //         } catch (\Exception $e) {
    //             Log::error('Stripe session processing error: ' . $e->getMessage());
    //             return response()->json([
    //                 'success' => false,
    //                 'message' => 'Unable to process Stripe session.',
    //                 'error' => $e->getMessage(),
    //             ], 500);
    //         }
    //     }
 public function getSessionDetails(Request $request)
{
    $id = $request->query('session_id');

    if (!$id) {
        return response()->json([
            'success' => false,
            'message' => 'Missing Stripe session ID.',
        ], 400);
    }

    try {
        Log::info("Processing Stripe Session ID: " . $id);

        // BYO Stripe: resolve organization from current tenant context, authenticated user,
        // or explicit organization_uuid query param so we retrieve the session from the
        // same Stripe account that created it.
        $authenticatedUser = auth()->user();
        $organization = (app()->bound('current_organization_id') && app('current_organization_id'))
            ? Organization::find(app('current_organization_id'))
            : null;
        if (!$organization && $authenticatedUser && $authenticatedUser->organization_id) {
            $organization = Organization::find($authenticatedUser->organization_id);
        }
        if (!$organization && $request->query('organization_uuid')) {
            $organization = Organization::where('uuid', $request->query('organization_uuid'))->first();
        }

        $stripe = StripeResolverService::clientForOrganization($organization);
        $session = $stripe->checkout->sessions->retrieve($id);

        $metadata = $session->metadata ?? [];
        $status = $session->payment_status ?? 'pending';
        $amount = ($session->amount_total ?? 0) / 100;
        $currency = strtolower($session->currency ?? 'usd');
        $agentUuid = $metadata['agent_uuid'] ?? null;
        $orderId = $metadata['order_id'] ?? null;
        $serviceId = $metadata['service_id'] ?? null;
        $paymentType = $metadata['payment_type'] ?? 'full';
        $paymentMode = !empty($metadata['payment_mode']) ? $metadata['payment_mode'] : null;
        $payerUuid = !empty($metadata['payer_uuid']) ? $metadata['payer_uuid'] : null;
        $invoiceUuid = !empty($metadata['invoice_uuid']) ? $metadata['invoice_uuid'] : null;

        // Resolve references
        $agentId = $agentUuid ? Agent::where('uuid', $agentUuid)->value('id') : null;
        $orderServiceId = $serviceId ? OrderService::where('uuid', $serviceId)->value('id') : null;
        $resolvedOrderId = is_numeric($orderId)
            ? (int) $orderId
            : Order::where('uuid', $orderId)->value('id');

        // Resolve payer agent for split invoice tracking
        $payerAgentId = $payerUuid ? Agent::where('uuid', $payerUuid)->value('id') : null;

        // Resolve invoice ID from UUID
        $invoiceId = $invoiceUuid ? \App\Models\Invoice::withoutGlobalScopes()->where('uuid', $invoiceUuid)->value('id') : null;

        if (!$orderServiceId && $invoiceId) {
            $invRecord = \App\Models\Invoice::withoutGlobalScopes()->with('items')->find($invoiceId);
            if ($invRecord) {
                $osIds = $invRecord->items->pluck('order_service_id')->filter()->unique();
                if ($osIds->count() === 1) {
                    $orderServiceId = $osIds->first();
                }
            }
        }

        // Determine the effective agent_id for the payment record based on payment_mode
        // 'self' = payer takes ownership of the expense (agent's money)
        // 'on_behalf' = paying for the co-agent (co-agent's money)
        $effectiveAgentId = $agentId;
        if ($paymentMode === 'self' && $payerAgentId) {
            $effectiveAgentId = $payerAgentId;
        }

        // Check if this session already processed (idempotency check)
        $existingPayment = AgentPayment::where('stripe_session_id', $session->id)
            ->orWhere(function($q) use ($session) {
                if (!empty($session->payment_intent)) {
                    $q->where('stripe_payment_intent_id', $session->payment_intent);
                }
            })
            ->first();

        if ($existingPayment && $existingPayment->status === 'succeeded' && $existingPayment->paid_at !== null) {
            Log::info('Payment already processed for session: ' . $session->id);

            // Even if payment was already recorded, ensure renewal and invoice sync are executed
            if ($invoiceId) {
                $invoiceRecord = \App\Models\Invoice::withoutGlobalScopes()->find($invoiceId);
                if ($invoiceRecord && $invoiceRecord->status === 'paid') {
                    \App\Http\Controllers\Api\InvoiceController::activateMatterportRenewalForInvoice($invoiceRecord, 'card');
                }
            }

            return response()->json([
                'success' => true,
                'message' => 'Payment already processed.',
                'data' => [
                    'payment_id' => $existingPayment->id,
                    'status' => $existingPayment->status,
                    'amount' => $existingPayment->amount,
                    'currency' => $existingPayment->currency,
                    'payment_mode' => $existingPayment->payment_mode,
                    'quickbooks_synced' => !empty($existingPayment->quickbooks_invoice_id),
                    'quickbooks_invoice_id' => $existingPayment->quickbooks_invoice_id,
                ],
            ]);
        }

        // Acquire concurrency lock on session to prevent simultaneous duplicate requests from double-processing
        $lockKey = "stripe_session_lock_{$session->id}";
        $lock = \Illuminate\Support\Facades\Cache::lock($lockKey, 30);
        try {
            $lock->block(5);
        } catch (\Illuminate\Contracts\Cache\LockTimeoutException $e) {
            $existingPayment = AgentPayment::where('stripe_session_id', $session->id)->first();
            if ($existingPayment) {
                return response()->json([
                    'success' => true,
                    'message' => 'Payment already processed.',
                    'data' => [
                        'payment_id' => $existingPayment->id,
                        'status' => $existingPayment->status,
                        'amount' => $existingPayment->amount,
                        'currency' => $existingPayment->currency,
                        'payment_mode' => $existingPayment->payment_mode,
                    ],
                ]);
            }
        }

        // Start transaction for database operations
        DB::beginTransaction();

        try {
            // Re-check inside lock / transaction
            $payment = AgentPayment::where('stripe_session_id', $session->id)
                ->orWhere(function($q) use ($session) {
                    if (!empty($session->payment_intent)) {
                        $q->where('stripe_payment_intent_id', $session->payment_intent);
                    }
                })
                ->first();

            $alreadyPaidBefore = $payment && $payment->status === 'succeeded' && $payment->paid_at !== null;
            if ($alreadyPaidBefore) {
                DB::rollBack();
                return response()->json([
                    'success' => true,
                    'message' => 'Payment already processed.',
                    'data' => [
                        'payment_id' => $payment->id,
                        'status' => $payment->status,
                        'amount' => $payment->amount,
                        'currency' => $payment->currency,
                        'payment_mode' => $payment->payment_mode,
                    ],
                ]);
            }

            if (!$payment) {
                $payment = new AgentPayment();
                $payment->uuid = (string) Str::uuid();
                $payment->stripe_session_id = $session->id;
            }

            $payment->fill([
                'agent_id' => $effectiveAgentId,
                'paid_by_agent_id' => $payerAgentId,
                'order_service_id' => $orderServiceId,
                'order_id' => $resolvedOrderId,
                'invoice_id' => $invoiceId,
                'amount' => $amount,
                'currency' => $currency,
                'session_created_at' => $session->created
                    ? date('Y-m-d H:i:s', $session->created)
                    : now(),
                'status' => $session->payment_status === 'paid' ? 'succeeded' : 'processing',
                'payment_method' => $session->payment_method_types[0] ?? 'card',
                'payment_type' => in_array(($metadata['payment_type'] ?? 'full'), ['service', 'ready_services'], true) ? 'partial' : 'full',
                'payment_mode' => $paymentMode,
                'stripe_payment_intent_id' => $session->payment_intent,
                'stripe_customer_id' => $session->customer,
                'meta' => [
                    'metadata' => $metadata,
                    'source' => 'checkout_session',
                ],
            ]);

            // Handle paid status
            if ($session->payment_status === 'paid') {
                // Get invoice URL if available
                $invoiceUrl = null;
                if (!empty($session->invoice)) {
                    $invoice = $stripe->invoices->retrieve($session->invoice);
                    $invoiceUrl = $invoice->hosted_invoice_url ?? null;
                    $paymentTime = $invoice->status_transitions->paid_at ?? null;

                    $payment->paid_at = $paymentTime
                        ? date('Y-m-d H:i:s', $paymentTime)
                        : now();
                    $payment->stripe_receipt_url = $invoiceUrl ?? $payment->stripe_receipt_url;
                } else {
                    $payment->paid_at = now();
                }
                
                $payment->save();

                // Update internal Invoice record if present
                if ($invoiceId && $session->payment_status === 'paid') {
                    $invoiceRecord = \App\Models\Invoice::withoutGlobalScopes()->find($invoiceId);

                    if ($invoiceRecord && !$invoiceRecord->isBlockedByCancellation()) {
                        $newPaid = (float)$invoiceRecord->paid_amount + $amount;
                        $isFullyPaid = $newPaid >= (float)$invoiceRecord->total;

                        $invoiceRecord->update([
                            'paid_amount' => $newPaid,
                            'status' => $isFullyPaid ? 'paid' : 'partially_paid',
                            'paid_at' => $isFullyPaid ? now() : $invoiceRecord->paid_at,
                        ]);

                        if ($isFullyPaid) {
                            \App\Http\Controllers\Api\InvoiceController::activateMatterportRenewalForInvoice($invoiceRecord, 'card');
                        }
                    }
                }


                // Update order status, sync invoices, and dispatch in-portal & email notifications
                StripeAgentWebhookController::updateOrderAfterPayment(
                    $payment->order_id,
                    $payment->amount,
                    $payment->payment_type,
                    $payment->order_service_id,
                    $payment
                );
                
                Log::info('Order updated successfully for paid session: ' . $session->id);
                Log::info('Order ID: ' . $payment->order_id);
            }

            // COMMIT transaction for BOTH paid and non-paid payments
            DB::commit();

            // AFTER successful commit, dispatch QuickBooks job for paid payments
            if ($session->payment_status == 'paid' && $payment->quickbooks_invoice_id == null && $payment->order_id) {
                try {
                    $this->dispatchQuickBooksJob($payment);
                } catch (\Throwable $qbEx) {
                    Log::error('QuickBooks sync dispatch failed for payment ' . $payment->id . ': ' . $qbEx->getMessage());
                }
            }
            else{
                Log::info('QuickBooks job not dispatched. Either payment not paid or already synced.', [
                    'payment_id' => $payment->id,
                    'payment_status' => $session->payment_status,
                    'quickbooks_invoice_id' => $payment->quickbooks_invoice_id,
                ]);
            }

        } catch (\Exception $e) {
            // ROLLBACK on any database error
            DB::rollBack();
            
            Log::error('Database transaction failed for session ' . $session->id . ': ' . $e->getMessage());
            throw $e; // Re-throw to outer catch
        }

        return response()->json([
            'success' => true,
            'message' => 'Payment record created/updated successfully.',
            'data' => [
                'payment_id' => $payment->id,
                'status' => $payment->status,
                'amount' => $payment->amount,
                'currency' => $payment->currency,
                'agent_id' => $payment->agent_id,
                'order_id' => $payment->order_id,
                'quickbooks_synced' => !empty($payment->quickbooks_invoice_id),
                'quickbooks_invoice_id' => $payment->quickbooks_invoice_id ?? null,
            ],
        ]);
        
    } catch (OrganizationStripeNotConfiguredException $e) {
        return $e->render($request);
    } catch (\Exception $e) {
        Log::error('Stripe session processing error: ' . $e->getMessage());
        return response()->json([
            'success' => false,
            'message' => 'Unable to process Stripe session.',
            'error' => $e->getMessage(),
        ], 500);
    } finally {
        if (isset($lock)) {
            try { $lock->release(); } catch (\Throwable $e) {}
        }
    }
}

    /**
     * Dispatch QuickBooks sync job for the payment's invoice.
     * Uses the modern SyncInvoiceToQuickBooks job (same path as Stripe webhook
     * and InvoiceController::markPaid) which provides:
     * - QbSyncLog tracking
     * - Canadian GST/HST/PST tax support
     * - Correct org resolution from invoice->order->organization
     * - Proper DocNumber format (INV-BCF-2026-00001)
     * - Idempotency guard (skips if already synced)
     */
    private function dispatchQuickBooksJob($payment)
    {
        $invoiceId = null;
        $paymentInvoice = $payment->invoice_id
            ? \App\Models\Invoice::withoutGlobalScopes()->find($payment->invoice_id)
            : null;
        $isCoAgentPayment = $paymentInvoice && in_array($paymentInvoice->agent_type, ['co-agent', 'co_agent'], true);

        // In One Main Invoice Per Order model, resolve the Consolidated Invoice for the payment's agent
        if ($payment->order_id && !$isCoAgentPayment) {
            $invoiceId = \App\Models\Invoice::where('order_id', $payment->order_id)
                ->where(function ($q) {
                    $q->where('notes', 'ilike', '%consolidated%')
                      ->orWhere('notes', 'ilike', '%add-on service invoice%');
                })
                ->when($payment->agent_id, fn ($q) => $q->where('agent_id', $payment->agent_id))
                ->value('id');

            if (!$invoiceId) {
                $invoiceId = \App\Models\Invoice::where('order_id', $payment->order_id)
                    ->where('agent_type', 'primary')
                    ->where(function ($q) {
                        $q->whereNull('notes')
                          ->orWhere('notes', 'not ilike', '%service invoice%');
                    })
                    ->value('id');
            }
        } elseif ($payment->order_id && $isCoAgentPayment && $paymentInvoice->agent_id) {
            $invoiceId = \App\Models\Invoice::where('order_id', $payment->order_id)
                ->where('agent_id', $paymentInvoice->agent_id)
                ->where(function ($q) {
                    $q->where('notes', 'ilike', '%consolidated%')
                      ->orWhere('notes', 'ilike', '%add-on service invoice%');
                })
                ->value('id');
        }

        // Fallback to payment's direct invoice_id if no main invoice found
        if (!$invoiceId) {
            $invoiceId = $payment->invoice_id;
        }

        if (!$invoiceId && $payment->order_id) {
            $invoiceId = \App\Models\Invoice::where('order_id', $payment->order_id)->value('id');
        }

        if (!$invoiceId) {
            Log::info('QB sync skipped: payment has no associated invoice_id', [
                'payment_id' => $payment->id,
                'order_id' => $payment->order_id,
            ]);
            return;
        }

        Log::info('Dispatching SyncInvoiceToQuickBooks job for payment', [
            'payment_id' => $payment->id,
            'invoice_id' => $invoiceId,
        ]);

        \App\Jobs\SyncInvoiceToQuickBooks::dispatch($invoiceId);
    }

    /**
     * Create notification and dispatch email for agent payment success
     */
    private function createAgentPaymentNotification($payment, $session = null): void
    {
        try {
            $order = Order::find($payment->order_id);
            if (!$order && $payment->invoice_id) {
                $order = $payment->invoice?->order;
            }

            if ($order) {
                StripeAgentWebhookController::createWebhookPaymentNotification($payment, $order);
            }
        } catch (\Throwable $e) {
            Log::error('Failed in createAgentPaymentNotification: ' . $e->getMessage());
        }
    }
}



