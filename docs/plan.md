# Reunion: plan

A discussion forum for Craft CMS 5. bbPress is the reference. Package `justinholtweb/craft-reunion`,
handle `reunion`, namespace `justinholtweb\reunion`, Lite/Pro, version 5.0.0.

## Positioning

**What Craft has today.** No maintained native forum. The options a Craft site has are:

- *Embed or SSO into a hosted forum.* Website Toolbox (`websitetoolbox/websitetoolboxforum`) is a
  SaaS forum in an iframe with a login bridge. nystudio107's Vanilla Forums SSO plugin does the same
  for Vanilla and has not been touched in years. Discourse with SSO is the other common answer.
  These all give you a second application, a second database and a second set of templates, and
  your forum content isn't Craft content (no element queries, no relations, no search, no Blitz).
- *Comments.* Verbb Comments is good at threaded comments *on an entry*. A forum is a different
  shape. A forum is a tree of places, each holding conversations nobody attached to anything, with
  per-place permissions, stickies, closing, moving, subscriptions and moderation.
- *Build it from entries.* People do this with a Topics section, a Replies section and a pile of
  Twig. It falls over on exactly the things that make a forum work: counters, last-post pointers,
  unread state, per-forum permissions, rate limits and purified user HTML.

**bbPress** (and what its users bolt on) sets the feature baseline:

| bbPress core | Companion plugins people add |
| --- | --- |
| Forums of type *category* (holds forums only) or *forum*, with sub-forums | **GD bbPress Toolbox**: attachments, reports, thanks/likes, quotes, signatures, canned replies, "solved" status, unread tracking, mentions, BBCode |
| Forum status open/closed; visibility public / private / hidden | **bbPress Notify (No Spam)**: email roles and subscribers on new topics and replies, digests |
| Topics: sticky and super sticky, closed, spam, pending, trash; merge and split | **bbp Private Groups**: restrict forums to groups of users |
| Replies (optionally threaded), edit lock window, throttle, revision log | **bbPress Polls**, **bbPress Votes** |
| Favourites, subscriptions (forum and topic) with email | **Akismet**, which bbPress integrates with directly |
| User profiles: topics started, replies, favourites, subscriptions | |
| Roles: Keymaster, Moderator (global, and per-forum since 2.6), Participant, Spectator, Blocked | |

**Reunion's argument:** a forum where every topic and post is Craft content. Element queries in
Twig, Craft search, the trash, Craft users as the members, Craft user groups and permissions as
the access model, and Craft mail for notifications. It also keeps the boring invariants (counters,
last-post pointers, purified HTML) correct under load, which a forum built from entries can't.

## Load-bearing decisions

### 1. Forums are project config. Topics and posts are elements. Everything else is rows.

- **Forums** describe the *shape* of the site, like sections do, so they deploy with project
  config (`reunion.forums.{uid}`) and are mirrored into `reunion_forums` so IDs exist for foreign
  keys and counters have somewhere to live. Counters and last-post pointers are **not** in project
  config. They are content, and writing them to YAML would conflict on every deploy.
- **Topics are elements.** The CP index (with sources per forum and status), Craft search,
  trash/restore, element queries in templates, `canView`/`canSave`/`canDelete` and the exporter all
  come free.
- **Posts are elements too, including the opening post.** A topic's first message is a Post with
  `position = 1`, and the Topic is the metadata around it (title, forum, flags, counters, pointers).
  Every message then has the same edit, quote, report, react, purify and search code path. bbPress
  splits the first post into the topic and then needs two of everything.
- **Rows** for everything that is a relation between a member and a thing, or a log: subscriptions,
  favourites, read state, bans, member stats, post edit history, reactions, reports, poll options
  and votes, attachments (linking to Craft assets), and the analytics rollup.

**Scale (hundreds of thousands of posts).** An element costs one `elements` row, one
`elements_sites` row (posts are **not localized**), our own `reunion_posts` row and a few
`searchindex` rows. Craft runs sites with far more elements than a busy forum's post count. What
keeps it cheap:

- Posts have no URIs, no drafts, no revisions and no titles. Topics have no drafts or revisions.
  A save is the element insert plus our row; the search index is updated by Craft's queued job,
  not inline.
- **Listing pages don't count content.** Forum and topic lists read denormalised counters and
  pointers. The only `COUNT`s on hot paths are index-range counts for pagination (topics in one
  forum, posts in one topic, posts before a permalink), answered by `(forumId, …)` and
  `(topicId, position)`.
