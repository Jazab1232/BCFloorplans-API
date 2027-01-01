<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Order;
use App\Models\Organization;
use App\Models\Agent;
use App\Models\OrderService;
use App\Models\AgentPayment;
use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Stripe\StripeClient;
use Illuminate\Support\Str;
use App\Models\Role;
use App\Models\Notification;
use App\Models\Vendor;
use Carbon\Carbon;
use App\Services\InvoicePdfService;
use App\Services\StripeResolverService;

class InvoiceController extends Controller
{
    // Canadian Tax logic by Province abbreviation
    public function getCanadaTaxRate($province)
    {
        $prov = strtoupper(trim($province));
        switch ($prov) {
            case 'ON':
            case 'ONTARIO':
                return ['rate' => 13.0, 'name' => 'HST'];
            case 'NB':
            case 'NEW BRUNSWICK':
            case 'NL':
            case 'NEWFOUNDLAND':
            case 'NS':
            case 'NOVA SCOTIA':
            case 'PE':
            case 'PRINCE EDWARD ISLAND':
                return ['rate' => 15.0, 'name' => 'HST'];
            default:
                // AB, BC, MB, QC, SK, NT, NU, YT (5% GST minimum)
                return ['rate' => 5.0, 'name' => 'GST'];
        }
    }

    /**
     * Resolve effective GST and PST flags for a service in an organization context.
     */
    public static function resolveServiceTaxFlags($service, $orgId = null): array
    {
        if (!$service) {
            return [true, false]; // Default: GST enabled, PST disabled
        }

        $gstEnabled = (bool) ($service->gst_enabled ?? true);
        $pstEnabled = (bool) ($service->pst_enabled ?? false);

        if ($orgId && isset($service->id)) {
            $orgOverride = \App\Models\OrganizationService::where('organization_id', $orgId)
                ->where('service_id', $service->id)
                ->first();

            if ($orgOverride) {
                if ($orgOverride->gst_enabled !== null) {
                    $gstEnabled = (bool) $orgOverride->gst_enabled;
                }
                if ($orgOverride->pst_enabled !== null) {
                    $pstEnabled = (bool) $orgOverride->pst_enabled;
                }
            }
        }

        return [$gstEnabled, $pstEnabled];
    }

    /**
     * Calculate Canadian Place-of-Supply tax breakdown for a specific line item amount based on property province.
     */
    public static function calculateLineItemTax($province, $amount, $gstEnabled = true, $pstEnabled = false): array
    {
        $prov = strtoupper(trim((string) $province));
        $amount = (float) $amount;

        $gstRate = 0.0;
        $pstRate = 0.0;
        $hstRate = 0.0;

        $gstAmount = 0.0;
        $pstAmount = 0.0;
        $hstAmount = 0.0;

        $taxType = 'GST';

        switch ($prov) {
            case 'ON':
            case 'ONTARIO':
                if ($gstEnabled) {
                    $hstRate = 13.0;
                    $hstAmount = round($amount * 0.13, 2);
                }
                $taxType = 'HST';
                break;

            case 'NB':
            case 'NEW BRUNSWICK':
            case 'NL':
            case 'NEWFOUNDLAND':
            case 'NS':
            case 'NOVA SCOTIA':
            case 'PE':
            case 'PRINCE EDWARD ISLAND':
                if ($gstEnabled) {
                    $hstRate = 15.0;
                    $hstAmount = round($amount * 0.15, 2);
                }
                $taxType = 'HST';
                break;

            case 'BC':
            case 'BRITISH COLUMBIA':
                if ($gstEnabled) {
                    $gstRate = 5.0;
                    $gstAmount = round($amount * 0.05, 2);
                }
                if ($pstEnabled) {
                    $pstRate = 7.0;
                    $pstAmount = round($amount * 0.07, 2);
                }
                $taxType = ($gstEnabled && $pstEnabled) ? 'GST + PST' : ($pstEnabled ? 'PST' : 'GST');
                break;

            case 'SK':
            case 'SASKATCHEWAN':
                if ($gstEnabled) {
                    $gstRate = 5.0;
                    $gstAmount = round($amount * 0.05, 2);
                }
                if ($pstEnabled) {
                    $pstRate = 6.0;
                    $pstAmount = round($amount * 0.06, 2);
                }
                $taxType = ($gstEnabled && $pstEnabled) ? 'GST + PST' : ($pstEnabled ? 'PST' : 'GST');
                break;

            case 'MB':
            case 'MANITOBA':
                if ($gstEnabled) {
                    $gstRate = 5.0;
                    $gstAmount = round($amount * 0.05, 2);
                }
                if ($pstEnabled) {
                    $pstRate = 7.0; // RST
                    $pstAmount = round($amount * 0.07, 2);
                }
                $taxType = ($gstEnabled && $pstEnabled) ? 'GST + RST' : ($pstEnabled ? 'RST' : 'GST');
                break;

            case 'QC':
            case 'QUEBEC':
                if ($gstEnabled) {
                    $gstRate = 5.0;
                    $gstAmount = round($amount * 0.05, 2);
                }
                if ($pstEnabled) {
                    $pstRate = 9.975; // QST
                    $pstAmount = round($amount * 0.09975, 2);
                }
                $taxType = ($gstEnabled && $pstEnabled) ? 'GST + QST' : ($pstEnabled ? 'QST' : 'GST');
                break;

            default:
                // AB, NT, NU, YT (GST 5% only)
                if ($gstEnabled) {
                    $gstRate = 5.0;
                    $gstAmount = round($amount * 0.05, 2);
                }
                $taxType = 'GST';
                break;
        }

        $totalTaxAmount = round($gstAmount + $pstAmount + $hstAmount, 2);
        $totalTaxRate = $gstRate + $pstRate + $hstRate;

        return [
            'gst_rate' => $gstRate,
            'pst_rate' => $pstRate,
            'hst_rate' => $hstRate,
            'total_tax_rate' => $totalTaxRate,
            'gst_amount' => $gstAmount,
            'pst_amount' => $pstAmount,
            'hst_amount' => $hstAmount,
            'total_tax_amount' => $totalTaxAmount,
            'tax_type' => $taxType,
        ];
    }

