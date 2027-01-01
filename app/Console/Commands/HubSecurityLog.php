<?php

namespace App\Console\Commands;

use App\Admin\Audit;
use App\Admin\Housekeeping;
use App\Enums\SecurityEventType;
use App\Models\SecurityEvent;
use App\Models\User;
use Illuminate\Console\Command;

/**
 * The sign-in records of one account (#7448), for whoever runs the server: no page shows them.
 * Looking someone up is an entry in the staff log.
 */
class HubSecurityLog extends Command
{
    protected $signature = 'hub:security-log {username : The driver\'s username} {--days=90 : How many days back, up to 90}';

    protected $description = 'Show one account\'s sign-ins, failed sign-ins and account changes, and the failed sign-ins per day on the whole site';

    public function handle(): int
    {
        $days = filter_var($this->option('days'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => Housekeeping::SECURITY_EVENT_KEEP_DAYS]]);
        if ($days === false) {
            $this->error('--days is a number from 1 to '.Housekeeping::SECURITY_EVENT_KEEP_DAYS.'.');

            return self::FAILURE;
        }

        $user = User::query()->where('username', (string) $this->argument('username'))->first();
        if ($user === null) {
            $this->error('No account with that username.');

            return self::FAILURE;
        }

        Audit::record('user.security_log_viewed', $user, after: ['days' => $days]);
        $since = now()->subDays($days);

        $events = SecurityEvent::query()
            ->where('user_id', $user->id)
            ->where('created_at', '>=', $since)
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->get();
        $this->info("{$user->username}, last {$days} days, times in UTC:");
        if ($events->isEmpty()) {
            $this->line('Nothing recorded.');
        } else {
            $this->table(['Time', 'Event', 'IP address'], $events->map(fn (SecurityEvent $e) => [
                $e->created_at->format('Y-m-d H:i:s'),
                $e->event->value,
                $e->ip_address ?? '—',
            ])->all());
        }

        $failures = SecurityEvent::query()
            ->toBase()
            ->whereIn('event', array_column(SecurityEventType::failures(), 'value'))
            ->where('created_at', '>=', $since)
            ->selectRaw('DATE(created_at) as day, COUNT(*) as total, SUM(CASE WHEN user_id IS NULL THEN 1 ELSE 0 END) as unknown')
            ->groupByRaw('DATE(created_at)')
            ->orderByDesc('day')
            ->get();
        $this->info('Failed sign-ins per day, whole site:');
        if ($failures->isEmpty()) {
            $this->line('None.');
        } else {
            $this->table(['Day', 'Failed', 'Of which matched no account'], $failures->map(fn (object $row) => [
                (string) $row->day,
                (int) $row->total,
                (int) $row->unknown,
            ])->all());
        }

        return self::SUCCESS;
    }
}
