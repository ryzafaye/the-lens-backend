<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        if (Schema::hasTable('article_authors') && Schema::hasColumn('article_authors', 'position')) {
            Schema::table('article_authors', function (Blueprint $table) {
                $table->dropColumn('position');
            });
        }
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        if (Schema::hasTable('article_authors') && !Schema::hasColumn('article_authors', 'position')) {
            Schema::table('article_authors', function (Blueprint $table) {
                $table->unsignedSmallInteger('position')->default(0);
            });
        }
    }
};
