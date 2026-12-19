<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Auth\CachedEloquentUserProvider;
use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Category;
use App\Models\FinancialRecord;
use App\Models\Role;
use App\Models\User;
use App\Services\ArticleBodyStorageService;
use App\Services\ArticleImageService;
use App\Services\FeedbackService;
use App\Services\PerformanceReportService;
use App\Services\RolePermissionService;
use App\Traits\LogsActivity;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

class OfficerController extends Controller
{
    use LogsActivity;

    protected const LIST_COLUMNS = [
        'id',
        'user_id',
        'approved_by',
        'category_id',
        'title',
        'slug',
        'excerpt',
        'status',
        'is_archived',
        'archived_at',
        'is_featured',
        'views',
        'likes',
        'shares',
        'favorites',
        'published_at',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public function __construct(
        protected ArticleImageService $imageService,
        protected ArticleBodyStorageService $bodyStorage
    ) {}

    public function dashboard(): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');

        $payload = Cache::remember('officer:dashboard', 120, function () {
            $nowPh = Carbon::now('Asia/Manila');
            $curMonthStartUtc = $nowPh->copy()->startOfMonth()->timezone('UTC')->toDateTimeString();
            $prevMonthStartUtc = $nowPh->copy()->subMonthNoOverflow()->startOfMonth()->timezone('UTC')->toDateTimeString();
            $sixMonthsStartUtc = $nowPh->copy()->subMonthsNoOverflow(5)->startOfMonth()->timezone('UTC')->toDateTimeString();

            $driver = DB::getDriverName();
            $isPgsql = $driver === 'pgsql';

            // Query 1: Single aggregated KPI, engagement & month-over-month query (+ transparency docs count)
            if ($isPgsql) {
                $agg = DB::selectOne("
                    SELECT
                        COUNT(*) FILTER (WHERE LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL) AS published,
                        COUNT(*) FILTER (WHERE LOWER(status) = 'pending review' AND NOT is_archived AND deleted_at IS NULL) AS pending_submissions,
                        COUNT(*) FILTER (WHERE LOWER(status) = 'draft' AND deleted_at IS NULL) AS drafts,
                        COUNT(*) FILTER (WHERE LOWER(status) = 'unpublished' AND NOT is_archived AND deleted_at IS NULL) AS unpublished,
                        COUNT(*) FILTER (WHERE (is_archived OR LOWER(status) = 'archived') AND deleted_at IS NULL) AS archived,
                        COUNT(*) FILTER (WHERE LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ?) AS published_this_month,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN views ELSE 0 END), 0) AS total_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN likes ELSE 0 END), 0) AS total_likes,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN shares ELSE 0 END), 0) AS total_shares,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN favorites ELSE 0 END), 0) AS total_favorites,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? THEN views ELSE 0 END), 0) AS current_month_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN views ELSE 0 END), 0) AS previous_month_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? THEN (likes + shares + favorites) ELSE 0 END), 0) AS current_month_interactions,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN (likes + shares + favorites) ELSE 0 END), 0) AS previous_month_interactions,
                        (SELECT COUNT(*) FROM financial_records) AS transparency_docs,
                        (SELECT COUNT(*) FROM users WHERE account_status IS NULL OR LOWER(TRIM(account_status)) != 'deactivated') AS active_members
                    FROM articles
                ", [
                    $curMonthStartUtc,
                    $curMonthStartUtc,
                    $prevMonthStartUtc, $curMonthStartUtc,
                    $curMonthStartUtc,
                    $prevMonthStartUtc, $curMonthStartUtc,
                ]);
            } else {
                $agg = DB::selectOne("
                    SELECT
                        COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN 1 END) AS published,
                        COUNT(CASE WHEN LOWER(status) = 'pending review' AND NOT is_archived AND deleted_at IS NULL THEN 1 END) AS pending_submissions,
                        COUNT(CASE WHEN LOWER(status) = 'draft' AND deleted_at IS NULL THEN 1 END) AS drafts,
                        COUNT(CASE WHEN LOWER(status) = 'unpublished' AND NOT is_archived AND deleted_at IS NULL THEN 1 END) AS unpublished,
                        COUNT(CASE WHEN (is_archived OR LOWER(status) = 'archived') AND deleted_at IS NULL THEN 1 END) AS archived,
                        COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? THEN 1 END) AS published_this_month,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN views ELSE 0 END), 0) AS total_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN likes ELSE 0 END), 0) AS total_likes,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN shares ELSE 0 END), 0) AS total_shares,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL THEN favorites ELSE 0 END), 0) AS total_favorites,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? THEN views ELSE 0 END), 0) AS current_month_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN views ELSE 0 END), 0) AS previous_month_views,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? THEN (likes + shares + favorites) ELSE 0 END), 0) AS current_month_interactions,
                        COALESCE(SUM(CASE WHEN LOWER(status) = 'published' AND NOT is_archived AND deleted_at IS NULL AND COALESCE(published_at, created_at) >= ? AND COALESCE(published_at, created_at) < ? THEN (likes + shares + favorites) ELSE 0 END), 0) AS previous_month_interactions,
                        (SELECT COUNT(*) FROM financial_records) AS transparency_docs,
                        (SELECT COUNT(*) FROM users WHERE account_status IS NULL OR LOWER(TRIM(account_status)) != 'deactivated') AS active_members
                    FROM articles
                ", [
                    $curMonthStartUtc,
                    $curMonthStartUtc,
                    $prevMonthStartUtc, $curMonthStartUtc,
                    $curMonthStartUtc,
                    $prevMonthStartUtc, $curMonthStartUtc,
                ]);
            }

            $viewsTotal = (int) ($agg->total_views ?? 0);
            $likesTotal = (int) ($agg->total_likes ?? 0);
            $sharesTotal = (int) ($agg->total_shares ?? 0);
            $favoritesTotal = (int) ($agg->total_favorites ?? 0);
            $engagementRate = round((($likesTotal + $sharesTotal + $favoritesTotal) / max($viewsTotal, 1)) * 100, 2);

            $curMonthViews = (int) ($agg->current_month_views ?? 0);
            $prevMonthViews = (int) ($agg->previous_month_views ?? 0);
            $curMonthInter = (int) ($agg->current_month_interactions ?? 0);
            $prevMonthInter = (int) ($agg->previous_month_interactions ?? 0);

            $pctDelta = static function (int $cur, int $prev): float {
                if ($prev > 0) {
                    return round((($cur - $prev) / $prev) * 100, 1);
                }

                return $cur > 0 ? 100.0 : 0.0;
            };

            // Query 2: Single grouped query returning category_breakdown AND last 6 months monthly_trend (Published only, non-archived)
            $boolTrue = $isPgsql ? 'TRUE' : '1';
            $boolFalse = $isPgsql ? 'FALSE' : '0';
            $monthExpr = $isPgsql
                ? "to_char(COALESCE(published_at, created_at) AT TIME ZONE 'UTC' AT TIME ZONE 'Asia/Manila', 'YYYY-MM')"
                : "strftime('%Y-%m', COALESCE(published_at, created_at))";

            $groupedRows = DB::select("
                SELECT 'cat' AS kind, c.id AS extra_id, c.name AS label, COALESCE(c.slug, '') AS key_slug, COUNT(a.id) AS article_count, COALESCE(SUM(a.views), 0) AS total_views
                FROM categories c
                LEFT JOIN articles a ON a.category_id = c.id AND LOWER(a.status) = 'published' AND a.is_archived = {$boolFalse} AND a.deleted_at IS NULL AND COALESCE(a.published_at, a.created_at) >= ?
                GROUP BY c.id, c.name, c.slug
                UNION ALL
                SELECT 'month' AS kind, 0 AS extra_id, {$monthExpr} AS label, {$monthExpr} AS key_slug, COUNT(id) AS article_count, COALESCE(SUM(views), 0) AS total_views
                FROM articles
                WHERE deleted_at IS NULL AND LOWER(status) = 'published' AND is_archived = {$boolFalse} AND COALESCE(published_at, created_at) >= ?
                GROUP BY {$monthExpr}
            ", [$sixMonthsStartUtc, $sixMonthsStartUtc]);

            $categoryBreakdown = collect($groupedRows)
                ->where('kind', 'cat')
                ->map(fn ($r) => [
                    'id' => (int) ($r->extra_id ?? 0),
                    'name' => (string) $r->label,
                    'slug' => (string) $r->key_slug,
                    'articles' => (int) ($r->article_count ?? 0),
                    'views' => (int) ($r->total_views ?? 0),
                ])
                ->sortByDesc('views')
                ->values()
                ->all();

            $monthMap = collect($groupedRows)
                ->where('kind', 'month')
                ->keyBy('label');

            $monthlyTrend = [];
            for ($i = 5; $i >= 0; $i--) {
                $m = $nowPh->copy()->subMonthsNoOverflow($i);
                $ym = $m->format('Y-m');
                $row = $monthMap->get($ym);
                $monthlyTrend[] = [
                    'month_key' => $ym,
                    'label' => $m->format('M Y'),
                    'short_label' => $m->format('M'),
                    'articles_published' => (int) ($row->article_count ?? 0),
                    'total_views' => (int) ($row->total_views ?? 0),
                ];
            }

            // Query 3: Top 5 performing published articles + Latest 5 Pending Review submissions (single query, zero content column)
            $feedRows = DB::select("
                SELECT * FROM (
                    SELECT 'top' AS feed_group, a.id, a.title, a.slug, a.excerpt, a.category_id, COALESCE(c.name, 'General') AS category_name,
                           a.user_id, u.full_name AS author_name, u.profile_picture_url AS author_avatar_raw, COALESCE(r.role_name, 'Member') AS author_role,
                           img.file_url AS cover_url_raw, a.status, a.is_archived, a.is_featured,
                           a.views, a.likes, a.shares, a.favorites, a.published_at, a.updated_at, a.created_at
                    FROM articles a
                    LEFT JOIN categories c ON c.id = a.category_id
                    LEFT JOIN users u ON u.id = a.user_id
                    LEFT JOIN roles r ON r.id = u.role_id
                    LEFT JOIN article_images img ON img.article_id = a.id AND img.is_cover = {$boolTrue}
                    WHERE LOWER(a.status) = 'published' AND a.is_archived = {$boolFalse} AND a.deleted_at IS NULL
                    ORDER BY a.views DESC, a.published_at DESC
                    LIMIT 5
                ) top_articles
                UNION ALL
                SELECT * FROM (
                    SELECT 'pending' AS feed_group, a.id, a.title, a.slug, a.excerpt, a.category_id, COALESCE(c.name, 'General') AS category_name,
                           a.user_id, u.full_name AS author_name, u.profile_picture_url AS author_avatar_raw, COALESCE(r.role_name, 'Member') AS author_role,
                           img.file_url AS cover_url_raw, a.status, a.is_archived, a.is_featured,
                           a.views, a.likes, a.shares, a.favorites, a.published_at, a.updated_at, a.created_at
                    FROM articles a
                    LEFT JOIN categories c ON c.id = a.category_id
                    LEFT JOIN users u ON u.id = a.user_id
                    LEFT JOIN roles r ON r.id = u.role_id
                    LEFT JOIN article_images img ON img.article_id = a.id AND img.is_cover = {$boolTrue}
                    WHERE LOWER(a.status) = 'pending review' AND a.is_archived = {$boolFalse} AND a.deleted_at IS NULL
                    ORDER BY a.updated_at DESC
                    LIMIT 5
                ) pending_submissions
            ");

            $formatFeedRow = static function ($row): array {
                $anchorRaw = $row->published_at ?: ($row->updated_at ?: $row->created_at);
                $anchorDate = $anchorRaw ? Carbon::parse($anchorRaw) : now();
                $avatar = User::optimizeCloudinaryUrl($row->author_avatar_raw) ?: asset('images/member-placeholder.svg');
                $cover = $row->cover_url_raw ? Article::optimizeCloudinaryUrl($row->cover_url_raw, 'w_800,c_limit,f_auto,q_auto') : '';
                $v = (int) ($row->views ?? 0);
                $l = (int) ($row->likes ?? 0);
                $s = (int) ($row->shares ?? 0);
                $f = (int) ($row->favorites ?? 0);

                return [
                    'id' => (int) $row->id,
                    'title' => (string) $row->title,
                    'slug' => (string) $row->slug,
                    'category' => (string) ($row->category_name ?? 'General'),
                    'category_id' => (int) ($row->category_id ?? 0),
                    'excerpt' => (string) ($row->excerpt ?? ''),
                    'content' => '',
                    'status' => (string) ($row->status ?? 'Published'),
                    'isFeatured' => (bool) ($row->is_featured ?? false),
                    'isArchived' => (bool) ($row->is_archived ?? false),
                    'date' => $anchorDate->format('M d, Y'),
                    'rawDate' => $anchorDate->toIso8601String(),
                    'views' => $v,
                    'likes' => $l,
                    'shares' => $s,
                    'favorites' => $f,
                    'engagementRate' => round((($l + $s + $f) / max($v, 1)) * 100, 2),
                    'author' => (string) ($row->author_name ?? 'The Lens'),
                    'authorRole' => (string) ($row->author_role ?? 'Member'),
                    'authorAvatar' => $avatar,
                    'image' => $cover,
                    'hasCover' => (bool) $cover,
                ];
            };

            $topArticles = collect($feedRows)
                ->where('feed_group', 'top')
                ->map($formatFeedRow)
                ->values()
                ->all();

            $pendingSubmissions = collect($feedRows)
                ->where('feed_group', 'pending')
                ->map($formatFeedRow)
                ->values()
                ->all();

            // Query 4: Latest 6 ActivityLog rows with user & role join
            $activityRows = DB::select("
                SELECT l.id, l.user_id, l.action, l.subject_type, l.subject_id, l.subject_name, l.created_at,
                       u.full_name, u.profile_picture_url, r.role_name
                FROM activity_logs l
                LEFT JOIN users u ON u.id = l.user_id
                LEFT JOIN roles r ON r.id = u.role_id
                WHERE LOWER(l.action) NOT LIKE '%login%'
                  AND LOWER(l.action) NOT LIKE '%logged in%'
                  AND LOWER(l.action) NOT LIKE '%logout%'
                  AND LOWER(l.action) NOT LIKE '%logged out%'
                  AND LOWER(l.action) NOT LIKE '%profile%'
                  AND LOWER(l.action) NOT LIKE '%password%'
                ORDER BY l.created_at DESC
                LIMIT 6
            ");

            $recentActivities = collect($activityRows)->map(function ($row) use ($nowPh) {
                $subjectType = (string) ($row->subject_type ?: 'Article');
                if (str_contains($subjectType, '\\')) {
                    $subjectType = class_basename($subjectType);
                }
                $subjectName = (string) ($row->subject_name ?: ($row->subject_id ? "#{$row->subject_id}" : 'Record'));
                $displayAction = (string) $row->action;
                $createdAt = Carbon::parse($row->created_at ?? now())->setTimezone('Asia/Manila');
                $isToday = $createdAt->isSameDay($nowPh);
                $isYesterday = $createdAt->isSameDay($nowPh->copy()->subDay());
                $dayGroup = $isToday ? 'Today' : ($isYesterday ? 'Yesterday' : $createdAt->format('M d, Y'));
                $parts = ActivityLog::formatStatementParts($displayAction, $subjectType, $subjectName);
                $roleName = (string) ($row->role_name ?? 'Member');
                $fullName = (string) ($row->full_name ?? 'System');
                $avatar = User::optimizeCloudinaryUrl($row->profile_picture_url) ?: asset('images/member-placeholder.svg');

                return [
                    'id' => (int) $row->id,
                    'action' => $displayAction,
                    'subject_type' => $subjectType,
                    'subject_id' => $row->subject_id ? (int) $row->subject_id : null,
                    'subject_name' => $subjectName,
                    'subjectType' => $subjectType,
                    'subjectName' => $parts['subject_name'],
                    'causer' => $fullName,
                    'causerRole' => $roleName,
                    'causerAvatar' => $avatar,
                    'created_at' => $createdAt->toIso8601String(),
                    'isoDate' => $createdAt->toIso8601String(),
                    'formattedDate' => $createdAt->format('M d, Y • g:i A'),
                    'formattedDateTime' => $createdAt->format('M d, Y · g:i A') . ' PHT',
                    'timeAgo' => $createdAt->diffForHumans(),
                    'dayGroup' => $dayGroup,
                    'statementBefore' => $parts['before_subject'],
                    'statementAfter' => $parts['after_subject'],
                    'statementSentence' => $parts['statement_sentence'],
                    'user' => [
                        'id' => (int) ($row->user_id ?? 0),
                        'full_name' => $fullName,
                        'avatar_url' => $avatar,
                        'role' => [
                            'role_name' => $roleName,
                        ],
                    ],
                ];
            })->values()->all();

            return [
                'overview' => [
                    'published' => (int) ($agg->published ?? 0),
                    'pending_submissions' => (int) ($agg->pending_submissions ?? 0),
                    'drafts' => (int) ($agg->drafts ?? 0),
                    'unpublished' => (int) ($agg->unpublished ?? 0),
                    'archived' => (int) ($agg->archived ?? 0),
                    'published_this_month' => (int) ($agg->published_this_month ?? 0),
                    'transparency_docs' => (int) ($agg->transparency_docs ?? 0),
                    'active_members' => (int) ($agg->active_members ?? 0),
                ],
                'engagement' => [
                    'views' => $viewsTotal,
                    'likes' => $likesTotal,
                    'shares' => $sharesTotal,
                    'favorites' => $favoritesTotal,
                    'engagement_rate' => $engagementRate,
                    'current_month_views' => $curMonthViews,
                    'previous_month_views' => $prevMonthViews,
                    'current_month_interactions' => $curMonthInter,
                    'previous_month_interactions' => $prevMonthInter,
                    'views_delta_pct' => $pctDelta($curMonthViews, $prevMonthViews),
                    'interactions_delta_pct' => $pctDelta($curMonthInter, $prevMonthInter),
                ],
                'category_breakdown' => $categoryBreakdown,
                'monthly_trend' => $monthlyTrend,
                'top_articles' => $topArticles,
                'pending_submissions' => $pendingSubmissions,
                'pendingSubmissions' => $pendingSubmissions,
                'recentPublished' => $topArticles,
                'recentActivities' => $recentActivities,
                'metrics' => [
                    'publishedArticles' => (int) ($agg->published ?? 0),
                    'unpublishedArticles' => (int) ($agg->unpublished ?? 0),
                    'archivedArticles' => (int) ($agg->archived ?? 0),
                    'pendingStafferReviews' => (int) ($agg->pending_submissions ?? 0),
                    'myDrafts' => (int) ($agg->drafts ?? 0),
                    'totalViews' => $viewsTotal,
                    'totalLikes' => $likesTotal,
                    'totalShares' => $sharesTotal,
                    'totalFavorites' => $favoritesTotal,
                    'transparencyDocuments' => (int) ($agg->transparency_docs ?? 0),
                    'activeMembers' => (int) ($agg->active_members ?? 0),
                    'engagementRate' => $engagementRate,
                ],
            ];
        });

        return response()->json(array_merge([
            'user' => (new AuthController())->formatUserData($user),
        ], $payload));
    }

    public function writeArticle(Request $request): JsonResponse
    {
        $meta = Cache::remember('officer:write-article:meta', 600, function () {
            $categories = Cache::remember('all_categories', 86400, fn () => Category::all());
            $users = Cache::remember('active_users_composer_list', 3600, function () {
                return User::with('role:id,role_name')
                    ->where(function ($q) {
                        $q->whereNull('account_status')
                          ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
                    })
                    ->orderBy('full_name')
                    ->get(['id', 'full_name', 'student_number', 'role_id'])
                    ->map(fn (User $u) => [
                        'id' => (int) $u->id,
                        'name' => (string) $u->full_name,
                        'role' => $u->role?->role_name ?? 'Member',
                        'studentNumber' => (string) ($u->student_number ?? ''),
                    ])
                    ->values()
                    ->all();
            });

            return [
                'categories' => $categories,
                'users' => $users,
            ];
        });

        $uid = (int) Auth::id();
        $draftScope = function ($q) use ($uid) {
            $q->where('user_id', $uid)
              ->orWhere('created_by', $uid)
              ->orWhereHas('authors', fn ($a) => $a->where('users.id', $uid));
        };

        $draftRelations = ['category', 'user.role', 'authors.role', 'approver:id,full_name', 'coverImage.uploader'];

        $drafts = Article::rememberRegisteredCache(
            'cache_registry:officer_write_drafts',
            "officer:write-article:drafts:{$uid}",
            120,
            function () use ($draftRelations, $draftScope) {
                return Article::with($draftRelations)
                    ->select(self::LIST_COLUMNS)
                    ->where($draftScope)
                    ->whereRaw('LOWER(status) = ?', ['draft'])
                    ->latest('updated_at')
                    ->get()
                    ->map(fn (Article $draft) => $this->formatArticleSummary($draft, false))
                    ->values()
                    ->all();
            }
        );

        $editingDraft = null;
        $draftId = $request->input('draft_id') ?? $request->input('id');
        if ($draftId) {
            $draftModel = Article::with($draftRelations)
                ->where($draftScope)
                ->whereRaw('LOWER(status) = ?', ['draft'])
                ->find($draftId);
            if ($draftModel) {
                try {
                    $editingDraft = $this->formatArticleSummary($draftModel, true);
                } catch (\Throwable $e) {
                    return response()->json([
                        'success' => false,
                        'message' => 'Unable to load draft content from storage. Please try again.',
                    ], 503);
                }
            }
        }

        return response()->json([
            'categories' => $meta['categories'],
            'users' => $meta['users'],
            'drafts' => $drafts,
            'editingDraft' => $editingDraft,
        ]);
    }

    public function showArticle(int|string $id): JsonResponse
    {
        $article = Article::withTrashed()
            ->with(['category', 'user.role', 'authors.role', 'approver:id,full_name', 'coverImage.uploader'])
            ->findOrFail($id);

        try {
            $formatted = $this->formatArticleSummary($article, true);
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Unable to load article content from storage. Please try again.',
            ], 503);
        }

        return response()->json([
            'success' => true,
            'article' => $formatted,
        ]);
    }

    public function storeArticle(Request $request): JsonResponse
    {
        $isDraft = strtolower(trim((string) $request->input('status'))) === 'draft'
            || strtolower(trim((string) $request->input('action'))) === 'draft';

        $rules = [
            'title' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'article_id' => 'nullable|integer',
            'excerpt' => $isDraft ? 'nullable|string|max:255' : 'required|string|max:255',
            'content' => $isDraft ? 'nullable|string' : 'required|string',
            'cover_image' => ArticleImageService::coverValidationRule(),
            'cover_title' => 'nullable|string|max:255',
            'cover_credit' => 'nullable|string|max:255',
            'cover_uploader_id' => 'nullable|integer|exists:users,id',
            'remove_cover' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'author_id' => 'nullable|integer|exists:users,id',
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ];

        $validated = $request->validate($rules, ArticleImageService::coverValidationMessages());

        /** @var User $officer */
        $officer = Auth::user();
        $cleanContent = Article::cleanArticleBodyText((string) ($validated['content'] ?? ''));
        $targetStatus = $isDraft ? 'Draft' : 'Published';

        $authorIds = collect($validated['author_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();
        if ($authorIds->isEmpty() && !empty($validated['author_id'])) {
            $authorIds = collect([(int) $validated['author_id']]);
        }
        if ($authorIds->isEmpty()) {
            $authorIds = collect([(int) $officer->id]);
        }
        $primaryAuthorId = (int) $authorIds->first();

        $article = null;
        $incomingId = $request->input('article_id') ?? $request->input('id');
        if (!empty($incomingId)) {
            $article = Article::where(function ($q) use ($officer) {
                $q->where('user_id', $officer->id)
                  ->orWhere('created_by', $officer->id)
                  ->orWhereHas('authors', fn ($a) => $a->where('users.id', $officer->id));
            })
                ->whereRaw('LOWER(status) = ?', ['draft'])
                ->find($incomingId);
        }

        try {
            $article = DB::transaction(function () use ($article, $primaryAuthorId, $officer, $validated, $cleanContent, $targetStatus, $isDraft) {
                if ($article) {
                    $article->update([
                        'user_id' => $primaryAuthorId,
                        'created_by' => $article->created_by ?? $officer->id,
                        'category_id' => (int) $validated['category_id'],
                        'title' => (string) $validated['title'],
                        'excerpt' => (string) ($validated['excerpt'] ?? ''),
                        'status' => $targetStatus,
                        'is_archived' => false,
                        'published_at' => $isDraft ? $article->published_at : ($article->published_at ?? now()),
                        'remarks' => null,
                    ]);
                } else {
                    $article = Article::create([
                        'user_id' => $primaryAuthorId,
                        'created_by' => $officer->id,
                        'category_id' => (int) $validated['category_id'],
                        'title' => (string) $validated['title'],
                        'excerpt' => (string) ($validated['excerpt'] ?? ''),
                        'content' => null,
                        'status' => $targetStatus,
                        'is_archived' => false,
                        'published_at' => $isDraft ? null : now(),
                        'views' => 0,
                        'shares' => 0,
                    ]);
                }

                $this->bodyStorage->saveBody($article, $cleanContent);

                return $article;
            });
        } catch (\Throwable $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save article content to storage. Please try again.',
            ], 503);
        }

        $article->syncAuthors($authorIds->all());

        if ($request->boolean('remove_cover')) {
            ArticleImage::where('article_id', $article->id)
                ->where('is_cover', true)
                ->update(['is_cover' => false]);
        }

        $coverUploaderId = $request->filled('cover_uploader_id') ? (int) $request->input('cover_uploader_id') : null;
        $coverTitle = $request->has('cover_title') ? (string) $request->input('cover_title', '') : null;
        $hasCoverCredit = $request->has('cover_credit');
        $coverCredit = $hasCoverCredit ? (string) $request->input('cover_credit', '') : null;

        if ($request->hasFile('cover_image')) {
            $coverUploader = ($coverUploaderId ? User::find($coverUploaderId) : null) ?? $officer;
            $this->imageService->storeApprovedCoverForArticle(
                $article,
                $coverUploader,
                $request->file('cover_image'),
                null,
                'approved',
                $coverTitle,
                $coverCredit
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null || $hasCoverCredit) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle, $coverCredit, $hasCoverCredit);
        }

        if (!$isDraft && $request->boolean('is_featured')) {
            $this->setFeaturedHeadlineState($article, true);
        }

        if (!$isDraft) {
            ActivityLog::logAction($officer->id, 'Published Article', $article);
        }

        $article->load(['category', 'user.role', 'authors.role', 'approver:id,full_name', 'coverImage.uploader']);
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => $isDraft
                ? 'Draft saved successfully.'
                : 'Article published directly and is now live on the site.',
            'article' => $this->formatArticleSummary($article, true, $cleanContent),
        ], $isDraft ? 200 : 201);
    }

    public function destroyDraft(int|string $id): JsonResponse
    {
        $uid = Auth::id();
        $draft = Article::where(function ($q) use ($uid) {
            $q->where('user_id', $uid)
              ->orWhere('created_by', $uid)
              ->orWhereHas('authors', fn ($a) => $a->where('users.id', $uid));
        })
            ->whereRaw('LOWER(status) = ?', ['draft'])
            ->findOrFail($id);

        foreach ($draft->images()->get() as $img) {
            $this->imageService->permanentlyDeleteImage($img);
        }

        $draft->forceDelete();

        return response()->json([
            'success' => true,
            'message' => 'Draft deleted permanently.',
        ]);
    }

    public function manageArticles(Request $request): JsonResponse
    {
        $tab = strtolower(trim((string) $request->query('tab', 'all')));

        $eagerManage = [
            'user:id,full_name,profile_picture_url,role_id',
            'user.role:id,role_name',
            'authors:id,full_name',
            'approver:id,full_name',
            'category:id,name',
            'coverImage:id,article_id,file_url,is_cover,title,uploader_id',
            'coverImage.uploader:id,full_name',
        ];

        $activeRecords = Article::with($eagerManage)
            ->select(self::LIST_COLUMNS)
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(status)) IN ('published', 'unpublished', 'archived')")
                  ->orWhere('is_archived', true);
            })
            ->latest('updated_at')
            ->get();

        $formattedActive = $activeRecords->map(fn (Article $art) => $this->formatArticleSummary($art, false));

        $counts = [
            'published' => $formattedActive->where('tab', 'published')->count(),
            'unpublished' => $formattedActive->where('tab', 'unpublished')->count(),
            'archived' => $formattedActive->where('tab', 'archived')->count(),
        ];

        $items = match ($tab) {
            'published', 'unpublished', 'archived' => $formattedActive->where('tab', $tab)->values(),
            default => $formattedActive->values(),
        };

        return response()->json([
            'articles' => $items,
            'counts' => $counts,
        ]);
    }

    public function publishArticleRelease(Request $request, int|string $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $wasPendingReview = strtolower(trim((string) $article->status)) === 'pending review';
        $approverId = (int) ($request->user()?->id ?? Auth::id());

        $article->is_archived = false;
        $article->status = 'Published';
        $article->published_at = $article->published_at ?? now();
        if ($wasPendingReview && $approverId > 0) {
            $article->approved_by = $approverId;
        }
        $article->save();

        if ($wasPendingReview && $approverId > 0) {
            ArticleImage::where('article_id', $article->id)->update([
                'approved_by' => $approverId,
            ]);
        }

        ActivityLog::logAction(
            $approverId ?: Auth::id(),
            $wasPendingReview ? 'Approved & Published Article' : 'Published Article',
            $article
        );
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Article published successfully.',
        ]);
    }

    public function unpublishArticleRelease(int|string $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $article->is_archived = false;
        $article->archived_at = null;
        $article->is_featured = false;
        $article->status = 'Unpublished';
        $article->save();

        ActivityLog::logAction(Auth::id(), 'Unpublished Article', $article);
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Article moved to Unpublished.',
        ]);
    }

    public function archiveArticle(int|string $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $article->status = 'Published';
        $article->is_archived = true;
        $article->archived_at = $article->archived_at ?? now();
        $article->is_featured = false;
        $article->save();

        ActivityLog::logAction(Auth::id(), 'Archived Article', $article);
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Article moved to Archive.',
        ]);
    }

    public function unarchiveArticle(int|string $id): JsonResponse
    {
        $article = Article::findOrFail($id);
        $article->is_archived = false;
        $article->archived_at = null;
        $article->status = 'Published';
        $article->published_at = $article->published_at ?? now();
        $article->save();

        ActivityLog::logAction(Auth::id(), 'Unarchived Article', $article);
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Article restored to Published.',
        ]);
    }

    public function toggleFeatureHeadline(Request $request, int|string $id): JsonResponse
    {
        $article = Article::findOrFail($id);

        if ($article->isEffectivelyArchived() || strtolower(trim((string) $article->status)) !== 'published') {
            return response()->json([
                'success' => false,
                'message' => 'Only active published articles can be featured as the Homepage Top Headline.',
            ], 422);
        }

        $shouldFeature = $request->has('featured')
            ? $request->boolean('featured')
            : !$article->is_featured;

        $this->setFeaturedHeadlineState($article, $shouldFeature);
        ActivityLog::logAction(
            Auth::id(),
            $article->is_featured ? 'Pinned Homepage Top Headline' : 'Unpinned Homepage Top Headline',
            $article
        );
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'isFeatured' => (bool) $article->is_featured,
            'message' => $article->is_featured
                ? 'Article pinned as Homepage Top Headline.'
                : 'Homepage Top Headline pin removed; homepage falls back to latest.',
        ]);
    }

    public function updateArticle(Request $request, int|string $id): JsonResponse
    {
        $article = Article::withTrashed()->findOrFail($id);
        try {
            $savedBody = $this->applyArticleEdits($request, $article);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save article content to storage. Please try again.',
            ], 503);
        }

        if ($request->has('is_featured') && !$article->trashed()) {
            $wantsFeatured = $request->boolean('is_featured');
            if ($wantsFeatured && !$article->isEffectivelyArchived() && strtolower(trim((string) $article->status)) === 'published') {
                $this->setFeaturedHeadlineState($article, true);
            } elseif (!$wantsFeatured && $article->is_featured) {
                $this->setFeaturedHeadlineState($article, false);
            }
        }

        if (strtolower(trim((string) $article->status)) !== 'draft') {
            $editAction = (strtolower(trim((string) $article->status)) === 'published' && !$article->isEffectivelyArchived())
                ? 'Edited Published Article'
                : 'Edited Article';
            ActivityLog::logAction(Auth::id(), $editAction, $article);
        }
        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        return response()->json([
            'success' => true,
            'message' => 'Article updated successfully.',
            'article' => $this->formatArticleSummary($article, true, $savedBody),
        ]);
    }

    public function destroyArticle(Request $request, int|string $id): JsonResponse
    {
        $article = Article::withTrashed()->findOrFail($id);
        $isDraft = strtolower(trim((string) $article->status)) === 'draft';

        foreach ($article->images()->get() as $img) {
            $this->imageService->permanentlyDeleteImage($img);
        }

        if (!$isDraft) {
            ActivityLog::logAction(Auth::id(), 'Permanently Deleted Article', $article);
        }

        $article->forceDelete();
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Article permanently deleted.',
        ]);
    }

    public function stafferSubmissions(Request $request): JsonResponse
    {
        $sort = strtolower(trim((string) $request->query('sort', 'newest')));
        $categoryFilter = $request->query('category_id');

        $query = Article::with([
            'user:id,full_name,profile_picture_url,role_id',
            'user.role:id,role_name',
            'authors:id,full_name',
            'approver:id,full_name',
            'category:id,name',
            'coverImage:id,article_id,file_url,is_cover,title,uploader_id',
            'coverImage.uploader:id,full_name',
        ])
            ->select(self::LIST_COLUMNS)
            ->whereRaw('LOWER(status) = ?', ['pending review'])
            ->where('is_archived', false);

        if (!empty($categoryFilter) && $categoryFilter !== 'all') {
            $query->where('category_id', (int) $categoryFilter);
        }

        if ($sort === 'oldest') {
            $query->oldest('updated_at');
        } else {
            $query->latest('updated_at');
        }

        $submissions = $query->get()
            ->map(fn (Article $art) => $this->formatArticleSummary($art, false))
            ->values();

        $categories = Cache::remember('all_categories', 86400, fn () => Category::all());

        return response()->json([
            'submissions' => $submissions,
            'categories' => $categories,
            'pendingCount' => $submissions->count(),
        ]);
    }

    public function updateStafferSubmission(Request $request, int|string $id): JsonResponse
    {
        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);
        try {
            $savedBody = $this->applyArticleEdits($request, $article);
        } catch (\RuntimeException $e) {
            return response()->json([
                'success' => false,
                'message' => 'Failed to save article content to storage. Please try again.',
            ], 503);
        }

        ActivityLog::logAction($request->user()?->id ?? Auth::id(), 'Edited Manuscript', $article);
        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        return response()->json([
            'success' => true,
            'message' => 'Staffer submission updated.',
            'article' => $this->formatArticleSummary($article, true, $savedBody),
        ]);
    }

    public function approveAndPublishSubmission(Request $request, int|string $id): JsonResponse
    {
        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);
        $approverId = (int) ($request->user()?->id ?? Auth::id());
        $savedBody = null;

        if ($request->filled('title') || $request->has('excerpt') || $request->has('content') || $request->has('body') || $request->filled('category_id') || $request->filled('category') || $request->hasFile('cover_image')) {
            try {
                $savedBody = $this->applyArticleEdits($request, $article);
            } catch (\RuntimeException $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Failed to save article content to storage. Please try again.',
                ], 503);
            }
        }

        $article->status = 'Published';
        $article->is_archived = false;
        $article->published_at = $article->published_at ?? now();
        $article->approved_by = $approverId;
        $article->remarks = null;
        $article->save();

        ArticleImage::where('article_id', $article->id)->update([
            'approved_by' => $approverId,
        ]);

        ActivityLog::logAction($approverId, 'Approved & Published Article', $article);
        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        /** @var User|null $approverUser */
        $approverUser = $request->user() ?? Auth::user();
        if ($approverUser) {
            defer(fn () => app(\App\Services\ArticleNotificationService::class)->notifyStafferArticlePublished($article, $approverUser));
        }

        return response()->json([
            'success' => true,
            'message' => 'Staffer submission approved and published.',
            'article' => $this->formatArticleSummary($article, true, $savedBody),
        ]);
    }

    public function returnSubmissionToDraft(Request $request, int|string $id): JsonResponse
    {
        $validated = $request->validate([
            'remarks' => ['required', 'string', 'min:1'],
        ], [
            'remarks.required' => 'Editorial remarks are required when returning a submission for revision.',
            'remarks.string' => 'Editorial remarks must be valid text.',
            'remarks.min' => 'Editorial remarks are required when returning a submission for revision.',
        ]);

        $remarks = trim($validated['remarks']);
        if ($remarks === '') {
            return response()->json([
                'success' => false,
                'message' => 'Editorial remarks are required when returning a submission for revision.',
                'errors' => [
                    'remarks' => ['Editorial remarks are required when returning a submission for revision.'],
                ],
            ], 422);
        }

        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);

        $article->status = 'Draft';
        $article->is_archived = false;
        $article->remarks = $remarks;
        $article->save();
        ActivityLog::logAction($request->user()?->id ?? Auth::id(), 'Returned for Revision', $article);
        Article::clearArticleCaches($article);

        /** @var User|null $reviewerUser */
        $reviewerUser = $request->user() ?? Auth::user();
        if ($reviewerUser) {
            defer(fn () => app(\App\Services\ArticleNotificationService::class)->notifyStafferNeedsRevision($article, $reviewerUser, $remarks));
        }

        return response()->json([
            'success' => true,
            'message' => 'Submission returned for revision.',
        ]);
    }

    public function destroySubmission(int|string $id): JsonResponse
    {
        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);

        foreach ($article->images()->get() as $img) {
            $this->imageService->permanentlyDeleteImage($img);
        }

        ActivityLog::logAction(Auth::id(), 'Permanently Deleted Article', $article);
        $article->forceDelete();
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Submission permanently deleted.',
        ]);
    }

    public function activityLogs(Request $request): JsonResponse
    {
        $page = max(1, (int) $request->query('page', 1));
        $cacheKey = "officer:activity-logs:page:{$page}";

        $activities = Article::rememberRegisteredCache('cache_registry:officer_activity_logs', $cacheKey, 120, function () use ($page) {
            return ActivityLog::with([
                'user:id,full_name,role_id,profile_picture_url',
                'user.role:id,role_name',
            ])
                ->latest('created_at')
                ->forPage($page, 100)
                ->get()
                ->map->formatForTimeline()
                ->values()
                ->all();
        });

        return response()->json($activities);
    }

    public function sendPerformanceDigest(Request $request, PerformanceReportService $reportService): JsonResponse
    {
        $validated = $request->validate([
            'period' => 'nullable|in:weekly,monthly,yearly',
        ]);

        $period = $validated['period'] ?? 'weekly';
        $result = $reportService->sendDigest($period);

        ActivityLog::logAction(
            Auth::id(),
            'Dispatched ' . $result['period_label'] . ' Performance Digest',
            null,
            null,
            'Analytics Report',
            $result['range_label']
        );

        return response()->json([
            'success' => true,
            'message' => sprintf(
                '%s Performance Digest sent to %d executive officer(s) (President / Executive Vice President).',
                $result['period_label'],
                $result['recipients_count']
            ),
            'period' => $result['period'],
            'recipients_count' => $result['recipients_count'],
            'recipients' => $result['recipients'],
            'report' => $result['report'],
        ]);
    }

    public function profileSettings(): JsonResponse
    {
        return response()->json([
            'user' => (new AuthController())->formatUserData(Auth::user()),
        ]);
    }

    // ------------------------------------------------------------------
    // Account / User Management (President, EVP, Secretary, Associate Secretary ONLY)
    // ------------------------------------------------------------------

    public function manageAccounts(): JsonResponse
    {
        $this->authorizeAccountManager();

        $officers = User::with('role')
            ->orderBy('full_name', 'asc')
            ->get()
            ->map(fn (User $u) => $this->formatAccountUser($u))
            ->values();

        $roles = Role::whereIn('role_name', RolePermissionService::ALL_ROLES)
            ->orderBy('role_name', 'asc')
            ->get();

        return response()->json([
            'success' => true,
            'officers' => $officers,
            'roles' => $roles,
        ]);
    }

    public function storeAccount(Request $request): JsonResponse
    {
        $this->authorizeAccountManager();

        if (!$request->filled('student_number') && $request->filled('studentNumber')) {
            $request->merge(['student_number' => $request->input('studentNumber')]);
        }
        if (!$request->filled('full_name') && $request->filled('name')) {
            $request->merge(['full_name' => $request->input('name')]);
        }
        if ($request->filled('student_number')) {
            $request->merge(['student_number' => strtoupper(trim((string) $request->input('student_number')))]);
        }

        $roleId = $request->input('role_id');
        if (!$roleId && $request->filled('role')) {
            $roleVal = $request->input('role');
            $roleObj = is_numeric($roleVal)
                ? Role::find($roleVal)
                : Role::where('role_name', $roleVal)->first();
            $roleId = $roleObj?->id;
        }

        $cleanPersonalEmail = strtolower(trim((string) ($request->input('personal_email') ?? $request->input('personalEmail') ?? '')));
        $request->merge([
            'role_id' => $roleId,
            'email' => strtolower(trim((string) $request->input('email', ''))),
            'personal_email' => $cleanPersonalEmail !== '' ? $cleanPersonalEmail : null,
        ]);

        $allowedRoleIds = Role::whereIn('role_name', RolePermissionService::ALL_ROLES)->pluck('id')->all();

        $validated = $request->validate([
            'student_number' => [
                'required',
                'string',
                'regex:/^\d{4}-\d{5}-BN-0$/',
                'unique:users,student_number',
            ],
            'email' => [
                'required',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,pup_webmail',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!User::isPupWebmail((string) $value)) {
                        $fail('PUP Webmail must end in @iskolarngbayan.pup.edu.ph');
                    }
                },
            ],
            'personal_email' => [
                'nullable',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,personal_email',
                'different:email',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $clean = strtolower(trim((string) $value));
                    if ($clean !== '' && User::isPupWebmail($clean)) {
                        $fail('Personal email cannot use a PUP webmail domain.');
                    }
                },
            ],
            'notification_email_preference' => [
                'nullable',
                'string',
                'in:pup_webmail,personal_email',
                function (string $attribute, mixed $value, \Closure $fail) use ($cleanPersonalEmail): void {
                    if ($value === User::NOTIF_PREF_PERSONAL_EMAIL && $cleanPersonalEmail === '') {
                        $fail('Personal email is required when selecting Personal Email for notifications.');
                    }
                },
            ],
            'full_name' => [
                'required',
                'string',
                'max:255',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $normalized = mb_strtolower(trim((string) $value), 'UTF-8');
                    if ($normalized !== '' && User::whereRaw('LOWER(TRIM(full_name)) = ?', [$normalized])->exists()) {
                        $fail('This full name is already registered to another account.');
                    }
                },
            ],
            'role_id' => ['required', 'integer', function ($attr, $value, $fail) use ($allowedRoleIds) {
                if (!in_array((int) $value, $allowedRoleIds, true)) {
                    $fail('The selected role is invalid.');
                }
            }],
        ], [
            'student_number.required' => 'Student number is required.',
            'student_number.regex' => 'The student number format must be YEAR-00000-BN-0 (e.g. 2026-00010-BN-0).',
            'student_number.unique' => 'This student number is already registered to another account.',
            'email.required' => 'PUP Webmail is required.',
            'email.email' => 'Please enter a valid PUP Webmail address.',
            'email.unique' => 'This PUP Webmail is already registered to another account.',
            'personal_email.email' => 'Please enter a valid personal email address.',
            'personal_email.unique' => 'This personal email is already registered to another account.',
            'personal_email.different' => 'Personal email must be different from PUP Webmail.',
            'full_name.required' => 'Full name is required.',
            'role_id.required' => 'Please select a valid role.',
        ]);

        $personalEmail = !empty($validated['personal_email']) ? strtolower(trim((string) $validated['personal_email'])) : null;
        $notifPref = ($personalEmail !== null && ($validated['notification_email_preference'] ?? null) === User::NOTIF_PREF_PERSONAL_EMAIL)
            ? User::NOTIF_PREF_PERSONAL_EMAIL
            : User::NOTIF_PREF_PUP_WEBMAIL;

        $account = User::create([
            'student_number' => $validated['student_number'],
            'pup_webmail' => strtolower(trim($validated['email'])),
            'personal_email' => $personalEmail,
            'notification_email_preference' => $notifPref,
            'full_name' => $validated['full_name'],
            'role_id' => $validated['role_id'],
            'password' => Hash::make('thelenspupBN0'),
            'account_status' => 'active',
            'recommend_password_change' => true,
        ]);

        $account->load('role');

        $deactivatedIds = [];
        $shouldDeactivateExisting = $request->boolean('deactivate_existing_role_holders', false);
        $roleName = (string) ($account->role?->role_name ?? '');

        if ($shouldDeactivateExisting && strcasecmp($roleName, RolePermissionService::STAFFER_ROLE) !== 0) {
            $existingHolders = User::where('role_id', $account->role_id)
                ->where('id', '!=', $account->id)
                ->where('id', '!=', Auth::id())
                ->where(function ($q) {
                    $q->whereNull('account_status')
                      ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
                })
                ->get();

            foreach ($existingHolders as $oldHolder) {
                $oldHolder->account_status = 'deactivated';
                $oldHolder->save();
                CachedEloquentUserProvider::clearCache($oldHolder->id);
                ActivityLog::logAction(Auth::id(), 'Deactivated Account', $oldHolder);
                $deactivatedIds[] = (string) $oldHolder->id;
            }
        }

        ActivityLog::logAction(Auth::id(), 'Created Account', $account, $account->role?->role_name);
        $this->clearAccountCaches();

        // Always dispatch Welcome Email to the user's official PUP Webmail
        try {
            \Illuminate\Support\Facades\Mail::to($account->email)
                ->send(new \App\Mail\WelcomeAccountMail($account, 'thelenspupBN0'));
        } catch (\Throwable $e) {
            \Illuminate\Support\Facades\Log::warning('Failed to dispatch welcome email on account creation.', [
                'account_id' => $account->id,
                'email' => $account->email,
                'error' => $e->getMessage(),
            ]);
        }

        $deactivatedCount = count($deactivatedIds);
        $message = $deactivatedCount > 0
            ? 'Account created and previous officer account deactivated. Welcome credentials sent to PUP Webmail.'
            : 'Account created successfully. Welcome credentials sent to PUP Webmail.';

        return response()->json([
            'success' => true,
            'message' => $message,
            'officer' => $this->formatAccountUser($account),
            'deactivated_ids' => $deactivatedIds,
        ]);
    }

    public function updateRole(Request $request, int|string $id): JsonResponse
    {
        $this->authorizeAccountManager();

        $account = User::findOrFail($id);

        $roleId = $request->input('role_id');
        if (!$roleId && $request->filled('role')) {
            $roleVal = $request->input('role');
            $roleObj = is_numeric($roleVal)
                ? Role::find($roleVal)
                : Role::where('role_name', $roleVal)->first();
            $roleId = $roleObj?->id;
        }
        $request->merge(['role_id' => $roleId]);

        $allowedRoleIds = Role::whereIn('role_name', RolePermissionService::ALL_ROLES)->pluck('id')->all();

        $validated = $request->validate([
            'role_id' => ['required', 'integer', function ($attr, $value, $fail) use ($allowedRoleIds) {
                if (!in_array((int) $value, $allowedRoleIds, true)) {
                    $fail('The selected role is invalid.');
                }
            }],
            'deactivate_existing_role_holders' => ['nullable', 'boolean'],
        ]);

        $targetRole = Role::find($validated['role_id']);
        $deactivatedNames = [];

        if (
            $request->boolean('deactivate_existing_role_holders')
            && $targetRole
            && strtolower(trim((string) $targetRole->role_name)) !== 'staffer'
        ) {
            $existingHolders = User::where('role_id', $validated['role_id'])
                ->where('id', '!=', $account->id)
                ->where('id', '!=', Auth::id())
                ->where(function ($q) {
                    $q->whereNull('account_status')
                      ->orWhereRaw("LOWER(TRIM(account_status)) != 'deactivated'");
                })
                ->get();

            foreach ($existingHolders as $holder) {
                $holder->update(['account_status' => 'deactivated']);
                CachedEloquentUserProvider::clearCache($holder->id);
                ActivityLog::logAction(Auth::id(), 'Deactivated Account', $holder, "Replaced as {$targetRole->role_name}");
                $deactivatedNames[] = $holder->full_name;
            }
        }

        $account->update([
            'role_id' => $validated['role_id'],
        ]);

        CachedEloquentUserProvider::clearCache($account->id);
        $this->clearAccountCaches();
        $account->load('role');
        ActivityLog::logAction(Auth::id(), 'Updated Account Role', $account, "Role updated to {$account->role?->role_name}");

        $message = "Role for {$account->full_name} updated to {$account->role->role_name}.";
        if (!empty($deactivatedNames)) {
            $message .= ' Previous holder deactivated.';
        }

        return response()->json([
            'success' => true,
            'message' => $message,
            'officer' => $this->formatAccountUser($account),
            'deactivated_count' => count($deactivatedNames),
        ]);
    }

    public function toggleStatus(Request $request, int|string $id): JsonResponse
    {
        $this->authorizeAccountManager();

        $account = User::findOrFail($id);
        $status = $request->input('status');
        if (!$status) {
            $status = ($account->account_status === 'deactivated') ? 'active' : 'deactivated';
        }
        if (!in_array($status, ['active', 'deactivated'], true)) {
            $status = 'active';
        }

        if ((int) $account->id === (int) Auth::id() && $status === 'deactivated') {
            return response()->json([
                'success' => false,
                'message' => 'You cannot deactivate your own active account.',
            ], 422);
        }

        $account->update(['account_status' => $status]);
        $statusLabel = ($status === 'active') ? 'reactivated' : 'deactivated';

        CachedEloquentUserProvider::clearCache($account->id);
        $this->clearAccountCaches();
        $account->load('role');
        ActivityLog::logAction(
            Auth::id(),
            $status === 'active' ? 'Activated Account' : 'Deactivated Account',
            $account
        );

        return response()->json([
            'success' => true,
            'message' => "Account {$statusLabel}.",
            'status' => $status,
            'officer' => $this->formatAccountUser($account),
        ]);
    }

    // ------------------------------------------------------------------
    // Transparency Documents (Treasurer and Auditor ONLY)
    // ------------------------------------------------------------------

    public function transparency(Request $request): JsonResponse
    {
        $this->authorizeTransparencyManager();

        $records = [];
        if (Schema::hasTable('financial_records')) {
            $query = FinancialRecord::with('uploader.role');
            if (Schema::hasColumn('financial_records', 'school_year')) {
                $query->orderByRaw("COALESCE(school_year, '') DESC");
            }
            $records = $query
                ->latest()
                ->get()
                ->map(fn (FinancialRecord $rec) => $rec->toTransparencyArray());
        }

        return response()->json([
            'status' => 'ok',
            'records' => $records,
        ]);
    }

    protected function validateTransparencyInput(Request $request, ?int $ignoreId = null): array|JsonResponse
    {
        $validated = $request->validate([
            'school_year' => ['required', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:255'],
            'google_doc_url' => ['required', 'string', 'max:2048'],
        ]);

        $schoolYear = FinancialRecord::normalizeSchoolYear($validated['school_year']);
        if (!$schoolYear) {
            return response()->json([
                'message' => 'Please enter a valid consecutive School Year starting from 2024 (e.g. 2024-2025 or 2026-2027).',
                'errors' => ['school_year' => ['Please enter a valid consecutive School Year starting from 2024 (e.g. 2024-2025 or 2026-2027).']],
            ], 422);
        }

        $parsed = FinancialRecord::parseGoogleDocUrl($validated['google_doc_url']);
        if (!$parsed) {
            return response()->json([
                'message' => 'Only valid Google Docs document links (https://docs.google.com/document/d/...) are accepted.',
                'errors' => ['google_doc_url' => ['Only valid Google Docs document links (https://docs.google.com/document/d/...) are accepted.']],
            ], 422);
        }

        $duplicateQuery = FinancialRecord::where('school_year', $schoolYear);
        if ($ignoreId !== null) {
            $duplicateQuery->where('id', '!=', $ignoreId);
        }

        if ($duplicateQuery->exists()) {
            return response()->json([
                'message' => "A Google Docs transparency record already exists for S.Y. {$schoolYear}. Please edit or replace the existing document instead.",
                'errors' => ['school_year' => ["Only one Google Docs document per School Year is allowed (S.Y. {$schoolYear} already exists)."]],
            ], 422);
        }

        $title = trim((string) ($validated['title'] ?? ''));
        if ($title === '') {
            $title = "S.Y. {$schoolYear} Financial Transparency Report";
        }

        return [
            'school_year' => $schoolYear,
            'title' => $title,
            'parsed' => $parsed,
        ];
    }

    public function storeTransparency(Request $request): JsonResponse
    {
        $this->authorizeTransparencyManager();

        $validatedOrError = $this->validateTransparencyInput($request);
        if ($validatedOrError instanceof JsonResponse) {
            return $validatedOrError;
        }

        $parsed = $validatedOrError['parsed'];
        $schoolYear = $validatedOrError['school_year'];
        $user = $request->user() ?? Auth::user();

        $record = FinancialRecord::create([
            'uploader_id' => $user?->id,
            'title' => $validatedOrError['title'],
            'school_year' => $schoolYear,
            'file_name' => "The Lens Financial Transparency (S.Y. {$schoolYear})",
            'file_url' => $parsed['canonical_url'],
            'public_id' => $parsed['doc_id'],
            'resource_type' => 'google_doc',
        ]);

        $record->load('uploader.role');
        Cache::forget('public_transparency_records');
        $this->logActivity('Uploaded Transparency Document', $record, $user?->id, "S.Y. {$schoolYear}");

        return response()->json([
            'status' => 'ok',
            'message' => "Google Docs transparency record for S.Y. {$schoolYear} saved and synced.",
            'record' => $record->toTransparencyArray(),
        ], 201);
    }

    public function updateTransparency(Request $request, int|string $id): JsonResponse
    {
        $this->authorizeTransparencyManager();

        $record = FinancialRecord::findOrFail((int) $id);
        $validatedOrError = $this->validateTransparencyInput($request, (int) $record->id);
        if ($validatedOrError instanceof JsonResponse) {
            return $validatedOrError;
        }

        $parsed = $validatedOrError['parsed'];
        $schoolYear = $validatedOrError['school_year'];
        $user = $request->user() ?? Auth::user();

        $record->update([
            'uploader_id' => $user?->id ?? $record->uploader_id,
            'title' => $validatedOrError['title'],
            'school_year' => $schoolYear,
            'file_name' => "The Lens Financial Transparency (S.Y. {$schoolYear})",
            'file_url' => $parsed['canonical_url'],
            'public_id' => $parsed['doc_id'],
            'resource_type' => 'google_doc',
        ]);

        $record->load('uploader.role');
        Cache::forget('public_transparency_records');
        $this->logActivity('Updated Transparency Document', $record, $user?->id, "S.Y. {$schoolYear}");

        return response()->json([
            'status' => 'ok',
            'message' => "Google Docs transparency record for S.Y. {$schoolYear} updated.",
            'record' => $record->toTransparencyArray(),
        ]);
    }

    public function destroyTransparency(Request $request, int|string $id): JsonResponse
    {
        $this->authorizeTransparencyManager();

        $record = FinancialRecord::findOrFail((int) $id);
        $user = $request->user() ?? Auth::user();
        $schoolYear = $record->school_year ?: $record->title;

        $this->logActivity('Deleted Transparency Document', $record, $user?->id, "S.Y. {$schoolYear}");
        $record->delete();
        Cache::forget('public_transparency_records');

        return response()->json([
            'status' => 'ok',
            'message' => "Financial transparency record ({$schoolYear}) removed.",
        ]);
    }

    // ------------------------------------------------------------------
    // Feedback to the Editor (President, EVP, EIC, AEIC ONLY)
    // ------------------------------------------------------------------

    public function feedbackInbox(FeedbackService $feedbackService): JsonResponse
    {
        $this->authorizeFeedbackViewer();
        $messages = $feedbackService->getInboxMessages();
        $unreadCount = collect($messages)->where('isRead', false)->count();

        return response()->json([
            'feedbacks' => $messages,
            'unreadCount' => $unreadCount,
        ]);
    }

    public function markFeedbackRead(int|string $id, FeedbackService $feedbackService): JsonResponse
    {
        $this->authorizeFeedbackViewer();
        $wasUnread = !\App\Models\Feedback::whereKey((int) $id)->value('is_read');
        $feedback = $feedbackService->markAsRead((int) $id);

        if ($wasUnread && Auth::id()) {
            $label = trim((string) ($feedback->subject ?: ($feedback->name ?: 'Feedback Message')));
            ActivityLog::logAction(Auth::id(), 'Viewed Feedback', $feedback, null, 'Feedback', $label);
        }

        return response()->json([
            'success' => true,
            'id' => $feedback->id,
            'is_read' => (bool) $feedback->is_read,
        ]);
    }

    // ------------------------------------------------------------------
    // Internal Helpers
    // ------------------------------------------------------------------

    protected function authorizeAccountManager(): void
    {
        if (!RolePermissionService::canManageAccounts(Auth::user())) {
            abort(403, 'Access Denied: Only President, Executive Vice President, Secretary, and Associate Secretary can manage accounts.');
        }
    }

    protected function authorizeTransparencyManager(): void
    {
        if (!RolePermissionService::canManageTransparency(Auth::user())) {
            abort(403, 'Access Denied: Only Treasurer and Auditor can manage Transparency Documents.');
        }
    }

    protected function authorizeFeedbackViewer(): void
    {
        if (!RolePermissionService::canViewFeedback(Auth::user())) {
            abort(403, 'Access Denied: Only President, Executive Vice President, Editor-in-Chief, and Associate Editor-in-Chief can view Feedback.');
        }
    }

    protected function applyArticleEdits(Request $request, Article $article): ?string
    {
        $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'excerpt' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|nullable|string',
            'body' => 'sometimes|nullable|string',
            'category_id' => 'sometimes|integer|exists:categories,id',
            'cover_image' => ArticleImageService::coverValidationRule(),
            'cover_title' => 'nullable|string|max:255',
            'cover_credit' => 'nullable|string|max:255',
            'cover_uploader_id' => 'nullable|integer|exists:users,id',
            'remove_cover' => 'nullable|boolean',
            'author_id' => 'nullable|integer|exists:users,id',
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ], ArticleImageService::coverValidationMessages());

        $hasBodyUpdate = $request->has('content') || $request->has('body');
        $cleanBody = $hasBodyUpdate
            ? Article::cleanArticleBodyText((string) ($request->input('content') ?? $request->input('body')))
            : null;

        DB::transaction(function () use ($request, $article, $hasBodyUpdate, $cleanBody) {
            if ($request->filled('title')) {
                $article->title = (string) $request->input('title');
                $article->slug = Str::slug((string) $request->input('title'));
            }
            if ($request->has('excerpt')) {
                $article->excerpt = Article::cleanArticleBodyText((string) $request->input('excerpt'));
            }
            if ($request->filled('category_id')) {
                $article->category_id = (int) $request->input('category_id');
            } elseif ($request->filled('category')) {
                $catInput = trim((string) $request->input('category'));
                $cat = Category::where('name', $catInput)
                    ->orWhere('slug', Str::slug($catInput))
                    ->orWhere('name', 'like', "%{$catInput}%")
                    ->first();
                if ($cat) {
                    $article->category_id = $cat->id;
                }
            }

            $article->save();

            if ($hasBodyUpdate) {
                $this->bodyStorage->saveBody($article, (string) $cleanBody);
            }
        });

        if ($request->has('author_ids') || $request->filled('author_id')) {
            $authorIds = collect($request->input('author_ids', []))
                ->map(fn ($id) => (int) $id)
                ->filter(fn ($id) => $id > 0)
                ->unique()
                ->values();
            if ($authorIds->isEmpty() && $request->filled('author_id')) {
                $authorIds = collect([(int) $request->input('author_id')]);
            }
            if ($authorIds->isNotEmpty()) {
                $article->syncAuthors($authorIds->all());
            }
        }

        if ($request->boolean('remove_cover')) {
            ArticleImage::where('article_id', $article->id)
                ->where('is_cover', true)
                ->update(['is_cover' => false]);
        }

        $coverUploaderId = $request->filled('cover_uploader_id') ? (int) $request->input('cover_uploader_id') : null;
        $coverTitle = $request->has('cover_title') ? (string) $request->input('cover_title', '') : null;
        $hasCoverCredit = $request->has('cover_credit');
        $coverCredit = $hasCoverCredit ? (string) $request->input('cover_credit', '') : null;

        if ($request->hasFile('cover_image')) {
            /** @var User $actor */
            $actor = Auth::user();
            $coverUploader = ($coverUploaderId ? User::find($coverUploaderId) : null) ?? $actor;
            $this->imageService->storeApprovedCoverForArticle(
                $article,
                $coverUploader,
                $request->file('cover_image'),
                null,
                'approved',
                $coverTitle,
                $coverCredit
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null || $hasCoverCredit) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle, $coverCredit, $hasCoverCredit);
        }

        return $cleanBody;
    }

    protected function setFeaturedHeadlineState(Article $article, bool $featured): void
    {
        DB::transaction(function () use ($article, $featured) {
            if ($featured) {
                Article::where('is_featured', true)
                    ->where('id', '!=', $article->id)
                    ->update(['is_featured' => false]);
            }
            $article->is_featured = $featured;
            $article->save();
        });
    }

    protected function formatArticleSummary(Article $article, bool $includeBody = true, ?string $preloadedBody = null): array
    {
        $isTrashed = method_exists($article, 'trashed') && $article->trashed();
        $isArchived = !$isTrashed && $article->isEffectivelyArchived();
        $statusLower = strtolower(trim((string) $article->status));

        $tab = 'published';
        if ($isTrashed) {
            $tab = 'trash';
        } elseif ($isArchived || $statusLower === 'archived') {
            $tab = 'archived';
        } elseif ($statusLower === 'unpublished') {
            $tab = 'unpublished';
        } elseif ($statusLower === 'pending review') {
            $tab = 'pending_review';
        } elseif ($statusLower === 'draft') {
            $tab = 'draft';
        }

        $displayStatus = match ($tab) {
            'trash' => 'Trash',
            'archived' => 'Archived',
            'unpublished' => 'Unpublished',
            'pending_review' => 'Pending Review',
            'draft' => 'Draft',
            default => 'Published',
        };

        $authorAvatar = $article->user?->avatar_url
            ?? ($article->user?->avatar ? asset($article->user->avatar) : asset('images/member-placeholder.svg'));

        $anchorDate = $article->published_at ?? $article->updated_at ?? $article->created_at;

        $rawBody = $includeBody ? ($preloadedBody ?? $this->bodyStorage->getBody($article)) : '';
        $resolvedAuthors = $article->resolvedAuthors();

        return [
            'id' => (int) $article->id,
            'title' => (string) $article->title,
            'slug' => (string) $article->slug,
            'category' => $article->category?->name ?? 'General',
            'category_id' => (int) $article->category_id,
            'excerpt' => (string) ($article->excerpt ?? ''),
            'content' => $rawBody,
            'status' => $displayStatus,
            'tab' => $tab,
            'isArchived' => $isArchived,
            'isFeatured' => (bool) ($article->is_featured ?? false),
            'archivedAt' => $article->archived_at?->format('M d, Y'),
            'isTrashed' => $isTrashed,
            'deletedAt' => $article->deleted_at?->format('M d, Y'),
            'date' => $anchorDate ? $anchorDate->format('M d, Y') : date('M d, Y'),
            'rawDate' => $anchorDate ? $anchorDate->toIso8601String() : now()->toIso8601String(),
            'views' => (int) ($article->views ?? 0),
            'likes' => (int) ($article->likes ?? 0),
            'shares' => (int) ($article->shares ?? 0),
            'favorites' => (int) ($article->favorites ?? 0),
            'readTime' => max(1, (int) ceil(str_word_count(strip_tags($includeBody ? $rawBody : (string) ($article->excerpt ?? ''))) / 200)) . ' min read',
            'author' => $article->formatAuthorsByline(),
            'authorIds' => $resolvedAuthors->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'authors' => $resolvedAuthors->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->full_name,
            ])->values()->all(),
            'authorRole' => $article->user?->role?->role_name ?? 'Member',
            'authorAvatar' => $authorAvatar,
            'approved_by' => $article->approved_by ? (int) $article->approved_by : null,
            'approver' => $article->approver ? [
                'id' => (int) $article->approver->id,
                'full_name' => (string) $article->approver->full_name,
            ] : null,
            'image' => $article->cover_url ?? '',
            'hasCover' => (bool) $article->cover_url,
            'coverTitle' => (string) ($article->coverImage?->title ?? ''),
            'coverCredit' => trim((string) ($article->coverImage?->credit ?? '')) ?: null,
            'coverUploaderId' => $article->coverImage?->uploader_id ? (int) $article->coverImage->uploader_id : null,
            'coverUploaderName' => trim((string) ($article->coverImage?->credit ?? '')) ?: $article->coverImage?->uploader?->full_name,
        ];
    }

    protected function formatAccountUser(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'name' => $user->full_name,
            'studentNumber' => $user->student_number ?? '',
            'email' => $user->email ?? '',
            'personalEmail' => $user->personal_email ?? '',
            'personal_email' => $user->personal_email ?? null,
            'notificationEmailPreference' => $user->notification_email_preference ?: User::NOTIF_PREF_PUP_WEBMAIL,
            'notification_email_preference' => $user->notification_email_preference ?: User::NOTIF_PREF_PUP_WEBMAIL,
            'role' => $user->role?->role_name ?? 'Staffer',
            'role_id' => $user->role_id,
            'avatar' => $user->avatar_url ?? ($user->avatar ? asset($user->avatar) : asset('images/member-placeholder.svg')),
            'status' => $user->account_status ?? 'active',
        ];
    }

    protected function clearAccountCaches(): void
    {
        Cache::forget('all_officers_list');
        Cache::forget('all_roles_list');
        Cache::forget('active_users_composer_list');
        Cache::forget('officer:write-article:meta');
        Cache::forget('officer:dashboard');
        Cache::forget('eic_active_members');
        Cache::forget('active_writers_count');
        Cache::forget('exec_active_members_count');
        Cache::forget('mpc_active_members');
        Cache::forget('public_publication_officers_v2');
        Cache::forget('public_members_directory_v1');
    }
}
