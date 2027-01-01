<?php

namespace Tests\Feature\Api;

use App\Enums\CompanyRole;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\LiveStatus;
use App\Models\User;
use App\Support\Leaderboard;
use App\Support\Period;
use App\Support\Stats;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

class JobSyncTest extends TestCase
{
    use RefreshDatabase;

    /** A row as ProjectTrucks stores it in its own `jobs` table. */
    public static function job(array $overrides = []): array
    {
        return [
            'id' => '7f1c6a8e-3c2b-4d9e-9a51-0c6f2b1e5d10',
            'truck_make' => 'Scania',
            'truck_model' => 'S',
            'source_city' => 'Calais',
            'source_company' => 'Tradeaux',
            'dest_city' => 'Paris',
            'dest_company' => 'Euroacres',
            'cargo_id' => 'apples',
            'cargo_name' => 'Apples',
            'cargo_mass_kg' => 18000,
            'declared_income' => 12450,
            'distance_km' => 291.4,
            'duration_sec' => 14400,
            'avg_speed_kmh' => 72.8,
            'fuel_used_l' => 95.2,
            'damage_delta' => 0.013,
            'started_at' => '2026-11-14T10:00:00Z',
            'completed_at' => '2026-11-14T14:00:00Z',
            'status' => 'DELIVERED',
            'source' => 'TELEMETRY',
            'flagged' => false,
            'flag_reason' => null,
            'notes' => 'Private note that must never leave the PC',
            ...$overrides,
        ];
    }

    private function driver(): array
    {
        $user = User::factory()->create();

        return [$user, $user->createToken('PT', ['sync'])->plainTextToken];
    }

