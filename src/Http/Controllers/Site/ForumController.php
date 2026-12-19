<?php

declare(strict_types=1);

namespace JustinHoltWeb\Reunion\Http\Controllers\Site;

use CraftCms\Cms\Database\Table as CraftTable;
use CraftCms\Cms\Support\Url;
use CraftCms\Cms\User\Elements\User;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\ViewErrorBag;
use JustinHoltWeb\Reunion\Elements\Post;
use JustinHoltWeb\Reunion\Elements\Topic;
use JustinHoltWeb\Reunion\Models\Forum;
use JustinHoltWeb\Reunion\Reunion;
use JustinHoltWeb\Reunion\Support\Table;
use JustinHoltWeb\Reunion\Support\Templates;
use JustinHoltWeb\Reunion\Variables\ReunionVariable;

use function CraftCms\Cms\currentUserElement;
use function CraftCms\Cms\t;

/**
 * The front-end pages: reading only. Every write is a POST to {@see PostController} or
 * {@see ModerateController}.
 *
 * Anything the visitor cannot read is a 404, not a 403 — a private forum's existence is itself
 * private. The one exception is a members-only forum seen by a guest, where Craft's login
 * redirect is more useful than a dead end.
 *
 * The routes exist only while the `forumPath` setting is set (`routes/web.php`), which replaces
 * Reunion 5's `beforeAction()` check.
 */
class ForumController
{
    /**
     * The session key a failed write leaves the form's state under: `values`, `errors`, `refusal`.
     * Flashed, so it lives exactly one request — the page the failure redirects back to.
     */
    public const string DRAFT_KEY = 'reunion_draft';

    /** The topics this session has already counted a view for. */
    private const string VIEWED_KEY = 'reunion_viewed';

    private function me(): ?User
    {
        return currentUserElement();
    }

    private function requireLogin(): User
    {
        return $this->me() ?? throw new AuthenticationException;
    }

    /**
     * Render a page in the layout. `pageTitle` and `noindex` are passed from here: a value the
     * content template `{% set %}`s can't reach the layout, which renders separately.
     *
     * @param  array<string, mixed>  $variables
     */
    private function page(string $template, array $variables): Response
    {
        Reunion::getInstance()->access->reset();

        $html = Templates::page($template, $variables + [
            'me' => $this->me(),
            'draft' => $this->draft(),
            'settings' => Reunion::getInstance()->getSettings(),
            // The `loginUrl` global is null on sites without a front-end login page.
            'loginUrl' => app(ReunionVariable::class)->loginUrl(),
        ]);

        return response($html);
    }

    /**
     * What a failed submission left behind for its form: Reunion 5's draft (`draft.values`,
     * `draft.errors`, `draft.refusal`), rebuilt from Laravel's flashed old input and error bag
     * so `old('body')` and `errors` work in overrides too.
     *
     * @return array<string, mixed>
     */
    private function draft(): array
    {
        $session = session();
        $draft = $session->get(self::DRAFT_KEY);

        if (! is_array($draft)) {
            return [];
        }

        $errors = $session->get('errors');

        return [
            'values' => (array) $session->getOldInput(),
            'errors' => $errors instanceof ViewErrorBag ? $errors->getBag('default')->getMessages() : [],
            'refusal' => $draft['refusal'] ?? null,
        ];
    }

    private function pageParam(Request $request): int
    {
        return max(1, min(100000, (int) $request->query('page', '1')));
    }

    /** Guests get the login redirect for a members-only forum; everybody else a 404. */
    private function denyForum(?Forum $forum): never
    {
        if ($forum !== null && $forum->enabled && $this->me() === null && $forum->readAccess !== Forum::READ_RESTRICTED) {
            throw new AuthenticationException;
        }

        abort(404);
    }

    // Index
    // -------------------------------------------------------------------------

