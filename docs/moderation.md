---
title: Moderation and spam
slug: moderation
order: 40
summary: Who can moderate what, the moderation tools, bans, the spam pipeline, and reports and trust levels on Pro.
---

## Who moderates

A moderator is anyone with **Moderate every forum**, or **Moderate “Forum”** for a forum or any
forum above it. Moderators see held and spam posts in place, marked, and get a **Moderate** bar
on topics. In the control panel they see only the forums they moderate, enforced in the query
and not just in the sidebar.

## Tools

- **Approve, hold, spam** a topic or a reply. Judging an opening post judges its topic.
- **Close and reopen**, **make sticky**, and **pin everywhere** (global moderators only).
- **Move** a topic to another forum. Its counts move with it.
- **Trash and restore.** Trashed content is gone from every count and query, and comes back
  exactly as it was.
- **Ban** from posting, for N days or indefinitely. Bans are Reunion's own, so banning someone
  doesn't need permission to edit users.
  - Admins can't be banned, and nobody can lift their own ban.
  - A forum moderator can't ban another moderator, and can't lift a ban a global moderator
    placed.
- **Merge** two topics and **split** replies into a new topic (Pro).

The CP **Posts → Awaiting review** source is the approval queue on both editions.

## The spam pipeline

In this order, cheapest first.

**Refused outright** (bots get one generic message):

- the honeypot field is filled in
- the signed form stamp is missing, forged, or newer than the minimum fill time
- a throttle is hit (seconds between posts, topics or posts per hour); members are told this one
  plainly

**Let in, then judged:**

| Rule | Outcome |
| --- | --- |
| The same body from the same member within ten minutes | Spam |
| A blocked word (whole words, any case) | Held or spam, your choice |
| A new member posting more links than the cap | Held |
| The approval mode (first post or every post) | Held |
| Trust level 0 (Pro) | Held |
| Akismet says spam | Spam. If Akismet can't be reached, the post is let through |
| Your `EVENT_CHECK_SPAM` handler (Craft 5) or `CheckingSpam` listener (Craft 6) | Can only make it stricter |

Held and spam posts tell the poster that their post will appear once a moderator has looked at
it. Moderators always skip the checks.

## Reports (Pro)

Members can report a post with a reason. Once it has `reportThreshold` open reports it's
**held**, never deleted. Posts by moderators and trust level 3 members are never hidden
automatically.

**Reunion → Reports** lists open reports grouped by post. Each can be:

- **dismissed**, which puts the post back up if the reports held it
- **upheld**, which counts against the author's trust
- dealt with directly by spamming or trashing the post

## Counts

If counts ever look wrong (after an import, say, or a database restore), go to
**Reunion → Forums → Check counters**, or run `php craft reunion/maintenance/audit`
(`php artisan reunion:maintenance:audit` on Craft 6). Recounting rebuilds everything from the
posts themselves.
