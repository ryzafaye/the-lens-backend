<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\ArticleWorkflowMail;
use App\Models\Article;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class ArticleNotificationService
{
    /**
     * Notify a staffer (via their preferred notification email) that their submission needs revision.
     */
    public function notifyStafferNeedsRevision(Article $article, User $officer, string $remarks): bool
    {
        $article->loadMissing(['user', 'category']);
        $staffer = $article->user;
        if (!$staffer || $staffer->isDeactivated()) {
            return false;
        }

        $targetEmail = $staffer->resolveNotificationEmail();
        if ($targetEmail === '' || filter_var($targetEmail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            Mail::to($targetEmail)->send(new ArticleWorkflowMail('needs_revision', $article, $staffer, $officer, $remarks));
            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch revision-requested notification email.', [
                'article_id' => $article->id,
                'recipient_id' => $staffer->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Notify a staffer (via their preferred notification email) that their submission was approved & published.
     */
    public function notifyStafferArticlePublished(Article $article, User $officer): bool
    {
        $article->loadMissing(['user', 'category']);
        $staffer = $article->user;
        if (!$staffer || $staffer->isDeactivated()) {
            return false;
        }

        $targetEmail = $staffer->resolveNotificationEmail();
        if ($targetEmail === '' || filter_var($targetEmail, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        try {
            Mail::to($targetEmail)->send(new ArticleWorkflowMail('article_published', $article, $staffer, $officer));
            return true;
        } catch (\Throwable $e) {
            Log::warning('Failed to dispatch article-published notification email.', [
                'article_id' => $article->id,
                'recipient_id' => $staffer->id,
                'error' => $e->getMessage(),
            ]);
            return false;
        }
    }

    /**
     * Notify active officers (via each officer's preferred notification email) when a staffer submits an article for approval.
     */
    public function notifyOfficersPendingApproval(Article $article, User $staffer): int
    {
        $article->loadMissing(['category']);

        $officerRolesLower = array_map('strtolower', [
            ...RolePermissionService::OFFICER_ROLES,
            'Vice President',
        ]);
        $placeholders = implode(', ', array_fill(0, count($officerRolesLower), '?'));

        $officers = User::with('role:id,role_name')
            ->where('id', '!=', $staffer->id)
            ->where(function ($q) {
                $q->whereNull('account_status')
                  ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
            })
            ->whereHas('role', function ($q) use ($placeholders, $officerRolesLower) {
                $q->whereRaw("LOWER(TRIM(role_name)) IN ({$placeholders})", $officerRolesLower);
            })
            ->get(['id', 'full_name', 'pup_webmail', 'personal_email', 'notification_email_preference', 'role_id', 'account_status'])
            ->filter(fn (User $u) => filter_var($u->resolveNotificationEmail(), FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (User $u) => strtolower($u->resolveNotificationEmail()))
            ->values();

        $sent = 0;
        foreach ($officers as $officer) {
            try {
                Mail::to($officer->resolveNotificationEmail())
                    ->send(new ArticleWorkflowMail('pending_approval', $article, $officer, $staffer));
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch pending-approval notification email.', [
                    'article_id' => $article->id,
                    'recipient_id' => $officer->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }
}
