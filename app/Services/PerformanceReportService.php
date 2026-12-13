<?php

declare(strict_types=1);

namespace App\Services;

use App\Mail\PerformanceDigestMail;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;

class PerformanceReportService
{
    public const VALID_PERIODS = ['weekly', 'monthly', 'yearly'];

    public function normalizePeriod(?string $period): string
    {
        $clean = strtolower(trim((string) $period));

        return in_array($clean, self::VALID_PERIODS, true) ? $clean : 'weekly';
    }

    /**
     * Build lightweight aggregated analytics report for the requested digest period.
     *
     * @return array<string, mixed>
     */
    public function buildReport(string $period = 'weekly'): array
    {
        $period = $this->normalizePeriod($period);
        $now = Carbon::now('Asia/Manila');

        [$start, $prevStart, $periodLabel, $comparisonLabel] = match ($period) {
            'monthly' => [
                $now->copy()->subMonthNoOverflow(),
                $now->copy()->subMonthsNoOverflow(2),
                'Monthly',
                'prior month',
            ],
            'yearly' => [
                $now->copy()->subYearNoOverflow(),
                $now->copy()->subYearsNoOverflow(2),
                'Yearly',
                'prior year',
            ],
            default => [
                $now->copy()->subWeek(),
                $now->copy()->subWeeks(2),
                'Weekly',
                'prior 7 days',
            ],
        };

        $appTimezone = (string) config('app.timezone', 'Asia/Manila');
        $startUtc = $start->copy()->setTimezone($appTimezone)->toDateTimeString();
        $prevStartUtc = $prevStart->copy()->setTimezone($appTimezone)->toDateTimeString();
        $nowUtc = $now->copy()->setTimezone($appTimezone)->toDateTimeString();

        // Query 1: Period comparison & queue aggregates (Published only, non-archived)
        $agg = DB::selectOne("
            SELECT
                COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN 1 END) AS cur_published,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN views ELSE 0 END), 0) AS cur_views,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN likes ELSE 0 END), 0) AS cur_likes,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN shares ELSE 0 END), 0) AS cur_shares,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN favorites ELSE 0 END), 0) AS cur_favorites,
                COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN 1 END) AS prev_published,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN views ELSE 0 END), 0) AS prev_views,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN likes ELSE 0 END), 0) AS prev_likes,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN shares ELSE 0 END), 0) AS prev_shares,
                COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN favorites ELSE 0 END), 0) AS prev_favorites
            FROM articles
        ", [
            $startUtc, $nowUtc,
            $startUtc, $nowUtc,
            $startUtc, $nowUtc,
            $startUtc, $nowUtc,
            $startUtc, $nowUtc,
            $prevStartUtc, $startUtc,
            $prevStartUtc, $startUtc,
            $prevStartUtc, $startUtc,
            $prevStartUtc, $startUtc,
            $prevStartUtc, $startUtc,
        ]);

        $curViews = (int) ($agg->cur_views ?? 0);
        $curLikes = (int) ($agg->cur_likes ?? 0);
        $curShares = (int) ($agg->cur_shares ?? 0);
        $curFavorites = (int) ($agg->cur_favorites ?? 0);
        $curPublished = (int) ($agg->cur_published ?? 0);
        $curInteractions = $curLikes + $curShares + $curFavorites;
        $curEngagementRate = round(($curInteractions / max($curViews, 1)) * 100, 2);

        $prevViews = (int) ($agg->prev_views ?? 0);
        $prevLikes = (int) ($agg->prev_likes ?? 0);
        $prevShares = (int) ($agg->prev_shares ?? 0);
        $prevFavorites = (int) ($agg->prev_favorites ?? 0);
        $prevPublished = (int) ($agg->prev_published ?? 0);
        $prevInteractions = $prevLikes + $prevShares + $prevFavorites;
        $prevEngagementRate = round(($prevInteractions / max($prevViews, 1)) * 100, 2);

        // Query 2: Best category in the window (Published only, non-archived; falls back to all-time published if window empty)
        $bestCategory = DB::table('articles as a')
            ->join('categories as c', 'c.id', '=', 'a.category_id')
            ->whereRaw("LOWER(a.status) = 'published'")
            ->where('a.is_archived', false)
            ->whereNull('a.deleted_at')
            ->whereRaw('COALESCE(a.published_at, a.created_at) >= ?', [$startUtc])
            ->groupBy('c.id', 'c.name')
            ->orderByDesc(DB::raw('COALESCE(SUM(a.views), 0)'))
            ->selectRaw('c.name AS name, COUNT(a.id) AS article_count, COALESCE(SUM(a.views), 0) AS total_views')
            ->first();

        if (!$bestCategory) {
            $bestCategory = DB::table('articles as a')
                ->join('categories as c', 'c.id', '=', 'a.category_id')
                ->whereRaw("LOWER(a.status) = 'published'")
                ->where('a.is_archived', false)
                ->whereNull('a.deleted_at')
                ->groupBy('c.id', 'c.name')
                ->orderByDesc(DB::raw('COALESCE(SUM(a.views), 0)'))
                ->selectRaw('c.name AS name, COUNT(a.id) AS article_count, COALESCE(SUM(a.views), 0) AS total_views')
                ->first();
        }

        $topArticlesQuery = static function (?string $minPublishedUtc) {
            $q = DB::table('articles as a')
                ->leftJoin('categories as c', 'c.id', '=', 'a.category_id')
                ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->whereRaw("LOWER(a.status) = 'published'")
                ->where('a.is_archived', false)
                ->whereNull('a.deleted_at');
            if ($minPublishedUtc !== null) {
                $q->whereRaw('COALESCE(a.published_at, a.created_at) >= ?', [$minPublishedUtc]);
            }

            return $q;
        };

        $articleSelect = [
            'a.id',
            'a.title',
            'a.slug',
            'a.views',
            'a.likes',
            'a.shares',
            'a.favorites',
            'a.published_at',
            'c.name AS category_name',
            'u.full_name AS author_name',
        ];

        // Query 3: Top 5 performing published articles based on views (falls back to all-time if window empty)
        $topArticles = $topArticlesQuery($startUtc)
            ->orderByDesc('a.views')
            ->orderByDesc('a.published_at')
            ->limit(5)
            ->get($articleSelect);

        if ($topArticles->isEmpty()) {
            $topArticles = $topArticlesQuery(null)
                ->orderByDesc('a.views')
                ->orderByDesc('a.published_at')
                ->limit(5)
                ->get($articleSelect);
        }

        // Query 4 & 5: 1 Most Liked and 1 Most Shared article (falls back to all-time if window empty)
        $mostLikedArticle = $topArticlesQuery($startUtc)
            ->orderByDesc('a.likes')
            ->orderByDesc('a.views')
            ->orderByDesc('a.published_at')
            ->first($articleSelect);

        if (!$mostLikedArticle) {
            $mostLikedArticle = $topArticlesQuery(null)
                ->orderByDesc('a.likes')
                ->orderByDesc('a.views')
                ->orderByDesc('a.published_at')
                ->first($articleSelect);
        }

        $mostSharedArticle = $topArticlesQuery($startUtc)
            ->orderByDesc('a.shares')
            ->orderByDesc('a.views')
            ->orderByDesc('a.published_at')
            ->first($articleSelect);

        if (!$mostSharedArticle) {
            $mostSharedArticle = $topArticlesQuery(null)
                ->orderByDesc('a.shares')
                ->orderByDesc('a.views')
                ->orderByDesc('a.published_at')
                ->first($articleSelect);
        }

        // Query 6 & 7: Journalist leaderboards (published & non-archived, credits co-authors & primary user without double counting)
        $fetchTopJournalists = static function (?string $minPublishedUtc, string $orderBy, int $limit): Collection {
            $dateClause = $minPublishedUtc !== null ? 'AND COALESCE(a.published_at, a.created_at) >= ?' : '';
            $bindings = $minPublishedUtc !== null ? [$minPublishedUtc] : [];

            $rows = DB::select("
                SELECT
                    u.id AS user_id,
                    u.full_name AS full_name,
                    COALESCE(r.role_name, 'Member') AS role_name,
                    COUNT(DISTINCT a.id) AS articles_count,
                    COALESCE(SUM(a.views), 0) AS total_views,
                    COALESCE(SUM(a.likes), 0) AS total_likes,
                    COALESCE(SUM(a.shares), 0) AS total_shares,
                    COALESCE(SUM(a.favorites), 0) AS total_favorites
                FROM (
                    SELECT article_id, user_id FROM article_authors
                    UNION
                    SELECT id AS article_id, user_id FROM articles WHERE user_id IS NOT NULL
                ) au
                INNER JOIN articles a ON a.id = au.article_id
                INNER JOIN users u ON u.id = au.user_id
                LEFT JOIN roles r ON r.id = u.role_id
                WHERE LOWER(a.status) = 'published'
                  AND NOT a.is_archived
                  AND a.deleted_at IS NULL
                  {$dateClause}
                GROUP BY u.id, u.full_name, r.role_name
                ORDER BY {$orderBy}
                LIMIT {$limit}
            ", $bindings);

            return collect($rows);
        };

        $topJournalists = $fetchTopJournalists($startUtc, 'total_views DESC, articles_count DESC, u.full_name ASC', 5);
        if ($topJournalists->isEmpty()) {
            $topJournalists = $fetchTopJournalists(null, 'total_views DESC, articles_count DESC, u.full_name ASC', 5);
        }

        $topPublishedJournalist = $fetchTopJournalists($startUtc, 'articles_count DESC, total_views DESC, u.full_name ASC', 1)->first();
        if (!$topPublishedJournalist) {
            $topPublishedJournalist = $fetchTopJournalists(null, 'articles_count DESC, total_views DESC, u.full_name ASC', 1)->first();
        }

        $formatJournalist = static fn ($row): array => [
            'id' => (int) $row->user_id,
            'name' => (string) $row->full_name,
            'role' => (string) ($row->role_name ?? 'Member'),
            'articles_count' => (int) ($row->articles_count ?? 0),
            'views' => (int) ($row->total_views ?? 0),
            'likes' => (int) ($row->total_likes ?? 0),
            'shares' => (int) ($row->total_shares ?? 0),
            'favorites' => (int) ($row->total_favorites ?? 0),
        ];

        $calcDelta = static function (int|float $current, int|float $previous): array {
            $diff = $current - $previous;
            $pct = $previous > 0
                ? round(($diff / $previous) * 100, 1)
                : ($current > 0 ? 100.0 : 0.0);

            return [
                'current' => $current,
                'previous' => $previous,
                'diff' => $diff,
                'percent' => $pct,
                'direction' => $diff > 0 ? 'up' : ($diff < 0 ? 'down' : 'flat'),
            ];
        };

        $frontendUrl = rtrim((string) config('app.frontend_url', env('FRONTEND_URL', config('app.url'))), '/');
        $formatArticleHighlight = static function ($row) use ($frontendUrl): ?array {
            if (!$row) {
                return null;
            }

            return [
                'id' => (int) $row->id,
                'title' => (string) $row->title,
                'slug' => (string) $row->slug,
                'url' => $frontendUrl . '/article/' . $row->slug,
                'category' => (string) ($row->category_name ?? 'General'),
                'author' => (string) ($row->author_name ?? 'The Lens'),
                'views' => (int) ($row->views ?? 0),
                'likes' => (int) ($row->likes ?? 0),
                'shares' => (int) ($row->shares ?? 0),
                'favorites' => (int) ($row->favorites ?? 0),
            ];
        };

        return [
            'period' => $period,
            'period_label' => $periodLabel,
            'comparison_label' => $comparisonLabel,
            'range_label' => $start->format('M d, Y') . ' – ' . $now->format('M d, Y'),
            'generated_at' => $now->format('M d, Y · g:i A') . ' PHT',
            'dashboard_url' => $frontendUrl . '/officer/dashboard',
            'metrics' => [
                'articles_published' => $curPublished,
                'views' => $curViews,
                'likes' => $curLikes,
                'shares' => $curShares,
                'favorites' => $curFavorites,
                'engagement_rate' => $curEngagementRate,
            ],
            'previous' => [
                'articles_published' => $prevPublished,
                'views' => $prevViews,
                'likes' => $prevLikes,
                'shares' => $prevShares,
                'favorites' => $prevFavorites,
                'engagement_rate' => $prevEngagementRate,
            ],
            'deltas' => [
                'articles_published' => $calcDelta($curPublished, $prevPublished),
                'views' => $calcDelta($curViews, $prevViews),
                'likes' => $calcDelta($curLikes, $prevLikes),
                'shares' => $calcDelta($curShares, $prevShares),
                'favorites' => $calcDelta($curFavorites, $prevFavorites),
                'engagement_rate' => $calcDelta($curEngagementRate, $prevEngagementRate),
            ],
            'best_category' => $bestCategory ? [
                'name' => (string) $bestCategory->name,
                'article_count' => (int) $bestCategory->article_count,
                'views' => (int) $bestCategory->total_views,
            ] : null,
            'top_published_journalist' => $topPublishedJournalist ? $formatJournalist($topPublishedJournalist) : null,
            'most_liked_article' => $formatArticleHighlight($mostLikedArticle),
            'most_shared_article' => $formatArticleHighlight($mostSharedArticle),
            'top_articles' => $topArticles->map(fn ($row) => $formatArticleHighlight($row))->filter()->values()->all(),
            'top_journalists' => $topJournalists->map($formatJournalist)->values()->all(),
        ];
    }

    /**
     * Active President and Executive Vice President accounts eligible for performance digests.
     *
     * @return Collection<int, User>
     */
    public function resolveRecipients(): Collection
    {
        return User::with('role:id,role_name')
            ->whereNotNull('pup_webmail')
            ->where('pup_webmail', '!=', '')
            ->where(function ($q) {
                $q->whereNull('account_status')
                  ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
            })
            ->whereHas('role', function ($q) {
                $q->whereRaw("LOWER(TRIM(role_name)) IN ('president', 'executive vice president', 'vice president')");
            })
            ->get(['id', 'full_name', 'pup_webmail', 'personal_email', 'notification_email_preference', 'role_id', 'account_status'])
            ->filter(fn (User $u) => filter_var($u->email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (User $u) => strtolower(trim((string) $u->email)))
            ->values();
    }

    /**
     * Dispatch the branded Brevo performance email digest to all eligible officers (President & EVP).
     * Always dual-delivers to PUP Webmail (To) and Personal Email (CC) when personal_email is set.
     *
     * @return array<string, mixed>
     */
    public function sendDigest(string $period = 'weekly'): array
    {
        $report = $this->buildReport($period);
        $recipients = $this->resolveRecipients();

        foreach ($recipients as $recipient) {
            $mailer = Mail::to($recipient->email);
            $ccEmail = $recipient->getDigestCcEmail();
            if ($ccEmail !== null) {
                $mailer->cc($ccEmail);
            }
            $mailer->send(new PerformanceDigestMail($report, $recipient));
        }

        return [
            'period' => $report['period'],
            'period_label' => $report['period_label'],
            'range_label' => $report['range_label'],
            'recipients_count' => $recipients->count(),
            'recipients' => $recipients->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->full_name,
                'email' => (string) $u->email,
                'personal_email' => $u->getDigestCcEmail(),
                'role' => (string) ($u->role?->role_name ?? 'Officer'),
            ])->values()->all(),
            'report' => $report,
        ];
    }
}
