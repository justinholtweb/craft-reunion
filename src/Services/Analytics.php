<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use DateTime;
use DateTimeInterface;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Table;

/**
 * The numbers a community manager asks for (Pro).
 *
 * Everything that buckets by date groups in PHP rather than with `DATE()`, which MySQL, Postgres
 * and SQLite each spell differently — and the buckets are days in the site's time zone, which SQL
 * on UTC columns can't produce portably anyway. The SQL here is plain counts, `MIN()` and joins.
 */
class Analytics
{
    /** @return array<string, mixed> */
    public function overview(int $days = 30): array
    {
        $since = new DateTime()->modify("-{$days} days")->setTime(0, 0);
        $sinceDb = (string) Query::prepareDateForDb($since);

        $postDates = $this->livePosts()->where('postedAt', '>=', $sinceDb)->pluck('postedAt')->all();
        $perDay = [];

        for ($i = $days - 1; $i >= 0; $i--) {
            $perDay[new DateTime()->modify("-{$i} days")->format('Y-m-d')] = 0;
        }

        foreach ($postDates as $date) {
            // Read as UTC, returned in the system time zone.
            $local = DateTimeHelper::toDateTime($date);

            if ($local instanceof DateTimeInterface && isset($perDay[$key = $local->format('Y-m-d')])) {
                $perDay[$key]++;
            }
        }

        $liveTopics = fn () => DB::table(Table::TOPICS)->where('state', Topic::STATE_LIVE)->where('isTrashed', false);

        return [
            'days' => $days,
            'posts' => count($postDates),
            'perDay' => $perDay,
            'maxPerDay' => max(1, ...array_values($perDay ?: [0])),
            'newTopics' => $liveTopics()->where('postedAt', '>=', $sinceDb)->count(),
            'activeMembers' => $this->livePosts()->where('postedAt', '>=', $sinceDb)->distinct()->count('authorId'),
            'unanswered' => $liveTopics()->where('postCount', '<=', 1)->count(),
            'held' => DB::table(Table::POSTS)->where('state', Post::STATE_PENDING)->where('isTrashed', false)->count()
                + DB::table(Table::TOPICS)->where('state', Topic::STATE_PENDING)->where('isTrashed', false)->count(),
            'medianFirstReplyMinutes' => $this->medianFirstReplyMinutes($sinceDb),
            'topForums' => $this->topForums($sinceDb),
            'topTopics' => Topic::find()->status(Topic::STATE_LIVE)->activeAfter($since->format(DATE_ATOM))
                ->orderBy('reunion_topics.postCount', 'desc')->limit(5)->all(),
        ];
    }

    private function livePosts(): Builder
    {
        return DB::table(Table::POSTS)->where('state', Post::STATE_LIVE)->where('isTrashed', false);
    }

    private function medianFirstReplyMinutes(string $sinceDb): ?int
    {
        $grammar = DB::connection()->getQueryGrammar();
        $rows = DB::table(Table::TOPICS.' as t')
            ->join(Table::POSTS.' as p', static function ($join): void {
                $join->on('p.topicId', '=', 't.id')
                    ->where('p.position', '>', 1)
                    ->where('p.state', '=', Post::STATE_LIVE)
                    ->where('p.isTrashed', '=', false);
            })
            // The alias is quoted: Postgres folds a bare camelCase alias to lower case.
            ->select(['t.postedAt', DB::raw('MIN('.$grammar->wrap('p.postedAt').') as '.$grammar->wrap('replyAt'))])
            ->where('t.state', Topic::STATE_LIVE)
            ->where('t.isTrashed', false)
            ->where('t.postedAt', '>=', $sinceDb)
            ->groupBy('t.id', 't.postedAt')
            ->limit(1000)
            ->get();

        $minutes = [];

        foreach ($rows as $row) {
            $reply = DateTimeHelper::toDateTime($row->replyAt);
            $posted = DateTimeHelper::toDateTime($row->postedAt);

            if ($reply instanceof DateTimeInterface && $posted instanceof DateTimeInterface) {
                $minutes[] = max(0, (int) round(($reply->getTimestamp() - $posted->getTimestamp()) / 60));
            }
        }

        if ($minutes === []) {
            return null;
        }

        sort($minutes);
        $mid = intdiv(count($minutes), 2);

        return count($minutes) % 2 ? $minutes[$mid] : intdiv($minutes[$mid - 1] + $minutes[$mid], 2);
    }

    /** @return list<array{forum: Forum, posts: int}> */
    private function topForums(string $sinceDb): array
    {
        $rows = DB::table(Table::POSTS.' as p')
            ->join(Table::TOPICS.' as t', 't.id', '=', 'p.topicId')
            ->select(['t.forumId', DB::raw('COUNT(*) as n')])
            ->where('p.state', Post::STATE_LIVE)
            ->where('p.isTrashed', false)
            ->where('t.isTrashed', false)
            ->where('p.postedAt', '>=', $sinceDb)
            ->groupBy('t.forumId')
            ->orderByDesc('n')
            ->limit(5)
            ->get();

        $forums = Reunion::getInstance()->forums;
        $out = [];

        foreach ($rows as $row) {
            if (($forum = $forums->getForumById((int) $row->forumId)) !== null) {
                $out[] = ['forum' => $forum, 'posts' => (int) $row->n];
            }
        }

        return $out;
    }
}
