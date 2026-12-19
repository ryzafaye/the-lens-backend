<?php

namespace App\Services;

use App\Models\Article;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

class ArticleBodyStorageService
{
    public const DISK = 'supabase';
    public const SEARCH_TEXT_MAX_LENGTH = 500;

    /**
     * Build the deterministic private storage path for an article's HTML body.
     */
    public function storagePathFor(Article $article): string
    {
        if (!$article->id) {
            throw new InvalidArgumentException('Article must be persisted with an ID before storing its body.');
        }

        return "articles/{$article->id}.html";
    }

    /**
     * Cap plain text cleanly on a word boundary so PostgreSQL search_text never exceeds the limit.
     */
    public function capSearchText(?string $text, int $maxLength = self::SEARCH_TEXT_MAX_LENGTH): string
    {
        $normalized = trim((string) preg_replace('/\s+/u', ' ', (string) $text));
        if ($normalized === '' || mb_strlen($normalized, 'UTF-8') <= $maxLength) {
            return $normalized;
        }

        $slice = mb_substr($normalized, 0, $maxLength, 'UTF-8');
        $lastSpace = mb_strrpos($slice, ' ', 0, 'UTF-8');
        if ($lastSpace !== false && $lastSpace >= (int) floor($maxLength * 0.6)) {
            $slice = mb_substr($slice, 0, $lastSpace, 'UTF-8');
        }

        return rtrim($slice);
    }

    /**
     * Extract a short normalized plain-text lead snippet (max 500 chars) from article HTML for SQL search.
     */
    public function extractSearchText(?string $html): string
    {
        if ($html === null || trim($html) === '') {
            return '';
        }

        $text = preg_replace('/<(script|style)\b[^>]*>[\s\S]*?<\/\1>/i', ' ', $html) ?? $html;
        $text = preg_replace('/<(?:br\s*\/?|\/(?:p|div|li|h[1-6]|blockquote|tr))>/i', ' ', $text) ?? $text;
        $text = strip_tags($text);
        $text = html_entity_decode($text, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $text = str_replace("\u{00A0}", ' ', $text);
        $text = preg_replace('/\s+/u', ' ', $text) ?? $text;

        return $this->capSearchText($text);
    }

    /**
     * Upload sanitized HTML body to Supabase private S3 bucket, update body_storage_path & search_text,
     * and clear the legacy DB content column only after the upload succeeds.
     */
    public function saveBody(Article $article, string $html, bool $clearLegacyContent = true): string
    {
        if (!$article->id) {
            throw new InvalidArgumentException('Article must have an ID before saving body to storage.');
        }

        if (preg_match('/data:image\/[a-z0-9.+-]+;base64,/i', $html)) {
            Log::warning('Inline base64 data:image content detected in article body.', [
                'article_id' => $article->id,
            ]);
        }

        $cleanHtml = Article::cleanArticleBodyText($html);
        $searchText = $this->extractSearchText($cleanHtml);
        $path = $this->storagePathFor($article);

        try {
            $written = Storage::disk(self::DISK)->put($path, $cleanHtml, [
                'visibility' => 'private',
                'ContentType' => 'text/html; charset=utf-8',
                'CacheControl' => 'no-cache, no-store, must-revalidate',
            ]);

            if ($written === false) {
                throw new RuntimeException('Storage driver returned false while writing article body.');
            }
        } catch (Throwable $e) {
            Log::error('Failed to upload article body to Supabase storage.', [
                'article_id' => $article->id,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);

            throw new RuntimeException('Failed to save article body to cloud storage.', 0, $e);
        }

        $article->body_storage_path = $path;
        $article->search_text = $searchText !== '' ? $searchText : null;

        if ($clearLegacyContent) {
            $article->content = null;
        }

        $article->save();

        return $path;
    }

    /**
     * Retrieve article HTML body from Supabase Storage when migrated, or transparently fall back
     * to the legacy DB content column for unmigrated rows.
     */
    public function getBody(Article $article): string
    {
        $path = $article->body_storage_path;

        if (!empty($path)) {
            try {
                $body = Storage::disk(self::DISK)->get($path);
            } catch (Throwable $e) {
                Log::error('Failed to read article body from Supabase storage.', [
                    'article_id' => $article->id,
                    'path' => $path,
                    'error' => $e->getMessage(),
                ]);

                throw new RuntimeException('Failed to load article body from cloud storage.', 0, $e);
            }

            if ($body === null) {
                Log::error('Article body file missing in Supabase storage.', [
                    'article_id' => $article->id,
                    'path' => $path,
                    'error' => 'Object not found on disk.',
                ]);

                throw new RuntimeException("Article body file missing in cloud storage ({$path}).");
            }

            return (string) $body;
        }

        return (string) ($article->content ?? '');
    }

    /**
     * Permanently delete the stored HTML body object from Supabase Storage.
     */
    public function deleteBody(Article $article): void
    {
        $path = $article->body_storage_path;
        if (empty($path)) {
            return;
        }

        try {
            Storage::disk(self::DISK)->delete($path);
        } catch (Throwable $e) {
            Log::error('Failed to delete article body from Supabase storage.', [
                'article_id' => $article->id,
                'path' => $path,
                'error' => $e->getMessage(),
            ]);
        }
    }
}
