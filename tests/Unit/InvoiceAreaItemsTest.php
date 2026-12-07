<?php

namespace Tests\Unit;

use App\Models\Invoice;
use PHPUnit\Framework\TestCase;

class InvoiceAreaItemsTest extends TestCase
{
    public function test_excess_above_free_allowance_includes_sqft_in_description(): void
    {
        $specs = Invoice::buildAreaChargeSpecs([
            'custom_other_charges' => 0,
            'custom_other_footage' => 0,
            'excess_other_charge' => 25.0,
            'excess_other_footage' => 500,
            'zero_charge_other_footage' => 2500,
        ]);

        $this->assertArrayHasKey('other_areas_allowance', $specs);
        $this->assertSame('Other Areas above free allowance (500 sq ft)', $specs['other_areas_allowance']['description']);
        $this->assertSame(25.0, $specs['other_areas_allowance']['amount']);
        $this->assertSame('other_areas_allowance', $specs['other_areas_allowance']['meta']['type']);
        $this->assertSame(500, $specs['other_areas_allowance']['meta']['sqft']);
    }

    public function test_zero_price_other_areas_within_allowance_adds_zero_amount_line_with_sqft(): void
    {
        $specs = Invoice::buildAreaChargeSpecs([
            'custom_other_charges' => 0,
            'custom_other_footage' => 0,
            'excess_other_charge' => 0,
            'excess_other_footage' => 0,
            'zero_charge_other_footage' => 1200,
        ]);

        $this->assertArrayHasKey('other_areas_allowance', $specs);
        $this->assertSame('Other Areas (1200 sq ft)', $specs['other_areas_allowance']['description']);
        $this->assertSame(0.0, $specs['other_areas_allowance']['amount']);
        $this->assertSame(1200, $specs['other_areas_allowance']['meta']['sqft']);
    }

    public function test_excess_with_zero_rate_adds_zero_amount_line_with_excess_sqft(): void
    {
        $specs = Invoice::buildAreaChargeSpecs([
            'custom_other_charges' => 0,
            'custom_other_footage' => 0,
            'excess_other_charge' => 0,
            'excess_other_footage' => 450,
            'zero_charge_other_footage' => 2450,
        ]);

        $this->assertArrayHasKey('other_areas_allowance', $specs);
        $this->assertSame('Other Areas above free allowance (450 sq ft)', $specs['other_areas_allowance']['description']);
        $this->assertSame(0.0, $specs['other_areas_allowance']['amount']);
    }

    public function test_consolidated_invoice_appends_service_name_and_fixed_charges_include_sqft(): void
    {
        $specs = Invoice::buildAreaChargeSpecs([
            'custom_other_charges' => 50.0,
            'custom_other_footage' => 300,
            'excess_other_charge' => 20.0,
            'excess_other_footage' => 400,
            'zero_charge_other_footage' => 2400,
        ], 0.5, '2D Floor Plan', true);

        $this->assertSame('Other Areas fixed charges (300 sq ft) - 2D Floor Plan (50%)', $specs['other_areas_fixed']['description']);
        $this->assertSame(25.0, $specs['other_areas_fixed']['amount']);

        $this->assertSame('Other Areas above free allowance (400 sq ft) - 2D Floor Plan (50%)', $specs['other_areas_allowance']['description']);
        $this->assertSame(10.0, $specs['other_areas_allowance']['amount']);
    }

    public function test_no_other_areas_returns_empty_specs(): void
    {
        $specs = Invoice::buildAreaChargeSpecs([
            'custom_other_charges' => 0,
            'custom_other_footage' => 0,
            'excess_other_charge' => 0,
            'excess_other_footage' => 0,
            'zero_charge_other_footage' => 0,
        ]);

        $this->assertSame([], $specs);
    }
}
