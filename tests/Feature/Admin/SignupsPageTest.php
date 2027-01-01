<?php

namespace Tests\Feature\Admin;

use App\Admin\SignupSources;
use App\Enums\DeliveryStatus;
use App\Enums\HeardFrom;
use App\Filament\Pages\Signups;
use App\Filament\Widgets\SignupAccounts;
use App\Filament\Widgets\SignupCounts;
use App\Models\Delivery;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Livewire\Livewire;
use Tests\TestCase;

/** Admin → Sign-ups: where new drivers came from and who became active (#8704). */
class SignupsPageTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo('2027-01-20 12:00:00');
    }

    /** @param  array<string, mixed>  $attributes */
    private function account(array $attributes = []): User
    {
        $user = User::factory()->create(['email_verified_at' => now()]);
        $user->forceFill($attributes)->save();

        return $user;
    }

    /** @param  array<string, mixed>  $attributes */
    private function deliver(User $user, string $completedAt, array $attributes = []): void
    {
        Delivery::factory()->for($user)->create(['completed_at' => $completedAt])->forceFill($attributes)->save();
    }

    private function asStaff(): User
    {
        $staff = User::factory()->withTwoFactor()->create();
        $staff->forceFill(['is_staff' => true])->save();
        $this->actingAs($staff);

        return $staff;
    }

    public function test_only_staff_see_the_page(): void
    {
        $this->get(Signups::getUrl())->assertNotFound();
        $this->actingAs(User::factory()->create())->get(Signups::getUrl())->assertNotFound();
        $this->asStaff();
        $this->get(Signups::getUrl())->assertOk()->assertSee('Sign-ups');
    }

    public function test_counts_per_link_and_group(): void
    {
        // Each account is in the first group that fits, in this order.
        $this->deliver($this->account(['is_staff' => true, 'signup_label' => 'test_01']), '2027-01-19 12:00:00');
        $this->deliver($this->account(['signup_label' => 'test_01']), '2027-01-19 12:00:00');
        $this->account(['signup_label' => 'test_01', 'email_verified_at' => null]);
        $this->account(['signup_label' => 'reddit_01', 'email_verified_at' => null]);
        // Not confirmed, but delivered: a driver. One through Steam: not a bot by this rule.
        $this->deliver($this->account(['signup_label' => 'reddit_01', 'email_verified_at' => null]), '2026-12-01 12:00:00');
        $this->account(['signup_label' => 'none', 'email_verified_at' => null, 'password_set_at' => null, 'steam_id' => '76561198000000001']);
        $this->deliver($this->account(), '2027-01-10 12:00:00');

        $row = fn (string $group, string $label) => array_slice(array_values(SignupSources::counts($group)[$label]), 1);

        $this->assertSame([3, 2, 2], $row('all', 'test_01'));
        $this->assertSame([2, 1, 0], $row('all', 'reddit_01'));
        $this->assertSame([1, 0, 0], $row('all', 'no label'));
        $this->assertSame([1, 1, 1], $row('all', 'not recorded'));
        $this->assertSame([0, 0, 0], $row('all', 'youtube_01'));

        $this->assertSame([1, 1, 1], $row('staff', 'test_01'));
        $this->assertSame([2, 1, 1], $row('test', 'test_01'));
        $this->assertSame([1, 0, 0], $row('bot', 'reddit_01'));
        $this->assertSame([1, 1, 0], $row('real', 'reddit_01'));
        $this->assertSame([1, 0, 0], $row('real', 'no label'));
        $this->assertSame([1, 1, 1], $row('real', 'not recorded'));
        $this->assertSame([0, 0, 0], $row('real', 'test_01'));

        $this->asStaff();
        Livewire::test(SignupCounts::class, ['group' => 'real'])
            ->assertSee('Real drivers')->assertSee('no label')->assertSee('not recorded')->assertSee('truckersmp_01');
    }

    public function test_an_old_label_that_left_the_list_keeps_its_row(): void
    {
        $this->account(['signup_label' => 'reddit_00']);

        $this->assertSame(1, SignupSources::counts('all')['reddit_00']['signups']);
        $this->assertSame(0, SignupSources::counts('staff')['reddit_00']['signups']);
    }

    public function test_only_real_deliveries_count_and_by_the_jobs_own_end_time(): void
    {
        $cases = [
            'cancelled' => [['status' => DeliveryStatus::Cancelled], false],
            'rejected' => [['review' => Delivery::REVIEW_REJECTED], false],
            'hidden' => [['hidden' => true], false],
            'hidden by staff' => [['staff_hidden' => true], false],
            'late' => [['status' => DeliveryStatus::Late], true],
            'approved' => [['review' => 'approved'], true],
        ];
        $users = [];
        foreach ($cases as $name => [$attributes]) {
            $users[$name] = $this->account();
            $this->deliver($users[$name], '2027-01-19 12:00:00', $attributes);
        }

        foreach ($cases as $name => [, $counts]) {
            $last = SignupSources::accounts()->findOrFail($users[$name]->id)->getAttribute('last_delivery_at');
            $this->assertSame($counts, SignupSources::isActive($last), $name);
        }
        $this->assertSame(2, SignupSources::counts('all')['not recorded']['delivered']);

        // Exactly 14 days ago is still active; a second earlier isn't, even when synced today.
        $edge = $this->account(['signup_label' => 'steam_01']);
        $this->deliver($edge, '2027-01-06 12:00:00');
        $old = $this->account(['signup_label' => 'discord_01']);
        $this->deliver($old, '2027-01-06 11:59:59', ['created_at' => now()]);
        cache()->flush();
        $this->assertSame(1, SignupSources::counts('all')['steam_01']['active']);
        $this->assertSame(['delivered' => 1, 'active' => 0], array_slice(SignupSources::counts('all')['discord_01'], 2));
        $this->assertTrue(SignupSources::isActive(SignupSources::accounts()->findOrFail($edge->id)->getAttribute('last_delivery_at')));
        $this->assertFalse(SignupSources::isActive(SignupSources::accounts()->findOrFail($old->id)->getAttribute('last_delivery_at')));
    }

    public function test_the_accounts_list_shows_one_row_per_account_without_its_email(): void
    {
        $user = $this->account(['name' => 'Olga Road', 'signup_label' => 'reddit_01', 'heard_from' => HeardFrom::AiAssistant]);
        $this->deliver($user, '2026-12-24 08:00:00');
        $this->deliver($user, '2027-01-19 09:30:00');
        $quiet = $this->account(['signup_label' => 'none']);
        $this->asStaff();

        Livewire::test(SignupAccounts::class)
            ->assertCanSeeTableRecords([$user, $quiet])
            ->assertTableColumnStateSet('link', 'reddit_01', $user)
            ->assertTableColumnStateSet('answer', 'AI assistant', $user)
            ->assertTableColumnStateSet('first_delivery_at', '2026-12-24 08:00:00', $user)
            ->assertTableColumnStateSet('last_delivery_at', '2027-01-19 09:30:00', $user)
            ->assertTableColumnStateSet('active', true, $user)
            ->assertTableColumnStateSet('link', 'no label', $quiet)
            ->assertTableColumnStateSet('active', false, $quiet)
            ->assertDontSee($user->email);
    }
}
