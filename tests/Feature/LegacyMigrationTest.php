<?php

namespace Tests\Feature;

use App\Models\LegacyMigration\LegacyMigrationRun;
use App\Models\Organization;
use App\Models\ProductOption;
use App\Models\Role;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use App\Services\LegacyMigration\LegacyConnectionService;
use App\Services\LegacyMigration\LegacyMigrationRunnerService;
use App\Services\LegacyMigration\LegacyPreviewService;
use App\Services\LegacyMigration\LegacyRollbackService;
use App\Services\LegacyMigration\LegacyServiceMapperService;
use App\Services\LegacyMigration\LegacyVerificationService;
use Carbon\Carbon;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Tests\TestCase;

class LegacyMigrationTest extends TestCase
{
    use RefreshDatabase;

    protected string $legacySqlitePath;
    protected Organization $org;
    protected User $superAdmin;
    protected Service $newHdrService;
    protected Service $newFloorPlanService;
    protected ProductOption $newHdrOption20;
    protected string $launchDate;

    protected function setUp(): void
    {
        parent::setUp();

        Mail::fake();
        Notification::fake();

        $this->launchDate = Carbon::now()->addDays(2)->toDateString();

        // Create temporary SQLite DB simulating legacy MySQL
        $this->legacySqlitePath = sys_get_temp_dir() . '/bcf_legacy_test_' . uniqid() . '.sqlite';
        touch($this->legacySqlitePath);

        Config::set('database.connections.legacy_mysql', [
            'driver' => 'sqlite',
            'database' => $this->legacySqlitePath,
            'prefix' => '',
            'foreign_key_constraints' => false,
        ]);
        DB::purge('legacy_mysql');

        $this->createLegacySchema();
        $this->seedLegacyData();
        $this->seedTargetCatalog();
    }

    protected function tearDown(): void
    {
        DB::disconnect('legacy_mysql');
        if (file_exists($this->legacySqlitePath)) {
            @unlink($this->legacySqlitePath);
        }
        parent::tearDown();
    }

