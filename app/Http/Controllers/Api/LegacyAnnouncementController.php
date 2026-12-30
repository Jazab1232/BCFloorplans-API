<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\LegacyMigration\LegacyAnnouncementCampaign;
use App\Models\LegacyMigration\LegacyAnnouncementRecipient;
use App\Models\Organization;
use App\Services\LegacyMigration\LegacyAnnouncementService;
use App\Services\LegacyMigration\LegacyLedgerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Throwable;

class LegacyAnnouncementController extends Controller
{
    public function __construct(
        protected LegacyAnnouncementService $announcements
    ) {}

    public function templates(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        try {
            return response()->json([
                'success' => true,
                'data' => $this->announcements->getTemplatesAndAudienceStats($orgId),
            ]);
        } catch (Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to load launch announcement templates: ' . $e->getMessage(),
            ], 500);
        }
    }

    public function saveTemplate(Request $request, string $audience): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        if (!in_array($audience, ['agents', 'vendors'], true)) {
            return response()->json(['success' => false, 'message' => 'Invalid audience.'], 422);
        }

        $validated = $request->validate([
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
        ]);

        try {
            $template = $this->announcements->saveTemplate($orgId, $audience, $validated['subject'], $validated['content']);
            return response()->json([
                'success' => true,
                'message' => ucfirst($audience) . ' welcome template saved.',
                'data' => [
                    'uuid' => $template->uuid,
                    'subject' => $template->title,
                    'content' => $template->content,
                    'updated_at' => $template->updated_at?->toIso8601String(),
                ],
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function preview(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'audience' => 'required|in:agents,vendors',
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
            'sample_recipient_id' => 'nullable|integer',
            'portal_base_url' => 'nullable|url|max:255',
        ]);

        try {
            $data = $this->announcements->previewTemplate(
                $orgId,
                $validated['audience'],
                $validated['subject'],
                $validated['content'],
                $validated['sample_recipient_id'] ?? null,
                $validated['portal_base_url'] ?? null
            );
            return response()->json(['success' => true, 'data' => $data]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function sendTest(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'audience' => 'required|in:agents,vendors',
            'subject' => 'required|string|max:255',
            'content' => 'required|string',
            'test_email' => 'required|email|max:255',
            'sample_recipient_id' => 'nullable|integer',
            'portal_base_url' => 'nullable|url|max:255',
            'reply_to' => 'nullable|email|max:255',
        ]);

        try {
            $res = $this->announcements->sendTestEmail(
                $orgId,
                $validated['audience'],
                $validated['subject'],
                $validated['content'],
                $validated['test_email'],
                $validated['sample_recipient_id'] ?? null,
                $validated['portal_base_url'] ?? null,
                $validated['reply_to'] ?? null
            );
            return response()->json([
                'success' => true,
                'message' => "Test email sent to {$res['to']}.",
                'data' => $res,
            ]);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function listCampaigns(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        if (!LegacyLedgerService::targetHasTable('legacy_announcement_campaigns')) {
            return response()->json(['success' => true, 'data' => []]);
        }

        $campaigns = LegacyAnnouncementCampaign::with('createdBy:id,first_name,last_name,email')
            ->where('organization_id', $orgId)
            ->orderByDesc('id')
            ->limit(30)
            ->get()
            ->map(function (LegacyAnnouncementCampaign $c) {
                $pending = LegacyAnnouncementRecipient::where('campaign_id', $c->id)->where('status', 'pending')->count();
                $c->setAttribute('pending_count', $pending);
                return $c;
            });

        return response()->json(['success' => true, 'data' => $campaigns]);
    }

    public function startCampaign(Request $request): JsonResponse
    {
        $orgId = $this->resolveAuthorizedOrgId($request);
        if ($orgId instanceof JsonResponse) {
            return $orgId;
        }

        $validated = $request->validate([
            'audience' => 'required|in:agents,vendors',
            'subject' => 'required|string|max:255',
            'body_html' => 'required|string',
            'recipient_scope' => 'required|in:migrated_only,all_active,selected',
            'skip_previously_announced' => 'nullable|boolean',
            'selection_filter' => 'nullable|string|max:5000',
            'max_records' => 'nullable|integer|min:1|max:5000',
            'from_name' => 'nullable|string|max:150',
            'reply_to' => 'nullable|email|max:255',
            'settings' => 'nullable|array',
        ]);

        try {
            $campaign = $this->announcements->createAndStartCampaign($orgId, $validated, $request->user()?->id);
            $campaign->setAttribute('pending_count', $campaign->total_recipients);
            return response()->json([
                'success' => true,
                'message' => "Campaign started for {$campaign->total_recipients} {$campaign->audience}. First random wave will begin on the next scheduler tick.",
                'data' => $campaign,
            ], 201);
        } catch (Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 422);
        }
    }

    public function pauseCampaign(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        return response()->json([
            'success' => true,
            'data' => $this->announcements->pauseCampaign($campaign),
        ]);
    }

    public function resumeCampaign(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        return response()->json([
            'success' => true,
            'data' => $this->announcements->resumeCampaign($campaign),
        ]);
    }

    public function cancelCampaign(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        return response()->json([
            'success' => true,
            'data' => $this->announcements->cancelCampaign($campaign),
        ]);
    }

    public function retryFailed(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        return response()->json([
            'success' => true,
            'data' => $this->announcements->retryFailedRecipients($campaign),
        ]);
    }

    public function sendNextBatchNow(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        $res = $this->announcements->processCampaignBatch($campaign, true, true);
        return response()->json([
            'success' => true,
            'message' => "Wave processed: {$res['sent']} sent, {$res['failed']} failed.",
            'data' => [
                'result' => $res,
                'campaign' => $campaign->fresh(),
            ],
        ]);
    }

    public function recipients(Request $request, string $uuid): JsonResponse
    {
        $campaign = $this->findAuthorizedCampaign($request, $uuid);
        if ($campaign instanceof JsonResponse) {
            return $campaign;
        }

        $query = LegacyAnnouncementRecipient::where('campaign_id', $campaign->id)
            ->orderByRaw("CASE WHEN status = 'failed' THEN 0 WHEN status = 'sending' THEN 1 WHEN status = 'pending' THEN 2 WHEN status = 'sent' THEN 3 ELSE 4 END ASC")
            ->orderBy('id');

        if ($status = $request->query('status')) {
            if (in_array($status, ['pending', 'sending', 'sent', 'failed', 'skipped'], true)) {
                $query->where('status', $status);
            }
        }
        if ($search = trim((string) $request->query('search', ''))) {
            $like = '%' . strtolower($search) . '%';
            $query->where(function ($sub) use ($like) {
                $sub->whereRaw('LOWER(email) LIKE ?', [$like])
                    ->orWhereRaw('LOWER(name) LIKE ?', [$like]);
            });
        }

        $perPage = max(10, min(100, (int) $request->query('per_page', 20)));
        return response()->json([
            'success' => true,
            'data' => $query->paginate($perPage),
        ]);
    }

    protected function findAuthorizedCampaign(Request $request, string $uuid): LegacyAnnouncementCampaign|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $campaign = LegacyAnnouncementCampaign::where('uuid', $uuid)->first();
        if (!$campaign) {
            return response()->json(['success' => false, 'message' => 'Campaign not found.'], 404);
        }

        if ($user->organization_id !== null && (int) $user->organization_id !== (int) $campaign->organization_id) {
            return response()->json(['success' => false, 'message' => 'Unauthorized for this campaign.'], 403);
        }

        return $campaign;
    }

    protected function resolveAuthorizedOrgId(Request $request): int|JsonResponse
    {
        $user = $request->user();
        if (!$user) {
            return response()->json(['success' => false, 'message' => 'Unauthenticated.'], 401);
        }

        $requested = $request->input('organization_id') ?? $request->query('organization_id');
        $isSuperAdmin = $user->organization_id === null;

        if ($requested) {
            $org = is_numeric($requested)
                ? Organization::find((int) $requested)
                : Organization::where('uuid', $requested)->orWhere('slug', $requested)->first();

            if (!$org) {
                return response()->json(['success' => false, 'message' => 'Target organization not found.'], 404);
            }
            if (!$isSuperAdmin && (int) $user->organization_id !== (int) $org->id) {
                return response()->json(['success' => false, 'message' => 'Unauthorized for this organization.'], 403);
            }
            return (int) $org->id;
        }

        if ($user->organization_id) {
            return (int) $user->organization_id;
        }

        if (app()->bound('current_organization_id') && app('current_organization_id')) {
            return (int) app('current_organization_id');
        }

        $defaultOrg = Organization::where('slug', 'bcf')
            ->orWhere('slug', 'bcfloorplans')
            ->orWhere('name', 'like', '%BC Floor%')
            ->first() ?? Organization::first();

        if (!$defaultOrg) {
            return response()->json(['success' => false, 'message' => 'No target organization exists.'], 404);
        }

        return (int) $defaultOrg->id;
    }
}
