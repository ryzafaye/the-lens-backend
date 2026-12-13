<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('article_images') && !Schema::hasColumn('article_images', 'credit')) {
            Schema::table('article_images', function (Blueprint $table) {
                $table->string('credit', 255)->nullable()->after('title');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('article_images') && Schema::hasColumn('article_images', 'credit')) {
            Schema::table('article_images', function (Blueprint $table) {
                $table->dropColumn('credit');
            });
        }
    }
};
