<?php

namespace App\Http\Controllers;

use App\Services\ImageUploadService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;

class ProfileController extends Controller
{
    protected function rejectForeignUserScope(Request $request, $user)
    {
        foreach (['user_id', 'target_user_id'] as $param) {
            if ($request->filled($param) && (int) $request->input($param) !== (int) $user->id) {
                return response()->json([
                    'message' => 'You can only view or update your own profile.',
                ], 403);
            }
        }

        return null;
    }

    protected function resolveImageUploadService(): ImageUploadService
    {
        return app(ImageUploadService::class);
    }

    public function updateInfo(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (!$user) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            return redirect()->route('login');
        }
        if ($denied = $this->rejectForeignUserScope($request, $user)) {
            return $denied;
        }
        $user->loadMissing('role');

        if ($request->has('student_number')) {
            $request->merge([
                'student_number' => strtoupper(trim((string) $request->input('student_number', ''))),
            ]);
        }

        if ($request->has('email')) {
            $request->merge([
                'email' => strtolower(trim((string) $request->input('email', ''))),
            ]);
        }

        if ($request->has('personal_email')) {
            $cleanPersonal = strtolower(trim((string) $request->input('personal_email', '')));
            $request->merge([
                'personal_email' => $cleanPersonal !== '' ? $cleanPersonal : null,
            ]);
        }

        $effectiveEmail = $request->has('email')
            ? strtolower(trim((string) $request->input('email', '')))
            : strtolower(trim((string) $user->email));
        $effectivePersonal = $request->has('personal_email')
            ? $request->input('personal_email')
            : ($user->personal_email ? strtolower(trim((string) $user->personal_email)) : null);

        $validated = $request->validate([
            'full_name' => ['required', 'string', 'min:2', 'max:80'],
            'student_number' => ['required', 'string', 'regex:/^\d{4}-\d{5}-BN-0$/', 'max:30', 'unique:users,student_number,' . $user->id],
            'email' => [
                'sometimes',
                'required',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,pup_webmail,' . $user->id,
                function (string $attribute, mixed $value, \Closure $fail): void {
                    if (!\App\Models\User::isPupWebmail((string) $value)) {
                        $fail('PUP Webmail must end in @iskolarngbayan.pup.edu.ph');
                    }
                },
            ],
            'personal_email' => [
                'nullable',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,personal_email,' . $user->id,
                function (string $attribute, mixed $value, \Closure $fail) use ($effectiveEmail): void {
                    $clean = strtolower(trim((string) $value));
                    if ($clean === '') {
                        return;
                    }
                    if ($clean === $effectiveEmail) {
                        $fail('Personal email must be different from your PUP Webmail.');
                        return;
                    }
                    if (\App\Models\User::isPupWebmail($clean)) {
                        $fail('Personal email cannot use a PUP webmail domain.');
                    }
                },
            ],
            'notification_email_preference' => [
                'sometimes',
                'required',
                'string',
                'in:pup_webmail,personal_email',
                function (string $attribute, mixed $value, \Closure $fail) use ($effectivePersonal): void {
                    if ($value === \App\Models\User::NOTIF_PREF_PERSONAL_EMAIL && empty($effectivePersonal)) {
                        $fail('Please enter a valid personal email before selecting Personal Email for notifications.');
                    }
                },
            ],
            'avatar' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:30720'],
        ], [
            'full_name.required' => 'Full name is required.',
            'full_name.min' => 'Please enter a valid full name (at least 2 characters).',
            'student_number.required' => 'Student number is required.',
            'student_number.regex' => 'Invalid format. Use format: YEAR-00000-BN-0 (e.g. 2024-00010-BN-0).',
            'student_number.unique' => 'This student number is already registered to another account.',
            'email.required' => 'PUP Webmail is required.',
            'email.email' => 'Please enter a valid PUP Webmail address.',
            'email.unique' => 'This PUP Webmail is already used by another account.',
            'personal_email.email' => 'Please enter a valid personal email address.',
            'personal_email.unique' => 'This personal email is already linked to another account.',
            'notification_email_preference.in' => 'Invalid notification email preference.',
            'avatar.image' => 'The profile photo must be a valid image file.',
            'avatar.mimes' => 'The profile photo must be a JPG, PNG, or WEBP image.',
            'avatar.max' => 'The image must not exceed 30MB.',
        ]);

