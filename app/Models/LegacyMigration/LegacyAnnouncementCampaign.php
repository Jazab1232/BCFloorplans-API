<?php

namespace App\Models\LegacyMigration;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LegacyAnnouncementCampaign extends Model
{
    protected $table = 'legacy_announcement_campaigns';

    protected $fillable = [
        'uuid',
        'organization_id',
        'created_by_user_id',
        'audience',
        'status',
        'subject',
        'body_html',
        'from_name',
        'reply_to',
        'recipient_scope',
        'skip_previously_announced',
        'settings_json',
        'total_recipients',
        'sent_count',
        'failed_count',
        'skipped_count',
        'consecutive_failures',
        'batches_completed',
        'last_batch_size',
        'last_batch_at',
        'next_batch_at',
        'pause_reason',
        'started_at',
        'finished_at',
    ];

    protected $casts = [
        'skip_previously_announced' => 'boolean',
        'settings_json' => 'array',
        'total_recipients' => 'integer',
        'sent_count' => 'integer',
        'failed_count' => 'integer',
        'skipped_count' => 'integer',
        'consecutive_failures' => 'integer',
        'batches_completed' => 'integer',
        'last_batch_size' => 'integer',
        'last_batch_at' => 'datetime',
        'next_batch_at' => 'datetime',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function createdBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(LegacyAnnouncementRecipient::class, 'campaign_id');
    }
}
