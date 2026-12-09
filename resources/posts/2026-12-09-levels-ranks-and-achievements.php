<?php

// Facts checked against the Hub's #22 (driver levels and achievements, #4645):
// App\Achievements\Progress (kmForLevel, RANKS, compute), App\Achievements\Achievement (titles,
// descriptions, ON_TIME_STREAK, LONG_HAUL_KM, HEAVY_LOAD_KG, permanent()),
// Delivery::scopeEarned() / DeliveryStatus::counted(), TopTenWeeks, HubNotice::achievementUnlocked,
// routes/console.php (hub:progress --notify, Mondays 00:15 UTC), drivers/Show.vue and
// DriverLink.vue, Dec 9.

return [
    'title' => 'Levels, ranks and achievements: how the Hub counts your progress',
    'excerpt' => 'Every delivery you sync to ProjectTrucks Hub moves you towards the next level. Here is how levels are worked out, the six ranks from Rookie to Legend, all twelve achievements, and what does and doesn\'t count towards them.',
    'body' => <<<'MD'
Every driver on the Hub has a level, a rank and a set of achievements. They're on your profile, and the small "Lv" badge next to your name shows up on the leaderboards, in the driver directory and on the live map. This post explains how they're worked out.

## Where the numbers come from

Everything is based on the jobs the ProjectTrucks desktop app syncs to the Hub (get it from [the download page](/download)). Only **counted** jobs are used, the same ones that count for [the leaderboards](/guides/ets2-leaderboards):

- delivered jobs, on time or late (cancelled jobs never count),
- that you haven't hidden yourself,
- and that aren't held back for review. A job flagged for review counts once staff approve it.

If a job stops counting later (you hide it, or staff hide it), your level and achievements are worked out again without it. That can take an achievement away, the same way it was earned.

## Levels

Your level comes from the total distance of your counted jobs. Each level needs a bit more than the last: reaching level *n* takes 1,000 × (*n* − 1)^1.5 km. In practice:

| Level | Total distance |
| --- | --- |
| 2 | 1,000 km |
| 3 | 2,828 km |
| 5 | 8,000 km |
| 10 | 27,000 km |
| 26 | 125,000 km |

Your profile shows the level, a progress bar and how far you need to drive for the next one.

## Ranks

Every five levels you move up a rank:

- Levels 1–5: **Rookie**
- 6–10: **Driver** (from 11,180 km)
- 11–15: **Senior Driver** (from 31,623 km)
- 16–20: **Road Captain** (from 58,095 km)
- 21–25: **Veteran** (from 89,443 km)
- 26 and up: **Legend** (from 125,000 km)

These are Hub-wide ranks. A VTC can also set up its own ranks for its members, which are separate from these.

## The twelve achievements

Open the Achievements tab on your profile to see which ones you have and when you unlocked each one. Locked ones are shown greyed out with what you need to do.

- **First delivery**: deliver your first job.
- **1,000 km**, **10,000 km** and **100,000 km**: drive that far on delivered jobs.
- **10 deliveries**, **100 deliveries** and **1,000 deliveries**.
- **Clockwork**: deliver 20 jobs in a row on time. A late job starts the count again.
- **Long haul**: deliver a single job of 1,500 km or more.
- **Heavy load**: deliver a cargo of 20 t or more.
- **Team player**: join or found a company. This one stays even if you leave the company later.
- **Top ten**: finish a week in the top 10 of the driver leaderboard by distance.

When you unlock one, the bell at the top of the Hub tells you, with a link to your Achievements tab.

## How "Top ten" works

Weeks run from Monday to Monday, UTC. Once a week has finished, you get Top ten if fewer than ten other drivers on the public leaderboard drove further than you that week. The Hub checks every Monday just after midnight UTC, and also whenever your app next syncs, so it can arrive with your first job of the new week.

Because it's based on the public leaderboard, drivers with a private profile can't earn Top ten. The other eleven are earned as usual.

## Getting started

Install ProjectTrucks, link it to your Hub account, and drive. Your first delivered job unlocks your first achievement, and 1,000 km later you're level 2.
MD,
];
