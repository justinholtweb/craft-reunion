# Upgrading Reunion from Craft 5 to Craft 6

Reunion 6 is a native Craft 6 plugin. It runs on Laravel and has no dependency on the Yii 2
adapter. Your forums, topics, posts, members, bans, subscriptions and settings carry over
unchanged, and so do the front-end URLs. What changes is the PHP around them: namespaces, events,
console commands, and the Markdown and HTML libraries.

> **Beta.** Reunion 6 is in beta, like Craft 6 itself. Test the upgrade on a copy of your site
> before relying on it in production. Reunion 5 remains the stable release for Craft 5.

| | Reunion 5.x | Reunion 6.x |
| --- | --- | --- |
| Status | Stable | Beta |
| Craft CMS | 5.3+ | 6.0+ |
| PHP | 8.2+ | 8.5+ |
| Commands | `php craft reunion/maintenance/recount` | `php artisan reunion:maintenance:recount` (old names still work) |
| Settings screen | **Reunion → Settings** | **Settings → Plugins → Reunion** |
| Shipped templates | `src/templates/_site/` | `resources/site/` |

## Before you start

1. **Update to Reunion 5.0.0** or later while the site is still on Craft 5, and run its
   migrations. Reunion 6 won't install over anything older.

   ```bash
   composer require justinholtweb/craft-reunion:^5.0
   php craft up
   ```

2. **Find your extensions.** If a plugin or module listens for Reunion's events, it needs the
   changes under [Custom code](#custom-code).

3. **Note the Memberz and Pigeon integrations.** They come back once those plugins have Craft 6
   versions. Until then profiles use Craft's photo or initials, and there's no "Send a private
   message" button.

## Upgrade

Follow Craft's [Craft 6 upgrade guide](https://craftcms.com/docs/6.x/upgrade.html), requiring
Reunion 6 in the same step:

```bash
composer require "craftcms/cms:^6.0@beta" "justinholtweb/craft-reunion:^6.0@beta" -W
php artisan craft:up
```

The upgrade migration renames Reunion's element classes wherever Craft stores them (every topic
and post, and your element index settings). Then check the counters once:

```bash
php artisan reunion:maintenance:audit
```

It should report nothing. If it does, `php artisan reunion:maintenance:recount` rebuilds every
count from the posts.

Drop the `@beta` flags once Craft 6 and Reunion 6 have stable releases.

## What carries over

- Forums (project config), their permissions and their moderators.
- Every topic and post, with its position, state, edit history, reactions, reports, polls and
  attachments.
- Members' counts, trust levels, signatures, digest preferences, subscriptions, favourites and
  read positions. Bans, including who placed them.
- Settings, at the same keys.
- Front-end URLs: `/forums`, `/forums/f/<slug>`, `/forums/t/<id>/<slug>` and the rest.
- Template overrides in `templates/reunion/`, and the `craft.reunion` API with the same methods.
- Posting forms that post to `actions/reunion/post/*`.

## What changes

### Post bodies are re-rendered

Reunion 6 renders Markdown with league/commonmark and sanitizes it with Symfony's HTML sanitizer,
the libraries Craft 6 ships, instead of cebe/markdown and HTMLPurifier. Stored posts re-render
from their Markdown the first time they're shown. Two differences show:

- HTML typed into a post is shown as text. Reunion 5 kept the tags its allowlist allowed.
- Markdown tables show as the text the member typed.

To re-render every post at once rather than as they're viewed:

```bash
php artisan reunion:resave:posts
```

### Edits are checked

A member's edit now goes through the spam checks (blocked words, the new-member link cap,
Akismet and your listeners). An edit that fails them is held, and so is its topic when it's the
opening post. Reunion 5 saved edits unchecked.

### Signed links use the app key

Unsubscribe links and form stamps are signed with Laravel's `APP_KEY`, since Craft 6 has no
security key of its own. Unsubscribe links in emails sent before the upgrade stop working unless
`APP_KEY` holds the old Craft 5 security key. Members can still unsubscribe from their profile.

### Digests run on Laravel's scheduler

Drop the `reunion/digest/send` cron line and run Laravel's scheduler instead
(`* * * * * php artisan schedule:run`). Reunion registers the digest there, hourly.

## Custom code

| Reunion 5 | Reunion 6 |
| --- | --- |
| `justinholtweb\reunion\…` | `JustinHoltWeb\Reunion\…` |
| `justinholtweb\reunion\Plugin` | `JustinHoltWeb\Reunion\Reunion` (`Reunion::getInstance()->forums` etc. still work) |
| `Event::on(Spam::class, Spam::EVENT_CHECK_SPAM, …)` with `CheckSpamEvent` | `Event::listen(CheckingSpam::class, …)`, same properties |
| `Event::on(Posting::class, Posting::EVENT_AFTER_POST, …)` with `PostEvent` | `Event::listen(Posted::class, …)`: `topic`, `post`, `isNewTopic` |
| `Topic::find()` / `Post::find()` | Same params, same `visibleTo()` gate |
| `post.getBody()` returns Twig `Markup` | Returns `Illuminate\Support\HtmlString`, which prints unescaped in Twig and Blade |

On Craft 6 the template API is also a `reunion` global, so Blade templates can use it:
`$reunion->latestTopics(5)`. Any shipped template can be overridden in Blade as well, at
`templates/reunion/<name>.blade.php`.
