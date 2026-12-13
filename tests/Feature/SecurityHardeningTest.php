<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Mail\FeedbackNotificationMail;
use App\Models\Article;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class SecurityHardeningTest extends TestCase
{
    use RefreshDatabase;

    public function test_rich_text_sanitizer_strips_xss_vectors_and_preserves_safe_formatting(): void
    {
        $dirty = '<p onclick="alert(1)">Hello <strong>World</strong></p>'
            . '<script>alert("xss")</script>'
            . '&lt;script&gt;alert("encoded")&lt;/script&gt;'
            . '<iframe src="https://evil.test"></iframe>'
            . '<object data="evil.swf"></object>'
            . '<embed src="evil.swf">'
            . '<style>body{display:none}</style>'
            . '<p><a href="javascript:alert(1)" onmouseover="steal()">Bad Link</a></p>'
            . '<p><a href="https://pup.edu.ph">Safe Link</a></p>'
            . '<ul><li>Item 1</li><li>Item 2</li></ul>';

        $clean = Article::cleanArticleBodyText($dirty);

        $this->assertStringNotContainsString('<script', $clean);
        $this->assertStringNotContainsString('alert(', $clean);
        $this->assertStringNotContainsString('<iframe', $clean);
        $this->assertStringNotContainsString('<object', $clean);
        $this->assertStringNotContainsString('<embed', $clean);
        $this->assertStringNotContainsString('<style', $clean);
        $this->assertStringNotContainsString('onclick=', $clean);
        $this->assertStringNotContainsString('onmouseover=', $clean);
        $this->assertStringNotContainsString('javascript:', $clean);

        $this->assertStringContainsString('<strong>World</strong>', $clean);
        $this->assertStringContainsString('href="https://pup.edu.ph"', $clean);
        $this->assertStringContainsString('<ul><li>Item 1</li><li>Item 2</li></ul>', $clean);
    }

    public function test_public_feedback_honeypot_silently_drops_bot_submission(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Spam Bot',
            'email' => 'bot@spam.test',
            'subject' => 'Buy Cheap Links',
            'message' => 'Automated spam payload',
            'website' => 'https://spam.example.com',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertSame(0, Feedback::count());
        Mail::assertNothingSent(FeedbackNotificationMail::class);
    }

    public function test_api_responses_include_standard_security_headers(): void
    {
        $response = $this->getJson('/api/ping');

        $response->assertOk()
            ->assertHeader('X-Frame-Options', 'DENY')
            ->assertHeader('X-Content-Type-Options', 'nosniff')
            ->assertHeader('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->assertHeader('Permissions-Policy', 'camera=(), microphone=(), geolocation=()');
    }

    public function test_login_locks_out_specific_account_for_5_minutes_across_ips_without_blocking_others(): void
    {
        $role = Role::create(['role_name' => 'Editor-in-Chief']);
        $officerA = User::create([
            'role_id' => $role->id,
            'full_name' => 'Officer A',
            'student_number' => '2026-88881-BN-0',
            'email' => 'officera@lens.test',
            'password' => Hash::make('CorrectPass!1'),
            'account_status' => 'active',
        ]);
        $officerB = User::create([
            'role_id' => $role->id,
            'full_name' => 'Officer B',
            'student_number' => '2026-88882-BN-0',
            'email' => 'officerb@lens.test',
            'password' => Hash::make('CorrectPass!2'),
            'account_status' => 'active',
        ]);

        // 5 failed login attempts for Officer A from campus IP 10.0.0.1
        for ($i = 0; $i < 5; $i++) {
            $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
                ->postJson('/api/login', [
                    'student_number' => $officerA->student_number,
                    'password' => 'wrong-password',
                ])->assertStatus(422);
        }

        // 6th attempt for Officer A from a DIFFERENT IP (10.0.0.2) is still locked out with 429 + Retry-After
        $lockedRes = $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/login', [
                'student_number' => $officerA->student_number,
                'password' => 'CorrectPass!1',
            ]);
        $lockedRes->assertStatus(429)
            ->assertHeader('Retry-After');
        $this->assertStringContainsString('Too many failed login attempts', (string) $lockedRes->json('message'));
        $this->assertStringContainsString('5 minutes', (string) $lockedRes->json('message'));

        // Officer B on the EXACT SAME campus IP (10.0.0.1) is NOT blocked
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.1'])
            ->postJson('/api/login', [
                'student_number' => $officerB->student_number,
                'password' => 'CorrectPass!2',
            ])->assertOk()
            ->assertJsonPath('message', 'Login successful');

        // After 5 minutes pass, Officer A's lockout expires and login succeeds
        $this->travel(301)->seconds();
        $this->withServerVariables(['REMOTE_ADDR' => '10.0.0.2'])
            ->postJson('/api/login', [
                'student_number' => $officerA->student_number,
                'password' => 'CorrectPass!1',
            ])->assertOk()
            ->assertJsonPath('message', 'Login successful');
    }

    public function test_successful_login_clears_failed_attempt_counter(): void
    {
        $role = Role::create(['role_name' => 'Editor-in-Chief']);
        $officer = User::create([
            'role_id' => $role->id,
            'full_name' => 'Officer Reset Counter',
            'student_number' => '2026-88883-BN-0',
            'email' => 'resetcounter@lens.test',
            'password' => Hash::make('ValidPass!99'),
            'account_status' => 'active',
        ]);

        // 4 failed attempts (below lockout threshold)
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'student_number' => $officer->student_number,
                'password' => 'wrong-pass',
            ])->assertStatus(422);
        }

        // Successful login clears the per-account failed-attempt counter
        $this->postJson('/api/login', [
            'student_number' => $officer->student_number,
            'password' => 'ValidPass!99',
        ])->assertOk();

        $this->postJson('/api/logout')->assertOk();

        // 4 more failed attempts still return 422 (not 429) because the counter was reset
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', [
                'student_number' => $officer->student_number,
                'password' => 'wrong-pass-again',
            ])->assertStatus(422);
        }
    }

    public function test_public_forms_rate_limiter_isolates_shared_ip_devices(): void
    {
        Mail::fake();

        // Device A hits its 10-per-10-min cap on the 11th request
        for ($i = 0; $i < 10; $i++) {
            $this->withHeaders(['X-Visitor-Id' => 'campus-device-a'])
                ->postJson('/api/public/feedback', [
                    'subject' => 'Feedback ' . $i,
                    'message' => 'Campus message ' . $i,
                ])
                ->assertOk();
        }

        $this->withHeaders(['X-Visitor-Id' => 'campus-device-a'])
            ->postJson('/api/public/feedback', [
                'subject' => 'Feedback 11',
                'message' => 'Should be throttled',
            ])
            ->assertStatus(429);

        // Device B on the exact same campus IP is NOT blocked by Device A
        $this->withHeaders(['X-Visitor-Id' => 'campus-device-b'])
            ->postJson('/api/public/feedback', [
                'subject' => 'Different student on campus Wi-Fi',
                'message' => 'Should still succeed cleanly.',
            ])
            ->assertOk();
    }

    public function test_public_share_rate_limiter_enforces_30_per_device_and_isolates_shared_ip(): void
    {
        $role = Role::create(['role_name' => 'Editor-in-Chief']);
        $author = User::create([
            'role_id' => $role->id,
            'full_name' => 'Share Author',
            'student_number' => '2026-09999-BN-0',
            'email' => 'share-author@thelens.test',
            'password' => Hash::make('ValidPass!99'),
            'account_status' => 'active',
        ]);
        $category = Category::firstOrCreate(['slug' => 'news'], ['name' => 'News']);
        $article = Article::create([
            'user_id' => $author->id,
            'created_by' => $author->id,
            'title' => 'Shareable Campus News',
            'slug' => 'shareable-campus-news',
            'category_id' => $category->id,
            'excerpt' => 'Short summary.',
            'content' => '<p>Campus story content.</p>',
            'status' => 'published',
            'shares' => 0,
            'published_at' => now(),
        ]);

        // Device A hits its 30-per-minute anti-bot cap on the 31st request while count stays deduplicated at 1
        for ($i = 0; $i < 30; $i++) {
            $this->withHeaders(['X-Device-Id' => 'share-device-a'])
                ->postJson("/api/public/article/{$article->id}/share")
                ->assertOk()
                ->assertJsonPath('shares', 1)
                ->assertJsonPath('counted', $i === 0);
        }

        $this->withHeaders(['X-Device-Id' => 'share-device-a'])
            ->postJson("/api/public/article/{$article->id}/share")
            ->assertStatus(429);

        // Device B on the same IP is NOT blocked by Device A (campus Wi-Fi cap is 150/min) and counts as share #2
        $this->withHeaders(['X-Device-Id' => 'share-device-b'])
            ->postJson("/api/public/article/{$article->id}/share")
            ->assertOk()
            ->assertJsonPath('shares', 2)
            ->assertJsonPath('counted', true);
    }
}
