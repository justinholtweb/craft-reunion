<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\db\Table as CraftTable;
use craft\helpers\Db;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\db\Expression;

/**
 * Denormalised counters and last-post pointers, kept correct under concurrent posting and deletes.
 *
 * **What counts.** A post counts toward its topic when it is `live` and not trashed. A topic counts
 * toward its forum — and toward every forum above it — when it is `live` and not trashed, and
 * brings its post count with it. A member's counts are their live, untrashed posts and topics.
 * This sentence is the whole contract, and {@see recount()} implements it from scratch to check it.
 *
 * **How it stays right.**
 *
 * - Counters change only by SQL arithmetic. Nothing reads a counter into PHP and writes it back.
 *   Decrements are `CASE WHEN col >= n THEN col - n ELSE 0 END`: `GREATEST(0, col - 1)` evaluates
 *   the subtraction first and underflows an unsigned column.
 * - Every transition is a compare-and-set first (`SET state = :new WHERE state = :old`,
 *   `SET isTrashed = 1 WHERE isTrashed = 0`), and the counters move only if that update changed a
 *   row. Two moderators approving the same post at once count it once; trashing a post and then
 *   emptying it from the trash counts it once.
 * - Everything that touches a topic's counters takes that topic's row lock first, and reads the
 *   topic's state from the locked row (a locking read sees the latest committed version, never a
 *   stale snapshot). A reply and a trash of the same topic therefore serialise, whichever starts
 *   first, and the forum totals come out right either way.
 * - Pointers only advance by compare-and-set on `(lastPostAt, lastPostId)`, so concurrent replies
 *   can commit in any order. When the post a pointer names goes away, the pointer is recomputed
 *   from source and written only `WHERE lastPostId = :removed`, so it never overwrites a newer
 *   post that landed meanwhile.
 * - Forum rows are updated in one statement per chain (`WHERE id IN (…)`), which locks them in
 *   primary-key order — overlapping chains cannot deadlock each other.
 *
 * All of this runs inside the element-save (or delete) transaction that caused it, so a counter
 * never commits without the change it describes.
 */
class Counters extends Component
{
    /** @var array<int, bool> */
    private array $_members = [];

    private ?\yii\db\Connection $_fresh = null;

    /**
     * A second connection, in autocommit, for the "what is the newest post now" reads.
     *
     * Inside the write transaction a plain SELECT reads the snapshot taken at the transaction's
     * *first* read (MySQL's REPEATABLE READ) — before the topic lock was granted — so it can
     * return a post that another transaction has since trashed, and the pointer is then written
     * to name it. Each statement on this connection sees the latest committed data instead. It
     * cannot see this transaction's own uncommitted changes, so callers exclude the post or
     * topic being removed and overlay their own topic's current row explicitly. Other
     * transactions' uncommitted changes are fixed by those transactions themselves: they take the
     * same locks after us and run the same guarded update.
     */
    private function fresh(): \yii\db\Connection
    {
        if ($this->_fresh === null) {
            $this->_fresh = clone Craft::$app->getDb();
        }

        return $this->_fresh;
    }

    // Positions
    // -------------------------------------------------------------------------

    /**
     * The next position in a topic, under the topic's row lock — held until the save commits, so
     * posts to the same topic are numbered in order and posts to other topics are not slowed down.
     */
    public function allocatePosition(int $topicId): int
    {
        Db::update(Table::TOPICS, ['lastPosition' => new Expression('[[lastPosition]] + 1')], ['id' => $topicId], [], false);

        return (int)(new Query())->select(['lastPosition'])->from(Table::TOPICS)->where(['id' => $topicId])->scalar();
    }

    // Topics
    // -------------------------------------------------------------------------

    public function topicInserted(Topic $topic): void
    {
        if ($topic->state !== Topic::STATE_LIVE) {
            return;
        }

        $this->forumDelta((int)$topic->forumId, 1, 0);
        $this->memberDelta($topic->authorId, 'topicCount', 1);
    }

