<?php

namespace Tests\Unit;

use App\Services\ImageUploadService;
use Cloudinary\Api\ApiResponse;
use Cloudinary\Api\Upload\UploadApi;
use Cloudinary\Cloudinary;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

class ImageUploadServiceTest extends TestCase
{
    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    public function test_upload_avatar_calls_cloudinary_with_the_lens_avatars_folder(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $dummyResponse = [
            'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v1234/the-lens/staging/avatars/sample.jpg',
            'public_id' => 'the-lens/staging/avatars/sample',
            'url' => 'http://res.cloudinary.com/test-cloud/image/upload/v1234/the-lens/staging/avatars/sample.jpg',
        ];

        $apiResponse = new \Cloudinary\Api\ApiResponse($dummyResponse, []);

        $mockUploadApi->shouldReceive('upload')
            ->once()
            ->withArgs(function ($filePath, $params) {
                return !empty($filePath)
                    && isset($params['folder']) && $params['folder'] === 'the-lens/staging/avatars'
                    && isset($params['asset_folder']) && $params['asset_folder'] === 'the-lens/staging/avatars'
                    && isset($params['resource_type']) && $params['resource_type'] === 'image'
                    && isset($params['overwrite']) && $params['overwrite'] === true;
            })
            ->andReturn($apiResponse);

        $service = new ImageUploadService($mockCloudinary);

        $tempFile = tempnam(sys_get_temp_dir(), 'test_img_');
        file_put_contents($tempFile, 'fake-image-bytes');

        $result = $service->uploadAvatar($tempFile);

        $this->assertEquals('https://res.cloudinary.com/test-cloud/image/upload/v1234/the-lens/staging/avatars/sample.jpg', $result['secure_url']);
        $this->assertEquals('the-lens/staging/avatars/sample', $result['public_id']);
        $this->assertEquals('https://res.cloudinary.com/test-cloud/image/upload/v1234/the-lens/staging/avatars/sample.jpg', $result['url']);

        @unlink($tempFile);
    }

    public function test_base_folder_respects_config_and_falls_back_by_app_env(): void
    {
        config(['cloudinary.folder' => 'the-lens/prod']);
        $this->assertSame('the-lens/prod', ImageUploadService::getBaseFolder());
        $this->assertSame('the-lens/prod/avatars', ImageUploadService::resolveFolder('avatars'));
        $this->assertSame('the-lens/prod/photos', ImageUploadService::resolveFolder('photos'));
        $this->assertSame('the-lens/prod/cartoons', ImageUploadService::resolveFolder('cartoons'));
        $this->assertSame('the-lens/prod/photos', ImageUploadService::resolveFolder('the-lens/photos'));
        $this->assertSame('the-lens/prod/photos', ImageUploadService::resolveFolder('the-lens/prod/photos'));

        // Empty CLOUDINARY_FOLDER falls back to APP_ENV
        config(['cloudinary.folder' => '', 'app.env' => 'production']);
        $this->assertSame('the-lens/prod', ImageUploadService::getBaseFolder());
        $this->assertSame('the-lens/prod/cartoons', ImageUploadService::resolveFolder('cartoons'));

        config(['cloudinary.folder' => null, 'app.env' => 'staging']);
        $this->assertSame('the-lens/staging', ImageUploadService::getBaseFolder());
        $this->assertSame('the-lens/staging/photos', ImageUploadService::resolveFolder('photos'));

        config(['cloudinary.folder' => null, 'app.env' => 'local']);
        $this->assertSame('the-lens/staging', ImageUploadService::getBaseFolder());
    }

