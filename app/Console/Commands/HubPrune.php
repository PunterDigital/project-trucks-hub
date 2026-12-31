<?php

namespace App\Console\Commands;

use App\Admin\Housekeeping;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Daily housekeeping (#4667): expired link requests, stale live statuses, old log files, and
 * read bell notices over 90 days old (#5734), and link-preview images over a week old (#7445). The first three are also buttons on the admin
 * Storage page.
 */
class HubPrune extends Command
{
    protected $signature = 'hub:prune';

    protected $description = 'Prune expired link requests, stale live statuses, old log files, old read notifications and old link-preview images';

    public function handle(): int
    {
        $links = Housekeeping::pruneLinkRequests();
        $live = Housekeeping::pruneLiveStatuses();
        $logs = Housekeeping::clearOldLogs();
        $notices = Housekeeping::pruneReadNotifications();
        $previews = Housekeeping::prunePreviewImages();

        $this->info("Link requests pruned: {$links}");
        $this->info("Live statuses pruned: {$live}");
        $this->info("Read notifications pruned: {$notices}");
        $this->info("Link-preview images deleted: {$previews}");
        $this->info("Log files deleted: {$logs['files']} (".Number::fileSize($logs['bytes'], 1).')');

        return self::SUCCESS;
    }
}
