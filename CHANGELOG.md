# Release Notes for Reunion

## 5.0.0 - Unreleased
### Added

- Forums and categories with sub-forums, as project config. Forums can be open or closed, readable
  by everyone or by signed-in members, and announcement-only (only moderators start topics).
- Topics and posts as Craft elements. The opening post is a post too. There are CP indexes with
  sources per forum, Craft's status filter (live, awaiting review, spam), approve, hold, spam,
  close and reopen actions, and the trash.
- A front end that works without JavaScript: forum index, forums, topics with pagination and
  permalinks, new-topic and edit pages, member profiles, search, and one-click unsubscribe. Sites
  override any single template by copying it to `templates/reunion/`.
- Sticky and pinned-everywhere topics, closed topics, quoting, an edit window with edit history,
  favourites, topic and forum subscriptions, @mentions, and unread tracking.
- Moderation: per-forum moderators through Craft permissions, approval modes (none, first post,
  everything), spam, trash and restore, moving topics, and bans with optional expiry.
- Spam defences: a honeypot, a signed form stamp, throttles, duplicate detection, blocked words,
  a link cap for new members, Akismet (fails open), and `Spam::EVENT_CHECK_SPAM`.
- Markdown posts purified through an HTMLPurifier allowlist. Images are off by default and https
  only when on.
- Notifications as Craft system messages, sent from the queue.
- `craft.reunion` Twig API. Every query it returns is already limited to what the viewer may see.
- `reunion/maintenance/recount` and `audit`, `reunion/digest/send`, `resave/reunion-topics` and
  `resave/reunion-posts`.
- Memberz (profile links, avatars) and Pigeon (private messages) are used when installed and
  never required.
- Pro: group-restricted forums, reports and a moderation queue, trust levels, reactions, accepted
  answers in Q&A forums, polls, attachments, daily and weekly digests, merge and split, and
  analytics.
