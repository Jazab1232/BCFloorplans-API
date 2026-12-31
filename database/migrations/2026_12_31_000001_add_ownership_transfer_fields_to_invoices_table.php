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
        Schema::table('invoices', function (Blueprint $table) {
            $table->foreignId('original_agent_id')
                ->nullable()
                ->after('agent_id')
                ->constrained('agents')
                ->nullOnDelete();
            $table->timestamp('transferred_at')->nullable()->after('agent_type');
            $table->foreignId('transferred_by')
                ->nullable()
                ->after('transferred_at')
                ->constrained('users')
                ->nullOnDelete();
            $table->text('transfer_reason')->nullable()->after('transferred_by');
        });
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::table('invoices', function (Blueprint $table) {
            $table->dropConstrainedForeignId('original_agent_id');
            $table->dropConstrainedForeignId('transferred_by');
            $table->dropColumn(['transferred_at', 'transfer_reason']);
        });
    }
};
