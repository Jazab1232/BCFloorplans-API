<?php

namespace App\Services\LegacyMigration;

use App\Mail\LaunchAnnouncementMail;
use App\Models\Agent;
use App\Models\EmailLog;
use App\Models\EmailTemplate;
use App\Models\LegacyMigration\LegacyAnnouncementCampaign;
use App\Models\LegacyMigration\LegacyAnnouncementRecipient;
use App\Models\Organization;
use App\Models\Vendor;
use App\Services\EmailTemplateSanitizerService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Password;
use RuntimeException;
use Throwable;

class LegacyAnnouncementService
{
    public const EVENT_AGENT = 'launch_announcement_agent';
    public const EVENT_VENDOR = 'launch_announcement_vendor';

    public const DEFAULT_SETTINGS = [
        'min_chunk_size' => 5,
        'max_chunk_size' => 12,
        'min_delay_minutes' => 8,
        'max_delay_minutes' => 20,
        'per_email_jitter_min_sec' => 3,
        'per_email_jitter_max_sec' => 7,
        'max_per_hour' => 50,
        'max_per_day' => 250,
        'auto_pause_consecutive_failures' => 5,
        'send_window_start' => '08:00',
        'send_window_end' => '19:00',
        'timezone' => 'America/Vancouver',
    ];

    public function __construct(
        protected EmailTemplateSanitizerService $sanitizer
    ) {}

    public function getAvailableTags(): array
    {
        return [
            ['tag' => '{{first_name}}', 'label' => 'First Name', 'group' => 'Recipient'],
            ['tag' => '{{last_name}}', 'label' => 'Last Name', 'group' => 'Recipient'],
            ['tag' => '{{full_name}}', 'label' => 'Full Name', 'group' => 'Recipient'],
            ['tag' => '{{email}}', 'label' => 'Email Address', 'group' => 'Recipient'],
            ['tag' => '{{company_name}}', 'label' => 'Company / Brokerage', 'group' => 'Recipient'],
            ['tag' => '{{organization_name}}', 'label' => 'Organization Name', 'group' => 'Portal'],
            ['tag' => '{{portal_login_url}}', 'label' => 'Portal Login URL', 'group' => 'Links'],
            ['tag' => '{{setup_password_url}}', 'label' => '1-Click Setup Password URL', 'group' => 'Links'],
            ['tag' => '{{support_email}}', 'label' => 'Support Email', 'group' => 'Portal'],
            [
                'tag' => '{{#if requires_password_setup}}Click here to set your password: {{setup_password_url}}{{else}}Sign in with your existing password at {{portal_login_url}}{{/if}}',
                'label' => 'Conditional: Setup vs Existing Password',
                'group' => 'Logic',
            ],
        ];
    }

    public function getTemplatesAndAudienceStats(int $orgId): array
    {
        $org = Organization::findOrFail($orgId);
        $agentTemplate = $this->getOrSeedTemplate($org, 'agents');
        $vendorTemplate = $this->getOrSeedTemplate($org, 'vendors');

        $agentsMigrated = $this->countEligibleRecipients($orgId, 'agents', 'migrated_only');
        $agentsAllActive = $this->countEligibleRecipients($orgId, 'agents', 'all_active');
        $agentsAlreadySent = $this->countPreviouslyAnnounced($orgId, 'agent');

        $vendorsMigrated = $this->countEligibleRecipients($orgId, 'vendors', 'migrated_only');
        $vendorsAllActive = $this->countEligibleRecipients($orgId, 'vendors', 'all_active');
        $vendorsAlreadySent = $this->countPreviouslyAnnounced($orgId, 'vendor');

        $agentHasMigrated = LegacyLedgerService::targetHasColumn('agents', 'is_legacy_migrated');
        $agentSelect = ['id', 'first_name', 'last_name', 'email'];
        foreach (['company_name', 'requires_password_setup', 'is_legacy_migrated'] as $col) {
            if (LegacyLedgerService::targetHasColumn('agents', $col)) {
                $agentSelect[] = $col;
            }
        }
        $sampleAgentsQ = DB::table('agents')
            ->where('organization_id', $orgId)
            ->where('status', true);
        if ($agentHasMigrated) {
            $sampleAgentsQ->orderByDesc('is_legacy_migrated');
        }
        $sampleAgents = $sampleAgentsQ->orderBy('id')->limit(15)->get($agentSelect);

        $vendorHasMigrated = LegacyLedgerService::targetHasColumn('vendors', 'is_legacy_migrated');
        $vendorSelect = ['id', 'first_name', 'last_name', 'email'];
        foreach (['requires_password_setup', 'is_legacy_migrated'] as $col) {
            if (LegacyLedgerService::targetHasColumn('vendors', $col)) {
                $vendorSelect[] = $col;
            }
        }
        $sampleVendorsQ = DB::table('vendors')
            ->where('organization_id', $orgId)
            ->where('status', true);
        if ($vendorHasMigrated) {
            $sampleVendorsQ->orderByDesc('is_legacy_migrated');
        }
        $sampleVendors = $sampleVendorsQ->orderBy('id')->limit(15)->get($vendorSelect);

        return [
            'templates' => [
                'agents' => [
                    'uuid' => $agentTemplate->uuid,
                    'subject' => $agentTemplate->title,
                    'content' => $agentTemplate->content,
                    'updated_at' => $agentTemplate->updated_at?->toIso8601String(),
                ],
                'vendors' => [
                    'uuid' => $vendorTemplate->uuid,
                    'subject' => $vendorTemplate->title,
                    'content' => $vendorTemplate->content,
                    'updated_at' => $vendorTemplate->updated_at?->toIso8601String(),
                ],
            ],
            'stats' => [
                'agents_migrated' => $agentsMigrated,
                'agents_all_active' => $agentsAllActive,
                'agents_already_announced' => $agentsAlreadySent,
                'vendors_migrated' => $vendorsMigrated,
                'vendors_all_active' => $vendorsAllActive,
                'vendors_already_announced' => $vendorsAlreadySent,
            ],
            'sample_recipients' => [
                'agents' => $sampleAgents,
                'vendors' => $sampleVendors,
            ],
            'available_tags' => $this->getAvailableTags(),
            'default_settings' => self::DEFAULT_SETTINGS,
            'organization' => [
                'id' => $org->id,
                'name' => $org->name,
                'logo' => $org->logo_url ?? $org->logo ?? null,
                'primary_color' => $org->primary_color ?? '#2563EB',
                'email' => $org->from_email ?? $org->email ?? config('services.resend.from_address', 'noreply@tojuco.com'),
                'phone' => $org->phone ?? null,
                'is_whitelabel' => (bool) ($org->is_whitelabel ?? false),
                'portal_url' => $this->resolvePortalBaseUrl($org),
            ],
        ];
    }

