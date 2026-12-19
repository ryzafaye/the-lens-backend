<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function resolvePortal($user): string
    {
        if (!$user) {
            return 'staffer';
        }

        return \App\Services\RolePermissionService::isOfficer($user) ? 'officer' : 'staffer';
    }

    public function formatUserData($user): ?array
    {
        if (!$user) {
            return null;
        }

        if (!$user->relationLoaded('role') || $user->role === null) {
            $user->load('role');
        }

        $portal = $this->resolvePortal($user);
        $roleName = \App\Services\RolePermissionService::resolveRoleName($user);
        $permissions = \App\Services\RolePermissionService::permissionsForUser($user);

        $avatar = $user->profile_picture_url ?: $user->avatar_url;

        return [
            'id' => $user->id,
            'student_number' => $user->student_number,
            'studentNumber' => $user->student_number,
            'name' => $user->full_name,
            'full_name' => $user->full_name,
            'email' => $user->email,
            'personal_email' => $user->personal_email,
            'notification_email_preference' => $user->notification_email_preference ?: \App\Models\User::NOTIF_PREF_PUP_WEBMAIL,
            'role' => $roleName ?: 'Staffer',
            'portal' => $portal,
            'permissions' => $permissions,
            'avatar_url' => $avatar,
            'avatarUrl' => $avatar,
            'avatar' => $avatar,
            'profile_picture_url' => $user->profile_picture_url,
            'profile_picture_public_id' => $user->profile_picture_public_id,
            'recommend_password_change' => (bool) ($user->recommend_password_change ?? false),
        ];
    }

    public function login(Request $request)
    {
        $credentials = $request->validate([
            'student_number' => ['required', 'string'],
            'password' => ['required'],
        ]);

        $normalizedAccount = strtolower(trim((string) $credentials['student_number']));
        $accountThrottleKey = 'login-account:' . hash('sha256', $normalizedAccount);
        $maxAttempts = 5;
        $decaySeconds = 300; // 5 minutes

        if (RateLimiter::tooManyAttempts($accountThrottleKey, $maxAttempts)) {
            $seconds = max(1, (int) RateLimiter::availableIn($accountThrottleKey));
            if ($seconds >= 60) {
                $minutes = (int) ceil($seconds / 60);
                $waitText = $minutes . ' ' . ($minutes === 1 ? 'minute' : 'minutes');
            } else {
                $waitText = $seconds . ' ' . ($seconds === 1 ? 'second' : 'seconds');
            }
            $lockoutMessage = "Too many failed login attempts. Please try again in {$waitText}.";

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json([
                    'message' => $lockoutMessage,
                    'retry_after' => $seconds,
                ], 429)->header('Retry-After', (string) $seconds);
            }

            return back()->withErrors([
                'student_number' => $lockoutMessage,
            ])->onlyInput('student_number');
        }

        if (Auth::attempt($credentials)) {
            RateLimiter::clear($accountThrottleKey);

            /** @var \App\Models\User $user */
            $user = Auth::user();

            if ($user && $user->isDeactivated()) {
                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                $deactivatedMessage = 'Your account has been deactivated. Please contact an administrator.';

                if ($request->expectsJson() || $request->is('api/*')) {
                    return response()->json([
                        'message' => $deactivatedMessage,
                        'errors' => [
                            'student_number' => [$deactivatedMessage],
                        ],
                    ], 403);
                }

                return back()->withErrors([
                    'student_number' => $deactivatedMessage,
                ])->onlyInput('student_number');
            }

            $request->session()->regenerate();

            if ($user) {
                $user->loadMissing('role');
                \Illuminate\Support\Facades\Cache::put('auth_user_' . $user->getAuthIdentifier(), $user, 120);
            }

            $portal = $this->resolvePortal($user);

            if ($request->expectsJson() || $request->is('api/*')) {
                $authToken = $user ? app(\App\Services\SignedAuthTokenService::class)->issue($user) : null;

                return response()->json([
                    'message' => 'Login successful',
                    'user' => $this->formatUserData($user),
                    'auth_token' => $authToken,
                    'csrf_token' => csrf_token(),
                    'redirect' => "/{$portal}/dashboard",
                ]);
            }

            // Fallback redirects for non-API POST
            return redirect($portal === 'officer' ? '/officer/dashboard' : '/staffer/dashboard');
        }

        RateLimiter::hit($accountThrottleKey, $decaySeconds);

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Invalid student number or password.',
                'errors' => [
                    'student_number' => ['Invalid student number or password.'],
                ],
            ], 422);
        }

        return back()->withErrors([
            'student_number' => 'Invalid student number or password.',
        ])->onlyInput('student_number');
    }

    public function logout(Request $request)
    {
        $userId = Auth::id();
        if ($bearer = $request->bearerToken()) {
            app(\App\Services\SignedAuthTokenService::class)->revoke($bearer);
        }
        Auth::logout();
        \App\Auth\CachedEloquentUserProvider::clearCache($userId);
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Logged out successfully',
            ]);
        }

        return redirect('/login');
    }

    public function user(Request $request)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if ($user && $user->isDeactivated()) {
            if ($bearer = $request->bearerToken()) {
                app(\App\Services\SignedAuthTokenService::class)->revoke($bearer);
            }
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'user' => null,
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        return response()->json([
            'user' => $this->formatUserData($user),
        ]);
    }
}
