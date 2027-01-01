<?php

namespace App\Console\Commands;

use App\Admin\Housekeeping;
use Illuminate\Console\Command;
use Illuminate\Support\Number;

/**
 * Daily housekeeping (#4667): expired link requests, stale live statuses, old log files, and
 * read bell notices over 90 days old (#5734), link-preview images over a week old (#7445), staff
 * log entries over two years old and linked apps that haven't connected for 180 days (#7456), and
 * sign-in records over 90 days old (#7448). The first three are also buttons on the admin Storage page.
 */
class HubPrune extends Command
{
    protected $signature = 'hub:prune';

    protected $description = 'Prune expired link requests, stale live statuses, old log files, old read notifications, old link-preview images, old staff log entries, idle linked apps and old sign-in records';

    public function handle(): int
    {
        $links = Housekeeping::pruneLinkRequests();
        $live = Housekeeping::pruneLiveStatuses();
        $logs = Housekeeping::clearOldLogs();
        $notices = Housekeeping::pruneReadNotifications();
        $previews = Housekeeping::prunePreviewImages();
        $entries = Housekeeping::pruneStaffLog();
        $apps = Housekeeping::unlinkIdleApps();
        $security = Housekeeping::pruneSecurityEvents();

        $this->info("Link requests pruned: {$links}");
        $this->info("Live statuses pruned: {$live}");
        $this->info("Read notifications pruned: {$notices}");
        $this->info("Link-preview images deleted: {$previews}");
        $this->info("Staff log entries deleted: {$entries}");
        $this->info("Idle apps unlinked: {$apps}");
        $this->info("Sign-in records deleted: {$security}");
        $this->info("Log files deleted: {$logs['files']} (".Number::fileSize($logs['bytes'], 1).')');

        return self::SUCCESS;
    }
}
