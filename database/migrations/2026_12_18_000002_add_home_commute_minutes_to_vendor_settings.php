<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendor_settings', function (Blueprint $table) {
            if (!Schema::hasColumn('vendor_settings', 'home_commute_minutes')) {
                $table->unsignedInteger('home_commute_minutes')->nullable()->default(null)->after('restrict_home_commute');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendor_settings', function (Blueprint $table) {
            if (Schema::hasColumn('vendor_settings', 'home_commute_minutes')) {
                $table->dropColumn('home_commute_minutes');
            }
        });
    }
};
