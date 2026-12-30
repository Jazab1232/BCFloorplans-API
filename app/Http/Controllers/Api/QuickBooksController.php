<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Services\QuickBooksService;
use App\Models\Order;
use App\Models\Agent;
use App\Models\AgentPayment;
use App\Models\Invoice;
use App\Models\VendorInvoice;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class QuickBooksController extends Controller
{
    protected $quickBooksService;

    public function __construct(QuickBooksService $quickBooksService)
    {
        $this->quickBooksService = $quickBooksService;
    }

    /**
     * Get authorization URL to connect QuickBooks
     */
    public function connect(Request $request): JsonResponse
    {
        try {
            $this->quickBooksService->validateConfig();
            
            $user = Auth::user();
            $redirectBackUrl = $request->query('redirect_back_url')
                ?? $request->header('referer')
                ?? config('app.admin_app', 'https://teams.tojuco.com') . '/dashboard/global-settings';

            // Use a self-contained URL-safe Base64 state token (with cache for fast lookup)
            $statePayload = [
                'user_id' => $user?->id,
                'user_uuid' => $user?->uuid,
                'organization_id' => $user?->organization_id ?? $user?->organization?->id,
                'redirect_back_url' => $redirectBackUrl,
                'nonce' => (string) Str::random(16),
                'ts' => time(),
            ];

            // Generate URL-safe Base64 state token
            $state = rtrim(strtr(base64_encode(json_encode($statePayload)), '+/', '-_'), '=');

            // Store in cache for 30 minutes using MD5 hashed key
            $cacheKey = "qb_st_" . md5($state);
            Cache::put($cacheKey, $statePayload, now()->addMinutes(30));

            Log::info('QB OAuth: connect() initiated', [
                'user_id' => $user?->id,
                'org_id' => $statePayload['organization_id'],
                'redirect_back_url' => $redirectBackUrl,
            ]);

            $authUrl = $this->quickBooksService->getAuthorizationUrl($state);
            
            return response()->json([
                'success' => true,
                'auth_url' => $authUrl,
                'state' => $state,
                'message' => 'Redirect to this URL for QuickBooks authorization'
            ]);
        } catch (\Exception $e) {
            Log::error('QB OAuth: connect() failed', ['error' => $e->getMessage()]);
            return response()->json([
                'success' => false,
                'error' => 'Configuration error: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Handle QuickBooks OAuth callback
     * This is a PUBLIC route (no auth middleware) — Intuit redirects the browser here.
     */
    public function callback(Request $request)
    {
        $code = $request->get('code');
        $realmId = $request->get('realmId');
        $state = $request->get('state');

        Log::info('QB OAuth: callback() hit', [
            'has_code' => !empty($code),
            'has_realmId' => !empty($realmId),
            'has_state' => !empty($state),
            'has_error' => $request->has('error'),
            'all_params' => $request->all(),
        ]);

        $cachedData = null;
        if (!empty($state)) {
            $cacheKey = "qb_st_" . md5($state);
            $cachedData = Cache::get($cacheKey);

            // Backward compatibility lookup
            if (!$cachedData) {
                $cachedData = Cache::get("qb_st_{$state}");
            }

            // Fallback: decode directly from self-contained state token
            if (!$cachedData) {
                try {
                    $decodedJson = base64_decode(strtr($state, '-_', '+/'));
                    $decoded = json_decode($decodedJson, true);
                    if (is_array($decoded) && (!empty($decoded['organization_id']) || !empty($decoded['user_id']) || !empty($decoded['redirect_back_url']))) {
                        $cachedData = $decoded;
                        Log::info('QB OAuth: state successfully decoded from self-contained token', ['cachedData' => $cachedData]);
                    }
                } catch (\Exception $e) {
                    Log::warning('QB OAuth: Failed to decode OAuth state payload: ' . $e->getMessage());
                }
            }
        }

        $defaultUrl = config('app.admin_app', 'https://teams.tojuco.com') . '/dashboard/global-settings';
        $redirectBackUrl = $cachedData['redirect_back_url'] ?? $defaultUrl;
        $separator = parse_url($redirectBackUrl, PHP_URL_QUERY) ? '&' : '?';

        Log::info('QB OAuth: redirect target resolved', [
            'redirect_back_url' => $redirectBackUrl,
            'has_stateData' => !is_null($cachedData),
        ]);

        if ($request->has('error') || $request->has('error_description')) {
            $errorMsg = $request->get('error_description') ?? $request->get('error');
            Log::warning('QB OAuth: Intuit returned error', ['error' => $errorMsg]);
            return redirect()->to($redirectBackUrl . $separator . 'qb_error=' . urlencode($errorMsg));
        }

        if (!$cachedData) {
            Log::warning('QB OAuth: state not found in cache or token', [
                'state' => $state,
            ]);
            return redirect()->to($redirectBackUrl . $separator . 'qb_error=invalid_state');
        }

        if (!$code || !$realmId) {
            Log::warning('QB OAuth: missing code or realmId');
            return redirect()->to($redirectBackUrl . $separator . 'qb_error=missing_parameters');
        }

        try {
            Log::info('QB OAuth: exchanging code for tokens', [
                'org_id' => $cachedData['organization_id'] ?? null,
                'user_id' => $cachedData['user_id'] ?? null,
            ]);

            $this->quickBooksService->handleCallback($code, $realmId, $cachedData);
            
            if (!empty($state)) {
                Cache::forget("qb_st_" . md5($state));
                Cache::forget("qb_st_{$state}");
            }

            Log::info('QB OAuth: SUCCESS — tokens stored, redirecting', [
                'redirect_to' => $redirectBackUrl . $separator . 'qb_success=1',
            ]);

            return redirect()->to($redirectBackUrl . $separator . 'qb_success=1');
        } catch (\Exception $e) {
            Log::error('QB OAuth: handleCallback failed', [
                'error' => $e->getMessage(),
                'trace' => $e->getTraceAsString(),
            ]);
            return redirect()->to($redirectBackUrl . $separator . 'qb_error=' . urlencode($e->getMessage()));
        }
    }

    /**
     * Get QuickBooks connection status with live health verification
     */
    public function status(): JsonResponse
    {
        try {
            $user = Auth::user();
            $organization = $user ? $user->organization : null;
            $tokens = $this->quickBooksService->getStoredTokens($organization);
            
            if (!$tokens) {
                return response()->json([
                    'connected' => false,
                    'message' => 'Not connected to QuickBooks'
                ]);
            }

            // Ensure tokens are fresh (auto-refreshes via 100-day refresh token if 1-hour access token expired)
            $companyName = null;
            $orgCacheKey = ($organization?->id ?? 'default') . '_' . ($tokens['realm_id'] ?? 'none');
            $companyCacheKey = "qb_company_name_{$orgCacheKey}";

            try {
                $dataService = $this->quickBooksService->getDataService($organization);
                $tokens = $this->quickBooksService->getStoredTokens($organization) ?: $tokens;

                $companyName = Cache::get($companyCacheKey);
                if (!$companyName) {
                    $companyInfo = $dataService->getCompanyInfo();
                    if (!$companyInfo) {
                        $lastError = $dataService->getLastError();
                        $errorMsg = $lastError ? ($lastError->getResponseBody() ?: $lastError->getOAuthHelperError()) : 'Failed to retrieve company info';
                        throw new \Exception($errorMsg);
                    }
                    $companyName = $companyInfo->CompanyName ?? 'QuickBooks Company';
                    Cache::put($companyCacheKey, $companyName, 3600);
                }
            } catch (\Exception $healthError) {
                $errMsg = $healthError->getMessage();
                Log::warning('QuickBooks live health check failed: ' . $errMsg);

                // Only mark as disconnected if it's an actual OAuth / authorization failure,
                // NOT on a temporary Intuit sandbox network/cURL timeout.
                $isTimeout = stripos($errMsg, 'cURL error') !== false || stripos($errMsg, 'timed out') !== false;
                $isAuthFailure = !$isTimeout && (
                    stripos($errMsg, 'expired') !== false ||
                    stripos($errMsg, 'invalid_grant') !== false ||
                    stripos($errMsg, 'reconnect') !== false ||
                    stripos($errMsg, 'not connected') !== false ||
                    stripos($errMsg, 'AuthenticationFailed') !== false ||
                    stripos($errMsg, '401') !== false
                );

                if ($isAuthFailure || !$isTimeout) {
                    return response()->json([
                        'connected' => false,
                        'error' => 'Connection to QuickBooks expired or invalid. Please reconnect. (' . $errMsg . ')',
                        'needs_reconnect' => true,
                        'realm_id' => $tokens['realm_id'],
                    ]);
                }

                // Transient network timeout while valid tokens exist: stay connected
                $companyName = Cache::get($companyCacheKey, 'QuickBooks Company');
            }

            return response()->json([
                'connected' => true,
                'company_name' => $companyName,
                'realm_id' => $tokens['realm_id'],
                'access_expires_at' => $tokens['expires_in'],
                'refresh_expires_at' => $tokens['refresh_expires_in'],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'connected' => false,
                'error' => 'Error checking status: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Manually refresh access token
     */
    public function refresh(): JsonResponse
    {
        try {
            $user = Auth::user();
            $newToken = $this->quickBooksService->refreshAccessToken($user->organization);

            return response()->json([
                'success' => true,
                'message' => 'Token refreshed successfully',
                'expires_at' => $newToken->getAccessTokenExpiresAt(),
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Token refresh failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Disconnect from QuickBooks
     */
    public function disconnect(): JsonResponse
    {
        try {
            $this->quickBooksService->revokeAccess();

            return response()->json([
                'success' => true,
                'message' => 'Successfully disconnected from QuickBooks'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Disconnection failed: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get QuickBooks company info
     */
    public function getCompanyInfo(): JsonResponse
    {
        try {
            $dataService = $this->quickBooksService->getDataService();
            $companyInfo = $dataService->getCompanyInfo();

            return response()->json([
                'success' => true,
                'data' => $companyInfo
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get company info: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get active QuickBooks TaxCodes
     */
    public function getTaxCodes(): JsonResponse
    {
        try {
            $taxCodes = $this->quickBooksService->getTaxCodes();

            return response()->json([
                'success' => true,
                'data' => $taxCodes
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to get tax codes: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Create or get QuickBooks customer for authenticated agent
     */
    public function createCustomer(Request $request): JsonResponse
    {
        try {

            
            // Log::info('Creating or retrieving QuickBooks customer for agent ID: ' . Auth::id());
            $agent = Auth::user();
            
            if (!$agent instanceof Agent) {
                return response()->json([
                    'success' => false,
                    'error' => 'Only agents can create customers'
                ], 403);
            }

            $customerId = $this->quickBooksService->getOrCreateCustomer($agent);

            return response()->json([
                'success' => true,
                'message' => 'Customer created/retrieved successfully',
                'customer_id' => $customerId
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create customer: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Manually create invoice for an order
     */
    public function createInvoice(Request $request): JsonResponse
    {
        $request->validate([
            'invoice_uuid' => 'required|exists:invoices,uuid'
        ]);

        try {
            $invoice = \App\Models\Invoice::with(['order.property', 'order.services.service', 'items.orderService.service', 'agent'])
                ->where('uuid', $request->invoice_uuid)
                ->firstOrFail();
            
            if ($invoice->quickbooks_invoice_id) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invoice already exists in QuickBooks',
                    'invoice_id' => $invoice->quickbooks_invoice_id
                ], 400);
            }

            $result = $this->quickBooksService->syncInvoiceToQB($invoice);

            if (!$result) {
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to create invoice. Check logs for details.'
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice created successfully',
                'data' => $result
            ]);

        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => 'Failed to create invoice: ' . $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get invoice details from QuickBooks
     */
    public function getInvoice(Request $request): JsonResponse
    {
        $request->validate([
            'invoice_id' => 'required'
        ]);

        try {
            $invoice = $this->quickBooksService->getInvoice($request->invoice_id);

            if (!$invoice) {
                return response()->json([
                    'success' => false,
                    'error' => 'Invoice not found'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => $invoice
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Void an invoice in QuickBooks
     */
    public function voidInvoice(Request $request): JsonResponse
    {
        $request->validate([
            'invoice_id' => 'required'
        ]);

        try {
            $result = $this->quickBooksService->voidInvoice($request->invoice_id);

            if (!$result) {
                return response()->json([
                    'success' => false,
                    'error' => 'Failed to void invoice'
                ], 500);
            }

            return response()->json([
                'success' => true,
                'message' => 'Invoice voided successfully'
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Resolve the active organization ID from tenant context or authenticated user.
     */
    private function resolveCurrentOrgId(): ?int
    {
        if (app()->bound('current_organization_id') && app('current_organization_id')) {
            return (int) app('current_organization_id');
        }

        $user = Auth::user();
        $orgId = $user ? ($user->organization_id ?? $user->organization?->id) : null;

        return $orgId ? (int) $orgId : null;
    }

    /**
     * Base query for Main / Consolidated paid agent invoices (matches QuickBooksService).
     */
    private function buildMainPaidInvoicesQuery(?int $orgId)
    {
        $query = Invoice::with(['agent', 'order.property'])
            ->whereIn('status', ['paid', 'partially_paid'])
            ->where('total', '>', 0)
            ->where(function ($q) {
                $q->whereRaw('LOWER(notes) LIKE ?', ['%consolidated%'])
                  ->orWhereRaw('LOWER(notes) LIKE ?', ['%add-on service invoice%'])
                  ->orWhere(function ($sub) {
                      $sub->where('agent_type', 'primary')
                          ->where(function ($s2) {
                              $s2->whereNull('notes')
                                 ->orWhereRaw('LOWER(notes) NOT LIKE ?', ['%service invoice%']);
                          });
                  });
            });

        if ($orgId) {
            $query->where('organization_id', $orgId);
        }

        return $query;
    }

    /**
     * Format an Agent Invoice record for the QuickBooks sync queue UI.
     */
    private function formatAgentInvoiceQueueItem(Invoice $inv): array
    {
        $agent = $inv->agent;
        $agentName = $agent
            ? (trim(($agent->first_name ?? '') . ' ' . ($agent->last_name ?? '')) ?: ($agent->email ?? 'Unknown Agent'))
            : 'Unknown Agent';

        $prop = $inv->order?->property;
        $subtitle = $prop
            ? implode(', ', array_filter([$prop->suite ?? null, $prop->address ?? null, $prop->city ?? null]))
            : ($inv->order_id ? "Order #{$inv->order_id}" : '');

        return [
            'key' => "agent:{$inv->uuid}",
            'entity_type' => 'agent_invoice',
            'uuid' => $inv->uuid,
            'id' => $inv->id,
            'invoice_number' => $inv->invoice_number ?? "INV-#{$inv->id}",
            'order_id' => $inv->order_id,
            'recipient_name' => $agentName,
            'subtitle' => $subtitle,
            'amount' => (float) ($inv->paid_amount > 0 ? $inv->paid_amount : $inv->total),
            'total' => (float) $inv->total,
            'currency' => strtoupper($inv->currency ?? 'CAD'),
            'status' => $inv->status,
            'paid_at' => $inv->paid_at?->toIso8601String(),
            'created_at' => $inv->created_at?->toIso8601String(),
            'skipped_at' => $inv->quickbooks_sync_skipped_at?->toIso8601String(),
        ];
    }

    /**
     * Format a Vendor Invoice record for the QuickBooks sync queue UI.
     */
    private function formatVendorInvoiceQueueItem(VendorInvoice $vInv): array
    {
        $vendor = $vInv->vendor;
        $vendorName = $vendor
            ? (trim(($vendor->first_name ?? '') . ' ' . ($vendor->last_name ?? '')) ?: ($vendor->email ?? 'Unknown Vendor'))
            : 'Unknown Vendor';

        $cycleStart = $vInv->cycle_start ? $vInv->cycle_start->format('M j, Y') : null;
        $cycleEnd = $vInv->cycle_end ? $vInv->cycle_end->format('M j, Y') : null;
        $subtitle = ($cycleStart && $cycleEnd) ? "Cycle: {$cycleStart} – {$cycleEnd}" : 'Vendor Payout';

        return [
            'key' => "vendor:{$vInv->uuid}",
            'entity_type' => 'vendor_invoice',
            'uuid' => $vInv->uuid,
            'id' => $vInv->id,
            'invoice_number' => $vInv->invoice_number ?? "VND-#{$vInv->id}",
            'order_id' => null,
            'recipient_name' => $vendorName,
            'subtitle' => $subtitle,
            'amount' => (float) $vInv->total_amount,
            'total' => (float) $vInv->total_amount,
            'currency' => strtoupper($vInv->currency ?? 'CAD'),
            'status' => $vInv->status,
            'paid_at' => $vInv->paid_at?->toIso8601String(),
            'created_at' => $vInv->created_at?->toIso8601String(),
            'skipped_at' => $vInv->quickbooks_sync_skipped_at?->toIso8601String(),
        ];
    }

    /**
     * Get pending, skipped, and synced QuickBooks invoices for selective sync.
     */
    public function getSyncQueue(): JsonResponse
    {
        try {
            $orgId = $this->resolveCurrentOrgId();
            $hasInvoiceSkipCol = Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at');
            $hasVendorSkipCol = Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at');
            $vendorSyncEnabled = (bool) config('quickbooks.vendor_sync_enabled', true);

            $unsyncedPaymentOrderIds = AgentPayment::where('status', 'succeeded')
                ->where('amount', '>', 0)
                ->whereNull('quickbooks_payment_id')
                ->whereNotNull('order_id')
                ->when($orgId, fn ($q) => $q->whereHas('order', fn ($oq) => $oq->where('organization_id', $orgId)))
                ->distinct()
                ->pluck('order_id');

            $pendingAgentQuery = $this->buildMainPaidInvoicesQuery($orgId)
                ->where(function ($q) use ($unsyncedPaymentOrderIds) {
                    $q->whereNull('quickbooks_invoice_id');
                    if ($unsyncedPaymentOrderIds->isNotEmpty()) {
                        $q->orWhereIn('order_id', $unsyncedPaymentOrderIds);
                    }
                });

            if ($hasInvoiceSkipCol) {
                $pendingAgentQuery->whereNull('quickbooks_sync_skipped_at');
            }

            $pendingAgentItems = $pendingAgentQuery
                ->orderByDesc('paid_at')
                ->orderByDesc('id')
                ->limit(100)
                ->get()
                ->map(fn (Invoice $inv) => $this->formatAgentInvoiceQueueItem($inv));

            $pendingVendorItems = collect();
            if ($vendorSyncEnabled) {
                $pendingVendorQuery = VendorInvoice::with('vendor')
                    ->where('status', 'paid')
                    ->where('total_amount', '>', 0)
                    ->where(function ($q) {
                        $q->whereNull('quickbooks_bill_id')
                          ->orWhereNull('quickbooks_bill_payment_id');
                    })
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId));

                if ($hasVendorSkipCol) {
                    $pendingVendorQuery->whereNull('quickbooks_sync_skipped_at');
                }

                $pendingVendorItems = $pendingVendorQuery
                    ->orderByDesc('paid_at')
                    ->orderByDesc('id')
                    ->limit(100)
                    ->get()
                    ->map(fn (VendorInvoice $vInv) => $this->formatVendorInvoiceQueueItem($vInv));
            }

            $pendingItems = $pendingAgentItems
                ->concat($pendingVendorItems)
                ->sortByDesc(fn ($item) => $item['paid_at'] ?? $item['created_at'] ?? '')
                ->values();

            $skippedAgentItems = $hasInvoiceSkipCol
                ? Invoice::with(['agent', 'order.property'])
                    ->whereNotNull('quickbooks_sync_skipped_at')
                    ->whereNull('quickbooks_invoice_id')
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->orderByDesc('quickbooks_sync_skipped_at')
                    ->limit(100)
                    ->get()
                    ->map(fn (Invoice $inv) => $this->formatAgentInvoiceQueueItem($inv))
                : collect();

            $skippedVendorItems = ($vendorSyncEnabled && $hasVendorSkipCol)
                ? VendorInvoice::with('vendor')
                    ->whereNotNull('quickbooks_sync_skipped_at')
                    ->whereNull('quickbooks_bill_id')
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->orderByDesc('quickbooks_sync_skipped_at')
                    ->limit(100)
                    ->get()
                    ->map(fn (VendorInvoice $vInv) => $this->formatVendorInvoiceQueueItem($vInv))
                : collect();

            $skippedItems = $skippedAgentItems
                ->concat($skippedVendorItems)
                ->sortByDesc(fn ($item) => $item['skipped_at'] ?? $item['paid_at'] ?? '')
                ->values();

            $syncedAgentCount = Invoice::whereNotNull('quickbooks_invoice_id')
                ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                ->count();

            $syncedVendorCount = $vendorSyncEnabled
                ? VendorInvoice::whereNotNull('quickbooks_bill_id')
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->count()
                : 0;

            return response()->json([
                'success' => true,
                'data' => [
                    'pending_syncs' => $pendingItems->count(),
                    'synced_count' => $syncedAgentCount + $syncedVendorCount,
                    'skipped_count' => $skippedItems->count(),
                    'pending_items' => $pendingItems,
                    'skipped_items' => $skippedItems,
                    'recent_unsynced' => $pendingItems->take(10)->values(),
                ],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Dispatch QuickBooks sync only for the selected invoices (unskips if previously skipped).
     */
    public function syncSelected(Request $request): JsonResponse
    {
        $request->validate([
            'agent_invoice_uuids' => 'nullable|array',
            'agent_invoice_uuids.*' => 'string',
            'vendor_invoice_uuids' => 'nullable|array',
            'vendor_invoice_uuids.*' => 'string',
        ]);

        $agentUuids = array_values(array_filter($request->input('agent_invoice_uuids', [])));
        $vendorUuids = array_values(array_filter($request->input('vendor_invoice_uuids', [])));

        if (empty($agentUuids) && empty($vendorUuids)) {
            return response()->json([
                'success' => false,
                'error' => 'Please select at least one invoice to sync.',
                'message' => 'Please select at least one invoice to sync.',
            ], 422);
        }

        try {
            $orgId = $this->resolveCurrentOrgId();
            $hasInvoiceSkipCol = Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at');
            $hasVendorSkipCol = Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at');
            $queued = 0;

            if (!empty($agentUuids)) {
                $invoices = Invoice::whereIn('uuid', $agentUuids)
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->get();

                foreach ($invoices as $inv) {
                    if ($hasInvoiceSkipCol && $inv->quickbooks_sync_skipped_at !== null) {
                        $inv->update(['quickbooks_sync_skipped_at' => null]);
                    }
                    \App\Jobs\SyncInvoiceToQuickBooks::dispatch($inv->id);
                    $queued++;
                }
            }

            if (!empty($vendorUuids)) {
                $vendorInvoices = VendorInvoice::whereIn('uuid', $vendorUuids)
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->get();

                foreach ($vendorInvoices as $vInv) {
                    if ($hasVendorSkipCol && $vInv->quickbooks_sync_skipped_at !== null) {
                        $vInv->update(['quickbooks_sync_skipped_at' => null]);
                    }
                    \App\Jobs\SyncVendorPayoutToQuickBooks::dispatch($vInv->id);
                    $queued++;
                }
            }

            return response()->json([
                'success' => true,
                'message' => "Queued {$queued} selected invoice(s) for QuickBooks sync.",
                'data' => ['queued' => $queued],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Exclude/skip selected unsynced invoices from the QuickBooks sync queue without deleting orders.
     */
    public function skipSelected(Request $request): JsonResponse
    {
        $request->validate([
            'agent_invoice_uuids' => 'nullable|array',
            'agent_invoice_uuids.*' => 'string',
            'vendor_invoice_uuids' => 'nullable|array',
            'vendor_invoice_uuids.*' => 'string',
        ]);

        $agentUuids = array_values(array_filter($request->input('agent_invoice_uuids', [])));
        $vendorUuids = array_values(array_filter($request->input('vendor_invoice_uuids', [])));

        if (empty($agentUuids) && empty($vendorUuids)) {
            return response()->json([
                'success' => false,
                'error' => 'Please select at least one invoice to skip.',
                'message' => 'Please select at least one invoice to skip.',
            ], 422);
        }

        if (!Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at')) {
            return response()->json([
                'success' => false,
                'error' => 'Database migration pending: please run migrations before skipping QuickBooks invoices.',
                'message' => 'Database migration pending: please run migrations before skipping QuickBooks invoices.',
            ], 422);
        }

        try {
            $orgId = $this->resolveCurrentOrgId();
            $hasVendorSkipCol = Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at');
            $skipped = 0;

            if (!empty($agentUuids)) {
                $skipped += Invoice::whereIn('uuid', $agentUuids)
                    ->whereNull('quickbooks_invoice_id')
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->update(['quickbooks_sync_skipped_at' => now()]);
            }

            if (!empty($vendorUuids) && $hasVendorSkipCol) {
                $skipped += VendorInvoice::whereIn('uuid', $vendorUuids)
                    ->whereNull('quickbooks_bill_id')
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->update(['quickbooks_sync_skipped_at' => now()]);
            }

            return response()->json([
                'success' => true,
                'message' => "Excluded {$skipped} invoice(s) from QuickBooks sync.",
                'data' => ['skipped' => $skipped],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Restore previously skipped invoices back into the QuickBooks pending sync queue.
     */
    public function unskipSelected(Request $request): JsonResponse
    {
        $request->validate([
            'agent_invoice_uuids' => 'nullable|array',
            'agent_invoice_uuids.*' => 'string',
            'vendor_invoice_uuids' => 'nullable|array',
            'vendor_invoice_uuids.*' => 'string',
        ]);

        $agentUuids = array_values(array_filter($request->input('agent_invoice_uuids', [])));
        $vendorUuids = array_values(array_filter($request->input('vendor_invoice_uuids', [])));

        if (empty($agentUuids) && empty($vendorUuids)) {
            return response()->json([
                'success' => false,
                'error' => 'Please select at least one invoice to restore.',
                'message' => 'Please select at least one invoice to restore.',
            ], 422);
        }

        if (!Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at')) {
            return response()->json([
                'success' => false,
                'error' => 'Database migration pending: please run migrations first.',
                'message' => 'Database migration pending: please run migrations first.',
            ], 422);
        }

        try {
            $orgId = $this->resolveCurrentOrgId();
            $hasVendorSkipCol = Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at');
            $restored = 0;

            if (!empty($agentUuids)) {
                $restored += Invoice::whereIn('uuid', $agentUuids)
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->update(['quickbooks_sync_skipped_at' => null]);
            }

            if (!empty($vendorUuids) && $hasVendorSkipCol) {
                $restored += VendorInvoice::whereIn('uuid', $vendorUuids)
                    ->when($orgId, fn ($q) => $q->where('organization_id', $orgId))
                    ->update(['quickbooks_sync_skipped_at' => null]);
            }

            return response()->json([
                'success' => true,
                'message' => "Restored {$restored} invoice(s) to QuickBooks pending queue.",
                'data' => ['restored' => $restored],
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage(),
            ], 500);
        }
    }

    /**
     * Manually retry failed syncs
     */
    public function retryFailedSyncs(): JsonResponse
    {
        try {
            $result = $this->quickBooksService->retryFailedSyncs();

            return response()->json([
                'success' => true,
                'message' => "Sync queued: {$result['queued']} invoice(s) dispatched to background queue.",
                'data'    => $result
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error'   => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Get sync status for an order
     */
    public function getOrderSyncStatus(Request $request): JsonResponse
    {
        $request->validate([
            'order_id' => 'required|exists:orders,id'
        ]);

        try {
            $payment = AgentPayment::where('order_id', $request->order_id)
                ->whereNotNull('paid_at')
                ->latest()
                ->first();

            if (!$payment) {
                return response()->json([
                    'success' => false,
                    'error' => 'No payment found for this order'
                ], 404);
            }

            return response()->json([
                'success' => true,
                'data' => [
                    'order_id' => $request->order_id,
                    'payment_id' => $payment->id,
                    'synced' => !empty($payment->quickbooks_invoice_id),
                    'invoice_id' => $payment->quickbooks_invoice_id,
                    'payment_qb_id' => $payment->quickbooks_payment_id,
                    'synced_at' => $payment->quickbooks_synced_at,
                ]
            ]);
        } catch (\Exception $e) {
            return response()->json([
                'success' => false,
                'error' => $e->getMessage()
            ], 500);
        }
    }

    /**
     * Sync or re-sync a specific invoice directly with QuickBooks (creates or updates in place).
     */
    public function resyncInvoice(Request $request, string $uuid): JsonResponse
    {
        @set_time_limit(300);

        try {
            $orgId = app()->bound('current_organization_id') ? app('current_organization_id') : null;
            $user = Auth::user();
            if ($orgId === null && $user) {
                $orgId = $user->organization_id ?? $user->organization?->id;
            }

            $query = Invoice::with([
                'order.property',
                'order.organization',
                'order.services.service',
                'items.orderService.service',
                'agent',
            ]);

            if (is_numeric($uuid)) {
                $query->where('id', (int) $uuid);
            } else {
                $query->where('uuid', $uuid);
            }

            if ($orgId) {
                $query->where('organization_id', $orgId);
            }

            $invoice = $query->first();
            if (!$invoice) {
                return response()->json([
                    'success' => false,
                    'message' => 'Invoice not found.',
                ], 404);
            }

            $status = strtolower((string) ($invoice->status ?? ''));
            if ((float) ($invoice->paid_amount ?? 0) <= 0 && !in_array($status, ['paid', 'partially_paid', 'partial_paid', 'partially_refunded', 'partial_refunded'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only paid or partially paid invoices can be synced to QuickBooks.',
                ], 422);
            }

            if ($request->boolean('refresh_tax_cache', true)) {
                $org = $invoice->organization
                    ?? $invoice->order?->organization
                    ?? ($invoice->organization_id ? \App\Models\Organization::find($invoice->organization_id) : null);
                $this->quickBooksService->clearCompanyMetadataCache($org);
            }

            $result = $this->quickBooksService->syncInvoiceToQB($invoice);

            if ($result === null) {
                $latestLog = \App\Models\QbSyncLog::where('entity_type', 'invoice')
                    ->where('entity_id', $invoice->id)
                    ->where('status', 'failed')
                    ->latest('id')
                    ->first();

                return response()->json([
                    'success' => false,
                    'message' => $latestLog?->error_message ?? 'QuickBooks sync failed — check QB Sync Logs for details.',
                ], 422);
            }

            $invoice->refresh();

            return response()->json([
                'success' => true,
                'message' => 'Invoice synced with QuickBooks successfully.',
                'data' => [
                    'invoice_id' => $result['invoice_id'] ?? $invoice->quickbooks_invoice_id,
                    'payment_id' => $result['payment_id'] ?? null,
                    'doc_number' => $result['doc_number'] ?? $invoice->invoice_number,
                    'quickbooks_invoice_id' => $invoice->quickbooks_invoice_id,
                    'quickbooks_synced_at' => $invoice->quickbooks_synced_at,
                ],
            ]);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to sync invoice with QuickBooks: ' . $e->getMessage(),
            ], 500);
        }
    }
}