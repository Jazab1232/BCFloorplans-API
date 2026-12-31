<?php

namespace Tests\Unit;

use App\Models\Invoice;
use App\Models\Agent;
use App\Models\Order;
use App\Models\OrderService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class SplitInvoicePaymentStatusTest extends TestCase
{
    private string $originalDefaultConnection;

    protected function setUp(): void
    {
        parent::setUp();

        $this->originalDefaultConnection = config('database.default');
        config()->set('database.connections.split_invoice_test', [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('split_invoice_test');
        config()->set('database.default', 'split_invoice_test');

        $schema = Schema::connection('split_invoice_test');
        $schema->create('orders', function ($table) {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('agent_id');
            $table->decimal('amount', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->string('payment_status')->default('UNPAID');
            $table->boolean('split_invoice')->default(false);
            $table->json('co_agents')->nullable();
            $table->timestamps();
        });
        $schema->create('order_services', function ($table) {
            $table->id();
            $table->unsignedBigInteger('order_id');
            $table->uuid('uuid');
            $table->string('payment_status')->default('UNPAID');
            $table->timestamps();
        });
        $schema->create('invoices', function ($table) {
            $table->id();
            $table->uuid('uuid');
            $table->unsignedBigInteger('organization_id')->nullable();
            $table->unsignedBigInteger('order_id');
            $table->unsignedBigInteger('agent_id');
            $table->unsignedBigInteger('original_agent_id')->nullable();
            $table->string('invoice_number');
            $table->string('status');
            $table->decimal('subtotal', 12, 2)->default(0);
            $table->decimal('tax_rate', 8, 2)->default(0);
            $table->decimal('tax_amount', 12, 2)->default(0);
            $table->decimal('total', 12, 2)->default(0);
            $table->decimal('paid_amount', 12, 2)->default(0);
            $table->decimal('refunded_amount', 12, 2)->default(0);
            $table->json('split_details')->nullable();
            $table->text('notes')->nullable();
            $table->timestamps();
        });
        $schema->create('invoice_items', function ($table) {
            $table->id();
            $table->unsignedBigInteger('invoice_id');
            $table->unsignedBigInteger('order_service_id')->nullable();
            $table->boolean('is_extra')->default(false);
            $table->string('description')->default('Service');
            $table->unsignedInteger('quantity')->default(1);
            $table->decimal('unit_price', 12, 2)->default(0);
            $table->decimal('amount', 12, 2)->default(0);
            $table->timestamps();
        });
        $schema->create('agent_payments', function ($table) {
            $table->id();
            $table->unsignedBigInteger('order_id')->nullable();
            $table->unsignedBigInteger('agent_id')->nullable();
            $table->unsignedBigInteger('invoice_id')->nullable();
            $table->unsignedBigInteger('order_service_id')->nullable();
            $table->decimal('amount', 12, 2)->default(0);
            $table->string('status')->default('succeeded');
            $table->string('payment_type')->default('full');
            $table->string('stripe_session_id')->nullable();
            $table->string('stripe_payment_intent_id')->nullable();
            $table->timestamps();
        });
    }

    protected function tearDown(): void
    {
        DB::purge('split_invoice_test');
        config()->set('database.default', $this->originalDefaultConnection);

        parent::tearDown();
    }

    public function test_one_agent_payment_does_not_settle_another_agents_service_share(): void
    {
        $now = now();
        DB::table('orders')->insert([
            'id' => 1,
            'uuid' => 'order-uuid',
            'agent_id' => 10,
            'amount' => 200,
            'paid_amount' => 140,
            'payment_status' => 'PARTIAL',
            'split_invoice' => true,
            'co_agents' => json_encode([['agent_id' => 20, 'percentage' => 30]]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('order_services')->insert([
            'id' => 1,
            'order_id' => 1,
            'uuid' => 'service-uuid',
            'payment_status' => 'UNPAID',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $splitDetails = json_encode(['splits' => [
            ['agent_id' => 10, 'percentage' => 70],
            ['agent_id' => 20, 'percentage' => 30],
        ]]);
        DB::table('invoices')->insert([
            [
                'id' => 1,
                'uuid' => 'primary-invoice-uuid',
                'order_id' => 1,
                'agent_id' => 10,
                'invoice_number' => 'INV-PRIMARY',
                'status' => 'paid',
                'subtotal' => 140,
                'total' => 140,
                'paid_amount' => 140,
                'split_details' => $splitDetails,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 2,
                'uuid' => 'co-agent-invoice-uuid',
                'order_id' => 1,
                'agent_id' => 20,
                'invoice_number' => 'INV-CO-AGENT',
                'status' => 'issued',
                'subtotal' => 60,
                'total' => 60,
                'paid_amount' => 0,
                'split_details' => $splitDetails,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        DB::table('invoice_items')->insert([
            ['invoice_id' => 1, 'order_service_id' => 1, 'amount' => 140, 'unit_price' => 140, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 2, 'order_service_id' => 1, 'amount' => 60, 'unit_price' => 60, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $order = Order::findOrFail(1);
        $service = OrderService::findOrFail(1);
        $coAgent = new Agent();
        $coAgent->id = 20;
        $coAgent->uuid = 'co-agent-uuid';
        $coAgent->email = 'coagent@example.com';

        $this->assertTrue(Order::withoutGlobalScopes()->forAgent($coAgent)->whereKey($order->id)->exists());

        Invoice::syncOrderServicePaymentStatus($order, $service);
        Invoice::syncOrderStatus($order);

        $this->assertSame('UNPAID', $service->fresh()->payment_status);
        $this->assertSame('paid', Invoice::findOrFail(1)->status);
        $this->assertSame('issued', Invoice::findOrFail(2)->status);
        $this->assertSame('0.00', Invoice::findOrFail(2)->paid_amount);

        DB::table('invoices')->where('id', 2)->update([
            'status' => 'paid',
            'paid_amount' => 60,
        ]);

        Invoice::syncOrderServicePaymentStatus($order, $service);

        $this->assertSame('PAID', $service->fresh()->payment_status);
    }

    public function test_transferred_co_agent_invoice_stays_unpaid_when_primary_agent_share_is_paid(): void
    {
        $now = now();
        DB::table('orders')->insert([
            'id' => 2,
            'uuid' => 'order-2-uuid',
            'agent_id' => 10,
            'amount' => 200,
            'paid_amount' => 140,
            'payment_status' => 'PARTIAL',
            'split_invoice' => true,
            'co_agents' => json_encode([['agent_id' => 20, 'percentage' => 30]]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('order_services')->insert([
            'id' => 2,
            'order_id' => 2,
            'uuid' => 'service-2-uuid',
            'payment_status' => 'UNPAID',
            'created_at' => $now,
            'updated_at' => $now,
        ]);

        $splitDetails = json_encode(['splits' => [
            ['agent_id' => 10, 'percentage' => 70],
            ['agent_id' => 20, 'percentage' => 30],
        ]]);

        DB::table('invoices')->insert([
            [
                'id' => 3,
                'uuid' => 'primary-2-invoice-uuid',
                'order_id' => 2,
                'agent_id' => 10,
                'original_agent_id' => null,
                'invoice_number' => 'INV-PRIMARY-2',
                'status' => 'paid',
                'subtotal' => 140,
                'total' => 140,
                'paid_amount' => 140,
                'split_details' => $splitDetails,
                'created_at' => $now,
                'updated_at' => $now,
            ],
            [
                'id' => 4,
                'uuid' => 'transferred-co-agent-invoice-uuid',
                'order_id' => 2,
                'agent_id' => 10,          // Transferred to main agent
                'original_agent_id' => 20, // Original co-agent preserved
                'invoice_number' => 'INV-CO-AGENT-2',
                'status' => 'issued',
                'subtotal' => 60,
                'total' => 60,
                'paid_amount' => 0,
                'split_details' => $splitDetails,
                'created_at' => $now,
                'updated_at' => $now,
            ],
        ]);
        DB::table('invoice_items')->insert([
            ['invoice_id' => 3, 'order_service_id' => 2, 'amount' => 140, 'unit_price' => 140, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 4, 'order_service_id' => 2, 'amount' => 60, 'unit_price' => 60, 'created_at' => $now, 'updated_at' => $now],
        ]);

        $order = Order::findOrFail(2);
        Invoice::syncOrderStatus($order);

        $this->assertSame('paid', Invoice::findOrFail(3)->status);
        $this->assertSame('issued', Invoice::findOrFail(4)->status);
        $this->assertSame('0.00', Invoice::findOrFail(4)->paid_amount);
    }

    public function test_transferred_service_payments_do_not_double_count_on_both_main_invoices(): void
    {
        $now = now();
        DB::table('orders')->insert([
            'id' => 3,
            'uuid' => 'order-3-uuid',
            'agent_id' => 10,
            'amount' => 776.54,
            'paid_amount' => 310.34,
            'payment_status' => 'PARTIAL',
            'split_invoice' => true,
            'co_agents' => json_encode([['agent_id' => 20, 'percentage' => 40]]),
            'created_at' => $now,
            'updated_at' => $now,
        ]);
        DB::table('order_services')->insert([
            ['id' => 10, 'order_id' => 3, 'uuid' => 'svc-hdr', 'payment_status' => 'PAID', 'created_at' => $now, 'updated_at' => $now],
            ['id' => 11, 'order_id' => 3, 'uuid' => 'svc-fp', 'payment_status' => 'UNPAID', 'created_at' => $now, 'updated_at' => $now],
        ]);

        $splitDetails = json_encode(['splits' => [
            ['agent_id' => 10, 'percentage' => 60],
            ['agent_id' => 20, 'percentage' => 40],
        ]]);

        DB::table('invoices')->insert([
            // Original 60% Main Invoice
            [
                'id' => 101, 'uuid' => 'main-60', 'order_id' => 3, 'agent_id' => 10, 'original_agent_id' => null,
                'invoice_number' => 'INV-MAIN-60', 'status' => 'issued', 'subtotal' => 409.80, 'total' => 465.93,
                'paid_amount' => 0, 'split_details' => $splitDetails, 'notes' => 'Consolidated Invoice (60%)',
                'created_at' => $now, 'updated_at' => $now,
            ],
            // Transferred 40% Main Invoice
            [
                'id' => 102, 'uuid' => 'main-40', 'order_id' => 3, 'agent_id' => 10, 'original_agent_id' => 20,
                'invoice_number' => 'INV-MAIN-40', 'status' => 'issued', 'subtotal' => 273.20, 'total' => 310.61,
                'paid_amount' => 0, 'split_details' => $splitDetails, 'notes' => 'Consolidated Invoice (40%)',
                'created_at' => $now, 'updated_at' => $now,
            ],
            // Original 60% HDR Service Invoice (PAID)
            [
                'id' => 103, 'uuid' => 'svc-60', 'order_id' => 3, 'agent_id' => 10, 'original_agent_id' => null,
                'invoice_number' => 'INV-MAIN-60-1', 'status' => 'paid', 'subtotal' => 157.80, 'total' => 186.21,
                'paid_amount' => 186.21, 'split_details' => $splitDetails, 'notes' => 'HDR Still Photos Invoice (60%)',
                'created_at' => $now, 'updated_at' => $now,
            ],
            // Transferred 40% HDR Service Invoice (PAID by main agent after transfer)
            [
                'id' => 104, 'uuid' => 'svc-40', 'order_id' => 3, 'agent_id' => 10, 'original_agent_id' => 20,
                'invoice_number' => 'INV-MAIN-40-1', 'status' => 'paid', 'subtotal' => 105.20, 'total' => 124.13,
                'paid_amount' => 124.13, 'split_details' => $splitDetails, 'notes' => 'HDR Still Photos Invoice (40%)',
                'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        DB::table('invoice_items')->insert([
            ['invoice_id' => 101, 'order_service_id' => 10, 'amount' => 157.80, 'unit_price' => 157.80, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 101, 'order_service_id' => 11, 'amount' => 252.00, 'unit_price' => 252.00, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 102, 'order_service_id' => 10, 'amount' => 105.20, 'unit_price' => 105.20, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 102, 'order_service_id' => 11, 'amount' => 168.00, 'unit_price' => 168.00, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 103, 'order_service_id' => 10, 'amount' => 157.80, 'unit_price' => 157.80, 'created_at' => $now, 'updated_at' => $now],
            ['invoice_id' => 104, 'order_service_id' => 10, 'amount' => 105.20, 'unit_price' => 105.20, 'created_at' => $now, 'updated_at' => $now],
        ]);

        // Both payments have agent_id = 10 because main agent paid both after transfer!
        DB::table('agent_payments')->insert([
            [
                'order_id' => 3, 'agent_id' => 10, 'invoice_id' => 103, 'order_service_id' => 10,
                'amount' => 186.21, 'status' => 'succeeded', 'payment_type' => 'service',
                'stripe_session_id' => 'cs_60', 'created_at' => $now, 'updated_at' => $now,
            ],
            [
                'order_id' => 3, 'agent_id' => 10, 'invoice_id' => 104, 'order_service_id' => 10,
                'amount' => 124.13, 'status' => 'succeeded', 'payment_type' => 'service',
                'stripe_session_id' => 'cs_40', 'created_at' => $now, 'updated_at' => $now,
            ],
        ]);

        $order = Order::findOrFail(3);
        Invoice::syncOrderStatus($order);

        $this->assertSame('186.21', Invoice::findOrFail(101)->paid_amount);
        $this->assertSame('124.13', Invoice::findOrFail(102)->paid_amount);
    }
}
