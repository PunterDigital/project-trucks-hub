<?php

namespace App\Models;

use App\Enums\SecurityEventType;
use App\Support\SecurityLog;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * One sign-in, failed sign-in or account change (#7448). Written by {@see SecurityLog}, deleted
 * after 90 days by `hub:prune`, or with the account. Only the driver's own data export and
 * `hub:security-log` on the server show the IP address.
 *
 * @property int $id
 * @property int|null $user_id null: a failed sign-in that matches no account
 * @property SecurityEventType $event
 * @property string|null $ip_address
 * @property Carbon $created_at
 */
class SecurityEvent extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'event' => SecurityEventType::class,
        ];
    }
}
