<?php

namespace Tests\Feature;

use App\Admin\Housekeeping;
use App\Enums\SecurityEventType;
use App\Filament\Resources\Users\Pages\ListUsers;
use App\Filament\Resources\Users\Pages\ViewUser;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\AdminAuditLog;
use App\Models\DeviceAuthorization;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Notifications\SecurityNotice;
use App\Support\SecurityLog;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schema;
use Laravel\Fortify\RecoveryCode;
use Laravel\Passkeys\Events\PasskeyDeleted;
use Laravel\Passkeys\Events\PasskeyRegistered;
use Laravel\Passkeys\Passkey;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Livewire\Livewire;
use ParagonIE\ConstantTime\Base64UrlSafe;
use PragmaRX\Google2FA\Google2FA;
use Tests\TestCase;

/** Sign-ins, failed sign-ins and account changes are recorded for 90 days (#7448). */
class SecurityLogTest extends TestCase
{
    use RefreshDatabase;

    /** @return list<string> */
    private function events(?User $user): array
    {
        return SecurityEvent::query()->where('user_id', $user?->id)->orderBy('id')->get()->map(fn (SecurityEvent $e) => $e->event->value)->values()->all();
    }

    private function signIn(string $email, string $password = 'password', string $ip = '192.0.2.7'): void
    {
        $this->withServerVariables(['REMOTE_ADDR' => $ip])->post(route('login.store'), ['email' => $email, 'password' => $password]);
    }

    public function test_a_sign_in_is_recorded_with_the_ip_address(): void
    {
        $user = User::factory()->create();

        $this->signIn($user->email);

        $this->assertAuthenticatedAs($user);
        $event = SecurityEvent::query()->sole();
        $this->assertSame([$user->id, SecurityEventType::SignedIn, '192.0.2.7'], [$event->user_id, $event->event, $event->ip_address]);
        $this->assertTrue($event->created_at->isToday());
    }

    public function test_a_failed_sign_in_never_stores_what_was_typed(): void
    {
        $user = User::factory()->create(['email' => 'ann@example.com']);

        $this->signIn('ann@example.com', 'typed-password-1');
        $this->signIn('nobody@example.net', 'typed-password-2');

        $this->assertGuest();
        $this->assertSame(['sign_in_failed'], $this->events($user));
        $this->assertSame(['sign_in_failed'], $this->events(null));
        $stored = (string) json_encode(DB::table('security_events')->get());
        foreach (['ann@', 'nobody', 'example', 'typed-password'] as $typed) {
            $this->assertStringNotContainsString($typed, $stored);
        }
        $this->assertSame(['id', 'user_id', 'event', 'ip_address', 'created_at'], Schema::getColumnListing('security_events'));
    }

