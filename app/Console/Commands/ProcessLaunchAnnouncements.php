<?php

namespace App\Console\Commands;

use App\Services\LegacyMigration\LegacyAnnouncementService;
use Illuminate\Console\Command;

class ProcessLaunchAnnouncements extends Command
{
    protected $signature = 'announcements:process-campaigns {--no-jitter : Skip random per-email sleep jitter}';

    protected $description = 'Process due randomized batches of legacy migration launch announcement emails.';

    public function handle(LegacyAnnouncementService $service): int
    {
        $results = $service->processDueCampaigns(!$this->option('no-jitter'));

        if (empty($results)) {
            $this->info('No due launch announcement campaigns.');
            return self::SUCCESS;
        }

        foreach ($results as $r) {
            $this->info(
                "Campaign {$r['campaign_uuid']}: status={$r['status']} sent={$r['sent']} failed={$r['failed']}"
                . (!empty($r['next_batch_at']) ? " next_batch_at={$r['next_batch_at']}" : '')
            );
        }

        return self::SUCCESS;
    }
}
