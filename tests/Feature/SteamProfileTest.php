<?php

namespace Tests\Feature;

use App\Enums\CompanyRole;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\LiveStatus;
use App\Models\User;
use App\Notifications\HubNotice;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Symfony\Component\HttpFoundation\Response;
use Tests\TestCase;

/** "Show my Steam profile" (#7458). */
class SteamProfileTest extends TestCase
{
    use RefreshDatabase;

    private const STEAM_ID = '76561198000000777';

    private const NOTICE_MIGRATION = 'migrations/2027_01_01_170100_tell_drivers_about_the_steam_profile_switch.php';

    private function steamDriver(): User
    {
        $driver = User::factory()->create();
        $driver->forceFill(['steam_id' => self::STEAM_ID])->save();

        return $driver->refresh();
    }

    public function test_the_steam_account_is_on_no_page_while_the_switch_is_off(): void
    {
        $driver = $this->steamDriver();
        $this->assertFalse($driver->show_steam_profile);
        $company = Company::factory()->create();
        $company->members()->create(['user_id' => $driver->id, 'role' => CompanyRole::Owner]);
        $job = Delivery::factory()->for($driver)->create(['company_id' => $company->id]);
        LiveStatus::query()->create(['user_id' => $driver->id, 'cargo_name' => 'Apples', 'pos_x' => 1.0, 'pos_z' => 1.0, 'updated_at' => now()]);

        $urls = [
            route('home'),
            route('drivers.index', ['search' => $driver->name]),
            route('drivers.show', $driver),
            route('jobs.show', $job),
            route('companies.index'),
            route('companies.show', $company),
            route('leaderboards'),
            route('map'),
            url('/sitemap.xml'),
        ];
        $mate = User::factory()->create();
        $company->members()->create(['user_id' => $mate->id, 'role' => CompanyRole::Driver]);

        foreach ([null, $mate, $driver] as $viewer) {
            if ($viewer !== null) {
                $this->actingAs($viewer);
            }
            foreach ($urls as $url) {
                // The page itself, and the props an Inertia visit gets.
                $this->assertNoSteam($this->get($url)->assertOk(), $url);
            }
            $this->get(route('drivers.show', $driver))
                ->assertInertia(fn ($page) => $page->component('drivers/Show')->where('driver.steam_url', null));
        }
    }

    public function test_the_api_never_sends_the_steam_account(): void
    {
        $driver = $this->steamDriver();
        $driver->update(['show_steam_profile' => true]);
        Delivery::factory()->for($driver)->create();
        Sanctum::actingAs($driver, ['sync']);

        foreach (app('router')->getRoutes() as $route) {
            if (str_starts_with($route->uri(), 'api/v1') && in_array('GET', $route->methods(), true) && $route->parameterNames() === []) {
                $this->assertNoSteam($this->getJson('/'.$route->uri()), $route->uri());
            }
        }
    }

    public function test_a_driver_can_show_and_hide_the_link(): void
    {
        $driver = $this->steamDriver();
        $profile = ['name' => $driver->name, 'email' => $driver->email, 'username' => $driver->username];

        $this->actingAs($driver)->get(route('profile.edit'))
            ->assertInertia(fn ($page) => $page->where('showSteamProfile', false));

        $this->patch(route('profile.update'), [...$profile, 'show_steam_profile' => '1'])->assertSessionHasNoErrors();
        $this->assertTrue($driver->refresh()->show_steam_profile);
        $this->get(route('drivers.show', $driver))
            ->assertInertia(fn ($page) => $page->where('driver.steam_url', 'https://steamcommunity.com/profiles/'.self::STEAM_ID));

        // A form without the switch leaves it as it is.
        $this->patch(route('profile.update'), $profile)->assertSessionHasNoErrors();
        $this->assertTrue($driver->refresh()->show_steam_profile);

        $this->patch(route('profile.update'), [...$profile, 'show_steam_profile' => '0'])->assertSessionHasNoErrors();
        $this->assertNoSteam($this->get(route('drivers.show', $driver))->assertOk(), 'profile');
        $this->assertFalse(PrivacyController::exportFor($driver->refresh())['account']['show_steam_profile']);
    }

    public function test_the_switch_only_shows_with_steam_linked_and_goes_off_when_it_is_unlinked(): void
    {
        $driver = $this->steamDriver();
        $driver->update(['show_steam_profile' => true]);

        $this->actingAs($driver)->withSession(['auth.password_confirmed_at' => time()])
            ->delete(route('steam.destroy'));

        $this->assertNull($driver->refresh()->steam_id);
        $this->assertFalse($driver->show_steam_profile);
        $this->get(route('profile.edit'))->assertInertia(fn ($page) => $page->where('showSteamProfile', null));
    }

    public function test_drivers_whose_link_showed_get_one_notice(): void
    {
        $steam = $this->steamDriver();
        $email = User::factory()->create();
        $suspended = User::factory()->create();
        $suspended->forceFill(['steam_id' => '76561198000000778', 'suspended_at' => now()])->save();

        $migration = require database_path(self::NOTICE_MIGRATION);
        $migration->up();
        $migration->up();

        $this->assertSame(1, $steam->notifications()->count());
        $this->assertSame(0, $email->notifications()->count());
        $this->assertSame(0, $suspended->notifications()->count());

        $notice = $steam->notifications()->firstOrFail();
        $this->assertSame(HubNotice::class, $notice->type);
        $this->assertNull($notice->read_at);
        $this->actingAs($steam)->get(route('dashboard'))->assertInertia(fn ($page) => $page
            ->where('notifications.unread', 1)
            ->where('notifications.items.0.type', 'steam_profile_hidden'));
        $this->post(route('notifications.open', $notice->id))->assertRedirect(route('profile.edit'));
    }

    public function test_the_privacy_page_says_when_the_link_shows(): void
    {
        $page = (string) file_get_contents(resource_path('js/pages/legal/Privacy.vue'));

        $this->assertStringContainsString(
            "Your Steam profile link shows on your driver page only if you turn on 'Show my Steam profile'.",
            (string) preg_replace('/\s+/', ' ', $page),
        );
    }

    /** @param TestResponse<Response> $response */
    private function assertNoSteam(TestResponse $response, string $where): void
    {
        $this->assertStringNotContainsString(self::STEAM_ID, (string) $response->getContent(), $where);
        $this->assertStringNotContainsString('steamcommunity.com', (string) $response->getContent(), $where);
    }
}
