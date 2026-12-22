<?php

namespace Tests\Unit;

use App\Exceptions\OrganizationStripeNotConfiguredException;
use App\Models\Organization;
use App\Services\StripeResolverService;
use Tests\TestCase;

class StripeIsolationTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        // Even if platform keys are present in ENV/config, they must NEVER be used for orgs.
        config([
            'services.stripe.key' => 'pk_test_platform_key',
            'services.stripe.secret' => 'sk_test_platform_secret',
            'services.stripe.webhook_secret' => 'whsec_platform_secret',
        ]);
    }

    public function test_resolves_org_keys_when_byo_is_configured(): void
    {
        $org = new Organization([
            'slug' => 'acme',
            'stripe_publishable_key' => 'pk_live_org_key',
            'stripe_secret_key' => 'sk_live_org_secret',
            'stripe_webhook_secret' => 'whsec_org_secret',
        ]);

        $this->assertTrue(StripeResolverService::isUsingOwnStripe($org));
        $this->assertTrue(StripeResolverService::isSetupComplete($org));
        $this->assertSame([], StripeResolverService::missingSetupFields($org));
        $this->assertSame('pk_live_org_key', StripeResolverService::publishableKeyForOrganization($org));
        $this->assertSame('sk_live_org_secret', StripeResolverService::secretKeyForOrganization($org));
        $this->assertSame('whsec_org_secret', StripeResolverService::webhookSecretForOrganization($org));
        $this->assertSame('live', StripeResolverService::modeForOrganization($org));
    }

    public function test_never_falls_back_to_platform_keys_when_org_is_not_byo(): void
    {
        $org = new Organization([
            'slug' => 'no-stripe-org',
        ]);

        $this->assertFalse(StripeResolverService::isUsingOwnStripe($org));
        $this->assertFalse(StripeResolverService::isSetupComplete($org));
        $this->assertSame(
            ['Publishable Key', 'Secret Key', 'Webhook Signing Secret'],
            StripeResolverService::missingSetupFields($org)
        );
        $this->assertNull(StripeResolverService::publishableKeyForOrganization($org));
        $this->assertNull(StripeResolverService::secretKeyForOrganization($org));
        $this->assertNull(StripeResolverService::webhookSecretForOrganization($org));
        $this->assertSame('unconfigured', StripeResolverService::modeForOrganization($org));

        $this->assertNull(StripeResolverService::secretKeyForOrganization(null));
        $this->assertNull(StripeResolverService::webhookSecretForOrganization(null));
        $this->assertSame('unconfigured', StripeResolverService::modeForOrganization(null));
    }

    public function test_client_for_organization_throws_422_exception_when_unconfigured(): void
    {
        $org = new Organization(['slug' => 'unconfigured']);

        try {
            StripeResolverService::clientForOrganization($org);
            $this->fail('Expected OrganizationStripeNotConfiguredException to be thrown.');
        } catch (OrganizationStripeNotConfiguredException $e) {
            $response = $e->render();
            $this->assertSame(422, $response->getStatusCode());
            $payload = $response->getData(true);
            $this->assertSame('STRIPE_NOT_CONFIGURED', $payload['code']);
            $this->assertFalse($payload['success']);
        }
    }

    public function test_partial_byo_setup_reports_missing_fields_without_leaking_platform_secrets(): void
    {
        $org = new Organization([
            'slug' => 'byo-partial',
            'stripe_publishable_key' => 'pk_test_org_key',
            'stripe_secret_key' => 'sk_test_org_secret',
            'stripe_webhook_secret' => null,
        ]);

        $this->assertTrue(StripeResolverService::isUsingOwnStripe($org));
        $this->assertFalse(StripeResolverService::isSetupComplete($org));
        $this->assertSame(['Webhook Signing Secret'], StripeResolverService::missingSetupFields($org));
        $this->assertNull(StripeResolverService::webhookSecretForOrganization($org));
        $this->assertSame('sandbox', StripeResolverService::modeForOrganization($org));
    }

    public function test_dashboard_transfer_url_respects_byo_test_and_live_keys(): void
    {
        $testOrg = new Organization([
            'slug' => 'byo-test',
            'stripe_secret_key' => 'sk_test_org_secret',
        ]);
        $liveOrg = new Organization([
            'slug' => 'byo-live',
            'stripe_secret_key' => 'sk_live_org_secret',
        ]);
        $rkTestOrg = new Organization([
            'slug' => 'byo-rk-test',
            'stripe_secret_key' => 'rk_test_org_secret',
        ]);

        $this->assertSame(
            'https://dashboard.stripe.com/test/connect/transfers/tr_123',
            StripeResolverService::dashboardTransferUrl($testOrg, 'tr_123')
        );
        $this->assertSame(
            'https://dashboard.stripe.com/test/connect/transfers/tr_789',
            StripeResolverService::dashboardTransferUrl($rkTestOrg, 'tr_789')
        );
        $this->assertSame(
            'https://dashboard.stripe.com/connect/transfers/tr_456',
            StripeResolverService::dashboardTransferUrl($liveOrg, 'tr_456')
        );
    }

    public function test_has_key_mode_mismatch(): void
    {
        $this->assertTrue(StripeResolverService::hasKeyModeMismatch('pk_test_abc', 'sk_live_xyz'));
        $this->assertTrue(StripeResolverService::hasKeyModeMismatch('pk_live_abc', 'rk_test_xyz'));
        $this->assertFalse(StripeResolverService::hasKeyModeMismatch('pk_test_abc', 'sk_test_xyz'));
        $this->assertFalse(StripeResolverService::hasKeyModeMismatch('pk_live_abc', 'sk_live_xyz'));
        $this->assertFalse(StripeResolverService::hasKeyModeMismatch('pk_live_abc', null));
        $this->assertFalse(StripeResolverService::hasKeyModeMismatch(null, 'sk_test_xyz'));
    }
}
