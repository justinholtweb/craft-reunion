<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;
use RuntimeException;
use Throwable;

/**
 * What moderators do. Every method re-checks {@see Access::canModerate()} against the user it is
 * given — the CP element actions, the front-end mod bar and the console all come through here —
 * and returns false rather than throwing when the answer is no.
 *
 * The opening post has no state of its own to moderate: approving, holding or spamming it acts on
 * its topic, which is what is actually being judged.
 *
 * Counters are never touched here directly. State, forum and trash changes go through the
 * elements, whose save/delete hooks call {@see Counters} under the topic lock; merge and split
 * move post rows and then ask {@see Counters::resyncTopic()} to rebuild both topics from source.
 */
class Moderation
{
    public function setTopicState(Topic $topic, string $state, ?User $user): bool
    {
        $plugin = Reunion::getInstance();

        if (! $plugin->access->canModerate($topic->getForum(), $user) || ! isset(Topic::statuses()[$state]) || $topic->state === $state) {
            return false;
        }

        $old = $topic->state;
        $topic->state = $state;

        if (! Elements::saveElement($topic, false)) {
            return false;
        }

        $first = $topic->getFirstPost();

        if ($first !== null) {
            $this->afterStateChange($first, $old, $state, true);
        }

        return true;
    }

    public function setPostState(Post $post, string $state, ?User $user): bool
    {
        $plugin = Reunion::getInstance();
        $topic = $post->getTopic();

        if ($topic === null || ! isset(Post::statuses()[$state])) {
            return false;
        }

        if ($post->position === 1) {
            return $this->setTopicState($topic, $state, $user);
        }

        if (! $plugin->access->canModerate($topic->getForum(), $user) || $post->state === $state) {
            return false;
        }

        $old = $post->state;
        $post->state = $state;

        if (! Elements::saveElement($post, false)) {
            return false;
        }

        $this->afterStateChange($post, $old, $state, false);

        return true;
    }

    /** Approval notifies the people who were not told while it was held; spam calls feed Akismet. */
    private function afterStateChange(Post $post, string $old, string $new, bool $isTopic): void
    {
        $plugin = Reunion::getInstance();

        try {
            if ($new === Post::STATE_LIVE && $old === Post::STATE_PENDING) {
                $plugin->notifications->queueForPost($post, $isTopic);
            }

            if ($new === Post::STATE_SPAM || $old === Post::STATE_SPAM) {
                $plugin->spam->reportToAkismet($post, $new === Post::STATE_SPAM);
            }

            if ($post->authorId !== null && ($author = $post->getAuthor()) !== null) {
                $plugin->members->refreshTrust($author);
            }
        } catch (Throwable $e) {
            Log::warning('Reunion: after a moderation change: '.$e->getMessage());
        }
    }

    public function setClosed(Topic $topic, bool $closed, ?User $user): bool
    {
        if (! Reunion::getInstance()->access->canModerate($topic->getForum(), $user) || $topic->isClosed === $closed) {
            return false;
        }

        $topic->isClosed = $closed;

        return Elements::saveElement($topic, false);
    }

    /** 0 none, 1 sticky in its forum, 2 pinned everywhere (global moderators only). */
    public function setStickiness(Topic $topic, int $stickiness, ?User $user): bool
    {
        $access = Reunion::getInstance()->access;

        if (! $access->canModerate($topic->getForum(), $user) || ! in_array($stickiness, [0, 1, 2], true)) {
            return false;
        }

        if ($stickiness === Topic::STICKY_GLOBAL && ! $access->canModerateEverywhere($user)) {
            return false;
        }

        $topic->stickiness = $stickiness;

        return Elements::saveElement($topic, false);
    }

    public function moveTopic(Topic $topic, ?Forum $target, ?User $user): bool
    {
        $access = Reunion::getInstance()->access;

        if ($target === null || $target->getIsCategory() || $target->id === $topic->forumId) {
            return false;
        }

        if (! $access->canModerate($topic->getForum(), $user) || ! $access->canModerate($target, $user)) {
            return false;
        }

        $topic->forumId = (int) $target->id;

        return Elements::saveElement($topic, false);
    }

