<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('articles')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            if (!Schema::hasIndex('articles', 'idx_articles_deleted_at')) {
                $table->index('deleted_at', 'idx_articles_deleted_at');
            }
            if (!Schema::hasIndex('articles', 'idx_articles_published_at')) {
                $table->index('published_at', 'idx_articles_published_at');
            }
            if (!Schema::hasIndex('articles', 'idx_articles_is_archived')) {
                $table->index('is_archived', 'idx_articles_is_archived');
            }
            if (!Schema::hasIndex('articles', 'idx_articles_status_archived_deleted')) {
                $table->index(['status', 'is_archived', 'deleted_at'], 'idx_articles_status_archived_deleted');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('articles')) {
            return;
        }

        Schema::table('articles', function (Blueprint $table) {
            if (Schema::hasIndex('articles', 'idx_articles_status_archived_deleted')) {
                $table->dropIndex('idx_articles_status_archived_deleted');
            }
            if (Schema::hasIndex('articles', 'idx_articles_is_archived')) {
                $table->dropIndex('idx_articles_is_archived');
            }
            if (Schema::hasIndex('articles', 'idx_articles_published_at')) {
                $table->dropIndex('idx_articles_published_at');
            }
            if (Schema::hasIndex('articles', 'idx_articles_deleted_at')) {
                $table->dropIndex('idx_articles_deleted_at');
            }
        });
    }
};
