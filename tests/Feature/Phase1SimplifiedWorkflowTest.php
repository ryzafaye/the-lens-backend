<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\RolePermissionService;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class Phase1SimplifiedWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected Category $newsCategory;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->newsCategory = Category::where('name', 'News')->firstOrFail();
    }

    public function test_seeder_is_idempotent_and_seeds_all_20_officers_plus_shared_staffer(): void
    {
        $this->seed(DatabaseSeeder::class);

        $this->assertEquals(19, Role::count());
        $this->assertEquals(21, User::count());

        foreach (RolePermissionService::ALL_ROLES as $roleName) {
            $this->assertDatabaseHas('roles', ['role_name' => $roleName]);
        }

        $staffer = User::where('student_number', '2026-00021-BN-0')->first();
        $this->assertNotNull($staffer);
        $this->assertSame('The Lens Staffer', $staffer->full_name);
        $this->assertSame('Staffer', $staffer->role->role_name);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('thelenspupBN0', $staffer->password));
    }

    public function test_any_officer_can_direct_publish_with_optional_cover(): void
    {
        $newsHead = User::where('student_number', '2026-00012-BN-0')->firstOrFail(); // News Head
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $cover = UploadedFile::fake()->createWithContent('cover.png', $tinyPng);

        $response = $this->actingAs($newsHead)->post('/api/officer/write-article', [
            'title' => 'Direct Publish Headline',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Immediate officer summary.',
            'content' => '<p>Direct officer article content body.</p>',
            'status' => 'Published',
            'action' => 'publish',
            'cover_image' => $cover,
        ]);

        $response->assertStatus(201);
        $article = Article::where('title', 'Direct Publish Headline')->firstOrFail();
        $this->assertSame('Published', $article->status);
        $this->assertNull($article->approved_by);
        $this->assertNotNull($article->published_at);
        $this->assertNotNull($article->coverImage);
        $this->assertTrue((bool) $article->coverImage->is_cover);
        $this->assertSame('approved', $article->coverImage->status);
        $this->assertNull($article->coverImage->approved_by);
    }

    public function test_staffer_can_save_draft_and_submit_pending_review_but_cannot_direct_publish(): void
    {
        $staffer = User::where('student_number', '2026-00021-BN-0')->firstOrFail();

        // Attempting direct publish is strictly 403
        $forbidden = $this->actingAs($staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Unauthorized Publish Attempt',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Attempted publish',
            'content' => '<p>Body</p>',
            'status' => 'Published',
        ]);
        $forbidden->assertStatus(403);

        // Staffer cannot hit Officer routes
        $this->actingAs($staffer)->getJson('/api/officer/manage-articles')->assertStatus(403);

        // Staffer submits -> Pending Review
        $submitted = $this->actingAs($staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Campus Forum Story',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Story summary.',
            'content' => '<p>Full campus forum story.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
        ]);
        $submitted->assertStatus(201);
        $this->assertDatabaseHas('articles', [
            'title' => 'Campus Forum Story',
            'status' => 'Pending Review',
        ]);
    }

    public function test_any_officer_can_edit_and_publish_staffer_submission_and_manage_lifecycle_tabs(): void
    {
        $staffer = User::where('student_number', '2026-00021-BN-0')->firstOrFail();
        $pro = User::where('student_number', '2026-00009-BN-0')->firstOrFail(); // Public Relations Officer

        $submission = Article::create([
            'user_id' => $staffer->id,
            'category_id' => $this->newsCategory->id,
            'title' => 'Staffer Draft Submission',
            'excerpt' => 'Initial excerpt',
            'content' => '<p>Initial body</p>',
            'status' => 'Pending Review',
        ]);

        // Officer approves & publishes with inline edit
        $publishRes = $this->actingAs($pro)->postJson("/api/officer/staffer-submissions/{$submission->id}/publish", [
            'title' => 'Edited Staffer Submission',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Edited excerpt',
            'content' => '<p>Edited body</p>',
        ]);
        $publishRes->assertStatus(200);
        $submission->refresh();
        $this->assertSame('Published', $submission->status);
        $this->assertSame('Edited Staffer Submission', $submission->title);

        // Unpublish -> Archive -> Unarchive -> Permanently Delete
        $this->actingAs($pro)->postJson("/api/officer/manage-articles/{$submission->id}/unpublish")->assertStatus(200);
        $this->assertSame('Unpublished', $submission->fresh()->status);

        $this->actingAs($pro)->postJson("/api/officer/manage-articles/{$submission->id}/archive")->assertStatus(200);
        $this->assertTrue((bool) $submission->fresh()->is_archived);

        $this->actingAs($pro)->postJson("/api/officer/manage-articles/{$submission->id}/unarchive")->assertStatus(200);
        $this->assertFalse((bool) $submission->fresh()->is_archived);

        $this->actingAs($pro)->deleteJson("/api/officer/manage-articles/{$submission->id}")->assertStatus(200);
        $this->assertDatabaseMissing('articles', ['id' => $submission->id]);
    }

    public function test_strict_module_permissions_for_accounts_transparency_and_feedback(): void
    {
        $president = User::where('student_number', '2026-00001-BN-0')->firstOrFail();
        $evp = User::where('student_number', '2026-00002-BN-0')->firstOrFail();
        $secretary = User::where('student_number', '2026-00003-BN-0')->firstOrFail();
        $associateSecretary = User::whereHas('role', fn ($q) => $q->where('role_name', 'Associate Secretary'))->firstOrFail();
        $treasurer = User::where('student_number', '2026-00006-BN-0')->firstOrFail();
        $auditor = User::where('student_number', '2026-00007-BN-0')->firstOrFail();
        $eic = User::where('student_number', '2026-00010-BN-0')->firstOrFail();
        $aeic = User::where('student_number', '2026-00011-BN-0')->firstOrFail();
        $mpcHead = User::where('student_number', '2026-00017-BN-0')->firstOrFail();

        // Account Management: Pres, EVP, Secretary, Associate Secretary ONLY
        $this->actingAs($president)->getJson('/api/officer/manage-accounts')->assertStatus(200);
        $this->actingAs($evp)->getJson('/api/officer/manage-accounts')->assertStatus(200);
        $this->actingAs($secretary)->getJson('/api/officer/manage-accounts')->assertStatus(200);
        $this->actingAs($associateSecretary)->getJson('/api/officer/manage-accounts')->assertStatus(200);
        $this->actingAs($eic)->getJson('/api/officer/manage-accounts')->assertStatus(403);
        $this->actingAs($treasurer)->getJson('/api/officer/manage-accounts')->assertStatus(403);

        // Transparency: Treasurer and Auditor ONLY
        $this->actingAs($treasurer)->getJson('/api/officer/transparency')->assertStatus(200);
        $this->actingAs($auditor)->getJson('/api/officer/transparency')->assertStatus(200);
        $this->actingAs($president)->getJson('/api/officer/transparency')->assertStatus(403);
        $this->actingAs($mpcHead)->getJson('/api/officer/transparency')->assertStatus(403);

        // Feedback: Pres, EVP, EIC, AEIC ONLY
        $this->actingAs($president)->getJson('/api/officer/feedback-inbox')->assertStatus(200);
        $this->actingAs($evp)->getJson('/api/officer/feedback-inbox')->assertStatus(200);
        $this->actingAs($eic)->getJson('/api/officer/feedback-inbox')->assertStatus(200);
        $this->actingAs($aeic)->getJson('/api/officer/feedback-inbox')->assertStatus(200);
        $this->actingAs($secretary)->getJson('/api/officer/feedback-inbox')->assertStatus(403);
        $this->actingAs($treasurer)->getJson('/api/officer/feedback-inbox')->assertStatus(403);
    }

    public function test_non_destructive_migration_normalizes_legacy_statuses_and_roles(): void
    {
        $writerRole = Role::create(['role_name' => 'Writer']);
        $oldWriter = User::create([
            'role_id' => $writerRole->id,
            'student_number' => '2024-00099-BN-0',
            'full_name' => 'Legacy AY Writer',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $pendingHead = Article::create([
            'user_id' => $oldWriter->id,
            'category_id' => $this->newsCategory->id,
            'title' => 'Legacy Head Review Article',
            'excerpt' => 'Legacy',
            'content' => '<p>Content</p>',
            'status' => 'Pending Head Review',
        ]);

        $revisionArticle = Article::create([
            'user_id' => $oldWriter->id,
            'category_id' => $this->newsCategory->id,
            'title' => 'Legacy Revision Article',
            'excerpt' => 'Legacy rev',
            'content' => '<p>Rev content</p>',
            'status' => 'For Writer Revision',
        ]);

        // Re-run migration up() safely against populated legacy rows
        $migration = require database_path('migrations/2026_12_02_000001_phase1_simplify_roles_and_article_statuses.php');
        $migration->up();

        $oldWriter->refresh();
        $this->assertSame('Staffer', $oldWriter->role->role_name);
        $this->assertSame('deactivated', $oldWriter->account_status);
        $this->assertSame('Pending Review', $pendingHead->fresh()->status);
        $this->assertSame('Pending Review', $revisionArticle->fresh()->status);
    }

    public function test_staffer_submission_approval_records_single_approver_on_article_and_images(): void
    {
        $staffer = User::where('student_number', '2026-00021-BN-0')->firstOrFail();
        $eic = User::where('student_number', '2026-00010-BN-0')->firstOrFail(); // Editor-in-Chief
        $newsHead = User::where('student_number', '2026-00012-BN-0')->firstOrFail(); // News Head

        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('articles', 'approved_by'));
        $this->assertTrue(\Illuminate\Support\Facades\Schema::hasColumn('article_images', 'approved_by'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('article_images', 'head_approved_by'));
        $this->assertFalse(\Illuminate\Support\Facades\Schema::hasColumn('article_images', 'eic_approved_by'));

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $cover = UploadedFile::fake()->createWithContent('staffer-cover.png', $tinyPng);

        $subRes = $this->actingAs($staffer)->post('/api/staffer/submit-article', [
            'title' => 'Staffer Story With Photo',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Staffer summary.',
            'content' => '<p>Staffer full story.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'cover_image' => $cover,
        ]);
        $subRes->assertStatus(201);

        $article = Article::where('title', 'Staffer Story With Photo')->firstOrFail();
        $image = $article->coverImage()->firstOrFail();
        $this->assertNull($article->approved_by);
        $this->assertSame('pending', $image->status);
        $this->assertNull($image->approved_by);

        $approveRes = $this->actingAs($eic)->postJson("/api/officer/staffer-submissions/{$article->id}/publish");
        $approveRes->assertOk()
            ->assertJsonPath('article.approved_by', $eic->id)
            ->assertJsonPath('article.approver.id', $eic->id)
            ->assertJsonPath('article.approver.full_name', $eic->full_name);

        $article->refresh();
        $image->refresh();

        $this->assertSame('Published', $article->status);
        $this->assertSame($eic->id, (int) $article->approved_by);
        $this->assertSame($eic->full_name, $article->approver?->full_name);
        $this->assertSame('approved', $image->status);
        $this->assertSame($eic->id, (int) $image->approved_by);
        $this->assertSame($eic->full_name, $image->approver?->full_name);

        $this->getJson('/api/public/article/' . $article->slug)
            ->assertOk()
            ->assertJsonPath('props.article.approver.id', $eic->id)
            ->assertJsonPath('props.article.approver.full_name', $eic->full_name);

        // Also test publishing a Pending Review article via manage-articles/{id}/publish
        $pendingCover = UploadedFile::fake()->createWithContent('staffer-cover-2.png', $tinyPng);
        $this->actingAs($staffer)->post('/api/staffer/submit-article', [
            'title' => 'Second Pending Staffer Story',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Second summary.',
            'content' => '<p>Second body.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'cover_image' => $pendingCover,
        ])->assertStatus(201);

        $second = Article::where('title', 'Second Pending Staffer Story')->firstOrFail();
        $secondImage = $second->coverImage()->firstOrFail();

        $this->actingAs($newsHead)->postJson("/api/officer/manage-articles/{$second->id}/publish")
            ->assertOk();

        $second->refresh();
        $secondImage->refresh();
        $this->assertSame($newsHead->id, (int) $second->approved_by);
        $this->assertSame('approved', $secondImage->status);
        $this->assertSame($newsHead->id, (int) $secondImage->approved_by);
    }

    public function test_officer_can_publish_multi_author_article_with_cover_credit_and_editable_filename(): void
    {
        $publisherOfficer = User::where('student_number', '2026-00010-BN-0')->firstOrFail(); // EIC
        $authorOne = User::where('student_number', '2026-00012-BN-0')->firstOrFail(); // News Head
        $authorTwo = User::where('student_number', '2026-00021-BN-0')->firstOrFail(); // Staffer
        $photoCreator = User::where('student_number', '2026-00019-BN-0')->firstOrFail(); // Photojournalist Head

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $cover = UploadedFile::fake()->createWithContent('campus-rally-square.png', $tinyPng);

        // Save Draft on behalf of co-authors with unedited filename -> defaults to 'campus-rally-square'
        $draftRes = $this->actingAs($publisherOfficer)->post('/api/officer/write-article', [
            'title' => 'Collaborative Campus Coverage',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Multi-author summary.',
            'content' => '<p>Collaborative body text.</p>',
            'status' => 'Draft',
            'action' => 'draft',
            'author_ids' => [$authorOne->id, $authorTwo->id],
            'cover_image' => $cover,
            'cover_uploader_id' => $photoCreator->id,
        ]);
        $draftRes->assertStatus(200);
        $draftId = $draftRes->json('article.id');

        // Publisher still sees the draft in their Drafts tab along with users directory & preselected authors
        $workspace = $this->actingAs($publisherOfficer)->getJson('/api/officer/write-article');
        $workspace->assertOk()
            ->assertJsonFragment(['id' => $photoCreator->id, 'name' => $photoCreator->full_name]);

        $draftIds = collect($workspace->json('drafts'))->pluck('id')->all();
        $this->assertContains($draftId, $draftIds);

        $draftObj = Article::with(['authors', 'coverImage'])->findOrFail($draftId);
        $this->assertSame('campus-rally-square', $draftObj->coverImage->title);
        $this->assertSame($photoCreator->id, (int) $draftObj->coverImage->uploader_id);

        // Now edit the filename title and Publish on behalf of the co-authors
        $publishRes = $this->actingAs($publisherOfficer)->post('/api/officer/write-article', [
            'article_id' => $draftId,
            'title' => 'Collaborative Campus Coverage',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Multi-author summary.',
            'content' => '<p>Collaborative body text.</p>',
            'status' => 'Published',
            'action' => 'publish',
            'author_ids' => [$authorOne->id, $authorTwo->id],
            'cover_title' => 'Campus Rally Main Shot',
            'cover_uploader_id' => $photoCreator->id,
        ]);
        $publishRes->assertStatus(201);

        $published = Article::with(['authors', 'coverImage.uploader'])->findOrFail($draftId);
        $this->assertSame([$authorOne->id, $authorTwo->id], $published->authors->pluck('id')->all());
        $this->assertSame('Campus Rally Main Shot', $published->coverImage->title);
        $this->assertSame($photoCreator->id, (int) $published->coverImage->uploader_id);

        $this->getJson('/api/public/article/' . $published->slug)
            ->assertOk()
            ->assertJsonCount(2, 'props.article.authors')
            ->assertJsonPath('props.article.coverUploaderName', $photoCreator->full_name)
            ->assertJsonPath('props.article.coverImageTitle', 'Campus Rally Main Shot');

        // Appears in BOTH co-authors' portfolios
        $this->assertContains(
            $published->id,
            collect($this->getJson('/api/public/author/' . $authorOne->id)->json('props.articles'))->pluck('id')->all()
        );
        $this->assertContains(
            $published->id,
            collect($this->getJson('/api/public/author/' . $authorTwo->id)->json('props.articles'))->pluck('id')->all()
        );

        // Reordering authors preserves the updated array order via article_authors.id insertion order
        $published->syncAuthors([$authorTwo->id, $authorOne->id]);
        $reordered = Article::with('authors')->findOrFail($published->id);
        $this->assertSame([$authorTwo->id, $authorOne->id], $reordered->authors->pluck('id')->all());
        $this->assertSame($authorTwo->id, (int) $reordered->user_id);
    }

    public function test_officer_cannot_return_submission_for_revision_without_remarks(): void
    {
        $officer = User::whereHas('role', fn ($q) => $q->where('role_name', 'Editor-in-Chief'))->firstOrFail();
        $staffer = User::whereHas('role', fn ($q) => $q->where('role_name', 'Staffer'))->firstOrFail();

        $submission = Article::create([
            'user_id' => $staffer->id,
            'category_id' => $this->newsCategory->id,
            'title' => 'Needs Revision Verification Story',
            'slug' => 'needs-revision-verification-story',
            'excerpt' => 'Short summary.',
            'content' => '<p>Pending review story body.</p>',
            'status' => 'Pending Review',
            'is_archived' => false,
        ]);

        // Missing or whitespace-only remarks must be rejected with 422
        $this->actingAs($officer)
            ->postJson("/api/officer/staffer-submissions/{$submission->id}/draft", [])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['remarks']);

        $this->actingAs($officer)
            ->postJson("/api/officer/staffer-submissions/{$submission->id}/draft", ['remarks' => '   '])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['remarks']);

        $this->assertSame('Pending Review', $submission->fresh()->status);

        // Valid remarks succeed and store trimmed remarks on the Draft
        $this->actingAs($officer)
            ->postJson("/api/officer/staffer-submissions/{$submission->id}/draft", [
                'remarks' => '  Please verify interview quotes in paragraph 2.  ',
            ])
            ->assertOk()
            ->assertJsonPath('success', true);

        $fresh = $submission->fresh();
        $this->assertSame('Draft', $fresh->status);
        $this->assertSame('Please verify interview quotes in paragraph 2.', $fresh->remarks);
    }

    public function test_numbered_and_bullet_lists_persist_from_staffer_to_officer_to_publish(): void
    {
        $officer = User::whereHas('role', fn ($q) => $q->where('role_name', 'Editor-in-Chief'))->firstOrFail();
        $staffer = User::whereHas('role', fn ($q) => $q->where('role_name', 'Staffer'))->firstOrFail();

        $bodyWithLists = '<p>Lead paragraph.</p><ul><li>Bullet alpha</li><li>Bullet beta</li></ul><ol><li>Numbered one</li><li>Numbered two</li></ol>';

        // 1. Staffer saves draft, then submits for review
        $draftResp = $this->actingAs($staffer)->post('/api/staffer/submit-article', [
            'title' => 'List Preservation Pipeline Story',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Testing list tags end to end.',
            'content' => $bodyWithLists,
            'status' => 'Draft',
            'action' => 'draft',
        ])->assertOk();

        $articleId = $draftResp->json('article.id');
        $this->assertStringContainsString('<ul><li>Bullet alpha</li><li>Bullet beta</li></ul>', (string) $draftResp->json('article.content'));
        $this->assertStringContainsString('<ol><li>Numbered one</li><li>Numbered two</li></ol>', (string) $draftResp->json('article.content'));

        $this->actingAs($staffer)->post('/api/staffer/submit-article', [
            'article_id' => $articleId,
            'title' => 'List Preservation Pipeline Story',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Testing list tags end to end.',
            'content' => $bodyWithLists,
            'status' => 'Pending Review',
            'action' => 'submit',
        ])->assertStatus(201);

        // 2. Officer edits the submission in review queue while preserving lists
        $editedBody = '<p>Edited lead.</p><ul><li>Bullet alpha</li><li>Bullet gamma</li></ul><ol><li>Numbered one</li><li>Numbered two</li><li>Numbered three</li></ol>';
        $this->actingAs($officer)
            ->putJson("/api/officer/staffer-submissions/{$articleId}", [
                'content' => $editedBody,
            ])
            ->assertOk();

        // 3. Officer approves & publishes directly
        $pubResp = $this->actingAs($officer)
            ->postJson("/api/officer/staffer-submissions/{$articleId}/publish")
            ->assertOk();

        $slug = Article::findOrFail($articleId)->slug;

        // 4. Public reader API returns the exact published <ul> and <ol> lists
        $publicContent = (string) $this->getJson('/api/public/article/' . $slug)
            ->assertOk()
            ->json('props.article.content');

        $this->assertStringContainsString('<ul><li>Bullet alpha</li><li>Bullet gamma</li></ul>', $publicContent);
        $this->assertStringContainsString('<ol><li>Numbered one</li><li>Numbered two</li><li>Numbered three</li></ol>', $publicContent);
    }

    public function test_newly_added_account_receives_optional_password_change_prompt_until_dismissed_or_changed(): void
    {
        $president = User::whereHas('role', fn ($q) => $q->where('role_name', 'President'))->firstOrFail();
        $stafferRole = Role::where('role_name', 'Staffer')->firstOrFail();

        // 1. President creates a new Staffer account (uses default password 'thelenspupBN0')
        $this->actingAs($president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2026-00901-BN-0',
            'email' => 'new.staffer1@pup.edu.ph',
            'full_name' => 'New Staffer One',
            'role_id' => $stafferRole->id,
        ])->assertOk();

        // First login flags optional password change recommendation
        $this->postJson('/api/login', [
            'student_number' => '2026-00901-BN-0',
            'password' => 'thelenspupBN0',
        ])
            ->assertOk()
            ->assertJsonPath('user.recommend_password_change', true);

        // User chooses to keep default password for now (optional dismissal)
        $this->postJson('/api/profile/dismiss-password-prompt')
            ->assertOk()
            ->assertJsonPath('user.recommend_password_change', false);

        $this->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.recommend_password_change', false);

        $this->postJson('/api/logout')->assertOk();

        // 2. Second newly added officer chooses to update their password directly
        $newsHeadRole = Role::where('role_name', 'News Head')->firstOrFail();
        $this->actingAs($president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2026-00902-BN-0',
            'email' => 'new.officer2@pup.edu.ph',
            'full_name' => 'New Officer Two',
            'role_id' => $newsHeadRole->id,
        ])->assertOk();

        $this->postJson('/api/login', [
            'student_number' => '2026-00902-BN-0',
            'password' => 'thelenspupBN0',
        ])
            ->assertOk()
            ->assertJsonPath('user.recommend_password_change', true);

        $this->postJson('/api/profile/update-password', [
            'current_password' => 'thelenspupBN0',
            'new_password' => 'MyStrongPass1!',
            'new_password_confirmation' => 'MyStrongPass1!',
        ])
            ->assertOk()
            ->assertJsonPath('user.recommend_password_change', false);
    }

    public function test_officer_write_and_edit_article_cover_upload_allows_up_to_30mb(): void
    {
        $newsHead = User::where('student_number', '2026-00012-BN-0')->firstOrFail();

        $midDraftCover = UploadedFile::fake()->create('draft-15mb-cover.png', 15360, 'image/png');
        $this->actingAs($newsHead)->postJson('/api/officer/write-article', [
            'title' => 'Officer 15MB Draft Cover Article',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Draft with cover under 30MB.',
            'content' => '<p>Draft body.</p>',
            'status' => 'Draft',
            'action' => 'draft',
            'cover_image' => $midDraftCover,
        ])->assertOk();

        $allowedCover = UploadedFile::fake()->create('large-30mb-cover.png', 30720, 'image/png');
        $writeRes = $this->actingAs($newsHead)->postJson('/api/officer/write-article', [
            'title' => 'Officer 30MB Cover Article',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Supports cover up to 30MB.',
            'content' => '<p>Officer 30MB article body.</p>',
            'status' => 'Published',
            'action' => 'publish',
            'cover_image' => $allowedCover,
        ]);
        $writeRes->assertStatus(201);
        $articleId = (int) $writeRes->json('article.id');

        $oversizedWriteCover = UploadedFile::fake()->create('oversized-write.png', 30721, 'image/png');
        $this->actingAs($newsHead)->postJson('/api/officer/write-article', [
            'title' => 'Officer Over 30MB Cover',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Too large.',
            'content' => '<p>Body.</p>',
            'status' => 'Published',
            'action' => 'publish',
            'cover_image' => $oversizedWriteCover,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');

        $allowedEditCover = UploadedFile::fake()->create('edit-30mb-cover.png', 30720, 'image/png');
        $this->actingAs($newsHead)->postJson("/api/officer/manage-articles/{$articleId}", [
            'title' => 'Officer 30MB Cover Article Edited',
            'cover_image' => $allowedEditCover,
        ])->assertOk();

        $oversizedEditCover = UploadedFile::fake()->create('oversized-edit.png', 30721, 'image/png');
        $this->actingAs($newsHead)->postJson("/api/officer/manage-articles/{$articleId}", [
            'title' => 'Officer Edit Over 30MB',
            'cover_image' => $oversizedEditCover,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');
    }
}