    public function trash(Topic|Post $element, ?User $user): bool
    {
        $forum = $element instanceof Topic ? $element->getForum() : $element->getTopic()?->getForum();

        if (! Reunion::getInstance()->access->canModerate($forum, $user)) {
            return false;
        }

        if ($element instanceof Post && $element->position === 1) {
            $topic = $element->getTopic();

            return $topic !== null && Elements::deleteElement($topic);
        }

        return Elements::deleteElement($element);
    }

    public function restore(Topic|Post $element, ?User $user): bool
    {
        $forum = $element instanceof Topic ? $element->getForum() : $element->getTopic()?->getForum();

        if (! Reunion::getInstance()->access->canModerate($forum, $user)) {
            return false;
        }

        return Elements::restoreElement($element);
    }

    // Accepted answers (Pro)
    // -------------------------------------------------------------------------

    /**
     * Mark a reply as the answer. The topic's author or a moderator may; only in a Q&A forum; only
     * a live reply, never the question itself.
     */
    public function acceptAnswer(Post $post, ?User $user): bool
    {
        $plugin = Reunion::getInstance();
        $topic = $post->getTopic();
        $forum = $topic?->getForum();

        if (! Edition::allowsSolved($plugin->isPro()) || $topic === null || $forum === null || ! $forum->isQuestion
            || $user === null || $post->position === 1 || ! $post->getIsLive()) {
            return false;
        }

        if ($topic->authorId !== (int) $user->id && ! $plugin->access->canModerate($forum, $user)) {
            return false;
        }

        $topic->acceptedPostId = (int) $post->id;

        return Elements::saveElement($topic, false);
    }

    public function unacceptAnswer(Topic $topic, ?User $user): bool
    {
        $plugin = Reunion::getInstance();

        if ($user === null || ($topic->authorId !== (int) $user->id && ! $plugin->access->canModerate($topic->getForum(), $user))) {
            return false;
        }

        $topic->acceptedPostId = null;

        return Elements::saveElement($topic, false);
    }

    // Merge and split (Pro)
    // -------------------------------------------------------------------------

    /**
     * Fold `$source` into `$target`: its posts are appended in their original order, its
     * subscribers follow, and the empty source is trashed with a pointer to where it went.
     */
    public function merge(Topic $source, Topic $target, ?User $user): bool
    {
        $plugin = Reunion::getInstance();
        $access = $plugin->access;

        if (! Edition::allowsMergeSplit($plugin->isPro()) || $source->id === $target->id
            || ! $access->canModerate($source->getForum(), $user) || ! $access->canModerate($target->getForum(), $user)) {
            return false;
        }

        try {
            DB::transaction(function () use ($plugin, $source, $target): void {
                $ids = DB::table(Table::POSTS)->where('topicId', $source->id)->orderBy('position')->pluck('id')->all();

                foreach ($ids as $postId) {
                    $position = $plugin->counters->allocatePosition((int) $target->id);
                    DB::table(Table::POSTS)->where('id', $postId)->update(['topicId' => $target->id, 'position' => $position]);
                }

                $plugin->counters->resyncTopic((int) $source->id);
                $plugin->counters->resyncTopic((int) $target->id);

                foreach (DB::table(Table::SUBSCRIPTIONS)->where('topicId', $source->id)->pluck('userId') as $userId) {
                    ReunionDb::insertOrIgnore(Table::SUBSCRIPTIONS, ['userId' => (int) $userId, 'topicId' => $target->id]);
                }

                DB::table(Table::TOPICS)->where('id', $source->id)->update(['mergedIntoId' => $target->id]);
                $source->mergedIntoId = (int) $target->id;

                if (! Elements::deleteElement($source)) {
                    throw new RuntimeException('Could not trash the merged topic.');
                }
            });
        } catch (Throwable $e) {
            Log::error('Reunion could not merge topics: '.$e->getMessage());

            return false;
        }

        return true;
    }

