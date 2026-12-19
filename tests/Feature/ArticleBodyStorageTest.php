<?php

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\ArticleBodyStorageService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Mockery;
use Tests\TestCase;

class ArticleBodyStorageTest extends TestCase
{
    use RefreshDatabase;

    private User $officer;
    private User $staffer;
    private Category $category;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('supabase');

        $officerRole = Role::create(['role_name' => 'Editor-in-Chief']);
        $stafferRole = Role::create(['role_name' => 'Staffer']);

        $this->officer = User::create([
            'full_name' => 'Officer Editor',
            'pup_webmail' => 'officer.storage@iskolarngbayan.pup.edu.ph',
            'student_number' => '2024-00101-BN-0',
            'password' => Hash::make('Password1!'),
            'role_id' => $officerRole->id,
            'account_status' => 'active',
        ]);

        $this->staffer = User::create([
            'full_name' => 'Staffer Writer',
            'pup_webmail' => 'staffer.storage@iskolarngbayan.pup.edu.ph',
            'student_number' => '2024-00102-BN-0',
            'password' => Hash::make('Password1!'),
            'role_id' => $stafferRole->id,
            'account_status' => 'active',
        ]);

        $this->category = Category::create([
            'name' => 'News',
            'slug' => 'news',
        ]);
    }

    public function test_creating_article_uploads_html_to_supabase_and_clears_db_content(): void
    {
        $longParagraph = str_repeat('Campus renewable energy milestone details for students and faculty. ', 20);
        $html = "<p>Breaking campus report on <strong>renewable energy</strong>. {$longParagraph}</p>";
        $this->assertGreaterThan(1000, strlen($html));

        $res = $this->actingAs($this->officer)
            ->postJson('/api/officer/write-article', [
                'title' => 'Campus Solar Initiative',
                'category_id' => $this->category->id,
                'excerpt' => 'Solar panels installed on campus.',
                'content' => $html,
                'status' => 'Published',
            ]);

        $res->assertCreated()
            ->assertJsonPath('success', true)
            ->assertJsonPath('article.content', $html);

        $articleId = $res->json('article.id');
        $article = Article::findOrFail($articleId);
        $expectedPath = "articles/{$articleId}.html";

        $this->assertSame($expectedPath, $article->body_storage_path);
        $this->assertNull($article->getRawOriginal('content'));
        $this->assertStringContainsString('renewable energy', (string) $article->search_text);
        $this->assertLessThanOrEqual(
            ArticleBodyStorageService::SEARCH_TEXT_MAX_LENGTH,
            mb_strlen((string) $article->search_text, 'UTF-8')
        );
        Storage::disk('supabase')->assertExists($expectedPath);
        $this->assertSame($html, Storage::disk('supabase')->get($expectedPath));
    }

    public function test_editing_article_overwrites_supabase_file_and_updates_search_text(): void
    {
        $createRes = $this->actingAs($this->officer)
            ->postJson('/api/officer/write-article', [
                'title' => 'Editable Story',
                'category_id' => $this->category->id,
                'excerpt' => 'Initial excerpt.',
                'content' => '<p>Original paragraph with alpha keyword.</p>',
                'status' => 'Published',
            ]);

        $articleId = $createRes->json('article.id');
        $updatedHtml = '<p>Revised paragraph with <em>quantum optics</em> keyword.</p>';

        $updateRes = $this->actingAs($this->officer)
            ->putJson("/api/officer/manage-articles/{$articleId}", [
                'content' => $updatedHtml,
            ]);

        $updateRes->assertOk()
            ->assertJsonPath('article.content', $updatedHtml);

        $article = Article::findOrFail($articleId);
        $this->assertNull($article->getRawOriginal('content'));
        $this->assertSame($updatedHtml, Storage::disk('supabase')->get("articles/{$articleId}.html"));
        $this->assertStringContainsString('quantum optics', (string) $article->search_text);
        $this->assertStringNotContainsString('alpha keyword', (string) $article->search_text);
    }

    public function test_reading_returns_exact_html_for_both_migrated_and_legacy_articles(): void
    {
        // 1. Migrated S3-backed article
        $migrated = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'Migrated S3 Article',
            'slug' => 'migrated-s3-article',
            'excerpt' => 'S3 excerpt',
            'content' => null,
            'status' => 'Published',
            'published_at' => now(),
        ]);
        app(ArticleBodyStorageService::class)->saveBody($migrated, '<p>Stored in Supabase S3 bucket.</p>');

        // 2. Legacy DB-only article (no body_storage_path)
        $legacy = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'Legacy DB Article',
            'slug' => 'legacy-db-article',
            'excerpt' => 'Legacy excerpt',
            'content' => '<p>Stored directly in legacy database column.</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        // Public reads
        $this->getJson('/api/public/article/migrated-s3-article')
            ->assertOk()
            ->assertJsonPath('props.article.content', '<p>Stored in Supabase S3 bucket.</p>');

        $this->getJson('/api/public/article/legacy-db-article')
            ->assertOk()
            ->assertJsonPath('props.article.content', '<p>Stored directly in legacy database column.</p>');

        // Officer single-article reads
        $this->actingAs($this->officer)
            ->getJson("/api/officer/articles/{$migrated->id}")
            ->assertOk()
            ->assertJsonPath('article.content', '<p>Stored in Supabase S3 bucket.</p>');

        $this->actingAs($this->officer)
            ->getJson("/api/officer/articles/{$legacy->id}")
            ->assertOk()
            ->assertJsonPath('article.content', '<p>Stored directly in legacy database column.</p>');
    }

    public function test_search_finds_terms_in_both_search_text_and_legacy_db_content(): void
    {
        $migrated = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'General Update One',
            'slug' => 'general-update-one',
            'excerpt' => 'Brief summary one',
            'content' => null,
            'status' => 'Published',
            'published_at' => now(),
        ]);
        app(ArticleBodyStorageService::class)->saveBody($migrated, '<p>Featuring uniqueTermMigrated inside S3 body.</p>');

        Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'General Update Two',
            'slug' => 'general-update-two',
            'excerpt' => 'Brief summary two',
            'content' => '<p>Featuring uniqueTermLegacy inside legacy DB column.</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        $resMigrated = $this->getJson('/api/public/search?q=uniqueTermMigrated');
        $resMigrated->assertOk();
        $this->assertCount(1, $resMigrated->json('props.articles'));
        $this->assertSame('general-update-one', $resMigrated->json('props.articles.0.slug'));

        $resLegacy = $this->getJson('/api/public/search?q=uniqueTermLegacy');
        $resLegacy->assertOk();
        $this->assertCount(1, $resLegacy->json('props.articles'));
        $this->assertSame('general-update-two', $resLegacy->json('props.articles.0.slug'));
    }

    public function test_list_endpoints_do_not_fetch_article_bodies_from_supabase(): void
    {
        $art = Article::create([
            'user_id' => $this->staffer->id,
            'category_id' => $this->category->id,
            'title' => 'List Performance Check',
            'slug' => 'list-performance-check',
            'excerpt' => 'Short list excerpt.',
            'content' => null,
            'status' => 'Published',
            'published_at' => now(),
        ]);
        app(ArticleBodyStorageService::class)->saveBody($art, '<p>Large body that must not be downloaded on lists.</p>');

        // Spy on ArticleBodyStorageService::getBody to guarantee zero S3 reads on list endpoints
        $spy = Mockery::spy(ArticleBodyStorageService::class)->makePartial();
        $this->app->instance(ArticleBodyStorageService::class, $spy);

        $this->getJson('/api/public/home')->assertOk();
        $this->actingAs($this->officer)->getJson('/api/officer/manage-articles')->assertOk();
        $this->actingAs($this->staffer)->getJson('/api/staffer/my-submissions')->assertOk();

        $spy->shouldNotHaveReceived('getBody');
    }

    public function test_storage_write_failure_surfaces_error_without_wiping_existing_content(): void
    {
        // Existing legacy article with intact DB content
        $existing = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'Protected Story',
            'slug' => 'protected-story',
            'excerpt' => 'Protected excerpt',
            'content' => '<p>Safe original body that must survive failure.</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        // Force saveBody to fail with a storage RuntimeException
        $failingService = Mockery::mock(ArticleBodyStorageService::class)->makePartial();
        $failingService->shouldReceive('saveBody')
            ->andThrow(new \RuntimeException('Simulated Supabase S3 outage'));
        $this->app->instance(ArticleBodyStorageService::class, $failingService);

        // 1. Update fails cleanly and preserves original content
        $updateRes = $this->actingAs($this->officer)
            ->putJson("/api/officer/manage-articles/{$existing->id}", [
                'title' => 'Updated Title That Should Roll Back',
                'content' => '<p>New body that fails to upload.</p>',
            ]);

        $updateRes->assertStatus(503)
            ->assertJsonPath('success', false);

        $existing->refresh();
        $this->assertSame('Protected Story', $existing->title);
        $this->assertNull($existing->body_storage_path);
        $this->assertSame('<p>Safe original body that must survive failure.</p>', $existing->getRawOriginal('content'));

        // 2. Create fails cleanly and rolls back without leaving an orphaned row
        $beforeCount = Article::count();
        $createRes = $this->actingAs($this->officer)
            ->postJson('/api/officer/write-article', [
                'title' => 'Orphan Prevention Story',
                'category_id' => $this->category->id,
                'excerpt' => 'Should roll back.',
                'content' => '<p>Will fail upload.</p>',
                'status' => 'Published',
            ]);

        $createRes->assertStatus(503)
            ->assertJsonPath('success', false);
        $this->assertSame($beforeCount, Article::count());
    }

    public function test_soft_delete_keeps_s3_object_and_permanent_delete_removes_it(): void
    {
        $res = $this->actingAs($this->officer)
            ->postJson('/api/officer/write-article', [
                'title' => 'Deletable Story',
                'category_id' => $this->category->id,
                'excerpt' => 'Excerpt',
                'content' => '<p>Body to delete permanently.</p>',
                'status' => 'Published',
            ]);

        $articleId = $res->json('article.id');
        $path = "articles/{$articleId}.html";
        Storage::disk('supabase')->assertExists($path);

        // Soft delete must NOT delete the S3 object
        $article = Article::findOrFail($articleId);
        $article->delete();
        Storage::disk('supabase')->assertExists($path);

        // Permanent delete MUST remove the S3 object
        $this->actingAs($this->officer)
            ->deleteJson("/api/officer/manage-articles/{$articleId}")
            ->assertOk();

        Storage::disk('supabase')->assertMissing($path);
    }

    public function test_backfill_command_supports_dry_run_and_clear_db(): void
    {
        $a1 = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'Legacy One',
            'slug' => 'legacy-one',
            'excerpt' => 'Ex 1',
            'content' => '<p>Legacy body one content.</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        $a2 = Article::create([
            'user_id' => $this->officer->id,
            'category_id' => $this->category->id,
            'title' => 'Legacy Two',
            'slug' => 'legacy-two',
            'excerpt' => 'Ex 2',
            'content' => '<p>Legacy body two content.</p>',
            'status' => 'Published',
            'published_at' => now(),
        ]);

        // 1. Dry run makes zero writes
        $exitDry = Artisan::call('articles:migrate-bodies-to-supabase', ['--dry-run' => true]);
        $this->assertSame(0, $exitDry);
        $this->assertStringContainsString('Would migrate 2 article(s)', Artisan::output());
        Storage::disk('supabase')->assertMissing("articles/{$a1->id}.html");
        $this->assertNull($a1->fresh()->body_storage_path);

        // 2. Migrate without --clear-db uploads to S3 but keeps legacy DB content intact
        $exitKeep = Artisan::call('articles:migrate-bodies-to-supabase', ['--limit' => 1]);
        $this->assertSame(0, $exitKeep);
        $a1->refresh();
        $a2->refresh();

        $this->assertSame("articles/{$a1->id}.html", $a1->body_storage_path);
        $this->assertNotNull($a1->getRawOriginal('content'));
        Storage::disk('supabase')->assertExists("articles/{$a1->id}.html");
        $this->assertNull($a2->body_storage_path);

        // 3. Re-run with --clear-db migrates remaining AND clears legacy DB content after verifying S3
        $exitClear = Artisan::call('articles:migrate-bodies-to-supabase', ['--clear-db' => true]);
        $this->assertSame(0, $exitClear);

        $a1->refresh();
        $a2->refresh();
        $this->assertSame("articles/{$a1->id}.html", $a1->body_storage_path);
        $this->assertSame("articles/{$a2->id}.html", $a2->body_storage_path);
        $this->assertNull($a1->getRawOriginal('content'));
        $this->assertNull($a2->getRawOriginal('content'));
        $this->assertSame('<p>Legacy body one content.</p>', Storage::disk('supabase')->get("articles/{$a1->id}.html"));
        $this->assertSame('<p>Legacy body two content.</p>', Storage::disk('supabase')->get("articles/{$a2->id}.html"));

        // 4. Subsequent run is idempotent (skips both)
        $exitIdempotent = Artisan::call('articles:migrate-bodies-to-supabase', ['--clear-db' => true]);
        $idempotentOutput = Artisan::output();
        $this->assertSame(0, $exitIdempotent);
        $this->assertStringContainsString('Migrated: 0', $idempotentOutput);
        $this->assertStringContainsString('Skipped: 2', $idempotentOutput);

        // 5. Already-migrated row with oversized search_text (> 500 chars) gets trimmed cleanly
        $oversized = str_repeat('Long migrated lead snippet text from earlier test run. ', 20);
        $this->assertGreaterThan(500, mb_strlen($oversized, 'UTF-8'));
        $a1->search_text = $oversized;
        $a1->save();

        // Dry run reports it without modifying DB
        $exitTrimDry = Artisan::call('articles:migrate-bodies-to-supabase', ['--dry-run' => true]);
        $trimDryOutput = Artisan::output();
        $this->assertSame(0, $exitTrimDry);
        $this->assertStringContainsString('Would migrate 1 article(s)', $trimDryOutput);
        $this->assertGreaterThan(500, mb_strlen((string) $a1->fresh()->search_text, 'UTF-8'));

        // Live run trims search_text to <= 500 chars while keeping S3 body untouched
        $exitTrim = Artisan::call('articles:migrate-bodies-to-supabase');
        $trimOutput = Artisan::output();
        $this->assertSame(0, $exitTrim);
        $this->assertStringContainsString('Migrated: 1', $trimOutput);
        $this->assertLessThanOrEqual(500, mb_strlen((string) $a1->fresh()->search_text, 'UTF-8'));
        $this->assertSame('<p>Legacy body one content.</p>', Storage::disk('supabase')->get("articles/{$a1->id}.html"));
    }
}
