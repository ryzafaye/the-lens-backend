<?php

declare(strict_types=1);

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const OFFICIAL_ROLES = [
        'President',
        'Executive Vice President',
        'Secretary',
        'Associate Secretary',
        'Treasurer',
        'Auditor',
        'Public Relations Officer',
        'Editor-in-Chief',
        'Associate Editor-in-Chief',
        'News Head',
        'Literary Head',
        'Feature Head',
        'Science and Technology Head',
        'Documentary and Podcast Head',
        'Media and Public Communications Head',
        'Associate Media and Public Communications Head',
        'Photojournalist Head',
        'Cartoonist Head',
        'Staffer',
    ];

    public function up(): void
    {
        // 1. Defensively drop any PostgreSQL CHECK constraints on roles.role_name, users.account_status, or articles.status
        if (DB::getDriverName() === 'pgsql') {
            $constraints = DB::select("
                SELECT conname, relname
                FROM pg_constraint c
                JOIN pg_class t ON c.conrelid = t.oid
                WHERE c.contype = 'c'
                  AND t.relname IN ('roles', 'users', 'articles')
            ");

            foreach ($constraints as $constraint) {
                $table = $constraint->relname;
                $name = str_replace('"', '""', (string) $constraint->conname);
                DB::statement("ALTER TABLE \"{$table}\" DROP CONSTRAINT IF EXISTS \"{$name}\"");
            }
        }

        // 2. Non-destructive soft deletes column on articles for the unified Trash tab
        if (Schema::hasTable('articles') && !Schema::hasColumn('articles', 'deleted_at')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->softDeletes();
            });
        }

        // 3. Ensure all 19 official roles exist (18 Officer roles + 1 Staffer role)
        $now = now();
        foreach (self::OFFICIAL_ROLES as $roleName) {
            $exists = DB::table('roles')->whereRaw('LOWER(role_name) = ?', [strtolower($roleName)])->first();
            if (!$exists) {
                DB::table('roles')->insert([
                    'role_name' => $roleName,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);
            } elseif ($exists->role_name !== $roleName) {
                DB::table('roles')->where('id', $exists->id)->update([
                    'role_name' => $roleName,
                    'updated_at' => $now,
                ]);
            }
        }

        // 4. Safely reassign legacy role users without dropping or wiping any user/article data
        $evpRoleId = DB::table('roles')->where('role_name', 'Executive Vice President')->value('id');
        if ($evpRoleId) {
            $legacyVpIds = DB::table('roles')
                ->whereRaw('LOWER(role_name) IN (?, ?)', ['vice president', 'vp'])
                ->pluck('id');
            if ($legacyVpIds->isNotEmpty()) {
                DB::table('users')
                    ->whereIn('role_id', $legacyVpIds)
                    ->update(['role_id' => $evpRoleId, 'updated_at' => $now]);
            }
        }

        $stafferRoleId = DB::table('roles')->where('role_name', 'Staffer')->value('id');
        if ($stafferRoleId) {
            $legacyStaffRoleIds = DB::table('roles')
                ->whereRaw('LOWER(role_name) IN (?, ?, ?, ?, ?)', [
                    'writer',
                    'cartoonist',
                    'media team',
                    'photojournalist',
                    'staff',
                ])
                ->pluck('id');

            if ($legacyStaffRoleIds->isNotEmpty()) {
                // Reassign historical non-officer authors to Staffer and deactivate old AY 2025-2026 seeded accounts
                DB::table('users')
                    ->whereIn('role_id', $legacyStaffRoleIds)
                    ->where('full_name', '!=', 'The Lens Staffer')
                    ->update([
                        'role_id' => $stafferRoleId,
                        'account_status' => 'deactivated',
                        'updated_at' => $now,
                    ]);

                DB::table('users')
                    ->whereIn('role_id', $legacyStaffRoleIds)
                    ->where('full_name', '=', 'The Lens Staffer')
                    ->update([
                        'role_id' => $stafferRoleId,
                        'updated_at' => $now,
                    ]);
            }
        }

        // Remove unreferenced obsolete role rows safely
        $referencedRoleIds = DB::table('users')->whereNotNull('role_id')->distinct()->pluck('role_id')->all();
        DB::table('roles')
            ->whereNotIn('role_name', self::OFFICIAL_ROLES)
            ->when(!empty($referencedRoleIds), fn ($q) => $q->whereNotIn('id', $referencedRoleIds))
            ->delete();

        // 5. Migrate legacy intermediate article statuses -> 'Pending Review' (preserving Draft, Published, Unpublished, archived)
        if (Schema::hasTable('articles')) {
            DB::table('articles')
                ->where('is_archived', false)
                ->where(function ($q) {
                    $q->whereNull('status')
                      ->orWhereRaw("LOWER(TRIM(status)) NOT IN ('draft', 'published', 'unpublished', 'archived')");
                })
                ->update([
                    'status' => 'Pending Review',
                    'updated_at' => $now,
                ]);

            // Normalize casing for preserved canonical statuses without touching archive state
            DB::table('articles')->whereRaw("LOWER(TRIM(status)) = 'draft'")->update(['status' => 'Draft']);
            DB::table('articles')->whereRaw("LOWER(TRIM(status)) = 'published'")->update(['status' => 'Published']);
            DB::table('articles')->whereRaw("LOWER(TRIM(status)) = 'unpublished'")->update(['status' => 'Unpublished']);
            DB::table('articles')->whereRaw("LOWER(TRIM(status)) = 'archived'")->update(['status' => 'archived', 'is_archived' => true]);
        }

        // Clear role, user, and article caches
        try {
            Cache::forget('all_roles_list');
            Cache::forget('all_officers_list');
            Cache::forget('public_publication_officers_v2');
            Cache::forget('public_members_directory_v1');
            Cache::forget('all_articles_for_management');
            Cache::forget('eic_articles_for_management');
            Cache::forget('public_home_data_api');
            Cache::forget('public_home_data_web');
        } catch (\Throwable $e) {
            // Safe to ignore cache driver issues during migration
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('articles') && Schema::hasColumn('articles', 'deleted_at')) {
            Schema::table('articles', function (Blueprint $table) {
                $table->dropSoftDeletes();
            });
        }
    }
};
