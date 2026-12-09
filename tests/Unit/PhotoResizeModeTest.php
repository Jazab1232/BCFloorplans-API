<?php

namespace Tests\Unit;

use App\Services\ImageResizeService;
use App\Services\WatermarkService;
use Intervention\Image\Laravel\Facades\Image;
use Tests\TestCase;

class PhotoResizeModeTest extends TestCase
{
    protected ImageResizeService $resizer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->resizer = new ImageResizeService($this->createMock(WatermarkService::class));
    }

    public function test_center_crop_crops_landscape_to_exact_target_dimensions(): void
    {
        // 3:2 ratio (1200x800, proportional to 6000x4000) -> 4:3 target (400x300, proportional to 2048x1536)
        $image = Image::create(1200, 800);

        $result = $this->resizer->resizeToTarget($image, 400, 300, 'center_crop');

        $this->assertSame(400, $result->width());
        $this->assertSame(300, $result->height());
    }

    public function test_center_crop_does_not_upscale_smaller_image(): void
    {
        $image = Image::create(300, 200);

        $result = $this->resizer->resizeToTarget($image, 400, 300, 'center_crop');

        $this->assertLessThanOrEqual(300, $result->width());
        $this->assertLessThanOrEqual(200, $result->height());
    }

    public function test_moderate_crop_crops_standard_3_2_photo_to_exact_4_3(): void
    {
        // 3:2 -> 4:3 requires 11.1% crop (<= 25% threshold) -> exact 400x300
        $image = Image::create(1200, 800);

        $result = $this->resizer->resizeToTarget($image, 400, 300, 'moderate_crop');

        $this->assertSame(400, $result->width());
        $this->assertSame(300, $result->height());
    }

    public function test_moderate_crop_caps_crop_on_portrait_photo(): void
    {
        // Portrait 800x1200 into landscape 400x300 (>25% crop) -> crops 20% of height (800x960) then scales down to 250x300
        $image = Image::create(800, 1200);

        $result = $this->resizer->resizeToTarget($image, 400, 300, 'moderate_crop');

        $this->assertSame(250, $result->width());
        $this->assertSame(300, $result->height());
        $this->assertGreaterThan($result->width(), $result->height());
    }

    public function test_fit_preserves_full_aspect_ratio_without_cropping(): void
    {
        // 1200x800 (3:2) scaled to fit 400x300 -> 400x267
        $image = Image::create(1200, 800);

        $result = $this->resizer->resizeToTarget($image, 400, 300, 'fit');

        $this->assertSame(400, $result->width());
        $this->assertSame(267, $result->height());
    }
}
