<?php

namespace App\Http\Controllers;

use App\Enums\ApplicationStatus;
use App\Enums\CompanyRole;
use App\Enums\Recruitment;
use App\Models\Company;
use App\Models\CompanyApplication;
use App\Models\CompanyMember;
use App\Models\User;
use App\Notifications\HubNotice;
use App\Support\ApplicationQuestions;
use App\Support\CompanyRoster;
use App\Support\DiscordWebhook;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Inertia\Inertia;

/**
 * Joining, applying, leaving and running a company's roster.
 *
 * Owner: everything, including roles and handing over ownership. Manager: recruitment and
 * removing drivers. Driver: can leave. A driver is in one company at a time.
 */
class CompanyMembershipController extends Controller
{
    public function join(Request $request, Company $company): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();

        if ($company->recruitment !== Recruitment::Open) {
            return $this->fail($company, __('This company only takes applications.'));
        }
        if (CompanyRoster::wasRemoved($company, $user)) {
            return $this->fail($company, CompanyRoster::removedMessage());
        }
        if ($user->membership !== null) {
            return $this->fail($company, __('Leave your current company first.'));
        }

        if (! CompanyRoster::add($company, $user)) {
            return $this->fail($company, __('Leave your current company first.'));
        }

        CompanyRoster::announceJoin($company, $user);

