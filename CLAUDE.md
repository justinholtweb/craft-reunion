# Reunion — Craft CMS 5 Plugin

## Project Overview

Reunion is a discussion forum for Craft CMS, the Craft answer to bbPress. **This is the `6.0.0`
branch: the native Craft 6 port** (Laravel, no Yii adapter). `main` is the Craft 5 line. Forums are project
config; topics and posts are Craft elements; members are Craft users; access is Craft user groups
and permissions; notifications are Craft system messages. Distributed as
`justinholtweb/craft-reunion`, Lite + Pro. The plan, positioning and Lite/Pro reasoning live in
`docs/plan.md` (no front matter, so the site sync skips it).

## Tech Stack

- PHP 8.5+, Craft CMS 6.0+ (beta), Twig and Blade. No build step: the front end is one CSS file
  and one small progressive-enhancement script in `resources/dist/site`, published through
  `$publishables`.
- Layout: `src/` (namespace `JustinHoltWeb\Reunion`, plugin class `src/Reunion.php`),
  `database/migrations/` (`Install.php` is the final schema), `routes/{web,actions,cp}.php`,
  `resources/{site,templates,css,js}`.
- Markdown is league/commonmark, sanitizing is symfony/html-sanitizer with a fixed allowlist
  (`Services/Content`). Signing is HMAC over `APP_KEY` (`Support/Signer`).
- No hard dependencies. Memberz (profile links, avatars) and Pigeon ("send a private message")
  are found at runtime through the `Plugins` facade and never imported (`Services/Integrations`).

## Architecture — the load-bearing parts

