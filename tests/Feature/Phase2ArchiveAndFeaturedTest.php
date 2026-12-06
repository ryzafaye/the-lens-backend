<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use Database\Seeders\DatabaseSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class Phase2ArchiveAndFeaturedTest extends TestCase
{
    use RefreshDatabase;

    protected Category $newsCategory;
    protected User $officer;
    protected User $otherOfficer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(DatabaseSeeder::class);
        $this->newsCategory = Category::where('name', 'News')->firstOrFail();
        $this->officer = User::where('student_number', '2026-00012-BN-0')->firstOrFail(); // News Head
        $this->otherOfficer = User::where('student_number', '2026-00010-BN-0')->firstOrFail(); // Editor-in-Chief
    }

    public function test_auto_archive_command_archives_articles_three_years_or_older(): void
    {
        $oldHeadline = Article::create([
            'title' => 'Legacy Three Year Dispatch',
            'slug' => 'legacy-three-year-dispatch',
            'excerpt' => 'Published over 3 years ago.',
            'content' => '<p>Old story body.</p>',
            'status' => 'Published',
            'user_id' => $this->officer->id,
            'category_id' => $this->newsCategory->id,
            'is_archived' => false,
            'is_featured' => true,
            'published_at' => now()->subYears(3)->subDays(2),
        ]);

        $recentHeadline = Article::create([
            'title' => 'Recent Campus Story',
            'slug' => 'recent-campus-story',
            'excerpt' => 'Published last week.',
            'content' => '<p>Fresh story body.</p>',
            'status' => 'Published',
            'user_id' => $this->officer->id,
            'category_id' => $this->newsCategory->id,
            'is_archived' => false,
            'is_featured' => false,
            'published_at' => now()->subDays(7),
        ]);

        $this->artisan('articles:auto-archive')
            ->assertSuccessful();

        $oldHeadline->refresh();
        $recentHeadline->refresh();

        $this->assertTrue((bool) $oldHeadline->is_archived);
        $this->assertNotNull($oldHeadline->archived_at);
        $this->assertFalse((bool) $oldHeadline->is_featured);
        $this->assertSame('Published', $oldHeadline->status);

        $this->assertFalse((bool) $recentHeadline->is_archived);
        $this->assertNull($recentHeadline->archived_at);
    }

    public function test_featured_top_headline_selection_enforces_single_active_featured_with_latest_fallback(): void
    {
        $first = Article::create([
            'title' => 'Older Featured Candidate',
            'slug' => 'older-featured-candidate',
            'excerpt' => 'First published story.',
            'content' => '<p>First body.</p>',
            'status' => 'Published',
            'user_id' => $this->officer->id,
            'category_id' => $this->newsCategory->id,
            'is_archived' => false,
            'is_featured' => false,
            'published_at' => now()->subDays(3),
        ]);

        $second = Article::create([
            'title' => 'Newest Active Headline',
            'slug' => 'newest-active-headline',
            'excerpt' => 'Latest published story.',
            'content' => '<p>Second body.</p>',
            'status' => 'Published',
            'user_id' => $this->otherOfficer->id,
            'category_id' => $this->newsCategory->id,
            'is_archived' => false,
            'is_featured' => false,
            'published_at' => now()->subHour(),
        ]);

        // Without any manually featured article, homepage hero falls back to latest active published
        $homeDefault = $this->getJson('/api/public/home');
        $homeDefault->assertOk()
            ->assertJsonPath('props.featuredArticle.id', $second->id);

        // Officer features the older story as Homepage Top Headline
        $pinFirst = $this->actingAs($this->officer)
            ->postJson('/api/officer/manage-articles/' . $first->id . '/feature', [
                'featured' => true,
            ]);
        $pinFirst->assertOk()
            ->assertJsonPath('isFeatured', true);

        $homePinned = $this->getJson('/api/public/home');
        $homePinned->assertOk()
            ->assertJsonPath('props.featuredArticle.id', $first->id)
            ->assertJsonPath('props.featuredArticle.isFeatured', true);

        // Write & direct-publish a 3rd article as Top Headline -> clears previous featured
        $publishThird = $this->actingAs($this->otherOfficer)->post('/api/officer/write-article', [
            'title' => 'Third Exclusive Top Headline',
            'category_id' => $this->newsCategory->id,
            'excerpt' => 'Exclusive headline.',
            'content' => '<p>Exclusive content.</p>',
            'status' => 'Published',
            'action' => 'publish',
            'is_featured' => '1',
        ]);
        $publishThird->assertStatus(201);

        $third = Article::where('title', 'Third Exclusive Top Headline')->firstOrFail();
        $first->refresh();

        $this->assertFalse((bool) $first->is_featured);
        $this->assertTrue((bool) $third->is_featured);

        $homeThird = $this->getJson('/api/public/home');
        $homeThird->assertOk()
            ->assertJsonPath('props.featuredArticle.id', $third->id);

        // Archiving the featured article unpins it and homepage falls back to newest remaining active article
        $this->actingAs($this->officer)
            ->postJson('/api/officer/manage-articles/' . $third->id . '/archive')
            ->assertOk();

        $third->refresh();
        $this->assertFalse((bool) $third->is_featured);
        $this->assertTrue((bool) $third->is_archived);
        $this->assertNotNull($third->archived_at);
        $this->assertSame('Published', $third->status);

        $homeFallbackAfterArchive = $this->getJson('/api/public/home');
        $homeFallbackAfterArchive->assertOk()
            ->assertJsonPath('props.featuredArticle.id', $second->id);
    }

    public function test_archived_articles_and_trash_visibility_across_public_and_officer_endpoints(): void
    {
        $article = Article::create([
            'title' => 'Archive Visibility Subject',
            'slug' => 'archive-visibility-subject',
            'excerpt' => 'Visibility check.',
            'content' => '<p>Visibility check body.</p>',
            'status' => 'Published',
            'user_id' => $this->officer->id,
            'category_id' => $this->newsCategory->id,
            'is_archived' => false,
            'published_at' => now()->subDay(),
        ]);

        // Archive sets is_archived = true, keeps status = 'Published', sets archived_at
        $this->actingAs($this->officer)
            ->postJson('/api/officer/manage-articles/' . $article->id . '/archive')
            ->assertOk();

        $article->refresh();
        $this->assertTrue((bool) $article->is_archived);
        $this->assertSame('Published', $article->status);
        $this->assertNotNull($article->archived_at);

        // Excluded from active category feed, present in /api/public/archive, readable directly & via search
        $catFeedIds = collect($this->getJson('/api/public/category/news')->json('props.articles'))->pluck('id')->all();
        $this->assertNotContains($article->id, $catFeedIds);

        $archiveIds = collect($this->getJson('/api/public/archive')->json('props.articles'))->pluck('id')->all();
        $this->assertContains($article->id, $archiveIds);

        $searchIds = collect($this->getJson('/api/public/search?q=Visibility')->json('props.articles'))->pluck('id')->all();
        $this->assertContains($article->id, $searchIds);

        $this->getJson('/api/public/article/' . $article->slug)
            ->assertOk()
            ->assertJsonPath('props.article.isArchived', true);

        // Moving to Trash hides from archive, search, and direct article view (404)
        $this->actingAs($this->officer)
            ->deleteJson('/api/officer/manage-articles/' . $article->id)
            ->assertOk();

        $this->assertNotContains(
            $article->id,
            collect($this->getJson('/api/public/archive')->json('props.articles'))->pluck('id')->all()
        );
        $this->assertNotContains(
            $article->id,
            collect($this->getJson('/api/public/search?q=Visibility')->json('props.articles'))->pluck('id')->all()
        );
        $this->getJson('/api/public/article/' . $article->slug)->assertNotFound();
    }
}
