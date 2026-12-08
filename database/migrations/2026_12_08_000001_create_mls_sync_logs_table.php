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
        Schema::create('mls_sync_logs', function (Blueprint $table) {
            $table->id();
            $table->uuid('uuid')->unique();
            $table->unsignedBigInteger('organization_id')->nullable()->index();
            $table->unsignedBigInteger('tour_id')->nullable()->index();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('property_id')->nullable();
            $table->string('mls_number', 32)->index();
            $table->string('triggered_by_type', 100);
            $table->unsignedBigInteger('triggered_by_id');
            $table->string('ip_address', 45)->nullable();
            $table->string('status', 32);
            $table->json('requested_file_ids')->nullable();
            $table->json('uploaded_files')->nullable();
            $table->json('failed_files')->nullable();
            $table->boolean('virtual_tour_synced')->default(false);
            $table->json('virtual_tour_urls')->nullable();
            $table->text('error_message')->nullable();
            $table->timestamps();
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('mls_sync_logs');
    }
};
