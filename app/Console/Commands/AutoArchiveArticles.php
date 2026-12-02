<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Models\Article;
use Illuminate\Console\Command;

class AutoArchiveArticles extends Command
{
    protected $signature = 'articles:auto-archive';

    protected $description = 'Automatically archive published articles that are 3 or more years old.';

    public function handle(): int
    {
        $cutoff = Article::archiveCutoff();

        $count = Article::query()
            ->whereRaw('LOWER(status) = ?', ['published'])
            ->where('is_archived', false)
            ->whereRaw('COALESCE(published_at, created_at) <= ?', [$cutoff])
            ->update([
                'is_archived' => true,
                'archived_at' => now(),
                'is_featured' => false,
            ]);

        if ($count > 0) {
            Article::clearArticleCaches();
        }

        $this->info("Archived {$count} article(s) published on or before {$cutoff->toDateString()}.");

        return self::SUCCESS;
    }
}
