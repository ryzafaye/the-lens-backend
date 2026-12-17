<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\FinancialRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\ImageUploadService;
use Carbon\Carbon;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Mockery;
use Tests\TestCase;

class StafferRoleWorkflowTest extends TestCase
{
    use RefreshDatabase;

    protected User $staffer;
    protected User $secondStaffer;
    protected User $officer;
    protected User $president;
    protected User $treasurer;
    protected Category $category;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);

        $this->category = Category::where('name', 'News')->firstOrFail();
        $stafferRole = Role::where('role_name', 'Staffer')->firstOrFail();

        $this->staffer = User::where('student_number', '2026-00021-BN-0')->firstOrFail();
        $this->president = User::where('student_number', '2026-00001-BN-0')->firstOrFail();
        $this->officer = User::where('student_number', '2026-00010-BN-0')->firstOrFail(); // EIC
        $this->treasurer = User::where('student_number', '2026-00006-BN-0')->firstOrFail();

        $this->secondStaffer = User::create([
            'role_id' => $stafferRole->id,
            'student_number' => '2026-00022-BN-0',
            'full_name' => 'Second Staffer Member',
            'email' => 'secondstaffer@thelens.test',
            'password' => Hash::make('stafferpass123'),
            'account_status' => 'active',
        ]);
    }

    public function test_staffer_login_redirects_to_staffer_portal_and_blocks_officer_dashboard_page(): void
    {
        $loginRes = $this->postJson('/api/login', [
            'student_number' => '2026-00021-BN-0',
            'password' => 'thelenspupBN0',
        ]);

        $loginRes->assertOk()
            ->assertJsonPath('redirect', '/staffer/dashboard')
            ->assertJsonPath('user.role', 'Staffer')
            ->assertJsonPath('user.portal', 'staffer')
            ->assertJsonPath('user.permissions.isOfficer', false)
            ->assertJsonPath('user.permissions.isStaffer', true)
            ->assertJsonPath('user.permissions.canDirectPublish', false)
            ->assertJsonPath('user.permissions.canManageArticles', false)
            ->assertJsonPath('user.permissions.canReviewStafferSubmissions', false)
            ->assertJsonPath('user.permissions.canManageAccounts', false)
            ->assertJsonPath('user.permissions.canManageTransparency', false)
            ->assertJsonPath('user.permissions.canViewFeedback', false)
            ->assertJsonPath('user.permissions.canViewActivityLogs', false)
            ->assertJsonPath('user.permissions.canSubmitArticle', true);

        // Staffer can access their own dashboard
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/dashboard')
            ->assertOk();

        // Attempting officer dashboard access must be rejected with 403
        $this->actingAs($this->staffer)
            ->getJson('/api/officer/dashboard')
            ->assertStatus(403);
    }

    public function test_staffer_dashboard_and_submissions_are_strictly_scoped_to_authenticated_user(): void
    {
        $myDraft = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'My Returned Draft',
            'excerpt' => 'Mine excerpt',
            'content' => '<p>Mine body</p>',
            'status' => 'Draft',
            'remarks' => 'Please verify the event date in paragraph 2.',
        ]);

        $myPending = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'My Pending Story',
            'excerpt' => 'Pending excerpt',
            'content' => '<p>Pending body</p>',
            'status' => 'Pending Review',
        ]);

        $otherArticle = Article::create([
            'user_id' => $this->secondStaffer->id,
            'created_by' => $this->secondStaffer->id,
            'category_id' => $this->category->id,
            'title' => 'Other Staffer Confidential Draft',
            'excerpt' => 'Other excerpt',
            'content' => '<p>Other body</p>',
            'status' => 'Draft',
            'remarks' => 'Private remark',
        ]);

        $dashRes = $this->actingAs($this->staffer)->getJson('/api/staffer/dashboard');
        $dashRes->assertOk()
            ->assertJsonPath('user.full_name', $this->staffer->full_name)
            ->assertJsonPath('metrics.drafts', 0)
            ->assertJsonPath('metrics.pendingReview', 1)
            ->assertJsonPath('metrics.published', 0)
            ->assertJsonFragment(['id' => $myDraft->id, 'title' => 'My Returned Draft'])
            ->assertJsonFragment(['id' => $myPending->id, 'title' => 'My Pending Story'])
            ->assertJsonMissing(['id' => $otherArticle->id, 'title' => 'Other Staffer Confidential Draft']);

        $subRes = $this->actingAs($this->staffer)->getJson('/api/staffer/my-submissions');
        $subRes->assertOk()
            ->assertJsonCount(2, 'submissions')
            ->assertJsonFragment([
                'id' => $myDraft->id,
                'status' => 'Draft',
                'remarks' => 'Please verify the event date in paragraph 2.',
            ])
            ->assertJsonStructure([
                'submissions' => [
                    ['id', 'title', 'category', 'status', 'date', 'updatedDate', 'updatedAt', 'canEdit'],
                ],
            ])
            ->assertJsonMissing(['id' => $otherArticle->id, 'title' => 'Other Staffer Confidential Draft']);

        // Crafted URL query attempts targeting another user must return 403
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/dashboard?user_id=' . $this->secondStaffer->id)
            ->assertStatus(403);

        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?user_id=' . $this->secondStaffer->id)
            ->assertStatus(403);

        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?author_id=' . $this->secondStaffer->id)
            ->assertStatus(403);
    }

    public function test_staffer_submit_article_enforces_ownership_and_forbids_direct_publish(): void
    {
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);

        $composerRes = $this->actingAs($this->staffer)->getJson('/api/staffer/submit-article');
        $composerRes->assertOk();
        $firstUser = $composerRes->json('users.0') ?? [];
        $this->assertArrayNotHasKey('studentNumber', $firstUser);

        // Cannot spoof user_id/created_by to submit as another user
        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Spoofed Submission',
            'category_id' => $this->category->id,
            'excerpt' => 'Spoof excerpt',
            'content' => '<p>Spoof body</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'user_id' => $this->secondStaffer->id,
        ])->assertStatus(403);

        // Cannot direct-publish or set non-staffer statuses
        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Forbidden Publish',
            'category_id' => $this->category->id,
            'excerpt' => 'Blocked',
            'content' => '<p>Blocked</p>',
            'status' => 'Published',
            'action' => 'publish',
        ])->assertStatus(403);

        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Forbidden Unpublish Status',
            'category_id' => $this->category->id,
            'excerpt' => 'Blocked',
            'content' => '<p>Blocked</p>',
            'status' => 'Unpublished',
        ])->assertStatus(403);

        // Submitting with co-author still forces authenticated staffer as primary owner & first author
        $submitRes = $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Verified Staffer Article',
            'category_id' => $this->category->id,
            'excerpt' => 'Verified summary.',
            'content' => '<p>Verified article body.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'author_ids' => [$this->secondStaffer->id],
        ]);
        $submitRes->assertStatus(201);

        $created = Article::with('authors')->where('title', 'Verified Staffer Article')->firstOrFail();
        $this->assertSame($this->staffer->id, (int) $created->user_id);
        $this->assertSame($this->staffer->id, (int) $created->created_by);
        $this->assertSame([$this->staffer->id, $this->secondStaffer->id], $created->authors->pluck('id')->all());

        // Cannot edit/resubmit own Pending Review article once submitted
        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'article_id' => $created->id,
            'title' => 'Attempt Edit After Submit',
            'category_id' => $this->category->id,
            'excerpt' => 'Updated',
            'content' => '<p>Updated</p>',
            'status' => 'Draft',
        ])->assertStatus(403);

        // Cannot view, edit, or delete another staffer's draft
        $foreignDraft = Article::create([
            'user_id' => $this->secondStaffer->id,
            'created_by' => $this->secondStaffer->id,
            'category_id' => $this->category->id,
            'title' => 'Foreign Draft',
            'excerpt' => 'Foreign',
            'content' => '<p>Foreign</p>',
            'status' => 'Draft',
        ]);

        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/submit-article?draft_id=' . $foreignDraft->id)
            ->assertStatus(403);

        $beforeCount = Article::count();
        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'article_id' => $foreignDraft->id,
            'title' => 'Tampered Foreign Draft',
            'category_id' => $this->category->id,
            'excerpt' => 'Tampered',
            'content' => '<p>Tampered</p>',
            'status' => 'Draft',
        ])->assertStatus(403);
        $this->assertSame($beforeCount, Article::count());

        $this->actingAs($this->staffer)
            ->deleteJson('/api/staffer/drafts/' . $foreignDraft->id)
            ->assertStatus(403);
        $this->assertDatabaseHas('articles', ['id' => $foreignDraft->id, 'title' => 'Foreign Draft']);
    }

    public function test_staffer_profile_settings_only_allows_self_updates(): void
    {
        $mockImageService = Mockery::mock(ImageUploadService::class);
        $mockImageService->shouldReceive('uploadAvatar')
            ->once()
            ->andReturn([
                'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1/staffer-avatar.png',
                'public_id' => 'staffer-avatar-id',
            ]);
        $mockImageService->shouldReceive('deleteImage')->andReturnTrue();
        $this->app->instance(ImageUploadService::class, $mockImageService);

        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/profile-settings')
            ->assertOk()
            ->assertJsonPath('user.id', $this->staffer->id)
            ->assertJsonPath('user.role', 'Staffer');

        // Foreign user_id query or payload rejected
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/profile-settings?user_id=' . $this->secondStaffer->id)
            ->assertStatus(403);

        $this->actingAs($this->staffer)->postJson('/api/profile/update-info', [
            'user_id' => $this->secondStaffer->id,
            'full_name' => 'Hijacked Name',
            'student_number' => $this->secondStaffer->student_number,
            'email' => 'hijack@thelens.test',
        ])->assertStatus(403);
        $this->assertSame('Second Staffer Member', $this->secondStaffer->fresh()->full_name);

        // Valid self update works (info + password + avatar)
        $this->actingAs($this->staffer)->postJson('/api/profile/update-info', [
            'full_name' => 'Updated Staffer Name',
            'student_number' => $this->staffer->student_number,
            'email' => 'updated.staffer@iskolarngbayan.pup.edu.ph',
        ])->assertOk()
            ->assertJsonPath('user.full_name', 'Updated Staffer Name')
            ->assertJsonPath('user.email', 'updated.staffer@iskolarngbayan.pup.edu.ph');

        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $avatar = UploadedFile::fake()->createWithContent('avatar.png', $tinyPng);
        $this->actingAs($this->staffer)->post('/api/profile/avatar', [
            'avatar' => $avatar,
        ])->assertOk()
            ->assertJsonPath('profile_picture_url', 'https://res.cloudinary.com/demo/image/upload/v1/staffer-avatar.png');

        $this->actingAs($this->staffer)->deleteJson('/api/profile/avatar')
            ->assertOk()
            ->assertJsonPath('profile_picture_url', null);

        $this->actingAs($this->staffer)->postJson('/api/profile/update-password', [
            'current_password' => 'thelenspupBN0',
            'new_password' => 'newStafferPass99!',
            'new_password_confirmation' => 'newStafferPass99!',
        ])->assertOk();

        $this->assertTrue(Hash::check('newStafferPass99!', $this->staffer->fresh()->password));
    }

    public function test_profile_authorization_and_text_updates_do_not_require_cloudinary_configuration(): void
    {
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $avatar = UploadedFile::fake()->createWithContent('avatar.png', $tinyPng);

        $this->actingAs($this->staffer)->postJson('/api/profile/update-info', [
            'user_id' => $this->secondStaffer->id,
            'full_name' => 'Tampered Name',
            'student_number' => $this->secondStaffer->student_number,
            'email' => 'tamper@thelens.test',
        ])->assertStatus(403);

        $this->actingAs($this->staffer)->post('/api/profile/avatar', [
            'user_id' => $this->secondStaffer->id,
            'avatar' => $avatar,
        ], ['Accept' => 'application/json'])->assertStatus(403);

        $this->actingAs($this->staffer)->deleteJson('/api/profile/avatar', [
            'target_user_id' => $this->secondStaffer->id,
        ])->assertStatus(403);

        $this->actingAs($this->staffer)->postJson('/api/profile/update-info', [
            'full_name' => 'Text Only Staffer',
            'student_number' => $this->staffer->student_number,
            'email' => 'textonly.staffer@iskolarngbayan.pup.edu.ph',
        ])->assertOk()
            ->assertJsonPath('user.full_name', 'Text Only Staffer')
            ->assertJsonPath('user.email', 'textonly.staffer@iskolarngbayan.pup.edu.ph');

        $this->assertSame('Text Only Staffer', $this->staffer->fresh()->full_name);
    }

    public function test_staffer_is_blocked_from_all_core_officer_modules(): void
    {
        $article = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Staffer Pending Submission',
            'excerpt' => 'Summary',
            'content' => '<p>Body</p>',
            'status' => 'Pending Review',
        ]);

        $record = FinancialRecord::create([
            'uploader_id' => $this->treasurer->id,
            'title' => 'Audit Report',
            'school_year' => '2025-2026',
            'file_name' => 'audit-report.pdf',
            'file_url' => 'https://docs.google.com/document/d/demo/edit',
            'public_id' => 'audit-report-demo',
            'resource_type' => 'raw',
        ]);

        $feedback = Feedback::create([
            'sender_name' => 'Reader',
            'sender_email' => 'reader@thelens.test',
            'subject' => 'Story tip',
            'message' => 'Feedback message body.',
            'is_read' => false,
        ]);

        $blockedEndpoints = [
            ['GET', '/api/officer/dashboard'],
            ['GET', '/api/officer/write-article'],
            ['POST', '/api/officer/write-article'],
            ['DELETE', '/api/officer/drafts/' . $article->id],
            ['GET', '/api/officer/manage-articles'],
            ['POST', '/api/officer/manage-articles/' . $article->id . '/publish'],
            ['POST', '/api/officer/manage-articles/' . $article->id . '/unpublish'],
            ['POST', '/api/officer/manage-articles/' . $article->id . '/archive'],
            ['POST', '/api/officer/manage-articles/' . $article->id . '/unarchive'],
            ['POST', '/api/officer/manage-articles/' . $article->id . '/feature'],
            ['PUT', '/api/officer/manage-articles/' . $article->id],
            ['DELETE', '/api/officer/manage-articles/' . $article->id],
            ['GET', '/api/officer/staffer-submissions'],
            ['PUT', '/api/officer/staffer-submissions/' . $article->id],
            ['POST', '/api/officer/staffer-submissions/' . $article->id . '/publish'],
            ['POST', '/api/officer/staffer-submissions/' . $article->id . '/draft'],
            ['DELETE', '/api/officer/staffer-submissions/' . $article->id],
            ['GET', '/api/officer/activity-logs'],
            ['GET', '/api/officer/profile-settings'],
            ['GET', '/api/officer/manage-accounts'],
            ['POST', '/api/officer/manage-accounts'],
            ['PUT', '/api/officer/manage-accounts/' . $this->secondStaffer->id . '/role'],
            ['PATCH', '/api/officer/manage-accounts/' . $this->secondStaffer->id . '/status'],
            ['GET', '/api/officer/transparency'],
            ['POST', '/api/officer/transparency'],
            ['PUT', '/api/officer/transparency/' . $record->id],
            ['DELETE', '/api/officer/transparency/' . $record->id],
            ['GET', '/api/officer/feedback-inbox'],
            ['PATCH', '/api/officer/feedback-inbox/' . $feedback->id . '/read'],
        ];

        foreach ($blockedEndpoints as [$method, $uri]) {
            $response = $this->actingAs($this->staffer)->json($method, $uri, []);
            $this->assertSame(403, $response->status(), "Expected 403 for Staffer calling {$method} {$uri}");
        }
    }

    public function test_staffer_dashboard_uses_dynamic_six_month_views_and_current_month_top_articles(): void
    {
        $nowManila = Carbon::create(2026, 12, 15, 10, 0, 0, 'Asia/Manila');
        Carbon::setTestNow($nowManila);

        try {
            $makeArticle = function (string $title, string $status, int $views, Carbon $pubManila, bool $archived = false, ?User $owner = null): Article {
                $user = $owner ?? $this->staffer;
                return Article::create([
                    'user_id' => $user->id,
                    'created_by' => $user->id,
                    'category_id' => $this->category->id,
                    'title' => $title,
                    'excerpt' => 'Summary',
                    'content' => '<p>Body</p>',
                    'status' => $status,
                    'is_archived' => $archived,
                    'views' => $views,
                    'published_at' => $pubManila->copy()->setTimezone((string) config('app.timezone', 'Asia/Manila')),
                ]);
            };

            // Inside 6-month window (Jul - Dec 2026)
            $makeArticle('Dec Top 1', 'Published', 310, Carbon::create(2026, 12, 5, 9, 0, 0, 'Asia/Manila'));
            $makeArticle('Dec Top 2', 'Published', 140, Carbon::create(2026, 12, 2, 9, 0, 0, 'Asia/Manila'));
            $makeArticle('Nov High Story', 'Published', 999, Carbon::create(2026, 11, 20, 9, 0, 0, 'Asia/Manila'));
            $makeArticle('Jul Window Edge', 'Published', 45, Carbon::create(2026, 7, 1, 0, 5, 0, 'Asia/Manila'));
            $makeArticle('Oct Archived', 'Archived', 15, Carbon::create(2026, 10, 10, 9, 0, 0, 'Asia/Manila'), true);

            // Outside 6-month window or ineligible
            $makeArticle('June Outside Window', 'Published', 5000, Carbon::create(2026, 6, 30, 23, 59, 0, 'Asia/Manila'));
            $makeArticle('Dec Archived Ineligible', 'Published', 800, Carbon::create(2026, 12, 11, 9, 0, 0, 'Asia/Manila'), true);
            $makeArticle('Dec Pending', 'Pending Review', 700, Carbon::create(2026, 12, 12, 9, 0, 0, 'Asia/Manila'));
            $makeArticle('Dec Draft', 'Draft', 600, Carbon::create(2026, 12, 13, 9, 0, 0, 'Asia/Manila'));
            $makeArticle('Other Staffer Dec', 'Published', 9000, Carbon::create(2026, 12, 14, 9, 0, 0, 'Asia/Manila'), false, $this->secondStaffer);

            $res = $this->actingAs($this->staffer)->getJson('/api/staffer/dashboard');
            $res->assertOk()
                // 310 + 140 + 999 + 45 + 15 + 800 = 2309 (excludes June, Pending, Draft, Other Staffer)
                ->assertJsonPath('metrics.totalViews', 2309)
                ->assertJsonPath('metrics.currentMonthLabel', 'December 2026')
                ->assertJsonCount(6, 'monthlyTrend')
                ->assertJsonCount(5, 'mostViewedThisMonth');

            // Top 5 published non-archived articles of this staffer ordered by views desc
            $topTitles = array_column($res->json('mostViewedThisMonth'), 'title');
            $this->assertSame([
                'June Outside Window',
                'Nov High Story',
                'Dec Top 1',
                'Dec Top 2',
                'Jul Window Edge',
            ], $topTitles);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_staffer_submissions_filters_work_for_all_pending_revision_and_published(): void
    {
        $pureDraft = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Pure Draft Article',
            'excerpt' => 'Draft summary',
            'content' => '<p>Draft body</p>',
            'status' => 'Draft',
        ]);

        $returnedForRevision = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Returned By Officer Article',
            'excerpt' => 'Revision summary',
            'content' => '<p>Revision body</p>',
            'status' => 'Pending Review',
        ]);

        $this->actingAs($this->officer)
            ->postJson('/api/officer/staffer-submissions/' . $returnedForRevision->id . '/draft', [
                'remarks' => 'Please revise the lead paragraph.',
            ])
            ->assertOk();

        $pending = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Awaiting Review Story',
            'excerpt' => 'Pending summary',
            'content' => '<p>Pending body</p>',
            'status' => 'Pending Review',
        ]);

        $published = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Live Published Story',
            'excerpt' => 'Published summary',
            'content' => '<p>Published body</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        $foreign = Article::create([
            'user_id' => $this->secondStaffer->id,
            'created_by' => $this->secondStaffer->id,
            'category_id' => $this->category->id,
            'title' => 'Second Staffer Revision',
            'excerpt' => 'Foreign summary',
            'content' => '<p>Foreign body</p>',
            'status' => 'Draft',
            'remarks' => 'Foreign remarks',
        ]);

        // All submissions (4 owned, excludes secondStaffer's article)
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?status=all')
            ->assertOk()
            ->assertJsonCount(4, 'submissions')
            ->assertJsonMissing(['id' => $foreign->id]);

        // For Revision includes returnedForRevision and excludes pureDraft
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?status=revision')
            ->assertOk()
            ->assertJsonCount(1, 'submissions')
            ->assertJsonFragment(['id' => $returnedForRevision->id, 'isForRevision' => true])
            ->assertJsonMissing(['id' => $pureDraft->id]);

        // Pending filter
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?status=pending')
            ->assertOk()
            ->assertJsonCount(1, 'submissions')
            ->assertJsonFragment(['id' => $pending->id]);

        // Drafts filter in Manage My Articles includes ONLY pure saved drafts (excludes returned-for-revision)
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?status=drafts')
            ->assertOk()
            ->assertJsonCount(1, 'submissions')
            ->assertJsonFragment(['id' => $pureDraft->id])
            ->assertJsonMissing(['id' => $returnedForRevision->id]);

        // Submit Article Drafts tab includes ONLY pure saved drafts (excludes returned-for-revision)
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/submit-article')
            ->assertOk()
            ->assertJsonCount(1, 'drafts')
            ->assertJsonPath('drafts.0.id', $pureDraft->id)
            ->assertJsonMissing(['title' => 'Returned By Officer Article']);

        // Staffer can still open the returned-for-revision article directly via draft_id to revise it
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/submit-article?draft_id=' . $returnedForRevision->id)
            ->assertOk()
            ->assertJsonPath('editingDraft.id', $returnedForRevision->id)
            ->assertJsonPath('editingDraft.isForRevision', true);

        // Staffer dashboard Drafts metric counts ONLY pure saved drafts
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/dashboard')
            ->assertOk()
            ->assertJsonPath('metrics.drafts', 1);

        // Published filter
        $this->actingAs($this->staffer)
            ->getJson('/api/staffer/my-submissions?status=published')
            ->assertOk()
            ->assertJsonCount(1, 'submissions')
            ->assertJsonFragment(['id' => $published->id]);
    }

    public function test_staffer_new_article_draft_and_submit_upload_cover_image_to_cloudinary(): void
    {
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');
        $draftCover = UploadedFile::fake()->createWithContent('staffer-draft-cover.png', $tinyPng);

        $mockUploadService = Mockery::mock(ImageUploadService::class);
        $mockUploadService->shouldReceive('uploadImage')
            ->once()
            ->withArgs(fn ($file, $folder) => $file instanceof UploadedFile && $folder === 'the-lens/staging/photos')
            ->andReturn([
                'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v1234567/the-lens/staging/photos/staffer_draft_cover.png',
                'public_id' => 'the-lens/staging/photos/staffer_draft_cover',
                'url' => 'https://res.cloudinary.com/demo/image/upload/v1234567/the-lens/staging/photos/staffer_draft_cover.png',
            ]);
        $this->app->instance(ImageUploadService::class, $mockUploadService);

        $draftRes = $this->actingAs($this->staffer)->post('/api/staffer/submit-article', [
            'title' => 'Staffer Cloudinary Draft',
            'category_id' => $this->category->id,
            'excerpt' => 'Cloudinary cover draft excerpt.',
            'content' => '<p>Cloudinary draft content.</p>',
            'status' => 'Draft',
            'action' => 'draft',
            'cover_image' => $draftCover,
            'cover_title' => 'Campus Mural Photo',
        ]);

        $draftRes->assertOk();
        $draftId = (int) $draftRes->json('article.id');
        $returnedDraftUrl = (string) $draftRes->json('article.image');
        $this->assertStringStartsWith('https://res.cloudinary.com/demo/image/upload/', $returnedDraftUrl);
        $this->assertStringContainsString('the-lens/staging/photos/staffer_draft_cover.png', $returnedDraftUrl);
        $this->assertStringNotContainsString('/uploads/photos/', $returnedDraftUrl);

        $coverRecord = ArticleImage::where('article_id', $draftId)->where('is_cover', true)->firstOrFail();
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v1234567/the-lens/staging/photos/staffer_draft_cover.png', $coverRecord->file_url);
        $this->assertSame('the-lens/staging/photos/staffer_draft_cover', $coverRecord->public_id);
        $this->assertSame('pending', $coverRecord->status);
    }

    public function test_staffer_editing_draft_with_replaced_cover_uploads_new_cloudinary_asset(): void
    {
        $tinyPng = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGAWjR9awAAAABJRU5ErkJggg==');

        $draft = Article::create([
            'user_id' => $this->staffer->id,
            'created_by' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Existing Staffer Draft',
            'excerpt' => 'Initial excerpt.',
            'content' => '<p>Initial content.</p>',
            'status' => 'Draft',
        ]);

        $oldCover = ArticleImage::create([
            'article_id' => $draft->id,
            'uploader_id' => $this->staffer->id,
            'title' => 'Old Cover',
            'image_type' => 'photo',
            'status' => 'pending',
            'file_url' => 'https://res.cloudinary.com/demo/image/upload/v1000/the-lens/photos/old_cover.png',
            'public_id' => 'the-lens/photos/old_cover',
            'is_cover' => true,
        ]);

        $replacementCover = UploadedFile::fake()->createWithContent('staffer-replacement.png', $tinyPng);

        $mockUploadService = Mockery::mock(ImageUploadService::class);
        $mockUploadService->shouldReceive('uploadImage')
            ->once()
            ->withArgs(fn ($file, $folder) => $file instanceof UploadedFile && $folder === 'the-lens/staging/photos')
            ->andReturn([
                'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v2000/the-lens/staging/photos/replaced_cover.png',
                'public_id' => 'the-lens/staging/photos/replaced_cover',
                'url' => 'https://res.cloudinary.com/demo/image/upload/v2000/the-lens/staging/photos/replaced_cover.png',
            ]);
        $this->app->instance(ImageUploadService::class, $mockUploadService);

        $submitRes = $this->actingAs($this->staffer)->post('/api/staffer/submit-article', [
            'article_id' => $draft->id,
            'title' => 'Updated Staffer Submission',
            'category_id' => $this->category->id,
            'excerpt' => 'Updated excerpt.',
            'content' => '<p>Updated submission content.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'cover_image' => $replacementCover,
            'cover_title' => 'Replacement Campus Photo',
        ]);

        $submitRes->assertStatus(201);
        $returnedSubmitUrl = (string) $submitRes->json('article.image');
        $this->assertStringStartsWith('https://res.cloudinary.com/demo/image/upload/', $returnedSubmitUrl);
        $this->assertStringContainsString('the-lens/staging/photos/replaced_cover.png', $returnedSubmitUrl);
        $this->assertStringNotContainsString('/uploads/photos/', $returnedSubmitUrl);

        $oldCover->refresh();
        $this->assertFalse((bool) $oldCover->is_cover);

        $activeCover = ArticleImage::where('article_id', $draft->id)->where('is_cover', true)->firstOrFail();
        $this->assertSame('https://res.cloudinary.com/demo/image/upload/v2000/the-lens/staging/photos/replaced_cover.png', $activeCover->file_url);
        $this->assertSame('the-lens/staging/photos/replaced_cover', $activeCover->public_id);

        // Verify My Submissions displays the active Cloudinary URL
        $subRes = $this->actingAs($this->staffer)->getJson('/api/staffer/my-submissions?status=pending');
        $subRes->assertOk();
        $found = collect($subRes->json('submissions'))->firstWhere('id', $draft->id);
        $this->assertNotNull($found);
        $this->assertStringContainsString('the-lens/staging/photos/replaced_cover.png', (string) $found['image']);
    }

    public function test_staffer_submit_article_cover_upload_allows_up_to_30mb_and_rejects_above(): void
    {
        $draftCover = UploadedFile::fake()->create('staffer-12mb-draft.png', 12288, 'image/png');
        $allowedCover = UploadedFile::fake()->create('staffer-30mb-cover.png', 30720, 'image/png');

        $mockUploadService = Mockery::mock(ImageUploadService::class);
        $mockUploadService->shouldReceive('uploadImage')
            ->twice()
            ->withArgs(fn ($file, $folder) => $file instanceof UploadedFile && $folder === 'the-lens/staging/photos')
            ->andReturn([
                'secure_url' => 'https://res.cloudinary.com/demo/image/upload/v3000/the-lens/staging/photos/staffer_30mb.png',
                'public_id' => 'the-lens/staging/photos/staffer_30mb',
                'url' => 'https://res.cloudinary.com/demo/image/upload/v3000/the-lens/staging/photos/staffer_30mb.png',
            ]);
        $this->app->instance(ImageUploadService::class, $mockUploadService);

        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Staffer 12MB Draft Story',
            'category_id' => $this->category->id,
            'excerpt' => 'Draft under 30MB.',
            'content' => '<p>Staffer draft body.</p>',
            'status' => 'Draft',
            'action' => 'draft',
            'cover_image' => $draftCover,
        ])->assertOk();

        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Staffer 30MB Cover Story',
            'category_id' => $this->category->id,
            'excerpt' => 'Staffer cover at 30MB.',
            'content' => '<p>Staffer 30MB story body.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'cover_image' => $allowedCover,
        ])->assertStatus(201);

        $oversizedCover = UploadedFile::fake()->create('staffer-31mb-cover.png', 30721, 'image/png');
        $this->actingAs($this->staffer)->postJson('/api/staffer/submit-article', [
            'title' => 'Staffer Over 30MB Cover Story',
            'category_id' => $this->category->id,
            'excerpt' => 'Too big.',
            'content' => '<p>Body.</p>',
            'status' => 'Pending Review',
            'action' => 'submit',
            'cover_image' => $oversizedCover,
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cover_image'])
            ->assertJsonPath('errors.cover_image.0', 'The image must not exceed 30MB.');
    }
}
