<?php

declare(strict_types=1);

namespace justinholtweb\reunion\controllers;

use Craft;
use craft\elements\User;
use craft\helpers\DateTimeHelper;
use craft\helpers\UrlHelper;
use craft\web\Controller;
use justinholtweb\reunion\elements\Post;
use justinholtweb\reunion\elements\Topic;
use justinholtweb\reunion\Plugin;
use yii\web\ForbiddenHttpException;
use yii\web\NotFoundHttpException;
use yii\web\Response;

/**
 * Moderator actions, from the front-end mod bar and from the control panel alike.
 *
 * POST only and signed in only. Each action is then decided by the moderation service against
 * the *element's* forum — being a moderator somewhere is not being a moderator here — and a
 * refusal is a 403, never a silent no-op.
 */
class ModerateController extends Controller
{
    public function beforeAction($action): bool
    {
        if (!parent::beforeAction($action)) {
            return false;
        }

        $this->requirePostRequest();
        $this->requireLogin();

        if (!Plugin::getInstance()->access->isModerator($this->me())) {
            throw new ForbiddenHttpException();
        }

        return true;
    }

    private function me(): User
    {
        /** @var User $user */
        $user = Craft::$app->getUser()->getIdentity();

        return $user;
    }

    private function topic(): Topic
    {
        $topic = Topic::find()->id((int)$this->request->getRequiredBodyParam('topicId'))->status(null)->trashed(null)->one();

        if ($topic === null) {
            throw new NotFoundHttpException();
        }

        return $topic;
    }

    private function post(): Post
    {
        $post = Post::find()->id((int)$this->request->getRequiredBodyParam('postId'))->status(null)->trashed(null)->one();

        if ($post === null) {
            throw new NotFoundHttpException();
        }

        return $post;
    }

    private function done(bool $ok, string $message, ?string $fallback = null): Response
    {
        if (!$ok) {
            throw new ForbiddenHttpException(Craft::t('reunion', 'That moderation action wasn’t allowed.'));
        }

        if ($this->request->getAcceptsJson()) {
            return $this->asJson(['success' => true, 'message' => $message]);
        }

        Craft::$app->getSession()->setNotice($message);

        // A hashed `redirect` param is honoured (Craft validates the hash); otherwise go back.
        if ($this->request->getBodyParam('redirect') !== null) {
            return $this->redirectToPostedUrl();
        }

        return $this->redirect($fallback ?: ((string)$this->request->getReferrer() ?: UrlHelper::siteUrl()));
    }

    public function actionState(): Response
    {
        $state = (string)$this->request->getRequiredBodyParam('state');
        $moderation = Plugin::getInstance()->moderation;

        if ($this->request->getBodyParam('postId')) {
            $post = $this->post();
            $ok = $moderation->setPostState($post, $state, $this->me());
        } else {
            $ok = $moderation->setTopicState($this->topic(), $state, $this->me());
        }

        return $this->done($ok, Craft::t('reunion', 'Updated.'));
    }

    public function actionClose(): Response
    {
        $closed = (bool)$this->request->getBodyParam('closed', true);

        return $this->done(
            Plugin::getInstance()->moderation->setClosed($this->topic(), $closed, $this->me()),
            $closed ? Craft::t('reunion', 'Topic closed.') : Craft::t('reunion', 'Topic reopened.'),
        );
    }

    public function actionStick(): Response
    {
        return $this->done(
            Plugin::getInstance()->moderation->setStickiness($this->topic(), (int)$this->request->getBodyParam('stickiness', 1), $this->me()),
            Craft::t('reunion', 'Updated.'),
        );
    }

    public function actionMove(): Response
    {
        $plugin = Plugin::getInstance();
        $topic = $this->topic();
        $target = $plugin->forums->getForumById((int)$this->request->getRequiredBodyParam('forumId'));

        return $this->done($plugin->moderation->moveTopic($topic, $target, $this->me()), Craft::t('reunion', 'Topic moved.'), (string)$topic->getUrl());
    }

