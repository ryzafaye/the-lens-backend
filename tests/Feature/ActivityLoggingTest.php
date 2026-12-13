<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class ActivityLoggingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    public function test_activity_logs_table_has_normalized_columns_and_no_legacy_columns(): void
    {
        $this->assertTrue(Schema::hasColumns('activity_logs', [
            'id',
            'user_id',
            'action',
            'subject_type',
            'subject_id',
            'subject_name',
            'created_at',
        ]));

        foreach (['entity_type', 'entity_id', 'updated_at', 'causer_name', 'causer_role', 'remarks'] as $legacyCol) {
            $this->assertFalse(Schema::hasColumn('activity_logs', $legacyCol));
        }
    }

    public function test_draft_operations_do_not_create_activity_logs(): void
    {
        $officer = User::where('student_number', '2026-00001-BN-0')->firstOrFail();
        $category = Category::firstOrFail();

        $draftResp = $this->actingAs($officer)->postJson('/api/officer/write-article', [
            'title' => 'Unlogged Draft Headline',
            'category_id' => $category->id,
            'excerpt' => 'Draft summary',
            'content' => '<p>Draft body text.</p>',
            'status' => 'Draft',
            'action' => 'draft',
        ])->assertStatus(200);

        $draftId = $draftResp->json('article.id');
        $this->assertEquals(0, ActivityLog::count());

        $this->actingAs($officer)->postJson('/api/officer/write-article', [
            'article_id' => $draftId,
            'title' => 'Edited Unlogged Draft',
            'category_id' => $category->id,
            'excerpt' => 'Updated draft summary',
            'content' => '<p>Updated draft body text.</p>',
            'status' => 'Draft',
            'action' => 'draft',
        ])->assertStatus(200);

        $this->assertEquals(0, ActivityLog::count());

        $this->actingAs($officer)->deleteJson("/api/officer/drafts/{$draftId}")->assertStatus(200);
        $this->assertEquals(0, ActivityLog::count());

        // Deleting a draft via manage-articles also does not log
        $draft2 = Article::create([
            'user_id' => $officer->id,
            'category_id' => $category->id,
            'title' => 'Second Draft',
            'slug' => 'second-draft',
            'excerpt' => 'Excerpt',
            'content' => '<p>Body</p>',
            'status' => 'Draft',
        ]);

        $this->actingAs($officer)->deleteJson("/api/officer/manage-articles/{$draft2->id}")->assertStatus(200);
        $this->assertDatabaseMissing('articles', ['id' => $draft2->id]);
        $this->assertEquals(0, ActivityLog::count());
    }

    public function test_editorial_account_and_transparency_actions_log_cleanly(): void
    {
        $president = User::where('student_number', '2026-00001-BN-0')->firstOrFail();
        $treasurer = User::where('student_number', '2026-00006-BN-0')->firstOrFail();
        $stafferRole = Role::where('role_name', 'Staffer')->firstOrFail();
        $category = Category::firstOrFail();

        // 1. Publish + Archive + Unarchive + Edit + Permanently Delete Article
        $pubResp = $this->actingAs($president)->postJson('/api/officer/write-article', [
            'title' => 'Campus Summit Opens',
            'category_id' => $category->id,
            'excerpt' => 'Summary text.',
            'content' => '<p>Full body text for campus summit.</p>',
            'status' => 'Published',
            'action' => 'publish',
        ])->assertStatus(201);

        $articleId = $pubResp->json('article.id');
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $president->id,
            'action' => 'Published Article',
            'subject_type' => 'Article',
            'subject_id' => $articleId,
            'subject_name' => 'Campus Summit Opens',
        ]);

        $this->actingAs($president)->postJson("/api/officer/manage-articles/{$articleId}/archive")->assertStatus(200);
        $this->assertDatabaseHas('activity_logs', [
            'action' => 'Archived Article',
            'subject_id' => $articleId,
        ]);

        // 2. Account Management (Created Account)
        $accResp = $this->actingAs($president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2026-00099-BN-0',
            'full_name' => 'New Logged Member',
            'email' => 'new.logged.member@iskolarngbayan.pup.edu.ph',
            'role_id' => $stafferRole->id,
        ])->assertStatus(200);

        $newUserId = $accResp->json('officer.id');
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $president->id,
            'action' => 'Created Account',
            'subject_type' => 'User',
            'subject_id' => $newUserId,
            'subject_name' => 'New Logged Member',
        ]);

        // 3. Transparency Document (Uploaded Transparency Document)
        $docResp = $this->actingAs($treasurer)->postJson('/api/officer/transparency', [
            'title' => 'Annual Audit Report',
            'school_year' => '2026-2027',
            'google_doc_url' => 'https://docs.google.com/document/d/1AbCDefGhIjkLmNoPqRsTuVwXyZ0123456/edit',
        ])->assertStatus(201);

        $docId = $docResp->json('record.id');
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $treasurer->id,
            'action' => 'Uploaded Transparency Document',
            'subject_type' => 'Transparency Document',
            'subject_id' => $docId,
            'subject_name' => 'Annual Audit Report',
        ]);

        // 4. Feedback Viewed logs cleanly
        $feedback = \App\Models\Feedback::create([
            'name' => 'Student Reader',
            'email' => 'reader@example.com',
            'subject' => 'Editorial Suggestion',
            'message' => 'Consider covering campus elections.',
            'is_read' => false,
        ]);

        $this->actingAs($president)->patchJson("/api/officer/feedback-inbox/{$feedback->id}/read")->assertStatus(200);
        $this->assertDatabaseHas('activity_logs', [
            'user_id' => $president->id,
            'action' => 'Viewed Feedback',
            'subject_type' => 'Feedback',
            'subject_id' => $feedback->id,
            'subject_name' => 'Editorial Suggestion',
        ]);

        // 5. Activity Logs API returns normalized user/role + subject fields
        $logsResp = $this->actingAs($president)->getJson('/api/officer/activity-logs')->assertStatus(200);
        $first = $logsResp->json('0');
        $this->assertNotNull($first['user']['full_name'] ?? null);
        $this->assertNotNull($first['user']['role']['role_name'] ?? null);
        $this->assertArrayHasKey('subject_type', $first);
        $this->assertArrayHasKey('subject_name', $first);
        $this->assertArrayHasKey('created_at', $first);
    }
}
