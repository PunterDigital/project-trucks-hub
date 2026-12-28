<?php

// Facts checked against the Hub's company goals (#4649): App\Support\CompanyGoals (UTC months,
// setTargets, contributions, "Former members", "Private driver", HISTORY_MONTHS), CompanyGoal
// (METRICS), CompanyGoalController (canManage: owners and managers), DeliveryStatus::counted(),
// components/hub/CompanyGoals.vue, Dec 28.

return [
    'title' => 'Monthly goals: give your VTC something to drive for',
    'excerpt' => 'Owners and managers can set a monthly target for distance, deliveries or income on the company page. Here is how to set one, which jobs count, what your drivers and visitors see, and what happens when the month ends.',
    'body' => <<<'MD'
A new month starts on Friday, which makes this a good week to agree on a goal with your drivers. Every company on ProjectTrucks Hub can have monthly goals, and the Hub does the counting.

## Setting a goal

Open your company's page and find **Monthly goals**. Owners and managers have a **Set goals** button there. You can set a target for any of these:

- **Distance**, in kilometres
- **Deliveries**, as a number of jobs
- **Income**, in euros

Fill in one, two or all three. An empty box means no goal for that one. You can change a target during the month with **Edit goals**, and emptying its box removes it.

Goals are always for the current month, so you can't set January's until January has started. They don't repeat either: each new month starts empty, and you choose again.

## Which jobs count

The Hub adds up the company's delivered jobs that were completed in that month. Late deliveries count, cancelled jobs don't. A job that is held back for review counts once staff approve it.

Months run on UTC. If you deliver around midnight on the last day of the month, the UTC time decides which month the job lands in.

Jobs you drove earlier in the month count too, so a goal you set on the 10th already includes the first nine days.

## What your drivers see

Each goal has a progress bar with the total so far. Below it is a list of the members who added to it, with the biggest share first. The percentage next to a name is that driver's part of the target, not of what has been driven so far.

If somebody leaves the company, the jobs they drove for it stay in the total, under "Former members".

## What visitors see

Company pages are public, so your goals and progress are too. Drivers with a private profile appear as "Private driver" to people outside the company. Your own members see their names.

## When the month ends

Finished months move to **Past months**, with a tick or a cross for each goal and the final number next to the target. The page shows the last 12 months that had goals.

## Picking a number

Look at what your company drove last month and add a little. A target of 10,000 km is about 20 jobs of 500 km, so five drivers with four jobs each would reach it. If you hit it halfway through the month, raise it.

Don't have a company yet? You can start one from the Companies page once you're signed in.
MD,
];
