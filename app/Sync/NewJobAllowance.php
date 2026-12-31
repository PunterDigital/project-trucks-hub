<?php

namespace App\Sync;

use App\Models\User;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Validation\ValidationException;

/**
 * How many new jobs an account may still store (#7454, limits in config/sync.php). One per sync
 * request: ask {@see take()} for each job the Hub doesn't have yet, and call {@see record()} once
 * the batch is stored.
 *
 * ProjectTrucks reads a job missing from a 200 answer as synced, so neither limit may just leave
 * one out: the day's limit answers 429 (the app keeps the batch and sends it again later), the
 * total limit 422 (the app sends the batch one job at a time, so updates still get through, and
 * shows the message on the jobs that are refused).
 */
final class NewJobAllowance
{
    private const DAY = 86400;

    private int $taken = 0;

    private ?int $leftToday = null;

    private ?int $leftInTotal = null;

    public function __construct(private readonly User $user) {}

    /**
     * True when one more new job may be stored, false when today's are used up.
     *
     * @throws ValidationException when the account holds as many jobs as it can
     */
    public function take(): bool
    {
        $max = (int) config('sync.max_jobs');
        if ($max > 0) {
            $this->leftInTotal ??= $max - $this->user->deliveries()->count();
            if ($this->leftInTotal <= $this->taken) {
                throw ValidationException::withMessages([
                    'jobs' => __('Your Hub account holds the most jobs it can (:max). The jobs already there stay, and can still be updated.', ['max' => number_format($max)]),
                ]);
            }
        }

        $perDay = (int) config('sync.max_new_jobs_per_day');
        if ($perDay > 0) {
            $this->leftToday ??= RateLimiter::remaining($this->key(), $perDay);
            if ($this->leftToday <= $this->taken) {
                return false;
            }
        }

        $this->taken++;

        return true;
    }

    /** Counts the new jobs against the day. The 24 hours run from the day's first new job. */
    public function record(): void
    {
        if ($this->taken > 0) {
            RateLimiter::increment($this->key(), self::DAY, $this->taken);
        }
    }

    /** Seconds until the day's allowance starts again. */
    public function retryAfter(): int
    {
        return max(1, RateLimiter::availableIn($this->key()));
    }

    public function dayLimitMessage(): string
    {
        return __('The Hub takes :max new jobs a day from one account. The rest will follow later.', ['max' => number_format((int) config('sync.max_new_jobs_per_day'))]);
    }

    private function key(): string
    {
        return 'new-jobs:'.$this->user->id;
    }
}
