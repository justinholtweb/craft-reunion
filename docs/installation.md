---
title: Installation
slug: installation
order: 10
summary: Requirements, installing, what exists on day one, the two editions, and the cron line worth adding.
---

## Requirements

- Craft CMS 5.3 or later
- PHP 8.2 or later

There's nothing else to install. No build step, no JavaScript library to vendor.

## Install

```sh
composer require justinholtweb/craft-reunion
php craft plugin/install reunion
```

## What you get on day one

- A **Community** category containing a **General discussion** forum.
- The forums at `/forums`. Change the path, or switch the shipped pages off, under
  **Reunion → Settings**.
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

## Cron

Notifications go out through Craft's queue. If your site runs the queue from cron rather than on
web requests, keep that running. For Pro digests, add:

```
0 * * * * php /path/to/craft reunion/digest/send
```

Without cron, a web request checks the schedule at most once an hour and queues the job.
