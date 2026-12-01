<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\db\IntegrityException;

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
class Reports extends Component
{
    public const STATUS_OPEN = 'open';
    public const STATUS_UPHELD = 'upheld';
    public const STATUS_DISMISSED = 'dismissed';

    /** @return array<string, string> */
    public static function reasons(): array
    {
        return [
            'spam' => Craft::t('reunion', 'Spam or advertising'),
            'abuse' => Craft::t('reunion', 'Abusive or harassing'),
            'offTopic' => Craft::t('reunion', 'Off topic'),
            'other' => Craft::t('reunion', 'Something else'),
        ];
    }

    public function canReport(Post $post, ?User $user): bool
    {
        $plugin = Plugin::getInstance();

        return Edition::allowsReports($plugin->isPro())
            && $user !== null
            && $post->authorId !== (int)$user->id
            && !$plugin->members->isBanned($user)
            && $plugin->access->canViewPost($post, $user);
    }

    /** Returns false if not allowed or already reported by this member. */
    public function report(Post $post, User $user, string $reason, ?string $note = null): bool
    {
        if (!$this->canReport($post, $user)) {
            return false;
        }

        if (!isset(self::reasons()[$reason])) {
            $reason = 'other';
        }

        try {
            Db::insert(Table::REPORTS, [
                'postId' => $post->id,
                'reporterId' => $user->id,
                'reason' => $reason,
                'note' => $note !== null ? mb_substr(trim(strip_tags($note)), 0, 500) : null,
                'status' => self::STATUS_OPEN,
            ]);
        } catch (IntegrityException) {
            return false;
        }

        $this->maybeHide($post);

        return true;
    }

    private function maybeHide(Post $post): void
    {
        $plugin = Plugin::getInstance();
        $threshold = $plugin->getSettings()->reportThreshold;

        if ($threshold <= 0 || !$post->getIsLive()) {
            return;
        }

        $open = (int)(new Query())->from(Table::REPORTS)->where(['postId' => $post->id, 'status' => self::STATUS_OPEN])->count();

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
            $topic->state = \justinholtweb\reunion\elements\Topic::STATE_PENDING;
            Craft::$app->getElements()->saveElement($topic, false);
        } else {
            $post->state = Post::STATE_PENDING;
            Craft::$app->getElements()->saveElement($post, false);
        }
    }

    /**
     * Open reports grouped by post, oldest first.
     *
     * @return array<int, array{post: Post, reports: array<int, array<string, mixed>>}>
     */
    public function queue(?User $moderator, int $limit = 50): array
    {
        $plugin = Plugin::getInstance();
        $rows = (new Query())->from(Table::REPORTS)->where(['status' => self::STATUS_OPEN])->orderBy(['dateCreated' => SORT_ASC])->limit(1000)->all();
        $byPost = [];

        foreach ($rows as $row) {
            $byPost[(int)$row['postId']][] = $row;
        }

        if ($byPost === []) {
            return [];
        }

        $posts = Post::find()->id(array_keys($byPost))->status(null)->trashed(null)->indexBy('id')->all();
        $queue = [];

        foreach ($byPost as $postId => $reports) {
            $post = $posts[$postId] ?? null;

            if ($post === null || !$plugin->access->canModerate($post->getTopic()?->getForum(), $moderator)) {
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
        return (int)(new Query())->from(Table::REPORTS)->where(['status' => self::STATUS_OPEN])->count('DISTINCT [[postId]]');
    }

    /**
     * Close every open report on a post. Dismissing restores a post the reports had held.
     */
    public function resolve(Post $post, string $status, User $moderator): bool
    {
        $plugin = Plugin::getInstance();

        if (!in_array($status, [self::STATUS_UPHELD, self::STATUS_DISMISSED], true)
            || !$plugin->access->canModerate($post->getTopic()?->getForum(), $moderator)) {
            return false;
        }

        Db::update(Table::REPORTS, [
            'status' => $status,
            'resolvedById' => $moderator->id,
            'resolvedAt' => Db::prepareDateForDb(new DateTime()),
        ], ['postId' => $post->id, 'status' => self::STATUS_OPEN]);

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
        return $user !== null && (new Query())->from(Table::REPORTS)->where(['postId' => $post->id, 'reporterId' => $user->id])->exists();
    }
}
