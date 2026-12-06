<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Index definitions aligned with the normalized schema.
     *
     * @return array<int, array{table: string, columns: array<int, string>, name: string}>
     */
    private function indexDefinitions(): array
    {
        return [
            [
                'table' => 'articles',
                'columns' => ['status', 'is_archived', 'deleted_at', 'published_at'],
                'name' => 'idx_articles_status_archived_deleted_pub',
            ],
            [
                'table' => 'articles',
                'columns' => ['category_id', 'status', 'is_archived', 'deleted_at'],
                'name' => 'idx_articles_cat_status_archived_deleted',
            ],
            [
                'table' => 'articles',
                'columns' => ['is_featured', 'status', 'is_archived'],
                'name' => 'idx_articles_featured_status_archived',
            ],
            [
                'table' => 'article_images',
                'columns' => ['article_id', 'is_cover'],
                'name' => 'idx_article_images_article_cover',
            ],
            [
                'table' => 'article_authors',
                'columns' => ['article_id'],
                'name' => 'idx_article_authors_article_id',
            ],
            [
                'table' => 'activity_logs',
                'columns' => ['created_at'],
                'name' => 'idx_activity_logs_created_at',
            ],
        ];
    }

    private function indexExists(string $table, string $indexName): bool
    {
        if (Schema::hasIndex($table, $indexName)) {
            return true;
        }

        if (DB::getDriverName() === 'pgsql') {
            return DB::table('pg_indexes')
                ->where('tablename', $table)
                ->where('indexname', $indexName)
                ->exists();
        }

        return false;
    }

    public function up(): void
    {
        foreach ($this->indexDefinitions() as $def) {
            $table = $def['table'];
            $columns = $def['columns'];
            $name = $def['name'];

            if (!Schema::hasTable($table) || !Schema::hasColumns($table, $columns)) {
                continue;
            }

            if ($this->indexExists($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($columns, $name) {
                $blueprint->index($columns, $name);
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexDefinitions()) as $def) {
            $table = $def['table'];
            $name = $def['name'];

            if (!Schema::hasTable($table) || !$this->indexExists($table, $name)) {
                continue;
            }

            Schema::table($table, function (Blueprint $blueprint) use ($name) {
                $blueprint->dropIndex($name);
            });
        }
    }
};
