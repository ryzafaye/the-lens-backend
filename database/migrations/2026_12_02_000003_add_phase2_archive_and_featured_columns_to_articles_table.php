<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('articles')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            if (!Schema::hasColumn('articles', 'archived_at')) {
                $table->timestamp('archived_at')->nullable()->after('is_archived');
            }
            if (!Schema::hasColumn('articles', 'is_featured')) {
                $table->boolean('is_featured')->default(false)->after('archived_at');
            }
        });

        Schema::table('articles', function (Blueprint $table) {
            if (Schema::hasColumn('articles', 'is_featured') && !Schema::hasIndex('articles', 'idx_articles_is_featured')) {
                $table->index('is_featured', 'idx_articles_is_featured');
            }
            if (Schema::hasColumn('articles', 'archived_at') && !Schema::hasIndex('articles', 'idx_articles_archived_at')) {
                $table->index('archived_at', 'idx_articles_archived_at');
            }
        });

        // Ensure legacy officer-archived rows use canonical Published + is_archived=true
        DB::table('articles')
            ->whereRaw("LOWER(TRIM(status)) = 'archived'")
            ->update([
                'status' => 'Published',
                'is_archived' => true,
            ]);

        // Backfill archived_at for any existing archived rows
        DB::table('articles')
            ->where('is_archived', true)
            ->whereNull('archived_at')
            ->update([
                'archived_at' => DB::raw('COALESCE(updated_at, created_at)'),
                'is_featured' => false,
            ]);

        try {
            Cache::forget('public_home_data_api');
            Cache::forget('public_home_data_web');
        } catch (\Throwable $e) {
            // Safe to ignore during migration
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('articles')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            if (Schema::hasIndex('articles', 'idx_articles_is_featured')) {
                $table->dropIndex('idx_articles_is_featured');
            }
            if (Schema::hasIndex('articles', 'idx_articles_archived_at')) {
                $table->dropIndex('idx_articles_archived_at');
            }
            if (Schema::hasColumn('articles', 'is_featured')) {
                $table->dropColumn('is_featured');
            }
            if (Schema::hasColumn('articles', 'archived_at')) {
                $table->dropColumn('archived_at');
            }
        });
    }
};