        return $this->done($company, __('Welcome to :name!', ['name' => $company->name]));
    }

    public function apply(Request $request, Company $company): RedirectResponse
    {
        /** @var User $user */
        $user = $request->user();
        // Application questions (#5222): each answer is checked against its question's type.
        $questions = ApplicationQuestions::for($company);
        [$rules, $attributes] = ApplicationQuestions::rules($questions);
        $data = $request->validate(['message' => ['nullable', 'string', 'max:1000'], ...$rules], [], $attributes);

        if ($company->recruitment !== Recruitment::Apply) {
            return $this->fail($company, __('This company is not taking applications.'));
        }
        if ($user->membership !== null) {
            return $this->fail($company, __('Leave your current company first.'));
        }

        if (CompanyApplication::nextAllowedAt($company, $user) !== null) {
            return $this->fail($company, __('You applied to this company recently. You can apply again :days days after an application was withdrawn or declined.', ['days' => CompanyApplication::REAPPLY_DAYS]));
        }

        $application = $company->applications()->firstOrCreate(
            ['user_id' => $user->id, 'status' => ApplicationStatus::Pending],
            [
                'message' => $data['message'] ?? null,
                'answers' => $questions === [] ? null : ApplicationQuestions::snapshot($questions, (array) ($data['answers'] ?? [])),
            ],
        );

        // A second click on Apply finds the pending one: owners hear about it once.
        if ($application->wasRecentlyCreated) {
            Notification::send(
                CompanyRoster::staffOf($company, CompanyRole::Manager),
                HubNotice::applicationReceived($company, $user, $data['message'] ?? null),
            );
        }

        return $this->done($company, __('Application sent. The company will get back to you.'));
    }

    public function withdraw(Request $request, Company $company): RedirectResponse
    {
        $company->applications()
            ->where('user_id', $request->user()->id)
            ->where('status', ApplicationStatus::Pending)
            ->update(['status' => ApplicationStatus::Withdrawn]);

        return $this->done($company, __('Application withdrawn.'));
    }

    public function decide(Request $request, Company $company, CompanyApplication $application): RedirectResponse
    {
        $this->authorizeRole($request, $company, CompanyRole::Manager);
        abort_unless($application->company_id === $company->id, 404);

        $data = $request->validate(['decision' => ['required', 'in:accept,decline']]);

        if ($application->status !== ApplicationStatus::Pending) {
            return $this->fail($company, __('That application has already been handled.'));
        }

        $decided = ['decided_by' => $request->user()->id, 'decided_at' => now()];

        if ($data['decision'] === 'decline') {
            $application->update([...$decided, 'status' => ApplicationStatus::Declined]);
            $application->user->notify(HubNotice::applicationDecided($company, false));

            return $this->done($company, __('Application declined.'));
        }

        if (! CompanyRoster::add($company, $application->user)) {
            $application->update(['status' => ApplicationStatus::Withdrawn]);

            return $this->fail($company, __(':name has joined another company.', ['name' => $application->user->name]));
        }
        $application->update([...$decided, 'status' => ApplicationStatus::Accepted]);
        // Accepting someone who was removed earlier lets them back in (#7475).
        $company->removals()->where('user_id', $application->user_id)->delete();
        $application->user->notify(HubNotice::applicationDecided($company, true));
        DiscordWebhook::memberJoined($company, $application->user);

        return $this->done($company, __(':name joined the company.', ['name' => $application->user->name]));
    }

    public function leave(Request $request, Company $company): RedirectResponse
    {
        $role = $company->roleOf($request->user());
        abort_if($role === null, 403);

        if ($role === CompanyRole::Owner) {
            return $this->fail($company, $company->members()->count() > 1
                ? __('Hand over ownership before you leave.')
                : __('You are the only member: delete the company instead.'));
        }

        /** @var User $user */
        $user = $request->user();
        $user->membership->delete();
        CompanyRoster::revokeInvitesOf($company, $user);

        Inertia::flash('toast', ['type' => 'success', 'message' => __('You left :name.', ['name' => $company->name])]);

        return to_route('companies.show', $company);
    }

    public function update(Request $request, Company $company, CompanyMember $member): RedirectResponse
    {
        $this->authorizeRole($request, $company, CompanyRole::Owner);
        abort_unless($member->company_id === $company->id, 404);

        $data = $request->validate(['role' => ['required', 'in:owner,manager,driver']]);

        if ($member->user_id === $request->user()->id) {
            return $this->fail($company, __('Hand ownership to someone else to change your own role.'));
        }

        if ($data['role'] === CompanyRole::Owner->value) {
            DB::transaction(function () use ($request, $member) {
                $request->user()->membership->update(['role' => CompanyRole::Manager]);
                $member->update(['role' => CompanyRole::Owner]);
            });
            $member->user->notify(HubNotice::ownershipHandedOver($company, $request->user()));

            return $this->done($company, __(':name is now the owner.', ['name' => $member->user->name]));
        }

        $previous = $member->role;
        $member->update(['role' => $data['role']]);
        $revoked = $member->role->canManage() ? 0 : CompanyRoster::revokeInvitesOf($company, $member->user);
        if ($member->role !== $previous) {
            $member->user->notify(HubNotice::roleChanged($company, $member->role));
        }

        return $this->done($company, __('Role updated.').$this->revokedNote($revoked));
    }

    public function destroy(Request $request, Company $company, CompanyMember $member): RedirectResponse
    {
        $role = $this->authorizeRole($request, $company, CompanyRole::Manager);
        abort_unless($member->company_id === $company->id, 404);

        $allowed = $member->user_id !== $request->user()->id
            && $member->role !== CompanyRole::Owner
            && ($role === CompanyRole::Owner || $member->role === CompanyRole::Driver);

        if (! $allowed) {
            return $this->fail($company, __('You can’t remove that member.'));
        }

        $revoked = CompanyRoster::remove($member, $request->user());
        $member->user->notify(HubNotice::removedFromCompany($company));

        return $this->done($company, __(':name was removed from the company.', ['name' => $member->user->name]).$this->revokedNote($revoked));
    }

    /** Added to the toast when a member's invite links were revoked with them (#7475). */
    private function revokedNote(int $revoked): string
    {
        return match (true) {
            $revoked === 0 => '',
            $revoked === 1 => ' '.__('The invite link they made was revoked.'),
            default => ' '.__('The :count invite links they made were revoked.', ['count' => $revoked]),
        };
    }

    /** Owner ⊃ manager: `$minimum` Manager lets owners through too. */
    private function authorizeRole(Request $request, Company $company, CompanyRole $minimum): CompanyRole
    {
        $role = $company->roleOf($request->user());
        $ok = match ($minimum) {
            CompanyRole::Owner => $role === CompanyRole::Owner,
            CompanyRole::Manager => $role?->canManage() ?? false,
            CompanyRole::Driver => $role !== null,
        };
        abort_unless($ok, 403);

        /** @var CompanyRole $role */
        return $role;
    }

    private function done(Company $company, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('companies.show', $company);
    }

    private function fail(Company $company, string $message): RedirectResponse
    {
        Inertia::flash('toast', ['type' => 'error', 'message' => $message]);

        return to_route('companies.show', $company);
    }
}
