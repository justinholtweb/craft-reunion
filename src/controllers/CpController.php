<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\db\Query;
use craft\elements\User;
use craft\web\Controller;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use justinholtweb\reunion\records\Table;
use justinholtweb\reunion\services\Access;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * The control panel's reading screens. Writes go to {@see ModerateController}, which re-checks
 * per element.
 */
class CpController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requireCpRequest();
        $this->requirePermission('accessPlugin-reunion');

        return true;
    }

    private function me(): User
    {
        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();

        return $user;
    }

    private function requireModerator(): void
    {
        if (!Plugin::getInstance()->access->isModerator($this->me())) {
            throw new ForbiddenHttpException();
        }
    }

    public function actionTopics(): Response
    {
        $this->requireModerator();

        return $this->renderTemplate('reunion/topics/_index', [
            'elementType' => Topic::class,
            'title' => Craft::t('reunion', 'Topics'),
        ]);
    }

    public function actionPosts(): Response
    {
        $this->requireModerator();

        return $this->renderTemplate('reunion/posts/_index', [
            'elementType' => Post::class,
            'title' => Craft::t('reunion', 'Posts'),
        ]);
    }

    public function actionTopic(int $topicId): Response
    {
        $plugin = Plugin::getInstance();
        $topic = Topic::find()->id($topicId)->status(null)->trashed(null)->one();

        if ($topic === null) {
            throw new NotFoundHttpException();
        }

        if (!$plugin->access->canModerate($topic->getForum(), $this->me())) {
            throw new ForbiddenHttpException();
        }

        $page = max(1, (int)$this->request->getQueryParam('page', 1));
        $perPage = 50;
        $query = Post::find()->topicId($topic->id)->status(null)->trashed(null);
        $total = (int)(clone $query)->count();
        $posts = $query->threadOrder()->offset(($page - 1) * $perPage)->limit($perPage)->all();

        return $this->renderTemplate('reunion/topics/_view', [
            'topic' => $topic,
            'forum' => $topic->getForum(),
            'posts' => $posts,
            'page' => $page,
            'pages' => max(1, (int)ceil($total / $perPage)),
            'moveTargets' => $plugin->forums->getTopicForums(),
            'canPinEverywhere' => $plugin->access->canModerateEverywhere($this->me()),
            'edits' => (new Query())->select(['postId', 'n' => 'COUNT(*)'])->from(Table::POST_EDITS)
                ->where(['postId' => array_map(static fn(Post $p) => (int)$p->id, $posts) ?: [0]])->groupBy(['postId'])->pairs(),
        ]);
    }

    public function actionMembers(): Response
    {
        $plugin = Plugin::getInstance();
        $me = $this->me();

        if (!$me->can(Access::PERMISSION_MANAGE_MEMBERS) && !$plugin->access->isModerator($me)) {
            throw new ForbiddenHttpException();
        }

        $q = trim((string)$this->request->getQueryParam('q', ''));
        $found = null;

        if ($q !== '') {
            $found = User::find()->search($q)->status(null)->limit(20)->all();
            $plugin->members->preload(array_map(static fn(User $u) => (int)$u->id, $found));
        }

        $bans = $plugin->members->getBans();
        $users = $bans !== [] ? User::find()->id(array_column($bans, 'userId'))->status(null)->indexBy('id')->all() : [];

        $top = (new Query())->from(Table::MEMBERS)->orderBy(['postCount' => SORT_DESC])->limit(15)->all();
        $topUsers = $top !== [] ? User::find()->id(array_column($top, 'id'))->status(null)->indexBy('id')->all() : [];

        return $this->renderTemplate('reunion/members/_index', [
            'q' => $q,
            'found' => $found,
            'bans' => $bans,
            'banUsers' => $users,
            'top' => $top,
            'topUsers' => $topUsers,
            'canSetTrust' => $plugin->allows('trustLevels') && $plugin->access->canModerateEverywhere($me),
        ]);
    }

    public function actionReports(): Response
    {
        $this->requireModerator();
        $plugin = Plugin::getInstance();

        return $this->renderTemplate('reunion/reports/_index', [
            'available' => $plugin->allows('reports'),
            'reportQueue' => $plugin->allows('reports') ? $plugin->reports->queue($this->me()) : [],
            'reasons' => \justinholtweb\reunion\services\Reports::reasons(),
        ]);
    }

    public function actionAnalytics(): Response
    {
        $this->requirePermission(Access::PERMISSION_VIEW_ANALYTICS);
        $plugin = Plugin::getInstance();
        $days = (int)$this->request->getQueryParam('days', 30);
        $days = in_array($days, [7, 30, 90], true) ? $days : 30;

        return $this->renderTemplate('reunion/analytics/_index', [
            'available' => $plugin->allows('analytics'),
            'stats' => $plugin->allows('analytics') ? $plugin->analytics->overview($days) : null,
            'days' => $days,
        ]);
    }
}
