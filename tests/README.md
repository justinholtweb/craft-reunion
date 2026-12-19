# Reunion's tests

```sh
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/pest
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/pest tests/Feature/SecurityTest.php
docker exec -w /var/www/ports/craft-reunion ddev-plugin-testing-craft6-web vendor/bin/pest --filter=digest
```

Every test runs on a real Craft 6 install with Reunion installed through its own install
migration (`CraftCms\Cms\Plugin\Testing\PluginTestCase`), on **in-memory SQLite**, each test in a
rolled-back transaction. Nothing touches a shared database or project config file. Mail goes to
`Mail::fake()` unless a test swaps the real mailer back to read what Craft would send.

`tests/TestCase.php` sets the settings every suite starts from (`BASELINE`: throttles, the submit
timer and Akismet off, notifications sent inline) and switches the edition with `pro()` / `lite()`.
The switch goes through `Plugins::switchEdition()`, not just the in-memory property: a request
re-applies the stored edition, so an in-memory-only switch would quietly make every HTTP test a
Lite one. `tests/Support/BuildsForums.php` builds the fixture tree the Craft 5 checks used
(`world()`) and has the helpers (`start`, `reply`, `freshTopic`, row readers,
`assertCountersAgree()`).

## The suites

These replace Reunion 5's `tests/integration/*.php` scripts.

| File | What it covers | From 5.x |
| --- | --- | --- |
| `ForumsTest` | Every class loads; forums are project config mirrored into rows; delete guards | checks.php: classes, forums, deletion |
| `CountersTest` | Starting and replying; counters and pointers under trash, restore, purge, spam, moves, approval; stale copies; audit and recount | checks.php: posting, counters, repair |
| `AccessTest` | Read and post access, restricted forums (and Lite failing closed), per-forum moderation, announcements, closed and held topics, bans | checks.php: access |
| `SpamTest` | Honeypot, signed stamp, throttles, duplicates, blocked words, new-member links, moderation modes, Akismet (faked HTTP), the `CheckingSpam` event | checks.php: spam defence |
| `EditVerdictTest` | Edits by members go back through the spam verdict | new in 6.0 |
| `ContentTest` | Every post body is hostile: XSS payloads, link and image rules, mentions, re-render on a pipeline version bump, titles | checks.php: hostile bodies |
| `EditingTest` | Edit window, history, moderator edits, retitling, deleting own replies | checks.php: editing |
| `NotificationsTest` | Who is emailed about what, signed unsubscribe links, favourites, read positions | checks.php: subscriptions… |
| `ProTest` | Answers, reactions, reports, polls, merge/split, trust levels, digest, analytics | checks.php: Pro |
| `LiteTest` | Pro features refused on Lite, and nothing made on Pro lost | checks.php: Lite |
| `AttachmentsTest` | The upload screen (extensions, sniffed MIME type, size, count) | checks.php: attachments |
| `TemplateApiTest` | `craft.reunion` / the `reunion` global, gated to the current user, in Twig and Blade | checks.php: Twig API |
| `SecurityTest` | The Akismet key never logged; email can't be injected through names or titles; unban limits; over HTTP: 404s for private content, CSRF, stamp, honeypot, inert hostile input, forged IDs, moderation refusals, signed unsubscribe; template conventions | security.php |
| `ScreensTest` | Every front-end page and CP screen for guest, member, forum moderator and admin, on Lite and on Pro | screens.php |

Attachment *storage* needs a real volume and isn't covered here; check it against the live
harness.

## Concurrency

Reunion 5's `concurrency.php` is not ported. It ran a setup process, then eight worker processes
at once posting replies into one topic (trashing and restoring some of their own) while another
process trashed and restored the whole topic, then a verify process that checked every counter and
pointer against the posts: every reply saved, positions unique and contiguous, `lastPosition`
equal to the highest position, topic, forum and category counts and pointers equal to what the
live posts say, member counts right, and `audit()` clean. Those guarantees (row locks with
`SELECT … FOR UPDATE`, compare-and-set state changes, the second autocommit connection that reads
a replacement pointer outside the transaction's snapshot) were proven against **MySQL** in the
Craft 5 harness.

They can't be tested on in-memory SQLite: each connection to `:memory:` is its own database, there
is no `FOR UPDATE`, and SQLite serialises writers, so nothing would race. To rerun them on Craft 6:

- a shared MySQL (or Postgres) database for the test install, not the shared harness site's, with
  Reunion installed and Pro set in its project config;
- a script like 5.x's orchestrator that starts N separate PHP processes, each booting Craft 6 (an
  `artisan` command per role — setup, work, trasher, verify — is the natural shape), so every
  worker has its own connection; a forked child must not inherit the parent's socket;
- the same verify checks, plus retrying the deadlocks Craft's own search-index writes can raise
  between two concurrent restores, as 5.x did;
- removing the fixtures afterwards, since nothing is rolled back.
