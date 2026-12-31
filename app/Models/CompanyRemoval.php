<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * A driver who was removed from a company (#7475): while the row exists, open joining and
 * invite links refuse them. Accepting their application or "Let back in" deletes it.
 *
 * @property int $id
 * @property int $company_id
 * @property int $user_id
 * @property int|null $removed_by
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read Company $company
 * @property-read User $user
 */
#[Fillable(['company_id', 'user_id', 'removed_by'])]
class CompanyRemoval extends Model
{
    /** @return BelongsTo<Company, $this> */
    public function company(): BelongsTo
    {
        return $this->belongsTo(Company::class);
    }

    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A row of the edit page's "Removed drivers" list.
     *
     * @return array{id: int, name: string, username: string|null, removed_at: string|null}
     */
    public function summary(): array
    {
        return [
            'id' => $this->id,
            'name' => $this->user->name,
            'username' => $this->user->username,
            'removed_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
