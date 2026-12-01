---
title: Configuration
slug: configuration
order: 20
summary: Forums and their access rules, every setting on the settings screen, and the per-forum permissions.
---

## Forums

**Reunion → Forums.** Each forum has:

| Setting | What it does |
| --- | --- |
| Type | A **category** holds forums only; a **forum** holds topics. A forum with topics can't become a category. |
| Parent | Any forum or category. Restrictions **inherit**: a forum inside a members-only category is members-only. |
| Who can read it | Everyone, signed-in members, or **restricted** (Pro): only users with the forum's "Read" permission. |
| Who can start topics | Any member who can read it, moderators only (announcements: members can still reply), or permitted groups (Pro). |
| Closed | Read-only for members. Moderators can still post. |
| Questions and answers | (Pro) The topic author can mark one reply as the accepted answer. |
| Visible | A hidden forum is seen by its moderators only. |

Forums are project config, so they deploy with the rest of your schema. Their topic and post
counts are content and aren't in the YAML. A forum can only be deleted once it's empty: a deploy
must never take production's conversations with it.

## Permissions

Reunion's permissions sit under **Settings → Users → User groups → Reunion**:

- **Moderate every forum**: bbPress's global moderator. Can pin topics everywhere, lift any ban
  and set trust levels.
- **Manage forums**, **Manage members and bans**, **View forum analytics**.
- For each forum:
  - **Moderate “Forum”**. Moderating a category moderates everything in it.
  - **Read “Forum” when it is restricted**, with **Post in “Forum” when posting is restricted**
    nested under it (Pro).

Moderators also need **Access Reunion** to use the control panel screens.

## Settings

**Reunion → Settings** (admins, where admin changes are allowed).

- **Front end**: the forum URL, and topics and posts per page.
- **Posting**: the edit window (default 60 minutes; moderators can always edit), whether authors
  may delete their own replies, whether images are allowed (https only), and length limits.
- **Moderation and spam**:
  - Hold posts for review: never, a member's first post, or every post.
  - Seconds between posts, and topics and posts per hour. Moderators are exempt.
  - The new-member threshold and link cap, blocked words (hold or spam), the honeypot field name
    and the minimum seconds to fill a form.
  - An Akismet key (an environment variable is best).
- **Notifications**: on or off, following your own topics automatically, following topics you
  reply to, mention emails, moderator emails for held posts, sending from the queue, and the
  unread window.
- **Pro**:
  - Which reactions to offer, and how many reports hide a post.
  - Trust level thresholds.
  - The attachment volume, file types, size and count.
  - The weekly digest day.

### Trust levels (Pro)

| Level | Earned by | Effect |
| --- | --- | --- |
| 0 New | Joining | Posts are held for review; the link cap applies |
| 1 Member | `trust1Posts` live posts and `trust1Days` days | The link cap still applies |
| 2 Regular | `trust2Posts` and `trust2Days`, with no upheld reports | Skips first-post review and the link cap |
| 3 Leader | `trust3Posts` and `trust3Days` | Reports never auto-hide their posts |

A global moderator can set a member's level by hand on **Reunion → Members**. A level set that
way stays put until it's reset to **Auto**.
