---
title: Templates and the Twig API
slug: usage
order: 30
summary: The shipped front end and how to override one template at a time, the craft.reunion API, element queries, events and console commands.
---

## The shipped front end

| URL | Page |
| --- | --- |
| `/forums` | Forum index |
| `/forums/f/<slug>` | A forum: sub-forums, stickies, topics |
| `/forums/t/<id>/<slug>` | A topic. `?page=`, `?unread=1` (jump to the first unread post), `?quote=<postId>` |
| `/forums/post/<id>` | A permalink that redirects to whichever page the post is on today |
| `/forums/u/<username>` | A profile, with the member's own settings |
| `/forums/new?forum=<slug>`, `/forums/edit/<postId>` | Writing |
| `/forums/search?q=` | Search |

The single-letter prefixes mean no forum slug can ever collide with a topic or profile URL.

### Overriding templates

Copy any file from `vendor/justinholtweb/craft-reunion/src/templates/_site/` to
`templates/reunion/` and edit it there. Your copy wins and the rest keep working. Partials
(`_post`, `_topic-row`, `_forum-row`, `_composer`, `_pagination`, …) render through
`craft.reunion.render()`, so they can be overridden one at a time too.

To put the forums inside your own layout, override only `_layout.twig`:

```twig
{% extends '_layout' %}
{% block content %}{{ content }}{% endblock %}
```

Call `{% do craft.reunion.registerAssets() %}` if you want the default stylesheet. It's styled
with custom properties on `.reunion` (`--r-accent`, `--r-bg`, `--r-border` …), so most rebrands
only need a few of those overridden.

**One rule when you edit `_post.twig`:** print `post.body` (purified) and nothing else a member
wrote with `|raw`.

## craft.reunion

Every query it returns is already filtered to what the current visitor may see, **in SQL**.

```twig
{% for topic in craft.reunion.topics({ forum: 'general', limit: 5 }).forumOrder().all() %}
    <a href="{{ topic.url }}">{{ topic.title }}</a> ({{ topic.replyCount }} replies)
{% endfor %}

{% set latest = craft.reunion.latestTopics(5) %}
{% set mine = craft.reunion.posts({ authorId: currentUser.id, limit: 10 }).all() %}
```

| Method | Returns |
| --- | --- |
| `forums()`, `allForums()`, `forum(handleOrSlug)` | Forums the visitor can see |
| `topics(criteria)`, `posts(criteria)` | Gated element queries |
| `latestTopics(limit)` | The most recently active live topics |
| `member(user)` | Counts, trust level, signature, digest preference, whether banned |
| `canStartTopic(forum)`, `canReply(topic)`, `canEdit(post)`, `canDelete(post)`, `canModerate(forum)`, `isModerator()`, `isBanned()` | Access answers |
| `isSubscribed(topicOrForum)`, `isFavourite(topic)` | |
| `formFields()` | The signed stamp and the honeypot. **Every posting form needs this.** |
| `render(name, vars)` | A shipped (or overridden) template |
| `avatar(user, size)`, `profileUrl(user)`, `url(path, params)` | |
| `reactionSet()`, `reportReasons()`, `trustLabel(level)`, `allows(feature)`, `isPro()`, `settings` | |

### Element queries

`Topic::find()` supports `forum` (handle, ID or model), `forumId`, `authorId`, `stickiness`,
`isClosed`, `solved`, `unanswered`, `postedAfter`, `activeAfter`, `visibleTo(user)` and
`forumOrder()`. `Post::find()` supports `topic`, `topicId`, `authorId`, `position`, `forumId`,
`postedAfter`, `visibleTo(user)` and `threadOrder()`. Statuses are `live`, `pending` and `spam`.

Element queries made directly, rather than through `craft.reunion`, aren't gated. Use
`.visibleTo(currentUser)` on any public page.

## Posting from your own forms

Post to `reunion/post/start-topic` (`forumId`, `title`, `body`, optional `poll[...]` and
`attachments[]`) or `reunion/post/reply` (`topicId`, `body`) with `csrfInput()` and
`craft.reunion.formFields()`. Everything else the request contains is ignored. The author,
state and position are never read from the request.

## Events

- `Spam::EVENT_CHECK_SPAM` (`CheckSpamEvent`): set `state` to `pending` or `spam` to hold or
  reject a post. A handler can only make the verdict stricter.
- `Posting::EVENT_AFTER_POST` (`PostEvent`): `topic`, `post`, `isNewTopic`, after the save.

## Console

```sh
php craft reunion/maintenance/audit     # compare every counter with the posts; exit 65 on disagreement
php craft reunion/maintenance/recount   # rebuild every counter and pointer from source
php craft reunion/digest/send           # Pro digests (hourly from cron)
php craft resave/reunion-posts          # re-render and re-purify every post body
```
