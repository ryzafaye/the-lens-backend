<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ManageArticlesTest extends TestCase
{
    use RefreshDatabase;

    private User $president;
    private User $eic;
    private User $staffer;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();

        $presRole = Role::firstOrCreate(['role_name' => 'President']);
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $stafferRole = Role::firstOrCreate(['role_name' => 'Staffer']);

        $this->president = User::create([
            'role_id' => $presRole->id,
            'full_name' => 'President User',
            'student_number' => '2023-11111-BN-0',
            'email' => 'president@lens.test',
            'password' => bcrypt('password123'),
        ]);

        $this->eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'EIC User',
            'student_number' => '2023-22222-BN-0',
            'email' => 'eic@lens.test',
            'password' => bcrypt('password123'),
        ]);

        $this->staffer = User::create([
            'role_id' => $stafferRole->id,
            'full_name' => 'Staffer User',
            'student_number' => '2023-33333-BN-0',
            'email' => 'staffer@lens.test',
            'password' => bcrypt('password123'),
        ]);

        $this->category = Category::firstOrCreate([
            'name' => 'News',
            'slug' => 'news',
        ]);
    }

    public function test_only_published_unpublished_archived_and_trashed_articles_appear_in_officer_manage_articles(): void
    {
        Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Published Campus News',
            'slug' => 'published-campus-news',
            'excerpt' => 'A published news piece.',
            'content' => 'Full story body.',
            'status' => 'Published',
            'is_archived' => false,
            'published_at' => now(),
        ]);

        Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Archived History Piece',
            'slug' => 'archived-history-piece',
            'excerpt' => 'An archived piece.',
            'content' => 'Old story body.',
            'status' => 'archived',
            'is_archived' => true,
            'published_at' => now()->subMonths(2),
        ]);

        Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Secret Draft Investigation',
            'slug' => 'secret-draft-investigation',
            'excerpt' => 'Not published yet.',
            'content' => 'Draft content.',
            'status' => 'Draft',
            'is_archived' => false,
        ]);

        Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Pending Staffer Review Story',
            'slug' => 'pending-staffer-review-story',
            'excerpt' => 'Under officer review.',
            'content' => 'Review content.',
            'status' => 'Pending Review',
            'is_archived' => false,
        ]);

        $response = $this->actingAs($this->president)->getJson('/api/officer/manage-articles');

        $response->assertStatus(200);
        $titles = collect($response->json('articles'))->pluck('title');
        $this->assertTrue($titles->contains('Published Campus News'));
        $this->assertTrue($titles->contains('Archived History Piece'));
        $this->assertFalse($titles->contains('Secret Draft Investigation'));
        $this->assertFalse($titles->contains('Pending Staffer Review Story'));
    }

    public function test_officer_can_archive_unarchive_edit_and_trash_articles(): void
    {
        $article = Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'Article to Manage',
            'slug' => 'article-to-manage',
            'excerpt' => 'Test excerpt.',
            'content' => 'Test content.',
            'status' => 'Published',
            'is_archived' => false,
            'published_at' => now(),
        ]);

        $this->actingAs($this->president)->postJson("/api/officer/manage-articles/{$article->id}/archive")->assertStatus(200);
        $article->refresh();
        $this->assertTrue((bool) $article->is_archived);

        $this->actingAs($this->president)->postJson("/api/officer/manage-articles/{$article->id}/unarchive")->assertStatus(200);
        $article->refresh();
        $this->assertFalse((bool) $article->is_archived);
        $this->assertSame('Published', $article->status);

        $this->actingAs($this->eic)->putJson("/api/officer/manage-articles/{$article->id}", [
            'title' => 'Updated EIC Headline Title',
            'excerpt' => 'Updated excerpt text.',
            'content' => 'Updated body content describing university developments in full detail.',
        ])->assertStatus(200);

        $article->refresh();
        $this->assertSame('Updated EIC Headline Title', $article->title);

        $this->actingAs($this->eic)->deleteJson("/api/officer/manage-articles/{$article->id}")->assertStatus(200);
        $this->assertDatabaseMissing('articles', ['id' => $article->id]);
    }
}
