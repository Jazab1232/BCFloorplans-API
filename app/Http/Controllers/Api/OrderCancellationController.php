<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Organization;
use App\Models\OrderSlot;
use App\Models\OrderService;
use App\Models\Invoice;
use App\Models\AgentPayment;
use App\Models\Agent;
use App\Models\Vendor;
use App\Services\SettingsService;
use App\Services\StripeResolverService;
use App\Jobs\SyncOrderCalendarEvents;
use App\Jobs\SyncVoidInvoiceToQuickBooks;
use App\Jobs\SyncRefundToQuickBooks;
use App\Mail\OrderCancelled;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Carbon\Carbon;
use Stripe\StripeClient;
use Illuminate\Support\Str;

class OrderCancellationController extends Controller
{
    protected SettingsService $settings;

    public function __construct(SettingsService $settings)
    {
        $this->settings = $settings;
    }

    /**
     * Preview cancellation details for the ENTIRE order.
     */
    public function preview(Request $request, string $uuid): JsonResponse
    {
        try {
            $order = Order::with(['slots.vendor.workHours', 'agent', 'property'])
                ->where('uuid', $uuid)
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            if (!$this->authorizeCancellation($request->user(), $order)) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to preview this cancellation.'], 403);
            }

            if ($order->order_status === 'Cancelled') {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is already cancelled.'
                ], 422);
            }

            $orgId = $order->organization_id;
            $org = $order->organization ?? \App\Models\Organization::find($orgId);
            $portalSettings = $this->getPortalSettings($org?->uuid, $request->user());

            list($canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone) = 
                $this->resolveCancellationState($order, $portalSettings);

            $invoices = Invoice::where('order_id', $order->id)->where('status', '!=', 'void')->get()
                ->reject(fn (Invoice $invoice) => $invoice->isAppointmentFee());
            $totalPaid = (float) $invoices->sum('paid_amount');
            $totalRefunded = (float) $invoices->sum('refunded_amount');
            $netPaid = round($totalPaid - $totalRefunded, 2);

            $expectedRefund = 0.0;
            if ($canCancel) {
                if ($isFree) {
                    $expectedRefund = $netPaid;
                } else {
                    $expectedRefund = max(0.0, $netPaid - $cancellationFee);
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'order_uuid' => $order->uuid,
                    'can_cancel' => $canCancel,
                    'is_free' => $isFree,
                    'cancellation_fee' => $cancellationFee,
                    'total_paid' => $netPaid,
                    'expected_refund' => $expectedRefund,
                    'threshold_hours' => (int) ($portalSettings['cancellation_threshold_hours'] ?? 24),
                    'fee_percentage' => (float) ($portalSettings['cancellation_fee_percentage'] ?? 25.0),
                    'booking_datetime' => $bookingTime ? $bookingTime->toIso8601String() : null,
                    'deadline' => $deadline ? $deadline->toIso8601String() : null,
                    'timezone' => $timezone,
                    'message' => $this->getCancellationMessage($canCancel, $isFree, $cancellationFee, $deadline)
                ]
            ], 200, [], JSON_PRESERVE_ZERO_FRACTION);
        } catch (\Throwable $e) {
            Log::error('Cancellation Preview Error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while generating cancellation preview: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Preview cancellation details for a SINGLE service booking.
     */
    public function previewService(Request $request, string $uuid, string $serviceUuid): JsonResponse
    {
        try {
            $order = Order::where('uuid', $uuid)->first();
            if (!$order) {
                return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
            }

            if (!$this->authorizeCancellation($request->user(), $order)) {
                return response()->json(['success' => false, 'message' => 'Unauthorized to preview this cancellation.'], 403);
            }

            $orderService = OrderService::where('order_id', $order->id)->where('uuid', $serviceUuid)->first();
            if (!$orderService) {
                return response()->json(['success' => false, 'message' => 'Service booking not found in this order.'], 404);
            }

            $orgId = $order->organization_id;
            $org = $order->organization ?? \App\Models\Organization::find($orgId);
            $portalSettings = $this->getPortalSettings($org?->uuid, $request->user());

            // Resolve state for this single service
            list($canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone) = 
                $this->resolveSingleServiceCancellationState($order, $orderService, $portalSettings);

            // Find individual service invoice
            $serviceInvoice = $this->findIndividualServiceInvoice($order->id, $orderService->id);
            $netPaid = 0.0;
            if ($serviceInvoice) {
                $netPaid = round((float)$serviceInvoice->paid_amount - (float)$serviceInvoice->refunded_amount, 2);
            }

            $expectedRefund = 0.0;
            if ($canCancel) {
                if ($isFree) {
                    $expectedRefund = $netPaid;
                } else {
                    $expectedRefund = max(0.0, $netPaid - $cancellationFee);
                }
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'order_uuid' => $order->uuid,
                    'service_uuid' => $orderService->uuid,
                    'can_cancel' => $canCancel,
                    'is_free' => $isFree,
                    'cancellation_fee' => $cancellationFee,
                    'total_paid' => $netPaid,
                    'expected_refund' => $expectedRefund,
                    'threshold_hours' => (int) ($portalSettings['cancellation_threshold_hours'] ?? 24),
                    'fee_percentage' => (float) ($portalSettings['cancellation_fee_percentage'] ?? 25.0),
                    'booking_datetime' => $bookingTime ? $bookingTime->toIso8601String() : null,
                    'deadline' => $deadline ? $deadline->toIso8601String() : null,
                    'timezone' => $timezone,
                    'message' => $this->getCancellationMessage($canCancel, $isFree, $cancellationFee, $deadline)
                ]
            ], 200, [], JSON_PRESERVE_ZERO_FRACTION);

        } catch (\Throwable $e) {
            Log::error('Service Cancellation Preview Error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'service_uuid' => $serviceUuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while generating service cancellation preview: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Cancel the ENTIRE order/booking.
     */
    public function cancel(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string|max:1000',
            'waive_fee' => 'sometimes|boolean',
        ]);

        $transactionLevel = DB::transactionLevel();
        try {
            DB::beginTransaction();
            $order = Order::with(['slots.vendor.workHours', 'agent', 'property'])
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return response()->json([
                    'success' => false,
                    'message' => 'Order not found.'
                ], 404);
            }

            if ($order->order_status === 'Cancelled') {
                return response()->json([
                    'success' => false,
                    'message' => 'Order is already cancelled.'
                ], 422);
            }

            $user = auth()->user();
            $authorized = $this->authorizeCancellation($user, $order);
            if (!$authorized) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. You do not have permission to cancel this order.'
                ], 403);
            }

            if ($request->boolean('waive_fee') && !($user instanceof \App\Models\User)) {
                return response()->json(['success' => false, 'message' => 'Only admins can waive cancellation fees.'], 403);
            }

            $orgId = $order->organization_id;
            $org = $order->organization ?? \App\Models\Organization::find($orgId);
            $portalSettings = $this->getPortalSettings($org?->uuid, $user);

            list($canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone) = 
                $this->resolveCancellationState($order, $portalSettings);

            if (!$canCancel) {
                return response()->json([
                    'success' => false,
                    'message' => $this->getCancellationMessage($canCancel, $isFree, $cancellationFee, $deadline),
                ], 422);
            }

            $invoices = Invoice::where('order_id', $order->id)
                ->where('status', '!=', 'void')
                ->with('payments')
                ->get()
                ->reject(fn (Invoice $invoice) => $invoice->isAppointmentFee());

            if ($request->boolean('waive_fee')) {
                $isFree = true;
                $cancellationFee = 0.0;
            }

            if ($checkoutError = $this->revokeCheckoutLinks($order)) {
                return $checkoutError;
            }

            // 1. Update Order Status
            $order->update([
                'order_status' => 'Cancelled',
                'cancellation_fee' => (float) $order->cancellation_fee + $cancellationFee,
                'cancelled_at' => now(),
                'cancelled_by_type' => get_class($user),
                'cancelled_by_uuid' => $user->uuid,
                'cancellation_reason' => $request->reason
            ]);

            $order->slots()->update(['status' => 'cancelled']);
            $order->services()->update(['status' => 'cancelled', 'media_access' => false]);

            // 2. Handle Invoices & Refunds
            $totalPaid = (float) $invoices->sum('paid_amount');
            $totalRefunded = (float) $invoices->sum('refunded_amount');
            $netPaid = round($totalPaid - $totalRefunded, 2);

            if ($isFree || $cancellationFee === 0.0) {
                foreach ($invoices as $invoice) {
                    if ($invoice->paid_amount <= 0 && $invoice->status !== 'paid') {
                        $this->releaseCarriedFeesFromInvoice($invoice);
                        $invoice->update(['status' => 'void']);
                        if ($invoice->quickbooks_invoice_id) {
                            SyncVoidInvoiceToQuickBooks::dispatch($invoice->id, $invoice->quickbooks_invoice_id);
                        }
                    } else {
                        $invoiceNetPaid = round((float)$invoice->paid_amount - (float)$invoice->refunded_amount, 2);
                        if ($invoiceNetPaid > 0) {
                            $this->processRefund($invoice, $invoiceNetPaid, "Full refund on cancellation - Order #{$order->id}");
                        }
                    }
                }
            } else {
                if ($netPaid <= 0.0) {
                    foreach ($invoices as $invoice) {
                        $this->releaseCarriedFeesFromInvoice($invoice);
                        $invoice->update(['status' => 'void']);
                        if ($invoice->quickbooks_invoice_id) {
                            SyncVoidInvoiceToQuickBooks::dispatch($invoice->id, $invoice->quickbooks_invoice_id);
                        }
                    }

                    $feeConfig = self::resolveFeeConfig($portalSettings, 'cancellation');
                    $this->createLateFeeInvoice($order, $cancellationFee, $feeConfig['value'], null, 'Late Cancellation Fee', $feeConfig['type']);
                } else {
                    $refundAmount = round($netPaid - $cancellationFee, 2);

                    if ($refundAmount > 0.0) {
                        $remainingToRefund = $refundAmount;

                        foreach ($invoices as $invoice) {
                            if ($remainingToRefund <= 0.0) break;

                            $invoiceNetPaid = round((float)$invoice->paid_amount - (float)$invoice->refunded_amount, 2);
                            if ($invoiceNetPaid <= 0.0) continue;

                            $amountToRefundFromThisInvoice = min($remainingToRefund, $invoiceNetPaid);
                            $this->processRefund($invoice, $amountToRefundFromThisInvoice, "Proportional refund on late cancellation - Order #{$order->id}");

                            $remainingToRefund = round($remainingToRefund - $amountToRefundFromThisInvoice, 2);
                        }
                    }
                }
            }

            DB::commit();

            try {
                SyncOrderCalendarEvents::dispatchSync($order->id);
            } catch (\Throwable $e) {
                Log::error('Failed to dispatch SyncOrderCalendarEvents job on cancellation: ' . $e->getMessage());
            }

            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                $this->sendCancellationEmails($order, $cancellationFee, $request->reason);
            }

            return response()->json([
                'success' => true,
                'message' => 'Order cancelled successfully.',
                'data' => [
                    'order_uuid' => $order->uuid,
                    'order_status' => 'Cancelled',
                    'cancellation_fee' => $cancellationFee,
                    'cancelled_at' => $order->cancelled_at->toIso8601String()
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error('Order Cancellation Error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while cancelling the order: ' . $e->getMessage()
            ], 500);
        } finally {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack($transactionLevel);
            }
        }
    }

    /**
     * Cancel a SINGLE service booking.
     */
    public function cancelService(Request $request, string $uuid, string $serviceUuid): JsonResponse
    {
        $request->validate([
            'reason' => 'nullable|string|max:1000',
            'waive_fee' => 'sometimes|boolean',
        ]);

        $transactionLevel = DB::transactionLevel();
        try {
            DB::beginTransaction();
            $order = Order::with(['slots.vendor.workHours', 'agent', 'property'])
                ->where('uuid', $uuid)
                ->lockForUpdate()
                ->first();

            if (!$order) {
                return response()->json(['success' => false, 'message' => 'Order not found.'], 404);
            }

            if ($order->order_status === 'Cancelled') {
                return response()->json(['success' => false, 'message' => 'Order is already cancelled.'], 422);
            }

            $orderService = OrderService::where('order_id', $order->id)->where('uuid', $serviceUuid)->first();
            if (!$orderService) {
                return response()->json(['success' => false, 'message' => 'Service booking not found in this order.'], 404);
            }

            $user = auth()->user();
            $authorized = $this->authorizeCancellation($user, $order);
            if (!$authorized) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized. You do not have permission to cancel this booking.'
                ], 403);
            }

            $orgId = $order->organization_id;
            $org = $order->organization ?? \App\Models\Organization::find($orgId);
            $portalSettings = $this->getPortalSettings($org?->uuid, $user);

            if ($request->boolean('waive_fee') && !($user instanceof \App\Models\User)) {
                return response()->json(['success' => false, 'message' => 'Only admins can waive cancellation fees.'], 403);
            }

            // Resolve cancellation state for this specific service booking
            if ($orderService->status === 'cancelled') {
                return response()->json(['success' => false, 'message' => 'Service is already cancelled.'], 422);
            }

            list($canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone) = 
                $this->resolveSingleServiceCancellationState($order, $orderService, $portalSettings);

            if (!$canCancel) {
                return response()->json([
                    'success' => false,
                    'message' => $this->getCancellationMessage($canCancel, $isFree, $cancellationFee, $deadline),
                ], 422);
            }

            $serviceInvoice = $this->findIndividualServiceInvoice($order->id, $orderService->id);

            if ($request->boolean('waive_fee')) {
                $isFree = true;
                $cancellationFee = 0.0;
            }

            $hasOtherActiveServices = $order->services()->whereKeyNot($orderService->id)
                ->where(fn ($query) => $query->whereNull('status')->orWhere('status', '!=', 'cancelled'))
                ->exists();
            if ($checkoutError = $this->revokeCheckoutLinks($order, $hasOtherActiveServices ? $orderService : null)) {
                return $checkoutError;
            }

            // Track slot for calendar sync and email notifications
            $cancelledSlotId = null;
            $slots = OrderSlot::withoutGlobalScopes()
                ->where('order_id', $order->id)
                ->where('service_id', $orderService->service_id)
                ->where(function ($q) {
                    $q->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->get();

            $vendor = null;
            $notificationSlot = $slots->first();
            foreach ($slots as $slot) {
                $slot->loadMissing(['service', 'order.property', 'vendor']);
                if (!$cancelledSlotId) {
                    $cancelledSlotId = $slot->id;
                }
                if (!$vendor) {
                    $vendor = $slot->vendor;
                }

                // Delete Google Calendar event for the vendor so vendor calendar is freed
                $oldEventId = $slot->google_event_id;
                $slotVendor = $slot->vendor;
                if ($slotVendor && $oldEventId && $slotVendor->google_access_token && class_exists(\App\Services\GoogleCalendarService::class)) {
                    try {
                        $calendarService = app(\App\Services\GoogleCalendarService::class);
                        $calendarService->deleteEvent($slotVendor, $oldEventId);
                    } catch (\Throwable $e) {
                        Log::warning("Failed to delete google calendar event for vendor during service cancel: " . $e->getMessage());
                    }
                }

                $slot->delete();
            }

            if (!$vendor && !empty($orderService->vendor_id)) {
                $vendor = Str::isUuid($orderService->vendor_id)
                    ? Vendor::withoutGlobalScopes()->where('uuid', $orderService->vendor_id)->first()
                    : Vendor::withoutGlobalScopes()->find($orderService->vendor_id);
            }

            // Handle Financials
            if ($serviceInvoice) {
                $netPaid = round((float)$serviceInvoice->paid_amount - (float)$serviceInvoice->refunded_amount, 2);

                if ($isFree || $cancellationFee === 0.0) {
                    if ($serviceInvoice->paid_amount <= 0 && $serviceInvoice->status !== 'paid') {
                        $serviceInvoice->update(['status' => 'void']);
                        if ($serviceInvoice->quickbooks_invoice_id) {
                            SyncVoidInvoiceToQuickBooks::dispatch($serviceInvoice->id, $serviceInvoice->quickbooks_invoice_id);
                        }
                    } else {
                        if ($netPaid > 0) {
                            $this->processRefund($serviceInvoice, $netPaid, "Full refund on service cancel - Order #{$order->id}, Service #{$orderService->id}");
                        }
                    }
                } else {
                    // Late cancellation: Fee applies
                    if ($netPaid <= 0.0) {
                        // Void the unpaid service invoice
                        $serviceInvoice->update(['status' => 'void']);
                        if ($serviceInvoice->quickbooks_invoice_id) {
                            SyncVoidInvoiceToQuickBooks::dispatch($serviceInvoice->id, $serviceInvoice->quickbooks_invoice_id);
                        }

                        // Create new late fee invoice
                        $feeConfig = self::resolveFeeConfig($portalSettings, 'cancellation');
                        $createdFeeInvoice = $this->createLateFeeInvoice($order, $cancellationFee, $feeConfig['value'], $orderService, 'Late Cancellation Fee', $feeConfig['type']);
                    } else {
                        // Proportional refund on paid invoice
                        $refundAmount = round($netPaid - $cancellationFee, 2);
                        if ($refundAmount > 0.0) {
                            $this->processRefund($serviceInvoice, $refundAmount, "Proportional refund on late service cancel - Order #{$order->id}");
                        }
                    }
                }
            } elseif (!$isFree && $cancellationFee > 0.0) {
                $orderNetPaid = round((float) Invoice::where('order_id', $order->id)
                    ->where('status', '!=', 'void')
                    ->selectRaw('COALESCE(SUM(paid_amount - refunded_amount), 0) as net_paid')
                    ->value('net_paid'), 2);
                if ($orderNetPaid <= 0.0) {
                    $feeConfig = self::resolveFeeConfig($portalSettings, 'cancellation');
                    $createdFeeInvoice = $this->createLateFeeInvoice($order, $cancellationFee, $feeConfig['value'], $orderService, 'Late Cancellation Fee', $feeConfig['type']);
                }
            }

            // Mark service as cancelled and disable media access for agent
            $serviceAmount = $orderService->amount;
            $orderService->update([
                'status' => 'cancelled',
                'media_access' => false,
            ]);

            $order->update([
                'amount' => max(0.0, $order->amount - $serviceAmount),
                'cancellation_fee' => ($order->cancellation_fee ?? 0.0) + $cancellationFee
            ]);

            // Sync main (consolidated) invoices (removes cancelled service from consolidated invoices)
            Invoice::syncOrderInvoices($order);

            // If a standalone late cancellation fee invoice was created and other active services remain,
            // also mirror it onto the active unpaid consolidated (main) invoice so paying the full order invoice clears it.
            if (isset($createdFeeInvoice) && $createdFeeInvoice instanceof Invoice && $hasOtherActiveServices) {
                $this->mirrorCancellationFeeToMainInvoice($order, $createdFeeInvoice, $orderService, $portalSettings);
            }

            // If no more active services exist, cancel the entire order
            $remainingActiveServicesCount = OrderService::where('order_id', $order->id)
                ->where(function ($query) {
                    $query->whereNull('status')->orWhere('status', '!=', 'cancelled');
                })
                ->count();
            if ($remainingActiveServicesCount === 0) {
                // Release any carried-over fees on voided/unpaid main invoices so they roll forward to the next order
                $orderMainInvoices = Invoice::where('order_id', $order->id)
                    ->whereNotIn('status', ['paid', 'refunded'])
                    ->with('items')
                    ->get();
                foreach ($orderMainInvoices as $inv) {
                    $this->releaseCarriedFeesFromInvoice($inv);
                }

                $order->update([
                    'order_status' => 'Cancelled',
                    'cancelled_at' => now(),
                    'cancelled_by_type' => get_class($user),
                    'cancelled_by_uuid' => $user->uuid,
                    'cancellation_reason' => $request->reason ?? 'All services cancelled'
                ]);
            }

            DB::commit();

            // Dispatch Calendar Event deletion
            if ($cancelledSlotId) {
                try {
                    SyncOrderCalendarEvents::dispatch($order->id, [$cancelledSlotId]);
                } catch (\Throwable $e) {
                    Log::error('Failed to dispatch SyncOrderCalendarEvents job on service cancellation: ' . $e->getMessage());
                }
            }

            // Trigger in-portal notifications for service cancellation
            try {
                \App\Services\NotificationService::notifyServiceCancellation($order, $orderService, $vendor, $request->reason);
            } catch (\Throwable $e) {
                Log::error('Failed to create in-portal notification for service cancellation: ' . $e->getMessage());
            }

            // Send notification email (only to agent, admins, and the specific vendor affected)
            if (!$request->boolean('suppress_email') && !$request->boolean('skip_email')) {
                $this->sendSingleServiceCancellationEmails($order, $orderService, $vendor, $cancellationFee, $request->reason, $notificationSlot);
            }

            return response()->json([
                'success' => true,
                'message' => 'Service booking cancelled successfully.',
                'data' => [
                    'order_uuid' => $order->uuid,
                    'service_uuid' => $serviceUuid,
                    'order_status' => $order->fresh()->order_status,
                    'cancellation_fee' => $cancellationFee
                ]
            ]);

        } catch (\Throwable $e) {
            Log::error('Service Cancellation Error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'service_uuid' => $serviceUuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while cancelling the service: ' . $e->getMessage()
            ], 500);
        } finally {
            if (DB::transactionLevel() > $transactionLevel) {
                DB::rollBack($transactionLevel);
            }
        }
    }

    private function revokeCheckoutLinks(Order $order, ?OrderService $service = null): ?JsonResponse
    {
        try {
            app(\App\Services\StripeCheckoutCancellationService::class)->expireOpenSessions($order, $service);
            return null;
        } catch (\Throwable $exception) {
            Log::error('Could not expire Stripe Checkout sessions during cancellation', [
                'order_id' => $order->id,
                'order_service_id' => $service?->id,
                'exception' => $exception::class,
            ]);
            return response()->json([
                'success' => false,
                'message' => 'Stripe checkout could not be closed. Please try cancelling again shortly.',
            ], 503);
        }
    }

    public static function resolveFeeConfig(array $portalSettings, string $prefix = 'cancellation'): array
    {
        if ($prefix === 'reschedule') {
            $type = ($portalSettings['reschedule_fee_type'] ?? 'percentage') === 'amount' ? 'amount' : 'percentage';
            if ($type === 'amount') {
                $value = (float) ($portalSettings['reschedule_fee_amount'] ?? 0);
            } else {
                $value = (float) ($portalSettings['reschedule_fee_percentage'] ?? $portalSettings['reschedule_fee_amount'] ?? $portalSettings['cancellation_fee_percentage'] ?? 25.0);
            }
            return [
                'type' => $type,
                'value' => max(0.0, $value),
                'threshold_hours' => (int) ($portalSettings['reschedule_threshold_hours'] ?? $portalSettings['cancellation_threshold_hours'] ?? 24),
                'allow_after_threshold' => (bool) ($portalSettings['allow_reschedule_after_threshold'] ?? true),
            ];
        }

        $type = ($portalSettings['cancellation_fee_type'] ?? 'percentage') === 'amount' ? 'amount' : 'percentage';
        if ($type === 'amount') {
            $value = (float) ($portalSettings['cancellation_fee_amount'] ?? 0);
        } else {
            $value = (float) ($portalSettings['cancellation_fee_percentage'] ?? $portalSettings['cancellation_fee_amount'] ?? 25.0);
        }
        return [
            'type' => $type,
            'value' => max(0.0, $value),
            'threshold_hours' => (int) ($portalSettings['cancellation_threshold_hours'] ?? 24),
            'allow_after_threshold' => (bool) ($portalSettings['allow_cancel_after_threshold'] ?? true),
        ];
    }

    public static function calculatePolicyFee(float $baseAmount, string $type, float $value): float
    {
        if ($value <= 0 || $baseAmount <= 0) {
            return 0.0;
        }
        $fee = $type === 'amount'
            ? $value
            : ($baseAmount * $value) / 100.0;
        return round($fee, 2);
    }

    protected function getPortalSettings(?string $orgUuid, $user): array
    {
        $defaults = [
            'cancellation_threshold_hours' => 24,
            'cancellation_fee_percentage' => 25.00,
            'cancellation_fee_type' => 'percentage',
            'cancellation_fee_amount' => 25.00,
            'allow_cancel_after_threshold' => true,
            'reschedule_threshold_hours' => 24,
            'reschedule_fee_percentage' => 25.00,
            'reschedule_fee_type' => 'percentage',
            'reschedule_fee_amount' => 25.00,
            'allow_reschedule_after_threshold' => true,
        ];

        try {
            $settings = $this->settings->get($orgUuid, 'portal_settings');
            $policy = array_merge($defaults, $settings);
        } catch (\Throwable $e) {
            $policy = $defaults;
        }

        $policy['can_cancel_past_booking'] = $user instanceof \App\Models\User;
        if ($policy['can_cancel_past_booking']) {
            $policy['allow_cancel_after_threshold'] = true;
        }

        return $policy;
    }

    /**
     * Resolve cancellation fee state for entire order.
     */
    protected function resolveCancellationState(Order $order, array $portalSettings): array
    {
        if ($order->order_status === 'Completed' || $order->services()->where('is_completed', true)->exists()) {
            return [false, false, 0.0, null, null, config('app.timezone', 'UTC')];
        }
        $timezone = config('app.timezone', 'UTC');
        $bookingTime = null;
        $deadline = null;
        $canCancel = true;
        $isFree = true;
        $cancellationFee = 0.0;

        $activeSlots = $order->slots
            ? $order->slots->filter(fn ($s) => ($s->status ?? 'booked') !== 'cancelled')
            : collect();

        if ($activeSlots->isNotEmpty()) {
            $earliestSlot = $activeSlots->sortBy(function($slot) {
                return $slot->date . ' ' . $slot->start_time;
            })->first();

            $vendor = $earliestSlot->vendor;
            $province = $order->property->state ?? $order->property->province ?? $order->province ?? 'BC';
            $timezone = \App\Services\GoogleCalendarService::resolveTimezoneFromProvince($province, $vendor?->timezone ?? $vendor?->workHours?->timezone ?? 'America/Vancouver');

            $bookingTime = Carbon::parse("{$earliestSlot->date} {$earliestSlot->start_time}", $timezone);
            $thresholdHours = (int) ($portalSettings['cancellation_threshold_hours'] ?? 24);
            $deadline = $bookingTime->copy()->subHours($thresholdHours);
            
            $now = Carbon::now($timezone);

            if ($now->gte($bookingTime) && !$portalSettings['can_cancel_past_booking']) {
                return [false, false, 0.0, $bookingTime, $deadline, $timezone];
            }

            if ($now->lt($deadline)) {
                $canCancel = true;
                $isFree = true;
                $cancellationFee = 0.0;
            } else {
                if (($portalSettings['allow_cancel_after_threshold'] ?? true) === false) {
                    $canCancel = false;
                    $isFree = false;
                    $cancellationFee = 0.0;
                } else {
                    $canCancel = true;
                    $isFree = false;
                    $feeConfig = self::resolveFeeConfig($portalSettings, 'cancellation');
                    $cancellationFee = self::calculatePolicyFee((float) $order->amount, $feeConfig['type'], $feeConfig['value']);
                }
            }
        }

        return [$canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone];
    }

    /**
     * Resolve cancellation fee state for a single service booking.
     */
    protected function resolveSingleServiceCancellationState(Order $order, OrderService $orderService, array $portalSettings): array
    {
        if ($order->order_status === 'Cancelled' || $order->order_status === 'Completed' || $orderService->is_completed || $orderService->status === 'cancelled') {
            return [false, false, 0.0, null, null, config('app.timezone', 'UTC')];
        }
        $timezone = config('app.timezone', 'UTC');
        $bookingTime = null;
        $deadline = null;
        $canCancel = true;
        $isFree = true;
        $cancellationFee = 0.0;

        // Find the slot for this specific service in the order
        $slot = OrderSlot::where('order_id', $order->id)
            ->where('service_id', $orderService->service_id)
            ->first();

        if ($slot) {
            $vendor = $slot->vendor;
            $province = $order->property->state ?? $order->property->province ?? $order->province ?? 'BC';
            $timezone = \App\Services\GoogleCalendarService::resolveTimezoneFromProvince($province, $vendor?->timezone ?? $vendor?->workHours?->timezone ?? 'America/Vancouver');

            $bookingTime = Carbon::parse("{$slot->date} {$slot->start_time}", $timezone);
            $thresholdHours = (int) ($portalSettings['cancellation_threshold_hours'] ?? 24);
            $deadline = $bookingTime->copy()->subHours($thresholdHours);
            
            $now = Carbon::now($timezone);

            if ($now->gte($bookingTime) && !$portalSettings['can_cancel_past_booking']) {
                return [false, false, 0.0, $bookingTime, $deadline, $timezone];
            }

            if ($now->lt($deadline)) {
                $canCancel = true;
                $isFree = true;
                $cancellationFee = 0.0;
            } else {
                if (($portalSettings['allow_cancel_after_threshold'] ?? true) === false) {
                    $canCancel = false;
                    $isFree = false;
                    $cancellationFee = 0.0;
                } else {
                    $canCancel = true;
                    $isFree = false;
                    $feeConfig = self::resolveFeeConfig($portalSettings, 'cancellation');
                    $cancellationFee = self::calculatePolicyFee((float) $orderService->amount, $feeConfig['type'], $feeConfig['value']);
                }
            }
        }

        return [$canCancel, $isFree, $cancellationFee, $bookingTime, $deadline, $timezone];
    }

    /**
     * Create an issued Late Cancellation Fee invoice for an order or single service.
     */
    public function createLateFeeInvoice(Order $order, float $cancellationFee, float $feeValue, ?OrderService $orderService = null, string $label = 'Late Cancellation Fee', string $feeType = 'percentage'): Invoice
    {
        $province = $order->agent->headquarter_province ?? $order->property->province ?? 'ON';
        $taxInfo = (new InvoiceController)->getCanadaTaxRate($province);
        $taxAmount = round($cancellationFee * ($taxInfo['rate'] / 100), 2);

        $notes = $orderService
            ? "{$label} - Service #{$orderService->service_id} (Order #{$order->id})"
            : "{$label} - Order #{$order->id}";

        $feeInvoice = Invoice::create([
            'organization_id' => $order->organization_id,
            'order_id' => $order->id,
            'agent_id' => $order->agent_id,
            'status' => 'issued',
            'subtotal' => $cancellationFee,
            'tax_rate' => $taxInfo['rate'],
            'tax_amount' => $taxAmount,
            'tax_details' => [$taxInfo['name'] => ['rate' => $taxInfo['rate'], 'amount' => $taxAmount]],
            'total' => $cancellationFee + $taxAmount,
            'paid_amount' => 0.0,
            'currency' => 'cad',
            'issued_at' => now(),
            'notes' => $notes,
            'agent_type' => 'primary',
        ]);

        $serviceName = $orderService?->service?->name;
        $feeDetailLabel = $feeType === 'amount'
            ? '$' . number_format($feeValue, 2) . ' flat fee'
            : ($orderService ? "{$feeValue}% of service subtotal" : "{$feeValue}% of subtotal");
        $description = $orderService
            ? ($serviceName
                ? "{$label} - {$serviceName} ({$feeDetailLabel})"
                : "{$label} ({$feeDetailLabel})")
            : "{$label} ({$feeDetailLabel})";

        $feeInvoice->items()->create([
            'order_service_id' => $orderService?->id,
            'description' => $description,
            'quantity' => 1,
            'unit_price' => $cancellationFee,
            'amount' => $cancellationFee,
            'meta' => [
                'type' => str_contains(strtolower($label), 'reschedule') ? 'late_reschedule_fee' : 'late_cancellation_fee',
                'fee_type' => $feeType,
                'fee_value' => $feeValue,
                'source_order_id' => $order->id,
                'carried_over_to_order_id' => null,
            ],
        ]);

        return $feeInvoice;
    }

    /**
     * Mirror a standalone Late Cancellation Fee invoice onto the order's active unpaid Consolidated invoice
     * so paying the full order invoice also settles the fee.
     */
    protected function mirrorCancellationFeeToMainInvoice(Order $order, Invoice $feeInvoice, ?OrderService $orderService, array $portalSettings): void
    {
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

        if (!$mainInvoice || $mainInvoice->id === $feeInvoice->id) {
            return;
        }

        // Prevent duplicate mirror
        $alreadyMirrored = $mainInvoice->items()
            ->where('is_extra', true)
            ->where('meta->linked_fee_invoice_id', $feeInvoice->id)
            ->exists();
        if ($alreadyMirrored) {
            return;
        }

        $feeItem = $feeInvoice->items()->first();
        $description = $feeItem?->description ?? "Late Cancellation Fee (Order #{$order->id})";
        $amount = (float) $feeInvoice->subtotal;
        if ($amount <= 0) {
            return;
        }

        $mainInvoice->items()->create([
            'order_service_id' => null,
            'description' => $description,
            'quantity' => 1,
            'unit_price' => $amount,
            'amount' => $amount,
            'is_extra' => true,
            'gst_enabled' => true,
            'pst_enabled' => false,
            'meta' => [
                'type' => 'late_cancellation_fee',
                'linked_fee_invoice_id' => $feeInvoice->id,
                'source_order_id' => $order->id,
                'source_order_service_id' => $orderService?->id,
            ],
        ]);

        $mainInvoice->recalculateTotals();
    }

    /**
     * When an invoice containing carried-over cancellation fees is voided/cancelled,
     * clear carried_over_to_order_id on the original fee invoice so it rolls forward to the agent's next order.
     */
    protected function releaseCarriedFeesFromInvoice(Invoice $invoice): void
    {
        $invoice->loadMissing('items');
        foreach ($invoice->items as $item) {
            $meta = is_array($item->meta) ? $item->meta : [];
            if (($meta['type'] ?? null) === 'carried_cancellation_fee' && !empty($meta['linked_fee_invoice_id'])) {
                $originalFeeInv = Invoice::withoutGlobalScopes()->with('items')->find($meta['linked_fee_invoice_id']);
                if ($originalFeeInv && $originalFeeInv->status !== 'paid') {
                    foreach ($originalFeeInv->items as $feeItem) {
                        $feeMeta = is_array($feeItem->meta) ? $feeItem->meta : [];
                        $feeMeta['carried_over_to_order_id'] = null;
                        $feeItem->update(['meta' => $feeMeta]);
                    }
                }
            }
        }
    }

    /**
     * Create an issued Late Reschedule Fee invoice linked to each rescheduled service.
     */
    public function createLateRescheduleFeeInvoice(Order $order, array $rescheduledServices, float $feePercentage): Invoice
    {
        $province = $order->agent->headquarter_province ?? $order->property->province ?? 'ON';
        $taxInfo = (new InvoiceController)->getCanadaTaxRate($province);

        $orderServicesByUuid = $order->services()->with('service')->get()->keyBy('uuid');
        $items = [];
        $subtotal = 0.0;
        $serviceLabels = [];

        foreach ($rescheduledServices as $detail) {
            $orderService = $orderServicesByUuid->get($detail['service_uuid'] ?? null);
            $itemAmount = round(((int) ($detail['fee_cents'] ?? 0)) / 100, 2);
            if ($itemAmount <= 0) {
                continue;
            }
            $serviceName = $detail['service_name'] ?? $orderService?->service?->name ?? 'Service';
            $serviceIdLabel = $orderService ? "Service #{$orderService->service_id}" : $serviceName;
            $serviceLabels[] = $serviceIdLabel;
            $subtotal += $itemAmount;

            $items[] = [
                'order_service_id' => $orderService?->id,
                'description' => "Late Reschedule Fee - {$serviceName} ({$feePercentage}% of service subtotal)",
                'quantity' => 1,
                'unit_price' => $itemAmount,
                'amount' => $itemAmount,
            ];
        }

        $subtotal = round($subtotal, 2);
        $taxAmount = round($subtotal * ($taxInfo['rate'] / 100), 2);

        $notes = count($serviceLabels) > 0
            ? 'Late Reschedule Fee - ' . implode(', ', $serviceLabels) . " (Order #{$order->id})"
            : "Late Reschedule Fee - Order #{$order->id}";

        $feeInvoice = Invoice::create([
            'organization_id' => $order->organization_id,
            'order_id' => $order->id,
            'agent_id' => $order->agent_id,
            'status' => 'issued',
            'subtotal' => $subtotal,
            'tax_rate' => $taxInfo['rate'],
            'tax_amount' => $taxAmount,
            'tax_details' => [$taxInfo['name'] => ['rate' => $taxInfo['rate'], 'amount' => $taxAmount]],
            'total' => $subtotal + $taxAmount,
            'paid_amount' => 0.0,
            'currency' => 'cad',
            'issued_at' => now(),
            'notes' => $notes,
            'agent_type' => 'primary',
        ]);

        foreach ($items as $item) {
            $feeInvoice->items()->create($item);
        }

        return $feeInvoice;
    }

    /**
     * Helper to locate an individual service invoice containing exactly this service.
     */
    protected function findIndividualServiceInvoice(int $orderId, int $orderServiceId): ?Invoice
    {
        return Invoice::where('order_id', $orderId)
            ->whereHas('items', function($q) use ($orderServiceId) {
                $q->where('order_service_id', $orderServiceId);
            })
            ->where('notes', 'like', 'Service Invoice:%')
            ->first();
    }

    /**
     * Authorization checks.
     */
    protected function authorizeCancellation($user, Order $order): bool
    {
        if (!$user) {
            return false;
        }

        $isSuperAdmin = ($user instanceof \App\Models\User) && (
            trim(strtolower($user->email)) === 'todd@tojuco.com' ||
            $user->roles()->where(function($q) {
                $q->where('name', 'Super Admin')
                  ->orWhere('name', 'super admin')
                  ->orWhere('name', 'super-admin');
            })->exists()
        );

        if ($isSuperAdmin) {
            return true;
        }

        if ($user instanceof \App\Models\Vendor) {
            return false;
        }

        if ($user instanceof \App\Models\User && $user->organization_id === $order->organization_id) {
            return true;
        }

        if ($user instanceof \App\Models\Agent) {
            return $user->id === $order->agent_id;
        }

        if ($user instanceof \App\Models\SubAccount) {
            return $user->agent_id === $order->agent_id;
        }

        return false;
    }

    /**
     * Generate the preview response message.
     */
    protected function getCancellationMessage(bool $canCancel, bool $isFree, float $fee, ?Carbon $deadline): string
    {
        if (!$canCancel) {
            return 'Cancellation is no longer available for this booking.';
        }

        if (!$isFree && $fee === 0.0) {
            return 'This booking can be cancelled for free.';
        }

        if ($isFree) {
            if (!$deadline) {
                return 'This booking can be cancelled for free.';
            }
            $formattedDeadline = $deadline->format('F j, Y \a\t g:i A');
            return "This booking can be cancelled for free before {$formattedDeadline}.";
        }

        return sprintf("A cancellation fee of $%s applies as you are within the cancellation window.", number_format($fee, 2));
    }

    /**
     * Process Stripe and database refunds for an invoice.
     */
    protected function processRefund(Invoice $invoice, float $refundAmount, string $notes): void
    {
        $stripePayment = $invoice->payments->whereNotNull('stripe_payment_intent_id')->where('status', 'succeeded')->first();
        $refundMethod = 'manual';
        $stripeRefundId = null;

        if ($stripePayment) {
            $organization = $invoice->organization_id
                ? Organization::find($invoice->organization_id)
                : ($invoice->order?->organization_id ? Organization::find($invoice->order->organization_id) : null);
            if (!StripeResolverService::isUsingOwnStripe($organization)) {
                Log::warning('Stripe Refund on booking cancel skipped — organization has not configured BYO Stripe, falling back to manual.', [
                    'invoice_uuid' => $invoice->uuid,
                    'organization_id' => $organization?->id,
                ]);
            } else {
                try {
                    $stripe = StripeResolverService::clientForOrganization($organization);
                    $refund = $stripe->refunds->create([
                        'payment_intent' => $stripePayment->stripe_payment_intent_id,
                        'amount' => intval(round((float) $refundAmount * 100)),
                        'metadata' => [
                            'invoice_uuid' => $invoice->uuid,
                            'organization_id' => $organization ? (string) $organization->id : '',
                            'notes' => $notes,
                        ]
                    ]);
                    $refundMethod = 'stripe';
                    $stripeRefundId = $refund->id;
                } catch (\Exception $e) {
                    Log::error('Stripe Refund error on booking cancel: ' . $e->getMessage());
                }
            }
        }

        $refundItems = [];
        foreach ($invoice->items as $item) {
            $refundItems[] = [
                'order_service_id' => $item->order_service_id,
                'description'      => $item->description,
                'amount'           => $item->amount,
                'unit_price'       => $item->unit_price,
                'quantity'         => $item->quantity,
            ];
        }

        AgentPayment::create([
            'agent_id'       => $invoice->agent_id,
            'order_id'       => $invoice->order_id,
            'invoice_id'     => $invoice->id,
            'amount'         => -$refundAmount,
            'currency'       => $invoice->currency,
            'status'         => 'refunded',
            'payment_method' => $refundMethod,
            'payment_type'   => 'refund',
            'paid_at'        => now(),
            'meta'           => [
                'type' => 'refund',
                'notes' => $notes,
                'stripe_refund_id' => $stripeRefundId,
                'refund_items' => $refundItems,
                'tax_rate' => $invoice->tax_rate,
            ],
        ]);

        $newRefunded = round((float) $invoice->refunded_amount + $refundAmount, 2);
        $remainingPaid = round((float) $invoice->paid_amount - $newRefunded, 2);

        $invoice->update([
            'refunded_amount' => $newRefunded,
            'status' => $remainingPaid <= 0.0 ? 'refunded' : 'partially_refunded'
        ]);

        if ($remainingPaid <= 0.0) {
            foreach ($invoice->items as $item) {
                if ($item->orderService) {
                    $item->orderService->update(['payment_status' => 'REFUNDED']);
                }
            }
        }

        try {
            SyncRefundToQuickBooks::dispatch($invoice->id, $refundAmount);
        } catch (\Throwable $e) {
            Log::error('Failed to dispatch SyncRefundToQuickBooks job on cancellation: ' . $e->getMessage());
        }
    }

    /**
     * Send cancellation emails for the ENTIRE order.
     */
    protected function sendCancellationEmails(Order $order, float $fee, ?string $reason): void
    {
        try {
            $order->cancellation_fee = $fee;
            $order->cancellation_reason = $reason;

            app(\App\Services\EmailDispatchService::class)->dispatch('order_cancelled', $order);
        } catch (\Throwable $e) {
            Log::error('Failed to send order cancellation emails via dispatch service: ' . $e->getMessage());
        }
    }

    /**
     * Send cancellation emails for a SINGLE service cancellation.
     */
    protected function sendSingleServiceCancellationEmails(Order $order, OrderService $orderService, ?Vendor $vendor, float $fee, ?string $reason, ?OrderSlot $slot = null): void
    {
        try {
            $serviceName = $orderService->service->name ?? 'Service';

            if (!$slot) {
                $slot = new OrderSlot([
                    'order_id' => $order->id,
                    'service_id' => $orderService->service_id,
                    'vendor_id' => $vendor?->id,
                    'date' => now()->toDateString(),
                    'start_time' => 'N/A',
                    'end_time' => 'N/A',
                ]);
            }
            $slot->setRelation('order', $order);
            if ($orderService->service) {
                $slot->setRelation('service', $orderService->service);
            }
            if ($vendor) {
                $slot->setRelation('vendor', $vendor);
            }

            $recipients = [];
            
            // 1. Admin
            $adminEmail = $order->organization ? $order->organization->contact_email : null;
            if (!$adminEmail) {
                $adminEmail = config('mail.from.address', 'support@bcfpsoftware.com');
            }
            $recipients[] = [
                'email' => $adminEmail,
                'name' => 'Admin',
                'role' => 'admin',
            ];

            // 2. Agent (skip self-notification when an agent/sub-account cancels)
            $cancelledBy = auth()->user();
            $isAgentCancelling = $cancelledBy instanceof \App\Models\Agent
                || $cancelledBy instanceof \App\Models\SubAccount;
            if (!$isAgentCancelling && $order->agent && $order->agent->email) {
                $recipients[] = [
                    'email' => $order->agent->email,
                    'name' => trim($order->agent->first_name . ' ' . $order->agent->last_name),
                    'role' => 'agent',
                    'model' => $order->agent,
                ];
            }

            // 3. Affected Vendor only
            if ($vendor && !empty($vendor->email)) {
                $recipients[] = [
                    'email' => $vendor->email,
                    'name' => trim($vendor->first_name . ' ' . $vendor->last_name),
                    'role' => 'vendor',
                    'model' => $vendor,
                ];
            }

            app(\App\Services\EmailDispatchService::class)->dispatch('slot_cancelled', $slot, [
                'recipients' => $recipients,
                'data' => [
                    'cancellation_fee' => $fee > 0 ? $fee : null,
                    'cancellation_reason' => $reason,
                    'service_name' => $serviceName,
                ]
            ]);
        } catch (\Throwable $e) {
            Log::error('Failed to send single service cancellation emails via dispatch service: ' . $e->getMessage());
        }
    }
}
