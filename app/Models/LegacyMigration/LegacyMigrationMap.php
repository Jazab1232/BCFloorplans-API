<?php

namespace App\Models\LegacyMigration;

use Illuminate\Database\Eloquent\Model;

class LegacyMigrationMap extends Model
{
    protected $table = 'legacy_migration_maps';

    protected $fillable = [
        'organization_id',
        'entity_type',
        'legacy_id',
        'legacy_uuid',
        'new_id',
        'new_uuid',
        'payload_hash',
        'first_run_id',
        'last_run_id',
    ];

    protected $casts = [
        'organization_id' => 'integer',
        'legacy_id' => 'integer',
        'new_id' => 'integer',
        'first_run_id' => 'integer',
        'last_run_id' => 'integer',
    ];
}
