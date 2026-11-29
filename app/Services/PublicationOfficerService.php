<?php

declare(strict_types=1);

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

class PublicationOfficerService
{
    /**
     * Standard hierarchy and display order for Executive Board officers.
     */
    public const EXECUTIVE_ROLE_ORDER = [
        'President' => 1,
        'Executive Vice President' => 2,
        'Vice President' => 2,
        'Secretary' => 3,
        'Associate Secretary' => 4,
        'Treasurer' => 5,
        'Auditor' => 6,
        'Public Relations Officer' => 7,
    ];

    /**
     * Retrieve public officers for the Publication Officers / Executive Board section.
     * Caches the output using Cache::remember for fast response times.
     * Strictly exposes only safe public attributes.
     *
     * @return array{officers: array<int, array{id: int, name: string, full_name: string, role: string, position: string, board: string, sort_order: int, profile_picture_url: ?string, avatar: ?string}>, count: int}
     */
    public function getPublicOfficers(): array
    {
        return Cache::remember('public_publication_officers_v2', 3600, function () {
            $roleNames = array_keys(self::EXECUTIVE_ROLE_ORDER);

            $users = User::with('role')
                ->whereHas('role', function ($query) use ($roleNames) {
                    $query->whereIn('role_name', $roleNames);
                })
                ->where(function ($query) {
                    $query->whereRaw("LOWER(COALESCE(account_status, 'active')) = 'active'");
                })
                ->get();

            $officers = $users->map(function (User $user) {
                $roleName = $user->role->role_name ?? 'Officer';
                $sortOrder = self::EXECUTIVE_ROLE_ORDER[$roleName] ?? 99;

                $profilePic = $user->profile_picture_url;
                $optimizedPic = null;
                if ($profilePic) {
                    $optimizedPic = User::optimizeCloudinaryUrl($profilePic, 'w_300,c_limit,f_auto,q_auto');
                }

                return [
                    'id' => (int) $user->id,
                    'name' => (string) $user->full_name,
                    'full_name' => (string) $user->full_name,
                    'role' => $roleName,
                    'position' => $roleName,
                    'board' => 'Executive Board',
                    'sort_order' => $sortOrder,
                    'profile_picture_url' => $optimizedPic,
                    'avatar' => $optimizedPic,
                ];
            })
            ->sortBy('sort_order')
            ->values()
            ->all();

            return [
                'officers' => $officers,
                'count' => count($officers),
            ];
        });
    }

    public const SECTION_HEAD_ROLE_ORDER = [
        'Editor-in-Chief' => 1,
        'Associate Editor-in-Chief' => 2,
        'News Head' => 3,
        'Science and Technology Head' => 4,
        'Feature Head' => 5,
        'Literary Head' => 6,
        'Documentary and Podcast Head' => 7,
        'Media and Public Communications Head' => 8,
        'Associate Media and Public Communications Head' => 9,
        'Photojournalist Head' => 10,
        'Cartoonist Head' => 11,
    ];

    public const CARTOONIST_MEDIA_ROLE_ORDER = [
        'Cartoonist' => 1,
        'Media Team' => 2,
        'Photojournalist' => 3,
    ];

    /**
     * Retrieve full publication directory grouped into:
     * Executives, Section Heads, Writer, and Cartoonist / Media.
     *
     * @return array{groups: array<int, array{key: string, label: string, members: array<int, array<string, mixed>>}>, total: int}
     */
    public function getPublicMembersDirectory(): array
    {
        return Cache::remember('public_members_directory_v1', 3600, function () {
            $users = User::with('role')
                ->where(function ($query) {
                    $query->whereRaw("LOWER(COALESCE(account_status, 'active')) = 'active'");
                })
                ->get();

            $articleCounts = \App\Models\Article::query()
                ->selectRaw('user_id, count(*) as cnt')
                ->where('status', 'Published')
                ->whereIn('user_id', $users->pluck('id')->all())
                ->groupBy('user_id')
                ->pluck('cnt', 'user_id');

            $buckets = [
                'executives' => ['key' => 'executives', 'label' => 'Executives', 'members' => []],
                'section_heads' => ['key' => 'section_heads', 'label' => 'Section Heads', 'members' => []],
                'writer' => ['key' => 'writer', 'label' => 'Writer', 'members' => []],
                'cartoonist_media' => ['key' => 'cartoonist_media', 'label' => 'Cartoonist / Media', 'members' => []],
            ];

            foreach ($users as $user) {
                $roleName = trim((string) ($user->role->role_name ?? ''));
                if ($roleName === '') {
                    continue;
                }

                $groupKey = $this->resolveDirectoryGroup($roleName);
                $sortOrder = $this->resolveRoleSortOrder($groupKey, $roleName);
                $profilePic = $user->profile_picture_url;
                $optimizedPic = $profilePic
                    ? User::optimizeCloudinaryUrl($profilePic, 'w_300,c_limit,f_auto,q_auto')
                    : null;

                $buckets[$groupKey]['members'][] = [
                    'id' => (int) $user->id,
                    'name' => (string) $user->full_name,
                    'full_name' => (string) $user->full_name,
                    'role' => $roleName,
                    'position' => $roleName,
                    'group' => $buckets[$groupKey]['label'],
                    'sort_order' => $sortOrder,
                    'articles_count' => (int) ($articleCounts[$user->id] ?? 0),
                    'profile_picture_url' => $optimizedPic,
                    'avatar' => $optimizedPic,
                ];
            }

            $groups = [];
            $total = 0;

            foreach ($buckets as $bucket) {
                usort($bucket['members'], function (array $a, array $b): int {
                    $orderCmp = $a['sort_order'] <=> $b['sort_order'];
                    if ($orderCmp !== 0) {
                        return $orderCmp;
                    }
                    return strcasecmp($a['full_name'], $b['full_name']);
                });

                $total += count($bucket['members']);
                $groups[] = $bucket;
            }

            return [
                'groups' => $groups,
                'total' => $total,
            ];
        });
    }

    protected function resolveDirectoryGroup(string $roleName): string
    {
        if (isset(self::EXECUTIVE_ROLE_ORDER[$roleName])) {
            return 'executives';
        }

        if (isset(self::SECTION_HEAD_ROLE_ORDER[$roleName])
            || str_contains(strtolower($roleName), 'head')
            || str_contains(strtolower($roleName), 'editor')) {
            return 'section_heads';
        }

        if (strcasecmp($roleName, 'Writer') === 0) {
            return 'writer';
        }

        return 'cartoonist_media';
    }

    protected function resolveRoleSortOrder(string $groupKey, string $roleName): int
    {
        return match ($groupKey) {
            'executives' => self::EXECUTIVE_ROLE_ORDER[$roleName] ?? 99,
            'section_heads' => self::SECTION_HEAD_ROLE_ORDER[$roleName] ?? 99,
            'writer' => 1,
            default => self::CARTOONIST_MEDIA_ROLE_ORDER[$roleName] ?? 99,
        };
    }

    /**
     * Clear the public officers cache.
     */
    public function clearCache(): void
    {
        Cache::forget('public_publication_officers_v2');
        Cache::forget('public_members_directory_v1');
    }
}
