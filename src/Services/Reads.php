<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * Unread tracking: one row per member per topic they opened, holding the highest position read.
 *
 * Written with an upsert that only moves forward, so two tabs reading different pages cannot wind
 * it back. Past `unreadDays` everything counts as read whatever the table says, which is what lets
 * {@see prune()} keep the table bounded — phpBB's trick.
 */
class Reads
{
    public function markRead(User $user, Topic $topic, int $position): void
    {
        if ($position <= 0) {
            return;
        }

        $now = Query::prepareDateForDb(new DateTime);
        // Table-qualified: Postgres reads a bare column in ON CONFLICT DO UPDATE as ambiguous
        // between the existing row and `excluded`.
        $current = DB::connection()->getQueryGrammar()->wrap(Table::READS.'.lastReadPosition');

        DB::table(Table::READS)->upsert([[
            'userId' => $user->id,
            'topicId' => $topic->id,
            'lastReadPosition' => $position,
            'dateRead' => $now,
        ]], ['userId', 'topicId'], [
            'lastReadPosition' => DB::raw("CASE WHEN {$current} > {$position} THEN {$current} ELSE {$position} END"),
            'dateRead' => $now,
        ]);
    }

    /**
     * Highest read position per topic, for a page of topics.
     *
     * @param  array<Topic>  $topics
     * @return array<int, int>
     */
    public function positions(?User $user, array $topics): array
    {
        if ($user === null || $topics === []) {
            return [];
        }

        $ids = array_map(static fn (Topic $t) => (int) $t->id, $topics);

        return array_map('intval', DB::table(Table::READS)
            ->where('userId', $user->id)
            ->whereIn('topicId', $ids)
            ->pluck('lastReadPosition', 'topicId')
            ->all());
    }

    /**
     * Whether a topic has posts this member has not seen.
     *
     * @param  array<int, int>  $positions  from {@see positions()}
     */
    public function isUnread(?User $user, Topic $topic, array $positions): bool
    {
        if ($user === null || $topic->lastPostAt === null) {
            return false;
        }

        $horizon = new DateTime()->modify('-'.Reunion::getInstance()->getSettings()->unreadDays.' days');

        if ($topic->lastPostAt < $horizon || $topic->lastPosterId === (int) $user->id) {
            return false;
        }

        return $topic->lastPosition > ($positions[(int) $topic->id] ?? 0);
    }

    public function lastReadPosition(?User $user, Topic $topic): int
    {
        if ($user === null) {
            return 0;
        }

        return (int) DB::table(Table::READS)->where('userId', $user->id)->where('topicId', $topic->id)->value('lastReadPosition');
    }

    public function prune(): int
    {
        $days = Reunion::getInstance()->getSettings()->unreadDays;

        return DB::table(Table::READS)
            ->where('dateRead', '<', Query::prepareDateForDb(new DateTime()->modify('-'.$days.' days')))
            ->delete();
    }
}
