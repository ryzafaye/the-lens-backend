<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('activity_logs')) {
            return;
        }

        Schema::table('activity_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('activity_logs', 'subject_type')) {
                $table->string('subject_type', 100)->nullable()->after('action');
            }
            if (!Schema::hasColumn('activity_logs', 'subject_id')) {
                $table->unsignedBigInteger('subject_id')->nullable()->after('subject_type');
            }
            if (!Schema::hasColumn('activity_logs', 'subject_name')) {
                $table->string('subject_name', 255)->nullable()->after('subject_id');
            }
            if (!Schema::hasColumn('activity_logs', 'remarks')) {
                $table->text('remarks')->nullable()->after('subject_name');
            }
        });

        // Backfill legacy rows before dropping entity_* columns
        if (Schema::hasColumn('activity_logs', 'entity_type')) {
            DB::statement("UPDATE activity_logs SET subject_type = COALESCE(NULLIF(subject_type, ''), entity_type, 'Article')");
        } else {
            DB::statement("UPDATE activity_logs SET subject_type = COALESCE(NULLIF(subject_type, ''), 'Article')");
        }

        if (Schema::hasColumn('activity_logs', 'entity_id')) {
            DB::statement('UPDATE activity_logs SET subject_id = COALESCE(subject_id, entity_id)');
        }

        // Drop legacy index on (entity_type, entity_id) if present
        try {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->dropIndex(['entity_type', 'entity_id']);
            });
        } catch (\Throwable $e) {
            // Index may already be absent
        }

        $columnsToDrop = array_values(array_filter(
            ['entity_type', 'entity_id', 'updated_at', 'causer_name', 'causer_role'],
            fn (string $col) => Schema::hasColumn('activity_logs', $col)
        ));

        if (!empty($columnsToDrop)) {
            Schema::table('activity_logs', function (Blueprint $table) use ($columnsToDrop) {
                $table->dropColumn($columnsToDrop);
            });
        }

        try {
            Schema::table('activity_logs', function (Blueprint $table) {
                $table->index(['subject_type', 'subject_id']);
            });
        } catch (\Throwable $e) {
            // Index may already exist
        }
    }

    public function down(): void
    {
        if (!Schema::hasTable('activity_logs')) {
            return;
        }

        Schema::table('activity_logs', function (Blueprint $table) {
            if (!Schema::hasColumn('activity_logs', 'entity_type')) {
                $table->string('entity_type', 100)->nullable();
            }
            if (!Schema::hasColumn('activity_logs', 'entity_id')) {
                $table->unsignedBigInteger('entity_id')->nullable();
            }
            if (!Schema::hasColumn('activity_logs', 'updated_at')) {
                $table->timestamp('updated_at')->nullable();
            }
        });
    }
};
