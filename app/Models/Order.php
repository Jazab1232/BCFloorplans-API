<?php

namespace App\Models;

use Illuminate\Support\Str;
use App\Traits\LogsActivity;
use App\Traits\BelongsToOrganization;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Order extends Model
{
    use HasFactory;
    use LogsActivity, BelongsToOrganization;

    protected static $logRelations = ['slots', 'services', 'areas', 'agent', 'property','services.vendor','totals','services.option'];

    protected $fillable = [
        'uuid',
        'organization_id',
        'agent_id',
        'package_id',
        'property_id',
        'amount',
        'order_status',
        'payment_status',
        'property_address',
        'property_location',
        'notes',
        'co_agents',
        'split_invoice',
        'paid_amount',
        'lock_materials',
        'release_media_before_payment',
        'meta',
        'agent_google_event_id',
        'cancellation_fee',
        'cancelled_at',
        'cancelled_by_type',
        'cancelled_by_uuid',
        'cancellation_reason',
    ];

     protected $attributes = [
        'lock_materials' => true,
        'release_media_before_payment' => false,
    ];

     protected $casts = [
        'lock_materials' => 'boolean',
        'release_media_before_payment' => 'boolean',
        'meta' => 'array',
        'notes' => 'array',
        'co_agents' => 'array',
        'cancellation_fee' => 'decimal:2',
        'cancelled_at' => 'datetime',
    ];

    public function agent(): BelongsTo
    {
        return $this->belongsTo(Agent::class);
    }

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function package(): BelongsTo
    {
        return $this->belongsTo(Package::class);
    }

    public function services(): HasMany
    {
        return $this->hasMany(OrderService::class);
    }

    public function slots(): HasMany
    {
        return $this->hasMany(OrderSlot::class);
    }

    public function totals(): HasMany
    {
        return $this->hasMany(OrderTotal::class);
    }

    public function scopeForAgent($query, Agent $agent)
    {
        $email = strtolower(trim((string) $agent->email));

        return $query->where(function ($query) use ($agent, $email) {
            $query->where('agent_id', $agent->id)
                ->orWhereJsonContains('co_agents', ['agent_id' => $agent->id])
                ->orWhere('co_agents', 'like', '%"agent_id":' . (int) $agent->id . ',%')
                ->orWhere('co_agents', 'like', '%"agent_id":' . (int) $agent->id . '}%');

            if ($agent->uuid) {
                $query->orWhereJsonContains('co_agents', ['agent_uuid' => $agent->uuid])
                    ->orWhereJsonContains('co_agents', ['uuid' => $agent->uuid])
                    ->orWhere('co_agents', 'like', '%"agent_uuid":"' . $agent->uuid . '"%')
                    ->orWhere('co_agents', 'like', '%"uuid":"' . $agent->uuid . '"%')
                    ->orWhere('co_agents', 'like', '%"' . $agent->uuid . '"%');
            }

            if ($email !== '') {
                $query->orWhereJsonContains('co_agents', ['email' => $email])
                    ->orWhereJsonContains('co_agents', $email)
                    ->orWhere('co_agents', 'like', '%"email":"' . $email . '"%')
                    ->orWhere('co_agents', 'like', '%"' . $email . '"%')
                    ->orWhere('co_agents', 'like', '%' . $email . '%');
            }
        });
    }

    public function areas(): HasMany
    {
        return $this->hasMany(OrderArea::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(Invoice::class, 'order_id', 'id');
    }

    public function tours(): HasMany
    {
        return $this->hasMany(Tour::class, 'order_id', 'id');
    }

    protected static function booted()
    {
        static::creating(function ($model) {
            if (empty($model->uuid)) {
                $model->uuid = Str::uuid()->toString();
            }
        });
    }

    public function featureSheets(): HasMany
    {
        return $this->hasMany(FeatureSheet::class, 'order_id', 'uuid');
    }

    public function getRouteKeyName()
    {
        return 'uuid';
    }

    public function logs()
    {
        return $this->hasMany(ActivityLog::class, 'model_id', 'uuid')
                    ->where('model_type', self::class)
                    ->latest();
    }

    /**
     * Get notes filtered by visibility rules.
     * Admins see all notes.
     * Agents and Vendors see only non-internal notes.
     */
    public function getFilteredNotesAttribute()
    {
        if (!$this->notes || !is_array($this->notes)) {
            return $this->notes;
        }

        $user = auth()->user();
        $canSeeInternal = false;

        if ($user) {
            // Check if user is an admin or a vendor
            if ($user instanceof \App\Models\User || $user instanceof \App\Models\Vendor) {
                $canSeeInternal = true;
            }
        }

        if ($canSeeInternal) {
            return $this->notes;
        }

        return array_values(array_filter($this->notes, function ($note) {
            $isInternal = (isset($note['internal']) && ($note['internal'] === 'true' || $note['internal'] === true || $note['internal'] === '1' || $note['internal'] === 1)) 
                        || (isset($note['is_internal']) && ($note['is_internal'] === true || $note['is_internal'] === 'true'));
            return !$isInternal;
        }));
    }

    /**
     * Service types/categories exempt from blocking tour publish when unpaid.
     * Staging and sheet/print services are not directly required for the public tour.
     */
    public function isServiceExemptFromTourPublish(OrderService $orderService): bool
    {
        $service = $orderService->service;
        $svcType = strtolower(trim((string) ($service?->type ?? '')));
        if (in_array($svcType, ['flyer', 'tabloid', 'design_and_print', 'staging'], true)) {
            return true;
        }

        $categoryName = strtolower(trim((string) ($service?->category?->name ?? '')));
        if ($categoryName !== '') {
            if (
                str_contains($categoryName, 'staging') ||
                str_contains($categoryName, 'sheet') ||
                str_contains($categoryName, 'print') ||
                str_contains($categoryName, 'flyer') ||
                str_contains($categoryName, 'tabloid')
            ) {
                return true;
            }
        }

        return false;
    }

    /**
     * Determine whether this order's tour can be published based on payment status
     * of all required (non-exempt, non-cancelled) services.
     *
     * @return array{can_publish: bool, unpaid_required_services: array<int, array<string, mixed>>}
     */
    public function getTourPublishEligibility(): array
    {
        if ((bool) $this->release_media_before_payment) {
            return [
                'can_publish' => true,
                'unpaid_required_services' => [],
            ];
        }

        $orderPaymentStatus = strtoupper(trim((string) ($this->payment_status ?? '')));
        $isOrderPaid = $orderPaymentStatus === 'PAID';

        $this->loadMissing('services.service.category');

        $unpaidRequired = [];

        foreach ($this->services as $orderService) {
            $status = strtolower(trim((string) ($orderService->status ?? '')));
            if (in_array($status, ['cancelled', 'canceled'], true)) {
                continue;
            }

            if ($this->isServiceExemptFromTourPublish($orderService)) {
                continue;
            }

            $mediaAccess = $orderService->media_access;
            $servicePaymentStatus = strtoupper(trim((string) ($orderService->payment_status ?? '')));

            $isRevoked = $mediaAccess === false;
            $isRefunded = $servicePaymentStatus === 'REFUNDED';
            $isReleased = $mediaAccess === true;
            $isPaid = $servicePaymentStatus === 'PAID' || $isOrderPaid;

            // Complimentary / $0 services should never block publishing unless explicitly revoked
            $isFree = is_numeric($orderService->amount) && (float) $orderService->amount <= 0;

            $isCleared = !$isRevoked && !$isRefunded && ($isPaid || $isReleased || $isFree);

            if (!$isCleared) {
                $unpaidRequired[] = [
                    'uuid' => $orderService->uuid,
                    'name' => $orderService->service?->name ?? 'Service',
                    'category' => $orderService->service?->category?->name ?? null,
                    'payment_status' => $servicePaymentStatus !== '' ? $servicePaymentStatus : 'UNPAID',
                ];
            }
        }

        return [
            'can_publish' => count($unpaidRequired) === 0,
            'unpaid_required_services' => $unpaidRequired,
        ];
    }
}
