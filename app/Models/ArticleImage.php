<?php

declare(strict_types=1);

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ArticleImage extends Model
{
    use HasFactory;

    /**
     * The table associated with the model.
     *
     * @var string
     */
    protected $table = 'article_images';

    /**
     * The attributes that are mass assignable.
     *
     * @var list<string>
     */
    protected $fillable = [
        'article_id',
        'title',
        'credit',
        'uploader_id',
        'approved_by',
        'file_type',
        'file_url',
        'public_id',
        'is_cover',
    ];

    /**
     * The attributes that should be cast.
     *
     * @var array<string, string>
     */
    protected $casts = [
        'is_cover' => 'boolean',
    ];

    /**
     * Appended attributes for API and JSON serialization.
     *
     * @var list<string>
     */
    protected $appends = [
        'formatted_date',
        'artist_name',
    ];

    /**
     * Relationship: The article this image belongs to.
     */
    public function article(): BelongsTo
    {
        return $this->belongsTo(Article::class, 'article_id');
    }

    /**
     * Relationship: The user who uploaded the image.
     */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploader_id');
    }

    /**
     * Relationship: The officer who approved the image.
     */
    public function approver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'approved_by');
    }

    /**
     * Formatted date accessor.
     */
    public function getFormattedDateAttribute(): string
    {
        return $this->created_at ? $this->created_at->format('M d, Y') : date('M d, Y');
    }

    /**
     * Artist / Uploader Name accessor.
     */
    public function getArtistNameAttribute(): string
    {
        $customCredit = trim((string) ($this->credit ?? ''));
        if ($customCredit !== '') {
            return $customCredit;
        }

        return $this->uploader?->full_name ?? 'Editorial Contributor';
    }

    /**
     * Scope: Assigned covers.
     */
    public function scopeCovers(Builder $query): Builder
    {
        return $query->where('is_cover', true);
    }
}
