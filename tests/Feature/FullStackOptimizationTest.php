<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\PerformanceDigestMail;
use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\Category;
use App\Models\FinancialRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\PerformanceReportService;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FullStackOptimizationTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_favorite_endpoint_increments_and_clamps_at_zero(): void
    {
        $role = Role::firstOrCreate(['role_name' => 'News Head']);
        $user = User::create([
            'role_id' => $role->id,
            'student_number' => '2026-00010-BN-0',
            'full_name' => 'News Editor',
            'email' => 'newseditor@test.com',
            'password' => Hash::make('Password123!'),
        ]);

        $category = Category::create(['name' => 'News', 'slug' => 'news']);
        $article = Article::create([
            'user_id' => $user->id,
            'category_id' => $category->id,
            'title' => 'Favorite Counter Story',
            'excerpt' => 'Short summary',
            'content' => '<p>Body paragraph</p>',
            'status' => 'Published',
            'published_at' => now(),
            'favorites' => 0,
        ]);

        // Removing when 0 stays clamped at 0
        $this->postJson('/api/public/articles/' . $article->slug . '/favorite', ['action' => 'remove'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'favorites' => 0]);

        // Adding increments atomically
        $this->postJson('/api/public/articles/' . $article->slug . '/favorite', ['action' => 'add'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'favorites' => 1]);

        $this->postJson('/api/public/articles/' . $article->slug . '/favorite', ['action' => 'add'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'favorites' => 2]);

        // Removing decrements cleanly
        $this->postJson('/api/public/articles/' . $article->slug . '/favorite', ['action' => 'remove'])
            ->assertStatus(200)
            ->assertJson(['success' => true, 'favorites' => 1]);

        $this->assertSame(1, (int) $article->fresh()->favorites);
    }

    public function test_officer_dashboard_executes_at_most_four_queries_on_cold_load_and_caches(): void
    {
        $role = Role::firstOrCreate(['role_name' => 'President']);
        $officer = User::create([
            'role_id' => $role->id,
            'student_number' => '2026-00020-BN-0',
            'full_name' => 'President Test',
            'email' => 'president@test.com',
            'password' => Hash::make('Password123!'),
        ]);

        $category = Category::create(['name' => 'Feature', 'slug' => 'feature']);

        $published = Article::create([
            'user_id' => $officer->id,
            'category_id' => $category->id,
            'title' => 'Campus Innovation Award',
            'excerpt' => 'Summary',
            'content' => '<p>Long story body content that should never appear in dashboard list responses.</p>',
            'status' => 'Published',
            'is_archived' => false,
            'views' => 250,
            'likes' => 20,
            'shares' => 5,
            'favorites' => 10,
            'published_at' => now(),
        ]);

        // Archived story must NOT appear in Dashboard Category Breakdown
        Article::create([
            'user_id' => $officer->id,
            'category_id' => $category->id,
            'title' => 'Archived Dashboard Outlier',
            'excerpt' => 'Archived excerpt',
            'content' => '<p>Archived body</p>',
            'status' => 'Published',
            'is_archived' => true,
            'views' => 9999,
            'likes' => 50,
            'shares' => 25,
            'favorites' => 10,
            'published_at' => now()->subDays(2),
        ]);

        Article::create([
            'user_id' => $officer->id,
            'category_id' => $category->id,
            'title' => 'Queued Staffer Report',
            'excerpt' => 'Queued excerpt',
            'content' => '<p>Manuscript body</p>',
            'status' => 'Pending Review',
        ]);

        FinancialRecord::create([
            'uploader_id' => $officer->id,
            'title' => 'Q1 Audit Summary',
            'school_year' => '2026-2027',
            'file_name' => 'Google Docs',
            'file_url' => 'https://docs.google.com/document/d/1AbCdEfGhIjKlMnOpQrStUv/edit',
        ]);

        ActivityLog::logAction($officer->id, 'Published Article', $published);
        Cache::forget('officer:dashboard');

        DB::flushQueryLog();
        DB::enableQueryLog();

        $response = $this->actingAs($officer)->getJson('/api/officer/dashboard');
        $queries = DB::getQueryLog();
        DB::disableQueryLog();

        $response->assertStatus(200)
            ->assertJsonStructure([
                'overview' => ['published', 'pending_submissions', 'drafts', 'unpublished', 'archived', 'published_this_month', 'transparency_docs', 'active_members'],
                'engagement' => ['views', 'likes', 'shares', 'favorites', 'engagement_rate'],
                'category_breakdown',
                'monthly_trend',
                'top_articles',
                'pendingSubmissions',
                'recentPublished',
                'recentActivities',
            ]);

        // Subtract session/auth user bootstrap queries; dashboard analytics itself runs <= 4 SQL queries
        $dashboardQueries = array_values(array_filter($queries, function (array $q) {
            $sql = strtolower($q['query']);
            return !str_contains($sql, 'from "users" where "id"')
                && !str_contains($sql, 'from "roles" where "roles"."id"')
                && !str_contains($sql, 'from "sessions"');
        }));

        $this->assertLessThanOrEqual(4, count($dashboardQueries));
        $this->assertTrue(Cache::has('officer:dashboard'));
        $this->assertSame(14.0, (float) $response->json('engagement.engagement_rate'));
        $this->assertSame(250, (int) $response->json('category_breakdown.0.views'));
        $this->assertSame(1, (int) $response->json('category_breakdown.0.articles'));
        $this->assertSame(1, (int) $response->json('overview.transparency_docs'));
        $this->assertSame('', $response->json('top_articles.0.content'));

        // Warm cache hit should execute 0 dashboard SQL queries
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($officer)->getJson('/api/officer/dashboard')->assertStatus(200);
        $warmQueries = array_values(array_filter(DB::getQueryLog(), function (array $q) {
            $sql = strtolower($q['query']);
            return !str_contains($sql, 'from "users" where "id"')
                && !str_contains($sql, 'from "roles" where "roles"."id"')
                && !str_contains($sql, 'from "sessions"');
        }));
        DB::disableQueryLog();

        $this->assertCount(0, $warmQueries);
    }

    public function test_write_article_meta_and_single_article_detail_endpoints(): void
    {
        $role = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $officer = User::create([
            'role_id' => $role->id,
            'student_number' => '2026-00030-BN-0',
            'full_name' => 'Chief Editor',
            'email' => 'eic@test.com',
            'password' => Hash::make('Password123!'),
        ]);

        $category = Category::create(['name' => 'Opinion', 'slug' => 'opinion']);
        $article = Article::create([
            'user_id' => $officer->id,
            'category_id' => $category->id,
            'title' => 'Editorial Draft',
            'excerpt' => 'Editorial excerpt',
            'content' => '<p>Full draft rich body HTML</p>',
            'status' => 'Draft',
        ]);

        $this->actingAs($officer)
            ->getJson('/api/officer/write-article')
            ->assertStatus(200)
            ->assertJsonPath('drafts.0.content', '');

        $this->assertTrue(Cache::has('officer:write-article:meta'));

        $this->actingAs($officer)
            ->getJson('/api/officer/articles/' . $article->id)
            ->assertStatus(200)
            ->assertJsonPath('article.content', '<p>Full draft rich body HTML</p>');
    }

    public function test_performance_digest_command_and_api_send_to_executive_and_communications_roles(): void
    {
        Mail::fake();

        $presidentRole = Role::firstOrCreate(['role_name' => 'President']);
        $evpRole = Role::firstOrCreate(['role_name' => 'Executive Vice President']);
        $commsRole = Role::firstOrCreate(['role_name' => 'Media and Public Communications Head']);
        $stafferRole = Role::firstOrCreate(['role_name' => 'Staffer']);

        $president = User::create([
            'role_id' => $presidentRole->id,
            'student_number' => '2026-00040-BN-0',
            'full_name' => 'Pub President',
            'email' => 'pres@thelens.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);

        $evp = User::create([
            'role_id' => $evpRole->id,
            'student_number' => '2026-00044-BN-0',
            'full_name' => 'Pub Exec VP',
            'email' => 'evp@thelens.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);

        $comms = User::create([
            'role_id' => $commsRole->id,
            'student_number' => '2026-00041-BN-0',
            'full_name' => 'Comms Lead',
            'email' => 'comms@thelens.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);

        // Deactivated executive officer should NOT receive emails
        User::create([
            'role_id' => $presidentRole->id,
            'student_number' => '2026-00042-BN-0',
            'full_name' => 'Former Pres',
            'email' => 'inactive@thelens.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'deactivated',
        ]);

        // Staffer should NOT receive digest emails
        User::create([
            'role_id' => $stafferRole->id,
            'student_number' => '2026-00043-BN-0',
            'full_name' => 'Junior Staffer',
            'email' => 'staffer@thelens.test',
            'password' => Hash::make('Password123!'),
            'account_status' => 'active',
        ]);

        $category = Category::create(['name' => 'News', 'slug' => 'news']);
        $featureCat = Category::create(['name' => 'Feature', 'slug' => 'feature']);

        $topViewedArticle = Article::create([
            'user_id' => $president->id,
            'category_id' => $category->id,
            'title' => 'Weekly Campus Highlight',
            'excerpt' => 'Highlights',
            'content' => '<p>Body</p>',
            'status' => 'Published',
            'views' => 420,
            'likes' => 30,
            'shares' => 12,
            'favorites' => 8,
            'published_at' => now(),
        ]);

        $mostLikedArticle = Article::create([
            'user_id' => $evp->id,
            'category_id' => $featureCat->id,
            'title' => 'Feature Heartbeat Story',
            'excerpt' => 'Liked summary',
            'content' => '<p>Body 2</p>',
            'status' => 'Published',
            'views' => 150,
            'likes' => 95,
            'shares' => 5,
            'favorites' => 14,
            'published_at' => now(),
        ]);

        $mostSharedArticle = Article::create([
            'user_id' => $comms->id,
            'category_id' => $category->id,
            'title' => 'Viral Campus Advisory',
            'excerpt' => 'Shared summary',
            'content' => '<p>Body 3</p>',
            'status' => 'Published',
            'is_archived' => false,
            'views' => 210,
            'likes' => 22,
            'shares' => 64,
            'favorites' => 11,
            'published_at' => now(),
        ]);

        // Archived article must be excluded from all Performance Report metrics & leaderboards
        Article::create([
            'user_id' => $comms->id,
            'category_id' => $featureCat->id,
            'title' => 'Old Archived Outlier',
            'excerpt' => 'Archived summary',
            'content' => '<p>Archived body</p>',
            'status' => 'Published',
            'is_archived' => true,
            'views' => 9999,
            'likes' => 999,
            'shares' => 999,
            'favorites' => 999,
            'published_at' => now(),
        ]);

        $this->artisan('reports:send-digest weekly')
            ->assertExitCode(0);

        Mail::assertSent(PerformanceDigestMail::class, 2);
        Mail::assertSent(PerformanceDigestMail::class, fn (PerformanceDigestMail $m) => $m->hasTo('pres@thelens.test'));
        Mail::assertSent(PerformanceDigestMail::class, fn (PerformanceDigestMail $m) => $m->hasTo('evp@thelens.test'));
        Mail::assertNotSent(PerformanceDigestMail::class, fn (PerformanceDigestMail $m) => $m->hasTo('comms@thelens.test'));
        Mail::assertNotSent(PerformanceDigestMail::class, fn (PerformanceDigestMail $m) => $m->hasTo('inactive@thelens.test'));
        Mail::assertNotSent(PerformanceDigestMail::class, fn (PerformanceDigestMail $m) => $m->hasTo('staffer@thelens.test'));

        // Non-President/EVP officer is blocked from dispatching reports manually
        $this->actingAs($comms)
            ->postJson('/api/officer/reports/send-digest', ['period' => 'monthly'])
            ->assertStatus(403);

        // President and Executive Vice President can dispatch reports
        $presResponse = $this->actingAs($president)
            ->postJson('/api/officer/reports/send-digest', ['period' => 'monthly'])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'period' => 'monthly',
                'recipients_count' => 2,
            ])
            ->assertJsonPath('report.metrics.articles_published', 3)
            ->assertJsonPath('report.metrics.views', 780)
            ->assertJsonPath('report.most_liked_article.id', $mostLikedArticle->id)
            ->assertJsonPath('report.most_shared_article.id', $mostSharedArticle->id)
            ->assertJsonPath('report.top_articles.0.id', $topViewedArticle->id)
            ->assertJsonPath('report.top_articles.0.category', 'News')
            ->assertJsonPath('report.top_journalists.0.id', $president->id)
            ->assertJsonPath('report.top_journalists.0.views', 420)
            ->assertJsonPath('report.top_published_journalist.id', $president->id)
            ->assertJsonPath('report.top_published_journalist.articles_count', 1);

        // Verify email Blade uses maroon positive badges (not green #dcfce7 / #166534), removes queue box, and renders Top Published Journalist
        $renderedHtml = (new PerformanceDigestMail($presResponse->json('report'), $president))->render();
        $this->assertStringContainsString('#fdf2f4', $renderedHtml);
        $this->assertStringContainsString('#5c0a18', $renderedHtml);
        $this->assertStringNotContainsString('#dcfce7', $renderedHtml);
        $this->assertStringNotContainsString('#166534', $renderedHtml);
        $this->assertStringNotContainsString('Pending Staffer Submissions', $renderedHtml);
        $this->assertStringContainsString('Top Journalist (Most Published)', $renderedHtml);
        $this->assertStringContainsString('Most Liked Article', $renderedHtml);
        $this->assertStringContainsString('Most Shared Article', $renderedHtml);
        $this->assertStringContainsString('Top 5 Performing Journalists (Based on Views)', $renderedHtml);
        $this->assertStringContainsString('Category', $renderedHtml);

        $yearlyResponse = $this->actingAs($evp)
            ->postJson('/api/officer/reports/send-digest', ['period' => 'yearly'])
            ->assertStatus(200)
            ->assertJson([
                'success' => true,
                'period' => 'yearly',
                'recipients_count' => 2,
            ])
            ->assertJsonPath('report.top_published_journalist.id', $president->id);
        $yearlyHtml = (new PerformanceDigestMail($yearlyResponse->json('report'), $evp))->render();
        $this->assertStringContainsString('Top Journalist (Most Published)', $yearlyHtml);
        $this->assertStringNotContainsString('Pending Staffer Submissions', $yearlyHtml);
        $this->assertStringContainsString('1 published article', $yearlyHtml);
        $this->assertStringNotContainsString('1 published article ·', $yearlyHtml);
        $this->assertStringContainsString('Top 5 Performing Journalists (Based on Views)', $yearlyHtml);

        // Verify calendar-aware windows handle 28/29-day February and 366-day leap years cleanly
        Carbon::setTestNow(Carbon::create(2028, 3, 1, 8, 0, 0, 'Asia/Manila'));
        $leapFebReport = app(PerformanceReportService::class)->buildReport('monthly');
        $this->assertSame('Feb 01, 2028 – Mar 01, 2028', $leapFebReport['range_label']);

        Carbon::setTestNow(Carbon::create(2029, 1, 1, 8, 0, 0, 'Asia/Manila'));
        $leapYearReport = app(PerformanceReportService::class)->buildReport('yearly');
        $this->assertSame('Jan 01, 2028 – Jan 01, 2029', $leapYearReport['range_label']);
        Carbon::setTestNow();
    }
}