    public function getOrSeedTemplate(Organization $org, string $audience): EmailTemplate
    {
        $eventType = $audience === 'vendors' ? self::EVENT_VENDOR : self::EVENT_AGENT;
        $role = $audience === 'vendors' ? 'vendor' : 'agent';

        $existing = EmailTemplate::withoutGlobalScopes()
            ->where('organization_id', $org->id)
            ->where('event_type', $eventType)
            ->orderByDesc('id')
            ->first();

        if ($existing && trim(strip_tags((string) $existing->content)) !== '') {
            return $existing;
        }

        if ($audience === 'vendors') {
            $subject = 'Welcome to the New {{organization_name}} Vendor Portal!';
            $content = <<<'HTML'
<h2 style="margin:0 0 12px 0;font-size:22px;color:#111827;">Hi {{first_name}}, we&rsquo;re live on our new portal!</h2>
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#374151;">We have officially upgraded <strong>{{organization_name}}</strong> to our brand-new scheduling &amp; delivery platform. Your upcoming assignments, work hours, and profile have been moved over so you can hit the ground running.</p>
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#374151;">{{#if requires_password_setup}}To access your account for the first time, please set your password using the secure 1-click link below:<br><br><a href="{{setup_password_url}}" style="display:inline-block;padding:12px 22px;background:#2563EB;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">Set Your Password &amp; Sign In</a>{{else}}You can sign in right away using your <strong>existing password</strong> and email (<strong>{{email}}</strong>):<br><br><a href="{{portal_login_url}}" style="display:inline-block;padding:12px 22px;background:#2563EB;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">Sign In to Vendor Portal</a>{{/if}}</p>
<div style="margin:18px 0;padding:14px 16px;background:#F3F4F6;border-radius:8px;font-size:14px;line-height:1.6;color:#374151;">
  <strong>Quick Day-1 Checklist:</strong>
  <ul style="margin:8px 0 0 18px;padding:0;">
    <li>Connect your Google Calendar so future bookings stay in sync.</li>
    <li>Double-check your working hours and service area.</li>
    <li>Review your upcoming assigned shoots.</li>
  </ul>
</div>
<p style="margin:0;font-size:14px;line-height:1.6;color:#4B5563;">If you have any trouble logging in, simply reply to this email or contact us at <a href="mailto:{{support_email}}">{{support_email}}</a>.</p>
<p style="margin:16px 0 0 0;font-size:14px;color:#111827;">Thanks for being part of the team,<br><strong>{{organization_name}}</strong></p>
HTML;
        } else {
            $subject = 'Welcome to the New {{organization_name}} Portal!';
            $content = <<<'HTML'
<h2 style="margin:0 0 12px 0;font-size:22px;color:#111827;">Hi {{first_name}}, our new booking portal is live!</h2>
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#374151;">We&rsquo;re excited to welcome you to the upgraded <strong>{{organization_name}}</strong> platform! Your account, branding, and upcoming bookings are ready to go &mdash; faster ordering, cleaner tour delivery, and easier invoice tracking all in one place.</p>
<p style="margin:0 0 14px 0;font-size:15px;line-height:1.6;color:#374151;">{{#if requires_password_setup}}To access your account for the first time, click below to create your password:<br><br><a href="{{setup_password_url}}" style="display:inline-block;padding:12px 22px;background:#2563EB;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">Set Your Password &amp; Sign In</a>{{else}}Sign in right away using your <strong>existing password</strong> and email (<strong>{{email}}</strong>):<br><br><a href="{{portal_login_url}}" style="display:inline-block;padding:12px 22px;background:#2563EB;color:#ffffff;text-decoration:none;border-radius:6px;font-weight:600;">Open the New Portal</a>{{/if}}</p>
<div style="margin:18px 0;padding:14px 16px;background:#F3F4F6;border-radius:8px;font-size:14px;line-height:1.6;color:#374151;">
  <strong>What&rsquo;s waiting for you:</strong>
  <ul style="margin:8px 0 0 18px;padding:0;">
    <li>Book new shoots in seconds with live availability.</li>
    <li>Track your upcoming and in-flight orders effortlessly.</li>
    <li>Download media and manage invoices directly from your dashboard.</li>
  </ul>
</div>
<p style="margin:0;font-size:14px;line-height:1.6;color:#4B5563;">Need a hand getting started? Just reply to this email or reach us at <a href="mailto:{{support_email}}">{{support_email}}</a>.</p>
<p style="margin:16px 0 0 0;font-size:14px;color:#111827;">Warm regards,<br><strong>{{organization_name}}</strong></p>
HTML;
        }

        $payload = [
            'organization_id' => $org->id,
            'title' => $subject,
            'content' => $this->sanitizer->sanitize($content),
            'tags' => array_column($this->getAvailableTags(), 'tag'),
            'type' => $eventType,
            'event_type' => $eventType,
            'recipient_type' => [$role],
            'sort_order' => $audience === 'vendors' ? 902 : 901,
            'is_active' => true,
        ];

        if ($existing) {
            $existing->update($payload);
            return $existing->fresh();
        }

        return EmailTemplate::withoutGlobalScopes()->create($payload);
    }

    public function saveTemplate(int $orgId, string $audience, string $subject, string $content): EmailTemplate
    {
        if (!in_array($audience, ['agents', 'vendors'], true)) {
            throw new RuntimeException("Invalid audience: {$audience}");
        }
        $org = Organization::findOrFail($orgId);
        $template = $this->getOrSeedTemplate($org, $audience);

        $template->update([
            'title' => trim($subject),
            'content' => $this->sanitizer->sanitize($content),
            'is_active' => true,
        ]);

        return $template->fresh();
    }

    public function resolvePortalBaseUrl(Organization $org, ?string $override = null, string $audience = 'agents'): string
    {
        $cleanOverride = trim((string) $override);
        if ($cleanOverride !== '' && filter_var($cleanOverride, FILTER_VALIDATE_URL)) {
            return rtrim($cleanOverride, '/');
        }

        if (LegacyLedgerService::targetHasTable('organization_domains')) {
            $domains = DB::table('organization_domains')
                ->where('organization_id', $org->id)
                ->orderBy('id')
                ->get(['domain', 'portal_type']);

            $preferredOrder = $audience === 'vendors'
                ? ['vendor', 'agent', 'admin']
                : ['agent', 'admin', 'vendor'];

            $domain = null;
            foreach ($preferredOrder as $portalType) {
                $match = $domains->firstWhere('portal_type', $portalType);
                if ($match && !empty($match->domain)) {
                    $domain = (string) $match->domain;
                    break;
                }
            }
            if (!$domain) {
                $fallbackMatch = $domains->first(fn ($d) => ($d->portal_type ?? '') !== 'tours' && !empty($d->domain));
                if ($fallbackMatch) {
                    $domain = (string) $fallbackMatch->domain;
                }
            }
            if ($domain) {
                $d = trim($domain);
                return str_starts_with($d, 'http') ? rtrim($d, '/') : 'https://' . rtrim($d, '/');
            }
        }

        $fallback = (string) (config('app.frontend_url') ?: env('FRONTEND_URL') ?: config('app.url') ?: 'https://app.bcfloorplans.com');
        return rtrim($fallback, '/');
    }

    public function buildPlaceholderData(
        Organization $org,
        string $audience,
        object $recipient,
        ?string $portalBaseUrl = null,
        bool $generateRealToken = false
    ): array {
        $role = $audience === 'vendors' ? 'vendor' : 'agent';
        $baseUrl = $this->resolvePortalBaseUrl($org, $portalBaseUrl, $audience);
        $email = strtolower(trim((string) ($recipient->email ?? '')));
        $firstName = trim((string) ($recipient->first_name ?? ''));
        $lastName = trim((string) ($recipient->last_name ?? ''));
        $fullName = trim("{$firstName} {$lastName}") ?: ($recipient->name ?? $email);
        if ($firstName === '') {
            $firstName = explode(' ', $fullName)[0] ?: 'there';
        }

        $needsSetup = !empty($recipient->requires_password_setup);
        $loginUrl = $role === 'vendor' ? "{$baseUrl}/login?role=vendor" : "{$baseUrl}/login";

        $setupUrl = '';
        if ($needsSetup) {
            if ($generateRealToken && !empty($recipient->recipient_id ?? $recipient->id ?? null)) {
                $targetId = (int) ($recipient->recipient_id ?? $recipient->id);
                $model = $role === 'vendor'
                    ? Vendor::withoutGlobalScopes()->find($targetId)
                    : Agent::withoutGlobalScopes()->find($targetId);
                if ($model) {
                    $token = Password::createToken($model);
                    $setupUrl = "{$baseUrl}/reset-password?token=" . urlencode($token)
                        . '&email=' . urlencode($email)
                        . "&role={$role}";
                }
            }
            if ($setupUrl === '') {
                $setupUrl = "{$baseUrl}/reset-password?token=PREVIEW-TOKEN&email=" . urlencode($email) . "&role={$role}";
            }
        }

        return [
            'first_name' => $firstName,
            'last_name' => $lastName,
            'full_name' => $fullName,
            'email' => $email,
            'company_name' => trim((string) ($recipient->company_name ?? '')),
            'organization_name' => (string) $org->name,
            'portal_login_url' => $loginUrl,
            'setup_password_url' => $setupUrl,
            'support_email' => (string) ($org->email ?? $org->from_email ?? config('services.resend.from_address', 'noreply@tojuco.com')),
            'requires_password_setup' => $needsSetup ? '1' : '',
        ];
    }

    public function previewTemplate(
        int $orgId,
        string $audience,
        string $subject,
        string $content,
        ?int $sampleRecipientId = null,
        ?string $portalBaseUrl = null
    ): array {
        $org = Organization::findOrFail($orgId);
        $sample = $this->resolveSampleRecipient($orgId, $audience, $sampleRecipientId);
        $data = $this->buildPlaceholderData($org, $audience, $sample, $portalBaseUrl, false);

        return [
            'subject' => EmailTemplate::replacePlaceholders($subject, $data),
            'html' => EmailTemplate::replacePlaceholders($content, $data),
            'sample_recipient' => [
                'id' => $sample->id ?? null,
                'name' => $data['full_name'],
                'email' => $data['email'],
                'requires_password_setup' => !empty($sample->requires_password_setup),
            ],
        ];
    }

    public function sendTestEmail(
        int $orgId,
        string $audience,
        string $subject,
        string $content,
        string $testEmail,
        ?int $sampleRecipientId = null,
        ?string $portalBaseUrl = null,
        ?string $replyTo = null
    ): array {
        $org = Organization::findOrFail($orgId);
        $sample = $this->resolveSampleRecipient($orgId, $audience, $sampleRecipientId);
        $data = $this->buildPlaceholderData($org, $audience, $sample, $portalBaseUrl, false);
        $renderedSubject = '[TEST] ' . EmailTemplate::replacePlaceholders($subject, $data);
        $renderedHtml = EmailTemplate::replacePlaceholders($this->sanitizer->sanitize($content), $data);
        [$fromEmail, $fromName] = $this->resolveFromAddress($org);

        $mailable = new LaunchAnnouncementMail(
            $renderedHtml,
            $renderedSubject,
            $org,
            $audience === 'vendors' ? 'vendor' : 'agent',
            $fromEmail,
            $fromName,
            $replyTo ?: ($org->email ?? null)
        );

        Mail::to(strtolower(trim($testEmail)))->send($mailable);
        $this->logEmailSafe($orgId, ($audience === 'vendors' ? self::EVENT_VENDOR : self::EVENT_AGENT) . '_test', $audience === 'vendors' ? 'vendor' : 'agent', $testEmail, $fromEmail, $renderedSubject, 'sent', null, ['test' => true]);

        return ['to' => strtolower(trim($testEmail)), 'subject' => $renderedSubject];
    }

    public function createAndStartCampaign(int $orgId, array $payload, ?int $userId = null): LegacyAnnouncementCampaign
    {
        if (!LegacyLedgerService::targetHasTable('legacy_announcement_campaigns') || !LegacyLedgerService::targetHasTable('legacy_announcement_recipients')) {
            throw new RuntimeException('Announcement tables are not migrated yet. Please run "php artisan migrate --force" on the API server.');
        }

        $org = Organization::findOrFail($orgId);
        $audience = in_array(($payload['audience'] ?? 'agents'), ['agents', 'vendors'], true)
            ? (string) $payload['audience']
            : 'agents';
        $role = $audience === 'vendors' ? 'vendor' : 'agent';
        $scope = in_array(($payload['recipient_scope'] ?? 'migrated_only'), ['migrated_only', 'all_active', 'selected'], true)
            ? (string) $payload['recipient_scope']
            : 'migrated_only';
        $skipPrev = (bool) ($payload['skip_previously_announced'] ?? true);

        $template = $this->getOrSeedTemplate($org, $audience);
        $subject = trim((string) ($payload['subject'] ?? $template->title));
        $bodyHtml = trim((string) ($payload['body_html'] ?? $template->content));
        if ($subject === '' || $bodyHtml === '') {
            throw new RuntimeException('Email subject and body cannot be empty.');
        }

        $settings = $this->normalizeSettings($payload['settings'] ?? [], $org);
        $rows = $this->collectRecipients(
            $orgId,
            $audience,
            $scope,
            $skipPrev,
            $payload['selection_filter'] ?? null,
            isset($payload['max_records']) && (int) $payload['max_records'] > 0 ? (int) $payload['max_records'] : null
        );

        if (empty($rows)) {
            throw new RuntimeException(
                'No eligible recipients matched your criteria (check scope, email validity, or "Skip already-announced").'
            );
        }

        // Domain-mix shuffle so providers (@gmail.com, @remax.net, etc.) are spread across waves
        $ordered = $this->interleaveByDomain($rows);
        $sanitizedHtml = $this->sanitizer->sanitize($bodyHtml);
        [$defaultFromEmail, $defaultFromName] = $this->resolveFromAddress($org);

        return DB::transaction(function () use ($orgId, $userId, $audience, $role, $subject, $sanitizedHtml, $payload, $defaultFromName, $org, $scope, $skipPrev, $settings, $ordered) {
            $campaign = LegacyAnnouncementCampaign::create([
                'organization_id' => $orgId,
                'created_by_user_id' => $userId,
                'audience' => $audience,
                'status' => 'running',
                'subject' => $subject,
                'body_html' => $sanitizedHtml,
                'from_name' => trim((string) ($payload['from_name'] ?? '')) ?: $defaultFromName,
                'reply_to' => trim((string) ($payload['reply_to'] ?? '')) ?: ($org->email ?? null),
                'recipient_scope' => $scope,
                'skip_previously_announced' => $skipPrev,
                'settings_json' => $settings,
                'total_recipients' => count($ordered),
                'sent_count' => 0,
                'failed_count' => 0,
                'skipped_count' => 0,
                'consecutive_failures' => 0,
                'batches_completed' => 0,
                'last_batch_size' => 0,
                'next_batch_at' => now(),
                'started_at' => now(),
            ]);

            $now = now();
            $insertBatch = [];
            foreach ($ordered as $r) {
                $insertBatch[] = [
                    'campaign_id' => $campaign->id,
                    'organization_id' => $orgId,
                    'recipient_type' => $role,
                    'recipient_id' => (int) $r['id'],
                    'email' => $r['email'],
                    'name' => $r['name'],
                    'company_name' => $r['company_name'],
                    'requires_password_setup' => (bool) $r['requires_password_setup'],
                    'status' => 'pending',
                    'attempts' => 0,
                    'created_at' => $now,
                    'updated_at' => $now,
                ];
                if (count($insertBatch) >= 500) {
                    DB::table('legacy_announcement_recipients')->insert($insertBatch);
                    $insertBatch = [];
                }
            }
            if (!empty($insertBatch)) {
                DB::table('legacy_announcement_recipients')->insert($insertBatch);
            }

            return $campaign->fresh();
        });
    }

    /**
     * Called every minute by Laravel Scheduler (`announcements:process-campaigns`).
     */
    public function processDueCampaigns(bool $allowSleepJitter = true): array
    {
        $now = now();
        $campaigns = LegacyAnnouncementCampaign::where('status', 'running')
            ->where(function ($q) use ($now) {
                $q->whereNull('next_batch_at')->orWhere('next_batch_at', '<=', $now);
            })
            ->orderBy('id')
            ->get();

        $results = [];
        foreach ($campaigns as $campaign) {
            $results[] = $this->processCampaignBatch($campaign, $allowSleepJitter, false);
        }
        return $results;
    }

    /**
     * Process ONE randomized, domain-safe wave of pending recipients for a campaign.
     */
    public function processCampaignBatch(
        LegacyAnnouncementCampaign $campaign,
        bool $allowSleepJitter = true,
        bool $forceIgnoreSchedule = false
    ): array {
        $campaign->refresh();
        if ($campaign->status !== 'running') {
            return ['campaign_uuid' => $campaign->uuid, 'status' => $campaign->status, 'sent' => 0, 'failed' => 0];
        }

        $settings = array_merge(self::DEFAULT_SETTINGS, $campaign->settings_json ?? []);
        $tz = (string) ($settings['timezone'] ?? 'America/Vancouver');
        $org = Organization::find($campaign->organization_id);
        if (!$org) {
            $campaign->update(['status' => 'auto_paused', 'pause_reason' => 'Organization no longer exists.', 'next_batch_at' => null]);
            return ['campaign_uuid' => $campaign->uuid, 'status' => 'auto_paused', 'sent' => 0, 'failed' => 0];
        }

        // 1. Optional business-hours send window check
        if (!$forceIgnoreSchedule && !empty($settings['send_window_start']) && !empty($settings['send_window_end'])) {
            $nextWindow = $this->computeOutsideSendWindowTime(
                (string) $settings['send_window_start'],
                (string) $settings['send_window_end'],
                $tz
            );
            if ($nextWindow !== null) {
                $campaign->update(['next_batch_at' => $nextWindow]);
                return [
                    'campaign_uuid' => $campaign->uuid,
                    'status' => 'waiting_window',
                    'next_batch_at' => $nextWindow->toIso8601String(),
                    'sent' => 0,
                    'failed' => 0,
                ];
            }
        }

        // 2. Hourly and daily caps check
        $maxPerHour = max(1, (int) ($settings['max_per_hour'] ?? 50));
        $maxPerDay = max(1, (int) ($settings['max_per_day'] ?? 250));

        $sentLastHour = DB::table('legacy_announcement_recipients')
            ->where('organization_id', $campaign->organization_id)
            ->where('status', 'sent')
            ->where('sent_at', '>=', now()->subHour())
            ->count();

        $sentLastDay = DB::table('legacy_announcement_recipients')
            ->where('organization_id', $campaign->organization_id)
            ->where('status', 'sent')
            ->where('sent_at', '>=', now()->subDay())
            ->count();

        $remainingHour = $maxPerHour - $sentLastHour;
        $remainingDay = $maxPerDay - $sentLastDay;
        $available = min($remainingHour, $remainingDay);

        if ($available <= 0) {
            $delayMin = $remainingDay <= 0 ? 60 : 15;
            $nextTry = now()->addMinutes($delayMin);
            $campaign->update(['next_batch_at' => $nextTry]);
            return [
                'campaign_uuid' => $campaign->uuid,
                'status' => $remainingDay <= 0 ? 'daily_cap_reached' : 'hourly_cap_reached',
                'next_batch_at' => $nextTry->toIso8601String(),
                'sent' => 0,
                'failed' => 0,
            ];
        }

        // 3. Pick a random small chunk size
        $minChunk = max(1, (int) ($settings['min_chunk_size'] ?? 5));
        $maxChunk = max($minChunk, (int) ($settings['max_chunk_size'] ?? 12));
        $chunkTarget = min($available, random_int($minChunk, $maxChunk));

        $pending = LegacyAnnouncementRecipient::where('campaign_id', $campaign->id)
            ->where('status', 'pending')
            ->orderBy('id')
            ->limit($chunkTarget)
            ->get();

        if ($pending->isEmpty()) {
            $campaign->update([
                'status' => 'completed',
                'finished_at' => now(),
                'next_batch_at' => null,
            ]);
            return ['campaign_uuid' => $campaign->uuid, 'status' => 'completed', 'sent' => 0, 'failed' => 0];
        }

        [$fromEmail, $defaultFromName] = $this->resolveFromAddress($org);
        $fromName = $campaign->from_name ?: $defaultFromName;
        $eventType = $campaign->audience === 'vendors' ? self::EVENT_VENDOR : self::EVENT_AGENT;
        $role = $campaign->audience === 'vendors' ? 'vendor' : 'agent';
        $autoPauseLimit = max(1, (int) ($settings['auto_pause_consecutive_failures'] ?? 5));
        $jitterMin = max(0, (int) ($settings['per_email_jitter_min_sec'] ?? 3));
        $jitterMax = max($jitterMin, (int) ($settings['per_email_jitter_max_sec'] ?? 7));
        $portalOverride = $settings['portal_base_url'] ?? null;

        $batchNumber = $campaign->batches_completed + 1;
        $sentInBatch = 0;
        $failedInBatch = 0;
        $processedIdx = 0;
        $totalInBatch = $pending->count();
        $tripped = false;

        foreach ($pending as $recipient) {
            $processedIdx++;
            $recipient->update(['status' => 'sending', 'batch_number' => $batchNumber, 'attempts' => $recipient->attempts + 1]);

            try {
                $parts = explode(' ', trim((string) $recipient->name), 2);
                $dto = (object) [
                    'id' => $recipient->recipient_id,
                    'recipient_id' => $recipient->recipient_id,
                    'first_name' => $parts[0] ?? '',
                    'last_name' => $parts[1] ?? '',
                    'name' => $recipient->name,
                    'email' => $recipient->email,
                    'company_name' => $recipient->company_name,
                    'requires_password_setup' => $recipient->requires_password_setup,
                ];

                $data = $this->buildPlaceholderData($org, $campaign->audience, $dto, $portalOverride, true);
                $renderedSubject = EmailTemplate::replacePlaceholders($campaign->subject, $data);
                $renderedHtml = EmailTemplate::replacePlaceholders($campaign->body_html, $data);

                $mailable = new LaunchAnnouncementMail(
                    $renderedHtml,
                    $renderedSubject,
                    $org,
                    $role,
                    $fromEmail,
                    $fromName,
                    $campaign->reply_to ?: ($org->email ?? null)
                );

                Mail::to($recipient->email)->send($mailable);

                $recipient->update(['status' => 'sent', 'sent_at' => now(), 'error_message' => null]);
                $campaign->sent_count++;
                $campaign->consecutive_failures = 0;
                $sentInBatch++;

                $this->logEmailSafe($campaign->organization_id, $eventType, $role, $recipient->email, $fromEmail, $renderedSubject, 'sent', null, [
                    'campaign_uuid' => $campaign->uuid,
                    'batch_number' => $batchNumber,
                ]);
            } catch (Throwable $e) {
                $errMsg = mb_substr($e->getMessage(), 0, 500);
                $recipient->update(['status' => 'failed', 'error_message' => $errMsg]);
                $campaign->failed_count++;
                $campaign->consecutive_failures++;
                $failedInBatch++;

                $this->logEmailSafe($campaign->organization_id, $eventType, $role, $recipient->email, $fromEmail, $campaign->subject, 'failed', $errMsg, [
                    'campaign_uuid' => $campaign->uuid,
                    'batch_number' => $batchNumber,
                ]);

                if ($campaign->consecutive_failures >= $autoPauseLimit) {
                    $campaign->status = 'auto_paused';
                    $campaign->pause_reason = "Auto-paused after {$campaign->consecutive_failures} consecutive delivery failure(s) to protect domain reputation. Last error: {$errMsg}";
                    $campaign->next_batch_at = null;
                    $tripped = true;
                    break;
                }
            }

            if ($allowSleepJitter && !app()->runningUnitTests() && $processedIdx < $totalInBatch && $jitterMax > 0) {
                sleep(random_int($jitterMin, $jitterMax));
            }
        }

        $campaign->batches_completed = $batchNumber;
        $campaign->last_batch_size = $processedIdx;
        $campaign->last_batch_at = now();

        if (!$tripped && $campaign->status === 'running') {
            $remainingPending = LegacyAnnouncementRecipient::where('campaign_id', $campaign->id)
                ->where('status', 'pending')
                ->count();

            if ($remainingPending === 0) {
                $campaign->status = 'completed';
                $campaign->finished_at = now();
                $campaign->next_batch_at = null;
            } else {
                $minDelay = max(1, (int) ($settings['min_delay_minutes'] ?? 8));
                $maxDelay = max($minDelay, (int) ($settings['max_delay_minutes'] ?? 20));
                $campaign->next_batch_at = now()
                    ->addMinutes(random_int($minDelay, $maxDelay))
                    ->addSeconds(random_int(0, 59));
            }
        }

        $campaign->save();

        return [
            'campaign_uuid' => $campaign->uuid,
            'status' => $campaign->status,
            'batch_number' => $batchNumber,
            'batch_size' => $processedIdx,
            'sent' => $sentInBatch,
            'failed' => $failedInBatch,
            'next_batch_at' => $campaign->next_batch_at?->toIso8601String(),
        ];
    }

    public function pauseCampaign(LegacyAnnouncementCampaign $campaign): LegacyAnnouncementCampaign
    {
        if ($campaign->status === 'running') {
            $campaign->update([
                'status' => 'paused',
                'pause_reason' => 'Paused manually by admin.',
                'next_batch_at' => null,
            ]);
        }
        return $campaign->fresh();
    }

    public function resumeCampaign(LegacyAnnouncementCampaign $campaign): LegacyAnnouncementCampaign
    {
        if (in_array($campaign->status, ['paused', 'auto_paused'], true)) {
            $campaign->update([
                'status' => 'running',
                'pause_reason' => null,
                'consecutive_failures' => 0,
                'next_batch_at' => now(),
            ]);
        }
        return $campaign->fresh();
    }

    public function cancelCampaign(LegacyAnnouncementCampaign $campaign): LegacyAnnouncementCampaign
    {
        if (!in_array($campaign->status, ['completed', 'cancelled'], true)) {
            DB::table('legacy_announcement_recipients')
                ->where('campaign_id', $campaign->id)
                ->where('status', 'pending')
                ->update(['status' => 'skipped', 'updated_at' => now()]);

            $campaign->update([
                'status' => 'cancelled',
                'finished_at' => now(),
                'next_batch_at' => null,
            ]);
        }
        return $campaign->fresh();
    }

    public function retryFailedRecipients(LegacyAnnouncementCampaign $campaign): LegacyAnnouncementCampaign
    {
        $resetCount = DB::table('legacy_announcement_recipients')
            ->where('campaign_id', $campaign->id)
            ->where('status', 'failed')
            ->update(['status' => 'pending', 'error_message' => null, 'updated_at' => now()]);

        if ($resetCount > 0) {
            $campaign->update([
                'status' => 'running',
                'failed_count' => max(0, $campaign->failed_count - $resetCount),
                'consecutive_failures' => 0,
                'pause_reason' => null,
                'finished_at' => null,
                'next_batch_at' => now(),
            ]);
        }

        return $campaign->fresh();
    }

    protected function collectRecipients(
        int $orgId,
        string $audience,
        string $scope,
        bool $skipPrev,
        ?string $selectionFilter,
        ?int $maxRecords
    ): array {
        $table = $audience === 'vendors' ? 'vendors' : 'agents';
        $role = $audience === 'vendors' ? 'vendor' : 'agent';

        $select = ['id', 'first_name', 'last_name', 'email'];
        if (LegacyLedgerService::targetHasColumn($table, 'requires_password_setup')) {
            $select[] = 'requires_password_setup';
        }
        if (LegacyLedgerService::targetHasColumn($table, 'company_name')) {
            $select[] = 'company_name';
        }

        $q = DB::table($table)
            ->where('organization_id', $orgId)
            ->where('status', true);

        if ($scope === 'migrated_only') {
            $mappedIds = LegacyLedgerService::targetHasTable('legacy_migration_maps')
                ? DB::table('legacy_migration_maps')
                    ->where('organization_id', $orgId)
                    ->where('entity_type', $role)
                    ->pluck('new_id')
                    ->map(fn ($id) => (int) $id)
                    ->all()
                : [];

            $q->where(function ($sub) use ($mappedIds, $table) {
                $hasCond = false;
                if (LegacyLedgerService::targetHasColumn($table, 'is_legacy_migrated')) {
                    $sub->where('is_legacy_migrated', true);
                    $hasCond = true;
                }
                if (!empty($mappedIds)) {
                    $sub->orWhereIn('id', $mappedIds);
                    $hasCond = true;
                }
                if (!$hasCond) {
                    $sub->whereRaw('1 = 0');
                }
            });
        } elseif ($scope === 'selected') {
            $tokens = array_values(array_unique(array_filter(array_map('trim', preg_split('/[\s,;]+/', (string) $selectionFilter) ?: []))));
            $emails = [];
            $ids = [];
            foreach ($tokens as $tok) {
                if (str_contains($tok, '@')) {
                    $emails[] = strtolower($tok);
                } elseif (ctype_digit($tok)) {
                    $ids[] = (int) $tok;
                }
            }
            if (!empty($emails) || !empty($ids)) {
                $q->where(function ($sub) use ($emails, $ids) {
                    if (!empty($emails)) {
                        $sub->whereIn(DB::raw('LOWER(email)'), $emails);
                    }
                    if (!empty($ids)) {
                        $sub->orWhereIn('id', $ids);
                    }
                });
            }
        }

        $rows = $q->orderBy('id')->get($select);

        $alreadySentEmails = [];
        if ($skipPrev && LegacyLedgerService::targetHasTable('legacy_announcement_recipients')) {
            $alreadySentEmails = array_flip(
                DB::table('legacy_announcement_recipients')
                    ->where('organization_id', $orgId)
                    ->where('recipient_type', $role)
                    ->where('status', 'sent')
                    ->pluck('email')
                    ->map(fn ($e) => strtolower(trim((string) $e)))
                    ->all()
            );
        }

        $seen = [];
        $result = [];
        foreach ($rows as $row) {
            $email = strtolower(trim((string) ($row->email ?? '')));
            if ($email === '' || !filter_var($email, FILTER_VALIDATE_EMAIL)) {
                continue;
            }
            if (isset($seen[$email]) || isset($alreadySentEmails[$email])) {
                continue;
            }
            $seen[$email] = true;
            $name = trim(((string) ($row->first_name ?? '')) . ' ' . ((string) ($row->last_name ?? '')));
            $result[] = [
                'id' => (int) $row->id,
                'email' => $email,
                'name' => $name !== '' ? $name : $email,
                'company_name' => trim((string) ($row->company_name ?? '')),
                'requires_password_setup' => (bool) ($row->requires_password_setup ?? false),
            ];

            if ($maxRecords !== null && count($result) >= $maxRecords) {
                break;
            }
        }

        return $result;
    }

    /**
     * Shuffle within each email domain bucket, then interleave round-robin
     * so we never blast the same email provider (e.g. Gmail / Outlook / Remax) back-to-back.
     */
    protected function interleaveByDomain(array $rows): array
    {
        $buckets = [];
        foreach ($rows as $row) {
            $parts = explode('@', $row['email']);
            $domain = strtolower($parts[1] ?? 'unknown');
            $buckets[$domain][] = $row;
        }
        foreach ($buckets as &$list) {
            shuffle($list);
        }
        unset($list);

        $domainKeys = array_keys($buckets);
        shuffle($domainKeys);

        $interleaved = [];
        $added = true;
        while ($added) {
            $added = false;
            foreach ($domainKeys as $d) {
                if (!empty($buckets[$d])) {
                    $interleaved[] = array_shift($buckets[$d]);
                    $added = true;
                }
            }
        }

        return $interleaved;
    }

    protected function normalizeSettings(array $input, Organization $org): array
    {
        $merged = array_merge(self::DEFAULT_SETTINGS, $input);
        $minChunk = max(1, min(100, (int) ($merged['min_chunk_size'] ?? 5)));
        $maxChunk = max($minChunk, min(100, (int) ($merged['max_chunk_size'] ?? 12)));
        $minDelay = max(1, min(180, (int) ($merged['min_delay_minutes'] ?? 8)));
        $maxDelay = max($minDelay, min(240, (int) ($merged['max_delay_minutes'] ?? 20)));
        $jMin = max(0, min(30, (int) ($merged['per_email_jitter_min_sec'] ?? 3)));
        $jMax = max($jMin, min(60, (int) ($merged['per_email_jitter_max_sec'] ?? 7)));

        return [
            'min_chunk_size' => $minChunk,
            'max_chunk_size' => $maxChunk,
            'min_delay_minutes' => $minDelay,
            'max_delay_minutes' => $maxDelay,
            'per_email_jitter_min_sec' => $jMin,
            'per_email_jitter_max_sec' => $jMax,
            'max_per_hour' => max(1, min(1000, (int) ($merged['max_per_hour'] ?? 50))),
            'max_per_day' => max(1, min(5000, (int) ($merged['max_per_day'] ?? 250))),
            'auto_pause_consecutive_failures' => max(1, min(50, (int) ($merged['auto_pause_consecutive_failures'] ?? 5))),
            'send_window_start' => trim((string) ($merged['send_window_start'] ?? '')),
            'send_window_end' => trim((string) ($merged['send_window_end'] ?? '')),
            'timezone' => trim((string) ($merged['timezone'] ?? 'America/Vancouver')) ?: 'America/Vancouver',
            'portal_base_url' => $this->resolvePortalBaseUrl($org, $input['portal_base_url'] ?? null),
        ];
    }

    protected function computeOutsideSendWindowTime(string $startHm, string $endHm, string $tz): ?Carbon
    {
        if (!preg_match('/^\d{2}:\d{2}$/', $startHm) || !preg_match('/^\d{2}:\d{2}$/', $endHm)) {
            return null;
        }
        try {
            $localNow = Carbon::now($tz);
            $start = $localNow->copy()->setTimeFromTimeString($startHm);
            $end = $localNow->copy()->setTimeFromTimeString($endHm);
            if ($end->lte($start)) {
                return null;
            }
            if ($localNow->lt($start)) {
                return $start->addMinutes(random_int(0, 5))->utc();
            }
            if ($localNow->gt($end)) {
                return $start->addDay()->addMinutes(random_int(0, 5))->utc();
            }
        } catch (Throwable) {
            return null;
        }
        return null;
    }

    protected function countEligibleRecipients(int $orgId, string $audience, string $scope): int
    {
        return count($this->collectRecipients($orgId, $audience, $scope, false, null, null));
    }

    protected function countPreviouslyAnnounced(int $orgId, string $role): int
    {
        if (!LegacyLedgerService::targetHasTable('legacy_announcement_recipients')) {
            return 0;
        }
        return DB::table('legacy_announcement_recipients')
            ->where('organization_id', $orgId)
            ->where('recipient_type', $role)
            ->where('status', 'sent')
            ->distinct()
            ->count('email');
    }

    protected function resolveSampleRecipient(int $orgId, string $audience, ?int $sampleId = null): object
    {
        $table = $audience === 'vendors' ? 'vendors' : 'agents';
        $select = ['id', 'first_name', 'last_name', 'email'];
        if (LegacyLedgerService::targetHasColumn($table, 'requires_password_setup')) {
            $select[] = 'requires_password_setup';
        }
        if (LegacyLedgerService::targetHasColumn($table, 'company_name')) {
            $select[] = 'company_name';
        }

        if ($sampleId) {
            $row = DB::table($table)->where('organization_id', $orgId)->where('id', $sampleId)->first($select);
            if ($row) {
                return $row;
            }
        }

        $migratedQ = DB::table($table)
            ->where('organization_id', $orgId)
            ->where('status', true);
        if (LegacyLedgerService::targetHasColumn($table, 'is_legacy_migrated')) {
            $migratedQ->orderByDesc('is_legacy_migrated');
        }
        $migrated = $migratedQ->orderBy('id')->first($select);

        if ($migrated) {
            return $migrated;
        }

        return (object) [
            'id' => 0,
            'first_name' => 'Alex',
            'last_name' => 'Sample',
            'email' => $audience === 'vendors' ? 'vendor.sample@example.com' : 'agent.sample@example.com',
            'company_name' => 'Sample Realty Group',
            'requires_password_setup' => false,
        ];
    }

    protected function resolveFromAddress(Organization $org): array
    {
        $defaultFromEmail = (string) config('services.resend.from_address', config('mail.from.address', 'noreply@tojuco.com'));
        $defaultFromName = (string) config('services.resend.from_name', config('mail.from.name', 'Tojuco Solutions'));

        if ($org->is_whitelabel && !empty($org->from_email)) {
            return [(string) $org->from_email, (string) ($org->from_name ?: $org->name)];
        }

        return [$defaultFromEmail, "{$org->name} (via {$defaultFromName})"];
    }

    protected function logEmailSafe(
        int $orgId,
        string $eventType,
        string $role,
        string $toEmail,
        string $fromEmail,
        string $subject,
        string $status,
        ?string $errorMessage,
        array $metadata = []
    ): void {
        try {
            EmailLog::create([
                'organization_id' => $orgId,
                'event_type' => $eventType,
                'recipient_role' => $role,
                'to_email' => strtolower(trim($toEmail)),
                'from_email' => $fromEmail,
                'subject' => $subject,
                'status' => $status,
                'error_message' => $errorMessage,
                'metadata' => $metadata,
            ]);
        } catch (Throwable $e) {
            Log::warning('LegacyAnnouncementService: failed writing EmailLog', ['error' => $e->getMessage()]);
        }
    }
}
