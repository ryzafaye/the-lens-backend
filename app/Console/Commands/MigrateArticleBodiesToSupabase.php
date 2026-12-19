<?php

namespace App\Console\Commands;

use App\Models\Article;
use App\Services\ArticleBodyStorageService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;
use Throwable;

class MigrateArticleBodiesToSupabase extends Command
{
    protected $signature = 'articles:migrate-bodies-to-supabase
        {--dry-run : Report how many articles would be migrated and approximate total size without writing}
        {--limit= : Optional maximum number of articles to process in this run}
        {--clear-db : Clear the legacy DB content column only after verifying the uploaded object}';

    protected $description = 'Backfill existing database article bodies into the private Supabase S3 bucket (article-bodies).';

    public function handle(ArticleBodyStorageService $bodyStorage): int
    {
        $dryRun = (bool) $this->option('dry-run');
        $clearDb = (bool) $this->option('clear-db');
        $limitOption = $this->option('limit');
        $limit = ($limitOption !== null && $limitOption !== '') ? max(1, (int) $limitOption) : null;

        $migrated = 0;
        $skipped = 0;
        $failed = 0;
        $totalBytes = 0;
        $processed = 0;

        $query = Article::withTrashed()->orderBy('id');

        $query->chunkById(100, function ($articles) use (
            $bodyStorage,
            $dryRun,
            $clearDb,
            $limit,
            &$migrated,
            &$skipped,
            &$failed,
            &$totalBytes,
            &$processed
        ) {
            foreach ($articles as $article) {
                if ($limit !== null && $processed >= $limit) {
                    return false;
                }

                $hasStoragePath = !empty($article->body_storage_path);
                $rawContent = $article->getRawOriginal('content');
                $hasLegacyContent = $rawContent !== null && $rawContent !== '';
                $existingSearchText = (string) ($article->search_text ?? '');
                $needsSearchTextTrim = mb_strlen($existingSearchText, 'UTF-8') > ArticleBodyStorageService::SEARCH_TEXT_MAX_LENGTH;

                // Already migrated, no pending legacy DB content to clear, and search_text already within cap
                if ($hasStoragePath && (!$clearDb || !$hasLegacyContent) && !$needsSearchTextTrim) {
                    $skipped++;
                    continue;
                }

                // Neither stored nor has any DB content (empty record)
                if (!$hasStoragePath && !$hasLegacyContent) {
                    $skipped++;
                    continue;
                }

                $processed++;
                $bytes = $hasLegacyContent
                    ? strlen((string) $rawContent)
                    : strlen($existingSearchText);
                $totalBytes += $bytes;

                if ($dryRun) {
                    $migrated++;
                    continue;
                }

                try {
                    if (!$hasStoragePath) {
                        // Upload to Supabase S3 first (keep DB content intact until verified)
                        $path = $bodyStorage->saveBody($article, (string) $rawContent, false);

                        if ($clearDb) {
                            if (!Storage::disk(ArticleBodyStorageService::DISK)->exists($path)) {
                                throw new \RuntimeException("Verification failed: uploaded object {$path} not found.");
                            }
                            $article->content = null;
                            $article->save();
                        }
                    } elseif ($clearDb && $hasLegacyContent) {
                        // Already has body_storage_path; verify object exists before clearing legacy DB column
                        $path = (string) $article->body_storage_path;
                        if (!Storage::disk(ArticleBodyStorageService::DISK)->exists($path)) {
                            // Re-upload from legacy DB content if missing on disk
                            $bodyStorage->saveBody($article, (string) $rawContent, false);
                        }
                        if (!Storage::disk(ArticleBodyStorageService::DISK)->exists($path)) {
                            throw new \RuntimeException("Verification failed: object {$path} not found.");
                        }
                        if ($needsSearchTextTrim) {
                            $article->search_text = $bodyStorage->capSearchText($existingSearchText);
                        }
                        $article->content = null;
                        $article->save();
                    } elseif ($needsSearchTextTrim) {
                        // Already migrated with no pending legacy content; trim oversized search_text down to cap
                        $article->search_text = $bodyStorage->capSearchText($existingSearchText);
                        $article->save();
                    }

                    $migrated++;
                } catch (Throwable $e) {
                    $failed++;
                    $this->error("Article #{$article->id} failed: {$e->getMessage()}");
                }
            }

            return true;
        });

        $sizeLabel = $totalBytes >= 1048576
            ? number_format($totalBytes / 1048576, 2) . ' MB'
            : number_format($totalBytes / 1024, 2) . ' KB';

        if ($dryRun) {
            $this->info("[DRY RUN] Would migrate {$migrated} article(s) (~{$sizeLabel}). Skipped: {$skipped}.");
        } else {
            $this->info("Migration complete. Migrated: {$migrated} (~{$sizeLabel}), Skipped: {$skipped}, Failed: {$failed}.");
            if (!$clearDb && $migrated > 0) {
                $this->line('Legacy DB content column was preserved. Re-run with --clear-db once verified to reclaim PostgreSQL space.');
            }
        }

        return $failed > 0 ? self::FAILURE : self::SUCCESS;
    }
}