        $user->full_name = trim($validated['full_name']);
        $user->student_number = strtoupper(trim($validated['student_number']));
        if (array_key_exists('email', $validated)) {
            $user->email = strtolower(trim($validated['email']));
        }
        if ($request->has('personal_email')) {
            $user->personal_email = $validated['personal_email'] ? strtolower(trim((string) $validated['personal_email'])) : null;
        }
        if (array_key_exists('notification_email_preference', $validated)) {
            $user->notification_email_preference = $validated['notification_email_preference'];
        }
        // Safe fallback if personal_email was cleared
        if (empty($user->personal_email)) {
            $user->notification_email_preference = \App\Models\User::NOTIF_PREF_PUP_WEBMAIL;
        }

        $avatarUrl = null;
        $oldPublicId = $user->profile_picture_public_id;
        $oldUrl = $user->profile_picture_url;

        if ($request->hasFile('avatar')) {
            try {
                $imageUploadService = $this->resolveImageUploadService();
                $result = $imageUploadService->uploadAvatar($request->file('avatar'));
                $user->profile_picture_url = $result['secure_url'];
                $user->profile_picture_public_id = $result['public_id'];
                $avatarUrl = $result['secure_url'];

                // On Replace: delete previous Cloudinary avatar after new upload succeeds
                if (!empty($oldPublicId) || !empty($oldUrl)) {
                    $imageUploadService->deleteImage($oldPublicId, $oldUrl);
                }
            } catch (\Throwable $e) {
                if ($request->wantsJson()) {
                    return response()->json([
                        'message' => config('app.debug')
                            ? 'Failed to upload profile picture to Cloudinary: ' . $e->getMessage()
                            : 'Failed to upload profile picture. Please try again.',
                    ], 500);
                }
                return back()->withErrors([
                    'avatar' => config('app.debug')
                        ? 'Failed to upload image to Cloudinary: ' . $e->getMessage()
                        : 'Failed to upload profile picture. Please try again.',
                ]);
            }
        } elseif ($request->boolean('remove_avatar') || $request->input('remove_avatar') === '1') {
            // On Remove: delete existing image from Cloudinary, then set both URL and public_id to null
            if (!empty($oldPublicId) || !empty($oldUrl)) {
                $this->resolveImageUploadService()->deleteImage($oldPublicId, $oldUrl);
            }
            $user->profile_picture_url = null;
            $user->profile_picture_public_id = null;
            $avatarUrl = asset('images/member-placeholder.svg');
        }

        $user->save();
        Auth::setUser($user);
        \App\Auth\CachedEloquentUserProvider::clearCache($user->id);
        \Illuminate\Support\Facades\Cache::forget('active_users_composer_list');

        if ($request->wantsJson()) {
            $effectiveAvatar = $avatarUrl ?? $user->profile_picture_url ?? $user->avatar_url;
            return response()->json([
                'message' => 'Profile updated successfully',
                'profile_picture_url' => $user->profile_picture_url,
                'public_id' => $user->profile_picture_public_id,
                'profile_picture_public_id' => $user->profile_picture_public_id,
                'user' => [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'student_number' => $user->student_number,
                    'email' => $user->email,
                    'personal_email' => $user->personal_email,
                    'notification_email_preference' => $user->notification_email_preference ?: \App\Models\User::NOTIF_PREF_PUP_WEBMAIL,
                    'role' => $user->role ? $user->role->role_name : null,
                    'avatar_url' => $effectiveAvatar,
                    'avatarUrl' => $effectiveAvatar,
                    'avatar' => $effectiveAvatar,
                    'profile_picture_url' => $user->profile_picture_url,
                    'profile_picture_public_id' => $user->profile_picture_public_id,
                ]
            ]);
        }

