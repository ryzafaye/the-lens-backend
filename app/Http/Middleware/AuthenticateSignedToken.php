<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\SignedAuthTokenService;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Authenticates API requests carrying a valid signed Bearer token when cross-site session
 * cookies are blocked by the browser (e.g., iOS/macOS Safari ITP).
 */
class AuthenticateSignedToken
{
    public function __construct(
        protected SignedAuthTokenService $tokens
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        if (!Auth::check()) {
            $bearer = $request->bearerToken();
            if ($bearer) {
                $user = $this->tokens->resolveUser($bearer);
                if ($user) {
                    Auth::setUser($user);
                }
            }
        }

        return $next($request);
    }
}