    public function test_jobs_sync_and_resync_updates_the_same_row(): void
    {
        [$user, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonPath('jobs.0.id', self::job()['id']);

        $delivery = Delivery::query()->sole();
        $this->assertSame($user->id, $delivery->user_id);
        $this->assertSame(12450, $delivery->income);
        $this->assertSame('Paris', $delivery->dest_city);
        $this->assertSame('2026-11-14 14:00:00', $delivery->completed_at->utc()->format('Y-m-d H:i:s'));
        $this->assertArrayNotHasKey('notes', $delivery->getAttributes());

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job(['declared_income' => 13000])]])
            ->assertOk();
        $this->assertSame(1, Delivery::query()->count());
        $this->assertSame(13000, Delivery::query()->sole()->income);
    }

    public function test_the_games_figures_are_stored_and_count_as_income(): void
    {
        [$user, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job([
            'game_revenue' => 12890,
            'earned_xp' => 412,
            'cargo_damage' => 0.004,
            'costs' => 640,
            'cancel_penalty' => null,
        ])]])->assertOk();

        $delivery = Delivery::query()->sole();
        $this->assertSame(12450, $delivery->income);
        $this->assertSame(12890, $delivery->game_revenue);
        $this->assertSame(412, $delivery->earned_xp);
        $this->assertSame(0.004, $delivery->cargo_damage);
        $this->assertSame(640, $delivery->costs);
        $this->assertNull($delivery->cancel_penalty);
        $this->assertSame(12890, $delivery->summary()['income']);
        $this->assertSame(12890, Stats::totals($user->deliveries()->getQuery())['income']);
        $this->assertSame(12890, Leaderboard::drivers(Period::All, 'income')[0]['income']);

        $this->get(route('jobs.show', $delivery))->assertInertia(fn (Assert $page) => $page
            ->where('job.income', 12890)
            ->where('job.declared_income', 12450)
            ->where('job.game_revenue', 12890)
            ->where('job.earned_xp', 412)
            ->where('job.costs', 640)
            ->where('job.cancel_penalty', null));

        // A re-sync of the edited job replaces them, as for every other field.
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job(['game_revenue' => 13000, 'costs' => 0])]])
            ->assertOk();
        $delivery->refresh();
        $this->assertSame(13000, $delivery->game_revenue);
        $this->assertSame(0, $delivery->costs);
        $this->assertNull($delivery->earned_xp);
    }

    /** Nothing is paid for a cancelled job, and the totals leave it out (#8911). */
    public function test_a_cancelled_job_shows_no_income(): void
    {
        [$user, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [
            self::job(['status' => 'CANCELLED', 'cancel_penalty' => 1200]),
        ]])->assertOk();

        $delivery = Delivery::query()->sole();
        $this->assertSame(12450, $delivery->income);
        $this->assertNull($delivery->summary()['income']);
        $this->assertSame(0, Stats::totals($user->deliveries()->getQuery())['income']);

        $this->get(route('jobs.show', $delivery))->assertInertia(fn (Assert $page) => $page
            ->where('job.income', null)
            ->where('job.declared_income', 12450)
            ->where('job.cancel_penalty', 1200));
    }

    public function test_older_apps_without_the_games_figures_keep_working(): void
    {
        [$user, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])->assertOk();

        $delivery = Delivery::query()->sole();
        $this->assertNull($delivery->game_revenue);
        $this->assertNull($delivery->earned_xp);
        $this->assertNull($delivery->cargo_damage);
        $this->assertNull($delivery->costs);
        $this->assertNull($delivery->cancel_penalty);
        $this->assertSame(12450, $delivery->summary()['income']);
        $this->assertSame(12450, Stats::totals($user->deliveries()->getQuery())['income']);
    }

    public function test_out_of_range_game_figures_are_refused(): void
    {
        [, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job([
            'earned_xp' => -1,
            'cargo_damage' => 1.5,
            'costs' => -10,
            'cancel_penalty' => 'lots',
        ])]])->assertUnprocessable()
            ->assertJsonValidationErrors(['jobs.0.earned_xp', 'jobs.0.cargo_damage', 'jobs.0.costs', 'jobs.0.cancel_penalty']);
        $this->assertSame(0, Delivery::query()->count());
    }

    public function test_a_resync_keeps_the_hidden_flag_and_the_original_company(): void
    {
        [$user, $token] = $this->driver();
        $company = Company::factory()->create();
        $company->members()->create(['user_id' => $user->id, 'role' => CompanyRole::Driver]);

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]]);
        $delivery = Delivery::query()->sole();
        $this->assertSame($company->id, $delivery->company_id);
        $delivery->update(['hidden' => true]);

        $user->membership->delete();
        $this->app['auth']->forgetGuards();
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]]);

        $delivery->refresh();
        $this->assertTrue($delivery->hidden);
        $this->assertSame($company->id, $delivery->company_id);
    }

    public function test_jobs_of_different_drivers_with_the_same_local_id_stay_apart(): void
    {
        [, $a] = $this->driver();
        [, $b] = $this->driver();

        $this->withToken($a)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])->assertOk();
        $this->app['auth']->forgetGuards();
        $this->withToken($b)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])->assertOk();

        $this->assertSame(2, Delivery::query()->count());
    }

    public function test_manual_jobs_are_skipped_and_never_stored(): void
    {
        [, $token] = $this->driver();
        $manual = self::job(['id' => 'manual-1', 'source' => 'MANUAL']);

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job(), $manual]])
            ->assertOk()
            ->assertJsonPath('synced', 1)
            ->assertJsonCount(1, 'jobs')
            ->assertJsonPath('jobs.0.id', self::job()['id'])
            ->assertJsonPath('skipped', [['id' => 'manual-1', 'reason' => 'manual']]);

        $this->assertSame([self::job()['id']], Delivery::query()->pluck('client_id')->all());
    }

    public function test_a_manual_job_the_hub_already_has_is_removed_on_the_next_sync(): void
    {
        [$user, $token] = $this->driver();
        [$other] = $this->driver();
        Delivery::factory()->for($user)->create(['client_id' => 'manual-1', 'source' => 'MANUAL']);
        Delivery::factory()->for($other)->create(['client_id' => 'manual-1', 'source' => 'MANUAL']);

        $this->withToken($token)->postJson(route('api.jobs.store'), [
            'jobs' => [self::job(['id' => 'manual-1', 'source' => 'MANUAL'])],
        ])->assertOk()->assertJsonPath('synced', 0)->assertJsonCount(0, 'jobs');

        $this->assertFalse(Delivery::query()->where('user_id', $user->id)->exists());
        $this->assertTrue(Delivery::query()->where('user_id', $other->id)->exists());
    }

    public function test_the_migration_removes_manual_jobs_the_hub_already_has(): void
    {
        $kept = Delivery::factory()->create(['source' => 'TELEMETRY']);
        Delivery::factory()->create(['source' => 'MANUAL']);

        (require database_path('migrations/2026_11_15_110000_remove_manual_deliveries.php'))->up();

        $this->assertSame([$kept->id], Delivery::query()->pluck('id')->all());
    }

    public function test_invalid_jobs_are_refused_as_a_batch(): void
    {
        [, $token] = $this->driver();

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [
            self::job(['id' => 'a']),
            self::job(['id' => 'b', 'status' => 'STOLEN']),
        ]])->assertUnprocessable()->assertJsonValidationErrors('jobs.1.status');

        $this->assertSame(0, Delivery::query()->count());
    }

    public function test_batches_are_capped(): void
    {
        [, $token] = $this->driver();
        $jobs = array_map(fn ($i) => self::job(['id' => 'job-'.$i]), range(1, 101));

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => $jobs])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('jobs');
    }

    public function test_a_job_deleted_in_the_app_is_deleted_here(): void
    {
        [$user, $token] = $this->driver();
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]]);
        $other = Delivery::factory()->create(['client_id' => self::job()['id']]);

        $this->withToken($token)->deleteJson(route('api.jobs.destroy', self::job()['id']))->assertNoContent();

        $this->assertSame(0, $user->deliveries()->count());
        $this->assertModelExists($other);
    }

    public function test_the_app_can_hide_and_show_a_synced_job(): void
    {
        [$user, $token] = $this->driver();
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])
            ->assertOk()
            ->assertJsonPath('jobs.0.hidden', false);
        $delivery = $user->deliveries()->sole();

        $this->withToken($token)->patchJson(route('api.jobs.update', self::job()['id']), ['hidden' => true])
            ->assertOk()
            ->assertJsonPath('id', self::job()['id'])
            ->assertJsonPath('hidden', true)
            ->assertJsonPath('url', route('jobs.show', $delivery));
        $this->assertTrue($delivery->refresh()->getAttribute('hidden'));

        // A re-sync keeps it hidden and says so.
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])
            ->assertJsonPath('jobs.0.hidden', true);

        $this->withToken($token)->patchJson(route('api.jobs.update', self::job()['id']), ['hidden' => false])
            ->assertOk()
            ->assertJsonPath('hidden', false);
        $this->assertFalse($delivery->refresh()->getAttribute('hidden'));
    }

    public function test_hiding_needs_the_drivers_own_synced_job(): void
    {
        [, $token] = $this->driver();
        $other = Delivery::factory()->create(['client_id' => self::job()['id'], 'hidden' => false]);

        $this->withToken($token)->patchJson(route('api.jobs.update', self::job()['id']), ['hidden' => true])
            ->assertNotFound();
        $this->assertFalse($other->refresh()->getAttribute('hidden'));

        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]]);
        $this->withToken($token)->patchJson(route('api.jobs.update', self::job()['id']), [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('hidden');

        $this->app['auth']->forgetGuards();
        $this->withoutToken()->patchJson(route('api.jobs.update', self::job()['id']), ['hidden' => true])
            ->assertUnauthorized();
    }

    public function test_the_api_needs_a_sync_token(): void
    {
        $this->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])->assertUnauthorized();

        $user = User::factory()->create();
        $token = $user->createToken('other', ['read'])->plainTextToken;
        $this->withToken($token)->postJson(route('api.jobs.store'), ['jobs' => [self::job()]])->assertForbidden();
    }

    public function test_unlinking_from_the_app_revokes_its_token(): void
    {
        [$user, $token] = $this->driver();
        $this->withToken($token)->deleteJson(route('api.token.destroy'))->assertNoContent();
        $this->assertSame(0, $user->tokens()->count());
    }

    public function test_live_status_is_stored_and_goes_stale(): void
    {
        [$user, $token] = $this->driver();

        $this->withToken($token)->putJson(route('api.status.update'), [
            'truck' => ['make' => 'Volvo', 'model' => 'FH'],
            'job' => [
                'cargo_name' => 'Cement',
                'cargo_mass_kg' => 20000,
                'source_city' => 'Berlin',
                'destination_city' => 'Praha',
                'income' => 9000,
                'driven_km' => 120.5,
                'distance_left_km' => 230,
                'progress_pct' => 34.4,
                'parked' => false,
            ],
        ])->assertOk()->assertJsonPath('status.on_job', true)->assertJsonPath('status.dest_city', 'Praha');

        $status = LiveStatus::query()->sole();
        $this->assertTrue($status->isFresh());
        $this->assertSame(1, LiveStatus::query()->fresh()->count());

        $this->travel(LiveStatus::FRESH_SECONDS + 1)->seconds();
        $this->assertSame(0, LiveStatus::query()->fresh()->count());

        // Free roam: a truck and no job.
        $this->withToken($token)->putJson(route('api.status.update'), ['truck' => ['make' => 'Volvo', 'model' => 'FH'], 'job' => null])
            ->assertOk()->assertJsonPath('status.on_job', false);
        $this->assertSame(1, LiveStatus::query()->count());

        $this->withToken($token)->deleteJson(route('api.status.destroy'))->assertNoContent();
        $this->assertSame(0, LiveStatus::query()->count());
        $this->assertNotNull($user->fresh());
    }
}
