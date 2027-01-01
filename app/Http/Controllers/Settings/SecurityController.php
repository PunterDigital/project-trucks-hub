<?php

namespace App\Http\Controllers\Settings;

use App\Enums\SecurityEventType;
use App\Http\Controllers\Controller;
use App\Http\Requests\Settings\PasswordUpdateRequest;
use App\Http\Requests\Settings\TwoFactorAuthenticationRequest;
use App\Support\AccountAccess;
use App\Support\PasswordConfirmation;
use App\Support\SecurityLog;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Fortify\Features;

class SecurityController extends Controller
{
    /**
     * Show the user's security settings page.
     */
    public function edit(TwoFactorAuthenticationRequest $request): Response
    {
        $props = [
            'canManageTwoFactor' => Features::canManageTwoFactorAuthentication(),
            'canManagePasskeys' => Features::canManagePasskeys(),
            'passkeys' => Features::canManagePasskeys()
                ? $request->user()
                    ->passkeys()
                    ->select(['id', 'name', 'credential', 'created_at', 'last_used_at'])
                    ->latest()
                    ->get()
                    ->map(fn ($passkey) => [
                        'id' => $passkey->id,
                        'name' => $passkey->name,
                        'authenticator' => $passkey->authenticator,
                        'created_at_diff' => $passkey->created_at->diffForHumans(),
                        'last_used_at_diff' => $passkey->last_used_at?->diffForHumans(),
                    ])
                    ->values()
                    ->all()
                : [],
            'passwordRules' => Password::defaults()->toPasswordRulesString(),
            'hasPassword' => $request->user()->hasPassword(),
        ];

        if (Features::canManageTwoFactorAuthentication()) {
            $request->ensureStateIsValid();

            $props['twoFactorEnabled'] = $request->user()->hasEnabledTwoFactorAuthentication();
            $props['requiresConfirmation'] = Features::optionEnabled(Features::twoFactorAuthentication(), 'confirm');
        }

        return Inertia::render('settings/Security', $props);
    }

    /**
     * Update the user's password.
     */
    public function update(PasswordUpdateRequest $request): RedirectResponse
    {
        $user = $request->user();
        $hadPassword = $user->hasPassword();

        // Setting a first password skips "current password", so it needs a recent
        // confirmation (Steam or passkey) like the Security page itself.
        if (! $hadPassword && ! PasswordConfirmation::isRecent($request)) {
            redirect()->setIntendedUrl(route('security.edit'));

            return to_route('password.confirm');
        }

        $user->setChosenPassword((string) $request->string('password'));
        SecurityLog::tell($hadPassword ? SecurityEventType::PasswordChanged : SecurityEventType::PasswordSet, $user);

        if ($request->boolean('unlink_apps')) {
            if ($user->tokens()->exists()) {
                SecurityLog::record(SecurityEventType::AppUnlinked, $user);
            }
            AccountAccess::unlinkApps($user);
        }

        // Other browsers are signed out by the new password (#7433). This one's "remember me"
        // cookie holds the old one, so it gets a new cookie.
        $guard = Auth::guard('web');
        if ($request->hasCookie($guard->getRecallerName())) {
            SecurityLog::withoutSignIn(fn () => $guard->login($user, remember: true));
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $hadPassword ? __('Password updated.') : __('Password set.')]);

        return back();
    }
}
