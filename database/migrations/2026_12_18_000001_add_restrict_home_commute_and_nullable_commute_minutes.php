<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('vendor_settings', 'restrict_home_commute')) {
                $table->boolean('restrict_home_commute')->default(false)->after('next_booking_slot_only');
            }
        });

        Schema::table('vendor_work_hours', function (Blueprint $table) {
            $table->unsignedInteger('commute_minutes')->nullable()->default(null)->change();
        });
    }

    public function down(): void
    {
        Schema::table('vendor_settings', function (Blueprint $table) {
            if (Schema::hasColumn('vendor_settings', 'restrict_home_commute')) {
                $table->dropColumn('restrict_home_commute');
            }
        });

        Schema::table('vendor_work_hours', function (Blueprint $table) {
            $table->unsignedInteger('commute_minutes')->nullable(false)->default(30)->change();
        });
    }
};
