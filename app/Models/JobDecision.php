<?php

namespace App\Models;

use App\Sync\JobDecisions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;

/**
 * The staff decision or Hub flag of a job its driver deleted (#7468). Written and read by
 * {@see JobDecisions} only.
 *
 * @property int $id
 * @property int $user_id
 * @property string $client_id
 * @property string $fingerprint {@see JobDecisions::fingerprint()}
 * @property string|null $review 'rejected' or null
 * @property string|null $review_note
 * @property Carbon|null $reviewed_at
 * @property bool $staff_hidden
 * @property string|null $hub_flag_reason
 * @property bool $hub_held
 * @property Carbon $created_at
 */
class JobDecision extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['*'];

    protected function casts(): array
    {
        return [
            'reviewed_at' => 'datetime',
            'staff_hidden' => 'boolean',
            'hub_held' => 'boolean',
        ];
    }
}
