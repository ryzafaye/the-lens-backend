<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (!Schema::hasColumn('users', 'personal_email')) {
                $table->string('personal_email', 255)->nullable()->unique()->after('email');
            }
            if (!Schema::hasColumn('users', 'notification_email_preference')) {
                $table->string('notification_email_preference', 32)->default('pup_webmail')->after('personal_email');
            }
        });
    }

    public function down(): void
    {
        if (!Schema::hasTable('users')) {
            return;
        }

        Schema::table('users', function (Blueprint $table) {
            if (Schema::hasColumn('users', 'notification_email_preference')) {
                $table->dropColumn('notification_email_preference');
            }
            if (Schema::hasColumn('users', 'personal_email')) {
                $table->dropUnique(['personal_email']);
                $table->dropColumn('personal_email');
            }
        });
    }
};
