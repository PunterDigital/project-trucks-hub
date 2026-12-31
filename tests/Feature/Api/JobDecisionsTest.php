<?php

namespace Tests\Feature\Api;

use App\Admin\Moderation;
use App\Enums\CompanyRole;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\Company;
use App\Models\Delivery;
use App\Models\JobDecision;
use App\Models\User;
use App\Sync\JobDecisions;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Staff decisions and Hub flags outlive a deleted job (#7468). */
class JobDecisionsTest extends TestCase
{
    use RefreshDatabase;

    private User $user;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-14 18:00:00', 'UTC'));
        $this->user = User::factory()->create();
        $this->token = $this->user->createToken('PT', ['sync'])->plainTextToken;
    }

    /** @param  array<string, mixed>  $overrides */
    private function sync(array $overrides = []): TestResponse
    {
        // actingAs() sticks: sign in with the app's token again.
        $this->app['auth']->forgetGuards();

        return $this->withToken($this->token)
            ->postJson(route('api.jobs.store'), ['jobs' => [JobSyncTest::job($overrides)]])
            ->assertOk();
    }

    private function deleteJob(string $how): void
    {
        match ($how) {
            'in the app' => $this->withToken($this->token)
                ->deleteJson(route('api.jobs.destroy', JobSyncTest::job()['id']))->assertNoContent(),
            'as a manual job' => $this->sync(['source' => 'MANUAL']),
            'with all jobs' => $this->actingAs($this->user)
                ->delete(route('privacy-settings.jobs.destroy'))->assertRedirect(),
        };
        $this->assertSame(0, Delivery::query()->count());
    }

    /** @return array<string, array{string}> */
    public static function ways(): array
    {
        return ['in the app' => ['in the app'], 'as a manual job' => ['as a manual job'], 'with all jobs' => ['with all jobs']];
    }

    #[DataProvider('ways')]
    public function test_a_rejected_job_stays_rejected_when_it_comes_back(string $how): void
    {
        $this->sync();
        Moderation::rejectJob(Delivery::query()->sole(), 'Teleported');
        $this->deleteJob($how);

        $this->sync(['distance_km' => 290])->assertJsonPath('jobs.0.review', 'rejected');

        $job = Delivery::query()->sole();
        $this->assertSame('Teleported', $job->review_note);
        $this->assertTrue($job->staff_reviewed);
        $this->assertNotNull($job->reviewed_at);
        $this->assertSame(0, Delivery::query()->counted()->count());
    }

    #[DataProvider('ways')]
    public function test_a_job_hidden_by_staff_stays_hidden(string $how): void
    {
        $this->sync();
        Moderation::hideJob(Delivery::query()->sole(), 'Rude name');
        $this->deleteJob($how);
        $this->sync();

        $this->assertTrue(Delivery::query()->sole()->staff_hidden);
        $this->assertSame(0, Delivery::query()->counted()->count());
    }

    #[DataProvider('ways')]
    public function test_a_hub_flag_stays(string $how): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob($how);

        $this->sync()
            ->assertJsonPath('jobs.0.review', 'pending')
            ->assertJsonPath('jobs.0.hub_flag_reason', 'Income too high for the distance');
    }

    #[DataProvider('ways')]
    public function test_an_ordinary_job_leaves_nothing_behind(string $how): void
    {
        $this->sync();
        $this->deleteJob($how);

        $this->assertSame(0, JobDecision::query()->count());
        $this->sync()->assertJsonPath('jobs.0.review', null);
        $this->assertSame(1, Delivery::query()->counted()->count());
    }

    public function test_the_same_job_under_a_new_id_waits_for_staff(): void
    {
        $this->sync();
        Moderation::rejectJob(Delivery::query()->sole(), 'Teleported');

        // While the rejected one is still there, and after it is gone.
        $this->sync(['id' => 'copy-1', 'completed_at' => '2026-11-14T14:01:30Z'])
            ->assertJsonPath('jobs.0.review', 'pending')
            ->assertJsonPath('jobs.0.hub_flag_reason', JobDecisions::MATCH_REASON);
        Delivery::query()->where('client_id', 'copy-1')->sole()->delete();
        $this->deleteJob('in the app');
        $this->sync(['id' => 'copy-2', 'source_city' => 'CALAIS', 'completed_at' => '2026-11-14T13:58:30Z', 'duration_sec' => 14000])
            ->assertJsonPath('jobs.0.review', 'pending');

        // Staff can still approve it, and that sticks.
        Moderation::approveJob(Delivery::query()->sole(), 'Checked');
        $this->sync(['id' => 'copy-2', 'source_city' => 'CALAIS', 'completed_at' => '2026-11-14T13:58:30Z', 'duration_sec' => 14000])
            ->assertJsonPath('jobs.0.review', 'approved');
    }

    public function test_other_jobs_and_other_drivers_are_not_held(): void
    {
        $this->sync();
        Moderation::rejectJob(Delivery::query()->sole(), 'Teleported');
        $this->deleteJob('in the app');

        $this->sync(['id' => 'later', 'started_at' => '2026-11-14T13:00:00Z', 'completed_at' => '2026-11-14T17:00:00Z'])
            ->assertJsonPath('jobs.0.review', null);
        $this->sync(['id' => 'elsewhere', 'dest_city' => 'Lyon'])->assertJsonPath('jobs.0.review', null);

        $this->token = User::factory()->create()->createToken('PT', ['sync'])->plainTextToken;
        $this->sync()->assertJsonPath('jobs.0.review', null);
    }

    public function test_an_approval_after_the_job_came_back_clears_the_record(): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob('in the app');
        $this->sync();
        Moderation::approveJob(Delivery::query()->sole(), 'Special transport');
        $this->deleteJob('with all jobs');

        $this->assertSame(0, JobDecision::query()->count());
    }

    public function test_a_job_that_comes_back_does_not_move_to_a_company_joined_later(): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob('in the app');
        $company = Company::factory()->create();
        $company->members()->create(['user_id' => $this->user->id, 'role' => CompanyRole::Driver]);

        $this->sync();
        $this->assertNull(Delivery::query()->sole()->company_id);

        $this->sync(['id' => 'new', 'dest_city' => 'Lyon']);
        $this->assertSame($company->id, Delivery::query()->where('client_id', 'new')->sole()->company_id);
    }

    public function test_the_record_is_in_the_export_and_goes_with_the_account(): void
    {
        $this->sync();
        Moderation::rejectJob(Delivery::query()->sole(), 'Teleported');
        $this->deleteJob('in the app');

        $export = PrivacyController::exportFor($this->user)['deleted_job_decisions'];
        $this->assertCount(1, $export);
        $this->assertSame('rejected', $export[0]['review']);
        $this->assertSame('Teleported', $export[0]['review_note']);

        $this->user->delete();
        $this->assertSame(0, JobDecision::query()->count());
    }
}
