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
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Staff decisions and Hub flags outlive a deleted job (#7468), and so does its company (#8334). */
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
    public function test_an_ordinary_job_leaves_only_its_id_and_company(string $how): void
    {
        $company = $this->joinCompany();
        $this->sync();
        $this->deleteJob($how);

        $record = JobDecision::query()->sole();
        $this->assertSame([JobSyncTest::job()['id'], $company->id, true], [$record->client_id, $record->company_id, $record->company_known]);
        $this->assertSame(
            [null, null, null, null, false, null, false],
            [$record->fingerprint, $record->review, $record->review_note, $record->reviewed_at, $record->staff_hidden, $record->hub_flag_reason, $record->hub_held],
        );

        // Nor is a job like it held back.
        $this->sync(['id' => 'again', 'completed_at' => '2026-11-14T14:01:00Z'])->assertJsonPath('jobs.0.review', null);
        Delivery::query()->sole()->delete();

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

    public function test_an_approval_after_the_job_came_back_clears_the_decision(): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob('in the app');
        $this->sync();
        Moderation::approveJob(Delivery::query()->sole(), 'Special transport');
        $this->deleteJob('with all jobs');

        $record = JobDecision::query()->sole();
        $this->assertNull($record->fingerprint);
        $this->assertNull($record->hub_flag_reason);
    }

    private function joinCompany(): Company
    {
        $company = Company::factory()->create();
        $company->members()->create(['user_id' => $this->user->id, 'role' => CompanyRole::Driver]);
        // The app's token belongs to a fresh copy of the user.
        $this->user->unsetRelation('membership');

        return $company;
    }

    #[DataProvider('ways')]
    public function test_a_job_that_comes_back_stays_with_the_company_it_was_driven_for(string $how): void
    {
        $first = $this->joinCompany();
        $this->sync();
        $this->user->membership()->delete();
        $second = $this->joinCompany();
        $this->deleteJob($how);

        $this->sync();
        $this->assertSame($first->id, Delivery::query()->sole()->company_id);

        // Deleted once more, and the first company is gone by now.
        $this->deleteJob($how);
        $first->delete();
        $this->sync();
        $this->assertNull(Delivery::query()->sole()->company_id);

        $this->sync(['id' => 'new', 'dest_city' => 'Lyon']);
        $this->assertSame($second->id, Delivery::query()->where('client_id', 'new')->sole()->company_id);
    }

    public function test_a_record_without_a_company_keeps_the_job_out_of_one_joined_after_the_drive(): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob('in the app');
        // As the records from before the company was kept.
        JobDecision::query()->update(['company_known' => false]);
        $this->travelTo(Carbon::parse('2026-11-14 18:30:00', 'UTC'));
        $this->joinCompany();

        $this->sync();
        $this->assertNull(Delivery::query()->sole()->company_id);
    }

    public function test_copies_inside_one_batch_are_held_too(): void
    {
        $this->app['auth']->forgetGuards();
        $this->withToken($this->token)->postJson(route('api.jobs.store'), ['jobs' => [
            JobSyncTest::job(['declared_income' => 1_000_000]),
            JobSyncTest::job(['id' => 'copy', 'completed_at' => '2026-11-14T14:01:00Z']),
            JobSyncTest::job(['id' => 'other', 'dest_city' => 'Lyon', 'completed_at' => '2026-11-14T14:02:00Z', 'started_at' => '2026-11-14T10:02:00Z']),
        ]])->assertOk()
            ->assertJsonPath('jobs.0.review', 'pending')
            ->assertJsonPath('jobs.1.hub_flag_reason', JobDecisions::MATCH_REASON)
            ->assertJsonPath('jobs.2.review', null);
    }

    public function test_a_batch_reads_the_records_once(): void
    {
        $this->sync();
        $this->deleteJob('in the app');

        $queries = [];
        foreach ([10, 100] as $size) {
            $jobs = [];
            foreach (range(1, $size) as $n) {
                $end = Carbon::parse('2026-10-01 12:00:00', 'UTC')->subDays($n);
                $jobs[] = JobSyncTest::job([
                    'id' => "batch-{$size}-{$n}",
                    'started_at' => $end->copy()->subHours(4)->toIso8601ZuluString(),
                    'completed_at' => $end->toIso8601ZuluString(),
                ]);
            }
            $this->app['auth']->forgetGuards();
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->withToken($this->token)->postJson(route('api.jobs.store'), ['jobs' => $jobs])->assertOk()->assertJsonPath('synced', $size);
            DB::disableQueryLog();
            $log = array_column(DB::getQueryLog(), 'query');
            $queries[$size] = [
                'records' => count(array_filter($log, fn (string $sql) => str_contains($sql, 'job_decisions'))),
                'all' => count($log),
            ];
        }

        $this->assertSame(2, $queries[10]['records']);
        $this->assertSame(2, $queries[100]['records']);
        // Look up, two checks, store: four for each job.
        $this->assertLessThanOrEqual(4 * 90, $queries[100]['all'] - $queries[10]['all']);
    }

    public function test_a_job_that_comes_back_does_not_move_to_a_company_joined_later(): void
    {
        $this->sync(['declared_income' => 1_000_000]);
        $this->deleteJob('in the app');
        $company = $this->joinCompany();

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

        $export = PrivacyController::exportFor($this->user)['deleted_jobs'];
        $this->assertCount(1, $export);
        $this->assertSame('rejected', $export[0]['review']);
        $this->assertSame('Teleported', $export[0]['review_note']);

        $this->user->delete();
        $this->assertSame(0, JobDecision::query()->count());
    }
}
