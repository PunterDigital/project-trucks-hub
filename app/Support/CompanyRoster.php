<?php

namespace App\Support;

use App\Achievements\Progress;
use App\Enums\ApplicationStatus;
use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\CompanyApplication;
use App\Models\CompanyInvite;
use App\Models\CompanyMember;
use App\Models\User;
use App\Notifications\HubNotice;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;

/**
 * Adding drivers to a company, shared by an open join, an accepted application and an invite
 * link (#5221), so every way in behaves the same.
 */
class CompanyRoster
{
    /**
     * Adds `$user` as a driver and withdraws their other pending applications; false when they
     * are already in a company.
     */
    public static function add(Company $company, User $user): bool
    {
        try {
            DB::transaction(function () use ($company, $user) {
                $company->members()->create(['user_id' => $user->id, 'role' => CompanyRole::Driver]);
                CompanyApplication::query()
                    ->where('user_id', $user->id)
                    ->where('status', ApplicationStatus::Pending)
                    ->where('company_id', '!=', $company->id)
                    ->update(['status' => ApplicationStatus::Withdrawn]);
            });
        } catch (QueryException) {
            // user_id is unique on company_members: they joined somewhere else meanwhile.
            return false;
        }

        // "Team player" (#4645).
        Progress::refresh($user->unsetRelation('membership'));

        return true;
    }

    /**
     * Takes a member out for good (#7475): their invite links are revoked, and they can't join
     * again by themselves until an owner or manager lets them. Returns the number of links revoked.
     */
    public static function remove(CompanyMember $member, ?User $by = null): int
    {
        return DB::transaction(function () use ($member, $by) {
            $member->company->removals()->updateOrCreate(['user_id' => $member->user_id], ['removed_by' => $by?->id]);
            $member->delete();

            return self::revokeInvitesOf($member->company, $member->user);
        });
    }

    /** Revokes the live invite links `$user` made for the company; returns how many. */
    public static function revokeInvitesOf(Company $company, User $user): int
    {
        return $company->invites()->usable()->where('created_by', $user->id)->update(['revoked_at' => now()]);
    }

    /** Revokes every live invite link `$user` made, for an account that goes or is suspended. */
    public static function revokeAllInvitesOf(User $user): int
    {
        return CompanyInvite::query()->usable()->where('created_by', $user->id)->update(['revoked_at' => now()]);
    }

    public static function wasRemoved(Company $company, User $user): bool
    {
        return $company->removals()->where('user_id', $user->id)->exists();
    }

    public static function removedMessage(): string
    {
        return __('You were removed from this company. Ask its owner or a manager to let you back in.');
    }

    /** Tells the owner and the company's Discord that `$user` joined without an application. */
    public static function announceJoin(Company $company, User $user): void
    {
        Notification::send(self::staffOf($company, CompanyRole::Owner), HubNotice::memberJoined($company, $user));
        DiscordWebhook::memberJoined($company, $user);
    }

    /**
     * The members at `$minimum` or above (Manager = owner and managers), as users.
     *
     * @return Collection<int, User>
     */
    public static function staffOf(Company $company, CompanyRole $minimum): Collection
    {
        $roles = $minimum === CompanyRole::Owner
            ? [CompanyRole::Owner]
            : [CompanyRole::Owner, CompanyRole::Manager];

        return User::query()
            ->whereIn('id', $company->members()->whereIn('role', $roles)->select('user_id'))
            ->get();
    }
}