    public function actionTrash(): Response
    {
        $moderation = Plugin::getInstance()->moderation;

        if ($this->request->getBodyParam('postId')) {
            $post = $this->post();
            $topic = $post->getTopic();

            return $this->done($moderation->trash($post, $this->me()), Craft::t('reunion', 'Post moved to the trash.'), $post->position === 1 ? (string)$topic?->getForum()?->getUrl() : (string)$topic?->getUrl());
        }

        $topic = $this->topic();

        return $this->done($moderation->trash($topic, $this->me()), Craft::t('reunion', 'Topic moved to the trash.'), (string)$topic->getForum()?->getUrl());
    }

    public function actionRestore(): Response
    {
        $moderation = Plugin::getInstance()->moderation;
        $element = $this->request->getBodyParam('postId') ? $this->post() : $this->topic();

        return $this->done($moderation->restore($element, $this->me()), Craft::t('reunion', 'Restored.'));
    }

    public function actionBan(): Response
    {
        $member = Craft::$app->getUsers()->getUserById((int)$this->request->getRequiredBodyParam('userId'));

        if ($member === null) {
            throw new NotFoundHttpException();
        }

        $days = (int)$this->request->getBodyParam('days', 0);
        $until = $days > 0 ? DateTimeHelper::now()->modify("+{$days} days") : null;
        $reason = trim((string)$this->request->getBodyParam('reason', ''));

        return $this->done(
            Plugin::getInstance()->moderation->ban($member, $this->me(), $reason !== '' ? $reason : null, $until),
            Craft::t('reunion', '{name} is banned from posting.', ['name' => $member->username]),
        );
    }

    public function actionUnban(): Response
    {
        $member = Craft::$app->getUsers()->getUserById((int)$this->request->getRequiredBodyParam('userId'));

        if ($member === null) {
            throw new NotFoundHttpException();
        }

        return $this->done(Plugin::getInstance()->moderation->unban($member, $this->me()), Craft::t('reunion', 'Ban lifted.'));
    }

    public function actionTrust(): Response
    {
        $member = Craft::$app->getUsers()->getUserById((int)$this->request->getRequiredBodyParam('userId'));
        $plugin = Plugin::getInstance();

        if ($member === null) {
            throw new NotFoundHttpException();
        }

        if (!$plugin->allows('trustLevels') || !$plugin->access->canModerateEverywhere($this->me())) {
            throw new ForbiddenHttpException();
        }

        $level = $this->request->getBodyParam('level');
        $plugin->members->setTrustLevel($member, $level === '' || $level === null ? null : (int)$level);

        return $this->done(true, Craft::t('reunion', 'Trust level updated.'));
    }

    public function actionMerge(): Response
    {
        $source = $this->topic();
        $target = Topic::find()->id((int)$this->request->getRequiredBodyParam('targetId'))->status(null)->one();

        if ($target === null) {
            throw new NotFoundHttpException();
        }

        return $this->done(Plugin::getInstance()->moderation->merge($source, $target, $this->me()), Craft::t('reunion', 'Topics merged.'), (string)$target->getUrl());
    }

    public function actionSplit(): Response
    {
        $plugin = Plugin::getInstance();
        $source = $this->topic();
        $postIds = array_map('intval', (array)$this->request->getBodyParam('postIds', []));
        $forum = ($forumId = (int)$this->request->getBodyParam('forumId')) > 0 ? $plugin->forums->getForumById($forumId) : null;
        $topic = $plugin->moderation->split($source, $postIds, (string)$this->request->getBodyParam('title', ''), $forum, $this->me());

        return $this->done($topic !== null, Craft::t('reunion', 'Replies split into a new topic.'), (string)$topic?->getUrl());
    }

    public function actionResolveReport(): Response
    {
        $post = $this->post();

        return $this->done(
            Plugin::getInstance()->reports->resolve($post, (string)$this->request->getRequiredBodyParam('status'), $this->me()),
            Craft::t('reunion', 'Report resolved.'),
        );
    }
}
