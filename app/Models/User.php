<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    protected static function booted(): void
    {
        $flushPublicDirectory = static function (): void {
            app(\App\Services\PublicationOfficerService::class)->clearCache();
        };

        static::saved($flushPublicDirectory);
        static::deleted($flushPublicDirectory);
    }

    /**
     * The relationships that should always be eager loaded.
     *
     * @var list<string>
     */
    protected $with = ['role'];

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    public const NOTIF_PREF_PUP_WEBMAIL = 'pup_webmail';
    public const NOTIF_PREF_PERSONAL_EMAIL = 'personal_email';

    /**
     * Allowed official PUP webmail domain suffixes (case-insensitive).
     *
     * @var list<string>
     */
    public const PUP_WEBMAIL_DOMAINS = [
        '@iskolarngbayan.pup.edu.ph',
        '@pup.edu.ph',
    ];

    protected $fillable = [
        'role_id',
        'student_number',
        'full_name',
        'pup_webmail',
        'email',
        'personal_email',
        'notification_email_preference',
        'password',
        'profile_picture_url',
        'profile_picture_public_id',
        'avatar',
        'avatar_url',
        'account_status',
        'recommend_password_change',
    ];

    /**
     * The accessors to append to the model's array form.
     *
     * @var list<string>
     */
    protected $appends = [
        'avatar_url',
        'avatar',
    ];

    /**
     * The attributes that should be hidden for serialization.
     *
     * @var list<string>
     */
    protected $hidden = [
        'password',
        'remember_token',
    ];

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
            'recommend_password_change' => 'boolean',
        ];
    }

    public function role()
    {
        return $this->belongsTo(Role::class);
    }

    public function activityLogs()
    {
        return $this->hasMany(ActivityLog::class);
    }

    public function uploadedImages(): HasMany
    {
        return $this->hasMany(ArticleImage::class, 'uploader_id');
    }

    public function approvedImages(): HasMany
    {
        return $this->hasMany(ArticleImage::class, 'approved_by');
    }

    public function approvedArticles(): HasMany
    {
        return $this->hasMany(Article::class, 'approved_by');
    }

    public function coAuthoredArticles(): BelongsToMany
    {
        return $this->belongsToMany(Article::class, 'article_authors')
            ->withTimestamps();
    }

    public function financialRecords(): HasMany
    {
        return $this->hasMany(FinancialRecord::class, 'uploader_id');
    }

    /**
     * Check whether an email belongs to an official PUP webmail domain.
     */
    public static function isPupWebmail(?string $email): bool
    {
        $normalized = strtolower(trim((string) ($email ?? '')));
        if ($normalized === '' || filter_var($normalized, FILTER_VALIDATE_EMAIL) === false) {
            return false;
        }

        foreach (self::PUP_WEBMAIL_DOMAINS as $suffix) {
            if (str_ends_with($normalized, $suffix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * Resolve the routine real-time notification email address based on the user's preference,
     * safely falling back to PUP Webmail (`email`) when `personal_email` is empty.
     */
    public function resolveNotificationEmail(): string
    {
        $pref = strtolower(trim((string) ($this->notification_email_preference ?? self::NOTIF_PREF_PUP_WEBMAIL)));
        $personal = strtolower(trim((string) ($this->personal_email ?? '')));

        if (
            $pref === self::NOTIF_PREF_PERSONAL_EMAIL
            && $personal !== ''
            && filter_var($personal, FILTER_VALIDATE_EMAIL) !== false
        ) {
            return $personal;
        }

        return strtolower(trim((string) ($this->email ?? '')));
    }

    /**
     * Resolve the optional CC address for automated scheduled digests (Weekly/Monthly/Yearly).
     * Always dual-delivers when a distinct valid personal_email is set.
     */
    public function getDigestCcEmail(): ?string
    {
        $personal = strtolower(trim((string) ($this->personal_email ?? '')));
        $primary = strtolower(trim((string) ($this->email ?? '')));

        if ($personal !== '' && $personal !== $primary && filter_var($personal, FILTER_VALIDATE_EMAIL) !== false) {
            return $personal;
        }

        return null;
    }

    /**
     * Determine if the user account is deactivated.
     */
    public function isDeactivated(): bool
    {
        return strtolower(trim((string) ($this->account_status ?? ''))) === 'deactivated';
    }

    /**
     * Determine if the user account is active.
     */
    public function isActive(): bool
    {
        return !$this->isDeactivated();
    }

    public function getEmailAttribute(): ?string
    {
        return $this->attributes['pup_webmail'] ?? null;
    }

    public function setEmailAttribute($value): void
    {
        $this->attributes['pup_webmail'] = $value;
    }

    public function getEmailForPasswordReset(): string
    {
        return (string) ($this->attributes['pup_webmail'] ?? '');
    }

    public function routeNotificationForMail($notification = null): string
    {
        return (string) ($this->attributes['pup_webmail'] ?? '');
    }

    public function getAvatarAttribute()
    {
        return $this->attributes['profile_picture_url'] ?? $this->getAvatarUrlAttribute();
    }

    public function setAvatarAttribute($value)
    {
        $this->attributes['profile_picture_url'] = $value;
    }

    public function setAvatarUrlAttribute($value)
    {
        $this->attributes['profile_picture_url'] = $value;
    }

    /**
     * Optimizes Cloudinary image URLs with automatic format, quality, and sizing.
     */
    public static function optimizeCloudinaryUrl(?string $url, string $transformation = 'w_300,c_limit,f_auto,q_auto'): ?string
    {
        if (!$url || !str_contains($url, 'res.cloudinary.com') || !str_contains($url, '/upload/')) {
            return $url;
        }
        if (str_contains($url, 'f_auto') || str_contains($url, 'q_auto')) {
            return $url;
        }
        return str_replace('/upload/', '/upload/' . $transformation . '/', $url);
    }

    public function getAvatarUrlAttribute()
    {
        $url = $this->profile_picture_url;
        if (!$url) {
            return asset('images/member-placeholder.svg');
        }
        if (str_starts_with($url, 'http://') || str_starts_with($url, 'https://')) {
            return static::optimizeCloudinaryUrl($url, 'w_300,c_limit,f_auto,q_auto');
        }
        if (str_starts_with($url, 'storage/')) {
            return asset($url);
        }
        return asset('storage/' . $url);
    }
}
