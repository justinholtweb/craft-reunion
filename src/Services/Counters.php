<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Support\Query;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Contracts\Database\Query\Expression;
use Illuminate\Database\ConnectionInterface;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;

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
 *   primary-key order — overlapping chains can't deadlock each other.
 *
 * All of this runs inside the element-save (or delete) transaction that caused it, so a counter
 * never commits without the change it describes.
 *
 * Laravel's `lockForUpdate()` is `FOR UPDATE` on MySQL and Postgres. SQLite has no row locks, and
 * needs none: it allows one writer at a time for the whole database.
 */
class Counters
{
    private ?ConnectionInterface $fresh = null;

    /**
     * A second connection, in autocommit, for the "what is the newest post now" reads.
     *
     * Inside the write transaction a plain SELECT reads the snapshot taken at the transaction's
     * *first* read (MySQL's REPEATABLE READ) — before the topic lock was granted — so it can
     * return a post that another transaction has since trashed, and the pointer is then written
     * to name it. Each statement on this connection sees the latest committed data instead. It
     * can't see this transaction's own uncommitted changes, so callers exclude the post or topic
     * being removed and overlay their own topic's current row explicitly. Other transactions'
     * uncommitted changes are fixed by those transactions themselves: they take the same locks
     * after us and run the same guarded update.
     *
     * On SQLite there is nothing to read around (one writer, serialisable), and a second
     * connection to `:memory:` would be a different, empty database — so it's the same connection.
     */
    private function fresh(): ConnectionInterface
    {
        if ($this->fresh !== null) {
            return $this->fresh;
        }

        $default = DB::connection();

        if ($default->getDriverName() === 'sqlite') {
            return $default;
        }

        $name = $default->getName().'__reunion_fresh';

        if (config("database.connections.$name") === null) {
            config(["database.connections.$name" => config('database.connections.'.$default->getName())]);
        }

        return $this->fresh = DB::connection($name);
    }

    // Positions
    // -------------------------------------------------------------------------

    /**
     * The next position in a topic, under the topic's row lock — held until the save commits, so
     * posts to the same topic are numbered in order and posts to other topics aren't slowed down.
     */
    public function allocatePosition(int $topicId): int
    {
        DB::table(Table::TOPICS)->where('id', $topicId)->increment('lastPosition');

        return (int) DB::table(Table::TOPICS)->where('id', $topicId)->value('lastPosition');
    }

    // Topics
    // -------------------------------------------------------------------------

    public function topicInserted(Topic $topic): void
    {
        if ($topic->state !== Topic::STATE_LIVE) {
            return;
        }

        $this->forumDelta((int) $topic->forumId, 1, 0);
        $this->memberDelta($topic->authorId, 'topicCount', 1);
    }