- Topic pages read posts by `(topicId, position)`, 20 at a time, with authors and member stats
  eager-loaded in two queries. Forum pages read topics by `(forumId, stickiness, lastPostAt)`,
  which is the index.
- Hard-deleting a topic with 10,000 posts deletes the post elements in chunks of 500 by ID, not
  10,000 `deleteElement()` calls.
- Read state is one row per member per topic they opened, upserted with `GREATEST`. GC prunes
  rows older than the unread horizon (default 90 days, after which everything counts as read,
  which is phpBB's trick).

### 2. Counters and pointers stay correct under concurrent posting and deletes

Counters: `topic.postCount`, `forum.topicCount/postCount` (subtree totals, as bbPress shows them),
`member.postCount/topicCount`. Pointers: `topic.lastPostId/lastPostAt/lastPosterId` and
`forum.lastPostId/lastTopicId/lastPostAt`.

The visibility rule is written once, in `services\Counters`. A post counts when its state is
`live`, it isn't trashed, and (for forum totals) its topic is live and untrashed.

- **Counters are only ever changed with SQL arithmetic.** That means `postCount = postCount + 1`,
  and decrements use `CASE WHEN col >= n THEN col - n ELSE 0 END`, because `GREATEST(0, col-1)`
  underflows an unsigned column. PHP never reads a counter, adds to it and writes it back.
- **Element saves never write counter or pointer columns.** `Topic::afterSave()` and
  `Forum` record saves only set them on insert. Otherwise, saving a topic to toggle "sticky"
  would write back the `postCount` it loaded ten seconds earlier and erase every reply that landed
  meanwhile. This is the bug a naive element implementation ships, and checks.php tests for it.
- **Position allocation serialises per topic.** A new post runs `UPDATE reunion_topics SET
  lastPosition = lastPosition + 1` inside the element-save transaction and reads it back. The row
  lock serialises posts *to the same topic* until commit and nothing else.
- **Pointers advance by compare-and-set.** `SET lastPostId = :id, lastPostAt = :at WHERE id = :t
  AND (lastPostAt IS NULL OR lastPostAt < :at OR (lastPostAt = :at AND lastPostId < :id))`.
  Two concurrent replies can commit in either order and the pointer still ends on the newer one.
  The pointer never moves backwards.
- **Removal recomputes a pointer and doesn't guess.** When the post a pointer names is trashed,
  spammed, held or moved, the new pointer is selected from source (an indexed `ORDER BY ... LIMIT
  1`) and written `WHERE lastPostId = :removed`. If a newer post already moved the pointer, the
  write matches nothing, which is correct.
- **Forum rows are updated in a fixed order** (ancestor chain ascending by ID), so two
  transactions touching overlapping chains can't deadlock each other. Deadlocks that happen anyway
  (another plugin's lock) are retried up to three times.
- **Recount is the safety net, not the mechanism.** `reunion/maintenance/recount` (and a CP
  button) rebuilds every counter and pointer from source, like bbPress's Repair Forums tool. The
  concurrency test runs N parallel PHP processes posting and deleting in one topic, then asserts
  the live counters equal a fresh recount.

### 3. Access is Craft's user groups and permissions, decided in one place

`services\Access` is the only code that answers "may this user see / start a topic in / reply in /
moderate this forum". Templates, controllers, element `canView()` and the **element queries**
(`TopicQuery::visibleTo()`, `PostQuery::visibleTo()`) all go through it. A site that rewrites a
template can't leak a private forum, because the query never returns its rows.

Each forum has:

- **Read access:** `public` (anyone, including guests), `members` (signed-in users), or
  `restricted` (Pro: only users with `reunion-viewForum:{uid}`, which you grant to user groups on
  Craft's own permissions screen. This is bbp Private Groups as Craft permissions).
- **Posting:** `members` (anyone who can read and is signed in), `moderators` (announcement
  forums), or `restricted` (Pro: `reunion-postInForum:{uid}`).
- **Status:** open, or closed (read-only; moderators can still post).
- **Type:** `category` (holds forums, no topics) or `forum`.

Moderation is Craft permissions: `reunion:moderateAll` (bbPress's global Moderator) and
`reunion-moderateForum:{uid}` per forum (bbPress 2.6 per-forum moderators). Per-forum permissions
are **not nested under an "all forums" permission**, because Craft silently drops a nested
permission whose parent isn't granted. They are registered on every request, never only in the CP,
because a console project-config apply would otherwise strip them from groups.

Bans are rows (`reunion_bans`, with an optional expiry). A moderator can ban a member without
having the "edit users" permission. Admins can't be banned.

**Downgrade:** a `restricted` forum on Lite fails **closed**, so only moderators and admins can see
it. It never becomes public.

### 4. Every post body is hostile

- Members write **Markdown** (plus a small HTML allowlist). We store `source`, which is what they
  typed and what the edit form shows, and `bodyHtml`, the rendered result.
- `bodyHtml` is Markdown (GFM, via Craft's bundled parser) **then HTMLPurifier** with a strict
  allowlist: `p br strong em del code pre blockquote ul ol li a h3–h6 hr`, plus `img` only when
  the site enables images (https only). Links can only be `http`, `https` or `mailto`, and get
  `rel="nofollow ugc noopener"`. No `style`, no `class`, no `on*`, no `data-*`, no iframes.
- Purification happens **at write time** and the result carries a `purifierVersion`. If a later
  release tightens the allowlist, stale rows are re-rendered from `source` on read, so a bump fixes
  old content too.
- Templates print `post.bodyHtml` (purified) and nothing else raw. Titles are escaped plain text.
  Mentions (`@username`) are linked *after* purification, from usernames we look up, never from
  the markup.
- `security.php` posts a list of XSS payloads through the real controller and asserts none
  survives into the rendered topic page.

### 5. The front-end write path assumes a robot until proven otherwise

Members are Craft users and there is **no anonymous posting**. That was bbPress's single biggest
spam vector, and Craft already does registration. Every write action is POST + CSRF (Craft's), and
then, in cost order:

1. **Ban check** and access check (from configuration, never from the request).
2. **Honeypot** field (configurable name, refused if it collides with `token`, `p` or `action`) and a
   **signed render timestamp** with a minimum fill time.
3. **Throttle** (bbPress's "seconds between posts") and hourly caps for topics and posts, counted
   from the posts table by `(authorId, dateCreated)`.
4. **Content rules:** blocked words, a cap on links for members with few posts, and duplicate
   detection (the same body from the same member within 10 minutes).
5. **Akismet** if a key is configured. It fails *open* on network errors: a down Akismet must not
   stop a forum.
6. `EVENT_CHECK_SPAM`, so another plugin can return a verdict.

Each check returns *allow*, *hold* (state `pending`, goes to the moderation queue) or *spam*
(state `spam`). A spammer is told their post was submitted for review. Throttles are the one
refusal a real person needs to understand, so they say so.

### 6. Notifications are Craft system messages, sent from a queue job

`reunion_new_topic`, `reunion_new_reply`, `reunion_mention`, `reunion_held_for_review` and (Pro)
`reunion_digest` are registered with Craft's System Messages, so their wording is edited in
Craft's own screen. Posting pushes one job. The job resolves subscribers (topic + forum +
mentions, minus the author, minus anyone who can no longer read the forum *at send time*) and
sends. Each email has a signed one-click unsubscribe link (param `ru`, not `token`).

### 7. Front end: shipped, overridable, progressive

Routes under a configurable base (`forums`): index, `f/<forum>`, `t/<id>/<slug>`,
`u/<username>`, `search`, `new`, `post/<id>` (permalink to the right page). Single-letter prefixes
mean no forum slug can collide with a topic URL. Each page renders `reunion/<name>` from the site
if it exists and otherwise falls back to the plugin's copy (the CSR pattern). The default theme is
plain CSS with custom properties and works without JavaScript. The small script only adds quote
buttons and confirm prompts.

### 8. Soft integrations, never imports

- **Memberz:** when installed, the forum profile links to the Memberz profile, and avatars come
  from Memberz's `avatarUrl()`. Resolved through `getPlugins()` and `method_exists`.
- **Pigeon:** when installed with user-to-user threads on, a member's forum profile shows "Send a
  private message", which posts to Pigeon's own `pigeon/threads/start`. Reunion writes nothing to
  Pigeon's tables.

## Lite / Pro

**Lite is a complete forum.** A small community should never need Pro to run a forum well: no caps
on forums, topics, posts or members, and moderation and spam defence are complete. bbPress core
parity is Lite. Charging for forum *basics* would just send people back to WordPress.

**Lite:** forums with categories, sub-forums, open/closed, public/members read access and
announcement-only posting; topics and posts as elements; sticky and super sticky; closed topics;
quoting; edit window and edit history; favourites; topic and forum subscriptions with immediate
email; mentions; unread tracking; member profiles and stats; front-end search; per-forum
moderators; approval modes (none / first post / everything); spam, pending, trash and restore;
move topics; bans; honeypot, throttle, rate limits, link caps, blocked words, Akismet; recount
tool; shipped templates and the Twig API; CP indexes.

**Pro** covers what matters once a community is big enough that one moderator can't read
everything, or it's being run as a product:

| Pro feature | Why it's Pro |
| --- | --- |
| **Group-restricted forums** (`restricted` read and post access through per-forum Craft permissions) | Private Groups is a paid add-on in the bbPress world, and it's what membership and customer-community sites buy |
| **Reports and a moderation queue** (members flag posts; N flags auto-hide pending review) | Crowd moderation only matters at volume |
| **Trust levels** (0–3 from posts, days and flags; level 0 is held and link-capped, level 2+ skips the first-post hold) | Automates moderation that a small forum does by hand |
| **Reactions** (a configurable set, one per member per reaction, counted on the post) | Engagement layer, not core discussion |
| **Solved / accepted answers** (per-forum Q&A mode; the topic author or a moderator marks one) | Support-community feature |
| **Polls** (one per topic, single or multiple choice, optional close date) | Companion plugin in bbPress |
| **Attachments** (to a chosen asset volume, extension and size allowlist) | Storage and abuse surface, and a paid add-on in bbPress |
| **Subscription digests** (daily or weekly per member instead of immediate) | bbPress Notify Pro territory |
| **Merge and split topics** | Moderator power tool |
| **Analytics** (posts per day, active members, unanswered topics, median first-reply time, top forums) | Measurement |

**Downgrade behaviour:** nothing is deleted. Restricted forums fail closed. Existing reactions,
polls, attachments and accepted answers still *display*, but new ones can't be made. Digest
subscribers fall back to immediate email. Reports stay in the table but the queue screen says
Pro. Trust levels stop being computed and every member is treated as level 1.

## Data model

| Table | What |
| --- | --- |
| `reunion_forums` | Mirror of project config (uid, handle, slug, name, parentId, type, access, posting, status, qa, sortOrder) **plus** counters/pointers |
| `reunion_topics` | Element row: forumId, authorId, slug, stickiness (0 / 1 forum / 2 global), isClosed, state, postCount, lastPosition, lastPostId, lastPostAt, lastPosterId, viewCount, acceptedPostId, pollId, mergedIntoId |
| `reunion_posts` | Element row: topicId, authorId, position, state, source, bodyHtml, purifierVersion, ipHash, editedAt, editorId, editCount, reactionCount, isAnswer |
| `reunion_post_edits` | Edit history: postId, editorId, previous source, reason |
| `reunion_members` | Per user: postCount, topicCount, trustLevel, lastPostAt, signature (plain text), digest preference |
| `reunion_subscriptions` | userId, topicId or forumId, mode |
| `reunion_favourites` | userId, topicId |
| `reunion_reads` | userId, topicId, lastReadPosition, dateRead |
| `reunion_bans` | userId, reason, expiresAt, bannedById |
| `reunion_reports` | postId, reporterId, reason, status, resolvedById (Pro) |
| `reunion_reactions` | postId, userId, reaction (Pro) |
| `reunion_polls` / `reunion_poll_options` / `reunion_poll_votes` | Pro |
| `reunion_attachments` | postId, assetId (Pro) |

## Build order

1. Scaffold, migration, project-config forums and the access service.
2. Topic and Post elements and queries, the Counters service, the posting pipeline (spam, purify).
3. Front end: controllers, templates, Twig API.
4. Subscriptions, favourites, reads, notifications, moderation, bans.
5. CP: forum editor, element indexes, settings, members/bans, recount.
6. Pro: restricted forums, reports, trust, reactions, solved, polls, attachments, digests, merge/split, analytics.
7. Tests: `checks.php`, `concurrency.php`, `security.php` and `screens.php`, on both editions. phpstan + ECS.

## Not in 5.0.0

Threaded (nested) replies, which bbPress has as an option. They make pagination and counters
non-linear, and quoting covers the need. Also out: topic tags (sites can add Craft tags later
through a field layout), GraphQL, RSS feeds, email-in replies (the CSR/Pigeon inbound pattern is
the obvious path), and importers from bbPress and phpBB.
