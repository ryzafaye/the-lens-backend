<?php

declare(strict_types=1);

namespace Database\Seeders;

use App\Models\Category;
use App\Models\Role;
use App\Models\User;
use App\Services\RolePermissionService;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

class DatabaseSeeder extends Seeder
{
    public const DEFAULT_PASSWORD = 'thelenspupBN0';

    public function run(): void
    {
        $categories = [
            'News',
            'Literature',
            'Feature',
            'Science & Technology',
            'Opinion',
        ];

        foreach ($categories as $category) {
            Category::firstOrCreate(
                ['slug' => Str::slug($category)],
                ['name' => $category]
            );
        }

        $roleMap = [];
        foreach (RolePermissionService::ALL_ROLES as $roleName) {
            $role = Role::firstOrCreate(['role_name' => $roleName]);
            $roleMap[$roleName] = $role->id;
        }

        $defaultPasswordHash = Hash::make(self::DEFAULT_PASSWORD);

        $roster = [
            ['student_number' => '2026-00001-BN-0', 'name' => 'Alexis Loise V. Tabaog', 'role' => 'President'],
            ['student_number' => '2026-00002-BN-0', 'name' => 'Nicole Joyce M. Andal', 'role' => 'Executive Vice President'],
            ['student_number' => '2026-00003-BN-0', 'name' => 'John Marvin C. Versoza', 'role' => 'Secretary'],
            ['student_number' => '2026-00004-BN-0', 'name' => 'Shiela Marie B. Canon', 'role' => 'Associate Secretary'],
            ['student_number' => '2026-00005-BN-0', 'name' => 'Alessandra Nicole Alecha', 'role' => 'Associate Secretary'],
            ['student_number' => '2026-00006-BN-0', 'name' => 'Kevin Chiz V. Guiang', 'role' => 'Treasurer'],
            ['student_number' => '2026-00007-BN-0', 'name' => 'Bea L. Bitara', 'role' => 'Auditor'],
            ['student_number' => '2026-00008-BN-0', 'name' => 'Jhessel Mae A. Fax', 'role' => 'Auditor'],
            ['student_number' => '2026-00009-BN-0', 'name' => 'Rayven F. Mendoza', 'role' => 'Public Relations Officer'],
            ['student_number' => '2026-00010-BN-0', 'name' => 'Tyron Genesis L. Magbanua', 'role' => 'Editor-in-Chief'],
            ['student_number' => '2026-00011-BN-0', 'name' => 'Alyanna Nicole A. Briones', 'role' => 'Associate Editor-in-Chief'],
            ['student_number' => '2026-00012-BN-0', 'name' => 'Johanne Maureen D. Arquero', 'role' => 'News Head'],
            ['student_number' => '2026-00013-BN-0', 'name' => 'Joydeline E. Llandelar', 'role' => 'Literary Head'],
            ['student_number' => '2026-00014-BN-0', 'name' => 'Reshel Ann A. Dela Cruz', 'role' => 'Feature Head'],
            ['student_number' => '2026-00015-BN-0', 'name' => 'Julia Rose C. Apilado', 'role' => 'Science and Technology Head'],
            ['student_number' => '2026-00016-BN-0', 'name' => 'Jerry Zee C. Malapit', 'role' => 'Documentary and Podcast Head'],
            ['student_number' => '2026-00017-BN-0', 'name' => 'Sherise Katelyn A. De Castro', 'role' => 'Media and Public Communications Head'],
            ['student_number' => '2026-00018-BN-0', 'name' => 'Nealyn D. Mejia', 'role' => 'Associate Media and Public Communications Head'],
            ['student_number' => '2026-00019-BN-0', 'name' => 'Gianne Keith C. Sendon', 'role' => 'Photojournalist Head'],
            ['student_number' => '2026-00020-BN-0', 'name' => 'Jhezyah Maffe S. Fernandez', 'role' => 'Cartoonist Head'],
            ['student_number' => '2026-00021-BN-0', 'name' => 'The Lens Staffer', 'role' => 'Staffer'],
        ];

        foreach ($roster as $member) {
            $studentNumber = $member['student_number'];
            $slugName = Str::slug($member['name'], '.');
            $defaultPupEmail = strtolower($slugName) . '@iskolarngbayan.pup.edu.ph';

            // If an officer/staffer already exists from an older random-student-number seed,
            // align their student_number in place first so updateOrCreate never duplicates rows.
            $legacyByName = User::where('full_name', $member['name'])
                ->where('student_number', '!=', $studentNumber)
                ->first();
            if ($legacyByName && !User::where('student_number', $studentNumber)->exists()) {
                $legacyByName->update(['student_number' => $studentNumber]);
            }

            $existing = User::where('student_number', $studentNumber)->first();
            $resolvedEmail = ($existing && User::isPupWebmail($existing->email))
                ? strtolower(trim((string) $existing->email))
                : $defaultPupEmail;

            User::updateOrCreate(
                ['student_number' => $studentNumber],
                [
                    'role_id' => $roleMap[$member['role']],
                    'full_name' => $member['name'],
                    'pup_webmail' => $resolvedEmail,
                    'notification_email_preference' => $existing?->notification_email_preference ?: User::NOTIF_PREF_PUP_WEBMAIL,
                    'password' => $defaultPasswordHash,
                    'account_status' => 'active',
                ]
            );
        }

        Cache::forget('all_roles_list');
        Cache::forget('all_officers_list');
        Cache::forget('public_publication_officers_v2');
        Cache::forget('public_members_directory_v1');
    }
}
