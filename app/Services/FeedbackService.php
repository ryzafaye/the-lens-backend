<?php

namespace App\Services;

use App\Mail\FeedbackNotificationMail;
use App\Models\Feedback;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;

class FeedbackService
{
    /**
     * Active officers allowed to access Feedback to the Editor with valid emails.
     *
     * @return Collection<int, User>
     */
    public function resolveNotificationRecipients(): Collection
    {
        $allowedRoles = array_map('strtolower', [
            ...RolePermissionService::FEEDBACK_ROLES,
            'Vice President',
        ]);

        return User::with('role:id,role_name')
            ->whereNotNull('pup_webmail')
            ->where('pup_webmail', '!=', '')
            ->where(function ($q) {
                $q->whereNull('account_status')
                  ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
            })
            ->whereHas('role', function ($q) use ($allowedRoles) {
                $placeholders = implode(', ', array_fill(0, count($allowedRoles), '?'));
                $q->whereRaw("LOWER(TRIM(role_name)) IN ({$placeholders})", $allowedRoles);
            })
            ->get(['id', 'full_name', 'pup_webmail', 'personal_email', 'notification_email_preference', 'role_id', 'account_status'])
            ->filter(fn (User $u) => filter_var($u->resolveNotificationEmail(), FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (User $u) => strtolower($u->resolveNotificationEmail()))
            ->values();
    }

    /**
     * Send a routine email notification to officers with Feedback Inbox access,
     * respecting each officer's notification_email_preference.
     */
    public function notifyEligibleOfficers(Feedback $feedback): int
    {
        $recipients = $this->resolveNotificationRecipients();
        $sent = 0;

        foreach ($recipients as $recipient) {
            try {
                Mail::to($recipient->resolveNotificationEmail())->send(new FeedbackNotificationMail($feedback, $recipient));
                $sent++;
            } catch (\Throwable $e) {
                Log::warning('Failed to dispatch feedback notification email.', [
                    'feedback_id' => $feedback->id,
                    'recipient_id' => $recipient->id,
                    'error' => $e->getMessage(),
                ]);
            }
        }

        return $sent;
    }
    /**
     * Retrieve all reader feedback submissions ordered newest first,
     * formatted for the EIC and Executive Feedback Inbox UI.
     */
    public function getInboxMessages(): array
    {
        return Feedback::orderByDesc('created_at')
            ->orderByDesc('id')
            ->get()
            ->map(function (Feedback $item) {
                return [
                    'id' => $item->id,
                    'name' => $item->name,
                    'email' => $item->email,
                    'subject' => $item->subject,
                    'message' => $item->message,
                    'isRead' => (bool) $item->is_read,
                    'is_read' => (bool) $item->is_read,
                    'date' => $item->created_at ? $item->created_at->format('M j, Y') : 'Recent',
                    'fullDate' => $item->created_at ? $item->created_at->format('M j, Y \a\t g:i A') : 'Recent',
                    'timestamp' => $item->created_at ? $item->created_at->getTimestampMs() : 0,
                ];
            })
            ->values()
            ->all();
    }

    /**
     * Mark a specific feedback submission as read.
     */
    public function markAsRead(int $id): Feedback
    {
        $feedback = Feedback::findOrFail($id);
        if (!$feedback->is_read) {
            $feedback->is_read = true;
            $feedback->save();
        }

        return $feedback;
    }
}
