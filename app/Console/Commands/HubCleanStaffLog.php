<?php

namespace App\Console\Commands;

use App\Admin\Audit;
use App\Admin\StaffLog;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Takes names and email addresses out of staff log entries about accounts that were deleted
 * before the Hub did that by itself (#7456). Only counts, unless `--apply` is given: what it
 * removes can't be brought back.
 */
class HubCleanStaffLog extends Command
{
    protected $signature = 'hub:clean-staff-log {--apply : Change the entries; without it nothing is changed}';

    protected $description = 'Count (or with --apply, clean) staff log entries that still name a deleted account';

    public function handle(): int
    {
        $apply = (bool) $this->option('apply');

        $found = DB::transaction(function () use ($apply): array {
            $found = StaffLog::leftovers($apply);
            if ($apply && $found['entries'] !== []) {
                Audit::record('staff_log.cleaned', after: ['entries' => count($found['entries'])]);
            }

            return $found;
        });

        $this->info(($apply ? 'Entries changed: ' : 'Entries that would change: ').count($found['entries']));
        $this->table(['Column', 'Entries'], [
            ['staff_name', $found['staff_name']],
            ['target_label', $found['target_label']],
            ['before', $found['before']],
            ['after', $found['after']],
        ]);
        if ($found['entries'] !== []) {
            $this->line('Entry numbers: '.implode(', ', $found['entries']));
        }
        if (! $apply) {
            $this->line('Nothing was changed. Run it with --apply to change these entries.');
        }

        return self::SUCCESS;
    }
}
