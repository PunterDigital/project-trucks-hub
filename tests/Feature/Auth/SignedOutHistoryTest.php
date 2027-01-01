<?php

namespace Tests\Feature\Auth;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Every way out of an account clears the page data in the browser's history (#7437). */
class SignedOutHistoryTest extends TestCase
{
    use RefreshDatabase;

    private function assertHistoryClearedAt(string $address): void
    {
        $page = fn () => AssertableInertia::fromTestResponse($this->get($address)->assertOk())->toArray();

        $first = $page();
        $this->assertTrue($first['encryptHistory'] ?? false);
        $this->assertTrue($first['clearHistory'] ?? false);
        // Once is enough.
        $this->assertFalse($page()['clearHistory'] ?? false);
    }

    public function test_signing_out(): void
    {
        $this->actingAs(User::factory()->create())->post(route('logout'))->assertRedirect(route('home'));

        $this->assertHistoryClearedAt(route('home'));
    }

    public function test_signing_out_of_the_admin_panel(): void
    {
        $staff = User::factory()->withTwoFactor()->create();
        $staff->forceFill(['is_staff' => true])->save();

        $this->actingAs($staff)->post(route('filament.admin.auth.logout'))->assertRedirect(route('home'));

        $this->assertGuest();
        $this->assertHistoryClearedAt(route('home'));
    }

    public function test_deleting_the_account(): void
    {
        $this->actingAs(User::factory()->create())
            ->delete(route('profile.destroy'), ['password' => 'password'])->assertRedirect(route('home'));

        $this->assertHistoryClearedAt(route('home'));
    }

    public function test_being_suspended(): void
    {
        $user = User::factory()->create();
        $user->forceFill(['suspended_at' => now()])->save();

        $this->actingAs($user)->get(route('dashboard'))->assertRedirect(route('login'));

        $this->assertHistoryClearedAt(route('login'));
    }

    public function test_a_password_changed_elsewhere(): void
    {
        $this->actingAs(User::factory()->create())
            ->withSession(['password_hash_web' => Hash::make('another')])
            ->get(route('dashboard'))->assertRedirect(route('login'));

        $this->assertHistoryClearedAt(route('login'));
    }
}
