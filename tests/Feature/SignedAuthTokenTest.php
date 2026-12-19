<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SignedAuthTokenTest extends TestCase
{
    use RefreshDatabase;

    private Role $presidentRole;
    private Role $secretaryRole;
    private Role $newsHeadRole;
    private User $secretary;

    protected function setUp(): void
    {
        parent::setUp();

        $this->presidentRole = Role::create(['role_name' => 'President']);
        $this->secretaryRole = Role::create(['role_name' => 'Secretary']);
        $this->newsHeadRole = Role::create(['role_name' => 'News Head']);

        $this->secretary = User::create([
            'full_name' => 'Secretary User',
            'pup_webmail' => 'secretary.safari@iskolarngbayan.pup.edu.ph',
            'student_number' => '2024-00201-BN-0',
            'password' => Hash::make('Password1!'),
            'role_id' => $this->secretaryRole->id,
            'account_status' => 'active',
        ]);
    }

    public function test_signed_bearer_token_authenticates_without_session_cookies_and_revokes_on_logout(): void
    {
        $loginRes = $this->postJson('/api/login', [
            'student_number' => '2024-00201-BN-0',
            'password' => 'Password1!',
        ]);

        $loginRes->assertOk();
        $token = $loginRes->json('auth_token');
        $this->assertNotEmpty($token);

        // Simulate iOS/macOS Safari dropping all cross-site session cookies
        Auth::logout();
        $this->app['session']->flush();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('user.id', $this->secretary->id);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/officer/dashboard')
            ->assertOk();

        // Logout revokes the token immediately
        $this->withHeader('Authorization', "Bearer {$token}")
            ->postJson('/api/logout')
            ->assertOk();

        Auth::logout();
        $this->app['session']->flush();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/officer/dashboard')
            ->assertStatus(401);
    }

    public function test_password_change_rotates_signed_bearer_token(): void
    {
        $loginRes = $this->postJson('/api/login', [
            'student_number' => '2024-00201-BN-0',
            'password' => 'Password1!',
        ]);
        $oldToken = $loginRes->json('auth_token');

        Auth::logout();
        $this->app['session']->flush();

        $updateRes = $this->withHeader('Authorization', "Bearer {$oldToken}")
            ->postJson('/api/profile/update-password', [
                'current_password' => 'Password1!',
                'new_password' => 'NewPassword2@',
                'new_password_confirmation' => 'NewPassword2@',
            ]);

        $updateRes->assertOk();
        $newToken = $updateRes->json('auth_token');
        $this->assertNotEmpty($newToken);
        $this->assertNotSame($oldToken, $newToken);

        Auth::logout();
        $this->app['session']->flush();

        // Old token is now rejected
        $this->withHeader('Authorization', "Bearer {$oldToken}")
            ->getJson('/api/officer/dashboard')
            ->assertStatus(401);

        // New token works seamlessly
        $this->withHeader('Authorization', "Bearer {$newToken}")
            ->getJson('/api/officer/dashboard')
            ->assertOk();
    }

    public function test_updating_role_can_optionally_deactivate_existing_position_holder(): void
    {
        $oldPresident = User::create([
            'full_name' => 'Outgoing President',
            'pup_webmail' => 'old.pres@iskolarngbayan.pup.edu.ph',
            'student_number' => '2024-00202-BN-0',
            'password' => Hash::make('Password1!'),
            'role_id' => $this->presidentRole->id,
            'account_status' => 'active',
        ]);

        $promoted = User::create([
            'full_name' => 'Incoming President',
            'pup_webmail' => 'new.pres@iskolarngbayan.pup.edu.ph',
            'student_number' => '2024-00203-BN-0',
            'password' => Hash::make('Password1!'),
            'role_id' => $this->newsHeadRole->id,
            'account_status' => 'active',
        ]);

        $res = $this->actingAs($this->secretary)
            ->putJson("/api/officer/manage-accounts/{$promoted->id}/role", [
                'role_id' => $this->presidentRole->id,
                'deactivate_existing_role_holders' => true,
            ]);

        $res->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('deactivated_count', 1);

        $this->assertSame($this->presidentRole->id, (int) $promoted->fresh()->role_id);
        $this->assertSame('deactivated', $oldPresident->fresh()->account_status);
    }
}
