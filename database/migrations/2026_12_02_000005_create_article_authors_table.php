<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (!Schema::hasTable('article_authors')) {
            Schema::create('article_authors', function (Blueprint $table) {
                $table->id();
                $table->foreignId('article_id')->constrained('articles')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->unsignedSmallInteger('position')->default(0);
                $table->timestamps();

                $table->unique(['article_id', 'user_id'], 'uniq_article_authors_article_user');
                $table->index('user_id', 'idx_article_authors_user');
            });
        }

        if (Schema::hasTable('articles') && !Schema::hasColumn('articles', 'created_by')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->foreignId('created_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }

        // Backfill existing article primary authors into article_authors safely
        if (Schema::hasTable('articles') && Schema::hasTable('article_authors')) {
            $now = now();
            $existingPairs = DB::table('article_authors')
                ->get(['article_id', 'user_id'])
                ->mapWithKeys(fn ($row) => [$row->article_id . ':' . $row->user_id => true])
                ->all();

            $rowsToInsert = [];
            DB::table('articles')
                ->whereNotNull('user_id')
                ->select(['id', 'user_id'])
                ->orderBy('id')
                ->chunk(200, function ($articles) use (&$rowsToInsert, $existingPairs, $now) {
                    foreach ($articles as $art) {
                        $key = $art->id . ':' . $art->user_id;
                        if (!isset($existingPairs[$key])) {
                            $rowsToInsert[] = [
                                'article_id' => $art->id,
                                'user_id' => $art->user_id,
                                'position' => 0,
                                'created_at' => $now,
                                'updated_at' => $now,
                            ];
                        }
                    }
                });

            foreach (array_chunk($rowsToInsert, 200) as $chunk) {
                DB::table('article_authors')->insert($chunk);
            }
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('articles') && Schema::hasColumn('articles', 'created_by')) {
            Schema::table('articles', function (Blueprint $table) {
                try {
                    $table->dropForeign(['created_by']);
                } catch (\Throwable $e) {
                    // Ignore missing constraint
                }
                $table->dropColumn('created_by');
            });
        }

        Schema::dropIfExists('article_authors');
    }
};
