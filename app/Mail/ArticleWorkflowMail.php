<?php

declare(strict_types=1);

namespace App\Mail;

use App\Models\Article;
use App\Models\User;
use Illuminate\Bus\Queueable;
use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;
use Illuminate\Queue\SerializesModels;

class ArticleWorkflowMail extends Mailable
{
    use Queueable, SerializesModels;

    public string $actionUrl;
    public string $actionLabel;
    public string $headlineText;
    public string $badgeText;
    public string $bodyMessage;

    /**
     * @param 'needs_revision'|'article_published'|'pending_approval' $eventType
     */
    public function __construct(
        public string $eventType,
        public Article $article,
        public User $recipient,
        public ?User $actor = null,
        public ?string $remarks = null,
    ) {
        $frontendUrl = rtrim((string) config('app.frontend_url', 'http://localhost:5173'), '/');
        $actorName = $actor?->full_name ?? 'An editorial member';

        if ($eventType === 'needs_revision') {
            $this->badgeText = 'Needs Revision';
            $this->headlineText = 'Your manuscript needs revision';
            $this->bodyMessage = "{$actorName} reviewed your submission \"{$article->title}\" and returned it for revision.";
            $this->actionLabel = 'Review & Revise Manuscript';
            $this->actionUrl = "{$frontendUrl}/staffer/my-submissions?tab=revision";
        } elseif ($eventType === 'article_published') {
            $this->badgeText = 'Article Published';
            $this->headlineText = 'Your article is now live!';
            $this->bodyMessage = "{$actorName} approved and published your article \"{$article->title}\" on The Lens.";
            $this->actionLabel = 'Read Published Article';
            $this->actionUrl = "{$frontendUrl}/article/" . ($article->slug ?: $article->id);
        } else {
            $this->badgeText = 'Pending Approval';
            $this->headlineText = 'New staffer article awaiting approval';
            $this->bodyMessage = "{$actorName} submitted \"{$article->title}\" for editorial review and approval.";
            $this->actionLabel = 'Review Staffer Submissions';
            $this->actionUrl = "{$frontendUrl}/officer/staffer-submissions";
        }
    }

    public function envelope(): Envelope
    {
        $subject = match ($this->eventType) {
            'needs_revision' => 'Revision Requested: ' . $this->article->title,
            'article_published' => 'Article Published: ' . $this->article->title,
            default => 'Pending Approval: ' . $this->article->title,
        };

        return new Envelope(subject: "[The Lens] {$subject}");
    }

    public function content(): Content
    {
        return new Content(
            view: 'emails.article-workflow',
            with: [
                'eventType' => $this->eventType,
                'article' => $this->article,
                'recipient' => $this->recipient,
                'actor' => $this->actor,
                'remarks' => $this->remarks,
                'badgeText' => $this->badgeText,
                'headlineText' => $this->headlineText,
                'bodyMessage' => $this->bodyMessage,
                'actionLabel' => $this->actionLabel,
                'actionUrl' => $this->actionUrl,
            ],
        );
    }
}
