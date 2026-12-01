<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

/**
 * Subscriptions (topic and forum, emailed) and favourites (topic, not emailed).
 *
 * Rows with unique `(userId, topicId)` / `(userId, forumId)` indexes, written with upserts so a
 * double click is one subscription. Whether a subscriber may still *read* the forum is checked at
 * send time, not here — access changes, and a subscription made while a forum was public must
 * not leak it once it is restricted.
 *
 * The unsubscribe link is signed (`ru` = HMAC of user and target) and works without signing in.
 * It is deliberately not called `token`, which Craft reserves.
 */
class Subscriptions extends Component
{
    public const PARAM = 'ru';

    public function subscribeTopic(User $user, Topic $topic): void
    {
        Db::upsert(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'topicId' => $topic->id], ['dateUpdated' => Db::prepareDateForDb(new \DateTime())], [], false);
    }

    public function unsubscribeTopic(User $user, Topic $topic): void
    {
        Db::delete(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'topicId' => $topic->id]);
    }

    public function subscribeForum(User $user, Forum $forum): void
    {
        Db::upsert(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'forumId' => $forum->id], ['dateUpdated' => Db::prepareDateForDb(new \DateTime())], [], false);
    }

    public function unsubscribeForum(User $user, Forum $forum): void
    {
        Db::delete(Table::SUBSCRIPTIONS, ['userId' => $user->id, 'forumId' => $forum->id]);
    }

    public function isSubscribedToTopic(?User $user, Topic $topic): bool
    {
        return $user !== null && (new Query())->from(Table::SUBSCRIPTIONS)->where(['userId' => $user->id, 'topicId' => $topic->id])->exists();
    }

    public function isSubscribedToForum(?User $user, Forum $forum): bool
    {
        return $user !== null && (new Query())->from(Table::SUBSCRIPTIONS)->where(['userId' => $user->id, 'forumId' => $forum->id])->exists();
    }

    /** @return int[] user IDs subscribed to the topic or to its forum (or any forum above it) */
    public function subscriberIds(Topic $topic): array
    {
        $forum = $topic->getForum();
        $forumIds = $forum !== null ? array_merge([(int)$forum->id], Plugin::getInstance()->forums->getAncestorIds($forum)) : [];

        $condition = ['or', ['topicId' => $topic->id]];

        if ($forumIds !== []) {
            $condition[] = ['forumId' => $forumIds];
        }

        return array_values(array_unique(array_map('intval', (new Query())->select(['userId'])->distinct()->from(Table::SUBSCRIPTIONS)->where($condition)->column())));
    }

    /** @return Topic[] */
    public function subscribedTopics(User $user, int $limit = 50): array
    {
        $ids = (new Query())->select(['topicId'])->from(Table::SUBSCRIPTIONS)->where(['userId' => $user->id])->andWhere(['not', ['topicId' => null]])->column();

        return $ids === [] ? [] : Topic::find()->id($ids)->visibleTo($user)->orderBy(['reunion_topics.lastPostAt' => SORT_DESC])->limit($limit)->all();
    }

    /** @return Forum[] */
    public function subscribedForums(User $user): array
    {
        $ids = array_map('intval', (new Query())->select(['forumId'])->from(Table::SUBSCRIPTIONS)->where(['userId' => $user->id])->andWhere(['not', ['forumId' => null]])->column());
        $forums = Plugin::getInstance()->forums;

        return array_values(array_filter(array_map(static fn(int $id) => $forums->getForumById($id), $ids)));
    }

    // Favourites
    // -------------------------------------------------------------------------

    public function favourite(User $user, Topic $topic): void
    {
        Db::upsert(Table::FAVOURITES, ['userId' => $user->id, 'topicId' => $topic->id], ['dateUpdated' => Db::prepareDateForDb(new \DateTime())], [], false);
    }

    public function unfavourite(User $user, Topic $topic): void
    {
        Db::delete(Table::FAVOURITES, ['userId' => $user->id, 'topicId' => $topic->id]);
    }

    public function isFavourite(?User $user, Topic $topic): bool
    {
        return $user !== null && (new Query())->from(Table::FAVOURITES)->where(['userId' => $user->id, 'topicId' => $topic->id])->exists();
    }

    /** @return Topic[] favourites the *viewer* may see */
    public function favourites(User $owner, ?User $viewer, int $limit = 50): array
    {
        $ids = (new Query())->select(['topicId'])->from(Table::FAVOURITES)->where(['userId' => $owner->id])->orderBy(['dateCreated' => SORT_DESC])->column();

        return $ids === [] ? [] : Topic::find()->id($ids)->visibleTo($viewer)->limit($limit)->all();
    }

    // Unsubscribe links
    // -------------------------------------------------------------------------

    /** `t123` or `f45`. */
    public function unsubscribeUrl(int $userId, string $target): ?string
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        if ($base === '') {
            return null;
        }

        return UrlHelper::siteUrl($base . '/unsubscribe', [
            'u' => $userId,
            't' => $target,
            self::PARAM => $this->sign($userId, $target),
        ]);
    }

    public function sign(int $userId, string $target): string
    {
        return hash_hmac('sha256', 'reunion-unsubscribe:' . $userId . ':' . $target, Craft::$app->getConfig()->getGeneral()->securityKey);
    }

    /** Apply a signed unsubscribe link. Returns false when the signature does not match. */
    public function applyUnsubscribe(int $userId, string $target, string $signature): bool
    {
        if (!preg_match('/^[tf]\d+$/', $target) || !hash_equals($this->sign($userId, $target), $signature)) {
            return false;
        }

        $id = (int)substr($target, 1);
        Db::delete(Table::SUBSCRIPTIONS, ['userId' => $userId, $target[0] === 't' ? 'topicId' : 'forumId' => $id]);

        return true;
    }
}
