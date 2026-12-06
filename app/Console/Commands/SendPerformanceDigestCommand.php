<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\PerformanceReportService;
use Illuminate\Console\Command;

class SendPerformanceDigestCommand extends Command
{
    /**
     * The name and signature of the console command.
     *
     * @var string
     */
    protected $signature = 'reports:send-digest {period=weekly : Digest interval (weekly, monthly, or yearly)}';

    /**
     * The console command description.
     *
     * @var string
     */
    protected $description = 'Send automated weekly, monthly, or yearly publication performance digest emails via Brevo.';

    public function handle(PerformanceReportService $reportService): int
    {
        $rawPeriod = strtolower(trim((string) $this->argument('period')));
        if (!in_array($rawPeriod, PerformanceReportService::VALID_PERIODS, true)) {
            $this->error("Invalid period '{$rawPeriod}'. Allowed values: weekly, monthly, yearly.");
            return self::FAILURE;
        }

        $result = $reportService->sendDigest($rawPeriod);
        $metrics = $result['report']['metrics'] ?? [];

        $this->info(sprintf(
            '%s Performance Digest (%s) processed for %d eligible officer(s).',
            $result['period_label'],
            $result['range_label'],
            $result['recipients_count']
        ));

        $this->line(sprintf(
            'Published: %d | Views: %d | Likes: %d | Shares: %d | Favorites: %d | Engagement Rate: %.2f%%',
            (int) ($metrics['articles_published'] ?? 0),
            (int) ($metrics['views'] ?? 0),
            (int) ($metrics['likes'] ?? 0),
            (int) ($metrics['shares'] ?? 0),
            (int) ($metrics['favorites'] ?? 0),
            (float) ($metrics['engagement_rate'] ?? 0.0)
        ));

        return self::SUCCESS;
    }
}
