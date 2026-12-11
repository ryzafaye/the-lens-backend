<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;

class RolePermissionService
{
    public const STAFFER_ROLE = 'Staffer';

    /**
     * Exact 18 official officer positions.
     *
     * @var list<string>
     */
    public const OFFICER_ROLES = [
        'President',
        'Executive Vice President',
        'Secretary',
        'Associate Secretary',
        'Treasurer',
        'Auditor',
        'Public Relations Officer',
        'Editor-in-Chief',
        'Associate Editor-in-Chief',
        'News Head',
        'Literary Head',
        'Feature Head',
        'Science and Technology Head',
        'Documentary and Podcast Head',
        'Media and Public Communications Head',
        'Associate Media and Public Communications Head',
        'Photojournalist Head',
        'Cartoonist Head',
    ];

    /**
     * All 19 valid system roles (18 Officers + 1 Staffer).
     *
     * @var list<string>
     */
    public const ALL_ROLES = [
        ...self::OFFICER_ROLES,
        self::STAFFER_ROLE,
    ];

    /**
     * Roles allowed to access Account / User Management.
     *
     * @var list<string>
     */
    public const ACCOUNT_MANAGER_ROLES = [
        'President',
        'Executive Vice President',
        'Secretary',
        'Associate Secretary',
    ];

    /**
     * Roles allowed to manage Transparency Documents.
     *
     * @var list<string>
     */
    public const TRANSPARENCY_ROLES = [
        'Treasurer',
        'Auditor',
    ];

    /**
     * Roles allowed to view and mark Feedback to the Editor.
     *
     * @var list<string>
     */
    public const FEEDBACK_ROLES = [
        'President',
        'Executive Vice President',
        'Editor-in-Chief',
        'Associate Editor-in-Chief',
    ];

    /**
     * Roles allowed to view and dispatch performance reports.
     *
     * @var list<string>
     */
    public const REPORT_DISPATCH_ROLES = [
        'President',
        'Executive Vice President',
    ];

    public static function resolveRoleName(?User $user): string
    {
        if (!$user) {
            return '';
        }

        if (!$user->relationLoaded('role') || $user->role === null) {
            $user->load('role');
        }

        $roleName = trim((string) ($user->role?->role_name ?? ''));
        if ($roleName === '' && is_string($user->getAttribute('role'))) {
            $roleName = trim((string) $user->getAttribute('role'));
        }

        if (strcasecmp($roleName, 'Vice President') === 0) {
            return 'Executive Vice President';
        }

        return $roleName;
    }

    public static function isOfficer(?User $user): bool
    {
        $roleName = self::resolveRoleName($user);
        if ($roleName === '') {
            return false;
        }

        foreach (self::OFFICER_ROLES as $officerRole) {
            if (strcasecmp($roleName, $officerRole) === 0) {
                return true;
            }
        }

        return false;
    }

    public static function isStaffer(?User $user): bool
    {
        return strcasecmp(self::resolveRoleName($user), self::STAFFER_ROLE) === 0;
    }

    public static function canManageAccounts(?User $user): bool
    {
        return self::hasRoleIn($user, self::ACCOUNT_MANAGER_ROLES);
    }

    public static function canManageTransparency(?User $user): bool
    {
        return self::hasRoleIn($user, self::TRANSPARENCY_ROLES);
    }

    public static function canViewFeedback(?User $user): bool
    {
        return self::hasRoleIn($user, self::FEEDBACK_ROLES);
    }

    public static function canSendReports(?User $user): bool
    {
        return self::hasRoleIn($user, self::REPORT_DISPATCH_ROLES);
    }

    /**
     * @param list<string> $allowedRoles
     */
    public static function hasRoleIn(?User $user, array $allowedRoles): bool
    {
        $roleName = self::resolveRoleName($user);
        if ($roleName === '') {
            return false;
        }

        foreach ($allowedRoles as $allowed) {
            if (strcasecmp($roleName, $allowed) === 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array<string, bool>
     */
    public static function permissionsForUser(?User $user): array
    {
        $isOfficer = self::isOfficer($user);
        $isStaffer = self::isStaffer($user);

        return [
            'isOfficer' => $isOfficer,
            'isStaffer' => $isStaffer,
            'canDirectPublish' => $isOfficer,
            'canReviewStafferSubmissions' => $isOfficer,
            'canManageArticles' => $isOfficer,
            'canViewActivityLogs' => $isOfficer,
            'canManageAccounts' => $isOfficer && self::canManageAccounts($user),
            'canManageTransparency' => $isOfficer && self::canManageTransparency($user),
            'canViewFeedback' => $isOfficer && self::canViewFeedback($user),
            'canSendReports' => $isOfficer && self::canSendReports($user),
            'canSubmitArticle' => $isStaffer,
        ];
    }
}
