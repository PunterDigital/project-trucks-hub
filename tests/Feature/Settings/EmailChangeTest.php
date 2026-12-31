<?php

namespace Tests\Feature\Settings;

use App\Models\User;
use App\Notifications\SecurityNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Notification;
use Laravel\Socialite\Facades\Socialite;
use Laravel\Socialite\Two\User as SocialiteUser;
use Tests\TestCase;

/** Changing the account's email address needs a confirmation and tells the old address (#7430). */
class EmailChangeTest extends TestCase
{
    use RefreshDatabase;

    /**
     * @param  array<string, mixed>  $extra
     * @return array<string, mixed>
     */
    private function form(User $user, array $extra = []): array
    {
        return ['name' => $user->name, 'username' => $user->username, 'email' => 'new@example.com', ...$extra];
    }

    public function test_it_needs_the_current_password(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), $this->form($user))
            ->assertSessionHasErrors('current_password');
        $this->actingAs($user)->patch(route('profile.update'), $this->form($user, ['current_password' => 'wrong']))
            ->assertSessionHasErrors('current_password');

        $this->assertSame('old@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_the_old_address_gets_a_notice(): void
    {
        Notification::fake();
        $user = User::factory()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), $this->form($user, ['current_password' => 'password']))
            ->assertSessionHasNoErrors();

        $this->assertSame('new@example.com', $user->fresh()->email);
        Notification::assertSentOnDemand(SecurityNotice::class, function (SecurityNotice $notice, array $channels, AnonymousNotifiable $to): bool {
            $mail = (string) $notice->toMail($to)->render();

            return $channels === ['mail']
                && $to->routes['mail'] === 'old@example.com'
                && ! str_contains($mail, 'new@example.com');
        });
    }

    public function test_an_address_that_was_never_confirmed_gets_no_notice(): void
    {
        Notification::fake();
        $user = User::factory()->unverified()->create(['email' => 'typo@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), $this->form($user, ['current_password' => 'password']))
            ->assertSessionHasNoErrors();

        $this->assertSame('new@example.com', $user->fresh()->email);
        Notification::assertNothingSent();
    }

    public function test_the_rest_of_the_profile_needs_no_password(): void
    {
        $user = User::factory()->create(['email' => 'old@example.com']);

        $this->actingAs($user)->patch(route('profile.update'), $this->form($user, ['email' => 'old@example.com', 'name' => 'New Name']))
            ->assertSessionHasNoErrors();

        $this->assertSame('New Name', $user->fresh()->name);
    }

    public function test_a_steam_only_driver_confirms_with_steam(): void
    {
        config(['services.steam.enabled' => true, 'services.steam.client_secret' => null]);
        Socialite::fake('steam', (new SocialiteUser)->map(['id' => '76561198000000001', 'nickname' => 'Dave', 'avatar' => null]));
        $user = User::factory()->create(['email' => 'old@example.com']);
        $user->forceFill(['steam_id' => '76561198000000001', 'password_set_at' => null])->save();

        $this->actingAs($user)->patch(route('profile.update'), $this->form($user))->assertRedirect(route('password.confirm'));
        $this->assertSame('old@example.com', $user->fresh()->email);

        $this->get(route('steam.confirm'));
        $this->get(route('steam.callback', ['state' => session('steam_state')]))->assertRedirect(route('profile.edit'));
        $this->patch(route('profile.update'), $this->form($user))->assertRedirect(route('profile.edit'));
        $this->assertSame('new@example.com', $user->fresh()->email);
    }
}
