<?php

namespace App\Services;

use App\Exceptions\OrganizationStripeNotConfiguredException;
use App\Models\Organization;
use Stripe\StripeClient;
use Illuminate\Support\Facades\Log;

/**
 * StripeResolverService
 *
 * Strict BYO Stripe — Zero platform fallback.
 *
 * Each organization MUST configure its own Stripe account to process automated
 * payments, invoices, refunds, vendor Connect onboarding, and vendor payouts.
 * The platform (Tojuco) Stripe account is NEVER used for organization transactions.
 */
class StripeResolverService
{
    /**
     * Resolve a StripeClient strictly for the given organization.
     * Throws OrganizationStripeNotConfiguredException when the org has not configured BYO Stripe.
     *
     * @param  Organization|null  $organization
     * @return StripeClient
     *
     * @throws OrganizationStripeNotConfiguredException
     */
    public static function clientForOrganization(?Organization $organization): StripeClient
    {
        $secretKey = self::secretKeyForOrganization($organization);
        if (empty($secretKey)) {
            Log::warning('BYO Stripe not configured for organization — refusing platform fallback', [
                'organization_id' => $organization?->id,
                'organization_slug' => $organization?->slug,
            ]);
            throw new OrganizationStripeNotConfiguredException();
        }

        return new StripeClient($secretKey);
    }

    /**
     * Resolve the Stripe secret key strictly for an organization.
     * Returns null if the organization has not configured its own secret key.
     *
     * @param  Organization|null  $organization
     * @return string|null
     */
    public static function secretKeyForOrganization(?Organization $organization): ?string
    {
        if ($organization && !empty($organization->stripe_secret_key)) {
            return $organization->stripe_secret_key;
        }

        return null;
    }

    /**
     * Resolve the Stripe webhook signing secret strictly for an organization.
     * Returns null if the organization has not configured its own webhook secret.
     *
     * @param  Organization|null  $organization
     * @return string|null
     */
    public static function webhookSecretForOrganization(?Organization $organization): ?string
    {
        if ($organization && !empty($organization->stripe_webhook_secret)) {
            return $organization->stripe_webhook_secret;
        }

        return null;
    }

    /**
     * Build the Stripe Dashboard URL for a Connect transfer scoped to the
     * organization's Stripe account (test vs live).
     *
     * @param  Organization|null  $organization
     * @param  string  $transferId
     * @return string
     */
    public static function dashboardTransferUrl(?Organization $organization, string $transferId): string
    {
        $key = (string) ($organization?->stripe_secret_key ?? '');
        $isTest = str_starts_with($key, 'sk_test_') || str_starts_with($key, 'rk_test_');
        $base = $isTest
            ? 'https://dashboard.stripe.com/test/connect/transfers'
            : 'https://dashboard.stripe.com/connect/transfers';

        return $base . '/' . $transferId;
    }

    /**
     * Resolve the Stripe publishable key strictly for an organization.
     *
     * @param  Organization|null  $organization
     * @return string|null
     */
    public static function publishableKeyForOrganization(?Organization $organization): ?string
    {
        if ($organization && !empty($organization->stripe_publishable_key)) {
            return $organization->stripe_publishable_key;
        }

        return null;
    }

    /**
     * Determine whether an organization has a secret key configured (BYO mode).
     *
     * @param  Organization|null  $organization
     * @return bool
     */
    public static function isUsingOwnStripe(?Organization $organization): bool
    {
        return $organization !== null && !empty($organization->stripe_secret_key);
    }

    /**
     * Determine whether an organization has completed all required BYO Stripe fields.
     *
     * @param  Organization|null  $organization
     * @return bool
     */
    public static function isSetupComplete(?Organization $organization): bool
    {
        return $organization !== null
            && !empty($organization->stripe_publishable_key)
            && !empty($organization->stripe_secret_key)
            && !empty($organization->stripe_webhook_secret);
    }

    /**
     * Return human-readable names of missing Stripe setup fields for an organization.
     *
     * @param  Organization|null  $organization
     * @return array<int, string>
     */
    public static function missingSetupFields(?Organization $organization): array
    {
        $missing = [];
        if (!$organization || empty($organization->stripe_publishable_key)) {
            $missing[] = 'Publishable Key';
        }
        if (!$organization || empty($organization->stripe_secret_key)) {
            $missing[] = 'Secret Key';
        }
        if (!$organization || empty($organization->stripe_webhook_secret)) {
            $missing[] = 'Webhook Signing Secret';
        }

        return $missing;
    }

    /**
     * Infer Stripe mode ('sandbox', 'live', 'unconfigured', or 'unknown') from a key prefix.
     *
     * @param  string|null  $key
     * @return string
     */
    public static function modeFromKey(?string $key): string
    {
        if (empty($key)) {
            return 'unconfigured';
        }

        $trimmed = trim($key);
        if (preg_match('/^(sk|rk|pk)_test_/', $trimmed)) {
            return 'sandbox';
        }
        if (preg_match('/^(sk|rk|pk)_live_/', $trimmed)) {
            return 'live';
        }

        return 'unknown';
    }

    /**
     * Resolve the active Stripe mode strictly for an organization (never falls back to platform).
     *
     * @param  Organization|null  $organization
     * @return string
     */
    public static function modeForOrganization(?Organization $organization): string
    {
        return self::modeFromKey(self::secretKeyForOrganization($organization));
    }

    /**
     * Check whether a publishable key and secret key mix sandbox (test) and live modes.
     *
     * @param  string|null  $publishableKey
     * @param  string|null  $secretKey
     * @return bool
     */
    public static function hasKeyModeMismatch(?string $publishableKey, ?string $secretKey): bool
    {
        if (empty($publishableKey) || empty($secretKey)) {
            return false;
        }

        $pkMode = self::modeFromKey($publishableKey);
        $skMode = self::modeFromKey($secretKey);

        return in_array($pkMode, ['sandbox', 'live'], true)
            && in_array($skMode, ['sandbox', 'live'], true)
            && $pkMode !== $skMode;
    }
}
