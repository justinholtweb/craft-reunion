<?php

declare(strict_types=1);

namespace justinholtweb\reunion\records;

/**
 * Every table Reunion owns, in one place.
 */
abstract class Table
{
    public const FORUMS = '{{%reunion_forums}}';
    public const TOPICS = '{{%reunion_topics}}';
    public const POSTS = '{{%reunion_posts}}';
    public const POST_EDITS = '{{%reunion_post_edits}}';
    public const MEMBERS = '{{%reunion_members}}';
    public const SUBSCRIPTIONS = '{{%reunion_subscriptions}}';
    public const FAVOURITES = '{{%reunion_favourites}}';
    public const READS = '{{%reunion_reads}}';
    public const BANS = '{{%reunion_bans}}';
    public const REPORTS = '{{%reunion_reports}}';
    public const REACTIONS = '{{%reunion_reactions}}';
    public const POLLS = '{{%reunion_polls}}';
    public const POLL_OPTIONS = '{{%reunion_poll_options}}';
    public const POLL_VOTES = '{{%reunion_poll_votes}}';
    public const ATTACHMENTS = '{{%reunion_attachments}}';
}
