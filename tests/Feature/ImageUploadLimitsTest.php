<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\ImageUploadService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Mockery;
use Tests\TestCase;

class ImageUploadLimitsTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Mockery::close();
        parent::tearDown();
    }

    private function mockCloudinaryUploads(): void
    {
        $mock = Mockery::mock(ImageUploadService::class);
        $mock->shouldReceive('uploadAvatar')->andReturn([
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/the-lens/staging/avatars/test.webp',
            'public_id' => 'the-lens/staging/avatars/test',
            'url' => 'https://res.cloudinary.com/demo/image/upload/v1/the-lens/staging/avatars/test.webp',
        ]);
        $mock->shouldReceive('uploadImage')->andReturn([
            'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/the-lens/staging/photos/test.webp',
            'public_id' => 'the-lens/staging/photos/test',
            'url' => 'https://res.cloudinary.com/demo/image/upload/v1/the-lens/staging/photos/test.webp',
        ]);
        $mock->shouldReceive('deleteImage')->andReturn(true);

        $this->app->instance(ImageUploadService::class, $mock);
    }

    public function test_profile_avatar_and_update_info_accept_up_to_30mb_and_reject_over_30mb(): void
    {
        $this->mockCloudinaryUploads();

        $role = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $user = User::factory()->create([
            'role_id' => $role->id,
            'student_number' => '2026-10001-BN-0',
            'pup_webmail' => 'avatar.limit@iskolarngbayan.pup.edu.ph',
        ]);

        // 1. /api/profile/avatar accepts 29MB image
        $valid29Mb = UploadedFile::fake()->create('avatar-29mb.jpg', 29696, 'image/jpeg');
        $this->actingAs($user)->postJson('/api/profile/avatar', [
            'image' => $valid29Mb,
        ])->assertOk();

        // 2. /api/profile/avatar rejects 31MB image
        $over30Mb = UploadedFile::fake()->create('avatar-31mb.jpg', 31744, 'image/jpeg');
        $this->actingAs($user)->postJson('/api/profile/avatar', [
            'image' => $over30Mb,
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['image'])
            ->assertJsonPath('errors.image.0', 'The image must not exceed 30MB.');

        // 3. /api/profile/update-info accepts 29MB avatar
        $this->actingAs($user)->postJson('/api/profile/update-info', [
            'full_name' => $user->full_name,
            'student_number' => $user->student_number,
            'email' => $user->pup_webmail,
            'avatar' => UploadedFile::fake()->create('profile-29mb.png', 29696, 'image/png'),
        ])->assertOk();

        // 4. /api/profile/update-info rejects 31MB avatar
        $this->actingAs($user)->postJson('/api/profile/update-info', [
            'full_name' => $user->full_name,
            'student_number' => $user->student_number,
            'email' => $user->pup_webmail,
            'avatar' => UploadedFile::fake()->create('profile-31mb.png', 31744, 'image/png'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['avatar'])
            ->assertJsonPath('errors.avatar.0', 'The image must not exceed 30MB.');
    }

    public function test_article_cover_endpoints_accept_up_to_30mb_and_reject_over_30mb(): void
    {
        $this->mockCloudinaryUploads();

        $officerRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $stafferRole = Role::firstOrCreate(['role_name' => 'Staffer']);
        $category = Category::create(['name' => 'News', 'slug' => 'news']);

        $officer = User::factory()->create([
            'role_id' => $officerRole->id,
            'pup_webmail' => 'officer.cover@iskolarngbayan.pup.edu.ph',
        ]);
        $staffer = User::factory()->create([
            'role_id' => $stafferRole->id,
            'pup_webmail' => 'staffer.cover@iskolarngbayan.pup.edu.ph',
        ]);

        // 1. Officer write-article accepts 29MB cover & rejects 31MB cover
        $this->actingAs($officer)->postJson('/api/officer/write-article', [
            'title' => 'Officer 29MB Cover Test',
            'category_id' => $category->id,
            'excerpt' => 'Testing 29MB cover upload.',
            'content' => '<p>Body copy for cover limit verification.</p>',
            'status' => 'Draft',
            'cover_image' => UploadedFile::fake()->create('cover-29mb.jpg', 29696, 'image/jpeg'),
        ])->assertOk();

        $this->actingAs($officer)->postJson('/api/officer/write-article', [
            'title' => 'Officer 31MB Cover Test',
            'category_id' => $category->id,
            'excerpt' => 'Testing 31MB cover rejection.',
            'content' => '<p>Body copy for cover limit verification.</p>',
            'status' => 'Draft',
            'cover_image' => UploadedFile::fake()->create('cover-31mb.jpg', 31744, 'image/jpeg'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');

        // 2. Officer manage-articles update accepts 29MB cover & rejects 31MB cover
        $article = Article::where('title', 'Officer 29MB Cover Test')->firstOrFail();

        $this->actingAs($officer)->postJson("/api/officer/manage-articles/{$article->id}", [
            'title' => 'Officer Updated 29MB Cover',
            'cover_image' => UploadedFile::fake()->create('edit-29mb.webp', 29696, 'image/webp'),
        ])->assertOk();

        $this->actingAs($officer)->postJson("/api/officer/manage-articles/{$article->id}", [
            'title' => 'Officer Updated 31MB Cover',
            'cover_image' => UploadedFile::fake()->create('edit-31mb.webp', 31744, 'image/webp'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');

        // 3. Staffer submit-article accepts 29MB cover & rejects 31MB cover
        $this->actingAs($staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Staffer 29MB Cover Test',
            'category_id' => $category->id,
            'excerpt' => 'Testing 29MB staffer cover upload.',
            'content' => '<p>Body copy for staffer cover verification.</p>',
            'action' => 'draft',
            'cover_image' => UploadedFile::fake()->create('staffer-29mb.png', 29696, 'image/png'),
        ])->assertOk();

        $this->actingAs($staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Staffer 31MB Cover Test',
            'category_id' => $category->id,
            'excerpt' => 'Testing 31MB staffer cover rejection.',
            'content' => '<p>Body copy for staffer cover verification.</p>',
            'action' => 'draft',
            'cover_image' => UploadedFile::fake()->create('staffer-31mb.png', 31744, 'image/png'),
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');
    }
}
