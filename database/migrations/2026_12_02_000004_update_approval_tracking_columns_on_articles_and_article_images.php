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
        if (Schema::hasTable('article_images')) {
            Schema::table('article_images', function (Blueprint $table) {
                if (!Schema::hasColumn('article_images', 'approved_by')) {
                    $table->foreignId('approved_by')
                        ->nullable()
                        ->after('uploader_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });

            $hasHead = Schema::hasColumn('article_images', 'head_approved_by');
            $hasEic = Schema::hasColumn('article_images', 'eic_approved_by');

            if ($hasHead && $hasEic) {
                DB::statement('UPDATE article_images SET approved_by = COALESCE(eic_approved_by, head_approved_by) WHERE approved_by IS NULL');
            } elseif ($hasEic) {
                DB::statement('UPDATE article_images SET approved_by = eic_approved_by WHERE approved_by IS NULL');
            } elseif ($hasHead) {
                DB::statement('UPDATE article_images SET approved_by = head_approved_by WHERE approved_by IS NULL');
            }

            $columnsToDrop = array_values(array_filter(
                ['head_approved_by', 'eic_approved_by'],
                fn (string $col) => Schema::hasColumn('article_images', $col)
            ));

            if (!empty($columnsToDrop)) {
                if (DB::getDriverName() === 'pgsql') {
                    foreach ($columnsToDrop as $col) {
                        $constraints = DB::select(
                            "SELECT tc.constraint_name
                             FROM information_schema.table_constraints AS tc
                             JOIN information_schema.key_column_usage AS kcu
                               ON tc.constraint_name = kcu.constraint_name
                              AND tc.table_schema = kcu.table_schema
                             WHERE tc.table_name = 'article_images'
                               AND tc.constraint_type = 'FOREIGN KEY'
                               AND kcu.column_name = ?",
                            [$col]
                        );

                        foreach ($constraints as $constraint) {
                            $name = str_replace('"', '""', (string) $constraint->constraint_name);
                            DB::statement("ALTER TABLE article_images DROP CONSTRAINT IF EXISTS \"{$name}\"");
                        }
                    }

                    Schema::table('article_images', function (Blueprint $table) use ($columnsToDrop) {
                        $table->dropColumn($columnsToDrop);
                    });
                } else {
                    Schema::table('article_images', function (Blueprint $table) use ($columnsToDrop) {
                        foreach ($columnsToDrop as $col) {
                            try {
                                $table->dropForeign([$col]);
                            } catch (\Throwable $e) {
                                // Ignore when constraint name is absent in SQLite
                            }
                        }
                        $table->dropColumn($columnsToDrop);
                    });
                }
            }
        }

        if (Schema::hasTable('articles') && !Schema::hasColumn('articles', 'approved_by')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->foreignId('approved_by')
                    ->nullable()
                    ->after('user_id')
                    ->constrained('users')
                    ->nullOnDelete();
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('articles') && Schema::hasColumn('articles', 'approved_by')) {
            Schema::table('articles', function (Blueprint $table) {
                try {
                    $table->dropForeign(['approved_by']);
                } catch (\Throwable $e) {
                    // Ignore missing constraint
                }
                $table->dropColumn('approved_by');
            });
        }

        if (Schema::hasTable('article_images')) {
            Schema::table('article_images', function (Blueprint $table) {
                if (!Schema::hasColumn('article_images', 'head_approved_by')) {
                    $table->foreignId('head_approved_by')
                        ->nullable()
                        ->after('uploader_id')
                        ->constrained('users')
                        ->nullOnDelete();
                }
                if (!Schema::hasColumn('article_images', 'eic_approved_by')) {
                    $table->foreignId('eic_approved_by')
                        ->nullable()
                        ->after('head_approved_by')
                        ->constrained('users')
                        ->nullOnDelete();
                }
            });

            if (Schema::hasColumn('article_images', 'approved_by')) {
                DB::statement('UPDATE article_images SET eic_approved_by = approved_by WHERE approved_by IS NOT NULL AND eic_approved_by IS NULL');

                Schema::table('article_images', function (Blueprint $table) {
                    try {
                        $table->dropForeign(['approved_by']);
                    } catch (\Throwable $e) {
                        // Ignore missing constraint
                    }
                    $table->dropColumn('approved_by');
                });
            }
        }
    }
};
