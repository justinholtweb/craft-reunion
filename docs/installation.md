---
title: Installation
slug: installation
order: 10
summary: Requirements, installing on Craft 5 or Craft 6, what exists on day one, the two editions, and scheduling digests.
---

## Requirements

| | Reunion 5 | Reunion 6 (beta) |
| --- | --- | --- |
| Craft CMS | 5.3 or later | 6.0 or later |
| PHP | 8.2 or later | 8.5 or later |

There's nothing else to install. No build step, no JavaScript library to vendor.

## Install

On Craft 5:

```sh
composer require justinholtweb/craft-reunion:^5.0
php craft plugin/install reunion
```

On Craft 6:

```sh
composer require "justinholtweb/craft-reunion:^6.0@beta"
php artisan craft:plugin:install reunion
```

Moving an existing forum from Craft 5 to Craft 6 is covered in
[UPGRADING.md](https://github.com/justinholtweb/craft-reunion/blob/6.0.0/UPGRADING.md).

## What you get on day one

- A **Community** category containing a **General discussion** forum.
- The forums at `/forums`. Change the path, or switch the shipped pages off, under
  **Reunion → Settings** (on Craft 6, **Settings → Plugins → Reunion**).
- Five system messages under **Settings → Email → System Messages**: new topic, new reply,
  mention, held for review, and digest (Pro).

Members are your Craft users. Turn on public registration in Craft (**Settings → Users**) if
strangers should be able to join. Reunion has no sign-up form of its own.

## Lite and Pro

**Lite is a complete forum**, and nothing in it is capped. **Pro** adds group-restricted forums,
member reports, trust levels, reactions, accepted answers, polls, attachments, digests,
merge/split and analytics. A downgrade deletes nothing:

- Restricted forums **fail closed**: only moderators can see them.
- Existing polls, reactions and accepted answers still display, but no new ones can be made.
- Digest members get immediate email.

## Scheduling digests

Notifications go out through Craft's queue. If your site runs the queue from cron rather than on
web requests, keep that running.

Pro digests need a regular trigger. On Craft 5, add a cron line:

```
0 * * * * php /path/to/craft reunion/digest/send
```

On Craft 6, Reunion registers the digest with Laravel's scheduler, so the standard scheduler cron
line covers it:

```
* * * * * php /path/to/artisan schedule:run
```

Without either, a web request checks the schedule at most once an hour and queues the job.
Sending is idempotent, so a member never gets the same digest twice.
