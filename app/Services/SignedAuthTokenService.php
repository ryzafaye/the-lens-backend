<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * Stateless HMAC-signed Bearer token fallback for browsers (such as iOS/macOS Safari ITP)
 * that block cross-site session cookies between Vercel and Render.
 */
class SignedAuthTokenService
{
    public const TTL_SECONDS = 60 * 60 * 24 * 7; // 7 days

    public function issue(User $user): string
    {
        $payload = [
            'uid' => (int) $user->id,
            'exp' => now()->timestamp + self::TTL_SECONDS,
            'pwd' => $this->passwordFingerprint($user),
            'jti' => Str::random(24),
        ];

        $encodedPayload = $this->base64UrlEncode((string) json_encode($payload));
        $signature = hash_hmac('sha256', $encodedPayload, $this->signingKey());

        return $encodedPayload . '.' . $signature;
    }

    public function resolveUser(?string $token): ?User
    {
        $payload = $this->decodeAndVerify($token);
        if ($payload === null) {
            return null;
        }

        $jti = (string) ($payload['jti'] ?? '');
        if ($jti !== '' && Cache::has("revoked_auth_token:{$jti}")) {
            return null;
        }

        $userId = (int) ($payload['uid'] ?? 0);
        if ($userId <= 0) {
            return null;
        }

        $user = User::with('role')->find($userId);
        if (!$user || $user->isDeactivated()) {
            return null;
        }

        $expectedPwd = $this->passwordFingerprint($user);
        if (!hash_equals($expectedPwd, (string) ($payload['pwd'] ?? ''))) {
            return null;
        }

        return $user;
    }

    public function revoke(?string $token): void
    {
        $payload = $this->decodeAndVerify($token);
        if ($payload === null) {
            return;
        }

        $jti = (string) ($payload['jti'] ?? '');
        $exp = (int) ($payload['exp'] ?? 0);
        $ttl = max(60, $exp - now()->timestamp);

        if ($jti !== '') {
            Cache::put("revoked_auth_token:{$jti}", true, $ttl);
        }
    }

    /**
     * @return array{uid: int, exp: int, pwd: string, jti: string}|null
     */
    protected function decodeAndVerify(?string $token): ?array
    {
        if (!is_string($token) || !str_contains($token, '.')) {
            return null;
        }

        [$encodedPayload, $providedSignature] = explode('.', trim($token), 2);
        if ($encodedPayload === '' || $providedSignature === '') {
            return null;
        }

        $expectedSignature = hash_hmac('sha256', $encodedPayload, $this->signingKey());
        if (!hash_equals($expectedSignature, $providedSignature)) {
            return null;
        }

        $json = $this->base64UrlDecode($encodedPayload);
        if ($json === false) {
            return null;
        }

        $data = json_decode($json, true);
        if (!is_array($data)) {
            return null;
        }

        $exp = (int) ($data['exp'] ?? 0);
        if ($exp <= now()->timestamp) {
            return null;
        }

        return [
            'uid' => (int) ($data['uid'] ?? 0),
            'exp' => $exp,
            'pwd' => (string) ($data['pwd'] ?? ''),
            'jti' => (string) ($data['jti'] ?? ''),
        ];
    }

    protected function passwordFingerprint(User $user): string
    {
        return substr(hash('sha256', (string) $user->password), 0, 16);
    }

    protected function signingKey(): string
    {
        return (string) config('app.key', 'the-lens-fallback-key');
    }

    protected function base64UrlEncode(string $value): string
    {
        return rtrim(strtr(base64_encode($value), '+/', '-_'), '=');
    }

    protected function base64UrlDecode(string $value): string|false
    {
        $remainder = strlen($value) % 4;
        if ($remainder > 0) {
            $value .= str_repeat('=', 4 - $remainder);
        }

        return base64_decode(strtr($value, '-_', '+/'), true);
    }
}
