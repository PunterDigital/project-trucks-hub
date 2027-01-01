<?php

namespace App\Sync;

use App\Enums\DeliveryStatus;
use App\Models\Delivery;
use App\Models\JobDecision;
use App\Models\User;
use Illuminate\Support\Carbon;

/**
 * What {@see JobDecisions} knows about the jobs of one sync request, read once for the whole batch
 * (#8325): three queries, however many jobs are in it.
 */
final class BatchDecisions
{
    /** @var array<array-key, JobDecision> records of these very jobs, by {@see self::key()} */
    private array $records = [];

    /** @var array<string, list<string>> fingerprint => the jobs turned down with it */
    private array $fingerprints = [];

    /** @var array<array-key, array{at: int, route: string}> stored jobs that were turned down and are close in time */
    private array $standing = [];

    /** @param  list<array<string, mixed>>  $jobs  as validated by the sync */
    public function __construct(private readonly User $user, array $jobs)
    {
        $ids = [];
        $times = [];
        $fingerprints = [];
        foreach ($jobs as $job) {
            $ids[] = (string) $job['id'];
            $times[] = $at = Carbon::parse($job['completed_at'])->getTimestamp();
            $route = JobDecisions::route((string) $job['source_city'], (string) $job['dest_city'], (string) $job['cargo_id']);
            array_push($fingerprints, ...JobDecisions::fingerprintsAround($user->id, $route, $at));
        }
        if ($ids === []) {
            return;
        }

        foreach (JobDecision::query()->where('user_id', $user->id)->whereIn('client_id', $ids)->get() as $record) {
            $this->records[self::key($record->client_id)] = $record;
        }

        $matches = JobDecision::query()
            ->where('user_id', $user->id)
            ->whereIn('fingerprint', array_values(array_unique($fingerprints)))
            ->get(['client_id', 'fingerprint']);
        foreach ($matches as $match) {
            $this->fingerprints[(string) $match->fingerprint][] = self::key($match->client_id);
        }

        $stored = JobDecisions::standing($user->id)
            ->whereBetween('completed_at', [
                Carbon::createFromTimestampUTC(min($times) - JobDecisions::MATCH_SECONDS),
                Carbon::createFromTimestampUTC(max($times) + JobDecisions::MATCH_SECONDS),
            ])
            ->get(['id', 'client_id', 'source_city', 'dest_city', 'cargo_id', 'completed_at']);
        foreach ($stored as $job) {
            $this->stand($job);
        }
    }

    /**
     * Gives a job the Hub doesn't have (any more) the decision it had when it was deleted, and
     * the company it was driven for. Call it after filling in the figures and before the checks.
     */
    public function restore(Delivery $job): void
    {
        $record = $this->records[self::key($job->client_id)] ?? null;
        if ($record === null) {
            return;
        }

        $job->forceFill([
            'review' => $record->review,
            'review_note' => $record->review_note,
            'reviewed_at' => $record->reviewed_at,
            'staff_reviewed' => $record->review !== null,
            'staff_hidden' => $record->staff_hidden,
            'hub_flag_reason' => $record->hub_flag_reason,
            'hub_held' => $record->hub_held,
        ]);

        // #8334: the company it was driven for, or none; never one the driver joined later.
        if ($record->company_known) {
            $job->company_id = $record->company_id;
        } elseif ($this->user->membership?->created_at?->greaterThan($job->completed_at)) {
            $job->company_id = null;
        }
    }

    /** Whether the driver has, or had, a job like this one under another id that was turned down. */
    public function matchesAnother(Delivery $job): bool
    {
        if (! in_array($job->status->value, DeliveryStatus::counted(), true)) {
            return false;
        }

        $own = self::key($job->client_id);
        $at = $job->completed_at->getTimestamp();
        $route = JobDecisions::routeOf($job);

        foreach (JobDecisions::fingerprintsAround($this->user->id, $route, $at) as $fingerprint) {
            if (array_diff($this->fingerprints[$fingerprint] ?? [], [$own]) !== []) {
                return true;
            }
        }

        foreach ($this->standing as $id => $other) {
            if ((string) $id !== $own && $other['route'] === $route && abs($other['at'] - $at) <= JobDecisions::MATCH_SECONDS) {
                return true;
            }
        }

        return false;
    }

    /** Call it for every job the batch stored: a later one may be a copy of it. */
    public function stored(Delivery $job): void
    {
        unset($this->standing[self::key($job->client_id)]);

        if (JobDecisions::stands($job)) {
            $this->stand($job);
        }
    }

    private function stand(Delivery $job): void
    {
        $this->standing[self::key($job->client_id)] = [
            'at' => $job->completed_at->getTimestamp(),
            'route' => JobDecisions::routeOf($job),
        ];
    }

    /** Ids compare as the database compares them: MySQL ignores upper and lower case. */
    private static function key(string $clientId): string
    {
        return mb_strtolower($clientId);
    }
}
