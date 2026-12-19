<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Support;

/**
 * Every table Reunion owns, in one place. Plain names: Laravel adds the connection's table prefix
 * itself, in the query builder and in `Schema`. Raw SQL needs `DB::getTablePrefix()`.
 */
final class Table
{
    public const string FORUMS = 'reunion_forums';

    public const string TOPICS = 'reunion_topics';

    public const string POSTS = 'reunion_posts';

    public const string POST_EDITS = 'reunion_post_edits';

    public const string MEMBERS = 'reunion_members';

    public const string SUBSCRIPTIONS = 'reunion_subscriptions';

    public const string FAVOURITES = 'reunion_favourites';

    public const string READS = 'reunion_reads';

    public const string BANS = 'reunion_bans';

    public const string REPORTS = 'reunion_reports';

    public const string REACTIONS = 'reunion_reactions';

    public const string POLLS = 'reunion_polls';

    public const string POLL_OPTIONS = 'reunion_poll_options';

    public const string POLL_VOTES = 'reunion_poll_votes';

    public const string ATTACHMENTS = 'reunion_attachments';
}
