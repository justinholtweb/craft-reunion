<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use Craft;
use craft\base\Component;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use craft\helpers\UrlHelper;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\models\Edition;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use Throwable;

/**
 * Subscription digests (Pro): instead of one email per post, one email a day or a week listing
 * the new posts in everything the member follows.
 *
 * `lastDigestAt` per member is the cursor, and it is advanced **before** the email goes, by a
 * conditional update on the value just read — so two runners overlapping (cron plus the web
 * fallback) send one digest, and a crash mid-send loses one digest rather than repeating it
 * forever. Access is checked per post against the member, at send time.
 */
class Digest extends Component
{
    /** @return array<string, int> sent/skipped counts */
    public function sendDue(?DateTime $now = null): array
    {
        $plugin = Plugin::getInstance();
        $stats = ['sent' => 0, 'empty' => 0];

        if (!Edition::allowsDigests($plugin->isPro())) {
            return $stats;
        }

        $now ??= new DateTime();
        $weeklyToday = (int)$now->format('N') === $plugin->getSettings()->digestWeekday;

        $rows = (new Query())->select(['id', 'digest', 'lastDigestAt'])->from(Table::MEMBERS)
            ->where(['digest' => [Members::DIGEST_DAILY, Members::DIGEST_WEEKLY]])->all();

        foreach ($rows as $row) {
            $last = $row['lastDigestAt'] ? DateTimeHelper::toDateTime($row['lastDigestAt']) : null;
            $period = $row['digest'] === Members::DIGEST_WEEKLY ? 7 * 86400 - 3600 : 86400 - 3600;

            if ($row['digest'] === Members::DIGEST_WEEKLY && !$weeklyToday && $last !== null) {
                continue;
            }

            if ($last !== null && ($now->getTimestamp() - $last->getTimestamp()) < $period) {
                continue;
            }

            // Claim this member's digest before sending anything.
            $claimed = Db::update(Table::MEMBERS, ['lastDigestAt' => Db::prepareDateForDb($now)], [
                'id' => $row['id'],
                'lastDigestAt' => $row['lastDigestAt'],
            ], [], false);

            if ($claimed === 0) {
                continue;
            }

            $user = User::find()->id($row['id'])->status(User::STATUS_ACTIVE)->one();

            if ($user === null) {
                continue;
            }

            $since = $last ?? (new DateTime())->modify($row['digest'] === Members::DIGEST_WEEKLY ? '-7 days' : '-1 day');
            $summary = $this->summaryFor($user, $since);

            if ($summary === '') {
                $stats['empty']++;
                continue;
            }

            if ($this->send($user, $summary)) {
                $stats['sent']++;
            }
        }

        return $stats;
    }

    /** The Markdown list of new posts, grouped by topic. Empty when there is nothing. */
    public function summaryFor(User $user, DateTime $since): string
    {
        $plugin = Plugin::getInstance();
        $topicIds = $this->followedTopicIds($user);

        if ($topicIds === []) {
            return '';
        }

        $posts = Post::find()
            ->topicId($topicIds)
            ->visibleTo($user)
            ->status(Post::STATE_LIVE)
            ->postedAfter($since->format(DATE_ATOM))
            ->authorId(['not', $user->id])
            // The newest 200, then back into reading order: capping an ascending query would drop
            // exactly the posts the digest exists to announce.
            ->orderBy(['reunion_posts.postedAt' => SORT_DESC, 'elements.id' => SORT_DESC])
            ->limit(200)
            ->all();
        $posts = array_reverse($posts);

        $groups = [];

        foreach ($posts as $post) {
            $groups[(int)$post->topicId][] = $post;
        }

        $lines = [];

        foreach ($groups as $group) {
            $topic = $group[0]->getTopic();

            if ($topic === null) {
                continue;
            }

            $lines[] = sprintf('**[%s](%s)** — %s', $this->md((string)$topic->title), $group[0]->getUrl(), Craft::t('reunion', '{n, plural, =1{one new post} other{# new posts}}', ['n' => count($group)]));

            foreach (array_slice($group, -3) as $post) {
                $lines[] = sprintf('- %s: %s', $this->md($post->getAuthorName()), $this->md($plugin->content->excerpt((string)$post->bodyHtml, 140)));
            }

            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }

    /** @return int[] topics followed directly or through a followed forum */
    private function followedTopicIds(User $user): array
    {
        $rows = (new Query())->select(['topicId', 'forumId'])->from(Table::SUBSCRIPTIONS)->where(['userId' => $user->id])->all();
        $topicIds = array_map('intval', array_filter(array_column($rows, 'topicId')));
        $forumIds = [];

        foreach (array_filter(array_column($rows, 'forumId')) as $forumId) {
            $forumIds = array_merge($forumIds, Plugin::getInstance()->forums->getSubtreeIds((int)$forumId));
        }

        if ($forumIds !== []) {
            $topicIds = array_merge($topicIds, array_map('intval', (new Query())->select(['id'])->from(Table::TOPICS)
                ->where(['forumId' => array_unique($forumIds)])
                ->andWhere(['>=', 'lastPostAt', Db::prepareDateForDb((new DateTime())->modify('-8 days'))])
                ->column()));
        }

        return array_values(array_unique($topicIds));
    }

    private function md(string $text): string
    {
        return \justinholtweb\reunion\helpers\Markdown::escape($text);
    }

    private function send(User $user, string $summary): bool
    {
        $base = Plugin::getInstance()->getSettings()->getForumPath();

        try {
            return Craft::$app->getMailer()->composeFromKey(Notifications::MESSAGE_DIGEST, [
                'recipientName' => \justinholtweb\reunion\helpers\Markdown::escape((string)($user->getFriendlyName() ?? $user->username)),
                'summary' => $summary,
                'preferencesUrl' => $base !== '' ? UrlHelper::siteUrl($base . '/u/' . rawurlencode((string)$user->username)) : UrlHelper::siteUrl(),
            ])->setTo($user)->send();
        } catch (Throwable $e) {
            Craft::warning('Reunion could not send a digest to user ' . $user->id . ': ' . $e->getMessage(), Plugin::LOG_CATEGORY);

            return false;
        }
    }
}
