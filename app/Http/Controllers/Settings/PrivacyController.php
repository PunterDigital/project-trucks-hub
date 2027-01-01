<?php

namespace App\Http\Controllers\Settings;

use App\Achievements\Progress;
use App\Achievements\TopTenWeeks;
use App\Http\Controllers\Controller;
use App\Models\CompanyApplication;
use App\Models\CompanyAward;
use App\Models\CompanyEvent;
use App\Models\CompanyInvite;
use App\Models\CompanyPost;
use App\Models\CompanyRemoval;
use App\Models\Delivery;
use App\Models\DeliveryComment;
use App\Models\DeliveryKudos;
use App\Models\EventRsvp;
use App\Models\JobDecision;
use App\Models\Report;
use App\Models\SecurityEvent;
use App\Models\User;
use App\Support\ImageStore;
use App\Support\LinkPreview;
use App\Support\SignupLabel;
use App\Sync\JobDecisions;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Inertia\Inertia;
use Inertia\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * Settings → Privacy: download everything the Hub holds about you, or delete your synced jobs
 * and keep the account (#4641). Deleting the account itself is Settings → Profile.
 */
class PrivacyController extends Controller
{
    public function edit(Request $request): Response
    {
        $user = $request->user();

        return Inertia::render('settings/Privacy', [
            'jobCount' => $user->deliveries()->count(),
            'linkedApps' => $user->tokens()->count(),
        ]);
    }

    public function export(Request $request): StreamedResponse
    {
        $user = $request->user();
        $name = 'projecttrucks-hub-'.($user->username ?? $user->id).'-'.now()->format('Y-m-d').'.json';

        return response()->streamDownload(function () use ($user) {
            echo json_encode(self::exportFor($user), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        }, $name, ['Content-Type' => 'application/json; charset=utf-8']);
    }

    public function destroyJobs(Request $request): RedirectResponse
    {
        // A mass delete fires no model events: forget their "Top ten" weeks (#5732) and preview
        // images (#7445) first, and keep what a deleted job leaves behind (#7468, #8334).
        TopTenWeeks::forgetUser($request->user());
        LinkPreview::forgetJobsOf($request->user());
        $deleted = DB::transaction(function () use ($request): int {
            JobDecisions::rememberAll($request->user());

            return $request->user()->deliveries()->delete();
        });
        Progress::refresh($request->user(), notify: false);

        Inertia::flash('toast', ['type' => 'success', 'message' => trans_choice('{0} No synced jobs to delete.|{1} Deleted 1 synced job.|[2,*] Deleted :count synced jobs.', $deleted)]);

        return to_route('privacy-settings.edit');
    }

    /**
     * Browsers that are signed in (#7456).
     *
     * @return array<int, array<string, mixed>>
     */
    private static function sessions(User $user): array
    {
        if (config('session.driver') !== 'database') {
            return [];
        }

        return DB::table((string) config('session.table', 'sessions'))
            ->where('user_id', $user->id)
            ->orderByDesc('last_activity')
            ->get(['ip_address', 'user_agent', 'last_activity'])
            ->map(fn (object $s) => [
                'ip_address' => $s->ip_address,
                'browser' => $s->user_agent,
                'last_active_at' => Carbon::createFromTimestamp((int) $s->last_activity)->toIso8601String(),
            ])
            ->values()
            ->all();
    }

    /**
     * Everything stored about one driver, except the staff log (the privacy page says so). Secrets (password hash, 2FA secrets, token hashes,
     * passkey keys) are left out: they are useless outside the Hub.
     *
     * @return array<string, mixed>
     */
    public static function exportFor(User $user): array
    {
        $user->loadMissing(['membership.company', 'liveStatus']);

        return [
            'exported_at' => now()->toIso8601String(),
            'account' => [
                'name' => $user->name,
                'username' => $user->username,
                'email' => $user->email,
                'email_verified_at' => $user->email_verified_at?->toIso8601String(),
                'profile_private' => $user->profile_private,
                'show_on_map' => (bool) $user->show_on_map,
                'steam_id' => $user->steam_id,
                'show_steam_profile' => $user->show_steam_profile,
                'avatar_url' => $user->avatar_url,
                // An uploaded picture (#4644), as the address it is served from.
                'uploaded_avatar' => $user->avatar_path === null ? null : url(ImageStore::url($user->avatar_path)),
                'two_factor_enabled' => $user->two_factor_confirmed_at !== null,
                'created_at' => $user->created_at?->toIso8601String(),
                // Where they found us (#8704): the link's label and their answer after sign-up.
                'signup_label' => SignupLabel::name($user->signup_label),
                'heard_about_us_from' => $user->heard_from?->label(),
                'suspended_at' => $user->suspended_at?->toIso8601String(),
                'suspension_reason' => $user->suspension_reason,
            ],
            'sessions' => self::sessions($user),
            // Sign-ins, failed sign-ins and account changes of the last 90 days (#7448).
            'security_events' => SecurityEvent::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (SecurityEvent $e) => [
                    'event' => $e->event->value,
                    'ip_address' => $e->ip_address,
                    'created_at' => $e->created_at->toIso8601String(),
                ])
                ->all(),
            'company' => $user->membership === null ? null : [
                'name' => $user->membership->company->name,
                'slug' => $user->membership->company->slug,
                'role' => $user->membership->getAttribute('role'),
                'joined_at' => $user->membership->created_at?->toIso8601String(),
                // Company rank (#5223): derived from synced jobs, or pinned by a manager.
                'rank' => $user->membership->rank?->name,
                'rank_pinned' => $user->membership->pinned_rank_id !== null,
            ],
            'level' => (int) $user->level,
            'achievements' => $user->achievements()->orderBy('unlocked_at')->get()
                ->map(fn ($a) => ['achievement' => $a->achievement->value, 'unlocked_at' => $a->unlocked_at->toIso8601String()])
                ->all(),
            'company_applications' => CompanyApplication::query()
                ->with('company')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyApplication $a) => [
                    'company' => $a->company->name,
                    'message' => $a->getAttribute('message'),
                    'answers' => $a->getAttribute('answers'),
                    'status' => $a->getAttribute('status'),
                    'created_at' => $a->created_at?->toIso8601String(),
                    'decided_at' => $a->getAttribute('decided_at')?->toIso8601String(),
                ])
                ->all(),
            // Companies that removed them and haven't let them back in (#7475).
            'removed_from_companies' => CompanyRemoval::query()
                ->with('company')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyRemoval $r) => [
                    'company' => $r->company->name,
                    'removed_at' => $r->updated_at?->toIso8601String(),
                ])
                ->all(),
            // Invite links they made (#7456), without the secret part: only its hash is stored.
            'company_invites' => CompanyInvite::query()
                ->with('company')
                ->where('created_by', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyInvite $i) => [
                    'company' => $i->company->name,
                    'created_at' => $i->created_at?->toIso8601String(),
                    'expires_at' => $i->expires_at?->toIso8601String(),
                    'max_uses' => $i->max_uses,
                    'uses' => $i->uses,
                    'revoked_at' => $i->revoked_at?->toIso8601String(),
                ])
                ->all(),
            // Reports they sent (#7456). What staff noted is theirs, as the privacy page says.
            'reports_sent' => Report::query()
                ->where('reporter_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (Report $r) => [
                    'about' => $r->typeLabel().' #'.$r->reportable_id,
                    'reason' => $r->reason->value,
                    'details' => $r->details,
                    'status' => $r->status,
                    'created_at' => $r->created_at?->toIso8601String(),
                    'resolved_at' => $r->resolved_at?->toIso8601String(),
                ])
                ->all(),
            // Kudos and comments the driver gave on jobs (#4646).
            'kudos_given' => DeliveryKudos::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (DeliveryKudos $k) => [
                    'job' => route('jobs.show', $k->delivery_id),
                    'created_at' => $k->created_at?->toIso8601String(),
                ])
                ->all(),
            'comments' => DeliveryComment::query()
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (DeliveryComment $c) => [
                    'job' => route('jobs.show', $c->delivery_id),
                    'body' => $c->body,
                    'created_at' => $c->created_at?->toIso8601String(),
                ])
                ->all(),
            // Follows (#4647): who the driver follows, and how many follow them.
            'following' => $user->following()
                ->orderBy('follows.id')
                ->get()
                ->map(fn (User $u) => [
                    'username' => $u->username,
                    'name' => $u->name,
                    'since' => $u->getRelationValue('pivot')?->getAttribute('created_at')?->toIso8601String(),
                ])
                ->all(),
            'followers' => $user->followers()->count(),
            'home_feed' => $user->home_feed,
            // Company events (#4648): answers given and events created.
            'event_answers' => EventRsvp::query()
                ->with('event')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (EventRsvp $r) => [
                    'event' => $r->event->title,
                    'starts_at' => $r->event->starts_at->toIso8601String(),
                    'answer' => $r->status->value,
                    'updated_at' => $r->updated_at?->toIso8601String(),
                ])
                ->all(),
            'events_created' => CompanyEvent::query()
                ->where('created_by', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyEvent $e) => [
                    'title' => $e->title,
                    'starts_at' => $e->starts_at->toIso8601String(),
                    'created_at' => $e->created_at?->toIso8601String(),
                ])
                ->all(),
            // Company news (#5224): posts the driver wrote for their company.
            'news_posts' => CompanyPost::query()
                ->with('company')
                ->where('created_by', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (CompanyPost $p) => [
                    'company' => $p->company->name,
                    'title' => $p->title,
                    'body' => $p->body,
                    'visibility' => $p->visibility,
                    'created_at' => $p->created_at?->toIso8601String(),
                    'updated_at' => $p->updated_at?->toIso8601String(),
                ])
                ->all(),
            'email_notifications_off' => $user->mail_opt_outs ?? [],
            'bell_notifications_off' => $user->bell_opt_outs ?? [],
            'notifications' => $user->notifications()
                ->get()
                ->map(fn ($n) => [
                    'message' => $n->data['message'] ?? null,
                    'created_at' => $n->created_at?->toIso8601String(),
                    'read_at' => $n->read_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'linked_apps' => $user->tokens()
                ->orderBy('id')
                ->get()
                ->map(fn ($t) => [
                    'name' => $t->name,
                    'created_at' => $t->created_at?->toIso8601String(),
                    'last_used_at' => $t->last_used_at?->toIso8601String(),
                ])
                ->all(),
            'passkeys' => $user->passkeys()
                ->orderBy('id')
                ->get(['name', 'created_at', 'last_used_at'])
                ->map(fn ($p) => [
                    'name' => $p->name,
                    'created_at' => $p->created_at?->toIso8601String(),
                    'last_used_at' => $p->last_used_at?->toIso8601String(),
                ])
                ->all(),
            'live_status' => $user->liveStatus === null
                ? null
                : collect($user->liveStatus->attributesToArray())->except(['user_id'])->all(),
            'jobs' => $user->deliveries()
                ->orderBy('id')
                ->get()
                ->map(fn (Delivery $d) => collect($d->attributesToArray())
                    ->except(['id', 'user_id', 'company_id'])
                    ->all())
                ->all(),
            // What is kept of jobs the driver deleted (#8334), with what was decided about them (#7468).
            'deleted_jobs' => JobDecision::query()
                ->with('company')
                ->where('user_id', $user->id)
                ->orderBy('id')
                ->get()
                ->map(fn (JobDecision $d) => [
                    'client_id' => $d->client_id,
                    'company' => $d->company?->name,
                    'fingerprint' => $d->fingerprint,
                    'review' => $d->review,
                    'review_note' => $d->review_note,
                    'staff_hidden' => $d->staff_hidden,
                    'hub_flag_reason' => $d->hub_flag_reason,
                    'created_at' => $d->created_at->toIso8601String(),
                ])
                ->all(),
            // Driver of the month (#5226).
            'company_awards' => CompanyAward::query()
                ->where('user_id', $user->id)
                ->with('company')
                ->orderBy('month')
                ->get()
                ->map(fn (CompanyAward $a) => [
                    'month' => $a->month,
                    'place' => $a->place,
                    'distance_km' => $a->distance_km,
                    'company' => $a->company->name,
                ])
                ->all(),
        ];
    }
}
