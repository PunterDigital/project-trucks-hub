<?php

namespace App\Http\Controllers\Settings;

use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\ProfileDeleteRequest;
use App\Http\Requests\Settings\ProfileUpdateRequest;
use App\Notifications\SecurityNotice;
use App\Support\PasswordConfirmation;
use Illuminate\Contracts\Auth\MustVerifyEmail;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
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
        ]);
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

        if ($oldEmail !== null) {
            Notification::route('mail', $oldEmail)->notify(SecurityNotice::emailChanged($request->user()));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Profile updated.')]);

        return to_route('profile.edit');
    }

    /**
     * Delete the user's profile.
     */
    public function destroy(ProfileDeleteRequest $request): RedirectResponse
    {
        $user = $request->user();

        if (! $user->hasPassword() && ! PasswordConfirmation::isRecent($request)) {
            redirect()->setIntendedUrl(route('profile.edit'));

            return to_route('password.confirm');
        }

        Auth::logout();

        $user->delete();

        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/');
    }
}
