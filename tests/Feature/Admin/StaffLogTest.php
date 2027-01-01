<?php

namespace Tests\Feature\Admin;

use App\Admin\Audit;
use App\Admin\Housekeeping;
use App\Admin\Moderation;
use App\Enums\CompanyRole;
use App\Enums\ReportReason;
use App\Http\Controllers\Settings\PrivacyController;
use App\Models\AdminAuditLog;
use App\Models\Company;
use App\Models\CompanyInvite;
use App\Models\Delivery;
use App\Models\Report;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/** What stays of an account after it is deleted, and what the data export holds (#7456). */
class StaffLogTest extends TestCase
{
    use RefreshDatabase;

    private function staff(string $name = 'Sam Staff'): User
    {
        $staff = User::factory()->create(['name' => $name]);
        $staff->forceFill(['is_staff' => true])->save();

        return $staff;
    }

    private function driver(string $name, string $username): User
    {
        return User::factory()->create(['name' => $name, 'username' => $username, 'email' => $username.'@example.com']);
    }

    /** One of every entry that can name `$driver`. */
    private function everythingAbout(User $driver, User $staff): void
    {
        Moderation::suspend($driver, 'Spam', $staff);
        Moderation::liftSuspension($driver, 'Sorted', $staff);

        $company = Company::factory()->create();
        $member = $company->members()->create(['user_id' => $driver->id, 'role' => CompanyRole::Driver]);
        Moderation::removeMember($member, 'Asked for it', $staff);

        $ownerless = Company::factory()->create();
        $member = $ownerless->members()->create(['user_id' => $driver->id, 'role' => CompanyRole::Driver]);
        Moderation::setOwner($member, 'The owner left', $staff);

        $job = Delivery::factory()->for($driver)->create(['source_city' => 'Oslo', 'dest_city' => 'Bergen']);
        foreach ([$driver, $job] as $item) {
            $report = Report::query()->create([
                'reporter_id' => $staff->id,
                'reportable_type' => $item::class,
                'reportable_id' => $item->id,
                'reason' => ReportReason::cases()[0],
            ]);
            Moderation::resolveReport($report->refresh(), 'Looked at it', $staff);
        }
    }

    /** @return list<array<string, mixed>> */
    private function rows(): array
    {
        return DB::table('admin_audit_log')->orderBy('id')->get()->map(fn (object $row) => (array) $row)->all();
    }

    private function logText(): string
    {
        return AdminAuditLog::query()->orderBy('id')->get()
            ->map(fn (AdminAuditLog $e) => implode(' ', [$e->staff_name, $e->target_label, json_encode([$e->before, $e->after], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES)]))
            ->implode("\n");
    }

    public function test_the_log_never_stores_an_email_address(): void
    {
        $ann = $this->driver('Ann Archer', 'ann');
        $this->everythingAbout($ann, $this->staff());

        $this->assertStringContainsString('Ann Archer', $this->logText());
        $this->assertStringNotContainsString('@example.com', $this->logText());
    }

