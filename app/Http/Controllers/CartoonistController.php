<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\ActivityLog;
use App\Models\Article;
use App\Models\ArticleImage;
use App\Models\Category;
use App\Models\User;
use App\Services\ArticleImageService;
use App\Traits\LogsActivity;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;

class CartoonistController extends Controller
{
    use LogsActivity;

    public function __construct(
        protected ArticleImageService $imageService
    ) {}

    /**
     * Cartoonist Dashboard
     */
    public function dashboard(): View|JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $roleName = $user->role?->role_name ?? '';

        $normRole = strtolower(trim($roleName));
        $isSectionHead = str_contains($normRole, 'head') || str_contains($normRole, 'chief');

        if ($isSectionHead) {
            $pendingModels = ArticleImage::cartoons()
                ->pendingHead()
                ->with(['uploader.role'])
                ->latest()
                ->get();

            $pendingCount = $pendingModels->count();
            $publishedCount = ArticleImage::cartoons()->whereIn('status', ['published', 'Published'])->count();
            $libraryCount = ArticleImage::cartoons()->approved()->count();
            $revisionCount = ArticleImage::cartoons()
                ->whereIn('status', ['revision', 'for revision', 'returned for revision', 'Returned for Revision', 'For Revision'])
                ->count();

            $cartoons = $pendingModels->take(5)->map(fn($item) => $this->imageService->formatForView($item))->values()->all();
        } else {
            $userCartoons = ArticleImage::cartoons()
                ->where('uploader_id', $user->id)
                ->with(['uploader.role', 'headApprover.role', 'article'])
                ->latest()
                ->take(10)
                ->get();

            $pendingCount = ArticleImage::cartoons()
                ->where('uploader_id', $user->id)
                ->pendingHead()
                ->count();
            $publishedCount = ArticleImage::cartoons()
                ->where('uploader_id', $user->id)
                ->whereIn('status', ['published', 'Published'])
                ->count();
            $libraryCount = ArticleImage::cartoons()->approved()->count();
            $revisionCount = ArticleImage::cartoons()
                ->where('uploader_id', $user->id)
                ->whereIn('status', ['revision', 'for revision', 'returned for revision', 'Returned for Revision', 'For Revision'])
                ->count();

            $cartoons = $userCartoons->map(fn($item) => $this->imageService->formatForView($item))->values()->all();
        }

        $totalPublishedArticles = Article::whereIn('status', ['published', 'Published'])->count();
        $userPublishedArticles = Article::where('user_id', $user?->id)->whereIn('status', ['published', 'Published'])->count();

