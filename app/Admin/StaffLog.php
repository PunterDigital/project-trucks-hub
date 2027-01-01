<?php

namespace App\Admin;

use App\Models\AdminAuditLog;
use App\Models\Delivery;
use App\Models\Report;
use App\Models\User;
use Closure;
use Illuminate\Database\Eloquent\Collection;

/**
 * Names and email addresses of deleted accounts in the staff log (#7456). An entry stays, with
 * only the account's number. {@see forget()} runs when an account is deleted;
 * {@see leftovers()} is for accounts that were deleted before that existed
 * (`hub:clean-staff-log`, which only counts unless told otherwise).
 *
 * Not covered: reasons and notes that staff typed themselves.
 */
final class StaffLog
{
    /** Written by {@see Audit} when nobody is signed in. */
    public const COMMAND_LINE = 'Command line';

    /** Stands in for a name when the account's number isn't known any more. */
    public const DELETED = 'Deleted account';

    /** Actions that hold a driver's name in `before` or `after`. */
    private const NAMES_INSIDE = ['company.member_removed', 'company.owner_set', 'report.resolved'];

    /** What a driver's name or number becomes once the account is gone. */
    public static function label(?int $userId): string
    {
        return $userId === null ? self::DELETED : 'User #'.$userId;
    }

    /**
     * Call before the account's row goes: the database then empties `staff_id`. Returns the
     * number of entries changed.
     */
    public static function forget(User $user): int
    {
        $changed = 0;
        // Old entries hold a name without a number. Another driver with that name keeps it.
        $onlyOne = ! User::query()->where('name', $user->name)->whereKeyNot($user->id)->exists();

        AdminAuditLog::query()
            ->where(fn ($q) => $q
                ->where('staff_id', $user->id)
                ->orWhere(fn ($q) => $q->where('target_type', 'User')->where('target_id', $user->id))
                ->orWhereIn('action', self::NAMES_INSIDE))
            ->chunkById(200, function (Collection $entries) use ($user, $onlyOne, &$changed) {
                foreach ($entries as $entry) {
                    $changes = self::changes(
                        $entry,
                        $entry->staff_id === $user->id ? $user->id : null,
                        false,
                        fn (int $id): bool => $id === $user->id,
                        fn (string $name): bool => $onlyOne && $name === $user->name,
                        fn (string $username): bool => $username === $user->username,
                    );
                    $changed += self::save($entry, $changes);
                }
            });

        return $changed;
    }

    /**
     * Entries that still name an account that is gone. Counts only, unless `$apply`.
     *
     * An account is gone when its number isn't in `users`. Entries without a number: the staff
     * column is emptied by the database when that account is deleted, and a name or username
     * inside an entry counts as gone when no account has it today.
     *
     * @return array{entries: list<int>, staff_name: int, target_label: int, before: int, after: int}
     */
    public static function leftovers(bool $apply = false): array
    {
        $found = ['entries' => [], 'staff_name' => 0, 'target_label' => 0, 'before' => 0, 'after' => 0];

        AdminAuditLog::query()->chunkById(200, function (Collection $entries) use ($apply, &$found) {
            foreach ($entries as $entry) {
                $changes = self::changes(
                    $entry,
                    null,
                    $entry->staff_id === null && ! self::isNobody((string) $entry->staff_name),
                    fn (int $id): bool => ! User::query()->whereKey($id)->exists(),
                    fn (string $name): bool => ! User::query()->where('name', $name)->exists(),
                    fn (string $username): bool => ! User::query()->where('username', $username)->exists(),
                );
                if ($changes === []) {
                    continue;
                }

                $found['entries'][] = $entry->id;
                foreach (array_keys($changes) as $column) {
                    $found[$column]++;
                }
                if ($apply) {
                    self::save($entry, $changes);
                }
            }
        });

        return $found;
    }

