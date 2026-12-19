<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Facades\Elements;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Table;

use function CraftCms\Cms\t;

/**
 * Members flagging posts (Pro).
 *
 * One report per member per post (a unique index, so a double click is one report). When a
 * post's open reports reach the threshold it is **held**, not deleted — crowd moderation can hide
 * something quickly, but only a moderator can remove it. Posts by trust level 3 members and by
 * moderators are never auto-hidden; their reports simply wait in the queue.
 *
 * Resolving: `upheld` (the report was right; the post is spammed or trashed separately and counts
 * against the author's trust) or `dismissed` (the post goes back up if the reports held it).
 */
class Reports
{
    public const string STATUS_OPEN = 'open';

    public const string STATUS_UPHELD = 'upheld';

    public const string STATUS_DISMISSED = 'dismissed';

    /** @return array<string, string> */
    public static function reasons(): array
    {
        return [
            'spam' => t('Spam or advertising', category: 'reunion'),
            'abuse' => t('Abusive or harassing', category: 'reunion'),
            'offTopic' => t('Off topic', category: 'reunion'),
            'other' => t('Something else', category: 'reunion'),
        ];
    }

    public function canReport(Post $post, ?User $user): bool
    {
        $plugin = Reunion::getInstance();

        return Edition::allowsReports($plugin->isPro())
            && $user !== null
            && $post->authorId !== (int) $user->id
            && ! $plugin->members->isBanned($user)
            && $plugin->access->canViewPost($post, $user);
    }

    /** Returns false if not allowed or already reported by this member. */
    public function report(Post $post, User $user, string $reason, ?string $note = null): bool
    {
        if (! $this->canReport($post, $user)) {
            return false;
        }

        if (! isset(self::reasons()[$reason])) {
            $reason = 'other';
        }

        $inserted = ReunionDb::insertOrIgnore(Table::REPORTS, [
            'postId' => $post->id,
            'reporterId' => $user->id,
            'reason' => $reason,
            'note' => $note !== null ? mb_substr(trim(strip_tags($note)), 0, 500) : null,
            'status' => self::STATUS_OPEN,
        ]);

        if ($inserted === 0) {
            return false;
        }

        $this->maybeHide($post);

        return true;
    }

    private function maybeHide(Post $post): void
    {
        $plugin = Reunion::getInstance();
        $threshold = $plugin->getSettings()->reportThreshold;

        if ($threshold <= 0 || ! $post->getIsLive()) {
            return;
        }

        $open = DB::table(Table::REPORTS)->where('postId', $post->id)->where('status', self::STATUS_OPEN)->count();

        if ($open < $threshold) {
            return;
        }

        $author = $post->getAuthor();

        if ($author !== null && ($plugin->access->isModerator($author) || $plugin->members->trustLevel($author) >= 3)) {
            return;
        }

        // Held with the system as the actor: no user is needed to hold, only to release.
        $topic = $post->getTopic();

        if ($post->position === 1 && $topic !== null) {
            $topic->state = Topic::STATE_PENDING;
            Elements::saveElement($topic, false);
        } else {
            $post->state = Post::STATE_PENDING;
            Elements::saveElement($post, false);
        }
    }

    /**
     * Open reports grouped by post, oldest first.
     *
     * @return list<array{post: Post, reports: list<array<string, mixed>>}>
     */
    public function queue(?User $moderator, int $limit = 50): array
    {
        $plugin = Reunion::getInstance();
        $rows = DB::table(Table::REPORTS)->where('status', self::STATUS_OPEN)->orderBy('dateCreated')->limit(1000)->get();
        $byPost = [];

        foreach ($rows as $row) {
            $byPost[(int) $row->postId][] = (array) $row;
        }

        if ($byPost === []) {
            return [];
        }

        /** @var array<int, Post> $posts */
        $posts = Post::find()->id(array_keys($byPost))->status(null)->trashed(null)->indexBy('id')->all();
        $queue = [];

        foreach ($byPost as $postId => $reports) {
            $post = $posts[$postId] ?? null;

            if ($post === null || ! $plugin->access->canModerate($post->getTopic()?->getForum(), $moderator)) {
                continue;
            }

            $queue[] = ['post' => $post, 'reports' => $reports];

            if (count($queue) >= $limit) {
                break;
            }
        }

        return $queue;
    }

    public function openCount(): int
    {
        return (int) DB::table(Table::REPORTS)->where('status', self::STATUS_OPEN)->distinct()->count('postId');
    }

    /**
     * Close every open report on a post. Dismissing restores a post the reports had held.
     */
    public function resolve(Post $post, string $status, User $moderator): bool
    {
        $plugin = Reunion::getInstance();

        if (! in_array($status, [self::STATUS_UPHELD, self::STATUS_DISMISSED], true)
            || ! $plugin->access->canModerate($post->getTopic()?->getForum(), $moderator)) {
            return false;
        }

        DB::table(Table::REPORTS)->where('postId', $post->id)->where('status', self::STATUS_OPEN)->update([
            'status' => $status,
            'resolvedById' => $moderator->id,
            'resolvedAt' => Query::prepareDateForDb(new DateTime),
            'dateUpdated' => ReunionDb::now(),
        ]);

        if ($status === self::STATUS_DISMISSED) {
            $plugin->moderation->setPostState($post, Post::STATE_LIVE, $moderator);
        }

        if (($author = $post->getAuthor()) !== null) {
            $plugin->members->refreshTrust($author);
        }

        return true;
    }

    public function hasReported(Post $post, ?User $user): bool
    {
        return $user !== null && DB::table(Table::REPORTS)->where('postId', $post->id)->where('reporterId', $user->id)->exists();
    }
}
