<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('invoices') && !Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->timestamp('quickbooks_sync_skipped_at')->nullable()->after('quickbooks_synced_at');
            });
        }

        if (Schema::hasTable('vendor_invoices') && !Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at')) {
            Schema::table('vendor_invoices', function (Blueprint $table) {
                $table->timestamp('quickbooks_sync_skipped_at')->nullable()->after('quickbooks_synced_at');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('invoices') && Schema::hasColumn('invoices', 'quickbooks_sync_skipped_at')) {
            Schema::table('invoices', function (Blueprint $table) {
                $table->dropColumn('quickbooks_sync_skipped_at');
            });
        }

        if (Schema::hasTable('vendor_invoices') && Schema::hasColumn('vendor_invoices', 'quickbooks_sync_skipped_at')) {
            Schema::table('vendor_invoices', function (Blueprint $table) {
                $table->dropColumn('quickbooks_sync_skipped_at');
            });
        }
    }
};
