<?php

namespace App\Sync;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\JobDecision;
use App\Models\User;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * Staff decisions and Hub flags outlive the job (#7468). When a driver deletes a job that staff
 * rejected or hid, or that the Hub's checks flagged, a short record stays: the driver, the job's
 * id, the decision and a fingerprint. The same id gets its decision back when it is sent again,
 * and a job that looks the same under another id waits for staff.
 */
class JobDecisions
{
    public const MATCH_REASON = 'Held for review: matches an earlier flagged or rejected job';

    /** Completion times this close, with the same cities and cargo, are the same job: nobody drives the route twice in it. */
    private const MATCH_SECONDS = 120;

    /** Called for every job deleted through its model; a driver's mass delete uses {@see self::rememberAll()}. */
    public static function remember(Delivery $job): void
    {
        JobDecision::query()->where('user_id', $job->user_id)->where('client_id', $job->client_id)->delete();

        if (self::stands($job)) {
            JobDecision::query()->insert(self::row($job));
        }
    }

    public static function rememberAll(User $user): void
    {
        // Jobs that were sent again and cleared by staff since: their old record is out of date.
        JobDecision::query()
            ->where('user_id', $user->id)
            ->whereIn('client_id', $user->deliveries()->select('client_id'))
            ->delete();

        self::standing($user->id)->chunkById(200, function ($jobs) {
            JobDecision::query()->insert($jobs->map(self::row(...))->values()->all());
        });
    }

    /**
     * Gives a job the Hub doesn't have (any more) the decision it had when it was deleted. Call
     * it after filling in the figures and before the checks.
     */
    public static function restore(Delivery $job, User $user): void
    {
        $decision = JobDecision::query()->where('user_id', $user->id)->where('client_id', $job->client_id)->first();
        if ($decision === null) {
            return;
        }

        $job->forceFill([
            'review' => $decision->review,
            'review_note' => $decision->review_note,
            'reviewed_at' => $decision->reviewed_at,
            'staff_reviewed' => $decision->review !== null,
            'staff_hidden' => $decision->staff_hidden,
            'hub_flag_reason' => $decision->hub_flag_reason,
            'hub_held' => $decision->hub_held,
        ]);

        // The record doesn't say which company it was for: never one the driver joined later.
        if ($user->membership?->created_at?->greaterThan($job->completed_at)) {
            $job->company_id = null;
        }
    }

    /** Whether the driver has, or had, a job like this one under another id that was turned down. */
    public static function matchesAnother(Delivery $job): bool
    {
        if (! in_array($job->status->value, DeliveryStatus::counted(), true)) {
            return false;
        }

        $at = $job->completed_at;
        $around = [
            self::fingerprint($job, $at->copy()->subSeconds(self::MATCH_SECONDS)),
            self::fingerprint($job, $at),
            self::fingerprint($job, $at->copy()->addSeconds(self::MATCH_SECONDS)),
        ];

        return JobDecision::query()
            ->where('user_id', $job->user_id)
            ->where('client_id', '!=', $job->client_id)
            ->whereIn('fingerprint', $around)
            ->exists()
            || self::standing($job->user_id)
                ->where('client_id', '!=', $job->client_id)
                ->whereBetween('completed_at', [$at->copy()->subSeconds(self::MATCH_SECONDS), $at->copy()->addSeconds(self::MATCH_SECONDS)])
                ->get()
                ->contains(fn (Delivery $other) => self::route($other) === self::route($job));
    }

    /**
     * Rejected or hidden by staff, or flagged by the Hub and not approved.
     *
     * @return Builder<Delivery>
     */
    private static function standing(int $userId): Builder
    {
        return Delivery::query()
            ->where('user_id', $userId)
            ->where(fn (Builder $q) => $q
                ->where('review', Delivery::REVIEW_REJECTED)
                ->orWhere('staff_hidden', true)
                ->orWhere(fn (Builder $q) => $q->whereNull('review')->whereNotNull('hub_flag_reason')));
    }

    /** {@see self::standing()} for one job. */
    private static function stands(Delivery $job): bool
    {
        return $job->review === Delivery::REVIEW_REJECTED
            || $job->staff_hidden
            || ($job->review === null && $job->hub_flag_reason !== null);
    }

    /** @return array<string, mixed> */
    private static function row(Delivery $job): array
    {
        $rejected = $job->review === Delivery::REVIEW_REJECTED;

        return [
            'user_id' => $job->user_id,
            'client_id' => $job->client_id,
            'fingerprint' => self::fingerprint($job, $job->completed_at),
            // An approval isn't kept: a job sent again goes through the checks again.
            'review' => $rejected ? $job->review : null,
            'review_note' => $rejected ? $job->review_note : null,
            'reviewed_at' => $rejected ? $job->reviewed_at?->toDateTimeString() : null,
            'staff_hidden' => (bool) $job->staff_hidden,
            'hub_flag_reason' => $job->hub_flag_reason,
            'hub_held' => (bool) $job->hub_held,
            'created_at' => now()->toDateTimeString(),
        ];
    }

    private static function fingerprint(Delivery $job, CarbonInterface $completedAt): string
    {
        return hash('sha256', $job->user_id.'|'.self::route($job).'|'.intdiv($completedAt->getTimestamp(), self::MATCH_SECONDS));
    }

    private static function route(Delivery $job): string
    {
        return implode('|', array_map(
            fn (string $part) => Str::lower(trim($part)),
            [$job->source_city, $job->dest_city, $job->cargo_id],
        ));
    }
}