        $metrics = [
            'published' => $publishedCount,
            'pending' => $pendingCount,
            'revision' => $revisionCount,
            'published_articles' => $isSectionHead ? $totalPublishedArticles : $userPublishedArticles,
            'library' => $libraryCount,
        ];

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'metrics' => $metrics,
                'cartoons' => $cartoons,
                'isSectionHead' => $isSectionHead,
            ]);
        }

        return view('cartoonist.dashboard', compact('metrics', 'cartoons', 'isSectionHead'));
    }

    /**
     * Submit Article View
     */
    public function submitArticle(Request $request): View|JsonResponse
    {
        $categories = Cache::remember('all_categories', 86400, fn() => Category::all());
        $drafts = Article::with(['category', 'user.role'])
            ->where('user_id', Auth::id())
            ->where('status', 'Draft')
            ->latest()
            ->get();

        $editingDraft = null;
        if ($request->has('draft_id')) {
            $editingDraft = Article::with(['category', 'user.role'])
                ->where('user_id', Auth::id())
                ->whereIn('status', ['Draft', 'For Revision', 'For Writer Revision', 'Returned for Revision', 'Revision'])
                ->find($request->draft_id);
        }

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'categories' => $categories,
                'drafts' => $drafts,
                'editingDraft' => $editingDraft,
            ]);
        }

        return view('cartoonist.submit-article', compact('categories', 'drafts', 'editingDraft'));
    }

    /**
     * Store Article Submission or Draft
     */
    public function storeArticle(Request $request): RedirectResponse|JsonResponse
    {
        $rules = [
            'title' => 'required|string|max:255',
            'category_id' => 'required|exists:categories,id',
            'status' => 'required|string',
            'article_id' => 'nullable|integer',
        ];

        $isDraft = strtolower(trim((string) $request->input('status'))) === 'draft'
            || strtolower(trim((string) $request->input('action'))) === 'draft';

        if (!$isDraft) {
            $rules['excerpt'] = 'required|string|max:255';
            $rules['content'] = 'required|string';
        } else {
            $rules['excerpt'] = 'nullable|string|max:255';
            $rules['content'] = 'nullable|string';
        }

        $request->validate($rules);
        $cleanContent = $this->sanitizeArticleContent($request->content);

        // Opinion articles have no section head; route directly to EIC/AEIC review
        $category = Category::find($request->category_id);
        $isOpinion = $category && stripos($category->name, 'opinion') !== false;
        $targetStatus = $isDraft
            ? 'Draft'
            : ($isOpinion || strtolower(trim((string) $request->input('status'))) === 'pending eic review'
                ? 'Pending EIC Review'
                : 'Pending Review');
        $submittedSuccessMsg = $isOpinion
            ? 'Opinion submitted and forwarded directly to Editor-in-Chief review.'
            : 'Article submitted successfully to the editorial queue.';

        try {
            if ($request->filled('article_id')) {
                $article = Article::where('user_id', Auth::id())->find($request->article_id);
                if ($article) {
                    $isRevision = in_array(strtolower(trim((string)$article->status)), [
                        'for revision', 'for writer revision', 'for head revision',
                        'for section head revision', 'returned for revision', 'revision',
                    ]) || stripos((string)$article->status, 'revision') !== false;

                    if ($isRevision && !$isDraft) {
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

                    if (in_array($targetStatus, ['Pending Review', 'Pending Head Review', 'Pending EIC Review', 'Pending President Review'], true)) {
                        ActivityLog::logAction(Auth::id(), 'submitted', $article);
                        /** @var \App\Models\User|null $actor */
                        $actor = Auth::user();
                        if ($actor) {
                            app(\App\Services\WorkflowNotificationService::class)->notifyArticleSubmitted($article, $actor);
                        }
                    }

                    $this->clearCaches((int) $request->category_id);

                    if ($request->wantsJson() || $request->ajax()) {
                        return response()->json([
                            'success' => true,
                            'message' => $isDraft ? 'Draft saved successfully.' : $submittedSuccessMsg,
                            'article' => $article,
                        ]);
                    }

                    if ($isDraft) {
                        return redirect()->route('cartoonist.submit-article', ['tab' => 'drafts'])
                            ->with('success', 'Draft saved successfully.');
                    }
                    return redirect()->route('cartoonist.dashboard')
                        ->with('success', $submittedSuccessMsg);
                }
            }

            $article = Article::create([
                'user_id' => Auth::id(),
                'category_id' => $request->category_id,
                'title' => $request->title,
                'excerpt' => $request->excerpt,
                'content' => $cleanContent,
                'status' => $targetStatus,
                'views' => 0,
                'shares' => 0,
            ]);

            if (in_array($targetStatus, ['Pending Review', 'Pending Head Review', 'Pending EIC Review', 'Pending President Review'], true)) {
                ActivityLog::logAction(Auth::id(), 'submitted', $article);
                /** @var \App\Models\User|null $actor */
                $actor = Auth::user();
                if ($actor) {
                    app(\App\Services\WorkflowNotificationService::class)->notifyArticleSubmitted($article, $actor);
                }
            }

            $this->clearCaches((int) $request->category_id);

            if ($request->wantsJson() || $request->ajax()) {
                return response()->json([
                    'success' => true,
                    'message' => $isDraft ? 'Draft saved successfully.' : $submittedSuccessMsg,
                    'article' => $article,
                ]);
            }

            if ($isDraft) {
                return redirect()->route('cartoonist.submit-article', ['tab' => 'drafts'])
                    ->with('success', 'Draft saved successfully.');
            }

            return redirect()->route('cartoonist.dashboard')
                ->with('success', $submittedSuccessMsg);

        } catch (\Exception $e) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'Something went wrong: ' . $e->getMessage()], 500);
            }
            return back()->withInput()->with('error', 'Something went wrong: ' . $e->getMessage());
        }
    }

    /**
     * Manage My Articles View
     */
    public function manageArticles(): View|JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');

        $articles = Article::with(['category', 'user.role', 'coverImage'])
            ->where('user_id', Auth::id())
            ->orderBy('created_at', 'desc')
            ->get()
            ->map(function ($article) use ($user) {
                return [
                    'id' => $article->id,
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
                    'author' => $user->full_name ?? ($article->user->full_name ?? 'Cartoonist'),
                ];
            });

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'articles' => $articles,
            ]);
        }

        return view('cartoonist.manage-articles', compact('articles'));
    }

    /**
     * Submit Cartoon View
     */
    public function submitCartoon(): View
    {
        return view('cartoonist.submit-cartoon');
    }

    /**
     * Store Cartoon Illustration (File or Base64 upload)
     */
    public function storeCartoon(Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'cartoon_file' => 'nullable|image|mimes:svg,png,jpg,jpeg,webp|max:10240',
            'image' => 'nullable|string',
            'title' => 'nullable|string|max:255',
            'caption' => 'nullable|string',
        ]);

        $fileOrData = null;
        if ($request->hasFile('cartoon_file')) {
            $fileOrData = $request->file('cartoon_file');
        } elseif ($request->filled('image')) {
            $fileOrData = $request->input('image');
        }

        if (!$fileOrData) {
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => 'No image file or graphic payload received.'], 422);
            }
            return back()->with('error', 'Please select a cartoon illustration to upload.');
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $cartoon = $this->imageService->storeImage(
            $user,
            $fileOrData,
            'cartoon',
            $request->input('title')
        );

        ActivityLog::logAction($user->id, 'submitted editorial cartoon');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaSubmitted($cartoon, $user);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Cartoon illustration submitted successfully!',
                'cartoon' => $this->imageService->formatForView($cartoon),
            ]);
        }

        return redirect()->route('cartoonist.manage-cartoons')
            ->with('success', 'Cartoon illustration submitted successfully to the editorial desk!');
    }

    /**
     * Manage Cartoons View
     */
    public function manageCartoons(): View|JsonResponse
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $user?->loadMissing('role');
        $roleName = $user->role?->role_name ?? '';

        $normRole = strtolower(trim($roleName));
        $isSectionHead = str_contains($normRole, 'head') || str_contains($normRole, 'chief');

        $query = ArticleImage::cartoons()
            ->with(['uploader.role', 'headApprover.role', 'eicApprover.role', 'article']);

        // Always scope Manage My Cartoons to the authenticated owner's submissions
        if ($user) {
            $query->where('uploader_id', $user->id);
        }

        $cartoons = $query->latest()
            ->get()
            ->map(fn($item) => $this->imageService->formatForView($item))
            ->values()
            ->all();

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'cartoons' => $cartoons,
                'isSectionHead' => $isSectionHead,
            ]);
        }

        return view('cartoonist.manage-cartoons', compact('cartoons', 'isSectionHead'));
    }

    /**
     * Cartoon Desk View (Cartoonist Head Review Queue)
     */
    public function cartoonDesk(): View|JsonResponse
    {
        $userId = Auth::id() ?? 0;
        $pendingCartoons = ArticleImage::cartoons()
            ->pendingHead()
            ->where('uploader_id', '!=', $userId)
            ->with(['uploader.role', 'headApprover.role'])
            ->latest()
            ->get()
            ->map(fn($item) => $this->imageService->formatForView($item))
            ->values()
            ->all();

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'pendingCartoons' => $pendingCartoons,
            ]);
        }

        return view('cartoonist.cartoon-desk', compact('pendingCartoons'));
    }

    /**
     * Endorse Cartoon to Editor-in-Chief
     */
    public function endorseCartoon(int|string $id, Request $request): JsonResponse|RedirectResponse
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();
        $image = ArticleImage::cartoons()->findOrFail($id);

        if ((int) $image->uploader_id === (int) $user->id) {
            $msg = 'Unauthorized: You cannot endorse or approve your own submitted cartoon.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return redirect()->back()->with('error', $msg);
        }

        $this->imageService->endorseByHead($image, $user);
        ActivityLog::logAction($user->id, 'endorsed cartoon to EIC');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaEndorsed($image, $user);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Cartoon endorsed to Editor-in-Chief successfully.',
                'cartoon' => $this->imageService->formatForView($image),
            ]);
        }

        return redirect()->back()->with('success', 'Cartoon endorsed to Editor-in-Chief.');
    }

    /**
     * Return Cartoon to Staff Cartoonist for Revision
     */
    public function returnCartoonForRevision(int|string $id, Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'remarks' => 'required|string',
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $image = ArticleImage::cartoons()->findOrFail($id);

        if ((int) $image->uploader_id === (int) $user->id) {
            $msg = 'Unauthorized: You cannot return your own submitted cartoon for revision.';
            if ($request->wantsJson() || $request->ajax()) {
                return response()->json(['success' => false, 'message' => $msg], 403);
            }
            return redirect()->back()->with('error', $msg);
        }

        $this->imageService->returnForRevision($image, $user, (string) $request->remarks);
        ActivityLog::logAction($user->id, 'returned cartoon for revision');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaRevision($image, $user, (string) $request->remarks);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Cartoon returned to cartoonist for revision.',
                'cartoon' => $this->imageService->formatForView($image),
            ]);
        }

        return redirect()->back()->with('success', 'Cartoon returned to cartoonist for revision.');
    }

    /**
     * Resubmit Cartoon Illustration returned for revision
     */
    public function resubmitCartoon(int|string $id, Request $request): JsonResponse|RedirectResponse
    {
        $request->validate([
            'cartoon_file' => 'nullable|image|mimes:svg,png,jpg,jpeg,webp|max:10240',
            'image' => 'nullable|string',
            'title' => 'nullable|string|max:255',
        ]);

        /** @var \App\Models\User $user */
        $user = Auth::user();
        $image = ArticleImage::cartoons()->findOrFail($id);

        if ($image->uploader_id !== $user->id && !str_contains(strtolower($user->role?->role_name ?? ''), 'head')) {
            return response()->json(['success' => false, 'message' => 'Unauthorized to resubmit this cartoon.'], 403);
        }

        $lowerStatus = strtolower(trim((string)$image->status));
        $isRevision = in_array($lowerStatus, ['revision', 'for revision', 'returned for revision', 'returned'])
            || stripos($lowerStatus, 'revision') !== false;

        if (!$isRevision) {
            return response()->json(['success' => false, 'message' => 'This cartoon is not currently returned for revision.'], 422);
        }

        $fileOrData = null;
        if ($request->hasFile('cartoon_file')) {
            $fileOrData = $request->file('cartoon_file');
        } elseif ($request->filled('image')) {
            $fileOrData = $request->input('image');
        }

        $this->imageService->resubmitImage($image, $user, $fileOrData, $request->input('title'));
        ActivityLog::logAction($user->id, 'resubmitted editorial cartoon');
        app(\App\Services\WorkflowNotificationService::class)->notifyMediaSubmitted($image, $user);

        if ($request->wantsJson() || $request->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Cartoon illustration resubmitted successfully!',
                'cartoon' => $this->imageService->formatForView($image),
            ]);
        }

        return redirect()->route('cartoonist.manage-cartoons')->with('success', 'Cartoon illustration resubmitted successfully!');
    }

    /**
     * Profile Settings View
     */
    public function profileSettings(): View|JsonResponse
    {
        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'user' => (new AuthController)->formatUserData(Auth::user()),
            ]);
        }

        return view('cartoonist.profile-settings');
    }

    /**
     * Delete Draft
     */
    public function destroyDraft(int|string $id): RedirectResponse|JsonResponse
    {
        $article = Article::where('user_id', Auth::id())
            ->where('status', 'Draft')
            ->findOrFail($id);

        $article->delete();
        $this->clearCaches((int) $article->category_id);

        if (request()->wantsJson() || request()->ajax()) {
            return response()->json([
                'success' => true,
                'message' => 'Draft deleted successfully.',
            ]);
        }

        return redirect()->route('cartoonist.submit-article', ['tab' => 'drafts'])
            ->with('success', 'Draft deleted successfully.');
    }

    /**
     * Clear editorial caches
     */
    private function clearCaches(?int $categoryId = null): void
    {
        Cache::put('article_workflow_cache_v', ((int) Cache::get('article_workflow_cache_v', 1)) + 1, 86400);
        Cache::forget('eic_dashboard_stats');
        Cache::forget('eic_dashboard_pending_articles');
        Cache::forget('eic_review_articles_newest');
        Cache::forget('eic_review_articles_oldest');
        Cache::forget('exec_dashboard_pending_pres_vp');
        Cache::forget('exec_dashboard_pending_all');
        if ($categoryId) {
            Cache::forget('exec_review_articles_' . $categoryId . '_newest');
            Cache::forget('exec_review_articles_' . $categoryId . '_oldest');
        }
        Cache::forget('exec_review_articles_all_newest');
        Cache::forget('exec_review_articles_all_oldest');
    }

    /**
     * Basic sanitization helper
     */
    private function sanitizeArticleContent(?string $content): string
    {
        return Article::cleanArticleBodyText($content);
    }
}
