<?php

namespace App\Services;

use App\Models\Invoice;
use App\Models\Order;
use App\Models\OrderService;
use Stripe\Exception\InvalidRequestException;

class StripeCheckoutCancellationService
{
    public function expireOpenSessions(Order $order, ?OrderService $service = null): void
    {
        $organization = $order->organization;
        if (!$organization?->stripe_secret_key && !config('services.stripe.secret')) {
            return;
        }

        $invoices = Invoice::where('order_id', $order->id)->with('items')->get()->keyBy('uuid');
        $sessions = StripeResolverService::clientForOrganization($organization)->checkout->sessions;

        foreach ($sessions->all(['status' => 'open', 'limit' => 100])->autoPagingIterator() as $session) {
            $metadata = $session->metadata;
            if ((string) ($metadata->order_id ?? '') !== (string) $order->id) {
                continue;
            }

            $invoiceUuid = (string) ($metadata->invoice_uuid ?? '');
            $invoice = $invoices->get($invoiceUuid);
            if ($invoice?->isAppointmentFee()) {
                continue;
            }

            $serviceUuid = (string) ($metadata->service_id ?? '');
            $includesService = $service && $invoice?->items->contains(
                fn ($item) => (int) $item->order_service_id === (int) $service->id
            );
            if ($service && $serviceUuid !== $service->uuid
                && !($serviceUuid === '' && !$invoice)
                && !$includesService) {
                continue;
            }

            try {
                $sessions->expire($session->id);
            } catch (InvalidRequestException $exception) {
                // An already expired session is harmless. A session completed during
                // cancellation must settle before cancellation can recalculate payments.
                if ($sessions->retrieve($session->id)->status !== 'expired') {
                    throw $exception;
                }
            }
        }
    }
}
