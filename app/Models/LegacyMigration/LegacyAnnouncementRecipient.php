<?php

namespace App\Models\LegacyMigration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyAnnouncementRecipient extends Model
{
    protected $table = 'legacy_announcement_recipients';

    protected $fillable = [
        'campaign_id',
        'organization_id',
        'recipient_type',
        'recipient_id',
        'email',
        'name',
        'company_name',
        'requires_password_setup',
        'status',
        'batch_number',
        'attempts',
        'sent_at',
        'error_message',
    ];

    protected $casts = [
        'requires_password_setup' => 'boolean',
        'batch_number' => 'integer',
        'attempts' => 'integer',
        'sent_at' => 'datetime',
    ];

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(LegacyAnnouncementCampaign::class, 'campaign_id');
    }
}
