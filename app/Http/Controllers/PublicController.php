<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Article;
use App\Models\Category;
use App\Models\Feedback;
use App\Models\User;
use App\Services\ContentModerationService;
use App\Services\FeedbackService;
use App\Services\PublicationOfficerService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PublicController extends Controller
{
    /**
     * Standard columns to select for list views, excluding heavy body/content fields.
     */
    protected const LIST_COLUMNS = [
        'id',
        'title',
        'slug',
        'excerpt',
        'category_id',
        'user_id',
        'status',
        'is_archived',
        'archived_at',
        'is_featured',
        'published_at',
        'views',
        'likes',
        'shares',
        'favorites',
        'created_at',
    ];

    protected function resolveFeaturedArticle($baseQuery): ?Article
    {
        return (clone $baseQuery)->where('is_featured', true)->first()
            ?? (clone $baseQuery)->first();
    }

    /**
     * Display the public homepage.
     */
    public function index(): View
    {
        $categories = Cache::remember('public_categories_all', 600, function () {
            return Category::select(['id', 'name', 'slug'])->get();
        });

        $cachedData = Cache::remember('public_home_data_web', 600, function () use ($categories) {
            $baseQuery = Article::with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'category:id,name,slug'
            ])
            ->select(self::LIST_COLUMNS)
            ->publicActive()
            ->orderByRaw('COALESCE(published_at, created_at) DESC')
            ->orderByDesc('id');

            $featuredArticle = $this->resolveFeaturedArticle($baseQuery);

            $latestAndMore = (clone $baseQuery)
                ->when($featuredArticle, fn ($q) => $q->where('id', '!=', $featuredArticle->id))
                ->take(7)
                ->get();

            $latestArticles = $latestAndMore->slice(0, 4)->values();
            $moreStories = $latestAndMore->slice(4, 3)->values();

            $categoryIds = $categories->pluck('id')->all();
            $categoryArticles = [];
            if (!empty($categoryIds)) {
                $allArticles = Article::with([
                    'coverImage:id,article_id,file_url,is_cover',
                    'user:id,full_name,role_id',
                    'category:id,name,slug'
                ])
                ->select(self::LIST_COLUMNS)
                ->whereIn('category_id', $categoryIds)
                ->publicActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->get()
                ->groupBy('category_id');

                foreach ($categories as $cat) {
                    $categoryArticles[$cat->id] = ($allArticles->get($cat->id) ?? collect())->take(6)->values();
                }
            }

            return compact('featuredArticle', 'latestArticles', 'moreStories', 'categoryArticles');
        });

        return view('index', array_merge($cachedData, ['categories' => $categories]));
    }

    /**
     * JSON API endpoint for the public homepage.
     * Mirrors the data prepared in index() but returns a JSON payload.
     */
    public function apiHome(): JsonResponse
    {
        $categories = Cache::remember('public_categories_all', 600, function () {
            return Category::select(['id', 'name', 'slug'])->get();
        });

        $props = Cache::remember('public:home', 300, function () use ($categories) {
            $baseQuery = Article::with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'authors:id,full_name',
                'category:id,name,slug'
            ])
            ->select(self::LIST_COLUMNS)
            ->publicActive()
            ->orderByRaw('COALESCE(published_at, created_at) DESC')
            ->orderByDesc('id');

            $featuredArticle = $this->resolveFeaturedArticle($baseQuery);

            $latestAndMore = (clone $baseQuery)
                ->when($featuredArticle, fn ($q) => $q->where('id', '!=', $featuredArticle->id))
                ->take(7)
                ->get();

            $latestArticles = $latestAndMore->slice(0, 4)->values();
            $moreStories = $latestAndMore->slice(4, 3)->values();

            $categoryIds = $categories->pluck('id')->all();
            $categoryArticles = [];
            if (!empty($categoryIds)) {
                $allArticles = Article::with([
                    'coverImage:id,article_id,file_url,is_cover',
                    'user:id,full_name,role_id',
                    'authors:id,full_name',
                    'category:id,name,slug'
                ])
                ->select(self::LIST_COLUMNS)
                ->whereIn('category_id', $categoryIds)
                ->publicActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->get()
                ->groupBy('category_id');

                foreach ($categories as $cat) {
                    $categoryArticles[$cat->id] = ($allArticles->get($cat->id) ?? collect())->take(6)->values();
                }
            }

            $shapeArticle = function (?Article $article) {
                if (!$article) {
                    return null;
                }
                $text = !empty($article->content) ? $article->content : ($article->excerpt ?? '');
                $words = str_word_count(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $readMinutes = max(1, (int) ceil($words / 200));
                $imageUrl = $article->cover_url ?: null;
                $categoryName = $article->category->name ?? null;
                $authorName = $article->formatAuthorsByline(null);
                $authorUrl = $authorName ? ('/author/' . $article->user_id) : null;
                $authors = $article->resolvedAuthors()->map(fn (User $u) => [
                    'id' => (int) $u->id,
                    'name' => (string) $u->full_name,
                ])->values()->all();

                return [
                    'id' => $article->id,
                    'slug' => $article->slug,
                    'url' => '/article/' . $article->slug,
                    'imageUrl' => $imageUrl,
                    'title' => $article->title,
                    'category' => $categoryName,
                    'isFeatured' => (bool) ($article->is_featured ?? false),
                    'publishedAt' => $article->published_at ? $article->published_at->format('M d, Y') : $article->created_at->format('M d, Y'),
                    'excerpt' => $article->excerpt,
                    'author' => $authorName,
                    'authorId' => $article->user_id,
                    'authorUrl' => $authorUrl,
                    'authors' => $authors,
                    'views' => (int) ($article->views ?? 0),
                    'likes' => (int) ($article->likes ?? 0),
                    'shares' => (int) ($article->shares ?? 0),
                    'favorites' => (int) ($article->favorites ?? 0),
                    'readMinutes' => $readMinutes,
                ];
            };

            return [
                'featuredArticle' => $shapeArticle($featuredArticle),
                'latestArticles' => $latestArticles->map($shapeArticle)->values(),
                'moreStories' => $moreStories->map($shapeArticle)->values(),
                'categorySections' => $categories->map(function ($cat) use ($categoryArticles, $shapeArticle) {
                    $items = $categoryArticles[$cat->id] ?? collect();
                    return [
                        'category' => [
                            'id' => $cat->id,
                            'name' => $cat->name,
                            'slug' => $cat->slug,
                        ],
                        'articles' => $items->map($shapeArticle)->values(),
                    ];
                })->values(),
            ];
        });

        Cache::put('public_home_data_api', $props, 300);

        return response()->json([
            'props' => $props,
            'shared' => new \stdClass(),
        ]);
    }

    /**
     * Shared list item formatter for public article feeds.
     */
    protected function formatArticleListItem(Article $article): array
    {
        $words = str_word_count(trim(html_entity_decode(strip_tags($article->content ?? $article->excerpt ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
        $readMinutes = max(1, (int) ceil($words / 200));
        $imageUrl = $article->cover_url ?: null;
        $categoryName = $article->category->name ?? null;
        $authorName = $article->formatAuthorsByline(null);
        $authorUrl = $authorName ? ('/author/' . $article->user_id) : null;
        $authors = $article->resolvedAuthors()->map(fn (User $u) => [
            'id' => (int) $u->id,
            'name' => (string) $u->full_name,
        ])->values()->all();

        return [
            'id' => $article->id,
            'slug' => $article->slug,
            'url' => '/article/' . $article->slug,
            'imageUrl' => $imageUrl,
            'title' => $article->title,
            'category' => $categoryName,
            'publishedAt' => $article->published_at ? $article->published_at->format('M d, Y') : $article->created_at->format('M d, Y'),
            'excerpt' => $article->excerpt,
            'author' => $authorName,
            'authorId' => $article->user_id,
            'authorUrl' => $authorUrl,
            'authors' => $authors,
            'views' => (int) ($article->views ?? 0),
            'likes' => (int) ($article->likes ?? 0),
            'shares' => (int) ($article->shares ?? 0),
            'favorites' => (int) ($article->favorites ?? 0),
            'readMinutes' => $readMinutes,
            'isArchived' => $article->isEffectivelyArchived(),
            'isFeatured' => (bool) ($article->is_featured ?? false),
            'archivedAt' => $article->archived_at?->format('M d, Y'),
        ];
    }

    /**
     * Shared search/category/year/date/sort filter & pagination builder for list endpoints.
     */
    protected function buildFilteredArticlesResponse(Request $request, $baseQuery, string $basePath): JsonResponse
    {
        $categoryParam = (string) $request->query('category', 'All');
        $yearParam = trim((string) $request->query('year', 'all'));
        $monthParam = trim((string) $request->query('month', 'all'));
        $queryParam = trim((string) $request->query('q', ''));
        $sortBy = (string) $request->query('sort', 'newest');
        $dateType = (string) $request->query('dateType', 'any');
        $dateValue = (string) $request->query('dateValue', '');
        $page = max(1, (int) $request->query('page', 1));

        $canCacheArchive = $basePath === '/archive'
            && $queryParam === ''
            && $dateType === 'any'
            && $dateValue === ''
            && $sortBy === 'newest';

        if ($canCacheArchive) {
            $yearKey = $yearParam !== '' ? strtolower($yearParam) : 'all';
            $monthKey = $monthParam !== '' ? strtolower($monthParam) : 'all';
            $catKey = strtolower(trim($categoryParam ?: 'all'));
            $archiveCacheKey = "public:archive:{$yearKey}:{$monthKey}:{$catKey}:page:{$page}";

            $payload = Article::rememberRegisteredCache(
                'cache_registry:public_archive',
                $archiveCacheKey,
                300,
                fn () => $this->compileFilteredArticlesPayload($request, $baseQuery, $basePath)
            );

            return response()->json($payload);
        }

        return response()->json($this->compileFilteredArticlesPayload($request, $baseQuery, $basePath));
    }

    protected function compileFilteredArticlesPayload(Request $request, $baseQuery, string $basePath): array
    {
        $categoryParam = (string) $request->query('category', 'All');
        $yearParam = trim((string) $request->query('year', 'all'));
        $monthParam = trim((string) $request->query('month', 'all'));
        $queryParam = trim((string) $request->query('q', ''));
        $sortBy = (string) $request->query('sort', 'newest');
        $dateType = (string) $request->query('dateType', 'any');
        $dateValue = (string) $request->query('dateValue', '');

        $availableYears = (clone $baseQuery)
            ->select(['published_at', 'created_at'])
            ->get()
            ->map(fn (Article $a) => ($a->published_at ?? $a->created_at)?->format('Y'))
            ->filter()
            ->unique()
            ->sortDesc()
            ->values()
            ->all();

        $articlesQuery = (clone $baseQuery)
            ->with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'user.role:id,role_name',
                'authors:id,full_name',
                'category:id,name,slug',
            ])
            ->select(self::LIST_COLUMNS);

        if ($yearParam !== '' && strtolower($yearParam) !== 'all' && is_numeric($yearParam)) {
            $yearInt = (int) $yearParam;
            $yearStart = \Illuminate\Support\Carbon::create($yearInt, 1, 1)->startOfYear();
            $yearEnd = $yearStart->copy()->endOfYear();
            $articlesQuery->where(function ($q) use ($yearStart, $yearEnd) {
                $q->whereBetween('published_at', [$yearStart, $yearEnd])
                  ->orWhere(function ($fallback) use ($yearStart, $yearEnd) {
                      $fallback->whereNull('published_at')
                               ->whereBetween('created_at', [$yearStart, $yearEnd]);
                  });
            });
        }

        if ($monthParam !== '' && strtolower($monthParam) !== 'all' && is_numeric($monthParam)) {
            $monthInt = (int) $monthParam;
            if ($monthInt >= 1 && $monthInt <= 12) {
                $driver = DB::connection()->getDriverName();
                if ($driver === 'pgsql') {
                    $articlesQuery->whereRaw('EXTRACT(MONTH FROM COALESCE(published_at, created_at)) = ?', [$monthInt]);
                } elseif ($driver === 'sqlite') {
                    $articlesQuery->whereRaw("CAST(strftime('%m', COALESCE(published_at, created_at)) AS INTEGER) = ?", [$monthInt]);
                } else {
                    $articlesQuery->whereRaw('MONTH(COALESCE(published_at, created_at)) = ?', [$monthInt]);
                }
            }
        }

        if ($categoryParam !== 'All' && !empty($categoryParam)) {
            $articlesQuery->whereHas('category', function ($q) use ($categoryParam) {
                $q->where('name', $categoryParam)
                  ->orWhere('slug', $categoryParam);
            });
        }

        if ($queryParam !== '') {
            $lower = strtolower($queryParam);
            $articlesQuery->where(function ($q) use ($lower) {
                $q->whereRaw('LOWER(title) LIKE ?', ["%{$lower}%"])
                  ->orWhereRaw('LOWER(excerpt) LIKE ?', ["%{$lower}%"])
                  ->orWhereRaw('LOWER(content) LIKE ?', ["%{$lower}%"])
                  ->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(full_name) LIKE ?', ["%{$lower}%"]))
                  ->orWhereHas('authors', fn ($u) => $u->whereRaw('LOWER(full_name) LIKE ?', ["%{$lower}%"]))
                  ->orWhereHas('category', fn ($c) => $c->whereRaw('LOWER(name) LIKE ?', ["%{$lower}%"]));
            });
        }

        if ($dateType === 'today') {
            $articlesQuery->whereDate('published_at', now()->toDateString());
        } elseif ($dateType === 'this_week') {
            $articlesQuery->whereBetween('published_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($dateType === 'choose' && !empty($dateValue)) {
            $articlesQuery->whereDate('published_at', $dateValue);
        }

        match ($sortBy) {
            'oldest' => $articlesQuery->oldest('published_at'),
            'popular' => $articlesQuery->orderByDesc('views'),
            'az' => $articlesQuery->orderBy('title', 'asc'),
            default => $articlesQuery->latest('published_at'),
        };

        $articles = $articlesQuery->paginate(12)->withQueryString();
        $categories = Category::select(['id', 'name', 'slug'])->get();

        $pagination = $articles->linkCollection()->map(function ($link) use ($basePath) {
            $url = null;
            if ($link['url']) {
                $parsed = parse_url($link['url']);
                $url = $basePath . (!empty($parsed['query']) ? '?' . $parsed['query'] : '');
            }
            return [
                'url' => $url,
                'label' => $link['label'],
                'active' => $link['active'],
            ];
        })->values();

        return [
            'props' => [
                'articles' => $articles->map(fn (Article $a) => $this->formatArticleListItem($a))->values()->all(),
                'pagination' => $pagination->all(),
                'categories' => $categories,
                'years' => $availableYears,
                'filters' => [
                    'query' => $queryParam,
                    'category' => $categoryParam,
                    'year' => $yearParam,
                    'sort' => $sortBy,
                    'dateType' => $dateType,
                    'dateValue' => $dateValue,
                ],
                'total' => $articles->total(),
            ],
            'shared' => new \stdClass(),
        ];
    }

    /**
     * JSON API endpoint for global public search across BOTH active and archived published articles.
     */
    public function apiSearch(Request $request): JsonResponse
    {
        $onlyArchived = $request->boolean('archived');
        $baseQuery = $onlyArchived
            ? Article::query()->publicArchived()
            : Article::query()->publicReadable();

        return $this->buildFilteredArticlesResponse($request, $baseQuery, '/search');
    }

    /**
     * JSON API endpoint for resolving visitor-saved favorite articles without requiring login.
     */
    public function apiFavorites(Request $request): JsonResponse
    {
        $rawIds = $request->input('ids', $request->query('ids', []));
        if (is_string($rawIds)) {
            $rawIds = array_filter(array_map('trim', explode(',', $rawIds)));
        }

        $ids = collect(is_array($rawIds) ? $rawIds : [])
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($ids->isEmpty()) {
            return response()->json([
                'props' => [
                    'articles' => [],
                    'total' => 0,
                ],
                'shared' => new \stdClass(),
            ]);
        }

        $articles = Article::with(['coverImage:id,article_id,file_url,is_cover', 'user:id,full_name,role_id', 'authors:id,full_name', 'category:id,name,slug'])
            ->select(self::LIST_COLUMNS)
            ->publicReadable()
            ->whereIn('id', $ids->all())
            ->get()
            ->keyBy('id');

        $ordered = $ids
            ->map(fn ($id) => $articles->get($id))
            ->filter()
            ->map(fn (Article $article) => $this->formatArticleListItem($article))
            ->values();

        return response()->json([
            'props' => [
                'articles' => $ordered,
                'total' => $ordered->count(),
            ],
            'shared' => new \stdClass(),
        ]);
    }

    /**
     * JSON API endpoint for article archives (archived manually by officers OR published >= 3 years ago).
     */
    public function apiArchives(Request $request): JsonResponse
    {
        return $this->buildFilteredArticlesResponse($request, Article::query()->publicArchived(), '/archive');
    }

    /**
     * JSON API endpoint for category articles.
     */
    public function apiCategory(string $category_slug): JsonResponse
    {
        $slug = strtolower(trim($category_slug));
        $page = max(1, (int) request()->query('page', 1));
        $cacheKey = "public:category:{$slug}:page:{$page}";

        $payload = Article::rememberRegisteredCache('cache_registry:public_category', $cacheKey, 300, function () use ($slug) {
            if ($slug === 'latest') {
                $articlesQuery = Article::with([
                    'coverImage:id,article_id,file_url,is_cover',
                    'user:id,full_name,role_id',
                    'authors:id,full_name',
                    'category:id,name,slug'
                ])
                ->select(self::LIST_COLUMNS)
                ->publicActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id');

                $articles = $articlesQuery->paginate(21)->withQueryString();

                $currentCategory = [
                    'id' => null,
                    'name' => 'Latest Releases',
                    'slug' => 'latest',
                    'description' => 'Browse the latest news, features, opinions, and campus reports from The Lens.',
                ];
            } else {
                $normalizedSlug = match ($slug) {
                    'features' => 'feature',
                    'science', 'science-and-technology', 'sci-tech' => 'science-technology',
                    'opinions' => 'opinion',
                    default => $slug,
                };

                $categoryQuery = Category::where('slug', $normalizedSlug);
                if (is_numeric($slug)) {
                    $categoryQuery->orWhere('id', (int) $slug);
                }
                $cat = $categoryQuery->first();

                if (!$cat) {
                    $cat = Category::whereRaw('LOWER(name) LIKE ?', ["%{$normalizedSlug}%"])->first();
                }

                if (!$cat) {
                    return null;
                }

                $articles = Article::with([
                    'coverImage:id,article_id,file_url,is_cover',
                    'user:id,full_name,role_id',
                    'authors:id,full_name',
                    'category:id,name,slug'
                ])
                ->select(self::LIST_COLUMNS)
                ->where('category_id', $cat->id)
                ->publicActive()
                ->orderByRaw('COALESCE(published_at, created_at) DESC')
                ->orderByDesc('id')
                ->paginate(21)->withQueryString();

                $currentCategory = [
                    'id' => $cat->id,
                    'name' => $cat->name,
                    'slug' => $cat->slug,
                    'description' => "Stories and updates in {$cat->name} from The Lens Publication.",
                ];
            }

            $shapeArticle = function (Article $article) {
                $words = str_word_count(trim(html_entity_decode(strip_tags($article->content ?? $article->excerpt ?? ''), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
                $readMinutes = max(1, (int) ceil($words / 200));
                $imageUrl = $article->cover_url ?: null;
                $categoryName = $article->category->name ?? null;
                $authorName = $article->formatAuthorsByline(null);
                $authors = $article->resolvedAuthors()->map(fn (User $u) => [
                    'id' => (int) $u->id,
                    'name' => (string) $u->full_name,
                ])->values()->all();

                return [
                    'id' => $article->id,
                    'slug' => $article->slug,
                    'url' => '/article/' . $article->slug,
                    'imageUrl' => $imageUrl,
                    'title' => $article->title,
                    'category' => $categoryName,
                    'publishedAt' => $article->published_at ? $article->published_at->format('M d, Y') : $article->created_at->format('M d, Y'),
                    'excerpt' => $article->excerpt,
                    'author' => $authorName,
                    'authorId' => $article->user_id,
                    'authorUrl' => $authorName ? ('/author/' . $article->user_id) : null,
                    'authors' => $authors,
                    'views' => (int) ($article->views ?? 0),
                    'likes' => (int) ($article->likes ?? 0),
                    'shares' => (int) ($article->shares ?? 0),
                    'favorites' => (int) ($article->favorites ?? 0),
                    'readMinutes' => $readMinutes,
                ];
            };

            $pagination = $articles->linkCollection()->map(function ($link) use ($currentCategory) {
                $url = null;
                if ($link['url']) {
                    $parsed = parse_url($link['url']);
                    $url = '/category/' . $currentCategory['slug'] . (!empty($parsed['query']) ? '?' . $parsed['query'] : '');
                }
                return [
                    'url' => $url,
                    'label' => $link['label'],
                    'active' => $link['active'],
                ];
            })->values();

            return [
                'props' => [
                    'currentCategory' => $currentCategory,
                    'category' => $currentCategory,
                    'articles' => $articles->map($shapeArticle)->values()->all(),
                    'pagination' => $pagination->all(),
                    'currentPage' => $articles->currentPage(),
                    'lastPage' => $articles->lastPage(),
                    'total' => $articles->total(),
                ],
                'shared' => new \stdClass(),
            ];
        });

        if ($payload === null) {
            return response()->json(['message' => 'Category not found'], 404);
        }

        return response()->json($payload);
    }

    /**
     * JSON API endpoint for a single article.
     */
    public function apiArticle(string $article_slug): JsonResponse
    {
        $cacheKey = "public:article:{$article_slug}";
        $payload = Cache::get($cacheKey);

        if ($payload && isset($payload['props']['article']['id'])) {
            return response()->json($payload);
        }

        $article = Article::with(['coverImage.uploader.role', 'user.role', 'authors.role', 'approver:id,full_name', 'category'])
            ->where(function ($q) use ($article_slug) {
                $q->where('slug', $article_slug);
                if (is_numeric($article_slug)) {
                    $q->orWhere('id', (int) $article_slug);
                }
            })
            ->publicReadable()
            ->first();

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        $relatedArticles = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'user:id,full_name,role_id',
            'authors:id,full_name',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->where('id', '!=', $article->id)
        ->where('category_id', $article->category_id)
        ->publicActive()
        ->latest('published_at')
        ->take(3)
        ->get();

        if ($relatedArticles->count() < 3) {
            $excludeIds = array_merge([$article->id], $relatedArticles->pluck('id')->all());
            $backfill = Article::with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'authors:id,full_name',
                'category:id,name,slug'
            ])
            ->select(self::LIST_COLUMNS)
            ->whereNotIn('id', $excludeIds)
            ->publicActive()
            ->latest('published_at')
            ->take(3 - $relatedArticles->count())
            ->get();
            $relatedArticles = $relatedArticles->concat($backfill);
        }

        $plainText = trim(html_entity_decode(strip_tags($article->content ?: $article->excerpt ?: ''), ENT_QUOTES | ENT_HTML5, 'UTF-8'));
        $words = str_word_count($plainText);
        $readingTime = max(1, (int) ceil($words / 200));

        $raw = $article->content ?: $article->excerpt ?: '';
        $cleanContent = preg_replace('/<script\b[^>]*>(.*?)<\/script>/is', '', $raw);
        $cleanContent = preg_replace('/<iframe\b[^>]*>(.*?)<\/iframe>/is', '', $cleanContent);
        if (!preg_match('/<(?:p|div|h[1-6]|ul|ol|blockquote)\b/i', $cleanContent)) {
            $lines = preg_split('/\r?\n/', trim($cleanContent)) ?: [];
            $blocks = [];
            $pendingBlank = false;
            foreach ($lines as $line) {
                $trimmed = trim($line);
                if ($trimmed === '') {
                    if (!empty($blocks)) {
                        $pendingBlank = true;
                    }
                    continue;
                }
                if ($pendingBlank) {
                    $blocks[] = '<p><br></p>';
                    $pendingBlank = false;
                }
                $blocks[] = '<p>' . e($trimmed) . '</p>';
            }
            $cleanContent = implode('', $blocks);
        }

        $shapeArticle = function (Article $a) {
            $text = !empty($a->content) ? $a->content : ($a->excerpt ?? '');
            $w = str_word_count(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $rm = max(1, (int) ceil($w / 200));
            return [
                'id' => $a->id,
                'slug' => $a->slug,
                'url' => '/article/' . $a->slug,
                'imageUrl' => $a->cover_url ?: null,
                'title' => $a->title,
                'category' => $a->category->name ?? 'The Lens',
                'categorySlug' => $a->category->slug ?? 'news',
                'publishedAt' => $a->published_at ? $a->published_at->format('M d, Y') : $a->created_at->format('M d, Y'),
                'excerpt' => $a->excerpt,
                'author' => $a->formatAuthorsByline(null),
                'authorId' => $a->user_id,
                'authors' => $a->resolvedAuthors()->map(fn (User $u) => [
                    'id' => (int) $u->id,
                    'name' => (string) $u->full_name,
                ])->values()->all(),
                'views' => (int) ($a->views ?? 0),
                'likes' => (int) ($a->likes ?? 0),
                'shares' => (int) ($a->shares ?? 0),
                'favorites' => (int) ($a->favorites ?? 0),
                'readMinutes' => $rm,
            ];
        };

        $coverUploaderName = $article->coverImage?->uploader?->full_name
            ?: ($article->coverImage?->artist_name !== 'Unknown Artist' ? $article->coverImage?->artist_name : null);

        $resolvedAuthors = $article->resolvedAuthors()->map(fn (User $u) => [
            'id' => $u->id,
            'name' => $u->full_name,
            'role' => $u->role->role_name ?? 'Staff Contributor',
            'avatar' => $u->avatar_url,
        ])->values()->all();

        $responsePayload = Article::rememberRegisteredCache('cache_registry:public_article', $cacheKey, 300, fn () => [
            'props' => [
                'article' => [
                    'id' => $article->id,
                    'slug' => $article->slug,
                    'title' => $article->title,
                    'excerpt' => $article->excerpt,
                    'content' => $cleanContent,
                    'coverUrl' => $article->cover_url ?: null,
                    'coverUploaderName' => $coverUploaderName,
                    'coverUploaderRole' => $article->coverImage?->uploader?->role?->role_name,
                    'coverImageTitle' => $article->coverImage?->title,
                    'coverImageType' => $article->coverImage?->image_type,
                    'category' => $article->category ? [
                        'id' => $article->category->id,
                        'name' => $article->category->name,
                        'slug' => $article->category->slug,
                    ] : null,
                    'author' => $article->user ? [
                        'id' => $article->user->id,
                        'name' => $article->user->full_name,
                        'role' => $article->user->role->role_name ?? 'Staff Contributor',
                        'avatar' => $article->user->avatar_url,
                    ] : null,
                    'authors' => $resolvedAuthors,
                    'approver' => $article->approver ? [
                        'id' => $article->approver->id,
                        'full_name' => $article->approver->full_name,
                    ] : null,
                    'publishedAt' => $article->published_at ? $article->published_at->format('M j, Y') : $article->created_at->format('M j, Y'),
                    'views' => (int) ($article->views ?? 0),
                    'likes' => (int) ($article->likes ?? 0),
                    'shares' => (int) ($article->shares ?? 0),
                    'favorites' => (int) ($article->favorites ?? 0),
                    'readMinutes' => $readingTime,
                    'readingTime' => $readingTime . ' min read',
                    'isArchived' => $article->isEffectivelyArchived(),
                ],
                'relatedArticles' => $relatedArticles->map($shapeArticle)->values()->all(),
            ],
            'shared' => new \stdClass(),
        ]);

        return response()->json($responsePayload);
    }

    /**
     * JSON API endpoint for author profile.
     */
    public function apiAuthor(string $author_id): JsonResponse
    {
        $user = null;
        if (is_numeric($author_id)) {
            $user = User::with('role')->find($author_id);
        } else {
            $decoded = urldecode($author_id);
            $user = User::with('role')->whereRaw('LOWER(full_name) = ?', [strtolower($decoded)])->first();
        }

        if (!$user) {
            return response()->json([
                'props' => [
                    'author' => null,
                    'authorName' => urldecode($author_id),
                    'articles' => [],
                    'roleName' => 'Contributing Writer',
                    'totalViews' => 0,
                    'beats' => [],
                    'beatsWithCount' => (object)[],
                    'latestArticleDate' => null,
                ],
                'shared' => new \stdClass(),
            ]);
        }

        $articles = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'authors:id,full_name',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->where(function ($q) use ($user) {
            $q->where('user_id', $user->id)
              ->orWhereHas('authors', fn ($a) => $a->where('users.id', $user->id));
        })
        ->publicActive()
        ->latest('published_at')
        ->get();

        $roleName = $user->role->role_name ?? 'Staff Contributor';
        $totalViews = (int) $articles->sum('views');
        $beatsWithCount = $articles->groupBy(fn ($a) => $a->category->name ?? 'General')
            ->map(fn ($group) => $group->count());
        $beats = $beatsWithCount->keys();
        $latestArticleDate = $articles->first()?->published_at ?? $articles->first()?->created_at;

        $shapeArticle = function (Article $a) {
            $text = !empty($a->content) ? $a->content : ($a->excerpt ?? '');
            $w = str_word_count(trim(html_entity_decode(strip_tags($text), ENT_QUOTES | ENT_HTML5, 'UTF-8')));
            $rm = max(1, (int) ceil($w / 200));
            return [
                'id' => $a->id,
                'slug' => $a->slug,
                'title' => $a->title,
                'excerpt' => $a->excerpt,
                'imageUrl' => $a->cover_url ?: null,
                'category' => $a->category->name ?? 'The Lens',
                'categorySlug' => Str::slug($a->category->name ?? 'general'),
                'publishedAt' => $a->published_at ? $a->published_at->format('M d, Y') : $a->created_at->format('M d, Y'),
                'views' => $a->views,
                'likes' => (int) ($a->likes ?? 0),
                'shares' => $a->shares,
                'favorites' => (int) ($a->favorites ?? 0),
                'readMinutes' => $rm,
            ];
        };

        return response()->json([
            'props' => [
                'author' => [
                    'id' => $user->id,
                    'fullName' => $user->full_name,
                    'avatarUrl' => $user->avatar_url,
                    'hasCustomAvatar' => !empty($user->profile_picture_url),
                ],
                'authorName' => $user->full_name,
                'articles' => $articles->map($shapeArticle)->values(),
                'roleName' => $roleName,
                'totalViews' => $totalViews,
                'beats' => $beats->values(),
                'beatsWithCount' => $beatsWithCount,
                'latestArticleDate' => $latestArticleDate ? $latestArticleDate->format('M d, Y') : null,
            ],
            'shared' => new \stdClass(),
        ]);
    }

    /**
     * Display articles within a specific category or latest releases.
     */
    public function category(string $category_slug): View
    {
        $slug = strtolower(trim($category_slug));

        if ($slug === 'latest') {
            $articles = Article::with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'category:id,name,slug'
            ])
            ->select(self::LIST_COLUMNS)
            ->publicActive()
            ->latest('published_at')
            ->paginate(12);

            $currentCategory = (object) [
                'id' => null,
                'name' => 'Latest Releases',
                'slug' => 'latest',
                'description' => 'Browse the latest news, features, opinions, and campus reports from The Lens.',
            ];

            return view('category', compact('articles', 'currentCategory'));
        }

        // Normalize slug variations
        $normalizedSlug = match ($slug) {
            'features' => 'feature',
            'science', 'science-and-technology', 'sci-tech' => 'science-technology',
            'opinions' => 'opinion',
            default => $slug,
        };

        $categoryQuery = Category::where('slug', $normalizedSlug);
        if (is_numeric($slug)) {
            $categoryQuery->orWhere('id', (int) $slug);
        }
        $category = $categoryQuery->first();

        if (!$category) {
            $category = Category::whereRaw('LOWER(name) LIKE ?', ["%{$normalizedSlug}%"])->firstOrFail();
        }

        $articles = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'user:id,full_name,role_id',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->where('category_id', $category->id)
        ->publicActive()
        ->latest('published_at')
        ->paginate(12);

        $currentCategory = (object) [
            'id' => $category->id,
            'name' => $category->name,
            'slug' => $category->slug,
            'description' => "Stories and updates in {$category->name} from The Lens Publication.",
        ];

        return view('category', compact('articles', 'currentCategory'));
    }

    /**
     * Display a single published article.
     */
    public function article(string $article_slug): View
    {
        $article = Article::with(['coverImage', 'user.role', 'category'])
            ->where(function ($q) use ($article_slug) {
                $q->where('slug', $article_slug);
                if (is_numeric($article_slug)) {
                    $q->orWhere('id', (int) $article_slug);
                }
            })
            ->publicReadable()
            ->firstOrFail();

        $article->increment('views');

        $relatedArticles = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'user:id,full_name,role_id',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->where('id', '!=', $article->id)
        ->where('category_id', $article->category_id)
        ->publicActive()
        ->latest('published_at')
        ->take(3)
        ->get();

        if ($relatedArticles->count() < 3) {
            $excludeIds = array_merge([$article->id], $relatedArticles->pluck('id')->all());
            $backfill = Article::with([
                'coverImage:id,article_id,file_url,is_cover',
                'user:id,full_name,role_id',
                'category:id,name,slug'
            ])
            ->select(self::LIST_COLUMNS)
            ->whereNotIn('id', $excludeIds)
            ->publicActive()
            ->latest('published_at')
            ->take(3 - $relatedArticles->count())
            ->get();
            $relatedArticles = $relatedArticles->concat($backfill);
        }

        return view('article', compact('article', 'relatedArticles'));
    }

    /**
     * Patch cached public article payload counts in-place for instant engagement updates
     * without blowing away all category/archive caches on every click.
     */
    protected function patchCachedArticleMetric(Article $article, string $field, int $value): void
    {
        foreach (array_unique(array_filter([$article->slug, (string) $article->id])) as $keySuffix) {
            $articleCacheKey = "public:article:{$keySuffix}";
            $cachedPayload = Cache::get($articleCacheKey);
            if (is_array($cachedPayload) && isset($cachedPayload['props']['article'])) {
                $cachedPayload['props']['article'][$field] = $value;
                Cache::put($articleCacheKey, $cachedPayload, 300);
            }
        }
        Cache::forget('public:home');
    }

    /**
     * Toggle/record a like event for an article.
     */
    public function like(Request $request, int|string $id): JsonResponse
    {
        $article = Article::select(['id', 'slug', 'likes'])->findOrFail($id);
        $action = strtolower((string) $request->input('action', ''));
        $likedFlag = $request->input('liked');

        if ($action === 'unlike' || $likedFlag === false || $likedFlag === 'false' || $likedFlag === 0) {
            DB::table('articles')
                ->where('id', $article->id)
                ->where('likes', '>', 0)
                ->decrement('likes');
        } else {
            DB::table('articles')->where('id', $article->id)->increment('likes');
        }

        $freshLikes = (int) DB::table('articles')->where('id', $article->id)->value('likes');
        $this->patchCachedArticleMetric($article, 'likes', $freshLikes);

        return response()->json([
            'success' => true,
            'likes' => $freshLikes,
        ]);
    }

    /**
     * Record a share / copy link event for an article.
     */
    public function share(int|string $id): JsonResponse
    {
        $article = Article::select(['id', 'slug', 'shares'])->findOrFail($id);
        DB::table('articles')->where('id', $article->id)->increment('shares');

        $freshShares = (int) DB::table('articles')->where('id', $article->id)->value('shares');
        $this->patchCachedArticleMetric($article, 'shares', $freshShares);

        return response()->json([
            'success' => true,
            'shares' => $freshShares,
        ]);
    }

    /**
     * Track adding/removing an article from reader favorites (`articles.favorites`).
     */
    public function favorite(Request $request, string $slug): JsonResponse
    {
        $validated = $request->validate([
            'action' => 'required|in:add,remove',
        ]);

        $article = Article::select(['id', 'slug', 'favorites'])
            ->where('slug', $slug)
            ->when(is_numeric($slug), fn ($q) => $q->orWhere('id', (int) $slug))
            ->firstOrFail();

        if ($validated['action'] === 'remove') {
            DB::table('articles')
                ->where('id', $article->id)
                ->where('favorites', '>', 0)
                ->decrement('favorites');
        } else {
            DB::table('articles')->where('id', $article->id)->increment('favorites');
        }

        $freshFavorites = (int) DB::table('articles')->where('id', $article->id)->value('favorites');
        $this->patchCachedArticleMetric($article, 'favorites', $freshFavorites);

        return response()->json([
            'success' => true,
            'favorites' => $freshFavorites,
        ]);
    }

    /**
     * Record a deduplicated public article view (30-minute per-visitor cooldown, bot-filtered).
     */
    public function recordView(Request $request, string $slug): JsonResponse
    {
        $article = Article::where(function ($q) use ($slug) {
            $q->where('slug', $slug);
            if (is_numeric($slug)) {
                $q->orWhere('id', (int) $slug);
            }
        })
            ->publicReadable()
            ->first();

        if (!$article) {
            return response()->json(['message' => 'Article not found'], 404);
        }

        $currentViews = (int) ($article->views ?? 0);
        $userAgent = trim((string) $request->userAgent());

        if (
            $userAgent === ''
            || preg_match('/bot|crawler|spider|slurp|facebookexternalhit|facebot|twitterbot|linkedinbot|slackbot|whatsapp|telegrambot|curl|wget|python-requests|postman/i', $userAgent)
        ) {
            return response()->json([
                'views' => $currentViews,
                'counted' => false,
            ]);
        }

        $visitorId = trim((string) ($request->header('X-Visitor-Id') ?: $request->input('visitor_id', '')));
        $visitorId = substr($visitorId, 0, 128);
        $visitorHash = hash('sha256', (string) $request->ip() . '|' . substr((string) $request->userAgent(), 0, 255) . '|' . $visitorId);

        $lockKey = "article_view:{$article->id}:{$visitorHash}";
        $counted = Cache::add($lockKey, 1, now()->addMinutes(30));

        if ($counted) {
            DB::table('articles')->where('id', $article->id)->increment('views');
            $currentViews = (int) DB::table('articles')->where('id', $article->id)->value('views');

            foreach (array_unique([$slug, $article->slug, (string) $article->id]) as $keySuffix) {
                $articleCacheKey = "public:article:{$keySuffix}";
                $cachedPayload = Cache::get($articleCacheKey);
                if (is_array($cachedPayload) && isset($cachedPayload['props']['article'])) {
                    $cachedPayload['props']['article']['views'] = $currentViews;
                    Cache::put($articleCacheKey, $cachedPayload, 300);
                }
            }
        }

        return response()->json([
            'views' => $currentViews,
            'counted' => $counted,
        ]);
    }

    /**
     * Display article archives with filters.
     */
    public function archives(Request $request): View
    {
        $categoryParam = (string) $request->query('category', 'All');
        $queryParam = trim((string) $request->query('q', ''));
        $sortBy = (string) $request->query('sort', 'newest');
        $dateType = (string) $request->query('dateType', 'any');
        $dateValue = (string) $request->query('dateValue', '');

        $articlesQuery = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'user:id,full_name,role_id',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->publicArchived();

        if ($categoryParam !== 'All' && !empty($categoryParam)) {
            $articlesQuery->whereHas('category', function ($q) use ($categoryParam) {
                $q->where('name', $categoryParam)
                  ->orWhere('slug', $categoryParam);
            });
        }

        if ($queryParam !== '') {
            $lower = strtolower($queryParam);
            $articlesQuery->where(function ($q) use ($lower) {
                $q->whereRaw('LOWER(title) LIKE ?', ["%{$lower}%"])
                  ->orWhereRaw('LOWER(excerpt) LIKE ?', ["%{$lower}%"])
                  ->orWhereRaw('LOWER(content) LIKE ?', ["%{$lower}%"])
                  ->orWhereHas('user', fn ($u) => $u->whereRaw('LOWER(full_name) LIKE ?', ["%{$lower}%"]));
            });
        }

        if ($dateType === 'today') {
            $articlesQuery->whereDate('published_at', now()->toDateString());
        } elseif ($dateType === 'this_week') {
            $articlesQuery->whereBetween('published_at', [now()->startOfWeek(), now()->endOfWeek()]);
        } elseif ($dateType === 'choose' && !empty($dateValue)) {
            $articlesQuery->whereDate('published_at', $dateValue);
        }

        match ($sortBy) {
            'oldest' => $articlesQuery->oldest('published_at'),
            'popular' => $articlesQuery->orderByDesc('views'),
            'az' => $articlesQuery->orderBy('title', 'asc'),
            default => $articlesQuery->latest('published_at'),
        };

        $articles = $articlesQuery->paginate(12)->withQueryString();
        $categories = Cache::remember('public_categories_all', 600, function () {
            return Category::select(['id', 'name', 'slug'])->get();
        });

        return view('archives', compact(
            'articles',
            'categories',
            'categoryParam',
            'queryParam',
            'sortBy',
            'dateType',
            'dateValue'
        ));
    }

    /**
     * Display author profile page.
     */
    public function author(string $author_id): View
    {
        $user = null;
        if (is_numeric($author_id)) {
            $user = User::with('role')->find($author_id);
        } else {
            $decoded = urldecode($author_id);
            $user = User::with('role')->whereRaw('LOWER(full_name) = ?', [strtolower($decoded)])->first();
        }

        if (!$user) {
            $authorArticles = collect();
            return view('author', [
                'author' => null,
                'authorName' => urldecode($author_id),
                'articles' => $authorArticles,
                'roleName' => 'Contributing Writer',
                'totalViews' => 0,
                'beats' => collect(),
                'beatsWithCount' => collect(),
                'latestArticleDate' => null,
            ]);
        }

        $articles = Article::with([
            'coverImage:id,article_id,file_url,is_cover',
            'authors:id,full_name',
            'category:id,name,slug'
        ])
        ->select(self::LIST_COLUMNS)
        ->where(function ($q) use ($user) {
            $q->where('user_id', $user->id)
              ->orWhereHas('authors', fn ($a) => $a->where('users.id', $user->id));
        })
        ->publicActive()
        ->latest('published_at')
        ->get();

        $roleName = $user->role->role_name ?? 'Staff Contributor';
        $totalViews = (int) $articles->sum('views');
        $beatsWithCount = $articles->groupBy(fn ($a) => $a->category->name ?? 'General')
            ->map(fn ($group) => $group->count());
        $beats = $beatsWithCount->keys();
        $latestArticleDate = $articles->first()?->published_at ?? $articles->first()?->created_at;

        return view('author', [
            'author' => $user,
            'authorName' => $user->full_name,
            'articles' => $articles,
            'roleName' => $roleName,
            'totalViews' => $totalViews,
            'beats' => $beats,
            'beatsWithCount' => $beatsWithCount,
            'latestArticleDate' => $latestArticleDate ? $latestArticleDate->format('M d, Y') : null,
        ]);
    }

    /**
     * Display the About Us page.
     */
    public function about(): View
    {
        return view('about');
    }

    /**
     * Display the Members / Editorial Board directory page.
     */
    public function members(): View
    {
        return view('members');
    }

    /**
     * Display the Feedback form page.
     */
    public function feedback(): View
    {
        return view('feedback');
    }

    /**
     * Handle Feedback form submission.
     */
    public function submitFeedback(Request $request, FeedbackService $feedbackService, ContentModerationService $moderationService): JsonResponse|RedirectResponse
    {
        // Silent honeypot check: bots filling the hidden `website` field get 200 OK without DB write or email.
        if (trim((string) $request->input('website', '')) !== '') {
            if ($request->wantsJson() || $request->isJson() || $request->ajax() || $request->is('api/*')) {
                return response()->json([
                    'success' => true,
                    'message' => 'Thank you! Your feedback has been submitted successfully.',
                ]);
            }

            return redirect()->route('public.feedback')
                ->with('success', 'Thank you! Your feedback has been submitted successfully.');
        }

        $validated = $request->validate([
            'name' => 'nullable|string|max:100',
            'email' => 'nullable|email:rfc|max:150',
            'subject' => 'nullable|string|max:120',
            'category' => 'nullable|string|in:general,editorial,bug,suggestion,other',
            'message' => 'required|string|max:3000',
            'website' => 'nullable|string|max:255',
        ]);

        // Block hate speech, threats, and severe profanity (English & Filipino) with per-field 422 errors
        $moderationErrors = $moderationService->validateFields([
            'name' => $validated['name'] ?? null,
            'subject' => $validated['subject'] ?? null,
            'message' => $validated['message'],
        ]);

        if (!empty($moderationErrors)) {
            throw ValidationException::withMessages($moderationErrors);
        }

        $feedback = Feedback::create([
            'name' => $validated['name'] ?? null,
            'email' => $validated['email'] ?? null,
            'subject' => $validated['subject'] ?? 'General Feedback',
            'message' => $validated['message'],
        ]);

        $feedbackService->notifyEligibleOfficers($feedback);

        if ($request->wantsJson() || $request->isJson() || $request->ajax() || $request->is('api/*')) {
            return response()->json([
                'success' => true,
                'message' => 'Thank you! Your feedback has been submitted successfully.',
                'feedback' => $feedback,
            ]);
        }

        return redirect()->route('public.feedback')
            ->with('success', 'Thank you! Your feedback has been submitted successfully.');
    }

    /**
     * JSON API endpoint for public publication officers / executive board.
     */
    public function apiOfficers(PublicationOfficerService $officerService): JsonResponse
    {
        $data = $officerService->getPublicOfficers();

        return response()->json([
            'status' => 'ok',
            'officers' => $data['officers'],
            'count' => $data['count'],
        ]);
    }

    public function apiMembers(PublicationOfficerService $officerService): JsonResponse
    {
        $data = $officerService->getPublicMembersDirectory();

        return response()->json([
            'status' => 'ok',
            'groups' => $data['groups'],
            'total' => $data['total'],
        ]);
    }

    public function apiTransparency(): JsonResponse
    {
        $records = Cache::remember('public_transparency_records', 600, function () {
            if (! \Illuminate\Support\Facades\Schema::hasTable('financial_records')
                || ! \Illuminate\Support\Facades\Schema::hasColumn('financial_records', 'school_year')) {
                return [];
            }

            return \App\Models\FinancialRecord::with('uploader.role')
                ->whereNotNull('school_year')
                ->orderByRaw("COALESCE(school_year, '') DESC")
                ->latest()
                ->get()
                ->filter(fn ($rec) => $rec->toTransparencyArray()['is_google_doc'])
                ->values()
                ->map(fn ($rec) => $rec->toTransparencyArray())
                ->all();
        });

        return response()->json([
            'status' => 'ok',
            'records' => $records,
        ]);
    }
}
