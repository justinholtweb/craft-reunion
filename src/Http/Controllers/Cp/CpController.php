<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Cp;

use CraftCms\Cms\Cp\Data\ActionItem;
use CraftCms\Cms\Http\Controllers\Elements\ElementTypeIndexController;
use CraftCms\Cms\Http\Requests\ElementIndexRequest;
use CraftCms\Cms\Http\Responses\CpScreenResponse;
use CraftCms\Cms\Support\DateTimeHelper;
use CraftCms\Cms\User\Elements\User;
use DateTimeInterface;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Inertia\Response as InertiaResponse;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Edition;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Services\Access;
use JustinHoltWeb\Reunion\Services\Reports;
use JustinHoltWeb\Reunion\Support\Table;

use function CraftCms\Cms\action_url;
use function CraftCms\Cms\cp_url;
use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The control panel's reading screens: topics and posts (Craft's own element index), a topic with
 * its moderation tools, members, the report queue and analytics.
 *
 * Every route is behind `accessPlugin-reunion` (routes/cp.php). Writes go to the moderation
 * endpoints at `actions/reunion/moderate/*`, which check access again per element; these screens
 * only decide what to show.
 */
class CpController
{
    /** Posts per page in the topic view. */
    private const int PER_PAGE = 50;

    public function __construct(private readonly Reunion $plugin) {}

    /**
     * `reunion` itself: the first screen this user can use. Moderators land on topics, as in
     * Reunion 5; a forum manager or analyst who moderates nothing lands on their own screen.
     */
    public function index(): RedirectResponse
    {
        $me = $this->me();

        $path = match (true) {
            $this->plugin->access->isModerator($me) => 'reunion/topics',
            $me->can(Access::PERMISSION_MANAGE_FORUMS) => 'reunion/forums',
            $me->can(Access::PERMISSION_MANAGE_MEMBERS) => 'reunion/members',
            $me->can(Access::PERMISSION_VIEW_ANALYTICS) => 'reunion/analytics',
            default => abort(403),
        };

        return redirect(cp_url($path));
    }

    /** Craft's element index for topics, for moderators. TopicQuery limits it to their forums. */
    public function topics(ElementIndexRequest $request): InertiaResponse
    {
        $this->requireModerator();

        return $this->elementIndex($request);
    }

    /** Craft's element index for posts, for moderators. PostQuery limits it to their forums. */
    public function posts(ElementIndexRequest $request): InertiaResponse
    {
        $this->requireModerator();

        return $this->elementIndex($request);
    }

    /** A topic and its posts, every state included, with the moderation tools. */
    public function topic(Request $request, int $topicId): CpScreenResponse
    {
        $me = $this->me();
        $access = $this->plugin->access;
        $topic = Topic::find()->id($topicId)->status(null)->trashed(null)->one();

        abort_unless($topic instanceof Topic, 404);

        $forum = $topic->getForum();
        abort_unless($access->canModerate($forum, $me), 403);

        $page = max(1, $request->integer('page', 1));
        $query = Post::find()->topicId($topic->id)->status(null)->trashed(null);
        $total = (clone $query)->count();
        $pages = max(1, (int) ceil($total / self::PER_PAGE));
        $page = min($page, $pages);

        /** @var list<Post> $posts */
        $posts = $query->threadOrder()->offset(($page - 1) * self::PER_PAGE)->limit(self::PER_PAGE)->all();
        $postIds = array_map(static fn (Post $p) => (int) $p->id, $posts);

        $edits = $postIds === [] ? [] : DB::table(Table::POST_EDITS)
            ->select(['postId', DB::raw('COUNT(*) as n')])
            ->whereIn('postId', $postIds)
            ->groupBy('postId')
            ->pluck('n', 'postId')
            ->map(static fn ($n) => (int) $n)
            ->all();

        $moveTargets = [];

        foreach ($this->plugin->forums->getTopicForums() as $target) {
            $moveTargets[] = ['value' => $target->id, 'label' => str_repeat('— ', $target->getDepth()).$target->name];
        }

        $here = 'reunion/topics/'.$topic->id.($page > 1 ? '?page='.$page : '');
        $response = new CpScreenResponse()
            ->title((string) $topic->title)
            ->selectedSubnavItem('topics')
            ->crumbs([
                new ActionItem()->label('Reunion')->href(cp_url('reunion')),
                new ActionItem()->label(t('Topics', category: 'reunion'))->href(cp_url('reunion/topics')),
            ])
            ->contentTemplate('reunion/topics/_view', [
                'topic' => $topic,
                'forum' => $forum,
                'posts' => $posts,
                'page' => $page,
                'pages' => $pages,
                'moveTargets' => $moveTargets,
                'canPinEverywhere' => $access->canModerateEverywhere($me),
                'edits' => $edits,
                'here' => $here,
                'actions' => $this->moderationActions(),
            ]);

        if (($url = $topic->getUrl()) !== null && ! $topic->trashed) {
            $response->additionalButtonsHtml(sprintf(
                '<a class="reunion-btn" href="%s" target="_blank" rel="noopener">%s</a>',
                e($url),
                e(t('View on site', category: 'reunion')),
            ));
        }

        return $response;
    }