    public function test_confirming_the_password_is_not_a_sign_in(): void
    {
        $user = User::factory()->create();

        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'wrong'])->assertSessionHasErrors('password');
        $this->actingAs($user)->post(route('password.confirm.store'), ['password' => 'password'])->assertSessionHasNoErrors();

        $this->assertSame([], $this->events($user));
    }

    public function test_the_two_factor_step_is_recorded(): void
    {
        $user = User::factory()->create();
        $secret = app(Google2FA::class)->generateSecretKey();
        $user->forceFill([
            'two_factor_secret' => encrypt($secret),
            'two_factor_recovery_codes' => encrypt((string) json_encode([RecoveryCode::generate()])),
            'two_factor_confirmed_at' => now(),
        ])->save();

        $this->signIn($user->email);
        $this->assertSame([], $this->events($user), 'The password alone signs nobody in.');

        $this->post(route('two-factor.login.store'), ['code' => '000000']);
        $this->assertSame(['two_factor_failed'], $this->events($user));

        $this->signIn($user->email);
        $this->post(route('two-factor.login.store'), ['code' => app(Google2FA::class)->getCurrentOtp($secret)]);
        $this->assertAuthenticatedAs($user);
        $this->assertSame(['two_factor_failed', 'signed_in'], $this->events($user));
    }

    public function test_a_refused_passkey_sign_in_is_recorded(): void
    {
        $user = User::factory()->create();
        $attempt = function (string $rawId): void {
            $challenge = $this->getJson(route('passkey.login-options'))->assertOk()->json('options.challenge');
            $id = Base64UrlSafe::encodeUnpadded($rawId);
            $client = (string) json_encode(['type' => 'webauthn.get', 'challenge' => $challenge, 'origin' => 'http://localhost']);
            $this->postJson(route('passkey.login'), ['credential' => [
                'id' => $id,
                'rawId' => $id,
                'type' => 'public-key',
                'response' => [
                    'clientDataJSON' => Base64UrlSafe::encodeUnpadded($client),
                    'authenticatorData' => Base64UrlSafe::encodeUnpadded(hash('sha256', 'localhost', true)."\x05\x00\x00\x00\x01"),
                    'signature' => Base64UrlSafe::encodeUnpadded('not-a-signature'),
                    'userHandle' => null,
                ],
            ]])->assertUnprocessable();
        };
        DB::table('passkeys')->insert([
            'user_id' => $user->id,
            'name' => 'Phone',
            'credential_id' => Base64UrlSafe::encodeUnpadded('known-credential'),
            'credential' => json_encode([
                'publicKeyCredentialId' => Base64UrlSafe::encodeUnpadded('known-credential'),
                'type' => 'public-key',
                'transports' => [],
                'attestationType' => 'none',
                'trustPath' => [],
                'aaguid' => '00000000-0000-0000-0000-000000000000',
                'credentialPublicKey' => Base64UrlSafe::encodeUnpadded('not-a-key'),
                'userHandle' => Base64UrlSafe::encodeUnpadded((string) $user->id),
                'counter' => 0,
            ]),
        ]);

        $attempt('unknown-credential');
        $this->assertSame(['sign_in_failed'], $this->events(null));

        $attempt('known-credential');
        $this->assertSame(['sign_in_failed'], $this->events($user));
        $this->assertGuest();
    }

    public function test_changing_the_password_is_recorded_and_the_driver_is_told(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->createToken('Gaming PC', ['sync']);
        $form = ['current_password' => 'password', 'password' => 'new-password-123', 'password_confirmation' => 'new-password-123'];

        // With a "remember me" cookie the driver is logged in again: not another sign-in.
        $this->actingAs($user)->withCookie(Auth::guard('web')->getRecallerName(), 'x')
            ->put(route('user-password.update'), [...$form, 'unlink_apps' => true])->assertSessionHasNoErrors();

        $this->assertSame(['password_changed', 'app_unlinked'], $this->events($user));
        Notification::assertSentToTimes($user, SecurityNotice::class, 1);
        Notification::assertSentTo($user, SecurityNotice::class, function (SecurityNotice $notice, array $channels) use ($user): bool {
            return $notice->type === 'password_changed'
                && $channels === ['database', 'mail']
                && ! str_contains((string) $notice->toMail($user)->render(), 'new-password');
        });
    }

    public function test_a_first_password_and_a_reset_are_recorded(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $user->forceFill(['password_set_at' => null])->save();

        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()])
            ->put(route('user-password.update'), ['password' => 'new-password-123', 'password_confirmation' => 'new-password-123'])
            ->assertSessionHasNoErrors();
        Auth::forgetGuards();
        $this->flushSession();
        $this->post(route('password.update'), [
            'token' => Password::broker()->createToken($user->fresh()),
            'email' => $user->email,
            'password' => 'reset-password-123',
            'password_confirmation' => 'reset-password-123',
        ])->assertSessionHasNoErrors();

        $this->assertSame(['password_set', 'password_reset'], $this->events($user));
        $types = Notification::sent($user, SecurityNotice::class)->map(fn (SecurityNotice $n) => $n->type)->all();
        $this->assertSame(['password_set', 'password_reset'], $types);
    }

    public function test_two_factor_changes_are_recorded_and_the_driver_is_told(): void
    {
        Notification::fake();
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        // A set-up that is started and dropped changes nothing.
        $this->post(route('two-factor.enable'));
        $this->delete(route('two-factor.disable'));
        $this->assertSame([], $this->events($user));

        $this->post(route('two-factor.enable'));
        $code = app(Google2FA::class)->getCurrentOtp(decrypt($user->fresh()->two_factor_secret));
        $this->post(route('two-factor.confirm'), ['code' => $code])->assertSessionHasNoErrors();
        $this->post(route('two-factor.regenerate-recovery-codes'));
        $this->post(route('two-factor.enable'), ['force' => true]);
        $this->delete(route('two-factor.disable'));

        $expected = ['two_factor_enabled', 'recovery_codes_renewed', 'two_factor_changed', 'two_factor_disabled'];
        $this->assertSame($expected, $this->events($user));
        $this->assertSame($expected, Notification::sent($user, SecurityNotice::class)->map(fn (SecurityNotice $n) => $n->type)->all());
    }

    public function test_email_steam_passkey_and_app_changes_are_recorded(): void
    {
        Notification::fake();
        config(['services.steam.enabled' => true, 'services.steam.client_secret' => null]);
        Socialite::fake('steam', (new SocialiteUser)->map(['id' => '76561198000000001', 'nickname' => 'Dave', 'avatar' => null]));
        $user = User::factory()->create();
        $this->actingAs($user)->withSession(['auth.password_confirmed_at' => time()]);

        $this->get(route('steam.redirect'));
        $this->get(route('steam.callback', ['state' => session('steam_state')]));
        $this->delete(route('steam.destroy'));

        $profile = ['name' => 'New Name', 'username' => $user->username, 'email' => $user->email];
        $this->patch(route('profile.update'), $profile)->assertSessionHasNoErrors();
        $this->patch(route('profile.update'), [...$profile, 'email' => 'new@example.com', 'current_password' => 'password'])->assertSessionHasNoErrors();

        event(new PasskeyRegistered($user, new Passkey));
        event(new PasskeyDeleted($user, new Passkey));

        DeviceAuthorization::query()->create([
            'device_code_hash' => DeviceAuthorization::hashDeviceCode('code'),
            'user_code' => DeviceAuthorization::newUserCode(),
            'client_name' => 'Laptop',
            'user_id' => $user->id,
            'approved_at' => now(),
            'expires_at' => now()->addMinutes(10),
        ]);
        $token = $this->postJson(route('api.device.token'), ['device_code' => 'code'])->assertOk()->json('access_token');
        // The new address isn't confirmed yet, and Linked apps needs that.
        $user->fresh()->markEmailAsVerified();
        Auth::forgetGuards();
        $this->actingAs($user->fresh())->delete(route('devices.destroy', $user->tokens()->sole()->id))->assertRedirect(route('devices.index'));
        $this->delete(route('devices.destroy', 999999))->assertRedirect(route('devices.index'));
        // "Unlink" in the app itself.
        $this->app['auth']->forgetGuards();
        $this->withToken($user->createToken('Laptop', ['sync'])->plainTextToken)->deleteJson('/api/v1/token')->assertNoContent();

        $this->assertIsString($token);
        $this->assertSame(
            ['steam_linked', 'steam_unlinked', 'email_changed', 'passkey_added', 'passkey_removed', 'app_linked', 'app_unlinked', 'app_unlinked'],
            $this->events($user),
        );
        $this->assertStringNotContainsString('new@example.com', (string) json_encode(DB::table('security_events')->get()));
    }

    public function test_a_record_that_cannot_be_written_does_not_stop_a_sign_in(): void
    {
        $user = User::factory()->create();
        Schema::drop('security_events');

        $this->signIn($user->email);

        $this->assertAuthenticatedAs($user);
    }

    public function test_records_go_after_90_days_or_with_the_account(): void
    {
        $this->travelTo('2027-06-01 12:00:00');
        [$ann, $bob] = [User::factory()->create(), User::factory()->create()];
        $add = fn (?User $user, int $days) => (new SecurityEvent)->forceFill(['user_id' => $user?->id, 'event' => 'signed_in', 'created_at' => now()->subDays($days)])->save();
        $add($ann, 91);
        $add(null, 91);
        $add($ann, 89);
        $add($bob, 89);

        $this->artisan('hub:prune')->expectsOutput('Sign-in records deleted: 2')->assertSuccessful();
        $this->assertSame(2, SecurityEvent::query()->count());

        $ann->delete();
        $this->assertSame([$bob->id], SecurityEvent::query()->pluck('user_id')->all());
        $this->assertSame(90, Housekeeping::SECURITY_EVENT_KEEP_DAYS);
    }

    public function test_the_export_holds_the_drivers_own_records(): void
    {
        [$ann, $bob] = [User::factory()->create(), User::factory()->create()];
        $this->travelTo('2027-06-01 12:00:00');
        $this->signIn($ann->email, 'password', '192.0.2.1');
        Auth::logout();
        $this->signIn($bob->email, 'password', '192.0.2.2');

        $this->assertSame(
            [['event' => 'signed_in', 'ip_address' => '192.0.2.1', 'created_at' => '2027-06-01T12:00:00+00:00']],
            PrivacyController::exportFor($ann)['security_events'],
        );
        // Making an export is not a record.
        $this->assertSame(['signed_in'], $this->events($ann));
    }

    public function test_the_command_shows_one_account_and_counts_the_rest(): void
    {
        $this->travelTo('2027-06-01 12:00:00');
        [$ann, $bob] = [User::factory()->create(['username' => 'ann']), User::factory()->create(['username' => 'bob'])];
        $this->signIn($ann->email, 'wrong', '192.0.2.1');
        $this->signIn($bob->email, 'wrong', '192.0.2.2');
        $this->signIn('nobody@example.net', 'wrong', '192.0.2.3');
        $this->travelTo('2027-06-03 08:30:00');
        $this->signIn($ann->email, 'password', '192.0.2.1');

        $this->artisan('hub:security-log', ['username' => 'ann'])
            ->expectsTable(['Time', 'Event', 'IP address'], [
                ['2027-06-03 08:30:00', 'signed_in', '192.0.2.1'],
                ['2027-06-01 12:00:00', 'sign_in_failed', '192.0.2.1'],
            ])
            ->expectsTable(['Day', 'Failed', 'Of which matched no account'], [['2027-06-01', 3, 1]])
            ->assertSuccessful();

        Artisan::call('hub:security-log', ['username' => 'ann', '--days' => 1]);
        $output = Artisan::output();
        $this->assertStringNotContainsString('sign_in_failed', $output);
        $this->assertStringContainsString('None.', $output);
        $this->assertStringNotContainsString('bob', $output);
        $this->assertStringNotContainsString('@', $output);

        $this->assertSame(2, AdminAuditLog::query()->where('action', 'user.security_log_viewed')->where('target_id', $ann->id)->count());
        $this->artisan('hub:security-log', ['username' => 'carol'])->expectsOutput('No account with that username.')->assertFailed();
        $this->artisan('hub:security-log', ['username' => 'ann', '--days' => '91'])->assertFailed();
        $this->artisan('hub:security-log', ['username' => 'ann', '--days' => 'x'])->assertFailed();
    }

    public function test_staff_see_an_email_address_only_on_the_drivers_page_and_each_visit_is_logged(): void
    {
        $staff = User::factory()->withTwoFactor()->create(['name' => 'Sam Staff']);
        $staff->forceFill(['is_staff' => true])->save();
        $ann = User::factory()->create(['name' => 'Ann Archer', 'email' => 'ann@example.com']);
        $bob = User::factory()->create(['name' => 'Bob Baker', 'email' => 'bob@example.com']);
        $this->actingAs($staff);

        $this->get('/admin/users')->assertOk()->assertSee('Ann Archer')->assertDontSee('ann@example.com');
        Livewire::test(ListUsers::class)
            ->searchTable('ann@example.com')
            ->assertCanSeeTableRecords([$ann])
            ->assertCanNotSeeTableRecords([$bob]);
        $this->assertSame(0, AdminAuditLog::query()->count());

        $this->get("/admin/users/{$ann->id}")->assertOk()->assertSee('ann@example.com');
        $entry = AdminAuditLog::query()->sole();
        $this->assertSame(['user.viewed', $staff->id, $ann->id], [$entry->action, $entry->staff_id, $entry->target_id]);

        // Once per visit, not for what happens on the page.
        Livewire::test(ViewUser::class, ['record' => $ann->getKey()])->call('$refresh');
        $this->assertSame(2, AdminAuditLog::query()->count());
    }

    public function test_every_type_fits_the_column(): void
    {
        $user = User::factory()->create();
        foreach (SecurityEventType::cases() as $type) {
            $this->assertLessThanOrEqual(32, strlen($type->value));
            SecurityLog::record($type, $user);
        }

        $this->assertCount(count(SecurityEventType::cases()), $this->events($user));
    }
}