    public function topicStateChanged(Topic $topic, string $old, string $new): void
    {
        $changed = Db::update(Table::TOPICS, ['state' => $new], ['id' => $topic->id, 'state' => $old], [], false);

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int)$topic->id);

        if ($row === null || (bool)$row['isTrashed']) {
            return;
        }

        $wasLive = $old === Topic::STATE_LIVE;
        $isLive = $new === Topic::STATE_LIVE;

        if ($wasLive === $isLive) {
            return;
        }

        $delta = $isLive ? 1 : -1;
        $this->applyTopicDelta((int)$topic->id, $row, $delta);
        $this->memberDelta($row['authorId'] !== null ? (int)$row['authorId'] : null, 'topicCount', $delta);
    }

    public function topicMoved(Topic $topic, int $from, int $to): void
    {
        $changed = Db::update(Table::TOPICS, ['forumId' => $to], ['id' => $topic->id, 'forumId' => $from], [], false);

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int)$topic->id);

        if ($row === null || !$this->contributes($row)) {
            return;
        }

        $forums = Plugin::getInstance()->forums;
        $oldChain = $forums->getChainIds($from);
        $newChain = $forums->getChainIds($to);
        $leaving = array_values(array_diff($oldChain, $newChain));
        $arriving = array_values(array_diff($newChain, $oldChain));
        $posts = (int)$row['postCount'];

        if ($leaving !== []) {
            Db::update(Table::FORUMS, [
                'topicCount' => $this->arith('topicCount', -1),
                'postCount' => $this->arith('postCount', -$posts),
            ], ['id' => $leaving], [], false);
            $this->recomputeForumPointers($leaving, 'lastTopicId', (int)$topic->id, (int)$topic->id);
        }

        if ($arriving !== []) {
            Db::update(Table::FORUMS, [
                'topicCount' => $this->arith('topicCount', 1),
                'postCount' => $this->arith('postCount', $posts),
            ], ['id' => $arriving], [], false);

            if ($row['lastPostId'] !== null) {
                $this->advanceForumPointers($arriving, (int)$row['lastPostId'], (int)$topic->id, (string)$row['lastPostAt']);
            }
        }
    }

    public function topicTrashed(Topic $topic): void
    {
        $changed = Db::update(Table::TOPICS, ['isTrashed' => true], ['id' => $topic->id, 'isTrashed' => false], [], false);
        $topic->isTrashed = true;

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int)$topic->id);

        if ($row === null || $row['state'] !== Topic::STATE_LIVE) {
            return;
        }

        $this->applyTopicDelta((int)$topic->id, $row, -1);
        $this->memberDelta($row['authorId'] !== null ? (int)$row['authorId'] : null, 'topicCount', -1);
    }

    public function topicRestored(Topic $topic): void
    {
        $changed = Db::update(Table::TOPICS, ['isTrashed' => false], ['id' => $topic->id, 'isTrashed' => true], [], false);
        $topic->isTrashed = false;

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int)$topic->id);

        if ($row === null || $row['state'] !== Topic::STATE_LIVE) {
            return;
        }

        $this->applyTopicDelta((int)$topic->id, $row, 1);
        $this->memberDelta($row['authorId'] !== null ? (int)$row['authorId'] : null, 'topicCount', 1);
    }

    /**
     * A topic was removed for good. Its rows are already gone, so this works from the snapshot
     * taken in `beforeDelete()`.
     *
     * @param array<string, mixed> $row
     * @param array<int|string, int|string> $authors authorId => live untrashed posts in it
     */
    public function topicHardDeleted(array $row, array $authors): void
    {
        $topicId = (int)$row['id'];

        if ($this->contributes($row)) {
            $chain = Plugin::getInstance()->forums->getChainIds((int)$row['forumId']);
            Db::update(Table::FORUMS, [
                'topicCount' => $this->arith('topicCount', -1),
                'postCount' => $this->arith('postCount', -(int)$row['postCount']),
            ], ['id' => $chain], [], false);
            $this->recomputeForumPointers($chain, 'lastTopicId', $topicId, $topicId);
        }

        if ($row['state'] === Topic::STATE_LIVE && !(bool)$row['isTrashed']) {
            $this->memberDelta($row['authorId'] !== null ? (int)$row['authorId'] : null, 'topicCount', -1);
        }

        foreach ($authors as $authorId => $count) {
            $this->memberDelta((int)$authorId, 'postCount', -(int)$count);
        }
    }

    /**
     * Recompute one topic's count and pointer from its posts, and pass the difference up the
     * forum chain. For moves of posts between topics (merge, split), where "one post arrived" is
     * not a meaningful delta.
     */
    public function resyncTopic(int $topicId): void
    {
        $row = $this->lockTopic($topicId);

        if ($row === null) {
            return;
        }

        $live = ['topicId' => $topicId, 'state' => Post::STATE_LIVE, 'isTrashed' => false];
        $count = (int)(new Query())->from(Table::POSTS)->where($live)->count();
        $last = (new Query())->select(['id', 'postedAt', 'authorId'])->from(Table::POSTS)->where($live)
            ->orderBy(['postedAt' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->one();
        $maxPosition = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $topicId])->max('position');

        Db::update(Table::TOPICS, [
            'postCount' => $count,
            'lastPosition' => new Expression('CASE WHEN [[lastPosition]] > ' . $maxPosition . ' THEN [[lastPosition]] ELSE ' . $maxPosition . ' END'),
            'lastPostId' => $last['id'] ?? null,
            'lastPostAt' => $last['postedAt'] ?? null,
            'lastPosterId' => $last['authorId'] ?? null,
        ], ['id' => $topicId], [], false);

        $diff = $count - (int)$row['postCount'];

        if ($this->contributes($row)) {
            $chain = Plugin::getInstance()->forums->getChainIds((int)$row['forumId']);

            if ($diff !== 0) {
                Db::update(Table::FORUMS, ['postCount' => $this->arith('postCount', $diff)], ['id' => $chain], [], false);
            }

            foreach ($chain as $forumId) {
                $this->recomputeForumPointer($forumId);
            }
        }
    }

    // Posts
    // -------------------------------------------------------------------------

    public function postInserted(Post $post): void
    {
        if ($post->state === Post::STATE_LIVE) {
            $this->applyPostDelta((int)$post->topicId, (int)$post->id, $post->authorId, (string)Db::prepareDateForDb($post->postedAt), 1);
        }
    }

    public function postStateChanged(Post $post, string $old, string $new): void
    {
        $changed = Db::update(Table::POSTS, ['state' => $new], ['id' => $post->id, 'state' => $old], [], false);

        if ($changed === 0) {
            return;
        }

        $wasLive = $old === Post::STATE_LIVE;
        $isLive = $new === Post::STATE_LIVE;
        $trashed = (bool)(new Query())->select(['isTrashed'])->from(Table::POSTS)->where(['id' => $post->id])->scalar();

        if ($wasLive !== $isLive && !$trashed) {
            $this->applyPostDelta((int)$post->topicId, (int)$post->id, $post->authorId, (string)Db::prepareDateForDb($post->postedAt), $isLive ? 1 : -1);
        }
    }

    public function postTrashed(Post $post): void
    {
        $changed = Db::update(Table::POSTS, ['isTrashed' => true], ['id' => $post->id, 'isTrashed' => false], [], false);
        $post->isTrashed = true;

        if ($changed > 0 && $this->postStateIs((int)$post->id, Post::STATE_LIVE)) {
            $this->applyPostDelta((int)$post->topicId, (int)$post->id, $post->authorId, (string)Db::prepareDateForDb($post->postedAt), -1);
        }
    }

    public function postRestored(Post $post): void
    {
        $changed = Db::update(Table::POSTS, ['isTrashed' => false], ['id' => $post->id, 'isTrashed' => true], [], false);
        $post->isTrashed = false;

        if ($changed > 0 && $this->postStateIs((int)$post->id, Post::STATE_LIVE)) {
            $this->applyPostDelta((int)$post->topicId, (int)$post->id, $post->authorId, (string)Db::prepareDateForDb($post->postedAt), 1);
        }
    }

    /** @param array<string, mixed> $row the post's row as it was before the delete */
    public function postHardDeleted(array $row): void
    {
        if ($row['state'] === Post::STATE_LIVE && !(bool)$row['isTrashed']) {
            $this->applyPostDelta((int)$row['topicId'], (int)$row['id'], $row['authorId'] !== null ? (int)$row['authorId'] : null, (string)$row['postedAt'], -1);
        }
    }

    private function postStateIs(int $postId, string $state): bool
    {
        return (new Query())->select(['state'])->from(Table::POSTS)->where(['id' => $postId])->scalar() === $state;
    }

    private function applyPostDelta(int $topicId, int $postId, ?int $authorId, string $postedAt, int $delta): void
    {
        $row = $this->lockTopic($topicId);

        if ($row !== null) {
            Db::update(Table::TOPICS, ['postCount' => $this->arith('postCount', $delta)], ['id' => $topicId], [], false);

            if ($delta > 0) {
                $this->advanceTopicPointer($topicId, $postId, $postedAt, $authorId);
            } elseif ((int)$row['lastPostId'] === $postId) {
                $this->recomputeTopicPointer($topicId, $postId);
            }

            if ($this->contributes($row)) {
                $chain = Plugin::getInstance()->forums->getChainIds((int)$row['forumId']);
                Db::update(Table::FORUMS, ['postCount' => $this->arith('postCount', $delta)], ['id' => $chain], [], false);

                if ($delta > 0) {
                    $this->advanceForumPointers($chain, $postId, $topicId, $postedAt);
                } else {
                    $this->recomputeForumPointers($chain, 'lastPostId', $postId, $topicId);
                }
            }
        }

        $this->memberDelta($authorId, 'postCount', $delta, $delta > 0 ? $postedAt : null);
    }

    // Shared
    // -------------------------------------------------------------------------

    /**
     * The topic's row, locked until the transaction ends.
     *
     * @return array<string, mixed>|null
     */
    private function lockTopic(int $topicId): ?array
    {
        $db = Craft::$app->getDb();
        $sql = 'SELECT [[id]], [[forumId]], [[authorId]], [[state]], [[isTrashed]], [[postCount]], [[lastPostId]], [[lastPostAt]] FROM '
            . Table::TOPICS . ' WHERE [[id]] = :id FOR UPDATE';
        $row = $db->createCommand($sql, [':id' => $topicId])->queryOne();

        return is_array($row) ? $row : null;
    }

    /** @param array<string, mixed> $row */
    private function contributes(array $row): bool
    {
        return $row['state'] === Topic::STATE_LIVE && !(bool)$row['isTrashed'];
    }

    /** @param array<string, mixed> $row the locked topic row */
    private function applyTopicDelta(int $topicId, array $row, int $delta): void
    {
        $chain = Plugin::getInstance()->forums->getChainIds((int)$row['forumId']);
        $posts = (int)$row['postCount'];

        Db::update(Table::FORUMS, [
            'topicCount' => $this->arith('topicCount', $delta),
            'postCount' => $this->arith('postCount', $delta * $posts),
        ], ['id' => $chain], [], false);

        if ($delta > 0) {
            if ($row['lastPostId'] !== null) {
                $this->advanceForumPointers($chain, (int)$row['lastPostId'], $topicId, (string)$row['lastPostAt']);
            }
        } else {
            $this->recomputeForumPointers($chain, 'lastTopicId', $topicId, $topicId);
        }
    }

    private function forumDelta(int $forumId, int $topics, int $posts): void
    {
        $chain = Plugin::getInstance()->forums->getChainIds($forumId);
        $columns = [];

        if ($topics !== 0) {
            $columns['topicCount'] = $this->arith('topicCount', $topics);
        }

        if ($posts !== 0) {
            $columns['postCount'] = $this->arith('postCount', $posts);
        }

        if ($columns !== []) {
            Db::update(Table::FORUMS, $columns, ['id' => $chain], [], false);
        }
    }

    private function arith(string $column, int $delta): Expression
    {
        $n = abs($delta);

        return $delta >= 0
            ? new Expression("[[{$column}]] + {$n}")
            : new Expression("CASE WHEN [[{$column}]] >= {$n} THEN [[{$column}]] - {$n} ELSE 0 END");
    }

    /** @return array<int|string, mixed> the "is newer than the current pointer" condition */
    private function newerThan(string $at, int $postId): array
    {
        return ['or',
            ['lastPostAt' => null],
            ['<', 'lastPostAt', $at],
            ['and', ['lastPostAt' => $at], ['<', 'lastPostId', $postId]],
        ];
    }

    private function advanceTopicPointer(int $topicId, int $postId, string $at, ?int $authorId): void
    {
        Db::update(Table::TOPICS, [
            'lastPostId' => $postId,
            'lastPostAt' => $at,
            'lastPosterId' => $authorId,
        ], ['and', ['id' => $topicId], $this->newerThan($at, $postId)], [], false);
    }

    private function recomputeTopicPointer(int $topicId, int $removedPostId): void
    {
        $last = (new Query())
            ->select(['id', 'postedAt', 'authorId'])
            ->from(Table::POSTS)
            ->where(['topicId' => $topicId, 'state' => Post::STATE_LIVE, 'isTrashed' => false])
            ->andWhere(['not', ['id' => $removedPostId]])
            ->orderBy(['postedAt' => SORT_DESC, 'id' => SORT_DESC])
            ->limit(1)
            ->one($this->fresh());

        Db::update(Table::TOPICS, [
            'lastPostId' => $last['id'] ?? null,
            'lastPostAt' => $last['postedAt'] ?? null,
            'lastPosterId' => $last['authorId'] ?? null,
        ], ['id' => $topicId, 'lastPostId' => $removedPostId], [], false);
    }

    /** @param int[] $chain */
    private function advanceForumPointers(array $chain, int $postId, int $topicId, string $at): void
    {
        Db::update(Table::FORUMS, [
            'lastPostId' => $postId,
            'lastTopicId' => $topicId,
            'lastPostAt' => $at,
        ], ['and', ['id' => $chain], $this->newerThan($at, $postId)], [], false);
    }

    /**
     * For each forum in the chain whose pointer names the thing that went away, find the newest
     * live post below it again and write it only if the pointer still names that thing.
     *
     * @param int[] $chain
     */
    private function recomputeForumPointers(array $chain, string $column, int $value, int $ownTopicId): void
    {
        $affected = (new Query())->select(['id'])->from(Table::FORUMS)->where(['id' => $chain, $column => $value])->column();

        foreach ($affected as $forumId) {
            $best = $this->newestTopicFresh((int)$forumId, $ownTopicId);

            Db::update(Table::FORUMS, [
                'lastPostId' => $best['lastPostId'] ?? null,
                'lastTopicId' => $best['id'] ?? null,
                'lastPostAt' => $best['lastPostAt'] ?? null,
            ], ['id' => (int)$forumId, $column => $value], [], false);
        }
    }

    /** Unconditional recompute, for resyncs and the recount. */
    private function recomputeForumPointer(int $forumId): void
    {
        $best = $this->newestTopicIn($forumId);

        Db::update(Table::FORUMS, [
            'lastPostId' => $best['lastPostId'] ?? null,
            'lastTopicId' => $best['id'] ?? null,
            'lastPostAt' => $best['lastPostAt'] ?? null,
        ], ['id' => $forumId], [], false);
    }

    /**
     * The newest live topic below a forum, read on the fresh connection, with this transaction's
     * own topic taken from *this* connection (the fresh one cannot see our uncommitted change).
     *
     * @return array<string, mixed>|null
     */
    private function newestTopicFresh(int $forumId, int $ownTopicId): ?array
    {
        $subtree = Plugin::getInstance()->forums->getSubtreeIds($forumId);
        $others = (new Query())
            ->select(['id', 'lastPostId', 'lastPostAt'])
            ->from(Table::TOPICS)
            ->where(['forumId' => $subtree, 'state' => Topic::STATE_LIVE, 'isTrashed' => false])
            ->andWhere(['not', ['lastPostId' => null]])
            ->andWhere(['not', ['id' => $ownTopicId]])
            ->orderBy(['lastPostAt' => SORT_DESC, 'lastPostId' => SORT_DESC])
            ->limit(1)
            ->one($this->fresh());
        $others = is_array($others) ? $others : null;

        $own = (new Query())->select(['id', 'lastPostId', 'lastPostAt', 'forumId', 'state', 'isTrashed'])->from(Table::TOPICS)->where(['id' => $ownTopicId])->one();

        if (!is_array($own) || !$this->contributes($own) || $own['lastPostId'] === null || !in_array((int)$own['forumId'], $subtree, true)) {
            return $others;
        }

        if ($others === null) {
            return $own;
        }

        $cmp = strcmp((string)$own['lastPostAt'], (string)$others['lastPostAt']);

        return $cmp > 0 || ($cmp === 0 && (int)$own['lastPostId'] > (int)$others['lastPostId']) ? $own : $others;
    }

    /** @return array<string, mixed>|null */
    private function newestTopicIn(int $forumId): ?array
    {
        $row = (new Query())
            ->select(['id', 'lastPostId', 'lastPostAt'])
            ->from(Table::TOPICS)
            ->where([
                'forumId' => Plugin::getInstance()->forums->getSubtreeIds($forumId),
                'state' => Topic::STATE_LIVE,
                'isTrashed' => false,
            ])
            ->andWhere(['not', ['lastPostId' => null]])
            ->orderBy(['lastPostAt' => SORT_DESC, 'lastPostId' => SORT_DESC])
            ->limit(1)
            ->one();

        return is_array($row) ? $row : null;
    }

    // Members
    // -------------------------------------------------------------------------

    private function memberDelta(?int $userId, string $column, int $delta, ?string $postedAt = null): void
    {
        if ($userId === null || $delta === 0) {
            return;
        }

        $update = [$column => $this->arith($column, $delta)];

        if ($postedAt !== null) {
            $update['lastPostAt'] = $postedAt;
        }

        Db::upsert(Table::MEMBERS, ['id' => $userId, $column => max(0, $delta)] + ($postedAt !== null ? ['lastPostAt' => $postedAt] : []), $update, [], true);
        $this->_members[$userId] = true;
    }

    // Repair
    // -------------------------------------------------------------------------

    /**
     * Rebuild every counter and pointer from source. bbPress's "Repair Forums".
     *
     * The safety net, not the mechanism: run it after an import, a restore or a manual database
     * edit. It also resynchronises the `isTrashed` mirrors from `elements.dateDeleted`.
     *
     * @return array<string, int> what changed, for the console and the CP
     */
    public function recount(): array
    {
        $stats = ['topics' => 0, 'forums' => 0, 'members' => 0, 'fixedTopics' => 0];

        foreach ([[Table::TOPICS, Topic::class], [Table::POSTS, Post::class]] as [$table, $type]) {
            $trashed = (new Query())->select(['id'])->from(CraftTable::ELEMENTS)->where(['type' => $type])->andWhere(['not', ['dateDeleted' => null]]);
            Db::update($table, ['isTrashed' => true], ['and', ['isTrashed' => false], ['id' => $trashed]], [], false);
            $live = (new Query())->select(['id'])->from(CraftTable::ELEMENTS)->where(['type' => $type, 'dateDeleted' => null]);
            Db::update($table, ['isTrashed' => false], ['and', ['isTrashed' => true], ['id' => $live]], [], false);
        }

        $counts = (new Query())
            ->select(['topicId', 'n' => 'COUNT(*)'])
            ->from(Table::POSTS)
            ->where(['state' => Post::STATE_LIVE, 'isTrashed' => false])
            ->groupBy(['topicId'])
            ->pairs();

        foreach ((new Query())->select(['id', 'postCount', 'lastPostId', 'lastPosition'])->from(Table::TOPICS)->batch(500) as $batch) {
            foreach ($batch as $topic) {
                $id = (int)$topic['id'];
                $last = (new Query())->select(['id', 'postedAt', 'authorId'])->from(Table::POSTS)
                    ->where(['topicId' => $id, 'state' => Post::STATE_LIVE, 'isTrashed' => false])
                    ->orderBy(['postedAt' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->one();
                $maxPosition = (int)(new Query())->from(Table::POSTS)->where(['topicId' => $id])->max('position');
                $count = (int)($counts[$id] ?? 0);

                if ($count !== (int)$topic['postCount'] || ($last['id'] ?? null) != $topic['lastPostId']) {
                    $stats['fixedTopics']++;
                }

                Db::update(Table::TOPICS, [
                    'postCount' => $count,
                    'lastPosition' => max($maxPosition, (int)$topic['lastPosition']),
                    'lastPostId' => $last['id'] ?? null,
                    'lastPostAt' => $last['postedAt'] ?? null,
                    'lastPosterId' => $last['authorId'] ?? null,
                ], ['id' => $id], [], false);
                $stats['topics']++;
            }
        }

        // Forums: direct totals, then rolled up into every ancestor.
        $direct = (new Query())
            ->select(['forumId', 'topics' => 'COUNT(*)', 'posts' => 'SUM([[postCount]])'])
            ->from(Table::TOPICS)
            ->where(['state' => Topic::STATE_LIVE, 'isTrashed' => false])
            ->groupBy(['forumId'])
            ->indexBy('forumId')
            ->all();

        $forums = Plugin::getInstance()->forums;
        $forums->reset();

        foreach ($forums->getAllForums() as $forum) {
            $topics = 0;
            $posts = 0;

            foreach ($forums->getSubtreeIds((int)$forum->id) as $id) {
                $topics += (int)($direct[$id]['topics'] ?? 0);
                $posts += (int)($direct[$id]['posts'] ?? 0);
            }

            Db::update(Table::FORUMS, ['topicCount' => $topics, 'postCount' => $posts], ['id' => $forum->id], [], false);
            $this->recomputeForumPointer((int)$forum->id);
            $stats['forums']++;
        }

        // Members.
        Db::update(Table::MEMBERS, ['postCount' => 0, 'topicCount' => 0], '', [], false);

        $posts = (new Query())->select(['authorId', 'n' => 'COUNT(*)', 'last' => 'MAX([[postedAt]])'])->from(Table::POSTS)
            ->where(['state' => Post::STATE_LIVE, 'isTrashed' => false])->andWhere(['not', ['authorId' => null]])
            ->groupBy(['authorId'])->all();
        $topics = (new Query())->select(['authorId', 'n' => 'COUNT(*)'])->from(Table::TOPICS)
            ->where(['state' => Topic::STATE_LIVE, 'isTrashed' => false])->andWhere(['not', ['authorId' => null]])
            ->groupBy(['authorId'])->pairs();

        foreach ($posts as $row) {
            Db::upsert(Table::MEMBERS, ['id' => (int)$row['authorId'], 'postCount' => (int)$row['n'], 'lastPostAt' => $row['last']], ['postCount' => (int)$row['n'], 'lastPostAt' => $row['last']]);
            $stats['members']++;
        }

        foreach ($topics as $authorId => $n) {
            Db::upsert(Table::MEMBERS, ['id' => (int)$authorId, 'topicCount' => (int)$n], ['topicCount' => (int)$n]);
        }

        $forums->reset();

        return $stats;
    }

    /**
     * Compare the live counters with what a recount would produce, without writing anything.
     * For the CP health panel and the tests.
     *
     * @return string[] one line per disagreement
     */
    public function audit(): array
    {
        $problems = [];

        $topics = (new Query())->select(['id', 'postCount', 'lastPostId'])->from(Table::TOPICS)->all();
        $counts = (new Query())->select(['topicId', 'n' => 'COUNT(*)'])->from(Table::POSTS)
            ->where(['state' => Post::STATE_LIVE, 'isTrashed' => false])->groupBy(['topicId'])->pairs();

        foreach ($topics as $topic) {
            $id = (int)$topic['id'];
            $expected = (int)($counts[$id] ?? 0);

            if ($expected !== (int)$topic['postCount']) {
                $problems[] = "topic {$id}: postCount {$topic['postCount']}, expected {$expected}";
            }

            $last = (new Query())->select(['id'])->from(Table::POSTS)
                ->where(['topicId' => $id, 'state' => Post::STATE_LIVE, 'isTrashed' => false])
                ->orderBy(['postedAt' => SORT_DESC, 'id' => SORT_DESC])->limit(1)->scalar();

            if (($last === false ? null : (int)$last) !== ($topic['lastPostId'] === null ? null : (int)$topic['lastPostId'])) {
                $problems[] = "topic {$id}: lastPostId {$topic['lastPostId']}, expected " . ($last === false ? 'null' : $last);
            }
        }

        $direct = (new Query())->select(['forumId', 'topics' => 'COUNT(*)', 'posts' => 'SUM([[postCount]])'])->from(Table::TOPICS)
            ->where(['state' => Topic::STATE_LIVE, 'isTrashed' => false])->groupBy(['forumId'])->indexBy('forumId')->all();
        $forums = Plugin::getInstance()->forums;
        $rows = (new Query())->from(Table::FORUMS)->indexBy('id')->all();

        foreach ($forums->getAllForums() as $forum) {
            $topicsN = 0;
            $postsN = 0;

            foreach ($forums->getSubtreeIds((int)$forum->id) as $id) {
                $topicsN += (int)($direct[$id]['topics'] ?? 0);
                $postsN += (int)($direct[$id]['posts'] ?? 0);
            }

            $row = $rows[$forum->id] ?? null;

            if ($row === null) {
                continue;
            }

            if ((int)$row['topicCount'] !== $topicsN || (int)$row['postCount'] !== $postsN) {
                $problems[] = "forum {$forum->handle}: {$row['topicCount']}/{$row['postCount']}, expected {$topicsN}/{$postsN}";
            }

            $best = $this->newestTopicIn((int)$forum->id);
            $expectedPointer = $best['lastPostId'] ?? null;

            if (($expectedPointer === null ? null : (int)$expectedPointer) !== ($row['lastPostId'] === null ? null : (int)$row['lastPostId'])) {
                $problems[] = "forum {$forum->handle}: lastPostId {$row['lastPostId']}, expected " . ($expectedPointer ?? 'null');
            }
        }

        $memberPosts = (new Query())->select(['authorId', 'n' => 'COUNT(*)'])->from(Table::POSTS)
            ->where(['state' => Post::STATE_LIVE, 'isTrashed' => false])->andWhere(['not', ['authorId' => null]])->groupBy(['authorId'])->pairs();

        foreach ((new Query())->select(['id', 'postCount'])->from(Table::MEMBERS)->all() as $member) {
            $expected = (int)($memberPosts[$member['id']] ?? 0);

            if ($expected !== (int)$member['postCount']) {
                $problems[] = "member {$member['id']}: postCount {$member['postCount']}, expected {$expected}";
            }
        }

        return $problems;
    }
}
