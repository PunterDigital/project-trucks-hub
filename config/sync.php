<?php

/*
 * How many jobs one account can store (#7454). A busy driver finishes a few dozen jobs a day,
 * so these only stop an account that sends far more than anyone can drive. Jobs the Hub already
 * has are never deleted by a limit and can always be updated. `App\Sync\NewJobAllowance` applies
 * them; 0 switches one off.
 */
return [

    // New jobs in 24 hours. A first sync of a longer history carries on the next day: the app
    // keeps what was refused and sends it again.
    'max_new_jobs_per_day' => is_numeric(env('HUB_MAX_NEW_JOBS_PER_DAY')) ? (int) env('HUB_MAX_NEW_JOBS_PER_DAY') : 2000,

    // Jobs in total: about seven years at 20 a day.
    'max_jobs' => is_numeric(env('HUB_MAX_JOBS')) ? (int) env('HUB_MAX_JOBS') : 50000,

];