    public function index(Request $request): JsonResponse
    {
        try {
            $user   = Auth::user();
            $isAgent = $user instanceof Agent;
            $isSubAccount = $user instanceof \App\Models\SubAccount;

            $query = Invoice::with([
                'order:id,uuid,property_id,order_status,payment_status',
                'order.property:id,address,city,province,postal_code,square_footage',
                'agent:id,uuid,first_name,last_name,email',
                'originalAgent:id,uuid,first_name,last_name,email',
                'items',
                'items.orderService:id,uuid,service_id,option_id,amount,status,payment_status',
                'items.orderService.option:id,uuid,title,quantity,sq_ft_range,sq_ft_rate',
                'items.orderService.service:id,name,category_id',
                'items.orderService.service.category:id,name',
                'payments:id,uuid,invoice_id,amount,status,paid_at,stripe_receipt_url,payment_method',
            ]);

            if ($isAgent) {
                if ($request->filled('order_uuid')) {
                    $query->where(function($q) use ($user) {
                        $q->where('agent_id', $user->id)
                          ->orWhereHas('order', function($oq) use ($user) {
                              $oq->where('agent_id', $user->id);
                          });
                    });
                } else {
                    // On the main invoices list, each agent (primary or co-agent) only sees their own invoices
                    $query->where('agent_id', $user->id);
                }
            } elseif ($isSubAccount) {
                if ($user->canViewAllAgentOrders()) {
                    if ($request->filled('order_uuid')) {
                        $query->where(function($q) use ($user) {
                            $q->where('agent_id', $user->agent_id)
                              ->orWhereHas('order', function($oq) use ($user) {
                                  $oq->where('agent_id', $user->agent_id);
                              });
                        });
                    } else {
                        $query->where('agent_id', $user->agent_id);
                    }
                } else {
                    $subUuid = (string)$user->uuid;
                    $subEmail = (string)$user->primary_email;
                    $coAgentRecordId = $subEmail ? Agent::where('email', $subEmail)->value('id') : null;
                    $query->where(function($q) use ($subUuid, $subEmail, $coAgentRecordId) {
                        if ($coAgentRecordId) {
                            $q->where('agent_id', $coAgentRecordId);
                        } else {
                            $q->whereIn('agent_type', ['co-agent', 'co_agent'])
                              ->whereHas('order', function($oq) use ($subUuid, $subEmail) {
                                  $oq->whereJsonContains('co_agents', ['agent_uuid' => $subUuid])
                                     ->orWhereJsonContains('co_agents', ['uuid' => $subUuid])
                                     ->orWhereJsonContains('co_agents', ['email' => $subEmail])
                                     ->orWhereJsonContains('co_agents', ['primary_email' => $subEmail])
                                     ->orWhere('co_agents', 'like', '%' . $subEmail . '%')
                                     ->orWhere('co_agents', 'like', '%' . $subUuid . '%');
                              });
                        }
                    });
                }
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }
            if ($request->filled('order_uuid')) {
                $orderUuid = trim((string)$request->order_uuid);
                if (!Str::isUuid($orderUuid)) {
                    return response()->json([
                        'success' => true,
                        'data'    => [],
                    ]);
                }
                $order = Order::where('uuid', $orderUuid)->first();
                if (!$order) {
                    return response()->json([
                        'success' => true,
                        'data'    => [],
                    ]);
                }
                Invoice::syncOrderStatus($order);
                $query->where('order_id', $order->id);
            }

            $invoices = $query->orderByDesc('created_at')->get();
            $invoices->each(fn (Invoice $invoice) => $invoice->setAttribute(
                'blocked_by_cancellation', $invoice->isBlockedByCancellation()
            ));

            $response = [
                'success' => true,
                'data'    => $invoices,
            ];

            // For a co-agent viewing an order, attach a lightweight transfer_summary
            // without exposing transferred invoice details, amounts, or PDFs.
            if ($isAgent && isset($order) && (int) $order->agent_id !== (int) $user->id) {
                $transferredFromMeCount = Invoice::where('order_id', $order->id)
                    ->where('original_agent_id', $user->id)
                    ->whereNotNull('transferred_at')
                    ->count();

                if ($transferredFromMeCount > 0) {
                    $activeOwnedInvoices = $invoices->filter(
                        fn (Invoice $inv) => !in_array(strtolower((string) $inv->status), ['void', 'cancelled'], true)
                    );
                    $ownedOrderServiceIds = $activeOwnedInvoices
                        ->flatMap(fn (Invoice $inv) => $inv->items->where('is_extra', false)->pluck('order_service_id'))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();
                    $ownedServiceIds = $activeOwnedInvoices
                        ->flatMap(fn (Invoice $inv) => $inv->items->where('is_extra', false)->map(fn ($it) => $it->orderService?->service_id))
                        ->filter()
                        ->unique()
                        ->values()
                        ->all();

                    $response['transfer_summary'] = [
                        'has_transferred'         => true,
                        'all_transferred'         => $activeOwnedInvoices->isEmpty(),
                        'owned_order_service_ids' => $ownedOrderServiceIds,
                        'owned_service_ids'       => $ownedServiceIds,
                    ];
                }
            }

            return response()->json($response);
        } catch (\Throwable $e) {
            Log::error('InvoiceController@index error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function show(string $uuid): JsonResponse
    {
        try {
            $invoice = Invoice::with([
                'order:id,uuid,property_id,order_status,payment_status,amount,created_at',
                'order.property:id,address,suite,city,province,postal_code,country,square_footage',
                'agent:id,uuid,first_name,last_name,email',
                'originalAgent:id,uuid,first_name,last_name,email',
                'items',
                'items.orderService:id,uuid,service_id,option_id,amount,status,payment_status',
                'items.orderService.option:id,uuid,title,quantity,sq_ft_range,sq_ft_rate',
                'items.orderService.service:id,name,category_id',
                'items.orderService.service.category:id,name',
                'payments:id,uuid,invoice_id,amount,status,paid_at,stripe_receipt_url,payment_method',
            ])->where('uuid', $uuid)->firstOrFail();

            $this->authorizeInvoiceAccess($invoice);

            if ($invoice->order) {
                Invoice::syncOrderStatus($invoice->order);
                $invoice->refresh();
            }

            return response()->json([
                'success' => true,
                'data'    => $invoice->setAttribute('blocked_by_cancellation', $invoice->isBlockedByCancellation()),
            ]);
        } catch (\Throwable $e) {
            Log::error('InvoiceController@show error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Download or preview the invoice PDF.
     */
    public function downloadPdf(Request $request, string $uuid, InvoicePdfService $pdfService)
    {
        try {
            $invoice = Invoice::where('uuid', $uuid)
                ->when(is_numeric($uuid), fn($q) => $q->orWhere('id', (int)$uuid))
                ->first();

            if (!$invoice) {
                $vendorInvoice = \App\Models\VendorInvoice::where('uuid', $uuid)
                    ->when(is_numeric($uuid), fn($q) => $q->orWhere('id', (int)$uuid))
                    ->first();
                if ($vendorInvoice) {
                    $invoice = $vendorInvoice;
                } else {
                    return response()->json(['success' => false, 'message' => 'Invoice not found'], 404);
                }
            } else {
                $this->authorizeInvoiceAccess($invoice);
            }

            $pdf = $pdfService->generate($invoice);
            $fileName = $pdfService->getFileName($invoice);

            if ($request->query('preview') || $request->query('inline')) {
                return $pdf->stream($fileName);
            }

            return $pdf->download($fileName);
        } catch (\Illuminate\Database\Eloquent\ModelNotFoundException $e) {
            return response()->json(['success' => false, 'message' => 'Invoice not found'], 404);
        } catch (\Symfony\Component\HttpKernel\Exception\HttpException $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], $e->getStatusCode());
        } catch (\Throwable $e) {
            Log::error('InvoiceController@downloadPdf error: ' . $e->getMessage(), [
                'uuid'  => $uuid,
                'trace' => $e->getTraceAsString(),
            ]);
            return response()->json(['success' => false, 'message' => 'Failed generating invoice PDF: ' . $e->getMessage()], 500);
        }
    }

    public function store(Request $request): JsonResponse
    {
        $request->validate([
            'order_uuid'             => 'required|exists:orders,uuid',
            'service_uuids'          => 'nullable|array',
            'service_uuids.*'        => 'string|exists:order_services,uuid',
            'due_date'               => 'nullable|date',
            'notes'                  => 'nullable|string',
            'tax_rate_override'      => 'nullable|numeric|min:0|max:100',
            'items'                  => 'nullable|array',
            'items.*.description'    => 'required_with:items|string',
            'items.*.quantity'       => 'nullable|integer|min:1',
            'items.*.unit_price'     => 'required_with:items|numeric',
            'items.*.order_service_uuid' => 'nullable|string|exists:order_services,uuid',
            'split_details'          => 'nullable|array',
        ]);

        try {
            DB::beginTransaction();
            $user  = Auth::user();
            $order = Order::where('uuid', $request->order_uuid)
                ->with(['services.service', 'agent', 'property'])
                ->firstOrFail();

            $agent = $order->agent;
            $lineItems = [];

            if ($request->filled('items')) {
                foreach ($request->items as $item) {
                    $qty       = $item['quantity'] ?? 1;
                    $unitPrice = (float) $item['unit_price'];
                    $osId      = null;

                    if (!empty($item['order_service_uuid'])) {
                        $os   = OrderService::where('uuid', $item['order_service_uuid'])->first();
                        $osId = $os?->id;
                    }

                    $lineItems[] = [
                        'order_service_id' => $osId,
                        'description'      => $item['description'],
                        'quantity'         => $qty,
                        'unit_price'       => $unitPrice,
                        'amount'           => $qty * $unitPrice,
                    ];
                }
            } else {
                $serviceUuids  = $request->service_uuids ?? null;

                // Check if an unpaid invoice already exists for these exact service(s)
                if ($serviceUuids && count($serviceUuids) === 1) {
                    $targetOs = OrderService::where('uuid', $serviceUuids[0])->where('order_id', $order->id)->first();
                    if ($targetOs) {
                        $existingInvoice = Invoice::where('order_id', $order->id)
                            ->whereIn('status', ['draft', 'issued'])
                            ->whereHas('items', function ($q) use ($targetOs) {
                                $q->where('order_service_id', $targetOs->id);
                            })
                            ->latest()
                            ->first();

                        if ($existingInvoice) {
                            DB::rollBack();
                            return response()->json([
                                'success' => true,
                                'message' => 'Existing invoice found for service.',
                                'data'    => $existingInvoice->load('items'),
                            ], 200);
                        }
                    }
                }

                $servicesQuery = $order->services()->with('service');

                if ($serviceUuids) {
                    $servicesQuery->whereIn('uuid', $serviceUuids);
                }

                $orderServices = $servicesQuery->get();
                if ($orderServices->isEmpty()) {
                    DB::rollBack();
                    return response()->json(['success' => false, 'message' => 'No services found to invoice.'], 422);
                }

                foreach ($orderServices as $os) {
                    $addOns = is_array($os->add_ons) ? $os->add_ons : [];
                    $addOnTotal = collect($addOns)->sum(fn($a) => (float)($a['amount'] ?? 0));
                    $baseAmount = max(0, (float) $os->amount - $addOnTotal);
                    $serviceName = !empty($os->custom) ? $os->custom : ($os->service->name ?? 'Service');

                    $lineItems[] = [
                        'order_service_id' => $os->id,
                        'description'      => $serviceName,
                        'quantity'         => 1,
                        'unit_price'       => $baseAmount,
                        'amount'           => $baseAmount,
                    ];

                    foreach ($addOns as $addOn) {
                        $addOnTitle = $addOn['title'] ?? 'Add-On';
                        $addOnAmount = (float)($addOn['amount'] ?? 0);
                        $lineItems[] = [
                            'order_service_id' => $os->id,
                            'description'      => "{$serviceName} - Add On - {$addOnTitle}",
                            'quantity'         => 1,
                            'unit_price'       => $addOnAmount,
                            'amount'           => $addOnAmount,
                        ];
                    }
                }
            }

            // Calculate Canada Tax Rates
            $province = $agent->headquarter_province ?? $order->property->province ?? 'ON';
            $taxInfo = $this->getCanadaTaxRate($province);

            $taxRate = $request->filled('tax_rate_override') ? (float) $request->tax_rate_override : $taxInfo['rate'];
            
            $subtotal  = collect($lineItems)->sum('amount');
            $taxAmount = $taxRate > 0 ? round($subtotal * ($taxRate / 100), 2) : 0;
            $total     = $subtotal + $taxAmount;

            $taxDetails = [
                $taxInfo['name'] => [
                    'rate' => $taxRate,
                    'amount' => $taxAmount
                ]
            ];

            $splitDetails = $request->split_details;
            $createdInvoices = [];

            if (!empty($splitDetails)) {
                $splitGroupId = (string) Str::uuid();
                
                // 1. Resolve agents and calculate shares
                $resolvedSplits = [];
                foreach ($splitDetails as $split) {
                    $targetAgentId = null;
                    if ($split['type'] === 'primary') {
                        $targetAgentId = $agent->id;
                    } else {
                        // Co-agent: Resolve or Create via CoAgentService
                        $coAgent = app(\App\Services\CoAgentService::class)->resolveOrCreateCoAgent(
                            $split['email'],
                            $split['name'] ?? 'Co Agent',
                            $split['number'] ?? $split['phone'] ?? null,
                            $agent,
                            $order->property_address ?? $order->property?->address
                        );
                        $targetAgentId = $coAgent->id;
                    }
                    
                    $resolvedSplits[] = [
                        'agent_id' => $targetAgentId,
                        'percentage' => (float)($split['percentage'] ?? 0),
                        'name' => $split['name'] ?? '',
                        'email' => $split['email'] ?? '',
                        'type' => $split['type'] ?? 'co-agent'
                    ];
                }

                // 2. Create invoices for each split
                foreach ($resolvedSplits as $split) {
                    $multiplier = $split['percentage'] / 100;
                    if ($multiplier <= 0) continue;

                    $sSubtotal = round($subtotal * $multiplier, 2);
                    $sTaxAmount = round($taxAmount * $multiplier, 2);
                    $sTotal = $sSubtotal + $sTaxAmount;

                    $invoice = Invoice::create([
                        'order_id'      => $order->id,
                        'agent_id'      => $split['agent_id'],
                        'status'        => $sTotal <= 0.0 ? 'paid' : 'issued',
                        'subtotal'      => $sSubtotal,
                        'tax_rate'      => $taxRate,
                        'tax_amount'    => $sTaxAmount,
                        'tax_details'   => [
                            $taxInfo['name'] => [
                                'rate' => $taxRate,
                                'amount' => $sTaxAmount
                            ]
                        ],
                        'total'         => $sTotal,
                        'paid_amount'   => 0,
                        'currency'      => 'cad',
                        'due_date'      => $request->due_date ? Carbon::parse($request->due_date) : null,
                        'issued_at'     => now(),
                        'paid_at'       => $sTotal <= 0.0 ? now() : null,
                        'notes'         => $request->notes . " (Split: {$split['percentage']}%)",
                        'split_details' => [
                            'group_id' => $splitGroupId,
                            'splits'   => $resolvedSplits
                        ],
                        'agent_type'    => $split['type'] ?? 'co-agent',
                        'created_by'    => $user->uuid ?? null,
                    ]);

                    foreach ($lineItems as $item) {
                        InvoiceItem::create([
                            'invoice_id' => $invoice->id,
                            'order_service_id' => $item['order_service_id'],
                            'description' => $item['description'] . " ({$split['percentage']}%)",
                            'quantity' => $item['quantity'],
                            'unit_price' => round($item['unit_price'] * $multiplier, 2),
                            'amount' => round($item['amount'] * $multiplier, 2),
                        ]);
                    }
                    $createdInvoices[] = $invoice;
                }
                
                DB::commit();
                
                // Load relationships for all created invoices
                foreach ($createdInvoices as $inv) {
                    $inv->load(['items', 'items.orderService.service', 'agent:id,uuid,first_name,last_name,email', 'order:id,uuid']);
                }

                return response()->json([
                    'success' => true,
                    'data'    => $createdInvoices,
                    'message' => count($createdInvoices) . ' split invoices created successfully.',
                ], 201);

            } else {
                $invoice = Invoice::create([
                    'order_id'      => $order->id,
                    'agent_id'      => $agent->id,
                    'status'        => $total <= 0.0 ? 'paid' : 'issued',
                    'subtotal'      => $subtotal,
                    'tax_rate'      => $taxRate,
                    'tax_amount'    => $taxAmount,
                    'tax_details'   => $taxDetails,
                    'total'         => $total,
                    'paid_amount'   => 0,
                    'currency'      => 'cad',
                    'due_date'      => $request->due_date ? Carbon::parse($request->due_date) : null,
                    'issued_at'     => now(),
                    'paid_at'       => $total <= 0.0 ? now() : null,
                    'notes'         => $request->notes,
                    'split_details' => $request->split_details,
                    'agent_type'    => 'primary',
                    'created_by'    => $user->uuid ?? null,
                ]);

                foreach ($lineItems as $item) {
                    InvoiceItem::create(array_merge($item, ['invoice_id' => $invoice->id]));
                }

                DB::commit();

                $invoice->load(['items', 'items.orderService.service', 'agent:id,uuid', 'order:id,uuid']);

                return response()->json([
                    'success' => true,
                    'data'    => $invoice,
                    'message' => 'Invoice created successfully.',
                ], 201);
            }
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('InvoiceController@store error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function update(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'due_date'                   => 'nullable|date',
            'notes'                      => 'nullable|string',
            'status'                     => 'nullable|string',
            'split_details'              => 'nullable|array',
            'tax_rate_override'          => 'nullable|numeric|min:0|max:100',
            'items'                      => 'nullable|array',
            'items.*.uuid'               => 'nullable|string',
            'items.*.description'        => 'required_with:items|string',
            'items.*.quantity'           => 'nullable|numeric|min:0.01',
            'items.*.unit_price'         => 'required_with:items|numeric',
            'items.*.gst_enabled'        => 'nullable|boolean',
            'items.*.pst_enabled'        => 'nullable|boolean',
            'items.*.order_service_uuid' => 'nullable|string|exists:order_services,uuid',
            'items.*.order_service_id'   => 'nullable',
        ]);

        try {
            DB::beginTransaction();
            $invoice = Invoice::where('uuid', $uuid)
                ->when(is_numeric($uuid), fn($q) => $q->orWhere('id', (int)$uuid))
                ->firstOrFail();
            $this->authorizeInvoiceAccess($invoice);

            if ($invoice->isAppointmentFee() && !(auth()->user() instanceof \App\Models\User)) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Admin access required to edit appointment fees.'], 403);
            }

            if (in_array($invoice->status, ['paid', 'void', 'refunded']) && (float)$invoice->total > 0.0) {
                return response()->json([
                    'success' => false,
                    'message' => "Cannot edit an invoice with status '{$invoice->status}'. Paid, voided, or refunded invoices cannot be modified."
                ], 422);
            }

            $oldTotal = (float)$invoice->total;

            // Determine split multiplier so base service price edits map accurately back to order_services.amount
            $multiplier = 1.0;
            if (!empty($invoice->split_details['splits'])) {
                foreach ($invoice->split_details['splits'] as $split) {
                    if ($split['agent_id'] == $invoice->agent_id) {
                        $multiplier = (float)$split['percentage'] / 100;
                        break;
                    }
                }
            }

            // Update scalar fields
            if ($request->has('due_date')) $invoice->due_date = $request->due_date ? Carbon::parse($request->due_date) : null;
            if ($request->has('notes')) $invoice->notes = $request->notes;
            if ($request->has('split_details')) $invoice->split_details = $request->split_details;
            if ($request->has('status') && !in_array($request->status, ['paid', 'void', 'refunded'])) {
                $invoice->status = $request->status;
            }

            $invoice->save();

            // Determine if this is a service-specific invoice so new manual items inherit its order_service_id
            $isServiceInvoice = str_contains($invoice->notes ?? '', 'Service Invoice:') ||
                (!str_starts_with($invoice->notes ?? '', 'Consolidated') &&
                 !str_starts_with($invoice->notes ?? '', 'Add-on Service Invoice') &&
                 $invoice->items()->where('is_extra', false)->whereNotNull('order_service_id')->distinct('order_service_id')->count('order_service_id') === 1);
            $defaultServiceId = $isServiceInvoice
                ? $invoice->items()->where('is_extra', false)->whereNotNull('order_service_id')->value('order_service_id')
                : null;

            $servicePriceDiffs = [];
            $oldOrderAmount = $invoice->order ? (float) $invoice->order->amount : null;

            // Reconcile items if provided
            if ($request->has('items')) {
                $itemUuidsSent = collect($request->items)->pluck('uuid')->filter()->toArray();
                
                // Delete items NOT sent and NOT matched by UUID
                $invoice->items()->whereNotIn('uuid', $itemUuidsSent)->delete();

                foreach ($request->items as $itemData) {
                    $qty = isset($itemData['quantity']) ? (float)$itemData['quantity'] : 1;
                    $price = (float)$itemData['unit_price'];
                    $amount = round($qty * $price, 2);
                    $gstEnabled = isset($itemData['gst_enabled']) ? (bool)$itemData['gst_enabled'] : true;
                    $pstEnabled = isset($itemData['pst_enabled']) ? (bool)$itemData['pst_enabled'] : false;
                    
                    $osId = null;
                    if (!empty($itemData['order_service_uuid'])) {
                        $os = OrderService::where('uuid', $itemData['order_service_uuid'])->first();
                        $osId = $os?->id;
                    } elseif (!empty($itemData['order_service_id'])) {
                        $osId = is_numeric($itemData['order_service_id']) ? (int)$itemData['order_service_id'] : OrderService::where('uuid', $itemData['order_service_id'])->value('id');
                    }

                    $itemPayload = [
                        'description'      => $itemData['description'],
                        'quantity'         => $qty,
                        'unit_price'       => $price,
                        'amount'           => $amount,
                        'gst_enabled'      => $gstEnabled,
                        'pst_enabled'      => $pstEnabled,
                        'order_service_id' => $osId,
                    ];

                    $existingItem = !empty($itemData['uuid'])
                        ? $invoice->items()->where('uuid', $itemData['uuid'])->first()
                        : null;

                    if ($existingItem) {
                        // Update existing (preserves existing is_extra and meta)
                        $existingItem->update($itemPayload);

                        // If an unpaid base service line item's price was edited, update order_services.amount
                        // so syncOrderInvoices() preserves the new price on both the service invoice and main invoice.
                        if (!$existingItem->is_extra && $existingItem->order_service_id) {
                            $orderSvc = OrderService::with('service')->find($existingItem->order_service_id);
                            if ($orderSvc && $orderSvc->payment_status !== 'PAID') {
                                $newBaseAmount = $multiplier > 0 ? round($amount / $multiplier, 2) : $amount;
                                if ((float)$orderSvc->amount !== $newBaseAmount) {
                                    $oldBaseAmount = (float) $orderSvc->amount;
                                    $svcName = $orderSvc->service?->name ?? $existingItem->description ?? 'Service';
                                    $servicePriceDiffs['modified_' . $orderSvc->uuid] = [
                                        'before' => [
                                            'service_name' => $svcName,
                                            'amount' => $oldBaseAmount,
                                        ],
                                        'after' => [
                                            'service_name' => $svcName,
                                            'amount' => $newBaseAmount,
                                        ],
                                        'changed_fields' => ['amount'],
                                    ];
                                    $orderSvc->update(['amount' => $newBaseAmount]);
                                }
                            }
                        }
                    } else {
                        // Newly added manual custom line item
                        if (!$itemPayload['order_service_id'] && $defaultServiceId) {
                            $itemPayload['order_service_id'] = $defaultServiceId;
                        }
                        $itemPayload['is_extra'] = true;
                        $itemPayload['meta'] = ['type' => 'manual_custom'];
                        $invoice->items()->create($itemPayload);
                    }
                }

                // Refresh model and recalculate totals with Canadian Place-of-Supply tax breakdown
                $invoice->refresh();
                $invoice->recalculateTotals();

                // Sync consolidated/main invoice and order status so manual custom items roll up into the main invoice
                if ($invoice->order) {
                    Invoice::syncOrderInvoices($invoice->order);
                    Invoice::syncOrderStatus($invoice->order);
                }
            }

            DB::commit();

            // Notify Admin and Agent when service prices on the order were updated via Invoice edit
            if (!empty($servicePriceDiffs) && $invoice->order) {
                try {
                    $freshOrder = $invoice->order->fresh(['services', 'slots', 'agent', 'property']);
                    $actor = Auth::user();
                    $actorName = $actor
                        ? (trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->email ?? 'Admin'))
                        : 'System';
                    $actorRoleLabel = $actor instanceof Vendor ? "Vendor {$actorName}" : $actorName;

                    $orderDiff = [
                        'services' => $servicePriceDiffs,
                        'price_change_reason' => "{$actorRoleLabel} edited the invoice price",
                    ];
                    $newOrderAmount = (float) ($freshOrder->amount ?? 0);
                    if ($oldOrderAmount !== null && abs($oldOrderAmount - $newOrderAmount) >= 0.01) {
                        $orderDiff['amount'] = [
                            'before' => $oldOrderAmount,
                            'after' => $newOrderAmount,
                        ];
                    }
                    \App\Services\NotificationService::notifyModelChange($freshOrder, 'update', $orderDiff);
                } catch (\Throwable $notifErr) {
                    Log::warning('Failed to create order service price update notifications: ' . $notifErr->getMessage());
                }
            }

            // Notify Admin and Agent when a Vendor modifies an invoice
            $actor = Auth::user();
            if ($actor instanceof Vendor) {
                try {
                    $invoice->refresh()->loadMissing(['order.property', 'order.agent', 'agent']);
                    $newTotal = (float)$invoice->total;
                    if ($request->has('items') || abs($newTotal - $oldTotal) > 0.001) {
                        $vendorName = trim(($actor->first_name ?? '') . ' ' . ($actor->last_name ?? '')) ?: ($actor->email ?? 'Vendor');
                        $propertyAddress = $invoice->order?->property?->address ?? 'Order';
                        $invNum = $invoice->invoice_number ?: $invoice->id;
                        $notifDesc = "Vendor {$vendorName} updated Invoice #{$invNum} for {$propertyAddress} (Total: $" . number_format($oldTotal, 2) . " → $" . number_format($newTotal, 2) . ")";
                        $metaData = [
                            'order_id'       => $invoice->order?->id,
                            'order_uuid'     => $invoice->order?->uuid,
                            'invoice_uuid'   => $invoice->uuid,
                            'invoice_number' => $invNum,
                            'vendor_uuid'    => $actor->uuid,
                            'old_total'      => $oldTotal,
                            'new_total'      => $newTotal,
                        ];
                        $diffData = [
                            'old_total' => $oldTotal,
                            'new_total' => $newTotal,
                        ];

                        // 1. Admin notification
                        Notification::create([
                            'uuid'            => (string) Str::uuid(),
                            'organization_id' => $invoice->organization_id,
                            'source'          => 'Invoice',
                            'source_id'       => $invoice->uuid,
                            'type'            => 'invoice_updated_by_vendor',
                            'description'     => $notifDesc,
                            'diff_data'       => $diffData,
                            'meta_data'       => $metaData,
                            'agent_uuid'      => null,
                            'vendor_uuids'    => [$actor->uuid],
                            'user_uuid'       => null,
                            'role'            => 'admin',
                            'created_by_name' => $vendorName,
                        ]);

                        // 2. Agent notification
                        $agentUuid = $invoice->agent?->uuid ?? $invoice->order?->agent?->uuid;
                        if ($agentUuid) {
                            Notification::create([
                                'uuid'            => (string) Str::uuid(),
                                'organization_id' => $invoice->organization_id,
                                'source'          => 'Invoice',
                                'source_id'       => $invoice->uuid,
                                'type'            => 'invoice_updated_by_vendor',
                                'description'     => $notifDesc,
                                'diff_data'       => $diffData,
                                'meta_data'       => $metaData,
                                'agent_uuid'      => $agentUuid,
                                'vendor_uuids'    => [$actor->uuid],
                                'user_uuid'       => null,
                                'role'            => 'agent',
                                'created_by_name' => $vendorName,
                            ]);
                        }
                    }
                } catch (\Throwable $notifErr) {
                    Log::warning('Failed to create vendor invoice update notifications: ' . $notifErr->getMessage());
                }
            }

            return response()->json([
                'success' => true,
                'data'    => $invoice->fresh([
                    'order:id,uuid,property_id,order_status,payment_status,amount,created_at',
                    'order.property:id,address,suite,city,province,postal_code,country',
                    'agent:id,uuid,first_name,last_name,email',
                    'items',
                    'items.orderService:id,uuid,service_id,amount,payment_status',
                    'items.orderService.service:id,name,category_id',
                    'items.orderService.service.category:id,name',
                    'payments:id,uuid,amount,status,paid_at,stripe_receipt_url,payment_method',
                ]),
                'message' => 'Invoice updated successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('InvoiceController@update error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function syncExtraItems(Request $request, string $uuid): JsonResponse
    {
        $request->validate([
            'extra_items' => 'present|array',
            'extra_items.*.description' => 'required_with:extra_items|string',
            'extra_items.*.quantity' => 'nullable|integer|min:1',
            'extra_items.*.unit_price' => 'required_with:extra_items|numeric',
            'extra_items.*.order_service_id' => 'required_with:extra_items|exists:order_services,id',
        ]);

        try {
            DB::beginTransaction();

            $targetInvoice = Invoice::where('uuid', $uuid)->firstOrFail();
            $this->authorizeInvoiceAccess($targetInvoice);

            if ($targetInvoice->isAppointmentFee()) {
                DB::rollBack();
                return response()->json(['success' => false, 'message' => 'Appointment fee invoices do not support service extras.'], 422);
            }

            if (!in_array($targetInvoice->status, ['draft', 'issued'])) {
                return response()->json(['success' => false, 'message' => "Cannot modify a {$targetInvoice->status} invoice."], 422);
            }

            // Find all draft/issued invoices for this order to keep them in sync
            $invoices = Invoice::where('order_id', $targetInvoice->order_id)
                ->whereIn('status', ['draft', 'issued'])
                ->get()
                ->reject(fn (Invoice $invoice) => $invoice->isAppointmentFee());

            foreach ($invoices as $invoice) {
                // Determine multiplier if it's a split invoice
                $multiplier = 1.0;
                if (!empty($invoice->split_details['splits'])) {
                    foreach ($invoice->split_details['splits'] as $split) {
                        if ($split['agent_id'] == $invoice->agent_id) {
                            $multiplier = (float)$split['percentage'] / 100;
                            break;
                        }
                    }
                }

                $isServiceInvoice = str_contains($invoice->notes ?? '', 'Service Invoice:');
                $allowedServiceIds = [];
                if ($isServiceInvoice) {
                    $allowedServiceIds = $invoice->items()->where('is_extra', false)->pluck('order_service_id')->toArray();
                }

                // Clear old extra media items — preserve all discount and area charge line items
                // so that syncOrderInvoices (called below) can re-evaluate them cleanly.
                $invoice->items()
                    ->where('is_extra', true)
                    ->where(function($q) {
                        $q->whereNull('meta')
                          ->orWhereNotIn('meta->type', [
                              'package_discount',
                              'agent_discount',
                              'code_discount',
                              'other_areas_fixed',
                              'other_areas_allowance',
                              'manual_custom',
                              'late_reschedule_fee',
                              'late_cancellation_fee',
                              'carried_cancellation_fee',
                          ]);
                    })
                    ->where('description', 'not like', 'Package Discount%')
                    ->where('description', 'not like', 'Agent Discount%')
                    ->where('description', 'not like', 'Coupon Discount%')
                    ->where('description', 'not like', 'Other Areas%')
                    ->where('description', 'not like', 'Late Reschedule Fee%')
                    ->where('description', 'not like', 'Late Cancellation Fee%')
                    ->delete();

                // Insert new extra items
                foreach ($request->extra_items as $itemData) {
                    $osId = $itemData['order_service_id'] ?? null;
                    
                    // Skip if this is a service-specific invoice and the extra item doesn't belong to its service
                    if ($isServiceInvoice && $osId && !in_array($osId, $allowedServiceIds)) {
                        continue;
                    }

                    $qty = $itemData['quantity'] ?? 1;
                    $unitPrice = round((float)$itemData['unit_price'] * $multiplier, 2);

                    $invoice->items()->create([
                        'description' => $itemData['description'] . ($multiplier < 1 ? " (" . ($multiplier * 100) . "%)" : ""),
                        'quantity' => $qty,
                        'unit_price' => $unitPrice,
                        'amount' => $qty * $unitPrice,
                        'order_service_id' => $osId,
                        'is_extra' => true
                    ]);
                }

                $invoice->recalculateTotals();
            }

            if ($targetInvoice->order) {
                \App\Models\Invoice::syncOrderInvoices($targetInvoice->order);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'data'    => $targetInvoice->fresh()->load('items'),
                'message' => 'Extra items synced successfully.',
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('InvoiceController@syncExtraItems error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    public function void(string $uuid): JsonResponse
    {
        if (!(auth()->user() instanceof \App\Models\User)) {
            return response()->json(['success' => false, 'message' => 'Admin access required to void invoices.'], 403);
        }

        try {
            $invoice = Invoice::where('uuid', $uuid)
                ->when(is_numeric($uuid), fn($q) => $q->orWhere('id', (int)$uuid))
                ->firstOrFail();
            if (in_array($invoice->status, ['paid', 'void', 'refunded'])) {
                return response()->json(['success' => false, 'message' => "Cannot void a {$invoice->status} invoice."], 422);
            }
            DB::beginTransaction();
            $invoice->update(['status' => 'void']);

            // Reversal logic for split invoices
            if (isset($invoice->split_details['group_id'])) {
                Invoice::where('order_id', $invoice->order_id)
                    ->where('id', '!=', $invoice->id)
                    ->where('split_details->group_id', $invoice->split_details['group_id'])
                    ->whereIn('status', ['issued', 'draft']) // Only void unpaid ones
                    ->update(['status' => 'void']);
            }

            DB::commit();
            return response()->json(['success' => true, 'message' => 'Invoice voided.', 'data' => $invoice]);
        } catch (\Throwable $e) {
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Delete an unpaid invoice (Admin only).
     * If remove_service=true, also removes the associated service from the order.
     */
    public function destroy(Request $request, string $uuid): JsonResponse
    {
        $user = auth()->user();
        if (!$user || !($user instanceof \App\Models\User)) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized. Admin access required.'
            ], 403);
        }

        try {
            $invoice = Invoice::where('uuid', $uuid)->with(['items', 'order'])->firstOrFail();

            if ($invoice->status === 'paid' || (float)$invoice->paid_amount > 0) {
                return response()->json([
                    'success' => false,
                    'message' => 'Paid invoices cannot be deleted. Please issue a refund first.'
                ], 422);
            }

            $order = $invoice->order;
            $removeService = filter_var($request->input('remove_service', false), FILTER_VALIDATE_BOOLEAN);

            // If requested to also remove the service and invoice is tied to an order service
            if ($removeService && $order) {
                $serviceItem = $invoice->items->firstWhere('order_service_id', '!=', null);
                if ($serviceItem && $serviceItem->order_service_id) {
                    $orderService = OrderService::where('order_id', $order->id)->where('id', $serviceItem->order_service_id)->first();
                    if ($orderService) {
                        $orderController = app(OrderController::class);
                        return $orderController->removeService($request, $order->uuid, $orderService->uuid);
                    }
                }
            }

            DB::beginTransaction();

            // Void in QuickBooks if synced
            if ($invoice->quickbooks_invoice_id) {
                try {
                    app(\App\Services\QuickBooksService::class)->voidInvoice($invoice->quickbooks_invoice_id);
                } catch (\Throwable $e) {
                    Log::warning('Failed to void invoice in QuickBooks on delete: ' . $e->getMessage());
                }
            }

            // Delete invoice items
            $invoice->items()->delete();

            // Delete the invoice
            $invoice->delete();

            // Synchronize remaining invoices and order status
            if ($order) {
                Invoice::syncOrderInvoices($order);
                Invoice::syncOrderStatus($order);
            }

            DB::commit();

            return response()->json([
                'success' => true,
                'message' => 'Invoice deleted successfully.'
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            Log::error('Invoice Deletion Error: ' . $e->getMessage(), [
                'uuid' => $uuid,
                'trace' => $e->getTraceAsString()
            ]);
            return response()->json([
                'success' => false,
                'message' => 'An error occurred while deleting the invoice: ' . $e->getMessage()
            ], 500);
        }
    }

    public function markPaid(Request $request, string $uuid): JsonResponse
    {
        if (!($request->user() instanceof \App\Models\User)) {
            return response()->json(['success' => false, 'message' => 'Admin access required to record payment.'], 403);
        }

        $request->validate([
            'amount'         => 'required|numeric|min:0.01',
            'payment_method' => 'nullable|string',
            'notes'          => 'nullable|string',
            'payment_mode'   => 'nullable|string|in:on_behalf,self', // Split invoice tracking
            'payer_uuid'     => 'nullable|string',                   // Who is actually paying
        ]);

        try {
            $invoice = Invoice::where('uuid', $uuid)->with('items.orderService')->firstOrFail();

            if ($invoice->isBlockedByCancellation() || $invoice->status === 'refunded') {
                return response()->json(['success' => false, 'message' => "Cannot record payment for {$invoice->status} invoice."], 422);
            }

            DB::beginTransaction();

            $amount = (float) $request->amount;
            $remainingBalance = max(0, round((float) $invoice->total - (float) $invoice->paid_amount, 2));
            if ($amount > $remainingBalance && $remainingBalance > 0) {
                $amount = $remainingBalance;
            }
            $paymentMode = $request->payment_mode;
            $payerAgentId = $request->payer_uuid
                ? Agent::where('uuid', $request->payer_uuid)->value('id')
                : null;

            // Determine agent_id based on payment mode
            // 'self' = payer takes ownership (agent's money)
            // 'on_behalf' or null = invoice owner's expense (co-agent's money)
            $effectiveAgentId = $invoice->agent_id;
            if ($paymentMode === 'self' && $payerAgentId) {
                $effectiveAgentId = $payerAgentId;
            }

            $authUser = auth()->user();
            $creatorName = $authUser ? trim($authUser->first_name . ' ' . $authUser->last_name) : 'Admin';
            $creatorEmail = $authUser ? $authUser->email : null;
            $creatorUuid = $authUser ? $authUser->uuid : null;
            $isPaidByAdmin = $authUser && !($authUser instanceof Agent);

            // Determine if payment is for a specific service or full order
            $paymentType = 'full';
            $serviceUuid = null;
            $orderServiceId = null;
            if ($invoice->items->count() === 1 && $invoice->items->first()->order_service_id) {
                $paymentType = 'service';
                $orderServiceId = $invoice->items->first()->order_service_id;
                $serviceUuid = $invoice->items->first()->orderService?->uuid;
            }

            $payment = AgentPayment::create([
                'agent_id'         => $effectiveAgentId,
                'paid_by_agent_id' => $payerAgentId,
                'order_id'         => $invoice->order_id,
                'invoice_id'       => $invoice->id,
                'order_service_id' => $orderServiceId,
                'amount'           => $amount,
                'currency'         => $invoice->currency,
                'status'           => 'succeeded',
                'payment_method'   => $request->payment_method ?? 'manual',
                'payment_type'     => $paymentType,
                'payment_mode'     => $paymentMode,
                'paid_at'          => now(),
                'meta'             => [
                    'type'          => 'manual_payment',
                    'notes'         => $request->notes ?? null,
                    'creator_uuid'  => $creatorUuid,
                    'creator_name'  => $creatorName,
                    'creator_email' => $creatorEmail,
                    'paid_by_admin' => $isPaidByAdmin,
                ],
            ]);

            $newPaid = (float) $invoice->paid_amount + $amount;
            $isFullyPaid = $newPaid >= (float) $invoice->total;
            
            $invoice->update([
                'paid_amount' => $newPaid,
                'status'      => $isFullyPaid ? 'paid' : 'partially_paid',
                'paid_at'     => $isFullyPaid ? now() : $invoice->paid_at,
            ]);

            // If fully paid, activate any pending Matterport renewals attached to this invoice
            if ($isFullyPaid) {
                self::activateMatterportRenewalForInvoice($invoice, $request->payment_method ?? 'manual');
            }


            // Sync with Order, in-portal notifications, email notifications, and other invoices
            \App\Http\Controllers\Api\StripeAgentWebhookController::updateOrderAfterPayment(
                $invoice->order_id,
                $amount,
                $paymentType,
                $serviceUuid,
                $payment
            );

            DB::commit();

            // Dispatch QuickBooks Sync
            \App\Jobs\SyncInvoiceToQuickBooks::dispatch($invoice->id);

            return response()->json(['success' => true, 'message' => 'Payment recorded.', 'data' => $invoice->fresh(['payments', 'items'])]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Transfer ownership of unpaid co-agent invoice(s) to the order's primary/main agent.
     *
     * Modes:
     * - full_merge (Case #2): Neither agent paid yet -> merge co-agent share into main agent's
     *   main + service invoices (100%), void co-agent unpaid invoices for audit/history.
     * - partial_merge (Case #3A): Co-agent paid some services, main agent paid $0 -> merge
     *   unpaid co-agent shares into main agent's invoices, trim unpaid lines off co-agent's
     *   main invoice so it becomes paid ($0 due), void unpaid co-agent service invoices.
     * - separate_transfer (Case #3B): Main agent already paid/synced -> keep transferred unpaid
     *   invoice(s) separate under the main agent without touching already-paid invoices.
     */
    public function transferToPrimary(Request $request, string $uuid): JsonResponse
    {
        if (!($request->user() instanceof \App\Models\User)) {
            return response()->json(['success' => false, 'message' => 'Admin access required to transfer invoice ownership.'], 403);
        }

        $request->validate([
            'reason' => 'nullable|string|max:1000',
        ]);

        try {
            $invoice = Invoice::with(['order.agent', 'agent'])->where('uuid', $uuid)->firstOrFail();

            if (!in_array($invoice->agent_type, ['co-agent', 'co_agent'], true)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only co-agent invoices can be transferred to the main agent.',
                ], 422);
            }

            $order = $invoice->order;
            if (!$order || !$order->agent_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This invoice is not linked to an order with a primary agent.',
                ], 422);
            }

            if ((int) $invoice->agent_id === (int) $order->agent_id) {
                return response()->json([
                    'success' => false,
                    'message' => 'This invoice is already owned by the main agent.',
                ], 422);
            }

            $status = strtolower((string) $invoice->status);
            $isPartiallyPaidMain = $status === 'partially_paid' && $this->isConsolidatedInvoiceRow($invoice);
            if (!$isPartiallyPaidMain && (!in_array($status, ['draft', 'issued'], true) || (float) $invoice->paid_amount > 0)) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only unpaid invoices (or a partially paid co-agent main invoice with unpaid services) can be transferred.',
                ], 422);
            }

            if (!$isPartiallyPaidMain && !empty($invoice->quickbooks_invoice_id)) {
                return response()->json([
                    'success' => false,
                    'message' => 'This invoice is already synced to QuickBooks under the co-agent and cannot be transferred directly.',
                ], 422);
            }

            $oldAgent = $invoice->agent;
            $primaryAgent = $order->agent;
            $oldAgentId = (int) $invoice->agent_id;
            $primaryAgentId = (int) $order->agent_id;
            $oldAgentName = $oldAgent
                ? (trim($oldAgent->first_name . ' ' . $oldAgent->last_name) ?: $oldAgent->email)
                : "Agent #{$oldAgentId}";
            $primaryAgentName = $primaryAgent
                ? (trim($primaryAgent->first_name . ' ' . $primaryAgent->last_name) ?: $primaryAgent->email)
                : "Agent #{$primaryAgentId}";
            $reason = $request->filled('reason') ? trim((string) $request->reason) : null;
            $admin = $request->user();
            $now = now();

            $transferredUuids = [];
            $transferMode = 'separate_transfer';
            $coAgentMainToResyncQbId = null;

            $auditLine = "Transferred from {$oldAgentName} to {$primaryAgentName} on " . $now->format('Y-m-d');
            $mergeAuditLine = "Transferred & merged from {$oldAgentName} on " . $now->format('Y-m-d');
            if ($reason) {
                $auditLine .= " (Reason: {$reason})";
                $mergeAuditLine .= " (Reason: {$reason})";
            }

            DB::transaction(function () use (
                $order,
                $oldAgentId,
                $primaryAgentId,
                $oldAgentName,
                $primaryAgentName,
                $reason,
                $admin,
                $now,
                $auditLine,
                $mergeAuditLine,
                &$transferredUuids,
                &$transferMode,
                &$coAgentMainToResyncQbId
            ) {
                $coAgentActiveInvoices = Invoice::with('items')
                    ->where('order_id', $order->id)
                    ->where('agent_id', $oldAgentId)
                    ->whereIn('agent_type', ['co-agent', 'co_agent'])
                    ->whereNotIn('status', ['void', 'cancelled'])
                    ->lockForUpdate()
                    ->get();

                $coAgentMainInvoice = $coAgentActiveInvoices->first(fn (Invoice $inv) => $this->isConsolidatedInvoiceRow($inv));
                $coAgentServiceInvoices = $coAgentActiveInvoices->reject(fn (Invoice $inv) => $this->isConsolidatedInvoiceRow($inv));

                $coAgentUnpaidServiceInvoices = $coAgentServiceInvoices->filter(function (Invoice $inv) {
                    $st = strtolower((string) $inv->status);
                    return in_array($st, ['draft', 'issued'], true)
                        && (float) $inv->paid_amount <= 0
                        && empty($inv->quickbooks_invoice_id);
                })->values();

                $coAgentPaidServiceInvoices = $coAgentServiceInvoices->filter(function (Invoice $inv) {
                    $st = strtolower((string) $inv->status);
                    return in_array($st, ['paid', 'partially_paid'], true)
                        || (float) $inv->paid_amount > 0
                        || !empty($inv->quickbooks_invoice_id);
                })->values();

                if ($coAgentUnpaidServiceInvoices->isEmpty() && (!$coAgentMainInvoice || !in_array(strtolower((string) $coAgentMainInvoice->status), ['draft', 'issued'], true) || (float) $coAgentMainInvoice->paid_amount > 0)) {
                    throw new \RuntimeException('No unpaid co-agent invoices are available to transfer.');
                }

                // Load primary agent's original (non-transferred) active invoices
                $primaryOriginals = Invoice::with('items')
                    ->where('order_id', $order->id)
                    ->where('agent_id', $primaryAgentId)
                    ->where('agent_type', 'primary')
                    ->whereNull('original_agent_id')
                    ->whereNotIn('status', ['void', 'cancelled'])
                    ->lockForUpdate()
                    ->get();

                $primaryMainInvoice = $primaryOriginals->first(fn (Invoice $inv) => $this->isConsolidatedInvoiceRow($inv));
                $primaryServiceInvoices = $primaryOriginals->reject(fn (Invoice $inv) => $this->isConsolidatedInvoiceRow($inv));
                $primaryHasAnyPayment = $primaryOriginals->contains(function (Invoice $inv) {
                    $st = strtolower((string) $inv->status);
                    return in_array($st, ['paid', 'partially_paid'], true)
                        || (float) $inv->paid_amount > 0
                        || !empty($inv->quickbooks_invoice_id);
                });

                // MERGE MODE: Case #2 (full_merge) or Case #3A (partial_merge)
                if (!$primaryHasAnyPayment && $primaryMainInvoice) {
                    $isFullMerge = $coAgentPaidServiceInvoices->isEmpty();
                    $transferMode = $isFullMerge ? 'full_merge' : 'partial_merge';
                    $transferredOrderServiceIds = [];

                    foreach ($coAgentUnpaidServiceInvoices as $coSvcInv) {
                        $coItems = $coSvcInv->items->where('is_extra', false);
                        $osIds = $coItems->pluck('order_service_id')->filter()->values()->all();
                        $transferredOrderServiceIds = array_merge($transferredOrderServiceIds, $osIds);

                        // Find matching primary unpaid service invoice
                        $matchingPrimarySvcInv = $primaryServiceInvoices->first(function (Invoice $pInv) use ($osIds) {
                            return $pInv->items->where('is_extra', false)
                                ->pluck('order_service_id')
                                ->intersect($osIds)
                                ->isNotEmpty();
                        });

                        foreach ($coItems as $coItem) {
                            $auditMeta = [
                                'merged_from_invoice_id' => $coSvcInv->id,
                                'merged_from_invoice_number' => $coSvcInv->invoice_number,
                                'transferred_from_agent_id' => $oldAgentId,
                                'transferred_from_agent_name' => $oldAgentName,
                                'transferred_at' => $now->toIso8601String(),
                            ];

                            // 1. Merge into matching primary service invoice
                            if ($matchingPrimarySvcInv) {
                                $pItem = $matchingPrimarySvcInv->items
                                    ->where('is_extra', false)
                                    ->firstWhere('order_service_id', $coItem->order_service_id);
                                if ($pItem) {
                                    $newAmount = round((float) $pItem->amount + (float) $coItem->amount, 2);
                                    $newUnit = round((float) $pItem->unit_price + (float) $coItem->unit_price, 2);
                                    $cleanDesc = $this->stripSplitPercentSuffix((string) $pItem->description);
                                    $existingMeta = is_array($pItem->meta) ? $pItem->meta : [];
                                    $pItem->update([
                                        'description' => $cleanDesc,
                                        'unit_price' => $newUnit,
                                        'amount' => $newAmount,
                                        'meta' => array_merge($existingMeta, $auditMeta),
                                    ]);
                                } else {
                                    InvoiceItem::create([
                                        'invoice_id' => $matchingPrimarySvcInv->id,
                                        'order_service_id' => $coItem->order_service_id,
                                        'description' => $this->stripSplitPercentSuffix((string) $coItem->description),
                                        'quantity' => $coItem->quantity,
                                        'unit_price' => $coItem->unit_price,
                                        'amount' => $coItem->amount,
                                        'is_extra' => false,
                                        'gst_enabled' => $coItem->gst_enabled ?? true,
                                        'pst_enabled' => $coItem->pst_enabled ?? false,
                                        'meta' => $auditMeta,
                                    ]);
                                }
                            }

                            // 2. Merge into primary main (consolidated) invoice
                            $pmItem = $primaryMainInvoice->items
                                ->where('is_extra', false)
                                ->firstWhere('order_service_id', $coItem->order_service_id);
                            if ($pmItem) {
                                $newAmount = round((float) $pmItem->amount + (float) $coItem->amount, 2);
                                $newUnit = round((float) $pmItem->unit_price + (float) $coItem->unit_price, 2);
                                $cleanDesc = $this->stripSplitPercentSuffix((string) $pmItem->description);
                                $existingMeta = is_array($pmItem->meta) ? $pmItem->meta : [];
                                $pmItem->update([
                                    'description' => $cleanDesc,
                                    'unit_price' => $newUnit,
                                    'amount' => $newAmount,
                                    'meta' => array_merge($existingMeta, $auditMeta),
                                ]);
                            } else {
                                InvoiceItem::create([
                                    'invoice_id' => $primaryMainInvoice->id,
                                    'order_service_id' => $coItem->order_service_id,
                                    'description' => $this->stripSplitPercentSuffix((string) $coItem->description),
                                    'quantity' => $coItem->quantity,
                                    'unit_price' => $coItem->unit_price,
                                    'amount' => $coItem->amount,
                                    'is_extra' => false,
                                    'gst_enabled' => $coItem->gst_enabled ?? true,
                                    'pst_enabled' => $coItem->pst_enabled ?? false,
                                    'meta' => $auditMeta,
                                ]);
                            }
                        }

                        if ($matchingPrimarySvcInv) {
                            $pSvcNotes = trim((string) ($matchingPrimarySvcInv->notes ?? ''));
                            $pSvcSplitDetails = is_array($matchingPrimarySvcInv->split_details) ? $matchingPrimarySvcInv->split_details : [];
                            $pSvcMergedFrom = is_array($pSvcSplitDetails['merged_from'] ?? null) ? $pSvcSplitDetails['merged_from'] : [];
                            $pSvcMergedFrom[] = [
                                'agent_id' => $oldAgentId,
                                'agent_name' => $oldAgentName,
                                'mode' => $transferMode,
                                'merged_from_invoice_id' => $coSvcInv->id,
                                'merged_from_invoice_number' => $coSvcInv->invoice_number,
                                'transferred_at' => $now->toIso8601String(),
                                'reason' => $reason,
                            ];
                            $pSvcSplitDetails['merged_from'] = $pSvcMergedFrom;
                            // Keep merged primary service invoice at 100% during future syncOrderInvoices() runs
                            $pSvcSplitDetails['merged_full_order'] = true;

                            $matchingPrimarySvcInv->update([
                                'split_details' => $pSvcSplitDetails,
                                'notes' => $pSvcNotes !== '' ? "{$pSvcNotes} | {$mergeAuditLine}" : $mergeAuditLine,
                            ]);
                            $matchingPrimarySvcInv->fresh(['items'])->recalculateTotals();
                        }

                        // Void the transferred co-agent service invoice (preserve audit trail)
                        $coSvcNotes = trim((string) ($coSvcInv->notes ?? ''));
                        $coSvcInv->update([
                            'original_agent_id' => $coSvcInv->original_agent_id ?? $oldAgentId,
                            'status'            => 'void',
                            'transferred_at'    => $now,
                            'transferred_by'    => $admin->id,
                            'transfer_reason'   => $reason,
                            'notes'             => $coSvcNotes !== '' ? "{$coSvcNotes} | {$auditLine} (Merged into {$primaryMainInvoice->invoice_number})" : "{$auditLine} (Merged into {$primaryMainInvoice->invoice_number})",
                        ]);
                        $transferredUuids[] = $coSvcInv->uuid;
                    }

                    // Update primary main invoice split_details & audit note
                    $pSplitDetails = is_array($primaryMainInvoice->split_details) ? $primaryMainInvoice->split_details : [];
                    $mergedFrom = is_array($pSplitDetails['merged_from'] ?? null) ? $pSplitDetails['merged_from'] : [];
                    $mergedFrom[] = [
                        'agent_id' => $oldAgentId,
                        'agent_name' => $oldAgentName,
                        'mode' => $transferMode,
                        'transferred_order_service_ids' => array_values(array_unique($transferredOrderServiceIds)),
                        'transferred_at' => $now->toIso8601String(),
                        'reason' => $reason,
                    ];
                    $pSplitDetails['merged_from'] = $mergedFrom;
                    if ($isFullMerge) {
                        $pSplitDetails['merged_full_order'] = true;
                    }

                    $pmNotes = trim((string) ($primaryMainInvoice->notes ?? ''));
                    $primaryMainInvoice->update([
                        'split_details' => $pSplitDetails,
                        'notes' => $pmNotes !== '' ? "{$pmNotes} | {$mergeAuditLine}" : $mergeAuditLine,
                    ]);
                    $primaryMainInvoice->fresh(['items'])->recalculateTotals();

                    // Handle co-agent main invoice (including proportional global discount lines)
                    if ($coAgentMainInvoice) {
                        $uniqueTransferredOsIds = array_values(array_unique($transferredOrderServiceIds));
                        $coMainItems = $coAgentMainInvoice->items;
                        $globalDiscountLines = $coMainItems->filter(
                            fn ($it) => (float) $it->amount < 0 && empty($it->order_service_id)
                        );

                        if ($globalDiscountLines->isNotEmpty()) {
                            if ($isFullMerge) {
                                $discountRatio = 1.0;
                            } else {
                                $totalPositive = (float) $coMainItems
                                    ->where('is_extra', false)
                                    ->where('amount', '>', 0)
                                    ->sum('amount');
                                $transferredPositive = (float) $coMainItems
                                    ->where('is_extra', false)
                                    ->whereIn('order_service_id', $uniqueTransferredOsIds)
                                    ->where('amount', '>', 0)
                                    ->sum('amount');
                                $discountRatio = $totalPositive > 0
                                    ? min(1.0, $transferredPositive / $totalPositive)
                                    : 0.0;
                            }

                            if ($discountRatio > 0) {
                                $primaryGlobalDiscounts = $primaryMainInvoice->fresh(['items'])->items->filter(
                                    fn ($it) => (float) $it->amount < 0 && empty($it->order_service_id)
                                );

                                foreach ($globalDiscountLines as $coDisc) {
                                    $origDiscAmt = (float) $coDisc->amount; // negative
                                    $movedDiscAmt = round($origDiscAmt * $discountRatio, 2);
                                    $remainingDiscAmt = round($origDiscAmt - $movedDiscAmt, 2);

                                    if (abs($movedDiscAmt) >= 0.01) {
                                        $cleanDiscDesc = $this->stripSplitPercentSuffix((string) $coDisc->description);
                                        $matchingPrimDisc = $primaryGlobalDiscounts->first(
                                            fn ($pd) => strcasecmp(
                                                $this->stripSplitPercentSuffix((string) $pd->description),
                                                $cleanDiscDesc
                                            ) === 0
                                        );

                                        if ($matchingPrimDisc) {
                                            $oldPrimDiscAmt = (float) $matchingPrimDisc->amount;
                                            $newPrimDiscAmt = round($oldPrimDiscAmt + $movedDiscAmt, 2);
                                            $primMeta = is_array($matchingPrimDisc->meta) ? $matchingPrimDisc->meta : [];
                                            if (abs($oldPrimDiscAmt) >= 0.01) {
                                                $scale = $newPrimDiscAmt / $oldPrimDiscAmt;
                                                if (isset($primMeta['gst_applicable_amount'])) {
                                                    $primMeta['gst_applicable_amount'] = round((float) $primMeta['gst_applicable_amount'] * $scale, 2);
                                                }
                                                if (isset($primMeta['pst_applicable_amount'])) {
                                                    $primMeta['pst_applicable_amount'] = round((float) $primMeta['pst_applicable_amount'] * $scale, 2);
                                                }
                                            } else {
                                                unset($primMeta['gst_applicable_amount'], $primMeta['pst_applicable_amount']);
                                            }
                                            $matchingPrimDisc->update([
                                                'description' => $cleanDiscDesc,
                                                'unit_price' => $newPrimDiscAmt,
                                                'amount' => $newPrimDiscAmt,
                                                'meta' => $primMeta,
                                            ]);
                                        } else {
                                            InvoiceItem::create([
                                                'invoice_id' => $primaryMainInvoice->id,
                                                'order_service_id' => null,
                                                'description' => $cleanDiscDesc,
                                                'quantity' => 1,
                                                'unit_price' => $movedDiscAmt,
                                                'amount' => $movedDiscAmt,
                                                'is_extra' => false,
                                                'gst_enabled' => $coDisc->gst_enabled ?? true,
                                                'pst_enabled' => $coDisc->pst_enabled ?? false,
                                                'meta' => [
                                                    'transferred_from_agent_id' => $oldAgentId,
                                                    'transferred_from_agent_name' => $oldAgentName,
                                                    'merged_from_invoice_id' => $coAgentMainInvoice->id,
                                                    'transferred_at' => $now->toIso8601String(),
                                                ],
                                            ]);
                                        }

                                        if (!$isFullMerge) {
                                            if (abs($remainingDiscAmt) < 0.01) {
                                                $coDisc->delete();
                                            } else {
                                                $coMeta = is_array($coDisc->meta) ? $coDisc->meta : [];
                                                if (abs($origDiscAmt) >= 0.01) {
                                                    $coScale = $remainingDiscAmt / $origDiscAmt;
                                                    if (isset($coMeta['gst_applicable_amount'])) {
                                                        $coMeta['gst_applicable_amount'] = round((float) $coMeta['gst_applicable_amount'] * $coScale, 2);
                                                    }
                                                    if (isset($coMeta['pst_applicable_amount'])) {
                                                        $coMeta['pst_applicable_amount'] = round((float) $coMeta['pst_applicable_amount'] * $coScale, 2);
                                                    }
                                                } else {
                                                    unset($coMeta['gst_applicable_amount'], $coMeta['pst_applicable_amount']);
                                                }
                                                $coDisc->update([
                                                    'unit_price' => $remainingDiscAmt,
                                                    'amount' => $remainingDiscAmt,
                                                    'meta' => $coMeta,
                                                ]);
                                            }
                                        }
                                    }
                                }

                                // Recompute primary main invoice after moving discount share
                                $primaryMainInvoice->fresh(['items'])->recalculateTotals();
                            }
                        }

                        if ($isFullMerge) {
                            $cmNotes = trim((string) ($coAgentMainInvoice->notes ?? ''));
                            $coAgentMainInvoice->update([
                                'original_agent_id' => $coAgentMainInvoice->original_agent_id ?? $oldAgentId,
                                'status'            => 'void',
                                'transferred_at'    => $now,
                                'transferred_by'    => $admin->id,
                                'transfer_reason'   => $reason,
                                'notes'             => $cmNotes !== '' ? "{$cmNotes} | {$auditLine} (Merged into {$primaryMainInvoice->invoice_number})" : "{$auditLine} (Merged into {$primaryMainInvoice->invoice_number})",
                            ]);
                            $transferredUuids[] = $coAgentMainInvoice->uuid;
                        } else {
                            // Case #3A: Trim unpaid transferred lines off co-agent main invoice so it closes cleanly as PAID
                            if (!empty($uniqueTransferredOsIds)) {
                                InvoiceItem::where('invoice_id', $coAgentMainInvoice->id)
                                    ->whereIn('order_service_id', $uniqueTransferredOsIds)
                                    ->delete();
                            }
                            $cmNotes = trim((string) ($coAgentMainInvoice->notes ?? ''));
                            $coAgentMainInvoice->update([
                                'notes' => $cmNotes !== '' ? "{$cmNotes} | Unpaid services transferred to {$primaryAgentName} on " . $now->format('Y-m-d') : "Unpaid services transferred to {$primaryAgentName} on " . $now->format('Y-m-d'),
                            ]);
                            $coAgentMainInvoice->fresh(['items'])->recalculateTotals();
                            if (!empty($coAgentMainInvoice->quickbooks_invoice_id)) {
                                $coAgentMainToResyncQbId = $coAgentMainInvoice->id;
                            }
                        }
                    }

                    Invoice::syncOrderStatus($order);
                    return;
                }

                // CASE #3B FALLBACK: Main agent already paid/synced -> separate transferred invoice(s)
                $invoicesToTransfer = Invoice::where('order_id', $order->id)
                    ->where('agent_id', $oldAgentId)
                    ->whereIn('agent_type', ['co-agent', 'co_agent'])
                    ->whereIn('status', ['draft', 'issued'])
                    ->where('paid_amount', '<=', 0)
                    ->whereNull('quickbooks_invoice_id')
                    ->lockForUpdate()
                    ->get();

                foreach ($invoicesToTransfer as $inv) {
                    $existingNotes = trim((string) ($inv->notes ?? ''));
                    $updatedNotes = $existingNotes !== ''
                        ? "{$existingNotes} | {$auditLine}"
                        : $auditLine;

                    $inv->update([
                        'original_agent_id' => $inv->original_agent_id ?? $oldAgentId,
                        'agent_id'          => $primaryAgentId,
                        'agent_type'        => 'primary',
                        'transferred_at'    => $now,
                        'transferred_by'    => $admin->id,
                        'transfer_reason'   => $reason,
                        'notes'             => $updatedNotes,
                    ]);

                    $transferredUuids[] = $inv->uuid;
                }
            });

            if ($coAgentMainToResyncQbId) {
                \App\Jobs\SyncInvoiceToQuickBooks::dispatch($coAgentMainToResyncQbId);
            }

            $count = count($transferredUuids);
            $freshInvoice = $invoice->fresh([
                'order:id,uuid,property_id,order_status,payment_status,amount,created_at',
                'order.property:id,address,suite,city,province,postal_code,country,square_footage',
                'agent:id,uuid,first_name,last_name,email',
                'originalAgent:id,uuid,first_name,last_name,email',
                'items',
                'items.orderService:id,uuid,service_id,option_id,amount,status,payment_status',
                'items.orderService.option:id,uuid,title,quantity,sq_ft_range,sq_ft_rate',
                'items.orderService.service:id,name,category_id',
                'items.orderService.service.category:id,name',
                'payments:id,uuid,invoice_id,amount,status,paid_at,stripe_receipt_url,payment_method',
            ]);

            $message = match ($transferMode) {
                'full_merge' => "All unpaid invoices from {$oldAgentName} were transferred and merged into {$primaryAgentName}'s main invoice.",
                'partial_merge' => "Unpaid services from {$oldAgentName} were transferred and merged into {$primaryAgentName}'s invoice. {$oldAgentName}'s paid share remains closed separately.",
                default => $count === 1
                    ? "Invoice transferred from {$oldAgentName} to {$primaryAgentName}."
                    : "{$count} invoices transferred from {$oldAgentName} to {$primaryAgentName}.",
            };

            return response()->json([
                'success' => true,
                'message' => $message,
                'transfer_mode' => $transferMode,
                'data' => $freshInvoice,
                'transferred_count' => $count,
                'transferred_invoice_uuids' => $transferredUuids,
            ]);
        } catch (\Throwable $e) {
            Log::error('InvoiceController@transferToPrimary error: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    private function isConsolidatedInvoiceRow(Invoice $invoice): bool
    {
        $notes = strtolower((string) ($invoice->notes ?? ''));
        if (str_contains($notes, 'consolidated') || str_contains($notes, 'add-on service invoice')) {
            return true;
        }
        if (str_contains($notes, 'service invoice')) {
            return false;
        }
        $distinctSvcs = $invoice->items->where('is_extra', false)->pluck('order_service_id')->filter()->unique();
        return $distinctSvcs->count() > 1;
    }

    private function stripSplitPercentSuffix(string $description): string
    {
        return trim((string) preg_replace('/\s*\(\s*\d+(?:\.\d+)?%\s*\)\s*$/', '', $description));
    }

    public function refund(Request $request, string $uuid): JsonResponse
    {
        if (!($request->user() instanceof \App\Models\User)) {
            return response()->json(['success' => false, 'message' => 'Admin access required to refund invoices.'], 403);
        }

        $request->validate([
            'amount' => 'required_without:items|numeric|min:0.01',
            'notes' => 'nullable|string',
            'items' => 'nullable|array',
            'items.*.description' => 'required_with:items|string',
            'items.*.amount' => 'required_with:items|numeric|min:0',
            'items.*.tax_amount' => 'nullable|numeric|min:0',
            'items.*.quantity' => 'nullable|integer|min:1',
            'items.*.unit_price' => 'nullable|numeric',
            'items.*.order_service_id' => 'nullable|integer',
            'items.*.revoke_media_access' => 'nullable|boolean',
            'revoke_media_access' => 'nullable|boolean',
        ]);

        try {
            $revokeMediaAccess = $request->has('revoke_media_access')
                ? filter_var($request->input('revoke_media_access'), FILTER_VALIDATE_BOOLEAN)
                : true;

            $invoice = Invoice::where('uuid', $uuid)->with(['payments', 'items.orderService', 'agent', 'order.property'])->firstOrFail();

            if (in_array($invoice->status, ['draft', 'issued', 'void'])) {
                return response()->json(['success' => false, 'message' => "Cannot refund a {$invoice->status} invoice."], 422);
            }

            $refundItems = $request->input('items', []);
            $calculatedSubtotal = 0;
            $calculatedTax = 0;

            if (!empty($refundItems)) {
                foreach ($refundItems as $ri) {
                    $calculatedSubtotal += (float) ($ri['amount'] ?? 0);
                    $calculatedTax += (float) ($ri['tax_amount'] ?? 0);
                }
                $refundAmount = round($calculatedSubtotal + $calculatedTax, 2);
            } else {
                $refundAmount = (float) $request->amount;
            }

            $refundableBalance = round((float)$invoice->paid_amount - (float)$invoice->refunded_amount, 2);
            if ($refundAmount > $refundableBalance) {
                return response()->json(['success' => false, 'message' => "Refund amount (\${$refundAmount}) exceeds refundable balance (\${$refundableBalance})."], 422);
            }

            DB::beginTransaction();

            // Try to find a Stripe payment to refund against.
            // First check this invoice's own payment records; if not found, search
            // across all succeeded payments on this order (the original charge may have
            // been recorded against a service/child invoice instead of the main invoice).
            $stripePayment = $invoice->payments
                ->whereNotNull('stripe_payment_intent_id')
                ->where('status', 'succeeded')
                ->where('payment_type', '!=', 'refund')
                ->first();

            if (!$stripePayment && $invoice->order_id) {
                $stripePayment = AgentPayment::where('order_id', $invoice->order_id)
                    ->whereNotNull('stripe_payment_intent_id')
                    ->where('status', 'succeeded')
                    ->where('payment_type', '!=', 'refund')
                    ->orderByDesc('paid_at')
                    ->first();
            }

            $refundMethod = 'manual';
            $stripeRefundId = null;

            if ($stripePayment) {
                $organization = $invoice->organization_id
                    ? Organization::find($invoice->organization_id)
                    : ($invoice->order?->organization_id ? Organization::find($invoice->order->organization_id) : null);
                if (!StripeResolverService::isUsingOwnStripe($organization)) {
                    Log::warning('Stripe Refund skipped — organization has not configured BYO Stripe, falling back to manual.', [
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
                                'notes' => $request->notes,
                            ]
                        ]);
                        $refundMethod = 'stripe';
                        $stripeRefundId = $refund->id;
                    } catch (\Stripe\Exception\InvalidRequestException $e) {
                        // PI not found on this Stripe account (e.g. env mismatch, test vs live).
                        // Fall back to a manual refund so the accounting record is still created.
                        Log::warning('Stripe Refund skipped — PI not found on this account, falling back to manual: ' . $e->getMessage(), [
                            'invoice_uuid' => $invoice->uuid,
                            'stripe_pi'    => $stripePayment->stripe_payment_intent_id,
                        ]);
                        $refundMethod = 'manual';
                        $stripeRefundId = null;
                    } catch (\Exception $e) {
                        DB::rollBack();
                        Log::error('Stripe Refund error: ' . $e->getMessage());
                        return response()->json(['success' => false, 'message' => 'Stripe error: ' . $e->getMessage()], 500);
                    }
                }
            }

            // Create negative payment record for accounting/QuickBooks sync
            $refundPayment = AgentPayment::create([
                'agent_id'       => $invoice->agent_id,
                'order_id'       => $invoice->order_id,
                'invoice_id'     => $invoice->id,
                'amount'         => -$refundAmount, // Negative amount for refund
                'currency'       => $invoice->currency,
                'status'         => 'refunded',
                'payment_method' => $refundMethod,
                'payment_type'   => 'refund',
                'paid_at'        => now(),
                'meta'           => [
                    'type'             => 'refund',
                    'notes'            => $request->notes,
                    'stripe_refund_id' => $stripeRefundId,
                    'refund_items'     => $refundItems,
                    'subtotal'         => $calculatedSubtotal,
                    'tax_amount'       => $calculatedTax,
                    'tax_rate'         => $invoice->tax_rate,
                ],
            ]);

            $newRefunded = round((float) $invoice->refunded_amount + $refundAmount, 2);
            $remainingPaid = round((float) $invoice->paid_amount - $newRefunded, 2);

            $invoice->update([
                'refunded_amount' => $newRefunded,
                'status' => $remainingPaid <= 0 ? 'refunded' : 'partially_refunded'
            ]);

            // Update order services and their media_access
            if ($remainingPaid > 0) {
                $updatedAnyService = false;
                if (!empty($refundItems)) {
                    foreach ($refundItems as $ri) {
                        if (!empty($ri['order_service_id'])) {
                            $itemRevoke = isset($ri['revoke_media_access'])
                                ? filter_var($ri['revoke_media_access'], FILTER_VALIDATE_BOOLEAN)
                                : $revokeMediaAccess;
                            $os = \App\Models\OrderService::find($ri['order_service_id']);
                            if ($os) {
                                $os->update([
                                    'payment_status' => 'REFUNDED',
                                    'media_access' => $itemRevoke ? false : true,
                                ]);
                                $updatedAnyService = true;
                            }
                        }
                    }
                }

                if (!$updatedAnyService) {
                    foreach ($invoice->items as $item) {
                        if ($item->orderService) {
                            $itemTotal = round((float)$item->amount + (float)$item->tax_amount, 2);
                            if (abs($refundAmount - $itemTotal) < 0.05) {
                                $item->orderService->update([
                                    'payment_status' => 'REFUNDED',
                                    'media_access' => $revokeMediaAccess ? false : true,
                                ]);
                            }
                        }
                    }
                }
            } else {
                // Fully refunded invoice
                foreach ($invoice->items as $item) {
                    if ($item->orderService) {
                        $item->orderService->update([
                            'payment_status' => 'REFUNDED',
                            'media_access' => $revokeMediaAccess ? false : true,
                        ]);
                    }
                }

                $notes = strtolower($invoice->notes ?? '');
                $distinctServices = $invoice->items->where('is_extra', false)->pluck('order_service_id')->filter()->unique();
                $isMain = str_contains($notes, 'consolidated') || str_contains($notes, 'main invoice') || str_contains($notes, 'order invoice') || str_contains($notes, 'add-on service invoice') || ($distinctServices->count() > 1 && !str_contains($notes, 'service invoice'));

                if ($isMain) {
                    $siblingInvoices = Invoice::where('order_id', $invoice->order_id)
                        ->where('id', '!=', $invoice->id)
                        ->where('status', '!=', 'void')
                        ->get();

                    foreach ($siblingInvoices as $sib) {
                        $sibRefAmt = (float)$sib->paid_amount > 0 ? (float)$sib->paid_amount : (float)$sib->total;
                        $sib->update([
                            'status' => 'refunded',
                            'refunded_amount' => $sibRefAmt,
                            'paid_amount' => $sibRefAmt,
                        ]);
                    }

                    if ($invoice->order) {
                        $invoice->order->update([
                            'lock_materials' => $revokeMediaAccess ? true : false,
                            'payment_status' => 'REFUNDED',
                        ]);
                    }
                } else {
                    if ($invoice->order) {
                        $otherUnrefundedInvoices = Invoice::where('order_id', $invoice->order_id)
                            ->where('id', '!=', $invoice->id)
                            ->whereNotIn('status', ['refunded', 'void'])
                            ->exists();

                        if (!$otherUnrefundedInvoices) {
                            $invoice->order->update([
                                'lock_materials' => $revokeMediaAccess ? true : false,
                                'payment_status' => 'REFUNDED',
                            ]);
                        }
                    }
                }
            }

            // Sync all order invoices so their paid_amount and status reflect refunded order services
            if ($invoice->order) {
                Invoice::syncOrderStatus($invoice->order);
            }

            DB::commit();

            // Dispatch QuickBooks Refund Sync
            \App\Jobs\SyncRefundToQuickBooks::dispatch($invoice->id, $refundAmount);

            return response()->json([
                'success' => true, 
                'message' => 'Refund processed successfully.', 
                'data' => [
                    'invoice' => $invoice->fresh(['payments', 'items']),
                    'refund_receipt' => $this->formatRefundReceipt($refundPayment, $invoice)
                ]
            ]);
        } catch (\Throwable $e) {
            DB::rollBack();
            return response()->json(['success' => false, 'message' => $e->getMessage()], 500);
        }
    }

    /**
     * Get all refund receipts for a given invoice.
     */
    public function getRefundReceipts(string $uuid): JsonResponse
    {
        try {
            $invoice = Invoice::where('uuid', $uuid)->with(['agent', 'order.property'])->firstOrFail();
            $refundPayments = AgentPayment::where('invoice_id', $invoice->id)
                ->where(function($q) {
                    $q->where('payment_type', 'refund')->orWhere('status', 'refunded');
                })
                ->orderByDesc('created_at')
                ->get();

            $receipts = $refundPayments->map(function ($payment) use ($invoice) {
                return $this->formatRefundReceipt($payment, $invoice);
            });

            return response()->json([
                'status' => true,
                'message' => 'Refund receipts retrieved successfully',
                'data' => $receipts
            ]);
        } catch (\Exception $e) {
            return response()->json(['status' => false, 'message' => 'Failed to retrieve refund receipts', 'error' => $e->getMessage()], 500);
        }
    }

    /**
     * Format an AgentPayment refund record into a structured Refund Receipt.
     */
    protected function formatRefundReceipt(AgentPayment $payment, Invoice $invoice): array
    {
        $meta = is_array($payment->meta) ? $payment->meta : json_decode($payment->meta, true) ?? [];
        $refundAmount = abs((float) $payment->amount);
        $refundItems = $meta['refund_items'] ?? [];
        
        $subtotal = isset($meta['subtotal']) ? (float)$meta['subtotal'] : $refundAmount;
        $taxAmount = isset($meta['tax_amount']) ? (float)$meta['tax_amount'] : 0.00;

        return [
            'receipt_uuid'       => $payment->uuid,
            'receipt_number'     => 'REF-' . str_replace('INV-', '', $invoice->invoice_number) . '-' . $payment->id,
            'invoice_number'     => $invoice->invoice_number,
            'invoice_uuid'       => $invoice->uuid,
            'order_id'           => $invoice->order_id,
            'agent'              => [
                'name'  => trim(($invoice->agent->first_name ?? '') . ' ' . ($invoice->agent->last_name ?? '')),
                'email' => $invoice->agent->email ?? null,
            ],
            'property_address'   => $invoice->order && $invoice->order->property ? $invoice->order->property->address : null,
            'refunded_at'        => $payment->paid_at ?? $payment->created_at,
            'payment_method'     => $payment->payment_method,
            'stripe_refund_id'   => $meta['stripe_refund_id'] ?? null,
            'notes'              => $meta['notes'] ?? null,
            'subtotal'           => round($subtotal, 2),
            'tax_amount'         => round($taxAmount, 2),
            'tax_rate'           => $meta['tax_rate'] ?? $invoice->tax_rate,
            'total_refunded'     => round($refundAmount, 2),
            'items'              => $refundItems,
        ];
    }

    public function exportCsv(Request $request)
    {
        try {
            $user = Auth::user();
            
            $query = Invoice::with(['order.property', 'agent', 'items']);

            if ($user instanceof Agent) {
                // Agents only see their own (including their splits)
                $query->where('agent_id', $user->id);
            } elseif ($user instanceof User) {
                // Check if Org Admin
                if ($user->organization_id) {
                    $query->whereHas('agent', function($q) use ($user) {
                        $q->where('organization_id', $user->organization_id);
                    });
                }
                // If Super Admin (no org_id), they see everything
            } else {
                return response()->json(['success' => false, 'message' => 'Unauthorized'], 403);
            }

            if ($request->filled('status')) {
                $query->where('status', $request->status);
            }

            $invoices = $query->orderByDesc('created_at')->get();

            $filename = "invoices_" . now()->format('Y-m-d_His') . ".csv";
            $headers = [
                "Content-type"        => "text/csv",
                "Content-Disposition" => "attachment; filename=$filename",
                "Pragma"              => "no-cache",
                "Cache-Control"       => "must-revalidate, post-check=0, pre-check=0",
                "Expires"             => "0"
            ];

            $columns = ['Invoice #', 'Status', 'Agent', 'Property', 'Subtotal', 'Tax', 'Total', 'Paid', 'Issued At', 'Due Date'];

            $callback = function() use($invoices, $columns) {
                $file = fopen('php://output', 'w');
                fputcsv($file, $columns);

                foreach ($invoices as $invoice) {
                    fputcsv($file, [
                        $invoice->invoice_number,
                        $invoice->status,
                        $invoice->agent->first_name . ' ' . $invoice->agent->last_name,
                        $invoice->order->property->address ?? 'N/A',
                        $invoice->subtotal,
                        $invoice->tax_amount,
                        $invoice->total,
                        $invoice->paid_amount,
                        $invoice->issued_at?->format('Y-m-d'),
                        $invoice->due_date?->format('Y-m-d'),
                    ]);
                }
                fclose($file);
            };

            return response()->stream($callback, 200, $headers);

        } catch (\Exception $e) {
            Log::error('Invoice CSV Export failed: ' . $e->getMessage());
            return response()->json(['success' => false, 'message' => 'Export failed'], 500);
        }
    }

    private function authorizeInvoiceAccess(Invoice $invoice): void
    {
        $user = Auth::user();
        if ($user instanceof Agent) {
            // Agent can see their own invoices OR invoices for orders they own as primary agent
            $isOwner = $invoice->agent_id === $user->id;
            $isOrderOwner = $invoice->order && $invoice->order->agent_id === $user->id;

            if (!$isOwner && !$isOrderOwner) {
                abort(403, 'You do not have access to this invoice.');
            }
        } elseif ($user instanceof \App\Models\SubAccount) {
            if ($user->canViewAllAgentOrders()) {
                $isOwner = $invoice->agent_id === $user->agent_id;
                $isOrderOwner = $invoice->order && $invoice->order->agent_id === $user->agent_id;
                if (!$isOwner && !$isOrderOwner) {
                    abort(403, 'You do not have access to this invoice.');
                }
            } else {
                $subUuid = (string)$user->uuid;
                $subEmail = (string)$user->primary_email;
                $coAgentsStr = json_encode($invoice->order?->co_agents ?? []);
                $isCoAgent = str_contains($coAgentsStr, $subUuid) || str_contains($coAgentsStr, $subEmail);
                if (!$isCoAgent) {
                    abort(403, 'You do not have access to this invoice.');
                }
            }
        }
    }

    /**
     * Activate Matterport Renewal, extend tour link expiry date, unhide links, and dispatch confirmation email.
     */
    public static function activateMatterportRenewalForInvoice($invoice, $paymentMethod = 'manual')
    {
        if (!$invoice) {
            return;
        }

        if (is_numeric($invoice)) {
            $invoice = Invoice::withoutGlobalScopes()->find($invoice);
        }

        if (!$invoice) {
            return;
        }

        try {
            // Check if this invoice was ALREADY processed and activated (idempotency)
            $alreadyActivated = \App\Models\MatterportRenewal::withoutGlobalScopes()
                ->where('invoice_id', $invoice->id)
                ->where('payment_status', 'PAID')
                ->exists();

            if ($alreadyActivated) {
                // Ensure all links for the tour are indeed set to the paid renewal's expiry date
                $paidRenewals = \App\Models\MatterportRenewal::withoutGlobalScopes()
                    ->where('invoice_id', $invoice->id)
                    ->where('payment_status', 'PAID')
                    ->get();
                foreach ($paidRenewals as $pr) {
                    if ($pr->tour) {
                        $pr->tour->links()->update([
                            'expiry_date' => $pr->new_expiry_date,
                            'is_hidden' => false,
                        ]);
                    }
                }
                return;
            }

            // 1. First look for renewals explicitly tied to this invoice
            $renewals = \App\Models\MatterportRenewal::withoutGlobalScopes()
                ->where('invoice_id', $invoice->id)
                ->where('payment_status', '!=', 'PAID')
                ->get();

            // 2. If no direct renewal found, check if this is specifically a renewal invoice
            if ($renewals->isEmpty()) {
                $notes = strtolower($invoice->notes ?? '');
                $isRenewalInvoice = str_contains($notes, 'renewal') || str_contains($notes, 'hosting renewal');

                if (!$isRenewalInvoice) {
                    $invoice->loadMissing('items');
                    foreach ($invoice->items as $item) {
                        $desc = strtolower($item->description ?? '');
                        if (str_contains($desc, 'hosting renewal') || (str_contains($desc, 'renewal') && (str_contains($desc, 'matterport') || str_contains($desc, '3d tour') || str_contains($desc, 'tour')))) {
                            $isRenewalInvoice = true;
                            break;
                        }
                    }
                }

                if ($isRenewalInvoice && $invoice->order_id) {
                    $tour = \App\Models\Tour::withoutGlobalScopes()->where('order_id', $invoice->order_id)->first();
                    if ($tour) {
                        // Check if there is a pending renewal on this tour
                        $pendingRenewal = \App\Models\MatterportRenewal::withoutGlobalScopes()
                            ->where('tour_id', $tour->id)
                            ->where('payment_status', '!=', 'PAID')
                            ->latest()
                            ->first();

                        if ($pendingRenewal) {
                            $pendingRenewal->update(['invoice_id' => $invoice->id]);
                            $renewals = collect([$pendingRenewal]);
                        } else {
                            // Determine duration from notes / items or subtotal
                            $textToParse = ($invoice->notes ?? '') . ' ';
                            foreach ($invoice->items as $item) {
                                $textToParse .= ($item->description ?? '') . ' ';
                            }

                            $days = null;
                            $months = 1;
                            if (preg_match('/(\d+)\s*days?/i', $textToParse, $matches)) {
                                $days = intval($matches[1]);
                                $months = round($days / 30, 2);
                            } elseif (preg_match('/(\d+)\s*months?/i', $textToParse, $matches)) {
                                $months = intval($matches[1]);
                                $days = $months * 30;
                            } elseif (preg_match('/(\d+)\s*years?/i', $textToParse, $matches)) {
                                $months = intval($matches[1]) * 12;
                                $days = $months * 30;
                            }

                            $maxExpiry = $tour->links()->max('expiry_date');
                            $baseDate = ($maxExpiry && \Carbon\Carbon::parse($maxExpiry)->isFuture())
                                ? \Carbon\Carbon::parse($maxExpiry)
                                : now();

                            $newExpiryDate = ($days !== null && $days > 0)
                                ? $baseDate->copy()->addDays($days)
                                : $baseDate->copy()->addMonths($months > 0 ? $months : 1);

                            $firstLink = $tour->links()->first();
                            $createdRen = \App\Models\MatterportRenewal::create([
                                'tour_id' => $tour->id,
                                'tour_link_id' => $firstLink ? $firstLink->id : null,
                                'agent_id' => $invoice->agent_id,
                                'organization_id' => $invoice->organization_id,
                                'invoice_id' => $invoice->id,
                                'previous_expiry_date' => $maxExpiry ? \Carbon\Carbon::parse($maxExpiry)->toDateString() : null,
                                'new_expiry_date' => $newExpiryDate->toDateString(),
                                'duration_months' => $months,
                                'amount' => $invoice->subtotal > 0 ? $invoice->subtotal : $invoice->total,
                                'payment_status' => 'PAID',
                                'payment_method' => $paymentMethod,
                                'notes' => $invoice->notes,
                            ]);
                            $renewals = collect([$createdRen]);
                        }
                    }
                }
            }

            // 3. Process each renewal found
            foreach ($renewals as $ren) {
                $ren->update([
                    'payment_status' => 'PAID',
                    'payment_method' => $paymentMethod,
                    'invoice_id' => $invoice->id,
                ]);

                if ($ren->tour) {
                    // Update all links belonging to this tour directly via query builder
                    $ren->tour->links()->update([
                        'expiry_date' => $ren->new_expiry_date,
                        'is_hidden' => false,
                    ]);

                    $ord = $ren->tour->orders;
                    $ag = $ord ? $ord->agent : ($ren->agent ?? \App\Models\Agent::withoutGlobalScopes()->find($invoice->agent_id));
                    $pAddress = $ord ? ($ord->property_address ?? ($ord->property ? $ord->property->address : 'Property')) : 'Property';
                    $agName = $ag ? trim($ag->first_name . ' ' . $ag->last_name) : 'Agent';

                    try {
                        app(\App\Services\EmailDispatchService::class)->dispatch('matterport_renewed', $ren->tour, [
                            'data' => [
                                'propertyAddress' => $pAddress,
                                'newExpiryDate' => \Carbon\Carbon::parse($ren->new_expiry_date)->format('M d, Y'),
                                'durationMonths' => $ren->duration_months,
                                'amount' => (float) $ren->amount,
                                'agentName' => $agName,
                            ],
                        ]);
                    } catch (\Throwable $emailErr) {
                        \Illuminate\Support\Facades\Log::warning('Failed to dispatch matterport_renewed email: ' . $emailErr->getMessage());
                    }
                }
            }
        } catch (\Throwable $renErr) {
            \Illuminate\Support\Facades\Log::warning('Failed to complete Matterport renewal for invoice: ' . $renErr->getMessage());
        }
    }
}