    public function test_upload_image_uses_production_nested_folder_when_configured(): void
    {
        config(['cloudinary.folder' => '', 'app.env' => 'production']);

        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $dummyResponse = [
            'secure_url' => 'https://res.cloudinary.com/test-cloud/image/upload/v5678/the-lens/prod/cartoons/editorial.png',
            'public_id' => 'the-lens/prod/cartoons/editorial',
            'url' => 'https://res.cloudinary.com/test-cloud/image/upload/v5678/the-lens/prod/cartoons/editorial.png',
        ];

        $mockUploadApi->shouldReceive('upload')
            ->once()
            ->withArgs(function ($filePath, $params) {
                return !empty($filePath)
                    && isset($params['folder']) && $params['folder'] === 'the-lens/prod/cartoons'
                    && isset($params['asset_folder']) && $params['asset_folder'] === 'the-lens/prod/cartoons';
            })
            ->andReturn(new \Cloudinary\Api\ApiResponse($dummyResponse, []));

        $service = new ImageUploadService($mockCloudinary);
        $tempFile = tempnam(sys_get_temp_dir(), 'test_cartoon_');
        file_put_contents($tempFile, 'fake-cartoon-bytes');

        $result = $service->uploadImage($tempFile, 'cartoons');

        $this->assertSame('the-lens/prod/cartoons/editorial', $result['public_id']);

        @unlink($tempFile);
    }

    public function test_delete_image_calls_destroy(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/avatars/sample', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        $service = new ImageUploadService($mockCloudinary);

        $deleted = $service->deleteImage('the-lens/avatars/sample');

        $this->assertTrue($deleted);
    }

    public function test_delete_image_extracts_public_id_from_fallback_url(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/avatars/legacy_pic', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        $service = new ImageUploadService($mockCloudinary);

        $deleted = $service->deleteImage(null, 'https://res.cloudinary.com/test-cloud/image/upload/v1234/the-lens/avatars/legacy_pic.jpg');

        $this->assertTrue($deleted);
    }

    public function test_delete_image_extracts_public_id_with_transformations(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/avatars/transformed_pic', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        $service = new ImageUploadService($mockCloudinary);

        $deleted = $service->deleteImage(null, 'https://res.cloudinary.com/test-cloud/image/upload/c_fill,w_300/v9876/the-lens/avatars/transformed_pic.png');

        $this->assertTrue($deleted);
    }

    public function test_delete_image_extracts_nested_staging_and_prod_public_ids(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->times(3)
            ->andReturn($mockUploadApi);

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/staging/photos/cover_01', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/prod/cartoons/editorial_2026', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        // No version segment + filename starting with 3 letters + underscore (img_01)
        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/prod/avatars/img_01', ['resource_type' => 'image'])
            ->andReturn(new \Cloudinary\Api\ApiResponse(['result' => 'ok'], []));

        $service = new ImageUploadService($mockCloudinary);

        $this->assertTrue($service->deleteImage(
            null,
            'https://res.cloudinary.com/zffuiegv/image/upload/v1712345678/the-lens/staging/photos/cover_01.jpg'
        ));
        $this->assertTrue($service->deleteImage(
            null,
            'https://res.cloudinary.com/zffuiegv/image/upload/w_800,c_limit,f_auto,q_auto/v1712345678/the-lens/prod/cartoons/editorial_2026.png'
        ));
        $this->assertTrue($service->deleteImage(
            null,
            'https://res.cloudinary.com/zffuiegv/image/upload/w_300,c_limit,f_auto,q_auto/the-lens/prod/avatars/img_01.webp'
        ));
    }

    public function test_delete_image_returns_false_for_non_cloudinary_fallback(): void
    {
        $mockCloudinary = Mockery::mock(Cloudinary::class);
        $mockCloudinary->shouldReceive('uploadApi')->never();

        $service = new ImageUploadService($mockCloudinary);

        $this->assertFalse($service->deleteImage(null, '/images/member-placeholder.svg'));
        $this->assertFalse($service->deleteImage(null, null));
    }

    public function test_delete_image_handles_exception_gracefully(): void
    {
        $mockUploadApi = Mockery::mock(UploadApi::class);
        $mockCloudinary = Mockery::mock(Cloudinary::class);

        $mockCloudinary->shouldReceive('uploadApi')
            ->once()
            ->andReturn($mockUploadApi);

        $mockUploadApi->shouldReceive('destroy')
            ->once()
            ->with('the-lens/avatars/fail_asset', ['resource_type' => 'image'])
            ->andThrow(new \Exception('Cloudinary network timeout'));

        $service = new ImageUploadService($mockCloudinary);

        $deleted = $service->deleteImage('the-lens/avatars/fail_asset');

        $this->assertFalse($deleted);
    }
}
