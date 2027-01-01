<?php

namespace App\Admin;

use App\Models\AdminAuditLog;
use App\Models\DeviceAuthorization;
use App\Models\LiveStatus;
use App\Models\SecurityEvent;
use App\Support\LinkPreview;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Clearing out data nobody needs any more (#4667). Staff run each from the admin Storage page
 * (audited there); `hub:prune` runs them all daily. Nothing here touches a driver's jobs,
 * profile or uploads.
 */
final class Housekeeping
{
    /** A live status not updated for this long is gone for good (offline after 2 minutes). */
    public const LIVE_STATUS_STALE_HOURS = 24;

    /** Log files last written longer ago than this are deleted. */
    public const LOG_KEEP_DAYS = 14;

    /**
     * Link requests that expired over a day ago. The last two closed days are rolled up into
     * the dashboard's daily stats first, so their counts aren't lost (#4665).
     */
    public static function pruneLinkRequests(): int
    {
        DailyStats::fill(CarbonImmutable::now()->subDays(2));

        return DeviceAuthorization::query()->where('expires_at', '<', now()->subDay())->delete();
    }

    /** Read bell notices older than this are deleted (#5734); unread ones stay until read. */
    public const NOTIFICATION_KEEP_DAYS = 90;

    /** Read bell notices created more than {@see self::NOTIFICATION_KEEP_DAYS} days ago. */
    public static function pruneReadNotifications(): int
    {
        return DB::table('notifications')
            ->whereNotNull('read_at')
            ->where('created_at', '<', now()->subDays(self::NOTIFICATION_KEEP_DAYS))
            ->delete();
    }

    /** Staff log entries are kept this long (#7456). The privacy page says so. */
    public const STAFF_LOG_KEEP_YEARS = 2;

    public static function pruneStaffLog(): int
    {
        return AdminAuditLog::query()
            ->where('created_at', '<', now()->subYearsNoOverflow(self::STAFF_LOG_KEEP_YEARS))
            ->delete();
    }

    /** Sign-in and account records are kept this long (#7448). The privacy page says so. */
    public const SECURITY_EVENT_KEEP_DAYS = 90;

    public static function pruneSecurityEvents(): int
    {
        return SecurityEvent::query()->where('created_at', '<', now()->subDays(self::SECURITY_EVENT_KEEP_DAYS))->delete();
    }

    /** A linked app that hasn't connected for this long is unlinked (#7456). Linked apps says so. */
    public const IDLE_APP_DAYS = 180;

    /** Apps that last connected, or were linked and never connected, too long ago. */
    public static function unlinkIdleApps(): int
    {
        $cutoff = now()->subDays(self::IDLE_APP_DAYS);

        return PersonalAccessToken::query()
            ->where(fn ($q) => $q
                ->where('last_used_at', '<', $cutoff)
                ->orWhere(fn ($q) => $q->whereNull('last_used_at')->where('created_at', '<', $cutoff)))
            ->delete();
    }

    /** Live statuses the app stopped updating a day ago (game closed without saying so). */
    public static function pruneLiveStatuses(): int
    {
        return LiveStatus::query()->where('updated_at', '<', now()->subHours(self::LIVE_STATUS_STALE_HOURS))->delete();
    }

    /** Link-preview cards drawn longer ago than this are deleted (#7445), and redrawn if asked for. */
    public const PREVIEW_KEEP_DAYS = 7;

    /** Link-preview images drawn more than {@see self::PREVIEW_KEEP_DAYS} days ago. */
    public static function prunePreviewImages(): int
    {
        return LinkPreview::prune(now()->subDays(self::PREVIEW_KEEP_DAYS));
    }

    /**
     * `*.log` files in the logs folder last written more than {@see self::LOG_KEEP_DAYS} days
     * ago (rotated daily logs). The log being written today is never old enough.
     *
     * @return array{files: int, bytes: int}
     */
    public static function clearOldLogs(?string $dir = null): array
    {
        $dir ??= storage_path('logs');
        $cutoff = now()->subDays(self::LOG_KEEP_DAYS)->getTimestamp();
        $files = 0;
        $bytes = 0;

        foreach (glob(rtrim($dir, '/\\').DIRECTORY_SEPARATOR.'*.log') ?: [] as $path) {
            $mtime = @filemtime($path);
            $size = @filesize($path);

            if ($mtime !== false && $mtime < $cutoff && @unlink($path)) {
                $files++;
                $bytes += $size === false ? 0 : $size;
            }
        }

        return ['files' => $files, 'bytes' => $bytes];
    }
}
