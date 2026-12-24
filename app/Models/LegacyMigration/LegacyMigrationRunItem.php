<?php

namespace App\Models\LegacyMigration;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class LegacyMigrationRunItem extends Model
{
    public $timestamps = false;

    protected $table = 'legacy_migration_run_items';

    protected $fillable = [
        'run_id',
        'table_name',
        'record_id',
        'record_uuid',
        'action',
        'before_snapshot',
        'legacy_entity_type',
        'legacy_id',
        'rolled_back_at',
        'created_at',
    ];

    protected $casts = [
        'before_snapshot' => 'array',
        'record_id' => 'integer',
        'legacy_id' => 'integer',
        'rolled_back_at' => 'datetime',
        'created_at' => 'datetime',
    ];

    public function run(): BelongsTo
    {
        return $this->belongsTo(LegacyMigrationRun::class, 'run_id');
    }
}
