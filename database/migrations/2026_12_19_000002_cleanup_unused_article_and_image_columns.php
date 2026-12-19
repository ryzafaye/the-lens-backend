<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        // 1. Drop legacy unused articles.cover_image column
        if (Schema::hasTable('articles') && Schema::hasColumn('articles', 'cover_image')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->dropColumn('cover_image');
            });
        }

        if (!Schema::hasTable('article_images')) {
            return;
        }

        // 2. Drop index on article_images.status before dropping redundant columns (required on SQLite)
        if (Schema::hasColumn('article_images', 'status')) {
            try {
                Schema::table('article_images', function (Blueprint $table) {
                    $table->dropIndex('idx_article_images_status');
                });
            } catch (\Throwable) {
                // Index may not exist in all environments
            }
        }

        Schema::table('article_images', function (Blueprint $table) {
            $toDrop = [];
            if (Schema::hasColumn('article_images', 'status')) {
                $toDrop[] = 'status';
            }
            if (Schema::hasColumn('article_images', 'remarks')) {
                $toDrop[] = 'remarks';
            }
            if (!empty($toDrop)) {
                $table->dropColumn($toDrop);
            }
        });

        // 3. Rename article_images.image_type -> file_type and backfill actual file extensions (jpg, png, webp, etc.)
        if (Schema::hasColumn('article_images', 'image_type') && !Schema::hasColumn('article_images', 'file_type')) {
            Schema::table('article_images', function (Blueprint $table) {
                $table->renameColumn('image_type', 'file_type');
            });
        }

        if (Schema::hasColumn('article_images', 'file_type')) {
            $rows = DB::table('article_images')->select(['id', 'file_url', 'file_type'])->get();
            foreach ($rows as $row) {
                $current = strtolower(trim((string) ($row->file_type ?? '')));
                if (in_array($current, ['jpg', 'png', 'webp', 'gif', 'svg'], true)) {
                    continue;
                }

                $path = parse_url((string) ($row->file_url ?? ''), PHP_URL_PATH);
                $ext = is_string($path) ? strtolower(pathinfo($path, PATHINFO_EXTENSION)) : '';
                if ($ext === 'jpeg') {
                    $ext = 'jpg';
                }
                if (!in_array($ext, ['jpg', 'png', 'webp', 'gif', 'svg'], true)) {
                    $ext = 'jpg';
                }

                DB::table('article_images')
                    ->where('id', $row->id)
                    ->update(['file_type' => $ext]);
            }
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('articles') && !Schema::hasColumn('articles', 'cover_image')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->string('cover_image')->nullable();
            });
        }

        if (!Schema::hasTable('article_images')) {
            return;
        }

        if (Schema::hasColumn('article_images', 'file_type') && !Schema::hasColumn('article_images', 'image_type')) {
            Schema::table('article_images', function (Blueprint $table) {
                $table->renameColumn('file_type', 'image_type');
            });
        }

        Schema::table('article_images', function (Blueprint $table) {
            if (!Schema::hasColumn('article_images', 'status')) {
                $table->string('status')->default('approved');
                $table->index('status', 'idx_article_images_status');
            }
            if (!Schema::hasColumn('article_images', 'remarks')) {
                $table->text('remarks')->nullable();
            }
        });
    }
};
