<?php

namespace App\Models\LegacyMigration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyMigrationLog extends Model
{
    public $timestamps = false;

    protected $table = 'legacy_migration_logs';

    protected $fillable = [
        'run_id',
        'level',
        'entity_type',
        'legacy_id',
        'legacy_uuid',
        'new_id',
        'message',
        'context_json',
        'created_at',
    ];

    protected $casts = [
        'context_json' => 'array',
        'legacy_id' => 'integer',
        'new_id' => 'integer',
        'created_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(LegacyMigrationRun::class, 'run_id');
    }
}
