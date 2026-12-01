<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use DateTime;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\db\Expression;

/**
 * Unread tracking: one row per member per topic they opened, holding the highest position read.
 *
 * Written with an upsert that only moves forward (`GREATEST`), so two tabs reading different
 * pages cannot wind it back. Past `unreadDays` everything counts as read whatever the table says,
 * which is what lets {@see prune()} keep the table bounded — phpBB's trick.
 */
class Reads extends Component
{
    public function markRead(User $user, Topic $topic, int $position): void
    {
        if ($position <= 0) {
            return;
        }

        Db::upsert(Table::READS, [
            'userId' => $user->id,
            'topicId' => $topic->id,
            'lastReadPosition' => $position,
            'dateRead' => Db::prepareDateForDb(new DateTime()),
        ], [
            'lastReadPosition' => new Expression('CASE WHEN [[lastReadPosition]] > ' . $position . ' THEN [[lastReadPosition]] ELSE ' . $position . ' END'),
            'dateRead' => Db::prepareDateForDb(new DateTime()),
        ], [], false);
    }

    /**
     * Highest read position per topic, for a page of topics.
     *
     * @param Topic[] $topics
     * @return array<int, int>
     */
    public function positions(?User $user, array $topics): array
    {
        if ($user === null || $topics === []) {
            return [];
        }

        $ids = array_map(static fn(Topic $t) => (int)$t->id, $topics);

        return array_map('intval', (new Query())
            ->select(['lastReadPosition', 'topicId'])
            ->from(Table::READS)
            ->where(['userId' => $user->id, 'topicId' => $ids])
            ->indexBy('topicId')
            ->column());
    }

    /**
     * Whether a topic has posts this member has not seen.
     *
     * @param array<int, int> $positions from {@see positions()}
     */
    public function isUnread(?User $user, Topic $topic, array $positions): bool
    {
        if ($user === null || $topic->lastPostAt === null) {
            return false;
        }

        $horizon = (new DateTime())->modify('-' . Plugin::getInstance()->getSettings()->unreadDays . ' days');

        if ($topic->lastPostAt < $horizon || $topic->lastPosterId === (int)$user->id) {
            return false;
        }

        return $topic->lastPosition > ($positions[(int)$topic->id] ?? 0);
    }

    public function lastReadPosition(?User $user, Topic $topic): int
    {
        if ($user === null) {
            return 0;
        }

        return (int)(new Query())->select(['lastReadPosition'])->from(Table::READS)->where(['userId' => $user->id, 'topicId' => $topic->id])->scalar();
    }

    public function prune(): int
    {
        $days = Plugin::getInstance()->getSettings()->unreadDays;

        return Db::delete(Table::READS, ['<', 'dateRead', Db::prepareDateForDb((new DateTime())->modify('-' . $days . ' days'))]);
    }
}
