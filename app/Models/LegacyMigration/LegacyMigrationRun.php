<?php

namespace App\Models\LegacyMigration;

use App\Models\Organization;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

class LegacyMigrationRun extends Model
{
    protected $table = 'legacy_migration_runs';

    protected $fillable = [
        'uuid',
        'organization_id',
        'initiated_by_user_id',
        'phase',
        'mode',
        'status',
        'config_json',
        'cursor_offset',
        'current_stage',
        'total_records',
        'processed_records',
        'created_count',
        'updated_count',
        'skipped_count',
        'warning_count',
        'error_count',
        'summary_json',
        'started_at',
        'finished_at',
        'rolled_back_at',
        'rolled_back_by_user_id',
    ];

    protected $casts = [
        'config_json' => 'array',
        'summary_json' => 'array',
        'cursor_offset' => 'integer',
        'total_records' => 'integer',
        'processed_records' => 'integer',
        'created_count' => 'integer',
        'updated_count' => 'integer',
        'skipped_count' => 'integer',
        'warning_count' => 'integer',
        'error_count' => 'integer',
        'started_at' => 'datetime',
        'finished_at' => 'datetime',
        'rolled_back_at' => 'datetime',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $model) {
            if (empty($model->uuid)) {
                $model->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function initiatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'initiated_by_user_id');
    }

    public function rolledBackBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'rolled_back_by_user_id');
    }

    public function items(): HasMany
    {
        return $this->hasMany(LegacyMigrationRunItem::class, 'run_id');
    }

    public function logs(): HasMany
    {
        return $this->hasMany(LegacyMigrationLog::class, 'run_id');
    }
}