    /**
     * Move the chosen replies into a new topic. The opening post cannot be split off — that would
     * leave the original topic without a question.
     *
     * @param  array<int|string>  $postIds
     */
    public function split(Topic $source, array $postIds, string $title, ?Forum $forum, ?User $user): ?Topic
    {
        $plugin = Reunion::getInstance();
        $access = $plugin->access;
        $forum ??= $source->getForum();
        $title = $plugin->content->cleanTitle($title);

        if (! Edition::allowsMergeSplit($plugin->isPro()) || $forum === null || $forum->getIsCategory() || mb_strlen($title) < 3
            || ! $access->canModerate($source->getForum(), $user) || ! $access->canModerate($forum, $user)) {
            return null;
        }

        $rows = DB::table(Table::POSTS)
            ->select(['id', 'authorId', 'postedAt'])
            ->where('topicId', $source->id)
            ->whereIn('id', array_map('intval', $postIds))
            ->where('position', '>', 1)
            ->orderBy('position')
            ->get()
            ->all();

        if ($rows === []) {
            return null;
        }

        try {
            $topic = DB::transaction(function () use ($plugin, $source, $forum, $title, $rows): Topic {
                $topic = new Topic;
                $topic->forumId = (int) $forum->id;
                $topic->authorId = $rows[0]->authorId !== null ? (int) $rows[0]->authorId : null;
                $topic->title = $title;
                $topic->postedAt = new DateTime($rows[0]->postedAt.' UTC');

                if (! Elements::saveElement($topic)) {
                    throw new RuntimeException(implode(' ', $topic->errors()->all()));
                }

                foreach ($rows as $row) {
                    $position = $plugin->counters->allocatePosition((int) $topic->id);
                    DB::table(Table::POSTS)->where('id', $row->id)->update(['topicId' => $topic->id, 'position' => $position]);
                }

                if (in_array((int) $source->acceptedPostId, array_map(static fn ($r) => (int) $r->id, $rows), true)) {
                    DB::table(Table::TOPICS)->where('id', $source->id)->update(['acceptedPostId' => null]);
                }

                $plugin->counters->resyncTopic((int) $source->id);
                $plugin->counters->resyncTopic((int) $topic->id);

                return $topic;
            });
        } catch (Throwable $e) {
            Log::error('Reunion could not split a topic: '.$e->getMessage());

            return null;
        }

        $fresh = Topic::find()->id($topic->id)->status(null)->one();

        return $fresh instanceof Topic ? $fresh : null;
    }

    // Bans
    // -------------------------------------------------------------------------

    public function ban(User $member, ?User $by, ?string $reason, ?DateTime $until): bool
    {
        $plugin = Reunion::getInstance();

        if ($by === null || ! $plugin->access->isModerator($by) || $member->admin || $member->id === $by->id || $plugin->members->isBanned($by)) {
            return false;
        }

        // A forum moderator may not touch an existing ban whose scope is global or unknown.
        $existing = $plugin->members->getBan($member);

        if ($existing !== null && ! $plugin->access->canModerateEverywhere($by)
            && ($existing['bannedByGlobal'] === null || (bool) $existing['bannedByGlobal'])) {
            return false;
        }

        // A forum moderator may not ban another moderator; that is a decision for someone above both.
        if ($plugin->access->isModerator($member) && ! $plugin->access->canModerateEverywhere($by)) {
            return false;
        }

        $plugin->members->ban($member, $by, $reason, $until);

        return true;
    }

    /**
     * Lift a ban — with the same limits as placing one. Nobody lifts their own ban; only a global
     * moderator lifts a moderator's ban, or a ban a global moderator placed.
     */
    public function unban(User $member, ?User $by): bool
    {
        $plugin = Reunion::getInstance();
        $access = $plugin->access;

        if ($by === null || ! $access->isModerator($by) || $member->id === $by->id) {
            return false;
        }

        if ($plugin->members->isBanned($by)) {
            return false;
        }

        $everywhere = $access->canModerateEverywhere($by);

        if (! $everywhere && $access->isModerator($member)) {
            return false;
        }

        // Fails closed: a ban whose scope is unknown (placed before this was recorded) counts as a
        // global moderator's, whoever placed it and whether or not their account still exists.
        $ban = $plugin->members->getBan($member);

        if (! $everywhere && $ban !== null && ($ban['bannedByGlobal'] === null || (bool) $ban['bannedByGlobal'])) {
            return false;
        }

        $plugin->members->unban($member);

        return true;
    }
}
