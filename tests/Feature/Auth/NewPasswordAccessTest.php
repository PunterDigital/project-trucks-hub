<?php

namespace Tests\Feature\Auth;

use App\Actions\Fortify\ResetUserPassword;
use App\Models\DeviceAuthorization;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/** What a new password ends (#7433): other sessions, linked apps, passkeys, unconfirmed sign-ins. */
class NewPasswordAccessTest extends TestCase
{
    use RefreshDatabase;

    private const STEAM_ID = '76561198000000001';

    private function reset(User $user): void
    {
        app(ResetUserPassword::class)->reset($user, [
            'password' => 'reset-password-123',
            'password_confirmation' => 'reset-password-123',
        ]);
    }

    private function addAccess(User $user): void
    {
        $user->forceFill([
            'steam_id' => self::STEAM_ID,
            'two_factor_secret' => encrypt('secret'),
            'two_factor_recovery_codes' => encrypt('[]'),
            'two_factor_confirmed_at' => now(),
        ])->save();
        $user->createToken('Gaming PC', ['sync']);
        DeviceAuthorization::query()->create([
            'device_code_hash' => DeviceAuthorization::hashDeviceCode('code-'.$user->id),
            'user_code' => DeviceAuthorization::newUserCode(),
            'client_name' => 'Laptop',
            'user_id' => $user->id,
            'approved_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);
        DB::table('passkeys')->insert([
            'user_id' => $user->id,
            'name' => 'Phone',
            'credential_id' => 'credential-'.$user->id,
            'credential' => '{}',
        ]);
    }

    /** Sign in for real, so the session holds what a browser's would. */
    private function browserOf(User $user): void
    {
        $this->post(route('login.store'), ['email' => $user->email, 'password' => 'password']);
        $this->get(route('profile.edit'))->assertOk();
    }

    /** The next request reads the driver from the database again, as in a new process. */
    private function nextRequest(): void
    {
        Auth::forgetGuards();
    }

    public function test_a_password_changed_elsewhere_signs_this_browser_out(): void
    {
        $user = User::factory()->create();
        $this->browserOf($user);

        $user->setChosenPassword('changed-elsewhere-123');
        $this->nextRequest();

        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_a_password_reset_signs_this_browser_out(): void
    {
        $user = User::factory()->create();
        $this->browserOf($user);

        $this->reset($user);
        $this->nextRequest();

        $this->get(route('profile.edit'))->assertRedirect(route('login'));
        $this->assertGuest();
    }

    public function test_the_browser_that_changes_the_password_stays_signed_in(): void
    {
        $user = User::factory()->create();
        $this->browserOf($user);

        $this->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();
        $this->nextRequest();

        $this->get(route('profile.edit'))->assertOk();
    }

    public function test_a_remembered_browser_gets_a_cookie_for_the_new_password(): void
    {
        $user = User::factory()->create();
        $name = Auth::guard('web')->getRecallerName();
        $change = ['current_password' => 'password', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];

        $this->actingAs($user)->withCookie($name, 'old')
            ->put(route('user-password.update'), $change)
            ->assertSessionHasNoErrors()
            ->assertCookie($name);
    }

    public function test_changing_the_password_keeps_linked_apps_unless_asked(): void
    {
        $user = User::factory()->create();
        $this->addAccess($user);

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'password',
            'password' => 'new-password-123',
            'password_confirmation' => 'new-password-123',
        ])->assertSessionHasNoErrors();
        $this->assertSame(1, $user->tokens()->count());

        $this->actingAs($user)->put(route('user-password.update'), [
            'current_password' => 'new-password-123',
            'password' => 'newer-password-123',
            'password_confirmation' => 'newer-password-123',
            'unlink_apps' => '1',
        ])->assertSessionHasNoErrors();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, DeviceAuthorization::query()->count());
        $this->assertSame(1, $user->passkeys()->count());
    }

    public function test_a_reset_removes_apps_and_passkeys_and_keeps_steam_on_a_confirmed_account(): void
    {
        $user = User::factory()->create();
        $other = User::factory()->create();
        $this->addAccess($user);
        $other->createToken('Other PC', ['sync']);

        $this->reset($user);

        $user->refresh();
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, $user->passkeys()->count());
        $this->assertSame(0, DeviceAuthorization::query()->count());
        $this->assertSame(self::STEAM_ID, $user->steam_id);
        $this->assertNotNull($user->two_factor_confirmed_at);
        $this->assertSame(1, $other->tokens()->count());
    }

    public function test_a_reset_of_an_unconfirmed_account_also_removes_steam_and_two_factor(): void
    {
        $user = User::factory()->unverified()->create();
        $this->addAccess($user);

        $this->reset($user);

        $user->refresh();
        $this->assertNull($user->steam_id);
        $this->assertNull($user->two_factor_secret);
        $this->assertNull($user->two_factor_recovery_codes);
        $this->assertNull($user->two_factor_confirmed_at);
        $this->assertSame(0, $user->tokens()->count());
        $this->assertSame(0, $user->passkeys()->count());
    }

    public function test_steam_is_not_linked_before_the_email_is_confirmed(): void
    {
        config(['services.steam.enabled' => true, 'services.steam.client_secret' => null]);
        Socialite::fake('steam', (new SocialiteUser)->map(['id' => self::STEAM_ID, 'nickname' => 'Dave', 'avatar' => null]));
        $user = User::factory()->unverified()->create();

        $this->actingAs($user)->get(route('steam.redirect'))->assertRedirect(route('verification.notice'));

        $this->actingAs($user)->withSession(['steam_state' => 'open-flow'])
            ->get(route('steam.callback', ['state' => 'open-flow']))
            ->assertRedirect(route('verification.notice'));
        $this->assertNull($user->refresh()->steam_id);
    }
}
