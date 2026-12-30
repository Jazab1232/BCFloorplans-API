<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use Illuminate\Http\Request;
use Stripe\StripeClient;
use App\Models\Organization;
use App\Models\Vendor;
use App\Services\StripeResolverService;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Validator;

class VendorStripeConnectController extends Controller
{
    /**
     * Create or get Stripe Express account and return onboarding link.
     */
    public function createOrGetAccountLink(Request $request)
    {   
        $validator = Validator::make($request->all(), [
            'vendor_id' => 'nullable|string',
            'return_url' => 'nullable|url',
            'refresh_url' => 'nullable|url',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => $validator->errors()->first(),
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = auth()->user();

        if ($user instanceof Vendor) {
            // Vendor connecting their own Stripe account
            if ($request->filled('vendor_id') && $request->vendor_id !== $user->uuid) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized to connect Stripe for another vendor.',
                    'message' => 'Unauthorized to connect Stripe for another vendor.',
                ], 403);
            }
            $vendor = $user;
        } elseif ($user) {
            // Admin (or other authorized staff) connecting on behalf of a vendor
            if (!$request->filled('vendor_id')) {
                return response()->json([
                    'success' => false,
                    'error' => 'vendor_id is required when connecting Stripe on behalf of a vendor.',
                    'message' => 'vendor_id is required when connecting Stripe on behalf of a vendor.',
                ], 400);
            }

            $vendor = is_numeric($request->vendor_id)
                ? Vendor::find((int) $request->vendor_id)
                : Vendor::where('uuid', $request->vendor_id)->first();

            if (!$vendor) {
                return response()->json([
                    'success' => false,
                    'error' => 'Vendor not found.',
                    'message' => 'Vendor not found.',
                ], 404);
            }
        } else {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized.',
                'message' => 'Unauthorized.',
            ], 401);
        }

        $organization = $vendor->organization_id
            ? Organization::find($vendor->organization_id)
            : null;
        if (!$organization && app()->bound('current_organization_id') && app('current_organization_id')) {
            $organization = Organization::find(app('current_organization_id'));
        }

        $stripeKey = StripeResolverService::secretKeyForOrganization($organization);
        if (empty($stripeKey)) {
            Log::warning('BYO Stripe not configured for vendor Connect onboarding.', [
                'organization_id' => $organization?->id,
                'vendor_uuid' => $vendor->uuid,
            ]);
            return (new \App\Exceptions\OrganizationStripeNotConfiguredException())->render($request);
        }

        $stripe = StripeResolverService::clientForOrganization($organization);

        try {
            // Auto-recover if vendor's stored stripe_account_id belongs to a different
            // Stripe account (e.g. org switched to BYO after vendor onboarded on platform).
            if (!empty($vendor->stripe_account_id)) {
                try {
                    $stripe->accounts->retrieve($vendor->stripe_account_id);
                } catch (\Stripe\Exception\InvalidRequestException | \Stripe\Exception\PermissionException $mismatch) {
                    Log::warning('Vendor Stripe Connect account not accessible on org Stripe account; resetting to re-onboard.', [
                        'vendor_uuid' => $vendor->uuid,
                        'old_stripe_account_id' => $vendor->stripe_account_id,
                        'organization_id' => $organization?->id,
                        'error' => $mismatch->getMessage(),
                    ]);
                    $vendor->stripe_account_id = null;
                }
            }

            $createdWithV2 = false;

            // Create a new Stripe connected account via Accounts v2 API if not exists
            if (empty($vendor->stripe_account_id)) {
                $accountId = $this->createV2ConnectedAccount($stripeKey, $stripe, $vendor, $organization);

                $vendor->stripe_account_id = $accountId;
                $vendor->save();
                $createdWithV2 = true;
            }

            $frontendUrl = config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000'));
            $origin = $request->headers->get('Origin');
            $baseFrontendUrl = (!empty($origin) && filter_var($origin, FILTER_VALIDATE_URL))
                ? rtrim($origin, '/')
                : rtrim($frontendUrl, '/');
            $returnUrl = $request->get('return_url') ?: ($baseFrontendUrl . '/dashboard/settings?stripe=success');
            $refreshUrl = $request->get('refresh_url') ?: ($baseFrontendUrl . '/dashboard/settings?stripe=refresh');

            // Generate an onboarding link (v2 for v2 accounts, with v1 fallback for legacy accounts)
            $onboardingUrl = $this->createOnboardingLink(
                $stripeKey,
                $stripe,
                $vendor->stripe_account_id,
                $returnUrl,
                $refreshUrl,
                $createdWithV2
            );

            return response()->json([
                'success' => true,
                'url' => $onboardingUrl,
            ]);

        } catch (\Exception $e) {
            Log::error('Stripe onboarding error for vendor ' . $vendor->uuid . ': ' . $e->getMessage());

            if (str_contains(strtolower($e->getMessage()), 'signed up for connect')) {
                $connectMessage = "Stripe Connect is not enabled on this organization's Stripe account. Please enable Connect in your Stripe Dashboard first.";
                return response()->json([
                    'success' => false,
                    'error' => $connectMessage,
                    'message' => $connectMessage,
                ], 422);
            }

            return response()->json([
                'success' => false,
                'error' => 'Stripe onboarding failed: ' . $e->getMessage(),
                'message' => 'Stripe onboarding failed: ' . $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Stripe redirects here after successful onboarding.
     */
    public function onboardingSuccess()
    {
        $frontendUrl = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/') . '/dashboard/settings?stripe=success';

        return redirect()->away($frontendUrl);
    }

    public function onboardingRefresh()
    {
        $frontendUrl = rtrim(config('app.frontend_url', env('FRONTEND_URL', 'http://localhost:3000')), '/') . '/dashboard/settings?stripe=refresh';

        return redirect()->away($frontendUrl);
    }

    /**
     * Return the vendor's real Stripe Connect onboarding status by checking Stripe.
     */
    public function status(Request $request)
    {
        $user = auth()->user();

        if ($user instanceof Vendor) {
            if ($request->filled('vendor_id') && $request->vendor_id !== $user->uuid) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unauthorized to view Stripe status for another vendor.',
                ], 403);
            }
            $vendor = $user;
        } elseif ($user) {
            if (!$request->filled('vendor_id')) {
                return response()->json([
                    'success' => false,
                    'message' => 'vendor_id is required when checking Stripe status on behalf of a vendor.',
                ], 400);
            }

            $vendor = is_numeric($request->vendor_id)
                ? Vendor::find((int) $request->vendor_id)
                : Vendor::where('uuid', $request->vendor_id)->first();

            if (!$vendor) {
                return response()->json([
                    'success' => false,
                    'message' => 'Vendor not found.',
                ], 404);
            }
        } else {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized.',
            ], 401);
        }

        if (empty($vendor->stripe_account_id)) {
            return response()->json([
                'success' => true,
                'status' => 'not_connected',
                'stripe_account_id' => null,
                'transfers_active' => false,
                'payouts_enabled' => false,
                'charges_enabled' => false,
                'details_submitted' => false,
                'message' => 'No Stripe account connected.',
            ]);
        }

        $organization = $vendor->organization_id
            ? Organization::find($vendor->organization_id)
            : null;
        if (!$organization && app()->bound('current_organization_id') && app('current_organization_id')) {
            $organization = Organization::find(app('current_organization_id'));
        }

        $stripeKey = StripeResolverService::secretKeyForOrganization($organization);
        if (empty($stripeKey)) {
            return response()->json([
                'success' => true,
                'status' => 'incomplete',
                'stripe_account_id' => $vendor->stripe_account_id,
                'transfers_active' => false,
                'payouts_enabled' => false,
                'charges_enabled' => false,
                'details_submitted' => false,
                'message' => 'Organization Stripe keys are not configured.',
            ]);
        }

        try {
            $stripe = StripeResolverService::clientForOrganization($organization);
            $account = $stripe->accounts->retrieve($vendor->stripe_account_id);

            $transfersStatus = $account->capabilities->transfers ?? null;
            $transfersActive = ($transfersStatus === 'active');
            $payoutsEnabled = (bool) ($account->payouts_enabled ?? false);
            $chargesEnabled = (bool) ($account->charges_enabled ?? false);
            $detailsSubmitted = (bool) ($account->details_submitted ?? false);

            $isReady = $transfersActive || ($payoutsEnabled && $detailsSubmitted);

            return response()->json([
                'success' => true,
                'status' => $isReady ? 'connected' : 'incomplete',
                'stripe_account_id' => $vendor->stripe_account_id,
                'transfers_active' => $transfersActive,
                'payouts_enabled' => $payoutsEnabled,
                'charges_enabled' => $chargesEnabled,
                'details_submitted' => $detailsSubmitted,
                'message' => $isReady
                    ? 'Stripe account is connected and ready for payouts.'
                    : 'Stripe onboarding is incomplete. Please finish setup to receive payouts.',
            ]);
        } catch (\Stripe\Exception\InvalidRequestException | \Stripe\Exception\PermissionException $e) {
            return response()->json([
                'success' => true,
                'status' => 'mismatch',
                'stripe_account_id' => $vendor->stripe_account_id,
                'transfers_active' => false,
                'payouts_enabled' => false,
                'charges_enabled' => false,
                'details_submitted' => false,
                'message' => "This vendor's Stripe account does not belong to this organization's Stripe account. Please disconnect and reconnect.",
            ]);
        } catch (\Throwable $e) {
            Log::warning('Failed to fetch vendor Stripe status.', [
                'vendor_uuid' => $vendor->uuid,
                'stripe_account_id' => $vendor->stripe_account_id,
                'error' => $e->getMessage(),
            ]);

            return response()->json([
                'success' => false,
                'status' => 'unknown',
                'stripe_account_id' => $vendor->stripe_account_id,
                'message' => 'Could not verify Stripe status right now.',
            ], 502);
        }
    }

    /**
     * Disconnect a vendor's linked Stripe account from this platform
     * so they can reconnect a new Stripe account under the current organization.
     */
    public function disconnect(Request $request)
    {
        $validator = Validator::make($request->all(), [
            'vendor_id' => 'nullable|string',
        ]);
        if ($validator->fails()) {
            return response()->json([
                'success' => false,
                'error' => $validator->errors()->first(),
                'message' => $validator->errors()->first(),
            ], 400);
        }

        $user = auth()->user();

        if ($user instanceof Vendor) {
            if ($request->filled('vendor_id') && $request->vendor_id !== $user->uuid) {
                return response()->json([
                    'success' => false,
                    'error' => 'Unauthorized to disconnect Stripe for another vendor.',
                    'message' => 'Unauthorized to disconnect Stripe for another vendor.',
                ], 403);
            }
            $vendor = $user;
        } elseif ($user) {
            if (!$request->filled('vendor_id')) {
                return response()->json([
                    'success' => false,
                    'error' => 'vendor_id is required when disconnecting Stripe on behalf of a vendor.',
                    'message' => 'vendor_id is required when disconnecting Stripe on behalf of a vendor.',
                ], 400);
            }

            $vendor = is_numeric($request->vendor_id)
                ? Vendor::find((int) $request->vendor_id)
                : Vendor::where('uuid', $request->vendor_id)->first();

            if (!$vendor) {
                return response()->json([
                    'success' => false,
                    'error' => 'Vendor not found.',
                    'message' => 'Vendor not found.',
                ], 404);
            }
        } else {
            return response()->json([
                'success' => false,
                'error' => 'Unauthorized.',
                'message' => 'Unauthorized.',
            ], 401);
        }

        $oldAccountId = $vendor->stripe_account_id;
        $vendor->stripe_account_id = null;
        $vendor->save();

        Log::info('Vendor disconnected Stripe account.', [
            'vendor_uuid' => $vendor->uuid,
            'old_stripe_account_id' => $oldAccountId,
            'disconnected_by' => $user->uuid ?? $user->id ?? null,
        ]);

        return response()->json([
            'success' => true,
            'message' => 'Stripe account disconnected successfully.',
        ]);
    }

    /**
     * Create a connected recipient account using Stripe Accounts v2 API (POST /v2/core/accounts).
     */
    private function createV2ConnectedAccount(
        string $stripeKey,
        StripeClient $stripe,
        Vendor $vendor,
        ?Organization $organization
    ): string {
        $displayName = trim(($vendor->first_name ?? '') . ' ' . ($vendor->last_name ?? ''));
        if ($displayName === '') {
            $displayName = $vendor->company?->company_name ?: ($vendor->email ?: 'Vendor ' . $vendor->uuid);
        }

        $country = $this->resolveCountryCode($stripe, $vendor, $organization);

        $payload = [
            'display_name' => $displayName,
            'dashboard' => 'express',
            'defaults' => [
                'locales' => [$country === 'ca' ? 'en-CA' : 'en-US'],
                'responsibilities' => [
                    'fees_collector' => 'stripe',
                    'losses_collector' => 'stripe',
                ],
            ],
            'identity' => [
                'entity_type' => 'individual',
            ],
            'configuration' => [
                'merchant' => [
                    'capabilities' => [
                        'card_payments' => [
                            'requested' => true,
                        ],
                    ],
                ],
                'recipient' => [
                    'capabilities' => [
                        'stripe_balance' => [
                            'stripe_transfers' => [
                                'requested' => true,
                            ],
                        ],
                    ],
                ],
            ],
            'metadata' => [
                'vendor_uuid' => (string) $vendor->uuid,
                'organization_id' => $organization ? (string) $organization->id : '',
            ],
        ];

        if (!empty($vendor->email)) {
            $payload['contact_email'] = $vendor->email;
        }

        if ($country !== null) {
            $payload['identity']['country'] = $country;
        }

        $response = Http::withToken($stripeKey)
            ->withHeaders([
                'Stripe-Version' => config('services.stripe.v2_version', '2026-11-18.endive'),
            ])
            ->timeout(20)
            ->connectTimeout(15)
            ->acceptJson()
            ->post('https://api.stripe.com/v2/core/accounts', $payload);

        if (!$response->successful()) {
            $errorMessage = $response->json('error.message')
                ?: ($response->body() ?: 'HTTP ' . $response->status());
            throw new \RuntimeException($errorMessage);
        }

        $accountId = $response->json('id');
        if (empty($accountId)) {
            throw new \RuntimeException('Stripe Accounts v2 did not return an account ID.');
        }

        return $accountId;
    }

    /**
     * Generate a hosted onboarding URL.
     * Uses Accounts v2 Account Links (POST /v2/core/account_links) for new v2 accounts,
     * and falls back to v1 Account Links for existing legacy accounts if needed.
     */
    private function createOnboardingLink(
        string $stripeKey,
        StripeClient $stripe,
        string $accountId,
        string $returnUrl,
        string $refreshUrl,
        bool $isNewV2Account
    ): string {
        $v2Payload = [
            'account' => $accountId,
            'use_case' => [
                'type' => 'account_onboarding',
                'account_onboarding' => [
                    'collection_options' => [
                        'fields' => 'currently_due',
                    ],
                    'return_url' => $returnUrl,
                    'refresh_url' => $refreshUrl,
                ],
            ],
        ];

        $response = Http::withToken($stripeKey)
            ->withHeaders([
                'Stripe-Version' => config('services.stripe.v2_version', '2026-11-18.endive'),
            ])
            ->timeout(20)
            ->connectTimeout(15)
            ->acceptJson()
            ->post('https://api.stripe.com/v2/core/account_links', $v2Payload);

        if ($response->successful()) {
            $url = $response->json('url');
            if (!empty($url)) {
                return $url;
            }
        }

        $v2Error = $response->json('error.message') ?: ('HTTP ' . $response->status());

        // Fallback to v1 account_links for existing legacy v1 connected accounts
        if (!$isNewV2Account) {
            Log::info('Falling back to Stripe v1 account link for existing vendor account.', [
                'account_id' => $accountId,
                'v2_error' => $v2Error,
            ]);

            $accountLink = $stripe->accountLinks->create([
                'account' => $accountId,
                'refresh_url' => $refreshUrl,
                'return_url' => $returnUrl,
                'type' => 'account_onboarding',
            ]);

            return $accountLink->url;
        }

        throw new \RuntimeException($v2Error);
    }

    /**
     * Resolve lowercase ISO 3166-1 alpha-2 country code from vendor, organization, or org Stripe account.
     */
    private function resolveCountryCode(
        StripeClient $stripe,
        Vendor $vendor,
        ?Organization $organization
    ): ?string {
        $candidates = [
            $vendor->homebaseAddress?->country,
            $vendor->addresses()->whereNotNull('country')->value('country'),
            $organization?->country,
        ];

        foreach ($candidates as $candidate) {
            $normalized = $this->normalizeCountryCode($candidate);
            if ($normalized !== null) {
                return $normalized;
            }
        }

        // Fall back to the organization's own Stripe account country
        try {
            $orgAccount = $stripe->accounts->retrieve();
            return $this->normalizeCountryCode($orgAccount->country ?? null);
        } catch (\Throwable $e) {
            Log::warning('Could not determine org Stripe account country for v2 vendor onboarding.', [
                'vendor_uuid' => $vendor->uuid,
                'organization_id' => $organization?->id,
                'error' => $e->getMessage(),
            ]);
            return null;
        }
    }

    private function normalizeCountryCode(?string $country): ?string
    {
        if ($country === null) {
            return null;
        }

        $value = strtolower(trim($country));
        if ($value === '') {
            return null;
        }

        if (preg_match('/^[a-z]{2}$/', $value)) {
            return $value;
        }

        $map = [
            'canada' => 'ca',
            'united states' => 'us',
            'united states of america' => 'us',
            'usa' => 'us',
            'u.s.' => 'us',
            'u.s.a.' => 'us',
            'united kingdom' => 'gb',
            'uk' => 'gb',
            'australia' => 'au',
            'new zealand' => 'nz',
        ];

        return $map[$value] ?? null;
    }
}
