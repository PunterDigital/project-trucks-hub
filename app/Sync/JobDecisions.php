<?php

namespace App\Sync;

use App\Models\Delivery;
use App\Models\JobDecision;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * What stays of a job its driver deleted, until the account goes: the job's id and the company it
 * was driven for (#8334), so a job that is sent again stays with that company. When staff rejected
 * or hid it, or the Hub's checks flagged it, the decision and a fingerprint stay too (#7468): the
 * same id gets its decision back, and a job that looks the same under another id waits for staff.
 *
 * This class writes the records; a sync reads them through {@see BatchDecisions}.
 */
class JobDecisions
{
    public const MATCH_REASON = 'Held for review: matches an earlier flagged or rejected job';

    /** Completion times this close, with the same cities and cargo, are the same job: nobody drives the route twice in it. */
    public const MATCH_SECONDS = 120;

    /** Called for every job deleted through its model; a driver's mass delete uses {@see self::rememberAll()}. */
    public static function remember(Delivery $job): void
    {
        JobDecision::query()->where('user_id', $job->user_id)->where('client_id', $job->client_id)->delete();

        JobDecision::query()->insert(self::row($job));
    }

    public static function rememberAll(User $user): void
    {
        // Jobs that were sent again since: their old record is out of date.
        JobDecision::query()
            ->where('user_id', $user->id)
            ->whereIn('client_id', $user->deliveries()->select('client_id'))
            ->delete();

        Delivery::query()->where('user_id', $user->id)->chunkById(200, function ($jobs) {
            JobDecision::query()->insert($jobs->map(self::row(...))->values()->all());
        });
    }

    /**
     * Rejected or hidden by staff, or flagged by the Hub and not approved.
     *
     * @return Builder<Delivery>
     */
    public static function standing(int $userId): Builder
    {
        return Delivery::query()
            ->where('user_id', $userId)
            ->where(fn (Builder $q) => $q
                ->where('review', Delivery::REVIEW_REJECTED)
                ->orWhere('staff_hidden', true)
                ->orWhere(fn (Builder $q) => $q->whereNull('review')->whereNotNull('hub_flag_reason')));
    }

    /** {@see self::standing()} for one job. */
    public static function stands(Delivery $job): bool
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
            'company_id' => $job->company_id,
            'company_known' => true,
            'fingerprint' => self::stands($job)
                ? self::fingerprint($job->user_id, self::routeOf($job), $job->completed_at->getTimestamp())
                : null,
            // An approval isn't kept: a job sent again goes through the checks again.
            'review' => $rejected ? $job->review : null,
            'review_note' => $rejected ? $job->review_note : null,
            'reviewed_at' => $rejected ? $job->reviewed_at?->toDateTimeString() : null,
            'staff_hidden' => (bool) $job->staff_hidden,
            'hub_flag_reason' => self::stands($job) ? $job->hub_flag_reason : null,
            'hub_held' => self::stands($job) && $job->hub_held,
            'created_at' => now()->toDateTimeString(),
        ];
    }

    private static function fingerprint(int $userId, string $route, int $completedAt): string
    {
        return hash('sha256', $userId.'|'.$route.'|'.intdiv($completedAt, self::MATCH_SECONDS));
    }

    /**
     * The fingerprints a job completed within {@see self::MATCH_SECONDS} of this moment can have.
     *
     * @return list<string>
     */
    public static function fingerprintsAround(int $userId, string $route, int $completedAt): array
    {
        return array_map(
            fn (int $offset): string => self::fingerprint($userId, $route, $completedAt + $offset),
            [-self::MATCH_SECONDS, 0, self::MATCH_SECONDS],
        );
    }

    public static function routeOf(Delivery $job): string
    {
        return self::route($job->source_city, $job->dest_city, $job->cargo_id);
    }

    public static function route(string $sourceCity, string $destCity, string $cargoId): string
    {
        return implode('|', array_map(fn (string $part) => Str::lower(trim($part)), [$sourceCity, $destCity, $cargoId]));
    }
}
