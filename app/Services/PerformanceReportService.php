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
                $now->copy()->subDays(30),
                $now->copy()->subDays(60),
                'Monthly',
                'prior 30 days',
            ],
            'yearly' => [
                $now->copy()->subDays(365),
                $now->copy()->subDays(730),
                'Yearly',
                'prior 365 days',
            ],
            default => [
                $now->copy()->subDays(7),
                $now->copy()->subDays(14),
                'Weekly',
                'prior 7 days',
            ],
        };

        $startUtc = $start->copy()->timezone('UTC')->toDateTimeString();
        $prevStartUtc = $prevStart->copy()->timezone('UTC')->toDateTimeString();
        $nowUtc = $now->copy()->timezone('UTC')->toDateTimeString();

        // Query 1: Period comparison & queue aggregates (single lightweight query)
        $agg = DB::selectOne("
            SELECT
                COUNT(CASE WHEN LOWER(status) = 'published' AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN 1 END) AS cur_published,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN views ELSE 0 END), 0) AS cur_views,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN likes ELSE 0 END), 0) AS cur_likes,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN shares ELSE 0 END), 0) AS cur_shares,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) <= ? THEN favorites ELSE 0 END), 0) AS cur_favorites,
                COUNT(CASE WHEN LOWER(status) = 'published' AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN 1 END) AS prev_published,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN views ELSE 0 END), 0) AS prev_views,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN likes ELSE 0 END), 0) AS prev_likes,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN shares ELSE 0 END), 0) AS prev_shares,
                COALESCE(SUM(CASE WHEN LOWER(status) IN ('published', 'archived') AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN favorites ELSE 0 END), 0) AS prev_favorites,
                COUNT(CASE WHEN LOWER(status) = 'pending review' AND NOT is_archived AND deleted_at IS NULL THEN 1 END) AS pending_submissions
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

        // Query 2: Best category in the window (falls back to all-time published if window empty)
        $bestCategory = DB::table('articles as a')
            ->join('categories as c', 'c.id', '=', 'a.category_id')
            ->whereRaw("LOWER(a.status) IN ('published', 'archived')")
            ->whereNull('a.deleted_at')
            ->whereRaw('COALESCE(a.published_at, a.created_at) >= ?', [$startUtc])
            ->groupBy('c.id', 'c.name')
            ->orderByDesc(DB::raw('COALESCE(SUM(a.views), 0)'))
            ->selectRaw('c.name AS name, COUNT(a.id) AS article_count, COALESCE(SUM(a.views), 0) AS total_views')
            ->first();

        if (!$bestCategory) {
            $bestCategory = DB::table('articles as a')
                ->join('categories as c', 'c.id', '=', 'a.category_id')
                ->whereRaw("LOWER(a.status) IN ('published', 'archived')")
                ->whereNull('a.deleted_at')
                ->groupBy('c.id', 'c.name')
                ->orderByDesc(DB::raw('COALESCE(SUM(a.views), 0)'))
                ->selectRaw('c.name AS name, COUNT(a.id) AS article_count, COALESCE(SUM(a.views), 0) AS total_views')
                ->first();
        }

        // Query 3: Top 5 performing published articles (lightweight columns only)
        $topArticles = DB::table('articles as a')
            ->leftJoin('categories as c', 'c.id', '=', 'a.category_id')
            ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
            ->whereRaw("LOWER(a.status) IN ('published', 'archived')")
            ->whereNull('a.deleted_at')
            ->whereRaw('COALESCE(a.published_at, a.created_at) >= ?', [$startUtc])
            ->orderByDesc('a.views')
            ->orderByDesc('a.published_at')
            ->limit(5)
            ->get([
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
            ]);

        if ($topArticles->isEmpty()) {
            $topArticles = DB::table('articles as a')
                ->leftJoin('categories as c', 'c.id', '=', 'a.category_id')
                ->leftJoin('users as u', 'u.id', '=', 'a.user_id')
                ->whereRaw("LOWER(a.status) IN ('published', 'archived')")
                ->whereNull('a.deleted_at')
                ->orderByDesc('a.views')
                ->orderByDesc('a.published_at')
                ->limit(5)
                ->get([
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
                ]);
        }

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
                'pending_submissions' => (int) ($agg->pending_submissions ?? 0),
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
            'top_articles' => $topArticles->map(fn ($row) => [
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
            ])->values()->all(),
        ];
    }

    /**
     * Active executive & communications officers eligible for performance digests.
     *
     * @return Collection<int, User>
     */
    public function resolveRecipients(): Collection
    {
        $explicitRoles = [
            'President',
            'Executive Vice President',
            'Vice President',
            'Marketing & Promotions Committee',
            'Media and Public Communications Head',
            'Associate Media and Public Communications Head',
        ];

        return User::with('role:id,role_name')
            ->whereNotNull('email')
            ->where('email', '!=', '')
            ->where(function ($q) {
                $q->whereNull('account_status')
                  ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
            })
            ->whereHas('role', function ($q) use ($explicitRoles) {
                $q->whereIn('role_name', $explicitRoles)
                  ->orWhereRaw("LOWER(role_name) LIKE '%president%'")
                  ->orWhereRaw("LOWER(role_name) LIKE '%marketing%'")
                  ->orWhereRaw("LOWER(role_name) LIKE '%communications%'");
            })
            ->get(['id', 'full_name', 'email', 'role_id', 'account_status'])
            ->filter(fn (User $u) => filter_var($u->email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique(fn (User $u) => strtolower(trim((string) $u->email)))
            ->values();
    }

    /**
     * Dispatch the branded Brevo performance email digest to all eligible officers.
     *
     * @return array<string, mixed>
     */
    public function sendDigest(string $period = 'weekly'): array
    {
        $report = $this->buildReport($period);
        $recipients = $this->resolveRecipients();

        foreach ($recipients as $recipient) {
            Mail::to($recipient->email)->send(new PerformanceDigestMail($report, $recipient));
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
                'role' => (string) ($u->role?->role_name ?? 'Officer'),
            ])->values()->all(),
            'report' => $report,
        ];
    }
}