    /**
     * The columns of one entry that name an account that is gone, with their new value.
     *
     * @param  int|null  $staffGone  the staff member's number, when that account goes now
     * @param  bool  $staffUnknown  the staff member is gone and the number with them
     * @param  Closure(int): bool  $idGone
     * @param  Closure(string): bool  $nameGone
     * @param  Closure(string): bool  $usernameGone
     * @return array{staff_name?: string, target_label?: string, before?: array<string, mixed>, after?: array<string, mixed>}
     */
    private static function changes(AdminAuditLog $entry, ?int $staffGone, bool $staffUnknown, Closure $idGone, Closure $nameGone, Closure $usernameGone): array
    {
        $changes = [];

        if ($staffGone !== null || $staffUnknown) {
            $changes['staff_name'] = self::label($staffGone);
        }

        if ($entry->target_type === 'User' && $entry->target_id !== null
            && $entry->target_label !== self::label($entry->target_id) && $idGone($entry->target_id)) {
            $changes['target_label'] = self::label($entry->target_id);
        }

        $before = $entry->before ?? [];
        $after = $entry->after ?? [];

        if ($entry->action === 'company.member_removed') {
            $label = self::replacement($before['member'] ?? null, $before['member_id'] ?? null, $idGone, $nameGone);
            if ($label !== null) {
                $changes['before'] = [...$before, 'member' => $label];
            }
        }

        if ($entry->action === 'company.owner_set') {
            $label = self::replacement($after['owner'] ?? null, $after['owner_id'] ?? null, $idGone, $nameGone);
            if ($label !== null) {
                $changes['after'] = [...$after, 'owner' => $label];
            }
        }

        if ($entry->action === 'report.resolved' && is_string($after['item'] ?? null)) {
            $item = self::item($entry, $after, $idGone, $nameGone, $usernameGone);
            if ($item !== null) {
                $changes['after'] = [...$after, 'item' => $item];
            }
        }

        return $changes;
    }

    /**
     * @param  Closure(int): bool  $idGone
     * @param  Closure(string): bool  $nameGone
     */
    private static function replacement(mixed $name, mixed $id, Closure $idGone, Closure $nameGone): ?string
    {
        if (! is_string($name) || self::isNobody($name)) {
            return null;
        }
        $id = is_int($id) ? $id : null;

        return ($id !== null ? $idGone($id) : $nameGone($name)) ? self::label($id) : null;
    }

    /**
     * The reported item of a resolved report: "Driver: Ann (@ann)" or "Job: A → B (Ann)", see
     * {@see Report::itemLabel()}. Null when nothing has to change.
     *
     * @param  array<string, mixed>  $after
     * @param  Closure(int): bool  $idGone
     * @param  Closure(string): bool  $nameGone
     * @param  Closure(string): bool  $usernameGone
     */
    private static function item(AdminAuditLog $entry, array $after, Closure $idGone, Closure $nameGone, Closure $usernameGone): ?string
    {
        $item = (string) $after['item'];

        if (preg_match('/^(?<start>Driver: )(?<name>.*?)(?: \(@(?<username>[^()]*)\))?$/su', $item, $parts) !== 1
            && preg_match('/^(?<start>Job: .* → .*?) \((?<name>.*)\)$/su', $item, $parts) !== 1) {
            return null;
        }
        // "Driver: Deleted since": the account was already gone when staff closed the report.
        if (self::isNobody($parts['name']) || $parts['name'] === 'Deleted since') {
            return null;
        }

        $id = is_int($after['driver_id'] ?? null) ? $after['driver_id'] : self::reportedDriver($entry->target_id);
        $username = $parts['username'] ?? '';
        $gone = match (true) {
            $id !== null => $idGone($id),
            $username !== '' => $usernameGone($username),
            default => $nameGone($parts['name']),
        };
        if (! $gone) {
            return null;
        }

        return str_starts_with($item, 'Driver: ')
            ? 'Driver: '.self::label($id)
            : $parts['start'].' ('.self::label($id).')';
    }

    /** The driver a report is about, while the report and the job still exist. */
    private static function reportedDriver(?int $reportId): ?int
    {
        $report = $reportId === null ? null : Report::query()->find($reportId);

        return match ($report?->reportable_type) {
            User::class => $report->reportable_id,
            Delivery::class => Delivery::query()->whereKey($report->reportable_id)->first()?->user_id,
            default => null,
        };
    }

    /** Not a person's name: the command line, or an account that was already taken out. */
    private static function isNobody(string $name): bool
    {
        return in_array($name, ['', self::COMMAND_LINE, self::DELETED], true)
            || preg_match('/^User #\d+$/', $name) === 1;
    }

    /** @param  array<string, mixed>  $changes */
    private static function save(AdminAuditLog $entry, array $changes): int
    {
        if ($changes === []) {
            return 0;
        }
        $entry->forceFill($changes)->save();

        return 1;
    }
}
