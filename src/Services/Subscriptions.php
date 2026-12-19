<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Contracts\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Signer;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * Subscriptions (topic and forum, emailed) and favourites (topic, not emailed).
 *
 * Rows with unique `(userId, topicId)` / `(userId, forumId)` indexes, written insert-or-ignore so a
 * double click is one subscription. Whether a subscriber may still *read* the forum is checked at
 * send time, not here — access changes, and a subscription made while a forum was public must
 * not leak it once it is restricted.
 *
 * The unsubscribe link is signed (`ru` = HMAC of user and target) and works without signing in.
 * It is deliberately not called `token`, which Craft reserves. In Craft 6 the HMAC key is the app
 * key (Craft 5's `securityKey` is gone), so links in emails sent before the upgrade only keep
 * working if `APP_KEY` was set to the old security key.
 */
class Subscriptions
{
    public const string PARAM = 'ru';

    public function subscribeTopic(User $user, Topic $topic): void
    {
        ReunionDb::insertOrIgnore(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'topicId' => $topic->id]);
    }

    public function unsubscribeTopic(User $user, Topic $topic): void
    {
        DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->where('topicId', $topic->id)->delete();
    }

    public function subscribeForum(User $user, Forum $forum): void
    {
        ReunionDb::insertOrIgnore(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'forumId' => $forum->id]);
    }

    public function unsubscribeForum(User $user, Forum $forum): void
    {
        DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->where('forumId', $forum->id)->delete();
    }

    public function isSubscribedToTopic(?User $user, Topic $topic): bool
    {
        return $user !== null && DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->where('topicId', $topic->id)->exists();
    }

    public function isSubscribedToForum(?User $user, Forum $forum): bool
    {
        return $user !== null && DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->where('forumId', $forum->id)->exists();
    }

    /** @return list<int> user IDs subscribed to the topic or to its forum (or any forum above it) */
    public function subscriberIds(Topic $topic): array
    {
        $forum = $topic->getForum();
        $forumIds = $forum !== null ? array_merge([(int) $forum->id], Reunion::getInstance()->forums->getAncestorIds($forum)) : [];

        $ids = DB::table(Table::SUBSCRIPTIONS)
            ->where(static function (Builder $q) use ($topic, $forumIds): void {
                $q->where('topicId', $topic->id);

                if ($forumIds !== []) {
                    $q->orWhereIn('forumId', $forumIds);
                }
            })
            ->distinct()
            ->pluck('userId')
            ->all();

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /** @return list<Topic> */
    public function subscribedTopics(User $user, int $limit = 50): array
    {
        $ids = DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->whereNotNull('topicId')->pluck('topicId')->all();

        if ($ids === []) {
            return [];
        }

        /** @var list<Topic> $topics */
        $topics = array_values(Topic::find()->id($ids)->visibleTo($user)->orderBy('reunion_topics.lastPostAt', 'desc')->limit($limit)->all());

        return $topics;
    }

    /** @return list<Forum> */
    public function subscribedForums(User $user): array
    {
        $ids = array_map('intval', DB::table(Table::SUBSCRIPTIONS)->where('userId', $user->id)->whereNotNull('forumId')->pluck('forumId')->all());
        $forums = Reunion::getInstance()->forums;

        return array_values(array_filter(array_map(static fn (int $id) => $forums->getForumById($id), $ids)));
    }

    // Favourites
    // -------------------------------------------------------------------------

    public function favourite(User $user, Topic $topic): void
    {
        ReunionDb::insertOrIgnore(Table::FAVOURITES, ['userId' => $user->id, 'topicId' => $topic->id]);
    }

    public function unfavourite(User $user, Topic $topic): void
    {
        DB::table(Table::FAVOURITES)->where('userId', $user->id)->where('topicId', $topic->id)->delete();
    }

    public function isFavourite(?User $user, Topic $topic): bool
    {
        return $user !== null && DB::table(Table::FAVOURITES)->where('userId', $user->id)->where('topicId', $topic->id)->exists();
    }

    /** @return list<Topic> favourites the *viewer* may see */
    public function favourites(User $owner, ?User $viewer, int $limit = 50): array
    {
        $ids = DB::table(Table::FAVOURITES)->where('userId', $owner->id)->orderByDesc('dateCreated')->pluck('topicId')->all();

        if ($ids === []) {
            return [];
        }

        /** @var list<Topic> $topics */
        $topics = array_values(Topic::find()->id($ids)->visibleTo($viewer)->limit($limit)->all());

        return $topics;
    }

    // Unsubscribe links
    // -------------------------------------------------------------------------

    /** `t123` or `f45`. */
    public function unsubscribeUrl(int $userId, string $target): ?string
    {
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        if ($base === '') {
            return null;
        }

        return Url::siteUrl($base.'/unsubscribe', [
            'u' => $userId,
            't' => $target,
            self::PARAM => $this->sign($userId, $target),
        ]);
    }

    public function sign(int $userId, string $target): string
    {
        return Signer::hmac('reunion-unsubscribe:'.$userId.':'.$target);
    }

    /** Apply a signed unsubscribe link. Returns false when the signature does not match. */
    public function applyUnsubscribe(int $userId, string $target, string $signature): bool
    {
        if (! preg_match('/^[tf]\d+$/', $target) || ! hash_equals($this->sign($userId, $target), $signature)) {
            return false;
        }

        $id = (int) substr($target, 1);
        DB::table(Table::SUBSCRIPTIONS)
            ->where('userId', $userId)
            ->where($target[0] === 't' ? 'topicId' : 'forumId', $id)
            ->delete();

        return true;
    }
}
