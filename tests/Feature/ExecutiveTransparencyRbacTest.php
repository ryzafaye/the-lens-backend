<?php

declare(strict_types=1);

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\TestCase;

class ExecutiveTransparencyRbacTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Cache::flush();
        $this->seed(\Database\Seeders\DatabaseSeeder::class);
    }

    public function test_auditor_and_treasurer_can_access_transparency(): void
    {
        $auditor = User::where('student_number', '2026-00007-BN-0')->firstOrFail();
        $treasurer = User::where('student_number', '2026-00006-BN-0')->firstOrFail();

        $this->actingAs($auditor)->getJson('/api/officer/transparency')->assertOk();
        $this->actingAs($treasurer)->getJson('/api/officer/transparency')->assertOk();
    }

    public function test_non_auditor_treasurer_officers_cannot_access_transparency(): void
    {
        $president = User::where('student_number', '2026-00001-BN-0')->firstOrFail();
        $eic = User::where('student_number', '2026-00010-BN-0')->firstOrFail();
        $mpcHead = User::where('student_number', '2026-00017-BN-0')->firstOrFail();

        $this->actingAs($president)->getJson('/api/officer/transparency')->assertStatus(403);
        $this->actingAs($eic)->getJson('/api/officer/transparency')->assertStatus(403);
        $this->actingAs($mpcHead)->getJson('/api/officer/transparency')->assertStatus(403);
    }

    public function test_any_officer_can_access_unified_officer_dashboard_and_staffer_submissions(): void
    {
        $auditor = User::where('student_number', '2026-00007-BN-0')->firstOrFail();
        $president = User::where('student_number', '2026-00001-BN-0')->firstOrFail();

        $this->actingAs($auditor)->getJson('/api/officer/dashboard')
            ->assertOk()
            ->assertJsonStructure(['user', 'metrics', 'pendingSubmissions', 'recentPublished', 'recentActivities']);

        $this->actingAs($president)->getJson('/api/officer/staffer-submissions')
            ->assertOk()
            ->assertJsonStructure(['submissions', 'categories', 'pendingCount']);
    }

    public function test_staffer_cannot_access_officer_routes(): void
    {
        $stafferRole = Role::firstOrCreate(['role_name' => 'Staffer']);
        $staffer = User::create([
            'role_id' => $stafferRole->id,
            'full_name' => 'Staffer RBAC Tester',
            'student_number' => '2024-99006-BN-0',
            'email' => 'staffer_rbac@lens.test',
            'password' => bcrypt('password123'),
            'account_status' => 'active',
        ]);

        $this->actingAs($staffer)->getJson('/api/officer/dashboard')->assertStatus(403);
        $this->actingAs($staffer)->getJson('/api/officer/transparency')->assertStatus(403);
    }
}
