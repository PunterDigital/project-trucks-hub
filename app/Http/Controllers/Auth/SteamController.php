<?php

namespace App\Http\Controllers\Auth;

use App\Concerns\ProfileValidationRules;
use App\Enums\SecurityEventType;
use App\Http\Controllers\Controller;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Support\PasswordConfirmation;
use App\Support\SecurityLog;
use App\Support\SignupLabel;
use App\Support\TextInput;
use App\Support\Usernames;
use Illuminate\Auth\Events\Registered;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Str;
use Inertia\Inertia;
use Inertia\Response;
use Laravel\Socialite\Contracts\Provider;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\AbstractProvider;
use Throwable;

/**
 * Sign in with Steam. A known Steam account signs in (through the two-factor challenge when
 * the account has 2FA); a signed-in user links Steam to their account; a new Steam account
 * goes through a short "finish sign-up" form, since Steam gives no email address.
 */
class SteamController extends Controller
{
    use ProfileValidationRules;

    public static function enabled(): bool
    {
        // OpenID needs no key; STEAM_API_KEY only adds the name and avatar.
        return (bool) config('services.steam.enabled');
    }

    public function redirect(Request $request): RedirectResponse|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        if (($user = $request->user()) !== null && ($refused = $this->refuseLinking($request, $user)) !== null) {
            return $refused;
        }

