<?php

namespace Tests\Feature;

use App\Models\Organization;
use App\Models\Service;
use App\Models\ServiceCategory;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\TestCase;

class ServiceThumbnailUploadTest extends TestCase
{
    use RefreshDatabase;

    protected Organization $organization;
    protected User $superAdmin;
    protected User $orgAdmin;
    protected ServiceCategory $category;

    protected function setUp(): void
    {
        parent::setUp();

        $this->organization = Organization::create([
            'name' => 'Test Organization',
            'slug' => 'test-org-' . Str::lower(Str::random(6)),
            'contact_email' => 'contact@testorg.com',
            'contact_phone' => '123-456-7890',
            'address_line_1' => '123 Main St',
            'city' => 'Vancouver',
            'province' => 'BC',
        ]);

        $this->superAdmin = User::factory()->create([
            'email' => 'todd@tojuco.com',
            'organization_id' => null,
        ]);

        $this->orgAdmin = User::factory()->create([
            'email' => 'admin@testorg.com',
            'organization_id' => $this->organization->id,
        ]);

        $this->category = ServiceCategory::create([
            'name' => 'Photography',
            'type' => ['area'],
            'duration' => true,
            'add_ons' => true,
        ]);
    }

    private function fakePngUpload(string $filename = 'thumb.png'): UploadedFile
    {
        $pngBytes = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg=='
        );

        return UploadedFile::fake()->createWithContent($filename, $pngBytes);
    }

    public function test_super_admin_can_create_service_with_png_thumbnail(): void
    {
        Storage::fake('s3');

        $response = $this->actingAs($this->superAdmin, 'api')
            ->post('/api/services', [
                'name' => 'HDR Photography',
                'category_id' => $this->category->id,
                'background_color' => '#ffffff',
                'border_color' => '#000000',
                'thumbnail' => $this->fakePngUpload('hdr.png'),
            ]);

        $response->assertStatus(201);

        $uuid = $response->json('data.uuid');
        $thumbnail = $response->json('data.thumbnail');
        $thumbnailUrl = $response->json('data.thumbnail_url');

        $this->assertNotEmpty($uuid);
        $this->assertNotEmpty($thumbnail);
        $this->assertNotEmpty($thumbnailUrl);

        Storage::disk('s3')->assertExists("services/{$uuid}/{$thumbnail}");
    }

    public function test_super_admin_can_replace_existing_service_thumbnail(): void
    {
        Storage::fake('s3');

        $uuid = (string) Str::uuid();
        $oldFilename = 'old-thumb.png';
        Storage::disk('s3')->put("services/{$uuid}/{$oldFilename}", 'old-bytes');

        $service = Service::create([
            'uuid' => $uuid,
            'name' => 'Drone Video',
            'category_id' => $this->category->id,
            'organization_id' => null,
            'thumbnail' => $oldFilename,
            'status' => true,
        ]);

        $response = $this->actingAs($this->superAdmin, 'api')
            ->post("/api/services/{$service->uuid}", [
                '_method' => 'PUT',
                'name' => 'Drone Video',
                'thumbnail' => $this->fakePngUpload('new-drone.png'),
            ]);

        $response->assertStatus(200);

        $newFilename = $response->json('data.thumbnail');
        $this->assertNotEmpty($newFilename);
        $this->assertNotSame($oldFilename, $newFilename);

        Storage::disk('s3')->assertMissing("services/{$uuid}/{$oldFilename}");
        Storage::disk('s3')->assertExists("services/{$uuid}/{$newFilename}");
    }

    public function test_org_admin_can_upload_thumbnail_with_org_override_option_uuids(): void
    {
        Storage::fake('s3');

        $service = Service::create([
            'uuid' => (string) Str::uuid(),
            'name' => 'Matterport 3D Tour',
            'category_id' => $this->category->id,
            'organization_id' => null,
            'status' => true,
        ]);

        $syntheticOptionUuid = (string) Str::uuid();

        $response = $this->actingAs($this->orgAdmin, 'api')
            ->post("/api/services/{$service->uuid}", [
                '_method' => 'PUT',
                'sync_product_options' => '1',
                'product_options' => [
                    [
                        'uuid' => $syntheticOptionUuid,
                        'title' => 'Org Custom Option',
                        'amount' => '199.00',
                    ],
                ],
                'thumbnail' => $this->fakePngUpload('org-thumb.png'),
            ]);

        $response->assertStatus(200);

        $thumbnail = $response->json('data.thumbnail');
        $this->assertNotEmpty($thumbnail);
        Storage::disk('s3')->assertExists("services/{$service->uuid}/{$thumbnail}");
    }

    public function test_svg_without_xml_header_can_be_uploaded_as_thumbnail(): void
    {
        Storage::fake('s3');

        $svgContent = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 24 24"><circle cx="12" cy="12" r="10"/></svg>';
        $svgFile = UploadedFile::fake()->createWithContent('icon.svg', $svgContent);

        $response = $this->actingAs($this->superAdmin, 'api')
            ->post('/api/services', [
                'name' => 'Floor Plan',
                'category_id' => $this->category->id,
                'thumbnail' => $svgFile,
            ]);

        $response->assertStatus(201);

        $uuid = $response->json('data.uuid');
        $thumbnail = $response->json('data.thumbnail');

        $this->assertStringEndsWith('.svg', $thumbnail);
        Storage::disk('s3')->assertExists("services/{$uuid}/{$thumbnail}");
    }

    public function test_invalid_non_image_file_returns_422_with_thumbnail_error(): void
    {
        Storage::fake('s3');

        $pdfFile = UploadedFile::fake()->create('document.pdf', 10, 'application/pdf');

        $response = $this->actingAs($this->superAdmin, 'api')
            ->post('/api/services', [
                'name' => 'Invalid Thumbnail Service',
                'category_id' => $this->category->id,
                'thumbnail' => $pdfFile,
            ]);

        $response->assertStatus(422)
            ->assertJsonStructure([
                'errors' => ['thumbnail'],
            ]);
    }
}
