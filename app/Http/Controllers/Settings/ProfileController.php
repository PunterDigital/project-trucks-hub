<?php

namespace App\Http\Controllers\Settings;

use App\Enums\CompanyRole;
use App\Enums\SecurityEventType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Models\Company;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Support\PasswordConfirmation;
use App\Support\SecurityLog;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;
use Inertia\Response;

class ProfileController extends Controller
{
    /**
     * Show the user's profile settings page.
     */
    public function edit(Request $request): Response
    {
        return Inertia::render('settings/Profile', [
            'mustVerifyEmail' => $request->user() instanceof MustVerifyEmail,
            'status' => $request->session()->get('status'),
            'hasPassword' => $request->user()->hasPassword(),
            'showOnMap' => (bool) $request->user()->show_on_map,
            // The switch shows once a Steam account is linked (#7458).
            'showSteamProfile' => $request->user()->steam_id === null ? null : $request->user()->show_steam_profile,
            'ownedCompany' => $this->ownedCompany($request->user()),
        ]);
    }

    /**
     * What deleting the account means for the company this driver owns (#7443).
     *
     * @return array{name: string, slug: string, others: int}|null
     */
    private function ownedCompany(User $user): ?array
    {
        $company = $user->membership?->role === CompanyRole::Owner ? $user->membership->company : null;

        return $company === null ? null : [
            'name' => $company->name,
            'slug' => $company->slug,
            'others' => $company->members()->where('user_id', '!=', $user->id)->count(),
        ];
    }

    /**
     * Update the user's profile information.
     */
    public function update(ProfileUpdateRequest $request): RedirectResponse
    {
        // A driver without a password of their own confirms with Steam or a passkey (#7430).
        if ($request->changesEmail() && ! $request->user()->hasPassword() && ! PasswordConfirmation::isRecent($request)) {
            redirect()->setIntendedUrl(route('profile.edit'));
            Inertia::flash('toast', ['type' => 'info', 'message' => __('Confirm it’s you, then change your email address again.')]);

            return to_route('password.confirm');
        }

        $request->user()->fill($request->safe()->except('current_password'));

        // Only an address the driver confirmed hears about the change: any other may be a typo.
        $oldEmail = null;
        if ($request->user()->isDirty('email')) {
            $oldEmail = $request->user()->hasVerifiedEmail() ? (string) $request->user()->getOriginal('email') : null;
            $request->user()->email_verified_at = null;
        }

        // Off the live map (#4687): drop the stored position now, not on the next status.
        if ($request->user()->isDirty('show_on_map') && ! $request->user()->show_on_map) {
            $request->user()->liveStatus()->update(['pos_x' => null, 'pos_z' => null, 'heading_deg' => null]);
        }

        $request->user()->save();

        if ($request->user()->wasChanged('email')) {
            SecurityLog::record(SecurityEventType::EmailChanged, $request->user());
        }

        if ($oldEmail !== null) {
            Notification::route('mail', $oldEmail)->notify(SecurityNotice::emailChanged($request->user()));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile. An owner hands their company over first, as when leaving it; a
     * company with nobody else in it goes with the account (#7443).
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        if (($this->ownedCompany($user)['others'] ?? 0) > 0) {
            return $this->handOverFirst();
        }

        if (! $user->hasPassword() && ! PasswordConfirmation::isRecent($request)) {
            redirect()->setIntendedUrl(route('profile.edit'));

            return to_route('password.confirm');
        }

        $deleted = DB::transaction(function () use ($user): bool {
            // Someone may have joined since the page was opened.
            $company = Company::query()
                ->whereHas('members', fn ($member) => $member->where('user_id', $user->id)->where('role', CompanyRole::Owner))
                ->lockForUpdate()
                ->first();
            if ($company !== null && $company->members()->where('user_id', '!=', $user->id)->lockForUpdate()->exists()) {
                return false;
            }

            Auth::logout();
            $company?->delete();
            $user->delete();

            return true;
        });
        if (! $deleted) {
            return $this->handOverFirst();
        }

        $request->session()->invalidate();
        $request->session()->regenerateToken();
        Inertia::clearHistory();

        return redirect('/');
    }

    private function handOverFirst(): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => __('Hand over or delete your company before you delete your account.')]);

        return to_route('profile.edit');
    }
}