        return back()->with('success', 'Profile updated successfully');
    }

    /**
     * Upload user profile avatar to Cloudinary.
     * Validates image (image|mimes:jpeg,png,jpg,webp|max:30720),
     * uploads via ImageUploadService, saves URL to user, and returns JSON.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function uploadAvatar(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if ($denied = $this->rejectForeignUserScope($request, $user)) {
            return $denied;
        }

        // Support both 'image' and 'avatar' parameter names (default to 'image')
        $field = ($request->hasFile('avatar') || $request->has('avatar')) ? 'avatar' : 'image';

        $request->validate([
            $field => ['required', 'image', 'mimes:jpeg,png,jpg,webp', 'max:30720'],
        ], [
            "{$field}.image" => 'The profile photo must be a valid image file.',
            "{$field}.mimes" => 'The profile photo must be a JPG, PNG, or WEBP image.',
            "{$field}.max" => 'The image must not exceed 30MB.',
        ]);

        $file = $request->file($field);

        $oldPublicId = $user->profile_picture_public_id;
        $oldUrl = $user->profile_picture_url;

        try {
            $imageUploadService = $this->resolveImageUploadService();
            $uploadResult = $imageUploadService->uploadAvatar($file);

            $user->profile_picture_url = $uploadResult['secure_url'];
            $user->profile_picture_public_id = $uploadResult['public_id'];
            $user->save();

            // On Replace: delete previous Cloudinary avatar after new upload succeeds
            if (!empty($oldPublicId) || !empty($oldUrl)) {
                $imageUploadService->deleteImage($oldPublicId, $oldUrl);
            }

            Auth::setUser($user);
            \App\Auth\CachedEloquentUserProvider::clearCache($user->id);

            return response()->json([
                'message' => 'Profile picture uploaded successfully.',
                'profile_picture_url' => $uploadResult['secure_url'],
                'public_id' => $uploadResult['public_id'],
                'profile_picture_public_id' => $uploadResult['public_id'],
                'user' => [
                    'id' => $user->id,
                    'full_name' => $user->full_name,
                    'student_number' => $user->student_number,
                    'email' => $user->email,
                    'personal_email' => $user->personal_email,
                    'notification_email_preference' => $user->notification_email_preference ?: \App\Models\User::NOTIF_PREF_PUP_WEBMAIL,
                    'role' => $user->role ? $user->role->role_name : null,
                    'avatar_url' => $uploadResult['secure_url'],
                    'avatarUrl' => $uploadResult['secure_url'],
                    'avatar' => $uploadResult['secure_url'],
                    'profile_picture_url' => $uploadResult['secure_url'],
                    'profile_picture_public_id' => $uploadResult['public_id'],
                ],
            ], 200);
        } catch (\Throwable $e) {
            return response()->json([
                'message' => config('app.debug')
                    ? 'Failed to upload profile picture: ' . $e->getMessage()
                    : 'Failed to upload profile picture. Please try again.',
            ], 500);
        }
    }

    /**
     * Remove user profile avatar from Cloudinary.
     * Deletes existing Cloudinary asset and resets profile_picture_url and profile_picture_public_id.
     *
     * @param Request $request
     * @return \Illuminate\Http\JsonResponse
     */
    public function removeAvatar(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }
        if ($denied = $this->rejectForeignUserScope($request, $user)) {
            return $denied;
        }

        $oldPublicId = $user->profile_picture_public_id;
        $oldUrl = $user->profile_picture_url;

        if (!empty($oldPublicId) || !empty($oldUrl)) {
            $this->resolveImageUploadService()->deleteImage($oldPublicId, $oldUrl);
        }

        $user->profile_picture_url = null;
        $user->profile_picture_public_id = null;
        $user->save();

        Auth::setUser($user);
        \App\Auth\CachedEloquentUserProvider::clearCache($user->id);

        return response()->json([
            'message' => 'Profile picture removed successfully.',
            'profile_picture_url' => null,
            'public_id' => null,
            'profile_picture_public_id' => null,
            'user' => [
                'id' => $user->id,
                'full_name' => $user->full_name,
                'student_number' => $user->student_number,
                'role' => $user->role ? $user->role->role_name : null,
                'avatar_url' => '/images/member-placeholder.svg',
                'avatarUrl' => '/images/member-placeholder.svg',
                'avatar' => '/images/member-placeholder.svg',
                'profile_picture_url' => null,
                'profile_picture_public_id' => null,
            ],
        ], 200);
    }

    public function updatePassword(Request $request)
    {
        /** @var \App\Models\User $user */
        $user = Auth::user();

        if (!$user) {
            if ($request->wantsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
            return redirect()->route('login');
        }
        if ($denied = $this->rejectForeignUserScope($request, $user)) {
            return $denied;
        }
        $user->loadMissing('role');

        if ($request->has('personal_email')) {
            $cleanPersonal = strtolower(trim((string) $request->input('personal_email', '')));
            $request->merge([
                'personal_email' => $cleanPersonal !== '' ? $cleanPersonal : null,
            ]);
        }

        $effectiveEmail = strtolower(trim((string) $user->email));
        $effectivePersonal = $request->has('personal_email')
            ? $request->input('personal_email')
            : ($user->personal_email ? strtolower(trim((string) $user->personal_email)) : null);

        $validated = $request->validate([
            'current_password' => ['required', 'string'],
            'new_password' => [
                'required',
                'string',
                'min:6',
                'confirmed',
                'different:current_password',
                function (string $attribute, mixed $value, \Closure $fail): void {
                    $pw = (string) $value;
                    $missing = [];
                    if (!preg_match('/[A-Z]/', $pw)) $missing[] = 'uppercase letter';
                    if (!preg_match('/[a-z]/', $pw)) $missing[] = 'lowercase letter';
                    if (!preg_match('/[0-9]/', $pw)) $missing[] = 'number';
                    if (!preg_match('/[^A-Za-z0-9\s]/', $pw)) $missing[] = 'symbol';
                    if (!empty($missing)) {
                        $fail('Password must include at least one ' . implode(', ', $missing) . '.');
                    }
                },
            ],
            'personal_email' => [
                'nullable',
                'string',
                'email:rfc',
                'max:255',
                'unique:users,personal_email,' . $user->id,
                function (string $attribute, mixed $value, \Closure $fail) use ($effectiveEmail): void {
                    $clean = strtolower(trim((string) $value));
                    if ($clean === '') {
                        return;
                    }
                    if ($clean === $effectiveEmail) {
                        $fail('Personal email must be different from your PUP Webmail.');
                        return;
                    }
                    if (\App\Models\User::isPupWebmail($clean)) {
                        $fail('Personal email cannot use a PUP webmail domain.');
                    }
                },
            ],
            'notification_email_preference' => [
                'nullable',
                'string',
                'in:pup_webmail,personal_email',
                function (string $attribute, mixed $value, \Closure $fail) use ($effectivePersonal): void {
                    if ($value === \App\Models\User::NOTIF_PREF_PERSONAL_EMAIL && empty($effectivePersonal)) {
                        $fail('Please enter a valid personal email before selecting Personal Email for notifications.');
                    }
                },
            ],
        ], [
            'current_password.required' => 'Current password is required.',
            'new_password.required' => 'New password is required.',
            'new_password.different' => 'The new password must be different from your current password.',
            'new_password.confirmed' => 'New password confirmation does not match.',
            'new_password.min' => 'The new password must be at least 6 characters.',
            'personal_email.email' => 'Please enter a valid personal email address.',
            'personal_email.unique' => 'This personal email is already linked to another account.',
            'notification_email_preference.in' => 'Invalid notification email preference.',
        ]);

        if (!Hash::check($request->current_password, $user->password)) {
            if ($request->wantsJson()) {
                return response()->json([
                    'message' => 'The provided current password does not match our records.',
                    'errors' => [
                        'current_password' => ['The provided current password does not match our records.'],
                    ],
                ], 422);
            }
            return back()->withErrors(['current_password' => 'The provided current password does not match our records.']);
        }

        $user->password = Hash::make($request->new_password);
        $user->recommend_password_change = false;
        if ($request->has('personal_email')) {
            $user->personal_email = $validated['personal_email'] ? strtolower(trim((string) $validated['personal_email'])) : null;
        }
        if (!empty($validated['notification_email_preference'])) {
            $user->notification_email_preference = $validated['notification_email_preference'];
        }
        if (empty($user->personal_email)) {
            $user->notification_email_preference = \App\Models\User::NOTIF_PREF_PUP_WEBMAIL;
        }
        $user->save();
        Auth::setUser($user);
        \App\Auth\CachedEloquentUserProvider::clearCache($user->id);
        \Illuminate\Support\Facades\Cache::forget('active_users_composer_list');

        if ($request->wantsJson()) {
            return response()->json([
                'message' => 'Password updated successfully',
                'user' => (new AuthController())->formatUserData($user),
                'auth_token' => app(\App\Services\SignedAuthTokenService::class)->issue($user),
            ]);
        }

        return back()->with('success', 'Password updated successfully');
    }

    public function dismissPasswordPrompt(Request $request)
    {
        /** @var \App\Models\User|null $user */
        $user = Auth::user();

        if (!$user) {
            return response()->json(['message' => 'Unauthenticated.'], 401);
        }

        if ($user->recommend_password_change) {
            $user->recommend_password_change = false;
            $user->save();
        }

        $user->loadMissing('role');
        Auth::setUser($user);
        \App\Auth\CachedEloquentUserProvider::clearCache($user->id);

        return response()->json([
            'success' => true,
            'user' => (new AuthController())->formatUserData($user),
        ]);
    }
}

