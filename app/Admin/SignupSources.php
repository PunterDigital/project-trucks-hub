<?php

namespace App\Admin;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\User;
use App\Support\SignupLabel;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Where new drivers come from and whether they became active (#8704), for the admin Sign-ups
 * page. Active = a delivery in the last 14 days, by the job's own end time.
 */
class SignupSources
{
    public const ACTIVE_DAYS = 14;

    /** Counts are kept this long: they look at every account and job. */
    private const CACHE_SECONDS = 60;

    /** Every account is in "all" and in the first of the others that fits. */
    public const GROUPS = [
        'all' => 'All accounts',
        'staff' => 'Staff',
        'test' => 'Test',
        'bot' => 'Suspected bots',
        'real' => 'Real drivers',
    ];

    private const TEST_LABEL = 'test_01';

    /**
     * A delivery here: a synced job that isn't cancelled, rejected or hidden. A flagged job
     * nobody has reviewed yet is one, unlike in the stats ({@see Delivery::scopeCounted()}).
     *
     * @return Closure(Builder<Delivery>): Builder<Delivery>
     */
    public static function deliveries(): Closure
    {
        return fn (Builder $q) => $q
            ->whereIn('deliveries.status', DeliveryStatus::counted())
            ->where('deliveries.hidden', false)
            ->where('deliveries.staff_hidden', false)
            ->where(fn (Builder $q) => $q->whereNull('deliveries.review')->orWhere('deliveries.review', '!=', Delivery::REVIEW_REJECTED));
    }

    /**
     * Every account with `first_delivery_at` and `last_delivery_at`.
     *
     * @return Builder<User>
     */
    public static function accounts(): Builder
    {
        return User::query()
            ->withMin(['deliveries as first_delivery_at' => self::deliveries()], 'completed_at')
            ->withMax(['deliveries as last_delivery_at' => self::deliveries()], 'completed_at');
    }

    public static function isActive(?string $lastDeliveryAt): bool
    {
        return $lastDeliveryAt !== null && $lastDeliveryAt >= self::activeSince();
    }

    /**
     * One row per label for a group: the labels on the list, any older one an account still has,
     * "no label" and "not recorded".
     *
     * @return array<string, array{label: string, signups: int, delivered: int, active: int}>
     */
    public static function counts(string $group): array
    {
        $counts = Cache::remember('admin.signup-sources', self::CACHE_SECONDS, self::count(...));
        $labels = array_unique([
            ...array_map(SignupLabel::name(...), [...SignupLabel::all(), SignupLabel::NONE, null]),
            ...array_keys($counts['all'] ?? []),
        ]);

        $rows = [];
        foreach ($labels as $label) {
            $rows[$label] = ['label' => $label, ...($counts[$group][$label] ?? ['signups' => 0, 'delivered' => 0, 'active' => 0])];
        }

        return $rows;
    }

    /** @return array<string, array<string, array{signups: int, delivered: int, active: int}>> */
    private static function count(): array
    {
        $deliveries = Delivery::query()
            ->where(self::deliveries())
            ->groupBy('deliveries.user_id')
            ->selectRaw('deliveries.user_id, MAX(deliveries.completed_at) as last_at');

        // Signed up by email: the sign-up form set a password, and Steam can't be linked
        // before the email is confirmed.
        $accounts = DB::table('users')
            ->leftJoinSub($deliveries, 'd', 'd.user_id', '=', 'users.id')
            ->selectRaw('users.signup_label, d.last_at, CASE
                WHEN users.is_staff = 1 THEN ?
                WHEN users.signup_label = ? THEN ?
                WHEN users.password_set_at IS NOT NULL AND users.steam_id IS NULL AND users.email_verified_at IS NULL AND d.last_at IS NULL THEN ?
                ELSE ? END as account_group', ['staff', self::TEST_LABEL, 'test', 'bot', 'real']);

        $rows = DB::query()->fromSub($accounts, 'a')
            ->groupBy('a.signup_label', 'a.account_group')
            ->selectRaw('a.signup_label, a.account_group, COUNT(*) as signups, COUNT(a.last_at) as delivered, SUM(CASE WHEN a.last_at >= ? THEN 1 ELSE 0 END) as active', [self::activeSince()])
            ->get();

        $counts = [];
        foreach ($rows as $row) {
            foreach (['all', $row->account_group] as $group) {
                $sum = $counts[$group][SignupLabel::name($row->signup_label)] ?? ['signups' => 0, 'delivered' => 0, 'active' => 0];
                foreach (array_keys($sum) as $column) {
                    $sum[$column] += (int) $row->{$column};
                }
                $counts[$group][SignupLabel::name($row->signup_label)] = $sum;
            }
        }

        return $counts;
    }

    private static function activeSince(): string
    {
        return now()->subDays(self::ACTIVE_DAYS)->format('Y-m-d H:i:s');
    }
}
