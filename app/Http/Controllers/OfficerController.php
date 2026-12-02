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
use App\Services\ArticleImageService;
use App\Services\FeedbackService;
use App\Services\RolePermissionService;
use App\Traits\LogsActivity;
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
        'published_at',
        'created_at',
        'updated_at',
        'deleted_at',
    ];

    public function __construct(
        protected ArticleImageService $imageService
    ) {}

    public function dashboard(): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');

        $agg = Article::selectRaw("
            COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived THEN 1 END) as published_count,
            COUNT(CASE WHEN LOWER(status) = 'unpublished' AND NOT is_archived THEN 1 END) as unpublished_count,
            COUNT(CASE WHEN is_archived OR LOWER(status) = 'archived' THEN 1 END) as archived_count,
            COUNT(CASE WHEN LOWER(status) = 'pending review' AND NOT is_archived THEN 1 END) as pending_review_count,
            COUNT(CASE WHEN user_id = ? AND LOWER(status) = 'draft' THEN 1 END) as my_drafts_count,
            COALESCE(SUM(CASE WHEN LOWER(status) = 'published' THEN views ELSE 0 END), 0) as total_views
        ", [$user->id])->first();

        $eagerList = [
            'user:id,full_name,profile_picture_url,role_id',
            'user.role:id,role_name',
            'authors:id,full_name',
            'approver:id,full_name',
            'category:id,name',
            'coverImage:id,article_id,file_url,is_cover,title,uploader_id',
        ];

        $pendingSubmissions = Article::with($eagerList)
            ->select(self::LIST_COLUMNS)
            ->whereRaw('LOWER(status) = ?', ['pending review'])
            ->where('is_archived', false)
            ->latest('updated_at')
            ->take(6)
            ->get()
            ->map(fn (Article $art) => $this->formatArticleSummary($art, false))
            ->values();

        $recentPublished = Article::with($eagerList)
            ->select(self::LIST_COLUMNS)
            ->whereRaw('LOWER(status) = ?', ['published'])
            ->where('is_archived', false)
            ->latest('published_at')
            ->take(5)
            ->get()
            ->map(fn (Article $art) => $this->formatArticleSummary($art, false))
            ->values();

        $recentActivities = ActivityLog::with([
            'user:id,full_name,role_id,profile_picture_url',
            'user.role:id,role_name',
        ])
            ->latest('created_at')
            ->take(6)
            ->get()
            ->map->formatForTimeline()
            ->values();

        return response()->json([
            'user' => (new AuthController())->formatUserData($user),
            'metrics' => [
                'publishedArticles' => (int) ($agg->published_count ?? 0),
                'unpublishedArticles' => (int) ($agg->unpublished_count ?? 0),
                'archivedArticles' => (int) ($agg->archived_count ?? 0),
                'pendingStafferReviews' => (int) ($agg->pending_review_count ?? 0),
                'myDrafts' => (int) ($agg->my_drafts_count ?? 0),
                'totalViews' => (int) ($agg->total_views ?? 0),
            ],
            'pendingSubmissions' => $pendingSubmissions,
            'recentPublished' => $recentPublished,
            'recentActivities' => $recentActivities,
        ]);
    }

    public function writeArticle(Request $request): JsonResponse
    {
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

        $draftScope = function ($q) {
            $uid = Auth::id();
            $q->where('user_id', $uid)
              ->orWhere('created_by', $uid)
              ->orWhereHas('authors', fn ($a) => $a->where('users.id', $uid));
        };

        $draftRelations = ['category', 'user.role', 'authors.role', 'approver:id,full_name', 'coverImage.uploader'];

        $drafts = Article::with($draftRelations)
            ->where($draftScope)
            ->whereRaw('LOWER(status) = ?', ['draft'])
            ->latest('updated_at')
            ->get()
            ->map(fn (Article $draft) => $this->formatArticleSummary($draft))
            ->values();

        $editingDraft = null;
        $draftId = $request->input('draft_id') ?? $request->input('id');
        if ($draftId) {
            $draftModel = Article::with($draftRelations)
                ->where($draftScope)
                ->whereRaw('LOWER(status) = ?', ['draft'])
                ->find($draftId);
            if ($draftModel) {
                $editingDraft = $this->formatArticleSummary($draftModel);
            }
        }

        return response()->json([
            'categories' => $categories,
            'users' => $users,
            'drafts' => $drafts,
            'editingDraft' => $editingDraft,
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
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:10240',
            'cover_title' => 'nullable|string|max:255',
            'cover_uploader_id' => 'nullable|integer|exists:users,id',
            'remove_cover' => 'nullable|boolean',
            'is_featured' => 'nullable|boolean',
            'author_id' => 'nullable|integer|exists:users,id',
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ];

        $validated = $request->validate($rules);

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

        if ($article) {
            $article->update([
                'user_id' => $primaryAuthorId,
                'created_by' => $article->created_by ?? $officer->id,
                'category_id' => (int) $validated['category_id'],
                'title' => (string) $validated['title'],
                'excerpt' => (string) ($validated['excerpt'] ?? ''),
                'content' => $cleanContent,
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
                'content' => $cleanContent,
                'status' => $targetStatus,
                'is_archived' => false,
                'published_at' => $isDraft ? null : now(),
                'views' => 0,
                'shares' => 0,
            ]);
        }

        $article->syncAuthors($authorIds->all());

        if ($request->boolean('remove_cover')) {
            ArticleImage::where('article_id', $article->id)
                ->where('is_cover', true)
                ->update(['is_cover' => false]);
        }

        $coverUploaderId = $request->filled('cover_uploader_id') ? (int) $request->input('cover_uploader_id') : null;
        $coverTitle = $request->has('cover_title') ? (string) $request->input('cover_title', '') : null;

        if ($request->hasFile('cover_image')) {
            $coverUploader = ($coverUploaderId ? User::find($coverUploaderId) : null) ?? $officer;
            $this->imageService->storeApprovedCoverForArticle(
                $article,
                $coverUploader,
                $request->file('cover_image'),
                null,
                'approved',
                $coverTitle
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle);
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
            'article' => $this->formatArticleSummary($article),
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
            ->where(function ($q) {
                $q->whereRaw("LOWER(TRIM(status)) IN ('published', 'unpublished', 'archived')")
                  ->orWhere('is_archived', true);
            })
            ->latest('updated_at')
            ->get();

        $formattedActive = $activeRecords->map(fn (Article $art) => $this->formatArticleSummary($art));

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
                'status' => 'approved',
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
        $this->applyArticleEdits($request, $article);

        if ($request->has('is_featured') && !$article->trashed()) {
            $wantsFeatured = $request->boolean('is_featured');
            if ($wantsFeatured && !$article->isEffectivelyArchived() && strtolower(trim((string) $article->status)) === 'published') {
                $this->setFeaturedHeadlineState($article, true);
            } elseif (!$wantsFeatured && $article->is_featured) {
                $this->setFeaturedHeadlineState($article, false);
            }
        }

        if (strtolower(trim((string) $article->status)) === 'published' && !$article->isEffectivelyArchived()) {
            ActivityLog::logAction(Auth::id(), 'Edited Published Article', $article);
        }
        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        return response()->json([
            'success' => true,
            'message' => 'Article updated successfully.',
            'article' => $this->formatArticleSummary($article),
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
            ->map(fn (Article $art) => $this->formatArticleSummary($art))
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
        $this->applyArticleEdits($request, $article);

        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        return response()->json([
            'success' => true,
            'message' => 'Staffer submission updated.',
            'article' => $this->formatArticleSummary($article),
        ]);
    }

    public function approveAndPublishSubmission(Request $request, int|string $id): JsonResponse
    {
        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);
        $approverId = (int) ($request->user()?->id ?? Auth::id());

        if ($request->filled('title') || $request->has('excerpt') || $request->has('content') || $request->filled('category_id') || $request->filled('category') || $request->hasFile('cover_image')) {
            $this->applyArticleEdits($request, $article);
        }

        $article->status = 'Published';
        $article->is_archived = false;
        $article->published_at = $article->published_at ?? now();
        $article->approved_by = $approverId;
        $article->remarks = null;
        $article->save();

        ArticleImage::where('article_id', $article->id)->update([
            'status' => 'approved',
            'approved_by' => $approverId,
        ]);

        ActivityLog::logAction($approverId, 'Approved & Published Article', $article);
        Article::clearArticleCaches($article);
        $article->load(['category', 'user.role', 'authors:id,full_name', 'approver:id,full_name', 'coverImage.uploader']);

        return response()->json([
            'success' => true,
            'message' => 'Staffer submission approved and published.',
            'article' => $this->formatArticleSummary($article),
        ]);
    }

    public function returnSubmissionToDraft(Request $request, int|string $id): JsonResponse
    {
        $article = Article::whereRaw('LOWER(status) = ?', ['pending review'])->findOrFail($id);
        $remarks = trim((string) $request->input('remarks', ''));

        $article->status = 'Draft';
        $article->is_archived = false;
        $article->remarks = $remarks !== '' ? $remarks : null;
        $article->save();
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => 'Submission returned to Draft.',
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

    public function activityLogs(): JsonResponse
    {
        $activities = ActivityLog::with([
            'user:id,full_name,role_id,profile_picture_url',
            'user.role:id,role_name',
        ])
            ->latest('created_at')
            ->take(100)
            ->get()
            ->map->formatForTimeline()
            ->values();

        return response()->json($activities);
    }

    public function profileSettings(): JsonResponse
    {
        return response()->json([
            'user' => (new AuthController())->formatUserData(Auth::user()),
        ]);
    }

    // ------------------------------------------------------------------
    // Account / User Management (President, EVP, Secretary ONLY)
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

        $request->merge([
            'role_id' => $roleId,
            'email' => strtolower(trim((string) $request->input('email', ''))),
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
                'unique:users,email',
            ],
            'full_name' => 'required|string|max:255',
            'role_id' => ['required', 'integer', function ($attr, $value, $fail) use ($allowedRoleIds) {
                if (!in_array((int) $value, $allowedRoleIds, true)) {
                    $fail('The selected role is invalid.');
                }
            }],
        ], [
            'student_number.required' => 'Student number is required.',
            'student_number.regex' => 'The student number format must be YEAR-5DIGIT-BN-0 (e.g. 2026-00010-BN-0).',
            'student_number.unique' => 'This student number is already registered to another account.',
            'email.required' => 'Email address is required.',
            'email.email' => 'Please enter a valid email address.',
            'email.unique' => 'This email address is already registered to another account.',
            'full_name.required' => 'Full name is required.',
            'role_id.required' => 'Please select a valid role.',
        ]);

        $account = User::create([
            'student_number' => $validated['student_number'],
            'email' => strtolower(trim($validated['email'])),
            'full_name' => $validated['full_name'],
            'role_id' => $validated['role_id'],
            'password' => Hash::make('thelenspupBN0'),
            'account_status' => 'active',
        ]);

        $account->load('role');
        ActivityLog::logAction(Auth::id(), 'Created Account', $account, $account->role?->role_name);
        $this->clearAccountCaches();

        return response()->json([
            'success' => true,
            'message' => 'Account created successfully. Default password is thelenspupBN0.',
            'officer' => $this->formatAccountUser($account),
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
        ]);

        $account->update([
            'role_id' => $validated['role_id'],
        ]);

        CachedEloquentUserProvider::clearCache($account->id);
        $this->clearAccountCaches();
        $account->load('role');
        ActivityLog::logAction(Auth::id(), 'Updated Account Role', $account, "Role updated to {$account->role?->role_name}");

        return response()->json([
            'success' => true,
            'message' => "Role for {$account->full_name} updated to {$account->role->role_name}.",
            'officer' => $this->formatAccountUser($account),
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
        $feedback = $feedbackService->markAsRead((int) $id);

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
            abort(403, 'Access Denied: Only President, Executive Vice President, and Secretary can manage accounts.');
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

    protected function applyArticleEdits(Request $request, Article $article): void
    {
        $request->validate([
            'title' => 'sometimes|required|string|max:255',
            'excerpt' => 'sometimes|nullable|string|max:255',
            'content' => 'sometimes|nullable|string',
            'body' => 'sometimes|nullable|string',
            'category_id' => 'sometimes|integer|exists:categories,id',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:10240',
            'cover_title' => 'nullable|string|max:255',
            'cover_uploader_id' => 'nullable|integer|exists:users,id',
            'remove_cover' => 'nullable|boolean',
            'author_id' => 'nullable|integer|exists:users,id',
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ]);

        if ($request->filled('title')) {
            $article->title = (string) $request->input('title');
            $article->slug = Str::slug((string) $request->input('title'));
        }
        if ($request->has('excerpt')) {
            $article->excerpt = Article::cleanArticleBodyText((string) $request->input('excerpt'));
        }
        if ($request->has('content') || $request->has('body')) {
            $article->content = Article::cleanArticleBodyText((string) ($request->input('content') ?? $request->input('body')));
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
                $coverTitle
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle);
        }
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

    protected function formatArticleSummary(Article $article, bool $includeBody = true): array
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

        $rawBody = $includeBody ? (string) ($article->content ?? '') : '';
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
            'coverUploaderId' => $article->coverImage?->uploader_id ? (int) $article->coverImage->uploader_id : null,
            'coverUploaderName' => $article->coverImage?->uploader?->full_name,
        ];
    }

    protected function formatAccountUser(User $user): array
    {
        return [
            'id' => (string) $user->id,
            'name' => $user->full_name,
            'studentNumber' => $user->student_number ?? '',
            'email' => $user->email ?? '',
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
        Cache::forget('eic_active_members');
        Cache::forget('active_writers_count');
        Cache::forget('exec_active_members_count');
        Cache::forget('mpc_active_members');
        Cache::forget('public_publication_officers_v2');
        Cache::forget('public_members_directory_v1');
    }
}