    /** Find members to ban or trust, the ban list, and the most active members. */
    public function members(Request $request): CpScreenResponse
    {
        $me = $this->me();
        $access = $this->plugin->access;

        abort_unless($me->can(Access::PERMISSION_MANAGE_MEMBERS) || $access->isModerator($me), 403);

        $members = $this->plugin->members;
        $q = trim((string) $request->query('q', ''));
        $found = null;

        if ($q !== '') {
            /** @var list<User> $users */
            $users = User::find()->search($q)->status(null)->limit(20)->all();
            $members->preload(array_map(static fn (User $u) => (int) $u->id, $users));
            $found = [];

            foreach ($users as $user) {
                $row = (array) $members->getRow((int) $user->id);
                $found[] = [
                    'user' => $user,
                    'postCount' => (int) ($row['postCount'] ?? 0),
                    'trustLabel' => self::trustLabel($members->trustLevel($user)),
                    'banned' => $members->isBanned($user),
                ];
            }
        }

        $bans = array_map(static fn ($row) => (array) $row, [...$members->getBans()]);
        $top = DB::table(Table::MEMBERS)->orderByDesc('postCount')->limit(15)->get()->map(static fn ($row) => (array) $row)->all();
        $names = $this->usernames([...array_column($bans, 'userId'), ...array_column($top, 'id')]);

        $here = 'reunion/members'.($q !== '' ? '?q='.rawurlencode($q) : '');

        return new CpScreenResponse()
            ->title(t('Members', category: 'reunion'))
            ->selectedSubnavItem('members')
            ->contentTemplate('reunion/members/_index', [
                'q' => $q,
                'found' => $found,
                'bans' => array_map(static fn (array $ban) => [
                    'userId' => (int) $ban['userId'],
                    'username' => $names[(int) $ban['userId']] ?? (string) $ban['userId'],
                    'reason' => $ban['reason'] ?? null,
                    'expiresAt' => self::date($ban['expiresAt'] ?? null),
                ], $bans),
                'top' => array_map(static fn (array $row) => [
                    'username' => $names[(int) $row['id']] ?? (string) $row['id'],
                    'postCount' => (int) ($row['postCount'] ?? 0),
                    'topicCount' => (int) ($row['topicCount'] ?? 0),
                    'lastPostAt' => self::date($row['lastPostAt'] ?? null),
                ], $top),
                'canSetTrust' => $this->plugin->allows('trustLevels') && $access->canModerateEverywhere($me),
                'here' => $here,
                'actions' => $this->moderationActions(),
            ]);
    }

