<?php

namespace App\Models\LegacyMigration;

use App\Models\Service;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class LegacyServiceMapping extends Model
{
    protected $table = 'legacy_service_mappings';

    protected $fillable = [
        'organization_id',
        'legacy_service_id',
        'legacy_service_uuid',
        'legacy_service_name',
        'legacy_service_type',
        'legacy_service_model',
        'vendor_usage_count',
        'schedule_usage_count',
        'mapping_action',
        'new_service_id',
        'is_verified',
        'notes',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'legacy_service_id' => 'integer',
        'new_service_id' => 'integer',
        'vendor_usage_count' => 'integer',
        'schedule_usage_count' => 'integer',
        'is_verified' => 'boolean',
    ];

    public function newService(): BelongsTo
    {
        return $this->belongsTo(Service::class, 'new_service_id');
    }

    public function optionMappings(): HasMany
    {
        return $this->hasMany(LegacyOptionMapping::class, 'legacy_service_mapping_id')->orderBy('legacy_sqft_from')->orderBy('legacy_option_id');
    }
}
