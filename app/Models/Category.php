<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;

class Category extends Model
{
    protected $fillable = [
        'name',
        'slug',
        'description',
    ];

    protected static function booted(): void
    {
        static::saved(function () {
            static::clearCategoryCaches();
        });

        static::deleted(function () {
            static::clearCategoryCaches();
        });
    }

    public static function clearCategoryCaches(): void
    {
        try {
            Cache::forget('public:home');
            Cache::forget('public_home_data_web');
            Cache::forget('public_home_data_api');
            Cache::forget('public_categories_all');
            Cache::forget('all_categories');
            Cache::forget('all_categories_map_id_name');
            Cache::forget('officer:write-article:meta');
            Cache::forget('officer:dashboard');
            Article::forgetRegisteredCacheKeys('cache_registry:public_category');
            Article::forgetRegisteredCacheKeys('cache_registry:public_archive');
        } catch (\Throwable $e) {}
    }

    public static function resolveForSectionHeadRole(?string $roleName): ?self
    {
        $roleName = trim((string) $roleName);
        if ($roleName === '' || (stripos($roleName, 'head') === false && stripos($roleName, 'editor') === false)) {
            return null;
        }

        // Documentary/Podcast, Photojournalist, Cartoonist, EIC, and M&PC roles are not category section heads
        if (
            stripos($roleName, 'editor-in-chief') !== false
            || stripos($roleName, 'documentary') !== false
            || stripos($roleName, 'podcast') !== false
            || stripos($roleName, 'photojournalist') !== false
            || stripos($roleName, 'cartoonist') !== false
            || stripos($roleName, 'communications') !== false
            || stripos($roleName, 'm&pc') !== false
        ) {
            return null;
        }

        $cachedCategories = Cache::remember('all_categories', 86400, fn() => self::all());

        if (stripos($roleName, 'News') !== false) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'News') !== false);
        }
        if (stripos($roleName, 'Literary') !== false || stripos($roleName, 'Literature') !== false) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Liter') !== false);
        }
        if (stripos($roleName, 'Feature') !== false) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Feature') !== false);
        }
        if (stripos($roleName, 'Science') !== false || stripos($roleName, 'SciTech') !== false) {
            return $cachedCategories->first(fn($c) => stripos($c->name, 'Science') !== false);
        }

        return null;
    }

    public function articles()
    {
        return $this->hasMany(Article::class);
    }

    public function __toString()
    {
        return $this->name ?? '';
    }
}
