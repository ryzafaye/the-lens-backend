<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (Schema::hasTable('financial_records') && Schema::hasColumn('financial_records', 'file_size')) {
            Schema::table('financial_records', function (Blueprint $table) {
                $table->dropColumn('file_size');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('financial_records') && ! Schema::hasColumn('financial_records', 'file_size')) {
            Schema::table('financial_records', function (Blueprint $table) {
                $table->unsignedBigInteger('file_size')->nullable();
            });
        }
    }
};
