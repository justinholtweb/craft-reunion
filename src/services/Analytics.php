<?php

declare(strict_types=1);

namespace justinholtweb\reunion\services;

use craft\base\Component;
use craft\db\Query;
use craft\helpers\DateTimeHelper;
use craft\helpers\Db;
use DateTime;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;

/**
 * The numbers a community manager asks for (Pro). Everything groups in PHP rather than with
 * `DATE()`, which MySQL and Postgres spell differently.
 */
class Analytics extends Component
{
    /** @return array<string, mixed> */
    public function overview(int $days = 30): array
    {
        $since = (new DateTime())->modify("-{$days} days")->setTime(0, 0);
        $sinceDb = Db::prepareDateForDb($since);
        $live = ['state' => Post::STATE_LIVE, 'isTrashed' => false];

        $postDates = (new Query())->select(['postedAt'])->from(Table::POSTS)->where($live)->andWhere(['>=', 'postedAt', $sinceDb])->column();
        $perDay = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $perDay[(new DateTime())->modify("-{$i} days")->format('Y-m-d')] = 0;
        }

        foreach ($postDates as $date) {
            $key = DateTimeHelper::toDateTime($date)->setTimezone(new \DateTimeZone(\Craft::$app->getTimeZone()))->format('Y-m-d');

            if (isset($perDay[$key])) {
                $perDay[$key]++;
            }
        }

        $topicsLive = ['state' => Topic::STATE_LIVE, 'isTrashed' => false];

        return [
            'days' => $days,
            'posts' => count($postDates),
            'perDay' => $perDay,
            'maxPerDay' => max(1, ...array_values($perDay ?: [0])),
            'newTopics' => (int)(new Query())->from(Table::TOPICS)->where($topicsLive)->andWhere(['>=', 'postedAt', $sinceDb])->count(),
            'activeMembers' => (int)(new Query())->from(Table::POSTS)->where($live)->andWhere(['>=', 'postedAt', $sinceDb])->count('DISTINCT [[authorId]]'),
            'unanswered' => (int)(new Query())->from(Table::TOPICS)->where($topicsLive)->andWhere(['<=', 'postCount', 1])->count(),
            'held' => (int)(new Query())->from(Table::POSTS)->where(['state' => Post::STATE_PENDING, 'isTrashed' => false])->count()
                + (int)(new Query())->from(Table::TOPICS)->where(['state' => Topic::STATE_PENDING, 'isTrashed' => false])->count(),
            'medianFirstReplyMinutes' => $this->medianFirstReplyMinutes($sinceDb),
            'topForums' => $this->topForums($sinceDb),
            'topTopics' => Topic::find()->status(Topic::STATE_LIVE)->activeAfter($since->format(DATE_ATOM))
                ->orderBy(['reunion_topics.postCount' => SORT_DESC])->limit(5)->all(),
        ];
    }

    private function medianFirstReplyMinutes(string $sinceDb): ?int
    {
        $rows = (new Query())
            ->select(['t.postedAt', 'replyAt' => 'MIN([[p.postedAt]])'])
            ->from(['t' => Table::TOPICS])
            ->innerJoin(['p' => Table::POSTS], '[[p.topicId]] = [[t.id]] AND [[p.position]] > 1 AND [[p.state]] = :live AND [[p.isTrashed]] = :no', [':live' => Post::STATE_LIVE, ':no' => false])
            ->where(['t.state' => Topic::STATE_LIVE, 't.isTrashed' => false])
            ->andWhere(['>=', 't.postedAt', $sinceDb])
            ->groupBy(['t.id', 't.postedAt'])
            ->limit(1000)
            ->all();

        $minutes = [];

        foreach ($rows as $row) {
            $minutes[] = max(0, (int)round((DateTimeHelper::toDateTime($row['replyAt'])->getTimestamp() - DateTimeHelper::toDateTime($row['postedAt'])->getTimestamp()) / 60));
        }

        if ($minutes === []) {
            return null;
        }

        sort($minutes);
        $mid = intdiv(count($minutes), 2);

        return count($minutes) % 2 ? $minutes[$mid] : intdiv($minutes[$mid - 1] + $minutes[$mid], 2);
    }

    /** @return array<int, array{forum: \justinholtweb\reunion\models\Forum, posts: int}> */
    private function topForums(string $sinceDb): array
    {
        $rows = (new Query())
            ->select(['t.forumId', 'n' => 'COUNT(*)'])
            ->from(['p' => Table::POSTS])
            ->innerJoin(['t' => Table::TOPICS], '[[t.id]] = [[p.topicId]]')
            ->where(['p.state' => Post::STATE_LIVE, 'p.isTrashed' => false, 't.isTrashed' => false])
            ->andWhere(['>=', 'p.postedAt', $sinceDb])
            ->groupBy(['t.forumId'])
            ->orderBy(['n' => SORT_DESC])
            ->limit(5)
            ->all();

        $forums = Plugin::getInstance()->forums;
        $out = [];

        foreach ($rows as $row) {
            if (($forum = $forums->getForumById((int)$row['forumId'])) !== null) {
                $out[] = ['forum' => $forum, 'posts' => (int)$row['n']];
            }
        }

        return $out;
    }
}
