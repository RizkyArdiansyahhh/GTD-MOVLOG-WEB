<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Services\Notifications\NotificationWriterService;
use Illuminate\Console\Command;

class SweepStaleNotificationDeliveriesCommand extends Command
{
    protected $signature = 'notifications:sweep-stale-deliveries
                            {--minutes=10 : Processing age threshold in minutes}
                            {--dry-run : Show counts without mutating rows}';

    protected $description = 'Recover notification_deliveries stuck in processing (requeue within TTL, fail past TTL)';

    public function handle(NotificationWriterService $writer): int
    {
        $minutes = max(1, (int) $this->option('minutes'));
        $dryRun = (bool) $this->option('dry-run');

        $result = $writer->sweepStaleProcessing(
            staleMinutes: $minutes,
            dryRun: $dryRun,
        );

        $prefix = $dryRun ? '[DRY-RUN] ' : '';
        $this->info("{$prefix}Stale processing sweep (>{$minutes}m): requeued={$result['requeued']}, failed={$result['failed']}");

        return self::SUCCESS;
    }
}
