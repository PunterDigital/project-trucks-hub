<?php

namespace Tests\Feature;

use App\Admin\Moderation;
use App\Enums\CompanyRole;
use App\Enums\Recruitment;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\Company;
use App\Models\CompanyInvite;
use App\Models\CompanyRemoval;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Support\SessionKey;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** Removed members stay out until they're let back in, and their invite links stop (#7475). */
class CompanyRemovalTest extends TestCase
{
    use RefreshDatabase;

    private Company $company;

    private User $owner;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::factory()->create(['recruitment' => Recruitment::Open]);
        $this->owner = $this->member(CompanyRole::Owner);
    }

    private function member(CompanyRole $role): User
    {
        $user = User::factory()->create();
        $this->company->members()->create(['user_id' => $user->id, 'role' => $role]);

        return $user;
    }

    /** @return array{0: CompanyInvite, 1: string} */
    private function link(User $creator): array
    {
        return CompanyInvite::issue($this->company, $creator, 0, 0);
    }

    private function removeByOwner(User $user): void
    {
        $this->actingAs($this->owner)->delete(route('companies.members.destroy', [$this->company, $user->membership]))->assertRedirect();
        $this->assertNull($user->fresh()->membership);
    }

    /** @return array{type?: string, message?: string} */
    private function toast(): array
    {
        return session(SessionKey::FLASH_DATA)['toast'] ?? [];
    }

    public function test_removing_a_manager_revokes_their_links_only_and_says_so(): void
    {
        $manager = $this->member(CompanyRole::Manager);
        [$first] = $this->link($manager);
        [$second] = $this->link($manager);
        [$owners] = $this->link($this->owner);

        $this->removeByOwner($manager);

        $this->assertStringContainsString('2 invite links', $this->toast()['message'] ?? '');
        $this->assertNotNull($first->fresh()->revoked_at);
        $this->assertNotNull($second->fresh()->revoked_at);
        $this->assertNull($owners->fresh()->revoked_at);
    }

    public function test_leaving_revokes_links_but_does_not_keep_the_driver_out(): void
    {
        $manager = $this->member(CompanyRole::Manager);
        [$invite] = $this->link($manager);

        $this->actingAs($manager)->post(route('companies.leave', $this->company));

        $this->assertNotNull($invite->fresh()->revoked_at);
        $this->actingAs($manager->fresh())->post(route('companies.join', $this->company));
        $this->assertNotNull($manager->fresh()->membership);
    }

    public function test_losing_the_manager_role_revokes_links_and_keeping_it_does_not(): void
    {
        $manager = $this->member(CompanyRole::Manager);
        [$invite] = $this->link($manager);
        $update = route('companies.members.update', [$this->company, $manager->membership]);

        $this->actingAs($this->owner)->patch($update, ['role' => 'manager']);
        $this->assertNull($invite->fresh()->revoked_at);

        $this->actingAs($this->owner)->patch($update, ['role' => 'driver']);
        $this->assertNotNull($invite->fresh()->revoked_at);
        $this->assertStringContainsString('invite link', $this->toast()['message'] ?? '');
    }

    public function test_deleting_an_account_revokes_its_links(): void
    {
        $manager = $this->member(CompanyRole::Manager);
        [$invite] = $this->link($manager);

        $manager->delete();

        $this->assertNotNull($invite->fresh()->revoked_at);
    }

    public function test_a_removed_driver_cannot_use_an_invite_link_or_open_joining(): void
    {
        $driver = $this->member(CompanyRole::Driver);
        [$invite, $token] = $this->link($this->owner);
        $this->removeByOwner($driver);
        $driver = $driver->fresh();

        $this->actingAs($driver)->get(route('invites.show', $token))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('problem', fn ($p) => str_contains((string) $p, 'You were removed')));
        $this->actingAs($driver)->post(route('invites.accept', $token));
        $this->assertNull($driver->fresh()->membership);
        $this->assertSame(0, $invite->fresh()->uses);

        $this->actingAs($driver)->get(route('companies.show', $this->company))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('viewer.removed', true));
        $this->actingAs($driver)->post(route('companies.join', $this->company));
        $this->assertNull($driver->fresh()->membership);
        $this->assertStringContainsString('You were removed', $this->toast()['message'] ?? '');

        // Other companies and other drivers aren't affected.
        $other = Company::factory()->create(['recruitment' => Recruitment::Open]);
        $this->actingAs($driver)->post(route('companies.join', $other));
        $this->assertTrue($driver->fresh()->membership->company->is($other));
        $stranger = User::factory()->create();
        $this->actingAs($stranger)->post(route('invites.accept', $token));
        $this->assertNotNull($stranger->fresh()->membership);
    }

    public function test_staff_removals_count_too(): void
    {
        $manager = $this->member(CompanyRole::Manager);
        [$invite] = $this->link($manager);

        Moderation::removeMember($manager->membership, 'Spam');

        $this->assertNotNull($invite->fresh()->revoked_at);
        $this->actingAs($manager->fresh())->post(route('companies.join', $this->company));
        $this->assertNull($manager->fresh()->membership);
    }

    public function test_accepting_an_application_lets_a_removed_driver_back_in(): void
    {
        $driver = $this->member(CompanyRole::Driver);
        $this->removeByOwner($driver);
        $this->company->update(['recruitment' => Recruitment::Apply]);

        $this->actingAs($driver->fresh())->post(route('companies.apply', $this->company));
        $application = $this->company->pendingApplications()->sole();
        $this->actingAs($this->owner)
            ->post(route('companies.applications.decide', [$this->company, $application]), ['decision' => 'accept']);

        $this->assertNotNull($driver->fresh()->membership);
        $this->assertSame(0, CompanyRemoval::query()->count());
    }

    public function test_managers_let_a_removed_driver_back_in_from_the_edit_page(): void
    {
        $driver = $this->member(CompanyRole::Driver);
        $manager = $this->member(CompanyRole::Manager);
        $this->removeByOwner($driver);
        $removal = CompanyRemoval::query()->sole();
        $this->assertSame($this->owner->id, $removal->removed_by);

        $this->actingAs($manager)->get(route('companies.edit', $this->company))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('removals', 1)
                ->where('removals.0.name', $driver->name)
                ->missing('removals.0.email'));

        $destroy = route('companies.removals.destroy', [$this->company, $removal]);
        $this->actingAs($driver->fresh())->delete($destroy)->assertForbidden();

        $other = Company::factory()->create();
        $stranger = User::factory()->create();
        $other->members()->create(['user_id' => $stranger->id, 'role' => CompanyRole::Owner]);
        $this->actingAs($stranger)->delete($destroy)->assertForbidden();
        $this->actingAs($stranger)->delete(route('companies.removals.destroy', [$other, $removal]))->assertNotFound();
        $this->assertModelExists($removal);

        $this->actingAs($manager)->delete($destroy)->assertRedirect(route('companies.edit', $this->company));
        $this->actingAs($driver->fresh())->post(route('companies.join', $this->company));
        $this->assertNotNull($driver->fresh()->membership);
    }

    public function test_the_privacy_export_lists_removals(): void
    {
        $driver = $this->member(CompanyRole::Driver);
        $this->removeByOwner($driver);

        $export = PrivacyController::exportFor($driver->fresh());

        $this->assertSame($this->company->name, $export['removed_from_companies'][0]['company']);
    }
}
