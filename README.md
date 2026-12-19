<p align="center"><img src="resources/icon.svg" width="96" alt="Reunion"></p>

<h1 align="center">Reunion</h1>

<p align="center">A discussion forum for Craft CMS 5 and 6. The Craft answer to bbPress.</p>

---

Craft has never had a maintained forum. The usual options are an iframe to a hosted forum, an SSO
bridge to a second application, or a Topics section and a Replies section held together with Twig.
That last one falls over on exactly what makes a forum work: counts that stay right, last-post
pointers, unread state, per-forum permissions, rate limits and safe user HTML.

Reunion is a forum built from Craft's own parts:

- **Topics and posts are elements.** Element queries in Twig, Craft search, the trash, CP indexes
  with bulk actions, and `canView()`/`canSave()` all come from Craft.
- **Members are Craft users** and **access is Craft user groups and permissions**. There are
  per-forum moderators and, on Pro, forums restricted to the groups you choose.
- **Forums are project config**, so your forum structure deploys like sections do.
- **Every post body is hostile.** Members write Markdown. An HTML sanitizer then applies an
  allowlist, and the sanitized result is the only member content ever printed raw.
- **Counters stay right under load.** Topic, forum and member counts and last-post pointers are
  kept by SQL arithmetic and compare-and-set under a per-topic row lock. A test suite posts and
  trashes from eight processes at once and checks the counts.

## Requirements

| | Reunion 5 | Reunion 6 (beta) |
| --- | --- | --- |
| Craft CMS | 5.3 or later | 6.0 or later |
| PHP | 8.2 or later | 8.5 or later |

Nothing else.

## Installation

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

Visit `/forums`. One category and one forum are created for you.

## Lite and Pro

**Lite is a complete forum**, with nothing capped. It includes categories, sub-forums, stickies,
closing, moving, favourites, subscriptions, mentions, unread tracking, profiles, per-forum
moderators, approval queues, bans, Akismet and the rest of the spam defences.

**Pro** adds group-restricted forums, member reports and a moderation queue, trust levels,
reactions, accepted answers, polls, attachments, subscription digests, merge and split, and
analytics. Nothing is deleted on a downgrade.

## Documentation

See [`docs/`](docs): installation, configuration, templating and the template API, moderation and
permissions, and the FAQ. Moving a site from Craft 5 to Craft 6? See [UPGRADING.md](UPGRADING.md).

## Troubleshooting

- **`/forums` is a 404.** Check **Reunion → Settings**: an empty forum path switches the shipped
  pages off. On Craft 6, if you cache routes (`php artisan route:cache`), rebuild the cache after
  changing the path.
- **Counts look wrong after an import or a manual database edit.** Run the audit, then the
  recount (see [Console](docs/usage.md#console)).
- **A member's post disappeared.** It was probably held for review. It's in **Reunion → Posts →
  Awaiting review**.

## License

Reunion is licensed under the Craft License. See [LICENSE.md](LICENSE.md).
