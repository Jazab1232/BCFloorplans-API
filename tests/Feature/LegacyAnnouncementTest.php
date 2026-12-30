<?php

namespace Tests\Feature;

use App\Mail\LaunchAnnouncementMail;
use App\Models\Organization;
use App\Models\User;
use App\Services\LegacyMigration\LegacyAnnouncementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class LegacyAnnouncementTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $org;
    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->org = Organization::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'BC Floor Plans',
            'slug' => 'bcf',
            'email' => 'support@bcfloorplans.test',
        ]);

        $this->admin = User::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Admin User',
            'email' => 'admin@bcfloorplans.test',
            'password' => Hash::make('Secret123!'),
            'organization_id' => null,
        ]);

        $roleId = DB::table('roles')->insertGetId([
            'name' => 'agent',
            'guard_name' => 'web',
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Seed 6 migrated agents across different email domains (1 requires_password_setup)
        $agents = [
            ['Alice', 'One', 'alice@gmail.com', false],
            ['Bob', 'Two', 'bob@gmail.com', true],
            ['Carol', 'Three', 'carol@remax.test', false],
            ['Dave', 'Four', 'dave@outlook.com', false],
            ['Eve', 'Five', 'eve@yahoo.com', false],
            ['Frank', 'Six', 'frank@remax.test', false],
        ];
        foreach ($agents as [$fn, $ln, $email, $needsSetup]) {
            DB::table('agents')->insert([
                'uuid' => (string) Str::uuid(),
                'organization_id' => $this->org->id,
                'role_id' => $roleId,
                'first_name' => $fn,
                'last_name' => $ln,
                'email' => $email,
                'password' => Hash::make('Pass1234!'),
                'status' => true,
                'is_legacy_migrated' => true,
                'requires_password_setup' => $needsSetup,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }
    }

    public function test_template_seeding_preview_conditional_and_test_email(): void
    {
        Mail::fake();

        // Seed whitelabel domains (actual schema has NO is_primary column)
        DB::table('organization_domains')->insert([
            [
                'organization_id' => $this->org->id,
                'domain' => 'agent.bcfloorplans.test',
                'portal_type' => 'agent',
                'created_at' => now(),
                'updated_at' => now(),
            ],
            [
                'organization_id' => $this->org->id,
                'domain' => 'vendor.bcfloorplans.test',
                'portal_type' => 'vendor',
                'created_at' => now(),
                'updated_at' => now(),
            ],
        ]);

        $service = app(LegacyAnnouncementService::class);

        $data = $service->getTemplatesAndAudienceStats($this->org->id);
        $this->assertEquals(6, $data['stats']['agents_migrated']);
        $this->assertNotEmpty($data['templates']['agents']['subject']);
        $this->assertNotEmpty($data['templates']['vendors']['subject']);
        $this->assertEquals('https://agent.bcfloorplans.test', $data['organization']['portal_url']);
        $this->assertEquals('https://vendor.bcfloorplans.test', $service->resolvePortalBaseUrl($this->org, null, 'vendors'));

        // Save custom template with conditional password branch
        $saved = $service->saveTemplate(
            $this->org->id,
            'agents',
            'Live Now: {{organization_name}}',
            '<p>Hi {{first_name}}, {{#if requires_password_setup}}SETUP={{setup_password_url}}{{else}}LOGIN={{portal_login_url}}{{/if}}</p>'
        );
        $this->assertEquals('Live Now: {{organization_name}}', $saved->title);

        // Preview with bcrypt agent -> LOGIN branch
        $aliceId = (int) DB::table('agents')->where('email', 'alice@gmail.com')->value('id');
        $prevAlice = $service->previewTemplate($this->org->id, 'agents', $saved->title, $saved->content, $aliceId);
        $this->assertEquals('Live Now: BC Floor Plans', $prevAlice['subject']);
        $this->assertStringContainsString('LOGIN=', $prevAlice['html']);
        $this->assertStringNotContainsString('SETUP=', $prevAlice['html']);

        // Preview with OTP agent -> SETUP branch
        $bobId = (int) DB::table('agents')->where('email', 'bob@gmail.com')->value('id');
        $prevBob = $service->previewTemplate($this->org->id, 'agents', $saved->title, $saved->content, $bobId);
        $this->assertStringContainsString('SETUP=', $prevBob['html']);
        $this->assertStringNotContainsString('LOGIN=', $prevBob['html']);

        // Send test email
        $service->sendTestEmail($this->org->id, 'agents', $saved->title, $saved->content, 'qa@bcfloorplans.test', $aliceId);
        Mail::assertSent(LaunchAnnouncementMail::class, fn ($m) => $m->hasTo('qa@bcfloorplans.test') && str_starts_with($m->subjectText, '[TEST] '));
    }

    public function test_randomized_chunk_sending_caps_skip_previous_and_lifecycle(): void
    {
        Mail::fake();
        $service = app(LegacyAnnouncementService::class);

        $campaign = $service->createAndStartCampaign($this->org->id, [
            'audience' => 'agents',
            'subject' => 'Welcome {{first_name}}',
            'body_html' => '<p>Hello {{first_name}}</p>',
            'recipient_scope' => 'migrated_only',
            'skip_previously_announced' => true,
            'settings' => [
                'min_chunk_size' => 2,
                'max_chunk_size' => 3,
                'min_delay_minutes' => 8,
                'max_delay_minutes' => 15,
                'max_per_hour' => 50,
                'max_per_day' => 250,
                'send_window_start' => '',
                'send_window_end' => '',
            ],
        ], $this->admin->id);

        $this->assertEquals('running', $campaign->status);
        $this->assertEquals(6, $campaign->total_recipients);

        // Wave 1: sends between 2 and 3 emails and schedules next wave in [8, 16] min
        $w1 = $service->processCampaignBatch($campaign, false, true);
        $this->assertGreaterThanOrEqual(2, $w1['sent']);
        $this->assertLessThanOrEqual(3, $w1['sent']);
        $this->assertNotNull($w1['next_batch_at']);
        $campaign->refresh();
        $this->assertEquals('running', $campaign->status);
        $this->assertGreaterThanOrEqual(7, now()->diffInMinutes($campaign->next_batch_at, false));

        // Pause & Resume
        $campaign = $service->pauseCampaign($campaign);
        $this->assertEquals('paused', $campaign->status);
        $campaign = $service->resumeCampaign($campaign);
        $this->assertEquals('running', $campaign->status);

        // Drain remaining waves
        for ($i = 0; $i < 6; $i++) {
            $campaign->refresh();
            if ($campaign->status === 'completed') {
                break;
            }
            $service->processCampaignBatch($campaign, false, true);
        }

        $campaign->refresh();
        $this->assertEquals('completed', $campaign->status);
        $this->assertEquals(6, $campaign->sent_count);
        Mail::assertSent(LaunchAnnouncementMail::class, 6);

        // Second campaign with skip_previously_announced = true -> 0 eligible!
        $this->expectException(\RuntimeException::class);
        $service->createAndStartCampaign($this->org->id, [
            'audience' => 'agents',
            'subject' => 'Duplicate Check',
            'body_html' => '<p>Should not queue</p>',
            'recipient_scope' => 'migrated_only',
            'skip_previously_announced' => true,
        ], $this->admin->id);
    }

    public function test_auto_pause_circuit_breaker_on_consecutive_failures(): void
    {
        Mail::shouldReceive('to')
            ->andThrow(new \RuntimeException('SMTP connection refused'));

        $service = app(LegacyAnnouncementService::class);
        $campaign = $service->createAndStartCampaign($this->org->id, [
            'audience' => 'agents',
            'subject' => 'Welcome',
            'body_html' => '<p>Hi</p>',
            'recipient_scope' => 'migrated_only',
            'skip_previously_announced' => false,
            'settings' => [
                'min_chunk_size' => 5,
                'max_chunk_size' => 5,
                'auto_pause_consecutive_failures' => 3,
                'send_window_start' => '',
                'send_window_end' => '',
            ],
        ], $this->admin->id);

        $res = $service->processCampaignBatch($campaign, false, true);
        $this->assertEquals('auto_paused', $res['status']);
        $this->assertEquals(3, $res['failed']);
        $campaign->refresh();
        $this->assertEquals('auto_paused', $campaign->status);
        $this->assertStringContainsString('3 consecutive delivery failure', (string) $campaign->pause_reason);
    }
}
