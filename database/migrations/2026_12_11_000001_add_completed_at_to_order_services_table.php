<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('order_services')) {
            Schema::table('order_services', function (Blueprint $table) {
                if (!Schema::hasColumn('order_services', 'completed_at')) {
                    $table->timestamp('completed_at')->nullable()->after('is_completed')->index();
                }
            });

            // Backfill completed_at for already-completed services using updated_at
            DB::table('order_services')
                ->where('is_completed', true)
                ->whereNull('completed_at')
                ->update(['completed_at' => DB::raw('updated_at')]);
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('order_services')) {
            Schema::table('order_services', function (Blueprint $table) {
                if (Schema::hasColumn('order_services', 'completed_at')) {
                    $table->dropColumn('completed_at');
                }
            });
        }
    }
};
