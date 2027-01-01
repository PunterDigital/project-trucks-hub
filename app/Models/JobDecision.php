<?php

namespace App\Models;

use App\Sync\BatchDecisions;
use App\Sync\JobDecisions;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * What is kept of a job its driver deleted: the company it was driven for (#8334), and the staff
 * decision or Hub flag if it was turned down (#7468). Written by {@see JobDecisions}, read by
 * {@see BatchDecisions}.
 *
 * @property int $id
 * @property int $user_id
 * @property string $client_id
 * @property int|null $company_id
 * @property bool $company_known false on records from before the company was kept
 * @property string|null $fingerprint {@see JobDecisions::fingerprintsAround()}, only when the job was turned down
 * @property string|null $review 'rejected' or null
 * @property string|null $review_note
 * @property Carbon|null $reviewed_at
 * @property bool $staff_hidden
 * @property string|null $hub_flag_reason
 * @property bool $hub_held
 * @property Carbon $created_at
 * @property-read Company|null $company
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
            'company_known' => 'boolean',
        ];
    }

    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }
}
