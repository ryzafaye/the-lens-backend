<?php

namespace Tests\Feature;

use App\Mail\FeedbackNotificationMail;
use App\Models\Feedback;
use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FeedbackInboxTest extends TestCase
{
    use RefreshDatabase;

    public function test_public_feedback_submission_saves_email_to_database(): void
    {
        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Maria Clara',
            'email' => 'maria.clara@example.com',
            'subject' => 'Great Campus Coverage',
            'message' => 'Thank you for the thorough coverage of the student assembly.',
            'category' => 'editorial',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'success' => true,
            ]);

        $this->assertDatabaseHas('feedback', [
            'name' => 'Maria Clara',
            'email' => 'maria.clara@example.com',
            'subject' => 'Great Campus Coverage',
            'is_read' => false,
        ]);
    }

    public function test_public_feedback_rejects_invalid_email(): void
    {
        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Maria Clara',
            'email' => 'invalid-email-format',
            'subject' => 'Test Subject',
            'message' => 'Test message body.',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_eic_can_view_feedback_inbox_and_mark_message_as_read(): void
    {
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'EIC Officer',
            'student_number' => '2023-10001-BN-0',
            'password' => bcrypt('password123'),
        ]);

        $feedback = Feedback::create([
            'name' => 'Student Reader',
            'email' => 'reader@example.com',
            'subject' => 'Clarification Request',
            'message' => 'Could you share the schedule for the next issue?',
            'is_read' => false,
        ]);

        $listResponse = $this->actingAs($eic)->getJson('/api/officer/feedback-inbox');
        $listResponse->assertStatus(200)
            ->assertJsonCount(1, 'feedbacks')
            ->assertJsonFragment([
                'id' => $feedback->id,
                'email' => 'reader@example.com',
                'subject' => 'Clarification Request',
                'isRead' => false,
            ]);

        $readResponse = $this->actingAs($eic)->patchJson("/api/officer/feedback-inbox/{$feedback->id}/read");
        $readResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'id' => $feedback->id,
                'is_read' => true,
            ]);

        $this->assertDatabaseHas('feedback', [
            'id' => $feedback->id,
            'is_read' => true,
        ]);
    }

    public function test_president_can_view_feedback_inbox_and_mark_message_as_read(): void
    {
        $presRole = Role::firstOrCreate(['role_name' => 'President']);
        $president = User::create([
            'role_id' => $presRole->id,
            'full_name' => 'Org President',
            'student_number' => '2023-20001-BN-0',
            'password' => bcrypt('password123'),
        ]);

        $feedback = Feedback::create([
            'name' => null,
            'email' => 'anon.tip@example.com',
            'subject' => 'Editorial Tip',
            'message' => 'Please look into the campus library hours.',
            'is_read' => false,
        ]);

        $listResponse = $this->actingAs($president)->getJson('/api/officer/feedback-inbox');
        $listResponse->assertStatus(200)
            ->assertJsonCount(1, 'feedbacks')
            ->assertJsonFragment([
                'id' => $feedback->id,
                'email' => 'anon.tip@example.com',
                'subject' => 'Editorial Tip',
                'isRead' => false,
            ]);

        $readResponse = $this->actingAs($president)->patchJson("/api/officer/feedback-inbox/{$feedback->id}/read");
        $readResponse->assertStatus(200)
            ->assertJson([
                'success' => true,
                'id' => $feedback->id,
                'is_read' => true,
            ]);

        $this->assertDatabaseHas('feedback', [
            'id' => $feedback->id,
            'is_read' => true,
        ]);
    }

    public function test_feedback_inbox_reports_accurate_unread_count(): void
    {
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'Chief Editor',
            'student_number' => '2023-10002-BN-0',
            'password' => bcrypt('password123'),
        ]);

        $feedback = Feedback::create([
            'name' => 'Concerned Student',
            'email' => 'student@example.com',
            'subject' => 'Coverage Idea',
            'message' => 'Please cover the upcoming general assembly.',
            'is_read' => false,
        ]);

        Feedback::create([
            'name' => 'Reader Two',
            'email' => 'reader2@example.com',
            'subject' => 'Issue Feedback',
            'message' => 'Great layout on the latest release.',
            'is_read' => true,
        ]);

        $this->actingAs($eic)->getJson('/api/officer/feedback-inbox')
            ->assertStatus(200)
            ->assertJsonPath('unreadCount', 1);

        $this->actingAs($eic)->patchJson("/api/officer/feedback-inbox/{$feedback->id}/read")
            ->assertStatus(200);

        $this->actingAs($eic)->getJson('/api/officer/feedback-inbox')
            ->assertStatus(200)
            ->assertJsonPath('unreadCount', 0);
    }

    public function test_non_pres_vp_executive_cannot_access_feedback_inbox(): void
    {
        $treasurerRole = Role::firstOrCreate(['role_name' => 'Treasurer']);
        $treasurer = User::create([
            'role_id' => $treasurerRole->id,
            'full_name' => 'Org Treasurer',
            'student_number' => '2023-30001-BN-0',
            'password' => bcrypt('password123'),
        ]);

        $response = $this->actingAs($treasurer)->getJson('/api/officer/feedback-inbox');
        $response->assertStatus(403);
    }

    public function test_public_feedback_notifies_only_active_feedback_roles_via_email(): void
    {
        Mail::fake();

        $presRole = Role::firstOrCreate(['role_name' => 'President']);
        $evpRole = Role::firstOrCreate(['role_name' => 'Executive Vice President']);
        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $aeicRole = Role::firstOrCreate(['role_name' => 'Associate Editor-in-Chief']);
        $treasurerRole = Role::firstOrCreate(['role_name' => 'Treasurer']);
        $stafferRole = Role::firstOrCreate(['role_name' => 'Staffer']);

        $pres = User::create([
            'role_id' => $presRole->id,
            'full_name' => 'Pres User',
            'student_number' => '2026-10001-BN-0',
            'email' => 'pres.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $evp = User::create([
            'role_id' => $evpRole->id,
            'full_name' => 'EVP User',
            'student_number' => '2026-10002-BN-0',
            'email' => 'evp.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $eic = User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'EIC User',
            'student_number' => '2026-10003-BN-0',
            'email' => 'eic.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        $aeic = User::create([
            'role_id' => $aeicRole->id,
            'full_name' => 'AEIC User',
            'student_number' => '2026-10004-BN-0',
            'email' => 'aeic.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        // Deactivated EIC should NOT receive email
        User::create([
            'role_id' => $eicRole->id,
            'full_name' => 'Inactive EIC',
            'student_number' => '2026-10005-BN-0',
            'email' => 'inactive.eic@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'deactivated',
        ]);
        // Non-feedback officer and staffer should NOT receive email
        User::create([
            'role_id' => $treasurerRole->id,
            'full_name' => 'Treasurer User',
            'student_number' => '2026-10006-BN-0',
            'email' => 'treasurer.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);
        User::create([
            'role_id' => $stafferRole->id,
            'full_name' => 'Staffer User',
            'student_number' => '2026-10007-BN-0',
            'email' => 'staffer.fb@thelens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->postJson('/api/public/feedback', [
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'subject' => 'News Tip on Enrollment',
            'message' => 'Please investigate the new enrollment queue system.',
        ])->assertStatus(200);

        Mail::assertSent(FeedbackNotificationMail::class, 4);
        Mail::assertSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo($pres->email));
        Mail::assertSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo($evp->email));
        Mail::assertSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo($eic->email));
        Mail::assertSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo($aeic->email));
        Mail::assertNotSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo('inactive.eic@thelens.test'));
        Mail::assertNotSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo('treasurer.fb@thelens.test'));
        Mail::assertNotSent(FeedbackNotificationMail::class, fn (FeedbackNotificationMail $m) => $m->hasTo('staffer.fb@thelens.test'));

        $rendered = (new FeedbackNotificationMail(Feedback::latest('id')->firstOrFail(), $eic))->render();
        $this->assertStringContainsString('News Tip on Enrollment', $rendered);
        $this->assertStringContainsString('Juan Dela Cruz', $rendered);
        $this->assertStringContainsString('/officer/feedback', $rendered);
    }
}