    public function test_deleting_an_account_leaves_only_its_number_in_the_log(): void
    {
        $staff = $this->staff();
        $ann = $this->driver('Ann Archer', 'ann');
        $this->everythingAbout($ann, $staff);
        $before = $this->rows();

        $ann->delete();

        $text = $this->logText();
        $this->assertStringNotContainsString('Ann', $text);
        $this->assertStringNotContainsString('@ann', $text);

        // Every entry is still there, with what was done, by whom, when and why.
        $after = $this->rows();
        $this->assertCount(count($before), $after);
        foreach ($before as $i => $row) {
            foreach (['id', 'staff_id', 'staff_name', 'action', 'target_type', 'target_id', 'created_at'] as $column) {
                $this->assertSame($row[$column], $after[$i][$column]);
            }
        }
        $label = 'User #'.$ann->id;
        $suspended = AdminAuditLog::query()->where('action', 'user.suspended')->sole();
        $this->assertSame($label, $suspended->target_label);
        $this->assertSame('Spam', $suspended->after['reason'] ?? null);
        $removed = AdminAuditLog::query()->where('action', 'company.member_removed')->sole();
        $this->assertSame([$label, $ann->id, 'driver'], [$removed->before['member'] ?? null, $removed->before['member_id'] ?? null, $removed->before['role'] ?? null]);
        $this->assertSame('Asked for it', $removed->after['reason'] ?? null);
        $this->assertSame($label, AdminAuditLog::query()->where('action', 'company.owner_set')->sole()->after['owner'] ?? null);
        $this->assertSame(
            ['Driver: '.$label, 'Job: Oslo → Bergen ('.$label.')'],
            AdminAuditLog::query()->where('action', 'report.resolved')->orderBy('id')->get()->map(fn ($e) => $e->after['item'] ?? null)->all(),
        );
    }

    public function test_entries_about_active_accounts_stay_exactly_as_they_are(): void
    {
        $staff = $this->staff();
        $this->everythingAbout($this->driver('Bob Baker', 'bob'), $staff);
        // Same name as the account that goes.
        $this->everythingAbout($this->driver('Ann Archer', 'ann2'), $staff);
        $before = $this->rows();

        $this->driver('Ann Archer', 'ann')->delete();
        $this->artisan('hub:clean-staff-log', ['--apply' => true])
            ->expectsOutput('Entries changed: 0')
            ->assertSuccessful();

        $this->assertSame($before, $this->rows());
    }

    public function test_a_deleted_staff_member_leaves_only_their_number(): void
    {
        $staff = $this->staff('Gone Gary');
        $ann = $this->driver('Ann Archer', 'ann');
        Moderation::suspend($ann, 'Spam', $staff);

        $staff->delete();

        $entry = AdminAuditLog::query()->sole();
        $this->assertNull($entry->staff_id);
        $this->assertSame('User #'.$staff->id, $entry->staff_name);
        $this->assertSame('Ann Archer', $entry->target_label);
    }

    /** Entries as they were written before #7456: an email address, and no number next to a name. */
    private function oldEntries(User $live): void
    {
        $entry = fn (string $action, ?string $type, ?int $id, ?string $label, ?array $before, ?array $after, ?string $staff = 'Command line') => AdminAuditLog::query()->create([
            'staff_id' => null, 'staff_name' => $staff, 'action' => $action, 'target_type' => $type, 'target_id' => $id,
            'target_label' => $label, 'before' => $before, 'after' => $after,
        ]);

        // About an active account.
        $entry('user.suspended', 'User', $live->id, 'Bob Baker (bob@example.com)', null, ['reason' => 'Spam']);
        $entry('company.member_removed', 'Company', 1, 'Nordic', ['member' => 'Bob Baker', 'role' => 'driver'], ['member' => null]);
        $entry('report.resolved', 'Report', 900, '#900', null, ['item' => 'Driver: Bob Baker (@bob)']);
        $entry('report.resolved', 'Report', 901, '#901', null, ['item' => 'Job: Oslo → Bergen (Bob Baker)']);
        // Not about a person.
        $entry('report.resolved', 'Report', 902, '#902', null, ['item' => 'Company: [NOR] Nordic']);
        $entry('report.resolved', 'Report', 903, '#903', null, ['item' => 'Driver: Deleted since']);
        $entry('housekeeping.logs_cleared', null, null, null, null, ['files' => 1]);
        // About accounts that are gone.
        $entry('user.suspended', 'User', 4711, 'Ann Archer (ann@example.com)', null, ['reason' => 'Spam']);
        $entry('company.member_removed', 'Company', 1, 'Nordic', ['member' => 'Ann Archer', 'role' => 'driver'], ['member' => null]);
        $entry('report.resolved', 'Report', 904, '#904', null, ['item' => 'Driver: Ann (UK) Archer (@ann)']);
        $entry('report.resolved', 'Report', 905, '#905', null, ['item' => 'Job: Oslo → Bergen (Ann (UK) Archer)']);
        $entry('job.hidden', 'Delivery', 5, '#5', ['staff_hidden' => false], ['staff_hidden' => true], 'Gone Gary');
    }

