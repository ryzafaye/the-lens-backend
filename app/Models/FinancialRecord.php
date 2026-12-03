<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class FinancialRecord extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'financial_records';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'uploader_id',
        'title',
        'school_year',
        'file_name',
        'file_url',
        'public_id',
        'resource_type',
    ];

    /**
     * Normalize a school year string (e.g. "S.Y. 2026 - 2027") into canonical "YYYY-YYYY".
     * Returns null when the input is not a valid consecutive school year pair.
     */
    public static function normalizeSchoolYear(?string $input): ?string
    {
        if (! is_string($input)) {
            return null;
        }

        $clean = trim($input);
        $clean = preg_replace('/^(?:s\.?y\.?|a\.?y\.?)\s*/i', '', $clean) ?? '';
        $clean = str_replace(["\u{2013}", "\u{2014}", "\u{2212}"], '-', $clean);
        $clean = trim($clean);

        if (! preg_match('/^(\d{4})\s*-\s*(\d{4})$/', $clean, $matches)) {
            return null;
        }

        $start = (int) $matches[1];
        $end = (int) $matches[2];

        if ($start < 2024 || $start > 2100 || $end !== $start + 1) {
            return null;
        }

        return $start . '-' . $end;
    }

    /**
     * Parse and validate a Google Docs document URL into view-only, preview, and PDF export links.
     *
     * @return array{doc_id: string, is_published: bool, canonical_url: string, preview_url: string, open_url: string, download_url: ?string}|null
     */
    public static function parseGoogleDocUrl(?string $url): ?array
    {
        if (! is_string($url)) {
            return null;
        }

        $trimmed = trim($url);
        if ($trimmed === '') {
            return null;
        }

        $parts = parse_url($trimmed);
        if (! is_array($parts)) {
            return null;
        }

        $scheme = strtolower((string) ($parts['scheme'] ?? ''));
        $host = strtolower((string) ($parts['host'] ?? ''));
        $path = (string) ($parts['path'] ?? '');

        if (! in_array($scheme, ['http', 'https'], true) || $host !== 'docs.google.com') {
            return null;
        }

        // Published Google Doc ("Publish to the web"): /document/d/e/<id>/pub
        if (preg_match('#^/document/d/e/([A-Za-z0-9_-]{12,})(?:/(.*))?$#', $path, $matches)) {
            $pubId = $matches[1];
            $base = "https://docs.google.com/document/d/e/{$pubId}/pub";

            return [
                'doc_id' => 'e/' . $pubId,
                'is_published' => true,
                'canonical_url' => $base,
                'preview_url' => $base . '?embedded=true',
                'open_url' => $base,
                'download_url' => null,
            ];
        }

        // Standard Google Doc link: /document/d/<id>/edit | /view | /preview | /export
        if (preg_match('#^/document/(?:u/\d+/)?d/([A-Za-z0-9_-]{10,})(?:/(.*))?$#', $path, $matches)) {
            $docId = $matches[1];
            if ($docId === 'e') {
                return null;
            }

            $base = "https://docs.google.com/document/d/{$docId}";

            return [
                'doc_id' => $docId,
                'is_published' => false,
                'canonical_url' => $base . '/view',
                'preview_url' => $base . '/preview',
                'open_url' => $base . '/view',
                'download_url' => $base . '/export?format=pdf',
            ];
        }

        return null;
    }

    public function toTransparencyArray(): array
    {
        $parsed = self::parseGoogleDocUrl($this->file_url);
        $timestamp = $this->updated_at ?? $this->created_at;

        return [
            'id' => (string) $this->id,
            'school_year' => $this->school_year,
            'title' => $this->title,
            'file_name' => $this->file_name ?: ($parsed ? 'Google Docs Document' : 'Financial Document'),
            'file_url' => $parsed['open_url'] ?? $this->file_url,
            'preview_url' => $parsed['preview_url'] ?? $this->file_url,
            'open_url' => $parsed['open_url'] ?? $this->file_url,
            'download_url' => $parsed ? $parsed['download_url'] : $this->file_url,
            'doc_id' => $parsed['doc_id'] ?? $this->public_id,
            'is_google_doc' => $parsed !== null,
            'public_id' => $this->public_id,
            'resource_type' => $this->resource_type ?: ($parsed ? 'google_doc' : 'raw'),
            'uploader' => $this->uploader ? [
                'id' => (string) $this->uploader->id,
                'name' => $this->uploader->full_name,
                'role' => $this->uploader->role->role_name ?? 'Officer',
                'avatar_url' => $this->uploader->avatar_url,
            ] : null,
            'created_at' => $this->created_at ? $this->created_at->toISOString() : null,
            'updated_at' => $this->updated_at ? $this->updated_at->toISOString() : null,
            'formatted_date' => $timestamp
                ? $timestamp->copy()->timezone('Asia/Manila')->format('M d, Y h:i A')
                : null,
        ];
    }

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'created_at' => 'datetime',
        'updated_at' => 'datetime',
    ];

    /**
     * Invalidate cached transparency and dashboard metrics whenever financial records change.
     */
    protected static function booted(): void
    {
        static::saved(function () {
            try {
                \Illuminate\Support\Facades\Cache::forget('public_transparency_records');
                \Illuminate\Support\Facades\Cache::forget('officer:dashboard');
                Article::forgetRegisteredCacheKeys('cache_registry:officer_activity_logs');
            } catch (\Throwable $e) {}
        });

        static::deleted(function () {
            try {
                \Illuminate\Support\Facades\Cache::forget('public_transparency_records');
                \Illuminate\Support\Facades\Cache::forget('officer:dashboard');
                Article::forgetRegisteredCacheKeys('cache_registry:officer_activity_logs');
            } catch (\Throwable $e) {}
        });
    }

    /**
     * The officer who uploaded this financial record.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }
}
