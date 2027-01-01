<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasColumn('vendor_settings', 'travel_pay_mode')) {
            Schema::table('vendor_settings', function (Blueprint $table) {
                $table->string('travel_pay_mode', 32)
                    ->default('inherit')
                    ->after('is_kilometers');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasColumn('vendor_settings', 'travel_pay_mode')) {
            Schema::table('vendor_settings', function (Blueprint $table) {
                $table->dropColumn('travel_pay_mode');
            });
        }
    }
};
