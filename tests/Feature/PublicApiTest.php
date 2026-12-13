<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PublicApiTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate([
            'role_name' => 'Staffer',
        ]);

        $this->user = User::create([
            'role_id' => $role->id,
            'full_name' => 'Jane Journalist',
            'student_number' => '2023-00099-BN-0',
            'email' => 'jane@lens.test',
            'password' => bcrypt('password123'),
        ]);

        $this->category = Category::firstOrCreate(['id' => 1], [
            'name' => 'News',
            'slug' => 'news',
        ]);

        $this->article = Article::create([
            'title' => 'Campus Wins National Debate Cup',
            'slug' => 'campus-wins-national-debate-cup',
            'excerpt' => 'Biñan campus debate team secured top honors.',
            'content' => '<p>Biñan campus debate team secured top honors at the national championships.</p>',
            'status' => 'Published',
            'user_id' => $this->user->id,
            'category_id' => $this->category->id,
            'is_archived' => false,
            'views' => 15,
            'shares' => 3,
            'published_at' => now(),
        ]);
    }

    public function test_public_home_api_returns_expected_structure(): void
    {
        $response = $this->getJson('/api/public/home');
        $response->assertOk()
            ->assertJsonStructure([
                'props' => [
                    'featuredArticle',
                    'latestArticles',
                    'moreStories',
                    'categorySections',
                ],
            ]);
    }

    public function test_public_category_api_returns_category_articles(): void
    {
        $response = $this->getJson('/api/public/category/news');
        $response->assertOk()
            ->assertJsonStructure([
                'props' => [
                    'currentCategory' => ['id', 'name', 'slug', 'description'],
                    'articles',
                    'pagination',
                    'total',
                ],
            ]);
        $this->assertEquals('News', $response->json('props.currentCategory.name'));
    }

    public function test_public_category_latest_returns_articles(): void
    {
        $response = $this->getJson('/api/public/category/latest');
        $response->assertOk()
            ->assertJsonPath('props.currentCategory.slug', 'latest');
    }

    public function test_public_article_api_returns_article_without_incrementing_views(): void
    {
        $initialViews = $this->article->views;
        $response = $this->getJson('/api/public/article/' . $this->article->slug);
        $response->assertOk()
            ->assertJsonPath('props.article.title', 'Campus Wins National Debate Cup')
            ->assertJsonPath('props.article.views', $initialViews);

        $this->assertEquals($initialViews, $this->article->fresh()->views);
    }

    public function test_public_article_view_endpoint_deduplicates_within_60_minutes_and_filters_bots(): void
    {
        $initialViews = (int) $this->article->views;
        $originalUpdatedAt = $this->article->updated_at?->toDateTimeString();
        $browserUa = 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/125.0.0.0 Safari/537.36';

        // Prime article GET cache first so we verify cache update on view increment.
        $this->getJson('/api/public/article/' . $this->article->slug)->assertOk();

        // Empty User-Agent is ignored without incrementing.
        $this->withHeaders(['User-Agent' => ''])
            ->postJson('/api/public/articles/' . $this->article->slug . '/view')
            ->assertOk()
            ->assertJson([
                'views' => $initialViews,
                'counted' => false,
            ]);

        // Common crawler / link preview / CLI user-agents are ignored.
        foreach (['facebookexternalhit/1.1', 'Googlebot/2.1', 'curl/8.4.0', 'PostmanRuntime/7.39.0'] as $botUa) {
            $this->withHeaders(['User-Agent' => $botUa])
                ->postJson('/api/public/articles/' . $this->article->slug . '/view')
                ->assertOk()
                ->assertJson([
                    'views' => $initialViews,
                    'counted' => false,
                ]);
        }

        // First real reader visit increments views and updates cached article payload.
        $this->withHeaders([
            'User-Agent' => $browserUa,
            'X-Device-Id' => 'device-uuid-1',
        ])
            ->postJson('/api/public/articles/' . $this->article->slug . '/view')
            ->assertOk()
            ->assertJson([
                'views' => $initialViews + 1,
                'counted' => true,
            ]);

        $this->assertEquals($initialViews + 1, (int) $this->article->fresh()->views);
        $this->assertEquals($originalUpdatedAt, $this->article->fresh()->updated_at?->toDateTimeString());

        // Cached GET reflects updated view count without incrementing again.
        $this->getJson('/api/public/article/' . $this->article->slug)
            ->assertOk()
            ->assertJsonPath('props.article.views', $initialViews + 1);

        // Repeat visit from same device within 60 minutes (e.g. at 31 min) is silently deduplicated with 200 OK.
        $this->travel(31)->minutes();
        $this->withHeaders([
            'User-Agent' => $browserUa,
            'X-Device-Id' => 'device-uuid-1',
        ])
            ->postJson('/api/public/articles/' . $this->article->slug . '/view')
            ->assertOk()
            ->assertJson([
                'views' => $initialViews + 1,
                'counted' => false,
            ]);

        // Distinct device on the same shared campus IP counts as a new view.
        $this->withHeaders([
            'User-Agent' => $browserUa,
            'X-Device-Id' => 'device-uuid-2',
        ])
            ->postJson('/api/public/articles/' . $this->article->slug . '/view')
            ->assertOk()
            ->assertJson([
                'views' => $initialViews + 2,
                'counted' => true,
            ]);

        // After full 60-minute cooldown expires (31 + 30 = 61 min), device-uuid-1 can be counted again.
        $this->travel(30)->minutes();
        $this->withHeaders([
            'User-Agent' => $browserUa,
            'X-Device-Id' => 'device-uuid-1',
        ])
            ->postJson('/api/public/articles/' . $this->article->slug . '/view')
            ->assertOk()
            ->assertJson([
                'views' => $initialViews + 3,
                'counted' => true,
            ]);
    }

    public function test_public_article_share_deduplicates_within_60_minutes_per_device(): void
    {
        $initialShares = (int) $this->article->shares;

        // First share (e.g. Share to Facebook) increments count.
        $this->withHeaders(['X-Device-Id' => 'share-device-1'])
            ->postJson('/api/public/article/' . $this->article->id . '/share')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'shares' => $initialShares + 1,
                'counted' => true,
            ]);

        // Second share (e.g. Copy Link) within 60 min from same device returns 200 OK silently without incrementing.
        $this->withHeaders(['X-Device-Id' => 'share-device-1'])
            ->postJson('/api/public/article/' . $this->article->id . '/share')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'shares' => $initialShares + 1,
                'counted' => false,
            ]);

        // Distinct device on the same shared IP increments normally.
        $this->withHeaders(['X-Device-Id' => 'share-device-2'])
            ->postJson('/api/public/article/' . $this->article->id . '/share')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'shares' => $initialShares + 2,
                'counted' => true,
            ]);

        $this->assertEquals($initialShares + 2, (int) $this->article->fresh()->shares);

        // After 61 minutes, share-device-1 can increment again.
        $this->travel(61)->minutes();
        $this->withHeaders(['X-Device-Id' => 'share-device-1'])
            ->postJson('/api/public/article/' . $this->article->id . '/share')
            ->assertOk()
            ->assertJson([
                'success' => true,
                'shares' => $initialShares + 3,
                'counted' => true,
            ]);
    }

    public function test_public_article_like_and_unlike_updates_likes(): void
    {
        $initialLikes = (int) ($this->article->likes ?? 0);

        $likeRes = $this->postJson('/api/public/article/' . $this->article->id . '/like', ['liked' => true]);
        $likeRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('likes', $initialLikes + 1);

        $unlikeRes = $this->postJson('/api/public/article/' . $this->article->id . '/like', ['liked' => false]);
        $unlikeRes->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('likes', $initialLikes);
    }

    public function test_public_archives_and_search_cover_three_year_cutoff_and_archived_published_articles(): void
    {
        $officerArchived = Article::create([
            'title' => 'Campus Archived Dispatch',
            'slug' => 'campus-archived-dispatch',
            'excerpt' => 'Archived manually by officers.',
            'content' => '<p>Archived content.</p>',
            'status' => 'Published',
            'user_id' => $this->user->id,
            'category_id' => $this->category->id,
            'is_archived' => true,
            'archived_at' => now()->subDays(2),
            'published_at' => now()->subDays(5),
        ]);

        $agedArticle = Article::create([
            'title' => 'Campus Three Year Old Dispatch',
            'slug' => 'campus-three-year-old-dispatch',
            'excerpt' => 'Automatically archived due to 3-year age.',
            'content' => '<p>Old published content.</p>',
            'status' => 'Published',
            'user_id' => $this->user->id,
            'category_id' => $this->category->id,
            'is_archived' => false,
            'published_at' => now()->subYears(3)->subDay(),
        ]);

        $unpublishedHidden = Article::create([
            'title' => 'Campus Unpublished Story',
            'slug' => 'campus-unpublished-story',
            'excerpt' => 'Should stay hidden from search and direct view.',
            'content' => '<p>Private.</p>',
            'status' => 'Unpublished',
            'user_id' => $this->user->id,
            'category_id' => $this->category->id,
            'is_archived' => false,
            'published_at' => null,
        ]);

        $response = $this->getJson('/api/public/archive?category=News');
        $response->assertOk()
            ->assertJsonStructure([
                'props' => [
                    'articles',
                    'pagination',
                    'categories',
                    'years',
                    'filters',
                    'total',
                ],
            ]);

        $ids = collect($response->json('props.articles'))->pluck('id')->all();
        $this->assertContains($officerArchived->id, $ids);
        $this->assertContains($agedArticle->id, $ids);
        $this->assertNotContains($this->article->id, $ids);
        $this->assertNotContains($unpublishedHidden->id, $ids);

        // Public search covers both active published and archived published articles
        $searchRes = $this->getJson('/api/public/search?q=Campus');
        $searchRes->assertOk();
        $searchArticles = collect($searchRes->json('props.articles'));
        $searchIds = $searchArticles->pluck('id')->all();
        $this->assertContains($this->article->id, $searchIds);
        $this->assertContains($officerArchived->id, $searchIds);
        $this->assertContains($agedArticle->id, $searchIds);
        $this->assertNotContains($unpublishedHidden->id, $searchIds);

        $archivedHit = $searchArticles->firstWhere('id', $officerArchived->id);
        $this->assertTrue((bool) ($archivedHit['isArchived'] ?? false));

        // Archived published articles stay directly readable with isArchived = true
        $directArchived = $this->getJson('/api/public/article/' . $officerArchived->slug);
        $directArchived->assertOk()
            ->assertJsonPath('props.article.id', $officerArchived->id)
            ->assertJsonPath('props.article.isArchived', true);

        // Unpublished / draft / trashed articles return 404 directly
        $this->getJson('/api/public/article/' . $unpublishedHidden->slug)->assertNotFound();

        $favRes = $this->postJson('/api/public/favorites', [
            'ids' => [$this->article->id, $officerArchived->id],
        ]);
        $favRes->assertOk()
            ->assertJsonPath('props.total', 2);
    }

    public function test_public_author_api_returns_portfolio(): void
    {
        $response = $this->getJson('/api/public/author/' . $this->user->id);
        $response->assertOk()
            ->assertJsonPath('props.authorName', 'Jane Journalist')
            ->assertJsonCount(1, 'props.articles');
    }

    public function test_public_feedback_submission_persists_and_returns_json(): void
    {
        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Campus Reader',
            'subject' => 'Great Coverage',
            'message' => 'Keep up the amazing journalistic work!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('feedback', [
            'name' => 'Campus Reader',
            'subject' => 'Great Coverage',
        ]);
    }

    public function test_public_officers_api_returns_safe_officers_list(): void
    {
        $presRole = Role::firstOrCreate([
            'role_name' => 'President',
        ]);

        $vpRole = Role::firstOrCreate([
            'role_name' => 'Executive Vice President',
        ]);

        User::create([
            'role_id' => $vpRole->id,
            'full_name' => 'VP Officer',
            'student_number' => '2023-00002-BN-0',
            'email' => 'vp@lens.test',
            'password' => bcrypt('secret123'),
            'account_status' => 'active',
        ]);

        User::create([
            'role_id' => $presRole->id,
            'full_name' => 'President Officer',
            'student_number' => '2023-00001-BN-0',
            'email' => 'president@lens.test',
            'password' => bcrypt('secret123'),
            'account_status' => 'active',
        ]);

        $response = $this->getJson('/api/public/officers');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('count', 2);

        $officers = $response->json('officers');
        $this->assertCount(2, $officers);

        // Verify correct hierarchy sort order: President (1) before EVP (2)
        $this->assertSame('President Officer', $officers[0]['name']);
        $this->assertSame('President', $officers[0]['role']);
        $this->assertSame(1, $officers[0]['sort_order']);
        $this->assertSame('VP Officer', $officers[1]['name']);
        $this->assertSame('Executive Vice President', $officers[1]['role']);
        $this->assertSame(2, $officers[1]['sort_order']);

        // Strictly verify NO sensitive fields leak
        foreach ($officers as $officer) {
            $this->assertArrayNotHasKey('email', $officer);
            $this->assertArrayNotHasKey('password', $officer);
            $this->assertArrayNotHasKey('student_number', $officer);
            $this->assertArrayNotHasKey('studentNumber', $officer);
            $this->assertArrayNotHasKey('remember_token', $officer);
            $this->assertArrayHasKey('name', $officer);
            $this->assertArrayHasKey('role', $officer);
            $this->assertArrayHasKey('board', $officer);
            $this->assertArrayHasKey('profile_picture_url', $officer);
        }
    }

    public function test_cors_allows_configured_frontend_url_and_supports_credentials(): void
    {
        config(['cors.allowed_origins' => array_merge(config('cors.allowed_origins', []), ['https://the-lens.vercel.app'])]);

        $response = $this->withHeaders([
            'Origin' => 'https://the-lens.vercel.app',
            'Access-Control-Request-Method' => 'GET',
        ])->optionsJson('/api/public/home');

        $response->assertStatus(204)
            ->assertHeader('Access-Control-Allow-Origin', 'https://the-lens.vercel.app')
            ->assertHeader('Access-Control-Allow-Credentials', 'true');
    }
}
