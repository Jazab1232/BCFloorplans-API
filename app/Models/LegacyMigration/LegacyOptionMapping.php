<?php

namespace App\Models\LegacyMigration;

use App\Models\ProductOption;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyOptionMapping extends Model
{
    protected $table = 'legacy_option_mappings';

    protected $fillable = [
        'organization_id',
        'legacy_service_mapping_id',
        'legacy_option_id',
        'legacy_option_uuid',
        'legacy_option_title',
        'legacy_sqft_from',
        'legacy_sqft_to',
        'legacy_price',
        'new_product_option_id',
        'is_verified',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'legacy_service_mapping_id' => 'integer',
        'legacy_option_id' => 'integer',
        'legacy_sqft_from' => 'integer',
        'legacy_sqft_to' => 'integer',
        'legacy_price' => 'decimal:2',
        'new_product_option_id' => 'integer',
        'is_verified' => 'boolean',
    ];

    public function serviceMapping(): BelongsTo
    {
        return $this->belongsTo(LegacyServiceMapping::class, 'legacy_service_mapping_id');
    }

    public function newProductOption(): BelongsTo
    {
        return $this->belongsTo(ProductOption::class, 'new_product_option_id');
    }
}
