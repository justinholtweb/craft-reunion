<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\helpers\Templates;
use justinholtweb\reunion\models\Forum;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The front-end pages: reading only. Every write is a POST to {@see PostController} or
 * {@see ModerateController}.
 *
 * Anything the visitor cannot read is a 404, not a 403 — a private forum's existence is itself
 * private. The one exception is a members-only forum seen by a guest, where Craft's login
 * redirect is more useful than a dead end.
 */
class ForumController extends Controller
{
    public const DRAFT_KEY = 'reunion.draft';

    protected array|bool|int $allowAnonymous = true;

    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireSiteRequest();

        if (Plugin::getInstance()->getSettings()->getForumPath() === '') {
            throw new NotFoundHttpException();
        }

        return true;
    }

    private function me(): ?User
    {
        return Craft::$app->getUser()->getIdentity();
    }

    /** @param array<string, mixed> $variables */
    private function page(string $template, array $variables): Response
    {
        Plugin::getInstance()->access->reset();
        $draft = Craft::$app->getSession()->get(self::DRAFT_KEY);

        if ($draft !== null) {
            Craft::$app->getSession()->remove(self::DRAFT_KEY);
        }

        $html = Templates::page($template, $variables + [
            'me' => $this->me(),
            'draft' => is_array($draft) ? $draft : [],
            'settings' => Plugin::getInstance()->getSettings(),
        ]);

        $response = $this->response;
        $response->format = Response::FORMAT_HTML;
        $response->data = $html;

        return $response;
    }

    private function pageParam(): int
    {
        return max(1, min(100000, (int)$this->request->getQueryParam('page', 1)));
    }

    /** Guests get the login redirect for a members-only forum; everybody else a 404. */
    private function denyForum(?Forum $forum): never
    {
        if ($forum !== null && $forum->enabled && $this->me() === null && $forum->readAccess !== Forum::READ_RESTRICTED) {
            $this->requireLogin();
        }

        throw new NotFoundHttpException();
    }

    // Index
    // -------------------------------------------------------------------------

    public function actionIndex(): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $access = $plugin->access;
        $roots = array_values(array_filter($plugin->forums->getRootForums(), static fn(Forum $f) => $access->canView($f, $me)));

        return $this->page('index', [
            'forums' => $roots,
            'latest' => Topic::find()->visibleTo($me)->status(Topic::STATE_LIVE)->orderBy(['reunion_topics.lastPostAt' => SORT_DESC])->limit(5)->all(),
        ]);
    }

    // A forum
    // -------------------------------------------------------------------------

    public function actionForum(string $slug): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $forum = $plugin->forums->getForumBySlug($slug);

        if ($forum === null || !$plugin->access->canView($forum, $me)) {
            $this->denyForum($forum);
        }

        $perPage = $plugin->getSettings()->topicsPerPage;
        $page = $this->pageParam();
        $query = Topic::find()->forumId($forum->id)->visibleTo($me)->forumOrder();
        $total = $forum->getIsCategory() ? 0 : (int)(clone $query)->count();
        $topics = $forum->getIsCategory() ? [] : $query->offset(($page - 1) * $perPage)->limit($perPage)->all();

        // Pinned-everywhere topics from other forums lead the first page.
        $pinned = $page === 1 && !$forum->getIsCategory()
            ? Topic::find()->visibleTo($me)->stickiness(Topic::STICKY_GLOBAL)->forumId(['not', $forum->id])->status(Topic::STATE_LIVE)->limit(5)->all()
            : [];

        $this->preloadAuthors(array_merge($topics, $pinned));

        return $this->page('forum', [
            'forum' => $forum,
            'children' => $forum->getVisibleChildren(),
            'topics' => $topics,
            'pinned' => $pinned,
            'reads' => $plugin->reads->positions($me, array_merge($topics, $pinned)),
            'pageInfo' => $this->pageInfo($page, $perPage, $total, (string)$forum->getUrl()),
            'canStart' => $plugin->access->canStartTopic($forum, $me),
            'canModerate' => $plugin->access->canModerate($forum, $me),
            'subscribed' => $plugin->subscriptions->isSubscribedToForum($me, $forum),
        ]);
    }

    // A topic
    // -------------------------------------------------------------------------

    public function actionTopic(int $topicId, ?string $slug = null): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $topic = Topic::find()->id($topicId)->status(null)->trashed(null)->one();

        if ($topic === null) {
            throw new NotFoundHttpException();
        }

        // A merged topic redirects to where its posts went.
        if ($topic->mergedIntoId !== null && ($topic->trashed || $topic->isTrashed)) {
            $target = Topic::find()->id($topic->mergedIntoId)->status(null)->one();

            if ($target !== null && $plugin->access->canViewTopic($target, $me)) {
                return $this->redirect((string)$target->getUrl(), 301);
            }
        }

        if (!$plugin->access->canViewTopic($topic, $me)) {
            $this->denyForum($topic->getForum());
        }

        if ($slug !== null && $slug !== '' && $slug !== $topic->slug) {
            return $this->redirect((string)$topic->getPageUrl($this->pageParam()), 301);
        }

        $perPage = $plugin->getSettings()->postsPerPage;
        $baseQuery = Post::find()->topicId($topic->id)->visibleTo($me);

        if ($me !== null && $plugin->access->canModerate($topic->getForum(), $me)) {
            // Moderators see the held and spammed posts of a topic in place, marked.
            $baseQuery = Post::find()->topicId($topic->id)->status(null);
        }

        if ($this->request->getQueryParam('unread') && $me !== null) {
            $read = $plugin->reads->lastReadPosition($me, $topic);
            $before = (int)(clone $baseQuery)->andWhere(['<=', 'reunion_posts.position', $read])->count();

            return $this->redirect((string)$topic->getPageUrl(intdiv($before, $perPage) + 1) . '#unread');
        }

        $page = $this->pageParam();
        $total = (int)(clone $baseQuery)->count();
        $posts = $baseQuery->threadOrder()->offset(($page - 1) * $perPage)->limit($perPage)->all();

        foreach ($posts as $post) {
            $post->setTopic($topic);
        }

        $this->preloadAuthors($posts);
        $plugin->members->preload(array_map(static fn(Post $p) => (int)$p->authorId, $posts));

        $lastRead = $me !== null ? $plugin->reads->lastReadPosition($me, $topic) : 0;

        if ($me !== null && $posts !== []) {
            $plugin->reads->markRead($me, $topic, max(array_map(static fn(Post $p) => $p->position, $posts)));
        }

        $this->countView($topic);

        return $this->page('topic', [
            'topic' => $topic,
            'forum' => $topic->getForum(),
            'posts' => $posts,
            'lastRead' => $lastRead,
            'pageInfo' => $this->pageInfo($page, $perPage, $total, (string)$topic->getUrl()),
            'canReply' => $plugin->access->canReply($topic, $me),
            'canModerate' => $plugin->access->canModerate($topic->getForum(), $me),
            'subscribed' => $plugin->subscriptions->isSubscribedToTopic($me, $topic),
            'favourite' => $plugin->subscriptions->isFavourite($me, $topic),
            'reactions' => $plugin->reactions->summaries($posts, $me),
            'attachments' => $plugin->attachments->forPosts($posts),
            'poll' => $plugin->polls->forTopic($topic, $me),
            'quote' => $this->quoteFor($topic, $me),
            'moveTargets' => $plugin->access->canModerate($topic->getForum(), $me) ? $plugin->forums->getTopicForums() : [],
        ]);
    }

    /** `?quote=<postId>` pre-fills the reply box. Only from a post the viewer can see. */
    private function quoteFor(Topic $topic, ?User $me): string
    {
        $postId = (int)$this->request->getQueryParam('quote');

        if ($postId <= 0) {
            return '';
        }

        $post = Post::find()->id($postId)->topicId($topic->id)->visibleTo($me)->one();

        return $post !== null ? $post->getQuoteSource() : '';
    }

    /** One view per topic per session. The counter is a SQL increment, never a read-modify-write. */
    private function countView(Topic $topic): void
    {
        $session = Craft::$app->getSession();
        $seen = (array)$session->get('reunion.viewed', []);

        if (isset($seen[$topic->id])) {
            return;
        }

        $seen[$topic->id] = true;
        $session->set('reunion.viewed', array_slice($seen, -200, null, true));
        \craft\helpers\Db::update(Table::TOPICS, ['viewCount' => new \yii\db\Expression('[[viewCount]] + 1')], ['id' => $topic->id], [], false);
    }

    /** The permalink: whichever page the post is on today. */
    public function actionPost(int $postId): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $post = Post::find()->id($postId)->status(null)->one();

        if ($post === null || !$plugin->access->canViewPost($post, $me)) {
            throw new NotFoundHttpException();
        }

        $topic = $post->getTopic();
        $query = $me !== null && $plugin->access->canModerate($topic?->getForum(), $me)
            ? Post::find()->topicId($post->topicId)->status(null)
            : Post::find()->topicId($post->topicId)->visibleTo($me);
        $before = (int)$query->andWhere(['<', 'reunion_posts.position', $post->position])->count();
        $page = intdiv($before, $plugin->getSettings()->postsPerPage) + 1;

        return $this->redirect($topic?->getPageUrl($page) . '#post-' . $post->id);
    }

    // People
    // -------------------------------------------------------------------------

    public function actionProfile(string $username): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $member = $plugin->members->getUserByUsername($username);

        if ($member === null) {
            throw new NotFoundHttpException();
        }

        $isSelf = $me !== null && $me->id === $member->id;
        $tab = (string)$this->request->getQueryParam('tab', 'posts');

        $topics = Topic::find()->authorId($member->id)->visibleTo($me)->status(Topic::STATE_LIVE)->orderBy(['reunion_topics.postedAt' => SORT_DESC])->limit(10)->all();
        $posts = Post::find()->authorId($member->id)->visibleTo($me)->status(Post::STATE_LIVE)->orderBy(['reunion_posts.postedAt' => SORT_DESC])->limit(15)->all();

        return $this->page('profile', [
            'member' => $member,
            'stats' => $plugin->members->getRow((int)$member->id),
            'trust' => $plugin->members->trustLevel($member),
            'isSelf' => $isSelf,
            'tab' => $tab,
            'topics' => $topics,
            'posts' => $posts,
            'favourites' => $plugin->subscriptions->favourites($member, $me, 25),
            'subscribedTopics' => $isSelf ? $plugin->subscriptions->subscribedTopics($member) : [],
            'subscribedForums' => $isSelf ? $plugin->subscriptions->subscribedForums($member) : [],
            'banned' => $plugin->members->isBanned($member),
            'canBan' => $me !== null && $plugin->access->isModerator($me) && !$member->admin && !$isSelf,
            'memberzUrl' => $plugin->integrations->memberzProfileUrl($member),
            'canMessage' => $plugin->integrations->canMessage($me, $member),
        ]);
    }

    // Search
    // -------------------------------------------------------------------------

    public function actionSearch(): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $q = mb_substr(trim((string)$this->request->getQueryParam('q', '')), 0, 100);
        $page = $this->pageParam();
        $perPage = 20;
        $posts = [];
        $topics = [];
        $total = 0;

        if (mb_strlen($q) >= 2) {
            $topics = Topic::find()->visibleTo($me)->status(Topic::STATE_LIVE)->search($q)->orderBy('score')->limit(5)->all();
            $query = Post::find()->visibleTo($me)->status(Post::STATE_LIVE)->search($q)->orderBy('score');
            $total = (int)(clone $query)->count();
            $posts = $query->offset(($page - 1) * $perPage)->limit($perPage)->all();
            $this->preloadAuthors($posts);
        }

        return $this->page('search', [
            'q' => $q,
            'topics' => $topics,
            'posts' => $posts,
            'pageInfo' => $this->pageInfo($page, $perPage, $total, UrlHelper::urlWithParams((string)UrlHelper::siteUrl($plugin->getSettings()->getForumPath() . '/search'), ['q' => $q])),
        ]);
    }

    // Writing pages (the forms; the posts go to PostController)
    // -------------------------------------------------------------------------

    public function actionNew(): Response
    {
        $this->requireLogin();
        $plugin = Plugin::getInstance();
        $me = $this->me();
        $forum = $plugin->forums->getForumBySlug((string)$this->request->getQueryParam('forum', ''));

        $choices = array_values(array_filter($plugin->forums->getTopicForums(), static fn(Forum $f) => $plugin->access->canStartTopic($f, $me)));

        if ($forum !== null && !$plugin->access->canStartTopic($forum, $me)) {
            throw new ForbiddenHttpException(Craft::t('reunion', 'You can’t start a topic in that forum.'));
        }

        return $this->page('new-topic', [
            'forum' => $forum,
            'choices' => $choices,
            'banned' => $plugin->members->isBanned($me),
            'pollsAllowed' => $plugin->allows('polls'),
            'attachmentsAllowed' => $plugin->attachments->isAvailable(),
        ]);
    }

    public function actionEdit(int $postId): Response
    {
        $this->requireLogin();
        $plugin = Plugin::getInstance();
        $post = Post::find()->id($postId)->status(null)->one();

        if ($post === null || !$plugin->access->canViewPost($post, $this->me())) {
            throw new NotFoundHttpException();
        }

        if (!$plugin->access->canEditPost($post, $this->me())) {
            throw new ForbiddenHttpException(Craft::t('reunion', 'You can no longer edit this post.'));
        }

        return $this->page('edit-post', [
            'post' => $post,
            'topic' => $post->getTopic(),
            'forum' => $post->getTopic()?->getForum(),
        ]);
    }

    /** The landing page of an email's unsubscribe link: confirm, then POST. */
    public function actionUnsubscribe(): Response
    {
        $plugin = Plugin::getInstance();
        $userId = (int)$this->request->getParam('u');
        $target = (string)$this->request->getParam('t');
        $signature = (string)$this->request->getParam($plugin->subscriptions::PARAM);
        $valid = preg_match('/^[tf]\d+$/', $target) === 1 && hash_equals($plugin->subscriptions->sign($userId, $target), $signature);
        $done = false;

        if ($valid && $this->request->getIsPost()) {
            $done = $plugin->subscriptions->applyUnsubscribe($userId, $target, $signature);
        }

        $label = '';

        if ($valid) {
            $id = (int)substr($target, 1);
            $label = $target[0] === 't'
                ? (string)(new Query())->select(['title'])->from(\craft\db\Table::ELEMENTS_SITES)->where(['elementId' => $id])->scalar()
                : (string)$plugin->forums->getForumById($id)?->name;
        }

        return $this->page('unsubscribe', [
            'valid' => $valid,
            'done' => $done,
            'label' => $label,
            'params' => ['u' => $userId, 't' => $target, $plugin->subscriptions::PARAM => $signature],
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

        $users = User::find()->id(array_values(array_unique($ids)))->status(null)->indexBy('id')->all();

        foreach ($elements as $element) {
            $element->setAuthor($element->authorId !== null ? ($users[$element->authorId] ?? null) : null);
        }
    }

    /** @return array<string, mixed> */
    private function pageInfo(int $page, int $perPage, int $total, string $baseUrl): array
    {
        $pages = max(1, (int)ceil($total / max(1, $perPage)));
        $url = static fn(int $p) => $p <= 1 ? $baseUrl : UrlHelper::urlWithParams($baseUrl, ['page' => $p]);

        return [
            'page' => $page,
            'pages' => $pages,
            'total' => $total,
            'prevUrl' => $page > 1 ? $url($page - 1) : null,
            'nextUrl' => $page < $pages ? $url($page + 1) : null,
            // A window around the current page plus both ends, never one link per page of a long topic.
            'urls' => (static function() use ($page, $pages, $url) {
                $nums = array_unique(array_merge([1, $pages], range(max(1, $page - 2), min($pages, $page + 2))));
                sort($nums);

                return array_combine($nums, array_map($url, $nums));
            })(),
        ];
    }
}