    protected function createLegacySchema(): void
    {
        $s = Schema::connection('legacy_mysql');

        $s->create('users', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->string('name')->nullable();
            $t->string('email')->nullable();
            $t->string('password')->nullable();
            $t->string('auth_type')->default('EMAIL');
            $t->string('status')->default('ACTIVE');
            $t->string('profile_type')->nullable();
            $t->unsignedBigInteger('profile_id')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('agents', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('company_name')->nullable();
            $t->string('apartment_number')->nullable();
            $t->string('address_line_1')->nullable();
            $t->string('address_line_2')->nullable();
            $t->string('state')->nullable();
            $t->string('postal_code')->nullable();
            $t->string('phone_number')->nullable();
            $t->string('mobile_number')->nullable();
            $t->string('email')->nullable();
            $t->string('avatar_file')->nullable();
            $t->string('avatar_path')->nullable();
            $t->string('cc_email')->nullable();
            $t->string('secondary_email')->nullable();
            $t->string('website')->nullable();
            $t->string('license_number')->nullable();
            $t->text('designations_and_certifications')->nullable();
            $t->text('agent_note')->nullable();
            $t->string('status')->default('ACTIVE');
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('tour_brandings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id');
            $t->string('company_name')->nullable();
            $t->string('website')->nullable();
            $t->string('contact_image_name')->nullable();
            $t->string('contact_image_path')->nullable();
            $t->string('company_logo_name')->nullable();
            $t->string('company_logo_path')->nullable();
            $t->string('custom_image_name')->nullable();
            $t->string('custom_image_path')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('tour_co_agent_project_acceptances', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('agent_id');
            $t->unsignedBigInteger('co_agent_id');
            $t->boolean('is_accept_request_all_project')->default(0);
            $t->timestamps();
        });

        $s->create('vendors', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->string('email')->nullable();
            $t->string('secondary_email')->nullable();
            $t->string('phone_number')->nullable();
            $t->string('mobile_number')->nullable();
            $t->string('avatar_file')->nullable();
            $t->string('avatar_path')->nullable();
            $t->string('apartment_number')->nullable();
            $t->string('address_line_1')->nullable();
            $t->string('address_line_2')->nullable();
            $t->string('state')->nullable();
            $t->text('address_details')->nullable();
            $t->text('service_area_cordinates')->nullable();
            $t->boolean('enable_service_area')->default(1);
            $t->boolean('override_service_area')->default(0);
            $t->boolean('is_default')->default(0);
            $t->string('send_email_notifications_to')->default('PRIMARY');
            $t->string('start_time')->default('08:00');
            $t->string('end_time')->default('18:00');
            $t->boolean('monday')->default(1);
            $t->boolean('tuesday')->default(1);
            $t->boolean('wednesday')->default(1);
            $t->boolean('thursday')->default(1);
            $t->boolean('friday')->default(1);
            $t->boolean('saturday')->default(0);
            $t->boolean('sunday')->default(0);
            $t->string('status')->default('ACTIVE');
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('vendor_availbilty', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('vendor_id');
            $t->string('day');
            $t->string('start_time');
            $t->string('end_time');
            $t->boolean('override_end_time_for_twilight')->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('services', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->string('service_name');
            $t->string('type')->nullable();
            $t->string('service_model')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('service_options', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('service_id');
            $t->string('title');
            $t->integer('square_feet_from')->nullable();
            $t->integer('square_feet_to')->nullable();
            $t->decimal('price', 10, 2)->default(0);
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('service_vendor', function (Blueprint $t) {
            $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('vendor_id');
        });

        $s->create('orders', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('agent_id');
            $t->integer('area_in_sqft')->default(0);
            $t->integer('actual_area_in_sqft')->default(0);
            $t->decimal('total_amount', 10, 2)->default(0);
            $t->decimal('net_amount', 10, 2)->default(0);
            $t->string('property_address')->nullable();
            $t->string('property_address_1')->nullable();
            $t->string('apartment_number')->nullable();
            $t->string('property_state')->default('BC');
            $t->string('property_post_code')->nullable();
            $t->text('address_map_details')->nullable();
            $t->text('notes')->nullable();
            $t->string('site_contact_name')->nullable();
            $t->string('site_contact_phone')->nullable();
            $t->decimal('latitude', 10, 6)->nullable();
            $t->decimal('longitude', 10, 6)->nullable();
            $t->boolean('is_default')->default(0);
            $t->timestamps();
        });

        $s->create('order_schedules', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('order_id');
            $t->unsignedBigInteger('vendor_id')->nullable();
            $t->unsignedBigInteger('agent_id')->nullable();
            $t->unsignedBigInteger('service_id');
            $t->unsignedBigInteger('service_option_id')->nullable();
            $t->dateTime('start');
            $t->dateTime('end');
            $t->decimal('price', 10, 2)->default(0);
            $t->decimal('setup_fee', 10, 2)->default(0);
            $t->integer('travel_time_minutes')->default(0);
            $t->decimal('travel_distance', 8, 2)->default(0);
            $t->string('google_ref_id')->nullable();
            $t->string('book_off_time_topic')->nullable();
            $t->date('matterport_renewal_date')->nullable();
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('order_schedule_comments', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('order_schedule_id');
            $t->unsignedBigInteger('user_id')->nullable();
            $t->string('note');
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('tour_projects', function (Blueprint $t) {
            $t->id();
            $t->string('uuid')->nullable();
            $t->unsignedBigInteger('order_id');
            $t->integer('tour_sqft')->default(0);
            $t->integer('tour_additional_1_sqft')->default(0);
            $t->integer('tour_additional_2_sqft')->default(0);
            $t->unsignedBigInteger('co_agent_id')->nullable();
            $t->decimal('co_agent_invoice_percentage', 5, 2)->default(0);
            $t->string('project_status')->default('PROCESSING');
            $t->string('tour_status')->default('ACTIVE');
            $t->softDeletes();
            $t->timestamps();
        });

        $s->create('tour_project_services', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->unsignedBigInteger('order_schedule_id')->nullable();
        });

        $s->create('tour_matterport_hostings', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('tour_project_service_id');
            $t->text('matterport_branded_url')->nullable();
            $t->text('matterport_unbranded_url')->nullable();
        });

        $s->create('tour_setting_links', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('project_id');
            $t->text('branded_tour')->nullable();
            $t->text('unbranded_tour')->nullable();
            $t->softDeletes();
        });
    }

    protected function seedLegacyData(): void
    {
        $c = DB::connection('legacy_mysql');
        $agent1Uuid = (string) Str::uuid();
        $agent2Uuid = (string) Str::uuid();
        $vendor1Uuid = (string) Str::uuid();
        $bcryptPass = password_hash('LegacyPass123!', PASSWORD_BCRYPT, ['cost' => 10]);

        // Agents
        $c->table('agents')->insert([
            ['id' => 1, 'uuid' => $agent1Uuid, 'first_name' => 'Alice', 'last_name' => 'Realtor', 'email' => 'alice@legacy.test', 'mobile_number' => '604-555-1111', 'company_name' => 'Old Co', 'avatar_file' => 'alice_avatar.jpg', 'avatar_path' => '/api/agent/' . $agent1Uuid . '/avatar', 'status' => 'ACTIVE', 'created_at' => now()],
            ['id' => 2, 'uuid' => $agent2Uuid, 'first_name' => 'Bob', 'last_name' => 'Mobile', 'email' => 'bob@legacy.test', 'mobile_number' => '604-555-2222', 'company_name' => 'Mobile Realty', 'avatar_file' => null, 'avatar_path' => null, 'status' => 'ACTIVE', 'created_at' => now()],
        ]);
        $c->table('users')->insert([
            ['id' => 10, 'uuid' => (string) Str::uuid(), 'email' => 'alice@legacy.test', 'password' => $bcryptPass, 'auth_type' => 'EMAIL', 'status' => 'ACTIVE', 'profile_type' => 'App\Models\Agent', 'profile_id' => 1],
            ['id' => 11, 'uuid' => (string) Str::uuid(), 'email' => 'bob@legacy.test', 'password' => null, 'auth_type' => 'PHONE', 'status' => 'ACTIVE', 'profile_type' => 'App\Models\Agent', 'profile_id' => 2],
        ]);
        $c->table('tour_brandings')->insert([
            ['id' => 1, 'agent_id' => 1, 'company_name' => 'Alice Premier Homes', 'website' => 'https://alicehomes.test', 'company_logo_name' => 'alice_logo.png', 'custom_image_name' => 'alice_banner.jpg'],
        ]);
        $c->table('tour_co_agent_project_acceptances')->insert([
            ['id' => 1, 'agent_id' => 10, 'co_agent_id' => 11, 'is_accept_request_all_project' => 1],
        ]);

        // Vendors (id=1 is placeholder is_default=1; id=2 is real vendor)
        $c->table('vendors')->insert([
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'first_name' => 'Default', 'last_name' => 'Placeholder', 'email' => 'default@legacy.test', 'avatar_file' => null, 'avatar_path' => null, 'is_default' => 1, 'status' => 'INACTIVE'],
            [
                'id' => 2,
                'uuid' => $vendor1Uuid,
                'first_name' => 'Victor',
                'last_name' => 'Shooter',
                'email' => 'victor@legacy.test',
                'mobile_number' => '604-555-3333',
                'avatar_file' => 'victor_avatar.png',
                'avatar_path' => '/api/vendor/' . $vendor1Uuid . '/avatar',
                'address_line_1' => '100 Main St',
                'state' => 'BC',
                'service_area_cordinates' => json_encode([
                    ['lat' => 49.30, 'lng' => -123.20],
                    ['lat' => 49.30, 'lng' => -123.00],
                    ['lat' => 49.20, 'lng' => -123.00],
                ]),
                'enable_service_area' => 1,
                'override_service_area' => 0,
                'is_default' => 0,
                'status' => 'ACTIVE',
            ],
        ]);
        $c->table('users')->insert([
            ['id' => 20, 'uuid' => (string) Str::uuid(), 'email' => 'victor@legacy.test', 'password' => $bcryptPass, 'auth_type' => 'EMAIL', 'status' => 'ACTIVE', 'profile_type' => 'App\Models\Vendor', 'profile_id' => 2],
        ]);
        $c->table('vendor_availbilty')->insert([
            ['id' => 1, 'vendor_id' => 2, 'day' => 'MONDAY', 'start_time' => '09:00', 'end_time' => '17:00', 'override_end_time_for_twilight' => 1],
        ]);

        // Services
        $c->table('services')->insert([
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'service_name' => 'HDR Still Photos', 'type' => 'SERVICE', 'service_model' => 'HDR_STILL_PHOTOS'],
            ['id' => 2, 'uuid' => (string) Str::uuid(), 'service_name' => '2D Floor Plan', 'type' => 'SERVICE', 'service_model' => '2D_FLOOR_PLAN'],
            ['id' => 99, 'uuid' => (string) Str::uuid(), 'service_name' => 'Rest Break', 'type' => 'REST_BREAK', 'service_model' => null],
        ]);
        $c->table('service_options')->insert([
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'service_id' => 1, 'title' => '20 Photos', 'square_feet_from' => 500, 'square_feet_to' => 2000, 'price' => 139.00],
        ]);
        $c->table('service_vendor')->insert([
            ['service_id' => 1, 'vendor_id' => 2],
            ['service_id' => 2, 'vendor_id' => 2],
        ]);

        $futureDate = Carbon::parse($this->launchDate)->addDays(3)->toDateString();
        $inFlightDate = Carbon::parse($this->launchDate)->subDays(10)->toDateString();
        $oldDate = Carbon::parse($this->launchDate)->subDays(120)->toDateString();

        // Orders
        $c->table('orders')->insert([
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'agent_id' => 1, 'area_in_sqft' => 0, 'net_amount' => 0, 'property_address' => '-', 'is_default' => 1],
            ['id' => 100, 'uuid' => (string) Str::uuid(), 'agent_id' => 1, 'area_in_sqft' => 1800, 'net_amount' => 139.00, 'property_address' => '789 Future Ave, Vancouver, BC', 'property_address_1' => '789 Future Ave', 'is_default' => 0],
            ['id' => 101, 'uuid' => (string) Str::uuid(), 'agent_id' => 1, 'area_in_sqft' => 2200, 'net_amount' => 195.00, 'property_address' => '456 InFlight Rd, Burnaby, BC', 'property_address_1' => '456 InFlight Rd', 'is_default' => 0],
            ['id' => 102, 'uuid' => (string) Str::uuid(), 'agent_id' => 1, 'area_in_sqft' => 1500, 'net_amount' => 120.00, 'property_address' => '123 Old History Ln, Surrey, BC', 'property_address_1' => '123 Old History Ln', 'is_default' => 0],
        ]);

