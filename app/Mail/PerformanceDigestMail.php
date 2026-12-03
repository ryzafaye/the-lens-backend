<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class PerformanceDigestMail extends Mailable
{
    use Queueable, SerializesModels;

    /**
     * @param  array<string, mixed>  $report
     */
    public function __construct(
        public readonly array $report,
        public readonly ?User $recipient = null,
    ) {}

    public function envelope(): Envelope
    {
        $label = (string) ($this->report['period_label'] ?? 'Weekly');
        $range = (string) ($this->report['range_label'] ?? '');

        return new Envelope(
            subject: "The Lens — {$label} Publication Performance Digest ({$range})",
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.performance-digest',
            with: [
                'report' => $this->report,
                'recipient' => $this->recipient,
            ],
        );
    }
}
