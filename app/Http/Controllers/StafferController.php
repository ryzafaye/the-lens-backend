<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\Category;
use App\Models\User;
use App\Services\ArticleImageService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;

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
        protected ArticleImageService $imageService
    ) {}

    public function dashboard(): JsonResponse
    {
        /** @var User $user */
        $user = Auth::user();
        $user->loadMissing('role');

        $agg = Article::where('user_id', $user->id)->selectRaw("
            COUNT(CASE WHEN LOWER(status) = 'draft' THEN 1 END) as draft_count,
            COUNT(CASE WHEN LOWER(status) = 'pending review' THEN 1 END) as pending_count,
            COUNT(CASE WHEN LOWER(status) = 'published' AND NOT is_archived THEN 1 END) as published_count,
            COALESCE(SUM(CASE WHEN LOWER(status) = 'published' THEN views ELSE 0 END), 0) as total_views
        ")->first();

        $recentSubmissions = Article::with(['category:id,name', 'authors:id,full_name', 'coverImage:id,article_id,file_url,is_cover,title,uploader_id'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', $user->id)
            ->latest('updated_at')
            ->take(5)
            ->get()
            ->map(fn (Article $art) => $this->formatSubmission($art, false))
            ->values();

        return response()->json([
            'user' => (new AuthController())->formatUserData($user),
            'metrics' => [
                'drafts' => (int) ($agg->draft_count ?? 0),
                'pendingReview' => (int) ($agg->pending_count ?? 0),
                'published' => (int) ($agg->published_count ?? 0),
                'totalViews' => (int) ($agg->total_views ?? 0),
            ],
            'recentSubmissions' => $recentSubmissions,
        ]);
    }

    public function submitArticle(Request $request): JsonResponse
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

        $drafts = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
            ->select(self::LIST_COLUMNS)
            ->where('user_id', Auth::id())
            ->whereRaw('LOWER(status) = ?', ['draft'])
            ->latest('updated_at')
            ->get()
            ->map(fn (Article $art) => $this->formatSubmission($art, false))
            ->values();

        $editingDraft = null;
        $draftId = $request->input('draft_id') ?? $request->input('id');
        if ($draftId) {
            $draft = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
                ->where('user_id', Auth::id())
                ->whereRaw('LOWER(status) = ?', ['draft'])
                ->find($draftId);
            if ($draft) {
                $editingDraft = $this->formatSubmission($draft, true);
            }
        }

        return response()->json([
            'categories' => $meta['categories'],
            'users' => $meta['users'],
            'drafts' => $drafts,
            'editingDraft' => $editingDraft,
        ]);
    }

    public function storeArticle(Request $request): JsonResponse
    {
        // Staffers are never allowed to direct-publish articles.
        $requestedStatus = strtolower(trim((string) $request->input('status', '')));
        $requestedAction = strtolower(trim((string) $request->input('action', '')));
        if ($requestedStatus === 'published' || $requestedAction === 'publish') {
            return response()->json([
                'success' => false,
                'message' => 'Staffers cannot direct-publish articles. Please submit for officer review.',
            ], 403);
        }

        $isDraft = $requestedStatus === 'draft' || $requestedAction === 'draft';

        $validated = $request->validate([
            'title' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'article_id' => 'nullable|integer',
            'excerpt' => $isDraft ? 'nullable|string|max:255' : 'required|string|max:255',
            'content' => $isDraft ? 'nullable|string' : 'required|string',
            'cover_image' => 'nullable|image|mimes:jpeg,png,jpg,webp,gif|max:10240',
            'cover_title' => 'nullable|string|max:255',
            'cover_uploader_id' => 'nullable|integer|exists:users,id',
            'remove_cover' => 'nullable|boolean',
            'author_ids' => 'nullable|array',
            'author_ids.*' => 'integer|exists:users,id',
        ]);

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
            $article = Article::where('user_id', $staffer->id)
                ->whereRaw('LOWER(status) = ?', ['draft'])
                ->find($incomingId);
        }

        if ($article) {
            $article->update([
                'category_id' => (int) $validated['category_id'],
                'title' => (string) $validated['title'],
                'excerpt' => (string) ($validated['excerpt'] ?? ''),
                'content' => $cleanContent,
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
                'content' => $cleanContent,
                'status' => $targetStatus,
                'is_archived' => false,
                'views' => 0,
                'shares' => 0,
            ]);
        }

        $article->syncAuthors($resolvedAuthorIds);

        if ($request->boolean('remove_cover')) {
            \App\Models\ArticleImage::where('article_id', $article->id)
                ->where('is_cover', true)
                ->update(['is_cover' => false]);
        }

        $coverUploaderId = $request->filled('cover_uploader_id') ? (int) $request->input('cover_uploader_id') : null;
        $coverTitle = $request->has('cover_title') ? (string) $request->input('cover_title', '') : null;

        if ($request->hasFile('cover_image')) {
            $coverUploader = ($coverUploaderId ? User::find($coverUploaderId) : null) ?? $staffer;
            $this->imageService->storeApprovedCoverForArticle(
                $article,
                $coverUploader,
                $request->file('cover_image'),
                null,
                'pending',
                $coverTitle
            );
        } elseif ($coverUploaderId !== null || $coverTitle !== null) {
            $this->imageService->updateCoverMetadata($article, $coverUploaderId, $coverTitle);
        }

        if (!$isDraft) {
            ActivityLog::logAction($staffer->id, 'submitted article for review', $article);
        }

        $article->load(['category', 'user', 'authors:id,full_name', 'coverImage.uploader']);
        Article::clearArticleCaches($article);

        return response()->json([
            'success' => true,
            'message' => $isDraft
                ? 'Draft saved successfully.'
                : 'Article submitted and is now Pending Review.',
            'article' => $this->formatSubmission($article),
        ], $isDraft ? 200 : 201);
    }

    public function destroyDraft(int|string $id): JsonResponse
    {
        $draft = Article::where('user_id', Auth::id())
            ->whereRaw('LOWER(status) = ?', ['draft'])
            ->findOrFail($id);

        foreach ($draft->images()->get() as $img) {
            $this->imageService->permanentlyDeleteImage($img);
        }

        $draft->forceDelete();

        return response()->json([
            'success' => true,
            'message' => 'Draft deleted successfully.',
        ]);
    }

    public function mySubmissions(): JsonResponse
    {
        $submissions = Article::with(['category', 'user', 'authors:id,full_name', 'coverImage.uploader'])
            ->where('user_id', Auth::id())
            ->latest('updated_at')
            ->get()
            ->map(fn (Article $art) => $this->formatSubmission($art))
            ->values();

        return response()->json([
            'submissions' => $submissions,
        ]);
    }

    public function profileSettings(): JsonResponse
    {
        return response()->json([
            'user' => (new AuthController())->formatUserData(Auth::user()),
        ]);
    }

    protected function formatSubmission(Article $article, bool $includeBody = true): array
    {
        $statusLower = strtolower(trim((string) $article->status));
        $canEdit = $statusLower === 'draft';
        $resolvedAuthors = $article->resolvedAuthors();

        return [
            'id' => (int) $article->id,
            'title' => (string) $article->title,
            'slug' => (string) $article->slug,
            'category' => $article->category?->name ?? 'General',
            'category_id' => (int) $article->category_id,
            'excerpt' => (string) ($article->excerpt ?? ''),
            'content' => $includeBody ? (string) ($article->content ?? '') : '',
            'status' => $article->isEffectivelyArchived() ? 'Archived' : (string) $article->status,
            'remarks' => $article->remarks,
            'canEdit' => $canEdit,
            'views' => (int) ($article->views ?? 0),
            'likes' => (int) ($article->likes ?? 0),
            'shares' => (int) ($article->shares ?? 0),
            'favorites' => (int) ($article->favorites ?? 0),
            'date' => $article->created_at ? $article->created_at->format('M d, Y') : date('M d, Y'),
            'rawDate' => $article->updated_at ? $article->updated_at->toIso8601String() : now()->toIso8601String(),
            'author' => $article->formatAuthorsByline(),
            'authorIds' => $resolvedAuthors->pluck('id')->map(fn ($id) => (int) $id)->values()->all(),
            'authors' => $resolvedAuthors->map(fn (User $u) => [
                'id' => (int) $u->id,
                'name' => (string) $u->full_name,
            ])->values()->all(),
            'image' => $article->cover_url ?? '',
            'coverTitle' => (string) ($article->coverImage?->title ?? ''),
            'coverUploaderId' => $article->coverImage?->uploader_id ? (int) $article->coverImage->uploader_id : null,
            'coverUploaderName' => $article->coverImage?->uploader?->full_name,
        ];
    }
}
