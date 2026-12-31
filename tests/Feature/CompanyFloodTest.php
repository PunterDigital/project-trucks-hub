<?php

namespace Tests\Feature;

use App\Enums\ApplicationStatus;
use App\Enums\CompanyRole;
use App\Enums\Recruitment;
use App\Jobs\PostToDiscord;
use App\Models\Company;
use App\Models\CompanyApplication;
use App\Models\User;
use App\Support\DiscordWebhook;
use Illuminate\Contracts\Queue\Job;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Notification;
use Inertia\Support\SessionKey;
use Mockery;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Limits on how often one driver can notify companies (#7450). */
class CompanyFloodTest extends TestCase
{
    use RefreshDatabase;

    /** @return array{0: Company, 1: User} */
    private function company(Recruitment $recruitment): array
    {
        $company = Company::factory()->create(['recruitment' => $recruitment]);
        $owner = User::factory()->create();
        $company->members()->create(['user_id' => $owner->id, 'role' => CompanyRole::Owner]);

        return [$company, $owner];
    }

    public function test_joining_leaving_applying_and_withdrawing_share_ten_an_hour(): void
    {
        Notification::fake();
        [$open] = $this->company(Recruitment::Open);
        [$apply] = $this->company(Recruitment::Apply);
        $driver = User::factory()->create();

        for ($i = 0; $i < 4; $i++) {
            $this->actingAs($driver->fresh())->post(route('companies.join', $open));
            $this->actingAs($driver->fresh())->post(route('companies.leave', $open));
        }
        $this->actingAs($driver->fresh())->post(route('companies.apply', $apply));
        $this->actingAs($driver->fresh())->delete(route('companies.withdraw', $apply));

        $this->actingAs($driver->fresh())->from(route('companies.show', $open))->post(route('companies.join', $open))
            ->assertStatus(303)
            ->assertRedirect(route('companies.show', $open));
        $this->assertNull($driver->fresh()->membership);
        $this->assertStringContainsString('Try again later', session(SessionKey::FLASH_DATA)['toast']['message'] ?? '');

        // Someone else isn't held up, and neither is the driver an hour later.
        $other = User::factory()->create();
        $this->actingAs($other)->post(route('companies.join', $open));
        $this->assertNotNull($other->fresh()->membership);
        $this->travel(61)->minutes();
        $this->actingAs($driver->fresh())->post(route('companies.join', $open));
        $this->assertNotNull($driver->fresh()->membership);
    }

    /** @return array<string, array{0: ApplicationStatus}> */
    public static function closedStatuses(): array
    {
        return ['withdrawn' => [ApplicationStatus::Withdrawn], 'declined' => [ApplicationStatus::Declined]];
    }

    #[DataProvider('closedStatuses')]
    public function test_a_closed_application_blocks_a_new_one_for_a_week(ApplicationStatus $status): void
    {
        [$company, $owner] = $this->company(Recruitment::Apply);
        [$other] = $this->company(Recruitment::Apply);
        $driver = User::factory()->create();
        $this->actingAs($driver)->post(route('companies.apply', $company));

        if ($status === ApplicationStatus::Withdrawn) {
            $this->actingAs($driver)->delete(route('companies.withdraw', $company));
        } else {
            $this->actingAs($owner)->post(
                route('companies.applications.decide', [$company, $company->pendingApplications()->sole()]),
                ['decision' => 'decline'],
            );
        }

        $this->actingAs($driver)->get(route('companies.show', $company))
            ->assertInertia(fn ($page) => $page->where('viewer.applyAgainAt', fn ($at) => $at !== null));
        $this->actingAs($driver)->post(route('companies.apply', $company));
        $this->assertSame(0, $company->pendingApplications()->count());
        $this->assertStringContainsString('7 days', session(SessionKey::FLASH_DATA)['toast']['message'] ?? '');

        // Another company takes them, and so does this one after the week.
        $this->actingAs($driver)->post(route('companies.apply', $other));
        $this->assertSame(1, $other->pendingApplications()->count());
        $this->travel(CompanyApplication::REAPPLY_DAYS)->days();
        $this->travel(1)->minutes();
        $this->actingAs($driver)->get(route('companies.show', $company))
            ->assertInertia(fn ($page) => $page->where('viewer.applyAgainAt', null));
        $this->actingAs($driver)->post(route('companies.apply', $company));
        $this->assertSame(1, $company->pendingApplications()->count());
    }

    /** @return array<string, array{0: int, 1: bool}> */
    public static function attempts(): array
    {
        return ['an early try waits' => [1, true], 'the last try drops the post' => [4, false]];
    }

    #[DataProvider('attempts')]
    public function test_a_busy_discord_never_switches_the_webhook_off(int $attempt, bool $released): void
    {
        Http::fake(['discord.com/*' => Http::response(['retry_after' => 2.5], 429)]);
        [$company] = $this->company(Recruitment::Open);
        $company->forceFill(['discord_webhook' => 'https://discord.com/api/webhooks/123456789012345678/abcdefghijklmnopqrstuvwxyz'])->save();
        $queued = Mockery::mock(Job::class);
        $queued->shouldReceive('attempts')->andReturn($attempt);
        $queued->shouldReceive('release')->times($released ? 1 : 0)->with(3);
        $post = new PostToDiscord($company->id, DiscordWebhook::payload(['title' => 'Hi']));
        $post->setJob($queued);

        $post->handle();

        $this->assertTrue($company->refresh()->discordActive());
    }
}
