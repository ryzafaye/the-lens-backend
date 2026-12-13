<?php

namespace Tests\Feature;

use Tests\TestCase;
use App\Models\User;
use App\Models\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;

class ManageAccountsValidationTest extends TestCase
{
    use RefreshDatabase;

    protected User $eic;
    protected User $president;
    protected Role $writerRole;

    protected function setUp(): void
    {
        parent::setUp();

        $eicRole = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);
        $presRole = Role::firstOrCreate(['role_name' => 'President']);
        $this->writerRole = Role::firstOrCreate(['role_name' => 'Staffer']);

        $this->eic = User::create([
            'role_id' => $eicRole->id,
            'student_number' => '2023-00001-BN-0',
            'full_name' => 'EIC Account Manager',
            'email' => 'eic@test.com',
            'password' => bcrypt('password123'),
        ]);

        $this->president = User::create([
            'role_id' => $presRole->id,
            'student_number' => '2023-00002-BN-0',
            'full_name' => 'President Account Manager',
            'email' => 'pres@test.com',
            'password' => bcrypt('password123'),
        ]);
    }

    public function test_eic_is_forbidden_and_president_can_add_officer_with_valid_student_number(): void
    {
        $this->actingAs($this->eic)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00010-BN-0',
            'email' => 'juan.delacruz@pup.edu.ph',
            'full_name' => 'Juan Dela Cruz',
            'role_id' => $this->writerRole->id,
        ])->assertStatus(403);

        $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00010-BN-0',
            'email' => 'juan.delacruz@pup.edu.ph',
            'full_name' => 'Juan Dela Cruz',
            'role_id' => $this->writerRole->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'student_number' => '2024-00010-BN-0',
            'pup_webmail' => 'juan.delacruz@pup.edu.ph',
            'full_name' => 'Juan Dela Cruz',
        ]);
    }

    public function test_eic_cannot_add_officer_with_invalid_student_number_format(): void
    {
        $invalidFormats = [
            '2024-10-BN-0',       // only 2 digits instead of 5
            '24-00010-BN-0',      // only 2 digits for year
            '2024-00010-MN-0',    // MN instead of BN
            '2024-00010-BN-1',    // 1 instead of 0
            '202400010BN0',       // missing hyphens
            'invalid-number',     // random string
        ];

        foreach ($invalidFormats as $idx => $invalid) {
            $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
                'student_number' => $invalid,
                'email' => "officer{$idx}@pup.edu.ph",
                'full_name' => 'Test Officer',
                'role_id' => $this->writerRole->id,
            ]);

            $response->assertStatus(422);
            $response->assertJsonValidationErrors(['student_number']);
        }
    }

    public function test_eic_normalizes_lowercase_bn_to_uppercase(): void
    {
        $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00025-bn-0',
            'email' => 'Maria.Santos@PUP.edu.ph',
            'full_name' => 'Maria Santos',
            'role_id' => $this->writerRole->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'student_number' => '2024-00025-BN-0',
            'pup_webmail' => 'maria.santos@pup.edu.ph',
            'full_name' => 'Maria Santos',
        ]);
    }

    public function test_eic_cannot_add_duplicate_student_number(): void
    {
        User::create([
            'role_id' => $this->writerRole->id,
            'student_number' => '2024-00030-BN-0',
            'full_name' => 'Existing Member',
            'email' => 'existing@test.com',
            'password' => bcrypt('password123'),
        ]);

        $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00030-BN-0',
            'email' => 'another@test.com',
            'full_name' => 'Another Member',
            'role_id' => $this->writerRole->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['student_number']);
    }

    public function test_executive_can_add_officer_with_valid_student_number(): void
    {
        $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00050-BN-0',
            'email' => 'exec.officer@pup.edu.ph',
            'full_name' => 'Executive Officer',
            'role_id' => $this->writerRole->id,
        ]);

        $response->assertStatus(200);
        $this->assertDatabaseHas('users', [
            'student_number' => '2024-00050-BN-0',
            'pup_webmail' => 'exec.officer@pup.edu.ph',
        ]);
    }

    public function test_executive_cannot_add_officer_with_invalid_student_number(): void
    {
        $response = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => 'invalid-student-num',
            'email' => 'invalid.sn@pup.edu.ph',
            'full_name' => 'Executive Officer',
            'role_id' => $this->writerRole->id,
        ]);

        $response->assertStatus(422);
        $response->assertJsonValidationErrors(['student_number']);
    }

    public function test_add_officer_requires_valid_unique_email(): void
    {
        $responseMissing = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00059-BN-0',
            'email' => '',
            'full_name' => 'Missing Email Officer',
            'role_id' => $this->writerRole->id,
        ]);

        $responseMissing->assertStatus(422);
        $responseMissing->assertJsonValidationErrors(['email']);

        $responseInvalid = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00060-BN-0',
            'email' => 'not-an-email',
            'full_name' => 'Bad Email Officer',
            'role_id' => $this->writerRole->id,
        ]);

        $responseInvalid->assertStatus(422);
        $responseInvalid->assertJsonValidationErrors(['email']);

        $responseDup = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00061-BN-0',
            'email' => 'eic@test.com',
            'full_name' => 'Duplicate Email Officer',
            'role_id' => $this->writerRole->id,
        ]);

        $responseDup->assertStatus(422);
        $responseDup->assertJsonValidationErrors(['email']);
    }

    public function test_add_officer_can_deactivate_existing_position_holder_or_keep_both_active(): void
    {
        $treasurerRole = Role::firstOrCreate(['role_name' => 'Treasurer']);

        $oldTreasurer = User::create([
            'role_id' => $treasurerRole->id,
            'student_number' => '2024-00070-BN-0',
            'full_name' => 'Old Treasurer',
            'pup_webmail' => 'old.treasurer@iskolarngbayan.pup.edu.ph',
            'password' => bcrypt('thelenspupBN0'),
            'account_status' => 'active',
        ]);

        // 1. Add Anyway (deactivate_existing_role_holders = false) -> both stay active
        $keepRes = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00071-BN-0',
            'email' => 'second.treasurer@iskolarngbayan.pup.edu.ph',
            'full_name' => 'Second Treasurer',
            'role_id' => $treasurerRole->id,
            'deactivate_existing_role_holders' => false,
        ]);

        $keepRes->assertOk()
            ->assertJsonPath('deactivated_ids', []);
        $this->assertSame('active', $oldTreasurer->fresh()->account_status);

        // 2. Deactivate Old & Add (deactivate_existing_role_holders = true) -> previous active holders are deactivated
        $replaceRes = $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00072-BN-0',
            'email' => 'new.treasurer@iskolarngbayan.pup.edu.ph',
            'full_name' => 'New Treasurer',
            'role_id' => $treasurerRole->id,
            'deactivate_existing_role_holders' => true,
        ]);

        $replaceRes->assertOk();
        $this->assertSame('deactivated', $oldTreasurer->fresh()->account_status);
        $this->assertContains((string) $oldTreasurer->id, $replaceRes->json('deactivated_ids'));
        $this->assertDatabaseHas('users', [
            'student_number' => '2024-00072-BN-0',
            'account_status' => 'active',
        ]);

        // 3. Duplicate full name (case-insensitive) is rejected
        $this->actingAs($this->president)->postJson('/api/officer/manage-accounts', [
            'student_number' => '2024-00073-BN-0',
            'email' => 'dup.name@iskolarngbayan.pup.edu.ph',
            'full_name' => '  new treasurer  ',
            'role_id' => $treasurerRole->id,
        ])->assertStatus(422)->assertJsonValidationErrors(['full_name']);
    }
}
