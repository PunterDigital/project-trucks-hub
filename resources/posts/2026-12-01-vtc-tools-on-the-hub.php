<?php

// Facts checked against the Hub's #53 (invite links, CompanyInvites.vue, CompanyInviteController),
// #54 (application questions, ApplicationQuestions), #55 (ranks, CompanyRanks), #56 (news,
// CompanyNewsController, CompanyNews.vue), #57 (monthly minimum, CompanyActivity,
// hub:activity-check), #59 (Driver of the month and member stats, CompanyAwards,
// MemberStatsDownload.vue) and #66 (TruckersMP events, TruckersMpEvents, events/Edit.vue),
// plus the start-or-join-a-vtc guide, Dec 1. ProjectTrucks 0.13 against its release notes
// (published Nov 24).

return [
    'title' => 'New for VTCs on the Hub: invite links, ranks, company news and Driver of the month',
    'excerpt' => 'Companies on ProjectTrucks Hub can now invite drivers with a link, ask application questions, give out ranks by distance, post news, set a monthly minimum, crown a Driver of the month and fill in convoys from TruckersMP.',
    'body' => <<<'MD'
Over the last couple of weeks the Hub has picked up a set of tools for the people who run a virtual trucking company (VTC). Everything here is for a company's owner and managers unless it says otherwise, and none of it costs anything. If you haven't set up a company yet, [the VTC guide](/guides/start-or-join-a-vtc) walks you through it.

## Invite links

Under **Invite links** on your company's edit page you can create a link and send it to the drivers you want. You choose when it expires (after 1 day, after 7 days or never) and how often it can be used (once, 5 times, 25 times or any number of times). Anyone who opens a live link joins straight away, even while recruitment is set to Applications or Closed. Someone who isn't signed in yet is brought back to the invite after they sign in or create an account.

The link is shown once, right after you create it, so copy it then. You can revoke a link at any time. Only links that still work are listed.

## Application questions

If your company takes applications, you can ask up to 10 questions under **Application questions** on the edit page. Each one takes a short or a long answer, a yes or no, or one option from a list of 2 to 8, and can be optional or required. Drivers answer them on the Apply form. Only the company's owner and managers and the applicant themselves see the answers, and editing a question later never changes answers already sent.

## Ranks

Under **Ranks** you can set up to 12 ranks, each with a name, a colour and a distance in km. A member gets the highest rank that the distance they've driven for your company reaches. Only jobs that count are used, and jobs from before they joined don't. The rank shows next to their name on the company page and on their profile. The Hub tells a driver when they move up, and posts it to your company's Discord channel if you've connected one.

You can also pin a rank on a member. They never drop below it, and driving can still take them higher.

## Company news

**Post news** on the company page lets you write a title and a message, either for **Members only** or **Public**. Line breaks and web links are kept. Every other member gets a notification under the bell (they can switch it off under Settings → Notifications), and the post can go to your Discord channel too. One post can be pinned to the top. Members also see their company's latest news on the Home page, under My company.

## A monthly minimum

Some companies ask every driver to put in a certain distance or number of jobs each month. Under **Monthly minimum** you can set a distance, a number of jobs, or both. Months run in UTC. Only jobs that count and that a member drove for the company after joining go towards it, and someone who joins mid-month owes only their share of the month.

Owners and managers see each driver's progress this month and the date of their last job on the members list, with an "Under the minimum last month" badge for anyone who missed it. Drivers see only their own progress. On the 1st of each month, the owner and managers get one notification if anyone missed the month before. Nobody is removed automatically: what happens next is up to you.

## Driver of the month

On the 1st of each month (UTC), the three drivers who drove furthest for the company the month before become its **Driver of the month**: 1st, 2nd and 3rd. This one isn't something you set up. It happens for every company, using jobs that count. If two drivers drove the same distance, the one whose first delivery of the month came earlier goes first. Awards never change afterwards, even if a late job syncs. The company page lists the last 12 months, and each driver's profile shows their awards.

Owners and managers can also download **Member stats** as a CSV file from under the members list, for one month or all time: each driver's jobs, distance, income, share of jobs delivered on time and the date of their last job for the company.

## Convoys from TruckersMP

If you've already announced a convoy on TruckersMP, you don't need to type it all in again. When you create an event, paste the TruckersMP event link (or just its number) under **TruckersMP event link** and click **Fill from TruckersMP**. The Hub fills in the title, start time, game, server, start and destination city and company, and the route map if the event has one. Check the details, change anything you like, then save. The event page links back to TruckersMP and shows the route map. If TruckersMP doesn't answer, the form stays as it was and you can fill it in yourself. More on events in [the convoy guide](/guides/ets2-convoys-and-events).

## Also new: ProjectTrucks 0.13

The desktop app's 0.13 release (November 24) is mostly under the hood. The installer is about 7% smaller and the app about 13% smaller. The job-in-progress card on the Dashboard updates every second without redrawing the charts around it. It also tightens security after an audit: Hub links only open Hub pages, updates only come from the project's GitHub releases and are checked before they install, and CSV exports can't be read as spreadsheet formulas.

[Download ProjectTrucks](/download) to get 0.13, or let the app offer the update itself. Then head to [Companies](/companies) to start a VTC or find one to join.
MD,
];
