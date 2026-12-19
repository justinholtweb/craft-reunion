<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Services;

use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\Support\Query;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use DateTime;
use DateTimeInterface;
use Illuminate\Support\Facades\DB;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Db as ReunionDb;
use JustinHoltWeb\Reunion\Support\Markdown;
use JustinHoltWeb\Reunion\Support\Table;

use function CraftCms\Cms\t;

/**
 * Subscription digests (Pro): instead of one email per post, one email a day or a week listing
 * the new posts in everything the member follows.
 *
 * `lastDigestAt` per member is the cursor, and it is advanced **before** the email goes, by a
 * conditional update on the value just read — so two runners overlapping (the scheduler plus the
 * web fallback) send one digest, and a crash mid-send loses one digest rather than repeating it
 * forever. Access is checked per post against the member, at send time.
 */
class Digest
{
    /** @return array{sent: int, empty: int} */
    public function sendDue(?DateTime $now = null): array
    {
        $plugin = Reunion::getInstance();
        $stats = ['sent' => 0, 'empty' => 0];

        if (! Edition::allowsDigests($plugin->isPro())) {
            return $stats;
        }

        $now ??= new DateTime;
        $weeklyToday = (int) $now->format('N') === $plugin->getSettings()->digestWeekday;

        $rows = DB::table(Table::MEMBERS)
            ->select(['id', 'digest', 'lastDigestAt'])
            ->whereIn('digest', [Members::DIGEST_DAILY, Members::DIGEST_WEEKLY])
            ->get();

        foreach ($rows as $row) {
            $last = $row->lastDigestAt ? DateTimeHelper::toDateTime($row->lastDigestAt) : null;
            $last = $last instanceof DateTimeInterface ? $last : null;
            $period = $row->digest === Members::DIGEST_WEEKLY ? 7 * 86400 - 3600 : 86400 - 3600;

            if ($row->digest === Members::DIGEST_WEEKLY && ! $weeklyToday && $last !== null) {
                continue;
            }

            if ($last !== null && ($now->getTimestamp() - $last->getTimestamp()) < $period) {
                continue;
            }

            // Claim this member's digest before sending anything.
            $claim = DB::table(Table::MEMBERS)->where('id', $row->id);
            $row->lastDigestAt === null ? $claim->whereNull('lastDigestAt') : $claim->where('lastDigestAt', $row->lastDigestAt);
            $claimed = $claim->update(['lastDigestAt' => Query::prepareDateForDb($now), 'dateUpdated' => ReunionDb::now()]);

            if ($claimed === 0) {
                continue;
            }

            $user = User::find()->id((int) $row->id)->status(User::STATUS_ACTIVE)->one();

            if (! $user instanceof User) {
                continue;
            }

            $since = $last ?? new DateTime()->modify($row->digest === Members::DIGEST_WEEKLY ? '-7 days' : '-1 day');
            $summary = $this->summaryFor($user, DateTime::createFromInterface($since));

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
        $plugin = Reunion::getInstance();
        $topicIds = $this->followedTopicIds($user);

        if ($topicIds === []) {
            return '';
        }

        /** @var list<Post> $posts */
        $posts = Post::find()
            ->topicId($topicIds)
            ->visibleTo($user)
            ->status(Post::STATE_LIVE)
            ->postedAfter($since->format(DATE_ATOM))
            ->authorId('not '.(int) $user->id)
            // The newest 200, then back into reading order: capping an ascending query would drop
            // exactly the posts the digest exists to announce.
            ->orderBy('reunion_posts.postedAt', 'desc')
            ->orderBy('elements.id', 'desc')
            ->limit(200)
            ->all();
        $posts = array_reverse($posts);

        $groups = [];

        foreach ($posts as $post) {
            $groups[(int) $post->topicId][] = $post;
        }

        $lines = [];

        foreach ($groups as $group) {
            $topic = $group[0]->getTopic();

            if ($topic === null) {
                continue;
            }

            $lines[] = sprintf(
                '**[%s](%s)** — %s',
                Markdown::escape((string) $topic->title),
                $group[0]->getUrl(),
                t('{n, plural, =1{one new post} other{# new posts}}', ['n' => count($group)], category: 'reunion'),
            );

            foreach (array_slice($group, -3) as $post) {
                $lines[] = sprintf('- %s: %s', Markdown::escape($post->getAuthorName()), Markdown::escape($plugin->content->excerpt((string) $post->bodyHtml, 140)));
            }

            $lines[] = '';
        }

        return trim(implode("\n", $lines));
    }

    /** @return list<int> topics followed directly or through a followed forum */
    private function followedTopicIds(User $user): array
    {
        $rows = DB::table(Table::SUBSCRIPTIONS)->select(['topicId', 'forumId'])->where('userId', $user->id)->get();
        $topicIds = array_map('intval', array_filter($rows->pluck('topicId')->all()));
        $forumIds = [];

        foreach (array_filter($rows->pluck('forumId')->all()) as $forumId) {
            $forumIds = array_merge($forumIds, Reunion::getInstance()->forums->getSubtreeIds((int) $forumId));
        }

        if ($forumIds !== []) {
            $topicIds = array_merge($topicIds, array_map('intval', DB::table(Table::TOPICS)
                ->whereIn('forumId', array_values(array_unique($forumIds)))
                ->where('lastPostAt', '>=', Query::prepareDateForDb(new DateTime()->modify('-8 days')))
                ->pluck('id')
                ->all()));
        }

        return array_values(array_unique($topicIds));
    }

    private function send(User $user, string $summary): bool
    {
        $base = Reunion::getInstance()->getSettings()->getForumPath();

        return Reunion::getInstance()->notifications->sendMessage(Notifications::MESSAGE_DIGEST, $user, [
            'recipientName' => Markdown::escape((string) ($user->getFriendlyName() ?? $user->username)),
            'summary' => $summary,
            'preferencesUrl' => $base !== '' ? Url::siteUrl($base.'/u/'.rawurlencode((string) $user->username)) : Url::siteUrl(),
        ]);
    }
}
