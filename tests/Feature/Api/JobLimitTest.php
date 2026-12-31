<?php

namespace Tests\Feature\Api;

use App\Achievements\TopTenWeeks;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** How many jobs one account can store (#7454). */
class JobLimitTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('PT', ['sync'])->plainTextToken;
    }

    /** @param array<string, mixed> $overrides */
    private function sync(array $ids, array $overrides = []): TestResponse
    {
        return $this->withToken($this->token)->postJson(route('api.jobs.store'), [
            'jobs' => array_map(fn (string $id) => JobSyncTest::job(['id' => $id, ...$overrides]), $ids),
        ]);
    }

    public function test_the_default_limits_are_far_above_what_a_driver_does(): void
    {
        $this->assertSame(2000, config('sync.max_new_jobs_per_day'));
        $this->assertSame(50000, config('sync.max_jobs'));
    }

    public function test_the_days_limit_stores_what_fits_and_asks_the_app_to_send_the_rest_later(): void
    {
        config(['sync.max_new_jobs_per_day' => 3]);
        $this->sync(['a', 'b'])->assertOk();

        // One still fits. The app must see an error, or it would take the others for synced.
        $response = $this->sync(['a', 'c', 'd', 'e'], ['cargo_name' => 'Pears'])
            ->assertTooManyRequests()
            ->assertJsonPath('synced', 2)
            ->assertJsonPath('jobs.*.id', ['a', 'c'])
            ->assertJsonPath('refused', ['d', 'e']);
        $this->assertGreaterThan(86000, (int) $response->headers->get('Retry-After'));
        $this->assertStringContainsString('3 new jobs a day', (string) $response->json('message'));
        $this->assertSame('Pears', Delivery::query()->where('client_id', 'a')->sole()->cargo_name);
        $this->assertSame(3, $this->user->deliveries()->count());

        // Counted as stored and refused, not as four refused jobs (admin Data usage).
        $usage = DB::table('api_usage_stats')->where('endpoint', 'jobs.store')->sole();
        $this->assertSame([4, 2, 1], [(int) $usage->jobs_synced, (int) $usage->jobs_rejected, (int) $usage->throttled]);

        // The same batch a day later: nothing is lost and nothing is stored twice.
        $this->travel(25)->hours();
        $this->sync(['a', 'c', 'd', 'e'])->assertOk()->assertJsonPath('synced', 4);
        $this->assertSame(5, $this->user->deliveries()->count());
    }

    public function test_updates_do_not_use_up_the_days_limit(): void
    {
        config(['sync.max_new_jobs_per_day' => 3]);
        $this->sync(['a', 'b'])->assertOk();
        $this->sync(['a', 'b'])->assertOk();
        $this->sync(['a', 'b'])->assertOk();
        $this->sync(['c'])->assertOk();
        $this->sync(['a', 'b', 'c'])->assertOk();
        $this->sync(['d'])->assertTooManyRequests();
    }

    public function test_deleting_and_sending_again_counts_as_new(): void
    {
        config(['sync.max_new_jobs_per_day' => 2]);
        $this->sync(['a', 'b'])->assertOk();
        $this->withToken($this->token)->deleteJson(route('api.jobs.destroy', 'a'))->assertNoContent();
        $this->sync(['c'])->assertTooManyRequests();
    }

    public function test_a_full_account_keeps_its_jobs_and_can_still_update_them(): void
    {
        config(['sync.max_jobs' => 2]);
        Delivery::factory()->count(3)->for($this->user)->sequence(['client_id' => 'a'], ['client_id' => 'b'], ['client_id' => 'c'])->create();

        // The batch is refused whole; the app then sends it one job at a time.
        $response = $this->sync(['a', 'new'], ['cargo_name' => 'Pears'])->assertUnprocessable()->assertJsonValidationErrors('jobs');
        $this->assertStringContainsString('the most jobs it can (2)', (string) $response->json('message'));
        $this->assertNotSame('Pears', Delivery::query()->where('client_id', 'a')->sole()->cargo_name);

        $this->sync(['a'], ['cargo_name' => 'Pears'])->assertOk();
        $this->sync(['new'])->assertUnprocessable();
        $this->assertSame('Pears', Delivery::query()->where('client_id', 'a')->sole()->cargo_name);
        $this->assertSame(3, $this->user->deliveries()->count());
    }

    public function test_the_total_counts_the_new_jobs_of_the_same_batch(): void
    {
        config(['sync.max_jobs' => 2]);
        $this->sync(['a', 'b', 'c'])->assertUnprocessable();
        $this->assertSame(0, $this->user->deliveries()->count());
        $this->sync(['a', 'b'])->assertOk();
    }

    public function test_a_refused_batch_does_not_stop_later_jobs_from_refreshing_a_past_week(): void
    {
        $this->travelTo('2026-11-18 12:00:00'); // JobSyncTest::job() is from the week before.
        config(['sync.max_jobs' => 1]);
        $this->sync(['a', 'b'])->assertUnprocessable();

        $key = 'progress.top-ten.v1.'.TopTenWeeks::weekOf('2026-11-14');
        Cache::put($key, ['stale' => 1.0], 60);
        Delivery::factory()->create(['completed_at' => '2026-11-14 14:00:00']);
        $this->assertNull(Cache::get($key));
    }

    public function test_each_account_has_its_own_limit_and_zero_switches_a_limit_off(): void
    {
        config(['sync.max_new_jobs_per_day' => 1]);
        $this->sync(['a'])->assertOk();
        $this->sync(['b'])->assertTooManyRequests();

        $this->app['auth']->forgetGuards();
        $other = User::factory()->create()->createToken('PT', ['sync'])->plainTextToken;
        $this->withToken($other)->postJson(route('api.jobs.store'), ['jobs' => [JobSyncTest::job()]])->assertOk();

        $this->app['auth']->forgetGuards();
        config(['sync.max_new_jobs_per_day' => 0, 'sync.max_jobs' => 0]);
        $this->sync(['b', 'c'])->assertOk();
    }
}
