<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class MediaWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $mediaTeamUser;
    protected User $photoHead;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $mediaRole = Role::firstOrCreate(['role_name' => 'Media Team']);
        $photoHeadRole = Role::firstOrCreate(['role_name' => 'Photojournalist Head']);

        $this->mediaTeamUser = User::create([
            'role_id' => $mediaRole->id,
            'full_name' => 'Shane Samson',
            'student_number' => '2024-88001-BN-0',
            'email' => 'shane@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->photoHead = User::create([
            'role_id' => $photoHeadRole->id,
            'full_name' => 'Gianne Sendon',
            'student_number' => '2024-88002-BN-0',
            'email' => 'gianne@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
    }

    public function test_media_team_can_submit_photo_and_see_in_recent_media(): void
    {
        Storage::fake('public');
        $fakeFile = UploadedFile::fake()->create('campus_event.jpg', 150, 'image/jpeg');

        // Submit photo as Media Team member
        $submitResponse = $this->actingAs($this->mediaTeamUser)
            ->postJson('/api/media/submit-media', [
                'media_file' => $fakeFile,
                'title' => 'Campus Lantern Festival 2026',
                'type' => 'photo',
            ]);

        $submitResponse->assertStatus(200);
        $submitResponse->assertJson(['success' => true]);

        $this->assertDatabaseHas('article_images', [
            'uploader_id' => $this->mediaTeamUser->id,
            'title' => 'Campus Lantern Festival 2026',
            'image_type' => 'photo',
            'status' => 'pending_head',
        ]);

        // Access dashboard as Media Team member
        $dashboardResponse = $this->actingAs($this->mediaTeamUser)
            ->getJson('/api/media/dashboard');

        $dashboardResponse->assertStatus(200);
        $dashboardResponse->assertJsonStructure([
            'success',
            'metrics' => [
                'published',
                'pending',
                'revision',
                'published_articles',
                'library',
            ],
            'mediaItems',
            'isSectionHead',
        ]);

        $data = $dashboardResponse->json();
        $this->assertFalse($data['isSectionHead']);
        $this->assertEquals(1, $data['metrics']['pending']);
        $this->assertNotEmpty($data['mediaItems']);
        $this->assertEquals('Campus Lantern Festival 2026', $data['mediaItems'][0]['title']);
    }

    public function test_photojournalist_head_dashboard_handles_pending_and_own_media(): void
    {
        Storage::fake('public');

        // Contributor submits a photo
        ArticleImage::create([
            'uploader_id' => $this->mediaTeamUser->id,
            'title' => 'Basketball Championship',
            'image_type' => 'photo',
            'status' => 'pending_head',
            'file_url' => 'https://res.cloudinary.com/demo/image/upload/sample.jpg',
        ]);

        // Head views dashboard and sees pending verification item
        $headResponse = $this->actingAs($this->photoHead)
            ->getJson('/api/media/dashboard');

        $headResponse->assertStatus(200);
        $data = $headResponse->json();
        $this->assertTrue($data['isSectionHead']);
        $this->assertEquals(1, $data['metrics']['pending']);
        $this->assertCount(1, $data['mediaItems']);
        $this->assertEquals('Basketball Championship', $data['mediaItems'][0]['title']);
    }

    public function test_media_team_can_resubmit_photo_returned_for_revision(): void
    {
        Storage::fake('public');

        $photo = ArticleImage::create([
            'uploader_id' => $this->mediaTeamUser->id,
            'title' => 'Original Photo Title',
            'image_type' => 'photo',
            'status' => 'revision',
            'remarks' => 'Please adjust contrast and crop tighter.',
            'file_url' => 'https://res.cloudinary.com/demo/image/upload/sample.jpg',
        ]);

        $replacementFile = UploadedFile::fake()->create('revised_photo.jpg', 200, 'image/jpeg');

        $resubmitResponse = $this->actingAs($this->mediaTeamUser)
            ->postJson("/api/media/{$photo->id}/resubmit", [
                'media_file' => $replacementFile,
                'title' => 'Revised Photo Title',
            ]);

        $resubmitResponse->assertStatus(200);
        $resubmitResponse->assertJson(['success' => true]);

        $photo->refresh();
        $this->assertEquals('Revised Photo Title', $photo->title);
        $this->assertEquals('pending', $photo->status);
        $this->assertNull($photo->remarks);
    }

    public function test_media_roles_opinion_submissions_route_to_eic_review(): void
    {
        $opinionCat = Category::firstOrCreate(['name' => 'Opinion', 'slug' => 'opinion']);
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'Elena EIC',
            'student_number' => '2024-88009-BN-0',
            'email' => 'elena-eic@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        // Media Team member submits Opinion article
        $mediaRes = $this->actingAs($this->mediaTeamUser)->postJson('/api/media/submit-article', [
            'title' => 'Media Team Opinion Essay',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Audio-visual storytelling matters.',
            'content' => '<p>Podcast and broadcast voices elevate student journalism.</p>',
            'status' => 'Pending Review',
        ]);
        $mediaRes->assertOk();
        $mediaArticleId = $mediaRes->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($mediaArticleId)->status);

        // Photojournalist Head submits Opinion article
        $headRes = $this->actingAs($this->photoHead)->postJson('/api/media/submit-article', [
            'title' => 'Photojournalist Head Opinion Column',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Framing campus events with integrity.',
            'content' => '<p>Every photograph carries editorial responsibility.</p>',
            'status' => 'Pending Review',
        ]);
        $headRes->assertOk();
        $headArticleId = $headRes->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($headArticleId)->status);

        // EIC sees both Opinion submissions in Review Articles queue
        $eicQueue = collect($this->actingAs($eic)->getJson('/api/eic/review-articles')->assertOk()->json('pendingArticles'));
        $this->assertTrue($eicQueue->contains('id', $mediaArticleId));
        $this->assertTrue($eicQueue->contains('id', $headArticleId));
    }

    public function test_media_photo_routes_to_mpc_first_then_eic_aeic_then_mpc_for_publishing(): void
    {
        Storage::fake('public');

        $mpcRole = Role::firstOrCreate(['role_name' => 'Media and Public Communications Head']);
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $aeicRole = Role::firstOrCreate(['role_name' => 'Associate Editor-in-Chief']);

        $mpcUser = User::create([
            'role_id' => $mpcRole->id,
            'full_name' => 'Marcus MPC',
            'student_number' => '2024-88010-BN-0',
            'email' => 'marcus-mpc@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'Elena EIC',
            'student_number' => '2024-88011-BN-0',
            'email' => 'elena-photo@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $aeic = User::create([
            'role_id' => $aeicRole->id,
            'full_name' => 'Aria AEIC',
            'student_number' => '2024-88012-BN-0',
            'email' => 'aria-photo@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        // 1. Media Team submits photo -> pending_head -> ONLY M&PC sees it, NOT EIC/AEIC, NOT in covers library yet
        $photoFile = UploadedFile::fake()->create('campus_convocation.jpg', 150, 'image/jpeg');
        $submitRes = $this->actingAs($this->mediaTeamUser)->postJson('/api/media/submit-media', [
            'media_file' => $photoFile,
            'title' => 'Convocation Coverage Photo',
            'type' => 'photo',
        ]);
        $submitRes->assertOk();
        $photoId = $submitRes->json('media.id');
        $this->assertEquals('pending_head', ArticleImage::findOrFail($photoId)->status);

        $mpcDeskBefore = collect($this->actingAs($mpcUser)->getJson('/api/mpc/media-desk')->assertOk()->json('coverList'));
        $this->assertTrue($mpcDeskBefore->contains('id', (string) $photoId));

        $eicDeskBefore = collect($this->actingAs($eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($eicDeskBefore->contains('id', (string) $photoId));

        $aeicDeskBefore = collect($this->actingAs($aeic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($aeicDeskBefore->contains('id', (string) $photoId));

        // EIC cannot prematurely approve before M&PC endorses
        $this->actingAs($eic)->postJson("/api/eic/media/{$photoId}/approve")->assertStatus(422);

        // 2. M&PC endorses photo -> pending_eic -> leaves M&PC desk and enters EIC/AEIC desk
        $this->actingAs($mpcUser)->postJson("/api/mpc/media/{$photoId}/endorse")->assertOk();
        $this->assertEquals('pending_eic', ArticleImage::findOrFail($photoId)->status);

        $mpcDeskAfter = collect($this->actingAs($mpcUser)->getJson('/api/mpc/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($mpcDeskAfter->contains('id', (string) $photoId));

        $eicDeskAfter = collect($this->actingAs($eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertTrue($eicDeskAfter->contains('id', (string) $photoId));

        $aeicDeskAfter = collect($this->actingAs($aeic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertTrue($aeicDeskAfter->contains('id', (string) $photoId));

        // 3. AEIC/EIC approves photo -> approved -> enters M&PC Approved Covers Library for publishing
        $this->actingAs($aeic)->postJson("/api/eic/media/{$photoId}/approve")->assertOk();
        $this->assertEquals('approved', ArticleImage::findOrFail($photoId)->status);

        $mpcCovers = collect($this->actingAs($mpcUser)->getJson('/api/mpc/publish-article')->assertOk()->json('approvedCovers'));
        $this->assertTrue($mpcCovers->contains('id', (string) $photoId));

        // 4. M&PC attaches it to an EIC-approved article and publishes
        $cat = Category::firstOrCreate(['name' => 'News', 'slug' => 'news']);
        $article = Article::create([
            'user_id' => $mpcUser->id,
            'category_id' => $cat->id,
            'title' => 'Convocation News Feature',
            'content' => '<p>Campus convocation highlights.</p>',
            'status' => 'Approved',
        ]);
        $this->actingAs($mpcUser)->postJson("/api/mpc/articles/{$article->id}/publish", [
            'cover_id' => $photoId,
        ])->assertOk();
        $this->assertEquals('Published', $article->fresh()->status);
        $this->assertTrue(ArticleImage::findOrFail($photoId)->is_cover);
    }

    public function test_photojournalist_head_routes_to_media_portal_follows_mpc_photo_flow_and_cannot_review_articles(): void
    {
        Storage::fake('public');

        // 1. AuthController resolves Photojournalist Head to the 'media' portal (with Submit Photo / Manage Media, no Review Article)
        $portal = (new \App\Http\Controllers\AuthController())->resolvePortal($this->photoHead);
        $this->assertEquals('media', $portal);

        // 2. Photojournalist Head cannot access section-head article review endpoints
        $this->actingAs($this->photoHead)->getJson('/api/section-head/review-articles')->assertStatus(403);

        // 3. Photojournalist Head submitting a photo routes to M&PC first ('pending_head'), NOT directly to EIC
        $photoFile = UploadedFile::fake()->create('photo_head_shot.jpg', 140, 'image/jpeg');
        $submitRes = $this->actingAs($this->photoHead)->postJson('/api/media/submit-media', [
            'media_file' => $photoFile,
            'title' => 'Photo Head Capture',
            'type' => 'photo',
        ])->assertOk();
        $photoId = $submitRes->json('media.id');
        $this->assertEquals('pending_head', ArticleImage::findOrFail($photoId)->status);

        // Returning & resubmitting still goes back through M&PC first ('pending')
        $mpcRole = Role::firstOrCreate(['role_name' => 'Media and Public Communications Head']);
        $mpcUser = User::create([
            'role_id' => $mpcRole->id,
            'full_name' => 'MPC Head Test',
            'student_number' => '2024-88019-BN-0',
            'email' => 'mpc-head-test@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $this->actingAs($mpcUser)->postJson("/api/mpc/media/{$photoId}/revision", [
            'remarks' => 'Crop tighter.',
        ])->assertOk();
        $this->actingAs($this->photoHead)->postJson("/api/media/{$photoId}/resubmit", [
            'title' => 'Photo Head Capture v2',
        ])->assertOk();
        $this->assertEquals('pending', ArticleImage::findOrFail($photoId)->status);

        // 4. M&PC endorses -> EIC returns backwards to M&PC ('revision_head') -> M&PC returns to Photojournalist Head ('revision')
        $eic = User::create([
            'role_id' => Role::firstOrCreate(['role_name' => 'Editor-in-Chief'])->id,
            'full_name' => 'EIC Photo Test',
            'student_number' => '2024-88020-BN-0',
            'email' => 'eic-photo-back@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $this->actingAs($mpcUser)->postJson("/api/mpc/media/{$photoId}/endorse")->assertOk();
        $this->assertEquals('pending_eic', ArticleImage::findOrFail($photoId)->status);

        $this->actingAs($eic)->postJson("/api/eic/media/{$photoId}/revision", [
            'remarks' => 'Adjust white balance.',
        ])->assertOk();
        $this->assertEquals('revision_head', ArticleImage::findOrFail($photoId)->status);

        $mpcRevDesk = collect($this->actingAs($mpcUser)->getJson('/api/mpc/media-desk')->assertOk()->json('coverList'));
        $this->assertTrue($mpcRevDesk->contains('id', (string) $photoId));
        $eicRevDesk = collect($this->actingAs($eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($eicRevDesk->contains('id', (string) $photoId));

        $this->actingAs($mpcUser)->postJson("/api/mpc/media/{$photoId}/revision", [
            'remarks' => 'Adjust lighting per EIC.',
        ])->assertOk();
        $this->assertEquals('revision', ArticleImage::findOrFail($photoId)->status);
    }
}