    public function index(): Response
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $access = $plugin->access;
        $roots = array_values(array_filter($plugin->forums->getRootForums(), static fn (Forum $f) => $access->canView($f, $me)));

        return $this->page('index', [
            'pageTitle' => t('Forums', category: 'reunion'),
            'forums' => $roots,
            'latest' => Topic::find()->visibleTo($me)->status(Topic::STATE_LIVE)->orderByDesc('reunion_topics.lastPostAt')->limit(5)->all(),
        ]);
    }

    // A forum
    // -------------------------------------------------------------------------

    public function forum(Request $request, string $slug): Response
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $forum = $plugin->forums->getForumBySlug($slug);

        if ($forum === null || ! $plugin->access->canView($forum, $me)) {
            $this->denyForum($forum);
        }

        $perPage = $plugin->getSettings()->topicsPerPage;
        $page = $this->pageParam($request);
        $query = Topic::find()->forumId($forum->id)->visibleTo($me)->forumOrder();
        $total = $forum->getIsCategory() ? 0 : (clone $query)->count();
        /** @var list<Topic> $topics */
        $topics = $forum->getIsCategory() ? [] : $query->offset(($page - 1) * $perPage)->limit($perPage)->all();

        // Pinned-everywhere topics from other forums lead the first page.
        /** @var list<Topic> $pinned */
        $pinned = $page === 1 && ! $forum->getIsCategory()
            ? Topic::find()->visibleTo($me)->stickiness(Topic::STICKY_GLOBAL)->forumId(['not', $forum->id])->status(Topic::STATE_LIVE)->limit(5)->all()
            : [];

        $this->preloadAuthors(array_merge($topics, $pinned));

        return $this->page('forum', [
            'pageTitle' => $forum->name,
            'forum' => $forum,
            'children' => $forum->getVisibleChildren(),
            'topics' => $topics,
            'pinned' => $pinned,
            'reads' => $plugin->reads->positions($me, array_merge($topics, $pinned)),
            'pageInfo' => $this->pageInfo($page, $perPage, $total, (string) $forum->getUrl()),
            'canStart' => $plugin->access->canStartTopic($forum, $me),
            'canModerate' => $plugin->access->canModerate($forum, $me),
            'subscribed' => $plugin->subscriptions->isSubscribedToForum($me, $forum),
        ]);
    }

    // A topic
    // -------------------------------------------------------------------------

    public function topic(Request $request, string $topicId, ?string $slug = null): Response|RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        /** @var Topic|null $topic */
        $topic = Topic::find()->id((int) $topicId)->status(null)->trashed(null)->one();

        if ($topic === null) {
            abort(404);
        }

        // A merged topic redirects to where its posts went.
        if ($topic->mergedIntoId !== null && ($topic->trashed || $topic->isTrashed)) {
            /** @var Topic|null $target */
            $target = Topic::find()->id($topic->mergedIntoId)->status(null)->one();

            if ($target !== null && $plugin->access->canViewTopic($target, $me)) {
                return redirect((string) $target->getUrl(), 301);
            }
        }

        if (! $plugin->access->canViewTopic($topic, $me)) {
            $this->denyForum($topic->getForum());
        }

        if ($slug !== null && $slug !== '' && $slug !== $topic->slug) {
            return redirect((string) $topic->getPageUrl($this->pageParam($request)), 301);
        }

        $perPage = $plugin->getSettings()->postsPerPage;
        $baseQuery = Post::find()->topicId($topic->id)->visibleTo($me);

        if ($me !== null && $plugin->access->canModerate($topic->getForum(), $me)) {
            // Moderators see the held and spammed posts of a topic in place, marked.
            $baseQuery = Post::find()->topicId($topic->id)->status(null);
        }

        if ($request->query('unread') && $me !== null) {
            $read = $plugin->reads->lastReadPosition($me, $topic);
            $before = (clone $baseQuery)->where('reunion_posts.position', '<=', $read)->count();

            return redirect((string) $topic->getPageUrl(intdiv($before, $perPage) + 1).'#unread');
        }

        $page = $this->pageParam($request);
        $total = (clone $baseQuery)->count();
        /** @var list<Post> $posts */
        $posts = $baseQuery->threadOrder()->offset(($page - 1) * $perPage)->limit($perPage)->all();

        foreach ($posts as $post) {
            $post->setTopic($topic);
        }

        $this->preloadAuthors($posts);
        $plugin->members->preload(array_map(static fn (Post $p) => (int) $p->authorId, $posts));

        $lastRead = $me !== null ? $plugin->reads->lastReadPosition($me, $topic) : 0;

        if ($me !== null && $posts !== []) {
            $plugin->reads->markRead($me, $topic, max(array_map(static fn (Post $p) => $p->position, $posts)));
        }

        $this->countView($topic);

        return $this->page('topic', [
            'pageTitle' => $topic->title,
            'noindex' => $topic->state !== Topic::STATE_LIVE,
            'topic' => $topic,
            'forum' => $topic->getForum(),
            'posts' => $posts,
            'lastRead' => $lastRead,
            'pageInfo' => $this->pageInfo($page, $perPage, $total, (string) $topic->getUrl()),
            'canReply' => $plugin->access->canReply($topic, $me),
            'canModerate' => $plugin->access->canModerate($topic->getForum(), $me),
            'subscribed' => $plugin->subscriptions->isSubscribedToTopic($me, $topic),
            'favourite' => $plugin->subscriptions->isFavourite($me, $topic),
            'reactions' => $plugin->reactions->summaries($posts, $me),
            'attachments' => $plugin->attachments->forPosts($posts),
            'poll' => $plugin->polls->forTopic($topic, $me),
            'quote' => $this->quoteFor($request, $topic, $me),
            'moveTargets' => $plugin->access->canModerate($topic->getForum(), $me) ? $plugin->forums->getTopicForums() : [],
        ]);
    }

    /** `?quote=<postId>` pre-fills the reply box. Only from a post the viewer can see. */
    private function quoteFor(Request $request, Topic $topic, ?User $me): string
    {
        $postId = (int) $request->query('quote');

        if ($postId <= 0) {
            return '';
        }

        /** @var Post|null $post */
        $post = Post::find()->id($postId)->topicId($topic->id)->visibleTo($me)->one();

        return $post !== null ? $post->getQuoteSource() : '';
    }

    /** One view per topic per session. The counter is a SQL increment, never a read-modify-write. */
    private function countView(Topic $topic): void
    {
        $session = session();
        $seen = (array) $session->get(self::VIEWED_KEY, []);

        if (isset($seen[$topic->id])) {
            return;
        }

        $seen[$topic->id] = true;
        $session->put(self::VIEWED_KEY, array_slice($seen, -200, null, true));
        DB::table(Table::TOPICS)->where('id', $topic->id)->increment('viewCount');
    }

    /** The permalink: whichever page the post is on today. */
    public function post(string $postId): RedirectResponse
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        /** @var Post|null $post */
        $post = Post::find()->id((int) $postId)->status(null)->one();

        if ($post === null || ! $plugin->access->canViewPost($post, $me)) {
            abort(404);
        }

        $topic = $post->getTopic();
        $query = $me !== null && $plugin->access->canModerate($topic?->getForum(), $me)
            ? Post::find()->topicId($post->topicId)->status(null)
            : Post::find()->topicId($post->topicId)->visibleTo($me);
        $before = $query->where('reunion_posts.position', '<', $post->position)->count();
        $page = intdiv($before, max(1, $plugin->getSettings()->postsPerPage)) + 1;

        return redirect($topic?->getPageUrl($page).'#post-'.$post->id);
    }

    // People
    // -------------------------------------------------------------------------

    public function profile(Request $request, string $username): Response
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $member = $plugin->members->getUserByUsername($username);

        if ($member === null) {
            abort(404);
        }

        $isSelf = $me !== null && $me->id === $member->id;
        $tab = (string) $request->query('tab', 'posts');

        $topics = Topic::find()->authorId($member->id)->visibleTo($me)->status(Topic::STATE_LIVE)->orderByDesc('reunion_topics.postedAt')->limit(10)->all();
        $posts = Post::find()->authorId($member->id)->visibleTo($me)->status(Post::STATE_LIVE)->orderByDesc('reunion_posts.postedAt')->limit(15)->all();

        return $this->page('profile', [
            'pageTitle' => $member->getFriendlyName(),
            'member' => $member,
            'stats' => $plugin->members->getRow((int) $member->id),
            'trust' => $plugin->members->trustLevel($member),
            'isSelf' => $isSelf,
            'tab' => $tab,
            'topics' => $topics,
            'posts' => $posts,
            'favourites' => $plugin->subscriptions->favourites($member, $me, 25),
            'subscribedTopics' => $isSelf ? $plugin->subscriptions->subscribedTopics($member) : [],
            'subscribedForums' => $isSelf ? $plugin->subscriptions->subscribedForums($member) : [],
            'banned' => $plugin->members->isBanned($member),
            'canBan' => $me !== null && $plugin->access->isModerator($me) && ! $member->admin && ! $isSelf,
            'memberzUrl' => $plugin->integrations->memberzProfileUrl($member),
            'canMessage' => $plugin->integrations->canMessage($me, $member),
        ]);
    }

    // Search
    // -------------------------------------------------------------------------

    public function search(Request $request): Response
    {
        $plugin = Reunion::getInstance();
        $me = $this->me();
        $q = mb_substr(trim((string) $request->query('q', '')), 0, 100);
        $page = $this->pageParam($request);
        $perPage = 20;
        $posts = [];
        $topics = [];
        $total = 0;

        if (mb_strlen($q) >= 2) {
            // Best match first: Craft orders search results by score, descending.
            $topics = Topic::find()->visibleTo($me)->status(Topic::STATE_LIVE)->search($q)->orderByDesc('score')->limit(5)->all();
            $query = Post::find()->visibleTo($me)->status(Post::STATE_LIVE)->search($q)->orderByDesc('score');
            $total = (clone $query)->count();
            /** @var list<Post> $posts */
            $posts = $query->offset(($page - 1) * $perPage)->limit($perPage)->all();
            $this->preloadAuthors($posts);
        }

        return $this->page('search', [
            'pageTitle' => $q !== '' ? t('Search: {q}', ['q' => $q], category: 'reunion') : t('Search', category: 'reunion'),
            'noindex' => true,
            'q' => $q,
            'topics' => $topics,
            'posts' => $posts,
            'pageInfo' => $this->pageInfo($page, $perPage, $total, Url::urlWithParams(Url::siteUrl($plugin->getSettings()->getForumPath().'/search'), ['q' => $q])),
        ]);
    }

    // Writing pages (the forms; the posts go to PostController)
    // -------------------------------------------------------------------------

    public function newTopic(Request $request): Response
    {
        $me = $this->requireLogin();
        $plugin = Reunion::getInstance();
        $forum = $plugin->forums->getForumBySlug((string) $request->query('forum', ''));

        $choices = array_values(array_filter($plugin->forums->getTopicForums(), static fn (Forum $f) => $plugin->access->canStartTopic($f, $me)));

        if ($forum !== null && ! $plugin->access->canStartTopic($forum, $me)) {
            abort(403, t('You can’t start a topic in that forum.', category: 'reunion'));
        }

        return $this->page('new-topic', [
            'pageTitle' => t('New topic', category: 'reunion'),
            'noindex' => true,
            'forum' => $forum,
            'choices' => $choices,
            'banned' => $plugin->members->isBanned($me),
            'pollsAllowed' => $plugin->allows('polls'),
            'attachmentsAllowed' => $plugin->attachments->isAvailable(),
        ]);
    }

    public function editPost(string $postId): Response
    {
        $me = $this->requireLogin();
        $plugin = Reunion::getInstance();
        /** @var Post|null $post */
        $post = Post::find()->id((int) $postId)->status(null)->one();

        if ($post === null || ! $plugin->access->canViewPost($post, $me)) {
            abort(404);
        }

        if (! $plugin->access->canEditPost($post, $me)) {
            abort(403, t('You can no longer edit this post.', category: 'reunion'));
        }

        return $this->page('edit-post', [
            'pageTitle' => t('Edit post', category: 'reunion'),
            'noindex' => true,
            'post' => $post,
            'topic' => $post->getTopic(),
            'forum' => $post->getTopic()?->getForum(),
        ]);
    }

    /**
     * The landing page of an email's unsubscribe link: confirm, then POST to the same URL.
     *
     * The link is HMAC-signed in the `ru` param (never `token`, which Craft reserves); the GET
     * only checks it, so a mail scanner following the link unsubscribes nobody.
     */
    public function unsubscribe(Request $request): Response
    {
        $plugin = Reunion::getInstance();
        $subscriptions = $plugin->subscriptions;
        $userId = (int) $request->input('u');
        $target = (string) $request->input('t');
        $signature = (string) $request->input($subscriptions::PARAM);
        $valid = preg_match('/^[tf]\d+$/', $target) === 1 && hash_equals($subscriptions->sign($userId, $target), $signature);
        $done = false;

        if ($valid && $request->isMethod('post')) {
            $done = $subscriptions->applyUnsubscribe($userId, $target, $signature);
        }

        $label = '';

        if ($valid) {
            $id = (int) substr($target, 1);
            $label = $target[0] === 't'
                ? (string) DB::table(CraftTable::ELEMENTS_SITES)->where('elementId', $id)->value('title')
                : (string) $plugin->forums->getForumById($id)?->name;
        }

        return $this->page('unsubscribe', [
            'pageTitle' => t('Unsubscribe', category: 'reunion'),
            'noindex' => true,
            'valid' => $valid,
            'done' => $done,
            'label' => $label,
            'params' => ['u' => $userId, 't' => $target, $subscriptions::PARAM => $signature],
        ]);
    }

    // Helpers
    // -------------------------------------------------------------------------

    /** @param array<Topic|Post> $elements */
    private function preloadAuthors(array $elements): void
    {
        $ids = [];

        foreach ($elements as $element) {
            if ($element->authorId !== null) {
                $ids[] = $element->authorId;
            }
        }

        if ($ids === []) {
            return;
        }

        $users = [];

        foreach (User::find()->id(array_values(array_unique($ids)))->status(null)->all() as $user) {
            /** @var User $user */
            $users[$user->id] = $user;
        }

        foreach ($elements as $element) {
            $element->setAuthor($element->authorId !== null ? ($users[$element->authorId] ?? null) : null);
        }
    }

    /** @return array<string, mixed> */
    private function pageInfo(int $page, int $perPage, int $total, string $baseUrl): array
    {
        $pages = max(1, (int) ceil($total / max(1, $perPage)));
        $url = static fn (int $p): string => $p <= 1 ? $baseUrl : Url::urlWithParams($baseUrl, ['page' => $p]);

        // A window around the current page plus both ends, never one link per page of a long topic.
        // (A `?page=` past the end gets no window, rather than links to pages that don't exist.)
        $window = $page <= $pages ? range(max(1, $page - 2), min($pages, $page + 2)) : [];
        $nums = array_values(array_unique(array_merge([1, $pages], $window)));
        sort($nums);

        return [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'prevUrl' => $page > 1 ? $url($page - 1) : null,
            'nextUrl' => $page < $pages ? $url($page + 1) : null,
            'urls' => array_combine($nums, array_map($url, $nums)),
        ];
    }
}
