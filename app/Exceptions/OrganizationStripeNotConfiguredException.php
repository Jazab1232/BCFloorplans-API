<?php

namespace App\Exceptions;

use Illuminate\Http\JsonResponse;
use RuntimeException;

class OrganizationStripeNotConfiguredException extends RuntimeException
{
    public function __construct(
        string $message = "Payment setup is not complete for this organization. Automated Stripe payments and vendor payouts are unavailable — please configure your organization's Stripe account in Global Settings, or mark invoices paid manually."
    ) {
        parent::__construct($message);
    }

    public function render($request = null): JsonResponse
    {
        return response()->json([
            'status' => false,
            'success' => false,
            'code' => 'STRIPE_NOT_CONFIGURED',
            'error' => $this->getMessage(),
            'message' => $this->getMessage(),
        ], 422);
    }
}
