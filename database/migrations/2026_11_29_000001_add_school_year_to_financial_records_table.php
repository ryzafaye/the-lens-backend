<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('financial_records')) {
            return;
        }

        if (! Schema::hasColumn('financial_records', 'school_year')) {
            Schema::table('financial_records', function (Blueprint $table) {
                $table->string('school_year', 20)->nullable()->unique()->after('title');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('financial_records') && Schema::hasColumn('financial_records', 'school_year')) {
            Schema::table('financial_records', function (Blueprint $table) {
                $table->dropUnique(['school_year']);
                $table->dropColumn('school_year');
            });
        }
    }
};