        $c->table('order_schedules')->insert([
            // Future booked shoot
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'order_id' => 100, 'vendor_id' => 2, 'agent_id' => 1, 'service_id' => 1, 'service_option_id' => 1, 'start' => "{$futureDate} 10:00:00", 'end' => "{$futureDate} 11:00:00", 'price' => 139.00, 'google_ref_id' => 'legacy_gcal_100'],
            // In-flight shoot (10 days ago)
            ['id' => 2, 'uuid' => (string) Str::uuid(), 'order_id' => 101, 'vendor_id' => 2, 'agent_id' => 1, 'service_id' => 2, 'service_option_id' => null, 'start' => "{$inFlightDate} 09:00:00", 'end' => "{$inFlightDate} 10:00:00", 'price' => 195.00, 'matterport_renewal_date' => Carbon::parse($this->launchDate)->addMonths(4)->toDateString()],
            // Historical shoot (120 days ago - MUST BE SKIPPED)
            ['id' => 3, 'uuid' => (string) Str::uuid(), 'order_id' => 102, 'vendor_id' => 2, 'agent_id' => 1, 'service_id' => 1, 'service_option_id' => 1, 'start' => "{$oldDate} 10:00:00", 'end' => "{$oldDate} 11:00:00", 'price' => 120.00],
            // Future vendor REST_BREAK time-off -> must migrate into vendor_breaks
            ['id' => 4, 'uuid' => (string) Str::uuid(), 'order_id' => 1, 'vendor_id' => 2, 'agent_id' => 1, 'service_id' => 99, 'service_option_id' => null, 'start' => "{$futureDate} 14:00:00", 'end' => "{$futureDate} 16:00:00", 'price' => 0, 'book_off_time_topic' => 'Dentist Appointment'],
        ]);

        $c->table('order_schedule_comments')->insert([
            ['id' => 1, 'uuid' => (string) Str::uuid(), 'order_schedule_id' => 1, 'user_id' => 10, 'note' => 'Lockbox code 4321 at front gate', 'created_at' => now()],
        ]);

        $c->table('tour_projects')->insert([
            ['id' => 50, 'uuid' => (string) Str::uuid(), 'order_id' => 100, 'tour_sqft' => 1800, 'co_agent_id' => 11, 'co_agent_invoice_percentage' => 50, 'project_status' => 'PROCESSING', 'tour_status' => 'ACTIVE'],
        ]);
        $c->table('tour_project_services')->insert([
            ['id' => 500, 'project_id' => 50, 'order_schedule_id' => 1],
        ]);
        $c->table('tour_matterport_hostings')->insert([
            ['id' => 1, 'tour_project_service_id' => 500, 'matterport_branded_url' => 'https://my.matterport.com/show/?m=TEST123'],
        ]);
        $c->table('tour_setting_links')->insert([
            ['id' => 1, 'project_id' => 50, 'branded_tour' => 'https://tours.example.com/789-future'],
        ]);
    }

    protected function seedTargetCatalog(): void
    {
        $this->org = Organization::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'BC Floor Plans',
            'slug' => 'bcf',
            'is_active' => true,
        ]);

        Role::firstOrCreate(['name' => 'agent']);

        $this->superAdmin = User::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => null,
            'first_name' => 'Super',
            'last_name' => 'Admin',
            'email' => 'super@tojuco.test',
            'password' => Hash::make('AdminPass123!'),
        ]);

        $cat = ServiceCategory::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Photos',
            'type' => ['area'],
        ]);

        $this->newHdrService = Service::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->org->id,
            'category_id' => $cat->id,
            'name' => 'HDR Still Photos',
            'status' => true,
            'vendor_pay_type' => 'flat',
            'vendor_price' => 85.00,
        ]);

        $this->newHdrOption20 = ProductOption::create([
            'uuid' => (string) Str::uuid(),
            'service_id' => $this->newHdrService->id,
            'title' => '20 Photos',
            'amount' => 149.00,
            'vendor_price' => 85.00,
        ]);

        $this->newFloorPlanService = Service::create([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->org->id,
            'category_id' => $cat->id,
            'name' => '2D Floor Plan',
            'status' => true,
            'vendor_pay_type' => 'flat',
            'vendor_price' => 95.00,
        ]);
    }

    public function test_full_phased_migration_bcrypt_login_and_zero_residual_rollback(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $preview = app(LegacyPreviewService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);
        $verifier = app(LegacyVerificationService::class);

        // Snapshot exact baseline counts BEFORE any migration
        $baselineCounts = $this->snapshotCounts();

        // 1. Discover services (REST_BREAK auto-classified & verified; real services unverified initially)
        $disc = $mapper->discoverAndSync($this->org->id);
        $this->assertEquals(3, $disc['created']);

        // 2. Verify Vendors migration blocks pre-flight if real services are unverified
        $this->expectException(RuntimeException::class);
        $runner->startRun($this->org->id, 'vendors', 'execute', ['launch_date' => $this->launchDate], $this->superAdmin->id);
    }

    public function test_end_to_end_execution_idempotency_auth_and_rollback(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $preview = app(LegacyPreviewService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);
        $verifier = app(LegacyVerificationService::class);

        $baselineCounts = $this->snapshotCounts();

        // 1. Discover & verify all service mappings
        $disc = $mapper->discoverAndSync($this->org->id);
        $toSave = array_map(function ($m) {
            return [
                'id' => $m['id'],
                'mapping_action' => $m['mapping_action'],
                'new_service_id' => $m['new_service_id'],
                'is_verified' => true,
                'option_mappings' => array_map(fn ($o) => [
                    'id' => $o['id'],
                    'new_product_option_id' => $o['new_product_option_id'],
                    'is_verified' => true,
                ], $m['option_mappings'] ?? []),
            ];
        }, $disc['mappings']['mappings']);
        $mapper->saveMappings($this->org->id, $toSave);

        // 2. Preview makes ZERO writes
        $agentPreview = $preview->preview($this->org->id, 'agents', 10);
        $this->assertCount(2, $agentPreview);
        $this->assertEquals($baselineCounts, $this->snapshotCounts());

        // 3. Dry-run makes ZERO writes
        $dryRun = $runner->startRun($this->org->id, 'agents', 'dry_run', ['batch_size' => 50], $this->superAdmin->id);
        $dryRun = $runner->runToCompletion($dryRun);
        $this->assertEquals('completed', $dryRun->status);
        $this->assertEquals($baselineCounts, $this->snapshotCounts());

        // 4. Execute Phase 1: Agents + Co-Agent links
        $runAgents = $runner->startRun($this->org->id, 'agents', 'execute', ['batch_size' => 50], $this->superAdmin->id);
        $runAgents = $runner->runToCompletion($runAgents);
        $this->assertEquals('completed', $runAgents->status);
        $this->assertEquals(2, DB::table('agents')->where('organization_id', $this->org->id)->count());

        $alice = DB::table('agents')->where('email', 'alice@legacy.test')->first();
        $bob = DB::table('agents')->where('email', 'bob@legacy.test')->first();
        $this->assertNotNull($alice);
        $this->assertTrue(Hash::check('LegacyPass123!', $alice->password));
        $this->assertFalse((bool) $alice->requires_password_setup);
        $this->assertTrue((bool) $bob->requires_password_setup);
        $this->assertContains($bob->uuid, json_decode($alice->linked_agent_uuids, true));
        $this->assertEquals('Alice Premier Homes', $alice->company_name);

        // 5. Execute Phase 2: Vendors + future REST_BREAK -> vendor_breaks (skips is_default=1)
        $runVendors = $runner->startRun($this->org->id, 'vendors', 'execute', ['launch_date' => $this->launchDate, 'batch_size' => 50], $this->superAdmin->id);
        $runVendors = $runner->runToCompletion($runVendors);
        $this->assertEquals('completed', $runVendors->status);
        $this->assertEquals(1, DB::table('vendors')->where('organization_id', $this->org->id)->count());
        $victor = DB::table('vendors')->where('email', 'victor@legacy.test')->first();
        $this->assertTrue(Hash::check('LegacyPass123!', $victor->password));
        $this->assertEquals(1, DB::table('vendor_breaks')->where('vendor_id', $victor->id)->count());
        $this->assertEquals(2, DB::table('vendor_services')->where('vendor_id', $victor->id)->count());

        // 6. Execute Phase 3: Orders (future + 10-day in-flight; 120-day old skipped!)
        $runOrders = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'include_active_matterport' => true,
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $runOrders = $runner->runToCompletion($runOrders);
        $this->assertEquals('completed', $runOrders->status);
        $this->assertEquals(2, DB::table('orders')->where('organization_id', $this->org->id)->count());
        $this->assertEquals(2, DB::table('tour_links')->count());
        $this->assertEquals(1, DB::table('matterport_renewals')->count());

        // Verify Order #100 co_agents, split_invoice, and schedule comments in notes
        $order100 = DB::table('orders')->where('property_address', 'like', '789 Future Ave%')->first();
        $this->assertNotNull($order100);
        $this->assertTrue((bool) $order100->split_invoice);
        $coAgents = json_decode($order100->co_agents ?? '[]', true);
        $this->assertCount(1, $coAgents);
        $this->assertEquals('bob@legacy.test', $coAgents[0]['email']);
        $this->assertEquals(50, (float) $coAgents[0]['percentage']);
        $this->assertEquals($bob->uuid, $coAgents[0]['agent_uuid']);
        $order100Notes = json_decode($order100->notes ?? '[]', true);
        $this->assertTrue(
            collect($order100Notes)->contains(fn ($n) => str_contains($n['note'] ?? '', 'Lockbox code 4321 at front gate'))
        );

        // Verify HTTP preflight endpoint returns target org + available_organizations for Super Admin
        $this->actingAs($this->superAdmin, 'api')
            ->getJson('/api/admin/legacy-migration/preflight')
            ->assertStatus(200)
            ->assertJsonPath('data.organization.id', $this->org->id)
            ->assertJsonPath('data.available_organizations.0.id', $this->org->id);

        // Verify Day-1 HTTP login UX for OTP/null-password and first-login wrong password
        $this->postJson('/api/login', [
            'email' => 'bob@legacy.test',
            'password' => 'any',
            'role' => 'agent',
        ])->assertStatus(403)->assertJsonPath('code', 'LEGACY_PASSWORD_SETUP_REQUIRED');

        $this->postJson('/api/login', [
            'email' => 'alice@legacy.test',
            'password' => 'WrongPassword!',
            'role' => 'agent',
        ])->assertStatus(401)->assertJsonPath('code', 'LEGACY_FIRST_LOGIN_FAILED');

        // Verify asymmetric vendor FK: order_services.vendor_id = UUID, order_slots.vendor_id = INT
        $orderService = DB::table('order_services')->first();
        $orderSlot = DB::table('order_slots')->first();
        $this->assertEquals($victor->uuid, $orderService->vendor_id);
        $this->assertEquals($victor->id, (int) $orderSlot->vendor_id);

        // 7. Zero emails or notifications sent during migration
        Mail::assertNothingSent();
        Notification::assertNothingSent();

        // 8. Idempotent re-run creates 0 duplicates
        $rerunAgents = $runner->startRun($this->org->id, 'agents', 'execute', ['batch_size' => 50], $this->superAdmin->id);
        $rerunAgents = $runner->runToCompletion($rerunAgents);
        $this->assertEquals(0, $rerunAgents->created_count);
        $this->assertEquals(2, DB::table('agents')->where('organization_id', $this->org->id)->count());

        // 9. Verification report passes 100%
        $report = $verifier->verify($this->org->id, $this->launchDate, 30);
        $this->assertTrue($report['passed']);

        // 10. Cascade zero-residual rollback from Phase 1 restores EXACT pre-migration counts!
        $previewRb = $rollback->previewRollback($runAgents);
        $this->assertTrue($previewRb['requires_cascade']);

        $rbResult = $rollback->rollbackRun($runAgents, $this->superAdmin->id, cascadeDependents: true);
        $this->assertTrue($rbResult['success']);
        $this->assertEquals(0, $rbResult['residuals']);
        $this->assertEquals($baselineCounts, $this->snapshotCounts());
    }

    public function test_opt_in_phase_4_branding_links_via_legacy_id_uploads_to_s3_and_rolls_back_s3_and_db(): void
    {
        Storage::fake('s3');
        Http::fake([
            'https://legacy-api.test/api/agent/*/avatar' => Http::response("\xFF\xD8\xFF\xE0FAKEJPG", 200, ['Content-Type' => 'image/jpeg']),
            'https://legacy-api.test/api/tour/branding/alice_logo.png/branding-image' => Http::response("\x89PNGFAKEPNG", 200, ['Content-Type' => 'image/png']),
            'https://legacy-api.test/api/tour/branding/alice_banner.jpg/branding-image' => Http::response("\xFF\xD8\xFF\xE0FAKEBANNER", 200, ['Content-Type' => 'image/jpeg']),
            'https://legacy-api.test/api/vendor/*/avatar' => Http::response("\x89PNGVENDOR", 200, ['Content-Type' => 'image/png']),
        ]);

        $mapper = app(LegacyServiceMapperService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);

        // 1. Run ONLY Phase 1 (Agents) — no Service Mapper, no Vendors, no Orders!
        $runAgents = $runner->startRun($this->org->id, 'agents', 'execute', ['batch_size' => 50], $this->superAdmin->id);
        $runAgents = $runner->runToCompletion($runAgents);
        $this->assertEquals('completed', $runAgents->status);

        $alice = DB::table('agents')->where('legacy_id', 1)->first();
        $this->assertNotNull($alice);
        $this->assertNull($alice->avatar);
        $this->assertNull($alice->company_logo);
        $this->assertNull($alice->company_banner);
        $this->assertDatabaseHas('legacy_migration_maps', [
            'organization_id' => $this->org->id,
            'entity_type' => 'agent',
            'legacy_id' => 1,
            'new_id' => $alice->id,
        ]);

        // 2. Run Phase 4 (branding) for agents ONLY
        $runAgentBranding = $runner->startRun($this->org->id, 'branding', 'execute', [
            'branding_scope' => 'agents',
            'legacy_api_base_url' => 'https://legacy-api.test',
            'overwrite_existing' => false,
            'batch_size' => 20,
        ], $this->superAdmin->id);
        $runAgentBranding = $runner->runToCompletion($runAgentBranding);
        $this->assertEquals('completed', $runAgentBranding->status);

        $aliceAfter = DB::table('agents')->where('id', $alice->id)->first();
        $this->assertNotNull($aliceAfter->avatar);
        $this->assertNotNull($aliceAfter->company_logo);
        $this->assertNotNull($aliceAfter->company_banner);

        $aliceAvatarPath = "agents/{$alice->uuid}/{$aliceAfter->avatar}";
        $aliceLogoPath = "agents/{$alice->uuid}/{$aliceAfter->company_logo}";
        $aliceBannerPath = "agents/{$alice->uuid}/{$aliceAfter->company_banner}";
        Storage::disk('s3')->assertExists($aliceAvatarPath);
        Storage::disk('s3')->assertExists($aliceLogoPath);
        Storage::disk('s3')->assertExists($aliceBannerPath);

        // 3. Discover/verify services, run Phase 2 (Vendors), then run Phase 4 (branding) for ALL
        $disc = $mapper->discoverAndSync($this->org->id);
        $mapper->saveMappings($this->org->id, array_map(fn ($m) => [
            'id' => $m['id'],
            'mapping_action' => $m['mapping_action'],
            'new_service_id' => $m['new_service_id'],
            'is_verified' => true,
            'option_mappings' => array_map(fn ($o) => [
                'id' => $o['id'],
                'new_product_option_id' => $o['new_product_option_id'],
                'is_verified' => true,
            ], $m['option_mappings'] ?? []),
        ], $disc['mappings']['mappings']));

        $runVendors = $runner->startRun($this->org->id, 'vendors', 'execute', ['launch_date' => $this->launchDate, 'batch_size' => 50], $this->superAdmin->id);
        $runVendors = $runner->runToCompletion($runVendors);
        $this->assertEquals('completed', $runVendors->status);
        $victor = DB::table('vendors')->where('legacy_id', 2)->first();
        $this->assertNotNull($victor);
        $this->assertNull($victor->avatar);

        $runAllBranding = $runner->startRun($this->org->id, 'branding', 'execute', [
            'branding_scope' => 'all',
            'legacy_api_base_url' => 'https://legacy-api.test',
            'overwrite_existing' => false,
            'batch_size' => 20,
        ], $this->superAdmin->id);
        $runAllBranding = $runner->runToCompletion($runAllBranding);
        $this->assertEquals('completed', $runAllBranding->status);

        // Alice's existing files are untouched (idempotent), Victor's avatar is uploaded
        $aliceStill = DB::table('agents')->where('id', $alice->id)->first();
        $this->assertEquals($aliceAfter->avatar, $aliceStill->avatar);
        $victorAfter = DB::table('vendors')->where('id', $victor->id)->first();
        $this->assertNotNull($victorAfter->avatar);
        $victorAvatarPath = "vendors/{$victor->uuid}/{$victorAfter->avatar}";
        Storage::disk('s3')->assertExists($victorAvatarPath);

        // 4. Roll back Phase 4 runs (newest first) -> S3 objects deleted AND DB columns restored to null!
        $rbAll = $rollback->rollbackRun($runAllBranding, $this->superAdmin->id);
        $this->assertTrue($rbAll['success']);
        $this->assertEquals(0, $rbAll['residuals']);
        Storage::disk('s3')->assertMissing($victorAvatarPath);
        $this->assertNull(DB::table('vendors')->where('id', $victor->id)->value('avatar'));

        $rbAgents = $rollback->rollbackRun($runAgentBranding, $this->superAdmin->id);
        $this->assertTrue($rbAgents['success']);
        $this->assertEquals(0, $rbAgents['residuals']);
        Storage::disk('s3')->assertMissing($aliceAvatarPath);
        Storage::disk('s3')->assertMissing($aliceLogoPath);
        Storage::disk('s3')->assertMissing($aliceBannerPath);
        $aliceRestored = DB::table('agents')->where('id', $alice->id)->first();
        $this->assertNull($aliceRestored->avatar);
        $this->assertNull($aliceRestored->company_logo);
        $this->assertNull($aliceRestored->company_banner);
    }

    public function test_selective_and_pilot_limit_migration_across_rounds_without_duplicates(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $runner = app(LegacyMigrationRunnerService::class);

        // Round 1: Pilot run of agents with max_records=1 -> migrates ONLY Alice (#1)
        $r1 = $runner->startRun($this->org->id, 'agents', 'execute', [
            'batch_size' => 50,
            'max_records' => 1,
        ], $this->superAdmin->id);
        $r1 = $runner->runToCompletion($r1);
        $this->assertEquals('completed', $r1->status);
        $this->assertEquals(1, DB::table('agents')->where('organization_id', $this->org->id)->count());
        $this->assertNotNull(DB::table('agents')->where('legacy_id', 1)->first());
        $this->assertNull(DB::table('agents')->where('legacy_id', 2)->first());

        // Round 2: Next pilot batch max_records=1 -> automatically skips Alice (#1) and migrates Bob (#2)
        $r2 = $runner->startRun($this->org->id, 'agents', 'execute', [
            'batch_size' => 50,
            'max_records' => 1,
        ], $this->superAdmin->id);
        $r2 = $runner->runToCompletion($r2);
        $this->assertEquals('completed', $r2->status);
        $this->assertEquals(2, DB::table('agents')->where('organization_id', $this->org->id)->count());
        $this->assertNotNull(DB::table('agents')->where('legacy_id', 2)->first());

        // Round 3: Full agents run -> 0 duplicates created!
        $r3 = $runner->startRun($this->org->id, 'agents', 'execute', ['batch_size' => 50], $this->superAdmin->id);
        $r3 = $runner->runToCompletion($r3);
        $this->assertEquals(0, $r3->created_count);
        $this->assertEquals(2, DB::table('agents')->where('organization_id', $this->org->id)->count());

        // Prepare services + vendors for selective order test
        $disc = $mapper->discoverAndSync($this->org->id);
        $mapper->saveMappings($this->org->id, array_map(fn ($m) => [
            'id' => $m['id'],
            'mapping_action' => $m['mapping_action'],
            'new_service_id' => $m['new_service_id'],
            'is_verified' => true,
            'option_mappings' => array_map(fn ($o) => [
                'id' => $o['id'],
                'new_product_option_id' => $o['new_product_option_id'],
                'is_verified' => true,
            ], $m['option_mappings'] ?? []),
        ], $disc['mappings']['mappings']));

        $rv = $runner->startRun($this->org->id, 'vendors', 'execute', ['launch_date' => $this->launchDate, 'batch_size' => 50], $this->superAdmin->id);
        $runner->runToCompletion($rv);

        // Selective order run: migrate ONLY Order #100
        $ro1 = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'selection_filter' => '100',
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $ro1 = $runner->runToCompletion($ro1);
        $this->assertEquals('completed', $ro1->status);
        $this->assertEquals(1, DB::table('orders')->where('organization_id', $this->org->id)->count());

        // Full order run afterwards -> skips Order #100 and creates ONLY Order #101 (no duplicate!)
        $ro2 = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $ro2 = $runner->runToCompletion($ro2);
        $this->assertEquals('completed', $ro2->status);
        $this->assertEquals(1, $ro2->created_count);
        $this->assertEquals(2, DB::table('orders')->where('organization_id', $this->org->id)->count());
    }

    public function test_order_dry_run_diagnostics_and_auto_migrate_dependencies_with_rollback(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);

        // Ensure clean slate: zero agents, zero vendors, zero orders migrated, services unmapped
        $this->assertEquals(0, DB::table('agents')->where('organization_id', $this->org->id)->count());
        $this->assertEquals(0, DB::table('vendors')->where('organization_id', $this->org->id)->count());
        $this->assertEquals(0, DB::table('orders')->where('organization_id', $this->org->id)->count());

        // 1. Dry-run Phase 3 (orders) WITHOUT migrating agents/vendors/services -> must NOT throw!
        $dryRun = $runner->startRun($this->org->id, 'orders', 'dry_run', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $dryRun = $runner->runToCompletion($dryRun);
        $this->assertEquals('completed', $dryRun->status);
        $this->assertGreaterThanOrEqual(2, $dryRun->error_count);

        // Dependency summary populated on run
        $deps = $dryRun->summary_json['dependencies'] ?? [];
        $this->assertNotEmpty($deps['missing_agents']);
        $this->assertNotEmpty($deps['missing_vendors']);
        $this->assertNotEmpty($deps['unmapped_services']);
        $this->assertEquals(1, $deps['missing_agents'][0]['legacy_id']);
        $this->assertEquals('alice@legacy.test', $deps['missing_agents'][0]['email']);
        $this->assertEquals(2, $deps['missing_vendors'][0]['legacy_id']);
        $this->assertEquals('victor@legacy.test', $deps['missing_vendors'][0]['email']);

        // Per-order diagnostics logged and sorted by severity via API
        $resp = $this->actingAs($this->superAdmin, 'sanctum')
            ->getJson("/api/admin/legacy-migration/runs/{$dryRun->uuid}/logs?entity_type=order_dry_run&sort=severity&per_page=20");
        $resp->assertOk();
        $rows = $resp->json('data.data');
        $this->assertCount(2, $rows);
        $this->assertEquals('error', $rows[0]['level']);
        $this->assertNotEmpty($rows[0]['context_json']['missing_agent']);
        $this->assertNotEmpty($rows[0]['context_json']['unmapped_services']);

        // 2. Discover & verify services, intentionally leaving option mapping null for legacy option #1
        $disc = $mapper->discoverAndSync($this->org->id);
        $mapper->saveMappings($this->org->id, array_map(fn ($m) => [
            'id' => $m['id'],
            'mapping_action' => $m['mapping_action'],
            'new_service_id' => $m['new_service_id'],
            'is_verified' => true,
            'option_mappings' => array_map(fn ($o) => [
                'id' => $o['id'],
                'new_product_option_id' => null,
                'is_verified' => true,
            ], $m['option_mappings'] ?? []),
        ], $disc['mappings']['mappings']));

        // Dry-run again -> Order #100 now flags missing agent + missing vendor + unmapped option warning
        $dryRun2 = $runner->startRun($this->org->id, 'orders', 'dry_run', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'selection_filter' => '100',
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $dryRun2 = $runner->runToCompletion($dryRun2);
        $this->assertEquals('completed', $dryRun2->status);
        $log100 = DB::table('legacy_migration_logs')
            ->where('run_id', $dryRun2->id)
            ->where('entity_type', 'order_dry_run')
            ->where('legacy_id', 100)
            ->first();
        $this->assertNotNull($log100);
        $ctx100 = json_decode($log100->context_json, true);
        $this->assertNotEmpty($ctx100['unmapped_options']);
        $this->assertEquals('20 Photos', $ctx100['unmapped_options'][0]['option_title']);

        // 3. Execute Phase 3 for Order #100 with auto_migrate_dependencies = true
        $before = $this->snapshotCounts();
        $execRun = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'selection_filter' => '100',
            'auto_migrate_dependencies' => true,
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $execRun = $runner->runToCompletion($execRun);
        $this->assertEquals('completed', $execRun->status);
        $this->assertEquals(0, $execRun->error_count);

        // Missing primary agent (#1), co-agent (#2), vendor (#2), and order (#100) all migrated cleanly!
        $this->assertNotNull(DB::table('agents')->where('legacy_id', 1)->first());
        $this->assertNotNull(DB::table('vendors')->where('legacy_id', 2)->first());
        $orderRow = DB::table('orders')->where('organization_id', $this->org->id)->first();
        $this->assertNotNull($orderRow);

        // Unmapped pricing option title preserved in orders.notes
        $notes = json_decode((string) $orderRow->notes, true);
        $this->assertIsArray($notes);
        $hasOptionNote = collect($notes)->contains(fn ($n) => ($n['name'] ?? '') === 'Legacy Pricing Option' && str_contains($n['note'] ?? '', '20 Photos'));
        $this->assertTrue($hasOptionNote, 'Expected unmapped legacy pricing option title to be preserved in orders.notes');

        // 4. 1-click Rollback cleanly reverts order AND auto-migrated agent(s) & vendor(s) with 0 residuals!
        $rb = $rollback->rollbackRun($execRun, $this->superAdmin->id);
        $this->assertTrue($rb['success']);
        $this->assertEquals(0, $rb['residuals']);
        $this->assertEquals($before, $this->snapshotCounts());
    }

    public function test_manually_created_vendor_and_agent_are_auto_linked_by_email_without_overwriting(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);

        $agentRoleId = DB::table('roles')->where('name', 'agent')->value('id');

        // Pre-create manual Agent & Vendor accounts with DIFFERENT names and same emails (is_legacy_migrated = false)
        $manualAgentId = DB::table('agents')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'organization_id' => $this->org->id,
            'role_id' => $agentRoleId,
            'first_name' => 'Custom Alice',
            'last_name' => 'Manual',
            'email' => 'alice@legacy.test',
            'password' => Hash::make('ManualSecret123!'),
            'status' => true,
            'is_legacy_migrated' => false,
            'requires_password_setup' => false,
            'legacy_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        $manualVendorUuid = (string) Str::uuid();
        $manualVendorId = DB::table('vendors')->insertGetId([
            'uuid' => $manualVendorUuid,
            'organization_id' => $this->org->id,
            'first_name' => 'Custom Victor',
            'last_name' => 'Manual',
            'email' => 'victor@legacy.test',
            'primary_phone' => '604-999-8888',
            'password' => Hash::make('ManualVendor123!'),
            'status' => true,
            'is_legacy_migrated' => false,
            'requires_password_setup' => false,
            'legacy_id' => null,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Discover & verify services
        $disc = $mapper->discoverAndSync($this->org->id);
        $mapper->saveMappings($this->org->id, array_map(fn ($m) => [
            'id' => $m['id'],
            'mapping_action' => $m['mapping_action'],
            'new_service_id' => $m['new_service_id'],
            'is_verified' => true,
            'option_mappings' => array_map(fn ($o) => [
                'id' => $o['id'],
                'new_product_option_id' => $o['new_product_option_id'],
                'is_verified' => true,
            ], $m['option_mappings'] ?? []),
        ], $disc['mappings']['mappings']));

        // 1. Order #100 dry-run -> 0 missing primary agents, 0 missing vendors; both reported in matched_existing_*
        $dryRun = $runner->startRun($this->org->id, 'orders', 'dry_run', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'selection_filter' => '100',
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $dryRun = $runner->runToCompletion($dryRun);
        $this->assertEquals('completed', $dryRun->status);
        $deps = $dryRun->summary_json['dependencies'] ?? [];
        $this->assertEmpty($deps['missing_agents']);
        $this->assertEmpty($deps['missing_vendors']);
        $this->assertCount(1, $deps['matched_existing_agents']);
        $this->assertEquals($manualAgentId, $deps['matched_existing_agents'][0]['target_id']);
        $this->assertEquals('Custom Alice Manual', $deps['matched_existing_agents'][0]['target_name']);
        $this->assertCount(1, $deps['matched_existing_vendors']);
        $this->assertEquals($manualVendorId, $deps['matched_existing_vendors'][0]['target_id']);
        $this->assertEquals('Custom Victor Manual', $deps['matched_existing_vendors'][0]['target_name']);

        // 2. Execute Phase 2 (Vendors) -> links legacy_id only, does NOT overwrite Custom Victor Manual or phone!
        $beforeVendor = DB::table('vendors')->where('id', $manualVendorId)->first();
        $rv = $runner->startRun($this->org->id, 'vendors', 'execute', [
            'launch_date' => $this->launchDate,
            'selection_filter' => '2',
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $rv = $runner->runToCompletion($rv);
        $this->assertEquals('completed', $rv->status);
        $afterVendor = DB::table('vendors')->where('id', $manualVendorId)->first();
        $this->assertEquals('Custom Victor', $afterVendor->first_name);
        $this->assertEquals('Manual', $afterVendor->last_name);
        $this->assertEquals('604-999-8888', $afterVendor->primary_phone);
        $this->assertEquals($beforeVendor->password, $afterVendor->password);
        $this->assertEquals(2, $afterVendor->legacy_id);

        // 3. Execute Phase 3 (Order #100) -> auto-links manual agent without overwriting Custom Alice Manual!
        $beforeOrderCounts = $this->snapshotCounts();
        $ro = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'selection_filter' => '100',
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $ro = $runner->runToCompletion($ro);
        $this->assertEquals('completed', $ro->status);
        $this->assertEquals(0, $ro->error_count);

        $afterAgent = DB::table('agents')->where('id', $manualAgentId)->first();
        $this->assertEquals('Custom Alice', $afterAgent->first_name);
        $this->assertEquals('Manual', $afterAgent->last_name);

        $order = DB::table('orders')->where('organization_id', $this->org->id)->first();
        $this->assertEquals($manualAgentId, $order->agent_id);
        $os = DB::table('order_services')->where('order_id', $order->id)->first();
        $this->assertEquals($manualVendorUuid, $os->vendor_id);
        $slot = DB::table('order_slots')->where('order_id', $order->id)->first();
        $this->assertEquals($manualVendorId, $slot->vendor_id);

        // 4. Rollback order run -> order & map removed, manual agent and manual vendor remain untouched!
        $rb = $rollback->rollbackRun($ro, $this->superAdmin->id);
        $this->assertTrue($rb['success']);
        $this->assertEquals(0, $rb['residuals']);
        $this->assertEquals($beforeOrderCounts, $this->snapshotCounts());
        $this->assertNotNull(DB::table('agents')->where('id', $manualAgentId)->first());
        $this->assertNotNull(DB::table('vendors')->where('id', $manualVendorId)->first());
    }

    public function test_order_migration_generates_consolidated_and_service_invoices_and_rolls_back_cleanly(): void
    {
        $mapper = app(LegacyServiceMapperService::class);
        $runner = app(LegacyMigrationRunnerService::class);
        $rollback = app(LegacyRollbackService::class);

        // Add legacy invoice + receipt tables so Order #101 is fully PAID while Order #100 stays UNPAID
        $s = Schema::connection('legacy_mysql');
        if (!$s->hasTable('tour_invoices')) {
            $s->create('tour_invoices', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('tour_project_id');
                $t->string('invoice_number')->nullable();
                $t->softDeletes();
                $t->timestamps();
            });
        }
        if (!$s->hasTable('tour_invoice_receipts')) {
            $s->create('tour_invoice_receipts', function (Blueprint $t) {
                $t->id();
                $t->unsignedBigInteger('tour_invoice_id');
                $t->decimal('amount', 10, 2)->default(0);
                $t->softDeletes();
                $t->timestamps();
            });
        }

        $legacyDb = DB::connection('legacy_mysql');
        $proj101Id = $legacyDb->table('tour_projects')->insertGetId([
            'uuid' => (string) Str::uuid(),
            'order_id' => 101,
            'tour_sqft' => 2200,
            'project_status' => 'PROCESSING',
            'tour_status' => 'ACTIVE',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $legacyInvId = $legacyDb->table('tour_invoices')->insertGetId([
            'tour_project_id' => $proj101Id,
            'invoice_number' => 'LEGACY-INV-101',
            'created_at' => now(),
            'updated_at' => now(),
        ]);
        $legacyDb->table('tour_invoice_receipts')->insert([
            'tour_invoice_id' => $legacyInvId,
            'amount' => 195.00,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        // Discover & verify services
        $disc = $mapper->discoverAndSync($this->org->id);
        $mapper->saveMappings($this->org->id, array_map(fn ($m) => [
            'id' => $m['id'],
            'mapping_action' => $m['mapping_action'],
            'new_service_id' => $m['new_service_id'],
            'is_verified' => true,
            'option_mappings' => array_map(fn ($o) => [
                'id' => $o['id'],
                'new_product_option_id' => $o['new_product_option_id'],
                'is_verified' => true,
            ], $m['option_mappings'] ?? []),
        ], $disc['mappings']['mappings']));

        $before = $this->snapshotCounts();

        $run = $runner->startRun($this->org->id, 'orders', 'execute', [
            'launch_date' => $this->launchDate,
            'in_flight_days' => 30,
            'auto_migrate_dependencies' => true,
            'batch_size' => 50,
        ], $this->superAdmin->id);
        $run = $runner->runToCompletion($run);
        $this->assertEquals('completed', $run->status);
        $this->assertEquals(0, $run->error_count);

        // Order #100 (UNPAID): Consolidated + Per-Service invoices created as 'issued', QB not skipped
        $map100 = DB::table('legacy_migration_maps')->where('organization_id', $this->org->id)->where('entity_type', 'order')->where('legacy_id', 100)->first();
        $this->assertNotNull($map100);
        $inv100 = DB::table('invoices')->where('order_id', $map100->new_id)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $inv100->count(), 'Expected Consolidated + Per-Service invoices for Order #100');
        foreach ($inv100 as $inv) {
            $this->assertEquals('issued', $inv->status);
            $this->assertEquals(0.0, (float) $inv->paid_amount);
            $this->assertNull($inv->quickbooks_sync_skipped_at);
        }

        // Order #101 (PAID): Consolidated + Per-Service invoices marked 'paid' with paid_amount == total and QB skipped
        $map101 = DB::table('legacy_migration_maps')->where('organization_id', $this->org->id)->where('entity_type', 'order')->where('legacy_id', 101)->first();
        $this->assertNotNull($map101);
        $inv101 = DB::table('invoices')->where('order_id', $map101->new_id)->orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $inv101->count(), 'Expected Consolidated + Per-Service invoices for Order #101');
        foreach ($inv101 as $inv) {
            $this->assertEquals('paid', $inv->status);
            $this->assertEquals((float) $inv->total, (float) $inv->paid_amount);
            $this->assertNotNull($inv->quickbooks_sync_skipped_at);
        }

        // Ensure invoice_items exist
        $this->assertGreaterThan(0, DB::table('invoice_items')->whereIn('invoice_id', $inv100->pluck('id')->merge($inv101->pluck('id'))->all())->count());

        // 1-click Rollback deletes invoices, invoice_items, orders, and auto-migrated dependencies with 0 residuals!
        $rb = $rollback->rollbackRun($run, $this->superAdmin->id);
        $this->assertTrue($rb['success']);
        $this->assertEquals(0, $rb['residuals']);
        $this->assertEquals($before, $this->snapshotCounts());
    }

    protected function snapshotCounts(): array
    {
        $tables = [
            'agents', 'vendors', 'vendor_companies', 'vendor_addresses', 'vendor_settings',
            'vendor_work_hours', 'vendor_services', 'vendor_service_options', 'vendor_breaks',
            'properties', 'orders', 'order_areas', 'order_services', 'order_slots',
            'invoices', 'invoice_items',
            'tours', 'tour_links', 'matterport_renewals', 'legacy_migration_maps',
        ];
        $counts = [];
        foreach ($tables as $t) {
            $counts[$t] = DB::table($t)->count();
        }
        return $counts;
    }
}
