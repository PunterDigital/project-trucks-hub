<?php

namespace App\Admin;

use App\Models\AdminAuditLog;
use App\Models\Post;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

/**
 * Writes the admin audit log (#4664). Every staff action goes through here, so the log page
 * can't miss one.
 */
class Audit
{
    /** Length of the log's name columns: longer names are cut, never refused (#7424). */
    private const LABEL_LENGTH = 255;

    /**
     * @param  array<string, mixed>|null  $before
     * @param  array<string, mixed>|null  $after
     */
    public static function record(
        string $action,
        ?Model $target = null,
        ?array $before = null,
        ?array $after = null,
        ?User $staff = null,
    ): AdminAuditLog {
        $staff ??= Auth::user() instanceof User ? Auth::user() : null;

        return AdminAuditLog::query()->create([
            'staff_id' => $staff?->id,
            'staff_name' => $staff !== null ? mb_substr($staff->name, 0, self::LABEL_LENGTH) : StaffLog::COMMAND_LINE,
            'action' => $action,
            'target_type' => $target ? class_basename($target) : null,
            'target_id' => $target?->getKey(),
            'target_label' => $target ? mb_substr(self::label($target), 0, self::LABEL_LENGTH) : null,
            'before' => $before,
            'after' => $after,
        ]);
    }

    /** A name or title. Never an email address (#7456): `target_id` says which account it is. */
    private static function label(Model $target): string
    {
        return match (true) {
            $target instanceof Post => $target->title,
            default => (string) ($target->getAttribute('name') ?? '#'.$target->getKey()),
        };
    }
}
