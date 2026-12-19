---
title: FAQ
slug: faq
order: 50
summary: Guests, registration, scale, search, threading, importing, and how it relates to Memberz and Pigeon.
---

## Can guests post?

No. Guests can read public forums, but posting needs an account. Anonymous posting was bbPress's
biggest spam vector, and Craft already handles registration.

## How big can a forum get?

Posts are elements, but cheap ones: no titles, no URIs, no drafts or revisions, and one site row
each. Listing pages read stored counters instead of counting. Topic pages read 20 posts by
`(topicId, position)`. Authors and member stats are loaded in two queries per page. Hundreds of
thousands of posts is the design target.

## Why doesn't search find a post I just wrote?

Reunion queues its search index updates instead of writing them while the post is being saved. Web
requests always did this, and it keeps posting fast under load. The index catches up when the
queue runs.

## Threaded replies?

Not in 5.0. Replies are flat and quotable, which keeps pagination, permalinks and counts linear.

## Can I import from bbPress or phpBB?

Not yet. Topics and posts are ordinary elements, so a migration script can create them, and
`reunion/maintenance/recount` (`reunion:maintenance:recount` on Craft 6) then makes every
count right.

## Memberz and Pigeon?

Both are optional. With [Memberz](https://justinholt.com/plugins/craft-memberz) installed,
forum profiles link to the full Memberz profile and use its avatars. With
[Pigeon](https://justinholt.com/plugins/craft-pigeon) installed and user-to-user threads on,
profiles offer **Send a private message**. Reunion never writes to either plugin's data.

On Craft 6, the integrations switch on once those plugins have Craft 6 versions. Until then
profiles use Craft's own photo and initials, and the message button doesn't show.

## Is there GraphQL?

Not yet. The template API and element queries cover templates, and GraphQL is planned.