    public function topicStateChanged(Topic $topic, string $old, string $new): void
    {
        $changed = DB::table(Table::TOPICS)->where('id', $topic->id)->where('state', $old)->update(['state' => $new]);

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int) $topic->id);

        if ($row === null || (bool) $row['isTrashed']) {
            return;
        }

        $wasLive = $old === Topic::STATE_LIVE;
        $isLive = $new === Topic::STATE_LIVE;

        if ($wasLive === $isLive) {
            return;
        }

        $delta = $isLive ? 1 : -1;
        $this->applyTopicDelta((int) $topic->id, $row, $delta);
        $this->memberDelta($row['authorId'] !== null ? (int) $row['authorId'] : null, 'topicCount', $delta);
    }

    public function topicMoved(Topic $topic, int $from, int $to): void
    {
        $changed = DB::table(Table::TOPICS)->where('id', $topic->id)->where('forumId', $from)->update(['forumId' => $to]);

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int) $topic->id);

        if ($row === null || ! $this->contributes($row)) {
            return;
        }

        $forums = Reunion::getInstance()->forums;
        $oldChain = $forums->getChainIds($from);
        $newChain = $forums->getChainIds($to);
        $leaving = array_values(array_diff($oldChain, $newChain));
        $arriving = array_values(array_diff($newChain, $oldChain));
        $posts = (int) $row['postCount'];

        if ($leaving !== []) {
            DB::table(Table::FORUMS)->whereIn('id', $leaving)->update([
                'topicCount' => $this->arith('topicCount', -1),
                'postCount' => $this->arith('postCount', -$posts),
            ]);
            $this->recomputeForumPointers($leaving, 'lastTopicId', (int) $topic->id, (int) $topic->id);
        }

        if ($arriving !== []) {
            DB::table(Table::FORUMS)->whereIn('id', $arriving)->update([
                'topicCount' => $this->arith('topicCount', 1),
                'postCount' => $this->arith('postCount', $posts),
            ]);

            if ($row['lastPostId'] !== null) {
                $this->advanceForumPointers($arriving, (int) $row['lastPostId'], (int) $topic->id, (string) $row['lastPostAt']);
            }
        }
    }

    public function topicTrashed(Topic $topic): void
    {
        $changed = DB::table(Table::TOPICS)->where('id', $topic->id)->where('isTrashed', false)->update(['isTrashed' => true]);
        $topic->isTrashed = true;

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int) $topic->id);

        if ($row === null || $row['state'] !== Topic::STATE_LIVE) {
            return;
        }

        $this->applyTopicDelta((int) $topic->id, $row, -1);
        $this->memberDelta($row['authorId'] !== null ? (int) $row['authorId'] : null, 'topicCount', -1);
    }

    public function topicRestored(Topic $topic): void
    {
        $changed = DB::table(Table::TOPICS)->where('id', $topic->id)->where('isTrashed', true)->update(['isTrashed' => false]);
        $topic->isTrashed = false;

        if ($changed === 0) {
            return;
        }

        $row = $this->lockTopic((int) $topic->id);

        if ($row === null || $row['state'] !== Topic::STATE_LIVE) {
            return;
        }

        $this->applyTopicDelta((int) $topic->id, $row, 1);
        $this->memberDelta($row['authorId'] !== null ? (int) $row['authorId'] : null, 'topicCount', 1);
    }

    /**
     * A topic was removed for good. Its rows are already gone, so this works from the snapshot
     * taken in `beforeDelete()`.
     *
     * @param  array<string, mixed>  $row
     * @param  array<int|string, int|string>  $authors  authorId => live untrashed posts in it
     */
    public function topicHardDeleted(array $row, array $authors): void
    {
        $topicId = (int) $row['id'];

        if ($this->contributes($row)) {
            $chain = Reunion::getInstance()->forums->getChainIds((int) $row['forumId']);
            DB::table(Table::FORUMS)->whereIn('id', $chain)->update([
                'topicCount' => $this->arith('topicCount', -1),
                'postCount' => $this->arith('postCount', -(int) $row['postCount']),
            ]);
            $this->recomputeForumPointers($chain, 'lastTopicId', $topicId, $topicId);
        }

        if ($row['state'] === Topic::STATE_LIVE && ! (bool) $row['isTrashed']) {
            $this->memberDelta($row['authorId'] !== null ? (int) $row['authorId'] : null, 'topicCount', -1);
        }

        foreach ($authors as $authorId => $count) {
            $this->memberDelta((int) $authorId, 'postCount', -(int) $count);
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

        $count = $this->livePosts($topicId)->count();
        $last = $this->livePosts($topicId)->orderByDesc('postedAt')->orderByDesc('id')->first(['id', 'postedAt', 'authorId']);
        $maxPosition = (int) DB::table(Table::POSTS)->where('topicId', $topicId)->max('position');
        $lastPosition = $this->wrap('lastPosition');

        DB::table(Table::TOPICS)->where('id', $topicId)->update([
            'postCount' => $count,
            'lastPosition' => DB::raw("CASE WHEN {$lastPosition} > {$maxPosition} THEN {$lastPosition} ELSE {$maxPosition} END"),
            'lastPostId' => $last->id ?? null,
            'lastPostAt' => $last->postedAt ?? null,
            'lastPosterId' => $last->authorId ?? null,
        ]);

        $diff = $count - (int) $row['postCount'];

        if ($this->contributes($row)) {
            $chain = Reunion::getInstance()->forums->getChainIds((int) $row['forumId']);

            if ($diff !== 0) {
                DB::table(Table::FORUMS)->whereIn('id', $chain)->update(['postCount' => $this->arith('postCount', $diff)]);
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
            $this->applyPostDelta((int) $post->topicId, (int) $post->id, $post->authorId, $this->dbDate($post->postedAt), 1);
        }
    }

    public function postStateChanged(Post $post, string $old, string $new): void
    {
        $changed = DB::table(Table::POSTS)->where('id', $post->id)->where('state', $old)->update(['state' => $new]);

        if ($changed === 0) {
            return;
        }

        $wasLive = $old === Post::STATE_LIVE;
        $isLive = $new === Post::STATE_LIVE;
        $trashed = (bool) DB::table(Table::POSTS)->where('id', $post->id)->value('isTrashed');

        if ($wasLive !== $isLive && ! $trashed) {
            $this->applyPostDelta((int) $post->topicId, (int) $post->id, $post->authorId, $this->dbDate($post->postedAt), $isLive ? 1 : -1);
        }
    }

    public function postTrashed(Post $post): void
    {
        $changed = DB::table(Table::POSTS)->where('id', $post->id)->where('isTrashed', false)->update(['isTrashed' => true]);
        $post->isTrashed = true;

        if ($changed > 0 && $this->postStateIs((int) $post->id, Post::STATE_LIVE)) {
            $this->applyPostDelta((int) $post->topicId, (int) $post->id, $post->authorId, $this->dbDate($post->postedAt), -1);
        }
    }

    public function postRestored(Post $post): void
    {
        $changed = DB::table(Table::POSTS)->where('id', $post->id)->where('isTrashed', true)->update(['isTrashed' => false]);
        $post->isTrashed = false;

        if ($changed > 0 && $this->postStateIs((int) $post->id, Post::STATE_LIVE)) {
            $this->applyPostDelta((int) $post->topicId, (int) $post->id, $post->authorId, $this->dbDate($post->postedAt), 1);
        }
    }

    /** @param array<string, mixed> $row the post's row as it was before the delete */
    public function postHardDeleted(array $row): void
    {
        if ($row['state'] === Post::STATE_LIVE && ! (bool) $row['isTrashed']) {
            $this->applyPostDelta((int) $row['topicId'], (int) $row['id'], $row['authorId'] !== null ? (int) $row['authorId'] : null, (string) $row['postedAt'], -1);
        }
    }

    private function postStateIs(int $postId, string $state): bool
    {
        return DB::table(Table::POSTS)->where('id', $postId)->value('state') === $state;
    }

    private function applyPostDelta(int $topicId, int $postId, ?int $authorId, string $postedAt, int $delta): void
    {
        $row = $this->lockTopic($topicId);

        if ($row !== null) {
            DB::table(Table::TOPICS)->where('id', $topicId)->update(['postCount' => $this->arith('postCount', $delta)]);

            if ($delta > 0) {
                $this->advanceTopicPointer($topicId, $postId, $postedAt, $authorId);
            } elseif ((int) $row['lastPostId'] === $postId) {
                $this->recomputeTopicPointer($topicId, $postId);
            }

            if ($this->contributes($row)) {
                $chain = Reunion::getInstance()->forums->getChainIds((int) $row['forumId']);
                DB::table(Table::FORUMS)->whereIn('id', $chain)->update(['postCount' => $this->arith('postCount', $delta)]);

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
        $row = DB::table(Table::TOPICS)
            ->where('id', $topicId)
            ->lockForUpdate()
            ->first(['id', 'forumId', 'authorId', 'state', 'isTrashed', 'postCount', 'lastPostId', 'lastPostAt']);

        return $row === null ? null : (array) $row;
    }

    /** @param array<string, mixed> $row */
    private function contributes(array $row): bool
    {
        return $row['state'] === Topic::STATE_LIVE && ! (bool) $row['isTrashed'];
    }

    private function livePosts(int $topicId): Builder
    {
        return DB::table(Table::POSTS)->where('topicId', $topicId)->where('state', Post::STATE_LIVE)->where('isTrashed', false);
    }

    /** @param array<string, mixed> $row the locked topic row */
    private function applyTopicDelta(int $topicId, array $row, int $delta): void
    {
        $chain = Reunion::getInstance()->forums->getChainIds((int) $row['forumId']);
        $posts = (int) $row['postCount'];

        DB::table(Table::FORUMS)->whereIn('id', $chain)->update([
            'topicCount' => $this->arith('topicCount', $delta),
            'postCount' => $this->arith('postCount', $delta * $posts),
        ]);

        if ($delta > 0) {
            if ($row['lastPostId'] !== null) {
                $this->advanceForumPointers($chain, (int) $row['lastPostId'], $topicId, (string) $row['lastPostAt']);
            }
        } else {
            $this->recomputeForumPointers($chain, 'lastTopicId', $topicId, $topicId);
        }
    }

    private function forumDelta(int $forumId, int $topics, int $posts): void
    {
        $chain = Reunion::getInstance()->forums->getChainIds($forumId);
        $columns = [];

        if ($topics !== 0) {
            $columns['topicCount'] = $this->arith('topicCount', $topics);
        }

        if ($posts !== 0) {
            $columns['postCount'] = $this->arith('postCount', $posts);
        }

        if ($columns !== []) {
            DB::table(Table::FORUMS)->whereIn('id', $chain)->update($columns);
        }
    }

    private function wrap(string $column): string
    {
        return DB::connection()->getQueryGrammar()->wrap($column);
    }

    private function arith(string $column, int $delta): Expression
    {
        $n = abs($delta);
        $col = $this->wrap($column);

        return $delta >= 0
            ? DB::raw("{$col} + {$n}")
            : DB::raw("CASE WHEN {$col} >= {$n} THEN {$col} - {$n} ELSE 0 END");
    }

    private function dbDate(?\DateTimeInterface $date): string
    {
        return (string) Query::prepareDateForDb($date ?? now());
    }

    /** The "is newer than the current pointer" condition. */
    private function whereNewerThan(Builder $query, string $at, int $postId): Builder
    {
        return $query->where(static function (Builder $q) use ($at, $postId): void {
            $q->whereNull('lastPostAt')
                ->orWhere('lastPostAt', '<', $at)
                ->orWhere(static fn (Builder $same) => $same->where('lastPostAt', $at)->where('lastPostId', '<', $postId));
        });
    }

    private function advanceTopicPointer(int $topicId, int $postId, string $at, ?int $authorId): void
    {
        $this->whereNewerThan(DB::table(Table::TOPICS)->where('id', $topicId), $at, $postId)->update([
            'lastPostId' => $postId,
            'lastPostAt' => $at,
            'lastPosterId' => $authorId,
        ]);
    }

    private function recomputeTopicPointer(int $topicId, int $removedPostId): void
    {
        $last = $this->fresh()->table(Table::POSTS)
            ->where('topicId', $topicId)
            ->where('state', Post::STATE_LIVE)
            ->where('isTrashed', false)
            ->where('id', '!=', $removedPostId)
            ->orderByDesc('postedAt')
            ->orderByDesc('id')
            ->first(['id', 'postedAt', 'authorId']);

        DB::table(Table::TOPICS)->where('id', $topicId)->where('lastPostId', $removedPostId)->update([
            'lastPostId' => $last->id ?? null,
            'lastPostAt' => $last->postedAt ?? null,
            'lastPosterId' => $last->authorId ?? null,
        ]);
    }

    /** @param list<int> $chain */
    private function advanceForumPointers(array $chain, int $postId, int $topicId, string $at): void
    {
        $this->whereNewerThan(DB::table(Table::FORUMS)->whereIn('id', $chain), $at, $postId)->update([
            'lastPostId' => $postId,
            'lastTopicId' => $topicId,
            'lastPostAt' => $at,
        ]);
    }

    /**
     * For each forum in the chain whose pointer names the thing that went away, find the newest
     * live post below it again and write it only if the pointer still names that thing.
     *
     * @param  list<int>  $chain
     */
    private function recomputeForumPointers(array $chain, string $column, int $value, int $ownTopicId): void
    {
        $affected = DB::table(Table::FORUMS)->whereIn('id', $chain)->where($column, $value)->pluck('id')->all();

        foreach ($affected as $forumId) {
            $best = $this->newestTopicFresh((int) $forumId, $ownTopicId);

            DB::table(Table::FORUMS)->where('id', (int) $forumId)->where($column, $value)->update([
                'lastPostId' => $best['lastPostId'] ?? null,
                'lastTopicId' => $best['id'] ?? null,
                'lastPostAt' => $best['lastPostAt'] ?? null,
            ]);
        }
    }

    /** Unconditional recompute, for resyncs and the recount. */
    private function recomputeForumPointer(int $forumId): void
    {
        $best = $this->newestTopicIn($forumId);

        DB::table(Table::FORUMS)->where('id', $forumId)->update([
            'lastPostId' => $best['lastPostId'] ?? null,
            'lastTopicId' => $best['id'] ?? null,
            'lastPostAt' => $best['lastPostAt'] ?? null,
        ]);
    }

    /**
     * The newest live topic below a forum, read on the fresh connection, with this transaction's
     * own topic taken from *this* connection (the fresh one can't see our uncommitted change).
     *
     * @return array<string, mixed>|null
     */
    private function newestTopicFresh(int $forumId, int $ownTopicId): ?array
    {
        $subtree = Reunion::getInstance()->forums->getSubtreeIds($forumId);
        $others = $this->fresh()->table(Table::TOPICS)
            ->whereIn('forumId', $subtree)
            ->where('state', Topic::STATE_LIVE)
            ->where('isTrashed', false)
            ->whereNotNull('lastPostId')
            ->where('id', '!=', $ownTopicId)
            ->orderByDesc('lastPostAt')
            ->orderByDesc('lastPostId')
            ->first(['id', 'lastPostId', 'lastPostAt']);
        $others = $others === null ? null : (array) $others;

        $own = DB::table(Table::TOPICS)->where('id', $ownTopicId)->first(['id', 'lastPostId', 'lastPostAt', 'forumId', 'state', 'isTrashed']);
        $own = $own === null ? null : (array) $own;

        if ($own === null || ! $this->contributes($own) || $own['lastPostId'] === null || ! in_array((int) $own['forumId'], $subtree, true)) {
            return $others;
        }

        if ($others === null) {
            return $own;
        }

        $cmp = strcmp((string) $own['lastPostAt'], (string) $others['lastPostAt']);

        return $cmp > 0 || ($cmp === 0 && (int) $own['lastPostId'] > (int) $others['lastPostId']) ? $own : $others;
    }

    /** @return array<string, mixed>|null */
    private function newestTopicIn(int $forumId): ?array
    {
        $row = DB::table(Table::TOPICS)
            ->whereIn('forumId', Reunion::getInstance()->forums->getSubtreeIds($forumId))
            ->where('state', Topic::STATE_LIVE)
            ->where('isTrashed', false)
            ->whereNotNull('lastPostId')
            ->orderByDesc('lastPostAt')
            ->orderByDesc('lastPostId')
            ->first(['id', 'lastPostId', 'lastPostAt']);

        return $row === null ? null : (array) $row;
    }

    // Members
    // -------------------------------------------------------------------------

    private function memberDelta(?int $userId, string $column, int $delta, ?string $postedAt = null): void
    {
        if ($userId === null || $delta === 0) {
            return;
        }

        $now = ReunionDb::now();
        $insert = ReunionDb::stamp(Table::MEMBERS, ['id' => $userId, $column => max(0, $delta)] + ($postedAt !== null ? ['lastPostAt' => $postedAt] : []));
        // Qualified: Postgres reads a bare column inside ON CONFLICT DO UPDATE as ambiguous between
        // the existing row and the proposed one.
        $update = [$column => $this->arith(Table::MEMBERS.'.'.$column, $delta), 'dateUpdated' => $now];

        if ($postedAt !== null) {
            $update['lastPostAt'] = $postedAt;
        }

        DB::table(Table::MEMBERS)->upsert([$insert], ['id'], $update);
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
            DB::table($table)->where('isTrashed', false)
                ->whereIn('id', DB::table(CraftTable::ELEMENTS)->select('id')->where('type', $type)->whereNotNull('dateDeleted'))
                ->update(['isTrashed' => true]);
            DB::table($table)->where('isTrashed', true)
                ->whereIn('id', DB::table(CraftTable::ELEMENTS)->select('id')->where('type', $type)->whereNull('dateDeleted'))
                ->update(['isTrashed' => false]);
        }

        $counts = DB::table(Table::POSTS)
            ->select(['topicId', DB::raw('COUNT(*) as n')])
            ->where('state', Post::STATE_LIVE)
            ->where('isTrashed', false)
            ->groupBy('topicId')
            ->pluck('n', 'topicId')
            ->all();

        DB::table(Table::TOPICS)->select(['id', 'postCount', 'lastPostId', 'lastPosition'])->orderBy('id')
            ->chunk(500, function ($batch) use (&$stats, $counts): void {
                foreach ($batch as $topic) {
                    $id = (int) $topic->id;
                    $last = $this->livePosts($id)->orderByDesc('postedAt')->orderByDesc('id')->first(['id', 'postedAt', 'authorId']);
                    $maxPosition = (int) DB::table(Table::POSTS)->where('topicId', $id)->max('position');
                    $count = (int) ($counts[$id] ?? 0);

                    if ($count !== (int) $topic->postCount || ($last->id ?? null) != $topic->lastPostId) {
                        $stats['fixedTopics']++;
                    }

                    DB::table(Table::TOPICS)->where('id', $id)->update([
                        'postCount' => $count,
                        'lastPosition' => max($maxPosition, (int) $topic->lastPosition),
                        'lastPostId' => $last->id ?? null,
                        'lastPostAt' => $last->postedAt ?? null,
                        'lastPosterId' => $last->authorId ?? null,
                    ]);
                    $stats['topics']++;
                }
            });

        // Forums: direct totals, then rolled up into every ancestor.
        $direct = $this->directForumTotals();
        $forums = Reunion::getInstance()->forums;
        $forums->reset();

        foreach ($forums->getAllForums() as $forum) {
            $topics = 0;
            $posts = 0;

            foreach ($forums->getSubtreeIds((int) $forum->id) as $id) {
                $topics += (int) ($direct[$id]->topics ?? 0);
                $posts += (int) ($direct[$id]->posts ?? 0);
            }

            DB::table(Table::FORUMS)->where('id', $forum->id)->update(['topicCount' => $topics, 'postCount' => $posts]);
            $this->recomputeForumPointer((int) $forum->id);
            $stats['forums']++;
        }

        // Members.
        DB::table(Table::MEMBERS)->update(['postCount' => 0, 'topicCount' => 0]);

        $posts = DB::table(Table::POSTS)
            ->select(['authorId', DB::raw('COUNT(*) as n'), DB::raw('MAX('.$this->wrap('postedAt').') as last')])
            ->where('state', Post::STATE_LIVE)->where('isTrashed', false)->whereNotNull('authorId')
            ->groupBy('authorId')->get();
        $topics = DB::table(Table::TOPICS)
            ->select(['authorId', DB::raw('COUNT(*) as n')])
            ->where('state', Topic::STATE_LIVE)->where('isTrashed', false)->whereNotNull('authorId')
            ->groupBy('authorId')->pluck('n', 'authorId')->all();
        $now = ReunionDb::now();

        foreach ($posts as $row) {
            DB::table(Table::MEMBERS)->upsert(
                [ReunionDb::stamp(Table::MEMBERS, ['id' => (int) $row->authorId, 'postCount' => (int) $row->n, 'lastPostAt' => $row->last])],
                ['id'],
                ['postCount' => (int) $row->n, 'lastPostAt' => $row->last, 'dateUpdated' => $now],
            );
            $stats['members']++;
        }

        foreach ($topics as $authorId => $n) {
            DB::table(Table::MEMBERS)->upsert(
                [ReunionDb::stamp(Table::MEMBERS, ['id' => (int) $authorId, 'topicCount' => (int) $n])],
                ['id'],
                ['topicCount' => (int) $n, 'dateUpdated' => $now],
            );
        }

        $forums->reset();

        return $stats;
    }

    /**
     * Compare the live counters with what a recount would produce, without writing anything.
     * For the CP health panel and the tests.
     *
     * @return list<string> one line per disagreement
     */
    public function audit(): array
    {
        $problems = [];

        $counts = DB::table(Table::POSTS)
            ->select(['topicId', DB::raw('COUNT(*) as n')])
            ->where('state', Post::STATE_LIVE)->where('isTrashed', false)
            ->groupBy('topicId')->pluck('n', 'topicId')->all();

        foreach (DB::table(Table::TOPICS)->orderBy('id')->get(['id', 'postCount', 'lastPostId']) as $topic) {
            $id = (int) $topic->id;
            $expected = (int) ($counts[$id] ?? 0);

            if ($expected !== (int) $topic->postCount) {
                $problems[] = "topic {$id}: postCount {$topic->postCount}, expected {$expected}";
            }

            $last = $this->livePosts($id)->orderByDesc('postedAt')->orderByDesc('id')->value('id');

            if (($last === null ? null : (int) $last) !== ($topic->lastPostId === null ? null : (int) $topic->lastPostId)) {
                $problems[] = "topic {$id}: lastPostId {$topic->lastPostId}, expected ".($last ?? 'null');
            }
        }

        $direct = $this->directForumTotals();
        $forums = Reunion::getInstance()->forums;
        $rows = DB::table(Table::FORUMS)->get()->keyBy('id');

        foreach ($forums->getAllForums() as $forum) {
            $topicsN = 0;
            $postsN = 0;

            foreach ($forums->getSubtreeIds((int) $forum->id) as $id) {
                $topicsN += (int) ($direct[$id]->topics ?? 0);
                $postsN += (int) ($direct[$id]->posts ?? 0);
            }

            $row = $rows[$forum->id] ?? null;

            if ($row === null) {
                continue;
            }

            if ((int) $row->topicCount !== $topicsN || (int) $row->postCount !== $postsN) {
                $problems[] = "forum {$forum->handle}: {$row->topicCount}/{$row->postCount}, expected {$topicsN}/{$postsN}";
            }

            $best = $this->newestTopicIn((int) $forum->id);
            $expectedPointer = $best['lastPostId'] ?? null;

            if (($expectedPointer === null ? null : (int) $expectedPointer) !== ($row->lastPostId === null ? null : (int) $row->lastPostId)) {
                $problems[] = "forum {$forum->handle}: lastPostId {$row->lastPostId}, expected ".($expectedPointer ?? 'null');
            }
        }

        $memberPosts = DB::table(Table::POSTS)
            ->select(['authorId', DB::raw('COUNT(*) as n')])
            ->where('state', Post::STATE_LIVE)->where('isTrashed', false)->whereNotNull('authorId')
            ->groupBy('authorId')->pluck('n', 'authorId')->all();

        foreach (DB::table(Table::MEMBERS)->get(['id', 'postCount']) as $member) {
            $expected = (int) ($memberPosts[$member->id] ?? 0);

            if ($expected !== (int) $member->postCount) {
                $problems[] = "member {$member->id}: postCount {$member->postCount}, expected {$expected}";
            }
        }

        return $problems;
    }

    /** @return array<int|string, object{topics: int|string, posts: int|string|null}> forumId => live topic and post totals */
    private function directForumTotals(): array
    {
        return DB::table(Table::TOPICS)
            ->select(['forumId', DB::raw('COUNT(*) as topics'), DB::raw('SUM('.$this->wrap('postCount').') as posts')])
            ->where('state', Topic::STATE_LIVE)->where('isTrashed', false)
            ->groupBy('forumId')->get()->keyBy('forumId')->all();
    }
}
