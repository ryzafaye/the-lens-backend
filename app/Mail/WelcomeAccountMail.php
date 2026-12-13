<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class WelcomeAccountMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $loginUrl;

    public function __construct(
        public User $account,
        public string $initialPassword = 'thelenspupBN0',
        ?string $loginUrl = null,
    ) {
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $this->loginUrl = $loginUrl ?: ($frontendUrl . '/login');
    }

    public function envelope(): Envelope
    {
        return new Envelope(
            subject: 'Welcome to The Lens Publication — Your Account Credentials',
        );
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.welcome-account',
            with: [
                'account' => $this->account,
                'roleName' => $this->account->role?->role_name ?? 'Member',
                'initialPassword' => $this->initialPassword,
                'loginUrl' => $this->loginUrl,
            ],
        );
    }
}
