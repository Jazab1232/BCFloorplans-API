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
            if (Schema::hasColumn('print_requests', 'tour_id')) {
                $table->uuid('tour_id')->nullable()->change();
            }

            if (!Schema::hasColumn('print_requests', 'order_id')) {
                $table->unsignedBigInteger('order_id')->nullable()->after('organization_id')->index();
                $table->foreign('order_id')->references('id')->on('orders')->onDelete('cascade');
            }

            if (!Schema::hasColumn('print_requests', 'order_service_id')) {
                $table->unsignedBigInteger('order_service_id')->nullable()->after('order_id')->index();
                $table->foreign('order_service_id')->references('id')->on('order_services')->nullOnDelete();
            }
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('print_requests', function (Blueprint $table) {
            if (Schema::hasColumn('print_requests', 'order_service_id')) {
                $table->dropForeign(['order_service_id']);
                $table->dropIndex(['order_service_id']);
                $table->dropColumn('order_service_id');
            }

            if (Schema::hasColumn('print_requests', 'order_id')) {
                $table->dropForeign(['order_id']);
                $table->dropIndex(['order_id']);
                $table->dropColumn('order_id');
            }

            if (Schema::hasColumn('print_requests', 'tour_id')) {
                $table->uuid('tour_id')->nullable(false)->change();
            }
        });
    }
};