**Forums are project config, counters are not.** `reunion.forums.{uid}` holds configuration;
`reunion_forums` mirrors it for IDs *and* holds `topicCount/postCount/lastPost*`, which the
project-config handler never writes. Deleting a forum is refused while it has topics or children
(a deploy must never cascade production's conversations away).

**Topic and Post are elements; the opening post is a Post at position 1.** One code path for
editing, quoting, purifying, reporting. Posts: no titles, URIs, drafts, revisions, not localized.
Both set `updateSearchIndexImmediately = false` (see Counters below for why).

**Counters (`services/Counters`) — read the class docblock before touching anything.**
- Counters change only by SQL arithmetic; decrements are `CASE WHEN col >= n …` (unsigned).
- Element `afterSave()` **never writes counter/pointer columns** after the insert, and state and
  forum changes are compare-and-set (`WHERE state = :old`), so a stale element copy can't clobber
  replies that landed meanwhile and a double approval counts once.
- Every topic-affecting change takes the topic row lock (`lockTopic()`, `SELECT … FOR UPDATE`) and
  reads state from the locked row. Positions come from `lastPosition + 1` under that lock.
- Trash state is mirrored as `isTrashed` on our rows, flipped by CAS in `afterDelete/afterRestore`
  — that's what makes trash → purge count once. Hard deletes snapshot the row in `beforeDelete()`
  because the elements row (and our cascade) is gone by `afterDelete()`.
- Pointers advance by CAS on `(lastPostAt, lastPostId)`. On removal, the replacement is read on a
  **second autocommit connection** (`fresh()`): inside the transaction MySQL's REPEATABLE READ
  snapshot predates the lock and returned already-trashed posts. Own uncommitted changes are
  excluded/overlaid explicitly; the guarded write is `WHERE lastPostId = :removed`.
- `recount()` / `audit()` (console `reunion/maintenance/recount|audit`, CP Forums screen) rebuild
  and verify from source.

**Access (`services/Access`) is the only place that decides.** `visibleTo()` on both queries
applies it in SQL. Read access inherits down the tree; moderation inherits down too. Per-forum
permissions (`reunion-viewforum:{uid}`, `reunion-postinforum:{uid}` nested under view,
`reunion-moderateforum:{uid}`) are never nested under an "all forums" permission and are
registered on every request. `restricted` on Lite fails closed (moderators only). Inaccessible
things are 404s; members-only for a guest is a login redirect.

**Every body is hostile (`services/Content`).** Markdown (cebe GFM) → HTMLPurifier allowlist;
`post.getBody()` is the only raw output in templates (security.php enforces). Mentions are linked
pre-render from looked-up usernames. `Content::VERSION` bump re-renders stored HTML on read.

**Front door (`services/Spam`).** Refusals: honeypot, signed stamp, throttles (mods exempt).
Verdicts: duplicate → spam, blocked words, new-member link cap, moderation mode, trust 0 (Pro),
Akismet (fails open), `EVENT_CHECK_SPAM` (can only tighten).

**Email.** System messages; member-controlled values go through `helpers/Markdown::escape()`
(also breaks GFM autolinks); subjects get `…Plain` copies. Unsubscribe links are HMAC-signed in
param `ru` (never `token`).

**Bans** record `bannedByGlobal` at ban time; unban fails closed if unknown/global and the actor
isn't a global moderator. Nobody unbans themselves; a banned moderator can't ban or unban.

## Traps found in the Craft 6 port

- Craft installs a plugin, and runs `afterInstall()`, **before** it boots it: project-config
  handlers registered in `boot()` aren't listening yet. `afterInstall()` registers them itself.
- MySQL caps identifiers at 64 characters; SQLite doesn't. Long generated index names need a name.
- `Counters::fresh()` is the same connection on SQLite: a second `:memory:` connection is a
  different, empty database.
- Postgres reads a bare column in `ON CONFLICT DO UPDATE` as ambiguous: qualify it with the table.
- Craft 6 prepends a Duplicate action to every element index; `canDuplicate()` false keeps it
  disabled and the gate refuses it server-side.
- Settings saves typecast: a cleared int field arrives as 0, not null, so `min:` rules catch it.

## Traps found while building this

- `Element::defineSearchableAttributes()` is **static**; override `searchKeywords()`, not
  `getSearchKeywords()` (keeps the event).
- A private service method named `validate()` is a fatal (Model). Renamed `validateSubmission()`.
- Craft indexes search **inline on console** after `afterSave()` but **before** `afterRestore()`
  on restores — opposite lock orders that deadlocked concurrent posting. Queue the index update.
- Two concurrent `restoreElement()` calls can deadlock inside Craft's own searchindex writes;
  nothing of ours is in that cycle. concurrency.php retries those, as a moderator would.
- `head()`/`endBody()` only work under `renderPageTemplate()`; the layout is rendered that way.
- A CP template variable named `queue` is Craft's global — `reportQueue`.
- `User::getIsUnverified()` doesn't exist; profiles look users up with `status(active)`.
- The Akismet key is the API **host name**; never log a Guzzle exception message from it.
- Default fixture bodies must be unique: the duplicate check files repeats as spam.

## Testing

No local PHP. Everything runs in the Craft 6 harness container (PHP 8.5), from the port's
directory (`~/Sites/craft6-ports/craft-reunion` is mounted at `/var/www/ports/craft-reunion`):

```sh
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/pest
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/pint --test
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/phpstan analyse --memory-limit=1G
~/Sites/plugin-testing-craft6/bin/port-check craft-reunion
```

Pest runs on `PluginTestCase`: a real Craft 6 install with Reunion installed through its own
migration, on in-memory SQLite, one rolled-back transaction per test. Craft is set to Pro (per-user
permissions) and Reunion's edition and settings are changed in memory (`tests/TestCase.php`).
`tests/Support/BuildsForums.php::world()` is the 5.x fixture tree. The concurrency guarantees
need parallel MySQL workers and were proven by the 5.x harness; see `tests/README.md`.

Reunion is also installed in the shared harness site (MySQL) for live checks over HTTP
(`bin/cp-session` for a CP cookie jar). Prefix your fixtures, remove them afterwards, and delete
the queue jobs your saves push: the harness is shared with other ports.

## Conventions

- `t('…', category: 'reunion')`; business logic in services; controllers thin.
- Inserts into tables with `dateCreated/dateUpdated/uid` go through `Support\Db` (Laravel won't
  fill them).
- Never mark settings `required`; never nest a `<form>` in a `fullPageForm` CP template (use
  `.formsubmit` + `data-action`); no inline `style=` in CP templates.
- Front-end templates are overridable one at a time: `templates/reunion/<name>.twig` wins over
  `src/templates/_site/<name>.twig`; partials render through `craft.reunion.render()`.
