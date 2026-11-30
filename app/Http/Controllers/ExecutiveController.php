<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Category;
use App\Models\User;
use App\Models\Role;
use App\Models\FinancialRecord;
use App\Models\ActivityLog;
use App\Traits\LogsActivity;
use Illuminate\Support\Facades\Hash;

class ExecutiveController extends Controller
{
    use LogsActivity;
    /**
     * Determine category associated with the Section Head based on their role name.
     */
    protected function getCategoryForUser($user)
    {
        if (!$user) return null;
        $user->loadMissing('role');
        $roleName = $user->role->role_name ?? '';
        
        $cachedCategories = Cache::remember('all_categories', 86400, fn() => Category::all());

        if (str_contains($roleName, 'News')) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'News') !== false);
        }
        if (str_contains($roleName, 'Literary') || str_contains($roleName, 'Literature')) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Liter') !== false);
        }
        if (str_contains($roleName, 'Feature')) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Feature') !== false);
        }
        if (str_contains($roleName, 'Science')) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Science') !== false);
        }
        if (str_contains($roleName, 'Opinion')) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Opinion') !== false);
        }
        return null;
    }

    /**
     * RBAC Enforcement: Block non-Pres/VP roles from restricted executive actions
     */
    protected function authorizePresidentOrVp(Request $request)
    {
        if ($request->is('executive*') || $request->is('api/executive*')) {
            $user = Auth::user();
            $user?->loadMissing('role');
            $roleName = $user->role->role_name ?? '';
            if (!in_array($roleName, ['President', 'Vice President', 'Executive Vice President'])) {
                abort(403, 'Access Denied: Your account role does not have permission to access this page.');
            }
        }
    }

    /**
     * RBAC Enforcement: Only Auditor and Treasurer roles can access the Transparency module
     */
    protected function authorizeAuditorOrTreasurer(Request $request)
    {
        if ($request->is('executive*') || $request->is('api/executive*')) {
            $user = Auth::user();
            $user?->loadMissing('role');
            $roleName = $user->role->role_name ?? '';
            if (!in_array($roleName, ['Auditor', 'Treasurer'])) {
                abort(403, 'Access Denied: Only Auditor and Treasurer roles have permission to access the Transparency portal.');
            }
        }
    }

    public function dashboard()
    {
        $request = request();
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $userRole = $user?->role?->role_name ?? '';
        $isPresOrVp = in_array($userRole, ['President', 'Vice President', 'Executive Vice President']);
        $category = $isPresOrVp ? null : $this->getCategoryForUser($user);

        // President & VP have EIC/AEIC review access level: review stories awaiting executive approval
        $isPresident = $userRole === 'President';
        $statusFilter = $isPresident 
            ? ['Pending President Review', 'Pending EIC Review'] 
            : ($isPresOrVp ? ['Pending EIC Review'] : ['Pending Review']);

        $revisionStatuses = ['For Revision', 'For Writer Revision', 'For Head Revision', 'For Section Head Revision', 'Returned for Revision'];
        $allPendingStatuses = array_merge($statusFilter, $revisionStatuses);

        $query = Article::query();
        if ($category) {
            $query->where('category_id', $category->id);
        }

        // Cached consolidated aggregate query for 30s to keep navigation instantaneous
        $userId = Auth::id() ?? 0;
        $v = Cache::get('article_workflow_cache_v', 1);
        $cacheKey = $isPresOrVp ? ("executive_dashboard_stats_{$userRole}_{$userId}_{$v}") : ("executive_dashboard_stats_" . ($category->id ?? 'all') . "_{$userId}_{$v}");
        $stats = Cache::remember($cacheKey, 30, function () use ($query, $allPendingStatuses, $userId) {
            $statusList = "'" . implode("','", $allPendingStatuses) . "'";
            return (clone $query)->selectRaw("
                COALESCE(SUM(views), 0) as total_views,
                COUNT(CASE WHEN status = 'Published' THEN 1 END) as published_stories,
                COUNT(CASE WHEN status IN ({$statusList}) AND user_id != {$userId} THEN 1 END) as pending
            ")->first();
        });

        $activeMembers = Cache::remember('exec_active_members_count', 30, function () {
            return \App\Models\User::where(function ($q) {
                $q->where('account_status', 'active')
                  ->orWhere('account_status', '!=', 'deactivated')
                  ->orWhereNull('account_status');
            })->count();
        });

        $myRecentArticles = Article::with(['category', 'user.role'])
            ->where('user_id', $user->id)
            ->latest()
            ->take(6)
            ->get()
            ->map(function ($art) {
                return [
                    'id' => (string) $art->id,
                    'title' => $art->title,
                    'author' => $art->user->full_name ?? 'Author',
                    'category' => $art->category->name ?? 'General',
                    'status' => $art->status,
                    'date' => $art->created_at->format('M d, Y'),
                    'content' => $art->content,
                    'excerpt' => $art->excerpt,
                    'image' => $art->image,
                    'canEdit' => in_array($art->status, ['Draft', 'For Revision', 'For Writer Revision', 'Returned for Revision', 'Revision', 'Pending Review', 'Pending EIC Review', 'Pending Section Head Review', 'Pending President Review']),
                ];
            });

        $financialRecords = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('financial_records')) {
            $query = FinancialRecord::with('uploader.role');
            if (\Illuminate\Support\Facades\Schema::hasColumn('financial_records', 'school_year')) {
                $query->orderByRaw("COALESCE(school_year, '') DESC");
            }
            $financialRecords = $query
                ->latest()
                ->take(6)
                ->get()
                ->map(fn ($rec) => $rec->toTransparencyArray());
        }

        $myPendingCount = Article::where('user_id', $user->id)
            ->where('status', 'like', 'Pending%')
            ->count();

        $metrics = [
            'total_views' => (int) ($stats->total_views ?? 0),
            'monthly_views' => (int) ($stats->total_views ?? 0),
            'published_stories' => (int) ($stats->published_stories ?? 0),
            'pending' => $isPresOrVp ? (int) ($stats->pending ?? 0) : $myPendingCount,
            'active_members' => $activeMembers,
            'financial_records_count' => count($financialRecords),
        ];

        $submissionsCacheKey = $isPresOrVp ? ("exec_dashboard_pending_{$userRole}_{$userId}_{$v}") : ("exec_dashboard_pending_" . ($category->id ?? 'all') . "_{$userId}_{$v}");
        $pendingArticles = Cache::remember($submissionsCacheKey, 30, function () use ($category, $allPendingStatuses, $userId) {
            $submissionsQuery = Article::with(['user.role', 'category'])
                ->where('user_id', '!=', $userId)
                ->whereIn('status', $allPendingStatuses);
            if ($category) {
                $submissionsQuery->where('category_id', $category->id);
            }
            return $submissionsQuery->latest()->take(5)->get()->map(function ($art) {
                return [
                    'id' => (string) $art->id,
                    'title' => $art->title,
                    'author' => $art->user->full_name ?? 'Author',
                    'author_avatar' => $art->user?->avatar_url ?? ($art->user?->avatar ? asset($art->user->avatar) : asset('images/member-placeholder.svg')),
                    'category' => $art->category->name ?? 'General',
                    'status' => $art->status,
                    'remarks' => $art->remarks ?? '',
                    'date' => $art->created_at->format('M d, Y'),
                    'content' => $art->content,
                    'excerpt' => $art->excerpt,
                    'image' => $art->image,
                ];
            });
        });

        $publishedCacheKey = 'exec_dashboard_published_' . ($category->id ?? 'all');
        $publishedArticles = Cache::remember($publishedCacheKey, 30, function () use ($category) {
            $pubQuery = Article::with(['user.role', 'category'])
                ->where('status', 'Published');
            if ($category) {
                $pubQuery->where('category_id', $category->id);
            }
            return $pubQuery->orderByDesc('views')->take(5)->get()->map(function ($art) {
                return [
                    'id' => (string) $art->id,
                    'title' => $art->title,
                    'author' => $art->user->full_name ?? 'Author',
                    'author_avatar' => $art->user?->avatar_url ?? ($art->user?->avatar ? asset($art->user->avatar) : asset('images/member-placeholder.svg')),
                    'category' => $art->category->name ?? 'General',
                    'status' => $art->status,
                    'date' => $art->created_at->format('M d, Y'),
                    'content' => $art->content,
                    'excerpt' => $art->excerpt,
                    'image' => $art->image,
                    'views' => (int) ($art->views ?? 0),
                    'shares' => (int) ($art->shares ?? 0),
                ];
            });
        });

        $recentActivities = ActivityLog::with(['user.role', 'entity'])
            ->latest()
            ->take(5)
            ->get()
            ->map(fn($log) => $log->formatForTimeline())
            ->values();

        $topJournalists = Cache::remember('exec_dashboard_top_journalists', 60, function () {
            return Article::where('status', 'Published')
                ->selectRaw('user_id, COUNT(*) as article_count')
                ->groupBy('user_id')
                ->orderByDesc('article_count')
                ->take(5)
                ->with('user.role')
                ->get()
                ->map(function ($row) {
                    return [
                        'id' => $row->user_id,
                        'name' => $row->user->full_name ?? 'Author',
                        'role' => $row->user->role->role_name ?? 'Writer',
                        'article_count' => (int) $row->article_count,
                        'count' => (int) $row->article_count,
                        'avatar' => $row->user->profile_picture_url ?? '/images/member-placeholder.svg',
                    ];
                });
        });

        $dashboardData = [
            'metrics' => $metrics,
            'pendingArticles' => $isPresOrVp ? $pendingArticles : [],
            'myRecentArticles' => $myRecentArticles,
            'financialRecords' => $financialRecords,
            'articles' => $publishedArticles,
            'category' => $category?->name,
            'recentActivities' => $recentActivities,
            'topJournalists' => $topJournalists,
            'isPresOrVp' => $isPresOrVp,
        ];

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'metrics' => $metrics,
                'pendingArticles' => $isPresOrVp ? $pendingArticles : [],
                'myRecentArticles' => $myRecentArticles,
                'financialRecords' => $financialRecords,
                'publishedArticles' => $publishedArticles,
                'category' => $category?->name,
                'recentActivities' => $recentActivities,
                'topJournalists' => $topJournalists,
                'isPresOrVp' => $isPresOrVp,
            ]);
        }

        return view('executive.dashboard', compact('metrics', 'pendingArticles', 'myRecentArticles', 'financialRecords', 'publishedArticles', 'category', 'dashboardData', 'recentActivities', 'topJournalists', 'isPresOrVp'));
    }

    public function manageArticles(Request $request)
    {
        $this->authorizePresidentOrVp($request);

        $articles = Cache::remember('all_articles_for_management', 30, function () {
            return Article::with(['user.role', 'category', 'coverImage'])
                ->where(function ($q) {
                    $q->whereRaw('LOWER(status) = ?', ['published'])
                      ->orWhereRaw('LOWER(status) = ?', ['archived'])
                      ->orWhere('is_archived', true);
                })
                ->latest('published_at')
                ->get()
                ->map(function ($article) {
                    $authorAvatar = $article->user?->avatar_url ?? ($article->user?->avatar ? asset($article->user->avatar) : asset('images/member-placeholder.svg'));
                    $isArchived = $article->isEffectivelyArchived();
                    return [
                        'id' => (int) $article->id,
                        'title' => $article->title,
                        'slug' => $article->slug,
                        'category' => $article->category->name ?? 'General',
                        'excerpt' => $article->excerpt ?? '',
                        'content' => $article->content ?? '',
                        'status' => $isArchived ? 'Archived' : 'Published',
                        'date' => $article->published_at ? $article->published_at->format('M d, Y') : $article->created_at->format('M d, Y'),
                        'rawDate' => ($article->published_at ?? $article->created_at)->toIso8601String(),
                        'views' => (int) ($article->views ?? 0),
                        'shares' => (int) ($article->shares ?? 0),
                        'readTime' => max(1, (int) ceil(str_word_count(strip_tags($article->content ?? '')) / 200)) . ' min read',
                        'author' => $article->user->full_name ?? 'Staff Writer',
                        'authorAvatar' => $authorAvatar,
                        'isArchived' => $isArchived,
                        'image' => $article->cover_url ?: asset('images/maroon.jpg'),
                    ];
                });
        });

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json($articles);
        }

        return view('executive.manage-articles', compact('articles'));
    }

    public function archiveArticle(Request $request, int|string $id): JsonResponse
    {
        $this->authorizePresidentOrVp($request);
        $article = Article::findOrFail($id);
        $article->is_archived = true;
        $article->status = 'archived';
        $article->save();

        Cache::forget('all_articles_for_management');
        Cache::forget('eic_articles_for_management');
        Cache::forget('public_home_data_api');
        Cache::forget('public_home_data_web');

        return response()->json([
            'success' => true,
            'message' => 'Article moved to archive successfully.',
        ]);
    }

    public function restoreArticle(Request $request, int|string $id): JsonResponse
    {
        $this->authorizePresidentOrVp($request);
        $article = Article::findOrFail($id);
        $article->is_archived = false;
        $article->status = 'published';
        $article->save();

        Cache::forget('all_articles_for_management');
        Cache::forget('eic_articles_for_management');
        Cache::forget('public_home_data_api');
        Cache::forget('public_home_data_web');

        return response()->json([
            'success' => true,
            'message' => 'Article restored to active published articles successfully.',
        ]);
    }

    public function updateArticle(Request $request, int|string $id): JsonResponse
    {
        $this->authorizePresidentOrVp($request);
        $article = Article::findOrFail($id);

        if ($request->filled('title')) {
            $article->title = (string) $request->input('title');
            $article->slug = \Illuminate\Support\Str::slug((string) $request->input('title'));
        }
        if ($request->has('excerpt')) {
            $article->excerpt = Article::cleanArticleBodyText((string) $request->input('excerpt'));
        }
        if ($request->has('content') || $request->has('body')) {
            $article->content = Article::cleanArticleBodyText((string) ($request->input('content') ?? $request->input('body')));
        }
        if ($request->filled('category')) {
            $cat = Category::where('name', $request->input('category'))
                ->orWhere('slug', \Illuminate\Support\Str::slug((string) $request->input('category')))
                ->first();
            if ($cat) {
                $article->category_id = $cat->id;
            }
        }
        $article->save();

        Cache::forget('all_articles_for_management');
        Cache::forget('eic_articles_for_management');
        Cache::forget('public_home_data_api');
        Cache::forget('public_home_data_web');

        return response()->json([
            'success' => true,
            'message' => 'Article updated successfully.',
            'article' => $article,
        ]);
    }

    public function destroyArticle(Request $request, int|string $id): JsonResponse
    {
        $this->authorizePresidentOrVp($request);
        $article = Article::findOrFail($id);
        $article->delete();

        Cache::forget('all_articles_for_management');
        Cache::forget('eic_articles_for_management');
        Cache::forget('public_home_data_api');
        Cache::forget('public_home_data_web');

        return response()->json([
            'success' => true,
            'message' => 'Article permanently deleted.',
        ]);
    }

    public function reviewArticles(Request $request)
    {
        $this->authorizePresidentOrVp($request);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $userRole = $user?->role?->role_name ?? '';
        $isPresident = $userRole === 'President';

        $sort = $request->query('sort', 'newest');
        $userId = Auth::id() ?? 0;
        $v = Cache::get('article_workflow_cache_v', 1);
        $cacheKey = "exec_review_articles_{$userRole}_{$userId}_{$sort}_{$v}";
        $categoryHeads = $this->getCategoryHeadsMap();

        // President and Vice President review queue:
        // EIC/AEIC submissions go ONLY to the President for approval!
        $pendingArticles = Cache::remember($cacheKey, 30, function () use ($sort, $categoryHeads, $isPresident, $userId) {
            $query = Article::with(['user.role', 'category'])
                ->where('user_id', '!=', $userId);

            if ($isPresident) {
                // The President reviews EIC/AEIC submissions ('Pending President Review') AND general 'Pending EIC Review'
                $query->whereIn('status', ['Pending President Review', 'Pending EIC Review']);
            } else {
                // Vice Presidents review general section-head endorsed stories,
                // but EIC/AEIC submissions are strictly reserved for the President.
                $query->where('status', 'Pending EIC Review');
            }

            if ($sort === 'oldest') {
                $query->oldest();
            } else {
                $query->latest();
            }

            return $query->get()->map(function ($article) use ($categoryHeads) {
                $endorsedBy = $this->resolveEndorserForArticle($article, $categoryHeads);

                return [
                    'id' => $article->id,
                    'user_id' => $article->user_id,
                    'title' => $article->title,
                    'category' => $article->category->name ?? 'General',
                    'category_id' => $article->category_id,
                    'excerpt' => $article->excerpt,
                    'content' => $article->content,
                    'status' => $article->status,
                    'date' => $article->created_at->format('M d, Y'),
                    'rawDate' => $article->created_at->toIso8601String(),
                    'author' => $article->user->full_name ?? 'Staff Writer',
                    'author_avatar' => $article->user->avatar ?? asset('images/member-placeholder.svg'),
                    'remarks' => $article->remarks,
                    'endorsedBy' => $endorsedBy,
                ];
            });
        });

        $category = null; // President and Vice President review across all publication sections

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'pendingArticles' => $pendingArticles,
                'category' => $category,
                'sort' => $sort,
                'categoryHeads' => $categoryHeads,
            ]);
        }

        return view('executive.review-articles', compact('pendingArticles', 'category', 'sort', 'categoryHeads'));
    }

    public function updateReviewArticle(Request $request, $id)
    {
        $this->authorizePresidentOrVp($request);

        $request->validate([
            'title' => 'required|string|max:255',
            'content' => 'required|string',
            'excerpt' => 'nullable|string|max:1000',
        ]);

        $article = Article::findOrFail($id);

        if ((int) $article->user_id === (int) Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: You cannot review or edit your own manuscript.',
            ], 403);
        }

        $cleanContent = $this->sanitizeArticleContent($request->content);

        $article->update([
            'title' => $request->title,
            'excerpt' => $request->excerpt ?: \Illuminate\Support\Str::limit(strip_tags($cleanContent), 160),
            'content' => $cleanContent,
        ]);

        ActivityLog::logAction(Auth::id(), 'edited manuscript', $article);

        $this->clearSubmissionCaches($article->category_id);

        return response()->json([
            'success' => true,
            'message' => 'Article changes saved successfully.',
            'article' => [
                'id' => $article->id,
                'title' => $article->title,
                'excerpt' => $article->excerpt,
                'content' => $article->content,
            ],
        ]);
    }

    public function approveArticle(Request $request, $id)
    {
        $this->authorizePresidentOrVp($request);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $userRole = $user?->role?->role_name ?? '';

        $article = Article::findOrFail($id);

        if ((int) $article->user_id === (int) Auth::id()) {
            $msg = 'Unauthorized: You cannot approve your own manuscript.';
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            abort(403, $msg);
        }

        if ($article->status === 'Pending President Review' && $userRole !== 'President') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Only the President can approve articles submitted by the Editor-in-Chief / Associate Editor-in-Chief.',
            ], 403);
        }

        // If updated title or content are passed with the approve request, persist them as well
        if ($request->filled('title') && $request->filled('content')) {
            $cleanContent = $this->sanitizeArticleContent($request->content);
            $article->update([
                'title' => $request->title,
                'excerpt' => $request->excerpt ?: \Illuminate\Support\Str::limit(strip_tags($cleanContent), 160),
                'content' => $cleanContent,
            ]);
        }

        // President & VP have EIC/AEIC access level: approval forwards to M&PC
        $article->update([
            'status' => 'Approved',
        ]);

        ActivityLog::logAction(Auth::id(), 'approved', $article);
        if ($user) {
            app(\App\Services\WorkflowNotificationService::class)->notifyArticleApproved($article, $user, 'Approved');
        }

        $this->clearSubmissionCaches($article->category_id);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => 'Article approved and forwarded to Media & Publication Committee.']);
        }

        return redirect()->back()->with('success', 'Article approved and forwarded to Media & Publication Committee.');
    }

    public function returnForRevision(Request $request, $id)
    {
        $this->authorizePresidentOrVp($request);

        $request->validate([
            'remarks' => 'required|string',
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $userRole = $user?->role?->role_name ?? '';

        $article = Article::with(['category', 'user.role'])->findOrFail($id);

        if ((int) $article->user_id === (int) Auth::id()) {
            $msg = 'Unauthorized: You cannot return your own manuscript for revision.';
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            abort(403, $msg);
        }

        if ($article->status === 'Pending President Review' && $userRole !== 'President') {
            return response()->json([
                'success' => false,
                'message' => 'Unauthorized: Only the President can return articles submitted by the Editor-in-Chief / Associate Editor-in-Chief.',
            ], 403);
        }
        $catName = $article->category->name ?? '';
        $isOpinion = stripos($catName, 'opinion') !== false;
        $authorRole = $article->user?->role?->role_name ?? '';
        $isEicOrAeic = in_array($authorRole, ['Editor-in-Chief', 'Associate Editor-in-Chief']);
        $authorOwnCategory = Category::resolveForSectionHeadRole($authorRole);
        $isOwnCategoryHead = $authorOwnCategory && (int) $authorOwnCategory->id === (int) $article->category_id;

        if ($isEicOrAeic || $isOpinion || $isOwnCategoryHead) {
            $targetStatus = 'For Writer Revision';
            $message = ($isEicOrAeic || $isOwnCategoryHead)
                ? "Article returned to {$authorRole} for revision."
                : 'Opinion article returned to author for writer revision.';
        } else {
            $targetStatus = 'For Head Revision';
            $message = "Article returned to {$catName} Head for head revision.";
        }

        $article->update([
            'status' => $targetStatus,
            'remarks' => $request->remarks,
        ]);

        ActivityLog::logAction(Auth::id(), 'returned for revision', $article);
        if ($user) {
            app(\App\Services\WorkflowNotificationService::class)->notifyArticleRevision($article, $user, (string) $request->remarks, $targetStatus);
        }

        Article::clearArticleCaches($article);
        $this->clearSubmissionCaches($article->category_id);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json(['success' => true, 'message' => $message]);
        }

        return redirect()->back()->with('warning', $message);
    }

    /**
     * Map of section categories to their designated Section Heads.
     */
    protected function getCategoryHeadsMap(): array
    {
        return Cache::remember('category_section_heads_map_v5', 3600, function () {
            $map = [
                'News' => 'Arquero (News Head)',
                'Literature' => 'Llandelar (Literary Head)',
                'Literary' => 'Llandelar (Literary Head)',
                'Feature' => 'Dela Cruz (Feature Head)',
                'Features' => 'Dela Cruz (Feature Head)',
                'Science & Technology' => 'Apilado (SciTech Head)',
                'Science and Technology' => 'Apilado (SciTech Head)',
                'SciTech' => 'Apilado (SciTech Head)',
                'Opinion' => 'Direct Submission (Opinion)',
                'Opinions' => 'Direct Submission (Opinion)',
            ];

            try {
                $headUsers = User::with('role')
                    ->whereHas('role', function ($q) {
                        $q->where('role_name', 'like', '%Head%');
                    })
                    ->get();

                foreach ($headUsers as $user) {
                    $roleName = $user->role->role_name ?? '';
                    $lastName = $this->extractLastName($user->full_name);

                    if (stripos($roleName, 'News') !== false) {
                        $map['News'] = "{$lastName} (News Head)";
                    } elseif (stripos($roleName, 'Literary') !== false || stripos($roleName, 'Literature') !== false) {
                        $map['Literature'] = "{$lastName} (Literary Head)";
                        $map['Literary'] = "{$lastName} (Literary Head)";
                    } elseif (stripos($roleName, 'Feature') !== false) {
                        $map['Feature'] = "{$lastName} (Feature Head)";
                        $map['Features'] = "{$lastName} (Feature Head)";
                    } elseif (stripos($roleName, 'Science') !== false) {
                        $map['Science & Technology'] = "{$lastName} (SciTech Head)";
                        $map['Science and Technology'] = "{$lastName} (SciTech Head)";
                        $map['SciTech'] = "{$lastName} (SciTech Head)";
                    }
                    // Note: No Opinion Head exists in publication organization
                }
            } catch (\Throwable $e) {
                // If database query is unavailable, fallback map is used
            }

            return $map;
        });
    }

    protected function extractLastName(?string $fullName): string
    {
        if (empty($fullName)) return '';
        $parts = preg_split('/\s+/', trim($fullName));
        if (count($parts) === 1) return $parts[0];

        $last = array_pop($parts);
        $prev = end($parts);
        if ($prev && in_array(strtolower($prev), ['de', 'dela', 'del', 'delos', 'san'])) {
            return $prev . ' ' . $last;
        }

        return $last;
    }

    protected function resolveEndorserForArticle($article, array $categoryHeadsMap): string
    {
        // 0. If author is EIC or AEIC, mark direct submission to President
        $authorRole = $article->user?->role?->role_name ?? '';
        if (in_array($authorRole, ['Editor-in-Chief', 'Associate Editor-in-Chief'])) {
            $lastName = $this->extractLastName($article->user->full_name ?? '');
            return "{$lastName} ({$authorRole})";
        }

        $categoryName = $article->category->name ?? '';

        // 1. For Opinion articles, there is no Opinion Head -> Direct Submission
        if (!empty($categoryName) && stripos($categoryName, 'opinion') !== false) {
            return 'Direct Submission (Opinion)';
        }

        // 2. Strictly resolve the Section Head based on the submitted article's category
        if (!empty($categoryName)) {
            if (isset($categoryHeadsMap[$categoryName])) {
                return $categoryHeadsMap[$categoryName];
            }
            foreach ($categoryHeadsMap as $catKey => $headVal) {
                if (stripos($categoryName, $catKey) !== false || stripos($catKey, $categoryName) !== false) {
                    return $headVal;
                }
            }
        }

        // 3. Fallback: check remarks if category was not set
        if (!empty($article->remarks)) {
            if (preg_match('/(?:Endorsed to EIC by|Approved by(?: Section Head)?:?)\s*([^\r\n]+)/i', $article->remarks, $matches)) {
                $matched = trim($matches[1]);
                if (!empty($matched)) {
                    return $matched;
                }
            }
        }

        // 4. Fallback if category was not found: check if author themselves is a Section Head
        $authorRole = $article->user->role->role_name ?? '';
        if (stripos($authorRole, 'Head') !== false) {
            $lastName = $this->extractLastName($article->user->full_name ?? '');
            return "{$lastName} ({$authorRole})";
        }

        return $article->endorser ?? 'Section Head';
    }

    public function activityLogs()
    {
        $request = request();
        $activities = ActivityLog::with(['user.role', 'entity'])
            ->latest()
            ->take(100)
            ->get()
            ->map(fn($log) => $log->formatForTimeline())
            ->values();

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['activities' => $activities]);
        }

        return view('executive.activity-logs', compact('activities'));
    }

    public function transparency(Request $request)
    {
        $this->authorizeAuditorOrTreasurer($request);
        $records = [];
        if (\Illuminate\Support\Facades\Schema::hasTable('financial_records')) {
            $query = FinancialRecord::with('uploader.role');
            if (\Illuminate\Support\Facades\Schema::hasColumn('financial_records', 'school_year')) {
                $query->orderByRaw("COALESCE(school_year, '') DESC");
            }
            $records = $query
                ->latest()
                ->get()
                ->map(fn ($rec) => $rec->toTransparencyArray());
        }
        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['status' => 'ok', 'records' => $records]);
        }
        return view('executive.transparency', compact('records'));
    }

    /**
     * Validate and normalize a School Year Google Docs transparency submission.
     *
     * @return array{school_year: string, title: string, parsed: array}|JsonResponse
     */
    protected function validateTransparencyInput(Request $request, ?int $ignoreId = null)
    {
        $validated = $request->validate([
            'school_year' => ['required', 'string', 'max:20'],
            'title' => ['nullable', 'string', 'max:255'],
            'google_doc_url' => ['required', 'string', 'max:2048'],
        ]);

        $schoolYear = FinancialRecord::normalizeSchoolYear($validated['school_year']);
        if (! $schoolYear) {
            return response()->json([
                'message' => 'Please enter a valid consecutive School Year starting from 2024 (e.g. 2024-2025 or 2026-2027).',
                'errors' => ['school_year' => ['Please enter a valid consecutive School Year starting from 2024 (e.g. 2024-2025 or 2026-2027).']],
            ], 422);
        }

        $parsed = FinancialRecord::parseGoogleDocUrl($validated['google_doc_url']);
        if (! $parsed) {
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
        $this->authorizeAuditorOrTreasurer($request);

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
        $this->logActivity('uploaded financial record', $record, $user?->id);

        return response()->json([
            'status' => 'ok',
            'message' => "Google Docs transparency record for S.Y. {$schoolYear} saved and synced.",
            'record' => $record->toTransparencyArray(),
        ], 201);
    }

    public function updateTransparency(Request $request, $id): JsonResponse
    {
        $this->authorizeAuditorOrTreasurer($request);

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
        $this->logActivity('updated financial record', $record, $user?->id);

        return response()->json([
            'status' => 'ok',
            'message' => "Google Docs transparency record for S.Y. {$schoolYear} updated.",
            'record' => $record->toTransparencyArray(),
        ]);
    }

    public function destroyTransparency(Request $request, $id): JsonResponse
    {
        $this->authorizeAuditorOrTreasurer($request);

        $record = FinancialRecord::findOrFail((int) $id);
        $user = $request->user() ?? Auth::user();
        $schoolYear = $record->school_year ?: $record->title;

        $this->logActivity('deleted financial record', $record, $user?->id);
        $record->delete();
        Cache::forget('public_transparency_records');

        return response()->json([
            'status' => 'ok',
            'message' => "Financial transparency record ({$schoolYear}) removed.",
        ]);
    }

    public function feedbackInbox(Request $request, \App\Services\FeedbackService $feedbackService)
    {
        $this->authorizePresidentOrVp($request);
        $feedbacks = $feedbackService->getInboxMessages();
        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['feedbacks' => $feedbacks]);
        }
        return view('executive.feedback-inbox', compact('feedbacks'));
    }

    public function markFeedbackRead(Request $request, $id, \App\Services\FeedbackService $feedbackService)
    {
        $this->authorizePresidentOrVp($request);
        $feedback = $feedbackService->markAsRead((int) $id);

        return response()->json([
            'success' => true,
            'id' => $feedback->id,
            'is_read' => (bool) $feedback->is_read,
        ]);
    }

    public function profileSettings()
    {
        $request = request();
        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['user' => (new AuthController)->formatUserData(Auth::user())]);
        }
        return view('executive.profile-settings');
    }

    public function submitArticle(Request $request)
    {
        $categories = Cache::remember('all_categories', 86400, fn() => Category::all());

        $drafts = Article::with(['category', 'user.role'])
            ->where('user_id', Auth::id())
            ->whereIn('status', ['Draft', 'For Revision', 'For Writer Revision', 'Returned for Revision', 'Revision'])
            ->latest()
            ->get();

        $editingDraft = null;
        if ($request->has('draft_id')) {
            $editingDraft = Article::with(['category', 'user.role'])
                ->where('user_id', Auth::id())
                ->whereIn('status', ['Draft', 'For Revision', 'For Writer Revision', 'Returned for Revision', 'Revision'])
                ->find($request->draft_id);
        }

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'categories' => $categories,
                'drafts' => $drafts,
                'editingDraft' => $editingDraft,
            ]);
        }

        return view('executive.submit-article', compact('categories', 'drafts', 'editingDraft'));
    }

    public function manageMyArticles()
    {
        $request = request();
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');

        $articles = Article::with(['category', 'user.role'])
            ->where('user_id', Auth::id())
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($article) use ($user) {
                return [
                    'id' => $article->id,
                    'user_id' => $article->user_id,
                    'title' => $article->title,
                    'category' => $article->category->name ?? 'General',
                    'excerpt' => $article->excerpt,
                    'content' => $article->content,
                    'status' => $article->status,
                    'date' => $article->created_at->format('M d, Y'),
                    'rawDate' => $article->created_at->toIso8601String(),
                    'views' => $article->views ?? 0,
                    'shares' => $article->shares ?? 0,
                    'remarks' => $article->remarks,
                    'author' => $user->full_name ?? ($article->user->full_name ?? 'Staff Writer'),
                ];
            });

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json(['articles' => $articles]);
        }

        return view('executive.manage-my-articles', compact('articles'));
    }

    public function storeArticle(Request $request)
    {
        $rules = [
            'title' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'status' => 'required|string',
            'article_id' => 'nullable|integer'
        ];

        if ($request->status === 'Pending Review' || $request->status === 'Pending EIC Review') {
            $rules['excerpt'] = 'required|string|max:255';
            $rules['content'] = 'required|string';
        } else {
            $rules['excerpt'] = 'nullable|string|max:255';
            $rules['content'] = 'nullable|string';
        }

        $request->validate($rules);

        $cleanContent = $this->sanitizeArticleContent($request->content);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $roleName = strtolower(trim($user?->role?->role_name ?? ''));
        $isSectionHead = str_ends_with($roleName, 'head') && !str_contains($roleName, 'cartoonist');

        $category = Category::find($request->category_id);
        $isOpinion = $category && stripos($category->name, 'opinion') !== false;

        $rawRoleName = $user?->role?->role_name ?? '';
        $isEicOrAeic = in_array($rawRoleName, ['Editor-in-Chief', 'Associate Editor-in-Chief']);

        $isDraft = strtolower(trim((string) $request->input('status'))) === 'draft'
            || strtolower(trim((string) $request->input('action'))) === 'draft';

        if ($isEicOrAeic) {
            $targetStatus = $isDraft ? 'Draft' : 'Pending President Review';
        } else {
            // Opinion articles have no section head and go directly to EIC/AEIC;
            // all other categories go to their corresponding Section Head first.
            $targetStatus = $isDraft ? 'Draft' : ($isOpinion ? 'Pending EIC Review' : 'Pending Head Review');
        }
        $submittedSuccessMsg = match ($targetStatus) {
            'Draft' => 'Draft saved successfully.',
            'Pending President Review' => 'Article submitted and forwarded to President for approval.',
            'Pending EIC Review' => 'Opinion submitted and forwarded directly to Editor-in-Chief review.',
            default => 'Article submitted and forwarded to Section Head for review.',
        };

        try {
            $incomingArticleId = $request->input('article_id') ?? $request->input('id');
            if (!empty($incomingArticleId)) {
                $article = Article::where('user_id', Auth::id())->find($incomingArticleId);
                if ($article) {
                    $isRevision = in_array(strtolower(trim((string)$article->status)), [
                        'for revision', 'for writer revision', 'for head revision',
                        'for section head revision', 'returned for revision', 'revision',
                    ]) || stripos((string)$article->status, 'revision') !== false;

                    if ($isRevision && $targetStatus !== 'Draft') {
                        if (!Article::isBodyModified($article->content, $cleanContent)) {
                            return response()->json([
                                'success' => false,
                                'message' => 'You cannot submit an article returned for revision without editing the article body. Please revise the manuscript before submitting.',
                            ], 422);
                        }
                    }

                    $article->update([
                        'category_id' => $request->category_id,
                        'title' => $request->title,
                        'excerpt' => $request->excerpt,
                        'content' => $cleanContent,
                        'status' => $targetStatus,
                        'remarks' => null,
                    ]);

                    $this->clearSubmissionCaches($request->category_id);

                    if (in_array($targetStatus, ['Pending Head Review', 'Pending Review', 'Pending EIC Review', 'Pending President Review'], true)) {
                        ActivityLog::logAction(Auth::id(), 'submitted', $article);
                        if ($user) {
                            app(\App\Services\WorkflowNotificationService::class)->notifyArticleSubmitted($article, $user);
                        }
                    }

                    if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                        return response()->json([
                            'success' => true,
                            'message' => $submittedSuccessMsg,
                            'article' => $article,
                        ]);
                    }

                    if ($targetStatus === 'Draft') {
                        return redirect()->route(request()->is('section-head*') ? 'section-head.submit-article' : 'executive.submit-article', ['tab' => 'drafts'])
                            ->with('success', 'Draft saved successfully.');
                    }
                    return redirect()->route(request()->is('section-head*') ? 'section-head.manage-my-articles' : 'executive.manage-my-articles')
                        ->with('success', $submittedSuccessMsg);
                }
            }

            $createdArticle = Article::create([
                'user_id' => Auth::id(),
                'category_id' => $request->category_id,
                'title' => $request->title,
                'excerpt' => $request->excerpt,
                'content' => $cleanContent,
                'status' => $targetStatus,
                'views' => 0,
                'shares' => 0,
            ]);

            if (in_array($targetStatus, ['Pending Head Review', 'Pending Review', 'Pending EIC Review', 'Pending President Review'], true)) {
                ActivityLog::logAction(Auth::id(), 'submitted', $createdArticle);
                if ($user) {
                    app(\App\Services\WorkflowNotificationService::class)->notifyArticleSubmitted($createdArticle, $user);
                }
            }

            $this->clearSubmissionCaches($request->category_id);

            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => true,
                    'message' => $submittedSuccessMsg,
                    'article' => $createdArticle,
                ], 201);
            }

            if ($targetStatus === 'Draft') {
                return redirect()->route(request()->is('section-head*') ? 'section-head.submit-article' : 'executive.submit-article', ['tab' => 'drafts'])
                    ->with('success', 'Draft saved successfully.');
            }
            return redirect()->route(request()->is('section-head*') ? 'section-head.manage-my-articles' : 'executive.manage-my-articles')
                ->with('success', $submittedSuccessMsg);

        } catch (\Exception $e) {
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => 'Database Error: ' . $e->getMessage()], 422);
            }
            return back()->withErrors(['system_error' => 'Database Error: ' . $e->getMessage()])->withInput();
        }
    }

    protected function clearSubmissionCaches($categoryId = null)
    {
        $userId = Auth::id();
        Cache::put('article_workflow_cache_v', ((int) Cache::get('article_workflow_cache_v', 1)) + 1, 86400);
        Cache::forget('executive_dashboard_stats_all');
        Cache::forget('executive_dashboard_stats_President');
        Cache::forget('executive_dashboard_stats_pres_vp');
        Cache::forget('exec_dashboard_pending_all');
        Cache::forget('exec_dashboard_pending_President');
        Cache::forget('exec_dashboard_pending_pres_vp');
        Cache::forget('eic_dashboard_stats');
        Cache::forget('eic_dashboard_pending_articles');
        Cache::forget('eic_review_articles_newest');
        Cache::forget('eic_review_articles_oldest');
        Cache::forget('exec_review_articles_all_newest');
        Cache::forget('exec_review_articles_all_oldest');
        Cache::forget('exec_review_articles_President_newest');
        Cache::forget('exec_review_articles_President_oldest');
        Cache::forget('mpc_dashboard_stats');
        Cache::forget('mpc_dashboard_pending_articles');
        Cache::forget('mpc_dashboard_published_articles');
        Cache::forget("section_head_dashboard_stats_{$userId}");
        Cache::forget("section_head_recent_articles_{$userId}");

        if ($categoryId) {
            Cache::forget('executive_dashboard_stats_' . $categoryId);
            Cache::forget('exec_dashboard_pending_' . $categoryId);
            Cache::forget('exec_review_articles_' . $categoryId . '_newest');
            Cache::forget('exec_review_articles_' . $categoryId . '_oldest');
            Cache::forget("section_head_review_articles_{$userId}_{$categoryId}_newest");
            Cache::forget("section_head_review_articles_{$userId}_{$categoryId}_oldest");
        }
    }

    public function destroyDraft($id)
    {
        $draft = Article::where('user_id', Auth::id())
            ->where('status', 'Draft')
            ->findOrFail($id);

        $draft->delete();

        if (request()->wantsJson() || request()->ajax() || request()->is('api/*')) {
            return response()->json(['success' => true, 'message' => 'Draft deleted successfully.']);
        }

        return redirect()->route('executive.submit-article', ['tab' => 'drafts'])->with('success', 'Draft deleted successfully.');
    }

    protected function sanitizeArticleContent($content)
    {
        return Article::cleanArticleBodyText($content);
    }

    public function manageAccounts(Request $request)
    {
        $this->authorizePresidentOrVp($request);

        // Fetch all accounts including Writers, Cartoonists, Media Team, and Executive/Editorial board
        $officers = Cache::remember('all_officers_list', 60, function () {
            return User::with('role')
                ->orderBy('full_name', 'asc')
                ->get();
        });

        $roles = Cache::remember('all_roles_list', 3600, function () {
            return Role::orderBy('role_name', 'asc')
                ->get();
        });

        $formattedOfficers = $officers->map(function ($officer) {
            return [
                'id' => (string) $officer->id,
                'name' => $officer->full_name,
                'studentNumber' => $officer->student_number ?? '2024-00000-BN-0',
                'email' => $officer->email ?? '',
                'role' => $officer->role->role_name ?? 'Staff',
                'avatar' => $officer->avatar_url ?? ($officer->avatar ? asset($officer->avatar) : asset('images/member-placeholder.svg')),
                'status' => $officer->account_status ?? 'active',
            ];
        });

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'officers' => $formattedOfficers,
                'roles' => $roles,
            ]);
        }

        return view('executive.manage-accounts', compact('officers', 'roles', 'formattedOfficers'));
    }

    public function storeAccount(Request $request)
    {
        $this->authorizePresidentOrVp($request);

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
        $request->merge([
            'role_id' => $roleId,
            'email' => strtolower(trim((string) $request->input('email', ''))),
        ]);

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
                'unique:users,email',
            ],
            'full_name' => 'required|string|max:255',
            'role_id' => 'required|exists:roles,id',
        ], [
            'student_number.required' => 'Student number is required.',
            'student_number.regex' => 'The student number format must be YEAR-5DIGIT-BN-0 (e.g. 2024-00010-BN-0).',
            'student_number.unique' => 'This student number is already registered to another account.',
            'email.required' => 'Email address is required.',
            'email.email' => 'Please enter a valid email address.',
            'email.unique' => 'This email address is already registered to another account.',
            'full_name.required' => 'Full name is required.',
            'role_id.required' => 'Please select a valid role.',
            'role_id.exists' => 'The selected role is invalid.',
        ]);

        $officer = User::create([
            'student_number' => $validated['student_number'],
            'email' => strtolower(trim($validated['email'])),
            'full_name' => $validated['full_name'],
            'role_id' => $validated['role_id'],
            'password' => Hash::make('thelenspupBN0'),
            'account_status' => 'active',
        ]);

        ActivityLog::logAction(Auth::id(), 'created account for', $officer);

        Cache::forget('all_officers_list');
        Cache::forget('eic_active_members');
        Cache::forget('active_writers_count');
        Cache::forget('exec_active_members_count');
        Cache::forget('mpc_active_members');

        $officer->load('role');

        $formatted = [
            'id' => (string) $officer->id,
            'name' => $officer->full_name,
            'studentNumber' => $officer->student_number ?? '2024-00000-BN-0',
            'email' => $officer->email ?? '',
            'role' => $officer->role->role_name ?? 'Staff',
            'avatar' => $officer->avatar_url ?? ($officer->avatar ? asset($officer->avatar) : asset('images/member-placeholder.svg')),
            'status' => $officer->account_status ?? 'active',
        ];

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => 'Officer account created successfully. Default password is thelenspupBN0.',
                'officer' => $formatted,
            ]);
        }

        return redirect()->back()->with('success', 'Officer account created successfully. Default password is thelenspupBN0.');
    }

    public function updateRole(Request $request, $id)
    {
        $this->authorizePresidentOrVp($request);

        $officer = User::findOrFail($id);

        $roleId = $request->input('role_id');
        if (!$roleId && $request->filled('role')) {
            $roleVal = $request->input('role');
            $roleObj = is_numeric($roleVal)
                ? Role::find($roleVal)
                : Role::where('role_name', $roleVal)->first();
            $roleId = $roleObj?->id;
        }
        $request->merge(['role_id' => $roleId]);

        $validated = $request->validate([
            'role_id' => 'required|exists:roles,id',
        ]);

        $officer->update([
            'role_id' => $validated['role_id'],
        ]);

        ActivityLog::logAction(Auth::id(), 'updated role for', $officer);

        \App\Auth\CachedEloquentUserProvider::clearCache($officer->id);
        Cache::forget('all_officers_list');
        Cache::forget('eic_active_members');
        Cache::forget('active_writers_count');
        Cache::forget('exec_active_members_count');
        Cache::forget('mpc_active_members');

        $officer->load('role');

        $formatted = [
            'id' => (string) $officer->id,
            'name' => $officer->full_name,
            'studentNumber' => $officer->student_number ?? '2024-00000-BN-0',
            'email' => $officer->email ?? '',
            'role' => $officer->role->role_name ?? 'Staff',
            'avatar' => $officer->avatar_url ?? ($officer->avatar ? asset($officer->avatar) : asset('images/member-placeholder.svg')),
            'status' => $officer->account_status ?? 'active',
        ];

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => "Role for {$officer->full_name} updated to {$officer->role->role_name}.",
                'officer' => $formatted,
            ]);
        }

        return redirect()->back()->with('success', "Role for {$officer->full_name} updated to {$officer->role->role_name}.");
    }

    public function toggleStatus(Request $request, $id)
    {
        $this->authorizePresidentOrVp($request);

        $officer = User::findOrFail($id);

        $status = $request->input('status');
        if (!$status) {
            $status = ($officer->account_status === 'deactivated') ? 'active' : 'deactivated';
        }

        if (!in_array($status, ['active', 'deactivated'])) {
            $status = 'active';
        }

        if ($officer->id === Auth::id() && $status === 'deactivated') {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You cannot deactivate your own active account.',
                ], 422);
            }
            return redirect()->back()->with('error', 'You cannot deactivate your own active account.');
        }

        $officer->update([
            'account_status' => $status,
        ]);

        $statusLabel = ($status === 'active') ? 'reactivated' : 'deactivated';
        ActivityLog::logAction(Auth::id(), $statusLabel, $officer);

        \App\Auth\CachedEloquentUserProvider::clearCache($officer->id);
        Cache::forget('all_officers_list');
        Cache::forget('eic_active_members');
        Cache::forget('active_writers_count');
        Cache::forget('exec_active_members_count');
        Cache::forget('mpc_active_members');

        $officer->load('role');

        $formatted = [
            'id' => (string) $officer->id,
            'name' => $officer->full_name,
            'studentNumber' => $officer->student_number ?? '2024-00000-BN-0',
            'email' => $officer->email ?? '',
            'role' => $officer->role->role_name ?? 'Staff',
            'avatar' => $officer->avatar_url ?? ($officer->avatar ? asset($officer->avatar) : asset('images/member-placeholder.svg')),
            'status' => $officer->account_status ?? 'active',
        ];

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => "Officer account {$statusLabel}.",
                'status' => $status,
                'officer' => $formatted,
            ]);
        }

        return redirect()->back()->with('success', "Officer account {$statusLabel}.");
    }

    /**
     * Media Desk View for President / Vice President (mirrors EIC/AEIC Media Desk)
     */
    public function mediaDesk(Request $request)
    {
        $this->authorizePresidentOrVp($request);

        $userId = Auth::id() ?? 0;
        $imageService = app(\App\Services\ArticleImageService::class);
        $pending = ArticleImage::pendingEic()
            ->where('uploader_id', '!=', $userId)
            ->with(['uploader.role', 'headApprover.role'])
            ->latest()
            ->get();

        $approved = ArticleImage::approved()
            ->with(['uploader.role', 'headApprover.role', 'eicApprover.role', 'article'])
            ->latest()
            ->get();

        $coverList = $pending->merge($approved)
            ->map(fn ($item) => $imageService->formatForView($item))
            ->values()
            ->all();

        if ($request->wantsJson() || $request->is('api/*')) {
            return response()->json(['coverList' => $coverList]);
        }

        return view('executive.media-desk', compact('coverList'));
    }

    /**
     * Approve visual artwork into publication library (President / Vice President)
     */
    public function approveMedia(int|string $id, Request $request)
    {
        $this->authorizePresidentOrVp($request);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $image = ArticleImage::findOrFail($id);

        if ((int) $image->uploader_id === (int) $user->id) {
            $msg = 'Unauthorized: You cannot review or approve your own visual asset.';
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return redirect()->back()->with('error', $msg);
        }

        if (in_array(strtolower(trim((string) $image->status)), ['pending_head', 'pending', 'pending with head', 'pending review'], true)) {
            $msg = 'This visual asset must be endorsed by its Section Head before executive approval.';
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg], 422);
            }
            return redirect()->back()->with('error', $msg);
        }

        $imageService = app(\App\Services\ArticleImageService::class);
        $imageService->approveByEic($image, $user);
        ActivityLog::logAction($user->id, 'approved visual artwork');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaApproved($image, $user);

        Cache::forget('mpc_dashboard_stats');

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => 'Visual asset approved into publication library.',
                'cover' => $imageService->formatForView($image),
            ]);
        }

        return redirect()->back()->with('success', 'Visual asset approved into publication library.');
    }

    /**
     * Return visual artwork for revision (President / Vice President)
     */
    public function returnMediaForRevision(int|string $id, Request $request)
    {
        $this->authorizePresidentOrVp($request);

        $request->validate([
            'remarks' => 'required|string',
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $image = ArticleImage::findOrFail($id);

        if ((int) $image->uploader_id === (int) $user->id) {
            $msg = 'Unauthorized: You cannot return your own visual asset for revision.';
            if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return redirect()->back()->with('error', $msg);
        }

        $imageService = app(\App\Services\ArticleImageService::class);
        $imageService->returnForRevision($image, $user, (string) $request->remarks);
        ActivityLog::logAction($user->id, 'returned visual asset for revision');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaRevision($image, $user, (string) $request->remarks);

        if ($request->wantsJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => 'Visual asset returned for revision.',
                'cover' => $imageService->formatForView($image),
            ]);
        }

        return redirect()->back()->with('success', 'Visual asset returned for revision.');
    }
}
