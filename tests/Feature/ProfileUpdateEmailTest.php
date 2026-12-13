<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ProfileUpdateEmailTest extends TestCase
{
    use RefreshDatabase;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $role = Role::firstOrCreate(['role_name' => 'Editor-in-Chief']);

        $this->user = User::create([
            'role_id' => $role->id,
            'full_name' => 'Jane Doe',
            'student_number' => '2023-00001-BN-0',
            'email' => 'jane.doe@iskolarngbayan.pup.edu.ph',
            'password' => bcrypt('password123'),
        ]);
    }

    public function test_user_can_update_profile_email(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe Updated',
            'student_number' => '2023-00001-BN-0',
            'email' => 'jane.updated@iskolarngbayan.pup.edu.ph',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Profile updated successfully',
                'user' => [
                    'email' => 'jane.updated@iskolarngbayan.pup.edu.ph',
                    'full_name' => 'Jane Doe Updated',
                ],
            ]);

        $this->assertDatabaseHas('users', [
            'id' => $this->user->id,
            'pup_webmail' => 'jane.updated@iskolarngbayan.pup.edu.ph',
        ]);
    }

    public function test_user_cannot_update_with_invalid_email(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe',
            'student_number' => '2023-00001-BN-0',
            'email' => 'not-an-email',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_user_cannot_update_with_duplicate_email(): void
    {
        $otherUser = User::create([
            'role_id' => $this->user->role_id,
            'student_number' => '2023-00002-BN-0',
            'full_name' => 'Other User',
            'email' => 'taken@iskolarngbayan.pup.edu.ph',
            'password' => bcrypt('password123'),
        ]);

        $response = $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe',
            'student_number' => '2023-00001-BN-0',
            'email' => 'taken@iskolarngbayan.pup.edu.ph',
        ]);

        $response->assertStatus(422)
            ->assertJsonValidationErrors(['email']);
    }

    public function test_user_can_keep_own_existing_email(): void
    {
        $response = $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe Name Only',
            'student_number' => '2023-00001-BN-0',
            'email' => 'jane.doe@iskolarngbayan.pup.edu.ph',
        ]);

        $response->assertStatus(200)
            ->assertJson([
                'message' => 'Profile updated successfully',
                'user' => [
                    'email' => 'jane.doe@iskolarngbayan.pup.edu.ph',
                ],
            ]);
    }

    public function test_user_cannot_update_with_invalid_or_duplicate_student_number(): void
    {
        User::create([
            'role_id' => $this->user->role_id,
            'student_number' => '2023-00009-BN-0',
            'full_name' => 'Another User',
            'email' => 'another@example.com',
            'password' => bcrypt('password123'),
        ]);

        $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe',
            'student_number' => 'INVALID-SN',
            'email' => 'jane.doe@example.com',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['student_number']);

        $this->actingAs($this->user)->postJson('/api/profile/update-info', [
            'full_name' => 'Jane Doe',
            'student_number' => '2023-00009-BN-0',
            'email' => 'jane.doe@example.com',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['student_number']);
    }

    public function test_update_password_enforces_uppercase_lowercase_number_and_symbol(): void
    {
        // Missing symbol / uppercase
        $this->actingAs($this->user)->postJson('/api/profile/update-password', [
            'current_password' => 'password123',
            'new_password' => 'weakpass1',
            'new_password_confirmation' => 'weakpass1',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // Missing number
        $this->actingAs($this->user)->postJson('/api/profile/update-password', [
            'current_password' => 'password123',
            'new_password' => 'StrongPass!',
            'new_password_confirmation' => 'StrongPass!',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['new_password']);

        // Wrong current password returns errors.current_password
        $this->actingAs($this->user)->postJson('/api/profile/update-password', [
            'current_password' => 'WrongPass1!',
            'new_password' => 'StrongP@ss1',
            'new_password_confirmation' => 'StrongP@ss1',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['current_password']);

        // Valid strong password succeeds
        $this->actingAs($this->user)->postJson('/api/profile/update-password', [
            'current_password' => 'password123',
            'new_password' => 'StrongP@ss1',
            'new_password_confirmation' => 'StrongP@ss1',
        ])->assertStatus(200)
            ->assertJson(['message' => 'Password updated successfully']);
    }
}
