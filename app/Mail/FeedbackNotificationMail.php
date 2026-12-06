<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Feedback;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class FeedbackNotificationMail extends Mailable
{
    use Queueable, SerializesModels;

    public function __construct(
        public readonly Feedback $feedback,
        public readonly ?User $recipient = null,
    ) {}

    public function envelope(): Envelope
    {
        $subjectLine = trim((string) ($this->feedback->subject ?: 'General Feedback'));

        return new Envelope(
            subject: "The Lens — New Reader Feedback: {$subjectLine}",
        );
    }

    public function content(): Content
    {
        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', config('app.url'))), '/');

        return new Content(
            view: 'emails.feedback-notification',
            with: [
                'feedback' => $this->feedback,
                'recipient' => $this->recipient,
                'inboxUrl' => $frontendUrl . '/officer/feedback',
            ],
        );
    }
}
