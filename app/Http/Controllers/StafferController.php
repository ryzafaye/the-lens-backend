<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use App\Services\ArticleBodyStorageService;
use App\Services\ArticleImageService;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

class StafferController extends Controller
{
    protected const LIST_COLUMNS = [
        'id',
        'user_id',
        'category_id',
        'title',
        'slug',
        'excerpt',
        'status',
        'is_archived',
        'remarks',
        'views',
        'likes',
        'shares',
        'favorites',
        'published_at',
        'created_at',
        'updated_at',
    ];

    public function __construct(
        protected ArticleImageService $imageService,
        protected ArticleBodyStorageService $bodyStorage
    ) {}

    public function dashboard(?Request $request = null): JsonResponse
    {
        $request = $request ?? request();

        if ($denied = $this->rejectForeignScopeParams($request)) {
            return $denied;
        }

        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');

        $appTimezone = (string) config('app.timezone', 'Asia/Manila');
        $nowManila = Carbon::now('Asia/Manila');
        $curMonthStartManila = $nowManila->copy()->startOfMonth();
        $curMonthEndManila = $nowManila->copy()->endOfMonth();
        $curMonthStartDb = $curMonthStartManila->copy()->setTimezone($appTimezone)->toDateTimeString();
        $curMonthEndDb = $curMonthEndManila->copy()->setTimezone($appTimezone)->toDateTimeString();

        $sixMonthsStartManila = $nowManila->copy()->startOfMonth()->subMonths(5);
        $sixMonthsStartDb = $sixMonthsStartManila->copy()->setTimezone($appTimezone)->toDateTimeString();

        $agg = Article::where('user_id', $user->id)->selectRaw("
            COUNT(CASE WHEN LOWER(status) = 'pending review' THEN 1 END) as pending_count,
            COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived THEN 1 END) as published_count
        ")->first();

        $draftCandidates = Article::where('user_id', $user->id)
            ->whereRaw("LOWER(status) = 'draft'")
            ->get(['id', 'status', 'remarks']);
        $dashboardRevisionIds = $this->resolveRevisionArticleIds($draftCandidates);
        $pureDraftCount = $draftCandidates
            ->reject(fn (Article $art) => isset($dashboardRevisionIds[(int) $art->id]))
            ->count();

        $sixMonthRows = Article::where('user_id', $user->id)
            ->whereRaw("LOWER(status) IN ('published', 'archived')")
            ->whereRaw('COALESCE(published_at, created_at) >= ?', [$sixMonthsStartDb])
            ->whereRaw('COALESCE(published_at, created_at) <= ?', [$curMonthEndDb])
            ->get(['id', 'views', 'published_at', 'created_at']);

        $buckets = [];
        for ($i = 0; $i < 6; $i++) {
            $m = $sixMonthsStartManila->copy()->addMonths($i);
            $key = $m->format('Y-m');
            $buckets[$key] = [
                'key' => $key,
                'label' => $m->format('M'),
                'fullLabel' => $m->format('M Y'),
                'views' => 0,
                'articles' => 0,
            ];
        }

        $totalViewsSixMonths = 0;
        foreach ($sixMonthRows as $row) {
            $refDate = $row->published_at ?? $row->created_at;
            if (!$refDate) {
                continue;
            }
            $monthKey = Carbon::parse($refDate)->setTimezone('Asia/Manila')->format('Y-m');
            $rowViews = (int) ($row->views ?? 0);
            if (isset($buckets[$monthKey])) {
                $buckets[$monthKey]['views'] += $rowViews;
                $buckets[$monthKey]['articles'] += 1;
                $totalViewsSixMonths += $rowViews;
            }
        }
        $monthlyTrend = array_values($buckets);

        $viewsWindowLabel = $sixMonthsStartManila->year === $nowManila->year
            ? $sixMonthsStartManila->format('M') . ' – ' . $nowManila->format('M Y')
            : $sixMonthsStartManila->format('M Y') . ' – ' . $nowManila->format('M Y');

        $recentRows = Article::with(['category:id,name', 'authors:id,full_name', 'coverImage:id,article_id,file_url,is_cover,title,uploader_id'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->take(5)
            ->get();

        $revisionIds = $this->resolveRevisionArticleIds($recentRows);

        $recentSubmissions = $recentRows
            ->map(fn (Article $art) => $this->formatSubmission($art, false, isset($revisionIds[(int) $art->id])))
            ->values();

        $mostViewedThisMonth = Article::with(['category:id,name', 'authors:id,full_name', 'coverImage:id,article_id,file_url,is_cover,title,uploader_id'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', $user->id)
            ->whereRaw("LOWER(status) = 'published'")
            ->where('is_archived', false)
            ->orderByDesc('views')
            ->orderByDesc('published_at')
            ->orderByDesc('id')
            ->limit(5)
            ->get()
            ->map(fn (Article $art) => $this->formatSubmission($art, false))
            ->values();

        return response()->json([
            'user' => (new AuthController())->formatUserData($user),
            'metrics' => [
                'drafts' => $pureDraftCount,
                'pendingReview' => (int) ($agg->pending_count ?? 0),
                'published' => (int) ($agg->published_count ?? 0),
                'totalViews' => $totalViewsSixMonths,
                'viewsWindowLabel' => $viewsWindowLabel,
                'currentMonthLabel' => $nowManila->format('F Y'),
            ],
            'monthlyTrend' => $monthlyTrend,
            'recentSubmissions' => $recentSubmissions,
            'mostViewedThisMonth' => $mostViewedThisMonth,
        ]);
    }

    public function submitArticle(Request $request): JsonResponse
    {
        if ($denied = $this->rejectForeignScopeParams($request)) {
            return $denied;
        }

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

        $users = collect($meta['users'] ?? [])
            ->map(fn (array $u) => [
                'id' => $u['id'],
                'name' => $u['name'],
                'role' => $u['role'],
            ])
            ->values()
            ->all();

        $draftRows = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', Auth::id())
            ->whereRaw("LOWER(status) = 'draft'")
            ->latest('updated_at')
            ->get();

        $revisionIds = $this->resolveRevisionArticleIds($draftRows);

        $drafts = $draftRows
            ->reject(fn (Article $art) => isset($revisionIds[(int) $art->id]))
            ->map(fn (Article $art) => $this->formatSubmission($art, false, false))
            ->values();

        $editingDraft = null;
        $draftId = $request->input('draft_id') ?? $request->input('id');
        if ($draftId !== null && $draftId !== '') {
            $draft = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
                ->find($draftId);
            if (!$draft) {
                return response()->json([
                    'success' => false,
                    'message' => 'Draft not found.',
                ], 404);
            }
            if ((int) $draft->user_id !== (int) Auth::id()) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to access another member\'s draft.',
                ], 403);
            }
            $draftStatusLower = strtolower(trim((string) $draft->status));
            if ($draftStatusLower !== 'draft' && !str_contains($draftStatusLower, 'revision')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only draft articles can be edited.',
                ], 403);
            }
            $draftRevIds = $this->resolveRevisionArticleIds(collect([$draft]));
            try {
                $editingDraft = $this->formatSubmission($draft, true, isset($draftRevIds[(int) $draft->id]));
            } catch (\Throwable $e) {
                return response()->json([
                    'success' => false,
                    'message' => 'Unable to load draft content from storage. Please try again.',
                ], 503);
            }
        }

