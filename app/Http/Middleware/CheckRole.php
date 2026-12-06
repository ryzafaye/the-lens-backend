<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\RolePermissionService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class CheckRole
{
    public function handle(Request $request, Closure $next, ...$roles)
    {
        if (!Auth::check()) {
            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            return redirect('/login');
        }

        /** @var \App\Models\User $user */
        $user = Auth::user();

        if ($user && ($user->isDeactivated() || strtolower(trim((string) ($user->account_status ?? ''))) === 'deactivated')) {
            Auth::logout();
            $request->session()->invalidate();
            $request->session()->regenerateToken();

            $deactivatedMessage = 'Your account has been deactivated. Please contact an administrator.';

            if ($request->expectsJson() || $request->is('api/*')) {
                return response()->json(['message' => $deactivatedMessage], 403);
            }

            return redirect('/login')->withErrors([
                'student_number' => $deactivatedMessage,
            ]);
        }

        $userRole = RolePermissionService::resolveRoleName($user);
        foreach ($roles as $roleRule) {
            $rule = strtolower(trim((string) $roleRule));

            if ($rule === 'officer' && RolePermissionService::isOfficer($user)) {
                return $next($request);
            }

            if ($rule === 'staffer' && RolePermissionService::isStaffer($user)) {
                return $next($request);
            }

            if ($rule === 'account_manager' && RolePermissionService::canManageAccounts($user)) {
                return $next($request);
            }

            if ($rule === 'transparency' && RolePermissionService::canManageTransparency($user)) {
                return $next($request);
            }

            if ($rule === 'feedback' && RolePermissionService::canViewFeedback($user)) {
                return $next($request);
            }

            if ($rule === 'report_dispatcher' && RolePermissionService::canSendReports($user)) {
                return $next($request);
            }

            if ($userRole !== '' && strcasecmp($userRole, trim((string) $roleRule)) === 0) {
                return $next($request);
            }
        }

        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json([
                'message' => 'Access Denied: Your account role does not have permission to access this resource.',
            ], 403);
        }

        abort(403, 'Access Denied: Your account role does not have permission to access this page.');
    }
}
