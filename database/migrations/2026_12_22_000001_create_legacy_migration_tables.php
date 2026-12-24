<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('legacy_migration_runs')) {
            Schema::create('legacy_migration_runs', function (Blueprint $table) {
                $table->id();
                $table->uuid('uuid')->unique();
                $table->foreignId('organization_id')->nullable()->constrained('organizations')->nullOnDelete();
                $table->foreignId('initiated_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->string('phase', 32)->index(); // agents, vendors, orders
                $table->string('mode', 16)->default('dry_run'); // dry_run, execute
                $table->string('status', 32)->default('queued')->index(); // queued, running, paused, completed, failed, cancelled, rolling_back, rolled_back
                $table->json('config_json')->nullable();
                $table->unsignedInteger('cursor_offset')->default(0);
                $table->string('current_stage', 64)->nullable(); // records, co_agents, vendor_breaks, done
                $table->unsignedInteger('total_records')->default(0);
                $table->unsignedInteger('processed_records')->default(0);
                $table->unsignedInteger('created_count')->default(0);
                $table->unsignedInteger('updated_count')->default(0);
                $table->unsignedInteger('skipped_count')->default(0);
                $table->unsignedInteger('warning_count')->default(0);
                $table->unsignedInteger('error_count')->default(0);
                $table->json('summary_json')->nullable();
                $table->timestamp('started_at')->nullable();
                $table->timestamp('finished_at')->nullable();
                $table->timestamp('rolled_back_at')->nullable();
                $table->foreignId('rolled_back_by_user_id')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();
            });
        }

        if (!Schema::hasTable('legacy_migration_run_items')) {
            Schema::create('legacy_migration_run_items', function (Blueprint $table) {
                $table->bigIncrements('id');
                $table->foreignId('run_id')->constrained('legacy_migration_runs')->cascadeOnDelete();
                $table->string('table_name', 100)->index();
                $table->unsignedBigInteger('record_id')->index();
                $table->string('record_uuid', 64)->nullable();
                $table->string('action', 16); // inserted, updated
                $table->json('before_snapshot')->nullable();
                $table->string('legacy_entity_type', 64)->nullable();
                $table->unsignedBigInteger('legacy_id')->nullable();
                $table->timestamp('rolled_back_at')->nullable()->index();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['run_id', 'id']);
                $table->index(['table_name', 'record_id']);
            });
        }

        if (!Schema::hasTable('legacy_migration_logs')) {
            Schema::create('legacy_migration_logs', function (Blueprint $table) {
                $table->id();
                $table->foreignId('run_id')->constrained('legacy_migration_runs')->cascadeOnDelete();
                $table->string('level', 16)->default('info')->index(); // info, warning, error
                $table->string('entity_type', 64)->nullable()->index();
                $table->unsignedBigInteger('legacy_id')->nullable()->index();
                $table->string('legacy_uuid', 64)->nullable();
                $table->unsignedBigInteger('new_id')->nullable();
                $table->text('message');
                $table->json('context_json')->nullable();
                $table->timestamp('created_at')->useCurrent();

                $table->index(['run_id', 'level']);
            });
        }

        if (!Schema::hasTable('legacy_migration_maps')) {
            Schema::create('legacy_migration_maps', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('organization_id')->nullable()->index();
                $table->string('entity_type', 64);
                $table->unsignedBigInteger('legacy_id');
                $table->string('legacy_uuid', 64)->nullable()->index();
                $table->unsignedBigInteger('new_id');
                $table->string('new_uuid', 64)->nullable()->index();
                $table->string('payload_hash', 64)->nullable();
                $table->unsignedBigInteger('first_run_id')->nullable();
                $table->unsignedBigInteger('last_run_id')->nullable();
                $table->timestamps();

                $table->unique(['organization_id', 'entity_type', 'legacy_id'], 'legacy_maps_org_type_id_unique');
            });
        }

        if (!Schema::hasTable('legacy_service_mappings')) {
            Schema::create('legacy_service_mappings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
                $table->unsignedBigInteger('legacy_service_id');
                $table->string('legacy_service_uuid', 64)->nullable();
                $table->string('legacy_service_name');
                $table->string('legacy_service_type', 64)->nullable();
                $table->string('legacy_service_model', 64)->nullable();
                $table->unsignedInteger('vendor_usage_count')->default(0);
                $table->unsignedInteger('schedule_usage_count')->default(0);
                $table->string('mapping_action', 32)->default('map_to_service'); // map_to_service, vendor_break, ignore
                $table->foreignId('new_service_id')->nullable()->constrained('services')->nullOnDelete();
                $table->boolean('is_verified')->default(false);
                $table->text('notes')->nullable();
                $table->timestamps();

                $table->unique(['organization_id', 'legacy_service_id'], 'legacy_svc_map_org_svc_unique');
            });
        }

        if (!Schema::hasTable('legacy_option_mappings')) {
            Schema::create('legacy_option_mappings', function (Blueprint $table) {
                $table->id();
                $table->foreignId('organization_id')->constrained('organizations')->cascadeOnDelete();
                $table->foreignId('legacy_service_mapping_id')->constrained('legacy_service_mappings')->cascadeOnDelete();
                $table->unsignedBigInteger('legacy_option_id');
                $table->string('legacy_option_uuid', 64)->nullable();
                $table->string('legacy_option_title');
                $table->integer('legacy_sqft_from')->nullable();
                $table->integer('legacy_sqft_to')->nullable();
                $table->decimal('legacy_price', 10, 2)->nullable();
                $table->foreignId('new_product_option_id')->nullable()->constrained('product_options')->nullOnDelete();
                $table->boolean('is_verified')->default(false);
                $table->timestamps();

                $table->unique(['organization_id', 'legacy_option_id'], 'legacy_opt_map_org_opt_unique');
            });
        }

        foreach (['agents', 'vendors'] as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    if (!Schema::hasColumn($tableName, 'is_legacy_migrated')) {
                        $table->boolean('is_legacy_migrated')->default(false);
                    }
                    if (!Schema::hasColumn($tableName, 'requires_password_setup')) {
                        $table->boolean('requires_password_setup')->default(false);
                    }
                    if (!Schema::hasColumn($tableName, 'first_login_at')) {
                        $table->timestamp('first_login_at')->nullable();
                    }
                    if (!Schema::hasColumn($tableName, 'legacy_id')) {
                        $table->unsignedBigInteger('legacy_id')->nullable()->index();
                    }
                });
            }
        }
    }

    public function down(): void
    {
        foreach (['agents', 'vendors'] as $tableName) {
            if (Schema::hasTable($tableName)) {
                Schema::table($tableName, function (Blueprint $table) use ($tableName) {
                    $cols = array_values(array_filter(
                        ['is_legacy_migrated', 'requires_password_setup', 'first_login_at', 'legacy_id'],
                        fn ($col) => Schema::hasColumn($tableName, $col)
                    ));
                    if (!empty($cols)) {
                        $table->dropColumn($cols);
                    }
                });
            }
        }

        Schema::dropIfExists('legacy_option_mappings');
        Schema::dropIfExists('legacy_service_mappings');
        Schema::dropIfExists('legacy_migration_maps');
        Schema::dropIfExists('legacy_migration_logs');
        Schema::dropIfExists('legacy_migration_run_items');
        Schema::dropIfExists('legacy_migration_runs');
    }
};
