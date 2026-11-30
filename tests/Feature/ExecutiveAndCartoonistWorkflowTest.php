<?php

namespace Tests\Feature;

use App\Http\Controllers\AuthController;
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

class ExecutiveAndCartoonistWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $president;
    protected User $treasurer;
    protected User $eic;
    protected User $mpcHead;
    protected User $cartoonistHead;
    protected User $staffCartoonist;
    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);

        $presRole = Role::firstOrCreate(['role_name' => 'President']);
        $treasRole = Role::firstOrCreate(['role_name' => 'Treasurer']);
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $mpcRole = Role::firstOrCreate(['role_name' => 'Media and Public Communications Head']);
        $cartHeadRole = Role::firstOrCreate(['role_name' => 'Cartoonist Head']);
        $cartRole = Role::firstOrCreate(['role_name' => 'Cartoonist']);

        $this->president = User::create([
            'role_id' => $presRole->id,
            'full_name' => 'Patty President',
            'student_number' => '2024-99001-BN-0',
            'email' => 'patty@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->treasurer = User::create([
            'role_id' => $treasRole->id,
            'full_name' => 'Trevor Treasurer',
            'student_number' => '2024-99002-BN-0',
            'email' => 'trevor@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'Elena EIC',
            'student_number' => '2024-99003-BN-0',
            'email' => 'elena@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->mpcHead = User::create([
            'role_id' => $mpcRole->id,
            'full_name' => 'Marcus MPC',
            'student_number' => '2024-99004-BN-0',
            'email' => 'marcus@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->cartoonistHead = User::create([
            'role_id' => $cartHeadRole->id,
            'full_name' => 'Carl Cartoonist Head',
            'student_number' => '2024-99005-BN-0',
            'email' => 'carl@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->staffCartoonist = User::create([
            'role_id' => $cartRole->id,
            'full_name' => 'Sam Cartoonist',
            'student_number' => '2024-99006-BN-0',
            'email' => 'sam@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->category = Category::firstOrCreate(
            ['name' => 'News'],
            ['slug' => 'news']
        );
    }

    public function test_executive_submitting_non_opinion_article_routes_to_section_head_first_and_opinion_to_eic()
    {
        $response = $this->actingAs($this->treasurer)->postJson('/api/executive/submit-article', [
            'title' => 'Fiscal Transparency Report 2026',
            'category_id' => $this->category->id,
            'excerpt' => 'Annual financial allocation overview for student publication operations.',
            'content' => '<p>Detailed breakdown of expenditures and publication allocations.</p>',
            'status' => 'Pending Review',
        ]);

        $response->assertStatus(201)
            ->assertJson([
                'success' => true,
                'message' => 'Article submitted and forwarded to Section Head for review.',
            ]);

        $this->assertDatabaseHas('articles', [
            'title' => 'Fiscal Transparency Report 2026',
            'user_id' => $this->treasurer->id,
            'status' => 'Pending Head Review',
        ]);

        $opinionCat = Category::firstOrCreate(['name' => 'Opinion', 'slug' => 'opinion']);
        $opinionRes = $this->actingAs($this->president)->postJson('/api/executive/submit-article', [
            'title' => 'President Opinion Column',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Opinion excerpt.',
            'content' => '<p>Opinion body content.</p>',
            'status' => 'Pending Review',
        ]);
        $opinionRes->assertStatus(201);
        $this->assertDatabaseHas('articles', [
            'title' => 'President Opinion Column',
            'user_id' => $this->president->id,
            'status' => 'Pending EIC Review',
        ]);
    }

    public function test_eic_sees_section_head_endorsed_executive_submission_and_can_approve_it_for_mpc()
    {
        $newsHead = User::create([
            'role_id' => Role::firstOrCreate(['role_name' => 'News Head'])->id,
            'full_name' => 'Ned News Head',
            'student_number' => '2024-99008-BN-0',
            'email' => 'ned-endorse@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $article = Article::create([
            'user_id' => $this->treasurer->id,
            'category_id' => $this->category->id,
            'title' => 'Executive Budget Analysis',
            'excerpt' => 'Analysis of allocations',
            'content' => '<p>Executive budget details</p>',
            'status' => 'Pending Head Review',
            'views' => 0,
            'shares' => 0,
        ]);

        // News Head endorses -> becomes Pending EIC Review
        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$article->id}/approve")->assertOk();
        $this->assertEquals('Pending EIC Review', $article->fresh()->status);

        // EIC sees it in review queue with News Head endorser
        $reviewRes = $this->actingAs($this->eic)->getJson('/api/eic/review-articles');
        $reviewRes->assertOk();
        $articles = collect($reviewRes->json('pendingArticles'));
        $found = $articles->firstWhere('id', $article->id);
        $this->assertNotNull($found, 'EIC review queue must contain endorsed executive article.');
        $this->assertStringContainsString('News Head', $found['endorsedBy']);

        // EIC approves it -> becomes Approved for MPC
        $approveRes = $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$article->id}/approve");
        $approveRes->assertOk();
        $this->assertEquals('Approved', $article->fresh()->status);

        // MPC sees it in publish queue and can publish it
        $mpcRes = $this->actingAs($this->mpcHead)->getJson('/api/mpc/publish-article');
        $mpcRes->assertOk();
        $mpcArticles = collect($mpcRes->json('articles'));
        $this->assertTrue($mpcArticles->contains('id', $article->id), 'MPC publish queue must contain EIC-approved executive article.');

        ArticleImage::create([
            'article_id' => $article->id,
            'uploader_id' => $this->mpcHead->id,
            'image_type' => 'photo',
            'is_cover' => true,
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/exec-cover.jpg',
            'title' => 'Executive Cover',
            'status' => 'approved',
        ]);

        $publishRes = $this->actingAs($this->mpcHead)->postJson("/api/mpc/articles/{$article->id}/publish");
        $publishRes->assertOk();
        $this->assertEquals('Published', $article->fresh()->status);
    }

    public function test_eic_returning_non_opinion_executive_article_routes_backwards_to_head_revision_then_writer_revision()
    {
        $newsHead = User::create([
            'role_id' => Role::firstOrCreate(['role_name' => 'News Head'])->id,
            'full_name' => 'Ned News Head',
            'student_number' => '2024-99009-BN-0',
            'email' => 'ned-rev@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $article = Article::create([
            'user_id' => $this->treasurer->id,
            'category_id' => $this->category->id,
            'title' => 'Executive Draft With Edits Needed',
            'excerpt' => 'Needs revision',
            'content' => '<p>Needs revision</p>',
            'status' => 'Pending EIC Review',
            'views' => 0,
            'shares' => 0,
        ]);

        $returnRes = $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$article->id}/revision", [
            'remarks' => 'Please provide more specific budget breakdowns.',
        ]);

        $returnRes->assertOk();
        $fresh = $article->fresh();
        $this->assertEquals('For Head Revision', $fresh->status, 'Returned non-Opinion executive article must go to section head revision first.');
        $this->assertEquals('Please provide more specific budget breakdowns.', $fresh->remarks);

        // Section Head then returns it to the executive author ('For Writer Revision')
        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$article->id}/revision", [
            'remarks' => 'Add annex data.',
        ])->assertOk();
        $this->assertEquals('For Writer Revision', $article->fresh()->status);
    }

    public function test_cartoonist_head_resolves_to_cartoonist_portal_not_section_head()
    {
        $authController = new AuthController();
        $portal = $authController->resolvePortal($this->cartoonistHead);
        $this->assertEquals('cartoonist', $portal, 'Cartoonist Head must resolve to cartoonist portal, not section-head.');

        $staffPortal = $authController->resolvePortal($this->staffCartoonist);
        $this->assertEquals('cartoonist', $staffPortal);
    }

    public function test_cartoonist_head_can_access_cartoon_desk_and_endorse_cartoons()
    {
        $cartoon = ArticleImage::create([
            'uploader_id' => $this->staffCartoonist->id,
            'image_type' => 'cartoon',
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/test-cartoon.png',
            'title' => 'Editorial Cartoon 1',
            'status' => 'pending_head',
        ]);

        // Cartoonist Head accesses cartoon desk
        $deskRes = $this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/cartoon-desk');
        $deskRes->assertOk();
        $pending = collect($deskRes->json('pendingCartoons'));
        $this->assertTrue($pending->contains('id', $cartoon->id));

        // Cartoonist Head endorses cartoon to EIC
        $endorseRes = $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoon->id}/endorse");
        $endorseRes->assertOk();
        $this->assertEquals('pending_eic', $cartoon->fresh()->status);
    }

    public function test_cartoonist_head_can_return_cartoon_for_revision_with_mandatory_remarks()
    {
        $cartoon = ArticleImage::create([
            'uploader_id' => $this->staffCartoonist->id,
            'image_type' => 'cartoon',
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/test-cartoon-2.png',
            'title' => 'Editorial Cartoon 2',
            'status' => 'pending_head',
        ]);

        // Remarks validation
        $invalidRes = $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoon->id}/revision", []);
        $invalidRes->assertStatus(422);

        // Valid return with remarks
        $returnRes = $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoon->id}/revision", [
            'remarks' => 'Please adjust linework contrast for print publication.',
        ]);
        $returnRes->assertOk();
        $fresh = $cartoon->fresh();
        $this->assertEquals('revision', $fresh->status);
        $this->assertEquals('Please adjust linework contrast for print publication.', $fresh->remarks);
    }

    public function test_manage_my_cartoons_scopes_only_to_owner_submissions(): void
    {
        // Cartoon created by Staff Cartoonist
        $staffCartoon = ArticleImage::create([
            'uploader_id' => $this->staffCartoonist->id,
            'image_type' => 'cartoon',
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/staff-cartoon.png',
            'title' => 'Staff Artwork',
            'status' => 'pending_head',
        ]);

        // Cartoon created by Cartoonist Head
        $headCartoon = ArticleImage::create([
            'uploader_id' => $this->cartoonistHead->id,
            'image_type' => 'cartoon',
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/head-cartoon.png',
            'title' => 'Head Artwork',
            'status' => 'pending_head',
        ]);

        // Head accesses Manage My Cartoons: must ONLY see headCartoon
        $headRes = $this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/manage-cartoons');
        $headRes->assertOk();
        $headItems = collect($headRes->json('cartoons'));
        $this->assertTrue($headItems->contains('id', $headCartoon->id));
        $this->assertFalse($headItems->contains('id', $staffCartoon->id));

        // Staff accesses Manage My Cartoons: must ONLY see staffCartoon
        $staffRes = $this->actingAs($this->staffCartoonist)->getJson('/api/cartoonist/manage-cartoons');
        $staffRes->assertOk();
        $staffItems = collect($staffRes->json('cartoons'));
        $this->assertTrue($staffItems->contains('id', $staffCartoon->id));
        $this->assertFalse($staffItems->contains('id', $headCartoon->id));
    }

    public function test_cartoonist_head_dashboard_returns_4_metrics_and_top_5_pending_cartoons(): void
    {
        for ($i = 1; $i <= 7; $i++) {
            ArticleImage::create([
                'uploader_id' => $this->staffCartoonist->id,
                'image_type' => 'cartoon',
                'file_url' => "https://res.cloudinary.com/the-lens/image/upload/v1/cartoon-{$i}.png",
                'title' => "Cartoon {$i}",
                'status' => 'pending_head',
            ]);
        }

        ArticleImage::create([
            'uploader_id' => $this->staffCartoonist->id,
            'image_type' => 'cartoon',
            'file_url' => "https://res.cloudinary.com/the-lens/image/upload/v1/cartoon-rev.png",
            'title' => "Cartoon Revision",
            'status' => 'revision',
        ]);

        $res = $this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/dashboard');
        $res->assertOk();
        $metrics = $res->json('metrics');
        $this->assertArrayHasKey('published', $metrics);
        $this->assertArrayHasKey('pending', $metrics);
        $this->assertArrayHasKey('revision', $metrics);
        $this->assertArrayHasKey('library', $metrics);
        $this->assertEquals(7, $metrics['pending']);
        $this->assertEquals(1, $metrics['revision']);

        $cartoons = $res->json('cartoons');
        $this->assertCount(5, $cartoons);
    }

    public function test_cartoonist_submitting_cartoon_persists_custom_title_for_display(): void
    {
        Storage::fake('public');
        $file = UploadedFile::fake()->create('campus_sketch.png', 100, 'image/png');

        $res = $this->actingAs($this->staffCartoonist)->post('/api/cartoonist/submit-cartoon', [
            'cartoon_file' => $file,
            'title' => 'Campus Strike Editorial',
        ], ['Accept' => 'application/json']);

        $res->assertOk();

        $saved = ArticleImage::where('uploader_id', $this->staffCartoonist->id)
            ->where('title', 'Campus Strike Editorial')
            ->first();

        $this->assertNotNull($saved);
        $this->assertEquals('Campus Strike Editorial', $saved->title);
        $this->assertEquals('cartoon', $saved->image_type);
    }

    public function test_cartoonist_can_resubmit_cartoon_returned_for_revision(): void
    {
        Storage::fake('public');

        $cartoon = ArticleImage::create([
            'uploader_id' => $this->staffCartoonist->id,
            'image_type' => 'cartoon',
            'file_url' => 'https://res.cloudinary.com/the-lens/image/upload/v1/old-sketch.png',
            'title' => 'Old Sketch Title',
            'status' => 'revision',
            'remarks' => 'Please redo linework and add colors.',
        ]);

        $replacementFile = UploadedFile::fake()->create('revised_sketch.png', 150, 'image/png');

        $res = $this->actingAs($this->staffCartoonist)->postJson("/api/cartoonist/cartoons/{$cartoon->id}/resubmit", [
            'cartoon_file' => $replacementFile,
            'title' => 'Final Revised Cartoon',
        ]);

        $res->assertOk();
        $res->assertJson(['success' => true]);

        $fresh = $cartoon->fresh();
        $this->assertEquals('Final Revised Cartoon', $fresh->title);
        $this->assertEquals('pending', $fresh->status);
        $this->assertNull($fresh->remarks);
    }

    public function test_cartoonist_cartoonist_head_and_mpc_opinion_submissions_route_to_eic_and_aeic(): void
    {
        $opinionCat = Category::firstOrCreate(['name' => 'Opinion', 'slug' => 'opinion']);
        $newsCat = Category::firstOrCreate(['name' => 'News', 'slug' => 'news']);
        $aeicRole = Role::firstOrCreate(['role_name' => 'Associate Editor-in-Chief']);
        $aeic = User::create([
            'role_id' => $aeicRole->id,
            'full_name' => 'Aria AEIC',
            'student_number' => '2024-99007-BN-0',
            'email' => 'aria-aeic@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        // 1. Staff Cartoonist submits Opinion -> routes directly to Pending EIC Review
        $resStaff = $this->actingAs($this->staffCartoonist)->postJson('/api/cartoonist/submit-article', [
            'title' => 'Cartoonist Editorial Opinion',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Sketching truth to campus power.',
            'content' => '<p>Campus editorial satire matters.</p>',
            'status' => 'Pending Review',
        ]);
        $resStaff->assertOk();
        $staffArticleId = $resStaff->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($staffArticleId)->status);

        // 2. Cartoonist Head submits Opinion -> routes directly to Pending EIC Review
        $resHead = $this->actingAs($this->cartoonistHead)->postJson('/api/cartoonist/submit-article', [
            'title' => 'Cartoonist Head Opinion Column',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Visual commentary from the desk.',
            'content' => '<p>Visual journalism stands on facts.</p>',
            'status' => 'Pending Review',
        ]);
        $resHead->assertOk();
        $headArticleId = $resHead->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($headArticleId)->status);

        // 3. M&PC Head submits Opinion -> routes directly to Pending EIC Review
        $resMpc = $this->actingAs($this->mpcHead)->postJson('/api/mpc/submit-article', [
            'title' => 'MPC Opinion Dispatch',
            'category_id' => $opinionCat->id,
            'content' => '<p>Public communications reflection.</p>',
            'status' => 'Pending Review',
        ]);
        $resMpc->assertOk();
        $mpcArticleId = $resMpc->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($mpcArticleId)->status);

        // 4. Non-Opinion (News) by Cartoonist remains Pending Review for Section Head
        $resNews = $this->actingAs($this->staffCartoonist)->postJson('/api/cartoonist/submit-article', [
            'title' => 'Cartoonist News Note',
            'category_id' => $newsCat->id,
            'excerpt' => 'News note excerpt.',
            'content' => '<p>News note body.</p>',
            'status' => 'Pending Review',
        ]);
        $resNews->assertOk();
        $this->assertEquals('Pending Review', Article::findOrFail($resNews->json('article.id'))->status);

        // 5. EIC and AEIC both see all three Opinion articles in their review queue
        $eicQueue = collect($this->actingAs($this->eic)->getJson('/api/eic/review-articles')->assertOk()->json('pendingArticles'));
        $this->assertTrue($eicQueue->contains('id', $staffArticleId));
        $this->assertTrue($eicQueue->contains('id', $headArticleId));
        $this->assertTrue($eicQueue->contains('id', $mpcArticleId));

        $aeicQueue = collect($this->actingAs($aeic)->getJson('/api/eic/review-articles')->assertOk()->json('pendingArticles'));
        $this->assertTrue($aeicQueue->contains('id', $staffArticleId));
        $this->assertTrue($aeicQueue->contains('id', $headArticleId));
        $this->assertTrue($aeicQueue->contains('id', $mpcArticleId));
    }

    public function test_staff_cartoon_goes_to_cartoonist_head_first_before_eic_media_desk(): void
    {
        Storage::fake('public');
        $cartoonFile = UploadedFile::fake()->create('campus_cartoon.png', 120, 'image/png');

        // 1. Staff Cartoonist submits cartoon -> pending_head (Cartoon Desk ONLY, not EIC Media Desk)
        $submitRes = $this->actingAs($this->staffCartoonist)->postJson('/api/cartoonist/submit-cartoon', [
            'cartoon_file' => $cartoonFile,
            'title' => 'Staff Two-Stage Cartoon',
        ]);
        $submitRes->assertOk();
        $cartoonId = $submitRes->json('cartoon.id');
        $this->assertEquals('pending_head', ArticleImage::findOrFail($cartoonId)->status);

        $headDesk = collect($this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/cartoon-desk')->assertOk()->json('pendingCartoons'));
        $this->assertTrue($headDesk->contains('id', (string) $cartoonId));

        $eicDeskBefore = collect($this->actingAs($this->eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($eicDeskBefore->contains('id', (string) $cartoonId));

        // EIC cannot prematurely approve before Cartoonist Head endorses
        $this->actingAs($this->eic)->postJson("/api/eic/media/{$cartoonId}/approve")->assertStatus(422);

        // 2. Cartoonist Head endorses -> pending_eic -> leaves Cartoon Desk and enters EIC Media Desk
        $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoonId}/endorse")->assertOk();
        $this->assertEquals('pending_eic', ArticleImage::findOrFail($cartoonId)->status);

        $headDeskAfter = collect($this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/cartoon-desk')->assertOk()->json('pendingCartoons'));
        $this->assertFalse($headDeskAfter->contains('id', (string) $cartoonId));

        $eicDeskAfter = collect($this->actingAs($this->eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertTrue($eicDeskAfter->contains('id', (string) $cartoonId));

        // 3. EIC can return to Cartoonist Head first (backwards), Cartoonist Head returns to Cartoonist, Cartoonist resubmits -> Cartoonist Head -> EIC -> approve
        $this->actingAs($this->eic)->postJson("/api/eic/media/{$cartoonId}/revision", [
            'remarks' => 'Needs clearer lettering.',
        ])->assertOk();
        $this->assertEquals('revision_head', ArticleImage::findOrFail($cartoonId)->status);

        $headRevDesk = collect($this->actingAs($this->cartoonistHead)->getJson('/api/cartoonist/cartoon-desk')->assertOk()->json('pendingCartoons'));
        $this->assertTrue($headRevDesk->contains('id', (string) $cartoonId));
        $eicRevDesk = collect($this->actingAs($this->eic)->getJson('/api/eic/media-desk')->assertOk()->json('coverList'));
        $this->assertFalse($eicRevDesk->contains('id', (string) $cartoonId));

        // Cartoonist Head returns to staff Cartoonist ('revision')
        $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoonId}/revision", [
            'remarks' => 'Fix dialogue font.',
        ])->assertOk();
        $this->assertEquals('revision', ArticleImage::findOrFail($cartoonId)->status);

        // Staff Cartoonist resubmits -> goes back to Cartoonist Head ('pending'), NOT straight to EIC
        $this->actingAs($this->staffCartoonist)->postJson("/api/cartoonist/cartoons/{$cartoonId}/resubmit", [
            'title' => 'Staff Two-Stage Cartoon v2',
        ])->assertOk();
        $this->assertEquals('pending', ArticleImage::findOrFail($cartoonId)->status);

        // Cartoonist Head endorses -> EIC approves
        $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$cartoonId}/endorse")->assertOk();
        $this->actingAs($this->eic)->postJson("/api/eic/media/{$cartoonId}/approve")->assertOk();
        $this->assertEquals('approved', ArticleImage::findOrFail($cartoonId)->status);
    }

    public function test_president_non_opinion_goes_via_section_head_and_self_approval_blocked_everywhere(): void
    {
        $newsCat = Category::firstOrCreate(['name' => 'News', 'slug' => 'news']);
        $opinionCat = Category::firstOrCreate(['name' => 'Opinion', 'slug' => 'opinion']);
        $newsHeadRole = Role::firstOrCreate(['role_name' => 'News Head']);
        $aeicRole = Role::firstOrCreate(['role_name' => 'Associate Editor-in-Chief']);

        $newsHead = User::create([
            'role_id' => $newsHeadRole->id,
            'full_name' => 'Ned News Head',
            'student_number' => '2024-99010-BN-0',
            'email' => 'ned-head@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $aeic = User::create([
            'role_id' => $aeicRole->id,
            'full_name' => 'Aria AEIC',
            'student_number' => '2024-99011-BN-0',
            'email' => 'aria-rev@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        // 1. President submits a News article -> goes to News Head first ('Pending Head Review')
        $submitRes = $this->actingAs($this->president)->postJson('/api/executive/submit-article', [
            'title' => 'President Campus Address',
            'category_id' => $newsCat->id,
            'excerpt' => 'President statement excerpt.',
            'content' => '<p>Initial president statement.</p>',
            'status' => 'Pending Review',
        ]);
        $submitRes->assertStatus(201);
        $articleId = $submitRes->json('article.id');
        $this->assertEquals('Pending Head Review', Article::findOrFail($articleId)->status);

        // News Head sees & endorses -> Pending EIC Review
        $shReview = $this->actingAs($newsHead)->getJson('/api/section-head/review-articles')->assertOk();
        $this->assertTrue(collect($shReview->json('pendingArticles'))->contains('id', (string) $articleId));
        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$articleId}/approve")->assertOk();
        $this->assertEquals('Pending EIC Review', Article::findOrFail($articleId)->status);

        // President cannot approve or return their own article even after Section Head endorses it
        $this->actingAs($this->president)->postJson("/api/executive/review-articles/{$articleId}/approve")->assertStatus(403);
        $this->actingAs($this->president)->postJson("/api/executive/review-articles/{$articleId}/revision", ['remarks' => 'Self'])->assertStatus(403);

        // AEIC returns President's News article -> For Head Revision (News Head) -> News Head returns -> For Writer Revision (President)
        $this->actingAs($aeic)->postJson("/api/eic/review-articles/{$articleId}/revision", [
            'remarks' => 'Please clarify the second paragraph.',
        ])->assertOk();
        $this->assertEquals('For Head Revision', Article::findOrFail($articleId)->status);

        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$articleId}/revision", [
            'remarks' => 'Forwarding EIC remarks to President.',
        ])->assertOk();
        $this->assertEquals('For Writer Revision', Article::findOrFail($articleId)->status);

        // 2. President loads & resubmits -> back to Pending Head Review
        $editLoad = $this->actingAs($this->president)->getJson("/api/executive/submit-article?draft_id={$articleId}")->assertOk();
        $this->assertNotNull($editLoad->json('editingDraft'));
        $resubmit = $this->actingAs($this->president)->postJson('/api/executive/submit-article', [
            'article_id' => $articleId,
            'title' => 'President Campus Address',
            'category_id' => $newsCat->id,
            'excerpt' => 'President statement excerpt.',
            'content' => '<p>Revised president statement with clarification.</p>',
            'status' => 'Pending Review',
        ])->assertOk();
        $this->assertEquals('Pending Head Review', Article::findOrFail($articleId)->status);

        // 3. President submits Opinion -> bypasses Section Head directly to Pending EIC Review & revision returns directly to President (not News Head)
        $opRes = $this->actingAs($this->president)->postJson('/api/executive/submit-article', [
            'title' => 'President Opinion Reflection',
            'category_id' => $opinionCat->id,
            'excerpt' => 'Opinion excerpt.',
            'content' => '<p>Opinion body.</p>',
            'status' => 'Pending Review',
        ])->assertStatus(201);
        $opId = $opRes->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($opId)->status);

        $this->actingAs($aeic)->postJson("/api/eic/review-articles/{$opId}/revision", [
            'remarks' => 'Polish intro.',
        ])->assertOk();
        $this->assertEquals('For Writer Revision', Article::findOrFail($opId)->status);
        $shDash = $this->actingAs($newsHead)->getJson('/api/section-head/dashboard')->assertOk();
        $this->assertFalse(collect($shDash->json('pendingArticles'))->contains('id', (string) $opId));

        // 4. Visual assets also block self-approval/endorsement across Cartoonist Head, MPC, and EIC
        $ownCartoon = ArticleImage::create([
            'uploader_id' => $this->cartoonistHead->id,
            'image_type' => 'cartoon',
            'title' => 'Head Own Sketch',
            'status' => 'pending_eic',
            'file_url' => 'https://res.cloudinary.com/demo/image/upload/own-sketch.png',
        ]);
        $this->actingAs($this->cartoonistHead)->postJson("/api/cartoonist/cartoons/{$ownCartoon->id}/endorse")->assertStatus(403);

        $ownPhoto = ArticleImage::create([
            'uploader_id' => $this->mpcHead->id,
            'image_type' => 'photo',
            'title' => 'MPC Own Photo',
            'status' => 'pending_head',
            'file_url' => 'https://res.cloudinary.com/demo/image/upload/own-photo.jpg',
        ]);
        $this->actingAs($this->mpcHead)->postJson("/api/mpc/media/{$ownPhoto->id}/endorse")->assertStatus(403);
    }

    public function test_documentary_head_cannot_review_articles_and_non_opinion_heads_route_to_category_head_and_back(): void
    {
        $newsCat = Category::firstOrCreate(['name' => 'News', 'slug' => 'news']);
        $newsHeadRole = Role::firstOrCreate(['role_name' => 'News Head']);
        $docuHeadRole = Role::firstOrCreate(['role_name' => 'Documentary and Podcast Head']);

        $newsHead = User::create([
            'role_id' => $newsHeadRole->id,
            'full_name' => 'Ned News Head',
            'student_number' => '2024-99020-BN-0',
            'email' => 'ned2@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $docuHead = User::create([
            'role_id' => $docuHeadRole->id,
            'full_name' => 'Jerry Docu Head',
            'student_number' => '2024-99021-BN-0',
            'email' => 'jerry@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        // 1. Documentary and Podcast Head is blocked from reviewing articles & sees 0 pending on dashboard
        $this->actingAs($docuHead)->getJson('/api/section-head/review-articles')->assertStatus(403);
        $docuDash = $this->actingAs($docuHead)->getJson('/api/section-head/dashboard')->assertOk();
        $this->assertEquals(0, $docuDash->json('metrics.pending'));
        $this->assertCount(0, $docuDash->json('pendingArticles'));

        // 2. Documentary Head submits a News article -> goes to News Head first ('Pending Head Review') -> EIC -> back to News Head ('For Head Revision') -> back to Docu Head ('For Writer Revision')
        $docuSubmit = $this->actingAs($docuHead)->postJson('/api/section-head/submit-article', [
            'title' => 'Campus Documentary News Report',
            'category_id' => $newsCat->id,
            'excerpt' => 'Docu excerpt.',
            'content' => '<p>Initial docu news report.</p>',
            'status' => 'Pending Review',
        ]);
        $docuSubmit->assertOk();
        $docuArticleId = $docuSubmit->json('article.id');
        $this->assertEquals('Pending Head Review', Article::findOrFail($docuArticleId)->status);

        // News Head approves -> Pending EIC Review -> EIC returns -> For Head Revision (News Head)
        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$docuArticleId}/approve")->assertOk();
        $this->assertEquals('Pending EIC Review', Article::findOrFail($docuArticleId)->status);

        $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$docuArticleId}/revision", [
            'remarks' => 'Needs News desk verification.',
        ])->assertOk();
        $this->assertEquals('For Head Revision', Article::findOrFail($docuArticleId)->status);

        // News Head returns to author -> For Writer Revision (Documentary Head)
        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$docuArticleId}/revision", [
            'remarks' => 'Please revise paragraph 1.',
        ])->assertOk();
        $this->assertEquals('For Writer Revision', Article::findOrFail($docuArticleId)->status);

        // 3. Cartoonist Head News article returned by EIC goes to News Head ('For Head Revision') then back to Cartoonist Head ('For Writer Revision')
        $cartSubmit = $this->actingAs($this->cartoonistHead)->postJson('/api/cartoonist/submit-article', [
            'title' => 'Cartoonist Head News Dispatch',
            'category_id' => $newsCat->id,
            'excerpt' => 'Cartoonist news excerpt.',
            'content' => '<p>Cartoonist news story.</p>',
            'status' => 'Pending Review',
        ])->assertOk();
        $cartArticleId = $cartSubmit->json('article.id');
        $this->assertEquals('Pending Review', Article::findOrFail($cartArticleId)->status);

        $this->actingAs($newsHead)->postJson("/api/section-head/review-articles/{$cartArticleId}/approve")->assertOk();
        $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$cartArticleId}/revision", [
            'remarks' => 'Recheck facts.',
        ])->assertOk();
        $this->assertEquals('For Head Revision', Article::findOrFail($cartArticleId)->status);

        // 4. News Head's OWN News article bypasses News Head -> Pending EIC Review -> EIC return sets 'For Writer Revision' directly to News Head
        $ownNewsSubmit = $this->actingAs($newsHead)->postJson('/api/section-head/submit-article', [
            'title' => 'News Head Own Story',
            'category_id' => $newsCat->id,
            'excerpt' => 'Own story excerpt.',
            'content' => '<p>News head authored story.</p>',
            'status' => 'Pending Review',
        ])->assertOk();
        $ownNewsId = $ownNewsSubmit->json('article.id');
        $this->assertEquals('Pending EIC Review', Article::findOrFail($ownNewsId)->status);

        $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$ownNewsId}/revision", [
            'remarks' => 'Tighten headline.',
        ])->assertOk();
        $this->assertEquals('For Writer Revision', Article::findOrFail($ownNewsId)->status);

        // 5. M&PC cannot return approved articles for revision (403)
        $this->actingAs($this->eic)->postJson("/api/eic/review-articles/{$ownNewsId}/approve");
        $this->actingAs($this->mpcHead)->postJson("/api/mpc/articles/{$ownNewsId}/revision", [
            'remarks' => 'Attempt return.',
        ])->assertStatus(403);
    }
}