    public function test_the_command_only_counts_unless_told_to_change(): void
    {
        $this->oldEntries($this->driver('Bob Baker', 'bob'));
        $before = $this->rows();

        $this->artisan('hub:clean-staff-log')
            ->expectsOutput('Entries that would change: 5')
            ->expectsTable(['Column', 'Entries'], [['staff_name', 1], ['target_label', 1], ['before', 1], ['after', 2]])
            ->expectsOutput('Nothing was changed. Run it with --apply to change these entries.')
            ->assertSuccessful();

        $this->assertSame($before, $this->rows());
    }

    public function test_the_command_cleans_entries_of_accounts_deleted_earlier_and_no_others(): void
    {
        $this->oldEntries($this->driver('Bob Baker', 'bob'));
        $before = $this->rows();

        $this->artisan('hub:clean-staff-log', ['--apply' => true])
            ->expectsOutput('Entries changed: 5')
            ->assertSuccessful();

        $after = $this->rows();
        // The first seven name an active account or nobody.
        $this->assertSame(array_slice($before, 0, 7), array_slice($after, 0, 7));
        $text = $this->logText();
        $this->assertStringNotContainsString('Ann', $text);
        $this->assertStringNotContainsString('Gary', $text);

        $changed = AdminAuditLog::query()->orderBy('id')->skip(7)->take(5)->get();
        $this->assertSame('User #4711', $changed[0]->target_label);
        $this->assertSame(['reason' => 'Spam'], $changed[0]->after);
        $this->assertEquals(['member' => 'Deleted account', 'role' => 'driver'], $changed[1]->before);
        $this->assertSame('Driver: Deleted account', $changed[2]->after['item'] ?? null);
        $this->assertSame('Job: Oslo → Bergen (Deleted account)', $changed[3]->after['item'] ?? null);
        $this->assertSame('Deleted account', $changed[4]->staff_name);
        $this->assertSame('#5', $changed[4]->target_label);

        // The clean-up is an entry itself, and a second run finds nothing.
        $this->assertSame(['entries' => 5], AdminAuditLog::query()->where('action', 'staff_log.cleaned')->sole()->after);
        $this->artisan('hub:clean-staff-log')->expectsOutput('Entries that would change: 0')->assertSuccessful();
    }

    public function test_entries_go_after_two_years(): void
    {
        $this->travelTo('2028-11-20 12:00:00');
        $old = Audit::record('housekeeping.logs_cleared');
        $old->forceFill(['created_at' => '2026-11-19 12:00:00'])->save();
        $recent = Audit::record('housekeeping.logs_cleared');
        $recent->forceFill(['created_at' => '2026-11-21 12:00:00'])->save();

        $this->artisan('hub:prune')->expectsOutput('Staff log entries deleted: 1')->assertSuccessful();

        $this->assertModelMissing($old);
        $this->assertModelExists($recent);
    }