        // Only someone who isn't signed in can be signing up (#8704).
        return $this->toSteam($request, $user === null ? SignupLabel::in($request) : null);
    }

    /** Confirm it's you by signing in through Steam again (drivers without a password). */
    public function confirm(Request $request): RedirectResponse|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        abort_unless(self::enabled() && $request->user()?->steam_id !== null, 404);

        $request->session()->put('steam_confirm', true);

        return $this->toSteam($request);
    }

    public function callback(Request $request): RedirectResponse
    {
        abort_unless(self::enabled(), 404);

        // Steam's OpenID has no state of its own, so a callback URL from someone else's sign-in
        // would otherwise link their Steam account to whoever opens it (#5519). Only the flow
        // this browser started, with the state kept in its session, may finish.
        $state = $request->query('state');
        $expected = $request->session()->pull('steam_state');

        if (! is_string($state) || ! is_string($expected) || $expected === '' || ! hash_equals($expected, $state)) {
            $request->session()->forget('steam_confirm');

            return to_route($request->user() ? 'connections.edit' : 'login')
                ->with('status', __('Steam sign-in failed. Please try again.'));
        }

        // Checked against the list again. It is part of the return address Steam signed, so a
        // changed one is refused like a changed state.
        $label = SignupLabel::in($request);

        try {
            $steam = $this->steamFor($state, $label)->user();
        } catch (Throwable $e) {
            report($e);

            return to_route($request->user() ? 'connections.edit' : 'login')
                ->with('status', __('Steam sign-in failed. Please try again.'));
        }

        $steamId = (string) $steam->getId();
        $existing = User::query()->where('steam_id', $steamId)->first();

        // "Confirm with Steam" on the confirm-password page: only the driver's own linked
        // Steam account counts, and it never links or switches accounts.
        if ($request->session()->pull('steam_confirm') === true && ($current = $request->user())) {
            if ($current->steam_id === null || $current->steam_id !== $steamId) {
                Inertia::flash('toast', ['type' => 'error', 'message' => __('That is not the Steam account linked to your driver.')]);

                return to_route('password.confirm');
            }

            $request->session()->passwordConfirmed();

            return redirect()->intended(route('security.edit'));
        }

        if ($current = $request->user()) {
            // Checked again: the account or the confirmation may have changed since the start.
            if (($refused = $this->refuseLinking($request, $current)) !== null) {
                return $refused;
            }

            if ($existing !== null) {
                Inertia::flash('toast', ['type' => 'error', 'message' => __('That Steam account is linked to another driver.')]);

                return to_route('connections.edit');
            }

            $current->forceFill([
                'steam_id' => $steamId,
                'avatar_url' => $current->avatar_url ?? $steam->getAvatar(),
            ])->save();
            SecurityLog::record(SecurityEventType::SteamLinked, $current);
            $current->notify(SecurityNotice::steamLinked());

            Inertia::flash('toast', ['type' => 'success', 'message' => __('Steam account linked.')]);

            return to_route('connections.edit');
        }

        if ($existing !== null) {
            if ($existing->two_factor_confirmed_at !== null) {
                $request->session()->put(['login.id' => $existing->getKey(), 'login.remember' => true]);

                return to_route('two-factor.login');
            }

            Auth::login($existing, remember: true);
            $request->session()->regenerate();

            return redirect()->intended(route('dashboard'));
        }

        $request->session()->put('steam_signup', [
            'steam_id' => $steamId,
            'nickname' => (string) $steam->getNickname(),
            'avatar' => $steam->getAvatar(),
        ]);

        return to_route('steam.complete', SignupLabel::query($label));
    }

    /** Whether this signed-in driver may link Steam now; a redirect that says why when not. */
    private function refuseLinking(Request $request, User $user): ?RedirectResponse
    {
        // A linked account is never replaced (#7430): unlink it first.
        if ($user->steam_id !== null) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('A Steam account is already linked. Unlink it first.')]);

            return to_route('connections.edit');
        }

        // Steam signs in without the password, so only the owner of the email may add it (#7433).
        if (! $user->hasVerifiedEmail()) {
            Inertia::flash('toast', ['type' => 'error', 'message' => __('Confirm your email address first, then link Steam.')]);

            return to_route('verification.notice');
        }

        return $this->needsConfirmation($request, __('Confirm it’s you, then link Steam.'));
    }

    /**
     * To the confirm page unless the driver confirmed recently (#7430). It comes back to
     * Connections, not to Steam: the confirm form is an Inertia request, which can't follow a
     * redirect to another site.
     */
    private function needsConfirmation(Request $request, string $message): ?RedirectResponse
    {
        if (PasswordConfirmation::isRecent($request)) {
            return null;
        }

        redirect()->setIntendedUrl(route('connections.edit'));
        Inertia::flash('toast', ['type' => 'info', 'message' => $message]);

        return to_route('password.confirm');
    }

    /** Send the browser to Steam with a fresh state that only its own session knows. */
    private function toSteam(Request $request, ?string $label = null): RedirectResponse|\Symfony\Component\HttpFoundation\RedirectResponse
    {
        $state = Str::random(40);
        $request->session()->put('steam_state', $state);

        return $this->steamFor($state, $label)->redirect();
    }

    /** The Steam provider with this flow's callback URL as its return_to. */
    private function steamFor(string $state, ?string $label): Provider
    {
        /** @var AbstractProvider $steam (Socialite::fake() swaps in a FakeProvider that forwards the call) */
        $steam = Socialite::driver('steam');
        $steam->redirectUrl($this->callbackUrl($state, $label));

        return $steam;
    }

    /** The callback URL with the flow's state and any sign-up label, signed by Steam as openid.return_to. */
    private function callbackUrl(string $state, ?string $label): string
    {
        $base = (string) (config('services.steam.redirect') ?: route('steam.callback'));

        return $base.(str_contains($base, '?') ? '&' : '?').http_build_query(['state' => $state, ...SignupLabel::query($label)]);
    }

    public function complete(Request $request): Response|RedirectResponse
    {
        $signup = $request->session()->get('steam_signup');
        if (! is_array($signup)) {
            return to_route('login');
        }

        return Inertia::render('auth/SteamComplete', [
            'nickname' => $signup['nickname'],
            'avatar' => $signup['avatar'],
            'suggestedUsername' => Usernames::suggest($signup['nickname']),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $signup = $request->session()->get('steam_signup');
        if (! is_array($signup)) {
            return to_route('login');
        }

        $request->merge(['username' => Str::lower(TextInput::of($request->input('username')))]);
        $data = $request->validate($this->profileRules());

        if (User::query()->where('steam_id', $signup['steam_id'])->exists()) {
            $request->session()->forget('steam_signup');

            return to_route('login');
        }

        $user = new User([
            'name' => $data['name'],
            'email' => $data['email'],
            'username' => $data['username'],
            // Steam accounts get a random password nobody knows (password_set_at stays null);
            // Settings → Security or "Forgot password" sets a real one.
            'password' => Str::random(64),
        ]);
        $user->forceFill([
            'steam_id' => $signup['steam_id'],
            'avatar_url' => $signup['avatar'],
            'signup_label' => SignupLabel::toStore($request->input(SignupLabel::FIELD)),
        ])->save();

        $request->session()->forget('steam_signup');

        event(new Registered($user));
        Auth::login($user, remember: true);
        $request->session()->regenerate();

        return to_route('signup-question.show');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();
        if ($user->steam_id === null) {
            return to_route('connections.edit');
        }

        if (($confirm = $this->needsConfirmation($request, __('Confirm it’s you, then unlink Steam.'))) !== null) {
            return $confirm;
        }

        // Another Steam account linked later isn't shown by this one's choice (#7458).
        $user->forceFill(['steam_id' => null, 'show_steam_profile' => false])->save();
        SecurityLog::record(SecurityEventType::SteamUnlinked, $user);
        $user->notify(SecurityNotice::steamUnlinked());

        Inertia::flash('toast', ['type' => 'success', 'message' => __('Steam account unlinked.')]);

        return to_route('connections.edit');
    }
}
