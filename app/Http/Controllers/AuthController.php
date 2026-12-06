<?php

namespace App\Http\Controllers;

use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\RateLimiter;

class AuthController extends Controller
{
    public function showLogin()
    {
        return view('login');
    }

    public function getUserRoleName($user): string
    {
        if (!$user) {
            return '';
        }

        // 1. Direct relationship object
        if (is_object($user->role) && isset($user->role->role_name)) {
            $name = trim((string) $user->role->role_name);
            if (!empty($name)) {
                return $name;
            }
        }

        // 2. Direct string attribute on model (if role column exists)
        $roleAttr = $user->getAttribute('role');
        if (is_string($roleAttr) && !empty(trim($roleAttr))) {
            return trim($roleAttr);
        }

        // 3. role_name attribute on model (e.g. from query join)
        $roleNameAttr = $user->getAttribute('role_name');
        if (is_string($roleNameAttr) && !empty(trim($roleNameAttr))) {
            return trim($roleNameAttr);
        }

        // 4. Role relation as array
        if (is_array($user->role) && !empty($user->role['role_name'])) {
            return trim((string) $user->role['role_name']);
        }

        // 5. Query via role_id if relation was not loaded
        if (!empty($user->role_id)) {
            try {
                $roleModel = \App\Models\Role::find($user->role_id);
                if ($roleModel && !empty($roleModel->role_name)) {
                    return trim((string) $roleModel->role_name);
                }
            } catch (\Throwable $e) {
                // Ignore query error if DB unreachable
            }
        }

        return '';
    }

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
                return response()->json([
                    'message' => 'Login successful',
                    'user' => $this->formatUserData($user),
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

    public function dashboardPage(Request $request)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();
        if (!$user) {
            return response()->json([
                'message' => 'Unauthenticated.',
            ], 401);
        }

        if ($user->isDeactivated()) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            return response()->json([
                'message' => 'Your account has been deactivated. Please contact an administrator.',
            ], 403);
        }

        $defaultPortal = $this->resolvePortal($user);
        $requestedPortal = strtolower(trim((string) $request->query('portal', '')));
        if ($requestedPortal !== '' && $requestedPortal !== $defaultPortal) {
            return response()->json([
                'message' => 'You do not have permission to access this portal.',
            ], 403);
        }

        $portal = $defaultPortal;

        try {
            $response = match ($portal) {
                'officer' => app(\App\Http\Controllers\OfficerController::class)->dashboard(),
                default => app(\App\Http\Controllers\StafferController::class)->dashboard(),
            };
            $data = $response instanceof \Illuminate\Http\JsonResponse ? (array) $response->getData(true) : [];
        } catch (\Throwable $e) {
            $data = [];
        }

        $props = array_merge([
            'title' => ucfirst($portal) . ' Dashboard',
            'portal' => $portal,
        ], $data);

        return response()->json([
            'props' => $props,
            'shared' => [
                'auth' => [
                    'user' => $this->formatUserData($user),
                ],
                'flash' => (object) [],
                'errors' => (object) [],
            ],
        ]);
    }
}
