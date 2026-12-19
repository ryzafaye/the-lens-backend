<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            if (!Schema::hasColumn('articles', 'body_storage_path')) {
                $table->string('body_storage_path')->nullable()->after('content');
            }
            if (!Schema::hasColumn('articles', 'search_text')) {
                $table->longText('search_text')->nullable()->after('body_storage_path');
            }
        });

        // Ensure the legacy content column is nullable so new/migrated rows do not store large HTML payloads in PostgreSQL.
        if (Schema::hasColumn('articles', 'content')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->longText('content')->nullable()->change();
            });
        }
    }

    public function down(): void
    {
        Schema::table('articles', function (Blueprint $table) {
            $toDrop = [];
            if (Schema::hasColumn('articles', 'body_storage_path')) {
                $toDrop[] = 'body_storage_path';
            }
            if (Schema::hasColumn('articles', 'search_text')) {
                $toDrop[] = 'search_text';
            }
            if (!empty($toDrop)) {
                $table->dropColumn($toDrop);
            }
        });
    }
};
