<?php

namespace App\Http\Controllers\Api;

use App\Achievements\Progress;
use App\Admin\Audit;
use App\Enums\DeliveryStatus;
use App\Http\Controllers\Controller;
use App\Models\Delivery;
use App\Models\User;
use App\Support\CompanyRanks;
use App\Support\DiscordWebhook;
use App\Sync\BatchDecisions;
use App\Sync\JobChecks;
use App\Sync\JobDecisions;
use App\Sync\NewJobAllowance;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Jobs pushed by ProjectTrucks. Field names follow the app's own `jobs` table so the client can
 * send rows as they are. Upserts by the job's local id, so a re-sync (or an edit) updates the
 * same row. Notes stay on the driver's PC: they are never accepted here.
 */
class JobSyncController extends Controller
{
    public const MAX_BATCH = 100;

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'jobs' => ['required', 'array', 'min:1', 'max:'.self::MAX_BATCH],
            'jobs.*.id' => ['required', 'string', 'max:64', 'distinct'],
            'jobs.*.game' => ['nullable', Rule::in(['ets2', 'ats'])],
            'jobs.*.truck_make' => ['nullable', 'string', 'max:60'],
            'jobs.*.truck_model' => ['nullable', 'string', 'max:60'],
            'jobs.*.source_city' => ['required', 'string', 'max:80'],
            'jobs.*.source_company' => ['required', 'string', 'max:80'],
            'jobs.*.dest_city' => ['required', 'string', 'max:80'],
            'jobs.*.dest_company' => ['required', 'string', 'max:80'],
            'jobs.*.cargo_id' => ['required', 'string', 'max:80'],
            'jobs.*.cargo_name' => ['required', 'string', 'max:120'],
            'jobs.*.cargo_mass_kg' => ['required', 'numeric', 'min:0', 'max:1000000'],
            'jobs.*.declared_income' => ['required', 'integer', 'min:-100000000', 'max:100000000'],
            // What the game reported (#5227, ProjectTrucks 0.12+ with scs-telemetry): optional.
            'jobs.*.game_revenue' => ['sometimes', 'nullable', 'integer', 'min:-100000000', 'max:100000000'],
            'jobs.*.earned_xp' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:10000000'],
            'jobs.*.cargo_damage' => ['sometimes', 'nullable', 'numeric', 'min:0', 'max:1'],
            'jobs.*.costs' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'jobs.*.cancel_penalty' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:100000000'],
            'jobs.*.distance_km' => ['required', 'numeric', 'min:0', 'max:100000'],
            'jobs.*.duration_sec' => ['required', 'integer', 'min:0', 'max:31536000'],
            // No upper limit worth refusing a batch for: apps before 0.11 sent km per real hour
            // (#4771), which passes 1,000 on any long job. JobChecks judges the number instead.
            'jobs.*.avg_speed_kmh' => ['required', 'numeric', 'min:0', 'max:10000000'],
            'jobs.*.game_duration_min' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:52560000'],
            'jobs.*.fuel_used_l' => ['nullable', 'numeric', 'min:0', 'max:1000000'],
            'jobs.*.damage_delta' => ['nullable', 'numeric', 'min:0', 'max:1'],
            'jobs.*.started_at' => ['required', 'date'],
            'jobs.*.completed_at' => ['required', 'date'],
            'jobs.*.status' => ['required', Rule::enum(DeliveryStatus::class)],
            'jobs.*.source' => ['required', Rule::in(['TELEMETRY', 'MANUAL'])],
            'jobs.*.flagged' => ['sometimes', 'boolean'],
            'jobs.*.flag_reason' => ['nullable', 'string', 'max:255'],
        ]);

        /** @var User $user */
        $user = $request->user();
        $companyId = $user->companyId();

        $allowance = new NewJobAllowance($user);
        /** @var list<string> $refused */
        $refused = [];
        $skipped = [];
        /** @var list<Delivery> $announce */
        $announce = [];
        $ids = DB::transaction(function () use ($data, $user, $companyId, $allowance, &$refused, &$skipped, &$announce) {
            $ids = [];
            // What is known about earlier copies of these jobs, for the whole batch at once (#8325).
            $decisions = new BatchDecisions($user, array_values($data['jobs']));
            foreach ($data['jobs'] as $job) {
                // Jobs typed in by hand stay on the driver's PC (#4751): nothing on the Hub can
                // check them. Older apps still send them, so they're accepted and dropped, and a
                // copy the Hub got before is removed. They're left out of `jobs` (older apps
                // read a missing entry as "synced, no link") and listed under `skipped`.
                if ($job['source'] === 'MANUAL') {
                    // A model delete, so its "Top ten" week is forgotten (#5732).
                    Delivery::query()
                        ->where('user_id', $user->id)
                        ->where('client_id', $job['id'])
                        ->first()
                        ?->delete();
                    $skipped[] = ['id' => $job['id'], 'reason' => 'manual'];

                    continue;
                }

                $delivery = Delivery::query()->firstOrNew([
                    'user_id' => $user->id,
                    'client_id' => $job['id'],
                ]);

                if (! $delivery->exists) {
                    // #7454: over the day's limit for new jobs. Known jobs are still updated.
                    if (! $allowance->take()) {
                        $refused[] = $job['id'];

                        continue;
                    }
                    $delivery->company_id = $companyId;
                }

                $figures = [
                    'game' => $job['game'] ?? 'ets2',
                    'truck_make' => $job['truck_make'] ?? null,
                    'truck_model' => $job['truck_model'] ?? null,
                    'source_city' => $job['source_city'],
                    'source_company' => $job['source_company'],
                    'dest_city' => $job['dest_city'],
                    'dest_company' => $job['dest_company'],
                    'cargo_id' => $job['cargo_id'],
                    'cargo_name' => $job['cargo_name'],
                    'cargo_mass_kg' => $job['cargo_mass_kg'],
                    'income' => $job['declared_income'],
                    'game_revenue' => $job['game_revenue'] ?? null,
                    'earned_xp' => $job['earned_xp'] ?? null,
                    'cargo_damage' => $job['cargo_damage'] ?? null,
                    'costs' => $job['costs'] ?? null,
                    'cancel_penalty' => $job['cancel_penalty'] ?? null,
                    'distance_km' => $job['distance_km'],
                    'duration_sec' => $job['duration_sec'],
                    'avg_speed_kmh' => $job['avg_speed_kmh'],
                    'game_duration_min' => $job['game_duration_min'] ?? null,
                    'fuel_used_l' => $job['fuel_used_l'] ?? null,
                    'damage' => $job['damage_delta'] ?? null,
                    'started_at' => Carbon::parse($job['started_at'])->utc(),
                    'completed_at' => Carbon::parse($job['completed_at'])->utc(),
                    'status' => $job['status'],
                    'source' => $job['source'],
                    'flagged' => (bool) ($job['flagged'] ?? false),
                    'flag_reason' => $job['flag_reason'] ?? null,
                ];
                $delivery->fill($figures);

                // A deleted job that comes back keeps what staff or the checks decided (#7468) and
                // the company it was driven for (#8334).
                if (! $delivery->exists) {
                    $decisions->restore($delivery);
                }

                // #5530: staff approved the figures they saw. A re-sync that changes any of them
                // (a plausible job approved, then sent again with 100,000 km) takes the approval
                // away: the job runs the checks again and waits for a new review while it is
                // flagged. A rejection stays whatever is sent, and an unchanged re-sync keeps
                // the approval.
                $approvalReset = null;
                if ($delivery->exists && $delivery->review === Delivery::REVIEW_APPROVED && $delivery->isDirty(array_keys($figures))) {
                    $approvalReset = [
                        'review' => $delivery->review,
                        'review_note' => $delivery->review_note,
                        'changed' => array_keys($delivery->getDirty()),
                    ];
                    $delivery->forceFill([
                        'review' => null,
                        'review_note' => null,
                        'reviewed_at' => null,
                        'staff_reviewed' => false,
                    ]);
                }

                // The Hub's own checks (#4642). A Hub flag is never cleared by a re-sync, so an
                // edited client can't send a job twice to wash it. A job staff have reviewed
                // (#4651) keeps their decision: no more checks.
                if ($delivery->hub_flag_reason === null && ! $delivery->staff_reviewed) {
                    $check = JobChecks::run($delivery);
                    if ($decisions->matchesAnother($delivery)) {
                        $check['reasons'][] = JobDecisions::MATCH_REASON;
                    }
                    if ($check['reasons'] !== []) {
                        $delivery->hub_flag_reason = implode('; ', $check['reasons']);
                        $delivery->hub_held = $check['held'];
                    }
                }

                $isNew = ! $delivery->exists;
                $delivery->save();
                $decisions->stored($delivery);

                // Staff see in the audit log why an approved job is pending again; the driver's
                // re-sync is the actor.
                if ($approvalReset !== null) {
                    Audit::record('job.approval_reset', $delivery, $approvalReset, ['review' => $delivery->reviewState()]);
                }

                // Discord (#4652): only jobs the Hub hasn't seen before. The driver and company
                // are set here, so the post loop doesn't load them per job (#5732).
                if ($isNew) {
                    $delivery->setRelation('user', $user);
                    if ($delivery->company_id !== null && $user->membership?->company_id === $delivery->company_id) {
                        $delivery->setRelation('company', $user->membership->company);
                    }
                    $announce[] = $delivery;
                }

                $ids[] = [
                    'id' => $job['id'],
                    'url' => route('jobs.show', $delivery),
                    'hub_flag_reason' => $delivery->hub_flag_reason,
                    // #4743: 'pending' until staff review a flagged job, then 'approved' / 'rejected'.
                    'review' => $delivery->reviewState(),
                    // Not `$delivery->hidden`: that is Eloquent's own $hidden property.
                    'hidden' => (bool) $delivery->getAttribute('hidden'),
                ];
            }

            return $ids;
        });
        $allowance->record();

        // Company rank (#5223) first, so a promotion rings the bell and posts to Discord; the
        // silent re-rank inside Progress::refresh then finds nothing to change.
        CompanyRanks::refreshUser($user, notify: true);

        // Levels and achievements (#4645), now that the batch is stored.
        Progress::refresh($user);

        // A first sync can bring a long backlog: a few recent ones at most.
        $posted = 0;
        foreach ($announce as $delivery) {
            if ($posted >= DiscordWebhook::JOBS_PER_BATCH) {
                break;
            }
            $posted += DiscordWebhook::jobDelivered($delivery) ? 1 : 0;
        }

        $answer = ['synced' => count($ids), 'jobs' => $ids, 'skipped' => $skipped];

        // Never a 200 with jobs left out: the app reads those as synced. After a 429 it sends the
        // whole batch again; what was stored just now is then an update.
        if ($refused !== []) {
            return response()->json(
                ['message' => $allowance->dayLimitMessage(), ...$answer, 'refused' => $refused],
                Response::HTTP_TOO_MANY_REQUESTS,
                ['Retry-After' => $allowance->retryAfter()],
            );
        }

        return response()->json($answer);
    }

    /**
     * "Hide on Hub" from the app (#4654): the same switch as the job page's own toggle. Only the
     * driver's own synced jobs; 404 for a job the Hub doesn't have (never synced, or manual).
     */
    public function update(Request $request, string $clientId): JsonResponse
    {
        $data = $request->validate(['hidden' => ['required', 'boolean']]);

        $delivery = Delivery::query()
            ->where('user_id', $request->user()->id)
            ->where('client_id', $clientId)
            ->firstOrFail();

        $delivery->forceFill(['hidden' => $data['hidden']])->save();
        // A hidden job stops counting: level, achievements and the directory totals follow (#5734).
        Progress::refresh($request->user(), notify: false);

        return response()->json([
            'id' => $clientId,
            'url' => route('jobs.show', $delivery),
            'hidden' => (bool) $delivery->getAttribute('hidden'),
        ]);
    }

    /** The driver deleted the job in ProjectTrucks. */
    public function destroy(Request $request, string $clientId): Response
    {
        // A model delete, so its "Top ten" week is forgotten (#5732).
        Delivery::query()
            ->where('user_id', $request->user()->id)
            ->where('client_id', $clientId)
            ->first()
            ?->delete();

        Progress::refresh($request->user(), notify: false);

        return response()->noContent();
    }
}
