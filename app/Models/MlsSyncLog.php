<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

class MlsSyncLog extends Model
{
    use HasFactory;

    protected $fillable = [
        'uuid',
        'organization_id',
        'tour_id',
        'order_id',
        'property_id',
        'mls_number',
        'triggered_by_type',
        'triggered_by_id',
        'ip_address',
        'status',
        'requested_file_ids',
        'uploaded_files',
        'failed_files',
        'virtual_tour_synced',
        'virtual_tour_urls',
        'error_message',
    ];

    protected $casts = [
        'requested_file_ids' => 'array',
        'uploaded_files' => 'array',
        'failed_files' => 'array',
        'virtual_tour_synced' => 'boolean',
        'virtual_tour_urls' => 'array',
    ];

    public function property(): BelongsTo
    {
        return $this->belongsTo(Property::class);
    }

    public function order(): BelongsTo
    {
        return $this->belongsTo(Order::class);
    }

    public function tour(): BelongsTo
    {
        return $this->belongsTo(Tour::class);
    }

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = Str::uuid()->toString();
            }
        });
    }
}