        return response()->json([
            'categories' => $meta['categories'],
            'users' => $users,
            'drafts' => $drafts,
            'editingDraft' => $editingDraft,
        ]);
    }

    public function showArticle(int|string $id): JsonResponse
    {
        $article = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
            ->find($id);

        if (!$article) {
            return response()->json([
                'success' => false,
                'message' => 'Article not found.',
            ], 404);
        }

        if ((int) $article->user_id !== (int) Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'You can only view your own articles.',
            ], 403);
        }

        $revIds = $this->resolveRevisionArticleIds(collect([$article]));

        try {
            $formatted = $this->formatSubmission($article, true, isset($revIds[(int) $article->id]));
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
        if ($denied = $this->rejectForeignScopeParams($request)) {
            return $denied;
        }

        // Silent honeypot check
        if (trim((string) $request->input('website', '')) !== '') {
            return response()->json([
                'success' => true,
                'message' => 'Article submitted and is now Pending Review.',
            ]);
        }

        // Staffers are never allowed to direct-publish articles.
        $requestedStatus = strtolower(trim((string) $request->input('status', '')));
        $requestedAction = strtolower(trim((string) $request->input('action', '')));
        if ($requestedStatus === 'published' || $requestedAction === 'publish') {
            return response()->json([
                'success' => false,
                'message' => 'Staffers cannot direct-publish articles. Please submit for officer review.',
            ], 403);
        }

        if (
            ($requestedStatus !== '' && !in_array($requestedStatus, ['draft', 'pending review'], true))
            || ($requestedAction !== '' && !in_array($requestedAction, ['draft', 'submit'], true))
        ) {
            return response()->json([
                'success' => false,
                'message' => 'Invalid article submission action for staffer.',
            ], 403);
        }

        $isDraft = $requestedStatus === 'draft' || $requestedAction === 'draft';

        $validated = $request->validate([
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
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ], ArticleImageService::coverValidationMessages());

        /** @var User $staffer */
        $staffer = Auth::user();
        $cleanContent = Article::cleanArticleBodyText((string) ($validated['content'] ?? ''));
        $targetStatus = $isDraft ? 'Draft' : 'Pending Review';

        $coAuthorIds = collect($validated['author_ids'] ?? [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0 && $id !== (int) $staffer->id)
            ->values()
            ->all();
        $resolvedAuthorIds = array_merge([(int) $staffer->id], $coAuthorIds);

        $article = null;
        $incomingId = $request->input('article_id') ?? $request->input('id');
        if (!empty($incomingId)) {
            $existing = Article::find($incomingId);
            if (!$existing) {
                return response()->json([
                    'success' => false,
                    'message' => 'Draft not found.',
                ], 404);
            }
            if ((int) $existing->user_id !== (int) $staffer->id) {
                return response()->json([
                    'success' => false,
                    'message' => 'You do not have permission to modify another member\'s article.',
                ], 403);
            }
            $existingStatusLower = strtolower(trim((string) $existing->status));
            if ($existingStatusLower !== 'draft' && !str_contains($existingStatusLower, 'revision')) {
                return response()->json([
                    'success' => false,
                    'message' => 'Only draft articles can be edited or resubmitted.',
                ], 403);
            }
            $article = $existing;
        }

        try {
            $article = DB::transaction(function () use ($article, $staffer, $validated, $cleanContent, $targetStatus) {
                if ($article) {
                    $article->update([
                        'category_id' => (int) $validated['category_id'],
                        'title' => (string) $validated['title'],
                        'excerpt' => (string) ($validated['excerpt'] ?? ''),
                        'status' => $targetStatus,
                        'is_archived' => false,
                        'remarks' => null,
                    ]);
                } else {
                    $article = Article::create([
                        'user_id' => $staffer->id,
                        'created_by' => $staffer->id,
                        'category_id' => (int) $validated['category_id'],
                        'title' => (string) $validated['title'],
                        'excerpt' => (string) ($validated['excerpt'] ?? ''),
                        'content' => null,
                        'status' => $targetStatus,
                        'is_archived' => false,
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

        $article->syncAuthors($resolvedAuthorIds);

        if ($request->boolean('remove_cover')) {
            \App\Models\ArticleImage::where('article_id', $article->id)
                ->where('is_cover', true)
                ->update(['is_cover' => false]);
        }

        $coverUploaderId = $request->filled('cover_uploader_id') ? (int) $request->input('cover_uploader_id') : null;
        $coverTitle = $request->has('cover_title') ? (string) $request->input('cover_title', '') : null;
        $hasCoverCredit = $request->has('cover_credit');
        $coverCredit = $hasCoverCredit ? (string) $request->input('cover_credit', '') : null;

        if ($request->hasFile('cover_image')) {
            $coverUploader = ($coverUploaderId ? User::find($coverUploaderId) : null) ?? $staffer;
            $this->imageService->storeApprovedCoverForArticle(
                $article,
                $coverUploader,
                $request->file('cover_image'),
                null,
                'pending',
                $coverTitle,
                $coverCredit
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null || $hasCoverCredit) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle, $coverCredit, $hasCoverCredit);
        }

        if (!$isDraft) {
            ActivityLog::logAction($staffer->id, 'submitted article for review', $article);
        }

        $article->load(['category', 'user', 'authors:id,full_name', 'coverImage.uploader']);
        Article::clearArticleCaches($article);

        if (!$isDraft) {
            defer(fn () => app(\App\Services\ArticleNotificationService::class)->notifyOfficersPendingApproval($article, $staffer));
        }

        return response()->json([
            'success' => true,
            'message' => $isDraft
                ? 'Draft saved successfully.'
                : 'Article submitted and is now Pending Review.',
            'article' => $this->formatSubmission($article, true, false, $cleanContent),
        ], $isDraft ? 200 : 201);
    }

    public function destroyDraft(int|string $id): JsonResponse
    {
        $draft = Article::find($id);
        if (!$draft) {
            return response()->json([
                'success' => false,
                'message' => 'Draft not found.',
            ], 404);
        }
        if ((int) $draft->user_id !== (int) Auth::id()) {
            return response()->json([
                'success' => false,
                'message' => 'You do not have permission to delete another member\'s draft.',
            ], 403);
        }
        if (strtolower(trim((string) $draft->status)) !== 'draft') {
            return response()->json([
                'success' => false,
                'message' => 'Only draft articles can be deleted.',
            ], 403);
        }

        foreach ($draft->images()->get() as $img) {
            $this->imageService->permanentlyDeleteImage($img);
        }

        $draft->forceDelete();

        return response()->json([
            'success' => true,
            'message' => 'Draft deleted successfully.',
        ]);
    }

    public function mySubmissions(Request $request): JsonResponse
    {
        if ($denied = $this->rejectForeignScopeParams($request)) {
            return $denied;
        }

        $rows = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', Auth::id())
            ->latest('updated_at')
            ->get();

        $revisionIds = $this->resolveRevisionArticleIds($rows);

        $submissions = $rows
            ->map(fn (Article $art) => $this->formatSubmission($art, false, isset($revisionIds[(int) $art->id])))
            ->values();

        $statusFilter = strtolower(trim((string) ($request->query('status') ?? $request->query('tab') ?? '')));
        if ($statusFilter !== '' && $statusFilter !== 'all') {
            $submissions = $submissions->filter(function (array $item) use ($statusFilter) {
                $itemStatus = strtolower(trim((string) ($item['status'] ?? '')));
                if ($statusFilter === 'pending' || $statusFilter === 'pending review') {
                    return $itemStatus === 'pending review';
                }
                if ($statusFilter === 'revision' || $statusFilter === 'for revision' || $statusFilter === 'for_revision') {
                    return !empty($item['isForRevision']);
                }
                if ($statusFilter === 'published') {
                    return $itemStatus === 'published';
                }
                if ($statusFilter === 'unpublished' || $statusFilter === 'unpublish') {
                    return $itemStatus === 'unpublished';
                }
                if ($statusFilter === 'draft' || $statusFilter === 'drafts') {
                    return $itemStatus === 'draft' && empty($item['isForRevision']);
                }
                return true;
            })->values();
        }

        return response()->json([
            'submissions' => $submissions,
        ]);
    }

    public function profileSettings(Request $request): JsonResponse
    {
        if ($denied = $this->rejectForeignScopeParams($request)) {
            return $denied;
        }

        return response()->json([
            'user' => (new AuthController())->formatUserData(Auth::user()),
        ]);
    }

    /**
     * Identify which articles are currently in a "For Revision" state
     * (either via explicit revision status, officer remarks on a draft, or
     * a most-recent ActivityLog entry of "Returned for Revision").
     *
     * @param iterable<int, Article> $articles
     * @return array<int, bool>
     */
    protected function resolveRevisionArticleIds(iterable $articles): array
    {
        $draftIds = [];
        $revisionMap = [];

        foreach ($articles as $article) {
            $statusLower = strtolower(trim((string) $article->status));
            $id = (int) $article->id;

            if (str_contains($statusLower, 'revision')) {
                $revisionMap[$id] = true;
                continue;
            }

            if ($statusLower === 'draft') {
                if (trim((string) ($article->remarks ?? '')) !== '') {
                    $revisionMap[$id] = true;
                } else {
                    $draftIds[] = $id;
                }
            }
        }

        if ($draftIds !== []) {
            $logs = ActivityLog::where('subject_type', 'Article')
                ->whereIn('subject_id', $draftIds)
                ->orderByDesc('id')
                ->get(['subject_id', 'action']);

            $seen = [];
            foreach ($logs as $log) {
                $subjectId = (int) $log->subject_id;
                if (isset($seen[$subjectId])) {
                    continue;
                }
                $seen[$subjectId] = true;

                if (str_contains(strtolower((string) $log->action), 'returned for revision')) {
                    $revisionMap[$subjectId] = true;
                }
            }
        }

        return $revisionMap;
    }

    protected function rejectForeignScopeParams(Request $request): ?JsonResponse
    {
        $authId = (int) Auth::id();
        foreach (['user_id', 'author_id', 'created_by'] as $param) {
            if ($request->exists($param) && $request->input($param) !== null && $request->input($param) !== '') {
                if ((int) $request->input($param) !== $authId) {
                    return response()->json([
                        'success' => false,
                        'message' => 'You can only view or manage your own account and submissions.',
                    ], 403);
                }
            }
        }

        return null;
    }

    protected function formatSubmission(Article $article, bool $includeBody = true, bool $isReturnedForRevision = false, ?string $preloadedBody = null): array
    {
        $statusLower = strtolower(trim((string) $article->status));
        $canEdit = $statusLower === 'draft' || str_contains($statusLower, 'revision');
        $isForRevision = str_contains($statusLower, 'revision')
            || ($statusLower === 'draft' && ($isReturnedForRevision || trim((string) ($article->remarks ?? '')) !== ''));
        $resolvedAuthors = $article->resolvedAuthors();

        return [
            'id' => (int) $article->id,
            'title' => (string) $article->title,
            'slug' => (string) $article->slug,
            'category' => $article->category?->name ?? 'General',
            'category_id' => (int) $article->category_id,
            'excerpt' => (string) ($article->excerpt ?? ''),
            'content' => $includeBody ? ($preloadedBody ?? $this->bodyStorage->getBody($article)) : '',
            'status' => $article->isEffectivelyArchived() ? 'Archived' : (string) $article->status,
            'isForRevision' => $isForRevision,
            'remarks' => $article->remarks,
            'canEdit' => $canEdit,
            'views' => (int) ($article->views ?? 0),
            'likes' => (int) ($article->likes ?? 0),
            'shares' => (int) ($article->shares ?? 0),
            'favorites' => (int) ($article->favorites ?? 0),
            'date' => $article->created_at ? $article->created_at->format('M d, Y') : date('M d, Y'),
            'updatedDate' => $article->updated_at ? $article->updated_at->format('M d, Y') : ($article->created_at ? $article->created_at->format('M d, Y') : date('M d, Y')),
            'updatedAt' => $article->updated_at ? $article->updated_at->toIso8601String() : now()->toIso8601String(),
            'rawDate' => $article->updated_at ? $article->updated_at->toIso8601String() : now()->toIso8601String(),
            'author' => $article->formatAuthorsByline(),
            'authorIds' => $resolvedAuthors->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'authors' => $resolvedAuthors->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->full_name,
            ])->values()->all(),
            'image' => $article->cover_url ?? '',
            'coverTitle' => (string) ($article->coverImage?->title ?? ''),
            'coverCredit' => trim((string) ($article->coverImage?->credit ?? '')) ?: null,
            'coverUploaderId' => $article->coverImage?->uploader_id ? (int) $article->coverImage->uploader_id : null,
            'coverUploaderName' => trim((string) ($article->coverImage?->credit ?? '')) ?: $article->coverImage?->uploader?->full_name,
        ];
    }
}
