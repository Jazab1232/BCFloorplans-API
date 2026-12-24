<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\VendorInvoice;
use Tests\TestCase;

class QuickBooksSkipSyncTest extends TestCase
{
    public function test_invoice_has_quickbooks_sync_skipped_at_fillable_and_cast(): void
    {
        $invoice = new Invoice([
            'quickbooks_sync_skipped_at' => '2026-12-23 12:00:00',
        ]);

        $this->assertTrue(in_array('quickbooks_sync_skipped_at', $invoice->getFillable(), true));
        $this->assertNotNull($invoice->quickbooks_sync_skipped_at);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $invoice->quickbooks_sync_skipped_at);
    }

    public function test_vendor_invoice_has_quickbooks_sync_skipped_at_fillable_and_cast(): void
    {
        $vInvoice = new VendorInvoice([
            'quickbooks_sync_skipped_at' => '2026-12-23 12:00:00',
        ]);

        $this->assertTrue(in_array('quickbooks_sync_skipped_at', $vInvoice->getFillable(), true));
        $this->assertNotNull($vInvoice->quickbooks_sync_skipped_at);
        $this->assertInstanceOf(\Carbon\CarbonInterface::class, $vInvoice->quickbooks_sync_skipped_at);
    }
}
