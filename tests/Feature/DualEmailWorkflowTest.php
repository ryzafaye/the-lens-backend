<?php

namespace Tests\Feature;

use App\Mail\ArticleWorkflowMail;
use App\Mail\FeedbackNotificationMail;
use App\Mail\PerformanceDigestMail;
use App\Mail\WelcomeAccountMail;
use App\Models\Article;
use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\FeedbackService;
use App\Services\PerformanceReportService;
use Illuminate\Auth\Notifications\ResetPassword as ResetPasswordNotification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Tests\TestCase;

class DualEmailWorkflowTest extends TestCase
{
    use RefreshDatabase;

    private function createRole(string $name): Role
    {
        return Role::firstOrCreate(['role_name' => $name]);
    }

    private function createUserWithRole(string $roleName, array $overrides = []): User
    {
        $role = $this->createRole($roleName);

        return User::factory()->create(array_merge([
            'role_id' => $role->id,
            'account_status' => 'active',
        ], $overrides));
    }

    public function test_account_creation_validates_pup_webmail_and_personal_email_and_sends_welcome_email_to_pup_webmail(): void
    {
        Mail::fake();
        config(['app.frontend_url' => 'https://the-lens-pub.vercel.app']);

        $president = $this->createUserWithRole('President', [
            'email' => 'pres.account@iskolarngbayan.pup.edu.ph',
        ]);
        $stafferRole = $this->createRole('Staffer');

        $this->actingAs($president);

        // Non-PUP email rejected
        $this->postJson('/api/officer/manage-accounts', [
            'student_number' => '2025-00101-BN-0',
            'full_name' => 'Juan Dela Cruz',
            'email' => 'juan@gmail.com',
            'role_id' => $stafferRole->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['email']);

        // PUP domain in personal_email rejected
        $this->postJson('/api/officer/manage-accounts', [
            'student_number' => '2025-00102-BN-0',
            'full_name' => 'Juan Dela Cruz',
            'email' => 'juan.delacruz@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'alt@pup.edu.ph',
            'role_id' => $stafferRole->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['personal_email']);

        // Valid creation with PUP Webmail + optional personal email
        $response = $this->postJson('/api/officer/manage-accounts', [
            'student_number' => '2025-00103-BN-0',
            'full_name' => 'Maria Clara',
            'email' => '  Maria.Clara@IskolarNgBayan.PUP.Edu.PH  ',
            'personal_email' => 'Maria.Personal@Gmail.com',
            'role_id' => $stafferRole->id,
        ]);

        $response->assertOk()
            ->assertJsonPath('officer.email', 'maria.clara@iskolarngbayan.pup.edu.ph')
            ->assertJsonPath('officer.personal_email', 'maria.personal@gmail.com')
            ->assertJsonPath('officer.notification_email_preference', 'pup_webmail');

        // Welcome email must be dispatched strictly to PUP Webmail with login CTA link
        Mail::assertSent(WelcomeAccountMail::class, function (WelcomeAccountMail $mail) {
            $rendered = $mail->render();

            return $mail->hasTo('maria.clara@iskolarngbayan.pup.edu.ph')
                && !$mail->hasTo('maria.personal@gmail.com')
                && $mail->account->student_number === '2025-00103-BN-0'
                && $mail->initialPassword === 'thelenspupBN0'
                && $mail->loginUrl === 'https://the-lens-pub.vercel.app/login'
                && str_contains($rendered, 'Log In to Your Account')
                && str_contains($rendered, 'https://the-lens-pub.vercel.app/login')
                && str_contains($rendered, 'thelenspupBN0');
        });

        // Duplicate personal_email rejected
        $this->postJson('/api/officer/manage-accounts', [
            'student_number' => '2025-00104-BN-0',
            'full_name' => 'Another Staffer',
            'email' => 'another.staffer@pup.edu.ph',
            'personal_email' => 'maria.personal@gmail.com',
            'role_id' => $stafferRole->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['personal_email']);
    }

    public function test_scheduled_digests_dual_deliver_to_president_and_evp_only(): void
    {
        Mail::fake();

        $president = $this->createUserWithRole('President', [
            'email' => 'president@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'president.personal@gmail.com',
            'notification_email_preference' => 'pup_webmail',
        ]);

        $evp = $this->createUserWithRole('Executive Vice President', [
            'email' => 'evp@pup.edu.ph',
            'personal_email' => null,
            'notification_email_preference' => 'pup_webmail',
        ]);

        $eic = $this->createUserWithRole('Editor-in-Chief', [
            'email' => 'eic@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'eic.personal@gmail.com',
        ]);

        $service = app(PerformanceReportService::class);

        foreach (['weekly', 'monthly', 'yearly'] as $period) {
            $result = $service->sendDigest($period);
            $this->assertSame(2, $result['recipients_count']);
        }

        // President receives To: PUP Webmail + CC: Personal Email for all 3 periods
        Mail::assertSent(PerformanceDigestMail::class, function (PerformanceDigestMail $mail) use ($president) {
            return ($mail->report['period'] ?? null) === 'weekly'
                && $mail->hasTo($president->email)
                && $mail->hasCc($president->personal_email);
        });

        Mail::assertSent(PerformanceDigestMail::class, function (PerformanceDigestMail $mail) use ($president) {
            return ($mail->report['period'] ?? null) === 'monthly'
                && $mail->hasTo($president->email)
                && $mail->hasCc($president->personal_email);
        });

        Mail::assertSent(PerformanceDigestMail::class, function (PerformanceDigestMail $mail) use ($president) {
            return ($mail->report['period'] ?? null) === 'yearly'
                && $mail->hasTo($president->email)
                && $mail->hasCc($president->personal_email);
        });

        // EVP without personal_email receives To: PUP Webmail only (no CC)
        Mail::assertSent(PerformanceDigestMail::class, function (PerformanceDigestMail $mail) use ($evp) {
            return ($mail->report['period'] ?? null) === 'weekly'
                && $mail->hasTo($evp->email)
                && empty($mail->cc);
        });

        // Non-President/EVP roles never receive scheduled performance digests
        Mail::assertNotSent(PerformanceDigestMail::class, function (PerformanceDigestMail $mail) use ($eic) {
            return $mail->hasTo($eic->email) || $mail->hasCc($eic->personal_email);
        });
    }

    public function test_first_login_onboarding_and_profile_update_save_dual_email_preferences(): void
    {
        $staffer = $this->createUserWithRole('Staffer', [
            'email' => 'onboarding.user@iskolarngbayan.pup.edu.ph',
            'personal_email' => null,
            'notification_email_preference' => 'pup_webmail',
            'password' => Hash::make('thelenspupBN0'),
        ]);

        $this->actingAs($staffer);

        // First-login password change + optional Notification Email Setup
        $this->postJson('/api/profile/update-password', [
            'current_password' => 'thelenspupBN0',
            'new_password' => 'StrongPass1!',
            'new_password_confirmation' => 'StrongPass1!',
            'personal_email' => 'onboarding.personal@gmail.com',
            'notification_email_preference' => 'personal_email',
        ])
            ->assertOk()
            ->assertJsonPath('user.personal_email', 'onboarding.personal@gmail.com')
            ->assertJsonPath('user.notification_email_preference', 'personal_email')
            ->assertJsonPath('user.recommend_password_change', false);

        $staffer->refresh();
        $this->assertTrue(Hash::check('StrongPass1!', $staffer->password));
        $this->assertSame('onboarding.personal@gmail.com', $staffer->personal_email);
        $this->assertSame('personal_email', $staffer->notification_email_preference);
        $this->assertSame('onboarding.personal@gmail.com', $staffer->resolveNotificationEmail());

        // Profile update rejects personal_email preference when personal_email is cleared
        $this->postJson('/api/profile/update-info', [
            'full_name' => $staffer->full_name,
            'student_number' => $staffer->student_number,
            'email' => $staffer->email,
            'personal_email' => '',
            'notification_email_preference' => 'personal_email',
        ])->assertStatus(422)->assertJsonValidationErrors(['notification_email_preference']);

        // Switching back to pup_webmail succeeds
        $this->postJson('/api/profile/update-info', [
            'full_name' => $staffer->full_name,
            'student_number' => $staffer->student_number,
            'email' => $staffer->email,
            'personal_email' => 'onboarding.personal@gmail.com',
            'notification_email_preference' => 'pup_webmail',
        ])->assertOk()
            ->assertJsonPath('user.notification_email_preference', 'pup_webmail');

        $staffer->refresh();
        $this->assertSame($staffer->email, $staffer->resolveNotificationEmail());
    }

    public function test_routine_notifications_respect_user_preference_for_feedback_and_article_workflow(): void
    {
        Mail::fake();

        $category = Category::create(['name' => 'News', 'slug' => 'news']);

        $staffer = $this->createUserWithRole('Staffer', [
            'email' => 'writer.one@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'writer.one@gmail.com',
            'notification_email_preference' => 'personal_email',
        ]);

        $officerPrefPersonal = $this->createUserWithRole('Editor-in-Chief', [
            'email' => 'eic.notif@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'eic.notif@gmail.com',
            'notification_email_preference' => 'personal_email',
        ]);

        $officerPrefPup = $this->createUserWithRole('Associate Editor-in-Chief', [
            'email' => 'aeic.notif@pup.edu.ph',
            'personal_email' => 'aeic.notif@gmail.com',
            'notification_email_preference' => 'pup_webmail',
        ]);

        // 1. Staffer submits article for review -> Officers notified at their preferred emails
        $this->actingAs($staffer);
        $submitRes = $this->postJson('/api/staffer/submit-article', [
            'title' => 'Campus Press Freedom Forum',
            'category_id' => $category->id,
            'excerpt' => 'Highlights from the annual campus press freedom forum.',
            'content' => '<p>Detailed reporting on the campus press freedom forum.</p>',
            'action' => 'submit',
        ]);
        $submitRes->assertStatus(201);
        $articleId = $submitRes->json('article_id') ?? Article::where('title', 'Campus Press Freedom Forum')->value('id');
        $this->assertNotNull($articleId);

        Mail::assertSent(ArticleWorkflowMail::class, function (ArticleWorkflowMail $mail) use ($officerPrefPersonal) {
            return $mail->eventType === 'pending_approval'
                && $mail->hasTo($officerPrefPersonal->personal_email);
        });

        Mail::assertSent(ArticleWorkflowMail::class, function (ArticleWorkflowMail $mail) use ($officerPrefPup) {
            return $mail->eventType === 'pending_approval'
                && $mail->hasTo($officerPrefPup->email);
        });

        // 2. Officer returns submission for revision -> Staffer notified at personal_email
        $this->actingAs($officerPrefPersonal);
        $this->postJson("/api/officer/staffer-submissions/{$articleId}/draft", [
            'remarks' => 'Please verify the event date in paragraph 2.',
        ])->assertOk();

        Mail::assertSent(ArticleWorkflowMail::class, function (ArticleWorkflowMail $mail) use ($staffer) {
            return $mail->eventType === 'needs_revision'
                && $mail->hasTo($staffer->personal_email)
                && str_contains($mail->render(), 'Please verify the event date in paragraph 2.');
        });

        // 3. Re-submit and approve/publish -> Staffer notified at personal_email
        Article::where('id', $articleId)->update(['status' => 'Pending Review']);
        $this->postJson("/api/officer/staffer-submissions/{$articleId}/publish")
            ->assertOk();

        Mail::assertSent(ArticleWorkflowMail::class, function (ArticleWorkflowMail $mail) use ($staffer) {
            return $mail->eventType === 'article_published'
                && $mail->hasTo($staffer->personal_email);
        });

        // 4. Reader feedback notification routes to officers' preferred emails
        $this->postJson('/api/public/feedback', [
            'name' => 'Student Reader',
            'email' => 'reader@gmail.com',
            'category' => 'editorial',
            'subject' => 'Great coverage',
            'message' => 'Thank you for covering the campus forum thoroughly.',
        ])->assertOk();

        Mail::assertSent(FeedbackNotificationMail::class, function (FeedbackNotificationMail $mail) use ($officerPrefPersonal) {
            return $mail->hasTo($officerPrefPersonal->personal_email);
        });

        Mail::assertSent(FeedbackNotificationMail::class, function (FeedbackNotificationMail $mail) use ($officerPrefPup) {
            return $mail->hasTo($officerPrefPup->email);
        });
    }

    public function test_forgot_and_reset_password_work_with_either_pup_webmail_or_personal_email(): void
    {
        Notification::fake();

        $user = $this->createUserWithRole('Staffer', [
            'student_number' => '2025-00999-BN-0',
            'email' => 'recover.user@iskolarngbayan.pup.edu.ph',
            'personal_email' => 'recover.personal@gmail.com',
            'password' => Hash::make('OldPassword1!'),
        ]);

        // 1. Request reset via PUP Webmail -> notifies User model directly
        $this->postJson('/api/forgot-password', [
            'email' => 'recover.user@iskolarngbayan.pup.edu.ph',
        ])->assertOk();

        Notification::assertSentTo($user, ResetPasswordNotification::class);

        // 2. Request reset via Personal Email (after 60s throttle window) -> sends ResetPasswordNotification to personal_email route
        $this->travel(61)->seconds();
        Notification::fake();
        $this->postJson('/api/forgot-password', [
            'email' => 'recover.personal@gmail.com',
        ])->assertOk();

        Notification::assertSentOnDemand(
            ResetPasswordNotification::class,
            function (ResetPasswordNotification $notification, array $channels, AnonymousNotifiable $notifiable) {
                return ($notifiable->routes['mail'] ?? null) === 'recover.personal@gmail.com';
            }
        );

        // 3. Complete reset using personal_email + valid broker token
        $token = Password::broker()->createToken($user);
        $this->postJson('/api/reset-password', [
            'token' => $token,
            'email' => 'recover.personal@gmail.com',
            'password' => 'RecoveredPass1!',
            'password_confirmation' => 'RecoveredPass1!',
        ])->assertOk();

        $user->refresh();
        $this->assertTrue(Hash::check('RecoveredPass1!', $user->password));

        // 4. Student Number + new password login remains intact
        $this->postJson('/api/login', [
            'student_number' => '2025-00999-BN-0',
            'password' => 'RecoveredPass1!',
        ])->assertOk();
    }
}
