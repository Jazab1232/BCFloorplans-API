<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::table('print_requests', function (Blueprint $table) {
            $table->uuid('feature_sheet_id')->nullable()->change();
            $table->uuid('tour_file_id')->nullable()->after('feature_sheet_id')->index();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('print_requests', function (Blueprint $table) {
            $table->dropIndex(['tour_file_id']);
            $table->dropColumn('tour_file_id');
            $table->uuid('feature_sheet_id')->nullable(false)->change();
        });
    }
};
