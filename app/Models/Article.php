<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class Article extends Model
{
    use HasFactory, SoftDeletes;

    protected $fillable = [
        'user_id',
        'created_by',
        'approved_by',
        'title',
        'slug',
        'category_id',
        'excerpt',
        'content',
        'body_storage_path',
        'search_text',
        'status',
        'is_archived',
        'archived_at',
        'is_featured',
        'views',
        'likes',
        'shares',
        'favorites',
        'remarks',
        'published_at'
    ];

    protected $casts = [
        'published_at' => 'datetime',
        'archived_at' => 'datetime',
        'is_archived' => 'boolean',
        'is_featured' => 'boolean',
        'views' => 'integer',
        'likes' => 'integer',
        'shares' => 'integer',
        'favorites' => 'integer',
    ];

    /**
     * Request-level static cache to eliminate redundant database queries in getEndorserAttribute().
     */
    protected static array $endorserCache = [];

    /**
     * Checks if the incoming article body content is meaningfully modified
     * compared to the existing/original content (ignoring raw tags/whitespace).
     */
    public static function isBodyModified(?string $originalBody, ?string $newBody): bool
    {
        $cleanOrig = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $originalBody, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        $cleanNew = trim(preg_replace('/\s+/', ' ', strip_tags(html_entity_decode((string) $newBody, ENT_QUOTES | ENT_HTML5, 'UTF-8'))));
        return $cleanOrig !== $cleanNew;
    }

    /**
     * Converts stylized Unicode characters (Mathematical Alphanumeric, Letterlike,
     * Fullwidth Latin, Small Caps, Enclosed/Squared letters used by Facebook/Messenger
     * font generators) back to plain ASCII so articles always render in the site's system font.
     */
    public static function normalizeStylizedUnicode(?string $text): string
    {
        if ($text === null || $text === '') {
            return '';
        }

        static $charMap = [
            "\u{2102}" => 'C', "\u{210A}" => 'g', "\u{210B}" => 'H', "\u{210C}" => 'H', "\u{210D}" => 'H',
            "\u{210E}" => 'h', "\u{210F}" => 'h', "\u{2110}" => 'I', "\u{2111}" => 'I', "\u{2112}" => 'L',
            "\u{2113}" => 'l', "\u{2115}" => 'N', "\u{2119}" => 'P', "\u{211A}" => 'Q', "\u{211B}" => 'R',
            "\u{211C}" => 'R', "\u{211D}" => 'R', "\u{2124}" => 'Z', "\u{2128}" => 'Z', "\u{212C}" => 'B',
            "\u{212D}" => 'C', "\u{212F}" => 'e', "\u{2130}" => 'E', "\u{2131}" => 'F', "\u{2133}" => 'M',
            "\u{2134}" => 'o',
            // Popular Facebook / Messenger "Small Caps" generator characters
            "\u{1D00}" => 'a', "\u{0299}" => 'b', "\u{1D04}" => 'c', "\u{1D05}" => 'd', "\u{1D07}" => 'e',
            "\u{A730}" => 'f', "\u{0262}" => 'g', "\u{029C}" => 'h', "\u{026A}" => 'i', "\u{1D0A}" => 'j',
            "\u{1D0B}" => 'k', "\u{029F}" => 'l', "\u{1D0D}" => 'm', "\u{0274}" => 'n', "\u{1D0F}" => 'o',
            "\u{1D18}" => 'p', "\u{A7AF}" => 'q', "\u{0280}" => 'r', "\u{A731}" => 's', "\u{1D1B}" => 't',
            "\u{1D1C}" => 'u', "\u{1D20}" => 'v', "\u{1D21}" => 'w', "\u{028F}" => 'y', "\u{1D22}" => 'z',
            "\u{3000}" => ' ',
        ];

        // Fast-path: pure ASCII strings need no character-by-character scan
        if (!preg_match('/[^\x00-\x7F]/', $text)) {
            return $text;
        }

        $chars = preg_split('//u', $text, -1, PREG_SPLIT_NO_EMPTY);
        if (!is_array($chars)) {
            return $text;
        }

        $out = '';
        foreach ($chars as $ch) {
            if (isset($charMap[$ch])) {
                $out .= $charMap[$ch];
                continue;
            }
            $cp = mb_ord($ch, 'UTF-8');
            if ($cp >= 0x1D400 && $cp <= 0x1D6A3) {
                $offset = ($cp - 0x1D400) % 52;
                $out .= chr($offset < 26 ? 65 + $offset : 97 + ($offset - 26));
            } elseif ($cp >= 0x1D7CE && $cp <= 0x1D7FF) {
                $out .= chr(48 + (($cp - 0x1D7CE) % 10));
            } elseif ($cp >= 0xFF01 && $cp <= 0xFF5E) {
                $out .= chr($cp - 0xFEE0);
            } elseif ($cp >= 0x24B6 && $cp <= 0x24CF) {
                $out .= chr(65 + ($cp - 0x24B6));
            } elseif ($cp >= 0x24D0 && $cp <= 0x24E9) {
                $out .= chr(97 + ($cp - 0x24D0));
            } elseif ($cp >= 0x1F130 && $cp <= 0x1F149) {
                $out .= chr(65 + ($cp - 0x1F130));
            } elseif ($cp >= 0x1F150 && $cp <= 0x1F169) {
                $out .= chr(65 + ($cp - 0x1F150));
            } elseif ($cp >= 0x1F170 && $cp <= 0x1F189) {
                $out .= chr(65 + ($cp - 0x1F170));
            } else {
                $out .= $ch;
            }
        }

        return $out;
    }

    /**
     * Sanitizes article body content to store clean HTML with safe formatting,
     * preserving indentations and alignments (center, right, justify, left),
     * lists (<ul>, <ol>, <li>), headings (<h2>, <h3>, <h4>), blockquotes,
     * and safe inline styling without leaking raw code tags like <div>, <br>, <code>, <pre>,
     * or empty wrapper lines in the database.
     */
    public static function cleanArticleBodyText(?string $content): string
    {
        if ($content === null || trim($content) === '') {
            return '';
        }

        $text = static::normalizeStylizedUnicode($content);

        // 1. Strip dangerous tags, event handlers, and unsafe URL protocols
        $text = preg_replace('/<(script|style|iframe|object|embed|svg|math)\b[^>]*>[\s\S]*?<\/\1>/i', '', $text);
        $text = preg_replace('/<\/?(?:script|style|iframe|object|embed|svg|math)\b[^>]*>/i', '', $text);
        $text = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);
        $text = preg_replace('/\b(href|src)\s*=\s*(?:"\s*(?:javascript|vbscript|data):[^"]*"|\'\s*(?:javascript|vbscript|data):[^\']*\'|(?:javascript|vbscript|data):[^\s>]+)/i', '$1="#"', $text);

        // 2. Decode HTML entities (up to 3 passes if double-escaped tags like &lt;p&gt; exist)
        for ($i = 0; $i < 3; $i++) {
            if (!preg_match('/&amp;(?:lt|gt|quot|#0?39|amp);|&(?:lt|gt);/i', $text)) {
                break;
            }
            $decoded = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
            if ($decoded === $text) break;
            $text = $decoded;
        }

        // Re-strip dangerous tags/handlers/protocols after entity decoding to block encoded XSS payloads
        $text = preg_replace('/<(script|style|iframe|object|embed|svg|math)\b[^>]*>[\s\S]*?<\/\1>/i', '', $text);
        $text = preg_replace('/<\/?(?:script|style|iframe|object|embed|svg|math)\b[^>]*>/i', '', $text);
        $text = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);
        $text = preg_replace('/\b(href|src)\s*=\s*(?:"\s*(?:javascript|vbscript|data):[^"]*"|\'\s*(?:javascript|vbscript|data):[^\']*\'|(?:javascript|vbscript|data):[^\s>]+)/i', '$1="#"', $text);

        // Replace non-breaking spaces
        $text = str_replace(["&nbsp;", "\u{00A0}"], ' ', $text);

        // Replace Google Docs weight-normal bold wrapper & MS Office conditional comments
        $text = preg_replace('/<!--\[if[^\]]*\]>[\s\S]*?<!\[endif\]-->/i', '', $text);
        $text = preg_replace('/<!--[\s\S]*?-->/', '', $text);
        $text = preg_replace('/<b\b[^>]*font-weight\s*:\s*normal[^>]*>(.*?)<\/b>/is', '$1', $text);
        $text = preg_replace('/<b\b[^>]*docs-internal-guid[^>]*>(.*?)<\/b>/is', '$1', $text);

        // 3. Preserve internal blank paragraph lines as double-newline separators
        $text = preg_replace('/<(?:div|p)[^>]*>\s*(?:<br\s*\/?>|\s)*<\/(?:div|p)>/i', "\n\n", $text);
        $text = preg_replace('/<div[^>]*><br\s*\/?>/i', "\n\n", $text);

        // 4. Normalize align="center|right|justify|left" attributes to style="text-align: ..."
        $text = preg_replace_callback('/\\balign\\s*=\\s*(["\']?)(center|right|justify|left)\\1/i', function ($m) {
            return 'style="text-align: ' . strtolower($m[2]) . ';"';
        }, $text);

        // 5. Sanitize style attributes (matched quotes so nested single quotes in font names never split)
        $text = preg_replace_callback('/\\bstyle\\s*=\\s*(["\'])((?:(?!\\1)[\\s\\S])*)\\1/i', function ($m) {
            $rawStyle = $m[2];
            $kept = [];
            if (preg_match('/text-align\\s*:\\s*(center|right|justify|left)/i', $rawStyle, $match)) {
                $kept[] = 'text-align: ' . strtolower($match[1]) . ';';
            }
            if (preg_match('/(?:margin-left|padding-left)\s*:\s*([0-9.]+(?:px|em|rem|%))/i', $rawStyle, $match)) {
                $kept[] = 'margin-left: ' . strtolower($match[1]) . ';';
            }
            if (preg_match('/list-style-type\s*:\s*(disc|circle|square|decimal|lower-alpha|upper-alpha|lower-roman|upper-roman)/i', $rawStyle, $match)) {
                $kept[] = 'list-style-type: ' . strtolower($match[1]) . ';';
            }
            return !empty($kept) ? 'style="' . implode(' ', $kept) . '"' : '';
        }, $text);

        // Strip external MS Word / Google Docs HTML attributes (class, id, dir, lang, face, size, color, bgcolor, data-*)
        $text = preg_replace('/\s+(?:class|id|dir|lang|face|size|color|bgcolor|valign|border|data-[\w-]+)\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);
        $text = preg_replace('/<(\w+)\s+>/', '<$1>', $text);

        // 6. Convert any <div> wrapper to semantic <p>
        $text = preg_replace_callback('/<div(\s+[^>]*)?>(.*?)<\/div>/is', function ($m) {
            $attrs = trim($m[1] ?? '');
            $inner = trim($m[2] ?? '');
            if ($inner === '' || preg_match('/^(?:<br\s*\/?>|\s*)+$/i', $inner)) {
                return '';
            }
            return '<p' . ($attrs ? ' ' . $attrs : '') . '>' . $inner . '</p>';
        }, $text);

        // 7. Strip stray/residual <div>, <br>, <code>, <pre> tags and any code tags completely
        $text = preg_replace('/<\/?(?:div|br|code|pre)\b[^>]*>/i', '', $text);
        $text = preg_replace('/&lt;\/?(?:div|br|code|pre)\b[^&gt;]*&gt;/i', '', $text);

        // 8. Strip all tags EXCEPT semantic rich text formatting tags (NO <div>, NO <br>, NO <code>, NO <pre>)
        $allowedTags = '<p><ul><ol><li><h2><h3><h4><blockquote><strong><b><em><i><u><s><strike><del><sub><sup><a><hr>';
        $text = strip_tags($text, $allowedTags);

        // Final XSS defense pass on surviving tags: strip any remaining on* handlers or unsafe href protocols
        $text = preg_replace('/\s+on[a-z]+\s*=\s*(?:"[^"]*"|\'[^\']*\'|[^\s>]+)/i', '', $text);
        $text = preg_replace_callback('/\bhref\s*=\s*(["\'])(.*?)\1/i', function ($m) {
            $rawHref = html_entity_decode(trim($m[2]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
            $normalized = preg_replace('/[\x00-\x20]+/', '', $rawHref);
            if (preg_match('/^(?:https?:\/\/|mailto:|\/|#)/i', (string) $normalized)) {
                return 'href=' . $m[1] . $m[2] . $m[1];
            }
            return 'href="#"';
        }, $text);

        // 9. Remove any empty tags that might have resulted (preserving <li> with nested lists)
        $text = preg_replace('/<(?:p|h[1-6]|blockquote)[^>]*>\s*<\/(?:p|h[1-6]|blockquote)>/i', '', $text);
        $text = preg_replace('/<li[^>]*>\s*<\/li>/i', '', $text);

        // 10. Clean empty paragraphs at edges
        $text = preg_replace('/^(?:\s*<p[^>]*>\s*<\/p>)+/i', '', $text);
        $text = preg_replace('/(?:\s*<p[^>]*>\s*<\/p>)+$/i', '', $text);

        // Normalize carriage returns and collapse excessive consecutive blank lines
        $text = str_replace(["\r\n", "\r"], "\n", $text);
        $text = preg_replace('/\n{3,}/', "\n\n", $text);

        return trim($text);
    }

    /**
     * Mutator to ensure article title never retains stylized Facebook/Messenger Unicode fonts.
     */
    public function setTitleAttribute($value): void
    {
        $normalized = static::normalizeStylizedUnicode(is_string($value) ? $value : (string) $value);
        $this->attributes['title'] = trim((string) preg_replace('/[\r\n]+/', ' ', $normalized));
    }

    /**
     * Mutator to ensure article body content is always saved with sanitized, safe rich content in the database.
     * Preserves NULL so migrated/S3-backed articles do not store empty strings in PostgreSQL.
     */
    public function setContentAttribute($value): void
    {
        if ($value === null) {
            $this->attributes['content'] = null;
            return;
        }
        $this->attributes['content'] = static::cleanArticleBodyText(is_string($value) ? $value : (string) $value);
    }

    /**
     * Mutator to ensure article excerpt is clean text in the database.
     */
    public function setExcerptAttribute($value): void
    {
        $this->attributes['excerpt'] = static::cleanArticleBodyText(is_string($value) ? $value : (string)$value);
    }

    protected static function booted(): void
    {
        static::saving(function (Article $article) {
            if (empty($article->slug) && !empty($article->title)) {
                $baseSlug = \Illuminate\Support\Str::slug($article->title) ?: 'article';
                $slug = $baseSlug;
                $count = 1;
                while (static::where('slug', $slug)->where('id', '!=', $article->id)->exists()) {
                    $slug = "{$baseSlug}-{$count}";
                    $count++;
                }
                $article->slug = $slug;
            }
        });

        static::saved(function (Article $article) {
            static::clearArticleCaches($article);
        });

        static::deleted(function (Article $article) {
            static::clearArticleCaches($article);
        });

        static::forceDeleted(function (Article $article) {
            app(\App\Services\ArticleBodyStorageService::class)->deleteBody($article);
        });
    }

    /**
     * Track dynamic cache keys (category pages, archive pages, article pages, activity logs)
     * so file/database cache stores can forget every exact key cleanly on mutation.
     */
    public static function rememberRegisteredCache(string $registryKey, string $cacheKey, int $ttlSeconds, callable $callback): mixed
    {
        if (Cache::has($cacheKey)) {
            return Cache::get($cacheKey);
        }

        $value = $callback();
        if ($value !== null) {
            Cache::put($cacheKey, $value, $ttlSeconds);
            try {
                $registered = Cache::get($registryKey, []);
                if (!is_array($registered)) {
                    $registered = [];
                }
                if (!in_array($cacheKey, $registered, true)) {
                    $registered[] = $cacheKey;
                    if (count($registered) > 200) {
                        $registered = array_slice($registered, -200);
                    }
                    Cache::put($registryKey, $registered, 86400);
                }
            } catch (\Throwable $e) {}
        }

        return $value;
    }

    public static function forgetRegisteredCacheKeys(string $registryKey): void
    {
        try {
            $registered = Cache::get($registryKey, []);
            if (is_array($registered)) {
                foreach ($registered as $key) {
                    if (is_string($key) && $key !== '') {
                        Cache::forget($key);
                    }
                }
            }
            Cache::forget($registryKey);
        } catch (\Throwable $e) {}
    }

    /**
     * Automatically invalidates relevant cache keys whenever articles are created, updated, or deleted.
     */
    public static function clearArticleCaches(?Article $article = null): void
    {
        try {
            Cache::forget('public:home');
            Cache::forget('public_home_data_web');
            Cache::forget('public_home_data_api');
            Cache::forget('public_categories_all');
            Cache::forget('all_categories');
            Cache::forget('all_categories_map_id_name');
            Cache::forget('officer:dashboard');
            Cache::put('article_workflow_cache_v', ((int) Cache::get('article_workflow_cache_v', 1)) + 1, 86400);
            Cache::put('public_articles_cache_v', ((int) Cache::get('public_articles_cache_v', 1)) + 1, 86400);

            static::forgetRegisteredCacheKeys('cache_registry:public_category');
            static::forgetRegisteredCacheKeys('cache_registry:public_archive');
            static::forgetRegisteredCacheKeys('cache_registry:officer_activity_logs');
            static::forgetRegisteredCacheKeys('cache_registry:officer_write_drafts');

            if ($article) {
                if ($article->slug) {
                    Cache::forget("public_article_{$article->slug}");
                    Cache::forget("public:article:{$article->slug}");
                }
                if ($article->id) {
                    Cache::forget("public_article_{$article->id}");
                    Cache::forget("public:article:{$article->id}");
                }
                if ($article->user_id) {
                    Cache::forget("writer_manage_articles_{$article->user_id}");
                    Cache::forget("officer:write-article:drafts:{$article->user_id}");
                }
                if ($article->created_by) {
                    Cache::forget("officer:write-article:drafts:{$article->created_by}");
                }
                if ($article->category_id) {
                    Cache::forget("public_category_articles_{$article->category_id}");
                }
            } else {
                static::forgetRegisteredCacheKeys('cache_registry:public_article');
            }
        } catch (\Throwable $e) {}
    }

    /**
     * Formats Cloudinary URLs with auto-format, auto-quality, and thumbnail sizing.
     */
    public static function optimizeCloudinaryUrl(?string $url, string $transformation = 'w_800,c_limit,f_auto,q_auto'): ?string
    {
        if (!$url || !str_contains($url, 'res.cloudinary.com') || !str_contains($url, '/upload/')) {
            return $url;
        }
        if (str_contains($url, 'f_auto') || str_contains($url, 'q_auto')) {
            return $url;
        }
        return str_replace('/upload/', '/upload/' . $transformation . '/', $url);
    }

    protected $appends = ['date', 'endorser', 'cover_url', 'cover_artist'];

    public function getCoverUrlAttribute(): ?string
    {
        $url = $this->coverImage?->file_url;
        if (!$url) {
            return null;
        }
        return static::optimizeCloudinaryUrl($url, 'w_800,c_limit,f_auto,q_auto');
    }

    public function getCoverArtistAttribute(): ?string
    {
        return $this->coverImage?->artist_name;
    }

    public function getDateAttribute()
    {
        return $this->created_at ? $this->created_at->format('M d, Y') : '';
    }

    public function getEndorserAttribute()
    {
        $categoryName = $this->category->name ?? '';
        if (empty($categoryName) && $this->category_id) {
            if ($this->relationLoaded('category')) {
                $categoryName = $this->category?->name ?? '';
            } else {
                $cachedCategories = Cache::remember('all_categories', 86400, fn() => Category::all());
                $categoryName = $cachedCategories->firstWhere('id', $this->category_id)?->name ?? '';
            }
        }

        // Strictly determine Section Head based on the submitted article's category
        try {
            $headRole = null;
            if (stripos($categoryName, 'News') !== false) {
                $headRole = 'News Head';
            } elseif (stripos($categoryName, 'Liter') !== false) {
                $headRole = 'Literary Head';
            } elseif (stripos($categoryName, 'Feature') !== false) {
                $headRole = 'Feature Head';
            } elseif (stripos($categoryName, 'Sci') !== false || stripos($categoryName, 'Tech') !== false) {
                $headRole = 'Science and Technology Head';
            } elseif (stripos($categoryName, 'Opinion') !== false) {
                $headRole = 'Associate Editor-in-Chief';
            }

            if ($headRole) {
                if (array_key_exists($headRole, static::$endorserCache)) {
                    return static::$endorserCache[$headRole];
                }

                $headUserQuery = User::whereHas('role', fn($q) => $q->where('role_name', $headRole));
                if (stripos($categoryName, 'Opinion') !== false) {
                    $headUserQuery->where('full_name', 'not like', '%Fax%');
                }
                $headUser = $headUserQuery->first();
                if ($headUser) {
                    $parts = preg_split('/\s+/', trim($headUser->full_name));
                    $last = array_pop($parts);
                    $prev = end($parts);
                    $lastName = ($prev && in_array(strtolower($prev), ['de', 'dela', 'del', 'delos', 'san'])) ? ($prev . ' ' . $last) : $last;
                    $headLabel = (stripos($headRole, 'Science') !== false) ? '(SciTech Head)' : ((stripos($headRole, 'Opinion') !== false || stripos($headRole, 'Editor') !== false) ? '(Opinion Head)' : "({$headRole})");
                    $val = "{$lastName} {$headLabel}";
                    static::$endorserCache[$headRole] = $val;
                    return $val;
                }
            }
        } catch (\Throwable $e) {
            // DB fallback
        }

        // Category Head Title Fallback
        $fallbackMap = [
            'news' => 'News Head',
            'literature' => 'Literary Head',
            'literary' => 'Literary Head',
            'feature' => 'Feature Head',
            'features' => 'Feature Head',
            'science' => 'SciTech Head',
            'scitech' => 'SciTech Head',
            'opinion' => 'Opinion Head',
            'opinions' => 'Opinion Head',
        ];

        $lowerCat = strtolower($categoryName);
        foreach ($fallbackMap as $key => $val) {
            if (str_contains($lowerCat, $key)) {
                return $val;
            }
        }

        // Fallback: check remarks if category could not be resolved
        if (!empty($this->remarks)) {
            if (preg_match('/(?:Endorsed to EIC by|Approved by(?: Section Head)?:?)\s*([^\r\n]+)/i', $this->remarks, $matches)) {
                $matched = trim($matches[1]);
                if (!empty($matched)) {
                    return $matched;
                }
            }
        }

        return 'Section Head';
    }

    public function getEndorsedByAttribute()
    {
        return $this->endorser;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function authors(): BelongsToMany
    {
        return $this->belongsToMany(User::class, 'article_authors')
            ->orderBy('article_authors.id')
            ->withTimestamps();
    }

    /**
     * Synchronize ordered author IDs on article_authors and keep primary user_id aligned.
     * Relies on article_authors.id insertion order when updating author order.
     *
     * @param array<int|string> $authorIds
     */
    public function syncAuthors(array $authorIds): void
    {
        $cleanIds = collect($authorIds)
            ->map(fn ($id) => (int) $id)
            ->filter(fn ($id) => $id > 0)
            ->unique()
            ->values();

        if ($cleanIds->isEmpty() && $this->user_id) {
            $cleanIds = collect([(int) $this->user_id]);
        }

        if ($cleanIds->isEmpty()) {
            return;
        }

        $primaryId = $cleanIds->first();
        if ((int) $this->user_id !== $primaryId) {
            $this->user_id = $primaryId;
            $this->save();
        }

        $targetIds = $cleanIds->all();
        $currentIds = $this->authors()
            ->pluck('users.id')
            ->map(fn ($id) => (int) $id)
            ->values()
            ->all();

        if ($currentIds !== $targetIds) {
            $this->authors()->detach();
            foreach ($targetIds as $id) {
                $this->authors()->attach($id);
            }
            $this->unsetRelation('authors');
        }
    }

    /**
     * Resolve ordered authors collection falling back to primary user.
     */
    public function resolvedAuthors(): Collection
    {
        $authors = $this->relationLoaded('authors') ? $this->authors : collect();
        if ($authors->isNotEmpty()) {
            return $authors->values();
        }
        return $this->user ? collect([$this->user]) : collect();
    }

    /**
     * Format author names into a clean human-readable byline string.
     */
    public function formatAuthorsByline(?string $fallback = 'The Lens Member'): ?string
    {
        $names = $this->resolvedAuthors()
            ->pluck('full_name')
            ->filter(fn ($n) => !empty($n))
            ->values();

        if ($names->isEmpty()) {
            return $fallback;
        }
        if ($names->count() === 1) {
            return $names->first();
        }
        if ($names->count() === 2) {
            return $names->get(0) . ' & ' . $names->get(1);
        }

        $last = $names->pop();
        return $names->implode(', ') . ', & ' . $last;
    }

    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    public function category()
    {
        return $this->belongsTo(Category::class);
    }

    public function images(): HasMany
    {
        return $this->hasMany(ArticleImage::class);
    }

    public function coverImage(): HasOne
    {
        return $this->hasOne(ArticleImage::class)->where('is_cover', true);
    }

    /**
     * Cutoff timestamp at which published articles automatically move into archives (3 years).
     */
    public static function archiveCutoff(): \Illuminate\Support\Carbon
    {
        return now()->subYears(3);
    }

    /**
     * Whether an article is archived (manually by officers or published >= 3 years ago).
     */
    public function isEffectivelyArchived(): bool
    {
        if ($this->is_archived || strtolower((string) $this->status) === 'archived') {
            return true;
        }

        if (strtolower((string) $this->status) === 'published') {
            $publishedAnchor = $this->published_at ?? $this->created_at;
            if ($publishedAnchor && $publishedAnchor->lte(static::archiveCutoff())) {
                return true;
            }
        }

        return false;
    }

    /**
     * Scope to active public articles (published, not archived by officers, and under 3 years old).
     */
    public function scopePublicActive($query)
    {
        $cutoff = static::archiveCutoff();

        return $query
            ->whereRaw('LOWER(status) = ?', ['published'])
            ->where('is_archived', false)
            ->where(function ($q) use ($cutoff) {
                $q->where('published_at', '>', $cutoff)
                  ->orWhere(function ($fallback) use ($cutoff) {
                      $fallback->whereNull('published_at')
                               ->where('created_at', '>', $cutoff);
                  });
            });
    }

    /**
     * Scope to archived public articles (published/legacy-archived with is_archived=true OR published 3+ years ago).
     */
    public function scopePublicArchived($query)
    {
        $cutoff = static::archiveCutoff();

        return $query->where(function ($q) use ($cutoff) {
            $q->whereRaw('LOWER(status) = ?', ['archived'])
              ->orWhere(function ($pubArchived) {
                  $pubArchived->whereRaw('LOWER(status) = ?', ['published'])
                              ->where('is_archived', true);
              })
              ->orWhere(function ($aged) use ($cutoff) {
                  $aged->whereRaw('LOWER(status) = ?', ['published'])
                       ->where(function ($dates) use ($cutoff) {
                           $dates->where('published_at', '<=', $cutoff)
                                 ->orWhere(function ($fallback) use ($cutoff) {
                                     $fallback->whereNull('published_at')
                                              ->where('created_at', '<=', $cutoff);
                                 });
                       });
              });
        });
    }

    /**
     * Scope to any publicly readable article (active published or archived).
     */
    public function scopePublicReadable($query)
    {
        return $query->whereRaw('LOWER(status) IN (?, ?)', ['published', 'archived']);
    }
}
