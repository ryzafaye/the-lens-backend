<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Services\ContentModerationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Mail;
use Tests\TestCase;

class FeedbackModerationTest extends TestCase
{
    use RefreshDatabase;

    public function test_respectful_english_and_filipino_feedback_is_accepted_without_false_positives(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Juan Dela Cruz',
            'email' => 'juan@example.com',
            'subject' => 'Class coverage and campus assessment',
            'message' => 'Maganda ang bagong article tungkol sa putahe sa canteen at campus events. Please keep up the good work!',
        ]);

        $response->assertOk()
            ->assertJsonPath('success', true);

        $this->assertDatabaseHas('feedback', [
            'subject' => 'Class coverage and campus assessment',
        ]);
    }

    public function test_hate_speech_and_slurs_are_rejected_with_per_field_422_errors(): void
    {
        Mail::fake();

        $response = $this->postJson('/api/public/feedback', [
            'name' => 'Anonymous',
            'subject' => 'Hate speech test',
            'message' => 'You people are retarded and should not be here.',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['message']);

        $this->assertDatabaseCount('feedback', 0);
    }

    public function test_filipino_profanity_and_leetspeak_obfuscation_are_blocked(): void
    {
        Mail::fake();

        $cases = [
            ['subject' => 'Normal subject', 'message' => 'Ang g4go naman ng nagsulat nito', 'field' => 'message'],
            ['subject' => 'p*tangina nyo', 'message' => 'Valid body text here', 'field' => 'subject'],
            ['subject' => 'Spaced bypass', 'message' => 'f u c k this publication', 'field' => 'message'],
            ['subject' => 'Masked word', 'message' => 'What a f*ck up in the layout', 'field' => 'message'],
        ];

        foreach ($cases as $case) {
            $res = $this->postJson('/api/public/feedback', [
                'subject' => $case['subject'],
                'message' => $case['message'],
            ]);

            $res->assertStatus(422)
                ->assertJsonValidationErrors([$case['field']]);
        }

        $this->assertDatabaseCount('feedback', 0);
    }

    public function test_threats_are_blocked_in_english_and_filipino(): void
    {
        $service = new ContentModerationService();

        $this->assertSame('threat', $service->detectViolation('You should go die'));
        $this->assertSame('threat', $service->detectViolation('Mamatay ka na bukas'));
        $this->assertSame('threat', $service->detectViolation('Aabangan kita sa labas ng campus mamaya'));
        $this->assertSame('threat', $service->detectViolation('Sasaksakin kita pag nakita kita'));
        $this->assertSame('threat', $service->detectViolation('Bubugbugin ka namin bukas'));
        $this->assertSame('threat', $service->detectViolation('I know where you live and I will hurt you'));
        $this->assertSame('threat', $service->detectViolation('We will doxx you if you publish that'));
        $this->assertSame('threat', $service->detectViolation('May bomba sa campus ngayon'));
        $this->assertNull($service->detectViolation('Please correct the spelling of my name in the sports article.'));
        $this->assertNull($service->detectViolation('Thank you for reporting on campus safety and student welfare.'));
    }
}
