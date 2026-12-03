<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ActivityLog extends Model
{
    use HasFactory;

    public const UPDATED_AT = null;

    protected $table = 'activity_logs';

    protected $fillable = [
        'user_id',
        'action',
        'subject_type',
        'subject_id',
        'subject_name',
    ];

    /**
     * The "booted" method of the model.
     * Automatically filters out all login, logout, and profile settings events system-wide.
     */
    protected static function booted(): void
    {
        static::addGlobalScope('exclude_auth_logs', function ($builder) {
            $builder->where(function ($q) {
                $q->whereRaw("LOWER(action) NOT LIKE '%login%'")
                  ->whereRaw("LOWER(action) NOT LIKE '%logged in%'")
                  ->whereRaw("LOWER(action) NOT LIKE '%logout%'")
                  ->whereRaw("LOWER(action) NOT LIKE '%logged out%'")
                  ->whereRaw("LOWER(action) NOT LIKE '%profile%'")
                  ->whereRaw("LOWER(action) NOT LIKE '%password%'");
            });
        });

        $invalidateActivityCaches = function () {
            try {
                \Illuminate\Support\Facades\Cache::forget('officer:dashboard');
                Article::forgetRegisteredCacheKeys('cache_registry:officer_activity_logs');
            } catch (\Throwable $e) {}
        };

        static::saved($invalidateActivityCaches);
        static::deleted($invalidateActivityCaches);
    }

    /**
     * Relationship: The user (causer) who performed the action.
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * Record an activity log strictly using normalized subject columns.
     */
    public static function logAction(
        $userId,
        string $action,
        ?Model $entity = null,
        ?string $remarks = null,
        ?string $subjectType = null,
        ?string $subjectName = null
    ): self {
        $actionLower = strtolower(trim($action));
        if (
            str_contains($actionLower, 'login') ||
            str_contains($actionLower, 'logged in') ||
            str_contains($actionLower, 'logout') ||
            str_contains($actionLower, 'logged out') ||
            str_contains($actionLower, 'profile') ||
            str_contains($actionLower, 'password') ||
            str_contains($actionLower, 'draft')
        ) {
            return new static();
        }

        $resolvedType = $subjectType;
        $resolvedId = null;
        $resolvedName = $subjectName;

        if ($entity) {
            $resolvedId = $entity->getKey();
            if (!$resolvedType) {
                $resolvedType = match (true) {
                    $entity instanceof Article => 'Article',
                    $entity instanceof User => 'User',
                    $entity instanceof FinancialRecord => 'Transparency Document',
                    default => class_basename($entity),
                };
            }
            if (!$resolvedName) {
                $resolvedName = $entity->title
                    ?? $entity->full_name
                    ?? $entity->name
                    ?? $entity->school_year
                    ?? ('#' . $resolvedId);
            }
        }

        return static::create([
            'user_id' => $userId,
            'action' => $action,
            'subject_type' => $resolvedType ?: 'Article',
            'subject_id' => $resolvedId,
            'subject_name' => $resolvedName ? mb_substr((string) $resolvedName, 0, 255) : null,
        ]);
    }

    /**
     * Format the log item for consumption by timeline views and dashboard widgets.
     */
    public function formatForTimeline(): array
    {
        $user = $this->user;

        $subjectType = (string) ($this->subject_type ?: 'Article');
        if (str_contains($subjectType, '\\')) {
            $subjectType = class_basename($subjectType);
        }
        $subjectName = (string) ($this->subject_name ?: ($this->subject_id ? "#{$this->subject_id}" : 'Record'));
        $displayAction = (string) $this->action;

        $rawCreated = $this->created_at ?? now();
        if ($rawCreated instanceof \Carbon\CarbonInterface) {
            $createdAt = $rawCreated->copy()->setTimezone('Asia/Manila');
        } else {
            $createdAt = \Carbon\Carbon::parse($rawCreated)->setTimezone('Asia/Manila');
        }

        $nowPh = \Carbon\Carbon::now('Asia/Manila');
        $isToday = $createdAt->isSameDay($nowPh);
        $isYesterday = $createdAt->isSameDay($nowPh->copy()->subDay());
        $dayGroup = $isToday ? 'Today' : ($isYesterday ? 'Yesterday' : $createdAt->format('M d, Y'));

        $statementParts = static::formatStatementParts($displayAction, $subjectType, $subjectName);

        $roleName = $user?->role?->role_name ?? 'Member';
        $actorName = $user?->full_name ?? 'System';
        $avatar = $user?->avatar_url ?? ($user?->avatar ? asset($user->avatar) : asset('images/member-placeholder.svg'));

        return [
            'id' => (string) $this->id,
            'user_id' => $this->user_id,
            'user' => [
                'id' => $user?->id,
                'full_name' => $actorName,
                'role' => [
                    'role_name' => $roleName,
                ],
            ],
            'causer' => $actorName,
            'causerRole' => $roleName,
            'causerAvatar' => $avatar,
            'action' => $displayAction,
            'subject_type' => $subjectType,
            'subject_id' => $this->subject_id,
            'subject_name' => $subjectName,
            'subjectType' => $subjectType,
            'subjectName' => $subjectName,
            'statementBefore' => $statementParts['before_subject'],
            'statementAfter' => $statementParts['after_subject'],
            'statementSentence' => $statementParts['statement_sentence'],
            'timestampText' => $createdAt->diffForHumans($nowPh),
            'formattedDate' => $createdAt->format('M d, Y • g:i A'),
            'created_at' => $createdAt->toIso8601String(),
            'isoDate' => $createdAt->toIso8601String(),
            'dateKey' => $createdAt->format('Y-m-d'),
            'dayGroup' => $dayGroup,
            'avatar' => $avatar,
            'target' => $subjectName,
            'time' => $createdAt->diffForHumans($nowPh),
        ];
    }

    /**
     * Format action, subject type, and subject name into grammatically correct sentence clauses.
     *
     * @param string $action
     * @param string $subjectType
     * @param string|null $subjectName
     * @return array{before_subject: string, subject_name: string, after_subject: string, statement_sentence: string}
     */
    public static function formatStatementParts(string $action, string $subjectType, ?string $subjectName): array
    {
        $actionLower = strtolower(trim($action));
        $lowerType = strtolower(trim($subjectType));
        if (in_array($lowerType, ['record', 'desk record', 'editorial item', ''])) {
            $lowerType = 'article';
        }

        $typePhrase = "the {$lowerType}";
        if (in_array($lowerType, ['officer account', 'user account', 'user'])) {
            $typePhrase = 'the officer account';
        } elseif (in_array($lowerType, ['photo', 'photograph'])) {
            $typePhrase = 'the photo';
        } elseif (in_array($lowerType, ['media asset', 'graphic material', 'graphic'])) {
            $typePhrase = 'the media asset';
        } elseif (in_array($lowerType, ['editorial cartoon', 'cartoon'])) {
            $typePhrase = 'the editorial cartoon';
        } elseif ($lowerType === 'feedback') {
            $typePhrase = 'the feedback message';
        }

        $cleanSubjectName = trim($subjectName ?? '');
        if (in_array(strtolower($cleanSubjectName), ['record', 'desk record', 'untitled article', 'editorial item'])) {
            $cleanSubjectName = '';
        }

        $beforeSubject = '';
        $afterSubject = '';

        if ($actionLower === 'published article') {
            $beforeSubject = 'published the article';
        } elseif ($actionLower === 'approved & published article') {
            $beforeSubject = 'approved and published the article';
        } elseif ($actionLower === 'edited published article') {
            $beforeSubject = 'edited the published article';
        } elseif ($actionLower === 'unpublished article') {
            $beforeSubject = 'unpublished the article';
        } elseif ($actionLower === 'archived article') {
            $beforeSubject = 'archived the article';
        } elseif ($actionLower === 'unarchived article') {
            $beforeSubject = 'unarchived the article';
        } elseif ($actionLower === 'permanently deleted article') {
            $beforeSubject = 'permanently deleted the article';
        } elseif ($actionLower === 'created account') {
            $beforeSubject = 'created an account for';
        } elseif ($actionLower === 'updated account role') {
            $beforeSubject = 'updated the account role for';
        } elseif ($actionLower === 'activated account') {
            $beforeSubject = 'activated the account for';
        } elseif ($actionLower === 'deactivated account') {
            $beforeSubject = 'deactivated the account for';
        } elseif ($actionLower === 'uploaded transparency document') {
            $beforeSubject = 'uploaded the transparency document';
        } elseif ($actionLower === 'updated transparency document') {
            $beforeSubject = 'updated the transparency document';
        } elseif ($actionLower === 'deleted transparency document') {
            $beforeSubject = 'deleted the transparency document';
        } elseif ($actionLower === 'edited manuscript' || $actionLower === 'edited article') {
            $beforeSubject = "edited the manuscript for {$typePhrase}";
        } elseif ($actionLower === 'returned for revision' || $actionLower === 'returned article for revision') {
            $beforeSubject = "returned {$typePhrase}";
            $afterSubject = 'for revision';
        } elseif (str_starts_with($actionLower, 'returned') && str_contains($actionLower, 'revision')) {
            $noun = $typePhrase;
            if (str_contains($actionLower, 'cartoon')) {
                $noun = 'the editorial cartoon';
            } elseif (str_contains($actionLower, 'photo')) {
                $noun = 'the photo';
            } elseif (str_contains($actionLower, 'visual')) {
                $noun = 'the visual asset';
            }
            $beforeSubject = "returned {$noun}";
            $afterSubject = 'for revision';
        } elseif (str_starts_with($actionLower, 'endorsed') && str_contains($actionLower, 'eic')) {
            $noun = $typePhrase;
            if (str_contains($actionLower, 'cartoon')) {
                $noun = 'the editorial cartoon';
            } elseif (str_contains($actionLower, 'photo')) {
                $noun = 'the photo';
            } elseif (str_contains($actionLower, 'visual')) {
                $noun = 'the visual asset';
            }
            $beforeSubject = "endorsed {$noun}";
            $afterSubject = 'to the EIC';
        } elseif ($actionLower === 'assigned cover to') {
            $beforeSubject = "assigned a cover to {$typePhrase}";
        } elseif (in_array($actionLower, ['created account for', 'created user'])) {
            $beforeSubject = 'created an officer account for';
        } elseif ($actionLower === 'updated role for') {
            $beforeSubject = 'updated the role for';
        } elseif ($actionLower === 'deactivated account for') {
            $beforeSubject = 'deactivated the account for';
        } elseif ($actionLower === 'activated account for') {
            $beforeSubject = 'activated the account for';
        } elseif ($actionLower === 'viewed feedback' || $actionLower === 'read feedback') {
            $beforeSubject = 'viewed the feedback message';
        } elseif ($actionLower === 'pinned homepage top headline') {
            $beforeSubject = 'pinned as Homepage Top Headline';
        } elseif ($actionLower === 'unpinned homepage top headline') {
            $beforeSubject = 'removed Homepage Top Headline pin from';
        } elseif ($actionLower === 'approved visual artwork') {
            $beforeSubject = 'approved the visual artwork';
        } elseif ($actionLower === 'submitted editorial cartoon') {
            $beforeSubject = 'submitted the editorial cartoon';
        } elseif ($actionLower === 'resubmitted editorial cartoon') {
            $beforeSubject = 'resubmitted the editorial cartoon';
        } elseif ($actionLower === 'submitted photo') {
            $beforeSubject = 'submitted the photo';
        } elseif ($actionLower === 'resubmitted photo') {
            $beforeSubject = 'resubmitted the photo';
        } elseif (in_array($actionLower, ['submitted media', 'submitted illustration'])) {
            $beforeSubject = "submitted {$typePhrase}";
        } elseif (in_array($actionLower, ['resubmitted media', 'resubmitted illustration', 'resubmitted article', 'resubmitted'])) {
            $beforeSubject = "resubmitted {$typePhrase}";
        } elseif (str_starts_with($actionLower, 'resubmitted ')) {
            $noun = $typePhrase;
            if (str_contains($actionLower, 'cartoon')) {
                $noun = 'the editorial cartoon';
            } elseif (str_contains($actionLower, 'photo')) {
                $noun = 'the photo';
            } elseif (str_contains($actionLower, 'visual') || str_contains($actionLower, 'artwork')) {
                $noun = 'the visual artwork';
            } elseif (str_contains($actionLower, 'media') || str_contains($actionLower, 'graphic')) {
                $noun = 'the media asset';
            }
            $beforeSubject = "resubmitted {$noun}";
        } elseif (in_array($actionLower, ['emergency delete', 'emergency deleted', 'hard delete', 'hard deleted', 'permanently delete', 'permanently deleted'])) {
            $beforeSubject = "permanently deleted {$typePhrase}";
        } elseif (in_array($actionLower, ['deleted', 'deleted article'])) {
            $beforeSubject = "deleted {$typePhrase}";
        } elseif (in_array($actionLower, ['rejected', 'declined', 'rejected article', 'declined article'])) {
            $beforeSubject = "rejected {$typePhrase}";
        } elseif (in_array($actionLower, ['submitted', 'submitted article'])) {
            $beforeSubject = "submitted {$typePhrase}";
        } elseif (in_array($actionLower, ['approved', 'approved article'])) {
            $beforeSubject = "approved {$typePhrase}";
        } elseif (in_array($actionLower, ['published', 'published article'])) {
            $beforeSubject = "published {$typePhrase}";
        } elseif (in_array($actionLower, ['unpublished', 'unpublished article'])) {
            $beforeSubject = "unpublished {$typePhrase}";
        } elseif (in_array($actionLower, ['archived', 'archived article'])) {
            $beforeSubject = "archived {$typePhrase}";
        } elseif (in_array($actionLower, ['restored', 'restored article'])) {
            $beforeSubject = "restored {$typePhrase}";
        } elseif (in_array($actionLower, ['submitted', 'approved', 'published', 'unpublished', 'archived', 'restored'])) {
            $beforeSubject = "{$actionLower} {$typePhrase}";
        } else {
            $alreadyHasNoun =
                str_contains($actionLower, $lowerType) ||
                str_contains($actionLower, 'editorial cartoon') ||
                str_contains($actionLower, 'photo') ||
                str_contains($actionLower, 'media asset') ||
                str_contains($actionLower, 'visual artwork') ||
                str_contains($actionLower, 'article');
            $beforeSubject = $alreadyHasNoun ? $action : "{$action} {$typePhrase}";
        }

        $nameQuote = $cleanSubjectName !== '' ? " \"{$cleanSubjectName}\"" : '';
        $afterText = $afterSubject !== '' ? " {$afterSubject}" : '';

        return [
            'before_subject' => $beforeSubject,
            'subject_name' => $cleanSubjectName,
            'after_subject' => $afterSubject,
            'statement_sentence' => trim("{$beforeSubject}{$nameQuote}{$afterText}"),
        ];
    }
}
