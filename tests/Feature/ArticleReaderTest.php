<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ArticleReaderTest extends TestCase
{
    use RefreshDatabase;

    public function test_article_api_returns_article_details_without_incrementing_views(): void
    {
        $role = Role::create([
            'role_name' => 'Writer',
        ]);

        $author = User::create([
            'role_id' => $role->id,
            'full_name' => 'Sofia M. Alcaraz',
            'student_number' => '2023-00003-BN-0',
            'email' => 'sofia@lens.test',
            'password' => bcrypt('secret123'),
        ]);

        $category = Category::create([
            'name' => 'Literature',
            'slug' => 'literature',
        ]);

        $article = Article::create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'SPOOKTOBER | Manika, Manahimik Ka',
            'slug' => 'spooktober-manika-manahimik-ka',
            'excerpt' => 'Manika, Manahimik ka',
            'content' => '<p>May tanong ako sa inyo. Kapag may mambabarang na gustong manakit...</p>',
            'status' => 'published',
            'is_archived' => false,
            'views' => 14,
            'shares' => 2,
            'published_at' => now(),
        ]);

        $response = $this->getJson('/api/public/article/' . $article->slug);

        $response->assertStatus(200);
        $response->assertJsonPath('props.article.title', 'SPOOKTOBER | Manika, Manahimik Ka');
        $response->assertJsonPath('props.article.slug', 'spooktober-manika-manahimik-ka');
        $response->assertJsonPath('props.article.excerpt', 'Manika, Manahimik ka');
        $response->assertJsonPath('props.article.author.name', 'Sofia M. Alcaraz');
        $this->assertStringContainsString('May tanong ako sa inyo', $response->json('props.article.content'));

        $this->assertEquals(14, $article->fresh()->views);
    }

    public function test_public_article_api_preserves_styled_paragraph_tags_without_escaping(): void
    {
        $role = Role::create(['role_name' => 'Writer']);
        $author = User::create([
            'role_id' => $role->id,
            'full_name' => 'Styled Writer',
            'student_number' => '2023-00004-BN-0',
            'email' => 'styled@lens.test',
            'password' => bcrypt('secret123'),
        ]);
        $category = Category::create(['name' => 'News', 'slug' => 'news']);

        $article = Article::create([
            'user_id' => $author->id,
            'category_id' => $category->id,
            'title' => 'Aligned Story Paragraphs',
            'slug' => 'aligned-story-paragraphs',
            'excerpt' => 'Summary text.',
            'content' => '<p style="text-align: justify;">First paragraph.</p><p><br></p><p style="text-align: justify;">Second paragraph.</p>',
            'status' => 'Published',
            'is_archived' => false,
            'published_at' => now(),
        ]);

        $response = $this->getJson('/api/public/article/' . $article->slug);
        $response->assertStatus(200);
        $returnedContent = (string) $response->json('props.article.content');

        $this->assertStringContainsString('<p style="text-align: justify;">First paragraph.</p>', $returnedContent);
        $this->assertStringContainsString("\n\n", $returnedContent);
        $this->assertStringContainsString('<p style="text-align: justify;">Second paragraph.</p>', $returnedContent);
        $this->assertStringNotContainsString('&lt;p', $returnedContent);
        $this->assertStringNotContainsString('<br />', $returnedContent);
    }
}