    /** Open reports (Pro), for the forums this moderator moderates. */
    public function reports(): CpScreenResponse
    {
        $this->requireModerator();
        $available = $this->plugin->allows('reports');
        $reportQueue = [];

        if ($available) {
            foreach ($this->plugin->reports->queue($this->me()) as $item) {
                $item = (array) $item;
                $reportQueue[] = [
                    'post' => $item['post'],
                    'reports' => array_map(static function ($report): array {
                        $report = (array) $report;
                        $report['dateCreated'] = self::date($report['dateCreated'] ?? null);

                        return $report;
                    }, [...$item['reports']]),
                ];
            }
        }

        return new CpScreenResponse()
            ->title(t('Reports', category: 'reunion'))
            ->selectedSubnavItem('reports')
            ->contentTemplate('reunion/reports/_index', [
                'available' => $available,
                'reportQueue' => $reportQueue,
                'reasons' => Reports::reasons(),
                'proFeatures' => Edition::proFeatures(),
                'actions' => $this->moderationActions(),
            ]);
    }

    /** Posting activity over 7, 30 or 90 days (Pro). The route checks the analytics permission. */
    public function analytics(Request $request): CpScreenResponse
    {
        $days = $request->integer('days', 30);
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;
        $available = $this->plugin->allows('analytics');

        return new CpScreenResponse()
            ->title(t('Analytics', category: 'reunion'))
            ->selectedSubnavItem('analytics')
            ->contentTemplate('reunion/analytics/_index', [
                'available' => $available,
                'stats' => $available ? $this->plugin->analytics->overview($days) : null,
                'days' => $days,
                'proFeatures' => Edition::proFeatures(),
            ]);
    }

    // -------------------------------------------------------------------------

    /**
     * The moderation endpoints these screens post to. They belong to the front end's
     * `routes/actions.php` and keep Reunion 5's paths and parameters.
     *
     * @return array<string, string>
     */
    private function moderationActions(): array
    {
        return [
            'state' => action_url('reunion/moderate/state'),
            'close' => action_url('reunion/moderate/close'),
            'stick' => action_url('reunion/moderate/stick'),
            'move' => action_url('reunion/moderate/move'),
            'trash' => action_url('reunion/moderate/trash'),
            'restore' => action_url('reunion/moderate/restore'),
            'ban' => action_url('reunion/moderate/ban'),
            'unban' => action_url('reunion/moderate/unban'),
            'trust' => action_url('reunion/moderate/trust'),
            'resolve' => action_url('reunion/moderate/resolve-report'),
        ];
    }

    /**
     * Usernames by ID, trashed and inactive users included.
     *
     * @param  list<mixed>  $ids
     * @return array<int, string>
     */
    private function usernames(array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map('intval', $ids))));

        if ($ids === []) {
            return [];
        }

        $names = [];

        /** @var User $user */
        foreach (User::find()->id($ids)->status(null)->all() as $user) {
            $names[(int) $user->id] = (string) $user->username;
        }

        return $names;
    }

    private static function date(mixed $value): ?DateTimeInterface
    {
        if ($value === null || $value === '') {
            return null;
        }

        return DateTimeHelper::toDateTime($value) ?: null;
    }

    private static function trustLabel(int $level): string
    {
        return match ($level) {
            0 => t('New', category: 'reunion'),
            1 => t('Member', category: 'reunion'),
            2 => t('Regular', category: 'reunion'),
            default => t('Leader', category: 'reunion'),
        };
    }

    /** Craft's generic index; the route's `elementType` default names the element type. */
    private function elementIndex(ElementIndexRequest $request): InertiaResponse
    {
        $index = new ElementTypeIndexController;

        return $index($request);
    }

    private function requireModerator(): void
    {
        abort_unless($this->plugin->access->isModerator($this->me()), 403);
    }

    private function me(): User
    {
        return currentUserElement() ?? abort(403);
    }
}