    public function test_an_app_that_has_not_connected_for_180_days_is_unlinked(): void
    {
        $user = User::factory()->create();
        $token = function (string $name, ?int $usedDaysAgo, int $linkedDaysAgo) use ($user) {
            $user->createToken($name, ['sync'])->accessToken->forceFill([
                'last_used_at' => $usedDaysAgo === null ? null : now()->subDays($usedDaysAgo),
                'created_at' => now()->subDays($linkedDaysAgo),
            ])->save();
        };
        $token('Idle', 181, 300);
        $token('Never connected', null, 181);
        $token('In use', 179, 300);
        $token('New', null, 1);

        $this->assertSame(2, Housekeeping::unlinkIdleApps());
        $this->assertSame(['In use', 'New'], $user->tokens()->orderBy('id')->pluck('name')->all());

        $this->actingAs($user)->get(route('devices.index'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('idleDays', 180));
    }

    public function test_deleting_an_account_removes_its_sessions_and_reset_link(): void
    {
        config(['session.driver' => 'database']);
        [$ann, $bob] = [$this->driver('Ann Archer', 'ann'), $this->driver('Bob Baker', 'bob')];
        foreach ([$ann, $bob] as $user) {
            DB::table('sessions')->insert(['id' => 's'.$user->id, 'user_id' => $user->id, 'ip_address' => '192.0.2.1', 'user_agent' => 'Firefox', 'payload' => '', 'last_activity' => time()]);
            DB::table('password_reset_tokens')->insert(['email' => $user->email, 'token' => 'x', 'created_at' => now()]);
        }

        $ann->delete();

        $this->assertSame([$bob->id], DB::table('sessions')->pluck('user_id')->all());
        $this->assertSame([$bob->email], DB::table('password_reset_tokens')->pluck('email')->all());
    }

    public function test_the_export_holds_sessions_invites_reports_the_map_setting_and_a_suspension(): void
    {
        config(['session.driver' => 'database']);
        [$ann, $bob] = [$this->driver('Ann Archer', 'ann'), $this->driver('Bob Baker', 'bob')];
        foreach ([$ann, $bob] as $i => $user) {
            DB::table('sessions')->insert(['id' => 's'.$user->id, 'user_id' => $user->id, 'ip_address' => '192.0.2.'.$i, 'user_agent' => 'Firefox', 'payload' => 'secret-payload', 'last_activity' => 1798761600]);
        }
        $company = Company::factory()->create(['name' => 'Nordic Haulage']);
        [$invite, $token] = CompanyInvite::issue($company, $ann, 7, 5);
        CompanyInvite::issue($company, $bob, 7, 5);
        $report = Report::query()->create(['reporter_id' => $ann->id, 'reportable_type' => User::class, 'reportable_id' => $bob->id, 'reason' => ReportReason::cases()[0], 'details' => 'Rude']);
        Report::query()->create(['reporter_id' => $bob->id, 'reportable_type' => User::class, 'reportable_id' => $ann->id, 'reason' => ReportReason::cases()[0], 'details' => 'Ruder']);
        Moderation::resolveReport($report->refresh(), 'A staff note', $this->staff());
        $ann->forceFill(['show_on_map' => false, 'suspended_at' => '2027-01-01 10:00:00', 'suspension_reason' => 'Spam'])->save();

        $export = PrivacyController::exportFor($ann->fresh());

        $this->assertFalse($export['account']['show_on_map']);
        $this->assertSame('Spam', $export['account']['suspension_reason']);
        $this->assertStringStartsWith('2027-01-01T10:00:00', $export['account']['suspended_at']);
        $this->assertSame([['ip_address' => '192.0.2.0', 'browser' => 'Firefox', 'last_active_at' => '2027-01-01T00:00:00+00:00']], $export['sessions']);
        $this->assertCount(1, $export['company_invites']);
        $this->assertSame(['Nordic Haulage', 5, 0], [$export['company_invites'][0]['company'], $export['company_invites'][0]['max_uses'], $export['company_invites'][0]['uses']]);
        $this->assertCount(1, $export['reports_sent']);
        $this->assertSame(['Driver #'.$bob->id, 'Rude', 'resolved'], [$export['reports_sent'][0]['about'], $export['reports_sent'][0]['details'], $export['reports_sent'][0]['status']]);

        // No secrets, nothing staff wrote, and nothing that tells who reported them.
        $json = (string) json_encode($export);
        foreach ([$token, $invite->token_hash, 'secret-payload', 'A staff note', 'Ruder'] as $hidden) {
            $this->assertStringNotContainsString($hidden, $json);
        }
    }
}
